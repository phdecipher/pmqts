<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('requisitions');
require_once __DIR__ . '/../config/db.php';

$id = (int) filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$statement = $conn->prepare("SELECT r.*, u.full_name AS requester, a.full_name AS approver, p.full_name AS custodian, f.full_name AS fulfiller,
  EXISTS (SELECT 1 FROM tbl_requisition_lines l WHERE l.requisition_id = r.id AND " . LINE_APPROVER_SQL . ") AS approver_ok
  FROM tbl_requisitions r
  INNER JOIN tbl_users u ON u.id = r.requester_id
  LEFT JOIN tbl_users a ON a.id = r.reviewed_by
  LEFT JOIN tbl_users p ON p.id = r.processed_by
  LEFT JOIN tbl_users f ON f.id = r.fulfilled_by
  WHERE r.id = ? AND r.job_order_number IS NOT NULL AND r.status IN ('Ready for Fulfillment', 'Fulfilled', 'Returned')");
$userId = (int) $_SESSION['user_id'];
$statement->bind_param('ii', $userId, $id);
$statement->execute();
$req = $statement->get_result()->fetch_assoc();

$mayView = $req && (has_role('property_custodian', 'maintenance_personnel')
  || (int) $req['requester_id'] === $userId
  || (has_role('approver', 'department_head') && (int) $req['approver_ok'] === 1));
if (!$mayView) {
  http_response_code(404);
  exit('Job order not found.');
}

$statement = $conn->prepare('SELECT i.asset_tag, i.asset_name, i.category, ri.quantity FROM tbl_requisition_items ri INNER JOIN tbl_inventory i ON i.id = ri.inventory_id WHERE ri.requisition_id = ? ORDER BY i.asset_tag');
$statement->bind_param('i', $id);
$statement->execute();
$assets = $statement->get_result()->fetch_all(MYSQLI_ASSOC);

// Requisitions created before per-item approval may only have a header reviewer.
$statement = $conn->prepare("SELECT u.full_name, MAX(l.decided_at) AS signed_at
  FROM tbl_requisition_lines l INNER JOIN tbl_users u ON u.id = l.decided_by
  WHERE l.requisition_id = ? AND l.approval_status = 'Approved' GROUP BY u.id, u.full_name ORDER BY MIN(l.id)");
$statement->bind_param('i', $id);
$statement->execute();
$approvers = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
$formatDate = static fn($value) => $value ? date('M j, Y g:i A', strtotime((string) $value)) : '—';
$signature = static function (?string $name, ?string $signedAt, string $role, bool $mark = true) use ($formatDate): string {
  $name = trim((string) $name);
  $signed = $mark && $name !== '' && $signedAt;
  return '<div class="signature' . ($signed ? ' signature-signed' : '') . '">'
    . ($signed ? '<div class="signature-mark" aria-label="Electronically signed by ' . h($name) . '">' . h($name) . '</div>' : '')
    . h($name) . '<span>' . h($role) . '</span>'
    . ($signed ? '<span class="signature-date">Signed ' . h($formatDate($signedAt)) . '</span>' : '')
    . '</div>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= APP_BASE_URL ?>/">
  <link href="assets/img/favicon.png" rel="icon">
  <title>Job Order <?= h($req['job_order_number']) ?> - PMQTS</title>
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <style>
    @font-face { font-family: "Mrs Saint Delafield"; src: url("assets/fonts/mrs-saint-delafield.woff2") format("woff2"); font-display: swap; }
    body { background: #eef2f8; color: #23334d; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; }
    .page-wrap { max-width: 980px; margin: 0 auto; padding: 24px; }
    .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 16px; }
    .toolbar-label { color: #65748b; font-size: .875rem; }
    .toolbar-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .sheet { background: #fff; border: 1px solid #dfe6f0; border-top: 5px solid #4154f1; border-radius: 12px; box-shadow: 0 12px 35px rgba(24, 45, 80, .08); padding: 40px 44px; }
    .document-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; padding-bottom: 24px; border-bottom: 1px solid #e3e9f1; }
    .eyebrow, .detail-label { color: #65748b; font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
    .document-header h1 { color: #012970; font-size: 1.8rem; font-weight: 750; margin: 6px 0; }
    .document-subtitle { color: #65748b; font-size: .9rem; }
    .document-id { text-align: right; }
    .order-number { color: #012970; font-size: 1.05rem; font-weight: 700; overflow-wrap: anywhere; }
    .status-pill { display: inline-block; border: 1px solid #c9d6f1; border-radius: 999px; padding: 3px 10px; font-size: .75rem; font-weight: 700; margin-top: 8px; color: #244b88; background: #edf4ff; }
    .section { margin-top: 30px; }
    .section-heading { color: #012970; font-size: 1rem; font-weight: 700; margin: 0 0 6px; }
    .section-description { color: #65748b; font-size: .83rem; margin-bottom: 14px; }
    .details-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px 30px; background: #f7f9fd; border: 1px solid #e6ecf5; border-radius: 8px; padding: 20px; }
    .detail { min-width: 0; }
    .detail-wide { grid-column: 1 / -1; }
    .detail-value { color: #23334d; font-size: .9rem; font-weight: 600; margin-top: 4px; overflow-wrap: anywhere; }
    .table-wrap { overflow-x: auto; }
    .document-table { width: 100%; margin: 0; border-collapse: collapse; font-size: .85rem; }
    .document-table th { background: #f3f6fb; color: #53647d; font-size: .7rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    .document-table th, .document-table td { border: 1px solid #dfe6ef; padding: 10px 12px; vertical-align: top; overflow-wrap: anywhere; }
    .document-table td { color: #23334d; }
    .signatures { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px; }
    .signature { border-top: 1px solid #768399; margin-top: 56px; padding-top: 8px; text-align: center; font-size: .85rem; overflow-wrap: anywhere; break-inside: avoid; }
    .signature span { display: block; color: #65748b; font-size: .75rem; margin-top: 3px; }
    .signature-signed { position: relative; }
    .signature-mark { position: absolute; left: 0; right: 0; bottom: calc(100% - 4px); color: #1f3f8f; font: 2.4rem/1 "Mrs Saint Delafield", "Segoe Script", "Brush Script MT", cursive; text-align: center; overflow-wrap: anywhere; }
    .signature-signed span.signature-date { color: #2f6b4f; font-weight: 600; }
    @media (max-width: 600px) {
      .page-wrap { padding: 14px; }
      .toolbar { align-items: flex-start; flex-direction: column; }
      .sheet { padding: 24px 18px; }
      .document-header { flex-direction: column; gap: 14px; }
      .document-id { text-align: left; }
      .details-grid { grid-template-columns: 1fr; gap: 14px; padding: 16px; }
      .detail-wide { grid-column: auto; }
      .document-table { min-width: 570px; }
      .signatures { grid-template-columns: 1fr; }
    }
    @media print {
      @page { size: A4 portrait; margin: 10mm; }
      body { background: #fff; color: #111; font-size: 10pt; }
      .page-wrap { width: 190mm; max-width: none; margin: 0; padding: 0; }
      .sheet { width: 190mm; border: 0; border-radius: 0; box-shadow: none; padding: 0; }
      .no-print { display: none !important; }
      .document-header { flex-direction: row; padding-bottom: 8px; }
      .document-header h1 { font-size: 1.4rem; margin: 2px 0; }
      .document-id { text-align: right; }
      .section { margin-top: 12px; }
      .section-heading { margin-bottom: 3px; }
      .section-description { margin-bottom: 6px; }
      .details-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 5px 16px; padding: 8px; }
      .detail-value { margin-top: 1px; }
      .detail-wide { grid-column: 1 / -1; }
      .table-wrap { overflow: visible; }
      .document-table { min-width: 0; }
      .document-table th, .document-table td { border-color: #9da8b6; padding: 3px 6px; }
      .document-table th { color: #222; }
      .document-table tr { break-inside: auto; }
      .acknowledgment { break-inside: avoid; }
      .signatures { grid-template-columns: repeat(3, minmax(0, 1fr)); }
      .signature { break-inside: avoid; margin-top: 28px; padding-top: 4px; }
      .signature-mark { font-size: 1.9rem; bottom: calc(100% - 2px); color: #1f3f8f !important; }
      .status-pill { background: transparent !important; color: #111 !important; border-color: #777 !important; }
    }
  </style>
</head>
<body>
  <div class="page-wrap">
    <div class="toolbar no-print">
      <div class="toolbar-label">Job order / <?= h($req['job_order_number']) ?></div>
      <div class="toolbar-actions">
        <a class="btn btn-outline-secondary btn-sm" href="pages/requisitions.php"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to requisitions</a>
        <button class="btn btn-primary btn-sm" type="button" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print job order</button>
      </div>
    </div>

    <div class="print-frame">
    <main class="sheet">
      <header class="document-header">
        <div>
          <div class="eyebrow">Property &amp; Asset Management</div>
          <h1>Job Order</h1>
          <div class="document-subtitle">Requisition and fulfillment record</div>
        </div>
        <div class="document-id">
          <div class="detail-label">Job order no.</div>
          <div class="order-number"><?= h($req['job_order_number']) ?></div>
          <span class="status-pill"><?= h($req['status']) ?></span>
        </div>
      </header>

      <section class="section" aria-labelledby="request-details">
        <h2 class="section-heading" id="request-details">Requisition details</h2>
        <p class="section-description">Request and delivery information.</p>
        <div class="details-grid">
          <div class="detail"><div class="detail-label">Requisition no.</div><div class="detail-value"><?= h($req['req_number']) ?></div></div>
          <div class="detail"><div class="detail-label">Submitted at</div><div class="detail-value"><?= h($formatDate($req['created_at'])) ?></div></div>
          <div class="detail"><div class="detail-label">Requested by</div><div class="detail-value"><?= h($req['requester']) ?></div></div>
          <div class="detail"><div class="detail-label">Approved quantity</div><div class="detail-value"><?= (int) $req['quantity'] ?></div></div>
          <div class="detail"><div class="detail-label">Deliver to</div><div class="detail-value"><?= h($req['use_location']) ?></div></div>
          <div class="detail"><div class="detail-label">Active period</div><div class="detail-value"><?= $req['borrow_until'] ? ($req['borrow_from'] ? h($formatDate($req['borrow_from'])) . ' to ' : 'Until ') . h($formatDate($req['borrow_until'])) : '—' ?></div></div>
          <div class="detail"><div class="detail-label">Processed by</div><div class="detail-value"><?= h($req['custodian'] ?: '—') ?></div></div>
          <div class="detail"><div class="detail-label">Processed at</div><div class="detail-value"><?= h($formatDate($req['processed_at'])) ?></div></div>
          <div class="detail detail-wide"><div class="detail-label">Purpose</div><div class="detail-value"><?= h($req['purpose'] ?: '—') ?></div></div>
          <div class="detail detail-wide"><div class="detail-label">Approved by</div><div class="detail-value"><?= h($approvers ? implode(', ', array_column($approvers, 'full_name')) : ($req['approver'] ?: 'Not recorded')) ?></div></div>
        </div>
      </section>

      <section class="section" aria-labelledby="allocated-assets">
        <h2 class="section-heading" id="allocated-assets">Allocated assets</h2>
        <p class="section-description"><?= $req['status'] === 'Returned' ? 'Items on this job order have been returned.' : ($req['status'] === 'Fulfilled' ? 'Items on this job order have been fulfilled.' : 'Maintenance personnel: retrieve the following items from storage and set them up at the location above.') ?></p>
        <div class="table-wrap">
          <table class="document-table">
      <thead><tr><th scope="col">#</th><th scope="col">Asset tag</th><th scope="col">Item</th><th scope="col">Category</th><th scope="col">Qty</th><th scope="col">Checked</th></tr></thead>
      <tbody>
        <?php foreach ($assets as $index => $asset): ?>
          <tr><td><?= $index + 1 ?></td><td class="font-monospace fw-bold"><?= h($asset['asset_tag']) ?></td><td><?= h($asset['asset_name']) ?></td><td><?= h($asset['category']) ?></td><td><?= (int) $asset['quantity'] ?></td><td></td></tr>
        <?php endforeach; ?>
      </tbody>
          </table>
        </div>
      </section>

      <section class="section acknowledgment" aria-labelledby="signatures">
        <h2 class="section-heading" id="signatures">Acknowledgment</h2>
        <?php if ($approvers): ?>
      <div class="signatures">
        <?php foreach ($approvers as $approver): ?>
          <?= $signature($approver['full_name'], $approver['signed_at'], 'Approver') ?>
        <?php endforeach; ?>
      </div>
        <?php elseif ($req['approver']): ?>
      <div class="signatures"><?= $signature($req['approver'], $req['reviewed_at'], 'Approver') ?></div>
        <?php endif; ?>
        <div class="signatures">
          <?= $signature($req['custodian'], $req['processed_at'], 'Property custodian') ?>
          <?= $signature($req['fulfiller'], $req['fulfilled_at'], 'Maintenance personnel') ?>
          <?= $signature($req['requester'], null, 'Received by (requester)', false) ?>
        </div>
      </section>
    </main>
    </div>
  </div>
  <script>
    window.addEventListener('beforeprint', () => {
      const sheet = document.querySelector('.sheet');
      const acknowledgment = sheet.querySelector('.acknowledgment');
      sheet.style.zoom = '';
      const page = document.createElement('div');
      page.style.cssText = 'position:fixed; visibility:hidden; height:277mm; width:1px;';
      document.body.appendChild(page);
      const pageHeight = page.getBoundingClientRect().height - 24;
      page.remove();
      const sheetRect = sheet.getBoundingClientRect();
      const acknowledgmentRect = acknowledgment.getBoundingClientRect();
      if (sheetRect.height > pageHeight) {
        const contentHeight = acknowledgmentRect.top - sheetRect.top;
        const contentLimit = contentHeight <= pageHeight ? pageHeight : 2 * pageHeight - acknowledgmentRect.height - 24;
        sheet.style.zoom = Math.min(1, contentLimit / contentHeight, pageHeight / acknowledgmentRect.height);
      }
    });
    window.addEventListener('afterprint', () => {
      document.querySelector('.sheet').style.zoom = '';
    });
  </script>
</body>
</html>
