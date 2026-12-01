<?php
require_once __DIR__ . '/helpers.php';

$authenticatedUser = user();
if ($authenticatedUser) {
    redirect($authenticatedUser['role'] === 'coordinator'
        ? 'coordinator/dashboard.php'
        : 'student/dashboard.php?view=programs');
}

if (!isset($_SESSION['registration_csrf'])) {
    $_SESSION['registration_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['registration_csrf'];
$activeTerm = db()->query(
    'SELECT term_id, school_year, semester FROM academic_term WHERE is_active=1 LIMIT 1'
)->fetch();
$degreePrograms = db()->query(
    'SELECT degree_program_id, code, program_name FROM degree_program ORDER BY code'
)->fetchAll();
$yearLevels = db()->query(
    'SELECT year_level_id, year_level FROM year_level ORDER BY year_level_id'
)->fetchAll();
$form = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$error = '';
$initialStep = 1;

$read = static function (string $key) use ($form): string {
    return isset($form[$key]) && is_string($form[$key]) ? trim($form[$key]) : '';
};
$usernameFor = static function (string $studentNo, string $firstName): string {
    $name = preg_replace('/[^A-Za-z0-9]/', '', $firstName);
    return $studentNo . strtolower($name ?? '');
};
$usernamePreview = $usernameFor($read('student_no'), $read('first_name'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentNo = $read('student_no');
    $firstName = $read('first_name');
    $lastName = $read('last_name');
    $middleName = $read('middle_name');
    $sex = $read('sex');
    $birthDate = $read('birth_date');
    $degreeProgramId = filter_var($form['degree_program_id'] ?? null, FILTER_VALIDATE_INT);
    $yearLevelId = filter_var($form['year_level_id'] ?? null, FILTER_VALIDATE_INT);
    $address = $read('address');
    $gmail = $read('gmail');
    $contactNo = $read('contact_no');
    $password = is_string($form['password'] ?? null) ? $form['password'] : '';
    $confirmPassword = is_string($form['confirm_password'] ?? null) ? $form['confirm_password'] : '';
    $dateParts = explode('-', $birthDate);
    $validBirthDate = count($dateParts) === 3
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate)
        && checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0])
        && $birthDate <= date('Y-m-d');

    if (
        !isset($form['_registration_csrf']) || !is_string($form['_registration_csrf'])
        || !hash_equals($csrfToken, $form['_registration_csrf'])
    ) {
        $error = 'Your registration session expired. Reload the page and try again.';
    } elseif (
        $firstName === '' || strlen($firstName) > 80
        || $lastName === '' || strlen($lastName) > 80
        || strlen($middleName) > 80
        || !in_array($sex, ['Male', 'Female', 'Other'], true)
        || !$validBirthDate
    ) {
        $error = 'Complete the required personal information with valid details.';
    } else {
        $initialStep = 2;
        if (
            !preg_match('/^\d{5,12}$/', $studentNo)
            || !$degreeProgramId || !$yearLevelId
            || !$activeTerm
        ) {
            $error = !$activeTerm
                ? 'There is no active academic term. Please contact OSAS.'
                : 'Enter a valid student number, course, and year level.';
        } else {
            $degreeStmt = db()->prepare('SELECT degree_program_id FROM degree_program WHERE degree_program_id=?');
            $degreeStmt->execute([$degreeProgramId]);
            $yearStmt = db()->prepare('SELECT year_level_id FROM year_level WHERE year_level_id=?');
            $yearStmt->execute([$yearLevelId]);
            if ($degreeStmt->fetchColumn() === false || $yearStmt->fetchColumn() === false) {
                $error = 'Choose a valid course and year level.';
            } else {
                $initialStep = 3;
                if (
                    $address === '' || strlen($address) > 255
                    || !filter_var($gmail, FILTER_VALIDATE_EMAIL) || strlen($gmail) > 120
                    || $contactNo === '' || strlen($contactNo) > 20
                ) {
                    $error = 'Enter a valid address, email address, and phone number.';
                } else {
                    $initialStep = 4;
                    if (
                        strlen($password) < 8 || !preg_match('/[A-Z]/', $password)
                        || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)
                    ) {
                        $error = 'Use at least 8 characters with uppercase, lowercase, and a number.';
                    } elseif ($password !== $confirmPassword) {
                        $error = 'The passwords do not match.';
                    } else {
                        $duplicate = db()->prepare(
                            'SELECT student_no, username, gmail, contact_no FROM student
                             WHERE student_no=? OR username=? OR gmail=? OR contact_no=? LIMIT 1'
                        );
                        $duplicate->execute([$studentNo, $usernamePreview, $gmail, $contactNo]);
                        $existingAccount = $duplicate->fetch();
                        if ($existingAccount) {
                            $initialStep = $existingAccount['student_no'] === $studentNo
                                || $existingAccount['username'] === $usernamePreview ? 2 : 3;
                            $error = 'An account already uses that student number, username, email, or phone number.';
                        } else {
                            $enrollmentStatusId = db()->query(
                                "SELECT enrollment_status_id FROM enrollment_status WHERE status_name='Enrolled'"
                            )->fetchColumn();
                            if ($enrollmentStatusId === false) {
                                throw new RuntimeException('The Enrolled status is not configured.');
                            }

                            try {
                                db()->beginTransaction();
                                $stmt = db()->prepare(
                                    "INSERT INTO student
                                     (student_no, username, last_name, first_name, middle_name, sex, birth_date,
                                      address, contact_no, gmail, password_hash, account_status)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved')"
                                );
                                $stmt->execute([
                                    $studentNo,
                                    $usernamePreview,
                                    $lastName,
                                    $firstName,
                                    $middleName !== '' ? $middleName : null,
                                    $sex,
                                    $birthDate,
                                    $address,
                                    $contactNo,
                                    $gmail,
                                    password_hash($password, PASSWORD_DEFAULT)
                                ]);
                                $studentId = (int)db()->lastInsertId();

                                $stmt = db()->prepare(
                                    'INSERT INTO enrollment
                                     (student_id, term_id, degree_program_id, enrollment_status_id, year_level_id,
                                      gwa, units_enrolled, cor_submitted)
                                     VALUES (?, ?, ?, ?, ?, NULL, NULL, 0)'
                                );
                                $stmt->execute([
                                    $studentId,
                                    (int)$activeTerm['term_id'],
                                    $degreeProgramId,
                                    (int)$enrollmentStatusId,
                                    $yearLevelId
                                ]);
                                db()->commit();
                                session_regenerate_id(true);
                                $_SESSION['user'] = [
                                    'id' => $studentId,
                                    'role' => 'student',
                                    'name' => $firstName
                                ];
                                workspace_notice('Your account is ready. Choose a scholarship program to apply.');
                                redirect('student/dashboard.php?view=programs');
                            } catch (PDOException $exception) {
                                if (db()->inTransaction()) {
                                    db()->rollBack();
                                }
                                if ($exception->getCode() === '23000') {
                                    $error = 'An account already uses that student number, username, email, or phone number.';
                                } else {
                                    throw $exception;
                                }
                            } catch (Throwable $exception) {
                                if (db()->inTransaction()) {
                                    db()->rollBack();
                                }
                                throw $exception;
                            }
                        }
                    }
                }
            }
        }
    }
}

