<?php
$supplier = $finding['supplier'];
$sourceUrl = supplier_source_url($supplier['source_url']);
$logoUrl = supplier_image_url($supplier['logo_url'] ?? null);
$imageUrl = supplier_image_url($supplier['image_url'] ?? null);
$supplierName = trim($supplier['supplier'] ?? '');
$product = trim($supplier['product'] ?? '');
$price = supplier_price_details($supplier);
$stock = supplier_stock_label($supplier);
$stockTone = $stock['label'] === 'Not available' ? 'out' : 'available';
?>
<article class="supplier-product-card">
  <div class="supplier-product-top">
    <span class="supplier-product-icon supplier-image-container" title="<?= $logoUrl !== null ? 'Supplier logo' : 'Supplier logo not provided' ?>">
      <i class="bi bi-shop supplier-image-placeholder" aria-hidden="true"></i>
      <?php if ($logoUrl !== null): ?><img class="supplier-external-image" src="<?= h($logoUrl) ?>" alt="" referrerpolicy="no-referrer" loading="lazy"><?php endif; ?>
    </span>
    <div class="supplier-card-text"><h3 class="supplier-product-name"><?= h($supplierName !== '' ? $supplierName : 'Supplier unknown') ?></h3></div>
  </div>
  <div class="supplier-product-image supplier-image-container">
    <div class="supplier-image-placeholder"><i class="bi bi-image" aria-hidden="true"></i><span class="supplier-image-message"><?= $imageUrl !== null ? 'Loading image' : 'No image' ?></span></div>
    <?php if ($imageUrl !== null): ?><img class="supplier-external-image" src="<?= h($imageUrl) ?>" alt="Product image for <?= h($product !== '' ? $product : $request['item_name']) ?>" referrerpolicy="no-referrer" loading="lazy"><?php endif; ?>
  </div>
  <p class="supplier-product-description supplier-card-text"><?= nl2br(h($product !== '' ? $product : 'Product description not provided')) ?></p>
  <?php if ($stock['label'] !== 'No. of stocks unstated'): ?>
    <div class="supplier-stock supplier-stock-<?= h($stockTone) ?>">
      <i class="bi <?= $stockTone === 'out' ? 'bi-x-circle-fill' : 'bi-box-seam-fill' ?>" aria-hidden="true"></i>
      <div><div class="supplier-stock-caption">Availability</div><div class="supplier-stock-value"><?= h($stock['label']) ?></div></div>
    </div>
  <?php endif; ?>
  <dl class="supplier-product-details"><div class="supplier-price-highlight"><dt><i class="bi bi-tag-fill me-1" aria-hidden="true"></i>Listed unit price</dt><dd class="supplier-product-price"><?= h(supplier_display_price($price['price'])) ?></dd></div></dl>
  <?php if ($price['details'] !== ''): ?><details class="supplier-price-notes"><summary><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Price details</summary><div><?= nl2br(h($price['details'])) ?></div></details><?php endif; ?>
  <div class="supplier-product-footer">
    <?php if ($sourceUrl !== null): ?><a class="btn btn-outline-primary btn-sm rounded-pill px-3" href="<?= h($sourceUrl) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View source</a>
    <?php else: ?><span class="small text-muted">Source link not provided</span><?php endif; ?>
  </div>
</article>
