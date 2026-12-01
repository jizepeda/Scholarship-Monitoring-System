<?php
require_once __DIR__ . '/helpers.php';

$error = '';
$selectedRole = $_POST['role'] ?? 'student';
$login = trim($_POST['login'] ?? '');
$passwordResetNotice = !empty($_SESSION['password_reset_complete'])
    ? 'Your password was reset. Sign in with your new password.'
    : '';
unset($_SESSION['password_reset_complete']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $role = $selectedRole;
    $password = $_POST['password'] ?? '';

    if ($role === 'coordinator') {
        $stmt = db()->prepare('SELECT coordinator_id, full_name, password_hash FROM coordinator WHERE username = ?');
        $stmt->execute([$login]);
        $account = $stmt->fetch();

        if ($account && password_verify($password, $account['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$account['coordinator_id'], 'role' => 'coordinator', 'name' => $account['full_name']];
            header('Location: coordinator/dashboard.php');
            exit;
        }
        $error = 'Invalid coordinator username or password.';
    } elseif ($role === 'student') {
        $stmt = db()->prepare(
            'SELECT student_id, first_name, password_hash, account_status
             FROM student
             WHERE username = ?'
        );
        $stmt->execute([$login]);
        $account = $stmt->fetch();

        if (
            $account
            && $account['account_status'] === 'approved'
            && password_verify($password, $account['password_hash'])
        ) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int)$account['student_id'], 'role' => 'student', 'name' => $account['first_name']];
            header('Location: student/dashboard.php');
            exit;
        }
        $error = $account && $account['account_status'] === 'pending'
            ? 'Your account is waiting for coordinator approval.'
            : 'Invalid student username or password, or account not approved.';
    } else {
        $error = 'Please select Student or Coordinator.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log in · CvSU Bacoor Scholarship Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=17">
</head>
<body class="login-page" data-page="login">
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
                <a class="selected" href="login.php">Login</a>
            </nav>
    </div>
</header>
<main class="login-shell">
    <section class="login-form-panel">
        <div class="login-form">
            <p class="eyebrow">Student / Staff Portal</p>
            <h1 id="loginTitle"><?= $selectedRole === 'coordinator' ? 'Coordinator Login' : 'Student Login' ?></h1>
            <p class="login-subtitle" id="loginSubtitle"><?= $selectedRole === 'coordinator' ? 'Review student applications, verify uploaded documents, and manage scholar accounts.' : 'Sign in to apply for scholarships and track your portal updates.' ?></p>

            <?php if ($error): ?>
                <p class="form-message error" role="alert"><?= e($error) ?></p>
            <?php endif; ?>
            <?php if ($passwordResetNotice): ?>
                <p class="form-message success" role="status"><?= e($passwordResetNotice) ?></p>
            <?php endif; ?>

            <form method="post">
                <fieldset class="role-selector">
                    <legend>Log in as</legend>
                    <label class="role-tab">
                        <input type="radio" name="role" value="student" <?= $selectedRole === 'student' ? 'checked' : '' ?>>
                        <span>Student Login</span>
                    </label>
                    <label class="role-tab">
                        <input type="radio" name="role" value="coordinator" <?= $selectedRole === 'coordinator' ? 'checked' : '' ?>>
                        <span>Coordinator Login</span>
                    </label>
                </fieldset>

                <label>
                    <span id="loginLabel">Username</span>
                    <input type="text" name="login" value="<?= e($login) ?>" placeholder="Enter your username" autocomplete="username" required>
                </label>
                <label>Password
                    <span class="password-wrap">
                        <input type="password" name="password" id="password" placeholder="Enter your password" autocomplete="current-password" required>
                        <button type="button" class="password-toggle" id="passwordToggle" aria-label="Show password" hidden>Show</button>
                    </span>
                </label>
                <button type="submit" class="login-button"><?= $selectedRole === 'coordinator' ? 'Sign In' : 'Sign in to Scholar Portal' ?></button>
            </form>
            <p class="forgot-link" id="forgotPasswordLink" <?= $selectedRole === 'coordinator' ? 'hidden' : '' ?>><a href="forgot_password.php">Forgot password?</a></p>
            <p class="account-link" id="accountLink" <?= $selectedRole === 'coordinator' ? 'hidden' : '' ?>>Don't have an account? <a href="register.php">Apply now!</a></p>
        </div>
    </section>

    <section class="login-visual-panel">
        <div class="max-w-sm">
            <span class="large-mark">CvSU</span>
            <p>Cavite State University</p>
            <h2>Bacoor City Campus</h2>
            <p>Access scholarship application updates and student monitoring services through the Office of Student Affairs and Services.</p>
        </div>
    </section>
</main>
<script src="assets/app.js?v=8" defer></script>
</body>
</html>
