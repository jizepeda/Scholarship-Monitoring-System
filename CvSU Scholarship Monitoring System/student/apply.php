<?php
require_once __DIR__ . '/../helpers.php';
require_role('student');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('dashboard.php?view=programs');
}

$programId = filter_var($_POST['program_id'] ?? null, FILTER_VALIDATE_INT);
$programId = is_int($programId) && $programId > 0 ? $programId : 0;
$returnPath = 'dashboard.php?view=programs' . ($programId ? '&open_program=' . $programId : '');
$termId = db()->query('SELECT term_id FROM academic_term WHERE is_active=1 LIMIT 1')->fetchColumn();

$stmt = db()->prepare(
    'SELECT scholarship_program_id, code, required_docs_text
     FROM scholarship_program WHERE scholarship_program_id=? AND is_open=1'
);
$stmt->execute([$programId]);
$selectedProgram = $stmt->fetch() ?: null;
$requiredDocuments = $selectedProgram
    ? array_values(array_filter(
        array_map(
            'trim',
            preg_split('/\R/', (string)$selectedProgram['required_docs_text'], -1, PREG_SPLIT_NO_EMPTY) ?: []
        ),
        static fn(string $requirement): bool => $requirement !== ''
    ))
    : [];

$enrollment = null;
if ($termId) {
    $stmt = db()->prepare(
        'SELECT e.enrollment_id, dp.code AS degree_code, yl.year_level
         FROM enrollment e
         JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
         JOIN year_level yl ON yl.year_level_id=e.year_level_id
         WHERE e.student_id=? AND e.term_id=? LIMIT 1'
    );
    $stmt->execute([user()['id'], $termId]);
    $enrollment = $stmt->fetch() ?: null;
}

$error = null;
if (!workspace_csrf_valid()) {
    $error = 'Your form session expired. Reload the page and submit again.';
} elseif (!$termId) {
    $error = 'There is no active academic term. Please contact the scholarship coordinator.';
} elseif (!$programId || !$selectedProgram) {
    $error = 'This scholarship is no longer open for applications.';
} elseif (!$enrollment) {
    $error = 'Your enrollment for the active term could not be found. Please contact the scholarship coordinator.';
} elseif (!student_is_eligible_for_scholarship_program(
    $selectedProgram['code'],
    $enrollment['degree_code'],
    $enrollment['year_level']
)) {
    $error = 'PLDT Gabay Guro is only open to first-year BSED (Education) students.';
}

$validatedUploads = [];
if ($error === null && $requiredDocuments) {
    $files = $_FILES['documents'] ?? null;
    if (
        !is_array($files)
        || !is_array($files['name'] ?? null)
        || !is_array($files['tmp_name'] ?? null)
        || !is_array($files['error'] ?? null)
    ) {
        $error = 'Upload a file for every listed requirement.';
    } else {
        foreach ($requiredDocuments as $index => $requirement) {
            try {
                $validatedUploads[] = [
                    'requirement_name' => $requirement,
                    'upload' => validate_application_document_upload([
                        'name' => $files['name'][$index] ?? null,
                        'tmp_name' => $files['tmp_name'][$index] ?? null,
                        'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                    ]),
                ];
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                break;
            }
        }
    }
}

if ($error === null) {
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM application a
         JOIN enrollment e ON e.enrollment_id=a.enrollment_id
         WHERE e.student_id=? AND e.term_id=? AND a.scholarship_program_id=?'
    );
    $stmt->execute([user()['id'], $termId, $programId]);
    if ((int)$stmt->fetchColumn() > 0) {
        $error = 'You have already applied for this scholarship in the active term.';
    }
}

if ($error !== null) {
    workspace_notice($error, 'error');
    redirect($returnPath);
}

$movedFiles = [];
$storageError = false;
try {
    db()->beginTransaction();
    $stmt = db()->prepare(
        'INSERT INTO application
         (enrollment_id, scholarship_program_id, application_status_id, applied_date)
         VALUES (?, ?, ?, CURDATE())'
    );
    $stmt->execute([(int)$enrollment['enrollment_id'], $programId, status_id('Pending')]);
    $applicationId = (int)db()->lastInsertId();

    $documentStmt = db()->prepare(
        "INSERT INTO application_document
         (application_id, requirement_name, document_path, submission_status)
         VALUES (?, ?, ?, 'Missing')"
    );
    foreach ($validatedUploads as $upload) {
        try {
            $storedName = store_application_document_upload($upload['upload']);
        } catch (ApplicationDocumentStorageException $exception) {
            $storageError = true;
            throw $exception;
        }
        $storedPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
        $movedFiles[] = $storedPath;
        $documentStmt->execute([$applicationId, $upload['requirement_name'], $storedName]);
    }

    db()->commit();
    workspace_notice('Your application and required documents were submitted successfully.');
    redirect('dashboard.php?view=applications');
} catch (PDOException $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    foreach ($movedFiles as $movedFile) {
        if (is_file($movedFile)) {
            unlink($movedFile);
        }
    }
    if ($exception->getCode() === '23000') {
        workspace_notice('You have already applied for this scholarship in the active term.', 'error');
        redirect($returnPath);
    }
    throw $exception;
} catch (Throwable $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    foreach ($movedFiles as $movedFile) {
        if (is_file($movedFile)) {
            unlink($movedFile);
        }
    }
    if ($storageError || $exception instanceof ApplicationDocumentStorageException) {
        workspace_notice('A document could not be saved. No application was submitted. Please try again.', 'error');
        redirect($returnPath);
    }
    throw $exception;
}
