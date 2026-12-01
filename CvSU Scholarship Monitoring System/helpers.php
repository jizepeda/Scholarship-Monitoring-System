<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function redirect(string $path): never { header("Location: $path"); exit; }
function flash(string $message): void { $_SESSION['flash'] = $message; }
function take_flash(): ?string { $message = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $message; }
function user(): ?array { return $_SESSION['user'] ?? null; }
function workspace_csrf_token(): string {
    if (!isset($_SESSION['workspace_csrf'])) {
        $_SESSION['workspace_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['workspace_csrf'];
}
function workspace_csrf_field(): string {
    return '<input type="hidden" name="_workspace_csrf" value="' . e(workspace_csrf_token()) . '">';
}
function workspace_csrf_valid(): bool {
    return isset($_POST['_workspace_csrf']) && is_string($_POST['_workspace_csrf'])
        && hash_equals(workspace_csrf_token(), $_POST['_workspace_csrf']);
}
function workspace_notice(string $message, string $type = 'success'): void {
    $_SESSION['workspace_notice'] = ['message' => $message, 'type' => $type];
}
function take_workspace_notice(): ?array {
    $notice = $_SESSION['workspace_notice'] ?? null;
    unset($_SESSION['workspace_notice']);
    return is_array($notice) ? $notice : null;
}
function require_role(string $role): void {
    $currentUser = user();
    if (!$currentUser || $currentUser['role'] !== $role) {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $base = preg_replace('#/(student|coordinator)/[^/]+$#', '', $script);
        redirect(rtrim((string)$base, '/') . '/login.php');
    }
    if ($role === 'student') {
        $stmt = db()->prepare('SELECT account_status FROM student WHERE student_id=?');
        $stmt->execute([(int)$currentUser['id']]);
        if ($stmt->fetchColumn() !== 'approved') {
            unset($_SESSION['user']);
            $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
            $base = preg_replace('#/(student|coordinator)/[^/]+$#', '', $script);
            redirect(rtrim((string)$base, '/') . '/login.php');
        }
    }
}
function serve_application_document_file(int $documentId, string $storedName): never {
    if (preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpe?g|png)\z/', $storedName) !== 1) {
        http_response_code(404);
        exit('Document not found.');
    }

    $filePath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('Document not found.');
    }

    $extension = strtolower(pathinfo($storedName, PATHINFO_EXTENSION));
    $contentTypes = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];
    header('Content-Type: ' . $contentTypes[$extension]);
    header('Content-Disposition: inline; filename="application-document-' . $documentId . '.' . $extension . '"');
    header('Content-Length: ' . filesize($filePath));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    readfile($filePath);
    exit;
}
function status_id(string $name): int {
    $stmt = db()->prepare('SELECT application_status_id FROM application_status WHERE status_name = ?');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        throw new RuntimeException('Unknown application status.');
    }
    return (int)$id;
}
function student_is_eligible_for_scholarship_program(string $programCode, ?string $degreeCode, ?string $yearLevel): bool {
    return $programCode !== 'PLDT' || ($degreeCode === 'BSED' && $yearLevel === '1st Year');
}
function workspace_icon(string $name, string $class = 'workspace-nav-icon'): string {
    static $icons = [
        'dashboard' => 'akar-icons--dashboard.svg',
        'programs' => 'boxicons--medal-alt.svg',
        'application' => 'andrsrxn--file-content.svg',
        'applicants' => 'akar-icons--people-multiple.svg',
        'checklist' => 'andrsrxn--clipboard-check.svg',
        'medal' => 'akar-icons--person-check.svg',
        'monitoring' => 'boxicons--check-shield-filled.svg',
        'loa' => 'andrsrxn--file-history.svg',
        'announcements' => 'griddy-icons--announcement-alt-01.svg',
        'profile' => 'akar-icons--person.svg',
        'signout' => 'stash--signout.svg',
    ];

    if (!isset($icons[$name])) {
        throw new InvalidArgumentException('Unknown workspace icon.');
    }

    return '<img class="' . e($class) . '" src="../assets/' . e($icons[$name]) . '" alt="" aria-hidden="true">';
}
function send_document_correction_email(
    string $recipientEmail,
    string $recipientName,
    string $programName,
    array $corrections
): void {
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) || !$corrections) {
        throw new InvalidArgumentException('A valid recipient and at least one correction are required.');
    }

    $escape = static fn(string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $htmlCorrections = '';
    $textCorrections = [];
    foreach ($corrections as $correction) {
        $requirementName = is_string($correction['requirement_name'] ?? null)
            ? $correction['requirement_name']
            : '';
        $remark = is_string($correction['remark'] ?? null) ? trim($correction['remark']) : '';
        $note = $remark !== '' ? $remark : 'Please upload a clear, correct file.';
        $htmlCorrections .= '<li><strong>' . $escape($requirementName) . '</strong>: ' . $escape($note) . '</li>';
        $textCorrections[] = '- ' . $requirementName . ': ' . $note;
    }

    try {
        $mailer = create_gmail_mailer();
        $mailer->addAddress($recipientEmail, $recipientName);
        $mailer->Subject = 'Document correction requested - CvSU Scholarship Portal';
        $mailer->isHTML(true);
        $mailer->Body = '<p>Hello ' . $escape($recipientName) . ',</p>'
            . '<p>OSAS requested a correction to documents for <strong>' . $escape($programName) . '</strong>:</p>'
            . '<ul>' . $htmlCorrections . '</ul>'
            . '<p>Sign in to the scholarship portal, open <strong>My Applications</strong>, and replace the flagged files.</p>';
        $mailer->AltBody = "Hello {$recipientName},\n\n"
            . "OSAS requested a correction to documents for {$programName}:\n"
            . implode("\n", $textCorrections)
            . "\n\nSign in to the scholarship portal, open My Applications, and replace the flagged files.";
        $mailer->send();
    } catch (\PHPMailer\PHPMailer\Exception $exception) {
        throw new GmailNotificationException('Gmail delivery failed.', 0, $exception);
    }
}

