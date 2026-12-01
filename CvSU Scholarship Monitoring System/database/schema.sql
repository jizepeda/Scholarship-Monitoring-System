CREATE DATABASE IF NOT EXISTS scholarship_system_v4
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE scholarship_system_v4;

CREATE TABLE IF NOT EXISTS degree_program (
    degree_program_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    program_name VARCHAR(150) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS year_level (
    year_level_id INT AUTO_INCREMENT PRIMARY KEY,
    year_level VARCHAR(30) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS enrollment_status (
    enrollment_status_id INT AUTO_INCREMENT PRIMARY KEY,
    status_name VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS application_status (
    application_status_id INT AUTO_INCREMENT PRIMARY KEY,
    status_name VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS coordinator (
    coordinator_id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    position VARCHAR(120),
    office VARCHAR(120),
    username VARCHAR(60) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL
);

CREATE TABLE IF NOT EXISTS student (
    student_id INT AUTO_INCREMENT PRIMARY KEY,
    student_no VARCHAR(20) NOT NULL UNIQUE,
    username VARCHAR(120) NULL UNIQUE,
    last_name VARCHAR(80) NOT NULL,
    first_name VARCHAR(80) NOT NULL,
    middle_name VARCHAR(80),
    sex ENUM('Male', 'Female', 'Other') NOT NULL,
    birth_date DATE NULL,
    address VARCHAR(255) NOT NULL,
    contact_no VARCHAR(20) NOT NULL UNIQUE,
    gmail VARCHAR(120) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    account_status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS student_password_reset (
    reset_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    selector CHAR(32) NOT NULL UNIQUE,
    code_hash VARCHAR(255) NOT NULL,
    requested_ip VARCHAR(45) NOT NULL,
    attempt_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    INDEX idx_student_password_reset_student_created (student_id, created_at),
    INDEX idx_student_password_reset_ip_created (requested_ip, created_at),
    FOREIGN KEY (student_id) REFERENCES student(student_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS academic_term (
    term_id INT AUTO_INCREMENT PRIMARY KEY,
    school_year VARCHAR(20) NOT NULL,
    semester VARCHAR(20) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE (school_year, semester)
);

CREATE TABLE IF NOT EXISTS scholarship_program (
    scholarship_program_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    program_name VARCHAR(150) NOT NULL,
    implementing_body VARCHAR(150),
    min_gwa DECIMAL(4,2) NULL,
    is_open TINYINT(1) NOT NULL DEFAULT 0,
    start_date DATE NULL,
    end_date DATE NULL,
    slots_label VARCHAR(150),
    retention_rule TEXT,
    required_docs_text TEXT,
    physical_docs_text TEXT,
    important_rules_text TEXT
);

CREATE TABLE IF NOT EXISTS enrollment (
    enrollment_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    term_id INT NOT NULL,
    degree_program_id INT NOT NULL,
    enrollment_status_id INT NOT NULL,
    year_level_id INT NOT NULL,
    gwa DECIMAL(4,2) NULL,
    units_enrolled INT NULL,
    cor_submitted TINYINT(1) NOT NULL DEFAULT 0,
    registrar_remarks VARCHAR(255),
    UNIQUE (student_id, term_id),
    FOREIGN KEY (student_id) REFERENCES student(student_id),
    FOREIGN KEY (term_id) REFERENCES academic_term(term_id),
    FOREIGN KEY (degree_program_id) REFERENCES degree_program(degree_program_id),
    FOREIGN KEY (enrollment_status_id) REFERENCES enrollment_status(enrollment_status_id),
    FOREIGN KEY (year_level_id) REFERENCES year_level(year_level_id)
);

CREATE TABLE IF NOT EXISTS application (
    application_id INT AUTO_INCREMENT PRIMARY KEY,
    enrollment_id INT NOT NULL,
    scholarship_program_id INT NOT NULL,
    application_status_id INT NOT NULL,
    coordinator_id INT NULL,
    family_income DECIMAL(12,2) NULL,
    office_notified TINYINT(1) NOT NULL DEFAULT 0,
    applied_date DATE NOT NULL,
    UNIQUE (enrollment_id, scholarship_program_id),
    FOREIGN KEY (enrollment_id) REFERENCES enrollment(enrollment_id),
    FOREIGN KEY (scholarship_program_id) REFERENCES scholarship_program(scholarship_program_id),
    FOREIGN KEY (application_status_id) REFERENCES application_status(application_status_id),
    FOREIGN KEY (coordinator_id) REFERENCES coordinator(coordinator_id)
);

CREATE TABLE IF NOT EXISTS announcement (
    announcement_id INT AUTO_INCREMENT PRIMARY KEY,
    coordinator_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    target_audience VARCHAR(100) NOT NULL DEFAULT 'All Scholars & Applicants',
    content TEXT NOT NULL,
    date_posted DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    recipient_student_id INT NULL,
    application_id INT NULL UNIQUE,
    FOREIGN KEY (coordinator_id) REFERENCES coordinator(coordinator_id),
    FOREIGN KEY (recipient_student_id) REFERENCES student(student_id),
    FOREIGN KEY (application_id) REFERENCES application(application_id)
);

CREATE TABLE IF NOT EXISTS grantee_status (
    grantee_status_id INT AUTO_INCREMENT PRIMARY KEY,
    status_name VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS grantee (
    grantee_id INT AUTO_INCREMENT PRIMARY KEY,
    application_id INT NOT NULL UNIQUE,
    grantee_status_id INT NOT NULL,
    FOREIGN KEY (application_id) REFERENCES application(application_id),
    FOREIGN KEY (grantee_status_id) REFERENCES grantee_status(grantee_status_id)
);

CREATE TABLE IF NOT EXISTS compliance_status (
    compliance_status_id INT AUTO_INCREMENT PRIMARY KEY,
    compliance_status VARCHAR(50) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS removal_reason (
    removal_reason_id INT AUTO_INCREMENT PRIMARY KEY,
    reason_description VARCHAR(255) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS application_document (
    app_doc_id INT AUTO_INCREMENT PRIMARY KEY,
    application_id INT NOT NULL,
    requirement_name VARCHAR(255) NOT NULL,
    document_path VARCHAR(255) NULL,
    submission_status ENUM('Submitted', 'Missing') NOT NULL DEFAULT 'Missing',
    remark VARCHAR(255),
    FOREIGN KEY (application_id) REFERENCES application(application_id)
);

CREATE TABLE IF NOT EXISTS monitoring_record (
    monitoring_id INT AUTO_INCREMENT PRIMARY KEY,
    grantee_id INT NOT NULL,
    term_id INT NOT NULL,
    enrollment_id INT NULL,
    gwa DECIMAL(4,2) NULL,
    compliance_status_id INT NOT NULL,
    removal_reason_id INT NULL,
    is_attending TINYINT(1) NOT NULL DEFAULT 1,
    custom_remark VARCHAR(255),
    FOREIGN KEY (grantee_id) REFERENCES grantee(grantee_id),
    FOREIGN KEY (term_id) REFERENCES academic_term(term_id),
    FOREIGN KEY (enrollment_id) REFERENCES enrollment(enrollment_id),
    FOREIGN KEY (compliance_status_id) REFERENCES compliance_status(compliance_status_id),
    FOREIGN KEY (removal_reason_id) REFERENCES removal_reason(removal_reason_id)
);

CREATE TABLE IF NOT EXISTS leave_of_absence (
    loa_id INT AUTO_INCREMENT PRIMARY KEY,
    grantee_id INT NOT NULL,
    term_id INT NOT NULL,
    date_filed DATE NOT NULL,
    reason_category VARCHAR(100) NOT NULL,
    reason TEXT NOT NULL,
    loa_status VARCHAR(80) NOT NULL DEFAULT 'Pending Physical Verification',
    FOREIGN KEY (grantee_id) REFERENCES grantee(grantee_id),
    FOREIGN KEY (term_id) REFERENCES academic_term(term_id)
);

INSERT IGNORE INTO year_level (year_level_id, year_level) VALUES
    (1, '1st Year'), (2, '2nd Year'), (3, '3rd Year'), (4, '4th Year');

INSERT IGNORE INTO enrollment_status (status_name) VALUES
    ('Enrolled'), ('Not Enrolled'), ('On Leave');

INSERT IGNORE INTO application_status (status_name) VALUES
    ('Pending'), ('Approved'), ('Rejected');

INSERT IGNORE INTO grantee_status (status_name) VALUES
    ('Active'), ('Inactive'), ('On Leave');

INSERT IGNORE INTO compliance_status (compliance_status) VALUES
    ('Compliant'), ('Non-Compliant'), ('For Review');

INSERT IGNORE INTO removal_reason (reason_description) VALUES
    ('Stopped attending without LOA'),
    ('Transferred to another school'),
    ('GWA below minimum'),
    ('Changed program'),
    ('Graduated or dropped out');

UPDATE degree_program SET code='BSCRIM' WHERE code='BSCrim';
UPDATE degree_program SET code='BSP' WHERE code='BSPsych';

INSERT IGNORE INTO degree_program (code, program_name) VALUES
    ('BSCS', 'Bachelor of Science in Computer Science'),
    ('BSIT', 'Bachelor of Science in Information Technology'),
    ('BSED', 'Bachelor of Secondary Education'),
    ('BSBA', 'Bachelor of Science in Business Administration'),
    ('BSHM', 'Bachelor of Science in Hospitality Management'),
    ('BSCRIM', 'Bachelor of Science in Criminology'),
    ('BSP', 'Bachelor of Science in Psychology');

INSERT IGNORE INTO academic_term (school_year, semester, is_active) VALUES
    ('2025-2026', '2nd Sem', 0),
    ('2026-2027', '1st Sem', 1);

INSERT IGNORE INTO scholarship_program
    (code, program_name, implementing_body, min_gwa, is_open, start_date, end_date,
     slots_label, retention_rule, required_docs_text, physical_docs_text, important_rules_text)
VALUES
    (
        'PSP',
        'Provincial Scholarship Program (PSP)',
        'Provincial Government of Cavite',
        NULL,
        1,
        '2026-09-01',
        '2026-10-15',
        'Open to Enrolled Cavite Residents',
        'Must remain enrolled at CvSU Bacoor City Campus and upload complete, legible digital copies of all required documents.',
        'Applicant''s Personal Letter addressed to the Provincial Governor\nCertificate of Registration (COR) — 1st Sem AY 2026–2027\nCertificate of Grades (COG) with Dry Seal or signed Grade 12 card\nOriginal Barangay Clearance / Indigency with scholarship purpose\nPhotocopy of School ID or Government ID with three specimen signatures',
        'Applicant''s Personal Letter addressed to the Provincial Governor\nCertificate of Registration (COR) — 1st Sem AY 2026–2027\nCertificate of Grades (COG) with Dry Seal or signed Grade 12 card\nOriginal Barangay Clearance / Indigency with scholarship purpose\nPhotocopy of School ID or Government ID with three specimen signatures',
        'Upload clear, complete digital copies of each required document.\nSubmit one application per student and review each file before submitting.\nUploaded digital copies are for backup only. Submit all required documents in person.'
    ),
    (
        'TES',
        'Tertiary Education Subsidy (TES)',
        'CHED / UniFAST',
        NULL,
        1,
        '2026-08-15',
        '2026-10-30',
        'UniFAST Priority 1 & 2 Slots',
        'Must remain enrolled and attending classes at CvSU Bacoor; no minimum GWA required.',
        'Certified True Copy (CTC) of COR on A4 bond paper\nLandbank account details\nColored back-to-back photocopy of School ID',
        'Certified True Copy (CTC) of COR on A4 bond paper\nLandbank account details\nColored back-to-back photocopy of School ID\nOrdinary long white folder with plastic fastener',
        'Students already receiving TES, TDP, DOST, or another StuFAP are not eligible.\nMust be currently enrolled at CvSU Bacoor City Campus.\nUploaded digital copies are for backup only. Submit all required documents in person.'
    ),
    (
        'TDP',
        'Tulong Dunong Program (TDP)',
        'CHED / Municipality',
        NULL,
        1,
        '2026-08-01',
        '2026-09-30',
        '50 Slots (1st District of Cavite)',
        'Must remain enrolled and attending classes; cannot receive TES, DOST, or another StuFAP.',
        'Accomplished TDP Application Form\nPhotocopy of valid ID with three specimen signatures\nOriginal or CTC Certificate of Registration\nCertificate of Barangay Indigency for scholarship',
        'Accomplished TDP Application Form\nPhotocopy of valid ID with three specimen signatures\nOriginal or CTC Certificate of Registration\nCertificate of Barangay Indigency for scholarship',
        'Limited to 50 slots on a first-come, first-served basis for 1st District of Cavite residents.\nMust not be a beneficiary of another government-funded StuFAP.\nUploaded digital copies are for backup only. Submit all required documents in person.'
    ),
    (
        'PLDT',
        'PLDT Gabay Guro Scholarship',
        'PLDT Foundation',
        2.00,
        1,
        '2026-08-10',
        '2026-10-05',
        '1st Year Education (BSED) Only',
        'Strictly for 1st-year BSED students; maintain GWA of 2.00 or better every semester.',
        'Certificate of Registration for 1st Year BSED\nCertified Copy of Grade 12 Report Card or latest COG\nPhotocopy of School ID with three specimen signatures',
        'Certificate of Registration for 1st Year BSED\nCertified Copy of Grade 12 Report Card or latest COG\nPhotocopy of School ID with three specimen signatures',
        'Open only to 1st Year Bachelor of Secondary Education (BSED) students.\nShifting course or GWA below 2.00 results in removal.\nUploaded digital copies are for backup only. Submit all required documents in person.'
    );

-- Create a coordinator with a password hash:
-- C:\xampp\php\php.exe -r "echo password_hash('ChooseYourOwnPassword123', PASSWORD_DEFAULT), PHP_EOL;"
-- Then insert the coordinator and generated hash using phpMyAdmin's SQL tab.
