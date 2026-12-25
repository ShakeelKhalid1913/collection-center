<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class LabEntryRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        static $ensured = false;
        if (!$ensured) {
            $ensured = true;
            PatientRepository::cleanupDuplicateTitles($this->db);
            $pdo = $this->db->getPdo();
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN reporting_doctor VARCHAR(255) NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN reporting_doctor_quals VARCHAR(255) NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN reporting_doctor_desig VARCHAR(255) NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN is_bill_locked TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN bill_locked_at DATETIME NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN bill_locked_by VARCHAR(100) NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN is_report_locked TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN report_locked_at DATETIME NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN report_locked_by VARCHAR(100) NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_entries ADD COLUMN created_by VARCHAR(64) NULL"); } catch (\Throwable) {}

            // Auto-repair past imaging_scans records where full order total was cloned instead of split
            try {
                $duplicateScans = $this->db->fetchAll(
                    "SELECT s.id, s.lab_no, s.study, le.tests, le.amount, le.paid, le.discount, le.organization_id
                     FROM imaging_scans s
                     INNER JOIN lab_entries le ON le.lab_no = s.lab_no
                     WHERE le.tests LIKE '%,%' OR le.tests LIKE '%+%'"
                );
                if (!empty($duplicateScans)) {
                    $byLab = [];
                    foreach ($duplicateScans as $ds) {
                        $byLab[$ds['lab_no']][] = $ds;
                    }
                    foreach ($byLab as $lNo => $scansList) {
                        $first = $scansList[0];
                        $org = (string)($first['organization_id'] ?? 'ORG-001');
                        $bd = function_exists('allocate_order_breakdown') 
                            ? allocate_order_breakdown([
                                'tests' => $first['tests'],
                                'amount' => $first['amount'],
                                'discount' => $first['discount'],
                                'paid' => $first['paid'],
                            ], $org)
                            : null;
                        if (!$bd) continue;
                        $imMap = [];
                        foreach ($bd['imaging'] as $im) {
                            $imMap[strtolower(trim((string)$im['name']))] = $im;
                        }
                        foreach ($scansList as $scan) {
                            $sKey = strtolower(trim((string)$scan['study']));
                            $alloc = $imMap[$sKey] ?? null;
                            if (!$alloc) {
                                foreach ($imMap as $k => $c) {
                                    if (str_contains($sKey, $k) || str_contains($k, $sKey)) {
                                        $alloc = $c;
                                        break;
                                    }
                                }
                            }
                            if ($alloc) {
                                $this->db->execute(
                                    "UPDATE imaging_scans SET amount = :amt, paid = :paid, discount = :disc WHERE id = :id",
                                    [
                                        'id' => $scan['id'],
                                        'amt' => $alloc['allocated_gross'],
                                        'paid' => $alloc['allocated_paid'],
                                        'disc' => $alloc['allocated_discount'],
                                    ]
                                );
                            }
                        }
                    }
                }
            } catch (\Throwable) {}
        }
    }

    public function getAll(?string $orgId = null, string|int|null $branchOrLimit = null, ?int $limit = null, string $sort = 'lab_no_desc'): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        if (is_int($branchOrLimit)) {
            $limit = $branchOrLimit;
            $branchId = null;
        } else {
            $branchId = $branchOrLimit;
            $limit = $limit ?? 250;
        }

        $sql = "SELECT * FROM lab_entries WHERE organization_id = :org";
        $params = ['org' => $orgId];
        if ($branchId !== null && $branchId !== '') {
            $sql .= " AND (branch_id = :branch OR branch = :branch2)";
            $params['branch'] = $branchId;
            $params['branch2'] = $branchId;
        }

        $orderBy = match ($sort) {
            'lab_no_asc' => "ORDER BY CASE
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END ASC, CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED) ASC, created_at ASC",
            'lab_no_desc' => "ORDER BY CASE
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END DESC, CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED) DESC, created_at DESC",
            'date_desc' => "ORDER BY created_at DESC, lab_no DESC",
            'date_asc' => "ORDER BY created_at ASC, lab_no ASC",
            'patient_asc' => "ORDER BY patient_name ASC",
            'patient_desc' => "ORDER BY patient_name DESC",
            default => "ORDER BY CASE
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END DESC, CAST(SUBSTRING_INDEX(lab_no, '-', -1) AS UNSIGNED) DESC, created_at DESC",
        };

        $sql .= " " . $orderBy . " LIMIT " . (int)$limit;
        return $this->db->fetchAll($sql, $params);
    }

    public function getEntriesWithPatients(?string $orgId = null, string|int|null $branchOrLimit = null, ?int $limit = null, string $sort = 'lab_no_desc'): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        if (is_int($branchOrLimit)) {
            $limit = $branchOrLimit;
            $branchId = null;
        } else {
            $branchId = $branchOrLimit;
            $limit = $limit ?? 250;
        }

        $sql = "SELECT le.lab_no, le.patient_id, le.patient_name, le.tests, le.doctor, le.status, le.created_at,
                       le.amount, le.paid, le.discount, le.is_b2b, le.b2b_client_name, le.branch_id, le.branch,
                       COALESCE(NULLIF(p_mr.patient_no, ''), NULLIF(p_id.patient_no, ''), le.patient_id) AS mr_no,
                       COALESCE(p_mr.full_name, p_id.full_name, le.patient_name) AS full_name,
                       COALESCE(p_mr.phone, p_id.phone) AS phone,
                       COALESCE(p_mr.age, p_id.age) AS age,
                       COALESCE(p_mr.gender, p_id.gender) AS gender
                FROM lab_entries le
                LEFT JOIN patients p_mr ON p_mr.organization_id = le.organization_id AND p_mr.patient_no = le.patient_id
                LEFT JOIN patients p_id ON p_mr.id IS NULL AND p_id.organization_id = le.organization_id AND le.patient_id REGEXP '^[0-9]+$' AND p_id.id = CAST(le.patient_id AS UNSIGNED)
                WHERE le.organization_id = :org";
        $params = ['org' => $orgId];
        if ($branchId !== null && $branchId !== '') {
            $sql .= " AND (le.branch_id = :branch OR le.branch = :branch2)";
            $params['branch'] = $branchId;
            $params['branch2'] = $branchId;
        }

        $orderBy = match ($sort) {
            'lab_no_asc' => "ORDER BY CASE
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(le.lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END ASC, CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED) ASC",
            'lab_no_desc' => "ORDER BY CASE
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(le.lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END DESC, CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED) DESC",
            default => "ORDER BY CASE
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[A-Za-z]+-[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(le.lab_no, '-', 2), '-', -1) AS UNSIGNED)
                WHEN le.lab_no REGEXP '^[0-9]{4}-[0-9]+$' THEN CAST(SUBSTRING_INDEX(le.lab_no, '-', 1) AS UNSIGNED)
                ELSE 0
            END DESC, CAST(SUBSTRING_INDEX(le.lab_no, '-', -1) AS UNSIGNED) DESC, le.created_at DESC",
        };

        $sql .= " " . $orderBy . " LIMIT " . (int)$limit;
        return $this->db->fetchAll($sql, $params);
    }

    public function findByLabNo(string $labNo, ?string $orgId = null): ?array
    {
        $clean = trim($labNo);
        if ($clean === '') {
            return null;
        }

        if ($orgId === null && function_exists('current_user')) {
            $user = current_user();
            if (!empty($user['organization_id']) && empty($user['is_super_admin'])) {
                $orgId = $user['organization_id'];
            }
        }

        // 1. Direct exact match
        if ($orgId !== null && $orgId !== '') {
            $row = $this->db->fetchOne("SELECT * FROM lab_entries WHERE lab_no = :lab_no AND organization_id = :org LIMIT 1", ['lab_no' => $clean, 'org' => $orgId]);
            if ($row) return $row;
        } else {
            $row = $this->db->fetchOne("SELECT * FROM lab_entries WHERE lab_no = :lab_no LIMIT 1", ['lab_no' => $clean]);
            if ($row) return $row;
        }

        // 2. Slip # / numeric suffix match (e.g. user enters "3235" or "2891" for "L-2026-3235" or "L-2026-2891")
        $digitsOnly = preg_replace('/\D/', '', $clean);
        $cleanSuffix = ltrim($clean, 'L-l- ');
        $needle = $digitsOnly !== '' ? '%' . $digitsOnly : '%' . $cleanSuffix;

        $params = [
            'suffix1' => $needle,
            'suffix2' => $needle,
            'suffix3' => $needle,
        ];
        $sqlOrg = '';
        if ($orgId !== null && $orgId !== '') {
            $sqlOrg = " AND organization_id = :org";
            $params['org'] = $orgId;
        }

        $row = $this->db->fetchOne(
            "SELECT * FROM lab_entries WHERE (lab_no LIKE :suffix1 OR patient_id LIKE :suffix2 OR id LIKE :suffix3)" . $sqlOrg . " ORDER BY created_at DESC LIMIT 1",
            $params
        );
        if ($row) return $row;

        // 3. Fallback across all organizations ONLY when no organization scope is active (e.g. super admin)
        if ($orgId === null || $orgId === '') {
            $row = $this->db->fetchOne(
                "SELECT * FROM lab_entries WHERE (lab_no = :exact OR lab_no LIKE :suffix1 OR patient_id LIKE :suffix2) ORDER BY created_at DESC LIMIT 1",
                ['exact' => $clean, 'suffix1' => $needle, 'suffix2' => $needle]
            );
            return $row ?: null;
        }
        return null;
    }

    public function generateNextLabNo(string $orgId = 'ORG-001', bool $peekOnly = false): string
    {
        $settings = setting_repo()->getSettings($orgId);
        $rawPrefixSetting = trim((string)($settings['lab_no_prefix'] ?? 'L-'));
        $prefix = 'L-';
        if (strcasecmp($rawPrefixSetting, 'none') === 0) {
            $prefix = '';
        } elseif ($rawPrefixSetting !== '') {
            $resolvedPrefix = str_ireplace('{YEAR}', date('Y'), $rawPrefixSetting);
            $resolvedPrefix = preg_replace('/\{[a-zA-Z]+\}/i', '', $resolvedPrefix) ?? $resolvedPrefix;
            $resolvedPrefix = trim($resolvedPrefix);
            if ($resolvedPrefix !== '') {
                $prefix = (str_ends_with($resolvedPrefix, '-') || str_ends_with($resolvedPrefix, '_'))
                    ? $resolvedPrefix
                    : $resolvedPrefix . '-';
            }
        }

        $row = $this->db->fetchOne(
            "SELECT MAX(CAST(SUBSTRING(lab_no, :len) AS UNSIGNED)) AS max_seq
             FROM lab_entries
             WHERE organization_id = :org
               AND lab_no LIKE :like_pref",
            [
                'len' => strlen($prefix) + 1,
                'like_pref' => $prefix . '%',
                'org' => $orgId
            ]
        );
        $maxExisting = (int)($row['max_seq'] ?? 0);
        if (isset($settings['next_lab_seq']) && $settings['next_lab_seq'] !== null && (int)$settings['next_lab_seq'] >= 1) {
            $nextSeq = (int)$settings['next_lab_seq'];
        } else {
            $nextSeq = max($maxExisting + 1, 10001);
        }

        $labNo = $prefix . (string)$nextSeq;
        // Guarantee uniqueness within this organization even under concurrent requests
        $foundFree = false;
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $taken = $this->db->fetchOne(
                "SELECT id FROM lab_entries WHERE organization_id = :org AND lab_no = :lab LIMIT 1",
                ['org' => $orgId, 'lab' => $labNo]
            );
            if (!$taken) {
                $foundFree = true;
                break;
            }
            $nextSeq++;
            $labNo = $prefix . (string)$nextSeq;
        }
        if (!$foundFree) {
            $nextSeq = max($nextSeq, $maxExisting + 1);
            $labNo = $prefix . (string)$nextSeq;
        }

        if (!$peekOnly) {
            try {
                $this->db->execute(
                    "UPDATE lab_settings SET next_lab_seq = :nextSeq WHERE organization_id = :org",
                    ['nextSeq' => $nextSeq + 1, 'org' => $orgId]
                );
            } catch (\Throwable $e) {}
        }

        return $labNo;
    }

    public function create(array $data): array
    {
        $id = 'LAB-' . bin2hex(random_bytes(6));
        $orgId = (string)($data['organization_id'] ?? 'ORG-001');
        $normalizedTests = \normalize_tests_list(
            is_array($data['tests'] ?? null) ? $data['tests'] : (string)($data['tests'] ?? ''),
            $orgId
        );
        if (trim($normalizedTests) === '') {
            return ['success' => false, 'error' => 'Please select at least one test before saving.'];
        }

        $rawLabNo = trim((string)($data['lab_no'] ?? ''));
        if ($rawLabNo !== '') {
            $existingLab = $this->db->fetchOne(
                "SELECT id FROM lab_entries WHERE organization_id = :org AND lab_no = :lab LIMIT 1",
                ['org' => $orgId, 'lab' => $rawLabNo]
            );
            if ($existingLab) {
                // Prevent duplicate lab_no collision (e.g. two receptionists submitting the same pre-filled slip #)
                $labNo = $this->generateNextLabNo($orgId, false);
            } else {
                $labNo = $rawLabNo;
                if (preg_match('/(\d+)$/', $rawLabNo, $m)) {
                    $subSeq = (int)$m[1];
                    try {
                        $this->db->execute(
                            "UPDATE lab_settings SET next_lab_seq = :nextSeq WHERE organization_id = :org AND (next_lab_seq IS NULL OR next_lab_seq <= :subSeq)",
                            ['nextSeq' => $subSeq + 1, 'subSeq' => $subSeq, 'org' => $orgId]
                        );
                    } catch (\Throwable $e) {}
                }
            }
        } else {
            $labNo = $this->generateNextLabNo($orgId, false);
        }
        $createdAt = !empty($data['created_at'])
            ? date('Y-m-d H:i:s', strtotime((string)$data['created_at']))
            : (!empty($data['entry_time'])
                ? date('Y-m-d H:i:s', strtotime((string)$data['entry_time']))
                : date('Y-m-d H:i:s'));

        $createdBy = trim((string)($data['created_by'] ?? ''));
        if ($createdBy === '' && function_exists('current_user')) {
            $cu = current_user();
            $createdBy = trim((string)($cu['name'] ?? $cu['id'] ?? ''));
        }

        $sql = "INSERT INTO lab_entries 
                (id, organization_id, branch_id, lab_no, patient_id, patient_name, tests, doctor, route, priority, status, sample_status, amount, paid, discount, branch, clinical_notes, created_by, created_at)
                VALUES 
                (:id, :org_id, :branch_id, :lab_no, :patient_id, :patient_name, :tests, :doctor, :route, :priority, :status, :sample_status, :amount, :paid, :discount, :branch, :clinical_notes, :created_by, :created_at)";

        $ok = $this->db->execute($sql, [
            'id' => $id,
            'org_id' => $orgId,
            'branch_id' => $data['branch_id'] ?? 'BR-GULBERG',
            'lab_no' => $labNo,
            'patient_id' => $data['patient_id'] ?? '',
            'patient_name' => function_exists('format_patient_name')
                ? \format_patient_name('', (string)($data['patient_name'] ?? $data['patient'] ?? ''))
                : ($data['patient_name'] ?? $data['patient'] ?? ''),
            'tests' => $normalizedTests,
            'doctor' => $data['doctor'] ?? 'Walk-in / Self',
            'route' => $data['route'] ?? 'Laboratory — Pathology',
            'priority' => $data['priority'] ?? 'Normal',
            'status' => $data['status'] ?? 'pending',
            'sample_status' => $data['sample_status'] ?? 'pending',
            'amount' => (float)($data['amount'] ?? 0),
            'paid' => (float)($data['paid'] ?? 0),
            'discount' => (float)($data['discount'] ?? 0),
            'branch' => $data['branch'] ?? 'CC-01',
            'clinical_notes' => $data['clinical_notes'] ?? '',
            'created_by' => $createdBy !== '' ? $createdBy : null,
            'created_at' => $createdAt,
        ]);

        if ($ok) {
            $tests = $normalizedTests;
            // Clear any orphaned results rows from a previously deleted order that reused this lab_no
            try {
                $this->db->execute(
                    "DELETE FROM results WHERE lab_no = :lab_no AND organization_id = :org",
                    ['lab_no' => $labNo, 'org' => $orgId]
                );
            } catch (\Throwable $e) {}

            // Build proper parameter sheets (CBC → 13 lines, etc.) — no single junk stub
            if ($tests !== '') {
                (new ResultRepository())->ensureResultsInitialized(
                    $labNo,
                    $tests,
                    (string)($data['patient_name'] ?? $data['patient'] ?? ''),
                    $orgId
                );

                // Auto-route any Imaging / Radiology tests (Ultrasound, X-Ray, ECG, CT, MRI) to imaging_scans
                $this->syncImagingScans($labNo, $tests, $data);

                // If all initialized results have values (e.g. single serology screening tests defaulted to Non Reactive), mark completed
                $initResults = (new ResultRepository())->getResultsByLabNo($labNo, $orgId);
                if (!empty($initResults)) {
                    $allHaveValues = true;
                    foreach ($initResults as $ir) {
                        if ((int)($ir['is_visible'] ?? 1) === 0) continue;
                        $v = trim((string)($ir['value'] ?? ''));
                        if ($v === '' || $v === '-' || $v === '—' || strcasecmp($v, 'pending') === 0) {
                            $allHaveValues = false;
                            break;
                        }
                    }
                    if ($allHaveValues) {
                        $this->updateStatus($labNo, 'completed', null, $orgId);
                    }
                }
            }

            if (($data['sample_status'] ?? '') === 'collected') {
                $this->db->execute(
                    "INSERT INTO samples (id, organization_id, lab_no, patient, sample, status, received_at) VALUES (:id, :org_id, :lab_no, :patient, 'Blood', 'collected', :recv)",
                    [
                        'id' => 'S-' . bin2hex(random_bytes(4)),
                        'org_id' => $orgId,
                        'lab_no' => $labNo,
                        'patient' => $data['patient_name'] ?? '',
                        'recv' => date('Y-m-d H:i'),
                    ]
                );
            }
        }

        return ['success' => $ok, 'lab_no' => $labNo, 'id' => $id];
    }

    public function getByPatientId(string $patientId, ?string $altPatientId = null, ?string $orgId = null): array
    {
        $ids = array_values(array_unique(array_filter([
            trim($patientId),
            trim((string)($altPatientId ?? '')),
        ], static fn (string $v): bool => $v !== '')));
        if ($ids === []) {
            return [];
        }
        $params = [];
        $placeholders = [];
        foreach ($ids as $i => $val) {
            $k = 'pid_' . $i;
            $placeholders[] = ':' . $k;
            $params[$k] = $val;
        }
        $sql = 'SELECT * FROM lab_entries WHERE patient_id IN (' . implode(', ', $placeholders) . ')';
        if ($orgId !== null && $orgId !== '') {
            $sql .= ' AND organization_id = :org_id';
            $params['org_id'] = $orgId;
        }
        $sql .= ' ORDER BY created_at DESC';
        return $this->db->fetchAll($sql, $params);
    }

    public function syncImagingScans(string $labNo, string $tests, array $data): void
    {
        $orgIdVal = (string)($data['organization_id'] ?? 'ORG-001');
        $testArr = \split_tests_string($tests, $orgIdVal);
        $patientNameVal = (string)($data['patient_name'] ?? $data['patient'] ?? 'Unknown');
        $patientIdVal = (string)($data['patient_id'] ?? '');
        $doctorVal = (string)($data['doctor'] ?? 'Walk-in / Self');
        $notesVal = (string)($data['clinical_notes'] ?? '');

        // Calculate accurate proportional breakdown per study to prevent duplicate/inflated billing
        $breakdown = function_exists('allocate_order_breakdown') 
            ? allocate_order_breakdown(array_merge($data, ['tests' => $tests]), $orgIdVal) 
            : ['imaging' => []];
        $imagingItems = $breakdown['imaging'] ?? [];
        $imagingMap = [];
        foreach ($imagingItems as $im) {
            $n = strtolower(trim((string)$im['name']));
            $imagingMap[$n] = $im;
        }

        foreach ($testArr as $singleTest) {
            $deptMeta = get_department_meta($singleTest);
            if (!empty($deptMeta['is_imaging'])) {
                $modality = $deptMeta['name']; // 'Ultrasound', 'X-Ray', 'ECG', 'CT Scan', 'MRI'

                // Find allocated share for this specific scan
                $targetKey = strtolower(trim($singleTest));
                $matchedAlloc = $imagingMap[$targetKey] ?? null;
                if (!$matchedAlloc) {
                    foreach ($imagingMap as $k => $alloc) {
                        if (str_contains($targetKey, $k) || str_contains($k, $targetKey)) {
                            $matchedAlloc = $alloc;
                            break;
                        }
                    }
                }

                $scanAmount = (float)($matchedAlloc['allocated_gross'] ?? 0);
                $scanDiscount = (float)($matchedAlloc['allocated_discount'] ?? 0);
                $scanPaid = (float)($matchedAlloc['allocated_paid'] ?? 0);

                $existingScan = $this->db->fetchOne(
                    "SELECT id FROM imaging_scans WHERE organization_id = :org AND lab_no = :lab_no AND (study = :st OR study LIKE :st_like) LIMIT 1",
                    ['org' => $orgIdVal, 'lab_no' => $labNo, 'st' => $singleTest, 'st_like' => '%' . $singleTest . '%']
                );
                if (!$existingScan) {
                    $scanId = 'IMG-' . bin2hex(random_bytes(5));
                    $prefix = match ($deptMeta['id']) {
                        'ct' => 'CT',
                        'ultrasound' => 'US',
                        'ecg' => 'ECG',
                        'mri' => 'MRI',
                        default => 'XR',
                    };
                    $scanNo = result_repo()->generateNextScanNo($prefix, $orgIdVal);
                    $defTemplate = get_default_imaging_template($singleTest, $deptMeta['id']);

                    try {
                        $this->db->execute(
                            "INSERT INTO imaging_scans (id, organization_id, scan_no, lab_no, patient, patient_id, modality, study, status, scan_date, radiologist, doctor, clinical_notes, findings, impression, amount, paid, discount)
                             VALUES (:id, :org, :scan_no, :lab_no, :patient, :patient_id, :modality, :study, 'pending', :scan_date, :radiologist, :doctor, :notes, :findings, :impression, :amount, :paid, :discount)",
                            [
                                'id' => $scanId,
                                'org' => $orgIdVal,
                                'scan_no' => $scanNo,
                                'lab_no' => $labNo,
                                'patient' => $patientNameVal,
                                'patient_id' => $patientIdVal,
                                'modality' => $modality,
                                'study' => $singleTest,
                                'scan_date' => date('Y-m-d'),
                                'radiologist' => $doctorVal,
                                'doctor' => $doctorVal,
                                'notes' => $notesVal,
                                'findings' => $defTemplate['findings'] ?? '',
                                'impression' => $defTemplate['impression'] ?? '',
                                'amount' => $scanAmount,
                                'paid' => $scanPaid,
                                'discount' => $scanDiscount,
                            ]
                        );
                    } catch (\Throwable $e) {}
                } else {
                    // Update existing scan with accurate split amounts if already present
                    try {
                        $this->db->execute(
                            "UPDATE imaging_scans SET amount = :amount, paid = :paid, discount = :discount WHERE id = :id",
                            [
                                'id' => $existingScan['id'],
                                'amount' => $scanAmount,
                                'paid' => $scanPaid,
                                'discount' => $scanDiscount,
                            ]
                        );
                    } catch (\Throwable $e) {}
                }
            }
        }
    }

    public function updateEntry(string $labNo, array $data, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $fields = [];
        $params = ['lab_no' => $labNo];
        $allowed = [
            'patient_name', 'tests', 'doctor', 'reporting_doctor', 'reporting_doctor_quals', 'reporting_doctor_desig', 'route', 'priority', 'status', 'sample_status',
            'amount', 'paid', 'discount', 'clinical_notes', 'created_at',
            'is_bill_locked', 'bill_locked_at', 'bill_locked_by',
            'is_report_locked', 'report_locked_at', 'report_locked_by'
        ];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $data)) {
                $fields[] = "{$f} = :{$f}";
                if ($f === 'tests') {
                    $params[$f] = \normalize_tests_list((string)$data[$f], $orgId);
                } elseif ($f === 'patient_name' && function_exists('format_patient_name')) {
                    $params[$f] = \format_patient_name('', (string)$data[$f]);
                } elseif ($f === 'created_at') {
                    $params[$f] = date('Y-m-d H:i:s', strtotime((string)$data[$f]));
                } else {
                    $params[$f] = $data[$f];
                }
            }
        }
        if (empty($fields)) return true;
        $orgClause = '';
        if ($orgId !== null && $orgId !== '') {
            $orgClause = ' AND organization_id = :org_id';
            $params['org_id'] = $orgId;
        }
        $ok = $this->db->execute(
            "UPDATE lab_entries SET " . implode(', ', $fields) . " WHERE lab_no = :lab_no{$orgClause}",
            $params
        );
        if ($ok) {
            try {
                $scanUpdates = [];
                $scanParams = ['lab_no' => $labNo];
                if (isset($data['doctor'])) {
                    $scanUpdates[] = 'doctor = :doc';
                    $scanParams['doc'] = $data['doctor'];
                }
                if (isset($data['patient_name'])) {
                    $scanUpdates[] = 'patient = :pname';
                    $scanParams['pname'] = $data['patient_name'];
                }
                if (!empty($scanUpdates)) {
                    $scanOrgClause = '';
                    if ($orgId !== null && $orgId !== '') {
                        $scanOrgClause = ' AND organization_id = :org_id';
                        $scanParams['org_id'] = $orgId;
                    }
                    $this->db->execute("UPDATE imaging_scans SET " . implode(', ', $scanUpdates) . " WHERE lab_no = :lab_no{$scanOrgClause}", $scanParams);
                }
            } catch (\Throwable $e) {}

            if (!empty($data['tests'])) {
                $cur = $this->findByLabNo($labNo, $orgId);
                if ($cur) {
                    $this->syncImagingScans($labNo, (string)$data['tests'], array_merge($cur, $data));
                }
            }
        }
        return $ok;
    }

    public function lockBill(string $labNo, string $by, ?string $orgId = null): bool
    {
        return $this->updateEntry($labNo, [
            'is_bill_locked' => 1,
            'bill_locked_at' => date('Y-m-d H:i:s'),
            'bill_locked_by' => $by,
        ], $orgId);
    }

    public function unlockBill(string $labNo, ?string $orgId = null): bool
    {
        return $this->updateEntry($labNo, [
            'is_bill_locked' => 0,
            'bill_locked_at' => null,
            'bill_locked_by' => null,
        ], $orgId);
    }

    public function lockReport(string $labNo, string $by, ?string $orgId = null): bool
    {
        return $this->updateEntry($labNo, [
            'is_report_locked' => 1,
            'report_locked_at' => date('Y-m-d H:i:s'),
            'report_locked_by' => $by,
        ], $orgId);
    }

    public function unlockReport(string $labNo, ?string $orgId = null): bool
    {
        return $this->updateEntry($labNo, [
            'is_report_locked' => 0,
            'report_locked_at' => null,
            'report_locked_by' => null,
        ], $orgId);
    }

    public function updateStatus(string $labNo, string $status, ?string $sampleStatus = null, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgClause = ($orgId !== null && $orgId !== '') ? ' AND organization_id = :org' : '';
        if ($sampleStatus !== null) {
            $params = ['status' => $status, 'sample_status' => $sampleStatus, 'lab_no' => $labNo];
            if ($orgClause !== '') {
                $params['org'] = $orgId;
            }
            return $this->db->execute(
                "UPDATE lab_entries SET status = :status, sample_status = :sample_status WHERE lab_no = :lab_no{$orgClause}",
                $params
            );
        }
        $params = ['status' => $status, 'lab_no' => $labNo];
        if ($orgClause !== '') {
            $params['org'] = $orgId;
        }
        return $this->db->execute(
            "UPDATE lab_entries SET status = :status WHERE lab_no = :lab_no{$orgClause}",
            $params
        );
    }

    /**
     * Track Sample Lifecycle across the 5 chain milestones:
     * 1. collected (Collection Center)
     * 2. in_transit (Main Lab Transit)
     * 3. testing (Testing / Processing)
     * 4. result_entered (Result Entry)
     * 5. verified (Verified Report Generated)
     */
    public function updateTransitStatus(string $labNo, string $transitStatus, ?string $notes = null, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $params = ['ts' => $transitStatus, 'lab_no' => $labNo];
        $orgClause = '';
        if ($orgId !== null) {
            $orgClause = ' AND organization_id = :org';
            $params['org'] = $orgId;
        }
        return $this->db->execute(
            "UPDATE lab_entries 
             SET transit_status = :ts, transit_updated_at = NOW() 
             WHERE lab_no = :lab_no{$orgClause}",
            $params
        );
    }

    public function countToday(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM lab_entries WHERE organization_id = :org AND DATE(created_at) = CURDATE()",
            ['org' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countPatientsToday(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(DISTINCT patient_id) AS cnt FROM lab_entries WHERE organization_id = :org AND DATE(created_at) = CURDATE()",
            ['org' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countByStatuses(array $statuses, string $orgId = 'ORG-001'): int
    {
        if ($statuses === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $params = array_values($statuses);
        $params[] = $orgId;
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM lab_entries WHERE status IN ({$placeholders}) AND organization_id = ?",
            $params
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countPendingSamples(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM lab_entries WHERE organization_id = :org AND sample_status IN ('pending','collected','home') AND status NOT IN ('completed','verified')",
            ['org' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function sumPaidToday(string $orgId = 'ORG-001'): float
    {
        $row = $this->db->fetchOne(
            "SELECT COALESCE(SUM(paid),0) AS total FROM lab_entries WHERE organization_id = :org AND DATE(created_at) = CURDATE()",
            ['org' => $orgId]
        );
        return (float)($row['total'] ?? 0);
    }

    public function deleteByLabNo(string $labNo, string $orgId = 'ORG-001', bool $allowAnyOrg = false): bool
    {
        $entry = $this->findByLabNo($labNo, $allowAnyOrg ? null : $orgId);
        if (!$entry) {
            return false;
        }
        $targetOrg = (string)($entry['organization_id'] ?? $orgId);
        if (!$allowAnyOrg && $targetOrg !== $orgId) {
            return false;
        }
        $canonicalLabNo = (string)($entry['lab_no'] ?? $labNo);

        $this->db->execute('DELETE FROM results WHERE lab_no = :lab_no AND organization_id = :org', ['lab_no' => $canonicalLabNo, 'org' => $targetOrg]);
        $this->db->execute('DELETE FROM samples WHERE lab_no = :lab_no AND organization_id = :org', ['lab_no' => $canonicalLabNo, 'org' => $targetOrg]);
        $this->db->execute('DELETE FROM imaging_scans WHERE lab_no = :lab_no AND organization_id = :org', ['lab_no' => $canonicalLabNo, 'org' => $targetOrg]);
        try {
            $this->db->execute('DELETE FROM due_payments WHERE lab_no = :lab_no AND organization_id = :org', ['lab_no' => $canonicalLabNo, 'org' => $targetOrg]);
        } catch (\Throwable $e) {}
        $this->db->execute('DELETE FROM lab_entry_tests WHERE lab_entry_id = :id', ['id' => $entry['id']]);

        return $this->db->execute(
            'DELETE FROM lab_entries WHERE lab_no = :lab_no AND organization_id = :org',
            ['lab_no' => $canonicalLabNo, 'org' => $targetOrg]
        );
    }

    public function searchEntries(string $orgId = 'ORG-001', string $q = '', ?string $dateFrom = null, ?string $dateTo = null, ?string $branchId = null, int $limit = 200): array
    {
        $sql = 'SELECT * FROM lab_entries WHERE organization_id = :org';
        $params = ['org' => $orgId];

        if ($branchId !== null && $branchId !== '') {
            $sql .= ' AND (branch_id = :branch OR branch = :branch2)';
            $params['branch'] = $branchId;
            $params['branch2'] = $branchId;
        }
        if ($q !== '') {
            $sql .= ' AND (lab_no LIKE :q OR patient_name LIKE :q OR patient_id LIKE :q OR doctor LIKE :q OR tests LIKE :q)';
            $params['q'] = '%' . $q . '%';
        }
        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= ' AND DATE(created_at) >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== null && $dateTo !== '') {
            $sql .= ' AND DATE(created_at) <= :date_to';
            $params['date_to'] = $dateTo;
        }

        $sql .= " ORDER BY created_at DESC LIMIT " . (int)$limit;
        return $this->db->fetchAll($sql, $params);
    }
}
