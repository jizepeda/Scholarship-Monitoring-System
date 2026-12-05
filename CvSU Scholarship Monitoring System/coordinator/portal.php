<?php
require_once __DIR__ . '/../helpers.php';
require_role('coordinator');

$views = ['overview', 'programs', 'applicants', 'checklist', 'grantees', 'announcements'];
$requestedView = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'overview';
$view = $requestedView === 'monitoring' ? 'grantees' : $requestedView;
$view = in_array($view, $views, true) ? $view : 'overview';
$returnView = static function (): string {
    $candidate = is_string($_POST['return_view'] ?? null) ? $_POST['return_view'] : 'overview';
    if ($candidate === 'monitoring') {
        return 'grantees';
    }
    return in_array($candidate, ['overview', 'programs', 'applicants', 'checklist', 'grantees', 'announcements'], true)
        ? $candidate
        : 'overview';
};
$finishPost = static function (string $destination): never {
    $url = 'dashboard.php?view=' . rawurlencode($destination);
    $returnParams = [];
    if (in_array($destination, ['applicants', 'checklist', 'grantees'], true)) {
        $program = is_string($_POST['return_program'] ?? null) ? trim($_POST['return_program']) : '';
        $query = is_string($_POST['return_q'] ?? null) ? trim($_POST['return_q']) : '';
        if ($program !== '' && preg_match('/^[A-Za-z0-9_-]{1,20}$/', $program)) {
            $returnParams['program'] = $program;
        }
        if ($query !== '' && strlen($query) <= 200) {
            $returnParams['q'] = $query;
        }
        if ($destination === 'grantees') {
            $term = is_string($_POST['return_term'] ?? null) ? trim($_POST['return_term']) : '';
            if ($term === 'NONE' || ($term !== '' && preg_match('/^\d{1,10}$/', $term))) {
                $returnParams['monitoring_term'] = $term;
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
$approveApplication = static function (int $applicationId, array $application): string {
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

    $message = 'Your application for ' . $application['program_name']
        . ' has been approved. The coordinator will announce the schedule for submitting your physical requirements.';
    $stmt = db()->prepare(
        "INSERT INTO announcement
         (coordinator_id, title, target_audience, content, recipient_student_id, application_id)
         VALUES (?, 'Scholarship application approved', 'Applicant', ?, ?, ?)
         ON DUPLICATE KEY UPDATE content=VALUES(content), is_published=1"
    );
    $stmt->execute([
        user()['id'],
        $message,
        $application['student_id'],
        $applicationId
    ]);
    return $message;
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
                    $approvalMessage = null;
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
                            $approvalMessage = $approveApplication($applicationId, $application);
                        } else {
                            $stmt = db()->prepare(
                                "UPDATE announcement SET is_published=0
                                 WHERE application_id=? AND title='Scholarship application approved'"
                            );
                            $stmt->execute([$applicationId]);
                        }
                    }
                    db()->commit();
                    $approvalGmailSent = false;
                    if ($approvalMessage !== null) {
                        try {
                            $delivery = send_announcement_emails(
                                [[
                                    'gmail' => $application['gmail'],
                                    'first_name' => $application['first_name'],
                                    'last_name' => $application['last_name'],
                                ]],
                                'Scholarship application approved',
                                $approvalMessage
                            );
                            $approvalGmailSent = $delivery['sent'] === 1 && $delivery['failed'] === 0;
                            if (!$approvalGmailSent) {
                                error_log('Scholarship approval Gmail notification was not delivered for application ' . $applicationId . '.');
                            }
                        } catch (GmailNotificationException $exception) {
                            $previousException = $exception->getPrevious();
                            error_log(
                                'Scholarship approval Gmail notification failed: '
                                . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                            );
                        }
                    }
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
                    } elseif ($approvalMessage !== null) {
                        workspace_notice(
                            $approvalGmailSent
                                ? 'Application approved and its Gmail notification was sent.'
                                : 'Application approved and announced in the student portal, but Gmail could not be sent. Check the Gmail setup and server log.',
                            $approvalGmailSent ? 'success' : 'error'
                        );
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
        $rejectionReason = is_string($_POST['rejection_reason'] ?? null)
            ? trim($_POST['rejection_reason'])
            : '';
        if (!$applicationId || $rejectionReason === '' || strlen($rejectionReason) > 1000) {
            workspace_notice('Enter a valid application and a rejection reason of no more than 1,000 characters.', 'error');
        } else {
            db()->beginTransaction();
            try {
                $stmt = db()->prepare(
                    "SELECT s.student_id, s.first_name, s.last_name, s.gmail,
                            p.program_name, ast.status_name,
                            EXISTS (
                                SELECT 1 FROM grantee g WHERE g.application_id=a.application_id
                            ) AS is_grantee
                     FROM application a
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     JOIN student s ON s.student_id=e.student_id
                     JOIN scholarship_program p ON p.scholarship_program_id=a.scholarship_program_id
                     JOIN application_status ast ON ast.application_status_id=a.application_status_id
                     WHERE a.application_id=? FOR UPDATE"
                );
                $stmt->execute([$applicationId]);
                $application = $stmt->fetch();
                if (!$application) {
                    db()->rollBack();
                    workspace_notice('Application not found.', 'error');
                } elseif ((bool)$application['is_grantee']) {
                    db()->rollBack();
                    workspace_notice('An approved grantee application cannot be rejected.', 'error');
                } elseif ($application['status_name'] !== 'Pending') {
                    db()->rollBack();
                    workspace_notice('Only pending applications can be rejected.', 'error');
                } else {
                    $stmt = db()->prepare(
                        'UPDATE application SET application_status_id=?, coordinator_id=? WHERE application_id=?'
                    );
                    $stmt->execute([status_id('Rejected'), user()['id'], $applicationId]);
                    $stmt = db()->prepare(
                        "INSERT INTO announcement
                         (coordinator_id, title, target_audience, content, recipient_student_id, application_id)
                         VALUES (?, 'Scholarship application rejected', 'Applicant', ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                            coordinator_id=VALUES(coordinator_id),
                            title=VALUES(title),
                            target_audience=VALUES(target_audience),
                            content=VALUES(content),
                            recipient_student_id=VALUES(recipient_student_id),
                            is_published=1"
                    );
                    $message = 'Your application for ' . $application['program_name']
                        . ' was not approved. Reason: ' . $rejectionReason;
                    $stmt->execute([
                        user()['id'],
                        $message,
                        $application['student_id'],
                        $applicationId
                    ]);
                    db()->commit();

                    $gmailSent = false;
                    try {
                        $delivery = send_announcement_emails(
                            [[
                                'gmail' => $application['gmail'],
                                'first_name' => $application['first_name'],
                                'last_name' => $application['last_name'],
                            ]],
                            'Scholarship application rejected',
                            $message
                        );
                        $gmailSent = $delivery['sent'] === 1 && $delivery['failed'] === 0;
                        if (!$gmailSent) {
                            error_log('Scholarship rejection Gmail notification was not delivered for application ' . $applicationId . '.');
                        }
                    } catch (GmailNotificationException $exception) {
                        $previousException = $exception->getPrevious();
                        error_log(
                            'Scholarship rejection Gmail notification failed: '
                            . ($previousException ? $previousException->getMessage() : $exception->getMessage())
                        );
                    }
                    workspace_notice(
                        $gmailSent
                            ? 'Application rejected. The reason was posted in the student portal and emailed to the student.'
                            : 'Application rejected and the reason was posted in the student portal, but Gmail could not be sent. Check the Gmail setup and server log.',
                        $gmailSent ? 'success' : 'error'
                    );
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
    } elseif ($action === 'delete_grantees') {
        $rawGranteeIds = isset($_POST['delete_grantee_id'])
            ? [$_POST['delete_grantee_id']]
            : ($_POST['grantee_ids'] ?? []);
        $granteeIds = [];
        $validSelection = is_array($rawGranteeIds) && $rawGranteeIds !== [];
        if ($validSelection) {
            foreach ($rawGranteeIds as $rawGranteeId) {
                $granteeId = filter_var($rawGranteeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($granteeId === false) {
                    $validSelection = false;
                    break;
                }
                $granteeIds[] = (int)$granteeId;
            }
        }
        $granteeIds = array_values(array_unique($granteeIds));
        $termId = filter_var($_POST['return_term'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$validSelection || !$granteeIds || $termId === false) {
            workspace_notice('Select one or more valid grantees to delete.', 'error');
        } else {
            $deletedCount = 0;
            $staleCount = 0;
            $documentPaths = [];
            db()->beginTransaction();
            try {
                $findGrantee = db()->prepare(
                    "SELECT g.application_id
                     FROM grantee g
                     JOIN application a ON a.application_id=g.application_id
                     JOIN application_status ast ON ast.application_status_id=a.application_status_id
                     JOIN enrollment e ON e.enrollment_id=a.enrollment_id
                     WHERE g.grantee_id=? AND e.term_id=? AND ast.status_name='Approved'
                     FOR UPDATE"
                );
                $findDocuments = db()->prepare(
                    "SELECT document_path FROM application_document
                     WHERE application_id=? AND document_path IS NOT NULL AND document_path<>''
                     FOR UPDATE"
                );
                $deleteMonitoring = db()->prepare('DELETE FROM monitoring_record WHERE grantee_id=?');
                $deleteDocuments = db()->prepare('DELETE FROM application_document WHERE application_id=?');
                $deleteAnnouncement = db()->prepare('DELETE FROM announcement WHERE application_id=?');
                $deleteGrantee = db()->prepare('DELETE FROM grantee WHERE grantee_id=?');
                $deleteApplication = db()->prepare('DELETE FROM application WHERE application_id=?');
                foreach ($granteeIds as $granteeId) {
                    $findGrantee->execute([$granteeId, (int)$termId]);
                    $applicationId = $findGrantee->fetchColumn();
                    if ($applicationId === false) {
                        $staleCount++;
                        continue;
                    }
                    $applicationId = (int)$applicationId;
                    $findDocuments->execute([$applicationId]);
                    foreach ($findDocuments->fetchAll(PDO::FETCH_COLUMN) as $documentPath) {
                        $documentPaths[] = (string)$documentPath;
                    }
                    $deleteMonitoring->execute([$granteeId]);
                    $deleteDocuments->execute([$applicationId]);
                    $deleteAnnouncement->execute([$applicationId]);
                    $deleteGrantee->execute([$granteeId]);
                    $deleteApplication->execute([$applicationId]);
                    $deletedCount++;
                }
                db()->commit();
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }

            $failedFiles = 0;
            foreach ($documentPaths as $documentPath) {
                $storedName = basename($documentPath);
                if ($storedName !== $documentPath || $storedName === '') {
                    $failedFiles++;
                    error_log('A deleted application document had an invalid stored path.');
                    continue;
                }
                $storedPath = APPLICATION_UPLOAD_DIR . DIRECTORY_SEPARATOR . $storedName;
                if (file_exists($storedPath) && (!is_file($storedPath) || !unlink($storedPath))) {
                    $failedFiles++;
                    error_log('A deleted application document file could not be removed.');
                }
            }

            if ($deletedCount === 0) {
                workspace_notice('No selected grantees were found for this term.', 'error');
            } else {
                $message = $deletedCount . ' grantee' . ($deletedCount === 1 ? '' : 's')
                    . ' and their linked applications were deleted.';
                if ($staleCount > 0) {
                    $message .= ' ' . $staleCount . ' selection' . ($staleCount === 1 ? ' was' : 's were')
                        . ' no longer available.';
                }
                if ($failedFiles > 0) {
                    $message .= ' ' . $failedFiles . ' uploaded file' . ($failedFiles === 1 ? ' could' : 's could')
                        . ' not be removed; check the server log.';
                    workspace_notice($message, 'error');
                } else {
                    workspace_notice($message);
                }
            }
        }
        $finishPost($destination);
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
            g.grantee_id,
            s.student_id, s.student_no, s.first_name, s.last_name, s.middle_name,
            s.sex, s.birth_date, s.address, s.contact_no, s.gmail,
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
     LEFT JOIN grantee g ON g.application_id=a.application_id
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
    "SELECT g.grantee_id, g.application_id, e.term_id, gs.status_name, s.student_no,
            s.first_name, s.last_name, s.gmail,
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
$defaultMonitoringTermId = $activeTermId ?? (isset($terms[0]) ? (int)$terms[0]['term_id'] : null);
$monitoringTermFilter = is_string($_GET['monitoring_term'] ?? null)
    ? trim($_GET['monitoring_term'])
    : ($defaultMonitoringTermId === null ? 'NONE' : (string)$defaultMonitoringTermId);
if (
    $monitoringTermFilter === 'ALL'
    || ($monitoringTermFilter === 'NONE' && $defaultMonitoringTermId !== null)
    || ($monitoringTermFilter !== 'NONE'
        && !in_array((int)$monitoringTermFilter, array_map(static fn(array $term): int => (int)$term['term_id'], $terms), true))
) {
    $monitoringTermFilter = $defaultMonitoringTermId === null ? 'NONE' : (string)$defaultMonitoringTermId;
} elseif ($monitoringTermFilter !== 'NONE') {
    $monitoringTermFilter = (string)(int)$monitoringTermFilter;
}
$selectedMonitoringTerm = null;
foreach ($terms as $term) {
    if ((string)(int)$term['term_id'] === $monitoringTermFilter) {
        $selectedMonitoringTerm = $term;
        break;
    }
}
$termGrantees = $selectedMonitoringTerm === null
    ? []
    : array_values(array_filter(
        $grantees,
        static fn(array $grantee): bool => (int)$grantee['term_id'] === (int)$selectedMonitoringTerm['term_id']
    ));
$visibleApplications = array_values(array_filter($applications, static function (array $application) use ($search, $programFilter): bool {
    if ($application['grantee_id'] !== null) {
        return false;
    }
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
$visibleGranteeAccounts = array_values(array_filter($termGrantees, static function (array $grantee) use ($search, $programFilter): bool {
    if ($programFilter !== 'ALL' && $grantee['code'] !== $programFilter) {
        return false;
    }
    if ($search === '') {
        return true;
    }
    $searchable = $grantee['first_name'] . ' ' . $grantee['last_name'] . ' '
        . $grantee['student_no'] . ' ' . $grantee['gmail'] . ' ' . $grantee['code'];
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
    'grantees' => ['Grantee Management', 'medal'],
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
    <link rel="stylesheet" href="../assets/style.css?v=52">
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
                                <?php if ($checklistStatus === 'Pending' && empty($application['grantee_id'])): ?>
                                    <?php $rejectFormId = 'reject-application-form-' . (int)$application['application_id']; ?>
                                    <form method="post" class="workspace-rejection-reason-form" id="<?= e($rejectFormId) ?>" data-confirm-reject>
                                        <?= $csrfField ?><input type="hidden" name="return_view" value="checklist"><input type="hidden" name="return_application_id" value="<?= (int)$application['application_id'] ?>"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_app_status" value="<?= e($checklistAppStatus) ?>"><input type="hidden" name="action" value="reject_application"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">
                                        <label for="<?= e($rejectFormId) ?>-reason">Reason for rejection *</label>
                                        <textarea id="<?= e($rejectFormId) ?>-reason" name="rejection_reason" rows="3" maxlength="1000" placeholder="Explain why this application is being rejected." required></textarea>
                                    </form>
                                <?php endif; ?>
                                <div class="workspace-checklist-footer-actions">
                                    <?php if ($missingCount > 0): ?>
                                        <form method="post" data-checklist-notify>
                                            <?= $csrfField ?><input type="hidden" name="return_view" value="checklist"><input type="hidden" name="return_application_id" value="<?= (int)$application['application_id'] ?>"><input type="hidden" name="return_program" value="<?= e($programFilter) ?>"><input type="hidden" name="return_q" value="<?= e($search) ?>"><input type="hidden" name="return_app_status" value="<?= e($checklistAppStatus) ?>"><input type="hidden" name="action" value="notify_applicant"><input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">
                                            <button class="workspace-button notify small" type="submit">Notify Incomplete Requirements</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($checklistStatus === 'Pending' && empty($application['grantee_id'])): ?>
                                        <button class="workspace-button danger small" type="submit" form="<?= e($rejectFormId) ?>">Reject Application</button>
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
                <div class="workspace-page-heading"><div><h1>Grantee Management</h1><p>Only students approved for the selected term appear here. Students must reapply for each term.</p></div></div>
                <section class="workspace-panel workspace-grantee-panel">
                    <div class="workspace-grantee-toolbar">
                        <nav class="workspace-program-filters" aria-label="Filter grantees by scholarship program">
                            <a class="<?= $programFilter === 'ALL' ? 'active' : '' ?>" href="dashboard.php?view=grantees&amp;program=ALL&amp;monitoring_term=<?= e(rawurlencode($monitoringTermFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>">All Programs</a>
                            <?php foreach ($programCodes as $code): ?>
                                <a class="<?= $programFilter === $code ? 'active' : '' ?>" href="dashboard.php?view=grantees&amp;program=<?= e(rawurlencode($code)) ?>&amp;monitoring_term=<?= e(rawurlencode($monitoringTermFilter)) ?>&amp;q=<?= e(rawurlencode($search)) ?>"><?= e($code) ?></a>
                            <?php endforeach; ?>
                        </nav>
                        <form method="get" class="workspace-search-form workspace-grantee-search">
                            <input type="hidden" name="view" value="grantees">
                            <input type="hidden" name="program" value="<?= e($programFilter) ?>">
                            <select name="monitoring_term" aria-label="Select academic term" class="workspace-monitoring-term" <?= $terms ? '' : 'disabled' ?>>
                                <?php if (!$terms): ?>
                                    <option value="NONE">No academic terms</option>
                                <?php else: ?>
                                    <?php foreach ($terms as $term): ?>
                                        <option value="<?= (int)$term['term_id'] ?>" <?= (string)(int)$term['term_id'] === $monitoringTermFilter ? 'selected' : '' ?>><?= e($term['school_year'] . ' · ' . $term['semester']) ?></option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search student name or no.">
                            <button class="workspace-button secondary" type="submit">Search</button>
                        </form>
                    </div>
                    <?php if (!$selectedMonitoringTerm): ?>
                        <p class="workspace-empty">No academic term is configured. Add a term before managing grantees.</p>
                    <?php elseif (!$termGrantees): ?>
                        <p class="workspace-empty">No approved grantees have applied for this term. Students must reapply and be approved for each term.</p>
                    <?php elseif (!$visibleGranteeAccounts): ?>
                        <p class="workspace-empty">No grantees match this program or search.</p>
                    <?php else: ?>
                        <form method="post" class="workspace-grantee-delete-form">
                            <?= $csrfField ?>
                            <input type="hidden" name="return_view" value="grantees">
                            <input type="hidden" name="return_program" value="<?= e($programFilter) ?>">
                            <input type="hidden" name="return_q" value="<?= e($search) ?>">
                            <input type="hidden" name="return_term" value="<?= e($monitoringTermFilter) ?>">
                            <input type="hidden" name="action" value="delete_grantees">
                            <div class="workspace-grantee-bulk-actions">
                                <span data-grantee-selection-count aria-live="polite">0 selected</span>
                                <button class="workspace-button danger small" type="submit" name="delete_selected" value="1" data-confirm="Delete the selected grantees, applications, documents, evaluation records, and approval announcements? Student accounts and enrollment records will remain. This cannot be undone.">Delete Selected</button>
                            </div>
                            <div class="workspace-table-wrap">
                                <table class="workspace-table grantee-accounts-table">
                                    <thead>
                                        <tr>
                                            <th>
                                                <label class="workspace-grantee-select-label">
                                                    <input type="checkbox" data-select-all-grantees aria-label="Select all visible grantees">
                                                    <span>Select</span>
                                                </label>
                                            </th>
                                            <th>Student</th><th>Course</th><th>Year</th><th>Program</th><th>Physical Docs</th><th>Standing</th><th>Delete</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($visibleGranteeAccounts as $grantee): ?>
                                            <?php
                                                $canManageAccount = $grantee['application_status'] === 'Approved'
                                                    && (int)$grantee['document_total'] > 0
                                                    && (int)$grantee['document_total'] === (int)$grantee['document_submitted'];
                                            ?>
                                            <tr>
                                                <td class="workspace-grantee-select-cell"><input type="checkbox" name="grantee_ids[]" value="<?= (int)$grantee['grantee_id'] ?>" data-grantee-select aria-label="Select <?= e($grantee['first_name'] . ' ' . $grantee['last_name']) ?>"></td>
                                                <td><strong><?= e($grantee['last_name'] . ', ' . $grantee['first_name']) ?></strong><small><?= e($grantee['student_no'] . ' · ' . $grantee['gmail']) ?></small></td>
                                                <td><strong><?= e($grantee['degree_code']) ?></strong><small><?= e($grantee['degree_name']) ?></small></td>
                                                <td><?= e($grantee['year_level']) ?></td>
                                                <td><span class="workspace-program-code"><?= e($grantee['code']) ?></span></td>
                                                <td><span class="workspace-pill <?= $canManageAccount ? 'good' : 'warning' ?>"><?= (int)$grantee['document_submitted'] ?> / <?= (int)$grantee['document_total'] ?> Verified</span></td>
                                                <td><span class="workspace-pill grantee-standing-pill good">Active</span></td>
                                                <td>
                                                    <div class="workspace-grantee-actions">
                                                        <button class="workspace-button danger small" type="submit" name="delete_grantee_id" value="<?= (int)$grantee['grantee_id'] ?>" data-confirm="Delete <?= e($grantee['first_name'] . ' ' . $grantee['last_name']) ?>'s grantee record, application, documents, evaluation records, and approval announcement? The student account and enrollment will remain. This cannot be undone.">Delete</button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </form>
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

    document.querySelectorAll('.workspace-grantee-delete-form').forEach(form => {
        const checkboxes = Array.from(form.querySelectorAll('[data-grantee-select]'));
        const selectAll = form.querySelector('[data-select-all-grantees]');
        const selectionCount = form.querySelector('[data-grantee-selection-count]');
        const deleteSelectedButton = form.querySelector('[name="delete_selected"]');
        let lastSubmitter = null;

        const updateSelection = () => {
            const selectedCount = checkboxes.filter(checkbox => checkbox.checked).length;
            if (selectionCount) {
                selectionCount.textContent = `${selectedCount} selected`;
            }
            if (deleteSelectedButton) {
                deleteSelectedButton.disabled = selectedCount === 0;
            }
            if (selectAll) {
                selectAll.checked = checkboxes.length > 0 && selectedCount === checkboxes.length;
                selectAll.indeterminate = selectedCount > 0 && selectedCount < checkboxes.length;
            }
        };

        selectAll?.addEventListener('change', () => {
            checkboxes.forEach(checkbox => {
                checkbox.checked = selectAll.checked;
            });
            updateSelection();
        });
        checkboxes.forEach(checkbox => checkbox.addEventListener('change', updateSelection));
        form.querySelectorAll('button[type="submit"]').forEach(button => {
            button.addEventListener('click', () => {
                lastSubmitter = button;
            });
        });
        form.addEventListener('submit', event => {
            const submitter = event.submitter || lastSubmitter;
            if (submitter?.name === 'delete_selected' && checkboxes.every(checkbox => !checkbox.checked)) {
                event.preventDefault();
                window.alert('Select at least one grantee to delete.');
                return;
            }
            const selectedCount = checkboxes.filter(checkbox => checkbox.checked).length;
            const confirmation = submitter?.name === 'delete_selected'
                ? `Delete ${selectedCount} selected grantee${selectedCount === 1 ? '' : 's'}, applications, documents, evaluation records, and approval announcements? Student accounts and enrollment records will remain. This cannot be undone.`
                : (submitter?.dataset.confirm || 'Delete this grantee and its linked records? This cannot be undone.');
            if (!window.confirm(confirmation)) {
                event.preventDefault();
            }
            lastSubmitter = null;
        });
        updateSelection();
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
