<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

function password_reset_mail_settings(): ?array
{
    $configPath = __DIR__ . '/mail_config.local.php';
    if (!is_file($configPath)) {
        return null;
    }

    $settings = require $configPath;
    if (!is_array($settings)) {
        return null;
    }

    foreach (['username', 'password', 'from_email'] as $requiredKey) {
        if (!isset($settings[$requiredKey]) || !is_string($settings[$requiredKey]) || trim($settings[$requiredKey]) === '') {
            return null;
        }
    }

    if (!filter_var($settings['from_email'], FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $port = filter_var($settings['port'] ?? 587, FILTER_VALIDATE_INT);
    if ($port === false || $port < 1 || $port > 65535) {
        return null;
    }

    return [
        'host' => is_string($settings['host'] ?? null) ? $settings['host'] : 'smtp.gmail.com',
        'port' => $port,
        'username' => $settings['username'],
        'password' => $settings['password'],
        'from_email' => $settings['from_email'],
        'from_name' => is_string($settings['from_name'] ?? null)
            ? $settings['from_name']
            : 'CvSU OSAS Scholarship Portal',
    ];
}

function send_password_reset_code(array $settings, string $recipient, string $code): void
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $settings['host'];
    $mail->SMTPAuth = true;
    $mail->Username = $settings['username'];
    $mail->Password = $settings['password'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = $settings['port'];
    $mail->Timeout = 15;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($settings['from_email'], $settings['from_name']);
    $mail->addAddress($recipient);
    $mail->isHTML(true);
    $mail->Subject = 'Your CvSU scholarship portal password reset code';
    $mail->Body = '<p>Your one-time password reset code is <strong>'
        . htmlspecialchars($code, ENT_QUOTES, 'UTF-8')
        . '</strong>.</p><p>This code expires in 10 minutes. If you did not request a password reset, you can ignore this email.</p>';
    $mail->AltBody = "Your one-time password reset code is {$code}. It expires in 10 minutes. If you did not request a password reset, you can ignore this email.";
    $mail->send();
}
