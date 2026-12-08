<?php
//Log in
//7 days for log in
const remember_days = 3;

function set_remember_cookie($value, $expires)
{
    setcookie('remember_me', $value, [
        'expires' => $expires,
        'path' => '/',
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']),
        'samesite' => 'Lax'
    ]);
}

//Save token and send cookie
function issue_remember_token(PDO $pdo, $customerId)
{
    $token = bin2hex(random_bytes(32));
    $expires = time() + remember_days * 24 * 60 * 60;
    $stmt = $pdo->prepare("UPDATE customer SET rememberMe_hash = ?, rememberMe_expires = ? WHERE customerid = ?");
    $stmt->execute([password_hash($token, PASSWORD_DEFAULT), date('Y-m-d H:i:s', $expires), (int)$customerId]);
    set_remember_cookie((int)$customerId . ':' . $token, $expires);
}

//Logs the visitor in from the cookie when they have no session
function restore_remember_login(PDO $pdo)
{
    if (!empty($_SESSION['customerid']) || empty($_COOKIE['remember_me']) || !is_string($_COOKIE['remember_me'])) {
        return;
    }

    //Cookie format is "id:token"
    $parts = explode(':', $_COOKIE['remember_me'], 2);
    if (count($parts) === 2 && ctype_digit($parts[0]) && $parts[1] !== '') {
        $stmt = $pdo->prepare(
            "SELECT customerid, customerusername, rememberMe_hash FROM customer
             WHERE customerid = ? AND rememberMe_expires > ?"
        );
        $stmt->execute([(int)$parts[0], date('Y-m-d H:i:s')]);
        $customer = $stmt->fetch();

        if ($customer && !empty($customer['rememberMe_hash']) && password_verify($parts[1], $customer['rememberMe_hash'])) {
            session_regenerate_id(true);
            $_SESSION['customerid'] = (int)$customer['customerid'];
            $_SESSION['customerusername'] = $customer['customerusername'];
            // A new token each time, so an old cookie stops working
            issue_remember_token($pdo, $customer['customerid']);
            return;
        }
    }

    //Wrong, expired or tampered with
    set_remember_cookie('', time() - 3600);
}

restore_remember_login($pdo);