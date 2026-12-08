<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('reports');
require_once __DIR__ . '/../config/db.php';

$now = new DateTimeImmutable();
$currentYear = (int) $now->format('Y');
$currentSchoolYearStart = $currentYear - ((int) $now->format('n') < 6 ? 1 : 0);
$periodType = is_string($_GET['period_type'] ?? null) && $_GET['period_type'] === 'school_year' ? 'school_year' : 'month';

$monthValue = $_GET['month'] ?? $now->format('Y-m');
if (!is_string($monthValue) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $monthValue)) {
  $monthValue = $now->format('Y-m');
}
$monthStart = DateTimeImmutable::createFromFormat('!Y-m', $monthValue);
if (!$monthStart || $monthStart->format('Y-m') !== $monthValue) {
  $monthValue = $now->format('Y-m');
  $monthStart = DateTimeImmutable::createFromFormat('!Y-m', $monthValue);
}

$schoolYearInput = filter_var($_GET['school_year'] ?? null, FILTER_VALIDATE_INT);
$schoolYear = $schoolYearInput !== false && $schoolYearInput >= 2000 && $schoolYearInput <= $currentSchoolYearStart + 1
  ? $schoolYearInput
  : $currentSchoolYearStart;
if ($periodType === 'school_year') {
  $periodStart = new DateTimeImmutable($schoolYear . '-06-01');
  $periodEnd = new DateTimeImmutable(($schoolYear + 1) . '-05-31');
  $periodLabel = 'School year ' . $schoolYear . '–' . ($schoolYear + 1);
  $chartTitle = 'Units acquired by month during the school year';
  $chartBuckets = [];
  for ($monthOffset = 0; $monthOffset < 12; $monthOffset++) {
    $bucket = $periodStart->modify('+' . $monthOffset . ' months');
    $chartBuckets[$bucket->format('Y-m')] = ['label' => $bucket->format('M Y'), 'units' => 0];
  }
} else {
  $periodStart = $monthStart;
  $periodEnd = $monthStart->modify('last day of this month');
  $periodLabel = $monthStart->format('F Y');
  $chartTitle = 'Units acquired by day during the month';
  $chartBuckets = [];
  for ($day = 1; $day <= (int) $monthStart->format('t'); $day++) {
    $chartBuckets[(string) $day] = ['label' => (string) $day, 'units' => 0];
  }
}

