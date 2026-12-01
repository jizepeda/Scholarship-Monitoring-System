<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('dashboard.php?view=applications');
}

$documentId = filter_var($_POST['document_id'] ?? null, FILTER_VALIDATE_INT);
$documentId = is_int($documentId) && $documentId > 0 ? $documentId : 0;
$returnPath = 'dashboard.php?view=applications';

if (!workspace_csrf_valid()) {
    workspace_notice('Your form session expired. Reload the page and submit again.', 'error');
    redirect($returnPath);
}

$stmt = db()->prepare(
    "SELECT d.app_doc_id, d.application_id, d.requirement_name, d.document_path,
            d.submission_status, d.remark, ast.status_name AS application_status
     FROM application_document d
     JOIN application a ON a.application_id=d.application_id
     JOIN application_status ast ON ast.application_status_id=a.application_status_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     WHERE d.app_doc_id=? AND e.student_id=?"
);
$stmt->execute([$documentId, user()['id']]);
$document = $stmt->fetch();
if (!$document || $document['application_status'] !== 'Pending') {
    workspace_notice('This document is not available for replacement.', 'error');
    redirect($returnPath);
}
if ($document['submission_status'] === 'Submitted') {
    workspace_notice('Verified documents cannot be replaced.', 'error');
    redirect($returnPath);
}

$file = $_FILES['document'] ?? null;
if (!is_array($file)) {
    workspace_notice('Choose a PDF, JPG, or PNG document to upload.', 'error');
    redirect($returnPath);
}
try {
    $validatedUpload = validate_application_document_upload($file);
} catch (InvalidArgumentException $exception) {
    workspace_notice($exception->getMessage(), 'error');
    redirect($returnPath);
}

try {
    $storedName = store_application_document_upload($validatedUpload);
} catch (ApplicationDocumentStorageException $exception) {
    workspace_notice('The replacement document could not be saved. Please try again.', 'error');
    redirect($returnPath);
}
$storedPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;

try {
    db()->beginTransaction();
    $stmt = db()->prepare(
        "SELECT d.document_path, d.submission_status, ast.status_name AS application_status
         FROM application_document d
         JOIN application a ON a.application_id=d.application_id
         JOIN application_status ast ON ast.application_status_id=a.application_status_id
         JOIN enrollment e ON e.enrollment_id=a.enrollment_id
         WHERE d.app_doc_id=? AND e.student_id=? FOR UPDATE"
    );
    $stmt->execute([$documentId, user()['id']]);
    $currentDocument = $stmt->fetch();
    $canReplace = $currentDocument
        && $currentDocument['application_status'] === 'Pending'
        && $currentDocument['submission_status'] !== 'Submitted';
    if (!$canReplace) {
        db()->rollBack();
        unlink($storedPath);
        workspace_notice(
            $currentDocument && $currentDocument['submission_status'] === 'Submitted'
                ? 'This document was verified and can no longer be replaced.'
                : 'This document is no longer available for replacement.',
            'error'
        );
        redirect($returnPath);
    }

    $oldStoredName = $currentDocument['document_path'];
    $stmt = db()->prepare(
        "UPDATE application_document
         SET document_path=?, submission_status='Missing', remark=NULL
         WHERE app_doc_id=?"
    );
    $stmt->execute([$storedName, $documentId]);
    if ($stmt->rowCount() !== 1) {
        db()->rollBack();
        unlink($storedPath);
        workspace_notice('The replacement could not be attached. Reload and try again.', 'error');
        redirect($returnPath);
    }
    db()->commit();
} catch (Throwable $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    if (is_file($storedPath)) {
        unlink($storedPath);
    }
    throw $exception;
}

if (
    is_string($oldStoredName)
    && $oldStoredName !== $storedName
    && preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpe?g|png)\z/', $oldStoredName) === 1
) {
    $oldPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $oldStoredName;
    if (is_file($oldPath)) {
        unlink($oldPath);
    }
}

workspace_notice('Your corrected document was uploaded for OSAS review.');
redirect($returnPath);
