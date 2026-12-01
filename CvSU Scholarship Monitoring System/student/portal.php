<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

$studentId = (int)user()['id'];
$views = ['overview', 'programs', 'applications', 'loa', 'announcements', 'profile'];
$view = is_string($_GET['view'] ?? null) && in_array($_GET['view'], $views, true)
    ? $_GET['view']
    : 'overview';
$announcementSearch = $view === 'announcements' && is_string($_GET['q'] ?? null)
    ? trim($_GET['q'])
    : '';
$announcementSearchPattern = '%' . $announcementSearch . '%';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!workspace_csrf_valid()) {
        workspace_notice('Your session expired. Reload the page and try again.', 'error');
    } elseif (isset($_POST['submit_loa'])) {
        $category = is_string($_POST['reason_category'] ?? null) ? trim($_POST['reason_category']) : '';
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        $categories = ['Medical / Health Recovery', 'Family Emergency', 'Financial', 'Personal', 'Other'];
        $termId = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();
        $stmt = db()->prepare(
            "SELECT g.grantee_id, gs.status_name
             FROM grantee g
             JOIN grantee_status gs ON gs.grantee_status_id=g.grantee_status_id
             JOIN application a ON a.application_id=g.application_id
             JOIN enrollment e ON e.enrollment_id=a.enrollment_id
             WHERE e.student_id=? ORDER BY g.grantee_id DESC LIMIT 1"
        );
        $stmt->execute([$studentId]);
        $grantee = $stmt->fetch();

        if (!in_array($category, $categories, true) || $reason === '' || strlen($reason) > 4000) {
            workspace_notice('Choose a reason category and enter a short explanation.', 'error');
        } elseif (!$termId) {
            workspace_notice('There is no active academic term. Please contact OSAS.', 'error');
        } elseif (!$grantee || $grantee['status_name'] !== 'Active') {
            workspace_notice('Only an active grantee can file a leave request.', 'error');
        } else {
            $stmt = db()->prepare(
                "SELECT COUNT(*) FROM leave_of_absence
                 WHERE grantee_id=? AND term_id=?
                   AND loa_status IN ('Pending Physical Verification', 'Approved - On Leave')"
            );
            $stmt->execute([$grantee['grantee_id'], $termId]);
            if ((int)$stmt->fetchColumn() > 0) {
                workspace_notice('You already have an active leave request for this term.', 'error');
            } else {
                $stmt = db()->prepare(
                    'INSERT INTO leave_of_absence
                     (grantee_id, term_id, date_filed, reason_category, reason)
                     VALUES (?, ?, CURDATE(), ?, ?)'
                );
                $stmt->execute([$grantee['grantee_id'], $termId, $category, $reason]);
                workspace_notice('Your LOA request was submitted for physical verification.');
            }
        }
        redirect('dashboard.php?view=loa');
    }

    redirect('dashboard.php?view=' . rawurlencode($view));
}

$stmt = db()->prepare('SELECT * FROM student WHERE student_id=?');
$stmt->execute([$studentId]);
$student = $stmt->fetch();

$stmt = db()->prepare(
    "SELECT a.application_id, a.applied_date, p.code, p.program_name, ast.status_name,
            e.gwa, e.units_enrolled, e.year_level_id,
            yl.year_level, dp.code AS degree_code, dp.program_name AS degree_name,
            (SELECT COUNT(*) FROM application_document d WHERE d.application_id=a.application_id) AS document_total,
            (SELECT COUNT(*) FROM application_document d
             WHERE d.application_id=a.application_id AND d.document_path IS NOT NULL AND d.document_path!='') AS document_uploaded,
            (SELECT COUNT(*) FROM application_document d
             WHERE d.application_id=a.application_id AND d.submission_status='Submitted') AS document_submitted
     FROM application a
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     JOIN application_status ast ON ast.application_status_id=a.application_status_id
     JOIN year_level yl ON yl.year_level_id=e.year_level_id
     JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
     WHERE e.student_id=? ORDER BY a.application_id DESC"
);
$stmt->execute([$studentId]);
$applications = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT d.app_doc_id, d.application_id, d.requirement_name, d.document_path,
            d.submission_status, d.remark
     FROM application_document d
     JOIN application a ON a.application_id=d.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     WHERE e.student_id=? ORDER BY a.application_id DESC, d.app_doc_id'
);
$stmt->execute([$studentId]);
$applicationDocuments = [];
foreach ($stmt->fetchAll() as $document) {
    $applicationDocuments[(int)$document['application_id']][] = $document;
}

