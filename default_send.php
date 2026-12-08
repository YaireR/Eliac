<?php

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $customerEmail = filter_var(trim($_POST["customeremail"] ?? ""), FILTER_SANITIZE_EMAIL);

    if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
        echo "Invalid email address.";
        exit;
    }

    $subject = "Account Authentication";
    $message = "Here is your authentication code/link.";

    $headers = "From: yaireruiz@isu.edu\r\n";
    $headers .= "Reply-To: yaireruiz@isu.edu\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

    if (mail($customerEmail, $subject, $message, $headers)) {
        echo "Authentication email sent to " . htmlspecialchars($customerEmail);
    } else {
        echo "Could not send email!";
    }
}

?>
