-- ================================================================
--  PneumoScan Pro — MySQL Database Schema with RBAC
--  Database : pneumoscan_db
--  Engine   : MySQL 8.0+
--  Charset  : utf8mb4
--
--  Role Hierarchy:
--    admin        → full system access
--    radiologist  → all patients/scans/results, review AI, reports
--    doctor       → own patients/scans/results, prescribe treatments
--    nurse        → register patients, upload scans, view notifications
--
--  How to import:
--    mysql -u root -p < schema.sql
-- ================================================================

CREATE DATABASE IF NOT EXISTS pneumoscan_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE pneumoscan_db;

SET FOREIGN_KEY_CHECKS = 0;

-- ================================================================
--  TABLE 1: roles
--  Defines each user role in the system
-- ================================================================
DROP TABLE IF EXISTS roles;
CREATE TABLE roles (
    id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(50)   NOT NULL UNIQUE  COMMENT 'admin | radiologist | doctor | nurse',
    label       VARCHAR(80)   NOT NULL         COMMENT 'Human-readable label',
    description TEXT,
    is_active   TINYINT(1)    NOT NULL DEFAULT 1,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ================================================================
--  TABLE 2: permissions
--  Every possible action in the system
-- ================================================================
DROP TABLE IF EXISTS permissions;
CREATE TABLE permissions (
    id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(80)   NOT NULL UNIQUE  COMMENT 'e.g. view_all_patients',
    label       VARCHAR(120)  NOT NULL         COMMENT 'Human-readable label',
    module      VARCHAR(50)   NOT NULL         COMMENT 'Group: patients | scans | results | reports | referrals | treatments | users | analytics | system',
    description TEXT,
    created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_module (module)
);

-- ================================================================
--  TABLE 3: role_permissions
--  Maps which permissions each role has
-- ================================================================
DROP TABLE IF EXISTS role_permissions;
CREATE TABLE role_permissions (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    role_id       INT UNSIGNED  NOT NULL,
    permission_id INT UNSIGNED  NOT NULL,
    granted_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    granted_by    INT UNSIGNED            COMMENT 'Admin user who assigned this permission',
    FOREIGN KEY (role_id)       REFERENCES roles(id)       ON DELETE CASCADE,
    FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE,
    UNIQUE KEY uq_role_permission (role_id, permission_id)
);

-- ================================================================
--  TABLE 4: users
--  System users linked to a single role
-- ================================================================
DROP TABLE IF EXISTS users;
CREATE TABLE users (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(60)   NOT NULL UNIQUE,
    email         VARCHAR(180)  NOT NULL UNIQUE,
    password_hash VARCHAR(255)  NOT NULL          COMMENT 'bcrypt hash',
    full_name     VARCHAR(120)  NOT NULL,
    role_id       INT UNSIGNED  NOT NULL           COMMENT 'FK to roles table',
    department    VARCHAR(80)                      COMMENT 'e.g. Pulmonology, Radiology',
    phone         VARCHAR(30),
    is_active     TINYINT(1)    NOT NULL DEFAULT 1,
    last_login    DATETIME,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
                                         ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE RESTRICT,
    INDEX idx_role (role_id)
);

-- ================================================================
--  TABLE 5: user_permissions
--  Optional per-user permission overrides (grant or revoke)
--  Use this to give a doctor temporary radiologist access, etc.
-- ================================================================
DROP TABLE IF EXISTS user_permissions;
CREATE TABLE user_permissions (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED  NOT NULL,
    permission_id INT UNSIGNED  NOT NULL,
    is_granted    TINYINT(1)    NOT NULL DEFAULT 1  COMMENT '1 = granted, 0 = explicitly revoked',
    reason        VARCHAR(255)                       COMMENT 'Why this override was added',
    expires_at    DATETIME                           COMMENT 'NULL = permanent override',
    granted_by    INT UNSIGNED  NOT NULL             COMMENT 'Admin who set this override',
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)       REFERENCES users(id)       ON DELETE CASCADE,
    FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by)    REFERENCES users(id)       ON DELETE RESTRICT,
    UNIQUE KEY uq_user_permission (user_id, permission_id)
);