$statement = $conn->prepare("SELECT i.id, i.asset_tag, i.asset_name, i.category, i.date_acquired, i.is_countable, i.quantity, i.status, i.location,
    u.full_name AS custodian
  FROM tbl_inventory i
  LEFT JOIN tbl_users u ON u.id = i.custodian_id
  ORDER BY i.date_acquired DESC, i.asset_name, i.asset_tag");
$statement->execute();
$inventory = $statement->get_result()->fetch_all(MYSQLI_ASSOC);

$statusCounts = [];
$totalUnits = 0;
$acquiredRecords = 0;
$acquiredUnits = 0;
$undatedRecords = 0;
foreach ($inventory as $asset) {
  $status = (string) ($asset['status'] ?: 'Unknown');
  $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
  $units = (int) $asset['is_countable'] === 1 ? max(0, (int) $asset['quantity']) : 1;
  $totalUnits += $units;
  $acquiredDate = (string) ($asset['date_acquired'] ?? '');
  if ($acquiredDate === '') {
    $undatedRecords++;
    continue;
  }
  if ($acquiredDate < $periodStart->format('Y-m-d') || $acquiredDate > $periodEnd->format('Y-m-d')) {
    continue;
  }
  $acquiredRecords++;
  $acquiredUnits += $units;
  $bucketKey = $periodType === 'school_year' ? substr($acquiredDate, 0, 7) : (string) (int) substr($acquiredDate, 8, 2);
  if (isset($chartBuckets[$bucketKey])) {
    $chartBuckets[$bucketKey]['units'] += $units;
  }
}

$chartLabels = array_column(array_values($chartBuckets), 'label');
$chartValues = array_column(array_values($chartBuckets), 'units');
$chartTypeLabel = $periodType === 'school_year' ? 'School year' : 'Month';
$requestPeriodStart = $periodStart->format('Y-m-d') . ' 00:00:00';
$requestPeriodEnd = $periodEnd->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
$requestStatement = $conn->prepare("SELECT l.item_name, COUNT(*) AS request_count
  FROM tbl_requisition_lines l
  INNER JOIN tbl_requisitions r ON r.id = l.requisition_id
  WHERE r.created_at >= ? AND r.created_at < ?
  GROUP BY l.item_name
  ORDER BY request_count DESC, l.item_name ASC");
$requestStatement->bind_param('ss', $requestPeriodStart, $requestPeriodEnd);
$requestStatement->execute();
$requestedItems = array_map(static fn(array $row): array => [
  'item_name' => (string) $row['item_name'],
  'request_count' => (int) $row['request_count'],
], $requestStatement->get_result()->fetch_all(MYSQLI_ASSOC));
$topRequestedItems = array_slice($requestedItems, 0, 7);
$otherItemRequests = array_sum(array_column(array_slice($requestedItems, 7), 'request_count'));
$requestPieLabels = array_column($topRequestedItems, 'item_name');
$requestPieValues = array_column($topRequestedItems, 'request_count');
if ($otherItemRequests > 0) {
  $requestPieLabels[] = 'Other items';
  $requestPieValues[] = $otherItemRequests;
}
if (!$requestPieLabels) {
  $requestPieLabels = ['No item requests'];
  $requestPieValues = [0];
}
$requestedItemSummaryRows = $topRequestedItems;
if ($otherItemRequests > 0) {
  $requestedItemSummaryRows[] = ['item_name' => 'Other items', 'request_count' => $otherItemRequests];
}
$generatedAt = $now->format('M j, Y g:i A');

$statusClasses = [
  'Active' => 'bg-success',
  'Under Maintenance' => 'bg-warning text-dark',
  'For Replacement' => 'bg-danger',
  'Retired' => 'bg-secondary',
];
ksort($statusCounts, SORT_NATURAL | SORT_FLAG_CASE);
$statusSummaryRows = [];
foreach ($statusCounts as $status => $count) {
  $statusSummaryRows[] = [
    'status' => $status,
    'records' => $count,
    'percentage' => count($inventory) ? ($count / count($inventory)) * 100 : 0,
  ];
}
$acquisitionBreakdown = array_filter($chartBuckets, static fn(array $bucket): bool => $bucket['units'] > 0);
$periodStartLabel = $periodStart->format('M j, Y');
$periodEndLabel = $periodEnd->format('M j, Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= APP_BASE_URL ?>/">
  <title>Reports - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:400,600,700|Nunito:400,600,700|Poppins:400,500,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .reports-page { --report-ink: #012970; --report-muted: #65748b; }
    .reports-page .pagetitle { margin-bottom: 1.25rem; }
    .report-filter { margin-bottom: 1.25rem; border: 1px solid #e6ecf5; border-left: 4px solid #4154f1; border-radius: .75rem; }
    .report-filter .card-body { padding: 1.15rem 1.25rem; }
    .report-filter .form-label { display: block; margin-bottom: .45rem; color: #425675; font-size: .84rem; line-height: 1.3; }
    .report-filter .form-control, .report-filter .form-select, .report-filter .btn { min-height: 44px; }
    .report-filter-actions { align-items: flex-end; }
    .report-filter-actions .btn { white-space: nowrap; }
    .report-note { display: flex; align-items: flex-start; gap: .65rem; margin-bottom: 1rem; }
    .report-note i { margin-top: .15rem; }
    .report-overview { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: .75rem; margin-bottom: 1rem; }
    .report-overview h2 { margin: 0 0 .3rem; color: var(--report-ink); font-size: 1.2rem; font-weight: 600; }
    .report-overview p { margin: 0; color: var(--report-muted); font-size: .85rem; }
    .report-metric { height: 100%; padding: 1rem; border: 1px solid #e6ecf5; border-radius: .75rem; background: #fff; }
    .report-metric-label { margin-bottom: .35rem; color: var(--report-muted); font-size: .72rem; font-weight: 700; letter-spacing: .04em; line-height: 1.35; text-transform: uppercase; }
    .report-metric-value { color: var(--report-ink); font-size: 1.7rem; font-weight: 700; line-height: 1.2; }
    .report-metric-note { margin-top: .25rem; color: #6c757d; font-size: .78rem; line-height: 1.4; }
    .report-chart-card { height: 100%; margin-bottom: 0; }
    .report-chart-card .card-body, .report-table-card .card-body { padding: 1.15rem 1.25rem; }
    .reports-page .report-card-title { margin: 0 0 .9rem; padding: 0; color: var(--report-ink); font-family: "Poppins", sans-serif; font-size: .95rem; font-weight: 600; line-height: 1.4; }
    .report-chart { position: relative; height: 290px; }
    .report-table-card .report-card-heading { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: .5rem; margin-bottom: .9rem; }
    .report-table-card .report-card-heading .report-card-title { margin: 0; }
    .report-table th { white-space: nowrap; color: #53647d; font-size: .72rem; letter-spacing: .04em; text-transform: uppercase; }
    .report-table td { vertical-align: middle; }
    .report-print-summary { display: none; }
    @media (max-width: 575.98px) {
      .report-filter .card-body, .report-chart-card .card-body, .report-table-card .card-body { padding: 1rem; }
      .report-filter-actions .btn-primary { flex: 1 1 auto; }
      .report-filter-actions .btn-print-summary { flex: 0 0 auto; }
      .report-chart { height: 250px; }
      .report-metric { padding: .85rem; }
      .report-metric-value { font-size: 1.45rem; }
    }
    @media print {
      @page { size: A4 portrait; margin: 14mm; }
      body * { visibility: hidden !important; }
      #reportPrintSummary, #reportPrintSummary * { visibility: visible !important; }
      #reportPrintSummary { position: absolute; top: 0; left: 0; display: block !important; width: 100%; margin: 0; color: #212529; font-size: 10pt; }
      #reportPrintSummary h1 { margin: 0 0 .25rem; color: #012970; font-size: 20pt; }
      #reportPrintSummary h2 { margin: 0 0 .45rem; color: #012970; font-size: 12pt; }
      #reportPrintSummary .report-print-meta { margin-bottom: 1rem; color: #495057; }
      #reportPrintSummary .report-print-metrics { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin: 1rem 0; }
      #reportPrintSummary .report-print-metric { padding: 9px; border: 1px solid #cbd2dc; break-inside: avoid; }
      #reportPrintSummary .report-print-metric span { display: block; margin-bottom: 3px; color: #53647d; font-size: 8pt; text-transform: uppercase; }
      #reportPrintSummary .report-print-metric strong { display: block; color: #012970; font-size: 16pt; }
      #reportPrintSummary .report-print-sections { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
      #reportPrintSummary .report-print-section { break-inside: avoid; }
      #reportPrintSummary .report-print-table { width: 100%; border-collapse: collapse; }
      #reportPrintSummary .report-print-table th, #reportPrintSummary .report-print-table td { padding: 5px 7px; border: 1px solid #d5dbe4; text-align: left; }
      #reportPrintSummary .report-print-table th { background: #f2f4f8; font-size: 8pt; }
      #reportPrintSummary .report-print-table td { font-size: 9pt; }
      #reportPrintSummary .text-end { text-align: right; }
      #reportPrintSummary .report-print-disclaimer { margin-top: 1rem; padding-top: .6rem; border-top: 1px solid #cbd2dc; color: #495057; font-size: 8pt; }
    }
  </style>
</head>
<body>
<?php
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/navbar.php';
?>
<main id="main" class="main">
  <div class="container-fluid reports-page">
    <div class="pagetitle no-print">
      <h1>Reports</h1>
      <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">Reports</li></ol></nav>
    </div>

    <form method="get" id="reportFilter" class="card report-filter no-print">
      <div class="card-body">
        <div class="row g-3 align-items-end">
          <div class="col-12 col-sm-6 col-xl-3">
            <label class="form-label fw-semibold" for="periodType">Report period</label>
            <select class="form-select" name="period_type" id="periodType">
              <option value="month" <?= $periodType === 'month' ? 'selected' : '' ?>>Monthly</option>
              <option value="school_year" <?= $periodType === 'school_year' ? 'selected' : '' ?>>School year (June–May)</option>
            </select>
          </div>
          <div class="col-12 col-sm-6 col-xl-3" id="monthField" <?= $periodType === 'school_year' ? 'hidden' : '' ?>>
            <label class="form-label fw-semibold" for="reportMonth">Month</label>
            <input class="form-control" type="month" name="month" id="reportMonth" value="<?= h($monthValue) ?>">
          </div>
          <div class="col-12 col-sm-6 col-xl-3" id="schoolYearField" <?= $periodType !== 'school_year' ? 'hidden' : '' ?>>
            <label class="form-label fw-semibold" for="reportSchoolYear">School year</label>
            <select class="form-select" name="school_year" id="reportSchoolYear">
              <?php for ($year = $currentSchoolYearStart + 1; $year >= max(2000, $currentSchoolYearStart - 15); $year--): ?>
                <option value="<?= $year ?>" <?= $schoolYear === $year ? 'selected' : '' ?>><?= $year ?>–<?= $year + 1 ?></option>
              <?php endfor; ?>
              <?php if ($schoolYear < max(2000, $currentSchoolYearStart - 15)): ?>
                <option value="<?= $schoolYear ?>" selected><?= $schoolYear ?>–<?= $schoolYear + 1 ?></option>
              <?php endif; ?>
            </select>
          </div>
          <div class="col-12 col-sm-6 col-xl-3 d-flex gap-2 report-filter-actions">
            <button type="submit" class="btn btn-primary flex-grow-1"><i class="bi bi-arrow-clockwise me-1"></i>Update report</button>
            <button type="button" class="btn btn-outline-secondary btn-print-summary" onclick="window.print()" title="Print selected-period summary"><i class="bi bi-printer me-sm-1"></i><span class="d-none d-sm-inline">Print summary</span><span class="visually-hidden">Print selected-period summary</span></button>
          </div>
        </div>
      </div>
    </form>

    <div id="reportScreenContent" class="no-print">
      <div class="alert alert-info report-note" role="note">
        <i class="bi bi-info-circle-fill"></i>
        <div>Inventory status is current; the selected period filters acquisition totals, not historical status.</div>
      </div>

      <div class="report-overview">
        <div>
          <h2>Inventory snapshot</h2>
          <p><?= h($periodLabel) ?> · Generated <?= h($generatedAt) ?></p>
        </div>
        <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><?= h($chartTypeLabel) ?> report</span>
      </div>

      <div class="row g-3 mb-3">
        <div class="col-6 col-xl-3"><div class="report-metric"><div class="report-metric-label">Inventory records</div><div class="report-metric-value"><?= number_format(count($inventory)) ?></div><div class="report-metric-note">Current asset records</div></div></div>
        <div class="col-6 col-xl-3"><div class="report-metric"><div class="report-metric-label">Units represented</div><div class="report-metric-value"><?= number_format($totalUnits) ?></div><div class="report-metric-note">Countable quantities plus individual assets</div></div></div>
        <div class="col-6 col-xl-3"><div class="report-metric"><div class="report-metric-label">Acquired in period</div><div class="report-metric-value"><?= number_format($acquiredRecords) ?></div><div class="report-metric-note"><?= number_format($acquiredUnits) ?> units · <?= h($periodLabel) ?></div></div></div>
        <div class="col-6 col-xl-3"><div class="report-metric"><div class="report-metric-label">Missing acquisition date</div><div class="report-metric-value"><?= number_format($undatedRecords) ?></div><div class="report-metric-note">Records excluded from acquisition totals</div></div></div>
      </div>

      <div class="row g-3 mb-3">
        <div class="col-lg-5">
          <div class="card report-chart-card">
            <div class="card-body">
              <h3 class="report-card-title">Most requested items</h3>
              <p class="small text-muted mb-2">All requisitions submitted in <?= h($periodLabel) ?>, regardless of status · one count per item per requisition.</p>
              <div class="report-chart"><canvas id="requestedItemsChart" aria-label="Most requested items in <?= h($periodLabel) ?>"></canvas></div>
            </div>
          </div>
        </div>
        <div class="col-lg-7">
          <div class="card report-chart-card">
            <div class="card-body">
              <h3 class="report-card-title"><?= h($chartTitle) ?></h3>
              <div class="report-chart"><canvas id="acquisitionChart" aria-label="<?= h($chartTitle) ?>"></canvas></div>
            </div>
          </div>
        </div>
      </div>

      <div class="card report-table-card mb-0">
        <div class="card-body">
          <div class="report-card-heading">
            <h3 class="report-card-title">All inventory</h3>
            <span class="small text-muted"><?= number_format(count($inventory)) ?> records</span>
          </div>
          <div class="table-responsive">
            <table class="table table-sm table-striped align-middle report-table mb-0">
              <thead><tr><th>Asset tag</th><th>Item</th><th>Category</th><th>Date acquired</th><th>Current status</th><th class="text-end">Units</th><th>Location</th><th>Custodian</th></tr></thead>
              <tbody>
                <?php if ($inventory): ?>
                  <?php foreach ($inventory as $asset): ?>
                    <?php $units = (int) $asset['is_countable'] === 1 ? max(0, (int) $asset['quantity']) : 1; ?>
                    <tr>
                      <td class="font-monospace"><?= h($asset['asset_tag']) ?></td>
                      <td><?= h($asset['asset_name']) ?></td>
                      <td><?= h($asset['category']) ?></td>
                      <td><?= $asset['date_acquired'] ? h(date('M j, Y', strtotime((string) $asset['date_acquired']))) : '—' ?></td>
                      <td><span class="badge <?= h($statusClasses[$asset['status']] ?? 'bg-secondary') ?>"><?= h($asset['status']) ?></span></td>
                      <td class="text-end"><?= number_format($units) ?></td>
                      <td><?= h($asset['location']) ?></td>
                      <td><?= h($asset['custodian'] ?: 'Unassigned') ?></td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr><td colspan="8" class="text-center text-muted py-4">No inventory records are available.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <section id="reportPrintSummary" class="report-print-summary" aria-labelledby="printReportTitle">
      <header>
        <div class="text-uppercase small fw-bold text-muted">Property &amp; Asset Management</div>
        <h1 id="printReportTitle">Inventory report summary</h1>
        <div class="report-print-meta"><strong>Selected period:</strong> <?= h($periodLabel) ?> (<?= h($periodStartLabel) ?>–<?= h($periodEndLabel) ?>)<br><strong>Generated:</strong> <?= h($generatedAt) ?></div>
      </header>

      <div class="report-print-metrics">
        <div class="report-print-metric"><span>Inventory records now</span><strong><?= number_format(count($inventory)) ?></strong></div>
        <div class="report-print-metric"><span>Units represented now</span><strong><?= number_format($totalUnits) ?></strong></div>
        <div class="report-print-metric"><span>Records acquired in period</span><strong><?= number_format($acquiredRecords) ?></strong></div>
        <div class="report-print-metric"><span>Units acquired in period</span><strong><?= number_format($acquiredUnits) ?></strong></div>
      </div>

      <div class="report-print-sections">
        <section class="report-print-section">
          <h2>Acquisitions during selected period</h2>
          <table class="report-print-table">
            <thead><tr><th><?= $periodType === 'school_year' ? 'Month' : 'Day' ?></th><th class="text-end">Units acquired</th></tr></thead>
            <tbody>
              <?php if ($acquisitionBreakdown): ?>
                <?php foreach ($acquisitionBreakdown as $bucket): ?>
                  <tr><td><?= h($bucket['label']) ?></td><td class="text-end"><?= number_format($bucket['units']) ?></td></tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="2">No acquisitions were recorded for this period.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </section>

        <section class="report-print-section">
          <h2>Most requested items</h2>
          <table class="report-print-table">
            <thead><tr><th>Item</th><th class="text-end">Requisitions</th></tr></thead>
            <tbody>
              <?php if ($requestedItemSummaryRows): ?>
                <?php foreach ($requestedItemSummaryRows as $row): ?>
                  <tr><td><?= h($row['item_name']) ?></td><td class="text-end"><?= number_format($row['request_count']) ?></td></tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="2">No item requests were recorded for this period.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </section>

        <section class="report-print-section">
          <h2>Current inventory by status</h2>
          <table class="report-print-table">
            <thead><tr><th>Status</th><th class="text-end">Records</th><th class="text-end">Share</th></tr></thead>
            <tbody>
              <?php if ($statusSummaryRows): ?>
                <?php foreach ($statusSummaryRows as $row): ?>
                  <tr><td><?= h($row['status']) ?></td><td class="text-end"><?= number_format($row['records']) ?></td><td class="text-end"><?= number_format($row['percentage'], 1) ?>%</td></tr>
                <?php endforeach; ?>
              <?php else: ?>
                <tr><td colspan="3">No inventory records are available.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </section>
      </div>

      <p class="report-print-disclaimer">Item request counts include all requisitions submitted during the selected period, regardless of status, counting each item once per requisition. Current inventory status reflects records at generation time; historical status snapshots are not stored. <?= number_format($undatedRecords) ?> record(s) have no acquisition date and are excluded from period acquisition totals.</p>
    </section>
  </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/vendor/chart.js/chart.umd.js"></script>
<script>
  (() => {
    const form = document.getElementById('reportFilter');
    const periodType = document.getElementById('periodType');
    const monthField = document.getElementById('monthField');
    const schoolYearField = document.getElementById('schoolYearField');
    const syncPeriodFields = () => {
      const schoolYearSelected = periodType.value === 'school_year';
      monthField.hidden = schoolYearSelected;
      schoolYearField.hidden = !schoolYearSelected;
    };
    form.addEventListener('change', (event) => {
      if (!['periodType', 'reportMonth', 'reportSchoolYear'].includes(event.target.id)) return;
      syncPeriodFields();
      form.requestSubmit();
    });

    const requestedItemLabels = <?= json_encode($requestPieLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    const requestedItemValues = <?= json_encode($requestPieValues, JSON_THROW_ON_ERROR) ?>;
    const requestedItemColors = ['#4154f1', '#2eca6a', '#ff771d', '#dc3545', '#6f42c1', '#0dcaf0', '#ffc107', '#6c757d'];
    new Chart(document.getElementById('requestedItemsChart'), {
      type: 'pie',
      data: {
        labels: requestedItemLabels,
        datasets: [{
          data: requestedItemValues,
          backgroundColor: requestedItemValues.map((_, index) => requestedItemColors[index % requestedItemColors.length]),
          borderColor: '#fff',
          borderWidth: 2,
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { position: 'bottom' },
          tooltip: {
            callbacks: {
              label: (context) => {
                const total = context.dataset.data.reduce((sum, value) => sum + Number(value), 0);
                const percentage = total ? (context.parsed / total * 100).toFixed(1) : '0.0';
                return `${context.label}: ${context.parsed} requisitions (${percentage}%)`;
              },
            },
          },
        },
      },
    });

    new Chart(document.getElementById('acquisitionChart'), {
      type: 'bar',
      data: {
        labels: <?= json_encode($chartLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{ label: 'Units acquired', data: <?= json_encode($chartValues, JSON_THROW_ON_ERROR) ?>, backgroundColor: '#4154f1', borderRadius: 4 }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: (context) => `${context.parsed.y} units acquired` } } },
        scales: {
          x: { title: { display: true, text: <?= json_encode($periodType === 'school_year' ? 'Month' : 'Day of month') ?> } },
          y: { beginAtZero: true, ticks: { precision: 0 }, title: { display: true, text: 'Units acquired' } },
        },
      },
    });
  })();
</script>
</body>
</html>
