<?php
$supplier = $finding['supplier'];
$sourceUrl = supplier_source_url($supplier['source_url']);
$imageUrl = supplier_image_url($supplier['image_url'] ?? null);
$product = trim($supplier['product'] ?? '') ?: 'Product not provided';
?>
<article class="supplier-product-card" data-search-text="<?= h(trim($supplier['supplier'] ?? '') . ' ' . $product) ?>">
  <div class="supplier-product-label">Supplier</div>
  <h3 class="supplier-product-name"><?= h(trim($supplier['supplier'] ?? '') ?: 'Supplier unknown') ?></h3>
  <div class="supplier-product-image supplier-image-container">
    <div class="supplier-image-placeholder"><i class="bi bi-image" aria-hidden="true"></i><span class="supplier-image-message"><?= $imageUrl !== null ? 'Loading product image' : 'Product image link not provided' ?></span></div>
    <?php if ($imageUrl !== null): ?><img class="supplier-external-image" src="<?= h($imageUrl) ?>" alt="Product image for <?= h($product) ?>" referrerpolicy="no-referrer" loading="lazy"><?php endif; ?>
  </div>
  <dl class="supplier-product-details">
    <div><dt>Product</dt><dd><?= h($product) ?></dd></div>
    <div class="supplier-price-highlight"><dt><i class="bi bi-tag-fill me-1" aria-hidden="true"></i>Listed unit price</dt><dd class="supplier-product-price"><?= h(supplier_display_price($supplier['unit_price'] ?? null)) ?></dd></div>
  </dl>
  <div class="supplier-product-footer">
    <?php if ($sourceUrl !== null): ?><a class="btn btn-outline-primary btn-sm rounded-pill px-3" href="<?= h($sourceUrl) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>View source</a>
    <?php else: ?><span class="small text-muted">Source link not provided</span><?php endif; ?>
  </div>
</article>
