<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('inventory');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/notifications.php';

$flash = take_flash();
$csrfToken = csrf_token();

$nextAssetTag = next_asset_tag($conn);

const ASSET_CATEGORIES = ['Furniture', 'Fixtures', 'Equipment'];
const DISPOSAL_METHODS = ['Donation', 'Scrap', 'Thrown Away'];

function location_label(array $row): string
{
  return $row['department'] . ' / ' . $row['building'] . ' / ' . room_label((string) $row['room_number']);
}

// Makes sure an asset marked Under Maintenance has an open record on the Maintenance page.
// Returns true if a new maintenance record was created (i.e. one didn't already exist).
function ensure_open_maintenance(mysqli $conn, int $inventoryId): bool
{
  $check = $conn->prepare("SELECT id FROM tbl_maintenance WHERE inventory_id = ? AND status IN ('Scheduled', 'Pulled Out') LIMIT 1");
  $check->bind_param('i', $inventoryId);
  $check->execute();
  if ($check->get_result()->fetch_assoc()) {
    return false;
  }
  $insert = $conn->prepare("INSERT INTO tbl_maintenance (inventory_id, maintenance_type, due_date) VALUES (?, 'Repair / Maintenance', CURDATE())");
  $insert->bind_param('i', $inventoryId);
  $insert->execute();
  return true;
}

// Closes the open custody record (if held by someone else) and opens one for the user.
function assign_custodian(mysqli $conn, int $inventoryId, int $userId, string $userName): void
{
  $open = $conn->prepare('SELECT id, custodian_id FROM tbl_custodian_history WHERE inventory_id = ? AND released_at IS NULL ORDER BY id DESC LIMIT 1');
  $open->bind_param('i', $inventoryId);
  $open->execute();
  $current = $open->get_result()->fetch_assoc();
  if ($current && (int) $current['custodian_id'] === $userId) {
    return;
  }
  $close = $conn->prepare('UPDATE tbl_custodian_history SET released_at = NOW() WHERE inventory_id = ? AND released_at IS NULL');
  $close->bind_param('i', $inventoryId);
  $close->execute();
  $insert = $conn->prepare('INSERT INTO tbl_custodian_history (inventory_id, custodian_id, custodian_name) VALUES (?, ?, ?)');
  $insert->bind_param('iis', $inventoryId, $userId, $userName);
  $insert->execute();
  $update = $conn->prepare('UPDATE tbl_inventory SET custodian_id = ? WHERE id = ?');
  $update->bind_param('ii', $userId, $inventoryId);
  $update->execute();
}

if (isset($_GET['history'])) {
  $historyId = filter_var($_GET['history'], FILTER_VALIDATE_INT);
  $rows = [];
  if ($historyId) {
    $statement = $conn->prepare('SELECT custodian_name, assigned_at, released_at FROM tbl_custodian_history WHERE inventory_id = ? ORDER BY assigned_at DESC, id DESC');
    $statement->bind_param('i', $historyId);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
  }
  header('Content-Type: application/json');
  echo json_encode($rows);
  exit();
}

