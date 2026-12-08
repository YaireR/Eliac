<?php

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

//Reads the role from the database on every request, so changes apply immediately.
function current_account(PDO $pdo) {
    if (!isset($_SESSION['customerid'])) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT customerid, customerusername, role, store_id FROM customer WHERE customerid = ?");
    $stmt->execute([$_SESSION['customerid']]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