-- ================================================================
--  TABLE 6: user_sessions
--  Tracks active login sessions per user
-- ================================================================
DROP TABLE IF EXISTS user_sessions;
CREATE TABLE user_sessions (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    user_id       INT UNSIGNED  NOT NULL,
    session_token VARCHAR(255)  NOT NULL UNIQUE  COMMENT 'JWT or random secure token',
    ip_address    VARCHAR(45),
    user_agent    VARCHAR(300),
    last_active   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    expires_at    DATETIME      NOT NULL,
    is_revoked    TINYINT(1)    NOT NULL DEFAULT 0,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token   (session_token),
    INDEX idx_user    (user_id),
    INDEX idx_expires (expires_at)
);

-- ================================================================
--  TABLE 7: patients
--  Patient demographics and baseline clinical data
--  owner_id → the user (doctor/nurse) who registered the patient
-- ================================================================
DROP TABLE IF EXISTS patients;
CREATE TABLE patients (
    id                   INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    patient_uid          VARCHAR(24)   NOT NULL UNIQUE  COMMENT 'e.g. PNM-2026-A1B2C',
    first_name           VARCHAR(80)   NOT NULL,
    last_name            VARCHAR(80)   NOT NULL,
    date_of_birth        DATE,
    age                  TINYINT UNSIGNED,
    gender               ENUM('Male','Female','Other') NOT NULL,
    email                VARCHAR(180),
    phone                VARCHAR(30),
    national_id          VARCHAR(60),
    address              TEXT,
    baseline_spo2        DECIMAL(5,2)  COMMENT 'Resting oxygen saturation %',
    has_diabetes         TINYINT(1)    NOT NULL DEFAULT 0,
    has_hiv              TINYINT(1)    NOT NULL DEFAULT 0,
    is_smoker            TINYINT(1)    NOT NULL DEFAULT 0,
    is_immunocompromised TINYINT(1)    NOT NULL DEFAULT 0,
    -- Ownership: doctor/nurse who registered this patient
    owner_id             INT UNSIGNED  NOT NULL  COMMENT 'User who registered this patient',
    created_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
                                                ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_uid     (patient_uid),
    INDEX idx_name    (last_name, first_name),
    INDEX idx_owner   (owner_id),
    INDEX idx_created (created_at)
);

-- ================================================================
--  TABLE 8: scans
--  Chest X-ray uploads (Grad-CAM heatmap stored on ai_results.heatmap_path)
--  uploaded_by → tracks which user uploaded this scan
-- ================================================================
DROP TABLE IF EXISTS scans;
CREATE TABLE scans (
    id               INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
    scan_uid         VARCHAR(40)     NOT NULL UNIQUE  COMMENT 'UUID v4',
    patient_id       INT UNSIGNED    NOT NULL,
    uploaded_by      INT UNSIGNED    NOT NULL  COMMENT 'User who uploaded the scan',
    file_path        VARCHAR(500)    NOT NULL  COMMENT 'Local path or S3/MinIO object key',
    file_type        ENUM('jpeg','png','dicom') NOT NULL,
    file_size_kb     INT UNSIGNED,
    scan_date        DATE,
    body_part        VARCHAR(60)     DEFAULT 'Chest',
    view_position    ENUM('PA','AP','Lateral','Other') DEFAULT 'PA',
    -- Patient vitals at time of scan
    spo2             DECIMAL(5,2)    COMMENT 'SpO₂ % at scan time',
    respiratory_rate TINYINT UNSIGNED COMMENT 'Breaths per minute',
    temperature      DECIMAL(4,1)    COMMENT 'Body temperature in °C',
    heart_rate       SMALLINT UNSIGNED COMMENT 'Beats per minute',
    blood_pressure   VARCHAR(15)     COMMENT 'e.g. 120/80 mmHg',
    notes            TEXT,
    created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id)  REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by) REFERENCES users(id)    ON DELETE RESTRICT,
    INDEX idx_patient    (patient_id),
    INDEX idx_uploaded   (uploaded_by),
    INDEX idx_scan_date  (scan_date)
);