$stmt = db()->prepare(
    "SELECT g.grantee_id, gs.status_name, p.code, p.program_name, a.application_id
     FROM grantee g
     JOIN grantee_status gs ON gs.grantee_status_id=g.grantee_status_id
     JOIN application a ON a.application_id=g.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     WHERE e.student_id=? ORDER BY g.grantee_id DESC"
);
$stmt->execute([$studentId]);
$grantees = $stmt->fetchAll();
$activeGrantee = null;
foreach ($grantees as $grantee) {
    if ($grantee['status_name'] === 'Active') {
        $activeGrantee = $grantee;
        break;
    }
}

$stmt = db()->prepare(
    "SELECT an.title, an.content, an.date_posted, an.target_audience
     FROM announcement an
     WHERE an.is_published=1
       AND (an.recipient_student_id IS NULL OR an.recipient_student_id=?)
       AND (an.application_id IS NULL OR EXISTS (
           SELECT 1 FROM application a
           JOIN application_status ast ON ast.application_status_id=a.application_status_id
           JOIN enrollment e ON e.enrollment_id=a.enrollment_id
           WHERE a.application_id=an.application_id AND e.student_id=? AND ast.status_name='Approved'
       ))
       AND (
           an.target_audience IN ('All', 'All Scholars & Applicants')
           OR an.recipient_student_id=?
           OR EXISTS (
               SELECT 1 FROM application a
               JOIN enrollment e ON e.enrollment_id=a.enrollment_id
               JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
               WHERE e.student_id=? AND an.target_audience LIKE CONCAT('%', p.code, '%')
           )
       )
       AND (? = '' OR an.title LIKE ? OR an.content LIKE ?)
     ORDER BY an.date_posted DESC"
);
$stmt->execute([
    $studentId,
    $studentId,
    $studentId,
    $studentId,
    $announcementSearch,
    $announcementSearchPattern,
    $announcementSearchPattern,
]);
$announcements = $stmt->fetchAll();

$stmt = db()->prepare(
    "SELECT l.loa_id, l.date_filed, l.reason_category, l.reason, l.loa_status,
            t.school_year, t.semester, p.program_name
     FROM leave_of_absence l
     JOIN academic_term t ON t.term_id=l.term_id
     JOIN grantee g ON g.grantee_id=l.grantee_id
     JOIN application a ON a.application_id=g.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     WHERE e.student_id=? ORDER BY l.loa_id DESC"
);
$stmt->execute([$studentId]);
$leaveRequests = $stmt->fetchAll();

$notice = take_workspace_notice();
$csrfField = workspace_csrf_field();
$latestApplication = $applications[0] ?? null;
$activeTerm = db()->query('SELECT school_year, semester FROM academic_term WHERE is_active=1 LIMIT 1')->fetch();
$activeTermId = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();
$stmt = db()->prepare(
    'SELECT dp.code AS degree_code, dp.program_name AS degree_name, yl.year_level
     FROM enrollment e
     JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
     JOIN year_level yl ON yl.year_level_id=e.year_level_id
     WHERE e.student_id=? AND e.term_id=? LIMIT 1'
);
$stmt->execute([$studentId, $activeTermId ?: 0]);
$currentEnrollment = $stmt->fetch() ?: null;
$stmt = db()->prepare(
    "SELECT p.scholarship_program_id, p.code, p.program_name, p.implementing_body,
            p.slots_label, p.min_gwa, p.required_docs_text, p.physical_docs_text, p.important_rules_text,
            CASE WHEN EXISTS (
                SELECT 1 FROM application a
                JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                WHERE e.student_id=? AND e.term_id=? AND a.scholarship_program_id=p.scholarship_program_id
            ) THEN 1 ELSE 0 END AS already_applied
     FROM scholarship_program p WHERE p.is_open=1 ORDER BY p.program_name"
);
$stmt->execute([$studentId, $activeTermId ?: 0]);
$openPrograms = $stmt->fetchAll();