$formValue = static function (string $key) use ($form): string {
    return isset($form[$key]) && is_string($form[$key]) ? $form[$key] : '';
};
$activeTermLabel = $activeTerm
    ? $activeTerm['semester'] . ', AY ' . $activeTerm['school_year']
    : 'No active academic term';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Registration · CvSU Bacoor</title>
    <link rel="icon" type="image/png" href="assets/cvsu-logo.png?v=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=17">
</head>
<body class="registration-page student-registration-page" data-page="registration">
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
<main class="student-registration-main">
    <section class="student-registration-shell" data-registration-shell data-initial-step="<?= (int)$initialStep ?>">
        <div class="student-registration-heading">
            <h1>Student Registration</h1>
            <p>Complete your registration to access the scholarship portal.</p>
        </div>
        <?php if ($error): ?><p class="form-message error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <div class="registration-progress-heading">
            <span id="stepLabel">Step 1 of 4</span>
            <span id="progressText">25% Complete</span>
        </div>
        <div class="registration-progress-track"><div id="progressBar" class="registration-progress-bar"></div></div>
        <div class="student-registration-steps" aria-label="Registration steps">
            <div class="student-registration-step" data-step-indicator="1"><span>1</span><small>Personal Information</small></div>
            <div class="student-registration-step" data-step-indicator="2"><span>2</span><small>Academic Information</small></div>
            <div class="student-registration-step" data-step-indicator="3"><span>3</span><small>Contact Information</small></div>
            <div class="student-registration-step" data-step-indicator="4"><span>4</span><small>Account Setup</small></div>
        </div>

        <form method="post" class="student-registration-form">
            <input type="hidden" name="_registration_csrf" value="<?= e($csrfToken) ?>">
            <section class="registration-card step-panel" data-step="1">
                <h2>Personal Information</h2>
                <p class="card-subtitle">Permanent student profile details</p>
                <div class="student-registration-grid">
                    <label>First name *
                        <input id="registrationFirstName" name="first_name" maxlength="80" autocomplete="given-name" value="<?= e($formValue('first_name')) ?>" required>
                    </label>
                    <label>Last name *
                        <input name="last_name" maxlength="80" autocomplete="family-name" value="<?= e($formValue('last_name')) ?>" required>
                    </label>
                    <label>Middle name <span class="registration-optional">(optional)</span>
                        <input name="middle_name" maxlength="80" autocomplete="additional-name" value="<?= e($formValue('middle_name')) ?>">
                    </label>
                    <label>Sex *
                        <select name="sex" required>
                            <option value="">Select sex</option>
                            <?php foreach (['Male', 'Female', 'Other'] as $sex): ?>
                                <option value="<?= e($sex) ?>" <?= $formValue('sex') === $sex ? 'selected' : '' ?>><?= e($sex) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="student-registration-wide">Date of birth *
                        <input type="date" name="birth_date" max="<?= e(date('Y-m-d')) ?>" value="<?= e($formValue('birth_date')) ?>" required>
                    </label>
                </div>
            </section>

            <section class="registration-card step-panel" data-step="2" hidden>
                <h2>Academic Information</h2>
                <p class="card-subtitle">Student-provided details; official records are validated by the Registrar.</p>
                <div class="student-registration-grid">
                    <label>Student number *
                        <input id="registrationStudentNo" name="student_no" inputmode="numeric" pattern="[0-9]{5,12}" minlength="5" maxlength="12" placeholder="e.g., 20261088" value="<?= e($formValue('student_no')) ?>" required>
                        <small class="registration-hint">Enter your student number (5 to 12 digits).</small>
                    </label>
                    <label>Course *
                        <select name="degree_program_id" required>
                            <option value="">Select course</option>
                            <?php foreach ($degreePrograms as $degree): ?>
                                <option value="<?= (int)$degree['degree_program_id'] ?>" <?= $formValue('degree_program_id') === (string)$degree['degree_program_id'] ? 'selected' : '' ?>><?= e($degree['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Year level *
                        <select name="year_level_id" required>
                            <option value="">Select year level</option>
                            <?php foreach ($yearLevels as $year): ?>
                                <option value="<?= (int)$year['year_level_id'] ?>" <?= $formValue('year_level_id') === (string)$year['year_level_id'] ? 'selected' : '' ?>><?= e($year['year_level']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Academic term
                        <input value="<?= e($activeTermLabel) ?>" readonly>
                        <small class="registration-hint">Your account will be linked to the active term.</small>
                    </label>
                </div>
            </section>

            <section class="registration-card step-panel" data-step="3" hidden>
                <h2>Contact Information</h2>
                <p class="card-subtitle">Contact and address details</p>
                <div class="student-registration-grid">
                    <label class="student-registration-wide">Address *
                        <textarea name="address" rows="3" maxlength="255" required><?= e($formValue('address')) ?></textarea>
                        <small class="registration-hint">Your current residential address.</small>
                    </label>
                    <label>Gmail address *
                        <input type="email" name="gmail" maxlength="120" placeholder="student@gmail.com" autocomplete="email" value="<?= e($formValue('gmail')) ?>" required>
                        <small class="registration-hint">Use your school Gmail address to sign in.</small>
                    </label>
                    <label>Phone number *
                        <input type="tel" name="contact_no" maxlength="20" placeholder="09XXXXXXXXX" autocomplete="tel" value="<?= e($formValue('contact_no')) ?>" required>
                        <small class="registration-hint">Your contact phone number.</small>
                    </label>
                </div>
            </section>

            <section class="registration-card step-panel" data-step="4" hidden>
                <h2>Account Setup</h2>
                <p class="card-subtitle">Choose a password for your student portal account.</p>
                <div class="student-registration-grid">
                    <label class="student-registration-wide">Username
                        <input id="registrationUsername" value="<?= e($usernamePreview) ?>" readonly>
                        <small class="registration-hint">Generated from your student number and first name.</small>
                    </label>
                    <label>Password *
                        <input id="registrationPassword" type="password" name="password" minlength="8" autocomplete="new-password" required>
                        <small class="registration-hint">At least 8 characters, including uppercase, lowercase, and a number.</small>
                    </label>
                    <label>Confirm password *
                        <input id="registrationConfirmPassword" type="password" name="confirm_password" minlength="8" autocomplete="new-password" required>
                    </label>
                </div>
            </section>

            <div class="registration-actions student-registration-actions">
                <button id="previousButton" class="secondary-button" type="button" hidden>Previous</button>
                <button id="nextButton" class="primary-button" type="button">Next</button>
                <button id="submitButton" class="primary-button" type="submit" hidden <?= !$activeTerm ? 'disabled' : '' ?>>Submit Registration</button>
            </div>
        </form>
        <p class="registration-login-link">Already have an account? <a href="login.php">Log in</a></p>
    </section>
</main>
<script src="assets/app.js?v=6" defer></script>
</body>
</html>