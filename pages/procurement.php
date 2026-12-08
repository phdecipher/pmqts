<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('procurement');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gemini-search.php';
require_once __DIR__ . '/../config/supplier-cache.php';
require_once __DIR__ . '/../config/notifications.php';

$flash = take_flash();
$requestFormError = $_SESSION['purchase_request_error'] ?? null;
$requestFormValues = $_SESSION['purchase_request_values'] ?? [];
unset($_SESSION['purchase_request_error'], $_SESSION['purchase_request_values']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }

  $action = $_POST['action'] ?? '';
  $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

  try {
    if ($action === 'save_request') {
      $selection = $_POST['item_selection'] ?? null;
      if ($selection === null) {
        $itemName = is_string($_POST['item_name'] ?? null) ? trim($_POST['item_name']) : '';
      } elseif ($selection === 'custom') {
        $itemName = is_string($_POST['custom_item_name'] ?? null) ? trim($_POST['custom_item_name']) : '';
      } elseif (is_string($selection) && str_starts_with($selection, 'inventory:')) {
        $selectedName = substr($selection, strlen('inventory:'));
        $itemStatement = $conn->prepare("SELECT asset_name FROM tbl_inventory WHERE asset_name = ? AND status <> 'Retired' LIMIT 1");
        $itemStatement->bind_param('s', $selectedName);
        $itemStatement->execute();
        $item = $itemStatement->get_result()->fetch_assoc();
        if (!$item) {
          throw new InvalidArgumentException('That inventory item is no longer available. Choose another item or enter a new one.');
        }
        $itemName = $item['asset_name'];
      } else {
        throw new InvalidArgumentException('Select an inventory item or choose to enter a new item.');
      }
      $sourceInput = $_POST['source_trigger'] ?? 'Out of stock';
      $source = is_string($sourceInput) ? $sourceInput : '';
      if ($source === 'Manual') {
        $source = 'Out of stock';
      }
      $quantityInput = $_POST['quantity'] ?? '1';
      $quantity = filter_var($quantityInput, FILTER_VALIDATE_INT);
      $costValue = $_POST['estimated_cost'] ?? '';
      $costInput = is_string($costValue) ? trim($costValue) : '';
      $cost = $costInput === '' ? '0.00' : $costInput;

      if ($itemName === '' || mb_strlen($itemName) > 180) {
        throw new InvalidArgumentException('Enter an item name of at most 180 characters.');
      }
      if ($quantity === false || $quantity < 1 || $quantity > 1000000) {
        throw new InvalidArgumentException('Enter a whole-number quantity between 1 and 1,000,000.');
      }
      if (!in_array($source, ['Out of stock', 'Low Stock Alert', 'Replacement'], true)) {
        throw new InvalidArgumentException('Choose a valid reason for the request.');
      }
      if (!is_string($costValue) || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $cost)) {
        throw new InvalidArgumentException('Enter a valid non-negative estimated total with up to two decimal places.');
      }

      $prNumber = 'PR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
      $statement = $conn->prepare('INSERT INTO tbl_procurement (pr_number, item_name, quantity, source_trigger, estimated_cost) VALUES (?, ?, ?, ?, ?)');
      $statement->bind_param('ssiss', $prNumber, $itemName, $quantity, $source, $cost);
      $statement->execute();
      set_flash("Purchase request $prNumber saved. Select Look for suppliers to search for offers.");
    } elseif (in_array($action, ['approve', 'reject'], true) && $id) {
      $conn->begin_transaction();
        $statement = $conn->prepare('SELECT item_name, quantity, requisition_id, status FROM tbl_procurement WHERE id = ? FOR UPDATE');
      $statement->bind_param('i', $id);
      $statement->execute();
      $request = $statement->get_result()->fetch_assoc();

      if (!$request || $request['status'] !== 'Pending Approval') {
        throw new DomainException('This request no longer has a pending action.');
      }

      if ($action === 'approve') {
        $status = 'Approved';
                $statement = $conn->prepare("UPDATE tbl_procurement SET status = ? WHERE id = ? AND status = 'Pending Approval'");
        $statement->bind_param('si', $status, $id);
        $statement->execute();

        $assetName = $request['item_name'];
        $category = 'Procured Item';
        if ($request['requisition_id']) {
          $reqStatement = $conn->prepare('SELECT category FROM tbl_requisition_lines WHERE requisition_id = ? AND item_name = ?');
          $reqStatement->bind_param('is', $request['requisition_id'], $assetName);
          $reqStatement->execute();
          $category = $reqStatement->get_result()->fetch_assoc()['category'] ?? $category;
        }
        $location = 'Storage Room';
        $inventoryStatus = 'Active';
        $units = max(1, (int) $request['quantity']);
        // Countable items are restocked on their existing record instead of creating one row per unit.
        $countable = $conn->prepare("UPDATE tbl_inventory SET quantity = COALESCE(quantity, 0) + ? WHERE asset_name = ? AND is_countable = 1 AND status = 'Active' ORDER BY id LIMIT 1");
        $countable->bind_param('is', $units, $assetName);
        $countable->execute();
        $restocked = $countable->affected_rows > 0;
        $statement = $conn->prepare('INSERT INTO tbl_inventory (asset_tag, asset_name, category, location, status) VALUES (?, ?, ?, ?, ?)');
        for ($unit = 0; !$restocked && $unit < $units; $unit++) {
          $assetTag = 'AST-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
          $statement->bind_param('sssss', $assetTag, $assetName, $category, $location, $inventoryStatus);
          $statement->execute();
        }
        if ($request['requisition_id']) {
          $statement = $conn->prepare("UPDATE tbl_requisitions SET status = 'Pending Custodian' WHERE id = ? AND status = 'Awaiting Procurement' AND NOT EXISTS (SELECT 1 FROM tbl_procurement p WHERE p.requisition_id = ? AND p.status = 'Pending Approval')");
          $statement->bind_param('ii', $request['requisition_id'], $request['requisition_id']);
          $statement->execute();
          $reqInfo = $conn->query('SELECT requester_id, req_number FROM tbl_requisitions WHERE id = ' . (int) $request['requisition_id'])->fetch_assoc();
          if ($reqInfo) {
            notify_user($conn, (int) $reqInfo['requester_id'], 'Purchase request approved', "The purchase request for {$reqInfo['req_number']} was approved and stock was restocked.", 'pages/requisitions.php?id=' . (int) $request['requisition_id'], 'bi-cart-check');
          }
        }
        set_flash('Request approved and the item was added to inventory.');
      } else {
        $status = 'Rejected';
        $statement = $conn->prepare("UPDATE tbl_procurement SET status = ? WHERE id = ? AND status = 'Pending Approval'");
        $statement->bind_param('si', $status, $id);
        $statement->execute();
        if ($request['requisition_id']) {
          $statement = $conn->prepare("UPDATE tbl_requisitions SET status = 'Rejected', review_note = 'Procurement request was rejected.' WHERE id = ? AND status = 'Awaiting Procurement'");
          $statement->bind_param('i', $request['requisition_id']);
          $statement->execute();
          $reqInfo = $conn->query('SELECT requester_id, req_number FROM tbl_requisitions WHERE id = ' . (int) $request['requisition_id'])->fetch_assoc();
          if ($reqInfo) {
            notify_user($conn, (int) $reqInfo['requester_id'], 'Requisition rejected', "The purchase request for {$reqInfo['req_number']} was rejected, so the requisition was rejected.", 'pages/requisitions.php?id=' . (int) $request['requisition_id'], 'bi-x-circle');
          }
        }
        set_flash('Request rejected.');
      }

      $conn->commit();
    } else {
      throw new InvalidArgumentException('Invalid procurement action.');
    }
  } catch (Throwable $exception) {
    if ($conn->errno || $conn->thread_id) {
      try {
        $conn->rollback();
      } catch (Throwable $rollbackException) {
        // There may be no active transaction for form-validation errors.
      }
    }
    if (!($exception instanceof InvalidArgumentException || $exception instanceof DomainException)) {
      error_log('Procurement operation failed: ' . $exception->getMessage());
    }
    $message = $exception instanceof InvalidArgumentException || $exception instanceof DomainException
      ? $exception->getMessage()
      : 'The request could not be completed. Check the database schema and try again.';
    if ($action === 'save_request') {
      $_SESSION['purchase_request_error'] = $message;
      $_SESSION['purchase_request_values'] = [
        'item_name' => is_string($_POST['item_name'] ?? null) ? $_POST['item_name'] : '',
        'item_selection' => is_string($_POST['item_selection'] ?? null) ? $_POST['item_selection'] : '',
        'custom_item_name' => is_string($_POST['custom_item_name'] ?? null) ? $_POST['custom_item_name'] : '',
        'quantity' => is_string($_POST['quantity'] ?? null) ? $_POST['quantity'] : '1',
        'source_trigger' => ($_POST['source_trigger'] ?? '') === 'Manual'
          ? 'Out of stock'
          : (is_string($_POST['source_trigger'] ?? null) ? $_POST['source_trigger'] : 'Out of stock'),
        'estimated_cost' => is_string($_POST['estimated_cost'] ?? null) ? $_POST['estimated_cost'] : '',
      ];
    } else {
      set_flash($message, 'danger');
    }
  }

  header('Location: ' . APP_BASE_URL . '/pages/procurement.php');
  exit();
}

