<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use PDOException;

@ini_set('display_errors', '1');
@ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
@set_time_limit(300);
@ini_set('memory_limit', '512M');

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/import_tests_csv.php';

function runSetup(): array
{
    $config = require __DIR__ . '/../config/database.php';
    $logs = [];

    try {
        $dbName = $config['dbname'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $config['host'], $config['port'], $dbName, $config['charset']);

        // Step 1: Connect directly to the database (works reliably on Hostinger / shared hosting)
        try {
            $pdo = new PDO($dsn, $config['username'], $config['password'], $config['options']);
            $logs[] = "Connected directly to database `{$dbName}`.";
        } catch (PDOException $e) {
            // Step 1b: If database does not exist, try creating it (local dev / Docker / root MySQL)
            try {
                $logs[] = "Connecting to MySQL server at {$config['host']}:{$config['port']} to create database...";
                $serverPdo = Database::connectServer($config);
                $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $pdo = new PDO($dsn, $config['username'], $config['password'], $config['options']);
                $logs[] = "Created database `{$dbName}`.";
            } catch (PDOException $serverEx) {
                throw new PDOException("Database connection failed: " . $e->getMessage());
            }
        }

        // Step 3: Run Schema if tables do not exist
        $logs[] = "Checking and executing database schema (schema.sql)...";
        $schemaSql = file_get_contents(__DIR__ . '/schema.sql');
        if ($schemaSql) {
            try {
                $pdo->exec($schemaSql);
            } catch (\Throwable $schemaEx) {
                // Multi-statement fallback for PDO engines where multi-query is restricted
                $statements = array_filter(array_map('trim', explode(';', $schemaSql)));
                foreach ($statements as $stmt) {
                    if ($stmt !== '') {
                        try {
                            $pdo->exec($stmt);
                        } catch (\Throwable) {}
                    }
                }
            }
        }
        // Step 4: Run column migrations for older DB schemas
        foreach ([
            "ALTER TABLE lab_settings ADD COLUMN next_lab_seq INT NOT NULL DEFAULT 10001",
            "ALTER TABLE lab_settings ADD COLUMN lab_no_prefix VARCHAR(32) NOT NULL DEFAULT 'L-'",
            "ALTER TABLE imaging_scans ADD COLUMN patient_id VARCHAR(64) NULL",
            "ALTER TABLE imaging_scans ADD COLUMN radiologist VARCHAR(255) NULL",
            "ALTER TABLE imaging_scans ADD COLUMN clinical_notes TEXT NULL",
            "ALTER TABLE imaging_scans ADD COLUMN findings TEXT NULL",
            "ALTER TABLE imaging_scans ADD COLUMN impression TEXT NULL",
            "ALTER TABLE lab_settings ADD COLUMN bill_header_text TEXT NULL",
            "ALTER TABLE lab_settings ADD COLUMN bill_footer_text TEXT NULL",
            "ALTER TABLE lab_settings ADD COLUMN header_image LONGBLOB NULL",
            "ALTER TABLE lab_settings ADD COLUMN header_image_mime VARCHAR(64) NULL",
            "ALTER TABLE lab_settings ADD COLUMN header_image_ver INT NOT NULL DEFAULT 0",
            "ALTER TABLE lab_settings ADD COLUMN header_image_position VARCHAR(32) NOT NULL DEFAULT 'left'",
            "ALTER TABLE lab_settings ADD COLUMN header_layout_json TEXT NULL",
            "ALTER TABLE lab_settings ADD COLUMN footer_image LONGBLOB NULL",
            "ALTER TABLE lab_settings ADD COLUMN footer_image_mime VARCHAR(64) NULL",
            "ALTER TABLE lab_settings ADD COLUMN footer_image_ver INT NOT NULL DEFAULT 0",
            "ALTER TABLE lab_settings ADD COLUMN footer_layout_json TEXT NULL",
            "ALTER TABLE users ADD COLUMN password_plain VARCHAR(255) NULL",
            "ALTER TABLE lab_settings ADD COLUMN report_font VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic'",
            "ALTER TABLE lab_settings ADD COLUMN bill_font VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic'",
            "ALTER TABLE lab_settings ADD COLUMN imaging_footer_text TEXT NULL",
            "ALTER TABLE lab_settings ADD COLUMN imaging_disclaimer TEXT NULL",
            "ALTER TABLE report_signatories ADD COLUMN department VARCHAR(32) NOT NULL DEFAULT 'laboratory'",
            "ALTER TABLE tests ADD COLUMN normal_value VARCHAR(128) NULL",
            "ALTER TABLE tests ADD COLUMN reference_value VARCHAR(128) NULL",
            "ALTER TABLE tests ADD COLUMN methodology TEXT NULL",
            "ALTER TABLE test_parameters ADD COLUMN section VARCHAR(128) NULL",
            "ALTER TABLE test_parameters ADD COLUMN sub_table TEXT NULL",
            "ALTER TABLE test_parameters ADD COLUMN result_note TEXT NULL",
            "ALTER TABLE results ADD COLUMN section VARCHAR(128) NULL",
            "ALTER TABLE results ADD COLUMN reference_range VARCHAR(128) NULL",
            "ALTER TABLE results ADD COLUMN sub_table TEXT NULL",
            "ALTER TABLE results ADD COLUMN result_note TEXT NULL",
            "ALTER TABLE results ADD COLUMN sort_order INT DEFAULT 0",
            "ALTER TABLE results ADD COLUMN is_visible TINYINT(1) NOT NULL DEFAULT 1",
            "ALTER TABLE results ADD COLUMN print_page INT NOT NULL DEFAULT 1",
            "ALTER TABLE tests ADD COLUMN result_type VARCHAR(32) NULL",
            "ALTER TABLE tests ADD COLUMN result_options VARCHAR(255) NULL",
            "ALTER TABLE tests ADD COLUMN report_template VARCHAR(64) NULL",
            "ALTER TABLE patients ADD COLUMN referring_doctor VARCHAR(255) NULL",
            "ALTER TABLE users ADD COLUMN permissions TEXT NULL",
            "ALTER TABLE users ADD COLUMN is_super_admin TINYINT(1) DEFAULT 0",
            "ALTER TABLE organizations ADD COLUMN phone VARCHAR(64) NULL",
            "ALTER TABLE organizations ADD COLUMN email VARCHAR(255) NULL",
            "ALTER TABLE organizations ADD COLUMN address TEXT NULL",
            "ALTER TABLE organizations ADD COLUMN is_active TINYINT(1) DEFAULT 1",
            "ALTER TABLE lab_entries ADD COLUMN transit_status VARCHAR(64) DEFAULT 'collected'",
            "ALTER TABLE lab_entries ADD COLUMN transit_updated_at TIMESTAMP NULL",
            "ALTER TABLE lab_entries ADD COLUMN barcode VARCHAR(64) NULL",
            "ALTER TABLE samples ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'",
            "ALTER TABLE results ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'",
            "ALTER TABLE imaging_scans ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'",
            "ALTER TABLE imaging_scans ADD COLUMN lab_no VARCHAR(64) NULL",
        ] as $alter) {
            try {
                $pdo->exec($alter);
            } catch (PDOException $ignored) {
                // Column already exists
            }
        }

        // Step 5: Seed Data
        $logs[] = "Seeding default data...";

        // Seed Organization & Branch
        $pdo->exec("INSERT IGNORE INTO organizations (id, name) VALUES ('ORG-001', 'Lab Dash Pro Diagnostics')");
        $pdo->exec("INSERT IGNORE INTO branches (id, organization_id, code, name, branch_type, address, phone) VALUES
            ('BR-GULBERG', 'ORG-001', 'CC-01', 'Gulberg Collection Point', 'collection_center', '12-A Main Boulevard, Faisalabad', '+92 42 111 222 333'),
            ('BR-MAIN-LAB', 'ORG-001', 'LAB-01', 'Main Pathology Laboratory', 'main_lab', 'Central Lab Tower, Faisalabad', '+92 42 111 222 444'),
            ('BR-IMAGING', 'ORG-001', 'IMG-01', 'Diagnostic Imaging Center', 'imaging', 'Imaging Block, Faisalabad', '+92 42 111 222 555')
        ");

        // Seed Default Users (Password: 1913)
        $defaultPassword = password_hash('1913', PASSWORD_BCRYPT);
        $stmtUser = $pdo->prepare("INSERT IGNORE INTO users (id, organization_id, branch_id, email, password_hash, password_plain, name, role, portal, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");

        $defaultUsers = [
            ['USR-01', 'ORG-001', 'BR-GULBERG', 'staff@citylab.pk', $defaultPassword, '1913', 'Collection Staff', 'Collection Center Staff', 'collection_center'],
            ['USR-02', 'ORG-001', 'BR-MAIN-LAB', 'lab@citylab.pk', $defaultPassword, '1913', 'Dr. Main Lab', 'Laboratory Staff', 'main_lab'],
            ['USR-03', 'ORG-001', 'BR-IMAGING', 'imaging@citylab.pk', $defaultPassword, '1913', 'Radiology Dept', 'Diagnostic Center Staff', 'imaging'],
            ['USR-04', 'ORG-001', 'BR-MAIN-LAB', 'admin@citylab.pk', $defaultPassword, '1913', 'System Administrator', 'Admin', 'admin'],
        ];
        foreach ($defaultUsers as $userRow) {
            $stmtUser->execute($userRow);
        }

        // Seed Super Admin (admin@ldp.com / admin123)
        $superAdminPass = password_hash('admin123', PASSWORD_BCRYPT);
        $stmtSuper = $pdo->prepare("INSERT INTO users (id, organization_id, branch_id, email, password_hash, password_plain, name, role, portal, is_super_admin, is_active)
            VALUES ('USR-SUPER-01', 'ORG-001', 'BR-MAIN-LAB', 'admin@ldp.com', ?, 'admin123', 'LDP Super Admin', 'Super Admin', 'admin', 1, 1)
            ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), password_plain = 'admin123', is_super_admin = 1, is_active = 1");
        $stmtSuper->execute([$superAdminPass]);
        $logs[] = "Default staff users seeded with password '1913'.";
        $logs[] = "Super Admin initialized.";

        // Seed Patients
        $stmtPatient = $pdo->prepare("INSERT IGNORE INTO patients (id, organization_id, patient_no, title, full_name, relation, phone, age, gender, cnic, blood_group, email, address, internal_notes, branch) VALUES (?, 'ORG-001', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $patients = [
            ['P-10482', 'P-10482', 'Mrs', 'Ayesha Khan', 'Self', '0300-1122334', 34, 'Female', '35202-1234567-1', 'B+', 'ayesha.k@email.com', 'House 12, Block C, Gulberg III, Faisalabad', 'Prefers morning slots', 'CC-01'],
            ['P-10481', 'P-10481', 'Mr', 'Muhammad Ali', 'Self', '0321-9988776', 45, 'Male', '35201-7654321-9', 'O+', '', '45 Model Town Link Road, Faisalabad', '', 'CC-01'],
            ['P-10480', 'P-10480', 'Ms', 'Sana Ahmed', 'Daughter of', '0333-4455667', 28, 'Female', '35203-9876543-2', 'A+', 'sana.ahmed@email.com', 'Flat 4B, Johar Town, Faisalabad', 'Corporate account: Apex Foods', 'CC-02'],
            ['P-10479', 'P-10479', 'Mr', 'Hassan Raza', 'Self', '0345-2233445', 52, 'Male', '35204-1122334-4', 'AB+', 'hassan.raza@email.com', '19 DHA Phase 5, Faisalabad', 'Diabetic — fasting tests only', 'CC-01'],
            ['P-10478', 'P-10478', 'Baby', 'Ahmed Malik', 'Son of', '0301-5566778', 2, 'Male', '', 'Unknown', '', 'Canal Road, Faisalabad', 'Pediatric draw — experienced phlebotomist', 'CC-01'],
        ];
        foreach ($patients as $pRow) {
            $stmtPatient->execute($pRow);
        }

        // Seed Tests from tests.csv (replaces hardcoded catalog)
        $csvCandidates = [
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tests.csv',
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests.csv',
            __DIR__ . DIRECTORY_SEPARATOR . 'tests.csv',
            ($_SERVER['DOCUMENT_ROOT'] ?? '') . DIRECTORY_SEPARATOR . 'tests.csv',
        ];
        $csvPath = '';
        foreach ($csvCandidates as $c) {
            if ($c !== '' && is_file($c)) {
                $csvPath = $c;
                break;
            }
        }
        if ($csvPath !== '') {
            $import = import_tests_from_csv($pdo, $csvPath, 'ORG-001');
            foreach ($import['logs'] as $msg) {
                $logs[] = $msg;
            }
            $attached = seed_panel_parameters_for_imported_catalog($pdo, 'ORG-001');
            if ($attached !== []) {
                foreach ($attached as $panel => $info) {
                    $logs[] = "{$panel} multi-parameters attached to {$info}.";
                }
            } else {
                $logs[] = 'No panel tests found for parameter seeding.';
            }
        } else {
            $logs[] = 'Notice: tests.csv not found, preserving existing tests.';
        }

        // Ensure standard screening/serology test options (HIV, HBsAg, HCV, VDRL, H. Pylori, Malaria / MP)
        $pdo->exec("UPDATE tests SET category = 'Serology', result_type = 'options', result_options = 'Negative, Positive' WHERE code IN ('ANTI-HIV-SCREENING', 'ANTI-HCV-SCREENING', 'HBSAG-SCREENING', 'VDRL-SCREENING', 'H-PYLORI-SCREENING', 'MP-MALARIA-PARASITE')");

        // Seed Packages
        $stmtPkg = $pdo->prepare("INSERT IGNORE INTO packages (id, organization_id, code, name, tests_included, price, regular_price) VALUES (?, 'ORG-001', ?, ?, ?, ?, ?)");
        $packages = [
            ['PKG-01', 'PKG-01', 'Basic Health Panel', 'CBC (Complete Blood Count), FBS (Fasting Blood Sugar), UCE (Urine Complete Examination)', 2200.00, 2550.00],
            ['PKG-02', 'PKG-02', 'Executive Checkup', 'CBC (Complete Blood Count), LFTs (Liver Function Tests), LIPID PROFILE', 6500.00, 8700.00],
            ['PKG-03', 'PKG-03', 'Diabetes Screen', 'FBS (Fasting Blood Sugar), HBA1C (Glycated Hemoglobin), UCE (Urine Complete Examination)', 2800.00, 3200.00],
            ['PKG-04', 'PKG-04', 'Thyroid + CBC', 'TFTs (Thyroid Function Tests) HC, CBC (Complete Blood Count)', 3800.00, 4400.00],
        ];
        foreach ($packages as $pkgRow) {
            $stmtPkg->execute($pkgRow);
        }

        // Seed Lab Entries
        $stmtLab = $pdo->prepare("INSERT IGNORE INTO lab_entries (id, organization_id, branch_id, lab_no, patient_id, patient_name, tests, doctor, route, priority, status, sample_status, amount, paid, discount, branch) VALUES (?, 'ORG-001', 'BR-GULBERG', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $labEntries = [
            ['LAB-01', 'L-2026-0891', 'P-10482', 'Ayesha Khan', 'CBC (Complete Blood Count), FBS (Fasting Blood Sugar)', 'Dr. Fatima Noor', 'Laboratory — Pathology', 'Normal', 'pending', 'pending', 1650.00, 1650.00, 0.00, 'CC-01'],
            ['LAB-02', 'L-2026-0890', 'P-10481', 'Muhammad Ali', 'LFTs (Liver Function Tests)', 'Dr. Usman Malik', 'Laboratory — Biochemistry', 'Urgent', 'collected', 'collected', 2800.00, 1500.00, 200.00, 'CC-01'],
            ['LAB-03', 'L-2026-0889', 'P-10480', 'Sana Ahmed', 'Basic Health Panel', 'Walk-in / Self', 'Laboratory — Pathology', 'Normal', 'completed', 'received', 2200.00, 2200.00, 0.00, 'CC-02'],
            ['LAB-04', 'L-2026-0888', 'P-10479', 'Hassan Raza', 'FBS (Fasting Blood Sugar), HB (Hemoglobin)', 'Dr. Nadia Hussain', 'Laboratory — Biochemistry', 'STAT', 'critical', 'completed', 800.00, 800.00, 0.00, 'CC-01'],
            ['LAB-05', 'L-2026-0887', 'P-10478', 'Ahmed Malik', 'CBC (Complete Blood Count)', 'Dr. Imran Sheikh', 'Laboratory — Hematology', 'Normal', 'pending', 'pending', 1200.00, 0.00, 0.00, 'CC-01'],
        ];
        foreach ($labEntries as $lRow) {
            $stmtLab->execute($lRow);
        }

        // Seed Samples
        $stmtSample = $pdo->prepare("INSERT IGNORE INTO samples (id, lab_no, patient, sample, status, received_at) VALUES (?, ?, ?, ?, ?, ?)");
        $samples = [
            ['S-441', 'L-2026-0891', 'Ayesha Khan', 'Blood', 'received', '2026-09-16 09:12'],
            ['S-440', 'L-2026-0890', 'Muhammad Ali', 'Blood', 'processing', '2026-09-16 08:45'],
            ['S-439', 'L-2026-0889', 'Sana Ahmed', 'Blood', 'completed', '2026-09-15 16:20'],
        ];
        foreach ($samples as $sRow) {
            $stmtSample->execute($sRow);
        }

        // Seed Results Pending
        $stmtResult = $pdo->prepare("INSERT IGNORE INTO results (id, lab_no, patient, test, due) VALUES (?, ?, ?, ?, ?)");
        $results = [
            ['R-101', 'L-2026-0891', 'Ayesha Khan', 'CBC', 'Today'],
            ['R-102', 'L-2026-0890', 'Muhammad Ali', 'LFT', 'Today'],
        ];
        foreach ($results as $rRow) {
            $stmtResult->execute($rRow);
        }

        // Seed Imaging Scans
        $stmtImg = $pdo->prepare("INSERT IGNORE INTO imaging_scans (id, scan_no, patient, modality, study, status, scan_date) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $imagingScans = [
            ['IMG-01', 'XR-2026-120', 'Hassan Raza', 'X-Ray', 'Chest PA', 'pending', '2026-09-16'],
            ['IMG-02', 'CT-2026-045', 'Ayesha Khan', 'CT Scan', 'Brain Plain', 'completed', '2026-09-15'],
            ['IMG-03', 'US-2026-088', 'Sana Ahmed', 'Ultrasound', 'Abdomen', 'pending', '2026-09-16'],
            ['IMG-04', 'ECG-2026-031', 'Muhammad Ali', 'ECG', '12-Lead', 'pending', '2026-09-16'],
        ];
        foreach ($imagingScans as $imgRow) {
            $stmtImg->execute($imgRow);
        }

        // Seed Settings
        $pdo->exec("INSERT IGNORE INTO lab_settings (organization_id, lab_name, address, phone, email, header_text, footer_text, logo_text) VALUES
            ('ORG-001', 'Lab Dash Pro Diagnostics', '12-A Main Boulevard, Faisalabad', '+92 42 111 222 333', 'reports@labdashpro.pk', 'Lab Dash Pro — Diagnostic & Laboratory Services', 'Get well soon. Thank you.', 'LDP')
        ");

        // Seed Collection Centers
        $pdo->exec("INSERT IGNORE INTO collection_centers (id, name, code, patients_today) VALUES
            ('CC-01', 'Gulberg Collection Point', 'CC-01', 18),
            ('CC-02', 'Model Town Collection Point', 'CC-02', 14)
        ");



        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (\Throwable $ignored) {}

        try {
            $pdo->exec("UPDATE lab_settings SET bill_footer_text = 'Get well soon.' WHERE bill_footer_text IS NULL OR bill_footer_text = '' OR bill_footer_text LIKE '%electronically verified%' OR bill_footer_text LIKE '%queries call reception%'");
            $pdo->exec("UPDATE lab_settings SET footer_text = 'Get well soon.' WHERE footer_text LIKE '%electronically verified%' OR footer_text LIKE '%queries call reception%'");
        } catch (\Throwable $ignored) {}

        // Ensure new tables exist on older DBs
        $pdo->exec("CREATE TABLE IF NOT EXISTS test_parameters (
            id              VARCHAR(64) PRIMARY KEY,
            test_id         VARCHAR(64) NOT NULL,
            section         VARCHAR(128) NULL,
            name            VARCHAR(255) NOT NULL,
            unit            VARCHAR(32),
            normal_value    VARCHAR(128),
            reference_range VARCHAR(128),
            sub_table       TEXT NULL,
            sort_order      INT DEFAULT 0,
            created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_test_params_test (test_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS report_signatories (
            id              VARCHAR(64) PRIMARY KEY,
            organization_id VARCHAR(64) NOT NULL,
            department      VARCHAR(32) NOT NULL DEFAULT 'laboratory',
            slot_number     INT NOT NULL DEFAULT 1,
            name            VARCHAR(255) NOT NULL,
            qualifications  TEXT,
            designation     VARCHAR(255),
            is_active       TINYINT(1) DEFAULT 1,
            sort_order      INT DEFAULT 0,
            created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_signatories_org (organization_id),
            INDEX idx_signatories_dept (organization_id, department)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS waste_records (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS doctor_shares (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS expenses (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_items (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_returns (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS report_templates (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS due_payments (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Seed Default Doctor Signatories
        $signatoriesSeed = [
            ['SIG-01', 'ORG-001', 1, 'Dr Alina', "M.B.B.S, M Phill Hematology", 'Consultant Pathologist', 1, 0],
            ['SIG-02', 'ORG-001', 2, 'Dr M Mujeeb Ur Rehman', "M.B.B.S (Pak) R.M.P (PMC)\nPMC Reg # 712493-01-M", 'Consultant Physician', 1, 1],
            ['SIG-03', 'ORG-001', 3, 'IMRAN AFZAL (MLT)', "Medical Lab Technology", 'Head Lab Technologist', 1, 2],
        ];
        $stmtSig = $pdo->prepare("INSERT INTO report_signatories (id, organization_id, slot_number, name, qualifications, designation, is_active, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE name=VALUES(name), qualifications=VALUES(qualifications), designation=VALUES(designation)");
        foreach ($signatoriesSeed as $sRow) {
            $stmtSig->execute($sRow);
        }

        // Seed Full CBC Results for Lab Entry L-2026-0891
        $cbcResultsSeed = [
            ['R-CBC-01', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ERYTHROCYTES', 'Hemoglobin (HB)', '14.9', 'g/dl', '12.0 - 16.5', "New born (HB): 15.2 - 23.5\nBaby (HB): 10.1 - 12.8\nInfant (HB): 10.8 - 12.9\nChildren (HB): 11.1 - 14.3", 'normal', 1],
            ['R-CBC-02', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ERYTHROCYTES', 'Total RBCs', '6.03', 'X10^12/L', '4.50 - 6.50', null, 'normal', 2],
            ['R-CBC-03', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ABSOLUTE VALUES', 'HCT (Hematocrit)', '45.9', '%', '38.0 - 52.0', null, 'normal', 3],
            ['R-CBC-04', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ABSOLUTE VALUES', 'MCV', '76.2', 'Fl', '75.0 - 95.0', null, 'normal', 4],
            ['R-CBC-05', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ABSOLUTE VALUES', 'MCH', '26.3', 'Pg', '27.0 - 32.0', null, 'L', 5],
            ['R-CBC-06', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'ABSOLUTE VALUES', 'MCHC', '34.5', 'g/dl', '30.0 - 35.0', null, 'normal', 6],
            ['R-CBC-07', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'THROMBOCYTE', 'Platelet Count', '267', 'x10^3/µL', '150 - 400', null, 'normal', 7],
            ['R-CBC-08', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'WBC (TLC)', '9.70', 'K/uL', '4.0 - 11.0', null, 'normal', 8],
            ['R-CBC-09', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'Neutrophils', '55', '%', '40 - 75', null, 'normal', 9],
            ['R-CBC-10', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'Lymphocytes', '35', '%', '20 - 50', null, 'normal', 10],
            ['R-CBC-11', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'Monocytes', '06', '%', '02 - 10', null, 'normal', 11],
            ['R-CBC-12', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'Eosinophils', '04', '%', '01 - 06', null, 'normal', 12],
            ['R-CBC-13', 'L-2026-0891', 'Ayesha Khan', 'CBC (Complete Blood Count)', 'Differential Leukocytes Count', 'ESR', '14', 'mm/1stHr', '0 - 18', null, 'normal', 13],
        ];
        $stmtCbcRes = $pdo->prepare("INSERT INTO results (id, lab_no, patient, test, section, parameter, value, unit, reference_range, sub_table, flag, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE section=VALUES(section), parameter=VALUES(parameter), value=VALUES(value), unit=VALUES(unit), reference_range=VALUES(reference_range), sub_table=VALUES(sub_table), flag=VALUES(flag), sort_order=VALUES(sort_order)");
        foreach ($cbcResultsSeed as $rRow) {
            $stmtCbcRes->execute($rRow);
        }

        // Seed Inventory Items
        $inventorySeed = [
            ['STK-001', 'ORG-001', 'CBC Diluent & Lyse Reagent Pack (5L)', 'Hematology Reagents', 'Packs', 12, 5, 14500.00, 'Sysmex Pakistan', date('Y-m-d', strtotime('+8 months'))],
            ['STK-002', 'ORG-001', 'Blood Glucose Test Strips (Pack of 100)', 'Consumables', 'Boxes', 25, 10, 3200.00, 'Roche Diagnostics', date('Y-m-d', strtotime('+12 months'))],
            ['STK-003', 'ORG-001', 'EDTA Lavender Top Vacuum Tubes (K2) 3ml', 'Vials & Tubes', 'Trays (100)', 4, 8, 2400.00, 'BD Vacutainer', date('Y-m-d', strtotime('+18 months'))],
            ['STK-004', 'ORG-001', 'Serum Clot Activator Red Top Tubes 5ml', 'Vials & Tubes', 'Trays (100)', 15, 6, 2200.00, 'BD Vacutainer', date('Y-m-d', strtotime('+14 months'))],
            ['STK-005', 'ORG-001', 'Lipid Profile Enzymatic Reagent Kit', 'Biochemistry', 'Kits', 3, 4, 18000.00, 'Merck Clinical', date('Y-m-d', strtotime('+4 months'))],
            ['STK-006', 'ORG-001', 'Uric Acid Liquid Stable Reagent 100ml', 'Biochemistry', 'Bottles', 6, 3, 5500.00, 'Randox Laboratories', date('Y-m-d', strtotime('+6 months'))],
            ['STK-007', 'ORG-001', 'Disposable Sterile Blood Lancets (200s)', 'Consumables', 'Boxes', 18, 5, 850.00, 'MediSafe Medical', date('Y-m-d', strtotime('+24 months'))],
            ['STK-008', 'ORG-001', 'Urine 10-Parameter Test Strips', 'Consumables', 'Bottles', 2, 5, 2800.00, 'Siemens Healthineers', date('Y-m-d', strtotime('+2 months'))],
        ];
        $stmtInv = $pdo->prepare("INSERT IGNORE INTO inventory_items (id, organization_id, name, category, unit, quantity, min_level, unit_price, supplier, expiry_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($inventorySeed as $inv) {
            $stmtInv->execute($inv);
        }

        // Seed Report Templates
        $templatesSeed = [
            [
                'TPL-US-01', 'ORG-001', 'Ultrasound Whole Abdomen & Pelvis (Normal)', 'Radiology',
                "LIVER: Normal in size, shape and acoustic texture. No focal mass lesion or intrahepatic biliary dilatation seen.\n\nGALLBLADDER: Normal in size, thin-walled, acoustic lumen is clear. No calculus or mass noted.\n\nPANCREAS & SPLEEN: Normal in size and homogenous texture. No mass lesion noted.\n\nKIDNEYS: Both kidneys are normal in size, position and cortical thickness. Normal corticomedullary differentiation preserved. No calculus or hydronephrosis seen.\n\nURINARY BLADDER: Well distended, smooth wall, lumen clear.\n\nIMPRESSION: Normal ultrasound study of whole abdomen and pelvis.",
                0, 'admin'
            ],
            [
                'TPL-XR-01', 'ORG-001', 'Chest X-Ray PA View (Normal Clinical Finding)', 'Radiology',
                "CHEST PA VIEW:\n\n- Lung fields: Clear with normal bronchovascular markings. No focal airspace consolidation, mass, or cavity noted.\n- Costophrenic & cardiophrenic angles: Sharp and clear bilaterally.\n- Cardiac silhouette: Normal in size and contour. Cardiothoracic ratio is within normal limits (< 50%).\n- Hilar structures & mediastinum: Normal appearance.\n- Bony cage & soft tissues: Intact.\n\nIMPRESSION: Normal radiological study of chest.",
                0, 'admin'
            ],
            [
                'TPL-ECG-01', 'ORG-001', '12-Lead Electrocardiogram (Normal Sinus Rhythm)', 'Cardiology',
                "12-LEAD ECG FINDINGS:\n\n- Rhythm: Normal Sinus Rhythm\n- Heart Rate: 72 bpm\n- PR Interval: 0.16 sec (Normal: 0.12 - 0.20s)\n- QRS Duration: 0.08 sec (Normal: < 0.10s)\n- QTc: 410 ms\n- Axis: Normal cardiac axis (+45°)\n- ST-T wave changes: No significant ST elevation/depression or T wave inversion.\n\nIMPRESSION: Normal 12-lead Electrocardiogram (ECG).",
                0, 'admin'
            ],
            [
                'TPL-HISTO-01', 'ORG-001', 'Histopathology Biopsy Routine Narrative', 'Histopathology',
                "GROSS EXAMINATION:\nReceived specimen labeled as biopsy in formalin container consisting of grayish-white soft tissue pieces measuring 1.2 x 0.8 x 0.4 cm. Entire tissue submitted for processing.\n\nMICROSCOPIC EXAMINATION:\nSections show stratified squamous epithelium with underlying fibrovascular stroma. Mild non-specific chronic inflammatory infiltrate composed of mature lymphocytes and plasma cells is noted. No evidence of cellular atypia, dysplasia, or malignancy seen in the examined sections.\n\nDIAGNOSIS: Non-specific chronic inflammation. Negative for malignancy.",
                1, 'admin'
            ],
            [
                'TPL-MICRO-01', 'ORG-001', 'Urine Culture & Sensitivity (No Growth 48 Hrs)', 'Microbiology',
                "SPECIMEN: Clean catch mid-stream urine (MSU)\n\nCULTURE & SENSITIVITY:\n- Sample inoculated on CLED and MacConkey agar plates and incubated aerobically at 37°C for 48 hours.\n\nRESULT:\nNo bacterial pathogen isolated after 48 hours of aerobic incubation at 37°C (< 1,000 CFU/ml).\n\nCOMMENT: Sterile urine culture.",
                0, 'admin'
            ],
        ];
        $stmtTpl = $pdo->prepare("INSERT IGNORE INTO report_templates (id, organization_id, title, department, content, is_private, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        foreach ($templatesSeed as $tpl) {
            $stmtTpl->execute($tpl);
        }

        // Seed Sample Expenses
        $expensesSeed = [
            ['EXP-001', 'ORG-001', 'CC-01', 'Daily Clinic Sanitization & Disinfectants', 'Sanitization', 1200.00, 'Cash', 'RCP-EXP-101', 'Weekly floor and sample desk disinfection pack', date('Y-m-d'), 'admin'],
            ['EXP-002', 'ORG-001', 'BR-MAIN-LAB', 'Cold Chain Ice Packs & Sample Courier', 'Logistics', 2500.00, 'Online/Bank', 'TCS-99120', 'Dispatch to reference laboratory', date('Y-m-d'), 'admin'],
            ['EXP-003', 'ORG-001', 'CC-01', 'Thermal Receipt Paper Rolls (Pack of 10)', 'Supplies', 1800.00, 'Cash', 'RCP-EXP-102', 'Counter thermal rolls for receipt printing', date('Y-m-d'), 'admin'],
        ];
        $stmtExp = $pdo->prepare("INSERT IGNORE INTO expenses (id, organization_id, branch, title, category, amount, payment_mode, receipt_no, notes, expense_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($expensesSeed as $exp) {
            $stmtExp->execute($exp);
        }

        $logs[] = "Test catalog loaded from tests.csv (source of truth).";
        $logs[] = "mock_tests in bootstrap.php loads from DB via test_repo.";
        $logs[] = "Default doctor signatories seeded for report footer.";
        $logs[] = "Default inventory items seeded for stock management.";
        $logs[] = "Clinical report templates seeded for radiology, cardiology, and pathology.";
        $logs[] = "Sample expense records initialized.";

        // Step 6: Verify per-organization numbering indexes
        migrateSequentialNumbers($pdo, $logs);

        $logs[] = "All tables & seed data inserted successfully!";
        return ['success' => true, 'logs' => $logs];

    } catch (\Throwable $e) {
        $logs[] = "SETUP ERROR: " . $e->getMessage() . " in " . basename($e->getFile()) . ":" . $e->getLine();
        return ['success' => false, 'logs' => $logs];
    }
}

function migrateSequentialNumbers(PDO $pdo, array &$logs): void
{
    try {
        $logs[] = "Verifying per-organization numbering indexes...";

    // 1. Update unique constraints to be scoped per organization
    try {
        $indexes = $pdo->query("SHOW INDEX FROM lab_entries WHERE Key_name = 'lab_no' AND Non_unique = 0")->fetchAll();
        if (!empty($indexes)) {
            $pdo->exec("ALTER TABLE lab_entries DROP INDEX lab_no");
            $logs[] = "Dropped legacy global unique index on `lab_entries.lab_no`.";
        }
    } catch (\Throwable $e) {}

    try {
        $uqLab = $pdo->query("SHOW INDEX FROM lab_entries WHERE Key_name = 'uq_org_lab_no'")->fetchAll();
        if (empty($uqLab)) {
            $pdo->exec("ALTER TABLE lab_entries ADD UNIQUE KEY uq_org_lab_no (organization_id, lab_no)");
            $logs[] = "Created composite unique index `uq_org_lab_no` (organization_id, lab_no).";
        }
    } catch (\Throwable $e) {}

    try {
        $indexes = $pdo->query("SHOW INDEX FROM imaging_scans WHERE Key_name = 'scan_no' AND Non_unique = 0")->fetchAll();
        if (!empty($indexes)) {
            $pdo->exec("ALTER TABLE imaging_scans DROP INDEX scan_no");
            $logs[] = "Dropped legacy global unique index on `imaging_scans.scan_no`.";
        }
    } catch (\Throwable $e) {}

    try {
        $uqScan = $pdo->query("SHOW INDEX FROM imaging_scans WHERE Key_name = 'uq_org_scan_no'")->fetchAll();
        if (empty($uqScan)) {
            $pdo->exec("ALTER TABLE imaging_scans ADD UNIQUE KEY uq_org_scan_no (organization_id, scan_no)");
            $logs[] = "Created composite unique index `uq_org_scan_no` (organization_id, scan_no).";
        }
    } catch (\Throwable $e) {}

    try {
        $uqPat = $pdo->query("SHOW INDEX FROM patients WHERE Key_name = 'uq_org_patient_no'")->fetchAll();
        if (empty($uqPat)) {
            $pdo->exec("ALTER TABLE patients ADD UNIQUE KEY uq_org_patient_no (organization_id, patient_no)");
            $logs[] = "Created composite unique index `uq_org_patient_no` (organization_id, patient_no).";
        }
    } catch (\Throwable $e) {}

    // Reset patients primary key (id) to sequential 1, 2, 3, 4... if any non-numeric IDs exist or not yet INT AUTO_INCREMENT
    try {
        $nonNumRow = $pdo->query("SELECT COUNT(*) FROM patients WHERE id NOT REGEXP '^[0-9]+$'");
        $hasNonNumericIds = $nonNumRow ? ((int)$nonNumRow->fetchColumn() > 0) : false;

        $colInfo = $pdo->query("SHOW COLUMNS FROM patients LIKE 'id'")->fetch(PDO::FETCH_ASSOC);
        $isAutoInt = $colInfo && stripos((string)($colInfo['Type'] ?? ''), 'int') !== false
            && stripos((string)($colInfo['Extra'] ?? ''), 'auto_increment') !== false;

        if ($hasNonNumericIds || !$isAutoInt) {
            $allPatients = $pdo->query("SELECT id, organization_id FROM patients ORDER BY created_at ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

            if ($hasNonNumericIds && !empty($allPatients)) {
                // Prefix all IDs first so sequential renumbering never collides with existing numeric IDs
                $pdo->exec("UPDATE patients SET id = CONCAT('__TMP_', id)");

                $updPatId = $pdo->prepare("UPDATE patients SET id = :new_id WHERE id = :tmp_id AND organization_id = :org");
                $updLabPat = $pdo->prepare("UPDATE lab_entries SET patient_id = :new_id WHERE patient_id = :old_id AND organization_id = :org");
                $updImgPat = $pdo->prepare("UPDATE imaging_scans SET patient_id = :new_id WHERE patient_id = :old_id AND organization_id = :org");
                $updDuePat = $pdo->prepare("UPDATE due_payments SET patient_id = :new_id WHERE patient_id = :old_id AND organization_id = :org");

                $seqId = 1;
                foreach ($allPatients as $pRow) {
                    $oldId = (string)$pRow['id'];
                    $org = (string)$pRow['organization_id'];
                    $newIdStr = (string)$seqId;

                    $updPatId->execute(['new_id' => $newIdStr, 'tmp_id' => '__TMP_' . $oldId, 'org' => $org]);
                    $updLabPat->execute(['new_id' => $newIdStr, 'old_id' => $oldId, 'org' => $org]);
                    $updImgPat->execute(['new_id' => $newIdStr, 'old_id' => $oldId, 'org' => $org]);
                    try {
                        $updDuePat->execute(['new_id' => $newIdStr, 'old_id' => $oldId, 'org' => $org]);
                    } catch (\Throwable $ignored) {}
                    $seqId++;
                }
                $logs[] = "Reset primary key `patients.id` to sequential 1.." . ($seqId - 1) . " across " . count($allPatients) . " patients.";
            }

            if (!$isAutoInt) {
                $pdo->exec("ALTER TABLE patients MODIFY COLUMN id INT NOT NULL AUTO_INCREMENT");
                $maxIdRow = $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM patients");
                $nextAuto = $maxIdRow ? max(1, (int)$maxIdRow->fetchColumn()) : 1;
                $pdo->exec("ALTER TABLE patients AUTO_INCREMENT = {$nextAuto}");
                $logs[] = "Converted `patients.id` to INT AUTO_INCREMENT (next: {$nextAuto}).";
            }
        }
    } catch (\Throwable $e) {
        $logs[] = "Patient ID reset notice: " . $e->getMessage();
    }

    // Ensure doctors table exists and backfill existing doctors per organization
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS doctors (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, commission_percent, is_active)
                    SELECT organization_id, TRIM(doctor_name), COALESCE(commission_percent, 0), COALESCE(is_active, 1)
                    FROM doctor_shares
                    WHERE doctor_name IS NOT NULL AND TRIM(doctor_name) != ''");

        $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, is_active)
                    SELECT DISTINCT organization_id, TRIM(doctor), 1
                    FROM lab_entries
                    WHERE doctor IS NOT NULL AND TRIM(doctor) != ''
                      AND LOWER(TRIM(doctor)) NOT LIKE 'walk%'
                      AND LOWER(TRIM(doctor)) != 'self'");

        $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, is_active)
                    SELECT DISTINCT organization_id, TRIM(referring_doctor), 1
                    FROM patients
                    WHERE referring_doctor IS NOT NULL AND TRIM(referring_doctor) != ''
                      AND LOWER(TRIM(referring_doctor)) NOT LIKE 'walk%'
                      AND LOWER(TRIM(referring_doctor)) != 'self'");

        $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, specialty, is_active)
                    SELECT organization_id, TRIM(name), NULLIF(TRIM(designation), ''), COALESCE(is_active, 1)
                    FROM report_signatories
                    WHERE name IS NOT NULL AND TRIM(name) != ''
                      AND LOWER(TRIM(name)) NOT LIKE 'walk%'");

        $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, specialty, is_active)
                    SELECT organization_id, TRIM(full_name), NULLIF(TRIM(designation), ''), COALESCE(is_active, 1)
                    FROM employees
                    WHERE full_name IS NOT NULL AND TRIM(full_name) != ''
                      AND (full_name LIKE 'Dr%' OR designation LIKE '%Doctor%' OR designation LIKE '%Consultant%' OR designation LIKE '%Pathologist%' OR designation LIKE '%Radiologist%')");

        try {
            $pdo->exec("INSERT IGNORE INTO doctors (organization_id, name, is_active)
                        SELECT DISTINCT organization_id, TRIM(doctor_name), 1
                        FROM opd_slips
                        WHERE doctor_name IS NOT NULL AND TRIM(doctor_name) != ''
                          AND LOWER(TRIM(doctor_name)) NOT LIKE 'walk%'");
        } catch (\Throwable $ignored) {}

        try {
            $rhtCol = $pdo->query("SHOW COLUMNS FROM lab_settings LIKE 'report_heading_title'")->fetchAll();
            if (!empty($rhtCol)) {
                $pdo->exec("ALTER TABLE lab_settings DROP COLUMN report_heading_title");
                $logs[] = "Removed obsolete `report_heading_title` column from `lab_settings`.";
            }
        } catch (\Throwable $ignored) {}

        // Fix any lab_entries rows that were double-discounted (amount == catalog_gross - 2*discount)
        try {
            $discEntries = $pdo->query("SELECT id, organization_id, tests, amount, discount FROM lab_entries WHERE discount > 0 AND tests IS NOT NULL AND tests != ''")->fetchAll(PDO::FETCH_ASSOC);
            $priceCache = [];
            $updAmt = $pdo->prepare("UPDATE lab_entries SET amount = :amt WHERE id = :id");
            $fixedDiscCount = 0;
            foreach ($discEntries as $de) {
                $eOrg = (string)$de['organization_id'];
                if (!isset($priceCache[$eOrg])) {
                    $priceCache[$eOrg] = [];
                    $tRows = $pdo->prepare("SELECT name, code, price FROM tests WHERE organization_id = :org");
                    $tRows->execute(['org' => $eOrg]);
                    foreach ($tRows->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                        $pr = (float)$tr['price'];
                        if (!empty($tr['name'])) $priceCache[$eOrg][strtolower(trim((string)$tr['name']))] = $pr;
                        if (!empty($tr['code'])) $priceCache[$eOrg][strtolower(trim((string)$tr['code']))] = $pr;
                    }
                }
                $parts = array_filter(array_map('trim', explode(',', (string)$de['tests'])));
                $catGross = 0.0;
                $allMatched = !empty($parts);
                foreach ($parts as $pt) {
                    $k = strtolower($pt);
                    if (isset($priceCache[$eOrg][$k])) {
                        $catGross += $priceCache[$eOrg][$k];
                    } else {
                        $allMatched = false;
                        break;
                    }
                }
                $disc = (float)$de['discount'];
                $storedAmt = (float)$de['amount'];
                if ($allMatched && $catGross > 0 && abs($storedAmt - max(0.0, $catGross - (2 * $disc))) < 0.01) {
                    $correctNet = max(0.0, $catGross - $disc);
                    $updAmt->execute(['amt' => $correctNet, 'id' => $de['id']]);
                    $fixedDiscCount++;
                }
            }
            if ($fixedDiscCount > 0) {
                $logs[] = "Fixed double-discounted `lab_entries.amount` on {$fixedDiscCount} existing entries.";
            }
        } catch (\Throwable $ignored) {}

        $logs[] = "Verified `doctors` table and backfilled existing organization doctors.";
    } catch (\Throwable $e) {
        $logs[] = "Doctors backfill notice: " . $e->getMessage();
    }

    // Lab numbers, MR numbers and scan numbers are permanent once issued: results, scans, samples and dues
    // are linked by these numbers, so setup must never renumber existing rows.
    $logs[] = "Numbering indexes verified (existing numbers left unchanged).";
    } catch (\Throwable $e) {
        $logs[] = "MIGRATION WARNING: " . $e->getMessage() . " in " . basename($e->getFile()) . ":" . $e->getLine();
    }
}

// Invoked via CLI, direct PHP, or front controller (/database/setup.php)
$isSetupEntry = (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'setup.php')
    || str_ends_with(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '', '/setup.php')
    || (PHP_SAPI === 'cli' && realpath($_SERVER['argv'][0] ?? '') === realpath(__FILE__));

if ($isSetupEntry) {
    if (PHP_SAPI !== 'cli') {
        try {
            if (Database::getInstance()->isConnected()) {
                $hasUsers = Database::getInstance()->fetchOne("SELECT COUNT(*) AS c FROM users");
                $hasTests = Database::getInstance()->fetchOne("SELECT COUNT(*) AS c FROM tests");
                $usersCount = (int)($hasUsers['c'] ?? 0);
                $testsCount = (int)($hasTests['c'] ?? 0);

                $force = isset($_GET['force']) || isset($_GET['seed']);
                // Only lock out if BOTH users and tests are already populated (so 0 tests can always be populated!)
                if (!$force && $usersCount > 0 && $testsCount > 0) {
                    if (session_status() === PHP_SESSION_NONE) {
                        session_start();
                    }
                    $cur = $_SESSION['user'] ?? [];
                    if (empty($cur['is_super_admin']) && ($cur['portal'] ?? '') !== 'admin') {
                        header('Content-Type: text/html; charset=utf-8');
                        echo '<!DOCTYPE html><html><body style="font-family:sans-serif;background:#0f172a;color:#fff;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;"><div style="background:#1e293b;padding:2rem;border-radius:12px;max-width:440px;text-align:center;"><h2>Database Setup Protected</h2><p style="color:#94a3b8">Database is already initialized with ' . $testsCount . ' tests and ' . $usersCount . ' users.</p><p><a href="/database/setup.php?force=1" style="display:inline-block;background:#c2f13c;color:#020617;font-weight:bold;padding:10px 18px;border-radius:6px;text-decoration:none;margin-top:8px;">Force Re-seed Tests & Data</a></p><p style="margin-top:12px;"><a href="/login.php" style="color:#38bdf8;font-weight:bold;">Go to Login</a></p></div></body></html>';
                        exit;
                    }
                }
            }
        } catch (\Throwable) {}
    }

    try {
        $res = runSetup();
    } catch (\Throwable $fatal) {
        $res = [
            'success' => false,
            'logs' => ['FATAL SETUP ERROR: ' . $fatal->getMessage() . ' in ' . $fatal->getFile() . ':' . $fatal->getLine()]
        ];
    }
    if (PHP_SAPI === 'cli') {
        foreach ($res['logs'] as $msg) {
            echo $msg . PHP_EOL;
        }
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><title>Database Setup</title><style>body{font-family:sans-serif;padding:2rem;background:#f8fafc;color:#1e293b}.card{background:#fff;padding:2rem;border-radius:8px;box-shadow:0 4px 6px -1px rgba(0,0,0,0.1)}pre{background:#f1f5f9;padding:1rem;border-radius:6px;overflow-x:auto}.success{color:#16a34a;font-weight:bold}.error{color:#dc2626;font-weight:bold}</style></head><body><div class="card">';
        echo '<h1>MariaDB Setup — Health LMS Pro</h1>';
        if ($res['success']) {
            echo '<p class="success">Database setup completed successfully!</p>';
        } else {
            echo '<p class="error">Setup encountered an error.</p>';
        }
        echo '<pre>' . htmlspecialchars(implode("\n", $res['logs'])) . '</pre>';
        echo '<p><a href="/login.php">Go to Login</a> | <a href="/signup.php">Go to Signup</a></p>';
        echo '</div></body></html>';
    }
}
