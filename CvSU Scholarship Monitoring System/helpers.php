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
    if (!user() || user()['role'] !== $role) {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $base = preg_replace('#/(student|coordinator)/[^/]+$#', '', $script);
        redirect(rtrim((string)$base, '/') . '/login.php');
    }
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
        'applicants' => 'andrsrxn--file-content.svg',
        'checklist' => 'andrsrxn--file-history.svg',
        'medal' => 'boxicons--medal-alt.svg',
        'monitoring' => 'andrsrxn--file-history.svg',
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
