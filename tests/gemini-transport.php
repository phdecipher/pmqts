<?php
namespace GeminiTransportTest;

const CURLOPT_POST = 1;
const CURLOPT_POSTFIELDS = 2;
const CURLOPT_HTTPHEADER = 3;
const CURLOPT_CONNECTTIMEOUT = 4;
const CURLOPT_TIMEOUT = 5;
const CURLOPT_FOLLOWLOCATION = 6;
const CURLOPT_WRITEFUNCTION = 7;
const CURLINFO_HTTP_CODE = 8;
const CURLE_OPERATION_TIMEDOUT = 28;

$scenario = '';
$options = [];

function curl_init($url) { return new \stdClass(); }
function curl_setopt_array($curl, $settings) { global $options; $options = $settings; }
function curl_exec($curl) {
    global $scenario, $options;
    if ($scenario === 'oversized') {
        ($options[CURLOPT_WRITEFUNCTION])($curl, str_repeat('x', 1000001));
    }
    if ($scenario === 'success') {
        $response = ['status' => 'completed', 'steps' => [
            ['type' => 'google_search_call'],
            ['type' => 'google_search_result', 'result' => [['search_suggestions' => '<a href="https://www.google.com/search?q=sample">Search</a>']]],
            ['type' => 'model_output', 'content' => [[
                'type' => 'text', 'text' => 'Synthetic result',
                'annotations' => [['type' => 'url_citation', 'url' => 'https://example.com', 'title' => 'Source']],
            ]]],
        ]];
        ($options[CURLOPT_WRITEFUNCTION])($curl, json_encode($response, JSON_THROW_ON_ERROR));
        return true;
    }
    return false;
}
function curl_getinfo($curl, $option) { global $scenario; return $scenario === 'success' ? 200 : 0; }
function curl_errno($curl) {
    global $scenario;
    return $scenario === 'timeout' ? CURLE_OPERATION_TIMEDOUT : 23;
}
function curl_close($curl) {}

$source = file_get_contents(__DIR__ . '/../config/gemini-search.php');
eval('namespace GeminiTransportTest; use RuntimeException; use JsonException; use DOMDocument; ' . substr($source, 5));
putenv('GEMINI_API_KEY=synthetic-test-key');
putenv('GEMINI_SEARCH_THINKING_LEVEL');
putenv('GEMINI_MODEL');
foreach ([
    'timeout' => 'timed out',
    'oversized' => 'too large',
    'connection' => 'Could not connect',
] as $scenario => $expected) {
    try {
        search_gemini_suppliers('Synthetic item', 1);
        throw new \RuntimeException('Expected a transport failure.');
    } catch (\RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), $expected)) {
            throw $exception;
        }
    }
    if ($options[CURLOPT_TIMEOUT] !== 110 || $options[CURLOPT_CONNECTTIMEOUT] !== 10) {
        throw new \RuntimeException('Unexpected timeout settings.');
    }
    $payload = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    if ($payload['model'] !== 'gemini-4-hydrogen'
        || isset($payload['generation_config'])
        || $payload['tools'] !== [['type' => 'google_search']]
        || $payload['store'] !== false) {
        throw new \RuntimeException('Default search payload was not configured correctly.');
    }
}
putenv('GEMINI_SEARCH_THINKING_LEVEL=medium');
try {
    search_gemini_suppliers('Synthetic item', 1);
    throw new \RuntimeException('Expected a transport failure.');
} catch (\RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Could not connect')) {
        throw $exception;
    }
}
$payload = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
if (($payload['generation_config']['thinking_level'] ?? null) !== 'medium'
    || $payload['tools'] !== [['type' => 'google_search']] || $payload['store'] !== false) {
    throw new \RuntimeException('Opt-in medium search was not configured correctly.');
}
$scenario = 'success';
$result = search_gemini_suppliers('Synthetic item', 1);
if (count($result['blocks']) !== 1 || count($result['suggestions']) !== 1) {
    throw new \RuntimeException('Grounded medium response was not preserved.');
}
putenv('GEMINI_MODEL=custom-model');
try {
    search_gemini_suppliers('Synthetic item', 1);
    throw new \RuntimeException('Expected an invalid configuration error.');
} catch (\RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'configuration is invalid')) {
        throw $exception;
    }
}
putenv('GEMINI_SEARCH_THINKING_LEVEL');
$scenario = 'connection';
try {
    search_gemini_suppliers('Synthetic item', 1);
    throw new \RuntimeException('Expected a transport failure.');
} catch (\RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'Could not connect')) {
        throw $exception;
    }
}
$payload = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
if ($payload['model'] !== 'custom-model' || isset($payload['generation_config'])) {
    throw new \RuntimeException('Custom models must retain their default thinking settings.');
}
echo "Gemini transport tests passed.\n";
