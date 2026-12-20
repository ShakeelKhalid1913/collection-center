<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Database;

class ResultRepository
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->ensureSchema();
    }

    private function ensureSchema(): void
    {
        static $done = false;
        if ($done || !$this->db->isConnected()) {
            return;
        }
        $done = true;
        try {
            $cols1 = $this->db->fetchAll("SHOW COLUMNS FROM results LIKE 'is_visible'");
            if (empty($cols1)) {
                $this->db->execute('ALTER TABLE results ADD COLUMN is_visible TINYINT(1) NOT NULL DEFAULT 1');
            }
            $cols2 = $this->db->fetchAll("SHOW COLUMNS FROM results LIKE 'print_page'");
            if (empty($cols2)) {
                $this->db->execute('ALTER TABLE results ADD COLUMN print_page INT NOT NULL DEFAULT 1');
            }
            $cols3 = $this->db->fetchAll("SHOW COLUMNS FROM results LIKE 'organization_id'");
            if (empty($cols3)) {
                $this->db->execute("ALTER TABLE results ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'");
            }
            $cols4 = $this->db->fetchAll("SHOW COLUMNS FROM samples LIKE 'organization_id'");
            if (empty($cols4)) {
                $this->db->execute("ALTER TABLE samples ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'");
            }
            $cols5 = $this->db->fetchAll("SHOW COLUMNS FROM imaging_scans LIKE 'organization_id'");
            if (empty($cols5)) {
                $this->db->execute("ALTER TABLE imaging_scans ADD COLUMN organization_id VARCHAR(64) NOT NULL DEFAULT 'ORG-001'");
            }
        } catch (\Throwable $ignored) {
            // Column inspection/addition failed silently
        }
    }

    public function getSamples(string $orgId = 'ORG-001'): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM samples WHERE organization_id = :org_id ORDER BY created_at DESC",
            ['org_id' => $orgId]
        );
    }

    public function getPendingResults(string $orgId = 'ORG-001'): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM results WHERE organization_id = :org_id AND verified_at IS NULL AND (value IS NULL OR value = '') ORDER BY created_at DESC",
            ['org_id' => $orgId]
        );
    }

    public function getResultsByLabNo(string $labNo, ?string $orgId = null): array
    {
        if ($orgId !== null && $orgId !== '') {
            return $this->db->fetchAll(
                "SELECT * FROM results WHERE lab_no = :lab_no AND organization_id = :org_id ORDER BY print_page ASC, sort_order ASC, id ASC",
                ['lab_no' => $labNo, 'org_id' => $orgId]
            );
        }
        $user = current_user();
        if (!empty($user['organization_id']) && empty($user['is_super_admin'])) {
            return $this->db->fetchAll(
                "SELECT * FROM results WHERE lab_no = :lab_no AND organization_id = :org_id ORDER BY print_page ASC, sort_order ASC, id ASC",
                ['lab_no' => $labNo, 'org_id' => $user['organization_id']]
            );
        }
        return $this->db->fetchAll(
            "SELECT * FROM results WHERE lab_no = :lab_no ORDER BY print_page ASC, sort_order ASC, id ASC",
            ['lab_no' => $labNo]
        );
    }

    /**
     * Assign each booked test name to a print page (1-based).
     * Array key order is used as print order within each page.
     *
     * @param array<string,int|string> $testToPage
     */
    public function assignPrintPages(string $labNo, array $testToPage, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgSql = $orgId !== null ? ' AND organization_id = :org' : '';
        $orgParam = $orgId !== null ? ['org' => $orgId] : [];
        $byPage = [];
        foreach ($testToPage as $testName => $page) {
            $testName = trim((string)$testName);
            if ($testName === '') {
                continue;
            }
            $byPage[max(0, (int)$page)][] = $testName;
        }
        if ($byPage === []) {
            return true;
        }
        ksort($byPage, SORT_NUMERIC);

        $ok = true;
        $sort = 1;
        foreach ($byPage as $pageNo => $tests) {
            foreach ($tests as $testName) {
                $rows = $this->db->fetchAll(
                    "SELECT id FROM results WHERE lab_no = :lab_no AND test = :test{$orgSql} ORDER BY sort_order ASC, id ASC",
                    ['lab_no' => $labNo, 'test' => $testName] + $orgParam
                );
                if ($rows === []) {
                    // Soft fallback: match ignoring case
                    $rows = $this->db->fetchAll(
                        "SELECT id FROM results WHERE lab_no = :lab_no AND LOWER(test) = LOWER(:test){$orgSql} ORDER BY sort_order ASC, id ASC",
                        ['lab_no' => $labNo, 'test' => $testName] + $orgParam
                    );
                }
                foreach ($rows as $row) {
                    $ok = $this->db->execute(
                        "UPDATE results SET print_page = :page, sort_order = :sort WHERE id = :id AND lab_no = :lab_no{$orgSql}",
                        [
                            'page' => $pageNo,
                            'sort' => $sort++,
                            'id' => $row['id'],
                            'lab_no' => $labNo,
                        ] + $orgParam
                    ) && $ok;
                }
            }
        }
        return $ok;
    }

    /**
     * Build map from parallel page_map_test[] / page_map_page[] POST arrays
     * (avoids broken PHP keys when test names contain brackets/spaces).
     *
     * @param array<int,string> $tests
     * @param array<int,string|int> $pages
     * @return array<string,int>
     */
    public static function pageMapFromParallel(array $tests, array $pages): array
    {
        $map = [];
        foreach ($tests as $i => $testName) {
            $testName = trim((string)$testName);
            if ($testName === '') {
                continue;
            }
            $map[$testName] = max(0, (int)($pages[$i] ?? 1));
        }
        return $map;
    }

    /**
     * Remember current print_page per test name for this visit.
     *
     * @return array<string,int>
     */
    public function getPrintPageByTest(string $labNo, ?string $orgId = null): array
    {
        if ($orgId !== null && $orgId !== '') {
            $rows = $this->db->fetchAll(
                "SELECT test, MIN(print_page) AS print_page FROM results WHERE lab_no = :lab_no AND organization_id = :org_id GROUP BY test",
                ['lab_no' => $labNo, 'org_id' => $orgId]
            );
        } else {
            $rows = $this->db->fetchAll(
                "SELECT test, MIN(print_page) AS print_page FROM results WHERE lab_no = :lab_no GROUP BY test",
                ['lab_no' => $labNo]
            );
        }
        $map = [];
        foreach ($rows as $r) {
            $t = trim((string)($r['test'] ?? ''));
            if ($t !== '') {
                $map[$t] = max(1, (int)($r['print_page'] ?? 1));
            }
        }
        return $map;
    }

    /**
     * Remove result rows belonging to tests that were explicitly removed from a visit on Edit Entry.
     */
    public function pruneRemovedTests(string $labNo, string $testsString, string $orgId = 'ORG-001'): void
    {
        $rawNames = \split_tests_string($testsString, $orgId);
        if ($rawNames === []) {
            return;
        }

        $testRepo = new TestRepository();
        $allowedKeys = [];

        foreach ($rawNames as $tName) {
            $allowedKeys[strtolower($tName)] = true;
            $pkg = $this->db->fetchOne(
                "SELECT tests_included, name, code FROM packages WHERE (name = :n OR code = :c) ORDER BY CASE WHEN organization_id = :org THEN 0 ELSE 1 END LIMIT 1",
                ['org' => $orgId, 'n' => $tName, 'c' => $tName]
            );
            if ($pkg && !empty($pkg['tests_included'])) {
                foreach (\split_tests_string((string)$pkg['tests_included'], $orgId) as $piece) {
                    $allowedKeys[strtolower($piece)] = true;
                    $obj = $testRepo->findByCode($piece, $orgId);
                    if ($obj) {
                        if (!empty($obj['name'])) $allowedKeys[strtolower(trim((string)$obj['name']))] = true;
                        if (!empty($obj['code'])) $allowedKeys[strtolower(trim((string)$obj['code']))] = true;
                    }
                }
            } else {
                $obj = $testRepo->findByCode($tName, $orgId);
                if ($obj) {
                    if (!empty($obj['name'])) $allowedKeys[strtolower(trim((string)$obj['name']))] = true;
                    if (!empty($obj['code'])) $allowedKeys[strtolower(trim((string)$obj['code']))] = true;
                }
            }
        }

        $existingRows = $this->getResultsByLabNo($labNo, $orgId);
        foreach ($existingRows as $row) {
            $rowTest = strtolower(trim((string)($row['test'] ?? '')));
            if ($rowTest !== '' && !isset($allowedKeys[$rowTest])) {
                $this->db->execute('DELETE FROM results WHERE id = :id', ['id' => $row['id']]);
            }
        }
    }

    public function ensureResultsInitialized(string $labNo, string $testsString, string $patientName, string $orgId = 'ORG-001'): array
    {
        $testRepo = new TestRepository();
        if ($orgId !== '' && $orgId !== null) {
            $this->db->execute(
                "UPDATE results SET organization_id = :org WHERE lab_no = :lab_no AND (organization_id IS NULL OR organization_id = '')",
                ['org' => $orgId, 'lab_no' => $labNo]
            );
        }
        $existing = $this->getResultsByLabNo($labNo, $orgId);
        $savedPages = $this->getPrintPageByTest($labNo, $orgId);

        // Expand packages → individual test names, then resolve each to catalog
        $rawNames = \split_tests_string($testsString, $orgId);
        $resolvedTests = []; // list of ['label' => display name, 'obj' => test row|null]

        foreach ($rawNames as $tName) {
            // Package? expand its tests list (packages may be shared globally across orgs)
            $pkg = $this->db->fetchOne(
                "SELECT * FROM packages WHERE (name = :n OR code = :c) ORDER BY CASE WHEN organization_id = :org THEN 0 ELSE 1 END LIMIT 1",
                ['org' => $orgId, 'n' => $tName, 'c' => $tName]
            );
            if ($pkg && !empty($pkg['tests_included'])) {
                // Drop any old stub row named after the package itself
                $this->db->execute(
                    "DELETE FROM results WHERE lab_no = :lab_no AND organization_id = :org AND LOWER(test) = LOWER(:pkg)
                       AND (value IS NULL OR TRIM(value) IN ('', '-', '—') OR LOWER(value) = 'pending')",
                    ['lab_no' => $labNo, 'org' => $orgId, 'pkg' => $tName]
                );
                foreach (\split_tests_string((string)$pkg['tests_included'], $orgId) as $piece) {
                    $obj = $testRepo->findByCode($piece, $orgId);
                    $resolvedTests[] = [
                        'label' => $obj['name'] ?? $piece,
                        'obj' => $obj,
                        'booked_as' => $piece,
                    ];
                }
                continue;
            }

            $obj = $testRepo->findByCode($tName, $orgId);
            $resolvedTests[] = [
                'label' => $obj['name'] ?? $tName,
                'obj' => $obj,
                'booked_as' => $tName,
            ];
        }

        if ($resolvedTests === []) {
            return $existing;
        }

        // Index existing rows by normalized test title
        $byTest = [];
        foreach ($existing as $r) {
            $key = strtolower(trim((string)($r['test'] ?? '')));
            $byTest[$key][] = $r;
        }

        $sortOrder = 1;
        foreach ($existing as $r) {
            $sortOrder = max($sortOrder, ((int)($r['sort_order'] ?? 0)) + 1);
        }

        foreach ($resolvedTests as $rt) {
            $label = $rt['label'];
            $obj = $rt['obj'];
            $bookedAs = (string)($rt['booked_as'] ?? $label);
            $key = strtolower($label);
            $alsoKeys = [
                strtolower($bookedAs),
                strtolower((string)($obj['code'] ?? '')),
            ];
            if ($obj) {
                $alsoKeys[] = strtolower((string)$obj['name']);
                if (preg_match('/^([A-Za-z0-9]+)\s*\(/', (string)$obj['name'], $m)) {
                    $alsoKeys[] = strtolower($m[1]);
                    $alsoKeys[] = rtrim(strtolower($m[1]), 's');
                }
            }
            $alsoKeys[] = rtrim(strtolower($bookedAs), 's');
            if (preg_match('/hiv/i', $label . ' ' . $bookedAs) && !preg_match('/elisa|pcr/i', $label . ' ' . $bookedAs)) {
                $alsoKeys[] = 'anti hiv screening';
                $alsoKeys[] = 'anti-hiv-screening';
                $alsoKeys[] = 'anti hiv';
                $alsoKeys[] = 'anti-hiv';
                $alsoKeys[] = 'hiv';
                $alsoKeys[] = 'hiv screening';
                $alsoKeys[] = 'hiv 1/2';
            }

            $existingForTest = $byTest[$key] ?? [];
            foreach (array_unique(array_filter($alsoKeys)) as $ak) {
                if (!empty($byTest[$ak])) {
                    $existingForTest = array_merge($existingForTest, $byTest[$ak]);
                }
            }

            $seenIds = [];
            $deduped = [];
            foreach ($existingForTest as $row) {
                $id = $row['id'] ?? '';
                if ($id === '' || isset($seenIds[$id])) {
                    continue;
                }
                $seenIds[$id] = true;
                $deduped[] = $row;
            }
            $existingForTest = $deduped;

            $params = $obj ? $testRepo->getParameters((string)$obj['id']) : [];

            $catalogParamMap = [];
            foreach ($params as $p) {
                $pKey = strtolower(trim((string)($p['name'] ?? '')));
                if ($pKey !== '') {
                    $catalogParamMap[$pKey] = $p;
                }
            }

            $stubs = [];
            $detailed = [];
            foreach ($existingForTest as $row) {
                $p = trim((string)($row['parameter'] ?? ''));
                $pLower = strtolower($p);
                $t = trim((string)($row['test'] ?? ''));
                // If this row's parameter matches an actual configured catalog parameter
                // (even when the parameter name equals the test name, e.g. ANTI HIV SCREENING / H PYLORI),
                // keep it in $detailed so its saved value is NEVER deleted as a stub.
                if (!empty($catalogParamMap) && $pLower !== '' && isset($catalogParamMap[$pLower])) {
                    $detailed[] = $row;
                } elseif ($p === '' || strcasecmp($p, $t) === 0 || strcasecmp($p, $label) === 0 || strcasecmp($p, $bookedAs) === 0) {
                    $stubs[] = $row;
                } else {
                    $detailed[] = $row;
                }
            }

            $keepPage = 1;
            if (isset($savedPages[$label])) {
                $keepPage = max(1, (int)$savedPages[$label]);
            } else {
                foreach (array_merge($detailed, $stubs) as $old) {
                    if (isset($old['print_page']) && (int)$old['print_page'] > 0) {
                        $keepPage = (int)$old['print_page'];
                        break;
                    }
                }
            }

            $rowHasValue = static function (array $row): bool {
                $v = trim((string)($row['value'] ?? ''));
                return $v !== '' && $v !== '-' && $v !== '—' && strcasecmp($v, 'pending') !== 0;
            };
            // Rows holding an entered result are never deleted; only empty placeholders or exact duplicates may go.
            $deleteIfSafe = function (array $row, ?array $keeper = null) use ($rowHasValue): void {
                if ($rowHasValue($row)) {
                    $sameAsKeeper = $keeper !== null
                        && strcasecmp(trim((string)($row['value'] ?? '')), trim((string)($keeper['value'] ?? ''))) === 0;
                    if (!$sameAsKeeper) {
                        return;
                    }
                }
                $this->db->execute('DELETE FROM results WHERE id = :id', ['id' => $row['id']]);
            };

            if (!empty($params)) {
                // Capture any saved value from a stub before replacing stubs with catalog parameters
                // (protects single-parameter tests whose test/param names evolved).
                $preservedStub = null;
                foreach ($stubs as $old) {
                    if ($rowHasValue($old)) {
                        $preservedStub = $old;
                        break;
                    }
                }

                // Multi-parameter test in catalog: drop obsolete non-parameter stub rows
                $carryStubIntoParam = false;
                if ($preservedStub !== null && count($params) === 1) {
                    $onlyParam = strtolower(trim((string)($params[0]['name'] ?? '')));
                    $carryStubIntoParam = true;
                    foreach ($detailed as $old) {
                        if (strtolower(trim((string)($old['parameter'] ?? ''))) === $onlyParam) {
                            $carryStubIntoParam = false;
                            break;
                        }
                    }
                }
                if (!$carryStubIntoParam) {
                    $preservedStub = null;
                }
                foreach ($stubs as $old) {
                    if ($carryStubIntoParam && ($old['id'] ?? null) === ($preservedStub['id'] ?? null)) {
                        $this->db->execute('DELETE FROM results WHERE id = :id', ['id' => $old['id']]);
                        continue;
                    }
                    $deleteIfSafe($old);
                }

                $existingParamMap = [];
                foreach ($detailed as $old) {
                    $pName = strtolower(trim((string)($old['parameter'] ?? '')));
                    if ($pName !== '') {
                        $existingParamMap[$pName][] = $old;
                    }
                }

                // Delete any rows whose parameter was removed from catalog
                foreach ($detailed as $old) {
                    $pName = strtolower(trim((string)($old['parameter'] ?? '')));
                    if (!isset($catalogParamMap[$pName])) {
                        $deleteIfSafe($old);
                    }
                }

                // Insert missing parameters or update existing ones
                foreach ($params as $p) {
                    $pName = strtolower(trim((string)$p['name']));
                    if (!isset($existingParamMap[$pName]) || empty($existingParamMap[$pName])) {
                        $resId = 'RES-' . bin2hex(random_bytes(5));
                        $carryVal = '';
                        $carryFlag = '';
                        $carryNote = !empty($p['result_note']) ? trim((string)$p['result_note']) : null;
                        if ($preservedStub !== null && count($params) === 1) {
                            $carryVal = trim((string)($preservedStub['value'] ?? ''));
                            $carryFlag = (string)($preservedStub['flag'] ?? '');
                            if (!empty($preservedStub['result_note'])) {
                                $carryNote = (string)$preservedStub['result_note'];
                            }
                            $preservedStub = null;
                        }
                        $this->db->execute(
                            "INSERT INTO results (id, organization_id, lab_no, patient, test, section, parameter, value, unit, reference_range, sub_table, result_note, flag, sort_order, is_visible, print_page)
                             VALUES (:id, :org_id, :lab_no, :patient, :test, :section, :param, :val, :unit, :range, :sub_table, :result_note, :flag, :sort, 1, :print_page)",
                            [
                                'id' => $resId,
                                'org_id' => $orgId,
                                'lab_no' => $labNo,
                                'patient' => $patientName,
                                'test' => $label,
                                'section' => !empty($p['section']) ? trim((string)$p['section']) : null,
                                'param' => $p['name'],
                                'val' => $carryVal,
                                'unit' => $p['unit'] ?? '',
                                'range' => $p['reference_range'] ?: ($p['normal_value'] ?? ''),
                                'sub_table' => !empty($p['sub_table']) ? trim((string)$p['sub_table']) : null,
                                'result_note' => $carryNote,
                                'flag' => $carryFlag,
                                'sort' => $sortOrder++,
                                'print_page' => $keepPage,
                            ]
                        );
                    } else {
                        $dups = $existingParamMap[$pName];
                        usort($dups, static function (array $a, array $b) use ($rowHasValue): int {
                            $aHas = $rowHasValue($a) ? 1 : 0;
                            $bHas = $rowHasValue($b) ? 1 : 0;
                            if ($aHas !== $bHas) {
                                return $bHas <=> $aHas;
                            }
                            $aVer = !empty($a['verified_at']) ? 1 : 0;
                            $bVer = !empty($b['verified_at']) ? 1 : 0;
                            return $bVer <=> $aVer;
                        });
                        $existingRow = $dups[0];
                        $this->db->execute(
                            "UPDATE results SET 
                                organization_id = :org_id,
                                test = :test,
                                section = :sec,
                                unit = CASE WHEN unit IS NULL OR unit = '' OR unit = '—' THEN :unit ELSE unit END,
                                reference_range = CASE WHEN reference_range IS NULL OR ((reference_range = '' OR reference_range = '—') AND (value IS NULL OR value = '' OR LOWER(value) = 'pending')) THEN :range ELSE reference_range END,
                                sub_table = COALESCE(sub_table, :sub_table),
                                result_note = COALESCE(result_note, :result_note)
                             WHERE id = :id",
                            [
                                'org_id' => $orgId,
                                'test' => $label,
                                'sec' => !empty($p['section']) ? trim((string)$p['section']) : null,
                                'unit' => $p['unit'] ?? '',
                                'range' => $p['reference_range'] ?: ($p['normal_value'] ?? ''),
                                'sub_table' => !empty($p['sub_table']) ? trim((string)$p['sub_table']) : null,
                                'result_note' => !empty($p['result_note']) ? trim((string)$p['result_note']) : null,
                                'id' => $existingRow['id'],
                            ]
                        );
                        for ($di = 1; $di < count($dups); $di++) {
                            $deleteIfSafe($dups[$di], $existingRow);
                        }
                    }
                }
                continue;
            }

            // Test has 0 parameters in catalog (single test)
            if ($obj) {
                $unitVal = $obj['unit'] ?? '—';
                $rangeVal = trim((string)($obj['reference_value'] ?? ''));
                if ($rangeVal === '' && !array_key_exists('reference_value', $obj)) {
                    $rangeVal = trim((string)($obj['normal_value'] ?: ($obj['normal_range'] ?? '')));
                } elseif ($rangeVal === '') {
                    $rangeVal = trim((string)($obj['normal_value'] ?? ''));
                }

                // Auto-determine initial value for qualitative serology / screening tests
                $isOptionsType = strtolower((string)($obj['result_type'] ?? '')) === 'options';
                $isQualitative = preg_match('/non[\s-]*reactive|negative|normal|nil/i', $rangeVal)
                    || (!$isOptionsType && strtolower((string)($obj['result_type'] ?? '')) !== 'numeric' && strtolower((string)($obj['result_type'] ?? '')) !== 'text'
                        && preg_match('/hiv|hbsag|hcv|vdrl|tpha|pylori|malaria|\bmp\b|screening|serology/i', $label . ' ' . (string)($obj['name'] ?? '')));
                $initialDefaultVal = '';
                // Pre-fill only a plain negative answer; never pre-fill quantitative (ELISA / titre / index) tests.
                $isQuantitative = preg_match('/elisa|titre|titer|index|cutoff|cut[\s-]*off|\bcoi\b|\bs\/co\b/i', $label . ' ' . (string)($obj['name'] ?? '') . ' ' . $rangeVal);
                $negativeAnswer = '/^(non[\s-]*reactive|negative|nil|not\s+detected|absent)$/i';
                if (($isOptionsType || $isQualitative) && !$isQuantitative) {
                    $optList = array_values(array_filter(array_map('trim', preg_split('/[|,]/', (string)($obj['result_options'] ?? '')) ?: [])));
                    if (preg_match($negativeAnswer, $rangeVal)) {
                        $initialDefaultVal = $rangeVal;
                    } elseif ($optList !== []) {
                        foreach (['Non-Reactive', 'Non Reactive', 'Negative'] as $pref) {
                            foreach ($optList as $o) {
                                if (strcasecmp($o, $pref) === 0) {
                                    $initialDefaultVal = $o;
                                    break 2;
                                }
                            }
                        }
                    } elseif ($rangeVal === '' || $rangeVal === '—') {
                        $initialDefaultVal = 'Negative';
                    }
                }

                // If detailed parameter rows exist from before when this test had parameters, remove them
                if ($detailed !== []) {
                    $keepVal = '';
                    $keepFlag = '';
                    $keepRowId = null;
                    foreach ($detailed as $dRow) {
                        if ($rowHasValue($dRow)) {
                            $keepVal = trim((string)$dRow['value']);
                            $keepFlag = (string)($dRow['flag'] ?? '');
                            $keepRowId = $dRow['id'];
                            break;
                        }
                    }
                    if ($keepVal === '' && $initialDefaultVal !== '') {
                        $keepVal = $initialDefaultVal;
                    }
                    foreach ($detailed as $dRow) {
                        if ($stubs === [] && $dRow['id'] === $keepRowId) {
                            $this->db->execute('DELETE FROM results WHERE id = :id', ['id' => $dRow['id']]);
                            continue;
                        }
                        $deleteIfSafe($dRow);
                    }
                    if ($stubs === []) {
                        $resId = 'RES-' . bin2hex(random_bytes(5));
                        $this->db->execute(
                            "INSERT INTO results (id, organization_id, lab_no, patient, test, section, parameter, value, unit, reference_range, sub_table, flag, sort_order, is_visible, print_page)
                             VALUES (:id, :org_id, :lab_no, :patient, :test, NULL, :param, :val, :unit, :range, NULL, :flag, :sort, 1, :print_page)",
                            [
                                'id' => $resId,
                                'org_id' => $orgId,
                                'lab_no' => $labNo,
                                'patient' => $patientName,
                                'test' => $label,
                                'param' => $label,
                                'val' => $keepVal,
                                'unit' => $unitVal,
                                'range' => $rangeVal,
                                'flag' => $keepFlag,
                                'sort' => $sortOrder++,
                                'print_page' => $keepPage,
                            ]
                        );
                    }
                }

                if ($stubs !== []) {
                    usort($stubs, static function (array $a, array $b) use ($rowHasValue): int {
                        $aHas = $rowHasValue($a) ? 1 : 0;
                        $bHas = $rowHasValue($b) ? 1 : 0;
                        if ($aHas !== $bHas) {
                            return $bHas <=> $aHas;
                        }
                        $aVer = !empty($a['verified_at']) ? 1 : 0;
                        $bVer = !empty($b['verified_at']) ? 1 : 0;
                        return $bVer <=> $aVer;
                    });
                    $firstStub = $stubs[0];
                    $currentStubVal = trim((string)($firstStub['value'] ?? ''));
                    if (($currentStubVal === '' || strcasecmp($currentStubVal, 'pending') === 0) && $initialDefaultVal !== '') {
                        $currentStubVal = $initialDefaultVal;
                    }
                    $this->db->execute(
                        "UPDATE results SET 
                            organization_id = :org_id,
                            test = :test,
                            parameter = :param,
                            section = NULL,
                            value = CASE WHEN value IS NULL OR value = '' OR LOWER(value) = 'pending' THEN :val ELSE value END,
                            unit = CASE WHEN unit IS NULL OR unit = '' OR unit = '—' THEN :unit ELSE unit END,
                            reference_range = CASE WHEN reference_range IS NULL OR ((reference_range = '' OR reference_range = '—') AND (value IS NULL OR value = '' OR LOWER(value) = 'pending')) THEN :range ELSE reference_range END
                         WHERE id = :id",
                        [
                            'org_id' => $orgId,
                            'test' => $label,
                            'param' => $label,
                            'val' => $currentStubVal,
                            'unit' => $unitVal,
                            'range' => $rangeVal,
                            'id' => $firstStub['id'],
                        ]
                    );
                    for ($si = 1; $si < count($stubs); $si++) {
                        $deleteIfSafe($stubs[$si], $firstStub);
                    }
                } elseif ($detailed === [] && $existingForTest === []) {
                    $resId = 'RES-' . bin2hex(random_bytes(5));
                    $this->db->execute(
                        "INSERT INTO results (id, organization_id, lab_no, patient, test, section, parameter, value, unit, reference_range, sub_table, flag, sort_order, is_visible, print_page)
                         VALUES (:id, :org_id, :lab_no, :patient, :test, NULL, :param, :val, :unit, :range, NULL, '', :sort, 1, :print_page)",
                        [
                            'id' => $resId,
                            'org_id' => $orgId,
                            'lab_no' => $labNo,
                            'patient' => $patientName,
                            'test' => $label,
                            'param' => $label,
                            'val' => $initialDefaultVal,
                            'unit' => $unitVal,
                            'range' => $rangeVal,
                            'sort' => $sortOrder++,
                            'print_page' => $keepPage,
                        ]
                    );
                }
                continue;
            }

            // Fallback for non-catalog tests
            if ($existingForTest === []) {
                $resId = 'RES-' . bin2hex(random_bytes(5));
                $this->db->execute(
                    "INSERT INTO results (id, organization_id, lab_no, patient, test, section, parameter, value, unit, reference_range, sub_table, flag, sort_order, is_visible, print_page)
                     VALUES (:id, :org_id, :lab_no, :patient, :test, NULL, :param, '', '—', '—', NULL, '', :sort, 1, :print_page)",
                    [
                        'id' => $resId,
                        'org_id' => $orgId,
                        'lab_no' => $labNo,
                        'patient' => $patientName,
                        'test' => $label,
                        'param' => $label,
                        'sort' => $sortOrder++,
                        'print_page' => $keepPage,
                    ]
                );
            }
        }

        // Clean empty stubs
        $this->db->execute(
            "DELETE FROM results WHERE lab_no = :lab_no AND organization_id = :org_id AND (parameter IS NULL OR parameter = '') AND (value IS NULL OR value = '')",
            ['lab_no' => $labNo, 'org_id' => $orgId]
        );

        // Ensure parameter label is never empty on screening rows (without overwriting custom values or ELISA/Non-Reactive settings)
        $this->db->execute(
            "UPDATE results SET 
                parameter = CASE WHEN parameter IS NULL OR parameter = '' OR parameter = '—' THEN test ELSE parameter END
             WHERE lab_no = :lab_no AND organization_id = :org_id
               AND (parameter IS NULL OR parameter = '' OR parameter = '—')",
            ['lab_no' => $labNo, 'org_id' => $orgId]
        );

        return $this->getResultsByLabNo($labNo, $orgId);
    }

    public function saveResultsBatch(string $labNo, array $items, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgSql = $orgId !== null ? ' AND organization_id = :org' : '';
        $orgParam = $orgId !== null ? ['org' => $orgId] : [];
        foreach ($items as $item) {
            $id = $item['id'] ?? '';
            if ($id === '') continue;
            $visible = array_key_exists('is_visible', $item)
                ? ((int)$item['is_visible'] ? 1 : 0)
                : null;
            $hasSub = array_key_exists('sub_table', $item);
            $subVal = $hasSub ? ($item['sub_table'] !== null && trim((string)$item['sub_table']) !== '' ? (string)$item['sub_table'] : null) : null;
            $hasNote = array_key_exists('result_note', $item);
            $noteVal = $hasNote ? ($item['result_note'] !== null && trim((string)$item['result_note']) !== '' ? (string)$item['result_note'] : null) : null;

            $hasValForPrint = trim((string)($item['value'] ?? '')) !== '';
            $restorePrintPage = ($visible === 1 && $hasValForPrint) ? 1 : 0;

            $this->db->execute(
                "UPDATE results SET 
                    value = :value, 
                    unit = COALESCE(:unit, unit), 
                    reference_range = COALESCE(:range, reference_range), 
                    flag = :flag,
                    is_visible = COALESCE(:is_visible, is_visible),
                    print_page = CASE WHEN :restore_page = 1 AND (print_page IS NULL OR print_page <= 0) THEN 1 ELSE print_page END,
                    sub_table = CASE WHEN :has_sub = 1 THEN :sub_table ELSE sub_table END,
                    result_note = CASE WHEN :has_note = 1 THEN :result_note ELSE result_note END
                 WHERE id = :id AND lab_no = :lab_no{$orgSql}",
                $orgParam + [
                    'id' => $id,
                    'lab_no' => $labNo,
                    'value' => $item['value'] ?? '',
                    'unit' => $item['unit'] ?? null,
                    'range' => $item['reference_range'] ?? null,
                    'flag' => $item['flag'] ?? '',
                    'is_visible' => $visible,
                    'restore_page' => $restorePrintPage,
                    'has_sub' => $hasSub ? 1 : 0,
                    'sub_table' => $subVal,
                    'has_note' => $hasNote ? 1 : 0,
                    'result_note' => $noteVal,
                ]
            );
        }
        return true;
    }

    public function verifyAllByLabNo(string $labNo, string $verifiedBy, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgSql = $orgId !== null ? ' AND organization_id = :org' : '';
        $orgParam = $orgId !== null ? ['org' => $orgId] : [];
        $ok = $this->db->execute(
            "UPDATE results SET verified_at = :vat, verified_by = :by WHERE lab_no = :lab_no{$orgSql}",
            ['vat' => date('Y-m-d H:i:s'), 'lab_no' => $labNo, 'by' => $verifiedBy] + $orgParam
        );
        if ($ok) {
            $this->db->execute(
                "UPDATE lab_entries SET status = 'verified' WHERE lab_no = :lab_no{$orgSql}",
                ['lab_no' => $labNo] + $orgParam
            );
        }
        return $ok;
    }

    public function saveResultEntry(string $id, array $data): bool
    {
        return $this->db->execute(
            "UPDATE results SET parameter = :parameter, value = :value, unit = :unit, flag = :flag WHERE id = :id",
            [
                'id' => $id,
                'parameter' => $data['parameter'] ?? null,
                'value' => $data['value'] ?? null,
                'unit' => $data['unit'] ?? null,
                'flag' => $data['flag'] ?? null,
            ]
        );
    }

    public function findResult(string $id): ?array
    {
        $orgId = \write_scope_org();
        if ($orgId !== null) {
            return $this->db->fetchOne(
                "SELECT * FROM results WHERE (id = :id OR lab_no = :lab) AND organization_id = :org LIMIT 1",
                ['id' => $id, 'lab' => $id, 'org' => $orgId]
            );
        }
        return $this->db->fetchOne(
            "SELECT * FROM results WHERE id = :id OR lab_no = :lab LIMIT 1",
            ['id' => $id, 'lab' => $id]
        );
    }

    public function getUnverifiedResults(string $orgId = 'ORG-001'): array
    {
        // One row per lab visit that has entered values still waiting for sign-off
        return $this->db->fetchAll(
            "SELECT
                r.lab_no,
                MAX(r.patient) AS patient,
                GROUP_CONCAT(DISTINCT r.test ORDER BY r.test SEPARATOR ', ') AS test,
                COUNT(*) AS param_count,
                SUM(CASE WHEN r.value IS NOT NULL AND r.value != '' THEN 1 ELSE 0 END) AS filled_count,
                MIN(r.id) AS id
             FROM results r
             WHERE r.organization_id = :org_id
               AND r.verified_at IS NULL
               AND EXISTS (
                    SELECT 1 FROM results r2
                    WHERE r2.lab_no = r.lab_no
                      AND r2.organization_id = :org_id2
                      AND r2.verified_at IS NULL
                      AND r2.value IS NOT NULL AND r2.value != ''
               )
             GROUP BY r.lab_no
             ORDER BY r.lab_no DESC",
            ['org_id' => $orgId, 'org_id2' => $orgId]
        );
    }

    public function verifyResult(string $id, string $verifiedBy): bool
    {
        $ok = $this->db->execute(
            "UPDATE results SET verified_at = :vat, verified_by = :by WHERE id = :id",
            ['vat' => date('Y-m-d H:i:s'), 'id' => $id, 'by' => $verifiedBy]
        );
        if ($ok) {
            $row = $this->findResult($id);
            if ($row) {
                $this->db->execute(
                    "UPDATE lab_entries SET status = 'verified' WHERE lab_no = :lab_no AND organization_id = :org",
                    ['lab_no' => $row['lab_no'], 'org' => (string)($row['organization_id'] ?? '')]
                );
            }
        }
        return $ok;
    }

    public function updateSampleStatus(string $sampleId, string $status): bool
    {
        $recv = in_array($status, ['received', 'processing', 'completed'], true) ? date('Y-m-d H:i') : null;
        $ok = $this->db->execute(
            "UPDATE samples SET status = :status, received_at = COALESCE(:recv, received_at) WHERE id = :id",
            ['id' => $sampleId, 'status' => $status, 'recv' => $recv]
        );
        if ($ok) {
            $sample = $this->db->fetchOne("SELECT lab_no, organization_id FROM samples WHERE id = :id", ['id' => $sampleId]);
            if ($sample) {
                $map = [
                    'received' => 'received',
                    'processing' => 'processing',
                    'completed' => 'completed',
                    'collected' => 'collected',
                ];
                if (isset($map[$status])) {
                    $this->db->execute(
                        "UPDATE lab_entries SET sample_status = :ss, status = CASE WHEN status = 'pending' THEN 'collected' ELSE status END WHERE lab_no = :lab_no AND organization_id = :org",
                        ['ss' => $map[$status], 'lab_no' => $sample['lab_no'], 'org' => (string)($sample['organization_id'] ?? '')]
                    );
                }
            }
        }
        return $ok;
    }

    public function getImagingScans(string $orgId = 'ORG-001'): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM imaging_scans WHERE organization_id = :org_id ORDER BY created_at DESC",
            ['org_id' => $orgId]
        );
    }

    public function findImagingScan(string $scanNo, ?string $orgId = null): ?array
    {
        $orgId = \write_scope_org($orgId);
        if ($orgId !== null && $orgId !== '') {
            return $this->db->fetchOne(
                "SELECT * FROM imaging_scans WHERE (scan_no = :scan_no OR id = :id) AND organization_id = :org_id LIMIT 1",
                ['scan_no' => $scanNo, 'id' => $scanNo, 'org_id' => $orgId]
            );
        }
        return $this->db->fetchOne(
            "SELECT * FROM imaging_scans WHERE scan_no = :scan_no OR id = :id LIMIT 1",
            ['scan_no' => $scanNo, 'id' => $scanNo]
        );
    }

    public function generateNextScanNo(string $modality, string $orgId = 'ORG-001'): string
    {
        $prefix = $this->modalityPrefix($modality);
        $row = $this->db->fetchOne(
            "SELECT MAX(CAST(SUBSTRING(scan_no, :len) AS UNSIGNED)) AS max_seq
             FROM imaging_scans
             WHERE organization_id = :org
               AND scan_no LIKE :like_pref",
            [
                'len' => strlen($prefix) + 2,
                'like_pref' => $prefix . '-%',
                'org' => $orgId
            ]
        );
        $maxExisting = (int)($row['max_seq'] ?? 0);
        $nextSeq = max($maxExisting + 1, 10001);

        return $prefix . '-' . $nextSeq;
    }

    public function createImagingScan(array $data): array
    {
        $id = 'IMG-' . bin2hex(random_bytes(5));
        $orgId = $data['organization_id'] ?? current_user()['organization_id'] ?? 'ORG-001';
        $scanNo = !empty($data['scan_no']) ? (string)$data['scan_no'] : $this->generateNextScanNo($data['modality'] ?? 'xray', $orgId);

        $ok = $this->db->execute(
            "INSERT INTO imaging_scans (id, organization_id, scan_no, lab_no, patient, patient_id, modality, study, status, scan_date, radiologist, doctor, clinical_notes, amount, paid, discount)
             VALUES (:id, :org_id, :scan_no, :lab_no, :patient, :patient_id, :modality, :study, :status, :scan_date, :radiologist, :doctor, :clinical_notes, :amount, :paid, :discount)",
            [
                'id' => $id,
                'org_id' => $orgId,
                'scan_no' => $scanNo,
                'lab_no' => $data['lab_no'] ?? null,
                'patient' => $data['patient'] ?? '',
                'patient_id' => $data['patient_id'] ?? null,
                'modality' => $data['modality'] ?? 'X-Ray',
                'study' => $data['study'] ?? '',
                'status' => $data['status'] ?? 'pending',
                'scan_date' => $data['scan_date'] ?? date('Y-m-d'),
                'radiologist' => $data['radiologist'] ?? null,
                'doctor' => $data['doctor'] ?? ($data['radiologist'] ?? null),
                'clinical_notes' => $data['clinical_notes'] ?? null,
                'amount' => (float)($data['amount'] ?? 0),
                'paid' => (float)($data['paid'] ?? 0),
                'discount' => (float)($data['discount'] ?? 0),
            ]
        );

        return ['success' => $ok, 'scan_no' => $scanNo, 'id' => $id];
    }

    public function updateImagingDoctor(string $scanNo, string $doctor, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgSql = $orgId !== null ? ' AND organization_id = :org' : '';
        $params = ['scan_no' => $scanNo, 'rad' => $doctor, 'doc' => $doctor];
        if ($orgId !== null) {
            $params['org'] = $orgId;
        }
        return $this->db->execute(
            "UPDATE imaging_scans SET radiologist = :rad, doctor = :doc WHERE scan_no = :scan_no{$orgSql}",
            $params
        );
    }

    public function saveImagingFindings(string $scanNo, array $data, ?string $orgId = null): bool
    {
        $orgId = \write_scope_org($orgId);
        $orgSql = $orgId !== null ? ' AND organization_id = :org' : '';
        $status = $data['status'] ?? 'reported';
        $rad = $data['radiologist'] ?? null;
        $findings = $data['findings'] ?? null;
        $impression = $data['impression'] ?? null;

        $params = [
            'scan_no' => $scanNo,
            'rad' => $rad,
            'findings' => $findings,
            'impression' => $impression,
            'status' => $status,
        ];
        if ($orgId !== null) {
            $params['org'] = $orgId;
        }

        $ok = $this->db->execute(
            "UPDATE imaging_scans SET radiologist = :rad, findings = :findings, impression = :impression, status = :status WHERE scan_no = :scan_no{$orgSql}",
            $params
        );

        if ($ok) {
            $scan = $this->findImagingScan($scanNo, $orgId);
            if ($scan && !empty($scan['lab_no'])) {
                $labNo = (string)$scan['lab_no'];
                $study = (string)($scan['study'] ?? '');
                $scanOrg = (string)($scan['organization_id'] ?? '');
                $fullNarrative = trim(($findings ?? '') . "\n\nIMPRESSION:\n" . ($impression ?? ''));
                try {
                    $this->db->execute(
                        "UPDATE results SET value = :val, verified_at = :vat, verified_by = :rad WHERE lab_no = :lab_no AND organization_id = :scan_org AND (test = :t OR test LIKE :t_like)",
                        [
                            'val' => $fullNarrative,
                            'vat' => date('Y-m-d H:i:s'),
                            'rad' => $rad ?: 'Consultant Radiologist',
                            'lab_no' => $labNo,
                            'scan_org' => $scanOrg,
                            't' => $study,
                            't_like' => '%' . $study . '%',
                        ]
                    );
                } catch (\Throwable) {}
            }
        }

        return $ok;
    }

    public function getCollectionCenters(): array
    {
        return $this->db->fetchAll("SELECT * FROM collection_centers ORDER BY name");
    }

    public function countPendingSamples(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM samples WHERE organization_id = :org_id AND status NOT IN ('completed')",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countSamplesToday(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM samples WHERE organization_id = :org_id AND DATE(created_at) = CURDATE()",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countPendingResults(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND verified_at IS NULL AND (value IS NULL OR value = '')",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countPendingVerification(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND verified_at IS NULL AND value IS NOT NULL AND value != ''",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countVerifiedToday(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND DATE(verified_at) = CURDATE()",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function getCriticalResults(?string $orgId = null): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        return $this->db->fetchAll(
            "SELECT * FROM results
             WHERE organization_id = :org_id
               AND flag IN ('critical', 'H', 'L')
             ORDER BY created_at DESC LIMIT 100",
            ['org_id' => $orgId]
        );
    }

    public function countCritical(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND flag IN ('critical','H','L') AND verified_at IS NULL",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countImagingPending(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM imaging_scans WHERE organization_id = :org_id AND status IN ('pending','in_progress')",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countImagingReported(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM imaging_scans WHERE organization_id = :org_id AND status IN ('reported','completed')",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countImagingToday(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS cnt FROM imaging_scans WHERE organization_id = :org_id AND scan_date = CURDATE()",
            ['org_id' => $orgId]
        );
        return (int)($row['cnt'] ?? 0);
    }

    public function countTotalBiomarkers(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne("SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id", ['org_id' => $orgId]);
        return (int)($row['cnt'] ?? 0);
    }

    public function countOutOfRange(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne("SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND flag IN ('critical','H','L')", ['org_id' => $orgId]);
        return (int)($row['cnt'] ?? 0);
    }

    public function countInReview(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne("SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND verified_at IS NULL", ['org_id' => $orgId]);
        return (int)($row['cnt'] ?? 0);
    }

    public function countInRange(string $orgId = 'ORG-001'): int
    {
        $row = $this->db->fetchOne("SELECT COUNT(*) AS cnt FROM results WHERE organization_id = :org_id AND (verified_at IS NOT NULL OR (value IS NOT NULL AND value != '')) AND (flag IS NULL OR flag = '' OR flag = 'normal')", ['org_id' => $orgId]);
        return (int)($row['cnt'] ?? 0);
    }

    public function getRealAverageTATMinutes(): int
    {
        $row = $this->db->fetchOne(
            "SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE, le.created_at, r.verified_at))) AS avg_tat
             FROM results r
             JOIN lab_entries le ON le.lab_no = r.lab_no
             WHERE r.verified_at IS NOT NULL"
        );
        $tat = (int)($row['avg_tat'] ?? 0);
        if ($tat > 0) {
            return $tat;
        }

        // If no verified results yet, measure average processing duration of current active samples
        $row2 = $this->db->fetchOne(
            "SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE, created_at, NOW()))) AS avg_elapsed
             FROM lab_entries WHERE status IN ('pending','collected','processing','received')"
        );
        return max(15, (int)($row2['avg_elapsed'] ?? 28));
    }

    public function getRealVerificationRate(): float
    {
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN verified_at IS NOT NULL THEN 1 ELSE 0 END) AS verified
             FROM results"
        );
        $total = (int)($row['total'] ?? 0);
        if ($total === 0) {
            return 100.0;
        }
        $verified = (int)($row['verified'] ?? 0);
        return round(($verified / $total) * 100, 1);
    }

    public function getRealDepartmentCounts(int $limit = 4, ?string $orgId = null): array
    {
        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $lim = (int)$limit;
        return $this->db->fetchAll(
            "SELECT COALESCE(NULLIF(t.category, ''), 'General Pathology') AS dept,
                    COUNT(DISTINCT r.id) AS biomarker_count,
                    COUNT(DISTINCT r.lab_no) AS order_count,
                    SUM(CASE WHEN r.flag IN ('critical','H','L') THEN 1 ELSE 0 END) AS out_of_range
             FROM results r
             LEFT JOIN tests t ON ((t.name = r.test OR t.code = r.test) AND t.organization_id = :t_org)
             WHERE r.organization_id = :r_org
             GROUP BY COALESCE(NULLIF(t.category, ''), 'General Pathology')
             ORDER BY biomarker_count DESC
             LIMIT " . $lim,
            ['t_org' => $orgId, 'r_org' => $orgId]
        );
    }

    public function getRealOrganMetrics(array $keywords, ?string $orgId = null): array
    {
        if (empty($keywords)) {
            return ['total' => 0, 'out_of_range' => 0, 'in_review' => 0, 'in_range' => 0];
        }

        $orgId = $orgId ?? (function_exists('current_org_id') ? current_org_id() : 'ORG-001');
        $clauses = [];
        $params = ['org_id' => $orgId];
        foreach ($keywords as $i => $kw) {
            $clauses[] = "(test LIKE :kt{$i} OR parameter LIKE :kp{$i} OR section LIKE :ks{$i})";
            $params["kt{$i}"] = '%' . $kw . '%';
            $params["kp{$i}"] = '%' . $kw . '%';
            $params["ks{$i}"] = '%' . $kw . '%';
        }
        $where = implode(' OR ', $clauses);

        $sql = "SELECT COUNT(*) AS total,
                       SUM(CASE WHEN flag IN ('critical','H','L') THEN 1 ELSE 0 END) AS out_of_range,
                       SUM(CASE WHEN verified_at IS NULL AND (value IS NULL OR value = '') THEN 1 ELSE 0 END) AS in_review,
                       SUM(CASE WHEN (verified_at IS NOT NULL OR (value IS NOT NULL AND value != '')) AND (flag IS NULL OR flag = '' OR flag = 'normal') THEN 1 ELSE 0 END) AS in_range
                FROM results
                WHERE organization_id = :org_id AND ({$where})";

        $row = $this->db->fetchOne($sql, $params);
        return [
            'total' => (int)($row['total'] ?? 0),
            'out_of_range' => (int)($row['out_of_range'] ?? 0),
            'in_review' => (int)($row['in_review'] ?? 0),
            'in_range' => (int)($row['in_range'] ?? 0),
        ];
    }

    public function modalityPrefix(string $modality): string
    {
        $m = strtolower(trim($modality));
        if (str_contains($m, 'mri')) return 'MRI';
        if (str_contains($m, 'ct')) return 'CT';
        if (str_contains($m, 'ultra') || $m === 'us') return 'US';
        if (str_contains($m, 'ecg') || str_contains($m, 'echo')) return 'ECG';
        return 'XR';
    }
}
