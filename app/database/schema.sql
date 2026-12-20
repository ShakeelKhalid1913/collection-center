-- Production Schema for Health LMS Pro (MariaDB / MySQL)

CREATE TABLE IF NOT EXISTS organizations (
    id            VARCHAR(64) PRIMARY KEY,
    name          VARCHAR(255) NOT NULL,
    phone         VARCHAR(64) NULL,
    email         VARCHAR(255) NULL,
    address       TEXT NULL,
    is_active     TINYINT(1) DEFAULT 1,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    code            VARCHAR(32) NOT NULL,
    name            VARCHAR(255) NOT NULL,
    branch_type     ENUM('main_lab','collection_center','imaging') NOT NULL,
    address         TEXT,
    phone           VARCHAR(64),
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    branch_id       VARCHAR(64) NULL,
    email           VARCHAR(255) NOT NULL UNIQUE,
    password_hash   VARCHAR(255) NOT NULL,
    password_plain  VARCHAR(255) NULL,
    name            VARCHAR(255) NOT NULL,
    role            VARCHAR(64) NOT NULL,
    portal          ENUM('main_lab','collection_center','imaging','admin') NOT NULL,
    permissions     TEXT NULL,
    is_super_admin  TINYINT(1) DEFAULT 0,
    is_active       TINYINT(1) DEFAULT 1,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS patients (
    id              INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    patient_no      VARCHAR(32) NOT NULL,
    title           VARCHAR(16),
    full_name       VARCHAR(255) NOT NULL,
    relation        VARCHAR(64),
    relation_of     VARCHAR(255),
    phone           VARCHAR(32),
    phone_alt       VARCHAR(32),
    email           VARCHAR(255),
    cnic            VARCHAR(32),
    blood_group     VARCHAR(16),
    dob             DATE NULL,
    age             SMALLINT,
    gender          VARCHAR(16),
    address         TEXT,
    city            VARCHAR(64),
    referring_doctor VARCHAR(255),
    emergency_name  VARCHAR(255),
    emergency_phone VARCHAR(32),
    photo_path      VARCHAR(512),
    internal_notes  TEXT,
    patient_type    VARCHAR(32),
    panel_code      VARCHAR(64),
    branch          VARCHAR(32) DEFAULT 'CC-01',
    created_by      VARCHAR(64),
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_patients_phone (phone),
    INDEX idx_patients_cnic (cnic),
    INDEX idx_patients_no (patient_no),
    UNIQUE KEY uq_org_patient_no (organization_id, patient_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS doctors (
    id                 INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organization_id    VARCHAR(64) NOT NULL,
    name               VARCHAR(255) NOT NULL,
    specialty          VARCHAR(128) NULL,
    phone              VARCHAR(64) NULL,
    opd_fee            DECIMAL(12,2) NOT NULL DEFAULT 0,
    commission_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
    is_active          TINYINT(1) NOT NULL DEFAULT 1,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_doctors_org (organization_id),
    UNIQUE KEY uq_org_doctor_name (organization_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tests (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    code            VARCHAR(32) NOT NULL,
    name            VARCHAR(255) NOT NULL,
    category        VARCHAR(64),
    price           DECIMAL(12,2) NOT NULL,
    b2b_price       DECIMAL(12,2) NULL,
    sample_type     VARCHAR(64),
    unit            VARCHAR(32),
    normal_range    VARCHAR(64),
    normal_value    VARCHAR(128) NULL,
    reference_value VARCHAR(128) NULL,
    methodology     TEXT NULL,
    result_type     VARCHAR(32),
    result_options  TEXT NULL,
    report_template VARCHAR(64),
    show_graph      TINYINT(1) NOT NULL DEFAULT 0,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tests_code (code),
    INDEX idx_tests_category (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS test_parameters (
    id              VARCHAR(64) PRIMARY KEY,
    test_id         VARCHAR(64) NOT NULL,
    section         VARCHAR(128) NULL,
    name            VARCHAR(255) NOT NULL,
    unit            VARCHAR(32),
    normal_value    VARCHAR(128),
    reference_range VARCHAR(128),
    sub_table       TEXT NULL,
    result_note     TEXT NULL,
    sort_order      INT DEFAULT 0,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (test_id) REFERENCES tests(id) ON DELETE CASCADE,
    INDEX idx_test_params_test (test_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_signatories (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    slot_number     INT NOT NULL DEFAULT 1,
    name            VARCHAR(255) NOT NULL,
    qualifications  TEXT,
    designation     VARCHAR(255),
    is_active       TINYINT(1) DEFAULT 1,
    sort_order      INT DEFAULT 0,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_signatories_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS packages (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    code            VARCHAR(32) NOT NULL,
    name            VARCHAR(255) NOT NULL,
    tests_included  TEXT NOT NULL,
    price           DECIMAL(12,2) NOT NULL,
    regular_price   DECIMAL(12,2) NOT NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_entries (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    branch_id       VARCHAR(64) NULL,
    lab_no          VARCHAR(32) NOT NULL UNIQUE,
    patient_id      VARCHAR(64) NOT NULL,
    patient_name    VARCHAR(255) NOT NULL,
    tests           TEXT NOT NULL,
    doctor          VARCHAR(255) NULL,
    route           VARCHAR(255) NULL,
    priority        VARCHAR(32) DEFAULT 'Normal',
    status          VARCHAR(32) NOT NULL DEFAULT 'pending',
    sample_status   VARCHAR(32) DEFAULT 'pending',
    amount          DECIMAL(12,2) NOT NULL,
    paid            DECIMAL(12,2) DEFAULT 0,
    discount        DECIMAL(12,2) DEFAULT 0,
    is_b2b          TINYINT(1) DEFAULT 0,
    b2b_client_id   VARCHAR(64) NULL,
    b2b_client_name VARCHAR(255) NULL,
    modality        VARCHAR(64) DEFAULT 'Laboratory',
    transit_status  VARCHAR(64) DEFAULT 'collected',
    transit_updated_at TIMESTAMP NULL,
    barcode         VARCHAR(64) NULL,
    branch          VARCHAR(32) DEFAULT 'CC-01',
    clinical_notes  TEXT,
    created_by      VARCHAR(64),
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_lab_no (lab_no),
    INDEX idx_patient_id (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_entry_tests (
    lab_entry_id VARCHAR(64) NOT NULL,
    test_id      VARCHAR(64) NOT NULL,
    price        DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (lab_entry_id, test_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS samples (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    lab_no          VARCHAR(32) NOT NULL,
    patient         VARCHAR(255) NOT NULL,
    sample          VARCHAR(64) NOT NULL,
    status          VARCHAR(32) NOT NULL DEFAULT 'received',
    received_at     VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_samples_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS results (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    lab_no          VARCHAR(32) NOT NULL,
    patient         VARCHAR(255) NOT NULL,
    test            VARCHAR(255) NOT NULL,
    due             VARCHAR(64) DEFAULT 'Today',
    section         VARCHAR(128) NULL,
    parameter       VARCHAR(128) NULL,
    value           VARCHAR(64) NULL,
    unit            VARCHAR(32) NULL,
    reference_range VARCHAR(128) NULL,
    sub_table       TEXT NULL,
    result_note     TEXT NULL,
    flag            VARCHAR(16) NULL,
    sort_order      INT DEFAULT 0,
    print_page      INT NOT NULL DEFAULT 1,
    is_visible      TINYINT(1) NOT NULL DEFAULT 1,
    verified_at     DATETIME NULL,
    verified_by     VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_results_org (organization_id),
    INDEX idx_results_lab (lab_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS imaging_scans (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    scan_no         VARCHAR(32) NOT NULL UNIQUE,
    lab_no          VARCHAR(64) NULL,
    branch_id       VARCHAR(64) NULL,
    patient         VARCHAR(255) NOT NULL,
    patient_id      VARCHAR(64) NULL,
    modality        VARCHAR(64) NOT NULL,
    study           VARCHAR(255) NOT NULL,
    status          VARCHAR(32) NOT NULL DEFAULT 'pending',
    scan_date       DATE NOT NULL,
    radiologist     VARCHAR(255) NULL,
    doctor          VARCHAR(255) NULL,
    clinical_notes  TEXT NULL,
    findings        TEXT NULL,
    impression      TEXT NULL,
    amount          DECIMAL(12,2) DEFAULT 0,
    paid            DECIMAL(12,2) DEFAULT 0,
    discount        DECIMAL(12,2) DEFAULT 0,
    is_b2b          TINYINT(1) DEFAULT 0,
    b2b_client_name VARCHAR(255) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_imaging_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_settings (
    organization_id VARCHAR(64) PRIMARY KEY,
    lab_name        VARCHAR(255),
    address         TEXT,
    phone           VARCHAR(64),
    email           VARCHAR(255),
    header_text     TEXT,
    footer_text     TEXT,
    logo_text       VARCHAR(32),
    bill_header_text TEXT,
    bill_footer_text TEXT,
    header_image_position VARCHAR(32) NOT NULL DEFAULT 'left',
    header_image     LONGBLOB NULL,
    header_image_mime VARCHAR(64) NULL,
    header_image_ver INT NOT NULL DEFAULT 0,
    header_layout_json TEXT NULL,
    footer_image     LONGBLOB NULL,
    footer_image_mime VARCHAR(64) NULL,
    footer_image_ver INT NOT NULL DEFAULT 0,
    footer_layout_json TEXT NULL,
    report_font      VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic',
    bill_font        VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic',
    graph_font       VARCHAR(64) NOT NULL DEFAULT 'arial',
    graph_font_size  VARCHAR(32) NOT NULL DEFAULT 'normal'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_centers (
    id              VARCHAR(64) PRIMARY KEY,
    name            VARCHAR(255) NOT NULL,
    code            VARCHAR(32) NOT NULL UNIQUE,
    patients_today  INT DEFAULT 0,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waste_records (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    title           VARCHAR(255) NOT NULL,
    notes           TEXT,
    record_date     DATE NOT NULL,
    mou_image       LONGBLOB NULL,
    mou_image_mime  VARCHAR(64) NULL,
    slip_image      LONGBLOB NULL,
    slip_image_mime VARCHAR(64) NULL,
    created_by      VARCHAR(128) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_waste_org_date (organization_id, record_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS doctor_shares (
    id                  VARCHAR(64) PRIMARY KEY,
    organization_id     VARCHAR(64) NOT NULL,
    doctor_name         VARCHAR(255) NOT NULL,
    commission_percent  DECIMAL(5,2) NOT NULL DEFAULT 0,
    notes               TEXT,
    is_active           TINYINT(1) DEFAULT 1,
    created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_doctor_shares_org (organization_id),
    UNIQUE KEY uq_doctor_share_org_name (organization_id, doctor_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL,
    user_id         VARCHAR(64) NULL,
    user_name       VARCHAR(255) NULL,
    portal          VARCHAR(64) NULL,
    action          VARCHAR(64) NOT NULL,
    entity_type     VARCHAR(64) NOT NULL,
    entity_id       VARCHAR(64) NULL,
    details         TEXT NULL,
    ip_address      VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_org (organization_id),
    INDEX idx_audit_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    branch          VARCHAR(64) NOT NULL DEFAULT 'CC-01',
    title           VARCHAR(255) NOT NULL,
    category        VARCHAR(100) NOT NULL DEFAULT 'Other',
    amount          DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    payment_mode    VARCHAR(50) NOT NULL DEFAULT 'Cash',
    receipt_no      VARCHAR(100) NULL,
    notes           TEXT NULL,
    expense_date    DATE NOT NULL,
    created_by      VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_expenses_org_date (organization_id, expense_date),
    INDEX idx_expenses_branch (branch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_items (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    name            VARCHAR(255) NOT NULL,
    category        VARCHAR(100) NOT NULL DEFAULT 'Reagent',
    unit            VARCHAR(50) NOT NULL DEFAULT 'Tests',
    quantity        INT NOT NULL DEFAULT 0,
    min_level       INT NOT NULL DEFAULT 10,
    unit_price      DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    supplier        VARCHAR(255) NULL,
    expiry_date     DATE NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_inventory_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_returns (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    item_id         VARCHAR(64) NOT NULL,
    item_name       VARCHAR(255) NOT NULL,
    quantity        INT NOT NULL DEFAULT 1,
    reason          VARCHAR(255) NOT NULL,
    return_date     DATE NOT NULL,
    refund_amount   DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    supplier        VARCHAR(255) NULL,
    status          VARCHAR(50) NOT NULL DEFAULT 'Completed',
    created_by      VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_returns_org (organization_id),
    INDEX idx_returns_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_templates (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    title           VARCHAR(255) NOT NULL,
    department      VARCHAR(100) NOT NULL DEFAULT 'General',
    content         MEDIUMTEXT NOT NULL,
    is_private      TINYINT(1) NOT NULL DEFAULT 0,
    created_by      VARCHAR(64) NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_templates_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS due_payments (
    id              VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    lab_no          VARCHAR(64) NOT NULL,
    patient_id      VARCHAR(64) NOT NULL,
    patient_name    VARCHAR(255) NOT NULL,
    amount_paid     DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    previous_due    DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    remaining_due   DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    payment_mode    VARCHAR(50) NOT NULL DEFAULT 'Cash',
    receipt_no      VARCHAR(100) NULL,
    notes           TEXT NULL,
    collected_by    VARCHAR(64) NULL,
    payment_date    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_due_payments_org (organization_id),
    INDEX idx_due_payments_lab (lab_no),
    INDEX idx_due_payments_patient (patient_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS b2b_clients (
    id VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    name VARCHAR(255) NOT NULL,
    code VARCHAR(64) NOT NULL,
    contact_person VARCHAR(255) NULL,
    phone VARCHAR(64) NULL,
    email VARCHAR(255) NULL,
    address TEXT NULL,
    discount_percent DECIMAL(5,2) DEFAULT 25.00,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_b2b_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
    id VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    branch_id VARCHAR(64) NULL,
    emp_no VARCHAR(32) NOT NULL DEFAULT 'W-001',
    emp_code VARCHAR(32) NULL,
    full_name VARCHAR(255) NOT NULL,
    designation VARCHAR(128) NOT NULL,
    department VARCHAR(128) NOT NULL,
    phone VARCHAR(64) NULL,
    email VARCHAR(255) NULL,
    cnic VARCHAR(32) NULL,
    gender VARCHAR(16) NULL,
    blood_group VARCHAR(16) NULL,
    monthly_salary DECIMAL(12,2) DEFAULT 0,
    duty_shift VARCHAR(64) DEFAULT 'Morning (08:00 AM - 04:00 PM)',
    joining_date DATE NULL,
    photo_blob LONGBLOB NULL,
    photo_mime VARCHAR(64) NULL,
    has_photo TINYINT(1) DEFAULT 0,
    degree_blob LONGBLOB NULL,
    degree_mime VARCHAR(64) NULL,
    degree_title VARCHAR(255) NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_emp_org (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employee_attendance (
    id VARCHAR(64) PRIMARY KEY,
    organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001',
    employee_id VARCHAR(64) NOT NULL,
    att_date DATE NOT NULL,
    check_in_time TIME NULL,
    check_out_time TIME NULL,
    in_photo_blob LONGBLOB NULL,
    in_photo_mime VARCHAR(64) NULL,
    out_photo_blob LONGBLOB NULL,
    out_photo_mime VARCHAR(64) NULL,
    total_hours VARCHAR(32) NULL,
    status ENUM('present','absent','late','half_day','leave') DEFAULT 'present',
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_att_org_date (organization_id, att_date),
    INDEX idx_att_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

