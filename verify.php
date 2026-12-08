<?php
require __DIR__ . '/includes/config.php';

$token = $_GET['token'] ?? '';
if (!is_string($token) || $token === '') {
    die("Incorrect verification link");
}

$id = null;
$stmt = $conn->prepare("SELECT customerid FROM customer WHERE verify_token = ? LIMIT 1");
$stmt->bind_param("s", $token);
$stmt->execute();
$stmt->bind_result($id);

if ($stmt->fetch()) {
    $stmt->close();
    $stmt2 = $conn->prepare("UPDATE customer SET is_verified = 1, verify_token = NULL WHERE customerid = ?");
    $stmt2->bind_param("i", $id);
    $stmt2->execute();
    $stmt2->close();

    echo "<p style='color:green;'>Email verification complete. Please <a href='login.php'>log in</a>.</p>";
} else {
    $stmt->close();
    echo "<p style='color:red;'>Email verification failed. Expired or broken link.</p>";
}
