<?php

require __DIR__.'/includes/config.php';

if(!isset($_GET['token'])){
    die("Incorrect verification link");
}

$id = 1;
$token = $_GET['token'];
$stmt = $conn->prepare("SELECT customerid FROM customer WHERE verify_token=? LIMIT 1");
$stmt->bind_param("s", $token);
$stmt->execute();
$stmt->bind_result($id);


if($stmt->fetch()){
    $stmt->close();
    $stmt2 = $conn->prepare("UPDATE customer SET is_verified=1 WHERE id=? LIMIT 1");
    $stmt2->bind_param("i", $id);
    $stmt2->execute();

    echo "<p style='color:green;'>Email verification complete. Please <a href=login.php>login</a></p>";
}
else{
    echo "<p style='color:red;'>Email verification failed. Expired of broken link.</p>";
}

?>