$inventory_items = $conn->query("SELECT i.asset_name, SUM(CASE WHEN i.status = 'Active' THEN " . AVAILABLE_EXPR . " ELSE 0 END) AS available
  FROM tbl_inventory i WHERE i.status <> 'Retired' GROUP BY i.asset_name ORDER BY i.asset_name")->fetch_all(MYSQLI_ASSOC);
$selectedItem = $requestFormValues['item_selection'] ?? '';
$customItemName = $requestFormValues['custom_item_name'] ?? '';
if ($selectedItem === '' && ($requestFormValues['item_name'] ?? '') !== '') {
  $selectedItem = 'custom';
  $customItemName = $requestFormValues['item_name'];
}
$selectedItemExists = false;
foreach ($inventory_items as $inventoryItem) {
  if ($selectedItem === 'inventory:' . $inventoryItem['asset_name']) {
    $selectedItemExists = true;
    break;
  }
}
$requests = $conn->query('SELECT p.id, p.pr_number, p.item_name, p.quantity, p.source_trigger, p.estimated_cost, p.status, EXISTS (SELECT 1 FROM tbl_procurement_quotations q WHERE q.procurement_id = p.id AND q.selected_at IS NOT NULL) AS has_selected_offer FROM tbl_procurement p ORDER BY p.id DESC')->fetch_all(MYSQLI_ASSOC);
$supplierEstimates = [];
$supplierEstimateError = null;
try {
  $supplierEstimates = load_supplier_estimates($conn, array_column($requests, 'item_name'));
} catch (Throwable $exception) {
  error_log('Could not load supplier estimates: ' . $exception->getMessage());
  $supplierEstimateError = 'Supplier-based estimates could not be loaded. Stored estimates are shown instead.';
}
$csrfToken = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= APP_BASE_URL ?>/">
  <title>Procurement - PMQTS</title>

  <!-- Favicons & Fonts -->
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.gstatic.com" rel="preconnect">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,300i,400,400i,600,600i,700,700i|Nunito:300,300i,400,400i,600,600i,700,700i|Poppins:300,300i,400,400i,500,500i,600,600i,700,700i" rel="stylesheet">

  <!-- Vendor CSS Files -->
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <link href="assets/css/supplier-search.css?v=<?= filemtime(__DIR__ . '/../assets/css/supplier-search.css') ?>" rel="stylesheet">
  <link href="assets/css/procurement.css?v=<?= filemtime(__DIR__ . '/../assets/css/procurement.css') ?>" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
</head>

<body>

<?php
  include __DIR__ . '/../includes/header.php';
  include __DIR__ . '/../includes/navbar.php';
?>

  <main id="main" class="main procurement-page">

    <div class="pagetitle d-flex justify-content-between align-items-center">
      <div>
        <h1>Procurement Management</h1>
        <nav>
          <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li>
            <li class="breadcrumb-item active">Procurement</li>
          </ol>
        </nav>
      </div>
      <button type="button" class="btn procurement-new-request" data-bs-toggle="modal" data-bs-target="#newRequestModal">
        <i class="bi bi-plus-lg" aria-hidden="true"></i> New Request
      </button>
    </div><!-- End Page Title -->

    <?php if ($flash): ?>
      <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>

    <section class="section dashboard mt-3">
      <div class="card procurement-info">
        <div class="card-body">
          <div class="procurement-info-icon" aria-hidden="true"><i class="bi bi-shop-window"></i></div>
          <div>
            <h2>Find and compare suppliers</h2>
            <p>Search from a purchase request.</p>
            <p class="procurement-disclosure"><i class="bi bi-info-circle" aria-hidden="true"></i>Search sends the item and quantity to Google and may incur API charges. Saved findings are shared by item and must be verified.</p>
          </div>
        </div>
      </div>
      <div class="card procurement-requests">
        <div class="card-body">
          <div class="procurement-section-heading">
            <div class="procurement-section-icon" aria-hidden="true"><i class="bi bi-clipboard2-check"></i></div>
            <div><h2>Purchase requests <span class="procurement-count"><?= count($requests) ?></span></h2></div>
          </div>
          <p class="procurement-estimate-note"><i class="bi bi-info-circle" aria-hidden="true"></i>When available, estimates use the average saved peso price × quantity unless an offer is selected. Stored estimates are unchanged.</p>
          <?php if ($supplierEstimateError !== null): ?><div class="alert alert-warning" role="alert"><?= h($supplierEstimateError) ?></div><?php endif; ?>
          <?php include __DIR__ . '/../includes/supplier-search-progress.php'; ?>
          <div class="procurement-search-backdrop" aria-hidden="true"></div>
          <div class="table-responsive">
            <table class="table align-middle mb-0 procurement-table" data-paginate data-pagination-label="Purchase requests pages">
              <thead>
                <tr>
                  <th>PR No.</th>
                  <th>Item Name</th>
                  <th>Source</th>
                  <th>Est. Cost</th>
                  <th>Status</th>
                  <th class="text-end" data-no-sort>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php if ($requests): ?>
                  <?php foreach ($requests as $row): ?>
                    <?php
                      $estimate = null;
                      try {
                        $estimate = purchase_request_supplier_estimate($row, $supplierEstimates[bin2hex(supplier_cache_item_key($row['item_name']))] ?? []);
                      } catch (RuntimeException | InvalidArgumentException $exception) {
                        error_log('Could not calculate supplier estimate for purchase request ' . (int) $row['id'] . ': ' . $exception->getMessage());
                        $estimate = ['error' => true];
                      }
                    ?>
                    <tr>
                      <td class="fw-bold"><?php echo htmlspecialchars($row['pr_number']); ?></td>
                      <td><?php echo htmlspecialchars($row['item_name']); ?><?php if ((int) $row['quantity'] > 1): ?> <span class="text-muted">× <?= (int) $row['quantity'] ?></span><?php endif; ?></td>
                      <td>
                        <span class="procurement-source">
                          <?php echo h($row['source_trigger'] === 'Manual' ? 'Out of stock' : $row['source_trigger']); ?>
                        </span>
                      </td>
                      <td class="procurement-cost">
                        <?php if (isset($estimate['error'])): ?>
                          ₱<?= number_format((float) $row['estimated_cost'], 2) ?><span class="text-danger" title="Supplier estimate unavailable" aria-label="Supplier estimate unavailable"> <i class="bi bi-exclamation-circle" aria-hidden="true"></i></span>
                        <?php elseif ($estimate !== null): ?>
                          ₱<?= number_format($estimate['total'], 2) ?>
                        <?php else: ?>
                          ₱<?= number_format((float) $row['estimated_cost'], 2) ?>
                        <?php endif; ?>
                      </td>
                      <td>
                        <span class="procurement-status <?php
                          if($row['status'] == 'Approved') echo 'procurement-status-approved';
                          elseif($row['status'] == 'Rejected') echo 'procurement-status-rejected';
                          else echo 'procurement-status-pending';
                        ?>">
                          <?php echo htmlspecialchars($row['status']); ?>
                        </span>
                      </td>
                      <td class="text-end">
                        <div class="procurement-row-actions">
                        <a class="btn procurement-suppliers" href="pages/procurement-quotes.php?id=<?= (int) $row['id'] ?>"><i class="bi bi-shop" aria-hidden="true"></i> Suppliers</a>
                        <?php if ($row['status'] == 'Pending Approval'): ?>
                          <details class="procurement-action-menu">
                            <summary class="btn procurement-actions-button" aria-label="Actions for <?= h($row['pr_number']) ?>"><i class="bi bi-three-dots" aria-hidden="true"></i><span>Actions</span><i class="bi bi-chevron-down procurement-action-chevron" aria-hidden="true"></i></summary>
                            <div class="procurement-action-list">
                              <form method="post" action="pages/procurement-search.php" class="gemini-search-form">
                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                <button type="submit" class="procurement-action-option"><i class="bi bi-search" aria-hidden="true"></i> Look for suppliers</button>
                              </form>
                              <div class="procurement-action-divider"></div>
                              <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button type="submit" class="procurement-action-option procurement-action-approve" name="action" value="approve"><i class="bi bi-check-circle" aria-hidden="true"></i> Approve</button></form>
                              <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button type="submit" class="procurement-action-option procurement-action-reject" name="action" value="reject"><i class="bi bi-x-circle" aria-hidden="true"></i> Reject</button></form>
                              <p class="procurement-action-note">Approval adds items to inventory.</p>
                            </div>
                          </details>
                        <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                      <div>No purchase requests found. Create one to start comparing supplier offers.</div>
                      <button type="button" class="btn btn-sm btn-outline-primary mt-2" data-bs-toggle="modal" data-bs-target="#newRequestModal">Create a purchase request</button>
                    </td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

        </div>
      </div>
    </section>

    <div class="modal fade" id="newRequestModal" tabindex="-1" aria-labelledby="newRequestTitle" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content new-request-modal">
          <form action="pages/procurement.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <div class="modal-header">
              <div class="new-request-heading">
                <span class="new-request-heading-icon" aria-hidden="true"><i class="bi bi-clipboard2-plus"></i></span>
                <div><h2 class="modal-title h5" id="newRequestTitle">New purchase request</h2></div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <?php if ($requestFormError): ?><div class="alert alert-danger" role="alert"><?= h($requestFormError) ?></div><?php endif; ?>
              <div class="new-request-panel">
                <div class="mb-3">
                  <label class="form-label fw-semibold" for="purchaseItem">Item</label>
                  <div class="purchase-item-search" id="purchaseItemSearch" hidden>
                    <div class="purchase-item-control">
                      <i class="bi bi-search" aria-hidden="true"></i>
                      <input type="text" id="purchaseItemFilter" class="form-control" placeholder="Search or select an item" autocomplete="off" role="combobox" aria-label="Item" aria-autocomplete="list" aria-expanded="false" aria-controls="purchaseItemOptions" aria-required="true">
                      <button type="button" class="purchase-item-toggle" aria-label="Show item options" aria-controls="purchaseItemOptions" aria-expanded="false" tabindex="-1"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                    </div>
                    <div class="purchase-item-options" id="purchaseItemOptions" role="listbox" aria-label="Item options" hidden></div>
                    <div class="visually-hidden" id="purchaseItemSearchStatus" role="status"></div>
                  </div>
                  <select id="purchaseItem" name="item_selection" class="form-select" required>
                    <option value="">Select an item</option>
                    <?php if ($selectedItem !== '' && $selectedItem !== 'custom' && !$selectedItemExists): ?>
                      <option value="<?= h($selectedItem) ?>" selected>Previously selected item (no longer available)</option>
                    <?php endif; ?>
                    <?php if ($inventory_items): ?>
                      <optgroup label="Inventory" id="purchaseInventoryOptions">
                        <?php foreach ($inventory_items as $inventoryItem): ?>
                          <?php $itemValue = 'inventory:' . $inventoryItem['asset_name']; ?>
                          <option value="<?= h($itemValue) ?>" data-available="<?= (int) $inventoryItem['available'] ?>" <?= $selectedItem === $itemValue ? 'selected' : '' ?>><?= h($inventoryItem['asset_name']) ?> (<?= (int) $inventoryItem['available'] ?> available)</option>
                        <?php endforeach; ?>
                      </optgroup>
                    <?php endif; ?>
                    <option value="custom" <?= $selectedItem === 'custom' ? 'selected' : '' ?>>Enter a new item</option>
                  </select>
                  <div id="customPurchaseItemGroup" class="mt-2">
                    <label class="form-label" for="customPurchaseItem">New item name</label>
                    <input type="text" id="customPurchaseItem" name="custom_item_name" class="form-control" placeholder="e.g. Stand fan" maxlength="180" value="<?= h($customItemName) ?>">
                  </div>
                </div>

                <div class="row g-3">
                  <div class="col-sm-5">
                    <label class="form-label fw-semibold" for="purchaseQuantity">Quantity</label>
                    <input type="number" id="purchaseQuantity" name="quantity" class="form-control" min="1" max="1000000" step="1" required value="<?= h($requestFormValues['quantity'] ?? '1') ?>">
                  </div>
                  <div class="col-sm-7">
                    <label class="form-label fw-semibold" for="purchaseSource">Reason for request</label>
                    <select id="purchaseSource" name="source_trigger" class="form-select">
                      <option value="Out of stock" <?= ($requestFormValues['source_trigger'] ?? 'Out of stock') === 'Out of stock' ? 'selected' : '' ?>>Out of stock</option>
                      <option value="Low Stock Alert" <?= ($requestFormValues['source_trigger'] ?? '') === 'Low Stock Alert' ? 'selected' : '' ?>>Low stock</option>
                      <option value="Replacement" <?= ($requestFormValues['source_trigger'] ?? '') === 'Replacement' ? 'selected' : '' ?>>Replacement</option>
                    </select>
                  </div>
                </div>
              </div>

              <div class="new-request-panel">
                <h3 class="new-request-panel-title"><i class="bi bi-wallet2" aria-hidden="true"></i> Budget</h3>
                <label class="form-label fw-semibold" for="purchaseCost">Estimated total cost <span class="text-muted fw-normal">(optional)</span></label>
                <div class="input-group"><span class="input-group-text">₱</span><input type="number" id="purchaseCost" step="0.01" min="0" max="9999999999.99" name="estimated_cost" class="form-control" placeholder="0.00" aria-describedby="purchaseCostHelp" value="<?= h($requestFormValues['estimated_cost'] ?? '') ?>"></div>
                <div class="form-text" id="purchaseCostHelp">Blank = ₱0.00; a selected offer updates the estimate.</div>
              </div>
              <div class="new-request-reminder"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Approval adds items to inventory immediately.</span></div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn new-request-cancel" data-bs-dismiss="modal">Cancel</button>
              <button type="submit" name="action" value="save_request" class="btn new-request-submit"><i class="bi bi-plus-lg" aria-hidden="true"></i> Create request</button>
            </div>
          </form>
        </div>
      </div>
    </div><!-- End Modal -->

  </main>

  <script src="assets/vendor/tinymce/tinymce.min.js"></script>
  <script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
  <script src="assets/js/main.js"></script>
  <script src="assets/js/table-sort.js?v=<?= filemtime(__DIR__ . '/../assets/js/table-sort.js') ?>"></script>
  <script src="assets/js/table-pagination.js?v=<?= filemtime(__DIR__ . '/../assets/js/table-pagination.js') ?>"></script>
  <script src="assets/js/supplier-search-progress.js?v=<?= filemtime(__DIR__ . '/../assets/js/supplier-search-progress.js') ?>"></script>
  <script src="assets/js/procurement-actions.js?v=<?= filemtime(__DIR__ . '/../assets/js/procurement-actions.js') ?>"></script>
  <script src="assets/js/purchase-item-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/purchase-item-search.js') ?>"></script>
  <script>
    const newRequestModal = document.getElementById('newRequestModal');
    const purchaseItem = document.getElementById('purchaseItem');
    const customPurchaseItem = document.getElementById('customPurchaseItem');
    const customPurchaseItemGroup = document.getElementById('customPurchaseItemGroup');
    const syncPurchaseItem = () => {
      const isCustom = purchaseItem.value === 'custom';
      customPurchaseItemGroup.classList.toggle('d-none', !isCustom);
      customPurchaseItem.required = isCustom;
    };
    purchaseItem.addEventListener('change', syncPurchaseItem);
    syncPurchaseItem();
    newRequestModal.addEventListener('shown.bs.modal', () => {
      (document.getElementById('purchaseItemSearch').hidden ? purchaseItem : document.getElementById('purchaseItemFilter')).focus();
    });
    <?php if ($requestFormError): ?>
    bootstrap.Modal.getOrCreateInstance(newRequestModal).show();
    <?php endif; ?>
  </script>

</body>
</html>