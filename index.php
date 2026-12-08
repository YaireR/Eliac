<?php
require __DIR__ . '/includes/config.php';

//Remembered or already logged in: skip the landing page
if (!empty($_SESSION['customerid'])) {
    header('Location: dashboard.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Eliac</title>
    <link rel="stylesheet" href="css/homepage.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">
</head>

<body>
    <?php require __DIR__ . '/header.php'; ?>
    <hr>
    
    <main class="homepage">
        <form action="dashboard.php" class="search-container">
            <input type="text" name="q" placeholder="Search product to see if it contains any allergens..." class="search-box" required>
            <button type="submit" class="search-btn">
            </button>
        </form>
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