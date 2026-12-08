<?php
require __DIR__ . "/includes/config.php";

if (!isset($_SESSION['customerid'])) {
    header("Location: login.php");
    exit;
}

$customerId = $_SESSION['customerid'];
$customer = null;
$error = "";

$stmt = $conn->prepare("SELECT customerusername, customeremail, created_at FROM customer WHERE customerid = ? LIMIT 1");
$stmt->bind_param("i", $customerId);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 1) {
    $customer = $result->fetch_assoc();
} else {
    $error = "User profile could not be found.";
}
$stmt->close();

$date = "";
$hours = "";
$minutes = "";
$seconds = "";

if ($customer && !empty($customer['created_at'])) {
    $dt = new DateTime($customer['created_at']);
    $date = $dt->format('F j, Y');
    $hours   = $dt->format('H');
    $minutes = $dt->format('i');
    $seconds = $dt->format('s');
}
?>


<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>My Account</title>

    <link rel="stylesheet" href="css/profile.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">

</head>

<body>
    <?php if (!empty($error)): ?>
        <p style="color: red;"><?php echo ($error); ?></p>
    <?php elseif ($customer): ?>
        <header>
            <h1><a href="dashboard.php">Eliac</a></h1>

            <nav>
                <ul>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="logout.php">Sign Out</a></li>
                </ul>
            </nav>
        </header>

        <hr>
        <main>
            <div class="account-card">
                <div class="h2">
                    <h2>My Account</h2>

                    <p><strong>Username:</strong> <?php echo ($customer['customerusername']); ?></p>
                    <p><strong>Email:</strong> <?php echo ($customer['customeremail']); ?></p>
                </div>

                <div class="h3">
                    <h3>Account Created</h3>
                    <ul>
                        <li><strong>Date:</strong> <?php echo ($date); ?></li>
                        <li><strong>Hour:</strong> <?php echo ($hours); ?></li>
                        <li><strong>Minute:</strong> <?php echo ($minutes); ?></li>
                        <li><strong>Second:</strong> <?php echo ($seconds); ?></li>
                    </ul>
                </div>

                <button><a href="reset_password.php">Edit Password</a></button>
                <button><a href="edit_account.php">Edit Account</a></button>
            <?php endif; ?>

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