-- ================================================================
--  TABLE 9: ai_results
--  Pneumonia AI model output, including a Grad-CAM heatmap overlay
--  reviewed_by → only radiologist/doctor with review permission
-- ================================================================
DROP TABLE IF EXISTS ai_results;
CREATE TABLE ai_results (
    id                       INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    result_uid               VARCHAR(40)   NOT NULL UNIQUE,
    scan_id                  INT UNSIGNED  NOT NULL,
    patient_id               INT UNSIGNED  NOT NULL,
    model_version            VARCHAR(30)   DEFAULT 'PneumoScan-v1.0',
    -- Core AI prediction
    pneumonia_severity_score DECIMAL(5,4)  NOT NULL  COMMENT '0.0000 to 1.0000',
    confidence_level         DECIMAL(5,4)  NOT NULL  COMMENT '0.0000 to 1.0000',
    severity_level           ENUM('Mild','Moderate','Severe') NOT NULL,
    diagnosis                VARCHAR(120)  NOT NULL,
    -- Pneumonia classification
    pneumonia_type           ENUM('Bacterial','Viral','Atypical','None') DEFAULT 'None',
    pathogen_suspected       VARCHAR(120)  COMMENT 'e.g. S. pneumoniae, Influenza A',
    -- JSON structured output
    findings                 JSON          COMMENT 'Array of radiographic finding strings',
    next_steps               JSON          COMMENT 'Array of recommended clinical action strings',
    heatmap_path              VARCHAR(500)  COMMENT 'Grad-CAM overlay image path',
    analysis_time_ms         INT UNSIGNED  COMMENT 'AI inference time in milliseconds',
    -- Physician review (requires review_ai_results permission)
    reviewed_by              INT UNSIGNED,
    reviewed_at              DATETIME,
    doctor_notes             TEXT,
    doctor_agrees            TINYINT(1)    COMMENT '1 = agrees with AI, 0 = disagrees',
    created_at               DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (scan_id)     REFERENCES scans(id)    ON DELETE CASCADE,
    FOREIGN KEY (patient_id)  REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES users(id)    ON DELETE SET NULL,
    INDEX idx_scan     (scan_id),
    INDEX idx_patient  (patient_id),
    INDEX idx_severity (severity_level),
    INDEX idx_type     (pneumonia_type),
    INDEX idx_created  (created_at)
);

-- ================================================================
--  TABLE 10: reports
--  Generated PDF diagnostic reports
-- ================================================================
DROP TABLE IF EXISTS reports;
CREATE TABLE reports (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    report_uid    VARCHAR(40)   NOT NULL UNIQUE,
    scan_id       INT UNSIGNED  NOT NULL,
    patient_id    INT UNSIGNED  NOT NULL,
    ai_result_id  INT UNSIGNED,
    generated_by  INT UNSIGNED  NOT NULL  COMMENT 'User who generated the report',
    file_path     VARCHAR(500)  COMMENT 'PDF storage path or S3 key',
    doctor_notes  TEXT,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (scan_id)      REFERENCES scans(id)      ON DELETE CASCADE,
    FOREIGN KEY (patient_id)   REFERENCES patients(id)   ON DELETE CASCADE,
    FOREIGN KEY (ai_result_id) REFERENCES ai_results(id) ON DELETE SET NULL,
    FOREIGN KEY (generated_by) REFERENCES users(id)      ON DELETE RESTRICT,
    INDEX idx_generated_by (generated_by)
);

-- ================================================================
--  TABLE 11: referrals
--  Specialist or ICU referrals triggered by AI findings
-- ================================================================
DROP TABLE IF EXISTS referrals;
CREATE TABLE referrals (
    id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    patient_id    INT UNSIGNED  NOT NULL,
    ai_result_id  INT UNSIGNED,
    referred_by   INT UNSIGNED  NOT NULL  COMMENT 'User who created the referral',
    referred_to   VARCHAR(120)  COMMENT 'Specialist name, clinic, ward, or ICU',
    reason        TEXT,
    urgency       ENUM('Routine','Urgent','Emergency') DEFAULT 'Routine',
    status        ENUM('Pending','Accepted','Completed','Cancelled') DEFAULT 'Pending',
    referral_date DATE,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id)   REFERENCES patients(id)   ON DELETE CASCADE,
    FOREIGN KEY (ai_result_id) REFERENCES ai_results(id) ON DELETE SET NULL,
    FOREIGN KEY (referred_by)  REFERENCES users(id)      ON DELETE RESTRICT,
    INDEX idx_patient (patient_id),
    INDEX idx_status  (status)
);

