<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

$studentId = (int)user()['id'];
$views = ['overview', 'applications', 'loa', 'announcements', 'profile'];
$view = is_string($_GET['view'] ?? null) && in_array($_GET['view'], $views, true)
    ? $_GET['view']
    : 'overview';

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
     ORDER BY an.date_posted DESC"
);
$stmt->execute([$studentId, $studentId, $studentId, $studentId]);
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

$stmt = db()->prepare(
    "SELECT mr.gwa, cs.compliance_status, t.school_year, t.semester, p.program_name
     FROM monitoring_record mr
     JOIN grantee g ON g.grantee_id=mr.grantee_id
     JOIN application a ON a.application_id=g.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     JOIN compliance_status cs ON cs.compliance_status_id=mr.compliance_status_id
     JOIN academic_term t ON t.term_id=mr.term_id
     WHERE e.student_id=? ORDER BY mr.monitoring_id DESC LIMIT 1"
);
$stmt->execute([$studentId]);
$latestMonitoring = $stmt->fetch();
$notice = take_workspace_notice();
$csrfField = workspace_csrf_field();
$latestApplication = $applications[0] ?? null;
$activeTerm = db()->query('SELECT school_year, semester FROM academic_term WHERE is_active=1 LIMIT 1')->fetch();

$navigation = [
    'overview' => ['Dashboard', '⌂'],
    'applications' => ['My Applications', '▤'],
    'loa' => ['Leave of Absence', '↗'],
    'announcements' => ['Announcements', '◉'],
    'profile' => ['My Profile', '○'],
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(ucfirst($view)) ?> · Student Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/style.css?v=7">
</head>
<body class="workspace-page student-workspace">
<div class="workspace-shell">
    <aside class="workspace-sidebar">
        <a class="workspace-brand" href="../index.php">
            <img class="workspace-brand-logo" src="../assets/cvsu-logo.png" alt="CvSU logo">
            <span><strong>CvSU Bacoor OSAS</strong><small>Approved Scholar</small></span>
        </a>
        <section class="workspace-user-card">
            <span class="workspace-avatar"><?= e(strtoupper(substr($student['first_name'], 0, 1) . substr($student['last_name'], 0, 1))) ?></span>
            <strong><?= e($student['first_name'] . ' ' . $student['last_name']) ?></strong>
            <small><?= e($student['student_no']) ?></small>
            <p><?= e($latestApplication['degree_code'] ?? 'CvSU Bacoor') ?><?= isset($latestApplication['year_level']) ? ' · ' . e($latestApplication['year_level']) : '' ?></p>
            <?php if ($grantees): ?><span class="workspace-pill good"><?= e($grantees[0]['status_name']) ?> Grantee</span><?php endif; ?>
        </section>
        <nav class="workspace-nav" aria-label="Student navigation">
            <?php foreach ($navigation as $key => [$label, $icon]): ?>
                <a class="<?= $view === $key ? 'active' : '' ?>" href="dashboard.php?view=<?= e($key) ?>">
                    <span class="workspace-nav-icon"><?= e($icon) ?></span><?= e($label) ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="workspace-sidebar-bottom">
            <div class="workspace-term">
                <small>Active term</small>
                <strong><?= $activeTerm ? e($activeTerm['school_year'] . ' · ' . $activeTerm['semester']) : 'Not set' ?></strong>
            </div>
            <a class="workspace-signout" href="../logout.php">⇥ &nbsp;Sign Out</a>
        </div>
    </aside>

    <main class="workspace-main">
        <header class="workspace-topbar">
            <span>Office of Student Affairs and Services (OSAS) <span class="muted">/</span> Student Portal</span>
            <a href="../index.php">Scholarship Programs</a>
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
                    <article class="workspace-stat-card"><small>Verified Term GWA</small><strong><?= $latestMonitoring && $latestMonitoring['gwa'] !== null ? e(number_format((float)$latestMonitoring['gwa'], 2)) : '—' ?></strong><span><?= $latestMonitoring ? e($latestMonitoring['school_year'] . ' · ' . $latestMonitoring['semester']) : 'Awaiting term verification' ?></span></article>
                </section>

                <section class="workspace-panel">
                    <div class="workspace-panel-heading"><h2>Latest OSAS Announcements</h2><a href="dashboard.php?view=announcements">View all</a></div>
                    <?php if (!$announcements): ?><p class="workspace-empty">No announcements yet.</p><?php else: ?>
                        <div class="workspace-announcement-list">
                            <?php foreach (array_slice($announcements, 0, 3) as $item): ?>
                                <article class="workspace-announcement">
                                    <div class="workspace-announcement-meta"><span class="workspace-pill"><?= e($item['target_audience']) ?></span><time><?= e(date('F j, Y', strtotime($item['date_posted']))) ?></time></div>
                                    <h3><?= e($item['title']) ?></h3><p><?= nl2br(e($item['content'])) ?></p>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="workspace-panel">
                    <div class="workspace-panel-heading"><h2>My Latest Application</h2><a href="dashboard.php?view=applications">My Applications</a></div>
                    <?php if (!$latestApplication): ?>
                        <p class="workspace-empty">You have not submitted an application yet. <a href="../index.php">Browse scholarship programs</a>.</p>
                    <?php else: ?>
                        <article class="workspace-application-row">
                            <span class="workspace-program-code"><?= e($latestApplication['code']) ?></span>
                            <div><strong><?= e($latestApplication['program_name']) ?></strong><small>Applied <?= e(date('Y-m-d', strtotime($latestApplication['applied_date']))) ?> · <?= (int)$latestApplication['document_submitted'] ?>/<?= (int)$latestApplication['document_total'] ?> physical requirements verified</small></div>
                            <span class="workspace-pill <?= $latestApplication['status_name'] === 'Approved' ? 'good' : '' ?>"><?= e($latestApplication['status_name']) ?></span>
                        </article>
                    <?php endif; ?>
                </section>

            <?php elseif ($view === 'applications'): ?>
                <div class="workspace-page-heading"><div><h1>My Applications</h1><p>Track scholarship applications and physical requirement status.</p></div><a class="workspace-button" href="../index.php">Browse Programs</a></div>
                <section class="workspace-panel">
                    <?php if (!$applications): ?><p class="workspace-empty">No applications found. <a href="../index.php">Browse programs</a> to get started.</p><?php else: ?>
                        <div class="workspace-application-list">
                            <?php foreach ($applications as $application): ?>
                                <article class="workspace-application-card">
                                    <span class="workspace-program-code"><?= e($application['code']) ?></span>
                                    <div class="workspace-application-main"><strong><?= e($application['program_name']) ?></strong><small>Applied <?= e($application['applied_date']) ?> · <?= e($application['degree_code'] . ' · ' . $application['year_level']) ?></small><small>Physical requirements: <?= (int)$application['document_submitted'] ?> / <?= (int)$application['document_total'] ?> verified</small></div>
                                    <span class="workspace-pill <?= $application['status_name'] === 'Approved' ? 'good' : '' ?>"><?= e($application['status_name']) ?></span>
                                </article>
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
                    <?php if (!$announcements): ?><p class="workspace-empty">No announcements have been posted.</p><?php else: ?>
                        <div class="workspace-announcement-list">
                            <?php foreach ($announcements as $item): ?>
                                <article class="workspace-announcement"><div class="workspace-announcement-meta"><span class="workspace-pill"><?= e($item['target_audience']) ?></span><time><?= e(date('F j, Y', strtotime($item['date_posted']))) ?></time></div><h3><?= e($item['title']) ?></h3><p><?= nl2br(e($item['content'])) ?></p></article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

            <?php else: ?>
                <div class="workspace-page-heading"><div><h1>My Profile</h1><p>Your registered student information.</p></div></div>
                <section class="workspace-panel workspace-profile">
                    <div class="workspace-profile-heading"><span class="workspace-avatar large"><?= e(strtoupper(substr($student['first_name'], 0, 1) . substr($student['last_name'], 0, 1))) ?></span><div><h2><?= e($student['first_name'] . ' ' . $student['last_name']) ?></h2><p><?= e($student['gmail']) ?></p></div></div>
                    <dl><div><dt>Student number</dt><dd><?= e($student['student_no']) ?></dd></div><div><dt>Course</dt><dd><?= e($latestApplication['degree_name'] ?? 'Not recorded') ?></dd></div><div><dt>Sex</dt><dd><?= e($student['sex']) ?></dd></div><div><dt>Birth date</dt><dd><?= e($student['birth_date'] ?? 'Not recorded') ?></dd></div><div><dt>Contact number</dt><dd><?= e($student['contact_no']) ?></dd></div><div><dt>Address</dt><dd><?= e($student['address']) ?></dd></div></dl>
                </section>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>
