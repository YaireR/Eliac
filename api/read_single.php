<?php

header('Access-Control-Allow-Origin:*');
header('Content-Type:application/json');

include_once('../core/initialize.php');
require_method('GET');

$upc = isset($_GET['upc']) && is_string($_GET['upc']) ? trim($_GET['upc']) : '';
if ($upc === '') {
    respond(400, ['Message' => 'Missing upc']);
}

$product = new Product($pdo);
$item = $product->read_single($upc);

if ($item) {
    respond(200, $item);
} else {
    respond(404, ['Message' => 'No product found']);
}

?>