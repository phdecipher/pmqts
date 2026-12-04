<?php
require_once __DIR__ . '/../config/gemini-search.php';
function h($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function expect_finding_test(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$prices = ['USD 2', 'PHP 1,200.00', null, '₱90', '100', 'PHP 50', 'PHP 1,2'];
$findings = array_map(fn($price) => ['supplier' => [
    'supplier' => '<Store>', 'product' => 'Fan', 'unit_price' => $price,
    'source_url' => 'javascript:alert(1)', 'stock_status' => 'unknown',
]], $prices);
$findings = sort_supplier_findings($findings);
$sorted = array_map(fn($finding) => $finding['supplier']['unit_price'], $findings);
expect_finding_test($sorted === ['PHP 50', '₱90', 'PHP 1,200.00', 'USD 2', null, '100', 'PHP 1,2'], 'Unexpected price ordering.');
ob_start();
include __DIR__ . '/../includes/supplier-finding-table.php';
$html = ob_get_clean();
expect_finding_test(substr_count($html, '<tr>') === 8, 'Each finding should produce a table row.');
expect_finding_test(str_contains($html, '&lt;Store&gt;') && !str_contains($html, 'href="javascript:'), 'Table must escape names and reject unsafe links.');
expect_finding_test(strpos($html, '₱50') < strpos($html, '₱90'), 'Table should preserve sorted order.');
expect_finding_test(supplier_display_price('1,200.00 PHP') === '₱1,200.00', 'Suffix currency should use the peso sign.');
expect_finding_test(supplier_display_price('PHP 1234567.50') === '₱1,234,567.50', 'Peso prices should use thousands separators and preserve decimals.');
expect_finding_test(supplier_display_price('₱1234') === '₱1,234', 'Peso prices without decimals should be grouped.');
expect_finding_test(supplier_display_price('USD 12345.6') === 'USD 12,345.6', 'Foreign prices should be grouped without changing currency or precision.');
expect_finding_test(supplier_display_price('1234') === '1,234', 'Unlabelled numeric prices should be grouped without adding a currency.');
expect_finding_test(supplier_display_price('USD 5') === 'USD 5' && supplier_display_price('PHP 1,2') === 'PHP 1,2', 'Other and ambiguous prices should not be relabeled.');
expect_finding_test(supplier_display_price('PHP 1000-2000') === 'PHP 1000-2000', 'Price ranges should not be reformatted as a single value.');
$finding = $findings[0];
$request = ['item_name' => 'Fan'];
ob_start();
include __DIR__ . '/../includes/supplier-finding-card.php';
$html = ob_get_clean();
expect_finding_test(!str_contains($html, 'supplier-stock'), 'Unstated availability should not be displayed.');
$finding['supplier']['stock_status'] = 'not_available';
$finding['supplier']['stock_count'] = 0;
ob_start();
include __DIR__ . '/../includes/supplier-finding-card.php';
$html = ob_get_clean();
expect_finding_test(str_contains($html, 'Not available'), 'Explicit unavailability should remain visible.');
echo "Supplier findings tests passed.\n";
