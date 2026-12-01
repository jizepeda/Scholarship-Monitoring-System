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