-- ================================================================
--  TABLE 12: treatments
--  Prescribed treatment linked to each diagnosis
-- ================================================================
DROP TABLE IF EXISTS treatments;
CREATE TABLE treatments (
    id             INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    patient_id     INT UNSIGNED  NOT NULL,
    ai_result_id   INT UNSIGNED,
    prescribed_by  INT UNSIGNED  NOT NULL  COMMENT 'Doctor who prescribed',
    antibiotic     VARCHAR(120)  COMMENT 'Drug name and formulation',
    dosage         VARCHAR(80)   COMMENT 'e.g. 875mg twice daily',
    duration_days  TINYINT UNSIGNED,
    oxygen_therapy TINYINT(1)    NOT NULL DEFAULT 0,
    target_spo2    DECIMAL(4,1)  COMMENT 'Target SpO₂ % during oxygen therapy',
    admission_type ENUM('Outpatient','Ward','ICU','None') DEFAULT 'None',
    start_date     DATE,
    end_date       DATE,
    outcome        ENUM('Recovered','Ongoing','Deteriorated','Deceased','Unknown')
                                 DEFAULT 'Unknown',
    notes          TEXT,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id)    REFERENCES patients(id)   ON DELETE CASCADE,
    FOREIGN KEY (ai_result_id)  REFERENCES ai_results(id) ON DELETE SET NULL,
    FOREIGN KEY (prescribed_by) REFERENCES users(id)      ON DELETE RESTRICT,
    INDEX idx_patient (patient_id),
    INDEX idx_outcome (outcome)
);

-- ================================================================
--  TABLE 13: audit_log
--  Immutable activity trail for compliance and traceability
-- ================================================================
DROP TABLE IF EXISTS audit_log;
CREATE TABLE audit_log (
    id          BIGINT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED,
    action      VARCHAR(80)      NOT NULL  COMMENT 'e.g. PATIENT_CREATED, SCAN_UPLOADED, LOGIN_FAILED',
    entity_type VARCHAR(40)      NOT NULL  COMMENT 'e.g. patient, scan, ai_result, user',
    entity_id   VARCHAR(40),
    ip_address  VARCHAR(45),
    user_agent  VARCHAR(300),
    payload     JSON,
    created_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_action  (action),
    INDEX idx_user    (user_id),
    INDEX idx_entity  (entity_type, entity_id),
    INDEX idx_created (created_at)
);

-- ================================================================
--  TABLE 14: notifications
--  In-app alerts scoped to specific users by role
-- ================================================================
DROP TABLE IF EXISTS notifications;
CREATE TABLE notifications (
    id         INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED  NOT NULL  COMMENT 'Target user — scoped per role',
    title      VARCHAR(120)  NOT NULL,
    message    TEXT          NOT NULL,
    type       ENUM('alert','info','warning','success') DEFAULT 'info',
    is_read    TINYINT(1)    NOT NULL DEFAULT 0,
    link       VARCHAR(300),
    created_at DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_unread (user_id, is_read)
);

SET FOREIGN_KEY_CHECKS = 1;

-- ================================================================
--  SEED: roles
-- ================================================================
INSERT INTO roles (name, label, description) VALUES
('admin',
 'System Administrator',
 'Full access to all modules: users, patients, scans, results, reports, analytics, and system settings.'),

('radiologist',
 'Radiologist',
 'Access to all patients and scans. Can review and override AI results. Can generate reports and create referrals. Cannot manage users or system settings.'),

('doctor',
 'Doctor',
 'Access to own registered patients and their scans and results only. Can prescribe treatments, create referrals, and generate reports for own patients.'),

('nurse',
 'Nurse',
 'Can register patients and upload scans. Can view own uploaded scans and patient notifications. Cannot view AI results, reports, or analytics.');

-- ================================================================
--  SEED: permissions
--  Grouped by module
-- ================================================================
INSERT INTO permissions (name, label, module, description) VALUES

-- MODULE: users
('manage_users',          'Manage Users',              'users',      'Create, edit, deactivate, and delete system users'),
('view_all_users',        'View All Users',            'users',      'View the full list of system users and their roles'),
('assign_roles',          'Assign Roles',              'users',      'Change a user role or grant permission overrides'),
('view_audit_log',        'View Audit Log',            'users',      'Read the full system audit trail'),

-- MODULE: patients
('view_all_patients',     'View All Patients',         'patients',   'View any patient record regardless of who registered them'),
('view_own_patients',     'View Own Patients',         'patients',   'View only patients registered by this user'),
('create_patient',        'Register Patient',          'patients',   'Create a new patient record'),
('edit_patient',          'Edit Patient Record',       'patients',   'Update existing patient demographic or clinical data'),
('delete_patient',        'Delete Patient',            'patients',   'Permanently remove a patient and all linked records'),

