-- Run once on existing installations after selecting scholarship_system_v4.
ALTER TABLE student
    MODIFY account_status ENUM('pending', 'approved', 'rejected', 'disabled')
    NOT NULL DEFAULT 'pending';
