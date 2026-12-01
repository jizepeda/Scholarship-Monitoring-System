<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!is_int($documentId) || $documentId < 1) {
    http_response_code(404);
    exit('Document not found.');
}

$stmt = db()->prepare(
    'SELECT d.document_path
     FROM application_document d
     JOIN application a ON a.application_id=d.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     WHERE d.app_doc_id=? AND e.student_id=?'
);
$stmt->execute([$documentId, user()['id']]);
$storedName = $stmt->fetchColumn();
if (!is_string($storedName)) {
    http_response_code(404);
    exit('Document not found.');
}

serve_application_document_file($documentId, $storedName);
