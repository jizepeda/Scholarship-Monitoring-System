<?php
require_once __DIR__ . '/helpers.php';

$programs = db()->query(
    'SELECT scholarship_program_id, code, program_name, implementing_body, start_date, end_date,
            slots_label, retention_rule, required_docs_text, physical_docs_text, important_rules_text
     FROM scholarship_program
     WHERE is_open=1
     ORDER BY program_name'
)->fetchAll();

$announcements = db()->query(
    'SELECT title, content, date_posted FROM announcement
     WHERE is_published=1 AND recipient_student_id IS NULL AND application_id IS NULL
     ORDER BY date_posted DESC LIMIT 5'
)->fetchAll();

$programId = filter_input(INPUT_GET, 'program', FILTER_VALIDATE_INT);
$selectedProgram = null;
if ($programId) {
    foreach ($programs as $program) {
        if ((int)$program['scholarship_program_id'] === $programId) {
            $selectedProgram = $program;
            break;
        }
    }
}

$requiredDocuments = $selectedProgram && $selectedProgram['required_docs_text']
    ? preg_split('/\R/', $selectedProgram['required_docs_text'], -1, PREG_SPLIT_NO_EMPTY)
    : [];
$physicalDocuments = $selectedProgram && $selectedProgram['physical_docs_text']
    ? preg_split('/\R/', $selectedProgram['physical_docs_text'], -1, PREG_SPLIT_NO_EMPTY)
    : [];
$importantRules = $selectedProgram && $selectedProgram['important_rules_text']
    ? preg_split('/\R/', $selectedProgram['important_rules_text'], -1, PREG_SPLIT_NO_EMPTY)
    : [];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CvSU Bacoor Scholarship &amp; Monitoring Portal</title>
    <link rel="icon" type="image/png" href="assets/cvsu-logo.png?v=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=7">
</head>
<body class="portal-page">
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
            <a class="<?= $selectedProgram ? '' : 'selected' ?>" href="index.php">Scholarship Programs</a>
            <a href="login.php">Login</a>
        </nav>
    </div>
</header>

<main class="portal-main">
    <?php if ($selectedProgram): ?>
        <section class="portal-section process-section">
            <a class="back-link" href="index.php">&larr; Back to Scholarship Programs</a>
            <div class="section-title">
                <p class="eyebrow">Process &amp; Requirements</p>
                <h1><?= e($selectedProgram['program_name']) ?></h1>
                <p><?= e($selectedProgram['implementing_body'] ?? '') ?><?= $selectedProgram['slots_label'] ? ' · ' . e($selectedProgram['slots_label']) : '' ?></p>
            </div>

            <p class="application-eligibility-note">Create your student account first. Registration does not apply for this scholarship. After signing in, choose this program under Scholarship Programs in your student workspace to submit an application.</p>

            <?php if ($requiredDocuments || $physicalDocuments): ?>
                <section class="requirements-panel">
                    <h2><?= $physicalDocuments ? 'Documents to upload and pass physically' : 'Documents to upload' ?></h2>
                    <?php if ($requiredDocuments): ?>
                        <?php if ($physicalDocuments): ?><p><strong>Upload digitally (backup copies):</strong></p><?php endif; ?>
                        <ul><?php foreach ($requiredDocuments as $document): ?><li><?= e($document) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                    <?php if ($physicalDocuments): ?>
                        <p><strong>Pass physically in person:</strong></p>
                        <ul><?php foreach ($physicalDocuments as $document): ?><li><?= e($document) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if ($importantRules): ?>
                <section class="requirements-panel reminder-panel">
                    <h2>Important Reminders</h2>
                    <ul><?php foreach ($importantRules as $rule): ?><li><?= e($rule) ?></li><?php endforeach; ?></ul>
                </section>
            <?php endif; ?>

            <div class="portal-actions">
                <a class="secondary-button" href="index.php">Back</a>
                <a class="primary-button" href="register.php">Apply Now</a>
            </div>
        </section>
    <?php else: ?>
        <section class="portal-section announcements-section">
            <div class="section-title">
                <p class="eyebrow">OSAS Updates</p>
                <h2>Announcements</h2>
            </div>
            <?php if (!$announcements): ?>
                <p class="empty-state">No public announcements have been posted.</p>
            <?php else: ?>
                <div class="announcement-grid">
                    <?php foreach ($announcements as $announcement): ?>
                        <article class="announcement-card">
                            <h3><?= e($announcement['title']) ?></h3>
                            <p><?= nl2br(e($announcement['content'])) ?></p>
                            <time><?= e($announcement['date_posted']) ?></time>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="portal-section">
            <div class="section-title">
                <h1>Available Scholarship Programs</h1>
                <p>Select a scholarship program to view its application process, required documents, and eligibility information.</p>
            </div>

            <?php if (!$programs): ?>
                <p class="empty-state">There are no open scholarship programs at this time. Please check again later or contact OSAS.</p>
            <?php else: ?>
                <div class="program-grid">
                    <?php foreach ($programs as $program): ?>
                        <article class="program-card">
                            <div class="program-card-labels">
                                <span class="program-code"><?= e($program['code']) ?></span>
                                <span class="program-open">Open</span>
                            </div>
                            <h2><?= e($program['program_name']) ?></h2>
                            <p class="program-body"><?= e($program['implementing_body'] ?? '') ?></p>
                            <?php if ($program['retention_rule']): ?><p class="program-description"><?= e($program['retention_rule']) ?></p><?php endif; ?>
                            <div class="program-facts">
                                <?php if ($program['start_date'] || $program['end_date']): ?>
                                    <p><strong>Schedule:</strong> <?= $program['start_date'] ? e($program['start_date']) : 'Not specified' ?> to <?= $program['end_date'] ? e($program['end_date']) : 'Not specified' ?></p>
                                <?php endif; ?>
                                <?php if ($program['slots_label']): ?><p><strong>Eligibility:</strong> <?= e($program['slots_label']) ?></p><?php endif; ?>
                            </div>
                            <a class="program-action" href="index.php?program=<?= (int)$program['scholarship_program_id'] ?>">View <?= e($program['code']) ?> Process</a>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
