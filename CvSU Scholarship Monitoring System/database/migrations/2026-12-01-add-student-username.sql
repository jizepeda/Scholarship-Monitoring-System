-- Run once on existing installations after selecting scholarship_system_v4.
ALTER TABLE student
    ADD COLUMN username VARCHAR(120) NULL UNIQUE AFTER student_no;

-- Existing accounts keep their student number as the username.
UPDATE student SET username=student_no WHERE username IS NULL;
