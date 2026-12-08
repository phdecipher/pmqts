<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('assigned_assets');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gate-pass.php';
gate_pass_ensure_schema($conn);

$userId = (int) $_SESSION['user_id'];
$statement = $conn->prepare('SELECT id, asset_tag, asset_name, category, is_countable, quantity, status, location
  FROM tbl_inventory WHERE delivery_personnel_id = ? ORDER BY asset_name, asset_tag');
$statement->bind_param('i', $userId);
$statement->execute();
$assets = $statement->get_result()->fetch_all(MYSQLI_ASSOC);

$statement = $conn->prepare("SELECT ri.inventory_id, ri.quantity, ri.fulfilled_at, r.req_number, r.job_order_number, r.status,
    r.use_location, r.borrow_from, r.borrow_until, r.is_offsite, u.full_name AS requester, g.status AS gate_status,
    rp.report_type, rp.quantity AS reported_quantity
  FROM tbl_requisition_items ri
  INNER JOIN tbl_inventory i ON i.id = ri.inventory_id
  INNER JOIN tbl_requisitions r ON r.id = ri.requisition_id
  INNER JOIN tbl_users u ON u.id = r.requester_id
  LEFT JOIN tbl_gate_passes g ON g.requisition_id = r.id
  LEFT JOIN tbl_requisition_reports rp ON rp.requisition_id = ri.requisition_id AND rp.inventory_id = ri.inventory_id
  WHERE i.delivery_personnel_id = ? AND r.status IN ('Ready for Fulfillment', 'Fulfilled')
  ORDER BY r.borrow_from, r.id");
$statement->bind_param('i', $userId);
$statement->execute();
$assignments = [];
foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
  $assignments[(int) $row['inventory_id']][] = $row;
}
$formatPeriod = static fn($value) => $value ? date('M j, Y g:i A', strtotime((string) $value)) : 'Not set';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <base href="<?= h(APP_BASE_URL) ?>/">
  <title>My Assigned Items - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:400,600,700|Nunito:400,600,700|Poppins:400,500,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .assigned-card { height: 100%; margin-bottom: 0; border-left: 4px solid #4154f1; }
    .assigned-card .card-body { padding: 1.25rem; }
    .assigned-title { color: #012970; font-size: 1.05rem; font-weight: 700; overflow-wrap: anywhere; }
    .assigned-loan { padding: .8rem; border: 1px solid #e3eaf5; border-radius: .65rem; background: #f8faff; }
    .assigned-label { color: #65748b; font-size: .73rem; font-weight: 700; text-transform: uppercase; }
    .assigned-value { overflow-wrap: anywhere; font-size: .88rem; }
  </style>
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main">
  <div class="container-fluid">
    <div class="pagetitle">
      <h1>My Assigned Items</h1>
      <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">My Assigned Items</li></ol></nav>
    </div>
    <?php if (!$assets): ?>
      <div class="card"><div class="card-body text-center text-muted py-5"><i class="bi bi-box-seam d-block fs-1 mb-2"></i>No items are assigned to you yet.</div></div>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($assets as $asset): ?>
          <?php $loans = $assignments[(int) $asset['id']] ?? []; ?>
          <?php
            $inventoryLocation = $asset['location'];
            foreach ($loans as $loan) {
              if ((int) $asset['is_countable'] !== 1 && $loan['fulfilled_at'] !== null && (int) $loan['is_offsite'] === 1 && $loan['gate_status'] !== 'Out') {
                $inventoryLocation = $loan['gate_status'] === 'Returned' ? 'Back on campus; return pending' : ($loan['gate_status'] === null ? 'Handed to requester; gate pass pending' : 'Handed to requester; awaiting gate exit');
              }
            }
          ?>
          <div class="col-xl-6">
            <div class="card assigned-card">
              <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                  <div><h2 class="assigned-title mb-1"><?= h($asset['asset_name']) ?></h2><div class="small text-muted font-monospace"><?= h($asset['asset_tag']) ?></div></div>
                  <span class="badge bg-light text-dark border"><?= h($asset['status']) ?></span>
                </div>
                <div class="small text-muted mb-3"><?= h($asset['category']) ?> · <?= (int) $asset['is_countable'] === 1 ? number_format((int) $asset['quantity']) . ' units on hand' : 'Individual asset' ?> · Location: <?= h($inventoryLocation) ?></div>
                <?php if (!$loans): ?>
                  <div class="text-muted small">No current reservations or loans.</div>
                <?php else: ?>
                  <div class="d-grid gap-2">
                    <?php foreach ($loans as $loan): ?>
                      <?php
                        $delivered = $loan['fulfilled_at'] !== null;
                        if (!$delivered) {
                          $loanLabel = 'Awaiting delivery';
                          $loanClass = 'bg-primary';
                        } elseif ((int) $loan['is_offsite'] === 1 && $loan['gate_status'] !== 'Out') {
                          $loanLabel = $loan['gate_status'] === 'Returned' ? 'Back on campus; return pending' : ($loan['gate_status'] === null ? 'Gate pass pending' : 'Awaiting gate exit');
                          $loanClass = 'bg-warning text-dark';
                        } else {
                          $loanLabel = 'On loan';
                          $loanClass = 'bg-success';
                        }
                      ?>
                      <div class="assigned-loan">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                          <div><strong><?= h($loan['req_number']) ?></strong><div class="small text-muted"><?= h($loan['job_order_number']) ?> · <?= number_format((int) $loan['quantity']) ?> unit(s)</div></div>
                          <span class="badge <?= $loanClass ?>"><?= h($loanLabel) ?></span>
                        </div>
                        <?php if ($loan['report_type']): ?><div class="small text-danger mb-2"><?= h($loan['report_type']) ?> reported for <?= number_format((int) $loan['reported_quantity']) ?> unit(s)</div><?php endif; ?>
                        <div class="row g-2">
                          <div class="col-sm-6"><div class="assigned-label">Requester</div><div class="assigned-value"><?= h($loan['requester']) ?></div></div>
                          <div class="col-sm-6"><div class="assigned-label"><?= $delivered && (int) $loan['is_offsite'] !== 1 ? 'Deployed to' : 'Destination' ?></div><div class="assigned-value"><?= h($loan['use_location']) ?></div></div>
                          <div class="col-sm-6"><div class="assigned-label">From</div><div class="assigned-value"><?= h($formatPeriod($loan['borrow_from'])) ?></div></div>
                          <div class="col-sm-6"><div class="assigned-label">Until</div><div class="assigned-value"><?= h($formatPeriod($loan['borrow_until'])) ?></div></div>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                  <a class="btn btn-outline-primary btn-sm mt-3" href="pages/job-orders.php"><i class="bi bi-file-earmark-text me-1"></i>Open job orders</a>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/vendor/tinymce/tinymce.min.js"></script>
<script src="assets/js/main.js"></script>
</body>
</html>
