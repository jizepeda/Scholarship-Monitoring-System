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

$degreeProgramId = filter_var($_POST['degree_program_id'] ?? null, FILTER_VALIDATE_INT);
$yearLevelId = filter_var($_POST['year_level_id'] ?? null, FILTER_VALIDATE_INT);
$gwa = filter_var($_POST['gwa'] ?? null, FILTER_VALIDATE_FLOAT);
$units = filter_var($_POST['units_enrolled'] ?? null, FILTER_VALIDATE_INT);
$income = filter_var($_POST['family_income'] ?? null, FILTER_VALIDATE_FLOAT);
$degreeCode = false;
$yearName = false;

if (is_int($degreeProgramId) && $degreeProgramId > 0) {
    $validDegree = db()->prepare('SELECT code FROM degree_program WHERE degree_program_id=?');
    $validDegree->execute([$degreeProgramId]);
    $degreeCode = $validDegree->fetchColumn();
}
if (is_int($yearLevelId) && $yearLevelId > 0) {
    $validYear = db()->prepare('SELECT year_level FROM year_level WHERE year_level_id=?');
    $validYear->execute([$yearLevelId]);
    $yearName = $validYear->fetchColumn();
}

$error = null;
if (!workspace_csrf_valid()) {
    $error = 'Your form session expired. Reload the page and submit again.';
} elseif (!$termId) {
    $error = 'There is no active academic term. Please contact the scholarship coordinator.';
} elseif (!$programId || !$selectedProgram) {
    $error = 'This scholarship is no longer open for applications.';
} elseif (
    !$degreeProgramId || !$yearLevelId
    || $degreeCode === false || $yearName === false
    || $gwa === false || $gwa === null || $gwa < 1 || $gwa > 5
    || $units === false || $units === null || $units < 1
    || $income === false || $income === null || $income < 0
) {
    $error = 'Please provide valid application and academic information.';
} elseif (
    $selectedProgram['code'] === 'PLDT'
    && ($degreeCode !== 'BSED' || $yearName !== '1st Year')
) {
    $error = 'PLDT Gabay Guro is only open to first-year BSED (Education) students.';
}

$validatedUploads = [];
$maxFileSize = 5 * 1024 * 1024;
$allowedMimeTypes = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
];

if ($error === null && $requiredDocuments) {
    $files = $_FILES['documents'] ?? null;
    if (
        !is_array($files)
        || !is_array($files['name'] ?? null)
        || !is_array($files['type'] ?? null)
        || !is_array($files['tmp_name'] ?? null)
        || !is_array($files['error'] ?? null)
        || !is_array($files['size'] ?? null)
    ) {
        $error = 'Upload a file for every listed requirement.';
    } else {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        foreach ($requiredDocuments as $index => $requirement) {
            $uploadError = filter_var($files['error'][$index] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
            if ($uploadError !== UPLOAD_ERR_OK) {
                $error = match ($uploadError) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'A selected document exceeds the server upload limit.',
                    UPLOAD_ERR_PARTIAL => 'A document upload was interrupted. Please try again.',
                    UPLOAD_ERR_NO_FILE => 'Upload a file for every listed requirement.',
                    UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not receive an uploaded document.',
                    UPLOAD_ERR_EXTENSION => 'A server extension stopped a document upload.',
                    default => 'A document upload failed. Please try again.'
                };
                break;
            }

            $fileName = is_string($files['name'][$index] ?? null) ? $files['name'][$index] : '';
            $temporaryPath = is_string($files['tmp_name'][$index] ?? null) ? $files['tmp_name'][$index] : '';
            $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $fileSize = is_file($temporaryPath) ? filesize($temporaryPath) : false;
            $actualMimeType = is_uploaded_file($temporaryPath) ? $finfo->file($temporaryPath) : false;

            if (
                !isset($allowedMimeTypes[$extension])
                || $actualMimeType !== $allowedMimeTypes[$extension]
                || $fileSize === false
                || $fileSize < 1
                || $fileSize > $maxFileSize
            ) {
                $error = 'Each document must be a valid PDF, JPG, or PNG file no larger than 5 MB.';
                break;
            }

            $validatedUploads[] = [
                'requirement_name' => $requirement,
                'temporary_path' => $temporaryPath,
                'extension' => $extension,
            ];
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

if ($validatedUploads && !is_dir(APPLICATION_UPLOAD_DIR) && !mkdir(APPLICATION_UPLOAD_DIR, 0750, true) && !is_dir(APPLICATION_UPLOAD_DIR)) {
    workspace_notice('Document storage is unavailable. Please contact the scholarship coordinator.', 'error');
    redirect($returnPath);
}
if ($validatedUploads && !is_writable(APPLICATION_UPLOAD_DIR)) {
    workspace_notice('Document storage is unavailable. Please contact the scholarship coordinator.', 'error');
    redirect($returnPath);
}

$movedFiles = [];
$storageError = false;
try {
    db()->beginTransaction();
    $enrollmentStatusId = db()->query(
        "SELECT enrollment_status_id FROM enrollment_status WHERE status_name='Enrolled'"
    )->fetchColumn();
    if ($enrollmentStatusId === false) {
        throw new RuntimeException('The Enrolled status is not configured.');
    }

    $stmt = db()->prepare(
        'INSERT INTO enrollment
         (student_id, term_id, degree_program_id, enrollment_status_id, year_level_id, gwa, units_enrolled, cor_submitted)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE degree_program_id=VALUES(degree_program_id),
         enrollment_status_id=VALUES(enrollment_status_id), year_level_id=VALUES(year_level_id),
         gwa=VALUES(gwa), units_enrolled=VALUES(units_enrolled), cor_submitted=VALUES(cor_submitted)'
    );
    $stmt->execute([
        user()['id'], $termId, $degreeProgramId, $enrollmentStatusId, $yearLevelId,
        $gwa, $units, isset($_POST['cor_submitted']) ? 1 : 0
    ]);

    $stmt = db()->prepare('SELECT enrollment_id FROM enrollment WHERE student_id=? AND term_id=?');
    $stmt->execute([user()['id'], $termId]);
    $enrollmentId = (int)$stmt->fetchColumn();

    $stmt = db()->prepare(
        'INSERT INTO application
         (enrollment_id, scholarship_program_id, application_status_id, family_income, applied_date)
         VALUES (?, ?, ?, ?, CURDATE())'
    );
    $stmt->execute([$enrollmentId, $programId, status_id('Pending'), $income]);
    $applicationId = (int)db()->lastInsertId();

    $documentStmt = db()->prepare(
        "INSERT INTO application_document
         (application_id, requirement_name, document_path, submission_status)
         VALUES (?, ?, ?, 'Missing')"
    );
    foreach ($validatedUploads as $upload) {
        $storedName = bin2hex(random_bytes(16)) . '.' . $upload['extension'];
        $storedPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($upload['temporary_path'], $storedPath)) {
            $storageError = true;
            throw new RuntimeException('The server could not store an uploaded document.');
        }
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
    if ($storageError) {
        workspace_notice('A document could not be saved. No application was submitted. Please try again.', 'error');
        redirect($returnPath);
    }
    throw $exception;
}
