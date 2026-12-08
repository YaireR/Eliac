<?php

header('Content-Type:application/json');

include_once('../core/initialize.php');

require_method('POST');
require_api_key();

set_time_limit(0);

// Optional: ?limit=100 (most to add, up to 5000) and ?country=en:united-states
$limit = min(max((int)($_GET['limit'] ?? 1000), 1), 5000);
$country = isset($_GET['country']) && is_string($_GET['country']) ? trim($_GET['country']) : '';

// Turns whatever was sent into a list of [code, product] pairs
function normalize($item)
{
    if (is_array($item) && isset($item['product']) && is_array($item['product'])) {
        return ['code' => (string)($item['code'] ?? $item['product']['code'] ?? ''), 'product' => $item['product']];
    }
    return ['code' => is_array($item) ? (string)($item['code'] ?? '') : '', 'product' => is_array($item) ? $item : null];
}

function items_from_decoded($d)
{
    if (isset($d['products']) && is_array($d['products'])) {
        $d = $d['products'];
    }
    if (!array_is_list($d)) {
        $d = [$d];
    }
    foreach ($d as $item) {
        yield normalize($item);
    }
}

// One product, an array of products, {"products": [...]}, or one product per line
function items_from_text($raw)
{
    $raw = trim($raw);
    if ($raw === '') {
        respond(400, ['Message' => 'Empty request body']);
    }
    $d = json_decode($raw, true);
    if (is_array($d)) {
        yield from items_from_decoded($d);
        return;
    }
    foreach (preg_split('/\R/', $raw) as $line) {
        if (trim($line) !== '') {
            yield normalize(json_decode($line, true));
        }
    }
}

// .json, .jsonl or .jsonl.gz, read a line at a time
function items_from_file($path)
{
    $h = gzopen($path, 'rb');
    if (!$h) {
        respond(400, ['Message' => 'Could not open the uploaded file']);
    }
    $first = gzgets($h);
    if ($first === false) {
        respond(400, ['Message' => 'The uploaded file is empty']);
    }
    $d = json_decode($first, true);
    if (is_array($d)) {
        yield from items_from_decoded($d);
        while (($line = gzgets($h)) !== false) {
            if (trim($line) !== '') {
                yield normalize(json_decode($line, true));
            }
        }
    } else {
        // Pretty-printed JSON spans many lines, so read it all (up to 50 MB)
        $text = $first;
        while (!gzeof($h) && strlen($text) < 50 * 1024 * 1024) {
            $text .= gzread($h, 65536);
        }
        yield from items_from_text($text);
    }
    gzclose($h);
}

function all_items()
{
    if (isset($_FILES['file'])) {
        if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            respond(400, ['Message' => 'Upload failed (error ' . $_FILES['file']['error'] . '). The file may be larger than upload_max_filesize in php.ini.']);
        }
        yield from items_from_file($_FILES['file']['tmp_name']);
    } else {
        yield from items_from_text(file_get_contents('php://input'));
    }
}

$product = new Product($pdo);

$added = 0;
$read = 0;
$skipped = [];
$results = [];

foreach (all_items() as $item) {
    $read++;
    $status = $product->create($item['product'], $item['code'], $country);

    if ($status === 'added') {
        $added++;
    } else {
        $skipped[$status] = ($skipped[$status] ?? 0) + 1;
    }
    if (count($results) < 100) {
        $results[] = ['code' => $item['code'], 'status' => $status];
    }
    if ($added >= $limit) {
        break;
    }
}

respond(200, [
    'Message' => $added > 0 ? 'Products imported' : 'No products were added',
    'read' => $read,
    'added' => $added,
    'skipped' => $skipped,
    'results' => $results,
]);

?>