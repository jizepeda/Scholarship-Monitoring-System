<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

$programs = db()->query(
    'SELECT scholarship_program_id, code, program_name, required_docs_text FROM scholarship_program
     WHERE is_open=1 ORDER BY program_name'
)->fetchAll();
$degreePrograms = db()->query('SELECT degree_program_id, code, program_name FROM degree_program ORDER BY code')->fetchAll();
$yearLevels = db()->query('SELECT year_level_id, year_level FROM year_level ORDER BY year_level_id')->fetchAll();
$term = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();
$selectedProgramId = filter_var(
    $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['program_id'] ?? null) : ($_GET['program_id'] ?? null),
    FILTER_VALIDATE_INT
);
$selectedProgramId = $selectedProgramId ?: 0;
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $openProgramIds = array_map(
        static fn(array $program): int => (int)$program['scholarship_program_id'],
        $programs
    );
    if (!$selectedProgramId || !in_array($selectedProgramId, $openProgramIds, true)) {
        redirect('dashboard.php?view=programs');
    }
}
$stmt = db()->prepare(
    'SELECT degree_program_id, year_level_id, gwa, units_enrolled, cor_submitted
     FROM enrollment WHERE student_id=? AND term_id=?'
);
$stmt->execute([user()['id'], $term ?: 0]);
$enrollment = $stmt->fetch() ?: [];
$csrfField = workspace_csrf_field();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $programId = $selectedProgramId;
    $degreeProgramId = filter_var($_POST['degree_program_id'] ?? null, FILTER_VALIDATE_INT);
    $yearLevelId = filter_var($_POST['year_level_id'] ?? null, FILTER_VALIDATE_INT);
    $gwa = filter_var($_POST['gwa'] ?? null, FILTER_VALIDATE_FLOAT);
    $units = filter_var($_POST['units_enrolled'] ?? null, FILTER_VALIDATE_INT);
    $income = filter_var($_POST['family_income'] ?? null, FILTER_VALIDATE_FLOAT);
    $selectedProgram = null;
    foreach ($programs as $program) {
        if ((int)$program['scholarship_program_id'] === $programId) {
            $selectedProgram = $program;
            break;
        }
    }
    $validDegree = db()->prepare('SELECT code FROM degree_program WHERE degree_program_id=?');
    $validDegree->execute([$degreeProgramId]);
    $degreeCode = $validDegree->fetchColumn();
    $validYear = db()->prepare('SELECT year_level FROM year_level WHERE year_level_id=?');
    $validYear->execute([$yearLevelId]);
    $yearName = $validYear->fetchColumn();

    if (!workspace_csrf_valid()) {
        $error = 'Your form session expired. Reload the page and submit again.';
    } elseif (!$term) {
        $error = 'There is no active academic term. Please contact the scholarship coordinator.';
    } elseif (
        !$selectedProgram || !$degreeProgramId || !$yearLevelId
        || $degreeCode === false || $yearName === false
        || $gwa === false || $gwa === null || $gwa < 1 || $gwa > 5
        || $units === false || $units === null || $units < 1
        || $income === false || $income === null || $income < 0
    ) {
        $error = 'Please provide valid application and academic information.';
    } elseif (
        $selectedProgram['code'] === 'PLDT'
        && ($degreeCode !== 'BSED' || $yearName !== '1st Year')
    ) {
        $error = 'PLDT Gabay Guro is only open to first-year BSED (Education) students.';
    } else {
        try {
            db()->beginTransaction();
            $enrollmentStatusId = db()->query(
                "SELECT enrollment_status_id FROM enrollment_status WHERE status_name='Enrolled'"
            )->fetchColumn();
            if ($enrollmentStatusId === false) {
                throw new RuntimeException('The Enrolled status is not configured.');
            }
            $stmt = db()->prepare(
                'INSERT INTO enrollment
                 (student_id, term_id, degree_program_id, enrollment_status_id, year_level_id, gwa, units_enrolled, cor_submitted)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE degree_program_id=VALUES(degree_program_id),
                 enrollment_status_id=VALUES(enrollment_status_id), year_level_id=VALUES(year_level_id),
                 gwa=VALUES(gwa), units_enrolled=VALUES(units_enrolled), cor_submitted=VALUES(cor_submitted)'
            );
            $stmt->execute([
                user()['id'], $term, $degreeProgramId, $enrollmentStatusId, $yearLevelId,
                $gwa, $units, isset($_POST['cor_submitted']) ? 1 : 0
            ]);

            $stmt = db()->prepare('SELECT enrollment_id FROM enrollment WHERE student_id=? AND term_id=?');
            $stmt->execute([user()['id'], $term]);
            $enrollmentId = (int)$stmt->fetchColumn();

            $stmt = db()->prepare(
                'INSERT INTO application
                 (enrollment_id, scholarship_program_id, application_status_id, family_income, applied_date)
                 VALUES (?, ?, ?, ?, CURDATE())'
            );
            $stmt->execute([$enrollmentId, $programId, status_id('Pending'), $income]);
            $applicationId = (int)db()->lastInsertId();
            $documents = preg_split(
                '/\R/',
                (string)$selectedProgram['required_docs_text'],
                -1,
                PREG_SPLIT_NO_EMPTY
            );
            $documentStmt = db()->prepare(
                "INSERT INTO application_document
                 (application_id, requirement_name, submission_status)
                 VALUES (?, ?, 'Missing')"
            );
            foreach ($documents as $document) {
                $documentStmt->execute([$applicationId, trim($document)]);
            }
            db()->commit();
            workspace_notice('Application submitted successfully.');
            redirect('dashboard.php?view=applications');
        } catch (PDOException $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($exception->getCode() === '23000') {
                $error = 'You have already applied for this scholarship in the active term.';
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
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Scholarship application</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="../assets/style.css?v=15"></head>
<body class="portal-page">
<header class="portal-header">
    <div class="portal-header-inner">
        <a href="../index.php" class="portal-brand">
            <span class="portal-brand-mark">CvSU</span>
            <span>
                <strong>Cavite State University - Bacoor City Campus</strong>
                <small>Office of Student Affairs and Services (OSAS) · Scholarship &amp; Monitoring System</small>
            </span>
        </a>
        <nav class="portal-header-nav" aria-label="Main navigation">
            <a href="../index.php">Scholarship Programs</a>
            <a href="dashboard.php">Student Dashboard</a>
            <a href="../logout.php">Log out</a>
        </nav>
    </div>
</header>
<main class="portal-main">
<nav class="application-steps" aria-label="Scholarship application steps">
    <a href="dashboard.php?view=programs">Scholarship Programs</a>
    <span class="active">Apply</span>
    <a href="dashboard.php?view=applications">My Applications</a>
</nav>
<section class="form-wrap">
    <h1>Scholarship application</h1>
    <?php if ($error): ?><p class="form-message error"><?= e($error) ?></p><?php endif; ?>
    <?php if (!$programs): ?><p class="card">There are no scholarships currently open for applications.</p><?php endif; ?>
    <form method="post">
        <?= $csrfField ?>
        <label>Scholarship program
            <select name="program_id" required>
                <?php foreach ($programs as $program): ?>
                    <option value="<?= (int)$program['scholarship_program_id'] ?>" <?= (int)$program['scholarship_program_id'] === $selectedProgramId ? 'selected' : '' ?>><?= e($program['code'] . ' — ' . $program['program_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Degree program
            <select name="degree_program_id" required>
                <?php foreach ($degreePrograms as $program): ?>
                    <option value="<?= (int)$program['degree_program_id'] ?>" <?= (string)($enrollment['degree_program_id'] ?? '') === (string)$program['degree_program_id'] ? 'selected' : '' ?>><?= e($program['code'] . ' — ' . $program['program_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Year level
            <select name="year_level_id" required>
                <?php foreach ($yearLevels as $level): ?>
                    <option value="<?= (int)$level['year_level_id'] ?>" <?= (string)($enrollment['year_level_id'] ?? '') === (string)$level['year_level_id'] ? 'selected' : '' ?>><?= e($level['year_level']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Current GWA (1.00–5.00)<input type="number" name="gwa" min="1" max="5" step="0.01" value="<?= e((string)($enrollment['gwa'] ?? '')) ?>" required></label>
        <label>Units enrolled<input type="number" name="units_enrolled" min="1" value="<?= e((string)($enrollment['units_enrolled'] ?? '')) ?>" required></label>
        <label>Annual family income<input type="number" name="family_income" min="0" step="0.01" required></label>
        <label><input type="checkbox" name="cor_submitted" <?= !empty($enrollment['cor_submitted']) ? 'checked' : '' ?>> Certificate of Registration submitted</label>
        <button type="submit" <?= (!$programs || !$term) ? 'disabled' : '' ?>>Submit application</button>
    </form>
    <p><a href="dashboard.php">Back to dashboard</a></p>
</section>
</main>
</body>
</html>
