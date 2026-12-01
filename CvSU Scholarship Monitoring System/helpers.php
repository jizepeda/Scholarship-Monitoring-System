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
        'dashboard' => '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="5" rx="1.5"/><rect x="13" y="10" width="8" height="11" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/>',
        'programs' => '<path d="m2 10 10-5 10 5-10 5-10-5Z"/><path d="M6 12v4.5c3.5 2.5 8.5 2.5 12 0V12M22 10v6"/>',
        'application' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>',
        'applicants' => '<path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M20 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'checklist' => '<rect x="5" y="4" width="14" height="18" rx="2"/><path d="M9 4.5V3a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v1.5m-7 7.5 1.5 1.5L12 11m2 1h2M8 17h8"/>',
        'medal' => '<circle cx="12" cy="8" r="5"/><path d="m8.4 12.1-1 9L12 18l4.6 3.1-1-9"/>',
        'monitoring' => '<path d="M3 3v18h18M7 14l4-4 4 3 6-7"/>',
        'loa' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/><circle cx="12" cy="15" r="3"/><path d="M12 13v2l1.5 1"/>',
        'announcements' => '<path d="M3 11v2a2 2 0 0 0 2 2h2l9 5V4l-9 5H5a2 2 0 0 0-2 2Z"/><path d="m12 16 2 5m5-12a4 4 0 0 1 0 6"/>',
        'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'signout' => '<path d="m10 17 5-5-5-5m5 5H3"/><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>',
    ];

    if (!isset($icons[$name])) {
        throw new InvalidArgumentException('Unknown workspace icon.');
    }

    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . $icons[$name]
        . '</svg>';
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
