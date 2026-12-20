<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class DoctorShareRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->ensureTable();
    }

    private function ensureTable(): void
    {
        if (!$this->db->isConnected()) {
            return;
        }
        $pdo = $this->db->getPdo();
        if ($pdo === null) {
            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS doctor_shares (
            id                  VARCHAR(64) PRIMARY KEY,
            organization_id     VARCHAR(64) NOT NULL,
            doctor_name         VARCHAR(255) NOT NULL,
            department          VARCHAR(32) NOT NULL DEFAULT 'laboratory',
            share_type          VARCHAR(16) NOT NULL DEFAULT 'percent',
            commission_percent  DECIMAL(5,2) NOT NULL DEFAULT 0,
            fixed_amount        DECIMAL(12,2) NOT NULL DEFAULT 0,
            notes               TEXT,
            is_active           TINYINT(1) DEFAULT 1,
            created_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_doctor_shares_org (organization_id),
            UNIQUE KEY uq_doctor_share_org_name_dept (organization_id, doctor_name, department)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        static $migrated = false;
        if (!$migrated) {
            $migrated = true;
            try {
                $cols = array_column($pdo->query("SHOW COLUMNS FROM doctor_shares")->fetchAll(\PDO::FETCH_ASSOC), 'Field');
                if (!in_array('department', $cols, true)) {
                    $pdo->exec("ALTER TABLE doctor_shares ADD COLUMN department VARCHAR(32) NOT NULL DEFAULT 'laboratory' AFTER doctor_name");
                }
                if (!in_array('share_type', $cols, true)) {
                    $pdo->exec("ALTER TABLE doctor_shares ADD COLUMN share_type VARCHAR(16) NOT NULL DEFAULT 'percent' AFTER department");
                }
                if (!in_array('fixed_amount', $cols, true)) {
                    $pdo->exec("ALTER TABLE doctor_shares ADD COLUMN fixed_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER commission_percent");
                }
                $oldIdx = $pdo->query("SHOW INDEX FROM doctor_shares WHERE Key_name = 'uq_doctor_share_org_name'")->fetchAll();
                if (!empty($oldIdx)) {
                    $pdo->exec("ALTER TABLE doctor_shares DROP INDEX uq_doctor_share_org_name");
                }
                $newIdx = $pdo->query("SHOW INDEX FROM doctor_shares WHERE Key_name = 'uq_doctor_share_org_name_dept'")->fetchAll();
                if (empty($newIdx)) {
                    $pdo->exec("ALTER TABLE doctor_shares ADD UNIQUE KEY uq_doctor_share_org_name_dept (organization_id, doctor_name, department)");
                }
            } catch (\Throwable $ignored) {}
        }
    }

    public function getAll(?string $orgId = null): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        return $this->db->fetchAll(
            'SELECT * FROM doctor_shares WHERE organization_id = ? ORDER BY doctor_name ASC',
            [$orgId]
        );
    }

    public function find(string $id, ?string $orgId = null): ?array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        return $this->db->fetchOne('SELECT * FROM doctor_shares WHERE id = :id AND organization_id = :org_id LIMIT 1', ['id' => $id, 'org_id' => $orgId]);
    }

    public function save(array $data): bool
    {
        $id = trim((string)($data['id'] ?? ''));
        $orgId = $data['organization_id'] ?? 'ORG-001';
        $name = trim((string)($data['doctor_name'] ?? ''));
        $dept = strtolower(trim((string)($data['department'] ?? 'laboratory')));
        if (!in_array($dept, ['laboratory', 'radiology'], true)) {
            $dept = 'laboratory';
        }
        $shareType = strtolower(trim((string)($data['share_type'] ?? 'percent')));
        if (!in_array($shareType, ['percent', 'fixed'], true)) {
            $shareType = 'percent';
        }
        $percent = (float)($data['commission_percent'] ?? 0);
        $fixedAmount = (float)($data['fixed_amount'] ?? 0);
        $notes = (string)($data['notes'] ?? '');
        $active = !empty($data['is_active']) ? 1 : 0;

        if ($name === '') {
            return false;
        }

        if ($id !== '') {
            return $this->db->execute(
                'UPDATE doctor_shares
                 SET doctor_name = :doctor_name, department = :department, share_type = :share_type,
                     commission_percent = :commission_percent, fixed_amount = :fixed_amount, notes = :notes, is_active = :is_active
                 WHERE id = :id AND organization_id = :org_id',
                [
                    'id' => $id,
                    'org_id' => $orgId,
                    'doctor_name' => $name,
                    'department' => $dept,
                    'share_type' => $shareType,
                    'commission_percent' => $percent,
                    'fixed_amount' => $fixedAmount,
                    'notes' => $notes,
                    'is_active' => $active,
                ]
            );
        }

        $newId = 'DS-' . bin2hex(random_bytes(5));
        return $this->db->execute(
            'INSERT INTO doctor_shares (id, organization_id, doctor_name, department, share_type, commission_percent, fixed_amount, notes, is_active)
             VALUES (:id, :org_id, :doctor_name, :department, :share_type, :commission_percent, :fixed_amount, :notes, :is_active)
             ON DUPLICATE KEY UPDATE
                share_type = VALUES(share_type),
                commission_percent = VALUES(commission_percent),
                fixed_amount = VALUES(fixed_amount),
                notes = VALUES(notes),
                is_active = VALUES(is_active)',
            [
                'id' => $newId,
                'org_id' => $orgId,
                'doctor_name' => $name,
                'department' => $dept,
                'share_type' => $shareType,
                'commission_percent' => $percent,
                'fixed_amount' => $fixedAmount,
                'notes' => $notes,
                'is_active' => $active,
            ]
        );
    }

    /**
     * Return active share rules grouped by department ('laboratory' / 'radiology') and lowercase doctor name.
     */
    public function getShareMap(string $orgId = 'ORG-001'): array
    {
        $map = ['laboratory' => [], 'radiology' => []];
        foreach ($this->getAll($orgId) as $s) {
            if (!(int)($s['is_active'] ?? 1)) {
                continue;
            }
            $dept = strtolower(trim((string)($s['department'] ?? 'laboratory')));
            if (!isset($map[$dept])) {
                $dept = 'laboratory';
            }
            $key = mb_strtolower(trim((string)$s['doctor_name']));
            if ($key === '') {
                continue;
            }
            $map[$dept][$key] = [
                'share_type' => (string)($s['share_type'] ?? 'percent'),
                'commission_percent' => (float)($s['commission_percent'] ?? 0),
                'fixed_amount' => (float)($s['fixed_amount'] ?? 0),
            ];
        }
        return $map;
    }

    public static function calculateShare(?array $rule, float $amount, int $count = 1): float
    {
        if (!$rule) {
            return 0.0;
        }
        if (($rule['share_type'] ?? 'percent') === 'fixed') {
            return round(((float)($rule['fixed_amount'] ?? 0)) * max(1, $count), 0);
        }
        return round(($amount * (float)($rule['commission_percent'] ?? 0)) / 100, 0);
    }

    public function delete(string $id, string $orgId = 'ORG-001'): bool
    {
        return $this->db->execute(
            'DELETE FROM doctor_shares WHERE id = :id AND organization_id = :org',
            ['id' => $id, 'org' => $orgId]
        );
    }

    /**
     * Compute per-visit department-filtered gross, collected, and doctor share.
     *
     * @return array{include:bool,gross:float,collected:float,share:float}
     */
    private function computeVisitMetrics(string $orgId, string $doctor, string $tests, float $amount, float $discount, float $paid, array $shareMap, string $defaultDept = 'laboratory', string $deptFilter = 'all'): array
    {
        $deptFilter = strtolower(trim($deptFilter));
        if (!in_array($deptFilter, ['all', 'laboratory', 'radiology'], true)) {
            $deptFilter = 'all';
        }

        $docKey = mb_strtolower(trim($doctor));
        $labRule = $docKey !== '' ? ($shareMap['laboratory'][$docKey] ?? null) : null;
        $radRule = $docKey !== '' ? ($shareMap['radiology'][$docKey] ?? null) : null;

        if ($defaultDept === 'radiology') {
            if ($deptFilter === 'laboratory') {
                return ['include' => false, 'gross' => 0.0, 'collected' => 0.0, 'share' => 0.0];
            }
            $share = ($paid > 0) ? self::calculateShare($radRule ?? $labRule, $paid, 1) : 0.0;
            return ['include' => true, 'gross' => $amount, 'collected' => $paid, 'share' => $share];
        }

        if (function_exists('allocate_order_breakdown') && trim($tests) !== '') {
            $bd = allocate_order_breakdown([
                'tests' => $tests,
                'amount' => $amount,
                'discount' => $discount,
                'paid' => $paid,
            ], $orgId);

            if (!empty($bd['items'])) {
                $hasLab = !empty($bd['lab']['has_lab']);
                $labGross = (float)($bd['lab']['gross'] ?? 0.0);
                $labPaid = (float)($bd['lab']['paid'] ?? 0.0);
                $labShare = ($hasLab && $labPaid > 0 && $labRule) ? self::calculateShare($labRule, $labPaid, 1) : 0.0;

                $radGross = 0.0;
                $radPaid = 0.0;
                $radCount = 0;
                foreach ($bd['items'] as $it) {
                    $itDept = strtolower(trim((string)($it['department'] ?? 'Laboratory')));
                    if ($itDept !== 'laboratory' && !str_contains($itDept, 'lab') && !str_contains($itDept, 'path')) {
                        $radGross += (float)($it['allocated_gross'] ?? 0.0);
                        $radPaid += (float)($it['allocated_paid'] ?? 0.0);
                        $radCount++;
                    }
                }
                $hasRad = ($radCount > 0);
                $radShare = ($hasRad && $radPaid > 0 && $radRule) ? self::calculateShare($radRule, $radPaid, $radCount) : 0.0;

                if ($deptFilter === 'laboratory') {
                    if (!$hasLab) {
                        return ['include' => false, 'gross' => 0.0, 'collected' => 0.0, 'share' => 0.0];
                    }
                    return ['include' => true, 'gross' => $labGross, 'collected' => $labPaid, 'share' => round($labShare, 0)];
                }
                if ($deptFilter === 'radiology') {
                    if (!$hasRad) {
                        return ['include' => false, 'gross' => 0.0, 'collected' => 0.0, 'share' => 0.0];
                    }
                    return ['include' => true, 'gross' => $radGross, 'collected' => $radPaid, 'share' => round($radShare, 0)];
                }
                return ['include' => true, 'gross' => $amount, 'collected' => $paid, 'share' => round($labShare + $radShare, 0)];
            }
        }

        if ($deptFilter === 'radiology') {
            return ['include' => false, 'gross' => 0.0, 'collected' => 0.0, 'share' => 0.0];
        }
        $share = ($paid > 0) ? self::calculateShare($labRule ?? $radRule, $paid, 1) : 0.0;
        return ['include' => true, 'gross' => $amount, 'collected' => $paid, 'share' => $share];
    }

    /**
     * Summarize referral commission from lab & radiology entries grouped by doctor.
     */
    public function commissionSummary(string $orgId = 'ORG-001', ?string $dateFrom = null, ?string $dateTo = null, ?string $selectedDoctor = null, string $deptFilter = 'all'): array
    {
        $deptFilter = strtolower(trim($deptFilter));
        if (!in_array($deptFilter, ['all', 'laboratory', 'radiology'], true)) {
            $deptFilter = 'all';
        }
        $shareMap = $this->getShareMap($orgId);

        $sql = 'SELECT le.doctor, le.tests, le.amount, le.discount,
                       GREATEST(COALESCE(le.paid, 0), COALESCE(dp.dp_paid, 0)) AS paid,
                       \'laboratory\' AS source_dept
                FROM lab_entries le
                LEFT JOIN (
                    SELECT lab_no, organization_id, SUM(amount_paid) AS dp_paid
                    FROM due_payments
                    GROUP BY lab_no, organization_id
                ) dp ON dp.lab_no = le.lab_no AND dp.organization_id = le.organization_id
                WHERE le.organization_id = :org';
        $params = ['org' => $orgId];
        if ($dateFrom) {
            $sql .= ' AND DATE(le.created_at) >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo) {
            $sql .= ' AND DATE(le.created_at) <= :date_to';
            $params['date_to'] = $dateTo;
        }
        if ($selectedDoctor !== null && $selectedDoctor !== '' && $selectedDoctor !== 'all') {
            $sql .= ' AND LOWER(TRIM(le.doctor)) = LOWER(TRIM(:sel_doc))';
            $params['sel_doc'] = $selectedDoctor;
        }

        $rows = $this->db->fetchAll($sql, $params);

        // Also include standalone radiology/service entries not tied to lab_entries
        if ($deptFilter !== 'laboratory') {
            $svcSql = 'SELECT se.doctor, se.study AS tests, COALESCE(se.amount, 0) AS amount,
                              COALESCE(se.discount, 0) AS discount, COALESCE(se.paid, 0) AS paid,
                              \'radiology\' AS source_dept
                       FROM service_entries se
                       WHERE se.organization_id = :org AND (se.lab_no IS NULL OR se.lab_no = \'\')';
            $svcParams = ['org' => $orgId];
            if ($dateFrom) {
                $svcSql .= ' AND DATE(se.created_at) >= :date_from';
                $svcParams['date_from'] = $dateFrom;
            }
            if ($dateTo) {
                $svcSql .= ' AND DATE(se.created_at) <= :date_to';
                $svcParams['date_to'] = $dateTo;
            }
            if ($selectedDoctor !== null && $selectedDoctor !== '' && $selectedDoctor !== 'all') {
                $svcSql .= ' AND LOWER(TRIM(se.doctor)) = LOWER(TRIM(:sel_doc))';
                $svcParams['sel_doc'] = $selectedDoctor;
            }
            try {
                $svcRows = $this->db->fetchAll($svcSql, $svcParams);
                $rows = array_merge($rows, $svcRows);
            } catch (\Throwable $ignored) {}
        }

        $grouped = [];
        foreach ($rows as $row) {
            $doctor = trim((string)($row['doctor'] ?? '')) ?: 'Walk-in / Self';
            $amt = (float)($row['amount'] ?? 0);
            $disc = (float)($row['discount'] ?? 0);
            $paid = (float)($row['paid'] ?? 0);

            $m = $this->computeVisitMetrics(
                $orgId,
                $doctor,
                (string)($row['tests'] ?? ''),
                $amt,
                $disc,
                $paid,
                $shareMap,
                (string)($row['source_dept'] ?? 'laboratory'),
                $deptFilter
            );
            if (!$m['include']) {
                continue;
            }

            $key = mb_strtolower($doctor);
            if (!isset($grouped[$key])) {
                $labRule = $shareMap['laboratory'][$key] ?? null;
                $radRule = $shareMap['radiology'][$key] ?? null;
                $primaryRule = $deptFilter === 'radiology'
                    ? ($radRule ?? $labRule)
                    : ($deptFilter === 'laboratory' ? $labRule : ($labRule ?? $radRule));
                $grouped[$key] = [
                    'doctor' => $doctor,
                    'visits' => 0,
                    'gross' => 0.0,
                    'collected' => 0.0,
                    'commission_percent' => (float)($primaryRule['commission_percent'] ?? 0.0),
                    'commission_amount' => 0.0,
                    'configured' => $deptFilter === 'radiology'
                        ? ($radRule !== null)
                        : ($deptFilter === 'laboratory' ? ($labRule !== null) : ($labRule !== null || $radRule !== null)),
                ];
            }
            $grouped[$key]['visits']++;
            $grouped[$key]['gross'] += $m['gross'];
            $grouped[$key]['collected'] += $m['collected'];
            $grouped[$key]['commission_amount'] += $m['share'];
        }

        $out = array_values($grouped);
        usort($out, static fn(array $a, array $b): int => $b['collected'] <=> $a['collected']);
        return $out;
    }

    /**
     * Get detailed visit entries for a specific doctor.
     */
    public function getDoctorVisits(string $orgId, string $doctor, ?string $dateFrom = null, ?string $dateTo = null, string $deptFilter = 'all'): array
    {
        $deptFilter = strtolower(trim($deptFilter));
        if (!in_array($deptFilter, ['all', 'laboratory', 'radiology'], true)) {
            $deptFilter = 'all';
        }
        $shareMap = $this->getShareMap($orgId);

        $sql = 'SELECT le.id, le.lab_no, le.patient_id, le.patient_name, le.tests, le.amount,
                       GREATEST(COALESCE(le.paid, 0), COALESCE(dp.dp_paid, 0)) AS paid,
                       le.discount, le.created_at, \'laboratory\' AS source_dept
                FROM lab_entries le
                LEFT JOIN (
                    SELECT lab_no, organization_id, SUM(amount_paid) AS dp_paid
                    FROM due_payments
                    GROUP BY lab_no, organization_id
                ) dp ON dp.lab_no = le.lab_no AND dp.organization_id = le.organization_id
                WHERE le.organization_id = :org AND LOWER(TRIM(le.doctor)) = LOWER(TRIM(:doc))';
        $params = ['org' => $orgId, 'doc' => $doctor];
        if ($dateFrom) {
            $sql .= ' AND DATE(le.created_at) >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo) {
            $sql .= ' AND DATE(le.created_at) <= :date_to';
            $params['date_to'] = $dateTo;
        }
        $sql .= ' ORDER BY le.created_at DESC';
        $rows = $this->db->fetchAll($sql, $params);

        if ($deptFilter !== 'laboratory') {
            $svcSql = 'SELECT se.id, se.slip_no AS lab_no, se.patient_id, se.patient_name, se.study AS tests,
                              COALESCE(se.amount, 0) AS amount, COALESCE(se.paid, 0) AS paid,
                              COALESCE(se.discount, 0) AS discount, se.created_at, \'radiology\' AS source_dept
                       FROM service_entries se
                       WHERE se.organization_id = :org
                         AND (se.lab_no IS NULL OR se.lab_no = \'\')
                         AND LOWER(TRIM(se.doctor)) = LOWER(TRIM(:doc))';
            $svcParams = ['org' => $orgId, 'doc' => $doctor];
            if ($dateFrom) {
                $svcSql .= ' AND DATE(se.created_at) >= :date_from';
                $svcParams['date_from'] = $dateFrom;
            }
            if ($dateTo) {
                $svcSql .= ' AND DATE(se.created_at) <= :date_to';
                $svcParams['date_to'] = $dateTo;
            }
            try {
                $svcRows = $this->db->fetchAll($svcSql, $svcParams);
                $rows = array_merge($rows, $svcRows);
            } catch (\Throwable $ignored) {}
        }

        $filtered = [];
        foreach ($rows as $r) {
            $m = $this->computeVisitMetrics(
                $orgId,
                $doctor,
                (string)($r['tests'] ?? ''),
                (float)($r['amount'] ?? 0),
                (float)($r['discount'] ?? 0),
                (float)($r['paid'] ?? 0),
                $shareMap,
                (string)($r['source_dept'] ?? 'laboratory'),
                $deptFilter
            );
            if (!$m['include']) {
                continue;
            }
            $r['amount'] = $m['gross'];
            $r['paid'] = $m['collected'];
            $r['doctor_share'] = $m['share'];
            $filtered[] = $r;
        }

        usort($filtered, static fn(array $a, array $b): int => strcmp((string)$b['created_at'], (string)$a['created_at']));
        return $filtered;
    }
}
