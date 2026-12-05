UPDATE grantee AS g
JOIN grantee_status AS old_status
    ON old_status.grantee_status_id = g.grantee_status_id
JOIN grantee_status AS inactive_status
    ON inactive_status.status_name = 'Inactive'
SET g.grantee_status_id = inactive_status.grantee_status_id
WHERE old_status.status_name = 'On Leave';

DELETE FROM grantee_status WHERE status_name = 'On Leave';

UPDATE enrollment AS e
JOIN enrollment_status AS old_status
    ON old_status.enrollment_status_id = e.enrollment_status_id
JOIN enrollment_status AS not_enrolled_status
    ON not_enrolled_status.status_name = 'Not Enrolled'
SET e.enrollment_status_id = not_enrolled_status.enrollment_status_id
WHERE old_status.status_name = 'On Leave';

DELETE FROM enrollment_status WHERE status_name = 'On Leave';

UPDATE monitoring_record AS m
JOIN removal_reason AS old_reason
    ON old_reason.removal_reason_id = m.removal_reason_id
JOIN removal_reason AS current_reason
    ON current_reason.reason_description = 'Stopped attending classes'
SET m.removal_reason_id = current_reason.removal_reason_id
WHERE old_reason.reason_description = 'Stopped attending without LOA';

UPDATE removal_reason AS old_reason
LEFT JOIN removal_reason AS current_reason
    ON current_reason.reason_description = 'Stopped attending classes'
SET old_reason.reason_description = 'Stopped attending classes'
WHERE old_reason.reason_description = 'Stopped attending without LOA'
  AND current_reason.removal_reason_id IS NULL;

DELETE FROM removal_reason
WHERE reason_description = 'Stopped attending without LOA';

UPDATE student
SET account_status = CASE
    WHEN password_hash IS NULL OR password_hash = '' THEN 'pending'
    ELSE 'approved'
END
WHERE account_status = 'disabled';

ALTER TABLE student
    MODIFY account_status ENUM('pending', 'approved', 'rejected')
    NOT NULL DEFAULT 'pending';

DROP TABLE IF EXISTS leave_of_absence;
