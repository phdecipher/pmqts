<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('procurement');
require_once __DIR__ . '/../config/db.php';

$id = (int) filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$statement = $conn->prepare('SELECT p.pr_number, p.item_name, p.quantity, p.status, r.req_number, q.supplier_name, q.unit_price, q.unit_price * p.quantity AS total_price, q.source_url, q.notes, q.created_at, q.selected_at, u.full_name AS selector
  FROM tbl_procurement p
  INNER JOIN tbl_procurement_quotations q ON q.procurement_id = p.id AND q.selected_at IS NOT NULL
  LEFT JOIN tbl_requisitions r ON r.id = p.requisition_id
  LEFT JOIN tbl_users u ON u.id = q.selected_by
  WHERE p.id = ? ORDER BY q.selected_at DESC, q.id DESC LIMIT 1');
$statement->bind_param('i', $id);
$statement->execute();
$quote = $statement->get_result()->fetch_assoc();
if (!$quote) {
  http_response_code(404);
  exit('No selected quotation was found for this purchase request.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <base href="<?= APP_BASE_URL ?>/">
  <link href="assets/img/favicon.png" rel="icon">
  <title>Internal quotation - <?= h($quote['pr_number']) ?> - PMQTS</title>
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <style>
    body { background: #eef2f8; color: #23334d; }
    .page { max-width: 850px; margin: 24px auto; padding: 38px; background: #fff; border: 1px solid #dfe6f0; border-top: 5px solid #4154f1; }
    .label { color: #65748b; font-size: .75rem; font-weight: 700; text-transform: uppercase; }
    .value { overflow-wrap: anywhere; }
    @media print { body { background: #fff; } .page { margin: 0; padding: 0; border: 0; max-width: none; } .no-print { display: none; } }
    @media (max-width: 600px) { .page { margin: 12px; padding: 20px; } }
  </style>
</head>
<body>
  <div class="page">
    <div class="d-flex justify-content-between gap-3 mb-4">
      <div><div class="label">Property &amp; Asset Management</div><h1 class="h3 mt-1">Internal quotation</h1></div>
      <button class="btn btn-primary no-print align-self-start" type="button" onclick="window.print()">Print</button>
    </div>
    <div class="alert alert-warning">Staff-prepared comparison based on a manually recorded offer. This is not an official supplier-issued quotation; verify price and availability with the supplier.</div>
    <div class="row g-3 mb-4">
      <div class="col-sm-6"><div class="label">Purchase request</div><div><?= h($quote['pr_number']) ?></div></div>
      <div class="col-sm-6"><div class="label">Requisition</div><div><?= h($quote['req_number'] ?: 'Not linked') ?></div></div>
      <div class="col-sm-6"><div class="label">Supplier</div><div><?= h($quote['supplier_name']) ?></div></div>
      <div class="col-sm-6"><div class="label">Offer recorded</div><div><?= h($quote['created_at']) ?></div></div>
      <div class="col-sm-6"><div class="label">Selected by</div><div><?= h($quote['selector'] ?: 'User not recorded') ?></div></div>
      <div class="col-sm-6"><div class="label">Selected at</div><div><?= h($quote['selected_at']) ?></div></div>
    </div>
    <table class="table table-bordered"><thead><tr><th>Item</th><th>Quantity</th><th>Unit price</th><th>Estimated total</th></tr></thead>
      <tbody><tr><td><?= h($quote['item_name']) ?></td><td><?= (int) $quote['quantity'] ?></td><td>₱<?= number_format((float) $quote['unit_price'], 2) ?></td><td>₱<?= number_format((float) $quote['total_price'], 2) ?></td></tr></tbody>
    </table>
    <div class="mb-3"><div class="label">Source</div><div class="value"><?= h($quote['source_url'] ?: 'Not provided') ?></div></div>
    <?php if ($quote['notes'] !== null): ?><div class="mb-3"><div class="label">Notes</div><div class="value"><?= nl2br(h($quote['notes'])) ?></div></div><?php endif; ?>
    <p class="text-muted small">Purchase request status: <?= h($quote['status']) ?>. Selecting an offer does not approve the request.</p>
    <a class="no-print" href="pages/procurement-quotes.php?id=<?= $id ?>">Back to comparison</a>
  </div>
</body>
</html>
