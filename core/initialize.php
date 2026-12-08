<?php

define('SITE_ROOT', dirname(__DIR__)); //eliac
define('INC_PATH', SITE_ROOT . '/includes');
define('CORE_PATH', SITE_ROOT . '/core');

require_once(INC_PATH . '/config.php');
require_once(CORE_PATH . '/product.php');

// Sends a JSON message and stops
function respond($code, array $body)
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

//Database errors are written to the server log, never shown to the caller
set_exception_handler(function ($e) {
    error_log($e->getMessage());
    if (!headers_sent()) {
        header('Content-Type:application/json');
    }
    respond(500, ['Message' => 'Something went wrong']);
});

function require_method($method)
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        respond(405, ['Message' => "Use $method for this request"]);
    }
}

//Only people who know the key can add data
function require_api_key()
{
    if (API_KEY === 'change-this-key') {
        respond(500, ['Message' => 'Set API_KEY in includes/config.php first']);
    }
    $sent = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if (!hash_equals(API_KEY, (string)$sent)) {
        respond(401, ['Message' => 'Missing or wrong X-API-Key header']);
    }
}

?>