function create_gmail_mailer(bool $keepAlive = false): \PHPMailer\PHPMailer\PHPMailer {
    $gmailAddress = getenv('CVSU_GMAIL_ADDRESS');
    $gmailAppPassword = getenv('CVSU_GMAIL_APP_PASSWORD');
    if (
        !is_string($gmailAddress)
        || !filter_var($gmailAddress, FILTER_VALIDATE_EMAIL)
        || !is_string($gmailAppPassword)
        || trim($gmailAppPassword) === ''
    ) {
        throw new GmailNotificationException('Gmail SMTP settings are not configured.');
    }

    $autoloadPath = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoloadPath)) {
        throw new GmailNotificationException('Email dependencies are not installed.');
    }
    require_once $autoloadPath;

    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = 'smtp.gmail.com';
    $mailer->SMTPAuth = true;
    $mailer->Username = $gmailAddress;
    $mailer->Password = preg_replace('/\s+/', '', $gmailAppPassword);
    $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = 587;
    $mailer->Timeout = 15;
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom($gmailAddress, 'CvSU Bacoor OSAS');
    $mailer->SMTPKeepAlive = $keepAlive;

    return $mailer;
}

function send_announcement_emails(array $recipients, string $title, string $content): array {
    if ($title === '' || $content === '') {
        throw new InvalidArgumentException('An announcement title and message are required.');
    }
    if (!$recipients) {
        return ['sent' => 0, 'failed' => 0];
    }

    try {
        $mailer = create_gmail_mailer(true);
    } catch (\PHPMailer\PHPMailer\Exception $exception) {
        throw new GmailNotificationException('Gmail mailer could not be initialized.', 0, $exception);
    }
    $escape = static fn(string $value): string => htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $sent = 0;
    $failed = 0;

    try {
        foreach ($recipients as $recipient) {
            $email = is_string($recipient['gmail'] ?? null) ? trim($recipient['gmail']) : '';
            $name = trim(
                (is_string($recipient['first_name'] ?? null) ? $recipient['first_name'] : '')
                . ' '
                . (is_string($recipient['last_name'] ?? null) ? $recipient['last_name'] : '')
            );
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failed++;
                continue;
            }

            try {
                $mailer->clearAddresses();
                $mailer->addAddress($email, $name);
                $mailer->Subject = 'CvSU Scholarship Portal announcement: ' . $title;
                $mailer->isHTML(true);
                $mailer->Body = '<p>Hello ' . $escape($name) . ',</p>'
                    . '<h2>' . $escape($title) . '</h2>'
                    . '<p>' . nl2br($escape($content)) . '</p>'
                    . '<p>Sign in to the CvSU Scholarship Portal to view this announcement.</p>';
                $mailer->AltBody = "Hello {$name},\n\n{$title}\n\n{$content}\n\n"
                    . 'Sign in to the CvSU Scholarship Portal to view this announcement.';
                $mailer->send();
                $sent++;
            } catch (\PHPMailer\PHPMailer\Exception $exception) {
                $failed++;
                error_log('Announcement Gmail delivery failed: ' . $exception->getMessage());
            }
        }
    } finally {
        $mailer->smtpClose();
    }

    return ['sent' => $sent, 'failed' => $failed];
}
function validate_application_document_upload(array $file): array {
    $uploadError = filter_var($file['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
    if ($uploadError !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'A selected document exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'A selected document exceeds the allowed size.',
            UPLOAD_ERR_PARTIAL => 'A document upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_FILE => 'Upload a file for every listed requirement.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server upload directory is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not receive an uploaded document.',
            UPLOAD_ERR_EXTENSION => 'A server extension stopped a document upload.',
        ];
        throw new InvalidArgumentException($messages[$uploadError] ?? 'A document upload failed. Please try again.');
    }

    $fileName = is_string($file['name'] ?? null) ? $file['name'] : '';
    $temporaryPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $allowedMimeTypes = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];
    $fileSize = is_file($temporaryPath) ? filesize($temporaryPath) : false;
    $actualMimeType = is_uploaded_file($temporaryPath)
        ? (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath)
        : false;

    if (
        !isset($allowedMimeTypes[$extension])
        || $actualMimeType !== $allowedMimeTypes[$extension]
        || $fileSize === false
        || $fileSize < 1
        || $fileSize > 5 * 1024 * 1024
    ) {
        throw new InvalidArgumentException('Each document must be a valid PDF, JPG, or PNG file no larger than 5 MB.');
    }

    return ['temporary_path' => $temporaryPath, 'extension' => $extension];
}
function store_application_document_upload(array $upload): string {
    if (
        !is_dir(APPLICATION_UPLOAD_DIR)
        && !mkdir(APPLICATION_UPLOAD_DIR, 0750, true)
        && !is_dir(APPLICATION_UPLOAD_DIR)
    ) {
        throw new ApplicationDocumentStorageException('Document storage is unavailable.');
    }
    if (!is_writable(APPLICATION_UPLOAD_DIR)) {
        throw new ApplicationDocumentStorageException('Document storage is unavailable.');
    }

    $extension = $upload['extension'] ?? '';
    if (!is_string($extension) || !in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        throw new InvalidArgumentException('The document upload is invalid.');
    }
    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
    $storedPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
    if (!move_uploaded_file((string)($upload['temporary_path'] ?? ''), $storedPath)) {
        throw new ApplicationDocumentStorageException('The server could not store an uploaded document.');
    }
    return $storedName;
}

class ApplicationDocumentStorageException extends RuntimeException {}
class GmailNotificationException extends RuntimeException {}
