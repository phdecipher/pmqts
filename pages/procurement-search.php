<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('procurement');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gemini-search.php';
require_once __DIR__ . '/../config/supplier-cache.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Submit a search from a pending purchase request.');
}
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
}
$id = (int) filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
$statement = $conn->prepare('SELECT pr_number, item_name, quantity, status FROM tbl_procurement WHERE id = ?');
$statement->bind_param('i', $id);
$statement->execute();
$request = $statement->get_result()->fetch_assoc();
if (!$request) {
    http_response_code(404);
    exit('Purchase request not found.');
}
if ($request['status'] !== 'Pending Approval') {
    http_response_code(409);
    exit('Supplier searches are available only for pending purchase requests.');
}
$result = null;
$error = null;
$cacheError = null;
$savedCount = 0;
try {
    if (isset($_SESSION['gemini_search_at']) && time() - (int) $_SESSION['gemini_search_at'] < 10) {
        throw new RuntimeException('Please wait a few seconds before searching again.');
    }
    $_SESSION['gemini_search_at'] = time();
    session_write_close();
    if (!set_time_limit(120)) {
        error_log('Could not extend PHP execution time for Gemini supplier search.');
    }
    $result = search_gemini_suppliers((string) $request['item_name'], (int) $request['quantity']);
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
} catch (JsonException $exception) {
    error_log('Gemini supplier search returned invalid JSON.');
    $error = 'The search service returned an invalid response. Please try again.';
}
if ($result !== null) {
    try {
        $savedCount = save_supplier_findings($conn, (string) $request['item_name'], $result['blocks']);
    } catch (Throwable $exception) {
        error_log('Could not save supplier findings: ' . $exception->getMessage());
        $cacheError = 'These findings could not be saved. Contact an administrator.';
    }
}
$findings = [];
$hasStructuredResults = false;
if ($result !== null) {
    foreach ($result['blocks'] as $block) {
        $structured = parse_supplier_cards($block['text']);
        if ($structured !== null) {
            $hasStructuredResults = true;
            foreach ($structured['suppliers'] as $supplier) {
                if (supplier_has_listed_unit_price($supplier['unit_price'])) $findings[] = ['supplier' => $supplier];
            }
        }
    }
    $findings = sort_supplier_findings($findings);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <base href="<?= APP_BASE_URL ?>/">
  <link href="assets/img/favicon.png" rel="icon">
  <title>Supplier search - <?= h($request['pr_number']) ?> - PMQTS</title>
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <link href="assets/css/supplier-search.css?v=<?= filemtime(__DIR__ . '/../assets/css/supplier-search.css') ?>" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main supplier-comparison supplier-results">
  <div class="pagetitle">
    <h1>Supplier search</h1>
    <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/procurement.php">Procurement</a></li><li class="breadcrumb-item"><a href="pages/procurement-quotes.php?id=<?= $id ?>"><?= h($request['pr_number']) ?></a></li><li class="breadcrumb-item active">Search results</li></ol></nav>
  </div>
  <?php if ($cacheError !== null): ?><div class="alert alert-danger" role="alert"><?= h($cacheError) ?></div><?php endif; ?>
  <?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
  <?php else: ?>
    <div class="card comparison-summary"><div class="card-body">
      <div class="comparison-summary-main">
        <div class="comparison-summary-item">
          <div class="comparison-icon comparison-icon-primary" aria-hidden="true"><i class="bi bi-search"></i></div>
          <div>
            <div class="comparison-eyebrow">Search results</div>
            <h2 class="comparison-item-name"><?= h($request['item_name']) ?></h2>
            <div class="comparison-meta"><span><i class="bi bi-hash" aria-hidden="true"></i><?= h($request['pr_number']) ?></span><span><i class="bi bi-box" aria-hidden="true"></i>Qty <?= (int) $request['quantity'] ?></span><span><i class="bi bi-clock" aria-hidden="true"></i><?= h(date('M j, Y g:i A')) ?></span></div>
          </div>
        </div>
        <a class="btn comparison-print" href="pages/procurement-quotes.php?id=<?= $id ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Supplier comparison</a>
      </div>
      <div class="comparison-notices"><span><i class="bi bi-shield-check" aria-hidden="true"></i>Verify suppliers, prices and availability. Findings are not official quotations.</span></div>
    </div></div>
    <section class="card comparison-section" aria-labelledby="resultsFindingsHeading"><div class="card-body">
      <div class="comparison-section-header">
        <div class="comparison-heading">
          <div class="comparison-icon" aria-hidden="true"><i class="bi bi-shop-window"></i></div>
          <div><h2 id="resultsFindingsHeading">Supplier findings <?php if ($findings): ?><span class="comparison-count"><?= count($findings) ?></span><?php endif; ?></h2><p>Lowest peso prices first</p></div>
        </div>
        <?php if ($savedCount > 0): ?><a class="supplier-results-saved" href="pages/procurement-quotes.php?id=<?= $id ?>"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Saved findings <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
      </div>
      <?php if ($findings): ?><div class="supplier-card-grid supplier-results-grid"><?php foreach ($findings as $finding): ?><?php include __DIR__ . '/../includes/supplier-finding-card.php'; ?><?php endforeach; ?></div><?php endif; ?>
      <?php if (!$findings && $hasStructuredResults): ?><div class="comparison-empty"><i class="bi bi-search" aria-hidden="true"></i><span>No findings with a listed unit price.</span></div><?php endif; ?>
      <?php foreach ($result['blocks'] as $block): ?>
        <?php $structured = parse_supplier_cards($block['text']); ?>
        <?php if ($structured !== null): ?>
          <?php if (trim($structured['summary']) !== ''): ?>
            <details class="supplier-result-sources supplier-result-extra"><summary class="fw-semibold">Search notes</summary><div class="mt-2 supplier-card-text"><?= nl2br(h($structured['summary'])) ?></div></details>
          <?php endif; ?>
        <?php else: ?>
          <p class="supplier-results-fallback" role="alert">Could not verify unit prices in this response. Please try another search.</p>
        <?php endif; ?>
        <?php if ($block['citations']): ?>
          <div class="supplier-result-sources supplier-result-extra"><strong><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Sources</strong><ul class="mb-0 mt-2">
            <?php foreach ($block['citations'] as $url => $title): ?><li><a href="<?= h($url) ?>" target="_blank" rel="noopener noreferrer"><?= h($title) ?></a></li><?php endforeach; ?>
          </ul></div>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php foreach ($result['suggestions'] as $suggestion): ?><?= $suggestion ?><?php endforeach; ?>
    </div></section>
    <?php if ($findings): ?>
      <section class="card comparison-section" aria-labelledby="resultsOffersHeading"><div class="card-body">
        <div class="comparison-section-header"><div class="comparison-heading"><div class="comparison-icon" aria-hidden="true"><i class="bi bi-table"></i></div><div><h2 id="resultsOffersHeading">Compare offers</h2><p>Search findings cannot be selected as quotations.</p></div></div></div>
        <?php include __DIR__ . '/../includes/supplier-finding-table.php'; ?>
      </div></section>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($error !== null): ?><a class="btn comparison-print" href="pages/procurement-quotes.php?id=<?= $id ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Supplier comparison</a><?php endif; ?>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
<script src="assets/js/supplier-search-results.js"></script>
<script src="assets/js/table-pagination.js?v=<?= filemtime(__DIR__ . '/../assets/js/table-pagination.js') ?>"></script>
</body>
</html>