$navigation = [
    'overview' => ['Dashboard', 'dashboard'],
    'programs' => ['Scholarship Programs', 'programs'],
    'applications' => ['My Applications', 'application'],
    'loa' => ['Leave of Absence', 'loa'],
    'announcements' => ['Announcements', 'announcements'],
    'profile' => ['My Profile', 'profile'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(ucfirst($view)) ?> · Student Portal</title>
    <link rel="icon" type="image/png" href="../assets/cvsu-logo.png?v=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/style.css?v=26">
</head>
<body class="workspace-page student-workspace" data-page="student-portal">
<div class="workspace-shell">
    <aside class="workspace-sidebar">
        <a class="workspace-brand" href="../index.php">
            <img class="workspace-brand-logo" src="../assets/cvsu-logo.png" alt="CvSU logo">
            <span><strong>CvSU Bacoor OSAS</strong><small>Student Portal</small></span>
        </a>
        <section class="workspace-user-card">
            <span class="workspace-avatar"><?= e(strtoupper(substr($student['first_name'], 0, 1) . substr($student['last_name'], 0, 1))) ?></span>
            <strong><?= e($student['first_name'] . ' ' . $student['last_name']) ?></strong>
            <small><?= e($student['student_no']) ?></small>
            <p><?= e($currentEnrollment['degree_code'] ?? 'CvSU Bacoor') ?><?= isset($currentEnrollment['year_level']) ? ' · ' . e($currentEnrollment['year_level']) : '' ?></p>
            <?php if ($grantees): ?><span class="workspace-pill <?= $grantees[0]['status_name'] === 'Active' ? 'good' : ($grantees[0]['status_name'] === 'On Leave' ? 'warning' : 'bad') ?>"><?= e($grantees[0]['status_name']) ?> Grantee</span><?php endif; ?>
        </section>
        <nav class="workspace-nav" aria-label="Student navigation">
            <?php foreach ($navigation as $key => [$label, $icon]): ?>
                <a class="<?= $view === $key ? 'active' : '' ?>" href="dashboard.php?view=<?= e($key) ?>">
                    <?= workspace_icon($icon) ?><?= e($label) ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="workspace-sidebar-bottom">
            <div class="workspace-term">
                <small>Active term</small>
                <strong><?= $activeTerm ? e($activeTerm['school_year'] . ' · ' . $activeTerm['semester']) : 'Not set' ?></strong>
            </div>
            <a class="workspace-signout" href="../logout.php"><?= workspace_icon('signout', 'workspace-signout-icon') ?>Sign Out</a>
        </div>
    </aside>

    <main class="workspace-main">
        <header class="workspace-topbar">
            <span>Office of Student Affairs and Services (OSAS) <span class="muted">/</span> Student Portal</span>
        </header>
        <div class="workspace-content">
            <?php if ($notice): ?>
                <p class="workspace-notice <?= ($notice['type'] ?? '') === 'error' ? 'error' : 'success' ?>" role="status"><?= e($notice['message']) ?></p>
            <?php endif; ?>

            <?php if ($view === 'overview'): ?>
                <div class="workspace-page-heading">
                    <div><h1>Welcome, <?= e($student['first_name']) ?></h1><p>CvSU Bacoor City Campus · Scholar Portal &amp; Monitoring</p></div>
                </div>
                <section class="workspace-stat-grid">
                    <article class="workspace-stat-card"><small>Active Scholarship</small><strong><?= e($grantees[0]['code'] ?? '—') ?></strong><span><?= e($grantees[0]['program_name'] ?? 'No active grant yet') ?></span></article>
                    <article class="workspace-stat-card"><small>Grantee Standing</small><strong class="status-text"><?= e($grantees[0]['status_name'] ?? 'Applicant') ?></strong><span><?= e($grantees[0]['code'] ?? 'Application not approved') ?></span></article>
                </section>

                <section class="workspace-panel">
                    <div class="workspace-panel-heading"><h2>Latest OSAS Announcements</h2><a href="dashboard.php?view=announcements">View all</a></div>
                    <?php if (!$announcements): ?><p class="workspace-empty">No announcements yet.</p><?php else: ?>
                        <div class="workspace-announcement-list">
                            <?php foreach (array_slice($announcements, 0, 3) as $item): ?>
                                <?php $announcementIsLong = strlen($item['content']) > 180; ?>
                                <article class="workspace-announcement">
                                    <div class="workspace-announcement-meta"><span class="workspace-pill"><?= e($item['target_audience']) ?></span><time><?= e(date('F j, Y', strtotime($item['date_posted']))) ?></time></div>
                                    <h3><?= e($item['title']) ?></h3>
                                    <?php if ($announcementIsLong): ?>
                                        <details class="workspace-announcement-more">
                                            <summary>
                                                <span class="workspace-announcement-excerpt"><?= nl2br(e($item['content'])) ?></span>
                                                <span class="workspace-announcement-read-more">Read more</span>
                                                <span class="workspace-announcement-read-less">Show less</span>
                                            </summary>
                                            <p><?= nl2br(e($item['content'])) ?></p>
                                        </details>
                                    <?php else: ?>
                                        <p><?= nl2br(e($item['content'])) ?></p>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="workspace-panel">
                    <div class="workspace-panel-heading"><h2>My Latest Application</h2><a href="dashboard.php?view=applications">My Applications</a></div>
                    <?php if (!$latestApplication): ?>
                        <p class="workspace-empty">You have not submitted an application yet. <a href="dashboard.php?view=programs">Browse scholarship programs</a>.</p>
                    <?php else: ?>
                        <article class="workspace-application-row">
                            <span class="workspace-program-code"><?= e($latestApplication['code']) ?></span>
                            <div><strong><?= e($latestApplication['program_name']) ?></strong><small>Applied <?= e(date('Y-m-d', strtotime($latestApplication['applied_date']))) ?> · <?= (int)$latestApplication['document_uploaded'] ?>/<?= (int)$latestApplication['document_total'] ?> documents uploaded · <?= (int)$latestApplication['document_submitted'] ?> verified</small></div>
                            <span class="workspace-pill <?= $latestApplication['status_name'] === 'Approved' ? 'good' : '' ?>"><?= e($latestApplication['status_name']) ?></span>
                        </article>
                    <?php endif; ?>
                </section>

            <?php elseif ($view === 'programs'): ?>
                <div class="workspace-page-heading"><div><h1>Scholarship Programs</h1><p>Review requirements and submit your application online.</p></div></div>
                <?php if (!$activeTerm): ?><p class="workspace-notice error">There is no active academic term. Please contact OSAS before applying.</p><?php endif; ?>
                <?php if (!$openPrograms): ?>
                    <section class="workspace-panel"><p class="workspace-empty">There are no scholarship programs currently open for applications.</p></section>
                <?php else: ?>
                    <section class="workspace-program-grid student-scholarship-program-grid">
                        <?php foreach ($openPrograms as $program): ?>
                            <article class="workspace-panel workspace-program-card">
                                <div class="workspace-program-heading">
                                    <span class="workspace-program-code"><?= e($program['code']) ?></span>
                                    <?php if ($program['already_applied']): ?><span class="workspace-pill">Applied this term</span><?php endif; ?>
                                </div>
                                <h2><?= e($program['program_name']) ?></h2>
                                <p class="workspace-program-provider"><?= e($program['implementing_body'] ?? 'CvSU Bacoor OSAS') ?><?= $program['slots_label'] ? ' · ' . e($program['slots_label']) : '' ?></p>
                                <div class="workspace-program-card-actions">
                                    <button class="workspace-button" type="button" data-open-student-program="<?= (int)$program['scholarship_program_id'] ?>">View Requirements</button>
                                    <?php if ($program['already_applied']): ?>
                                        <a class="workspace-button secondary" href="dashboard.php?view=applications">View application</a>
                                    <?php endif; ?>
                                </div>
                            </article>
                            <?php
                            $requiredDocuments = array_values(array_filter(
                                array_map(
                                    'trim',
                                    preg_split('/\R/', (string)$program['required_docs_text'], -1, PREG_SPLIT_NO_EMPTY) ?: []
                                ),
                                static fn(string $requirement): bool => $requirement !== ''
                            ));
                            $physicalDocuments = array_values(array_filter(
                                array_map(
                                    'trim',
                                    preg_split('/\R/', (string)$program['physical_docs_text'], -1, PREG_SPLIT_NO_EMPTY) ?: []
                                ),
                                static fn(string $requirement): bool => $requirement !== ''
                            ));
                            $dialogId = 'student-program-dialog-' . (int)$program['scholarship_program_id'];
                            $programEligible = student_is_eligible_for_scholarship_program(
                                $program['code'],
                                $currentEnrollment['degree_code'] ?? null,
                                $currentEnrollment['year_level'] ?? null
                            );
                            ?>
                            <dialog class="workspace-modal workspace-student-application-dialog" id="<?= e($dialogId) ?>" aria-labelledby="<?= e($dialogId) ?>-title">
                                <div class="workspace-modal-header">
                                    <div>
                                        <h2 id="<?= e($dialogId) ?>-title"><?= e($program['program_name']) ?> — Requirements &amp; Rules</h2>
                                        <p><?= e($program['implementing_body'] ?? 'CvSU Bacoor OSAS') ?><?= $program['slots_label'] ? ' · ' . e($program['slots_label']) : '' ?></p>
                                    </div>
                                    <button class="workspace-modal-close" type="button" data-close-student-program aria-label="Close requirements">×</button>
                                </div>
                                <div class="workspace-modal-body">
                                    <?php if ($program['code'] !== 'PLDT' && $program['min_gwa'] !== null && $program['min_gwa'] !== ''): ?>
                                        <p class="workspace-student-program-eligibility"><strong>Minimum GWA:</strong> <?= e((string)$program['min_gwa']) ?></p>
                                    <?php endif; ?>
                                    <section class="workspace-student-program-requirements">
                                        <h3><?= $physicalDocuments ? 'Documents to upload and pass physically' : 'Documents to upload' ?></h3>
                                        <?php if ($requiredDocuments): ?>
                                            <?php if ($physicalDocuments): ?><p><strong>Upload digitally (backup copies):</strong></p><?php endif; ?>
                                            <ol>
                                                <?php foreach ($requiredDocuments as $requirement): ?><li><?= e($requirement) ?></li><?php endforeach; ?>
                                            </ol>
                                        <?php elseif (!$physicalDocuments): ?>
                                            <p>No document uploads are configured for this scholarship.</p>
                                        <?php endif; ?>
                                        <?php if ($physicalDocuments): ?>
                                            <p><strong>Pass physically in person:</strong></p>
                                            <ol>
                                                <?php foreach ($physicalDocuments as $requirement): ?><li><?= e($requirement) ?></li><?php endforeach; ?>
                                            </ol>
                                        <?php endif; ?>
                                    </section>
                                    <?php if ($program['important_rules_text']): ?>
                                        <section class="workspace-student-program-rules">
                                            <h3>Important Rules &amp; Reminders</h3>
                                            <p><?= nl2br(e($program['important_rules_text'])) ?></p>
                                        </section>
                                    <?php endif; ?>
                                    <?php if ($program['already_applied']): ?>
                                        <p class="workspace-callout">You have already applied for this scholarship during the active term.</p>
                                    <?php elseif (!$activeTerm): ?>
                                        <p class="workspace-callout">Applications are unavailable because there is no active academic term.</p>
                                    <?php elseif (!$currentEnrollment): ?>
                                        <p class="workspace-callout">Applications are unavailable because your enrollment for the active term could not be found. Please contact the scholarship coordinator.</p>
                                    <?php elseif (!$programEligible): ?>
                                        <p class="workspace-callout">PLDT Gabay Guro is only open to first-year BSED students. Your current enrollment does not meet this requirement.</p>
                                    <?php else: ?>
                                        <form class="workspace-student-application-form" method="post" action="apply.php" enctype="multipart/form-data">
                                            <?= $csrfField ?>
                                            <input type="hidden" name="program_id" value="<?= (int)$program['scholarship_program_id'] ?>">
                                            <?php if ($requiredDocuments): ?>
                                                <h3>Upload Required Documents</h3>
                                                <p class="workspace-student-upload-help">Upload one PDF, JPG, or PNG file for each requirement, up to 5 MB per file.</p>
                                                <div class="workspace-student-upload-list">
                                                    <?php foreach ($requiredDocuments as $index => $requirement): ?>
                                                        <label class="workspace-student-upload-field">
                                                            <strong><?= e($requirement) ?> *</strong>
                                                            <input type="file" name="documents[<?= (int)$index ?>]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                                                            <small>PDF, JPG, or PNG · up to 5 MB</small>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="workspace-modal-actions">
                                                <button class="workspace-button secondary" type="button" data-close-student-program>Close</button>
                                                <button class="workspace-button" type="submit">Apply for <?= e($program['code']) ?></button>
                                            </div>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </dialog>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>

            <?php elseif ($view === 'applications'): ?>
                <div class="workspace-page-heading"><div><h1>My Applications</h1><p>Track your application and uploaded document review status.</p></div></div>
                <section class="workspace-panel">
                    <?php if (!$applications): ?><p class="workspace-empty">No applications found. <a href="dashboard.php?view=programs">Browse programs</a> to get started.</p><?php else: ?>
                        <div class="workspace-application-list">
                            <?php foreach ($applications as $application): ?>
                                <?php $applicationDocs = $applicationDocuments[(int)$application['application_id']] ?? []; ?>
                                <?php $documentsDialogId = 'student-documents-dialog-' . (int)$application['application_id']; ?>
                                <article class="workspace-application-card">
                                    <span class="workspace-program-code"><?= e($application['code']) ?></span>
                                    <div class="workspace-application-main"><strong><?= e($application['program_name']) ?></strong><small>Applied <?= e($application['applied_date']) ?> · <?= e($application['degree_code'] . ' · ' . $application['year_level']) ?></small><small>Documents uploaded: <?= (int)$application['document_uploaded'] ?> / <?= (int)$application['document_total'] ?> · <?= (int)$application['document_submitted'] ?> verified</small></div>
                                    <span class="workspace-pill <?= $application['status_name'] === 'Approved' ? 'good' : '' ?>"><?= e($application['status_name']) ?></span>
                                    <?php if ($applicationDocs): ?><button class="workspace-button secondary small" type="button" data-open-student-documents="<?= (int)$application['application_id'] ?>">Manage documents</button><?php endif; ?>
                                </article>
                                <?php if ($applicationDocs): ?>
                                    <dialog class="workspace-modal workspace-student-documents-dialog" id="<?= e($documentsDialogId) ?>" aria-labelledby="<?= e($documentsDialogId) ?>-title">
                                        <div class="workspace-modal-header">
                                            <h2 id="<?= e($documentsDialogId) ?>-title"><?= e($application['program_name']) ?> — Uploaded Documents</h2>
                                            <button class="workspace-modal-close" type="button" data-close-student-documents aria-label="Close documents">×</button>
                                        </div>
                                        <div class="workspace-modal-body">
                                            <?php foreach ($applicationDocs as $document): ?>
                                                <?php
                                                $documentVerified = $document['submission_status'] === 'Submitted';
                                                ?>
                                                <section class="workspace-student-document-row">
                                                    <strong><?= e($document['requirement_name']) ?></strong>
                                                    <?php if ($documentVerified): ?>
                                                        <span class="workspace-pill good">Verified by coordinator</span>
                                                    <?php elseif (!empty($document['document_path']) && empty($document['remark'])): ?>
                                                        <span class="workspace-student-document-pending">Uploaded — waiting for OSAS review</span>
                                                    <?php else: ?>
                                                        <span class="workspace-student-document-pending">Document needs to be uploaded or corrected</span>
                                                    <?php endif; ?>
                                                    <?php if (!$documentVerified && !empty($document['remark'])): ?>
                                                        <p class="workspace-student-document-remark"><strong>Coordinator note:</strong> <?= e($document['remark']) ?></p>
                                                    <?php endif; ?>
                                                    <?php if (!empty($document['document_path'])): ?>
                                                        <a class="workspace-button secondary small" href="document.php?id=<?= (int)$document['app_doc_id'] ?>" target="_blank" rel="noopener noreferrer">View uploaded file</a>
                                                    <?php endif; ?>
                                                    <?php if ($application['status_name'] === 'Pending' && !$documentVerified): ?>
                                                        <form class="workspace-student-reupload-form" method="post" action="replace_document.php" enctype="multipart/form-data">
                                                            <?= $csrfField ?>
                                                            <input type="hidden" name="document_id" value="<?= (int)$document['app_doc_id'] ?>">
                                                            <label>Replace document
                                                                <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                                                            </label>
                                                            <small>Replace a file any time while the application is pending. Replacements return to OSAS review. PDF, JPG, or PNG · up to 5 MB</small>
                                                            <button class="workspace-button small" type="submit">Upload replacement</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </section>
                                            <?php endforeach; ?>
                                            <div class="workspace-modal-actions">
                                                <button class="workspace-button secondary" type="button" data-close-student-documents>Close</button>
                                            </div>
                                        </div>
                                    </dialog>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

            <?php elseif ($view === 'loa'): ?>
                <div class="workspace-page-heading"><div><h1>Leave of Absence (LOA)</h1><p>File an LOA notice to preserve your scholarship while temporarily stopping classes.</p></div></div>
                <?php if ($activeGrantee): ?>
                    <details class="workspace-panel workspace-details">
                        <summary>＋ &nbsp;File LOA for Current Term</summary>
                        <form method="post" class="workspace-form">
                            <?= $csrfField ?>
                            <input type="hidden" name="submit_loa" value="1">
                            <label>Reason category *
                                <select name="reason_category" required>
                                    <option value="Medical / Health Recovery">Medical / Health Recovery</option>
                                    <option value="Family Emergency">Family Emergency</option>
                                    <option value="Financial">Financial</option>
                                    <option value="Personal">Personal</option>
                                    <option value="Other">Other</option>
                                </select>
                            </label>
                            <label>Detailed explanation *
                                <textarea name="reason" rows="4" maxlength="4000" placeholder="Explain why you are filing an LOA this semester..." required></textarea>
                            </label>
                            <p class="workspace-callout">After filing online, bring your Registrar-approved physical LOA copy to the OSAS Scholarship Unit for in-person verification.</p>
                            <button class="workspace-button" type="submit">Submit LOA</button>
                        </form>
                    </details>
                <?php else: ?>
                    <section class="workspace-panel"><p class="workspace-empty">LOA filing is available to active grantees. Contact OSAS if your grant status needs review.</p></section>
                <?php endif; ?>
                <section class="workspace-panel"><div class="workspace-panel-heading"><h2>My Leave Requests</h2></div>
                    <?php if (!$leaveRequests): ?><p class="workspace-empty">No leave requests filed.</p><?php else: ?>
                        <div class="workspace-table-wrap"><table class="workspace-table"><thead><tr><th>Request</th><th>Term</th><th>Reason</th><th>Status</th></tr></thead><tbody>
                            <?php foreach ($leaveRequests as $leave): ?>
                                <tr><td>#LOA-<?= (int)$leave['loa_id'] ?><small><?= e($leave['date_filed']) ?></small></td><td><?= e($leave['school_year'] . ' · ' . $leave['semester']) ?></td><td><?= e($leave['reason_category']) ?><small><?= e($leave['reason']) ?></small></td><td><span class="workspace-pill"><?= e($leave['loa_status']) ?></span></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </section>

            <?php elseif ($view === 'announcements'): ?>
                <div class="workspace-page-heading"><div><h1>OSAS Announcements</h1><p>Official scholarship schedules, requirements, and compliance notices.</p></div></div>
                <section class="workspace-panel">
                    <form method="get" class="workspace-search-form workspace-announcement-search">
                        <input type="hidden" name="view" value="announcements">
                        <input type="search" name="q" value="<?= e($announcementSearch) ?>" aria-label="Search announcements" placeholder="Search announcements...">
                        <button class="workspace-button secondary" type="submit">Search</button>
                        <?php if ($announcementSearch !== ''): ?>
                            <a class="workspace-button secondary small" href="dashboard.php?view=announcements">Clear</a>
                        <?php endif; ?>
                    </form>
                    <?php if (!$announcements): ?>
                        <p class="workspace-empty"><?= $announcementSearch !== '' ? 'No announcements match your search.' : 'No announcements have been posted.' ?></p>
                    <?php else: ?>
                        <div class="workspace-announcement-list">
                            <?php foreach ($announcements as $item): ?>
                                <?php $announcementIsLong = strlen($item['content']) > 180; ?>
                                <article class="workspace-announcement">
                                    <div class="workspace-announcement-meta"><span class="workspace-pill"><?= e($item['target_audience']) ?></span><time><?= e(date('F j, Y', strtotime($item['date_posted']))) ?></time></div>
                                    <h3><?= e($item['title']) ?></h3>
                                    <?php if ($announcementIsLong): ?>
                                        <details class="workspace-announcement-more">
                                            <summary>
                                                <span class="workspace-announcement-excerpt"><?= nl2br(e($item['content'])) ?></span>
                                                <span class="workspace-announcement-read-more">Read more</span>
                                                <span class="workspace-announcement-read-less">Show less</span>
                                            </summary>
                                            <p><?= nl2br(e($item['content'])) ?></p>
                                        </details>
                                    <?php else: ?>
                                        <p><?= nl2br(e($item['content'])) ?></p>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

            <?php else: ?>
                <div class="workspace-page-heading"><div><h1>My Profile</h1><p>Your registered student information.</p></div></div>
                <section class="workspace-panel workspace-profile">
                    <div class="workspace-profile-heading"><span class="workspace-avatar large"><?= e(strtoupper(substr($student['first_name'], 0, 1) . substr($student['last_name'], 0, 1))) ?></span><div><h2><?= e($student['first_name'] . ' ' . $student['last_name']) ?></h2><p><?= e($student['gmail']) ?></p></div></div>
                    <dl><div><dt>Student number</dt><dd><?= e($student['student_no']) ?></dd></div><div><dt>Username</dt><dd><?= e($student['username'] ?? 'Not set') ?></dd></div><div><dt>Course</dt><dd><?= e($currentEnrollment['degree_name'] ?? $latestApplication['degree_name'] ?? 'Not recorded') ?></dd></div><div><dt>Year level</dt><dd><?= e($currentEnrollment['year_level'] ?? $latestApplication['year_level'] ?? 'Not recorded') ?></dd></div><div><dt>Sex</dt><dd><?= e($student['sex']) ?></dd></div><div><dt>Birth date</dt><dd><?= e($student['birth_date'] ?? 'Not recorded') ?></dd></div><div><dt>Contact number</dt><dd><?= e($student['contact_no']) ?></dd></div><div><dt>Address</dt><dd><?= e($student['address']) ?></dd></div></dl>
                </section>
            <?php endif; ?>
        </div>
    </main>
</div>
<script>
    const studentProgramDialogs = document.querySelectorAll('.workspace-student-application-dialog');
    document.querySelectorAll('[data-open-student-program]').forEach(button => {
        button.addEventListener('click', () => {
            const dialog = document.getElementById(`student-program-dialog-${button.dataset.openStudentProgram}`);
            if (dialog && !dialog.open) dialog.showModal();
        });
    });
    document.querySelectorAll('[data-close-student-program]').forEach(button => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });
    studentProgramDialogs.forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
    });
    document.querySelectorAll('[data-open-student-documents]').forEach(button => {
        button.addEventListener('click', () => {
            document.getElementById(`student-documents-dialog-${button.dataset.openStudentDocuments}`)?.showModal();
        });
    });
    document.querySelectorAll('[data-close-student-documents]').forEach(button => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });
    document.querySelectorAll('.workspace-student-documents-dialog').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
    });
    const openProgramId = new URLSearchParams(window.location.search).get('open_program');
    if (openProgramId) {
        document.getElementById(`student-program-dialog-${openProgramId}`)?.showModal();
        const url = new URL(window.location.href);
        url.searchParams.delete('open_program');
        window.history.replaceState({}, '', url);
    }
</script>
</body>
</html>
