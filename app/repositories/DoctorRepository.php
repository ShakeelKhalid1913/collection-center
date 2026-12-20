<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class DoctorRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->ensureTable();
    }

    public function ensureTable(): void
    {
        static $checked = false;
        if ($checked || !$this->db->isConnected()) {
            return;
        }
        $pdo = $this->db->getPdo();
        if ($pdo === null) {
            return;
        }
        $checked = true;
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
    }

    public function getAll(?string $orgId = null, bool $activeOnly = true): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $sql = 'SELECT * FROM doctors WHERE organization_id = :org';
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY updated_at DESC, name ASC';
        return $this->db->fetchAll($sql, ['org' => $orgId]);
    }

    public function getNames(?string $orgId = null, bool $activeOnly = true): array
    {
        $rows = $this->getAll($orgId, $activeOnly);
        $names = [];
        foreach ($rows as $r) {
            $n = trim((string)($r['name'] ?? ''));
            if ($n !== '') {
                $names[] = $n;
            }
        }
        return $names;
    }

    public function recordName(string $name, ?string $orgId = null): bool
    {
        $clean = trim($name);
        $lower = strtolower($clean);
        if ($clean === '' || str_starts_with($lower, 'walk-in') || $lower === 'self' || $lower === 'opd') {
            return false;
        }
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');

        return $this->db->execute(
            'INSERT INTO doctors (organization_id, name, is_active)
             VALUES (:org, :name, 1)
             ON DUPLICATE KEY UPDATE
                is_active = 1,
                updated_at = NOW()',
            ['org' => $orgId, 'name' => $clean]
        );
    }

    public function find(int $id, string $orgId): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM doctors WHERE id = :id AND organization_id = :org LIMIT 1',
            ['id' => $id, 'org' => $orgId]
        );
    }

    public function getUsageCounts(string $orgId): array
    {
        $counts = [];
        try {
            $rows = $this->db->fetchAll(
                "SELECT LOWER(TRIM(doctor)) AS k, COUNT(*) AS cnt
                 FROM lab_entries
                 WHERE organization_id = :org AND doctor IS NOT NULL AND TRIM(doctor) != ''
                 GROUP BY LOWER(TRIM(doctor))",
                ['org' => $orgId]
            );
            foreach ($rows as $r) {
                $counts[(string)$r['k']] = (int)$r['cnt'];
            }
        } catch (\Throwable $ignored) {}
        return $counts;
    }

    public function create(array $data): array
    {
        $orgId = trim((string)($data['organization_id'] ?? 'ORG-001')) ?: 'ORG-001';
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'Doctor name is required.'];
        }

        $exists = $this->db->fetchOne(
            'SELECT id FROM doctors WHERE organization_id = :org AND LOWER(TRIM(name)) = LOWER(TRIM(:name)) LIMIT 1',
            ['org' => $orgId, 'name' => $name]
        );
        if ($exists) {
            return ['success' => false, 'error' => "Doctor '{$name}' already exists in this organization."];
        }

        $ok = $this->db->execute(
            'INSERT INTO doctors (organization_id, name, specialty, phone, opd_fee, commission_percent, is_active)
             VALUES (:org, :name, :specialty, :phone, :opd_fee, :comm, :active)',
            [
                'org' => $orgId,
                'name' => $name,
                'specialty' => trim((string)($data['specialty'] ?? '')) ?: null,
                'phone' => trim((string)($data['phone'] ?? '')) ?: null,
                'opd_fee' => (float)($data['opd_fee'] ?? 0),
                'comm' => (float)($data['commission_percent'] ?? 0),
                'active' => !empty($data['is_active']) ? 1 : 0,
            ]
        );

        return ['success' => $ok];
    }

    private function reassignDoctorReferences(string $orgId, string $oldName, string $targetName): void
    {
        if (trim($oldName) === '' || strcasecmp(trim($oldName), trim($targetName)) === 0) {
            return;
        }
        $params = ['new_name' => $targetName, 'org' => $orgId, 'old_name' => $oldName];

        $queries = [
            "UPDATE lab_entries SET doctor = :new_name WHERE organization_id = :org AND LOWER(TRIM(doctor)) = LOWER(TRIM(:old_name))",
            "UPDATE patients SET referring_doctor = :new_name WHERE organization_id = :org AND LOWER(TRIM(referring_doctor)) = LOWER(TRIM(:old_name))",
            "UPDATE patients SET emergency_name = :new_name WHERE organization_id = :org AND LOWER(TRIM(emergency_name)) = LOWER(TRIM(:old_name))",
            "UPDATE imaging_scans SET doctor = :new_name WHERE organization_id = :org AND LOWER(TRIM(doctor)) = LOWER(TRIM(:old_name))",
            "UPDATE opd_slips SET doctor_name = :new_name WHERE organization_id = :org AND LOWER(TRIM(doctor_name)) = LOWER(TRIM(:old_name))",
        ];
        foreach ($queries as $sql) {
            try {
                $this->db->execute($sql, $params);
            } catch (\Throwable $ignored) {}
        }
    }

    public function updateDoctor(int $id, string $orgId, array $data, string $reassignMode = 'rename', string $replaceWith = ''): array
    {
        $existing = $this->find($id, $orgId);
        if (!$existing) {
            return ['success' => false, 'error' => 'Doctor not found.'];
        }
        $oldName = (string)$existing['name'];
        $newName = trim((string)($data['name'] ?? ''));
        if ($newName === '') {
            return ['success' => false, 'error' => 'Doctor name is required.'];
        }

        $dup = $this->db->fetchOne(
            'SELECT id FROM doctors WHERE organization_id = :org AND LOWER(TRIM(name)) = LOWER(TRIM(:name)) AND id != :id LIMIT 1',
            ['org' => $orgId, 'name' => $newName, 'id' => $id]
        );
        if ($dup) {
            return ['success' => false, 'error' => "Another doctor named '{$newName}' already exists."];
        }

        $ok = $this->db->execute(
            'UPDATE doctors
             SET name = :name, specialty = :specialty, phone = :phone, opd_fee = :opd_fee, commission_percent = :comm, is_active = :active
             WHERE id = :id AND organization_id = :org',
            [
                'id' => $id,
                'org' => $orgId,
                'name' => $newName,
                'specialty' => trim((string)($data['specialty'] ?? '')) ?: null,
                'phone' => trim((string)($data['phone'] ?? '')) ?: null,
                'opd_fee' => (float)($data['opd_fee'] ?? 0),
                'comm' => (float)($data['commission_percent'] ?? 0),
                'active' => !empty($data['is_active']) ? 1 : 0,
            ]
        );

        if ($ok) {
            if ($reassignMode === 'walkin') {
                $this->reassignDoctorReferences($orgId, $oldName, 'Walk-in / Self');
            } elseif ($reassignMode === 'replace' && trim($replaceWith) !== '') {
                $this->reassignDoctorReferences($orgId, $oldName, trim($replaceWith));
            } elseif (strcasecmp($oldName, $newName) !== 0) {
                $this->reassignDoctorReferences($orgId, $oldName, $newName);
                try {
                    $this->db->execute(
                        "UPDATE doctor_shares SET doctor_name = :new_name WHERE organization_id = :org AND LOWER(TRIM(doctor_name)) = LOWER(TRIM(:old_name))",
                        ['new_name' => $newName, 'org' => $orgId, 'old_name' => $oldName]
                    );
                } catch (\Throwable $ignored) {}
            }
        }

        return ['success' => $ok];
    }

    public function deleteDoctor(int $id, string $orgId, string $reassignMode = 'walkin', string $replaceWith = ''): array
    {
        $existing = $this->find($id, $orgId);
        if (!$existing) {
            return ['success' => false, 'error' => 'Doctor not found.'];
        }
        $oldName = (string)$existing['name'];

        $targetName = 'Walk-in / Self';
        if ($reassignMode === 'replace' && trim($replaceWith) !== '' && strcasecmp(trim($replaceWith), $oldName) !== 0) {
            $targetName = trim($replaceWith);
        }

        $this->reassignDoctorReferences($orgId, $oldName, $targetName);

        try {
            $this->db->execute(
                "DELETE FROM doctor_shares WHERE organization_id = :org AND LOWER(TRIM(doctor_name)) = LOWER(TRIM(:old_name))",
                ['org' => $orgId, 'old_name' => $oldName]
            );
        } catch (\Throwable $ignored) {}

        $ok = $this->db->execute(
            'DELETE FROM doctors WHERE id = :id AND organization_id = :org',
            ['id' => $id, 'org' => $orgId]
        );

        return ['success' => $ok, 'reassigned_to' => $targetName];
    }
}