-- MODULE: scans
('view_all_scans',        'View All Scans',            'scans',      'View any chest X-ray scan in the system'),
('view_own_scans',        'View Own Scans',            'scans',      'View only scans uploaded by this user'),
('upload_scan',           'Upload Scan',               'scans',      'Upload a new chest X-ray for AI analysis'),
('delete_scan',           'Delete Scan',               'scans',      'Remove a scan and its AI result from the system'),

-- MODULE: results (AI)
('view_all_results',      'View All AI Results',       'results',    'View AI analysis results for any patient'),
('view_own_results',      'View Own AI Results',       'results',    'View AI results only for own registered patients'),
('review_ai_results',     'Review & Override AI',      'results',    'Approve, annotate, or override AI diagnostic results'),

-- MODULE: reports
('generate_report',       'Generate Report',           'reports',    'Generate a PDF diagnostic report for a scan'),
('view_all_reports',      'View All Reports',          'reports',    'View generated reports for any patient'),
('view_own_reports',      'View Own Reports',          'reports',    'View reports only for own patients'),
('download_report',       'Download Report PDF',       'reports',    'Download a generated PDF report'),

-- MODULE: referrals
('view_all_referrals',    'View All Referrals',        'referrals',  'See all referrals across the system'),
('view_own_referrals',    'View Own Referrals',        'referrals',  'See referrals created by this user only'),
('create_referral',       'Create Referral',           'referrals',  'Refer a patient to a specialist, ward, or ICU'),
('update_referral',       'Update Referral Status',    'referrals',  'Accept, complete, or cancel a referral'),

-- MODULE: treatments
('view_all_treatments',   'View All Treatments',       'treatments', 'View treatment plans for any patient'),
('view_own_treatments',   'View Own Treatments',       'treatments', 'View treatments only for own patients'),
('prescribe_treatment',   'Prescribe Treatment',       'treatments', 'Create a treatment plan for a patient'),
('update_treatment',      'Update Treatment Outcome',  'treatments', 'Record outcome and update treatment status'),

-- MODULE: analytics
('view_analytics',        'View Analytics Dashboard',  'analytics',  'Access system-wide analytics, trends, and statistics'),

-- MODULE: system
('manage_system_settings','Manage System Settings',    'system',     'Configure AI model settings, thresholds, and system preferences'),
('manage_notifications',  'Manage Notifications',      'system',     'Send and manage in-app notifications to users');

-- ================================================================
--  SEED: role_permissions
--  Assign permissions to each role
-- ================================================================

-- ── ADMIN: full access to everything ─────────────────────────
INSERT INTO role_permissions (role_id, permission_id)
SELECT
    (SELECT id FROM roles WHERE name = 'admin'),
    id
FROM permissions;

-- ── RADIOLOGIST: all clinical access, no user management ─────
INSERT INTO role_permissions (role_id, permission_id)
SELECT
    (SELECT id FROM roles WHERE name = 'radiologist'),
    id
FROM permissions
WHERE name IN (
    'view_all_patients',
    'create_patient',
    'edit_patient',
    'view_all_scans',
    'upload_scan',
    'view_all_results',
    'review_ai_results',
    'generate_report',
    'view_all_reports',
    'download_report',
    'view_all_referrals',
    'create_referral',
    'update_referral',
    'view_all_treatments',
    'view_analytics'
);

-- ── DOCTOR: own patients only, prescribe, report, refer ──────
INSERT INTO role_permissions (role_id, permission_id)
SELECT
    (SELECT id FROM roles WHERE name = 'doctor'),
    id
FROM permissions
WHERE name IN (
    'view_own_patients',
    'create_patient',
    'edit_patient',
    'view_own_scans',
    'upload_scan',
    'view_own_results',
    'generate_report',
    'view_own_reports',
    'download_report',
    'view_own_referrals',
    'create_referral',
    'view_own_treatments',
    'prescribe_treatment',
    'update_treatment'
);

-- ── NURSE: register patients, upload scans, view own only ────
INSERT INTO role_permissions (role_id, permission_id)
SELECT
    (SELECT id FROM roles WHERE name = 'nurse'),
    id
FROM permissions
WHERE name IN (
    'create_patient',
    'view_own_patients',
    'upload_scan',
    'view_own_scans'
);

