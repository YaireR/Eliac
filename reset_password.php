<?php
require __DIR__ . "/includes/config.php";
require __DIR__ . "/auth.php";
require __DIR__ . "/password_rules.php";

$account = current_account($pdo);
if (!$account) {
    header("Location: login.php");
    exit;
}
$customerId = (int)$account['customerid'];

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
    $current = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    $new = isset($_POST['newPassword']) && is_string($_POST['newPassword']) ? $_POST['newPassword'] : '';
    $confirm = isset($_POST['confirmPassword']) && is_string($_POST['confirmPassword']) ? $_POST['confirmPassword'] : '';

    if (!hash_equals($_SESSION['csrf'], $csrf)) {
        $errors[] = "Your form expired. Please try again.";
    } elseif ($current === '' || $new === '' || $confirm === '') {
        $errors[] = "Please fill in all fields.";
    } elseif ($new !== $confirm) {
        $errors[] = "The new passwords do not match.";
    } elseif ($problem = password_rules($new)) {
        $errors[] = $problem;
    } elseif ($new === $current) {
        $errors[] = "Choose a password different from your current one.";
    } else {
        $stmt = $pdo->prepare("SELECT password_hash FROM customer WHERE customerid = ?");
        $stmt->execute([$customerId]);
        $hash = (string)$stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            $errors[] = "Incorrect current password.";
        } else {
            // Also ends any "remember me" logins on other devices
            $stmt = $pdo->prepare(
                "UPDATE customer SET password_hash = ?, rememberMe_hash = NULL, rememberMe_expires = NULL,
                 failed_attempts = 0, last_failed_at = NULL WHERE customerid = ?"
            );
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $customerId]);

            setcookie('remember_me', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => isset($_SERVER['HTTPS']),
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            session_regenerate_id(true);
            header("Location: dashboard.php?reset_password=1");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - Eliac</title>
    <link rel="stylesheet" href="css/popup.css">
    <link rel="stylesheet" href="css/reset_password.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">
</head>

<body>
    <?php
    $popupMessages = $errors;
    $popupType = 'error';
    require __DIR__ . '/popup.php';
    require __DIR__ . '/header.php';
    ?>
    <hr>

    <main>
        <div class="reset-card">
            <h2>Reset Password</h2>

            <form method="post" action="reset_password.php">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label>Username
                    <input type="text" value="<?= e($account['customerusername']) ?>" readonly>
                </label>
                <label>Current Password <span class="req" aria-hidden="true">*</span>
                    <input type="password" name="password" autocomplete="current-password" required>
                </label>
                <label>New Password <span class="req" aria-hidden="true">*</span>
                    <input type="password" name="newPassword" minlength="8" autocomplete="new-password" required>
                    <small class="hint"><?= e(password_return) ?></small>
                </label>
                <label>Confirm New Password <span class="req" aria-hidden="true">*</span>
                    <input type="password" name="confirmPassword" minlength="8" autocomplete="new-password" required>
                </label>
                <button type="submit">Reset</button>
            </form>
            <p class="links"><a href="profile.php">Back to My Account</a></p>
        </div>
    </main>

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

</html>