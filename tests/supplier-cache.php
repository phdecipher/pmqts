<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/gemini-search.php';
require_once __DIR__ . '/../config/supplier-cache.php';
function expect_cache(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function h($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
$migration = file_get_contents(__DIR__ . '/../database/migrations/20261129_add_supplier_search_cache.sql');
$conn->query(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $migration));
$supplier = ['supplier' => '<Store>', 'product' => 'Fan', 'unit_price' => 'PHP 200', 'source_url' => 'https://example.com/fan', 'availability' => null, 'price_details' => 'Sale conditions', 'image_url' => 'https://example.com/fan.jpg'];
$block = static fn($items) => ['text' => json_encode(['summary' => 'Notes', 'suppliers' => $items], JSON_THROW_ON_ERROR)];
expect_cache(save_supplier_findings($conn, ' Fan ', [$block([$supplier])]) === 1, 'Finding not saved.');
$unpriced = $supplier;
$unpriced['unit_price'] = null;
expect_cache(save_supplier_findings($conn, 'fan', [$block([$unpriced])]) === 0, 'Unpriced findings should not be saved.');
expect_cache(load_supplier_findings($conn, 'fan')[0]['supplier']['unit_price'] === 'PHP 200', 'An unpriced update must not overwrite a listed price.');
$legacyKey = supplier_cache_item_key('Legacy item');
$findingKey = supplier_cache_finding_key($unpriced);
$legacyJson = json_encode(array_intersect_key($unpriced, array_flip(['supplier', 'product', 'unit_price', 'source_url'])), JSON_THROW_ON_ERROR);
$insert = $conn->prepare("INSERT INTO tbl_supplier_search_cache (item_key, finding_key, finding_json, summary, citations_json, suggestions_json) VALUES (?, ?, ?, '', '[]', '[]')");
$insert->bind_param('sss', $legacyKey, $findingKey, $legacyJson);
$insert->execute();
expect_cache(load_supplier_findings($conn, 'Legacy item') === [], 'Existing unpriced findings should be hidden.');
expect_cache((int) $conn->query('SELECT COUNT(*) AS count FROM tbl_supplier_search_cache')->fetch_assoc()['count'] === 2, 'Hiding an unpriced finding must not delete it.');
$foreign = $unpriced;
$foreign['source_url'] = 'https://example.com/euro';
$foreign['unit_price'] = 'EUR 1.234,56';
expect_cache(save_supplier_findings($conn, 'Legacy item', [$block([$foreign])]) === 1, 'A listed foreign price should be saved.');
expect_cache(load_supplier_findings($conn, 'Legacy item')[0]['supplier']['unit_price'] === 'EUR 1.234,56', 'A listed foreign price should remain visible.');
$supplier['unit_price'] = 'PHP 100';
unset($supplier['image_url']);
$other = $supplier;
$other['source_url'] = 'https://example.com/other';
$other['unit_price'] = 'USD 5';
save_supplier_findings($conn, 'fan', [$block([$supplier, $other])]);
$findings = load_supplier_findings($conn, 'FAN');
expect_cache(count($findings) === 2, 'Expected one update and one new finding.');
expect_cache($findings[0]['supplier']['unit_price'] === 'PHP 100', 'Unexpected sorting or updated price.');
expect_cache(count($findings[0]['supplier']) === 5 && $findings[0]['supplier']['image_url'] === 'https://example.com/fan.jpg', 'Existing image should be retained when a later search has none.');
expect_cache(load_supplier_findings($conn, 'Other') === [], 'Cache must be scoped by item name.');
$groups = load_supplier_estimates($conn, ['Fan', ' FAN ', 'Other']);
$fanKey = bin2hex(supplier_cache_item_key('fan'));
expect_cache(count($groups[$fanKey]) === 2, 'Batch estimate lookup should not duplicate matching item names.');
expect_cache(supplier_average_estimate($groups[$fanKey], 3) === ['total' => 300.0, 'count' => 1], 'Only PHP prices should contribute.');
expect_cache(supplier_average_estimate([
    ['unit_price' => 'PHP 100'], ['unit_price' => '₱200.50'], ['unit_price' => '300 PHP'],
    ['unit_price' => 'USD 1'], ['unit_price' => '50'], ['unit_price' => 'PHP 1,2'],
    ['unit_price' => null],
], 2) === ['total' => (100 + 200.50 + 300) / 3 * 2, 'count' => 3], 'Average must include only unambiguous PHP prices and apply quantity.');
expect_cache(supplier_average_estimate([['unit_price' => 'USD 5'], ['unit_price' => null]], 1) === null, 'No valid PHP price must leave the estimate unchanged.');
expect_cache(supplier_average_estimate([['unit_price' => 'PHP 0']], 2) === ['total' => 0.0, 'count' => 1], 'A zero PHP price must be retained.');
expect_cache(purchase_request_supplier_estimate(['has_selected_offer' => 1, 'quantity' => 3], $groups[$fanKey]) === null, 'A selected offer must take precedence.');
expect_cache(purchase_request_supplier_estimate(['has_selected_offer' => 0, 'quantity' => 3], $groups[$fanKey]) === ['total' => 300.0, 'count' => 1], 'A request without a selected offer should use the supplier average.');
try {
    supplier_average_estimate([], 0);
    throw new RuntimeException('Invalid quantity accepted.');
} catch (InvalidArgumentException $exception) {
    expect_cache(true, 'Invalid quantity rejected.');
}
$row = $conn->query('SELECT finding_json FROM tbl_supplier_search_cache ORDER BY id LIMIT 1')->fetch_assoc();
expect_cache(count(json_decode($row['finding_json'], true, 512, JSON_THROW_ON_ERROR)) === 5, 'Only the requested fields and image should be saved.');
$finding = $findings[0];
ob_start();
include __DIR__ . '/../includes/saved-supplier-card.php';
$html = ob_get_clean();
expect_cache(str_contains($html, '&lt;Store&gt;') && str_contains($html, '₱100') && str_contains($html, 'https://example.com/fan.jpg'), 'Card must show escaped supplier, peso price and image.');
expect_cache(!str_contains($html, 'Search notes') && !str_contains($html, 'Search sources') && !str_contains($html, 'Sale conditions'), 'Card must show only requested fields.');
$finding['supplier']['source_url'] = 'javascript:alert(1)';
ob_start();
include __DIR__ . '/../includes/saved-supplier-card.php';
$html = ob_get_clean();
expect_cache(!str_contains($html, 'href="javascript:'), 'Card must reject unsafe URLs.');
$supplier = $findings[0]['supplier'];
$supplier['availability'] = null;
$supplier['image_url'] = 'javascript:alert(1)';
save_supplier_findings($conn, 'fan', [$block([$supplier])]);
$findings = load_supplier_findings($conn, 'fan');
expect_cache($findings[0]['supplier']['image_url'] === 'https://example.com/fan.jpg', 'Unsafe replacement should not overwrite a valid image.');
$supplier['image_url'] = 'https://example.com/new.jpg';
save_supplier_findings($conn, 'fan', [$block([$supplier])]);
$findings = load_supplier_findings($conn, 'fan');
expect_cache($findings[0]['supplier']['image_url'] === 'https://example.com/new.jpg', 'A new valid image should replace the old image.');
$finding = ['supplier' => $other];
ob_start();
include __DIR__ . '/../includes/saved-supplier-card.php';
$html = ob_get_clean();
expect_cache(str_contains($html, 'Product image link not provided'), 'Missing images should have a placeholder.');
echo "Supplier cache tests passed.\n";
