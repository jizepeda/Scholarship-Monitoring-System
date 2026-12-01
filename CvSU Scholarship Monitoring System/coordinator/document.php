<?php
require_once __DIR__ . '/../helpers.php';
require_role('coordinator');

$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!is_int($documentId) || $documentId < 1) {
    http_response_code(404);
    exit('Document not found.');
}

$stmt = db()->prepare('SELECT document_path FROM application_document WHERE app_doc_id=?');
$stmt->execute([$documentId]);
$storedName = $stmt->fetchColumn();
if (
    !is_string($storedName)
    || preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpe?g|png)\z/', $storedName) !== 1
) {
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
