<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

$programs = db()->query(
    'SELECT scholarship_program_id, program_name FROM scholarship_program
     WHERE is_open=1 ORDER BY program_name'
)->fetchAll();
$degreePrograms = db()->query('SELECT degree_program_id, code, program_name FROM degree_program ORDER BY code')->fetchAll();
$yearLevels = db()->query('SELECT year_level_id, year_level FROM year_level ORDER BY year_level_id')->fetchAll();
$term = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $programId = filter_input(INPUT_POST, 'program_id', FILTER_VALIDATE_INT);
    $degreeProgramId = filter_input(INPUT_POST, 'degree_program_id', FILTER_VALIDATE_INT);
    $yearLevelId = filter_input(INPUT_POST, 'year_level_id', FILTER_VALIDATE_INT);
    $gwa = filter_input(INPUT_POST, 'gwa', FILTER_VALIDATE_FLOAT);
    $units = filter_input(INPUT_POST, 'units_enrolled', FILTER_VALIDATE_INT);
    $income = filter_input(INPUT_POST, 'family_income', FILTER_VALIDATE_FLOAT);

    if (!$term) {
        $error = 'There is no active academic term. Please contact the scholarship coordinator.';
    } elseif (!$programId || !$degreeProgramId || !$yearLevelId || $gwa === false || $gwa < 1 || $gwa > 5 || $units === false || $units < 1 || $income === false || $income < 0) {
        $error = 'Please provide valid application and academic information.';
    } else {
        try {
            db()->beginTransaction();
            $enrollmentStatusId = (int)db()->query(
                "SELECT enrollment_status_id FROM enrollment_status WHERE status_name='Enrolled'"
            )->fetchColumn();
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
            db()->commit();
            flash('Application submitted successfully.');
            redirect('dashboard.php');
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
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Scholarship application</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="../assets/style.css?v=6"></head>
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
    <a href="../index.php">1. Programs</a>
    <a href="../index.php">2. Process &amp; Requirement</a>
    <span class="active">3. Applying</span>
    <a href="dashboard.php?view=applications">4. After Applying</a>
</nav>
<section class="form-wrap">
    <h1>Scholarship application</h1>
    <?php if ($error): ?><p class="form-message error"><?= e($error) ?></p><?php endif; ?>
    <?php if (!$programs): ?><p class="card">There are no scholarships currently open for applications.</p><?php endif; ?>
    <form method="post">
        <label>Scholarship program
            <select name="program_id" required>
                <?php foreach ($programs as $program): ?>
                    <option value="<?= (int)$program['scholarship_program_id'] ?>" <?= (int)$program['scholarship_program_id'] === (int)$selectedProgramId ? 'selected' : '' ?>><?= e($program['program_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Degree program
            <select name="degree_program_id" required>
                <?php foreach ($degreePrograms as $program): ?>
                    <option value="<?= (int)$program['degree_program_id'] ?>"><?= e($program['code'] . ' — ' . $program['program_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Year level
            <select name="year_level_id" required>
                <?php foreach ($yearLevels as $level): ?>
                    <option value="<?= (int)$level['year_level_id'] ?>"><?= e($level['year_level']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Current GWA (1.00–5.00)<input type="number" name="gwa" min="1" max="5" step="0.01" required></label>
        <label>Units enrolled<input type="number" name="units_enrolled" min="1" required></label>
        <label>Annual family income<input type="number" name="family_income" min="0" step="0.01" required></label>
        <label><input type="checkbox" name="cor_submitted"> Certificate of Registration submitted</label>
        <button type="submit" <?= (!$programs || !$term) ? 'disabled' : '' ?>>Submit application</button>
    </form>
    <p><a href="dashboard.php">Back to dashboard</a></p>
</section>
</main>
</body>
</html>
