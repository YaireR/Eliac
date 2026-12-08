<?php

require __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerEmail = filter_var(trim($_POST['customeremail'] ?? ''), FILTER_SANITIZE_EMAIL);
    $customerUsername = trim(str_replace(["\r", "\n"], '', $_POST['customerusername'] ?? ''));

    if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
        echo "Invalid email address.";
        exit;
    }

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = ''; //your email
        $mail->Password   = ''; //your password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = 465;

       
        $mail->setFrom('', 'Eliac');
        
        $mail->addAddress($customerEmail, $customerUsername);

        $mail->isHTML(true);
        $mail->Subject = "Account Authentication";
        $mail->Body    = "Hello " . htmlspecialchars($customerUsername) . ",<br><br>Here is your authentication details in <b>bold!</b>";
        $mail->AltBody = "Hello " . $customerUsername . ", Here is your authentication details.";

        $mail->send();

        echo "Message sent to " . htmlspecialchars($customerEmail);

    } catch (Exception $e) {
        echo "Email send failed due to: " . $mail->ErrorInfo;
    }
}
?>
