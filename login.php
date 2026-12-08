<?php
require __DIR__ . "/includes/config.php";

//Already logged in, or just logged back in from the "remember me" cookie
if (!empty($_SESSION['customerid'])) {
    header("Location: dashboard.php");
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identity = trim($_POST['identity']) ?? '';
    $password = $_POST['password'] ?? '';

    if (empty($identity) || empty($password)) {
        $errors[] = "Please fill in all fields.";
    } else {
        $customerid = null;
        $customerusername = '';
        $hash = '';
        $failedAttempts = 0;
        $lastFailedAt = null;

        $stmt = $conn->prepare("SELECT customerid, customerusername, password_hash, failed_attempts, last_failed_at FROM customer WHERE customerusername=? OR customeremail=? LIMIT 1");
        $stmt->bind_param("ss", $identity, $identity);
        $stmt->execute();
        $stmt->bind_result($customerid, $customerusername, $hash, $failedAttempts, $lastFailedAt);

        if ($stmt->fetch()) {
            $stmt->close();
            //Lockout the user for 10 minutes if they have more than 5 failed attempts
            $lockoutTimeMinutes = 10;
            if ($failedAttempts >= 5 && !empty($lastFailedAt)) {
                $lockoutExpiry = strtotime($lastFailedAt) + ($lockoutTimeMinutes * 60);

                if (time() < $lockoutExpiry) {
                    $remainingMinutes = ceil(($lockoutExpiry - time()) / 60);
                    $errors[] = "Account temporarily locked due to too many failed login attempts. Please try again in {$remainingMinutes} minute(s).";
                }
            }

            if (empty($errors)) {
                if (password_verify($password, $hash)) {
                    if (!empty($_POST['rememberMe'])) {
                        issue_remember_token($pdo, $customerid);
                    }

                    $resetStmt = $conn->prepare("UPDATE customer SET failed_attempts = 0, last_failed_at = NULL WHERE customerid = ?");
                    $resetStmt->bind_param("i", $customerid);
                    $resetStmt->execute();
                    $resetStmt->close();

                    session_regenerate_id(true);
                    $_SESSION['customerid'] = $customerid;
                    $_SESSION['customerusername'] = $customerusername;

                    header("Location: dashboard.php");
                    exit;
                } else {
                    $currentTime = date('Y-m-d H:i:s');
                    $updateFailStmt = $conn->prepare("UPDATE customer SET failed_attempts = failed_attempts + 1, last_failed_at = ? WHERE customerid = ?");
                    $updateFailStmt->bind_param("si", $currentTime, $customerid);
                    $updateFailStmt->execute();
                    $updateFailStmt->close();

                    $errors[] = "Invalid username or password.";
                }
            }
        } else {
            $stmt->close();
            $errors[] = "Invalid username or password.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Log In - Eliac</title>
    <link rel="stylesheet" href="css/popup.css">
    <link rel="stylesheet" href="css/login.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">
</head>

<body>

    <?php
    $popupMessages = $errors;
    $popupType = 'error';

    if (isset($_GET['registered'])) {
        $popupMessages = ["User registered, please log in."];
        $popupType = 'success';
    }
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

        <h2>Sign In</h2>

        <form method="post" novalidate>
            <input type="text" name="identity" placeholder="Username" required>
            <input type="password" name="password" placeholder="Password" required>

            <label>
                <input type="checkbox" name="rememberMe" value="1">
                Remember Me
            </label>

            <button type="submit">
                Log In
            </button>

        </form>
    </div>
    <footer>
        <ul>
            <li><a href="footer/terms.php">Terms & Conditions</a></li>
            <li><a href="footer/privacy.php">Privacy Policy</a></li>
            <li><a href="footer/credits.php">Credits</a></li>
            <li><a href="footer/about.php">About</a></li>
        </ul>
        <p>Includes data &copy; <a href="https://world.openfoodfacts.org">Open Food Facts</a> contributors, available under the <a href="https://opendatacommons.org/licenses/odbl/1-0/">Open Database License</a>.</p>
    </footer>

</body>