-- ================================================================
--  SEED: default admin user
--  Replace password_hash with a real bcrypt hash before going live
--  Generate with Python: python -c "import bcrypt; print(bcrypt.hashpw(b'your_password', bcrypt.gensalt()).decode())"
-- ================================================================
INSERT INTO users (username, email, password_hash, full_name, role_id, department, phone)
VALUES (
    'admin',
    'admin@pneumoscan.local',
    '$2b$12$REPLACE_WITH_REAL_BCRYPT_HASH',
    'Dr. System Administrator',
    (SELECT id FROM roles WHERE name = 'admin'),
    'IT & Administration',
    '+255700000001'
);

-- ================================================================
--  ANALYTICS VIEWS
-- ================================================================

CREATE OR REPLACE VIEW v_severity_summary AS
SELECT
    severity_level,
    pneumonia_type,
    COUNT(*)                                        AS total_cases,
    ROUND(AVG(confidence_level)         * 100, 1)  AS avg_confidence_pct,
    ROUND(AVG(pneumonia_severity_score) * 100, 1)  AS avg_severity_pct
FROM ai_results
GROUP BY severity_level, pneumonia_type;

CREATE OR REPLACE VIEW v_monthly_cases AS
SELECT
    DATE_FORMAT(created_at, '%Y-%m')               AS month,
    COUNT(*)                                        AS total_scans,
    SUM(severity_level = 'Severe')                  AS severe_count,
    SUM(severity_level = 'Moderate')                AS moderate_count,
    SUM(severity_level = 'Mild')                    AS mild_count,
    ROUND(AVG(confidence_level) * 100, 1)          AS avg_confidence_pct
FROM ai_results
GROUP BY DATE_FORMAT(created_at, '%Y-%m')
ORDER BY month DESC;

CREATE OR REPLACE VIEW v_pathogen_frequency AS
SELECT
    pathogen_suspected,
    COUNT(*)                                        AS cases,
    ROUND(AVG(pneumonia_severity_score) * 100, 1)  AS avg_severity_pct
FROM ai_results
WHERE pathogen_suspected IS NOT NULL
GROUP BY pathogen_suspected
ORDER BY cases DESC;

CREATE OR REPLACE VIEW v_patient_scan_summary AS
SELECT
    p.patient_uid,
    CONCAT(p.first_name, ' ', p.last_name)         AS full_name,
    p.age,
    p.gender,
    CONCAT(u.full_name, ' (', r.label, ')')        AS registered_by,
    COUNT(s.id)                                     AS total_scans,
    MAX(ai.severity_level)                          AS worst_severity,
    MAX(ai.created_at)                              AS last_scan_date
FROM patients p
LEFT JOIN scans      s  ON s.patient_id  = p.id
LEFT JOIN ai_results ai ON ai.scan_id    = s.id
LEFT JOIN users      u  ON u.id          = p.owner_id
LEFT JOIN roles      r  ON r.id          = u.role_id
GROUP BY p.id, p.patient_uid, p.first_name, p.last_name, p.age, p.gender, u.full_name, r.label;

-- View: which permissions each role has
CREATE OR REPLACE VIEW v_role_permissions AS
SELECT
    r.name                                          AS role_name,
    r.label                                         AS role_label,
    p.module,
    p.name                                          AS permission_name,
    p.label                                         AS permission_label
FROM role_permissions rp
JOIN roles       r ON r.id = rp.role_id
JOIN permissions p ON p.id = rp.permission_id
ORDER BY r.name, p.module, p.name;

-- View: effective permissions per user (role + overrides)
CREATE OR REPLACE VIEW v_user_effective_permissions AS
SELECT
    u.id                                            AS user_id,
    u.username,
    u.full_name,
    ro.name                                         AS role_name,
    p.module,
    p.name                                          AS permission_name,
    p.label                                         AS permission_label,
    'role'                                          AS source,
    NULL                                            AS expires_at
FROM users u
JOIN roles           ro ON ro.id = u.role_id
JOIN role_permissions rp ON rp.role_id = ro.id
JOIN permissions      p  ON p.id = rp.permission_id
WHERE u.is_active = 1

UNION ALL

-- Per-user overrides
SELECT
    u.id,
    u.username,
    u.full_name,
    ro.name,
    p.module,
    p.name,
    p.label,
    CASE WHEN up.is_granted = 1 THEN 'override_granted' ELSE 'override_revoked' END,
    up.expires_at
FROM users u
JOIN roles           ro ON ro.id = u.role_id
JOIN user_permissions up ON up.user_id = u.id
JOIN permissions      p  ON p.id = up.permission_id
WHERE u.is_active = 1
  AND (up.expires_at IS NULL OR up.expires_at > NOW());
