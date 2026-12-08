<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gate-pass.php';

$id = (int) filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$pass = $id > 0 ? gate_pass_find($conn, 'requisition_id', (string) $id) : null;
$userId = (int) $_SESSION['user_id'];
if (!$pass || !(has_role('property_custodian', 'maintenance_personnel', 'edp_personnel', 'security_personnel') || (int) $pass['requester_id'] === $userId || (int) $pass['issued_by'] === $userId)) {
  http_response_code(404);
  exit('Gate pass not found.');
}
$items = gate_pass_items($conn, $id);
$fmt = static fn($v) => $v ? date('M j, Y g:i A', strtotime((string) $v)) : '—';
$period = $pass['borrow_until'] ? ($pass['borrow_from'] ? $fmt($pass['borrow_from']) . ' to ' : 'Until ') . $fmt($pass['borrow_until']) : '—';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= APP_BASE_URL ?>/">
  <link href="assets/img/favicon.png" rel="icon">
  <title>Gate Pass <?= h($pass['pass_number']) ?> - PMQTS</title>
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <style>
    body { background: #eef2f8; color: #23334d; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
    .page-wrap { max-width: 760px; margin: 0 auto; padding: 24px; }
    .sheet { background: #fff; border: 1px solid #dfe6f0; border-top: 5px solid #4154f1; border-radius: 12px; padding: 32px 36px; }
    .label { color: #65748b; font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
    .value { font-weight: 600; font-size: .95rem; overflow-wrap: anywhere; }
    .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px 28px; background: #f7f9fd; border: 1px solid #e6ecf5; border-radius: 8px; padding: 18px; }
    .wide { grid-column: 1 / -1; }
    table { width: 100%; border-collapse: collapse; font-size: .85rem; }
    th { background: #f3f6fb; font-size: .7rem; letter-spacing: .04em; text-transform: uppercase; color: #53647d; }
    th, td { border: 1px solid #dfe6ef; padding: 8px 10px; }
    .sig { border-top: 1px solid #768399; margin-top: 48px; padding-top: 6px; text-align: center; font-size: .85rem; }
    .sig span { display: block; color: #65748b; font-size: .75rem; }
    @page { size: 5.5in 8.5in; margin: .25in; }
    @media print {
      body { width: 5in; background: #fff; }
      .page-wrap { width: 5in; max-width: none; margin: 0; padding: 0; }
      .sheet { border: 1px solid #dfe6f0; border-top: 3px solid #4154f1; border-radius: 0; padding: .18in; }
      .grid { gap: 8px 14px; padding: 10px; margin-bottom: 12px !important; }
      #qr canvas, #qr img { width: 120px !important; height: 120px !important; }
      .sig { margin-top: 22px; font-size: .7rem; }
      .sig span { font-size: .62rem; }
      table { font-size: .7rem; }
      th, td { padding: 5px 6px; }
      .no-print { display: none !important; }
    }
  </style>
</head>
<body>
  <div class="page-wrap">
    <div class="d-flex justify-content-between align-items-center mb-3 no-print">
      <a class="btn btn-outline-secondary btn-sm" href="pages/requisitions.php"><i class="bi bi-arrow-left me-1"></i>Back</a>
      <button class="btn btn-primary btn-sm" type="button" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
    </div>
    <main class="sheet">
      <div class="d-flex justify-content-between align-items-start gap-3 pb-3 mb-3 border-bottom">
        <div>
          <div class="label">Property &amp; Asset Management</div>
          <h1 class="h3 fw-bold text-primary mb-1">Gate Pass</h1>
          <div class="fw-semibold"><?= h($pass['pass_number']) ?></div>
          <span class="badge <?= h(gate_pass_badge($pass['status'])) ?> mt-1"><?= h(gate_pass_status_text($pass['status'])) ?></span>
        </div>
        <div class="text-center">
          <div id="qr" class="d-inline-block p-2 bg-white"></div>
          <div class="label mt-1">Scan at gate</div>
        </div>
      </div>

      <div class="grid mb-4">
        <div class="wide"><div class="label">Destination</div><div class="value"><?= h($pass['destination']) ?></div></div>
        <div><div class="label">Requested by</div><div class="value"><?= h($pass['requester']) ?></div></div>
        <div><div class="label">Requisition</div><div class="value"><?= h($pass['req_number']) ?></div></div>
        <div class="wide"><div class="label">Date of use</div><div class="value"><?= h($period) ?></div></div>
        <div class="wide"><div class="label">Purpose</div><div class="value"><?= h($pass['purpose'] ?: '—') ?></div></div>
      </div>

      <table>
        <thead><tr><th>#</th><th>Item</th><th>Asset tags</th><th>Qty</th></tr></thead>
        <tbody>
          <?php foreach ($items as $i => $item): ?>
            <tr><td><?= $i + 1 ?></td><td><?= h($item['item_name']) ?></td><td class="font-monospace small"><?= h($item['tags'] ?: '—') ?></td><td><?= (int) $item['quantity'] ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <div class="row g-3 mt-2">
        <div class="col-4"><div class="sig"><?= h($pass['issuer'] ?: '') ?><span>Released by (custodian) · <?= h($fmt($pass['issued_at'])) ?></span></div></div>
        <div class="col-4"><div class="sig"><?= h($pass['out_name'] ?: '') ?><span>Exit verified (security)<?= $pass['out_at'] ? ' · ' . h($fmt($pass['out_at'])) : '' ?></span></div></div>
        <div class="col-4"><div class="sig"><?= h($pass['in_name'] ?: '') ?><span>Return verified (security)<?= $pass['in_at'] ? ' · ' . h($fmt($pass['in_at'])) : '' ?></span></div></div>
      </div>
    </main>
  </div>
  <script src="assets/vendor/qr/qrcode.min.js"></script>
  <script>
    new QRCode(document.getElementById('qr'), { text: <?= json_encode(gate_pass_url($pass['token'])) ?>, width: 200, height: 200, colorDark: '#000000', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
  </script>
</body>
</html>
