<div class="table-responsive supplier-offers-wrapper"><table class="table align-middle supplier-offers-table" data-paginate data-pagination-label="Search supplier offers pages">
  <thead><tr><th scope="col">Supplier</th><th scope="col">Product</th><th scope="col">Listed unit price</th><th scope="col">Source / price details</th></tr></thead>
  <tbody><?php foreach ($findings as $finding): ?>
    <?php $supplier = $finding['supplier']; $price = supplier_price_details($supplier); $sourceUrl = supplier_source_url($supplier['source_url']); ?>
    <tr>
      <td><?= h(trim($supplier['supplier'] ?? '') ?: 'Supplier unknown') ?></td>
      <td><?= h(trim($supplier['product'] ?? '') ?: 'Product not provided') ?></td>
      <td><?= h(supplier_display_price($price['price'])) ?></td>
      <td><?php if ($sourceUrl !== null): ?><a href="<?= h($sourceUrl) ?>" target="_blank" rel="noopener noreferrer">View source</a><?php else: ?>Source not provided<?php endif; ?><?php if ($price['details'] !== ''): ?><div class="small"><?= nl2br(h($price['details'])) ?></div><?php endif; ?></td>
    </tr>
  <?php endforeach; ?></tbody>
</table></div>
