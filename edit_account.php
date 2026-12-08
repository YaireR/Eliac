<?php
require __DIR__ . "/includes/config.php";
require __DIR__ . "/auth.php";

$account = current_account($pdo);
if (!$account) {
    header("Location: login.php");
    exit;
}
$customerId = (int)$account['customerid'];

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$stmt = $pdo->prepare("SELECT customerusername, customeremail, password_hash FROM customer WHERE customerid = ?");
$stmt->execute([$customerId]);
$current = $stmt->fetch();
if (!$current) {
    header("Location: login.php");
    exit;
}

$username = $current['customerusername'];
$email = $current['customeremail'];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
    $username = isset($_POST['customerusername']) && is_string($_POST['customerusername']) ? trim($_POST['customerusername']) : '';
    $email = isset($_POST['customeremail']) && is_string($_POST['customeremail']) ? trim($_POST['customeremail']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

    if (!hash_equals($_SESSION['csrf'], $csrf)) {
        $errors[] = "Your form expired. Please try again.";
    } elseif (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
        $errors[] = "Usernames are 3 to 30 letters, numbers or underscores.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        $errors[] = "Please provide a valid email address.";
    } elseif ($password === '') {
        $errors[] = "Enter your current password to save changes.";
    } elseif (!password_verify($password, (string)$current['password_hash'])) {
        $errors[] = "Incorrect current password.";
    } else {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM customer WHERE (customerusername = ? OR customeremail = ?) AND customerid <> ?"
        );
        $stmt->execute([$username, $email, $customerId]);

        if ($stmt->fetchColumn() !== false) {
            $errors[] = "That username or email is already used.";
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE customer SET customerusername = ?, customeremail = ? WHERE customerid = ?");
                $stmt->execute([$username, $email, $customerId]);
                $_SESSION['customerusername'] = $username;
                header("Location: profile.php?updated=1");
                exit;
            } catch (PDOException $ex) {
                // Someone else took the name between the check and the save
                $errors[] = $ex->getCode() === '23000'
                    ? "That username or email is already used."
                    : "Something went wrong. Nothing was changed.";
                error_log($ex->getMessage());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Account - Eliac</title>
    <link rel="stylesheet" href="css/popup.css">
    <link rel="stylesheet" href="css/edit_account.css">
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
        <div class="edit-card">
            <h2>Edit Account</h2>

            <form method="post" action="edit_account.php">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <label>Username <span class="req" aria-hidden="true">*</span>
                    <input type="text" name="customerusername" value="<?= e($username) ?>" maxlength="30" required>
                </label>
                <label>Email <span class="req" aria-hidden="true">*</span>
                    <input type="email" name="customeremail" value="<?= e($email) ?>" maxlength="255" required>
                </label>
                <label>Current Password <span class="req" aria-hidden="true">*</span>
                    <input type="password" name="password" autocomplete="current-password" required>
                </label>
                <button type="submit">Save</button>
            </form>
            <p class="links">
                <button><a href="reset_password.php">Edit Password</a></button>
                <button><a href="profile.php">Profile </a></button>
            </p>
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