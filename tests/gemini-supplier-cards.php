<?php
require_once __DIR__ . '/../config/gemini-search.php';

function expect_supplier_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$supplier = [
    'supplier' => 'Example Store',
    'product' => '16-inch stand fan',
    'unit_price' => 'PHP 1,500',
    'availability' => 'In stock as of today',
    'source_url' => 'https://example.com/fan',
    'price_details' => 'Sale ends Friday',
    'stock_status' => 'in_stock',
    'stock_count' => 4,
    'logo_url' => 'https://example.com/logo.png',
    'image_url' => 'https://example.com/fan.jpg',
];
$json = json_encode(['summary' => 'Verify prices.', 'suppliers' => [$supplier]], JSON_THROW_ON_ERROR);
$parsed = parse_supplier_cards($json);
expect_supplier_test($parsed !== null && $parsed['suppliers'][0] === $supplier, 'Structured result was not preserved.');
expect_supplier_test(parse_supplier_cards("```json\n$json\n```") === $parsed, 'Fenced JSON was not parsed.');
expect_supplier_test(parse_supplier_cards('{"summary":"","suppliers":[]}')['suppliers'] === [], 'Empty result was not preserved.');
expect_supplier_test(parse_supplier_cards('{"summary":"","suppliers":[{"supplier":"Example"}]}') === null, 'Incomplete result was accepted.');
expect_supplier_test(parse_supplier_cards('Plain text response') === null, 'Unstructured response should fall back.');
expect_supplier_test(supplier_source_url('https://example.com/fan') === 'https://example.com/fan', 'Valid source rejected.');
foreach (['javascript:alert(1)', 'https://user:secret@example.com/', '', null] as $unsafe) {
    expect_supplier_test(supplier_source_url($unsafe) === null, 'Unsafe source was accepted.');
}
expect_supplier_test(supplier_image_url('https://example.com/fan.jpg') === 'https://example.com/fan.jpg', 'Valid image rejected.');
foreach (['http://example.com/fan.jpg', 'https://127.0.0.1/image', 'https://localhost/image', 'https://router.local/image', 'javascript:alert(1)', null] as $unsafe) {
    expect_supplier_test(supplier_image_url($unsafe) === null, 'Unsafe image accepted.');
}
expect_supplier_test(supplier_price_details($supplier) === ['price' => 'PHP 1,500', 'details' => 'Sale ends Friday'], 'Price and sale details not separated.');
expect_supplier_test(supplier_price_details(['unit_price' => 'PHP 1,500 sale until Friday']) === ['price' => 'Unknown', 'details' => 'PHP 1,500 sale until Friday'], 'Ambiguous price should remain in details.');
expect_supplier_test(supplier_price_details(['unit_price' => null])['price'] === 'Unknown', 'Missing price should be unknown.');
foreach (['PHP 1,500.00', '₱0', 'USD 5', '20 EUR', '€1.234,56', 'HK$ 100', 'R$100', '1,20', '100'] as $price) {
    expect_supplier_test(supplier_has_listed_unit_price($price), "Listed unit price rejected: $price");
    expect_supplier_test(supplier_price_details(['unit_price' => $price])['price'] === $price, "Listed unit price not displayed: $price");
}
foreach ([null, '', 'Price on request', 'PHP 100-200', 'from PHP 100', 'PHP 100 USD'] as $price) {
    expect_supplier_test(!supplier_has_listed_unit_price($price), 'Missing or ambiguous unit price accepted.');
}
expect_supplier_test(supplier_stock_label($supplier)['label'] === '4 in stock', 'Known stock not displayed.');
expect_supplier_test(supplier_stock_label(['stock_status' => 'in_stock', 'stock_count' => null])['label'] === 'No. of stocks unstated', 'Unstated count not displayed.');
expect_supplier_test(supplier_stock_label(['stock_status' => 'not_available', 'stock_count' => 0])['label'] === 'Not available', 'Unavailable stock not displayed.');
expect_supplier_test(supplier_stock_label(['stock_status' => 'unknown'])['note'] === 'Availability unconfirmed', 'Unknown availability misrepresented.');
expect_supplier_test(supplier_stock_label(['stock_status' => 'not_available', 'stock_count' => 5])['note'] === 'Availability unconfirmed', 'Conflicting stock should be unconfirmed.');
expect_supplier_test(parse_supplier_cards('{"summary":"","suppliers":[{"supplier":"S","product":null,"unit_price":null,"availability":null,"source_url":null,"stock_count":"many"}]}') === null, 'Invalid stock count accepted.');

$response = [
    'status' => 'completed',
    'steps' => [
        ['type' => 'google_search_call'],
        ['type' => 'google_search_result', 'result' => [['search_suggestions' => '<a href="https://www.google.com/search?q=fan">Search</a>']]],
        ['type' => 'model_output', 'content' => [[
            'type' => 'text',
            'text' => $json,
            'annotations' => [['type' => 'url_citation', 'url' => 'https://example.com/fan', 'title' => 'Example source']],
        ]]],
    ],
];
$grounded = parse_gemini_search_response(json_encode($response, JSON_THROW_ON_ERROR));
expect_supplier_test($grounded['blocks'][0]['citations']['https://example.com/fan'] === 'Example source', 'Citation was lost.');
expect_supplier_test(count($grounded['suggestions']) === 1, 'Search suggestion was lost.');
expect_supplier_test(parse_supplier_cards($grounded['blocks'][0]['text']) === $parsed, 'Grounded result did not produce cards.');

$quota = json_encode(['error' => ['details' => [
    ['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'gemini_requests', 'quotaValue' => '5']]],
    ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '30s'],
]]], JSON_THROW_ON_ERROR);
$quotaMessage = gemini_quota_error_message($quota);
expect_supplier_test(!str_contains(strtolower($quotaMessage), 'gemini') && str_contains($quotaMessage, '30s'), 'Quota message should retain retry guidance without exposing model identifiers.');

foreach ([0, 1, 2, 3] as $missing) {
    $incomplete = $response;
    if ($missing === 0) {
        unset($incomplete['steps'][0]);
    } elseif ($missing === 1) {
        unset($incomplete['steps'][1]);
    } elseif ($missing === 2) {
        $incomplete['steps'][2]['content'] = [];
    } else {
        $incomplete['steps'][2]['content'][0]['annotations'] = [];
    }
    try {
        parse_gemini_search_response(json_encode($incomplete, JSON_THROW_ON_ERROR));
        throw new RuntimeException('An incompletely grounded response was accepted.');
    } catch (RuntimeException $exception) {
        expect_supplier_test(str_contains($exception->getMessage(), 'did not return results with sources'), 'Unexpected incomplete grounding error.');
    }
}

echo "Supplier card tests passed.\n";
