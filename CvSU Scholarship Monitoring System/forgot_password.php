<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/password_reset_mailer.php';

function password_reset_ip_address(): string
{
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ipAddress, FILTER_VALIDATE_IP) ? $ipAddress : 'unknown';
}

function password_reset_rate_limited(int $studentId, string $ipAddress): bool
{
    $studentRequests = db()->prepare(
        'SELECT COUNT(*) FROM student_password_reset
         WHERE student_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
    );
    $studentRequests->execute([$studentId]);
    if ((int)$studentRequests->fetchColumn() >= 3) {
        return true;
    }

    $ipRequests = db()->prepare(
        'SELECT COUNT(*) FROM student_password_reset
         WHERE requested_ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
    );
    $ipRequests->execute([$ipAddress]);

    return (int)$ipRequests->fetchColumn() >= 10;
}

function password_reset_password_is_valid(string $password): bool
{
    return strlen($password) >= 8
        && preg_match('/[A-Z]/', $password) === 1
        && preg_match('/[a-z]/', $password) === 1
        && preg_match('/[0-9]/', $password) === 1;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['new'] ?? '') === '1') {
    unset(
        $_SESSION['password_reset_email'],
        $_SESSION['password_reset_selector'],
        $_SESSION['password_reset_step'],
        $_SESSION['password_reset_notice']
    );
    header('Location: forgot_password.php');
    exit;
}

$mailSettings = password_reset_mail_settings();
$email = is_string($_SESSION['password_reset_email'] ?? null)
    ? $_SESSION['password_reset_email']
    : '';
$step = ($_SESSION['password_reset_step'] ?? '') === 'verify' ? 'verify' : 'request';
$error = '';
$notice = is_string($_SESSION['password_reset_notice'] ?? null)
    ? $_SESSION['password_reset_notice']
    : '';
