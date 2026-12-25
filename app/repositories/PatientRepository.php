<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class PatientRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        self::cleanupDuplicateTitles($this->db);
    }

    /**
     * Auto-repair any existing DB records with duplicated title prefixes
     * (e.g. patients with title='Mr' & full_name='Mr Kumail', or lab_entries with 'Mr Mr Kumail' / 'Miss Miss Razia').
     */
    public static function cleanupDuplicateTitles(Database $db): void
    {
        static $ran = false;
        if ($ran || !$db->isConnected() || !function_exists('strip_patient_title_prefix')) {
            return;
        }
        $ran = true;

        $titleRe = '^(Mr|Mrs|Ms|Miss|Dr|Baby|Master|Mst|Prof)\\.?[[:space:]]+';
        $dupRe = '^(Mr|Mrs|Ms|Miss|Dr|Baby|Master|Mst|Prof)\\.?[[:space:]]+(Mr|Mrs|Ms|Miss|Dr|Baby|Master|Mst|Prof)\\.?[[:space:]]+';

        try {
            $dirtyPatients = $db->fetchAll(
                "SELECT id, title, full_name FROM patients
                 WHERE (title IS NOT NULL AND TRIM(title) != '' AND full_name REGEXP :t_re)
                    OR full_name REGEXP :d_re
                 LIMIT 500",
                ['t_re' => $titleRe, 'd_re' => $dupRe]
            );
            foreach ($dirtyPatients as $p) {
                $t = trim((string)($p['title'] ?? ''));
                $orig = (string)($p['full_name'] ?? '');
                $clean = \strip_patient_title_prefix($orig, $t !== '' ? $t : null);
                if ($clean !== '' && $clean !== $orig) {
                    $db->execute("UPDATE patients SET full_name = :n WHERE id = :id", ['n' => $clean, 'id' => $p['id']]);
                }
            }
        } catch (\Throwable $ignored) {}

        foreach ([
            ['table' => 'lab_entries', 'col' => 'patient_name'],
            ['table' => 'imaging_scans', 'col' => 'patient'],
            ['table' => 'due_payments', 'col' => 'patient_name'],
        ] as $target) {
            try {
                $tbl = $target['table'];
                $col = $target['col'];
                $rows = $db->fetchAll(
                    "SELECT id, {$col} AS pname FROM {$tbl} WHERE {$col} REGEXP :d_re LIMIT 500",
                    ['d_re' => $dupRe]
                );
                foreach ($rows as $r) {
                    $orig = (string)($r['pname'] ?? '');
                    $clean = \format_patient_name('', $orig);
                    if ($clean !== '' && $clean !== $orig) {
                        $db->execute("UPDATE {$tbl} SET {$col} = :n WHERE id = :id", ['n' => $clean, 'id' => $r['id']]);
                    }
                }
            } catch (\Throwable $ignored) {}
        }
    }

    public function getAll(?string $orgId = null, int $limit = 100): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        return $this->db->fetchAll(
            "SELECT * FROM patients WHERE organization_id = ? ORDER BY created_at DESC LIMIT " . (int)$limit,
            [$orgId]
        );
    }

    public function findById(string $id, ?string $orgId = null): ?array
    {
        if ($orgId === null && function_exists('current_user')) {
            $user = current_user();
            if (!empty($user['organization_id']) && empty($user['is_super_admin'])) {
                $orgId = $user['organization_id'];
            }
        }

        $isDigits = ($id !== '' && ctype_digit($id));
        if ($orgId !== null && $orgId !== '') {
            if ($isDigits) {
                return $this->db->fetchOne(
                    "SELECT * FROM patients
                     WHERE (patient_no = :patient_no OR id = :id_int)
                       AND organization_id = :org_id
                     ORDER BY (patient_no = :patient_no_prio) DESC
                     LIMIT 1",
                    ['id_int' => (int)$id, 'patient_no' => $id, 'patient_no_prio' => $id, 'org_id' => $orgId]
                );
            }
            return $this->db->fetchOne(
                "SELECT * FROM patients
                 WHERE patient_no = :patient_no
                   AND organization_id = :org_id
                 LIMIT 1",
                ['patient_no' => $id, 'org_id' => $orgId]
            );
        }

        if ($isDigits) {
            return $this->db->fetchOne(
                "SELECT * FROM patients
                 WHERE patient_no = :patient_no OR id = :id_int
                 ORDER BY (patient_no = :patient_no_prio) DESC
                 LIMIT 1",
                ['id_int' => (int)$id, 'patient_no' => $id, 'patient_no_prio' => $id]
            );
        }
        return $this->db->fetchOne(
            "SELECT * FROM patients WHERE patient_no = :patient_no LIMIT 1",
            ['patient_no' => $id]
        );
    }

    public function search(string $query, ?string $orgId = null): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $like = '%' . $query . '%';
        $sql = "SELECT * FROM patients 
                WHERE organization_id = :org_id 
                AND (
                    full_name LIKE :q_name
                    OR phone LIKE :q_phone
                    OR cnic LIKE :q_cnic
                    OR patient_no LIKE :q_mr
                    OR id LIKE :q_id
                )
                ORDER BY created_at DESC LIMIT 30";

        return $this->db->fetchAll($sql, [
            'org_id' => $orgId,
            'q_name' => $like,
            'q_phone' => $like,
            'q_cnic' => $like,
            'q_mr' => $like,
            'q_id' => $like,
        ]);
    }

    public function countAll(?string $orgId = null): int
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM patients WHERE organization_id = :org_id",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    private function ensureReferringDoctorColumn(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        try {
            $cols = $this->db->fetchAll("SHOW COLUMNS FROM patients LIKE 'referring_doctor'");
            if (empty($cols)) {
                $this->db->execute("ALTER TABLE patients ADD COLUMN referring_doctor VARCHAR(255) NULL AFTER emergency_phone");
            }
        } catch (\Throwable $e) {}
    }

    public function getNextMrNumber(string $orgId): string
    {
        try {
            $row = $this->db->fetchOne(
                "SELECT MAX(CAST(patient_no AS UNSIGNED)) AS max_seq
                 FROM patients
                 WHERE organization_id = :org_id
                   AND patient_no REGEXP '^[0-9]+$'",
                ['org_id' => $orgId]
            );
            $maxSeq = (int)($row['max_seq'] ?? 0);
            if ($maxSeq >= 1000) {
                return (string)($maxSeq + 1);
            }
            return '1001';
        } catch (\Throwable $e) {
            return '1001';
        }
    }

    private function getNextPatientId(): string
    {
        try {
            $row = $this->db->fetchOne(
                "SELECT MAX(CAST(id AS UNSIGNED)) AS max_id FROM patients WHERE id REGEXP '^[0-9]+$'"
            );
            $maxId = (int)($row['max_id'] ?? 0);
            return (string)max(1, $maxId + 1);
        } catch (\Throwable $e) {
            return '1';
        }
    }

    public function create(array $data): array
    {
        $this->ensureReferringDoctorColumn();
        $orgId = trim((string)($data['organization_id'] ?? 'ORG-001')) ?: 'ORG-001';
        $manualNo = trim((string)($data['patient_no'] ?? ''));

        if ($manualNo !== '') {
            if (!preg_match('/^\d+$/', $manualNo)) {
                return ['success' => false, 'error' => 'MR number must contain digits only.'];
            }
            $existing = $this->db->fetchOne(
                "SELECT id FROM patients WHERE organization_id = :org_id AND patient_no = :patient_no LIMIT 1",
                ['org_id' => $orgId, 'patient_no' => $manualNo]
            );
            if ($existing) {
                return ['success' => false, 'error' => "MR number {$manualNo} already exists in this organization."];
            }
            $patientNo = $manualNo;
        } else {
            $patientNo = $this->getNextMrNumber($orgId);
        }

        $providedId = isset($data['id']) ? trim((string)$data['id']) : '';
        $id = ($providedId !== '' && preg_match('/^\d+$/', $providedId))
            ? $providedId
            : $this->getNextPatientId();

        $doctor = trim((string)($data['referring_doctor'] ?? $data['doctor'] ?? ''));

        $hasDocCol = true;
        try {
            $cols = $this->db->fetchAll("SHOW COLUMNS FROM patients LIKE 'referring_doctor'");
            $hasDocCol = !empty($cols);
        } catch (\Throwable $e) {
            $hasDocCol = false;
        }

        $createdAt = !empty($data['created_at'])
            ? date('Y-m-d H:i:s', strtotime((string)$data['created_at']))
            : (!empty($data['entry_time'])
                ? date('Y-m-d H:i:s', strtotime((string)$data['entry_time']))
                : date('Y-m-d H:i:s'));

        if ($hasDocCol) {
            $sql = "INSERT INTO patients (
                        id, organization_id, patient_no, title, full_name, relation, relation_of,
                        phone, phone_alt, email, cnic, blood_group, dob, age, gender,
                        address, city, emergency_name, emergency_phone, referring_doctor, internal_notes,
                        patient_type, panel_code, branch, created_by, created_at
                    ) VALUES (
                        :id, :org_id, :patient_no, :title, :full_name, :relation, :relation_of,
                        :phone, :phone_alt, :email, :cnic, :blood_group, :dob, :age, :gender,
                        :address, :city, :emergency_name, :emergency_phone, :referring_doctor, :notes,
                        :patient_type, :panel_code, :branch, :created_by, :created_at
                    )";
        } else {
            $sql = "INSERT INTO patients (
                        id, organization_id, patient_no, title, full_name, relation, relation_of,
                        phone, phone_alt, email, cnic, blood_group, dob, age, gender,
                        address, city, emergency_name, emergency_phone, internal_notes,
                        patient_type, panel_code, branch, created_by, created_at
                    ) VALUES (
                        :id, :org_id, :patient_no, :title, :full_name, :relation, :relation_of,
                        :phone, :phone_alt, :email, :cnic, :blood_group, :dob, :age, :gender,
                        :address, :city, :emergency_name, :emergency_phone, :notes,
                        :patient_type, :panel_code, :branch, :created_by, :created_at
                    )";
        }

        $dob = $data['dob'] ?? null;
        if ($dob === '') {
            $dob = null;
        }

        $rawTitle = trim((string)($data['title'] ?? ''));
        $rawFullName = trim((string)($data['full_name'] ?? $data['name'] ?? ''));
        if (function_exists('strip_patient_title_prefix')) {
            $rawFullName = \strip_patient_title_prefix($rawFullName, $rawTitle !== '' ? $rawTitle : null);
        }

        $params = [
            'id' => $id,
            'org_id' => $data['organization_id'] ?? 'ORG-001',
            'patient_no' => $patientNo,
            'title' => $rawTitle,
            'full_name' => $rawFullName,
            'relation' => $data['relation'] ?? 'Self',
            'relation_of' => $data['relation_of'] ?? '',
            'phone' => $data['phone'] ?? '',
            'phone_alt' => $data['phone_alt'] ?? $data['phone2'] ?? '',
            'email' => $data['email'] ?? '',
            'cnic' => $data['cnic'] ?? '',
            'blood_group' => $data['blood_group'] ?? '',
            'dob' => $dob,
            'age' => (int)($data['age'] ?? 0),
            'gender' => $data['gender'] ?? 'Male',
            'address' => $data['address'] ?? '',
            'city' => $data['city'] ?? '',
            'emergency_name' => $doctor !== '' ? $doctor : ($data['emergency_name'] ?? ''),
            'emergency_phone' => $data['emergency_phone'] ?? '',
            'notes' => $data['notes'] ?? $data['internal_notes'] ?? '',
            'patient_type' => $data['patient_type'] ?? $data['ptype'] ?? 'Walk-in',
            'panel_code' => $data['panel_code'] ?? $data['panel'] ?? '',
            'branch' => $data['branch'] ?? 'CC-01',
            'created_by' => $data['created_by'] ?? null,
            'created_at' => $createdAt,
        ];

        if ($hasDocCol) {
            $params['referring_doctor'] = $doctor;
        }

        $ok = $this->db->execute($sql, $params);

        if ($ok && $doctor !== '') {
            try {
                $this->db->execute("UPDATE patients SET referring_doctor = :doc WHERE id = :id", ['doc' => $doctor, 'id' => $id]);
            } catch (\Throwable $ignored) {}

            try {
                $pName = trim((string)($data['full_name'] ?? $data['name'] ?? ''));
                $this->db->execute(
                    "UPDATE lab_entries SET doctor = :doc WHERE organization_id = :org_id AND (patient_id = :pid OR patient_name = :pname) AND (doctor IS NULL OR doctor = '' OR doctor LIKE 'Walk%')",
                    ['doc' => $doctor, 'org_id' => $orgId, 'pid' => $id, 'pname' => $pName]
                );
            } catch (\Throwable $ignored) {}
        }

        return ['success' => $ok, 'id' => $id, 'patient_no' => $patientNo];
    }

    /**
     * Return lab_no list of any locked bills belonging to this patient.
     * Used by Bill Lock so patient name/title cannot be altered while a bill is locked.
     */
    public function getLockedBillLabNos(string $patientId, ?string $orgId = null): array
    {
        if ($patientId === '') {
            return [];
        }
        $pat = $this->findById($patientId, $orgId);
        $ids = array_values(array_unique(array_filter([
            $patientId,
            (string)($pat['id'] ?? ''),
            (string)($pat['patient_no'] ?? ''),
        ], static fn($v) => $v !== '')));

        if (empty($ids)) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($ids as $idx => $val) {
            $k = 'pid' . $idx;
            $placeholders[] = ':' . $k;
            $params[$k] = $val;
        }

        $sql = 'SELECT lab_no FROM lab_entries WHERE patient_id IN (' . implode(', ', $placeholders) . ') AND COALESCE(is_bill_locked, 0) = 1';
        if ($orgId !== null && $orgId !== '') {
            $sql .= ' AND organization_id = :org_id';
            $params['org_id'] = $orgId;
        }
        $sql .= ' ORDER BY created_at DESC';

        try {
            $rows = $this->db->fetchAll($sql, $params);
            return array_values(array_filter(array_map(static fn($r) => (string)($r['lab_no'] ?? ''), $rows)));
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function update(string $id, array $data, ?string $orgId = null): bool
    {
        $this->ensureReferringDoctorColumn();
        $fields = [];
        $params = ['id' => $id];

        if ($orgId === null && function_exists('current_user')) {
            $user = current_user();
            if (!empty($user['organization_id']) && empty($user['is_super_admin'])) {
                $orgId = $user['organization_id'];
            }
        }

        // Bill Lock protection: if this patient has any locked bill, do not allow changing title or full_name
        $lockedBills = $this->getLockedBillLabNos($id, $orgId);
        if (!empty($lockedBills)) {
            unset($data['title'], $data['full_name'], $data['name']);
        }

        $allowed = [
            'title', 'full_name', 'relation', 'relation_of', 'phone', 'phone_alt',
            'email', 'cnic', 'blood_group', 'dob', 'age', 'gender', 'address',
            'city', 'emergency_name', 'emergency_phone', 'internal_notes',
            'patient_type', 'panel_code', 'branch', 'referring_doctor'
        ];

        // Map aliases
        if (isset($data['name']) && !isset($data['full_name'])) {
            $data['full_name'] = $data['name'];
        }
        if (array_key_exists('title', $data)) {
            $data['title'] = trim((string)$data['title']);
        }
        if (array_key_exists('full_name', $data) && function_exists('strip_patient_title_prefix')) {
            $effectiveTitle = array_key_exists('title', $data) ? (string)$data['title'] : '';
            if (!array_key_exists('title', $data)) {
                $existingPat = $this->findById($id, $orgId);
                if ($existingPat) {
                    $effectiveTitle = trim((string)($existingPat['title'] ?? ''));
                }
            }
            $data['full_name'] = \strip_patient_title_prefix((string)$data['full_name'], $effectiveTitle !== '' ? $effectiveTitle : null);
        }
        if (isset($data['notes']) && !isset($data['internal_notes'])) {
            $data['internal_notes'] = $data['notes'];
        }
        if (isset($data['doctor']) && !isset($data['referring_doctor'])) {
            $data['referring_doctor'] = $data['doctor'];
        }

        $doctor = trim((string)($data['referring_doctor'] ?? $data['doctor'] ?? ''));
        if ($doctor !== '' && empty($data['emergency_name'])) {
            $data['emergency_name'] = $doctor;
        }

        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $data[$col];
            }
        }

        if (empty($fields)) {
            return false;
        }

        $targetPat = $this->findById($id, $orgId);
        $pkId = $targetPat ? (string)$targetPat['id'] : $id;
        $targetPatientNo = $targetPat ? trim((string)($targetPat['patient_no'] ?? '')) : '';

        unset($params['id']);
        $where = "id = :pk_id";
        $params['pk_id'] = ctype_digit($pkId) ? (int)$pkId : $pkId;
        if ($orgId !== null && $orgId !== '') {
            $where .= " AND organization_id = :org_id";
            $params['org_id'] = $orgId;
        }

        $sql = "UPDATE patients SET " . implode(', ', $fields) . " WHERE {$where}";
        $ok = $this->db->execute($sql, $params);

        if ($ok && $doctor !== '') {
            try {
                $matchIds = array_values(array_unique(array_filter([$pkId, $targetPatientNo], static fn($v) => $v !== '')));
                if (!empty($matchIds)) {
                    $phs = [];
                    $docParams = ['doc' => $doctor];
                    foreach ($matchIds as $i => $mid) {
                        $k = 'pid_' . $i;
                        $phs[] = ':' . $k;
                        $docParams[$k] = $mid;
                    }
                    $inList = implode(', ', $phs);
                    $orgClause = '';
                    if ($orgId !== null && $orgId !== '') {
                        $orgClause = ' AND organization_id = :org_id';
                        $docParams['org_id'] = $orgId;
                    }

                    // Update doctor on all UNLOCKED lab orders belonging to this patient in the same org
                    $this->db->execute(
                        "UPDATE lab_entries SET doctor = :doc WHERE COALESCE(is_bill_locked, 0) = 0 AND patient_id IN ({$inList}){$orgClause}",
                        $docParams
                    );

                    // Update doctor on all imaging scans belonging to this patient in the same org
                    $this->db->execute(
                        "UPDATE imaging_scans SET doctor = :doc WHERE patient_id IN ({$inList}){$orgClause}",
                        $docParams
                    );
                }
            } catch (\Throwable $ignored) {}
        }

        return $ok;
    }
}
