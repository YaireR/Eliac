<?php

require __DIR__ . "/includes/config.php";
require __DIR__ . "/password_rules.php";
require __DIR__ . "/send_mail.php";

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerusername = trim($_POST['customerusername'] ?? '');
    $customeremail = trim($_POST['customeremail'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if (!isset($_POST['termsAndConditions'])) {
        $errors[] = "You must agree to terms and conditions to be able to use Eliac";
    }
    if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $customerusername)) {
        $errors[] = "Please provide a username between 3 to 30 characters";
    }
    if (!filter_var($customeremail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please provide a valid form email address";
    }
    if ($problem = password_rules($password)) {
        $errors[] = $problem;
    }
    if ($confirm !== $password) {
        $errors[] = "Passwords did not match";
    }

    //Check for an existing username or email
    if (!$errors) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM customer WHERE customerusername=? OR customeremail=?");
        $stmt->bind_param("ss", $customerusername, $customeremail);
        $stmt->execute();
        $stmt->bind_result($count);
        $stmt->fetch();
        $stmt->close();

        if ($count > 0) {
            $errors[] = "Username or email already exists. Please choose different username or/and email";
        }
    }

    //Create the account and email the verification link
    if (!$errors) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $token = bin2hex(random_bytes(32));

        $stmt = $conn->prepare("INSERT INTO customer(customerusername, customeremail, password_hash, verify_token) VALUES(?, ?, ?, ?)");
        $stmt->bind_param("ssss", $customerusername, $customeremail, $hash, $token);
        $stmt->execute();
        $stmt->close();

        $link = "http://localhost/eliac/verify.php?token=" . urlencode($token);
        $body = "<p>Hi " . htmlspecialchars($customerusername) . ",</p>"
            . "<p>Welcome to Eliac! <a href=\"" . htmlspecialchars($link) . "\">Click here to verify your email</a>.</p>";

        if (!send_mail($customeremail, $customerusername, "Verify your Eliac account", $body)) {
            error_log("Verification email failed for " . $customeremail);
        }

        header("Location: login.php?registered=1");
        exit;
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign Up - Eliac</title>
    <link rel="stylesheet" href="css/popup.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">
    <link rel="stylesheet" href="css/register.css">
</head>

<body>
    <main>
        <?php
        $popupMessages = $errors;
        $popupType = 'error';
        require __DIR__ . '/popup.php';
        ?>
        <header>
            <h1><a href="index.php">Eliac</a></h1>

            <nav>
                <ul>
                    <li><a href="register.php">Sign Up</a></li>
                    <li><a href="login.php">Log In</a></li>
                </ul>
            </nav>
        </header>

        <hr>

        <div class="form-container">
            <h2>Create Account</h2>

            <form method="post" novalidate>
                <small class="hint">Password must contain <?= htmlspecialchars(password_return) ?></small>
                <input type="text" name="customerusername" placeholder="Username">
                <input type="email" name="customeremail" placeholder="Email">
                <input type="password" name="password" placeholder="Password">
                <input type="password" name="confirm" placeholder="Confirm Password">

                <label>
                    <input type="checkbox" name="termsAndConditions" required>
                    <a href="footer/terms.php"> Agree to Terms and Conditions </a>
                </label>

                <button type="submit">Register</button>
            </form>
        </div>
    </main>

    <footer>
        <ul>
            <li><a href="footer/terms.php">Terms & Conditions</a></li>
            <li><a href="footer/privacy.php">Privacy