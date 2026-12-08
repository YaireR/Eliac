<?php
require __DIR__ . '/includes/config.php';

$customerid = $_SESSION['customerid'] ?? null;

if ($customerid) {
    $stmt = $conn->prepare(
        "UPDATE customer
         SET rememberMe_hash = NULL,
             rememberMe_expires = NULL
         WHERE customerid = ?"
    );
    $stmt->bind_param("i", $customerid);
    $stmt->execute();
    $stmt->close();
}

setcookie('remember_me', '', [
    'expires'  => time() - 3600,
    'path'     => '/',
    'secure'   => isset($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Lax'
]);

$_SESSION = [];

if (ini_get("session.use_cookies")) {
    $p = session_get_cookie_params();
    //delete the cookie
    setcookie(session_name(), '', time() - 36000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}

session_destroy();
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Signed Out</title>

    <link rel="stylesheet" href="css/signout.css">
    <link rel="stylesheet" href="css/footer.css">
    <link rel="stylesheet" href="css/header.css">

</head>

<body>

    <header>
        <h1><a href="index.php">Eliac</a></h1>

        <nav>
            <ul>
                <li><a href="about.php">About</a></li>
                <li><a href="register.php">Sign Up</a></li>
                <li><a href="login.php">Log In</a></li>
            </ul>
        </nav>
    </header>
    <hr>

    <main>
        <div class="signout-box">
            <h2>You Have Been Signed Out</h2>

            <p>
                Thank you for using Eliac.
            </p>

            <a href="login.php">
                Log In Again
            </a>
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