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
