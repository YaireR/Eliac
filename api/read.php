<?php

header('Access-Control-Allow-Origin:*');
header('Content-Type:application/json');

include_once('../core/initialize.php');
require_method('GET');

$q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$limit = min(max((int)($_GET['limit'] ?? 20), 1), 100);
$offset = max((int)($_GET['offset'] ?? 0), 0);

$product = new Product($pdo);
$rows = $product->read($q, $limit, $offset);

if ($rows) {
    respond(200, ['data' => $rows]);
} else {
    respond(200, ['Message' => 'No products found']);
}

?>