// Active users who can be assigned to assets, as [id => full name].
function users_with_roles(mysqli $conn, array $roles): array
{
  $marks = implode(',', array_fill(0, count($roles), '?'));
  $statement = $conn->prepare("SELECT id, full_name FROM tbl_users WHERE is_active = 1 AND role IN ($marks) ORDER BY full_name");
  $statement->bind_param(str_repeat('s', count($roles)), ...$roles);
  $statement->execute();
  $list = [];
  foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $list[(int) $row['id']] = $row['full_name'];
  }
  return $list;
}
$custodianNames = users_with_roles($conn, ['property_custodian', 'admin']);
$approverNames = users_with_roles($conn, ['approver', 'department_head']);
$deliveryNames = users_with_roles($conn, ['maintenance_personnel', 'edp_personnel']);
$deliveryOptions = $deliveryNames;
foreach ($conn->query("SELECT DISTINCT u.id, u.full_name FROM tbl_users u INNER JOIN tbl_inventory i ON i.delivery_personnel_id = u.id WHERE u.is_active <> 1 OR u.role NOT IN ('maintenance_personnel', 'edp_personnel')")->fetch_all(MYSQLI_ASSOC) as $formerPersonnel) {
  $deliveryOptions[(int) $formerPersonnel['id']] = $formerPersonnel['full_name'] . ' (inactive or role changed; reassign)';
}
notifications_ensure_table($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }

  $action = $_POST['action'] ?? '';
  $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
  try {
    if (in_array($action, ['save', 'update'], true)) {
      if ($action === 'update' && !$id) {
        throw new InvalidArgumentException('Select a valid asset to update.');
      }
      $assetTag = $action === 'save' ? next_asset_tag($conn) : trim($_POST['asset_tag'] ?? '');
      $assetName = trim($_POST['asset_name'] ?? '');
      $category = trim($_POST['category'] ?? '');
      $status = $_POST['status'] ?? 'Active';
      $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT);
      $dateAcquired = trim($_POST['date_acquired'] ?? '');
      $costInput = trim($_POST['acquisition_cost'] ?? '');
      $disposalMethod = trim($_POST['disposal_method'] ?? '');
      $isCountable = !empty($_POST['is_countable']) ? 1 : 0;
      $quantityInput = trim($_POST['quantity'] ?? '');
      $validQuantity = $isCountable === 0 || (ctype_digit($quantityInput) && (int) $quantityInput <= 1000000);
      $quantityValue = $isCountable ? (int) $quantityInput : null;

      $dateObject = $dateAcquired === '' ? null : DateTime::createFromFormat('Y-m-d', $dateAcquired);
      $validDate = $dateAcquired === '' || ($dateObject && $dateObject->format('Y-m-d') === $dateAcquired && $dateAcquired <= date('Y-m-d'));
      $validCost = $costInput === '' || (is_numeric($costInput) && (float) $costInput >= 0 && (float) $costInput < 10000000000);
      if ($assetTag === '' || mb_strlen($assetTag) > 40 || $assetName === '' || mb_strlen($assetName) > 180
        || !in_array($category, ASSET_CATEGORIES, true) || !$locationId || !$validDate || !$validCost || !$validQuantity
        || !in_array($status, ['Active', 'Under Maintenance', 'For Replacement', 'Retired'], true)) {
        throw new InvalidArgumentException('Enter valid asset details, a category, a location, a valid status and, for countable assets, a whole-number quantity.');
      }
      if ($status === 'Retired' && !in_array($disposalMethod, DISPOSAL_METHODS, true)) {
        throw new InvalidArgumentException('Select a disposal method for a retired asset.');
      }

      $locationStatement = $conn->prepare('SELECT department, building, room_number FROM tbl_locations WHERE id = ?');
      $locationStatement->bind_param('i', $locationId);
      $locationStatement->execute();
      $locationRow = $locationStatement->get_result()->fetch_assoc();
      if (!$locationRow) {
        throw new InvalidArgumentException('Select a valid location.');
      }
      $location = mb_substr(location_label($locationRow), 0, 150);
      $dateAcquiredValue = $dateAcquired === '' ? null : $dateAcquired;
      $costValue = $costInput === '' ? null : number_format((float) $costInput, 2, '.', '');
      $disposalMethodValue = $status === 'Retired' ? $disposalMethod : null;
      $disposalDate = $status === 'Retired' ? date('Y-m-d') : null;
      $userId = (int) $_SESSION['user_id'];

      $custodianId = filter_var($_POST['custodian_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
      $approverId = filter_var($_POST['approver_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
      $deliveryInput = trim((string) ($_POST['delivery_personnel_id'] ?? ''));
      $deliveryId = $deliveryInput === '' ? null : filter_var($deliveryInput, FILTER_VALIDATE_INT);
      if (($custodianId && !isset($custodianNames[$custodianId])) || ($approverId && !isset($approverNames[$approverId])) || ($deliveryInput !== '' && (!$deliveryId || $deliveryId < 1))) {
        throw new InvalidArgumentException('Select a valid custodian, approver, and delivery personnel.');
      }

      $conn->begin_transaction();
      $previousStatus = null;
      if ($action === 'update' && $id) {
        $previous = $conn->prepare('SELECT status, delivery_personnel_id FROM tbl_inventory WHERE id = ? FOR UPDATE');
        $previous->bind_param('i', $id);
        $previous->execute();
        $previousAsset = $previous->get_result()->fetch_assoc();
        if (!$previousAsset) {
          throw new InvalidArgumentException('That asset no longer exists.');
        }
        $previousStatus = $previousAsset['status'];
      }
      if ($deliveryId && !isset($deliveryNames[$deliveryId]) && ($action !== 'update' || (int) ($previousAsset['delivery_personnel_id'] ?? 0) !== $deliveryId)) {
        throw new InvalidArgumentException('Select active Maintenance or EDP personnel for delivery.');
      }
      if ($action === 'update' && $id) {
        $statement = $conn->prepare('UPDATE tbl_inventory SET delivery_personnel_id = ?, approver_id = ?, is_countable = ?, quantity = ?, asset_tag = ?, asset_name = ?, category = ?, date_acquired = ?, acquisition_cost = ?, location = ?, location_id = ?, status = ?, disposal_method = ?, disposal_date = IF(? = \'Retired\', COALESCE(disposal_date, CURDATE()), NULL) WHERE id = ?');
        $statement->bind_param('iiiissssssisssi', $deliveryId, $approverId, $isCountable, $quantityValue, $assetTag, $assetName, $category, $dateAcquiredValue, $costValue, $location, $locationId, $status, $disposalMethodValue, $status, $id);
        $statement->execute();
        if ($custodianId) {
          assign_custodian($conn, $id, $custodianId, $custodianNames[$custodianId]);
        }
      } else {
        $statement = $conn->prepare('INSERT INTO tbl_inventory (asset_tag, asset_name, category, date_acquired, acquisition_cost, location, location_id, status, disposal_method, disposal_date, is_countable, quantity, approver_id, delivery_personnel_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->bind_param('ssssssisssiiii', $assetTag, $assetName, $category, $dateAcquiredValue, $costValue, $location, $locationId, $status, $disposalMethodValue, $disposalDate, $isCountable, $quantityValue, $approverId, $deliveryId);
        $statement->execute();
        $inventoryId = (int) $conn->insert_id;
        if ($custodianId) {
          assign_custodian($conn, $inventoryId, $custodianId, $custodianNames[$custodianId]);
        }
      }
      if ((int) ($previousAsset['delivery_personnel_id'] ?? 0) !== (int) $deliveryId) {
        $inventoryId = $action === 'update' ? (int) $id : $inventoryId;
        if ($deliveryId) {
          notify_user($conn, $deliveryId, 'Delivery item assigned', mb_substr($assetName, 0, 120) . ' was assigned to you for delivery. See My Assigned Items for reservations and loans.', 'pages/assigned-assets.php', 'bi-box-seam');
        } elseif ($action === 'update') {
          $pending = $conn->prepare("SELECT COUNT(*) FROM tbl_requisition_items ri INNER JOIN tbl_requisitions r ON r.id = ri.requisition_id WHERE ri.inventory_id = ? AND ri.fulfilled_at IS NULL AND r.status = 'Ready for Fulfillment'");
          $pending->bind_param('i', $inventoryId);
          $pending->execute();
          if ((int) $pending->get_result()->fetch_row()[0] > 0) {
            notify_role($conn, 'property_custodian', 'Unassigned delivery', mb_substr($assetName, 0, 120) . ' has an outstanding delivery and no assigned personnel.', 'pages/job-orders.php', 'bi-box-seam');
          }
        }
      }
      if ($status === 'Under Maintenance') {
        if (ensure_open_maintenance($conn, $action === 'update' && $id ? (int) $id : $inventoryId)) {
          notify_roles($conn, ['maintenance_personnel', 'edp_personnel'], 'Maintenance needed', "$assetName was marked Under Maintenance and needs attention.", 'pages/maintenance.php', 'bi-tools', $userId);
        }
      } elseif ($previousStatus === 'Under Maintenance' && $id) {
        $close = $conn->prepare("UPDATE tbl_maintenance SET status = 'Completed', completed_at = NOW(), notes = COALESCE(notes, 'Closed from Inventory status change.') WHERE inventory_id = ? AND status IN ('Scheduled', 'Pulled Out')");
        $close->bind_param('i', $id);
        $close->execute();
      }
      $conn->commit();
      set_flash($action === 'update' ? 'Asset updated.' : 'Asset added.');
    } elseif ($action === 'delete' && $id) {
      $statement = $conn->prepare('DELETE FROM tbl_inventory WHERE id = ?');
      $statement->bind_param('i', $id);
      $statement->execute();
      set_flash('Asset deleted. Its maintenance schedules were removed as well.');
    } else {
      throw new InvalidArgumentException('Invalid inventory action.');
    }
  } catch (Throwable $exception) {
    try { $conn->rollback(); } catch (Throwable $rollbackException) {}
    error_log('Inventory operation failed: ' . $exception->getMessage());
    set_flash($exception instanceof InvalidArgumentException
      ? $exception->getMessage()
      : 'The asset could not be saved. Check for a duplicate asset tag and try again.', 'danger');
  }

  header('Location: ' . APP_BASE_URL . '/pages/inventory.php');
  exit();
}

foreach ($conn->query('SELECT id FROM tbl_inventory WHERE qr_token IS NULL')->fetch_all(MYSQLI_ASSOC) as $missing) {
  $tokenUpdate = $conn->prepare('UPDATE tbl_inventory SET qr_token = ? WHERE id = ? AND qr_token IS NULL');
  $newToken = bin2hex(random_bytes(32));
  $tokenUpdate->bind_param('si', $newToken, $missing['id']);
  $tokenUpdate->execute();
}
$assetColumns = 'i.id, i.asset_tag, i.qr_token, i.asset_name, i.category, i.is_countable, i.quantity, i.date_acquired, i.acquisition_cost, i.location, i.location_id, i.status, i.disposal_method, u.full_name AS custodian, i.custodian_id, i.approver_id, ap.full_name AS approver, i.delivery_personnel_id, dp.full_name AS delivery_personnel';
$assetFrom = ' FROM tbl_inventory i LEFT JOIN tbl_users u ON u.id = i.custodian_id LEFT JOIN tbl_users ap ON ap.id = i.approver_id LEFT JOIN tbl_users dp ON dp.id = i.delivery_personnel_id';
$search = trim($_GET['q'] ?? '');
if ($search !== '') {
  $like = '%' . $search . '%';
  $statement = $conn->prepare('SELECT ' . $assetColumns . $assetFrom . ' WHERE i.asset_tag LIKE ? OR i.asset_name LIKE ? OR i.category LIKE ? OR i.location LIKE ? ORDER BY i.id DESC');
  $statement->bind_param('ssss', $like, $like, $like, $like);
  $statement->execute();
  $assets = $statement->get_result();
} else {
  $assets = $conn->query('SELECT ' . $assetColumns . $assetFrom . ' ORDER BY i.id DESC');
}
$locations = $conn->query('SELECT id, department, building, room_number FROM tbl_locations ORDER BY department, building, room_number')->fetch_all(MYSQLI_ASSOC);
$departments = array_values(array_unique(array_column($locations, 'department')));
$isAdmin = can_access('inventory');
$currentUser = (string) ($_SESSION['full_name'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= APP_BASE_URL ?>/">

  <title>Inventory - PMQTS</title>
  <meta content="" name="description">
  <meta content="" name="keywords">

  <!-- Favicons -->
  <link href="assets/img/favicon.png" rel="icon">
  <link href="assets/img/apple-touch-icon.png" rel="apple-touch-icon">

  <!-- Google Fonts -->
  <link href="https://fonts.gstatic.com" rel="preconnect">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,300i,400,400i,600,600i,700,700i|Nunito:300,300i,400,400i,600,600i,700,700i|Poppins:300,300i,400,400i,500,500i,600,600i,700,700i" rel="stylesheet">

  <!-- Vendor CSS Files -->
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/vendor/boxicons/css/boxicons.min.css" rel="stylesheet">
  <link href="assets/vendor/quill/quill.snow.css" rel="stylesheet">
  <link href="assets/vendor/quill/quill.bubble.css" rel="stylesheet">
  <link href="assets/vendor/remixicon/remixicon.css" rel="stylesheet">
  <link href="assets/vendor/simple-datatables/style.css" rel="stylesheet">

  <!-- Template Main CSS File -->
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .asset-actions { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-top: auto; padding-top: .75rem; border-top: 1px solid var(--bs-border-color); }
    .asset-action-tools { display: flex; align-items: center; gap: .25rem; margin-left: auto; }
    .asset-action { display: inline-flex; align-items: center; justify-content: center; gap: .35rem; min-width: 34px; height: 34px; padding: 0 .5rem; border: 0; border-radius: .6rem; background: transparent; color: #5b6b7f; font-size: 1rem; line-height: 1; transition: background-color .15s, color .15s; }
    .asset-action:hover, .asset-action:focus-visible { background: #eef2f7; color: #012970; }
    .asset-action-buy { background: #e8f6ee; color: #198754; font-size: .85rem; font-weight: 600; padding: 0 .8rem; }
    .asset-action-buy:hover, .asset-action-buy:focus-visible { background: #d3eddf; color: #146c43; }
    .asset-action-delete { color: #dc3545; }
    .asset-action-delete:hover, .asset-action-delete:focus-visible { background: #fdecee; color: #b02a37; }
    .hist-head-icon { width: 44px; height: 44px; flex: 0 0 44px; display: grid; place-items: center; border-radius: 50%; background: #eaf2ff; color: #4154f1; font-size: 1.25rem; }
    .hist-tag { padding: .05rem .45rem; border-radius: 999px; background: #eaf2ff; color: #4154f1; font-family: monospace; font-size: .72rem; font-weight: 600; }
    .hist-list { position: relative; display: flex; flex-direction: column; gap: .6rem; }
    .hist-card { display: flex; gap: .75rem; align-items: center; padding: .7rem; border: 1px solid #e3e6ea; border-radius: .7rem; background: #fff; }
    .hist-card.is-current { border-color: #b7e1c8; background: #f4fbf7; }
    .hist-avatar { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; border-radius: 50%; background: #f1f3f7; color: #6c757d; font-size: 1.1rem; }
    .hist-card.is-current .hist-avatar { background: #198754; color: #fff; }
    .hist-info { min-width: 0; flex: 1 1 auto; }
    .hist-name { color: #012970; font-weight: 600; line-height: 1.25; }
    .hist-badge { margin-left: .5rem; padding: .1rem .5rem; border-radius: 999px; background: #d3eddf; color: #146c43; font-size: .68rem; font-weight: 700; vertical-align: middle; }
    .hist-dates, .hist-span { color: #6c757d; font-size: .78rem; }
    .hist-dates i { margin-right: .35rem; }
    .hist-empty { padding: 1.25rem; border: 1px dashed #d5dae3; border-radius: .7rem; color: #adb5bd; text-align: center; }
  </style>

  <!-- CSS FIX: Pinahigpit na Grid Lines / Harang sa bawat cell -->
  <style>
    .datatable-top,
    .datatable-dropdown,
    .datatable-search,
    .datatable-info {
      display: none !important;
    }

    /* Dagdag na malinaw na harang/grid sa bawat column at row */
    .table-grid {
      border: 1px solid #dee2e6 !important;
    }
    .table-grid th, 
    .table-grid td {
      border: 1px solid #dee2e6 !important;
      padding: 12px;
      vertical-align: middle;
    }
    .table-grid thead th {
      background-color: #f6f9ff;
      border-bottom: 2px solid #bcd0f7 !important;
    }
    #printRoot { display: none; }
    @media print {
      @page { margin: 10mm; }
      body.print-label > *:not(#printRoot), body.print-sheet > *:not(#printRoot) { display: none !important; }
      body.print-label #printRoot, body.print-sheet #printRoot { display: block !important; }
      #printRoot .qr-sticker { box-shadow: none; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
    .qr-head-icon { width: 44px; height: 44px; flex: 0 0 44px; display: grid; place-items: center; border-radius: 50%; background: #eaf2ff; color: #4154f1; font-size: 1.25rem; }
    .qr-sticker { display: flex; flex-direction: column; align-items: center; gap: .25rem; padding: .75rem; border: 1.5px dashed #b9c9f5; border-radius: .9rem; background: #fff; text-align: center; break-inside: avoid; }
    .qr-sticker-brand { color: #4154f1; font-size: .6rem; font-weight: 700; letter-spacing: .14em; }
    .qr-sticker img, .qr-sticker canvas { display: block; width: 100%; height: auto; max-width: 100%; }
    .qr-sticker-qr { width: 100%; }
    .qr-sticker-name { width: 100%; overflow: hidden; color: #012970; font-size: .85rem; font-weight: 700; line-height: 1.2; text-overflow: ellipsis; white-space: nowrap; }
    .qr-sticker-tag { color: #4154f1; font-family: monospace; font-size: .75rem; font-weight: 700; }
    .qr-sticker-meta { width: 100%; overflow: hidden; color: #6c757d; font-size: .65rem; text-overflow: ellipsis; white-space: nowrap; }
    .qr-sheet { display: grid; grid-template-columns: repeat(auto-fill, var(--sticker-w, 50mm)); gap: 4mm; justify-content: start; }
    .qr-sheet .qr-sticker { width: var(--sticker-w, 50mm); }
    #qrLabel { width: 260px; margin: 0 auto; }
    .asset-select { position: absolute; top: .6rem; right: .6rem; z-index: 2; display: none; width: 26px; height: 26px; margin: 0; cursor: pointer; }
    .asset-select input { position: absolute; opacity: 0; inset: 0; cursor: pointer; }
    .asset-select span { display: grid; place-items: center; width: 100%; height: 100%; border: 2px solid #b9c9f5; border-radius: .45rem; background: #fff; color: transparent; font-size: .95rem; transition: all .15s; }
    .asset-select input:checked + span { border-color: #4154f1; background: #4154f1; color: #fff; }
    .asset-select input:focus-visible + span { box-shadow: 0 0 0 .2rem rgba(65,84,241,.25); }
    #assetGrid.is-selecting .asset-select { display: block; }
    #assetGrid.is-selecting .asset-tile .card { cursor: pointer; }
    #assetGrid.is-selecting .asset-tile.is-selected .card { border-color: #4154f1 !important; box-shadow: 0 0 0 2px rgba(65,84,241,.25); }
    #assetGrid.is-selecting .asset-actions { pointer-events: none; opacity: .35; }
    .selection-bar { position: fixed; left: 50%; bottom: 1.25rem; z-index: 1040; display: none; align-items: center; gap: .75rem; padding: .6rem .75rem .6rem 1rem; border: 1px solid #e3e6ea; border-radius: 999px; background: #fff; box-shadow: 0 8px 28px rgba(1,41,112,.18); transform: translateX(-50%); max-width: calc(100vw - 1.5rem); flex-wrap: wrap; justify-content: center; }
    .selection-bar.is-open { display: flex; }
    .selection-count { color: #012970; font-weight: 700; white-space: nowrap; }
    .selection-link { padding: 0; border: 0; background: none; color: #4154f1; font-size: .85rem; font-weight: 600; }
    .selection-link:hover { text-decoration: underline; }
    .sticker-options { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.25rem; padding: .7rem .85rem; border: 1px solid #e3e6ea; border-radius: .7rem; background: #f6f9ff; }
    .sticker-preview { max-height: 46vh; margin-top: 1rem; padding: .25rem; overflow: auto; }
  </style>
</head>

<body>

<?php
  include __DIR__ . '/../includes/header.php';
  include __DIR__ . '/../includes/navbar.php';
?>

  <main id="main" class="main">

    <!-- Container Wrapper -->
    <div class="container-fluid">

      <div class="pagetitle d-flex justify-content-between align-items-center">
        <div>
        <h1>Inventory / Asset List</h1>
        <nav>
          <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li>
            <li class="breadcrumb-item active">Inventory</li>
          </ol>
        </nav>
        </div>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#assetModal" id="addAssetButton">
          <i class="bi bi-plus-lg me-1"></i> Add Asset
        </button>
      </div><!-- End Page Title -->

      <?php if ($flash): ?>
        <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
          <?= h($flash['message']) ?>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
      <?php endif; ?>

      <section class="section dashboard">
        <div class="row">

          <!-- Search Bar -->
          <div class="col-12 mb-3">
            <form class="search-form d-flex align-items-center" method="GET" action="pages/inventory.php">
              <div class="input-group">
                <input type="text" name="q" id="assetSearch" value="<?= h($search) ?>" class="form-control" placeholder="Search assets..." title="Enter search keyword" autocomplete="off">
                <button type="submit" class="btn btn-primary" title="Search">
                  <i class="bi bi-search"></i>
                </button>
              </div>
            </form>
          </div>

          <!-- Asset tiles -->
          <?php
            $assetRows = $assets->fetch_all(MYSQLI_ASSOC);
            $assetCategories = array_values(array_unique(array_column($assetRows, 'category')));
            $assetStatuses = array_values(array_unique(array_column($assetRows, 'status')));
          ?>
          <div class="col-12 mb-2">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
              <div class="d-flex flex-wrap gap-2" id="assetCategories">
                <button type="button" class="btn btn-sm btn-primary" data-cat="">All</button>
                <?php foreach ($assetCategories as $cat): ?>
                  <button type="button" class="btn btn-sm btn-outline-primary" data-cat="<?= h($cat) ?>"><?= h($cat) ?></button>
                <?php endforeach; ?>
              </div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                <select class="form-select form-select-sm" id="assetSort" style="width:auto" title="Sort by stock">
                  <option value="desc" selected>Stock: High to low</option>
                  <option value="asc">Stock: Low to high</option>
                  <option value="">Original order</option>
                </select>
                <select class="form-select form-select-sm" id="assetStockFilter" style="width:auto" title="Stock level">
                  <option value="">All stock levels</option>
                  <option value="in">In stock</option>
                  <option value="low">Low stock (1-3)</option>
                  <option value="out">Out of stock</option>
                </select>
                <select class="form-select form-select-sm" id="assetStatusFilter" style="width:auto">
                  <option value="">All statuses</option>
                  <?php foreach ($assetStatuses as $st): ?><option><?= h($st) ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-sm btn-outline-primary" id="selectMode"><i class="bi bi-qr-code me-1"></i>Select for QR</button>
                <span class="small text-muted text-nowrap"><span id="assetCount"><?= count($assetRows) ?></span> asset(s)</span>
              </div>
            </div>
          </div>

          <div class="col-12 mb-4">
            <div class="row g-3" id="assetGrid">
              <?php foreach ($assetRows as $asset): ?>
                <?php
                  $statusClass = $asset['status'] === 'Active' ? 'success' : ($asset['status'] === 'Retired' ? 'secondary' : 'warning text-dark');
                  $icon = ['furniture' => 'bi-bookshelf', 'fixtures' => 'bi-lightbulb', 'equipment' => 'bi-tools'][strtolower($asset['category'] ?? '')] ?? 'bi-box-seam';
                ?>
                <div class="col-12 col-md-6 col-xxl-4 asset-tile" data-cat="<?= h($asset['category']) ?>" data-status="<?= h($asset['status']) ?>" data-qty="<?= $asset['is_countable'] ? (int) $asset['quantity'] : '' ?>" data-stock="<?= $asset['is_countable'] ? ((int) $asset['quantity'] <= 0 ? 'out' : ((int) $asset['quantity'] <= 3 ? 'low' : 'in')) : '' ?>">
                  <div class="card h-100 mb-0 border <?= $asset['status'] === 'Retired' ? 'opacity-75' : '' ?>">
                    <label class="asset-select" title="Select for QR sticker"><input type="checkbox" class="asset-select-input" aria-label="Select <?= h($asset['asset_name']) ?>"><span><i class="bi bi-check-lg"></i></span></label>
                    <div class="card-body p-4 d-flex flex-column">
                      <div class="d-flex gap-3 mb-3">
                        <div class="rounded bg-light text-secondary d-flex align-items-center justify-content-center flex-shrink-0" style="width:76px;height:76px"><i class="bi <?= $icon ?>" style="font-size:2.2rem"></i></div>
                        <div class="flex-grow-1" style="min-width:0">
                          <div class="d-flex justify-content-between align-items-start gap-2">
                            <div class="fw-bold fs-5 text-truncate" title="<?= h($asset['asset_name']) ?>"><?= h($asset['asset_name']) ?></div>
                            <span class="badge bg-<?= $statusClass ?> flex-shrink-0"><?= h($asset['status']) ?></span>
                          </div>
                          <div class="small text-primary fw-semibold"><?= h($asset['asset_tag']) ?></div>
                          <div class="small text-muted"><?= h($asset['category']) ?><?php if ($asset['disposal_method']): ?> · <?= h($asset['disposal_method']) ?><?php endif; ?></div>
                        </div>
                      </div>
                      <div class="mb-3">
                        <span class="badge rounded-pill bg-primary-subtle text-primary border border-primary-subtle fw-semibold"><i class="bi bi-geo-alt-fill me-1"></i><?= h($asset['location']) ?></span>
                      </div>
                      <div class="d-flex gap-2 mb-3 align-items-stretch">
                      <?php if ($asset['is_countable']): ?>
                        <?php
                          $qty = (int) $asset['quantity'];
                          [$stockTone, $stockIcon, $stockLabel] = $qty <= 0 ? ['danger', 'bi-x-octagon-fill', 'OUT OF STOCK'] : ($qty <= 3 ? ['warning', 'bi-exclamation-triangle-fill', 'LOW STOCK'] : ['primary', 'bi-box-seam-fill', 'IN STOCK']);
                        ?>
                        <div class="rounded px-2 py-3 text-center <?= $stockTone === 'warning' ? 'bg-warning text-dark' : 'bg-' . $stockTone . ' text-white' ?> d-flex flex-column align-items-center justify-content-center flex-shrink-0" style="width:8rem" title="<?= h($stockLabel) ?>">
                          <div class="d-flex align-items-center justify-content-center gap-2">
                            <i class="bi <?= $stockIcon ?>" style="font-size:1.5rem;line-height:1"></i>
                            <span class="fw-bold lh-1" style="font-size:2.6rem"><?= $qty ?></span>
                          </div>
                          <div class="fw-bold mt-2" style="font-size:.8rem;letter-spacing:.04em"><?= h($stockLabel) ?></div>
                          <?php if ($qty > 0 && $qty <= 3): ?><div class="fw-semibold mt-1" style="font-size:.75rem">Restock soon</div><?php endif; ?>
                        </div>
                      <?php endif; ?>
                      <div class="border rounded p-3 flex-grow-1" style="min-width:0">
                        <div class="d-flex align-items-center gap-2 mb-2">
                          <span class="rounded-circle bg-primary text-white d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:28px;height:28px"><i class="bi bi-person-fill"></i></span>
                          <div class="lh-sm" style="min-width:0">
                            <div class="text-muted" style="font-size:.7rem">CUSTODIAN</div>
                            <div class="fw-semibold text-truncate"><?= h($asset['custodian'] ?? 'Unassigned') ?></div>
                          </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 mb-2">
                          <span class="rounded-circle bg-success text-white d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:28px;height:28px"><i class="bi bi-person-check-fill"></i></span>
                          <div class="lh-sm" style="min-width:0">
                            <div class="text-muted" style="font-size:.7rem">APPROVER</div>
                            <div class="fw-semibold text-truncate"><?= h($asset['approver'] ?? 'Unassigned') ?></div>
                          </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                          <span class="rounded-circle bg-info text-white d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:28px;height:28px"><i class="bi bi-truck"></i></span>
                          <div class="lh-sm" style="min-width:0">
                            <div class="text-muted" style="font-size:.7rem">DELIVERY PERSONNEL</div>
                            <div class="fw-semibold text-truncate"><?= h($asset['delivery_personnel'] ?? 'Unassigned') ?></div>
                          </div>
                        </div>
                      </div>
                      </div>
                      <div class="row g-2 mb-3">
                        <div class="col-6">
                          <div class="rounded bg-light border p-3 h-100">
                            <div class="text-muted" style="font-size:.7rem"><i class="bi bi-cash me-1"></i>COST</div>
                            <div class="fw-semibold"><?= $asset['acquisition_cost'] !== null ? '₱' . number_format((float) $asset['acquisition_cost'], 2) : '—' ?></div>
                          </div>
                        </div>
                        <div class="col-6">
                          <div class="rounded bg-light border p-3 h-100">
                            <div class="text-muted" style="font-size:.7rem"><i class="bi bi-calendar3 me-1"></i>ACQUIRED</div>
                            <div class="fw-semibold"><?= h($asset['date_acquired'] ?? '—') ?></div>
                          </div>
                        </div>
                      </div>
                      <div class="asset-actions">
                        <?php if ($asset['status'] !== 'Retired' && can_access('procurement')): ?>
                          <button type="button" class="asset-action asset-action-buy request-purchase-button" title="Request purchase" aria-label="Request purchase for <?= h($asset['asset_name']) ?>" data-name="<?= h($asset['asset_name']) ?>" data-bs-toggle="modal" data-bs-target="#purchaseModal"><i class="bi bi-cart-plus"></i><span>Buy</span></button>
                        <?php endif; ?>
                        <div class="asset-action-tools">
                        <button type="button" class="asset-action history-button" title="Custodian history" data-id="<?= (int) $asset['id'] ?>" data-tag="<?= h($asset['asset_tag']) ?>" data-name="<?= h($asset['asset_name']) ?>" data-bs-toggle="modal" data-bs-target="#historyModal"><i class="bi bi-clock-history"></i></button>
                        <button type="button" class="asset-action qr-button" title="QR label" data-token="<?= h($asset['qr_token']) ?>" data-tag="<?= h($asset['asset_tag']) ?>" data-name="<?= h($asset['asset_name']) ?>" data-category="<?= h($asset['category']) ?>" data-location="<?= h($asset['location']) ?>" data-status="<?= h($asset['status']) ?>" data-bs-toggle="modal" data-bs-target="#qrModal"><i class="bi bi-qr-code"></i></button>
                        <button type="button" class="asset-action edit-asset-button" title="Edit"
                          data-id="<?= (int) $asset['id'] ?>" data-tag="<?= h($asset['asset_tag']) ?>"
                          data-name="<?= h($asset['asset_name']) ?>" data-category="<?= h($asset['category']) ?>"
                          data-acquired="<?= h($asset['date_acquired'] ?? '') ?>" data-cost="<?= h($asset['acquisition_cost'] ?? '') ?>"
                          data-countable="<?= (int) $asset['is_countable'] ?>" data-quantity="<?= h($asset['quantity'] ?? '') ?>"
                          data-location-id="<?= (int) $asset['location_id'] ?>" data-status="<?= h($asset['status']) ?>"
                          data-disposal="<?= h($asset['disposal_method'] ?? '') ?>" data-custodian="<?= h($asset['custodian'] ?? '') ?>" data-custodian-id="<?= (int) $asset['custodian_id'] ?: '' ?>" data-approver-id="<?= (int) $asset['approver_id'] ?: '' ?>" data-delivery-id="<?= (int) $asset['delivery_personnel_id'] ?: '' ?>"
                          data-bs-toggle="modal" data-bs-target="#assetModal"><i class="bi bi-pencil-square"></i></button>
                        <form method="post" class="m-0" data-dialog-title="Delete this asset?" data-dialog-message="<?= h($asset['asset_name']) ?> and its schedules will be permanently removed." data-dialog-icon="bi-trash3 text-danger" data-dialog-confirm="Delete" data-dialog-style="btn-danger">
                          <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                          <input type="hidden" name="id" value="<?= (int) $asset['id'] ?>">
                          <button class="asset-action asset-action-delete" name="action" value="delete" title="Delete"><i class="bi bi-trash"></i></button>
                        </form>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
            <div id="assetEmpty" class="text-center text-muted py-5" <?= $assetRows ? 'hidden' : '' ?>><i class="bi bi-box-seam d-block fs-2"></i><?= $assetRows ? 'No assets match your search.' : 'No assets found. Add an asset or update your search.' ?></div>
          </div>

        </div><!-- End Row -->
      </section>

      <div class="modal fade" id="assetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
          <div class="modal-content border-0 shadow">
            <form method="post" action="pages/inventory.php" class="d-flex flex-column overflow-hidden">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="id" id="assetId">
              <input type="hidden" name="action" id="assetAction" value="save">
              <div class="modal-header">
                <div class="d-flex align-items-center gap-3">
                  <span class="rounded-circle bg-primary-subtle text-primary d-inline-flex align-items-center justify-content-center" style="width:44px;height:44px"><i class="bi bi-box-seam fs-5"></i></span>
                  <div class="lh-sm">
                    <h5 class="modal-title" id="assetModalTitle">Add Asset</h5>
                  </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
              </div>
              <div class="modal-body bg-light p-3">

                <div class="bg-white border rounded p-3 mb-3">
                  <div class="fw-semibold text-primary mb-3"><i class="bi bi-info-circle me-2"></i>Basic information</div>
                  <div class="row g-3">
                    <div class="col-md-5"><label class="form-label" for="assetTag">Asset tag</label>
                      <div class="input-group"><span class="input-group-text"><i class="bi bi-upc-scan"></i></span><input class="form-control" id="assetTag" name="asset_tag" maxlength="40" required></div>
                    </div>
                    <div class="col-md-7"><label class="form-label" for="assetName">Asset name</label><input class="form-control" id="assetName" name="asset_name" maxlength="180" placeholder="e.g. Teacher's table" required></div>
                    <div class="col-md-5"><label class="form-label" for="assetCategory">Category</label><select class="form-select" id="assetCategory" name="category" required><option value="">Select category</option><?php foreach (ASSET_CATEGORIES as $categoryOption): ?><option><?= h($categoryOption) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-7 d-flex align-items-end">
                      <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="assetCountable" name="is_countable" value="1">
                        <label class="form-check-label" for="assetCountable">Countable item <span class="text-muted small">(tracked by quantity)</span></label>
                      </div>
                    </div>
                    <div class="col-12 d-none" id="quantityGroup">
                      <label class="form-label" for="assetQuantity">Quantity in stock</label>
                      <input type="number" class="form-control" id="assetQuantity" name="quantity" min="0" max="1000000" step="1">
                    </div>
                  </div>
                </div>

                <div class="bg-white border rounded p-3 mb-3">
                  <div class="fw-semibold text-success mb-3"><i class="bi bi-cash-coin me-2"></i>Acquisition</div>
                  <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="assetAcquired">Date acquired</label><input type="date" class="form-control" id="assetAcquired" name="date_acquired" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-6"><label class="form-label" for="assetCost">Acquisition cost</label>
                      <div class="input-group"><span class="input-group-text">₱</span><input type="number" class="form-control" id="assetCost" name="acquisition_cost" min="0" step="0.01" placeholder="0.00"></div>
                    </div>
                  </div>
                </div>

                <div class="bg-white border rounded p-3 mb-3">
                  <div class="fw-semibold text-info-emphasis mb-3"><i class="bi bi-geo-alt me-2"></i>Location</div>
                  <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="assetDepartment">Department</label>
                      <div class="input-group">
                        <select class="form-select" id="assetDepartment" required><option value="">Select department</option><?php foreach ($departments as $department): ?><option><?= h($department) ?></option><?php endforeach; ?></select>
                        <?php if ($isAdmin): ?><a class="btn btn-outline-secondary" title="Manage locations" href="pages/locations.php"><i class="bi bi-plus-lg"></i></a><?php endif; ?>
                      </div>
                    </div>
                    <div class="col-md-6"><label class="form-label" for="assetLocation">Building / Room</label><select class="form-select" id="assetLocation" name="location_id" required><option value="">Select department first</option></select></div>
                  </div>
                </div>

                <div class="bg-white border rounded p-3">
                  <div class="fw-semibold text-warning-emphasis mb-3"><i class="bi bi-people me-2"></i>Status &amp; responsibility</div>
                  <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="assetStatus">Status</label><select class="form-select" id="assetStatus" name="status"><option>Active</option><option>Under Maintenance</option><option>For Replacement</option><option>Retired</option></select></div>
                    <div class="col-md-6 d-none" id="disposalGroup"><label class="form-label" for="assetDisposal">Disposal method</label><select class="form-select" id="assetDisposal" name="disposal_method"><option value="">Select method</option><?php foreach (DISPOSAL_METHODS as $method): ?><option><?= h($method) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-6"><label class="form-label" for="assetCustodianSelect">Custodian</label>
                      <select class="form-select" id="assetCustodianSelect" name="custodian_id"><option value="">— None —</option><?php foreach ($custodianNames as $uid => $uname): ?><option value="<?= (int) $uid ?>"><?= h($uname) ?></option><?php endforeach; ?></select>
                    </div>
                    <div class="col-md-6"><label class="form-label" for="assetApproverSelect">Approver</label>
                      <select class="form-select" id="assetApproverSelect" name="approver_id"><option value="">— None —</option><?php foreach ($approverNames as $uid => $uname): ?><option value="<?= (int) $uid ?>"><?= h($uname) ?></option><?php endforeach; ?></select>
                    </div>
                    <div class="col-md-6"><label class="form-label" for="assetDeliverySelect">Delivery personnel</label>
                      <select class="form-select" id="assetDeliverySelect" name="delivery_personnel_id"><option value="">— Unassigned —</option><?php foreach ($deliveryOptions as $uid => $uname): ?><option value="<?= (int) $uid ?>"><?= h($uname) ?></option><?php endforeach; ?></select>
                    </div>
                  </div>
                </div>

              </div>
              <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save Asset</button></div>
            </form>
          </div>
        </div>
      </div>

      <div class="modal fade" id="qrModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <div class="modal-header border-0 pb-0">
              <div class="d-flex align-items-center gap-3">
                <div class="qr-head-icon"><i class="bi bi-qr-code"></i></div>
                <div><h5 class="modal-title mb-0">QR label</h5></div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div id="qrLabel" class="qr-sticker">
                <div class="qr-sticker-brand">PMQTS</div>
                <div id="qrCode" class="qr-sticker-qr"></div>
                <div class="qr-sticker-name" id="qrName"></div>
                <div class="qr-sticker-tag" id="qrTag"></div>
                <div class="qr-sticker-meta" id="qrLocation"></div>
              </div>
            </div>
            <div class="modal-footer border-0 pt-0 justify-content-center">
              <button type="button" class="btn btn-primary" id="qrPrint"><i class="bi bi-printer me-1"></i> Print</button>
              <button type="button" class="btn btn-outline-primary" id="qrDownload"><i class="bi bi-download me-1"></i> Download</button>
              <a class="btn btn-light border" id="qrOpen" href="#" target="_blank"><i class="bi bi-box-arrow-up-right me-1"></i> Open</a>
            </div>
          </div>
        </div>
      </div>

      <div class="modal fade" id="stickerModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
          <div class="modal-content">
            <div class="modal-header border-0 pb-0">
              <div class="d-flex align-items-center gap-3">
                <div class="qr-head-icon"><i class="bi bi-upc-scan"></i></div>
                <div><h5 class="modal-title mb-0">QR stickers</h5><div class="small text-muted"><span id="stickerCount">0</span> selected</div></div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="sticker-options">
                <div class="d-flex align-items-center gap-2"><label class="form-label mb-0 fw-semibold" for="stickerSize">Size</label>
                  <select class="form-select form-select-sm" id="stickerSize" style="width:auto"><option value="35mm">Small</option><option value="50mm" selected>Medium</option><option value="65mm">Large</option></select></div>
                <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="stickerLocation" checked><label class="form-check-label" for="stickerLocation">Show location</label></div>
              </div>
              <div class="sticker-preview"><div class="qr-sheet" id="stickerSheet"></div></div>
            </div>
            <div class="modal-footer border-0 pt-0">
              <span class="small text-muted me-auto"><i class="bi bi-info-circle me-1"></i>Choose “Save as PDF” in the print window.</span>
              <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
              <button type="button" class="btn btn-primary" id="stickerPrint"><i class="bi bi-file-earmark-pdf me-1"></i> Print / Save PDF</button>
            </div>
          </div>
        </div>
      </div>

      <div class="selection-bar" id="selectionBar" role="region" aria-label="Selection">
        <span class="selection-count"><span id="selectionCount">0</span> selected</span>
        <button type="button" class="selection-link" id="selectAllVisible">Select all</button>
        <button type="button" class="selection-link" id="clearSelection">Clear</button>
        <button type="button" class="btn btn-primary btn-sm rounded-pill" id="makeStickers" disabled data-bs-toggle="modal" data-bs-target="#stickerModal"><i class="bi bi-qr-code me-1"></i> QR stickers</button>
        <button type="button" class="btn btn-light btn-sm border rounded-pill" id="exitSelection">Done</button>
      </div>

      <div id="printRoot"></div>

      <div class="modal fade" id="purchaseModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <form action="pages/procurement.php" method="post">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="item_selection" id="purchaseItemValue">
              <div class="modal-header"><h5 class="modal-title"><i class="bi bi-cart-plus me-2 text-success"></i>Request purchase</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
              <div class="modal-body">
                <div class="mb-3"><label class="form-label fw-semibold">Item</label><div class="form-control bg-light" id="purchaseItemName"></div></div>
                <div class="row g-3">
                  <div class="col-sm-5"><label class="form-label fw-semibold" for="purchaseQty">Quantity</label><input type="number" class="form-control" id="purchaseQty" name="quantity" min="1" max="1000000" step="1" value="1" required></div>
                  <div class="col-sm-7"><label class="form-label fw-semibold" for="purchaseReason">Reason</label><select class="form-select" id="purchaseReason" name="source_trigger"><option value="Out of stock">Out of stock</option><option value="Low Stock Alert">Low stock</option><option value="Replacement">Replacement</option></select></div>
                  <div class="col-12"><label class="form-label fw-semibold" for="purchaseEstimate">Estimated total <span class="text-muted fw-normal">(optional)</span></label><div class="input-group"><span class="input-group-text">₱</span><input type="number" class="form-control" id="purchaseEstimate" name="estimated_cost" step="0.01" min="0" max="9999999999.99" placeholder="0.00"></div></div>
                </div>
              </div>
              <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="action" value="save_request" class="btn btn-success"><i class="bi bi-plus-lg me-1"></i>Create request</button></div>
            </form>
          </div>
        </div>
      </div>

      <div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
          <div class="modal-content">
            <div class="modal-header border-0 pb-0">
              <div class="d-flex align-items-center gap-3">
                <div class="hist-head-icon"><i class="bi bi-clock-history"></i></div>
                <div><h5 class="modal-title mb-0">Custodian history</h5><div class="small text-muted"><span id="historyName"></span> <span class="hist-tag" id="historyTag"></span></div></div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body"><div class="hist-list" id="historyRows"></div></div>
          </div>
        </div>
      </div>

    </div><!-- End Container -->

  </main><!-- End #main -->

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

  <!-- Vendor JS Files -->
  <script src="assets/vendor/apexcharts/apexcharts.min.js"></script>
  <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
  <script src="assets/vendor/chart.js/chart.umd.js"></script>
  <script src="assets/vendor/echarts/echarts.min.js"></script>
  <script src="assets/vendor/quill/quill.min.js"></script>
  <script src="assets/vendor/simple-datatables/simple-datatables.js"></script>
  <script src="assets/vendor/tinymce/tinymce.min.js"></script>
  <script src="assets/vendor/php-email-form/validate.js"></script>

  <script>
    (() => {
      const input = document.getElementById('assetSearch');
      const tiles = [...document.querySelectorAll('.asset-tile')];
      const count = document.getElementById('assetCount');
      const empty = document.getElementById('assetEmpty');
      const statusSelect = document.getElementById('assetStatusFilter');
      const stockSelect = document.getElementById('assetStockFilter');
      const sortSelect = document.getElementById('assetSort');
      const grid = document.getElementById('assetGrid');
      tiles.forEach((tile, i) => { tile.dataset.order = i; });
      const sortTiles = () => {
        const dir = sortSelect.value;
        const qty = (tile) => (tile.dataset.qty === '' ? null : Number(tile.dataset.qty));
        [...tiles].sort((a, b) => {
          if (dir) {
            const qa = qty(a); const qb = qty(b);
            if (qa === null && qb !== null) return 1;
            if (qb === null && qa !== null) return -1;
            if (qa !== qb) return dir === 'asc' ? qa - qb : qb - qa;
          }
          return a.dataset.order - b.dataset.order;
        }).forEach((tile) => grid.appendChild(tile));
      };
      const chips = [...document.querySelectorAll('#assetCategories button')];
      let cat = '';

      const filter = () => {
        const terms = input.value.toLowerCase().split(/\s+/).filter(Boolean);
        let shown = 0;
        tiles.forEach((tile) => {
          const text = tile.textContent.toLowerCase();
          const match = terms.every((term) => text.includes(term))
            && (!cat || tile.dataset.cat === cat)
            && (!statusSelect.value || tile.dataset.status === statusSelect.value)
            && (!stockSelect.value || tile.dataset.stock === stockSelect.value);
          tile.hidden = !match;
          if (match) shown++;
        });
        count.textContent = shown;
        empty.hidden = shown > 0 || !tiles.length;
      };
      chips.forEach((chip) => chip.addEventListener('click', () => {
        cat = chip.dataset.cat;
        chips.forEach((c) => {
          const active = c === chip;
          c.classList.toggle('btn-primary', active);
          c.classList.toggle('btn-outline-primary', !active);
        });
        filter();
      }));
      statusSelect.addEventListener('change', filter);
      stockSelect.addEventListener('change', filter);
      sortSelect.addEventListener('change', sortTiles);
      input.addEventListener('input', filter);
      input.form.addEventListener('submit', (event) => {
        if (tiles.length) event.preventDefault();
      });
      sortTiles();
      filter();
    })();
  </script>

  <script>
    (() => {
      const $ = (id) => document.getElementById(id);
      const locations = <?= json_encode($locations) ?>;
      const currentUserId = <?= (int) $_SESSION['user_id'] ?>;
      const custodianIds = <?= json_encode((object) $custodianNames) ?>;

      const fillLocations = (department, selectedId) => {
        const select = $('assetLocation');
        select.innerHTML = '';
        const first = new Option(department ? 'Select building / room' : 'Select department first', '');
        select.add(first);
        locations.filter((l) => l.department === department).forEach((l) => {
          const room = String(l.room_number).trim();
          const roomLabel = /^\d+$/.test(room) ? `Room ${room}` : room;
          select.add(new Option(`${l.building} — ${roomLabel}`, l.id, false, String(l.id) === String(selectedId)));
        });
      };
      const syncDisposal = () => $('disposalGroup').classList.toggle('d-none', $('assetStatus').value !== 'Retired');
      const syncCountable = () => {
        const on = $('assetCountable').checked;
        $('quantityGroup').classList.toggle('d-none', !on);
        $('assetQuantity').required = on;
        if (!on) $('assetQuantity').value = '';
      };
      $('assetCountable').addEventListener('change', syncCountable);
      const setLocation = (locationId) => {
        const match = locations.find((l) => String(l.id) === String(locationId));
        $('assetDepartment').value = match ? match.department : '';
        fillLocations(match ? match.department : '', locationId);
      };

      $('assetDepartment').addEventListener('change', () => fillLocations($('assetDepartment').value, ''));
      $('assetStatus').addEventListener('change', syncDisposal);

      const reset = () => {
        $('assetModalTitle').textContent = 'Add Asset';
        $('assetAction').value = 'save';
        $('assetId').value = '';
        ['assetName', 'assetCategory', 'assetAcquired', 'assetCost', 'assetDisposal'].forEach((id) => { $(id).value = ''; });
        const tag = $('assetTag');
        tag.value = <?= json_encode($nextAssetTag) ?>;
        tag.readOnly = true;
        $('assetStatus').value = 'Active';
        $('assetCountable').checked = false;
        syncCountable();
        setLocation('');
        syncDisposal();
        $('assetCustodianSelect').value = currentUserId in custodianIds ? String(currentUserId) : '';
        $('assetApproverSelect').value = '';
        $('assetDeliverySelect').value = '';
      };
      $('addAssetButton').addEventListener('click', reset);
      document.querySelectorAll('.edit-asset-button').forEach((button) => {
        button.addEventListener('click', () => {
          const d = button.dataset;
          $('assetModalTitle').textContent = 'Edit Asset';
          $('assetAction').value = 'update';
          $('assetId').value = d.id;
          $('assetTag').readOnly = false;
          $('assetTag').value = d.tag;
          $('assetName').value = d.name;
          $('assetCategory').value = d.category;
          $('assetAcquired').value = d.acquired;
          $('assetCost').value = d.cost;
          $('assetCountable').checked = d.countable === '1';
          $('assetQuantity').value = d.quantity;
          syncCountable();
          $('assetQuantity').value = d.countable === '1' ? d.quantity : '';
          $('assetStatus').value = d.status;
          $('assetDisposal').value = d.disposal;
          setLocation(d.locationId);
          syncDisposal();
          $('assetCustodianSelect').value = d.custodianId;
          $('assetApproverSelect').value = d.approverId;
          $('assetDeliverySelect').value = d.deliveryId;
        });
      });

      const formatDate = (value) => {
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
      };
      const spanLabel = (from, to) => {
        const days = Math.floor(((to ? new Date(String(to).replace(' ', 'T')) : new Date()) - new Date(String(from).replace(' ', 'T'))) / 86400000);
        if (Number.isNaN(days) || days < 0) return '';
        if (days < 1) return 'Less than a day';
        return days + (days === 1 ? ' day' : ' days');
      };
      const histEl = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
      };
      document.querySelectorAll('.history-button').forEach((button) => {
        button.addEventListener('click', async () => {
          $('historyName').textContent = button.dataset.name;
          $('historyTag').textContent = button.dataset.tag;
          const list = $('historyRows');
          list.replaceChildren(histEl('div', 'hist-empty', 'Loading…'));
          let rows = [];
          try {
            const response = await fetch(`pages/inventory.php?history=${encodeURIComponent(button.dataset.id)}`);
            rows = await response.json();
          } catch (error) {
            list.replaceChildren(histEl('div', 'hist-empty', 'Could not load the history.'));
            return;
          }
          if (!rows.length) {
            list.replaceChildren(histEl('div', 'hist-empty', 'No custodian recorded.'));
            return;
          }
          list.replaceChildren(...rows.map((r) => {
            const current = !r.released_at;
            const card = histEl('div', 'hist-card' + (current ? ' is-current' : ''));
            const avatar = histEl('div', 'hist-avatar');
            avatar.append(histEl('i', 'bi ' + (current ? 'bi-person-check-fill' : 'bi-person-fill')));
            const info = histEl('div', 'hist-info');
            const top = histEl('div', 'hist-name', r.custodian_name);
            if (current) top.append(histEl('span', 'hist-badge', 'Current'));
            const dates = histEl('div', 'hist-dates');
            dates.append(histEl('i', 'bi bi-calendar3'), document.createTextNode(formatDate(r.assigned_at) + ' → ' + (current ? 'Present' : formatDate(r.released_at))));
            info.append(top, dates);
            const span = spanLabel(r.assigned_at, r.released_at);
            if (span) info.append(histEl('div', 'hist-span', span));
            card.append(avatar, info);
            return card;
          }));
        });
      });
    })();
  </script>

  <!-- Template Main JS File -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" referrerpolicy="no-referrer"></script>
  <script>
    (() => {
      const modal = document.getElementById('qrModal');
      const code = document.getElementById('qrCode');
      const open = document.getElementById('qrOpen');
      const printRoot = document.getElementById('printRoot');
      document.body.appendChild(printRoot);
      let currentTag = '';
      const assetUrl = (token) => {
        const url = new URL('pages/asset.php', document.baseURI);
        url.searchParams.set('token', token);
        return url.toString();
      };
      // Renders a QR off-screen and returns it as an image data URL.
      const qrDataUrl = (text) => {
        const holder = document.createElement('div');
        new QRCode(holder, { text, width: 320, height: 320, colorDark: '#102a43', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
        const canvas = holder.querySelector('canvas');
        return canvas ? canvas.toDataURL('image/png') : (holder.querySelector('img') ? holder.querySelector('img').src : '');
      };
      const printNode = (mode, node) => {
        printRoot.replaceChildren(node);
        document.body.classList.add(mode);
        const cleanup = () => { document.body.classList.remove(mode); printRoot.replaceChildren(); window.removeEventListener('afterprint', cleanup); };
        window.addEventListener('afterprint', cleanup);
        window.print();
      };
      document.querySelectorAll('.qr-button').forEach((button) => {
        button.addEventListener('click', () => {
          const { token, tag, name, location, status } = button.dataset;
          currentTag = tag;
          document.getElementById('qrName').textContent = name;
          document.getElementById('qrName').title = name;
          document.getElementById('qrTag').textContent = tag;
          document.getElementById('qrLocation').textContent = `${location} · ${status}`;
          open.href = assetUrl(token);
          code.replaceChildren();
          if (typeof QRCode === 'undefined') {
            code.innerHTML = '<span class="text-danger small">QR library could not be loaded. Check your internet connection.</span>';
            return;
          }
          new QRCode(code, { text: assetUrl(token), width: 320, height: 320, colorDark: '#102a43', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
        });
      });
      document.getElementById('qrPrint').addEventListener('click', () => {
        const label = document.getElementById('qrLabel').cloneNode(true);
        label.removeAttribute('id');
        label.querySelectorAll('canvas').forEach((canvas) => {
          const img = document.createElement('img');
          img.src = canvas.toDataURL('image/png');
          canvas.replaceWith(img);
        });
        label.querySelectorAll('img + img').forEach((extra) => extra.remove());
        label.style.width = '70mm';
        printNode('print-label', label);
      });
      document.getElementById('qrDownload').addEventListener('click', () => {
        const canvas = code.querySelector('canvas');
        const dataUrl = canvas ? canvas.toDataURL('image/png') : code.querySelector('img')?.src;
        if (!dataUrl) return;
        const link = document.createElement('a');
        link.href = dataUrl;
        link.download = `PMQTS-${currentTag}.png`;
        link.click();
      });

      // Multi-select QR stickers
      const grid = document.getElementById('assetGrid');
      const bar = document.getElementById('selectionBar');
      const selectToggle = document.getElementById('selectMode');
      const makeButton = document.getElementById('makeStickers');
      const sheet = document.getElementById('stickerSheet');
      const tiles = () => [...grid.querySelectorAll('.asset-tile')];
      const selectedTiles = () => tiles().filter((tile) => tile.querySelector('.asset-select-input').checked);
      const refreshSelection = () => {
        const chosen = selectedTiles();
        document.getElementById('selectionCount').textContent = chosen.length;
        makeButton.disabled = chosen.length === 0;
        tiles().forEach((tile) => tile.classList.toggle('is-selected', tile.querySelector('.asset-select-input').checked));
      };
      const setSelecting = (on) => {
        grid.classList.toggle('is-selecting', on);
        bar.classList.toggle('is-open', on);
        selectToggle.classList.toggle('active', on);
        if (!on) tiles().forEach((tile) => { tile.querySelector('.asset-select-input').checked = false; });
        refreshSelection();
      };
      selectToggle.addEventListener('click', () => setSelecting(!grid.classList.contains('is-selecting')));
      document.getElementById('exitSelection').addEventListener('click', () => setSelecting(false));
      document.getElementById('clearSelection').addEventListener('click', () => { tiles().forEach((tile) => { tile.querySelector('.asset-select-input').checked = false; }); refreshSelection(); });
      document.getElementById('selectAllVisible').addEventListener('click', () => { tiles().filter((tile) => !tile.hidden).forEach((tile) => { tile.querySelector('.asset-select-input').checked = true; }); refreshSelection(); });
      grid.addEventListener('change', (event) => { if (event.target.classList.contains('asset-select-input')) refreshSelection(); });
      grid.addEventListener('click', (event) => {
        if (!grid.classList.contains('is-selecting') || event.target.closest('.asset-select')) return;
        const tile = event.target.closest('.asset-tile');
        if (!tile) return;
        const box = tile.querySelector('.asset-select-input');
        box.checked = !box.checked;
        refreshSelection();
      });

      const buildSheet = () => {
        const chosen = selectedTiles();
        document.getElementById('stickerCount').textContent = chosen.length;
        sheet.style.setProperty('--sticker-w', document.getElementById('stickerSize').value);
        sheet.replaceChildren();
        if (typeof QRCode === 'undefined') {
          sheet.innerHTML = '<span class="text-danger small">QR library could not be loaded. Check your internet connection.</span>';
          return;
        }
        const showLocation = document.getElementById('stickerLocation').checked;
        chosen.forEach((tile) => {
          const { token, tag, name, location } = tile.querySelector('.qr-button').dataset;
          const sticker = document.createElement('div');
          sticker.className = 'qr-sticker';
          const add = (className, text) => { const node = document.createElement('div'); node.className = className; node.textContent = text; sticker.appendChild(node); return node; };
          add('qr-sticker-brand', 'PMQTS');
          const qr = document.createElement('div');
          qr.className = 'qr-sticker-qr';
          const img = document.createElement('img');
          img.alt = `QR code for ${tag}`;
          img.src = qrDataUrl(assetUrl(token));
          qr.appendChild(img);
          sticker.appendChild(qr);
          add('qr-sticker-name', name).title = name;
          add('qr-sticker-tag', tag);
          if (showLocation) add('qr-sticker-meta', location);
          sheet.appendChild(sticker);
        });
      };
      document.getElementById('stickerModal').addEventListener('show.bs.modal', buildSheet);
      document.getElementById('stickerSize').addEventListener('change', buildSheet);
      document.getElementById('stickerLocation').addEventListener('change', buildSheet);
      document.getElementById('stickerPrint').addEventListener('click', () => {
        const copy = sheet.cloneNode(true);
        copy.removeAttribute('id');
        printNode('print-sheet', copy);
      });
    })();
  </script>
  <script src="assets/js/app-dialogs.js"></script>
  <script>
    document.getElementById('purchaseModal').addEventListener('show.bs.modal', (event) => {
      const name = event.relatedTarget ? event.relatedTarget.dataset.name : '';
      document.getElementById('purchaseItemName').textContent = name;
      document.getElementById('purchaseItemValue').value = 'inventory:' + name;
      document.getElementById('purchaseQty').value = 1;
      document.getElementById('purchaseReason').value = 'Out of stock';
      document.getElementById('purchaseEstimate').value = '';
    });
  </script>
  <script src="assets/js/main.js"></script>
  <script src="assets/js/table-sort.js"></script>

</body>

</html>