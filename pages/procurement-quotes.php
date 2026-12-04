<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('procurement');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gemini-search.php';
require_once __DIR__ . '/../config/supplier-cache.php';

$id = (int) filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
if ($id < 1) {
  http_response_code(404);
  exit('Purchase request not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }
  try {
    $conn->begin_transaction();
    $statement = $conn->prepare('SELECT id, quantity, status FROM tbl_procurement WHERE id = ? FOR UPDATE');
    $statement->bind_param('i', $id);
    $statement->execute();
    $request = $statement->get_result()->fetch_assoc();
    if (!$request || $request['status'] !== 'Pending Approval') {
      throw new DomainException('Offers can only be changed while the purchase request is pending approval.');
    }

    $action = $_POST['action'] ?? '';
    $userId = (int) $_SESSION['user_id'];
    if ($action === 'select') {
      $quoteId = (int) filter_var($_POST['quote_id'] ?? 0, FILTER_VALIDATE_INT);
      $statement = $conn->prepare('SELECT id, unit_price FROM tbl_procurement_quotations WHERE id = ? AND procurement_id = ?');
      $statement->bind_param('ii', $quoteId, $id);
      $statement->execute();
      $quote = $statement->get_result()->fetch_assoc();
      if (!$quote) {
        throw new DomainException('Supplier offer not found for this purchase request.');
      }
      $statement = $conn->prepare('UPDATE tbl_procurement_quotations SET selected_by = NULL, selected_at = NULL WHERE procurement_id = ? AND selected_at IS NOT NULL');
      $statement->bind_param('i', $id);
      $statement->execute();
      $statement = $conn->prepare('UPDATE tbl_procurement_quotations SET selected_by = ?, selected_at = NOW() WHERE id = ? AND procurement_id = ?');
      $statement->bind_param('iii', $userId, $quoteId, $id);
      $statement->execute();
      $statement = $conn->prepare('UPDATE tbl_procurement SET estimated_cost = ? * quantity WHERE id = ?');
      $statement->bind_param('si', $quote['unit_price'], $id);
      $statement->execute();
      set_flash('Supplier offer selected. The estimated total was updated; the purchase request still requires approval.');
    } else {
      throw new InvalidArgumentException('Invalid supplier comparison action.');
    }
    $conn->commit();
  } catch (Throwable $exception) {
    $conn->rollback();
    if (!($exception instanceof InvalidArgumentException || $exception instanceof DomainException)) {
      error_log('Supplier comparison failed: ' . $exception->getMessage());
    }
    set_flash($exception instanceof InvalidArgumentException || $exception instanceof DomainException
      ? $exception->getMessage() : 'The supplier offer could not be selected.', 'danger');
  }
  header('Location: ' . APP_BASE_URL . '/pages/procurement-quotes.php?id=' . $id);
  exit();
}

$statement = $conn->prepare('SELECT p.*, r.req_number FROM tbl_procurement p LEFT JOIN tbl_requisitions r ON r.id = p.requisition_id WHERE p.id = ?');
$statement->bind_param('i', $id);
$statement->execute();
$request = $statement->get_result()->fetch_assoc();
if (!$request) {
  http_response_code(404);
  exit('Purchase request not found.');
}
$statement = $conn->prepare('SELECT q.*, u.full_name AS creator, s.full_name AS selector, q.unit_price * ? AS total_price FROM tbl_procurement_quotations q LEFT JOIN tbl_users u ON u.id = q.created_by LEFT JOIN tbl_users s ON s.id = q.selected_by WHERE q.procurement_id = ? ORDER BY q.unit_price, q.id');
$statement->bind_param('ii', $request['quantity'], $id);
$statement->execute();
$quotes = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$selected = array_filter($quotes, fn($quote) => $quote['selected_at'] !== null);
$cachedFindings = [];
$cacheError = null;
try {
  $cachedFindings = load_supplier_findings($conn, (string) $request['item_name']);
} catch (Throwable $exception) {
  error_log('Could not load supplier findings: ' . $exception->getMessage());
  $cacheError = 'Saved supplier findings could not be loaded. Contact an administrator.';
}
$flash = take_flash();
$csrfToken = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <base href="<?= APP_BASE_URL ?>/">
  <link href="assets/img/favicon.png" rel="icon">
  <title>Supplier comparison - <?= h($request['pr_number']) ?> - PMQTS</title>
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <link href="assets/css/supplier-search.css?v=<?= filemtime(__DIR__ . '/../assets/css/supplier-search.css') ?>" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main supplier-comparison">
  <div class="pagetitle">
    <h1>Supplier comparison</h1>
    <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/procurement.php">Procurement</a></li><li class="breadcrumb-item active"><?= h($request['pr_number']) ?></li></ol></nav>
  </div>
  <?php if ($flash): ?><div class="alert alert-<?= h($flash['type']) ?>" role="alert"><?= h($flash['message']) ?></div><?php endif; ?>
  <div class="card comparison-summary"><div class="card-body">
    <div class="comparison-summary-main">
      <div class="comparison-summary-item">
        <div class="comparison-icon comparison-icon-primary" aria-hidden="true"><i class="bi bi-box-seam"></i></div>
        <div>
          <div class="comparison-eyebrow">Purchase request</div>
          <h2 class="comparison-item-name"><?= h($request['item_name']) ?></h2>
          <div class="comparison-meta">
            <span><i class="bi bi-hash" aria-hidden="true"></i><?= h($request['pr_number']) ?></span>
            <span><i class="bi bi-box" aria-hidden="true"></i>Qty <?= (int) $request['quantity'] ?></span>
            <span class="comparison-status"><?= h($request['status']) ?></span>
            <?php if ($request['req_number']): ?><span>Requisition <?= h($request['req_number']) ?></span><?php endif; ?>
          </div>
        </div>
      </div>
      <?php if ($selected): ?><a class="btn comparison-print" href="pages/procurement-quotation.php?id=<?= $id ?>" target="_blank" rel="noopener"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print comparison</a><?php endif; ?>
    </div>
    <div class="comparison-notices">
      <span><i class="bi bi-shield-check" aria-hidden="true"></i>Verify prices and availability with suppliers.</span>
      <?php if ($selected): ?><span><i class="bi bi-file-earmark-text" aria-hidden="true"></i>The printed comparison is internal, not an official quotation.</span><?php endif; ?>
    </div>
  </div></div>
  <section class="card comparison-section" aria-labelledby="savedFindingsHeading"><div class="card-body">
    <div class="comparison-section-header">
      <div class="comparison-heading">
        <div class="comparison-icon" aria-hidden="true"><i class="bi bi-bookmark-star"></i></div>
        <div><h2 id="savedFindingsHeading">Saved supplier findings <?php if ($cacheError === null): ?><span class="comparison-count"><?= count($cachedFindings) ?></span><?php endif; ?></h2><p>Saved for this item · Lowest peso prices first</p></div>
      </div>
      <div class="comparison-findings-actions">
        <?php if ($cachedFindings && $cacheError === null): ?>
          <label for="savedSupplierFilter" class="visually-hidden">Search saved supplier findings</label>
          <div class="supplier-offers-filter"><i class="bi bi-search" aria-hidden="true"></i><input id="savedSupplierFilter" type="search" placeholder="Search suppliers or products" autocomplete="off"></div>
        <?php endif; ?>
        <?php if ($request['status'] === 'Pending Approval'): ?>
          <form method="post" action="pages/procurement-search.php" class="gemini-search-form">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <button class="btn btn-primary supplier-search-action" type="submit"><span class="supplier-search-action-icon" aria-hidden="true"><i class="bi bi-shop-window"></i><i class="bi bi-stars supplier-search-action-spark"></i></span><span>Look for suppliers</span></button>
            <?php include __DIR__ . '/../includes/supplier-search-progress.php'; ?>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($request['status'] === 'Pending Approval'): ?><p class="comparison-search-notice"><i class="bi bi-info-circle" aria-hidden="true"></i>Search sends the item and quantity to Google; API charges may apply.</p><?php endif; ?>
    <?php if ($cacheError !== null): ?><div class="alert alert-danger" role="alert"><?= h($cacheError) ?></div>
    <?php elseif (!$cachedFindings): ?><div class="comparison-empty"><i class="bi bi-bookmark" aria-hidden="true"></i><span>No saved findings yet.</span></div>
    <?php else: ?>
      <div class="supplier-card-grid" data-paginate data-filter="savedSupplierFilter" data-page-size-label="Items per page" data-pagination-label="Saved supplier findings pages"><?php foreach ($cachedFindings as $finding): ?><?php include __DIR__ . '/../includes/saved-supplier-card.php'; ?><?php endforeach; ?></div>
    <?php endif; ?>
  </div></section>
  <section class="card comparison-section" aria-labelledby="supplierOffersHeading"><div class="card-body">
    <div class="comparison-section-header">
      <div class="comparison-heading">
        <div class="comparison-icon" aria-hidden="true"><i class="bi bi-table"></i></div>
        <div><h2 id="supplierOffersHeading">Supplier offers <?php if ($cacheError === null): ?><span class="comparison-count"><?= count($cachedFindings) + count($quotes) ?></span><?php endif; ?></h2><p>Search findings cannot be selected as offers.</p></div>
      </div>
      <label for="supplierOffersFilter" class="visually-hidden">Filter supplier offers</label>
      <div class="supplier-offers-filter"><i class="bi bi-search" aria-hidden="true"></i><input id="supplierOffersFilter" type="search" placeholder="Filter suppliers or products" autocomplete="off"></div>
    </div>
    <?php if ($quotes && $request['status'] === 'Pending Approval'): ?><p class="comparison-offer-note"><i class="bi bi-info-circle" aria-hidden="true"></i>Selecting a recorded offer updates the estimate, not the approval.</p><?php endif; ?>
    <div class="table-responsive supplier-offers-wrapper"><table class="table align-middle supplier-offers-table" id="supplierOffersTable" data-paginate data-filter="supplierOffersFilter" data-filter-columns="first" data-pagination-label="Supplier offers pages">
      <thead><tr><th scope="col" aria-sort="none"><button type="button" class="supplier-sort" data-sort="text">Supplier <span aria-hidden="true">↕</span></button></th><th scope="col" aria-sort="none"><button type="button" class="supplier-sort" data-sort="number">Unit price <span aria-hidden="true">↕</span></button></th><th scope="col" aria-sort="none"><button type="button" class="supplier-sort" data-sort="number">Estimated total <span aria-hidden="true">↕</span></button></th><th scope="col">Source / notes</th><th scope="col">Review</th></tr></thead>
      <tbody>
      <?php foreach ($cachedFindings as $finding): ?>
        <?php $supplier = $finding['supplier']; $sourceUrl = supplier_source_url($supplier['source_url']); $pesoPrice = supplier_php_price($supplier['unit_price'] ?? null); ?>
        <tr>
          <td><?= h(trim($supplier['supplier'] ?? '') ?: 'Supplier unknown') ?><div class="small text-muted"><?= h(trim($supplier['product'] ?? '') ?: 'Product not provided') ?></div></td>
          <td data-sort-value="<?= $pesoPrice !== null ? h((string) $pesoPrice) : '' ?>"><?= h(supplier_display_price($supplier['unit_price'] ?? null)) ?></td>
          <td class="text-muted" data-sort-value="">Not calculated</td>
          <td><?php if ($sourceUrl !== null): ?><a href="<?= h($sourceUrl) ?>" target="_blank" rel="noopener noreferrer">View source</a><?php else: ?><span class="text-muted">No source provided</span><?php endif; ?></td>
          <td><span class="supplier-offer-badge">Search finding</span></td>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($quotes as $quote): ?>
        <tr>
          <td><?= h($quote['supplier_name']) ?><div class="small text-muted">Added <?= h($quote['created_at']) ?><?= $quote['creator'] ? ' by ' . h($quote['creator']) : '' ?></div></td>
          <td data-sort-value="<?= h($quote['unit_price']) ?>">₱<?= number_format((float) $quote['unit_price'], 2) ?></td>
          <td data-sort-value="<?= h($quote['total_price']) ?>">₱<?= number_format((float) $quote['total_price'], 2) ?></td>
          <td><?php if ($quote['source_url'] !== null): ?><a href="<?= h($quote['source_url']) ?>" target="_blank" rel="noopener noreferrer">View source</a><?php else: ?><span class="text-muted">No source provided</span><?php endif; ?><?php if ($quote['notes'] !== null): ?><div class="small"><?= nl2br(h($quote['notes'])) ?></div><?php endif; ?></td>
          <td><?php if ($quote['selected_at']): ?><span class="badge bg-success">Selected</span><div class="small text-muted"><?= h($quote['selector'] ?: 'User not recorded') ?> · <?= h($quote['selected_at']) ?></div>
            <?php elseif ($request['status'] === 'Pending Approval'): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="quote_id" value="<?= (int) $quote['id'] ?>"><button class="btn btn-sm btn-outline-primary" name="action" value="select">Select offer</button></form>
            <?php else: ?><span class="text-muted">Not selected</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$quotes && !$cachedFindings && $cacheError === null): ?><tr><td colspan="5" class="text-center text-muted">No supplier offers or saved findings yet.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div></section>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
<script src="assets/js/supplier-search-progress.js?v=<?= filemtime(__DIR__ . '/../assets/js/supplier-search-progress.js') ?>"></script>
<script src="assets/js/supplier-search-results.js"></script>
<script src="assets/js/supplier-offers.js?v=<?= filemtime(__DIR__ . '/../assets/js/supplier-offers.js') ?>"></script>
<script src="assets/js/table-pagination.js?v=<?= filemtime(__DIR__ . '/../assets/js/table-pagination.js') ?>"></script>
</body>
</html>
