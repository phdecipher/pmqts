<?php

function supplier_cache_item_key(string $itemName): string
{
    return hash('sha256', mb_strtolower(trim($itemName), 'UTF-8'), true);
}

function supplier_cache_finding_key(array $supplier): string
{
    $name = trim($supplier['supplier'] ?? '');
    $product = trim($supplier['product'] ?? '');
    $source = supplier_source_url($supplier['source_url'] ?? null);
    if ($name === '' || $product === '' || $source === null) {
        return random_bytes(32);
    }
    return hash('sha256', json_encode([mb_strtolower($name, 'UTF-8'), mb_strtolower($product, 'UTF-8'), $source], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true);
}

function save_supplier_findings(mysqli $conn, string $itemName, array $blocks): int
{
    $itemKey = supplier_cache_item_key($itemName);
    $count = 0;
    $conn->begin_transaction();
    try {
        $statement = $conn->prepare("INSERT INTO tbl_supplier_search_cache (item_key, finding_key, finding_json, summary, citations_json, suggestions_json) VALUES (?, ?, ?, '', '[]', '[]') ON DUPLICATE KEY UPDATE finding_json = VALUES(finding_json), searched_at = CURRENT_TIMESTAMP");
        $existing = $conn->prepare('SELECT finding_json FROM tbl_supplier_search_cache WHERE item_key = ? AND finding_key = ? FOR UPDATE');
        foreach ($blocks as $block) {
            $structured = parse_supplier_cards($block['text']);
            if ($structured === null) continue;
            foreach ($structured['suppliers'] as $supplier) {
                if (!supplier_has_listed_unit_price($supplier['unit_price'])) continue;
                $findingKey = supplier_cache_finding_key($supplier);
                $fields = array_intersect_key($supplier, array_flip(['supplier', 'product', 'unit_price', 'source_url']));
                $image = supplier_image_url($supplier['image_url'] ?? null);
                if ($image === null) {
                    $existing->bind_param('ss', $itemKey, $findingKey);
                    $existing->execute();
                    $row = $existing->get_result()->fetch_assoc();
                    if ($row) {
                        $previous = json_decode($row['finding_json'], true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($previous)) throw new RuntimeException('Invalid cached supplier finding.');
                        $image = supplier_image_url($previous['image_url'] ?? null);
                    }
                }
                if ($image !== null) $fields['image_url'] = $image;
                $json = json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $statement->bind_param('sss', $itemKey, $findingKey, $json);
                $statement->execute();
                $count++;
            }
        }
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    return $count;
}

function load_supplier_findings(mysqli $conn, string $itemName): array
{
    $key = supplier_cache_item_key($itemName);
    $statement = $conn->prepare('SELECT finding_json FROM tbl_supplier_search_cache WHERE item_key = ? ORDER BY searched_at DESC, id DESC');
    $statement->bind_param('s', $key);
    $statement->execute();
    $findings = [];
    foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $supplier = json_decode($row['finding_json'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($supplier)) throw new RuntimeException('Invalid cached supplier finding.');
        foreach (['supplier', 'product', 'unit_price', 'source_url'] as $field) {
            if (!array_key_exists($field, $supplier) || (!is_string($supplier[$field]) && $supplier[$field] !== null)) {
                throw new RuntimeException('Invalid cached supplier finding field.');
            }
        }
        if (!supplier_has_listed_unit_price($supplier['unit_price'])) continue;
        $fields = array_intersect_key($supplier, array_flip(['supplier', 'product', 'unit_price', 'source_url']));
        $image = supplier_image_url($supplier['image_url'] ?? null);
        if ($image !== null) $fields['image_url'] = $image;
        $findings[] = ['supplier' => $fields];
    }
    return sort_supplier_findings($findings);
}

function supplier_average_estimate(array $suppliers, int $quantity): ?array
{
    if ($quantity < 1) throw new InvalidArgumentException('Purchase quantity must be positive.');
    $count = 0;
    $average = 0.0;
    foreach ($suppliers as $supplier) {
        $price = supplier_php_price($supplier['unit_price'] ?? null);
        if ($price === null) continue;
        $count++;
        $average += ($price - $average) / $count;
    }
    if ($count === 0) return null;
    $total = $average * $quantity;
    if (!is_finite($total)) throw new RuntimeException('Supplier estimate exceeds the supported range.');
    return ['total' => $total, 'count' => $count];
}

function purchase_request_supplier_estimate(array $request, array $suppliers): ?array
{
    if ($request['has_selected_offer']) return null;
    return supplier_average_estimate($suppliers, (int) $request['quantity']);
}

function load_supplier_estimates(mysqli $conn, array $itemNames): array
{
    $keys = [];
    foreach ($itemNames as $itemName) {
        $key = supplier_cache_item_key($itemName);
        $keys[bin2hex($key)] = $key;
    }
    if (!$keys) return [];
    $grouped = [];
    foreach (array_chunk(array_values($keys), 500) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $statement = $conn->prepare("SELECT item_key, finding_json FROM tbl_supplier_search_cache WHERE item_key IN ($placeholders)");
        $types = str_repeat('s', count($chunk));
        $statement->bind_param($types, ...$chunk);
        $statement->execute();
        $result = $statement->get_result();
        while ($row = $result->fetch_assoc()) {
            $supplier = json_decode($row['finding_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($supplier) || !array_key_exists('unit_price', $supplier)
                || (!is_string($supplier['unit_price']) && $supplier['unit_price'] !== null)) {
                throw new RuntimeException('Invalid cached supplier price.');
            }
            $grouped[bin2hex($row['item_key'])][] = $supplier;
        }
    }
    return $grouped;
}
