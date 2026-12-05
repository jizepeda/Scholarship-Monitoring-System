START TRANSACTION;

UPDATE grantee AS g
JOIN grantee_status AS inactive_status
    ON inactive_status.grantee_status_id = g.grantee_status_id
JOIN grantee_status AS active_status
    ON active_status.status_name = 'Active'
SET g.grantee_status_id = active_status.grantee_status_id
WHERE inactive_status.status_name = 'Inactive';

DELETE FROM grantee_status
WHERE status_name = 'Inactive';

COMMIT;
