<?php
require_once __DIR__ . '/helpers.php';

if (!isset($_SESSION['application_csrf'])) {
    $_SESSION['application_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['application_csrf'];
$programs = db()->query(
    'SELECT scholarship_program_id, code, program_name, min_gwa, required_docs_text
     FROM scholarship_program WHERE is_open=1 ORDER BY program_name'
)->fetchAll();

$programId = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? filter_input(INPUT_POST, 'program_id', FILTER_VALIDATE_INT)
    : filter_input(INPUT_GET, 'program_id', FILTER_VALIDATE_INT);
$selectedProgram = null;
foreach ($programs as $program) {
    if ((int)$program['scholarship_program_id'] === (int)$programId) {
        $selectedProgram = $program;
        break;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$selectedProgram) {
    redirect('index.php');
}

$degreePrograms = db()->query('SELECT degree_program_id, code, program_name FROM degree_program ORDER BY code')->fetchAll();
$yearLevels = db()->query('SELECT year_level_id, year_level FROM year_level ORDER BY year_level_id')->fetchAll();
if ($selectedProgram && $selectedProgram['code'] === 'PLDT') {
    $degreePrograms = array_values(array_filter(
        $degreePrograms,
        static fn(array $degree): bool => $degree['code'] === 'BSED'
    ));
    $yearLevels = array_values(array_filter(
        $yearLevels,
        static fn(array $year): bool => $year['year_level'] === '1st Year'
    ));
}
$form = $_POST;
$error = '';
$submitted = filter_input(INPUT_GET, 'submitted', FILTER_VALIDATE_INT) === 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $read = static function (string $key): string {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
    };

    $studentNo = $read('student_no');
    $lastName = $read('last_name');
    $firstName = $read('first_name');
    $middleName = $read('middle_name');
    $sex = $read('sex');
    $birthDate = $read('birth_date');
    $gmail = $read('gmail');
    $contactNo = $read('contact_no');
    $address = $read('address');
    $degreeProgramId = filter_input(INPUT_POST, 'degree_program_id', FILTER_VALIDATE_INT);
    $yearLevelId = filter_input(INPUT_POST, 'year_level_id', FILTER_VALIDATE_INT);

    $dateParts = explode('-', $birthDate);
    $validBirthDate = count($dateParts) === 3
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate)
        && checkdate((int)$dateParts[1], (int)$dateParts[2], (int)$dateParts[0]);

    if (!isset($_POST['_csrf']) || !is_string($_POST['_csrf']) || !hash_equals($csrfToken, $_POST['_csrf'])) {
        $error = 'Your form session expired. Reload the page and submit again.';
    } elseif (!$selectedProgram) {
        $error = 'Choose an open scholarship program before applying.';
    } elseif (
        $studentNo === '' || $lastName === '' || $firstName === '' || $sex === ''
        || $birthDate === '' || $gmail === '' || $contactNo === '' || $address === ''
    ) {
        $error = 'Please complete all required student information.';
    } elseif (!filter_var($gmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid Gmail address.';
    } elseif (!in_array($sex, ['Male', 'Female', 'Other'], true)) {
        $error = 'Please select a valid sex option.';
    } elseif (!$validBirthDate) {
        $error = 'Please enter a valid birth date.';
    } elseif (!$degreeProgramId || !$yearLevelId) {
        $error = 'Select a valid degree program and year level.';
    } else {
        $degreeStmt = db()->prepare('SELECT code FROM degree_program WHERE degree_program_id=?');
        $degreeStmt->execute([$degreeProgramId]);
        $degreeCode = $degreeStmt->fetchColumn();
        $yearStmt = db()->prepare('SELECT year_level FROM year_level WHERE year_level_id=?');
        $yearStmt->execute([$yearLevelId]);
        $yearName = $yearStmt->fetchColumn();
        $termId = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();

        if ($degreeCode === false || $yearName === false) {
            $error = 'Select a valid degree program and year level.';
        } elseif (!$termId) {
            $error = 'There is no active academic term. Please contact the scholarship coordinator.';
        } elseif ($selectedProgram['code'] === 'PLDT' && ($degreeCode !== 'BSED' || $yearName !== '1st Year')) {
            $error = 'PLDT Gabay Guro is only open to first-year BSED (Education) students.';
        } else {
            try {
                db()->beginTransaction();
                $stmt = db()->prepare(
                    "INSERT INTO student
                     (student_no, last_name, first_name, middle_name, sex, birth_date, address,
                      contact_no, gmail, password_hash, account_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'pending')"
                );
                $stmt->execute([
                    $studentNo, $lastName, $firstName, $middleName ?: null, $sex,
                    $birthDate, $address, $contactNo, $gmail
                ]);
                $studentId = (int)db()->lastInsertId();

                $enrollmentStatusId = (int)db()->query(
                    "SELECT enrollment_status_id FROM enrollment_status WHERE status_name='Enrolled'"
                )->fetchColumn();
                $stmt = db()->prepare(
                    'INSERT INTO enrollment
                     (student_id, term_id, degree_program_id, enrollment_status_id, year_level_id,
                      gwa, units_enrolled, cor_submitted)
                     VALUES (?, ?, ?, ?, ?, NULL, NULL, 0)'
                );
                $stmt->execute([
                    $studentId, $termId, $degreeProgramId, $enrollmentStatusId,
                    $yearLevelId
                ]);
                $enrollmentId = (int)db()->lastInsertId();

                $stmt = db()->prepare(
                    'INSERT INTO application
                     (enrollment_id, scholarship_program_id, application_status_id, family_income, applied_date)
                     VALUES (?, ?, ?, NULL, CURDATE())'
                );
                $stmt->execute([
                    $enrollmentId,
                    $selectedProgram['scholarship_program_id'],
                    status_id('Pending')
                ]);
                $applicationId = (int)db()->lastInsertId();

                $documents = preg_split('/\R/', (string)$selectedProgram['required_docs_text'], -1, PREG_SPLIT_NO_EMPTY);
                $documentStmt = db()->prepare(
                    "INSERT INTO application_document
                     (application_id, requirement_name, submission_status)
                     VALUES (?, ?, 'Missing')"
                );
                foreach ($documents as $document) {
                    $documentStmt->execute([$applicationId, trim($document)]);
                }

                db()->commit();
                redirect('apply.php?submitted=1&program_id=' . (int)$selectedProgram['scholarship_program_id']);
            } catch (PDOException $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    $error = 'This student number, Gmail, or contact number already has an application or account. Please contact OSAS.';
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
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Scholarship Application · CvSU Bacoor</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=8">
</head>
<body class="portal-page application-page">
<header class="portal-header">
    <div class="portal-header-inner">
        <a href="index.php" class="portal-brand">
            <span class="portal-brand-mark">CvSU</span>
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

<main class="portal-main">
    <nav class="application-steps" aria-label="Scholarship application steps">
        <a href="index.php">1. Programs</a>
        <a href="<?= $selectedProgram ? 'index.php?program=' . (int)$selectedProgram['scholarship_program_id'] : 'index.php' ?>">2. Process &amp; Requirement</a>
        <?php if ($submitted): ?>
            <span>3. Applying</span>
            <span class="active">4. After Applying</span>
        <?php else: ?>
            <span class="active">3. Applying</span>
            <a href="login.php">4. After Applying</a>
        <?php endif; ?>
    </nav>

    <section class="portal-section application-form">
        <?php if ($submitted): ?>
            <div class="application-success">
                <span class="success-mark">✓</span>
                <p class="eyebrow"><?= e($selectedProgram['code'] ?? 'Scholarship') ?></p>
                <h1>Application Submitted</h1>
                <p>Your application has been recorded. The OSAS Scholarship Unit will verify your information and physical requirements.</p>
                <ol>
                    <li>Bring the required physical documents to the OSAS Scholarship Unit.</li>
                    <li>After your application is approved and documents are verified, the coordinator will create your portal account.</li>
                    <li>Your login credentials will be provided by the coordinator.</li>
                </ol>
                <a class="primary-button" href="index.php">Back to Scholarship Programs</a>
            </div>
        <?php else: ?>
            <?php if ($selectedProgram): ?>
                <a class="application-back-link" href="index.php?program=<?= (int)$selectedProgram['scholarship_program_id'] ?>">‹ &nbsp;Back to <?= e($selectedProgram['code']) ?> Process &amp; Requirements</a>
            <?php endif; ?>
            <div class="section-title">
                <p class="eyebrow"><?= e($selectedProgram['code'] ?? 'Scholarship') ?></p>
                <h1>Online Student Application Sign-Up</h1>
                <p>Fill out your official CvSU Bacoor student record. No password is needed until your physical requirements are verified at OSAS.</p>
            </div>
            <?php if ($error): ?><p class="form-message error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <?php if (!$selectedProgram): ?>
                <p class="empty-state">Choose a scholarship program before applying.</p>
            <?php elseif (!$programs): ?>
                <p class="empty-state">There are no open scholarship programs at this time.</p>
            <?php else: ?>
                <?php if ($selectedProgram['code'] === 'PLDT'): ?>
                    <p class="application-eligibility-note">PLDT Gabay Guro is limited to first-year BSED (Education) students.</p>
                <?php endif; ?>
                <form method="post">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="program_id" value="<?= (int)$selectedProgram['scholarship_program_id'] ?>">
                    <div class="application-fields">
                        <label class="field-third">Student number *<input name="student_no" maxlength="20" placeholder="e.g., 20261088" value="<?= e(is_string($form['student_no'] ?? null) ? $form['student_no'] : '') ?>" required></label>
                        <label class="field-third">Degree program *
                            <select name="degree_program_id" required>
                                <option value="">Choose a course</option>
                                <?php foreach ($degreePrograms as $degree): ?>
                                    <option value="<?= (int)$degree['degree_program_id'] ?>" <?= (string)($form['degree_program_id'] ?? '') === (string)$degree['degree_program_id'] ? 'selected' : '' ?>>
                                        <?= e($degree['code'] . ' — ' . $degree['program_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field-third">Year level *
                            <select name="year_level_id" required>
                                <option value="">Choose year level</option>
                                <?php foreach ($yearLevels as $level): ?>
                                    <option value="<?= (int)$level['year_level_id'] ?>" <?= (string)($form['year_level_id'] ?? '') === (string)$level['year_level_id'] ? 'selected' : '' ?>>
                                        <?= e($level['year_level']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field-third">Last name *<input name="last_name" maxlength="80" value="<?= e(is_string($form['last_name'] ?? null) ? $form['last_name'] : '') ?>" required></label>
                        <label class="field-third">First name *<input name="first_name" maxlength="80" value="<?= e(is_string($form['first_name'] ?? null) ? $form['first_name'] : '') ?>" required></label>
                        <label class="field-third">Middle name<input name="middle_name" maxlength="80" value="<?= e(is_string($form['middle_name'] ?? null) ? $form['middle_name'] : '') ?>"></label>
                        <label class="field-half">Sex *
                            <select name="sex" required>
                                <option value="">Choose</option>
                                <?php foreach (['Female', 'Male', 'Other'] as $option): ?>
                                    <option value="<?= e($option) ?>" <?= ($form['sex'] ?? '') === $option ? 'selected' : '' ?>><?= e($option) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field-half">Birth date *<input type="date" name="birth_date" value="<?= e(is_string($form['birth_date'] ?? null) ? $form['birth_date'] : '') ?>" required></label>
                        <label class="field-half">Personal Gmail address *<input type="email" name="gmail" maxlength="120" placeholder="student@gmail.com" value="<?= e(is_string($form['gmail'] ?? null) ? $form['gmail'] : '') ?>" required></label>
                        <label class="field-half">Mobile contact number *<input name="contact_no" maxlength="20" placeholder="09XXXXXXXXX" value="<?= e(is_string($form['contact_no'] ?? null) ? $form['contact_no'] : '') ?>" required></label>
                        <label class="field-wide">Complete residential address *<input name="address" maxlength="255" placeholder="Barangay, City/Municipality, Cavite" value="<?= e(is_string($form['address'] ?? null) ? $form['address'] : '') ?>" required></label>
                    </div>
                    <div class="portal-actions">
                        <a class="secondary-button" href="<?= $selectedProgram ? 'index.php?program=' . (int)$selectedProgram['scholarship_program_id'] : 'index.php' ?>">Back</a>
                        <button class="primary-button" type="submit">Submit Application</button>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
<footer class="portal-footer">
    <span>Office of Student Affairs and Services (OSAS) — Scholarship Unit</span>
    <span>CvSU Bacoor City Campus</span>
</footer>
</body>
</html>
