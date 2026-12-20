<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class SettingRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function getSettings(?string $orgId = null): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $this->ensureHeaderImagePositionColumn();
        // Avoid loading LONGBLOB on every page — only mime + has flag.
        try {
            $row = $this->db->fetchOne(
                "SELECT organization_id, lab_name, address, phone, email,
                        header_text, footer_text, logo_text,
                        bill_header_text, bill_footer_text,
                        imaging_footer_text, imaging_disclaimer,
                        header_image_mime,
                        header_image_ver,
                        header_image_position,
                        header_layout_json,
                        footer_image_mime,
                        footer_image_ver,
                        footer_layout_json,
                        report_font,
                        bill_font,
                        report_font_size,
                        bill_font_size,
                        graph_font,
                        graph_font_size,
                        show_single_test_headers,
                        hide_pending_tests,
                        hide_report_title_bar,
                        report_param_size,
                        report_param_weight,
                        next_lab_seq,
                        lab_no_prefix,
                        CASE WHEN header_image IS NOT NULL AND LENGTH(header_image) > 0 THEN 1 ELSE 0 END AS has_header_image,
                        CASE WHEN footer_image IS NOT NULL AND LENGTH(footer_image) > 0 THEN 1 ELSE 0 END AS has_footer_image
                 FROM lab_settings WHERE organization_id = :org_id LIMIT 1",
                ['org_id' => $orgId]
            );
            if ($row) {
                if (empty($row['report_font'])) {
                    $row['report_font'] = 'times_bold_italic';
                }
                if (empty($row['bill_font'])) {
                    $row['bill_font'] = 'times_bold_italic';
                }
                if (empty($row['report_font_size'])) {
                    $row['report_font_size'] = 'normal';
                }
                if (empty($row['bill_font_size'])) {
                    $row['bill_font_size'] = 'normal';
                }
                if (empty($row['graph_font'])) {
                    $row['graph_font'] = 'arial';
                }
                if (empty($row['graph_font_size'])) {
                    $row['graph_font_size'] = 'normal';
                }
                if (empty($row['report_param_size'])) {
                    $row['report_param_size'] = '15px';
                }
                if (empty($row['report_param_weight'])) {
                    $row['report_param_weight'] = '700';
                }
                if (!isset($row['hide_pending_tests'])) {
                    $row['hide_pending_tests'] = 1;
                }
                if (!isset($row['hide_report_title_bar'])) {
                    $row['hide_report_title_bar'] = 0;
                }
                if (!isset($row['lab_no_prefix']) || $row['lab_no_prefix'] === '' || $row['lab_no_prefix'] === 'L-{YEAR}-') {
                    $row['lab_no_prefix'] = 'L-';
                }
                $row['next_lab_seq'] = isset($row['next_lab_seq']) && $row['next_lab_seq'] !== null ? (int)$row['next_lab_seq'] : null;
                if (isset($row['bill_footer_text']) && preg_match('/electronically verified|queries call reception/i', (string)$row['bill_footer_text'])) {
                    $row['bill_footer_text'] = 'Get well soon.';
                    try {
                        $this->db->execute(
                            "UPDATE lab_settings SET bill_footer_text = 'Get well soon.' WHERE organization_id = :org_id",
                            ['org_id' => $orgId]
                        );
                    } catch (\Throwable $ignored) {}
                }
                if (isset($row['footer_text']) && preg_match('/electronically verified|queries call reception/i', (string)$row['footer_text'])) {
                    $row['footer_text'] = 'Get well soon.';
                    try {
                        $this->db->execute(
                            "UPDATE lab_settings SET footer_text = 'Get well soon.' WHERE organization_id = :org_id",
                            ['org_id' => $orgId]
                        );
                    } catch (\Throwable $ignored) {}
                }
                $row['header_image_position'] = self::normalizeHeaderImagePosition(
                    (string)($row['header_image_position'] ?? 'left')
                );
                $row['header_layout'] = !empty($row['header_layout_json'])
                    ? json_decode((string)$row['header_layout_json'], true)
                    : null;
                $row['footer_layout'] = !empty($row['footer_layout_json'])
                    ? json_decode((string)$row['footer_layout_json'], true)
                    : null;
            }
            return $row ?: [];
        } catch (\Throwable $ignored) {
            try {
                $row = $this->db->fetchOne(
                    "SELECT organization_id, lab_name, address, phone, email,
                            header_text, footer_text, logo_text,
                            bill_header_text, bill_footer_text,
                            header_image_mime,
                            header_image_ver,
                            CASE WHEN header_image IS NOT NULL AND LENGTH(header_image) > 0 THEN 1 ELSE 0 END AS has_header_image
                     FROM lab_settings WHERE organization_id = :org_id LIMIT 1",
                    ['org_id' => $orgId]
                ) ?: [];
            } catch (\Throwable $ignored2) {
                $row = $this->db->fetchOne(
                    "SELECT * FROM lab_settings WHERE organization_id = :org_id LIMIT 1",
                    ['org_id' => $orgId]
                ) ?: [];
            }
            if ($row !== []) {
                if (isset($row['bill_footer_text']) && preg_match('/electronically verified|queries call reception/i', (string)$row['bill_footer_text'])) {
                    $row['bill_footer_text'] = 'Get well soon.';
                }
                if (isset($row['footer_text']) && preg_match('/electronically verified|queries call reception/i', (string)$row['footer_text'])) {
                    $row['footer_text'] = 'Get well soon.';
                }
                $row['has_header_image'] = !empty($row['header_image']) || !empty($row['header_image_mime']);
                unset($row['header_image']);
                if (!isset($row['header_image_position'])) {
                    $row['header_image_position'] = 'left';
                } else {
                    $row['header_image_position'] = self::normalizeHeaderImagePosition(
                        (string)$row['header_image_position']
                    );
                }
                $row['header_layout_json'] = (string)($row['header_layout_json'] ?? '');
                $row['header_layout'] = !empty($row['header_layout_json'])
                    ? json_decode((string)$row['header_layout_json'], true)
                    : null;
                if (!isset($row['hide_pending_tests'])) {
                    $row['hide_pending_tests'] = 1;
                }
                if (!isset($row['hide_report_title_bar'])) {
                    $row['hide_report_title_bar'] = 0;
                }
                if (!isset($row['lab_no_prefix']) || $row['lab_no_prefix'] === '' || $row['lab_no_prefix'] === 'L-{YEAR}-') {
                    $row['lab_no_prefix'] = 'L-';
                }
                $row['next_lab_seq'] = isset($row['next_lab_seq']) && $row['next_lab_seq'] !== null ? (int)$row['next_lab_seq'] : null;
            }
            return $row;
        }
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    public function getHeaderImage(string $orgId = 'ORG-001'): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT header_image, header_image_mime FROM lab_settings WHERE organization_id = :org_id LIMIT 1",
            ['org_id' => $orgId]
        );
        if ($row === null || empty($row['header_image'])) {
            return null;
        }
        return [
            'data' => $row['header_image'],
            'mime' => $row['header_image_mime'] ?: 'image/png',
        ];
    }

    public function save(array $data, string $orgId = 'ORG-001'): bool
    {
        $existing = $this->getSettings($orgId);
        $payload = [
            'org_id' => $orgId,
            'lab_name' => $data['lab_name'] ?? $data['name'] ?? ($existing['lab_name'] ?? ''),
            'address' => $data['address'] ?? ($existing['address'] ?? ''),
            'phone' => $data['phone'] ?? ($existing['phone'] ?? ''),
            'email' => $data['email'] ?? ($existing['email'] ?? ''),
            'header_text' => $data['header_text'] ?? $data['header'] ?? ($existing['header_text'] ?? ''),
            'footer_text' => $data['footer_text'] ?? $data['footer'] ?? ($existing['footer_text'] ?? ''),
            'imaging_footer_text' => $data['imaging_footer_text'] ?? $data['imaging_footer'] ?? ($existing['imaging_footer_text'] ?? ''),
            'imaging_disclaimer' => $data['imaging_disclaimer'] ?? ($existing['imaging_disclaimer'] ?? ''),
            'logo_text' => $data['logo_text'] ?? $data['logo'] ?? ($existing['logo_text'] ?? 'HLP'),
            'bill_header_text' => $data['bill_header_text'] ?? $data['bill_header'] ?? ($existing['bill_header_text'] ?? $data['header_text'] ?? $data['header'] ?? ''),
            'bill_footer_text' => $data['bill_footer_text'] ?? $data['bill_footer'] ?? ($existing['bill_footer_text'] ?? $data['footer_text'] ?? $data['footer'] ?? ''),
            'header_image_position' => self::normalizeHeaderImagePosition(
                (string)($data['header_image_position'] ?? $existing['header_image_position'] ?? 'left')
            ),
            'header_layout_json' => array_key_exists('header_layout_json', $data)
                ? (string)($data['header_layout_json'] ?? '')
                : ($existing['header_layout_json'] ?? null),
            'footer_layout_json' => array_key_exists('footer_layout_json', $data)
                ? (string)($data['footer_layout_json'] ?? '')
                : ($existing['footer_layout_json'] ?? null),
            'report_font' => (string)($data['report_font'] ?? $existing['report_font'] ?? 'times_bold_italic'),
            'bill_font' => (string)($data['bill_font'] ?? $existing['bill_font'] ?? 'times_bold_italic'),
            'report_font_size' => (string)($data['report_font_size'] ?? $existing['report_font_size'] ?? 'normal'),
            'bill_font_size' => (string)($data['bill_font_size'] ?? $existing['bill_font_size'] ?? 'normal'),
            'graph_font' => (string)($data['graph_font'] ?? $existing['graph_font'] ?? 'arial'),
            'graph_font_size' => (string)($data['graph_font_size'] ?? $existing['graph_font_size'] ?? 'normal'),
            'show_single_test_headers' => !empty($data['show_single_test_headers']) ? 1 : 0,
            'hide_pending_tests' => isset($data['hide_pending_tests']) ? (!empty($data['hide_pending_tests']) ? 1 : 0) : (!empty($existing['hide_pending_tests']) ? 1 : 0),
            'hide_report_title_bar' => !empty($data['hide_report_title_bar']) ? 1 : 0,
            'report_param_size' => (string)($data['report_param_size'] ?? $existing['report_param_size'] ?? '15px'),
            'report_param_weight' => (string)($data['report_param_weight'] ?? $existing['report_param_weight'] ?? '700'),
            'next_lab_seq' => isset($data['next_lab_seq']) && $data['next_lab_seq'] !== '' ? (int)$data['next_lab_seq'] : ($existing['next_lab_seq'] ?? null),
            'lab_no_prefix' => isset($data['lab_no_prefix']) ? (string)$data['lab_no_prefix'] : ($existing['lab_no_prefix'] ?? 'L-'),
        ];

        $this->ensureHeaderImagePositionColumn();

        if ($existing === []) {
            $ok = $this->db->execute(
                "INSERT INTO lab_settings (organization_id, lab_name, address, phone, email, header_text, footer_text, imaging_footer_text, imaging_disclaimer, logo_text, bill_header_text, bill_footer_text, header_image_position, header_layout_json, footer_layout_json, report_font, bill_font, report_font_size, bill_font_size, graph_font, graph_font_size, show_single_test_headers, hide_pending_tests, hide_report_title_bar, report_param_size, report_param_weight, next_lab_seq, lab_no_prefix)
                 VALUES (:org_id, :lab_name, :address, :phone, :email, :header_text, :footer_text, :imaging_footer_text, :imaging_disclaimer, :logo_text, :bill_header_text, :bill_footer_text, :header_image_position, :header_layout_json, :footer_layout_json, :report_font, :bill_font, :report_font_size, :bill_font_size, :graph_font, :graph_font_size, :show_single_test_headers, :hide_pending_tests, :hide_report_title_bar, :report_param_size, :report_param_weight, :next_lab_seq, :lab_no_prefix)",
                $payload
            );
        } else {
            $ok = $this->db->execute(
                "UPDATE lab_settings SET
                    lab_name = :lab_name,
                    address = :address,
                    phone = :phone,
                    email = :email,
                    header_text = :header_text,
                    footer_text = :footer_text,
                    imaging_footer_text = :imaging_footer_text,
                    imaging_disclaimer = :imaging_disclaimer,
                    logo_text = :logo_text,
                    bill_header_text = :bill_header_text,
                    bill_footer_text = :bill_footer_text,
                    header_image_position = :header_image_position,
                    header_layout_json = :header_layout_json,
                    footer_layout_json = :footer_layout_json,
                    report_font = :report_font,
                    bill_font = :bill_font,
                    report_font_size = :report_font_size,
                    bill_font_size = :bill_font_size,
                    graph_font = :graph_font,
                    graph_font_size = :graph_font_size,
                    show_single_test_headers = :show_single_test_headers,
                    hide_pending_tests = :hide_pending_tests,
                    hide_report_title_bar = :hide_report_title_bar,
                    report_param_size = :report_param_size,
                    report_param_weight = :report_param_weight,
                    next_lab_seq = :next_lab_seq,
                    lab_no_prefix = :lab_no_prefix
                 WHERE organization_id = :org_id",
                $payload
            );
        }

        if (!$ok) {
            return false;
        }

        if (!empty($data['clear_header_image'])) {
            $this->clearHeaderImage($orgId);
        }

        if (array_key_exists('header_image', $data) && $data['header_image'] !== null) {
            $this->saveHeaderImage($orgId, (string)$data['header_image'], (string)($data['header_image_mime'] ?? 'image/png'));
        }

        if (!empty($data['clear_footer_image'])) {
            $this->clearFooterImage($orgId);
        }

        if (array_key_exists('footer_image', $data) && $data['footer_image'] !== null) {
            $this->saveFooterImage($orgId, (string)$data['footer_image'], (string)($data['footer_image_mime'] ?? 'image/png'));
        }

        return true;
    }

    public function getFooterImage(string $orgId = 'ORG-001'): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT footer_image, footer_image_mime FROM lab_settings WHERE organization_id = :org_id LIMIT 1",
            ['org_id' => $orgId]
        );
        if ($row === null || empty($row['footer_image'])) {
            return null;
        }
        return [
            'data' => $row['footer_image'],
            'mime' => $row['footer_image_mime'] ?: 'image/png',
        ];
    }

    public function saveHeaderImage(string $orgId, string $binary, string $mime): bool
    {
        try {
            return $this->db->execute(
                "UPDATE lab_settings SET
                    header_image = :img,
                    header_image_mime = :mime,
                    header_image_ver = COALESCE(header_image_ver, 0) + 1
                 WHERE organization_id = :org_id",
                [
                    'img' => $binary,
                    'mime' => $mime,
                    'org_id' => $orgId,
                ]
            );
        } catch (\Throwable $ignored) {
            return $this->db->execute(
                "UPDATE lab_settings SET header_image = :img, header_image_mime = :mime WHERE organization_id = :org_id",
                [
                    'img' => $binary,
                    'mime' => $mime,
                    'org_id' => $orgId,
                ]
            );
        }
    }

    public function clearHeaderImage(string $orgId): bool
    {
        return $this->db->execute(
            "UPDATE lab_settings SET header_image = NULL, header_image_mime = NULL WHERE organization_id = :org_id",
            ['org_id' => $orgId]
        );
    }

    public function saveFooterImage(string $orgId, string $binary, string $mime): bool
    {
        try {
            return $this->db->execute(
                "UPDATE lab_settings SET
                    footer_image = :img,
                    footer_image_mime = :mime,
                    footer_image_ver = COALESCE(footer_image_ver, 0) + 1
                 WHERE organization_id = :org_id",
                [
                    'img' => $binary,
                    'mime' => $mime,
                    'org_id' => $orgId,
                ]
            );
        } catch (\Throwable $ignored) {
            return $this->db->execute(
                "UPDATE lab_settings SET footer_image = :img, footer_image_mime = :mime WHERE organization_id = :org_id",
                [
                    'img' => $binary,
                    'mime' => $mime,
                    'org_id' => $orgId,
                ]
            );
        }
    }

    public function clearFooterImage(string $orgId): bool
    {
        return $this->db->execute(
            "UPDATE lab_settings SET footer_image = NULL, footer_image_mime = NULL WHERE organization_id = :org_id",
            ['org_id' => $orgId]
        );
    }
    public function getSignatories(?string $orgId = null, string $department = 'laboratory'): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $this->ensureHeaderImagePositionColumn();
        try {
            $sigs = $this->db->fetchAll(
                "SELECT * FROM report_signatories WHERE organization_id = :org_id AND department = :dept AND is_active = 1 ORDER BY sort_order ASC",
                ['org_id' => $orgId, 'dept' => $department]
            );
            if (!empty($sigs) || $department !== 'laboratory') {
                return $sigs;
            }
            return $this->db->fetchAll(
                "SELECT * FROM report_signatories WHERE organization_id = :org_id AND (department IS NULL OR department = '' OR department = 'laboratory') AND is_active = 1 ORDER BY sort_order ASC",
                ['org_id' => $orgId]
            );
        } catch (\Throwable $e) {
            try {
                return $this->db->fetchAll(
                    "SELECT * FROM report_signatories WHERE organization_id = :org_id AND is_active = 1 ORDER BY sort_order ASC",
                    ['org_id' => $orgId]
                );
            } catch (\Throwable $e2) {
                return [];
            }
        }
    }

    public function saveSignatories(string $orgId, array $signatories, string $department = 'laboratory'): bool
    {
        $this->ensureHeaderImagePositionColumn();
        try {
            $this->db->execute(
                "DELETE FROM report_signatories WHERE organization_id = :org_id AND (department = :dept OR (department IS NULL AND :dept_is_lab = 1))",
                ['org_id' => $orgId, 'dept' => $department, 'dept_is_lab' => ($department === 'laboratory' ? 1 : 0)]
            );
            foreach ($signatories as $index => $sig) {
                if (empty($sig['name'])) {
                    continue;
                }
                $this->db->execute(
                    "INSERT INTO report_signatories (id, organization_id, department, slot_number, name, qualifications, designation, sort_order)
                     VALUES (:id, :org_id, :dept, :slot, :name, :quals, :desig, :sort)",
                    [
                        'id' => 'SIG-' . bin2hex(random_bytes(4)),
                        'org_id' => $orgId,
                        'dept' => $department,
                        'slot' => $index + 1,
                        'name' => $sig['name'],
                        'quals' => $sig['qualifications'] ?? '',
                        'desig' => $sig['designation'] ?? '',
                        'sort' => $index
                    ]
                );
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function normalizeHeaderImagePosition(string $position): string
    {
        $position = strtolower(trim($position));
        // Legacy vertical values → left
        if (in_array($position, ['top', 'after_meta', 'end'], true)) {
            return 'left';
        }
        return in_array($position, ['left', 'center', 'right'], true) ? $position : 'left';
    }

    private function ensureHeaderImagePositionColumn(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $pdo = $this->db->getPdo();
        if ($pdo !== null) {
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN header_image_position VARCHAR(32) NOT NULL DEFAULT 'left'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN header_layout_json TEXT NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN report_font VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN bill_font VARCHAR(64) NOT NULL DEFAULT 'times_bold_italic'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN report_font_size VARCHAR(32) NOT NULL DEFAULT 'normal'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN bill_font_size VARCHAR(32) NOT NULL DEFAULT 'normal'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN graph_font VARCHAR(64) NOT NULL DEFAULT 'arial'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN graph_font_size VARCHAR(32) NOT NULL DEFAULT 'normal'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN show_single_test_headers TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN hide_pending_tests TINYINT(1) NOT NULL DEFAULT 1"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN hide_report_title_bar TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN report_param_size VARCHAR(16) NOT NULL DEFAULT '15px'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN report_param_weight VARCHAR(32) NOT NULL DEFAULT '700'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN imaging_footer_text TEXT NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN imaging_disclaimer TEXT NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN next_lab_seq INT NULL"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE lab_settings ADD COLUMN lab_no_prefix VARCHAR(32) NOT NULL DEFAULT 'L-'"); } catch (\Throwable) {}
            try { $pdo->exec("ALTER TABLE report_signatories ADD COLUMN department VARCHAR(32) NOT NULL DEFAULT 'laboratory'"); } catch (\Throwable) {}
        }
    }
}
