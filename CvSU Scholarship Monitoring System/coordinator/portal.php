<?php
require_once __DIR__ . '/../helpers.php';
require_role('coordinator');

$views = ['overview', 'programs', 'applicants', 'checklist', 'grantees', 'monitoring', 'loa', 'announcements'];
$view = is_string($_GET['view'] ?? null) && in_array($_GET['view'], $views, true)
    ? $_GET['view']
    : 'overview';
$returnView = static function (): string {
    $candidate = is_string($_POST['return_view'] ?? null) ? $_POST['return_view'] : 'overview';
    return in_array($candidate, ['overview', 'programs', 'applicants', 'checklist', 'grantees', 'monitoring', 'loa', 'announcements'], true)
        ? $candidate
        : 'overview';
};
$finishPost = static function (string $destination): never {
    $url = 'dashboard.php?view=' . rawurlencode($destination);
    $returnParams = [];
    if (in_array($destination, ['applicants', 'checklist', 'grantees', 'monitoring'], true)) {
        $program = is_string($_POST['return_program'] ?? null) ? trim($_POST['return_program']) : '';
        $query = is_string($_POST['return_q'] ?? null) ? trim($_POST['return_q']) : '';
        if ($program !== '' && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $program)) {
            $returnParams['program'] = $program;
        }
        if ($query !== '' && strlen($query) <= 200) {
            $returnParams['q'] = $query;
        }
        if ($destination === 'grantees') {
            $accountStatus = is_string($_POST['return_account_status'] ?? null)
                ? $_POST['return_account_status']
                : 'ALL';
            if (in_array($accountStatus, [
                'ALL',
                'ACCOUNT_ACTIVE',
                'ACCOUNT_PENDING',
                'ACCOUNT_REJECTED',
                'ACCOUNT_NOT_REGISTERED',
                'ACCOUNT_DISABLED',
                'STANDING_ACTIVE',
                'STANDING_ON_LEAVE',
                'STANDING_INACTIVE',
            ], true)) {
                $returnParams['account_status'] = $accountStatus;
            }
        }
        if ($destination === 'checklist') {
            $applicationId = filter_var($_POST['return_application_id'] ?? null, FILTER_VALIDATE_INT);
            $appStatus = is_string($_POST['return_app_status'] ?? null) ? $_POST['return_app_status'] : '';
            if ($applicationId) {
                $returnParams['application_id'] = $applicationId;
                $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
                if (in_array($action, ['update_document', 'reject_application', 'notify_applicant'], true)) {
                    $returnParams['open_checklist'] = '1';
                }
                if (in_array($appStatus, ['ALL', 'Pending', 'Approved', 'Rejected'], true)) {
                    $returnParams['app_status'] = $appStatus;
                }
            } elseif ($destination === 'monitoring') {
                $term = is_string($_POST['return_term'] ?? null) ? trim($_POST['return_term']) : '';
                if ($term === 'ALL' || ($term !== '' && preg_match('/^\d{1,10}$/', $term))) {
                    $returnParams['monitoring_term'] = $term;
                }
            }
        }
    } elseif ($destination === 'announcements') {
        $query = is_string($_POST['return_q'] ?? null) ? trim($_POST['return_q']) : '';
        if ($query !== '' && strlen($query) <= 200) {
            $returnParams['announcement_q'] = $query;
        }
    }
    if ($returnParams) {
        $url .= '&' . http_build_query($returnParams);
    }
    redirect($url);
};
$validDate = static function (string $date): bool {
    if ($date === '') {
        return true;
    }
    $parts = explode('-', $date);
    return count($parts) === 3 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        && checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
};
$approveApplication = static function (int $applicationId, array $application): void {
    $stmt = db()->prepare("SELECT grantee_status_id FROM grantee_status WHERE status_name='Active'");
    $stmt->execute();
    $activeId = $stmt->fetchColumn();
    if ($activeId === false) {
        throw new RuntimeException('The Active grantee status is not configured.');
    }

    $stmt = db()->prepare(
        'INSERT INTO grantee (application_id, grantee_status_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE grantee_status_id=VALUES(grantee_status_id)'
    );
    $stmt->execute([$applicationId, (int)$activeId]);

    $stmt = db()->prepare(
        "INSERT INTO announcement
         (coordinator_id, title, target_audience, content, recipient_student_id, application_id)
         VALUES (?, 'Scholarship application approved', 'Applicant', ?, ?, ?)
         ON DUPLICATE KEY UPDATE content=VALUES(content), is_published=1"
    );
    $stmt->execute([
        user()['id'],
        'Your application for ' . $application['program_name'] . ' has been approved. The OSAS coordinator will provide your portal account.',
        $application['student_id'],
        $applicationId
    ]);
};
$deliverAnnouncementEmail = static function (string $title, string $audience, string $content): array {
    $stmt = db()->prepare(
        "SELECT s.first_name, s.last_name, s.gmail
         FROM student s
         WHERE s.account_status='approved'
           AND (
               ? IN ('All', 'All Scholars & Applicants')
               OR EXISTS (
                   SELECT 1
                   FROM application a
                   JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                   JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
                   WHERE e.student_id=s.student_id
                     AND ? LIKE CONCAT('%', p.code, '%')
               )
           )
         ORDER BY s.student_id"
    );
    $stmt->execute([$audience, $audience]);
    $recipients = $stmt->fetchAll();
    $delivery = send_announcement_emails($recipients, $title, $content);

    return ['total' => count($recipients)] + $delivery;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $destination = $returnView();
    if (!workspace_csrf_valid()) {
        workspace_notice('Your session expired. Reload the page and try again.', 'error');
        $finishPost($destination);
    }

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'update_program') {
        $programId = filter_var($_POST['program_id'] ?? null, FILTER_VALIDATE_INT);
        $startDate = is_string($_POST['start_date'] ?? null) ? trim($_POST['start_date']) : '';
        $endDate = is_string($_POST['end_date'] ?? null) ? trim($_POST['end_date']) : '';
        $slots = is_string($_POST['slots_label'] ?? null) ? trim($_POST['slots_label']) : '';
        $retention = is_string($_POST['retention_rule'] ?? null) ? trim($_POST['retention_rule']) : '';
        $documents = is_string($_POST['required_docs_text'] ?? null) ? trim($_POST['required_docs_text']) : '';
        $physicalDocuments = is_string($_POST['physical_docs_text'] ?? null) ? trim($_POST['physical_docs_text']) : '';
        $rules = is_string($_POST['important_rules_text'] ?? null) ? trim($_POST['important_rules_text']) : '';
        $isOpen = ($_POST['is_open'] ?? '') === '1' ? 1 : 0;

        if (!$programId || !$validDate($startDate) || !$validDate($endDate)) {
            workspace_notice('Choose a program and enter valid dates.', 'error');
        } elseif ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
            workspace_notice('The end date must be on or after the start date.', 'error');
        } elseif (
            strlen($slots) > 150 || strlen($retention) > 10000
            || strlen($documents) > 20000 || strlen($physicalDocuments) > 20000
            || strlen($rules) > 20000
        ) {
            workspace_notice('One or more program details are too long.', 'error');
        } else {
            $stmt = db()->prepare(
                'UPDATE scholarship_program
                 SET is_open=?, start_date=?, end_date=?, slots_label=?, retention_rule=?,
                     required_docs_text=?, physical_docs_text=?, important_rules_text=?
                 WHERE scholarship_program_id=?'
            );
            $stmt->execute([
                $isOpen, $startDate ?: null, $endDate ?: null, $slots ?: null,
                $retention ?: null, $documents ?: null, $physicalDocuments ?: null, $rules ?: null, $programId
            ]);
            workspace_notice('Scholarship program details saved.');
        }
    } elseif ($action === 'toggle_program') {
        $programId = filter_var($_POST['program_id'] ?? null, FILTER_VALIDATE_INT);
        $isOpenValue = $_POST['is_open'] ?? null;
        if (!$programId || !is_string($isOpenValue) || !in_array($isOpenValue, ['0', '1'], true)) {
            workspace_notice('Choose a valid scholarship program status.', 'error');
        } else {
            $stmt = db()->prepare('UPDATE scholarship_program SET is_open=? WHERE scholarship_program_id=?');
            $stmt->execute([(int)$isOpenValue, $programId]);
            workspace_notice($isOpenValue === '1' ? 'Scholarship program opened.' : 'Scholarship program closed.');
        }
    } elseif ($action === 'save_checklist') {
        $applicationId = filter_var($_POST['application_id'] ?? null, FILTER_VALIDATE_INT);
        $postedDocuments = $_POST['documents'] ?? null;
        $documentUpdates = [];
        $validUpdates = is_array($postedDocuments);
        if ($validUpdates) {
            foreach ($postedDocuments as $rawDocumentId => $documentData) {
                $documentId = filter_var((string)$rawDocumentId, FILTER_VALIDATE_INT);
                $status = is_array($documentData) && is_string($documentData['submission_status'] ?? null)
                    ? $documentData['submission_status']
                    : '';
                $remark = is_array($documentData) && is_string($documentData['remark'] ?? null)
                    ? trim($documentData['remark'])
                    : '';
                if (!$documentId || !in_array($status, ['Submitted', 'Missing'], true) || strlen($remark) > 255) {
                    $validUpdates = false;
                    break;
                }
                $documentUpdates[(int)$documentId] = ['status' => $status, 'remark' => $remark];
            }
        }
        if (!$applicationId || !$validUpdates || !$documentUpdates) {
            workspace_notice('Enter valid document review updates.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $stmt = db()->prepare(
                    "SELECT ast.status_name, s.student_id, s.first_name, s.last_name, s.gmail,
                            EXISTS (
                                SELECT 1 FROM grantee g WHERE g.application_id=a.application_id
                            ) AS is_grantee,
                            p.program_name
                     FROM application a
                     JOIN application_status ast ON ast.application_status_id=a.application_status_id
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     JOIN student s ON s.student_id=e.student_id
                     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
                     WHERE a.application_id=? FOR UPDATE"
                );
                $stmt->execute([$applicationId]);
                $application = $stmt->fetch();
                $stmt = db()->prepare(
                    'SELECT app_doc_id, requirement_name, document_path, submission_status, remark
                     FROM application_document WHERE application_id=? FOR UPDATE'
                );
                $stmt->execute([$applicationId]);
                $applicationDocumentRecords = $stmt->fetchAll();
                $existingDocumentsById = [];
                foreach ($applicationDocumentRecords as $documentRecord) {
                    $existingDocumentsById[(int)$documentRecord['app_doc_id']] = $documentRecord;
                }
                $applicationDocumentIds = array_keys($existingDocumentsById);
                $submittedDocumentIds = array_keys($documentUpdates);
                $allDocumentsIncluded = count($applicationDocumentIds) === count($documentUpdates)
                    && !array_diff($applicationDocumentIds, $submittedDocumentIds);
                $correctionRemarksComplete = true;
                if ($allDocumentsIncluded) {
                    foreach ($documentUpdates as $documentId => $update) {
                        $existingDocument = $existingDocumentsById[$documentId];
                        if (
                            $update['status'] === 'Missing'
                            && !empty($existingDocument['document_path'])
                            && $update['remark'] === ''
                        ) {
                            $correctionRemarksComplete = false;
                            break;
                        }
                    }
                }
                $reopensVerifiedGranteeDocument = false;
                if ($allDocumentsIncluded && !empty($application['is_grantee'])) {
                    foreach ($documentUpdates as $documentId => $update) {
                        if (
                            $update['status'] === 'Missing'
                            && $existingDocumentsById[$documentId]['submission_status'] === 'Submitted'
                        ) {
                            $reopensVerifiedGranteeDocument = true;
                            break;
                        }
                    }
                }

                if (!$application || !$applicationDocumentIds || !$allDocumentsIncluded) {
                    db()->rollBack();
                    workspace_notice('Application or required documents were not found. Reload and try again.', 'error');
                } elseif (!$correctionRemarksComplete) {
                    db()->rollBack();
                    workspace_notice('Add a correction note for every uploaded file marked as needing correction.', 'error');
                } elseif ($reopensVerifiedGranteeDocument) {
                    db()->rollBack();
                    workspace_notice('A grantee account cannot be moved back to incomplete requirements.', 'error');
                } else {
                    $correctionNotifications = [];
                    $stmt = db()->prepare(
                        'UPDATE application_document SET submission_status=?, remark=?
                         WHERE app_doc_id=? AND application_id=?'
                    );
                    foreach ($documentUpdates as $documentId => $update) {
                        $existingDocument = $existingDocumentsById[$documentId];
                        $newRemark = $update['remark'] !== '' ? $update['remark'] : null;
                        if (
                            $application['status_name'] !== 'Rejected'
                            && $update['status'] === 'Missing'
                            && (
                                $existingDocument['submission_status'] !== 'Missing'
                                || $existingDocument['remark'] !== $newRemark
                            )
                        ) {
                            $correctionNotifications[] = [
                                'requirement_name' => $existingDocument['requirement_name'],
                                'remark' => $update['remark'],
                            ];
                        }
                        $stmt->execute([
                            $update['status'],
                            $newRemark,
                            $documentId,
                            $applicationId
                        ]);
                    }

                    if ($correctionNotifications) {
                        $correctionLines = array_map(
                            static fn(array $correction): string => $correction['requirement_name']
                                . ': '
                                . ($correction['remark'] !== ''
                                    ? $correction['remark']
                                    : 'Please upload a clear, correct file.'),
                            $correctionNotifications
                        );
                        $stmt = db()->prepare(
                            "INSERT INTO announcement
                             (coordinator_id, title, target_audience, content, recipient_student_id)
                             VALUES (?, 'Document correction requested', 'Applicant', ?, ?)"
                        );
                        $stmt->execute([
                            user()['id'],
                            "Please replace the following documents for {$application['program_name']}:\n- "
                                . implode("\n- ", $correctionLines),
                            $application['student_id'],
                        ]);
                    }

                    $stmt = db()->prepare(
                        "SELECT COUNT(*) AS document_total,
                                SUM(CASE WHEN submission_status='Submitted' THEN 1 ELSE 0 END) AS document_submitted
                         FROM application_document WHERE application_id=?"
                    );
                    $stmt->execute([$applicationId]);
                    $documentCounts = $stmt->fetch();
                    $allDocumentsSubmitted = (int)$documentCounts['document_total'] > 0
                        && (int)$documentCounts['document_total'] === (int)$documentCounts['document_submitted'];

                    if ($application['status_name'] !== 'Rejected') {
                        $nextStatus = $allDocumentsSubmitted ? 'Approved' : 'Pending';
                        $stmt = db()->prepare(
                            'UPDATE application SET application_status_id=?, coordinator_id=? WHERE application_id=?'
                        );
                        $stmt->execute([status_id($nextStatus), user()['id'], $applicationId]);
                        if ($nextStatus === 'Approved' && $application['status_name'] !== 'Approved') {
                            $approveApplication($applicationId, $application);
                        } else {
                            $stmt = db()->prepare(
                                "UPDATE announcement SET is_published=0
                                 WHERE application_id=? AND title='Scholarship application approved'"
                            );
                            $stmt->execute([$applicationId]);
                        }
                    }
                    db()->commit();
                    $gmailNotificationSent = false;
                    if ($correctionNotifications) {
                        try {
                            send_document_correction_email(
                                (string)$application['gmail'],
                                trim($application['first_name'] . ' ' . $application['last_name']),
                                (string)$application['program_name'],
                                $correctionNotifications
                            );
                            $gmailNotificationSent = true;
                        } catch (GmailNotificationException $exception) {
                            $previousException = $exception->getPrevious();
                            error_log(
                                'Document correction Gmail notification failed: '
                                . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                            );
                        }
                    }
                    if ($application['status_name'] === 'Rejected') {
                        workspace_notice('Physical requirements saved. The rejected application remains rejected.');
                    } elseif ($correctionNotifications) {
                        workspace_notice(
                            $gmailNotificationSent
                                ? 'Correction request saved and emailed to the student.'
                                : 'Correction request saved and shown in the student portal, but Gmail could not be sent. Check the Gmail setup and server log.',
                            $gmailNotificationSent ? 'success' : 'error'
                        );
                    } elseif ($allDocumentsSubmitted) {
                        workspace_notice('Physical requirements completed. The application was automatically approved.');
                    } else {
                        workspace_notice('Physical requirements saved. The application is pending until all requirements are complete.');
                    }
                }
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'reject_application') {
        $applicationId = filter_var($_POST['application_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$applicationId) {
            workspace_notice('Choose a valid application.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $stmt = db()->prepare(
                    "SELECT s.password_hash
                     FROM application a
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     JOIN student s ON s.student_id=e.student_id
                     WHERE a.application_id=? FOR UPDATE"
                );
                $stmt->execute([$applicationId]);
                $application = $stmt->fetch();
                if (!$application) {
                    db()->rollBack();
                    workspace_notice('Application not found.', 'error');
                } elseif ($application['password_hash'] !== null) {
                    db()->rollBack();
                    workspace_notice('A grantee account holder cannot be rejected.', 'error');
                } else {
                    $stmt = db()->prepare(
                        'UPDATE application SET application_status_id=?, coordinator_id=? WHERE application_id=?'
                    );
                    $stmt->execute([status_id('Rejected'), user()['id'], $applicationId]);
                    $stmt = db()->prepare(
                        "UPDATE announcement SET is_published=0
                         WHERE application_id=? AND title='Scholarship application approved'"
                    );
                    $stmt->execute([$applicationId]);
                    db()->commit();
                    workspace_notice('Application rejected.');
                }
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'create_account') {
        workspace_notice('Students create their own portal accounts during registration.', 'error');
    } elseif ($action === 'notify_applicant') {
        $applicationId = filter_var($_POST['application_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$applicationId) {
            workspace_notice('Choose a valid application.', 'error');
        } else {
            $stmt = db()->prepare(
                "SELECT s.student_id, s.first_name, s.last_name, s.gmail, p.program_name
                 FROM application a
                 JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                 JOIN student s ON s.student_id=e.student_id
                 JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
                 WHERE a.application_id=?"
            );
            $stmt->execute([$applicationId]);
            $applicant = $stmt->fetch();
            $stmt = db()->prepare(
                "SELECT requirement_name FROM application_document
                 WHERE application_id=? AND submission_status!='Submitted'
                   AND (document_path IS NULL OR document_path='' OR remark IS NOT NULL)"
            );
            $stmt->execute([$applicationId]);
            $missingNames = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$applicant) {
                workspace_notice('Application not found.', 'error');
            } elseif (!$missingNames) {
                workspace_notice('There are no missing or incorrect documents to notify about.', 'error');
            } else {
                $message = "Please upload these required documents for {$applicant['program_name']}: " . implode('; ', $missingNames);
                $stmt = db()->prepare(
                    "INSERT INTO announcement
                     (coordinator_id, title, target_audience, content, recipient_student_id)
                     VALUES (?, 'Incomplete scholarship requirements', 'Applicant', ?, ?)"
                );
                $stmt->execute([user()['id'], $message, $applicant['student_id']]);
                $stmt = db()->prepare('UPDATE application SET office_notified=1 WHERE application_id=?');
                $stmt->execute([$applicationId]);
                try {
                    $delivery = send_announcement_emails(
                        [[
                            'gmail' => $applicant['gmail'],
                            'first_name' => $applicant['first_name'],
                            'last_name' => $applicant['last_name'],
                        ]],
                        'Incomplete scholarship requirements',
                        $message
                    );
                } catch (GmailNotificationException $exception) {
                    $previousException = $exception->getPrevious();
                    error_log(
                        'Incomplete requirements Gmail notification failed: '
                        . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                    );
                    $delivery = ['sent' => 0, 'failed' => 1];
                }
                if ($delivery['sent'] !== 1 || $delivery['failed'] > 0) {
                    error_log('Incomplete requirements Gmail notification was not delivered for application ' . $applicationId . '.');
                    workspace_notice(
                        'An in-portal reminder was sent to ' . $applicant['first_name'] . ', but Gmail delivery failed. Check the Gmail setup and server log.',
                        'error'
                    );
                } else {
                    workspace_notice('An in-portal reminder and Gmail email were sent to ' . $applicant['first_name'] . '.');
                }
            }
        }
    } elseif ($action === 'disable_grantee_accounts') {
        $submittedIds = $_POST['grantee_ids'] ?? null;
        $granteeIds = [];
        $selectionIsValid = is_array($submittedIds) && $submittedIds !== [];
        if ($selectionIsValid) {
            foreach ($submittedIds as $candidate) {
                if (!is_int($candidate) && !is_string($candidate)) {
                    $selectionIsValid = false;
                    break;
                }
                $granteeId = filter_var($candidate, FILTER_VALIDATE_INT);
                if ($granteeId === false || $granteeId < 1) {
                    $selectionIsValid = false;
                    break;
                }
                $granteeIds[] = (int)$granteeId;
            }
        }
        $granteeIds = array_values(array_unique($granteeIds));
        if (!$selectionIsValid || !$granteeIds) {
            workspace_notice('Select at least one active portal account to disable.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $placeholders = implode(',', array_fill(0, count($granteeIds), '?'));
                $stmt = db()->prepare(
                    "SELECT g.grantee_id, g.application_id, s.student_id, s.account_status, s.password_hash,
                            ast.status_name AS application_status
                     FROM grantee g
                     JOIN application a ON a.application_id=g.application_id
                     JOIN application_status ast ON ast.application_status_id=a.application_status_id
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     JOIN student s ON s.student_id=e.student_id
                     WHERE g.grantee_id IN ($placeholders)
                     FOR UPDATE"
                );
                $stmt->execute($granteeIds);
                $selectedAccounts = $stmt->fetchAll();
                $allAccountsEligible = count($selectedAccounts) === count($granteeIds);
                foreach ($selectedAccounts as $account) {
                    if (
                        $account['application_status'] !== 'Approved'
                        || $account['account_status'] !== 'approved'
                        || $account['password_hash'] === null
                    ) {
                        $allAccountsEligible = false;
                        break;
                    }
                }
                if ($allAccountsEligible) {
                    $applicationIds = array_values(array_unique(array_map(
                        static fn(array $account): int => (int)$account['application_id'],
                        $selectedAccounts
                    )));
                    $documentPlaceholders = implode(',', array_fill(0, count($applicationIds), '?'));
                    $stmt = db()->prepare(
                        "SELECT application_id, submission_status
                         FROM application_document
                         WHERE application_id IN ($documentPlaceholders)
                         FOR UPDATE"
                    );
                    $stmt->execute($applicationIds);
                    $documentStatusesByApplication = [];
                    foreach ($stmt->fetchAll() as $document) {
                        $documentStatusesByApplication[(int)$document['application_id']][] = $document['submission_status'];
                    }
                    foreach ($selectedAccounts as $account) {
                        $statuses = $documentStatusesByApplication[(int)$account['application_id']] ?? [];
                        if (!$statuses || count(array_filter(
                            $statuses,
                            static fn(string $status): bool => $status !== 'Submitted'
                        )) > 0) {
                            $allAccountsEligible = false;
                            break;
                        }
                    }
                }
                if (!$allAccountsEligible) {
                    db()->rollBack();
                    workspace_notice('Only active accounts for approved grantees with all required documents verified can be disabled.', 'error');
                    $finishPost($destination);
                }

                $updateAccount = db()->prepare(
                    "UPDATE student SET account_status='disabled'
                     WHERE student_id=? AND account_status='approved' AND password_hash IS NOT NULL"
                );
                foreach ($selectedAccounts as $account) {
                    $updateAccount->execute([(int)$account['student_id']]);
                    if ($updateAccount->rowCount() !== 1) {
                        throw new RuntimeException('A selected student account changed before it could be disabled.');
                    }
                }
                db()->commit();
                workspace_notice(
                    'Portal access disabled for ' . count($selectedAccounts)
                    . ' account(s). Student, scholarship, and monitoring records were retained.'
                );
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'save_grantee_account') {
        $granteeId = filter_var($_POST['grantee_id'] ?? null, FILTER_VALIDATE_INT);
        $firstName = is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '';
        $lastName = is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '';
        $studentNo = is_string($_POST['student_no'] ?? null) ? trim($_POST['student_no']) : '';
        $contactNo = is_string($_POST['contact_no'] ?? null) ? trim($_POST['contact_no']) : '';
        $gmail = is_string($_POST['gmail'] ?? null) ? trim($_POST['gmail']) : '';
        $statusName = is_string($_POST['status_name'] ?? null) ? trim($_POST['status_name']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $passwordIsValid = $password === ''
            || (
                strlen($password) >= 8 && preg_match('/[A-Z]/', $password)
                && preg_match('/[a-z]/', $password) && preg_match('/[0-9]/', $password)
            );
        if (
            !$granteeId || $firstName === '' || strlen($firstName) > 80
            || $lastName === '' || strlen($lastName) > 80
            || $studentNo === '' || strlen($studentNo) > 20
            || $contactNo === '' || strlen($contactNo) > 20
            || !filter_var($gmail, FILTER_VALIDATE_EMAIL) || strlen($gmail) > 120
            || !in_array($statusName, ['Active', 'Inactive', 'On Leave'], true)
        ) {
            workspace_notice('Enter valid student details and scholarship standing.', 'error');
        } elseif (!$passwordIsValid || $password !== $confirmPassword) {
            workspace_notice('Enter matching passwords with at least 8 characters, including uppercase, lowercase, and a number.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $stmt = db()->prepare(
                    "SELECT g.application_id, g.grantee_status_id, s.student_id, s.password_hash, s.account_status,
                            ast.status_name AS application_status
                     FROM grantee g
                     JOIN application a ON a.application_id=g.application_id
                     JOIN application_status ast ON ast.application_status_id=a.application_status_id
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     JOIN student s ON s.student_id=e.student_id
                     WHERE g.grantee_id=? FOR UPDATE"
                );
                $stmt->execute([$granteeId]);
                $grantee = $stmt->fetch();
                if (!$grantee || $grantee['application_status'] !== 'Approved') {
                    db()->rollBack();
                    workspace_notice('Only approved grantees can have portal accounts managed here.', 'error');
                    $finishPost($destination);
                }

                $stmt = db()->prepare(
                    'SELECT submission_status FROM application_document WHERE application_id=? FOR UPDATE'
                );
                $stmt->execute([(int)$grantee['application_id']]);
                $documentStatuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if (!$documentStatuses || count(array_filter(
                    $documentStatuses,
                    static fn(string $status): bool => $status !== 'Submitted'
                )) > 0) {
                    db()->rollBack();
                    workspace_notice('Verify every required document before managing this account.', 'error');
                    $finishPost($destination);
                }

                $stmt = db()->prepare(
                    'SELECT student_id FROM student
                     WHERE student_id<>? AND (student_no=? OR contact_no=? OR gmail=?)
                     LIMIT 1'
                );
                $stmt->execute([(int)$grantee['student_id'], $studentNo, $contactNo, $gmail]);
                if ($stmt->fetchColumn() !== false) {
                    db()->rollBack();
                    workspace_notice('Student number, contact number, and Gmail must be unique.', 'error');
                    $finishPost($destination);
                }

                $stmt = db()->prepare('SELECT grantee_status_id FROM grantee_status WHERE status_name=?');
                $stmt->execute([$statusName]);
                $statusId = $stmt->fetchColumn();
                if ($statusId === false) {
                    throw new RuntimeException('The selected grantee status is not configured.');
                }

                if ($password !== '') {
                    $stmt = db()->prepare(
                        "UPDATE student
                         SET first_name=?, last_name=?, student_no=?, contact_no=?, gmail=?,
                             password_hash=?, account_status='approved'
                         WHERE student_id=?"
                    );
                    $stmt->execute([
                        $firstName,
                        $lastName,
                        $studentNo,
                        $contactNo,
                        $gmail,
                        password_hash($password, PASSWORD_DEFAULT),
                        (int)$grantee['student_id']
                    ]);
                } else {
                    $stmt = db()->prepare(
                        'UPDATE student SET first_name=?, last_name=?, student_no=?, contact_no=?, gmail=?
                         WHERE student_id=?'
                    );
                    $stmt->execute([
                        $firstName,
                        $lastName,
                        $studentNo,
                        $contactNo,
                        $gmail,
                        (int)$grantee['student_id']
                    ]);
                }
                $stmt = db()->prepare('UPDATE grantee SET grantee_status_id=? WHERE grantee_id=?');
                $stmt->execute([(int)$statusId, $granteeId]);
                db()->commit();
                workspace_notice('Grantee account details saved.');
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'set_grantee_status') {
        $granteeId = filter_var($_POST['grantee_id'] ?? null, FILTER_VALIDATE_INT);
        $statusName = is_string($_POST['status_name'] ?? null) ? trim($_POST['status_name']) : '';
        if (!$granteeId || !in_array($statusName, ['Active', 'Inactive', 'On Leave'], true)) {
            workspace_notice('Choose a valid grantee status.', 'error');
        } else {
            $stmt = db()->prepare('SELECT grantee_status_id FROM grantee_status WHERE status_name=?');
            $stmt->execute([$statusName]);
            $statusId = $stmt->fetchColumn();
            if ($statusId === false) {
                throw new RuntimeException('The selected grantee status is not configured.');
            }
            $stmt = db()->prepare('UPDATE grantee SET grantee_status_id=? WHERE grantee_id=?');
            $stmt->execute([(int)$statusId, $granteeId]);
            workspace_notice('Grantee standing updated.');
        }
    } elseif ($action === 'reset_password') {
        $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        if (!$studentId || strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            workspace_notice('Use at least 8 characters with uppercase, lowercase, and a number.', 'error');
        } elseif ($password !== $confirmPassword) {
            workspace_notice('The passwords do not match.', 'error');
        } else {
            $stmt = db()->prepare(
                "UPDATE student SET password_hash=?, account_status='approved'
                 WHERE student_id=? AND password_hash IS NOT NULL"
            );
            $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $studentId]);
            workspace_notice($stmt->rowCount() ? 'Student password reset.' : 'No active portal account was found.', $stmt->rowCount() ? 'success' : 'error');
        }
    } elseif ($action === 'save_monitoring') {
        $granteeId = filter_var($_POST['grantee_id'] ?? null, FILTER_VALIDATE_INT);
        $termId = filter_var($_POST['term_id'] ?? null, FILTER_VALIDATE_INT);
        $monitoringIdRaw = is_string($_POST['monitoring_id'] ?? null) ? trim($_POST['monitoring_id']) : '';
        $monitoringId = $monitoringIdRaw === '' ? null : filter_var($monitoringIdRaw, FILTER_VALIDATE_INT);
        $gwaRaw = is_string($_POST['gwa'] ?? null) ? trim($_POST['gwa']) : '';
        $gwa = $gwaRaw === '' ? null : filter_var($gwaRaw, FILTER_VALIDATE_FLOAT);
        $compliance = is_string($_POST['compliance_status'] ?? null) ? $_POST['compliance_status'] : '';
        $statusName = is_string($_POST['grantee_status'] ?? null) ? $_POST['grantee_status'] : 'Active';
        $reasonId = filter_var($_POST['removal_reason_id'] ?? 0, FILTER_VALIDATE_INT);
        $remark = is_string($_POST['custom_remark'] ?? null) ? trim($_POST['custom_remark']) : '';
        $termLookup = db()->prepare('SELECT term_id FROM academic_term WHERE term_id=?');
        $termLookup->execute([$termId]);
        $termExists = $termLookup->fetchColumn() !== false;
        $statusLookup = db()->prepare('SELECT compliance_status_id FROM compliance_status WHERE compliance_status=?');
        $statusLookup->execute([$compliance]);
        $complianceId = $statusLookup->fetchColumn();
        $reasonExists = true;
        if ($reasonId) {
            $reasonLookup = db()->prepare('SELECT COUNT(*) FROM removal_reason WHERE removal_reason_id=?');
            $reasonLookup->execute([$reasonId]);
            $reasonExists = (int)$reasonLookup->fetchColumn() === 1;
        }
        if (
            !$granteeId || !$termId || !$termExists || ($monitoringId !== null && !$monitoringId)
            || $complianceId === false
            || ($gwa !== null && ($gwa === false || $gwa < 1 || $gwa > 5))
            || !in_array($statusName, ['Active', 'Inactive', 'On Leave'], true)
            || !$reasonExists || strlen($remark) > 255
            || ($compliance === 'Non-Compliant' && !$reasonId)
        ) {
            workspace_notice('Enter a valid evaluation, including a reason for non-compliance.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $stmt = db()->prepare(
                    'SELECT e.enrollment_id FROM grantee g
                     JOIN application a ON a.application_id=g.application_id
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     WHERE g.grantee_id=? FOR UPDATE'
                );
                $stmt->execute([$granteeId]);
                $enrollmentId = $stmt->fetchColumn();
                if ($enrollmentId === false) {
                    db()->rollBack();
                    workspace_notice('Grantee not found.', 'error');
                } else {
                    if ($monitoringId !== null) {
                        $stmt = db()->prepare(
                            'SELECT monitoring_id FROM monitoring_record
                             WHERE monitoring_id=? AND grantee_id=? AND term_id=? FOR UPDATE'
                        );
                        $stmt->execute([$monitoringId, $granteeId, $termId]);
                        if ($stmt->fetchColumn() === false) {
                            db()->rollBack();
                            workspace_notice('This evaluation no longer exists. Reload the page and try again.', 'error');
                            $finishPost($destination);
                        }
                    } else {
                        $stmt = db()->prepare(
                            'SELECT monitoring_id FROM monitoring_record
                             WHERE grantee_id=? AND term_id=? ORDER BY monitoring_id DESC LIMIT 1 FOR UPDATE'
                        );
                        $stmt->execute([$granteeId, $termId]);
                        $existingMonitoringId = $stmt->fetchColumn();
                        $monitoringId = $existingMonitoringId === false ? null : (int)$existingMonitoringId;
                    }

                    if ($monitoringId === null) {
                        $stmt = db()->prepare(
                            'INSERT INTO monitoring_record
                             (grantee_id, term_id, enrollment_id, gwa, compliance_status_id,
                              removal_reason_id, is_attending, custom_remark)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                        );
                        $stmt->execute([
                            $granteeId, $termId, $enrollmentId, $gwa === false ? null : $gwa,
                            $complianceId, $reasonId ?: null, isset($_POST['is_attending']) ? 1 : 0,
                            $remark ?: null
                        ]);
                    } else {
                        $stmt = db()->prepare(
                            'UPDATE monitoring_record
                             SET enrollment_id=?, gwa=?, compliance_status_id=?, removal_reason_id=?,
                                 is_attending=?, custom_remark=?
                             WHERE monitoring_id=? AND grantee_id=? AND term_id=?'
                        );
                        $stmt->execute([
                            $enrollmentId, $gwa === false ? null : $gwa, $complianceId,
                            $reasonId ?: null, isset($_POST['is_attending']) ? 1 : 0,
                            $remark ?: null, $monitoringId, $granteeId, $termId
                        ]);
                    }

                    $statusLookup = db()->prepare('SELECT grantee_status_id FROM grantee_status WHERE status_name=?');
                    $statusLookup->execute([$statusName]);
                    $statusId = $statusLookup->fetchColumn();
                    if ($statusId === false) {
                        throw new RuntimeException('The selected grantee status is not configured.');
                    }
                    $stmt = db()->prepare('UPDATE grantee SET grantee_status_id=? WHERE grantee_id=?');
                    $stmt->execute([(int)$statusId, $granteeId]);
                    db()->commit();
                    workspace_notice('Term monitoring evaluation saved.');
                }
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'update_loa') {
        $loaId = filter_var($_POST['loa_id'] ?? null, FILTER_VALIDATE_INT);
        $status = is_string($_POST['loa_status'] ?? null) ? $_POST['loa_status'] : '';
        $allowedStatuses = ['Pending Physical Verification', 'Approved - On Leave', 'Rejected', 'Returned to School'];
        if (!$loaId || !in_array($status, $allowedStatuses, true)) {
            workspace_notice('Choose a valid leave request status.', 'error');
        } else {
            $stmt = db()->prepare('SELECT grantee_id FROM leave_of_absence WHERE loa_id=?');
            $stmt->execute([$loaId]);
            $granteeId = $stmt->fetchColumn();
            if ($granteeId === false) {
                workspace_notice('Leave request not found.', 'error');
            } else {
                $stmt = db()->prepare('UPDATE leave_of_absence SET loa_status=? WHERE loa_id=?');
                $stmt->execute([$status, $loaId]);
                if (in_array($status, ['Approved - On Leave', 'Returned to School'], true)) {
                    $standing = $status === 'Approved - On Leave' ? 'On Leave' : 'Active';
                    $stmt = db()->prepare('SELECT grantee_status_id FROM grantee_status WHERE status_name=?');
                    $stmt->execute([$standing]);
                    $standingId = $stmt->fetchColumn();
                    $stmt = db()->prepare('UPDATE grantee SET grantee_status_id=? WHERE grantee_id=?');
                    $stmt->execute([(int)$standingId, $granteeId]);
                }
                workspace_notice('Leave request status updated.');
            }
        }
    } elseif ($action === 'save_announcement') {
        $announcementId = filter_var($_POST['announcement_id'] ?? 0, FILTER_VALIDATE_INT);
        $title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $audience = is_string($_POST['target_audience'] ?? null) ? trim($_POST['target_audience']) : '';
        $content = is_string($_POST['content'] ?? null) ? trim($_POST['content']) : '';
        $sendEmail = !$announcementId && ($_POST['send_email'] ?? '') === '1';
        $audiences = [
            'All Scholars & Applicants',
            'PSP Applicants & Grantees',
            'TES Applicants & Grantees',
            'TDP Applicants & Grantees',
            'PLDT Gabay Guro Scholars',
        ];
        if ($title === '' || strlen($title) > 200 || $content === '' || strlen($content) > 10000 || !in_array($audience, $audiences, true)) {
            workspace_notice('Enter a title, message, and valid announcement audience.', 'error');
        } elseif ($announcementId) {
            $stmt = db()->prepare(
                'UPDATE announcement SET title=?, target_audience=?, content=?
                 WHERE announcement_id=? AND recipient_student_id IS NULL AND application_id IS NULL'
            );
            $stmt->execute([$title, $audience, $content, $announcementId]);
            $updated = $stmt->rowCount() > 0;
            if (!$updated) {
                $stmt = db()->prepare(
                    'SELECT 1 FROM announcement
                     WHERE announcement_id=? AND recipient_student_id IS NULL AND application_id IS NULL'
                );
                $stmt->execute([$announcementId]);
                $updated = (bool)$stmt->fetchColumn();
            }
            workspace_notice(
                $updated ? 'Announcement updated.' : 'Announcement was not found or could not be edited.',
                $updated ? 'success' : 'error'
            );
        } else {
            $stmt = db()->prepare(
                'INSERT INTO announcement (coordinator_id, title, target_audience, content)
                 VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([user()['id'], $title, $audience, $content]);
            if (!$sendEmail) {
                workspace_notice('Announcement published to the portal.');
            } else {
                try {
                    $delivery = $deliverAnnouncementEmail($title, $audience, $content);
                    if ($delivery['total'] === 0) {
                        workspace_notice(
                            'Announcement published to the portal, but no approved students match this audience.',
                            'error'
                        );
                    } else {
                        $message = 'Announcement published to the portal; Gmail sent to '
                            . $delivery['sent'] . ' of ' . $delivery['total'] . ' targeted students.';
                        if ($delivery['failed'] > 0) {
                            $message .= ' ' . $delivery['failed'] . ' email(s) failed.';
                        }
                        workspace_notice($message, $delivery['failed'] > 0 ? 'error' : 'success');
                    }
                } catch (GmailNotificationException $exception) {
                    $previousException = $exception->getPrevious();
                    error_log(
                        'Announcement Gmail notification failed: '
                        . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                    );
                    workspace_notice(
                        'Announcement published to the portal, but Gmail could not send the notification. '
                        . $exception->getMessage(),
                        'error'
                    );
                }
            }
        }
    } elseif ($action === 'send_announcement_email') {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$announcementId) {
            workspace_notice('Choose a valid announcement.', 'error');
        } else {
            $stmt = db()->prepare(
                'SELECT title, target_audience, content
                 FROM announcement
                 WHERE announcement_id=? AND recipient_student_id IS NULL
                   AND application_id IS NULL AND is_published=1'
            );
            $stmt->execute([$announcementId]);
            $announcement = $stmt->fetch();
            if (!$announcement) {
                workspace_notice('Announcement was not found or is not available to email.', 'error');
            } else {
                try {
                    $delivery = $deliverAnnouncementEmail(
                        (string)$announcement['title'],
                        (string)$announcement['target_audience'],
                        (string)$announcement['content']
                    );
                    if ($delivery['total'] === 0) {
                        workspace_notice('No approved students match this announcement audience.', 'error');
                    } else {
                        $message = 'Gmail sent to ' . $delivery['sent'] . ' of '
                            . $delivery['total'] . ' targeted students.';
                        if ($delivery['failed'] > 0) {
                            $message .= ' ' . $delivery['failed'] . ' email(s) failed.';
                        }
                        workspace_notice($message, $delivery['failed'] > 0 ? 'error' : 'success');
                    }
                } catch (GmailNotificationException $exception) {
                    $previousException = $exception->getPrevious();
                    error_log(
                        'Announcement Gmail notification failed: '
                        . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                    );
                    workspace_notice(
                        'Gmail could not send this announcement. ' . $exception->getMessage(),
                        'error'
                    );
                }
            }
        }
    } elseif ($action === 'delete_announcement') {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$announcementId) {
            workspace_notice('Choose a valid announcement.', 'error');
        } else {
            $stmt = db()->prepare(
                'DELETE FROM announcement
                 WHERE announcement_id=? AND recipient_student_id IS NULL AND application_id IS NULL'
            );
            $stmt->execute([$announcementId]);
            workspace_notice($stmt->rowCount() ? 'Announcement deleted.' : 'Announcement not found.', $stmt->rowCount() ? 'success' : 'error');
        }
    }

    $finishPost($destination);
}

$notice = take_workspace_notice();
$programs = db()->query(
    'SELECT scholarship_program_id, code, program_name, implementing_body, min_gwa,
            is_open, start_date, end_date, slots_label, retention_rule,
            required_docs_text, physical_docs_text, important_rules_text
     FROM scholarship_program ORDER BY program_name'
)->fetchAll();
$applications = db()->query(
    "SELECT a.application_id, a.applied_date, a.family_income, a.office_notified,
            e.gwa, e.units_enrolled, e.cor_submitted,
            s.student_id, s.student_no, s.first_name, s.last_name, s.middle_name,
            s.sex, s.birth_date, s.address, s.contact_no, s.gmail, s.password_hash,
            (s.password_hash IS NOT NULL) AS has_account,
            dp.code AS degree_code, dp.program_name AS degree_name, yl.year_level,
            p.scholarship_program_id, p.code AS program_code, p.program_name,
            p.min_gwa, ast.status_name,
            (SELECT COUNT(*) FROM application_document d WHERE d.application_id=a.application_id) AS document_total,
            (SELECT COUNT(*) FROM application_document d WHERE d.application_id=a.application_id AND d.submission_status='Submitted') AS document_submitted,
            (SELECT COUNT(*) FROM application_document d
             WHERE d.application_id=a.application_id AND d.submission_status!='Submitted'
               AND (d.document_path IS NULL OR d.document_path='' OR d.remark IS NOT NULL)) AS document_missing
     FROM application a
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN student s ON s.student_id=e.student_id
     JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
     JOIN year_level yl ON yl.year_level_id=e.year_level_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     JOIN application_status ast ON ast.application_status_id=a.application_status_id
     ORDER BY a.application_id DESC"
)->fetchAll();
$documents = db()->query(
    'SELECT app_doc_id, application_id, requirement_name, document_path, submission_status, remark
     FROM application_document ORDER BY app_doc_id'
)->fetchAll();
$documentsByApplication = [];
foreach ($documents as $document) {
    $documentsByApplication[(int)$document['application_id']][] = $document;
}
$grantees = db()->query(
    "SELECT g.grantee_id, g.application_id, gs.status_name, s.student_id, s.student_no, s.account_status,
            s.first_name, s.last_name, s.gmail, s.contact_no, s.password_hash,
            p.code, p.program_name, a.applied_date, ast.status_name AS application_status,
            dp.code AS degree_code, dp.program_name AS degree_name, yl.year_level,
            (SELECT COUNT(*) FROM application_document d WHERE d.application_id=a.application_id) AS document_total,
            (SELECT COUNT(*) FROM application_document d WHERE d.application_id=a.application_id AND d.submission_status='Submitted') AS document_submitted
     FROM grantee g
     JOIN grantee_status gs ON gs.grantee_status_id=g.grantee_status_id
     JOIN application a ON a.application_id=g.application_id
     JOIN application_status ast ON ast.application_status_id=a.application_status_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN student s ON s.student_id=e.student_id
     JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
     JOIN year_level yl ON yl.year_level_id=e.year_level_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     WHERE ast.status_name='Approved'
     ORDER BY g.grantee_id DESC"
)->fetchAll();
$terms = db()->query('SELECT term_id, school_year, semester, is_active FROM academic_term ORDER BY term_id DESC')->fetchAll();
$activeTermId = null;
$activeTerm = null;
foreach ($terms as $term) {
    if ((int)$term['is_active'] === 1) {
        $activeTermId = (int)$term['term_id'];
        $activeTerm = $term;
        break;
    }
}
$complianceStatuses = db()->query('SELECT compliance_status_id, compliance_status FROM compliance_status ORDER BY compliance_status_id')->fetchAll();
$removalReasons = db()->query('SELECT removal_reason_id, reason_description FROM removal_reason ORDER BY reason_description')->fetchAll();
$monitoringRecords = db()->query(
    "SELECT mr.monitoring_id, mr.grantee_id, mr.term_id, mr.gwa, mr.is_attending,
            mr.custom_remark, mr.removal_reason_id, cs.compliance_status,
            t.school_year, t.semester, p.code, s.student_no, s.first_name, s.last_name,
            dp.code AS degree_code, dp.program_name AS degree_name, yl.year_level,
            gs.status_name AS grantee_status
     FROM monitoring_record mr
     JOIN compliance_status cs ON cs.compliance_status_id=mr.compliance_status_id
     JOIN academic_term t ON t.term_id=mr.term_id
     JOIN grantee g ON g.grantee_id=mr.grantee_id
     JOIN grantee_status gs ON gs.grantee_status_id=g.grantee_status_id
     JOIN application a ON a.application_id=g.application_id
     JOIN application_status ast ON ast.application_status_id=a.application_status_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN student s ON s.student_id=e.student_id
     JOIN degree_program dp ON dp.degree_program_id=e.degree_program_id
     JOIN year_level yl ON yl.year_level_id=e.year_level_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     WHERE ast.status_name='Approved'
     ORDER BY mr.monitoring_id DESC"
)->fetchAll();
$monitoringEntriesByTerm = [];
foreach ($monitoringRecords as $record) {
    $key = (int)$record['grantee_id'] . ':' . (int)$record['term_id'];
    if (!isset($monitoringEntriesByTerm[$key])) {
        $monitoringEntriesByTerm[$key] = $record;
    }
}
$monitoringEntries = array_values($monitoringEntriesByTerm);
if ($activeTerm && $activeTermId) {
    foreach ($grantees as $grantee) {
        $key = (int)$grantee['grantee_id'] . ':' . $activeTermId;
        if (isset($monitoringEntriesByTerm[$key])) {
            continue;
        }
        $monitoringEntries[] = [
            'monitoring_id' => null,
            'grantee_id' => (int)$grantee['grantee_id'],
            'term_id' => $activeTermId,
            'gwa' => null,
            'is_attending' => 1,
            'custom_remark' => null,
            'removal_reason_id' => null,
            'compliance_status' => null,
            'school_year' => $activeTerm['school_year'],
            'semester' => $activeTerm['semester'],
            'code' => $grantee['code'],
            'student_no' => $grantee['student_no'],
            'first_name' => $grantee['first_name'],
            'last_name' => $grantee['last_name'],
            'degree_code' => $grantee['degree_code'],
            'degree_name' => $grantee['degree_name'],
            'year_level' => $grantee['year_level'],
            'grantee_status' => $grantee['status_name']
        ];
    }
}
usort($monitoringEntries, static function (array $left, array $right): int {
    $termOrder = (int)$right['term_id'] <=> (int)$left['term_id'];
    if ($termOrder !== 0) {
        return $termOrder;
    }
    $programOrder = strcmp($left['code'], $right['code']);
    if ($programOrder !== 0) {
        return $programOrder;
    }
    return strcasecmp($left['last_name'], $right['last_name'])
        ?: strcasecmp($left['first_name'], $right['first_name']);
});
$leaveRequests = db()->query(
    "SELECT l.loa_id, l.grantee_id, l.date_filed, l.reason_category, l.reason, l.loa_status,
            t.school_year, t.semester, s.first_name, s.last_name, s.student_no, s.gmail, p.code
     FROM leave_of_absence l
     JOIN academic_term t ON t.term_id=l.term_id
     JOIN grantee g ON g.grantee_id=l.grantee_id
     JOIN application a ON a.application_id=g.application_id
     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
     JOIN student s ON s.student_id=e.student_id
     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
     ORDER BY l.loa_id DESC"
)->fetchAll();
$announcementRecords = db()->query(
    "SELECT announcement_id, title, target_audience, content, date_posted
     FROM announcement
     WHERE recipient_student_id IS NULL AND application_id IS NULL
     ORDER BY date_posted DESC"
)->fetchAll();
$csrfField = workspace_csrf_field();
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$programCodes = array_values(array_unique(array_column($programs, 'code')));
$preferredProgramOrder = ['PSP', 'TES', 'TDP', 'PLDT'];
$programCodes = array_merge(
    array_values(array_filter($preferredProgramOrder, static fn(string $code): bool => in_array($code, $programCodes, true))),
    array_values(array_diff($programCodes, $preferredProgramOrder))
);
$programFilter = is_string($_GET['program'] ?? null) ? strtoupper(trim($_GET['program'])) : 'ALL';
if ($programFilter !== 'ALL' && !in_array($programFilter, $programCodes, true)) {
    $programFilter = 'ALL';
}
$accountStatusOptions = [
    'ALL' => 'All statuses',
    'ACCOUNT_ACTIVE' => 'Active account',
    'ACCOUNT_PENDING' => 'Pending approval',
    'ACCOUNT_REJECTED' => 'Registration rejected',
    'ACCOUNT_NOT_REGISTERED' => 'Not registered',
    'ACCOUNT_DISABLED' => 'Disabled account',
    'STANDING_ACTIVE' => 'Active standing',
    'STANDING_ON_LEAVE' => 'On Leave',
    'STANDING_INACTIVE' => 'Inactive standing',
];
$accountStatusFilter = is_string($_GET['account_status'] ?? null)
    ? $_GET['account_status']
    : 'ALL';
if (!array_key_exists($accountStatusFilter, $accountStatusOptions)) {
    $accountStatusFilter = 'ALL';
}
$visibleApplications = array_values(array_filter($applications, static function (array $application) use ($search, $programFilter): bool {
    if ($programFilter !== 'ALL' && $application['program_code'] !== $programFilter) {
        return false;
    }
    if ($search === '') {
        return true;
    }
    $searchable = $application['first_name'] . ' ' . $application['last_name'] . ' '
        . $application['student_no'] . ' ' . $application['gmail'] . ' ' . $application['program_code'];
    return stripos($searchable, $search) !== false;
}));
$eligibleGrantees = array_values(array_filter($grantees, static function (array $grantee): bool {
    return $grantee['application_status'] === 'Approved'
        && (int)$grantee['document_total'] > 0
        && (int)$grantee['document_total'] === (int)$grantee['document_submitted'];
}));
$visibleGranteeAccounts = array_values(array_filter($eligibleGrantees, static function (array $grantee) use ($search, $programFilter, $accountStatusFilter): bool {
    if ($programFilter !== 'ALL' && $grantee['code'] !== $programFilter) {
        return false;
    }
    $isActiveAccount = $grantee['account_status'] === 'approved' && $grantee['password_hash'] !== null;
    if ($accountStatusFilter === 'ACCOUNT_ACTIVE' && !$isActiveAccount) {
        return false;
    }
    if ($accountStatusFilter === 'ACCOUNT_PENDING' && $grantee['account_status'] !== 'pending') {
        return false;
    }
    if ($accountStatusFilter === 'ACCOUNT_REJECTED' && $grantee['account_status'] !== 'rejected') {
        return false;
    }
    if (
        $accountStatusFilter === 'ACCOUNT_NOT_REGISTERED'
        && !($grantee['account_status'] === 'approved' && $grantee['password_hash'] === null)
    ) {
        return false;
    }
    if ($accountStatusFilter === 'ACCOUNT_DISABLED' && $grantee['account_status'] !== 'disabled') {
        return false;
    }
    if ($accountStatusFilter === 'STANDING_ACTIVE' && $grantee['status_name'] !== 'Active') {
        return false;
    }
    if ($accountStatusFilter === 'STANDING_ON_LEAVE' && $grantee['status_name'] !== 'On Leave') {
        return false;
    }
    if ($accountStatusFilter === 'STANDING_INACTIVE' && $grantee['status_name'] !== 'Inactive') {
        return false;
    }
    if ($search === '') {
        return true;
    }
    $searchable = $grantee['first_name'] . ' ' . $grantee['last_name'] . ' '
        . $grantee['student_no'] . ' ' . $grantee['gmail'] . ' ' . $grantee['code'];
    return stripos($searchable, $search) !== false;
}));
$monitoringTermFilter = is_string($_GET['monitoring_term'] ?? null) ? trim($_GET['monitoring_term']) : 'ALL';
if (
    $monitoringTermFilter !== 'ALL'
    && !in_array((int)$monitoringTermFilter, array_map(static fn(array $term): int => (int)$term['term_id'], $terms), true)
) {
    $monitoringTermFilter = 'ALL';
} elseif ($monitoringTermFilter !== 'ALL') {
    $monitoringTermFilter = (string)(int)$monitoringTermFilter;
}
$visibleMonitoringEntries = array_values(array_filter($monitoringEntries, static function (array $entry) use ($programFilter, $monitoringTermFilter, $search): bool {
    if ($programFilter !== 'ALL' && $entry['code'] !== $programFilter) {
        return false;
    }
    if ($monitoringTermFilter !== 'ALL' && (int)$entry['term_id'] !== (int)$monitoringTermFilter) {
        return false;
    }
    if ($search === '') {
        return true;
    }
    $searchable = $entry['first_name'] . ' ' . $entry['last_name'] . ' '
        . $entry['student_no'] . ' ' . $entry['code'] . ' ' . $entry['degree_code'] . ' '
        . $entry['degree_name'] . ' ' . $entry['year_level'] . ' ' . $entry['school_year'] . ' ' . $entry['semester'];
    return stripos($searchable, $search) !== false;
}));
$announcementSearch = is_string($_GET['announcement_q'] ?? null) ? trim($_GET['announcement_q']) : '';
$visibleAnnouncements = array_values(array_filter($announcementRecords, static function (array $announcement) use ($announcementSearch): bool {
    if ($announcementSearch === '') {
        return true;
    }
    $searchable = $announcement['title'] . ' ' . $announcement['target_audience'] . ' ' . $announcement['content'];
    return stripos($searchable, $announcementSearch) !== false;
}));
$applicationCount = count($applications);
$pendingDocumentReviewCount = count(array_filter($applications, static fn(array $application): bool =>
    $application['status_name'] === 'Pending' || (int)$application['document_submitted'] < (int)$application['document_total']
));
$activeGranteeCount = count(array_filter($grantees, static fn(array $grantee): bool => $grantee['status_name'] === 'Active'));
$pendingLeaveCount = count(array_filter($leaveRequests, static fn(array $leave): bool => $leave['loa_status'] === 'Pending Physical Verification'));
$selectedApplicationId = filter_input(INPUT_GET, 'application_id', FILTER_VALIDATE_INT);
$selectedApplication = null;
if ($selectedApplicationId) {
    foreach ($applications as $application) {
        if ((int)$application['application_id'] === (int)$selectedApplicationId) {
            $selectedApplication = $application;
            break;
        }
    }
}
$checklistAppStatus = is_string($_GET['app_status'] ?? null) ? $_GET['app_status'] : 'ALL';
if (!in_array($checklistAppStatus, ['ALL', 'Pending', 'Approved', 'Rejected'], true)) {
    $checklistAppStatus = 'ALL';
}
$checklistStatusForApplication = static function (array $application): string {
    if ($application['status_name'] === 'Rejected') {
        return 'Rejected';
    }
    $documentTotal = (int)$application['document_total'];
    $documentSubmitted = (int)$application['document_submitted'];
    return $documentTotal > 0 && $documentSubmitted >= $documentTotal ? 'Approved' : 'Pending';
};
$checklistBaseApplications = $selectedApplication ? [$selectedApplication] : $applications;
$checklistApplications = array_values(array_filter($checklistBaseApplications, static function (array $application) use ($programFilter, $checklistAppStatus, $checklistStatusForApplication, $search): bool {
    if ($programFilter !== 'ALL' && $application['program_code'] !== $programFilter) {
        return false;
    }
    if ($checklistAppStatus !== 'ALL' && $checklistStatusForApplication($application) !== $checklistAppStatus) {
        return false;
    }
    if ($search !== '') {
        $searchable = $application['first_name'] . ' ' . $application['last_name'] . ' '
            . $application['student_no'] . ' ' . $application['gmail'] . ' ' . $application['program_code'];
        if (stripos($searchable, $search) === false) {
            return false;
        }
    }
    return true;
}));
$navigation = [
    'overview' => ['Dashboard Overview', 'dashboard'],
    'programs' => ['Scholarship Programs', 'programs'],
    'applicants' => ['Online Applicants', 'applicants'],
    'checklist' => ['Physical Checklist', 'checklist'],
    'grantees' => ['Grantee Accounts', 'medal'],
    'monitoring' => ['Grantee Monitoring', 'monitoring'],
    'loa' => ['LOA Filings', 'loa'],
    'announcements' => ['Announcements', 'announcements'],
];
$audiences = [
    'All Scholars & Applicants',
    'PSP Applicants & Grantees',
    'TES Applicants & Grantees',
    'TDP Applicants & Grantees',
    'PLDT Gabay Guro Scholars',
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(ucwords(str_replace('_', ' ', $view))) ?> · Coordinator Portal</title>
    <link rel="icon" type="image/png" href="../assets/cvsu-logo.png?v=1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/style.css?v=42">
</head>
<body class="workspace-page coordinator-workspace">
<div class="workspace-shell">
    <aside class="workspace-sidebar">
        <a class="workspace-brand" href="dashboard.php">
            <img class="workspace-brand-logo" src="../assets/cvsu-logo.png" alt="CvSU logo">
            <span><strong>CvSU Bacoor OSAS</strong><small>Coordinator Admin</small></span>
        </a>
        <section class="workspace-user-card coordinator-user-card">
            <span class="workspace-avatar"><?= e(strtoupper(substr(user()['name'], 0, 1))) ?></span>
            <strong><?= e(user()['name']) ?></strong>
            <small>OSAS · Scholarship Unit</small>
        </section>
        <nav class="workspace-nav" aria-label="Coordinator navigation">
            <?php foreach ($navigation as $key => [$label, $icon]): ?>
                <a class="<?= $view === $key ? 'active' : '' ?>" href="dashboard.php?view=<?= e($key) ?>">
                    <?= workspace_icon($icon) ?><?= e($label) ?>
                    <?php if ($key === 'loa' && $pendingLeaveCount): ?><span class="workspace-nav-count"><?= $pendingLeaveCount ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="workspace-sidebar-bottom">
            <div class="workspace-term">
                <small>Active term</small>
                <strong><?= $activeTerm ? e($activeTerm['school_year'] . ' · ' . $activeTerm['semester']) : 'Not set' ?></strong>
            </div>
            <a class="workspace-signout" href="../logout.php"><?= workspace_icon('signout', 'workspace-signout-icon') ?>Sign Out</a>
        </div>
    </aside>

    <main class="workspace-main">
        <header class="workspace-topbar">
            <span>Office of Student Affairs and Services (OSAS) <span class="muted">/</span> CvSU Bacoor City Campus</span>
        </header>
        <div class="workspace-content">
            <?php if ($notice): ?>
                <p class="workspace-notice <?= ($notice['type'] ?? '') === 'error' ? 'error' : 'success' ?>" role="status"><?= e($notice['message']) ?></p>
            <?php endif; ?>

            <?php if ($view === 'overview'): ?>
                <div class="workspace-page-heading"><div><h1>Coordinator Overview</h1><p>Office of Student Affairs and Services (OSAS) — CvSU Bacoor City Campus</p></div></div>
                <section class="workspace-stat-grid coordinator-stats">
                    <article class="workspace-stat-card"><small>Total Sign-Ups</small><strong><?= $applicationCount ?></strong></article>
                    <article class="workspace-stat-card"><small>Pending Document Review</small><strong class="accent-orange"><?= $pendingDocumentReviewCount ?></strong></article>
                    <article class="workspace-stat-card"><small>Active Grantees</small><strong class="accent-green"><?= $activeGranteeCount ?></strong></article>
                    <article class="workspace-stat-card"><small>LOA Requests</small><strong class="accent-blue"><?= $pendingLeaveCount ?></strong></article>
                </section>
                <section class="workspace-overview-grid">
                    <article class="workspace-panel">
                        <div class="workspace-panel-heading"><h2>Pending Physical Verification Queue</h2><a href="dashboard.php?view=checklist">Open Checklist</a></div>
                        <?php $pendingQueue = array_slice(array_values(array_filter($applications, static fn(array $application): bool => $application['status_name'] === 'Pending')), 0, 5); ?>
                        <?php if (!$pendingQueue): ?><p class="workspace-empty">No pending applications.</p><?php else: ?>
                            <div class="workspace-queue-list">
                                <?php foreach ($pendingQueue as $application): ?>
                                    <a class="workspace-queue-item" href="dashboard.php?view=checklist&amp;application_id=<?= (int)$application['application_id'] ?>">
                                        <span><strong><?= e($application['first_name'] . ' ' . $application['last_name']) ?></strong><small><?= e($application['student_no']) ?> · Applied <?= e($application['applied_date']) ?></small></span>
                                        <span class="workspace-program-code"><?= e($application['program_code']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                    <article class="workspace-panel">
                        <div class="workspace-panel-heading"><h2>Scholarship Programs Status</h2><a href="dashboard.php?view=programs">Manage</a></div>
                        <div class="workspace-program-status-list">
                            <?php foreach ($programs as $program): ?>
                                <div><span><strong><?= e($program['program_name']) ?></strong><small><?= e($program['start_date'] ?? 'No start date') ?> to <?= e($program['end_date'] ?? 'No end date') ?></small></span><span class="workspace-pill <?= (int)$program['is_open'] === 1 ? 'good' : '' ?>"><?= (int)$program['is_open'] === 1 ? 'Open' : 'Closed' ?></span></div>
                            <?php endforeach; ?>
                        </div>
                    </article>
                </section>

            <?php elseif ($view === 'programs'): ?>
                <div class="workspace-page-heading"><div><h1>Scholarship Programs Management</h1><p>Open or close programs, set application dates, and edit upload requirements, physical hand-ins, and important rules.</p></div></div>
                <?php if (!$programs): ?><section class="workspace-panel"><p class="workspace-empty">No scholarship programs are configured.</p></section><?php else: ?>
                    <section class="workspace-program-grid">
                        <?php foreach ($programs as $program): ?>
                            <?php $programIsOpen = (int)$program['is_open'] === 1; ?>
                            <?php $programId = (int)$program['scholarship_program_id']; ?>
                            <article class="workspace-panel workspace-program-card">
                                <div class="workspace-program-heading">
                                    <span class="workspace-program-code"><?= e($program['code']) ?></span>
                                    <form method="post" class="workspace-program-toggle">
                                        <?= $csrfField ?><input type="hidden" name="return_view" value="programs"><input type="hidden" name="action" value="toggle_program"><input type="hidden" name="program_id" value="<?= $programId ?>"><input type="hidden" name="is_open" value="<?= $programIsOpen ? '0' : '1' ?>">
                                        <button class="workspace-program-state-toggle <?= $programIsOpen ? 'is-open' : 'is-closed' ?>" type="submit" aria-label="<?= $programIsOpen ? 'Close' : 'Open' ?> <?= e($program['code']) ?> scholarship program"><?= $programIsOpen ? 'OPEN' : 'CLOSED' ?></button>
                                    </form>
                                </div>
                                <h2><?= e($program['program_name']) ?></h2>
                                <p class="workspace-program-provider"><?= e($program['implementing_body'] ?? '') ?><?= $program['slots_label'] ? ' · ' . e($program['slots_label']) : '' ?></p>
                                <p class="workspace-program-rule"><?= e($program['retention_rule'] ?? 'No retention rule entered.') ?></p>
                                <form method="post" class="workspace-date-form">
                                    <?= $csrfField ?><input type="hidden" name="return_view" value="programs"><input type="hidden" name="action" value="update_program"><input type="hidden" name="program_id" value="<?= $programId ?>">
                                    <label>Start Date<input type="date" name="start_date" value="<?= e($program['start_date'] ?? '') ?>"></label>
                                    <label>End Date<input type="date" name="end_date" value="<?= e($program['end_date'] ?? '') ?>"></label>
                                    <input type="hidden" name="is_open" value="<?= $programIsOpen ? '1' : '0' ?>">
                                    <input type="hidden" name="slots_label" value="<?= e($program['slots_label'] ?? '') ?>">
                                    <input type="hidden" name="retention_rule" value="<?= e($program['retention_rule'] ?? '') ?>">
                                    <input type="hidden" name="required_docs_text" value="<?= e($program['required_docs_text'] ?? '') ?>">
                                    <input type="hidden" name="physical_docs_text" value="<?= e($program['physical_docs_text'] ?? '') ?>">
                                    <input type="hidden" name="important_rules_text" value="<?= e($program['important_rules_text'] ?? '') ?>">
                                    <div class="workspace-program-card-actions">
                                        <button class="workspace-button secondary" type="button" data-open-program-dialog="<?= $programId ?>">Edit Requirements &amp; Rules</button>
                                        <button class="workspace-button" type="submit">Save Dates</button>
                                    </div>
                                </form>
                                <dialog class="workspace-modal workspace-program-dialog" id="program-dialog-<?= $programId ?>" aria-labelledby="program-dialog-title-<?= $programId ?>">
                                    <div class="workspace-modal-header">
                                        <div>
                                            <h2 id="program-dialog-title-<?= $programId ?>">Edit <?= e($program['code']) ?> Program Details, Requirements &amp; Rules</h2>
                                            <p>Update eligibility information, upload requirements, physical hand-ins, and important reminders.</p>
                                        </div>
                                        <button class="workspace-modal-close" type="button" data-close-dialog aria-label="Close program editor">×</button>
                                    </div>
                                    <form method="post" class="workspace-form workspace-modal-body">
                                        <?= $csrfField ?><input type="hidden" name="return_view" value="programs"><input type="hidden" name="action" value="update_program"><input type="hidden" name="program_id" value="<?= $programId ?>">
                                        <input type="hidden" name="start_date" value="<?= e($program['start_date'] ?? '') ?>"><input type="hidden" name="end_date" value="<?= e($program['end_date'] ?? '') ?>"><input type="hidden" name="is_open" value="<?= $programIsOpen ? '1' : '0' ?>">
                                        <label>Eligibility / slots summary<input name="slots_label" maxlength="150" value="<?= e($program['slots_label'] ?? '') ?>"></label>
                                        <label>Program description &amp; retention rule<textarea name="retention_rule" rows="3" maxlength="10000"><?= e($program['retention_rule'] ?? '') ?></textarea></label>
                                        <label>Documents to upload (one per line)<textarea name="required_docs_text" rows="5" maxlength="20000"><?= e($program['required_docs_text'] ?? '') ?></textarea></label>
                                        <label>Documents to pass physically (one per line)<textarea name="physical_docs_text" rows="3" maxlength="20000"><?= e($program['physical_docs_text'] ?? '') ?></textarea></label>
                                        <label>Important rules &amp; reminders (one per line)<textarea name="important_rules_text" rows="4" maxlength="20000"><?= e($program['important_rules_text'] ?? '') ?></textarea></label>
                                        <div class="workspace-modal-actions">
                                            <button class="workspace-button secondary" type="button" data-close-dialog>Cancel</button>
                                            <button class="workspace-button" type="submit">Save Changes</button>
                                        </div>
                                    </form>
                                </dialog>
                            </article>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>

            <?php elseif ($view === 'applicants'): ?>
                <div class="workspace-page-heading"><div><h1>Online Applicants</h1><p>Review student applications and send in-portal reminders for missing requirements.</p></div></div>
                <section class="workspace-panel">
                    <div class="workspace-applicants-toolbar">
                        <nav class="workspace-program-filters" aria-label="Filter applicants by scholarship program">
                            <a class="<?= $programFilter === 'ALL' ? 'active' : '' ?>" href="dashboard.php?view=applicants&amp;program=ALL&amp;q=<?= e(rawurlencode($search)) ?>">All Programs</a>
                            <?php foreach ($programCodes as $code): ?>
                                <a class="<?= $programFilter === $code ? 'active' : '' ?>" href="dashboard.php?view=applicants&amp;program=<?= e(rawurlencode($code)) ?>&amp;q=<?= e(rawurlencode($search)) ?>"><?= e($code) ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form method="get" class="workspace-search-form">
                            <input type="hidden" name="view" value="applicants">
                            <input type="hidden" name="program" value="<?= e($programFilter) ?>">
                            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, student no., or Gmail...">
                            <button class="workspace-button secondary" type="submit">Search</button>
                        </form>
                    </div>
                    <?php if (!$visibleApplications): ?><p class="workspace-empty">No applicants match this search.</p><?php else: ?>
                        <div class="workspace-table-wrap"><table class="workspace-table applicants-table"><thead><tr><th>Applicant</th><th>Course</th><th>Year</th><th>Program</th><th>Date Applied</th><th>Notice Status</th><th>Action</th></tr></thead><tbody>
                            <?php foreach ($visibleApplications as $application): ?>
                                <tr><td><strong><?= e($application['last_name'] . ', ' . $application['first_name']) ?></strong><small><?= e($application['student_no']) ?></small></td><td><strong><?= e($application['degree_code']) ?></strong><small><?= e($application['degree_name']) ?></small></td><td><?= e($application['year_level']) ?></td><td><span class="workspace-program-code"><?= e($application['program_code']) ?></span></td><td><?= e($application['applied_date']) ?></td><td><span class="workspace-pill <?= (int)$application['office_notified'] === 1 ? 'good' : '' ?>"><?= (int)$application['office_notified'] === 1 ? 'Notified' : 'Not yet notified' ?></span></td><td class="workspace-actions"><a class="workspace-button dark small" href="dashboard.php?view=checklist&amp;application_id=<?= (int)$application['application_id'] ?>">Review</a>
                                    <?php if ((int)$application['document_missing'] > 0): ?><form method="post"><?= $csrfField ?><input type="hidden" name="return_view" value="applicants"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="action" value="notify_applicant"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>"><button class="workspace-button secondary small" type="submit">Notify</button></form><?php endif; ?>
                                </td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </section>

            <?php elseif ($view === 'checklist'): ?>
                <div class="workspace-page-heading"><div><h1>Uploaded Document Checklist</h1><p>Review and verify uploaded documents. Check any separately listed physical hand-ins before final approval.</p></div></div>
                <section class="workspace-panel workspace-checklist-table-panel">
                    <div class="workspace-checklist-toolbar">
                        <nav class="workspace-program-filters" aria-label="Filter checklist by scholarship program">
                            <a class="<?= $programFilter === 'ALL' ? 'active' : '' ?>" href="dashboard.php?view=checklist&amp;program=ALL">All Programs</a>
                            <?php foreach ($programCodes as $code): ?>
                                <a class="<?= $programFilter === $code ? 'active' : '' ?>" href="dashboard.php?view=checklist&amp;program=<?= e(rawurlencode($code)) ?>"><?= e($code) ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form method="get" class="workspace-checklist-filters">
                            <input type="hidden" name="view" value="checklist">
                            <input type="hidden" name="program" value="<?= e($programFilter) ?>">
                            <select name="app_status" aria-label="Filter by application status" onchange="this.form.submit()">
                                <?php foreach (['ALL' => 'All App Statuses', 'Pending' => 'Pending', 'Approved' => 'Approved', 'Rejected' => 'Rejected'] as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= $checklistAppStatus === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name or student no.">
                            <button class="workspace-button secondary" type="submit">Search</button>
                        </form>
                    </div>
                    <?php if (!$checklistApplications): ?>
                        <p class="workspace-empty">No applicants match these checklist filters.</p>
                    <?php else: ?>
                        <div class="workspace-table-wrap">
                            <table class="workspace-table checklist-applicants-table">
                                <thead><tr><th>Applicant</th><th>Course</th><th>Year</th><th>Program</th><th>Physical Docs</th><th>Status</th><th>Incomplete / Wrong Reason</th><th>Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($checklistApplications as $application): ?>
                                        <?php $unverifiedCount = max(0, (int)$application['document_total'] - (int)$application['document_submitted']); ?>
                                        <?php $checklistStatus = $checklistStatusForApplication($application); ?>
                                        <tr>
                                            <td><strong><?= e(strtoupper($application['last_name'] . ', ' . $application['first_name'])) ?></strong><small><?= e($application['student_no']) ?></small></td>
                                            <td><strong><?= e($application['degree_code']) ?></strong><small><?= e($application['degree_name']) ?></small></td>
                                            <td><?= e($application['year_level']) ?></td>
                                            <td><span class="workspace-program-code"><?= e($application['program_code']) ?></span></td>
                                            <td><strong><?= (int)$application['document_submitted'] ?> / <?= (int)$application['document_total'] ?> Verified</strong></td>
                                            <td><span class="workspace-pill <?= $checklistStatus === 'Approved' ? 'good' : ($checklistStatus === 'Rejected' ? 'bad' : '') ?>"><?= e($checklistStatus) ?></span></td>
                                            <td><?php if ($unverifiedCount): ?><button class="workspace-button warning small" type="button" data-open-checklist="<?= (int)$application['application_id'] ?>">Review (<?= $unverifiedCount ?> unverified)</button><?php else: ?><span class="workspace-pill good">All Verified</span><?php endif; ?></td>
                                            <td><button class="workspace-button dark small" type="button" data-open-checklist="<?= (int)$application['application_id'] ?>">Review Documents</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($checklistApplications as $application): ?>
                        <?php $applicationDocs = $documentsByApplication[(int)$application['application_id']] ?? []; ?>
                        <?php $missingCount = (int)$application['document_missing']; ?>
                        <?php $checklistStatus = $checklistStatusForApplication($application); ?>
                        <dialog class="workspace-modal workspace-checklist-dialog" id="checklist-dialog-<?= (int)$application['application_id'] ?>" aria-labelledby="checklist-title-<?= (int)$application['application_id'] ?>">
                            <div class="workspace-modal-header">
                                <div>
                                    <h2 id="checklist-title-<?= (int)$application['application_id'] ?>">Review Uploaded Documents — <?= e($application['first_name'] . ' ' . $application['last_name']) ?> (<?= e($application['program_code']) ?>)</h2>
                                    <p class="workspace-checklist-applicant-meta"><span>Course: <?= e($application['degree_name']) ?> (<?= e($application['degree_code']) ?>)</span><span>Year: <?= e($application['year_level']) ?></span></p>
                                    <div class="workspace-checklist-status-summary">
                                        <strong>Application Status:</strong>
                                        <span class="workspace-pill <?= $checklistStatus === 'Approved' ? 'good' : ($checklistStatus === 'Rejected' ? 'bad' : '') ?>" data-checklist-status data-persisted-status="<?= e($checklistStatus) ?>"><?= e($checklistStatus) ?></span>
                                        <small data-checklist-status-message><?= $checklistStatus === 'Rejected' ? 'This application was rejected by the coordinator.' : ($checklistStatus === 'Approved' ? 'All required documents are verified.' : 'Status changes to Approved automatically after every document is verified.') ?></small>
                                    </div>
                                </div>
                                <button class="workspace-modal-close" type="button" data-close-dialog aria-label="Close checklist">×</button>
                            </div>
                            <div class="workspace-modal-body">
                                <?php if (!$applicationDocs): ?>
                                    <p class="workspace-empty">No required documents are configured for this scholarship.</p>
                                <?php else: ?>
                                    <?php $checklistFormId = 'checklist-form-' . (int)$application['application_id']; ?>
                                    <form method="post" class="workspace-doc-list" id="<?= e($checklistFormId) ?>">
                                        <?= $csrfField ?><input type="hidden" name="return_view" value="checklist"><input type="hidden" name="return_application_id" value="<?= (int)$application['application_id'] ?>"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_app_status" value="<?= e($checklistAppStatus) ?>"><input type="hidden" name="action" value="save_checklist"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">
                                        <?php foreach ($applicationDocs as $document): ?>
                                            <?php $documentIsMissing = $document['submission_status'] !== 'Submitted'; ?>
                                            <?php $documentHasUpload = !empty($document['document_path']); ?>
                                            <?php $documentNeedsRemark = $documentIsMissing; ?>
                                            <div class="workspace-doc-row <?= $documentIsMissing ? 'is-missing' : 'is-submitted' ?>">
                                                <div class="workspace-doc-heading">
                                                    <strong><?= e($document['requirement_name']) ?></strong>
                                                    <div class="workspace-doc-actions">
                                                        <select class="workspace-doc-status-select" name="documents[<?= (int)$document['app_doc_id'] ?>][submission_status]" aria-label="Status for <?= e($document['requirement_name']) ?>">
                                                            <option value="Submitted" <?= !$documentIsMissing ? 'selected' : '' ?>>Verified</option>
                                                            <option value="Missing" <?= $documentIsMissing ? 'selected' : '' ?>>Not verified / needs correction</option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <?php if ($documentHasUpload): ?>
                                                    <a
                                                        class="workspace-doc-open workspace-button secondary small"
                                                        href="document.php?id=<?= (int)$document['app_doc_id'] ?>"
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        aria-label="Open <?= e($document['requirement_name']) ?> in a new tab"
                                                    >Open uploaded file in new tab</a>
                                                    <?php if ($documentIsMissing): ?><small class="workspace-doc-upload-pending">Uploaded and waiting for review.</small><?php endif; ?>
                                                <?php else: ?>
                                                    <small class="workspace-doc-upload-missing">No file uploaded.</small>
                                                <?php endif; ?>
                                                <label class="workspace-doc-remark" <?= $documentNeedsRemark ? '' : 'hidden' ?>>Correction note for the student
                                                    <input name="documents[<?= (int)$document['app_doc_id'] ?>][remark]" maxlength="255" value="<?= e($document['remark'] ?? '') ?>" placeholder="For example: image is blurry; upload a clearer copy" <?= $documentIsMissing && $documentHasUpload ? 'required' : '' ?>>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="workspace-review-footer">
                                <div class="workspace-checklist-footer-actions">
                                    <?php if ($missingCount > 0): ?>
                                        <form method="post" data-checklist-notify>
                                            <?= $csrfField ?><input type="hidden" name="return_view" value="checklist"><input type="hidden" name="return_application_id" value="<?= (int)$application['application_id'] ?>"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_app_status" value="<?= e($checklistAppStatus) ?>"><input type="hidden" name="action" value="notify_applicant"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">
                                            <button class="workspace-button notify small" type="submit">Notify Incomplete Requirements</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($checklistStatus !== 'Rejected' && !(bool)$application['has_account']): ?>
                                        <form method="post" data-confirm-reject>
                                            <?= $csrfField ?><input type="hidden" name="return_view" value="checklist"><input type="hidden" name="return_application_id" value="<?= (int)$application['application_id'] ?>"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_app_status" value="<?= e($checklistAppStatus) ?>"><input type="hidden" name="action" value="reject_application"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">
                                            <button class="workspace-button danger small" type="submit">Reject Application</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($applicationDocs): ?>
                                        <button class="workspace-button small" type="submit" form="<?= e($checklistFormId) ?>">Done</button>
                                    <?php else: ?>
                                        <button class="workspace-button small" type="button" data-close-dialog>Done</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </dialog>
                    <?php endforeach; ?>
                </section>

            <?php elseif ($view === 'grantees'): ?>
                <div class="workspace-page-heading"><div><h1>Grantee Portal Accounts</h1><p>Only approved applicants with every required document verified appear here.</p></div></div>
                <section class="workspace-panel workspace-grantee-panel">
                    <div class="workspace-grantee-toolbar">
                        <nav class="workspace-program-filters" aria-label="Filter grantees by scholarship program">
                            <a class="<?= $programFilter === 'ALL' ? 'active' : '' ?>" href="dashboard.php?view=grantees&amp;program=ALL&amp;account_status=<?= e(rawurlencode($accountStatusFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>">All Programs</a>
                            <?php foreach ($programCodes as $code): ?>
                                <a class="<?= $programFilter === $code ? 'active' : '' ?>" href="dashboard.php?view=grantees&amp;program=<?= e(rawurlencode($code)) ?>&amp;account_status=<?= e(rawurlencode($accountStatusFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>"><?= e($code) ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form method="get" class="workspace-search-form workspace-grantee-search">
                            <input type="hidden" name="view" value="grantees">
                            <input type="hidden" name="program" value="<?= e($programFilter) ?>">
                            <select name="account_status" aria-label="Filter by account or scholarship standing">
                                <?php foreach ($accountStatusOptions as $value => $label): ?>
                                    <option value="<?= e($value) ?>" <?= $accountStatusFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search student name or no.">
                            <button class="workspace-button secondary" type="submit">Search</button>
                        </form>
                    </div>
                    <?php if (!$eligibleGrantees): ?>
                        <p class="workspace-empty">No approved grantees with complete required documents yet.</p>
                    <?php elseif (!$visibleGranteeAccounts): ?>
                        <p class="workspace-empty">No grantees match this program, status, or search.</p>
                    <?php else: ?>
                        <form method="post" class="workspace-grantee-bulk-form" data-confirm-disable-grantees>
                            <?= $csrfField ?>
                            <input type="hidden" name="return_view" value="grantees">
                            <input type="hidden" name="return_program" value="<?= e($programFilter) ?>">
                            <input type="hidden" name="return_q" value="<?= e($search) ?>">
                            <input type="hidden" name="return_account_status" value="<?= e($accountStatusFilter) ?>">
                            <input type="hidden" name="action" value="disable_grantee_accounts">
                            <div class="workspace-grantee-bulk-actions">
                                <span>Disable access only; student and scholarship records are retained.</span>
                                <button class="workspace-button danger small" type="submit">Disable selected accounts</button>
                            </div>
                            <div class="workspace-table-wrap">
                                <table class="workspace-table grantee-accounts-table">
                                    <thead>
                                        <tr>
                                            <th><label class="workspace-grantee-select-label"><input type="checkbox" data-select-all-grantees aria-label="Select all active accounts"> Select</label></th>
                                            <th>Student</th><th>Course</th><th>Year</th><th>Program</th><th>Physical Docs</th><th>Account Status</th><th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($visibleGranteeAccounts as $grantee): ?>
                                            <?php
                                                $hasAccount = $grantee['account_status'] === 'approved' && $grantee['password_hash'] !== null;
                                                $isDisabledAccount = $grantee['account_status'] === 'disabled';
                                                $accountLabel = $isDisabledAccount
                                                    ? 'Disabled Account'
                                                    : ($grantee['account_status'] === 'pending'
                                                        ? 'Pending Approval'
                                                        : ($grantee['account_status'] === 'rejected'
                                                            ? 'Registration Rejected'
                                                            : ($hasAccount ? 'Active Account' : 'Not Registered')));
                                            ?>
                                            <tr>
                                                <td><input type="checkbox" name="grantee_ids[]" value="<?= (int)$grantee['grantee_id'] ?>" data-grantee-select aria-label="Select <?= e($grantee['first_name'] . ' ' . $grantee['last_name']) ?>" <?= $hasAccount ? '' : 'disabled' ?>></td>
                                                <td><strong><?= e($grantee['last_name'] . ', ' . $grantee['first_name']) ?></strong><small><?= e($grantee['student_no'] . ' · ' . $grantee['gmail']) ?></small></td>
                                                <td><strong><?= e($grantee['degree_code']) ?></strong><small><?= e($grantee['degree_name']) ?></small></td>
                                                <td><?= e($grantee['year_level']) ?></td>
                                                <td><span class="workspace-program-code"><?= e($grantee['code']) ?></span></td>
                                                <td><span class="workspace-pill good"><?= (int)$grantee['document_submitted'] ?> / <?= (int)$grantee['document_total'] ?> Verified</span></td>
                                                <td><span class="workspace-pill <?= $hasAccount ? 'good' : ($isDisabledAccount ? 'bad' : '') ?>"><?= e($accountLabel) ?></span><small><?= e($grantee['status_name']) ?></small></td>
                                                <td>
                                                    <div class="workspace-grantee-actions">
                                                        <button class="workspace-button secondary small" type="button" data-open-grantee-account="<?= (int)$grantee['grantee_id'] ?>">Edit Account</button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </form>
                    <?php endif; ?>
                    <?php foreach ($visibleGranteeAccounts as $grantee): ?>
                        <?php
                            $hasAccount = $grantee['account_status'] === 'approved' && $grantee['password_hash'] !== null;
                            $isDisabledAccount = $grantee['account_status'] === 'disabled';
                        ?>
                        <dialog class="workspace-modal workspace-grantee-dialog" id="grantee-account-dialog-<?= (int)$grantee['grantee_id'] ?>" aria-labelledby="grantee-account-title-<?= (int)$grantee['grantee_id'] ?>">
                            <div class="workspace-modal-header">
                                <h2 id="grantee-account-title-<?= (int)$grantee['grantee_id'] ?>">Edit Student Account — <?= e($grantee['first_name'] . ' ' . $grantee['last_name']) ?></h2>
                                <button class="workspace-modal-close" type="button" data-close-dialog aria-label="Close account editor">×</button>
                            </div>
                            <form method="post" class="workspace-form workspace-modal-body workspace-grantee-form" data-has-account="<?= $hasAccount ? '1' : '0' ?>">
                                <?= $csrfField ?><input type="hidden" name="return_view" value="grantees"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_account_status" value="<?= e($accountStatusFilter) ?>"><input type="hidden" name="action" value="save_grantee_account"><input type="hidden" name="grantee_id" value="<?= (int)$grantee['grantee_id'] ?>">
                                <div class="workspace-grantee-fields">
                                    <label>First name *<input type="text" name="first_name" value="<?= e($grantee['first_name']) ?>" maxlength="80" required></label>
                                    <label>Last name *<input type="text" name="last_name" value="<?= e($grantee['last_name']) ?>" maxlength="80" required></label>
                                    <label>Student number *<input type="text" name="student_no" value="<?= e($grantee['student_no']) ?>" maxlength="20" required></label>
                                    <label>Contact number *<input type="tel" name="contact_no" value="<?= e($grantee['contact_no']) ?>" maxlength="20" required></label>
                                    <label class="workspace-grantee-field-wide">Registered Gmail *<input type="email" name="gmail" value="<?= e($grantee['gmail']) ?>" maxlength="120" required></label>
                                    <label>Scholarship standing *
                                        <select name="status_name" required>
                                            <?php foreach (['Active', 'On Leave', 'Inactive'] as $status): ?>
                                                <option value="<?= e($status) ?>" <?= $grantee['status_name'] === $status ? 'selected' : '' ?>><?= e($status) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <?php if ($hasAccount || $isDisabledAccount): ?>
                                        <label><?= $isDisabledAccount ? 'Set a new password to re-enable this account' : 'Set a new portal password' ?>
                                            <input type="password" name="password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep current password">
                                        </label>
                                        <label class="workspace-grantee-field-wide">Confirm new portal password
                                            <input type="password" name="confirm_password" minlength="8" autocomplete="new-password">
                                        </label>
                                    <?php endif; ?>
                                </div>
                                <p class="workspace-footnote"><?= $isDisabledAccount ? 'Leave both password fields blank to keep this account disabled. Setting a new password restores portal access. New passwords need at least 8 characters, including uppercase, lowercase, and a number.' : ($hasAccount ? 'Leave both password fields blank to keep the current password. New passwords need at least 8 characters, including uppercase, lowercase, and a number.' : 'The student creates their portal account during registration. You can update student details here.') ?></p>
                                <div class="workspace-modal-actions">
                                    <button class="workspace-button secondary" type="button" data-close-dialog>Cancel</button>
                                    <button class="workspace-button" type="submit">Save Changes</button>
                                </div>
                            </form>
                        </dialog>
                    <?php endforeach; ?>
                </section>

            <?php elseif ($view === 'monitoring'): ?>
                <div class="workspace-page-heading"><div><h1>Grantee Monitoring</h1><p>Review and update each scholar’s academic standing by term.</p></div></div>
                <section class="workspace-panel workspace-monitoring-panel">
                    <div class="workspace-monitoring-toolbar">
                        <nav class="workspace-program-filters" aria-label="Filter monitoring by scholarship program">
                            <a class="<?= $programFilter === 'ALL' ? 'active' : '' ?>" href="dashboard.php?view=monitoring&amp;program=ALL&amp;monitoring_term=<?= e(rawurlencode($monitoringTermFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>">All Programs</a>
                            <?php foreach ($programCodes as $code): ?>
                                <a class="<?= $programFilter === $code ? 'active' : '' ?>" href="dashboard.php?view=monitoring&amp;program=<?= e(rawurlencode($code)) ?>&amp;monitoring_term=<?= e(rawurlencode($monitoringTermFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>"><?= e($code) ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form method="get" class="workspace-monitoring-search">
                            <input type="hidden" name="view" value="monitoring">
                            <input type="hidden" name="program" value="<?= e($programFilter) ?>">
                            <select name="monitoring_term" aria-label="Filter by academic term" class="workspace-monitoring-term">
                                <option value="ALL" <?= $monitoringTermFilter === 'ALL' ? 'selected' : '' ?>>All Terms</option>
                                <?php foreach ($terms as $term): ?>
                                    <option value="<?= (int)$term['term_id'] ?>" <?= (string)$term['term_id'] === $monitoringTermFilter ? 'selected' : '' ?>><?= e($term['school_year'] . ' · ' . $term['semester']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search student or program">
                            <button class="workspace-button secondary" type="submit">Search</button>
                        </form>
                    </div>
                    <?php if (!$grantees): ?>
                        <p class="workspace-empty">No approved grantees are available for monitoring.</p>
                    <?php elseif (!$visibleMonitoringEntries): ?>
                        <p class="workspace-empty"><?= $search || $programFilter !== 'ALL' || $monitoringTermFilter !== 'ALL' ? 'No monitoring records match those filters.' : 'No term records are available. Set an active academic term to start monitoring.' ?></p>
                    <?php else: ?>
                        <div class="workspace-table-wrap">
                            <table class="workspace-table grantee-monitoring-table">
                                <thead><tr><th>Scholar</th><th>Course</th><th>Year</th><th>Program</th><th>Term</th><th>GWA</th><th>Standing</th><th>Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($visibleMonitoringEntries as $entry): ?>
                                        <?php
                                            $modalKey = (int)$entry['grantee_id'] . '-' . (int)$entry['term_id'];
                                            $complianceLabel = $entry['compliance_status'] ?? 'Not Evaluated';
                                            $standingIsGood = $entry['grantee_status'] === 'Active' && $complianceLabel === 'Compliant';
                                        ?>
                                        <tr>
                                            <td><strong><?= e($entry['last_name'] . ', ' . $entry['first_name']) ?></strong><small><?= e($entry['student_no']) ?></small></td>
                                            <td><strong><?= e($entry['degree_code']) ?></strong><small><?= e($entry['degree_name']) ?></small></td>
                                            <td><?= e($entry['year_level']) ?></td>
                                            <td><span class="workspace-program-code"><?= e($entry['code']) ?></span></td>
                                            <td><?= e($entry['school_year'] . ' · ' . $entry['semester']) ?></td>
                                            <td><?= $entry['gwa'] !== null ? e(number_format((float)$entry['gwa'], 2)) : '—' ?></td>
                                            <td><span class="workspace-pill <?= $standingIsGood ? 'good' : '' ?>"><?= e($entry['grantee_status'] . ' (' . $complianceLabel . ')') ?></span></td>
                                            <td><button class="workspace-button secondary small" type="button" data-open-monitoring="<?= e($modalKey) ?>"><?= $entry['monitoring_id'] ? 'Edit Evaluation' : 'Evaluate' ?></button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
                <?php foreach ($visibleMonitoringEntries as $entry): ?>
                    <?php
                        $modalKey = (int)$entry['grantee_id'] . '-' . (int)$entry['term_id'];
                        $selectedCompliance = $entry['compliance_status'] ?? 'Compliant';
                    ?>
                    <dialog class="workspace-modal workspace-monitoring-dialog" id="monitoring-dialog-<?= e($modalKey) ?>" aria-labelledby="monitoring-title-<?= e($modalKey) ?>">
                        <div class="workspace-modal-header">
                            <h2 id="monitoring-title-<?= e($modalKey) ?>">Evaluate Scholar — <?= e($entry['first_name'] . ' ' . $entry['last_name']) ?></h2>
                            <button class="workspace-modal-close" type="button" data-close-dialog aria-label="Close evaluation">×</button>
                        </div>
                        <form method="post" class="workspace-form workspace-modal-body workspace-monitoring-form">
                            <?= $csrfField ?>
                            <input type="hidden" name="return_view" value="monitoring">
                            <input type="hidden" name="return_program" value="<?= e($programFilter) ?>">
                            <input type="hidden" name="return_q" value="<?= e($search) ?>">
                            <input type="hidden" name="return_term" value="<?= e($monitoringTermFilter) ?>">
                            <input type="hidden" name="action" value="save_monitoring">
                            <input type="hidden" name="grantee_id" value="<?= (int)$entry['grantee_id'] ?>">
                            <input type="hidden" name="term_id" value="<?= (int)$entry['term_id'] ?>">
                            <input type="hidden" name="monitoring_id" value="<?= e((string)($entry['monitoring_id'] ?? '')) ?>">
                            <p class="workspace-monitoring-scholar"><strong><?= e($entry['student_no']) ?></strong><span>Program: <?= e($entry['code']) ?></span><span>Course: <?= e($entry['degree_name']) ?> (<?= e($entry['degree_code']) ?>)</span><span>Year: <?= e($entry['year_level']) ?></span><span><?= e($entry['school_year'] . ' · ' . $entry['semester']) ?></span></p>
                            <div class="workspace-grantee-fields">
                                <label>Verified term GWA
                                    <input type="number" name="gwa" min="1" max="5" step="0.01" value="<?= e((string)($entry['gwa'] ?? '')) ?>" placeholder="Enter GWA">
                                </label>
                                <label>Scholarship standing
                                    <select name="grantee_status"><?php foreach (['Active', 'On Leave', 'Inactive'] as $status): ?><option value="<?= e($status) ?>" <?= $entry['grantee_status'] === $status ? 'selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select>
                                </label>
                                <label>Compliance standing
                                    <select name="compliance_status" data-monitoring-compliance><?php foreach ($complianceStatuses as $status): ?><option value="<?= e($status['compliance_status']) ?>" <?= $selectedCompliance === $status['compliance_status'] ? 'selected' : '' ?>><?= e($status['compliance_status']) ?></option><?php endforeach; ?></select>
                                </label>
                                <label data-monitoring-reason <?= $selectedCompliance === 'Compliant' ? 'hidden' : '' ?>>Removal / non-compliance reason
                                    <select name="removal_reason_id"><option value="0">Choose a reason</option><?php foreach ($removalReasons as $reason): ?><option value="<?= (int)$reason['removal_reason_id'] ?>" <?= (int)($entry['removal_reason_id'] ?? 0) === (int)$reason['removal_reason_id'] ? 'selected' : '' ?>><?= e($reason['reason_description']) ?></option><?php endforeach; ?></select>
                                </label>
                                <label class="workspace-monitoring-attendance"><input type="checkbox" name="is_attending" <?= (int)$entry['is_attending'] === 1 ? 'checked' : '' ?>> Currently attending classes</label>
                                <label class="workspace-grantee-field-wide">Remarks
                                    <input name="custom_remark" maxlength="255" value="<?= e($entry['custom_remark'] ?? '') ?>" placeholder="Optional notes">
                                </label>
                            </div>
                            <div class="workspace-modal-actions">
                                <button class="workspace-button secondary" type="button" data-close-dialog>Cancel</button>
                                <button class="workspace-button" type="submit">Save Evaluation</button>
                            </div>
                        </form>
                    </dialog>
                <?php endforeach; ?>

            <?php elseif ($view === 'loa'): ?>
                <div class="workspace-page-heading"><div><h1>Leave of Absence (LOA) Filings</h1><p>Review LOA requests, verify in person, and update grantee standing.</p></div></div>
                <section class="workspace-panel">
                    <?php if (!$leaveRequests): ?><p class="workspace-empty">No leave requests have been filed.</p><?php else: ?>
                        <div class="workspace-table-wrap"><table class="workspace-table"><thead><tr><th>Scholar</th><th>Program</th><th>Reason for LOA</th><th>LOA Status</th><th>Actions</th></tr></thead><tbody>
                            <?php foreach ($leaveRequests as $leave): ?>
                                <tr><td><strong><?= e($leave['last_name'] . ', ' . $leave['first_name']) ?></strong><small><?= e($leave['student_no'] . ' · #LOA-' . $leave['loa_id']) ?></small></td><td><?= e($leave['code']) ?></td><td><?= e($leave['reason_category']) ?><small><?= e($leave['reason']) ?></small></td><td><span class="workspace-pill"><?= e($leave['loa_status']) ?></span></td><td><form method="post" class="workspace-inline-form"><?= $csrfField ?><input type="hidden" name="return_view" value="loa"><input type="hidden" name="action" value="update_loa"><input type="hidden" name="loa_id" value="<?= (int)$leave['loa_id'] ?>"><select name="loa_status"><?php foreach (['Pending Physical Verification', 'Approved - On Leave', 'Rejected', 'Returned to School'] as $status): ?><option value="<?= e($status) ?>" <?= $leave['loa_status'] === $status ? 'selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select><button class="workspace-button dark small" type="submit">Save</button></form></td></tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php endif; ?>
                </section>

            <?php else: ?>
                <div class="workspace-page-heading">
                    <div><h1>OSAS Announcements</h1><p>Post and manage portal announcements for scholars and applicants.</p></div>
                    <button class="workspace-button" type="button" data-new-announcement>+ Post Announcement</button>
                </div>
                <section class="workspace-announcement-manager">
                    <form method="get" class="workspace-search-form workspace-announcement-search">
                        <input type="hidden" name="view" value="announcements">
                        <input type="search" name="announcement_q" value="<?= e($announcementSearch) ?>" placeholder="Search announcements...">
                        <button class="workspace-button secondary" type="submit">Search</button>
                    </form>
                    <?php if (!$visibleAnnouncements): ?>
                        <article class="workspace-panel"><p class="workspace-empty"><?= $announcementSearch ? 'No announcements match this search.' : 'No announcements posted.' ?></p></article>
                    <?php else: ?>
                        <?php foreach ($visibleAnnouncements as $announcement): ?>
                            <article class="workspace-panel workspace-announcement-card">
                                <div class="workspace-announcement-card-header">
                                    <div class="workspace-announcement-meta">
                                        <span class="workspace-pill"><?= e($announcement['target_audience']) ?></span>
                                        <time><?= e(date('F j, Y', strtotime($announcement['date_posted']))) ?></time>
                                    </div>
                                    <div class="workspace-announcement-actions">
                                        <form method="post" data-send-announcement>
                                            <?= $csrfField ?><input type="hidden" name="return_view" value="announcements"><input type="hidden" name="return_q" value="<?= e($announcementSearch) ?>"><input type="hidden" name="action" value="send_announcement_email"><input type="hidden" name="announcement_id" value="<?= (int)$announcement['announcement_id'] ?>">
                                            <button class="workspace-button secondary small" type="submit">Send via Gmail</button>
                                        </form>
                                        <button class="workspace-button secondary small" type="button" data-edit-announcement data-id="<?= (int)$announcement['announcement_id'] ?>" data-title="<?= e($announcement['title']) ?>" data-audience="<?= e($announcement['target_audience']) ?>" data-content="<?= e($announcement['content']) ?>">Edit</button>
                                        <form method="post">
                                            <?= $csrfField ?><input type="hidden" name="return_view" value="announcements"><input type="hidden" name="return_q" value="<?= e($announcementSearch) ?>"><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="announcement_id" value="<?= (int)$announcement['announcement_id'] ?>">
                                            <button class="workspace-button danger small" type="submit">Delete</button>
                                        </form>
                                    </div>
                                </div>
                                <h2><?= e($announcement['title']) ?></h2>
                                <details class="workspace-announcement-more">
                                    <summary>
                                        <span class="workspace-announcement-excerpt"><?= nl2br(e($announcement['content'])) ?></span>
                                        <span class="workspace-announcement-read-more">Read more</span>
                                        <span class="workspace-announcement-read-less">Show less</span>
                                    </summary>
                                    <p><?= nl2br(e($announcement['content'])) ?></p>
                                </details>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>

                <dialog class="workspace-modal" id="announcement-dialog" aria-labelledby="announcement-dialog-title">
                    <div class="workspace-modal-header">
                        <h2 id="announcement-dialog-title">Post New Announcement</h2>
                        <button class="workspace-modal-close" type="button" data-close-dialog aria-label="Close announcement form">×</button>
                    </div>
                    <form method="post" class="workspace-form workspace-modal-body" id="announcement-form">
                        <?= $csrfField ?><input type="hidden" name="return_view" value="announcements"><input type="hidden" name="return_q" value="<?= e($announcementSearch) ?>"><input type="hidden" name="action" value="save_announcement"><input type="hidden" name="announcement_id" id="announcement-id" value="">
                        <label>Title *<input name="title" id="announcement-title" maxlength="200" required></label>
                        <label>Target audience *
                            <select name="target_audience" id="announcement-audience" required><?php foreach ($audiences as $audience): ?><option value="<?= e($audience) ?>"><?= e($audience) ?></option><?php endforeach; ?></select>
                        </label>
                        <label>Announcement details *<textarea name="content" id="announcement-content" rows="6" maxlength="10000" required></textarea></label>
                        <label class="workspace-announcement-email-option"> <input type="checkbox" name="send_email" value="1"> Also email this announcement to its targeted students</label>
                        <p class="workspace-announcement-email-note">This option emails only students who can see the announcement in the portal. For saved announcements, use “Send via Gmail.”</p>
                        <div class="workspace-modal-actions">
                            <button class="workspace-button secondary" type="button" data-close-dialog>Cancel</button>
                            <button class="workspace-button" type="submit" id="announcement-submit">Save Announcement</button>
                        </div>
                    </form>
                </dialog>
            <?php endif; ?>
        </div>
    </main>
</div>
<script>
(() => {
    document.querySelectorAll('form[data-confirm-reject]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm('Reject this scholarship application?')) event.preventDefault();
        });
    });

    document.querySelectorAll('form[data-confirm-disable-grantees]').forEach(form => {
        const selectAll = form.querySelector('[data-select-all-grantees]');
        const checkboxes = [...form.querySelectorAll('[data-grantee-select]:not(:disabled)')];
        const updateSelectAll = () => {
            const selectedCount = checkboxes.filter(checkbox => checkbox.checked).length;
            if (!selectAll) return;
            selectAll.checked = checkboxes.length > 0 && selectedCount === checkboxes.length;
            selectAll.indeterminate = selectedCount > 0 && selectedCount < checkboxes.length;
        };

        selectAll?.addEventListener('change', () => {
            checkboxes.forEach(checkbox => {
                checkbox.checked = selectAll.checked;
            });
            updateSelectAll();
        });
        checkboxes.forEach(checkbox => checkbox.addEventListener('change', updateSelectAll));
        form.addEventListener('submit', event => {
            const selectedCount = checkboxes.filter(checkbox => checkbox.checked).length;
            if (selectedCount === 0) {
                event.preventDefault();
                window.alert('Select at least one active portal account.');
                return;
            }
            if (!window.confirm(
                `Disable portal access for ${selectedCount} selected account(s)? Student, scholarship, and monitoring records will be retained.`
            )) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('.workspace-doc-list').forEach(form => {
        const dialog = form.closest('.workspace-checklist-dialog');
        const statusLabel = dialog?.querySelector('[data-checklist-status]');
        const statusMessage = dialog?.querySelector('[data-checklist-status-message]');
        const notifyForm = dialog?.querySelector('[data-checklist-notify]');
        const selects = [...form.querySelectorAll('.workspace-doc-row select[name^="documents["]')];
        const persistedStatus = statusLabel?.dataset.persistedStatus || 'Pending';

        const updateChecklistStatus = () => {
            const allSubmitted = selects.length > 0 && selects.every(select => select.value === 'Submitted');
            if (notifyForm) notifyForm.hidden = allSubmitted;
            const documentsEdited = selects.some(select => {
                const initialOption = [...select.options].find(option => option.defaultSelected);
                return !initialOption || initialOption.value !== select.value;
            });
            const status = persistedStatus === 'Rejected' ? 'Rejected' : (allSubmitted ? 'Approved' : 'Pending');
            if (statusLabel) {
                statusLabel.textContent = status;
                statusLabel.classList.toggle('good', status === 'Approved');
                statusLabel.classList.toggle('bad', status === 'Rejected');
            }
            if (statusMessage) {
                statusMessage.textContent = status === 'Rejected'
                    ? 'This application was rejected by the coordinator.'
                    : (status === 'Approved'
                        ? (documentsEdited
                            ? 'All required documents are marked as verified. Click Done to save and approve this application.'
                            : 'All required documents are verified.')
                        : (documentsEdited
                            ? 'Some documents still need attention. Click Done to save and keep this application pending.'
                            : 'Status changes to Approved automatically after every document is verified.'));
            }
        };

        selects.forEach(select => {
            const documentRow = select.closest('.workspace-doc-row');
            const remarkField = documentRow?.querySelector('.workspace-doc-remark');
            const remarkInput = remarkField?.querySelector('input');
            const hasUpload = Boolean(documentRow?.querySelector('.workspace-doc-open'));
            const updateDocumentRow = () => {
                if (remarkField) {
                    remarkField.hidden = select.value !== 'Missing';
                }
                if (remarkInput) {
                    remarkInput.required = select.value === 'Missing' && hasUpload;
                }
                documentRow?.classList.toggle('is-missing', select.value === 'Missing');
                documentRow?.classList.toggle('is-submitted', select.value === 'Submitted');
                updateChecklistStatus();
            };
            select.addEventListener('change', () => {
                updateDocumentRow();
            });
            updateDocumentRow();
        });
    });

    document.querySelectorAll('[data-open-program-dialog]').forEach(button => {
        button.addEventListener('click', () => {
            document.getElementById(`program-dialog-${button.dataset.openProgramDialog}`)?.showModal();
        });
    });

    document.querySelectorAll('[data-open-checklist]').forEach(button => {
        button.addEventListener('click', () => {
            document.getElementById(`checklist-dialog-${button.dataset.openChecklist}`)?.showModal();
        });
    });

    document.querySelectorAll('[data-open-grantee-account]').forEach(button => {
        button.addEventListener('click', () => {
            document.getElementById(`grantee-account-dialog-${button.dataset.openGranteeAccount}`)?.showModal();
        });
    });

    document.querySelectorAll('[data-open-monitoring]').forEach(button => {
        button.addEventListener('click', () => {
            document.getElementById(`monitoring-dialog-${button.dataset.openMonitoring}`)?.showModal();
        });
    });

    document.querySelectorAll('[data-monitoring-compliance]').forEach(select => {
        const form = select.closest('form');
        const reasonLabel = form?.querySelector('[data-monitoring-reason]');
        const reasonSelect = reasonLabel?.querySelector('select');
        const updateReasonField = () => {
            const requiresReason = select.value === 'Non-Compliant';
            if (reasonLabel) reasonLabel.hidden = select.value === 'Compliant';
            if (reasonSelect) reasonSelect.required = requiresReason;
        };
        select.addEventListener('change', updateReasonField);
        updateReasonField();
    });

    document.querySelectorAll('.workspace-grantee-form[data-has-account="1"]').forEach(form => {
        const password = form.querySelector('input[name="password"]');
        const confirmPassword = form.querySelector('input[name="confirm_password"]');
        if (!password || !confirmPassword) return;

        const updatePasswordRequirements = () => {
            const passwordChanged = password.value !== '' || confirmPassword.value !== '';
            password.required = passwordChanged;
            confirmPassword.required = passwordChanged;
        };
        password.addEventListener('input', updatePasswordRequirements);
        confirmPassword.addEventListener('input', updatePasswordRequirements);
    });

    document.querySelectorAll('.workspace-modal [data-close-dialog]').forEach(button => {
        button.addEventListener('click', () => button.closest('dialog')?.close());
    });

    const announcementDialog = document.getElementById('announcement-dialog');
    const announcementForm = document.getElementById('announcement-form');
    if (announcementDialog && announcementForm) {
        const idField = document.getElementById('announcement-id');
        const titleField = document.getElementById('announcement-title');
        const audienceField = document.getElementById('announcement-audience');
        const contentField = document.getElementById('announcement-content');
        const emailCheckbox = announcementForm.querySelector('[name="send_email"]');
        const dialogTitle = document.getElementById('announcement-dialog-title');
        const submitButton = document.getElementById('announcement-submit');

        document.querySelector('[data-new-announcement]')?.addEventListener('click', () => {
            announcementForm.reset();
            idField.value = '';
            emailCheckbox.disabled = false;
            dialogTitle.textContent = 'Post New Announcement';
            submitButton.textContent = 'Save Announcement';
            announcementDialog.showModal();
        });

        document.querySelectorAll('[data-edit-announcement]').forEach(button => {
            button.addEventListener('click', () => {
                idField.value = button.dataset.id;
                titleField.value = button.dataset.title;
                audienceField.value = button.dataset.audience;
                contentField.value = button.dataset.content;
                emailCheckbox.checked = false;
                emailCheckbox.disabled = true;
                dialogTitle.textContent = 'Edit Announcement';
                submitButton.textContent = 'Update Announcement';
                announcementDialog.showModal();
            });
        });
    }

    document.querySelectorAll('[data-send-announcement]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm('Send this announcement by email to all students in its target audience?')) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('.workspace-modal').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
    });

    const checklistUrl = new URL(window.location.href);
    if (checklistUrl.searchParams.get('view') === 'checklist' && checklistUrl.searchParams.get('open_checklist') === '1') {
        const applicationId = checklistUrl.searchParams.get('application_id');
        document.getElementById(`checklist-dialog-${applicationId}`)?.showModal();
    }
})();
</script>
</body>
</html>
