<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$host = "localhost";
$user = "root";
$pass = "";
$db = "eliac";

//Api key so not everyone is able to upload into the database
define('API_KEY', 'api-key-is-eliac');

$conn = new mysqli($host, $user, $pass, $db);
//Try connecting to database
if ($conn->connect_error) {
    die("Failed to connect to DB:" . $conn->connect_error);
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    die(json_encode(['Message' => 'Failed to connect to db']));
}

require dirname(__DIR__) . '/remember.php';
