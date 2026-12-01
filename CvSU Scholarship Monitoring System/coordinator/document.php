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
if (!is_string($storedName)) {
    http_response_code(404);
    exit('Document not found.');
}

serve_application_document_file($documentId, $storedName);