unset($_SESSION['password_reset_notice']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if (!workspace_csrf_valid()) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'request_code') {
        $submittedEmail = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        if (
            $submittedEmail === ''
            || strlen($submittedEmail) > 120
            || !filter_var($submittedEmail, FILTER_VALIDATE_EMAIL)
        ) {
            $error = 'Enter a valid email address.';
        } elseif ($mailSettings === null) {
            $error = 'Email delivery is not configured. Please contact OSAS.';
        } else {
            $email = $submittedEmail;
            $step = 'verify';
            $_SESSION['password_reset_email'] = $email;
            $_SESSION['password_reset_step'] = 'verify';
            unset($_SESSION['password_reset_selector']);

            $accountQuery = db()->prepare(
                "SELECT student_id, gmail
                 FROM student
                 WHERE gmail = ? AND account_status = 'approved'
                 LIMIT 1"
            );
            $accountQuery->execute([$email]);
            $account = $accountQuery->fetch();

            if ($account && !password_reset_rate_limited((int)$account['student_id'], password_reset_ip_address())) {
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $selector = bin2hex(random_bytes(16));
                $pdo = db();
                $pdo->beginTransaction();

                try {
                    $pdo->prepare(
                        'DELETE FROM student_password_reset
                         WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)'
                    )->execute();
                    $pdo->prepare(
                        'UPDATE student_password_reset
                         SET used_at = NOW()
                         WHERE student_id = ? AND used_at IS NULL'
                    )->execute([(int)$account['student_id']]);

                    $insertReset = $pdo->prepare(
                        'INSERT INTO student_password_reset
                            (student_id, selector, code_hash, requested_ip, expires_at)
                         VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
                    );
                    $insertReset->execute([
                        (int)$account['student_id'],
                        $selector,
                        password_hash($code, PASSWORD_DEFAULT),
                        password_reset_ip_address(),
                    ]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                try {
                    send_password_reset_code($mailSettings, $account['gmail'], $code);
                    $_SESSION['password_reset_selector'] = $selector;
                } catch (\PHPMailer\PHPMailer\Exception $exception) {
                    $pdo->prepare(
                        'UPDATE student_password_reset SET used_at = NOW() WHERE selector = ?'
                    )->execute([$selector]);
                    error_log('Password reset email delivery failed: ' . $exception->getMessage());
                }
            }

            $_SESSION['password_reset_notice'] =
                "For privacy, we can't confirm whether this email is registered. If it belongs to an approved student account and email delivery is available, a code will arrive. Check spam or contact OSAS if it does not.";
            header('Location: forgot_password.php?step=verify');
            exit;
        }
    } elseif ($action === 'reset_password') {
        $email = is_string($_SESSION['password_reset_email'] ?? null)
            ? $_SESSION['password_reset_email']
            : '';
        $code = is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $step = 'verify';

        if (!preg_match('/^[0-9]{6}$/', $code)) {
            $error = 'Enter the 6-digit code from your email.';
        } elseif (!password_reset_password_is_valid($newPassword)) {
            $error = 'Use at least 8 characters, including an uppercase letter, a lowercase letter, and a number.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'The passwords do not match.';
        } elseif (!is_string($_SESSION['password_reset_selector'] ?? null)) {
            $error = 'The code is invalid or expired. Request a new code to try again.';
        } else {
            $selector = $_SESSION['password_reset_selector'];
            $pdo = db();
            $pdo->beginTransaction();

            try {
                $resetQuery = $pdo->prepare(
                    "SELECT r.reset_id, r.student_id, r.code_hash, r.attempt_count
                     FROM student_password_reset r
                     INNER JOIN student s ON s.student_id = r.student_id
                     WHERE r.selector = ?
                       AND r.used_at IS NULL
                       AND r.expires_at > NOW()
                       AND r.attempt_count < 5
                       AND s.account_status = 'approved'
                     LIMIT 1
                     FOR UPDATE"
                );
                $resetQuery->execute([$selector]);
                $reset = $resetQuery->fetch();

                if (!$reset) {
                    $pdo->rollBack();
                    unset($_SESSION['password_reset_selector']);
                    $error = 'The code is invalid or expired. Request a new code to try again.';
                } elseif (!password_verify($code, $reset['code_hash'])) {
                    $attemptCount = (int)$reset['attempt_count'] + 1;
                    $recordAttempt = $pdo->prepare(
                        'UPDATE student_password_reset
                         SET attempt_count = ?, used_at = CASE WHEN ? >= 5 THEN NOW() ELSE used_at END
                         WHERE reset_id = ?'
                    );
                    $recordAttempt->execute([$attemptCount, $attemptCount, (int)$reset['reset_id']]);
                    $pdo->commit();
                    if ($attemptCount >= 5) {
                        unset($_SESSION['password_reset_selector']);
                    }
                    $error = 'The code is invalid or expired. Request a new code to try again.';
                } else {
                    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                    if ($passwordHash === false) {
                        throw new RuntimeException('Unable to hash the new student password.');
                    }

                    $updateStudent = $pdo->prepare(
                        "UPDATE student
                         SET password_hash = ?
                         WHERE student_id = ? AND account_status = 'approved'"
                    );
                    $updateStudent->execute([$passwordHash, (int)$reset['student_id']]);
                    if ($updateStudent->rowCount() !== 1) {
                        throw new RuntimeException('The student password could not be updated.');
                    }

                    $consumeResets = $pdo->prepare(
                        'UPDATE student_password_reset
                         SET used_at = NOW()
                         WHERE student_id = ? AND used_at IS NULL'
                    );
                    $consumeResets->execute([(int)$reset['student_id']]);
                    $pdo->commit();

                    unset(
                        $_SESSION['password_reset_email'],
                        $_SESSION['password_reset_selector'],
                        $_SESSION['password_reset_step']
                    );
                    session_regenerate_id(true);
                    $_SESSION['password_reset_complete'] = true;
                    header('Location: login.php');
                    exit;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }
    } else {
        $error = 'Invalid password reset request.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password · CvSU Bacoor Scholarship Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=17">
</head>
<body class="password-reset-page">
<header class="portal-header">
    <div class="portal-header-inner">
        <a href="index.php" class="portal-brand">
            <img class="portal-brand-logo" src="assets/cvsu-logo.png" alt="Cavite State University logo">
            <span>
                <strong>Cavite State University - Bacoor City Campus</strong>
                <small>Office of Student Affairs and Services (OSAS) · Scholarship &amp; Monitoring System</small>
            </span>
        </a>
        <nav class="portal-header-nav" aria-label="Main navigation">
            <a href="index.php">Scholarship Programs</a>
            <a href="login.php">Login</a>
        </nav>
    </div>
</header>
<main class="password-reset-main">
    <section class="password-reset-card">
        <p class="eyebrow">Student account</p>
        <h1>Reset your password</h1>
        <p class="password-reset-intro">We’ll email you a one-time code so you can create a new password.</p>

        <?php if ($mailSettings === null && $error === ''): ?>
            <p class="form-message error" role="status">Gmail delivery is not configured on this server yet. Please contact OSAS.</p>
        <?php endif; ?>
        <?php if ($error): ?>
            <p class="form-message error" role="alert"><?= e($error) ?></p>
        <?php endif; ?>
        <?php if ($notice): ?>
            <p class="form-message success" role="status"><?= e($notice) ?></p>
        <?php endif; ?>

        <?php if ($step === 'verify'): ?>
            <form method="post" class="password-reset-form">
                <?= workspace_csrf_field() ?>
                <input type="hidden" name="action" value="reset_password">
                <label>Email address
                    <input type="email" value="<?= e($email) ?>" autocomplete="email" readonly>
                </label>
                <label>One-time code
                    <input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="Enter 6-digit code" required>
                </label>
                <label>New password
                    <input type="password" name="new_password" autocomplete="new-password" minlength="8" placeholder="At least 8 characters" required>
                </label>
                <label>Confirm new password
                    <input type="password" name="confirm_password" autocomplete="new-password" minlength="8" placeholder="Re-enter your new password" required>
                </label>
                <button type="submit" class="password-reset-submit">Reset password</button>
            </form>
            <p class="password-reset-resend"><a href="forgot_password.php?new=1">Request a new code</a></p>
        <?php else: ?>
            <form method="post" class="password-reset-form">
                <?= workspace_csrf_field() ?>
                <input type="hidden" name="action" value="request_code">
                <label>Email address
                    <input type="email" name="email" value="<?= e($email) ?>" autocomplete="email" placeholder="Enter your registered email" maxlength="120" required>
                </label>
                <button type="submit" class="password-reset-submit">Send reset code</button>
            </form>
        <?php endif; ?>

        <a class="password-reset-back" href="login.php">Back to login</a>
    </section>
</main>
</body>
</html>
