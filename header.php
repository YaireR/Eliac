<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$loggedIn = isset($_SESSION['customerid']);
?>
<header>
    <h1><a href="<?= $loggedIn ? '/eliac/dashboard.php' : '/eliac/index.php' ?>">Eliac</a></h1>
    <nav>
        <ul>
            <!--If user is logged in show this as the header-->
            <?php if ($loggedIn): ?>
                <li><a href="/eliac/dashboard.php">Dashboard</a></li>
                <li><a href="/eliac/profile.php">My Account</a></li>
                <li><a href="/eliac/logout.php">Sign Out</a></li>
                <li><a href ="/eliac/shopping_list.php">Lists</a></li>
                <!--Else show sign up or log in-->
            <?php else: ?>
                <li><a href="/eliac/register.php">Sign Up</a></li>
                <li><a href="/eliac/login.php">Log In</a></li>
            <?php endif; ?>
        </ul>
    </nav>
</header>
