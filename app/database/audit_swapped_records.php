<?php

declare(strict_types=1);

/**
 * Read-only audit script to detect patients whose MR link, lab results,
 * imaging scans, or due payments were swapped onto another patient
 * (for example after legacy setup.php renumbering).
 *
 * Strictly SELECT-only. Makes zero changes to the database.
 *
 * CLI usage:
 *   php app/database/audit_swapped_records.php [--alt-env] [ORG-ID]
 */

$useAltEnv = false;
$targetOrg = null;
if (PHP_SAPI === 'cli') {
    for ($i = 1; $i < $argc; $i++) {
        $arg = trim((string)$argv[$i]);
        if ($arg === '--alt-env') {
            $useAltEnv = true;
        } elseif ($arg !== '' && !str_starts_with($arg, '--')) {
            $targetOrg = $arg;
        }
    }
} else {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $cur = $_SESSION['user'] ?? [];
    if (empty($cur['is_super_admin']) && ($cur['portal'] ?? '') !== 'admin') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden\n";
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    if (!empty($_GET['org'])) {
        $targetOrg = trim((string)$_GET['org']);
    }
}

if ($useAltEnv) {
    $envPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
    if (is_file($envPath) && is_readable($envPath)) {
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $altKeys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (!str_starts_with($trimmed, '#')) {
                continue;
            }
            $uncommented = ltrim(substr($trimmed, 1));
            if (!str_contains($uncommented, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $uncommented, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if (in_array($k, $altKeys, true) && $v !== '') {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }
}

require_once __DIR__ . '/Database.php';

use App\Database\Database;

function norm_name(?string $raw): string
{
    $s = strtolower(trim((string)$raw));
    $s = preg_replace('/^(mr|mrs|ms|miss|dr|baby|master|mst|m\/s|prof|sh|syed|ch|haji|hafiz)\.?\s+/i', '', $s) ?? $s;
    // Strip a second repeated title if present (e.g. "Mr. Mr. Ali")
    $s = preg_replace('/^(mr|mrs|ms|miss|dr|baby|master|mst|m\/s|prof)\.?\s+/i', '', $s) ?? $s;
    $s = preg_replace('/[^a-z0-9\s]/', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/', ' ', trim($s)) ?? $s;
    return $s;
}

function names_look_different(string $a, string $b): bool
{
    $na = norm_name($a);
    $nb = norm_name($b);
    if ($na === '' || $nb === '') {
        return false;
    }
    if ($na === $nb) {
        return false;
    }
    // Ignore simple prefix/suffix inclusion like "Fatima" vs "Fatima Bibi" when shorter has >= 5 chars?
    // Keep strict check, but classify near-matches separately so nothing real is hidden.
    return true;
}

function is_minor_variant(string $a, string $b): bool
{
    $na = norm_name($a);
    $nb = norm_name($b);
    if ($na === $nb) {
        return true;
    }
    if (strlen($na) >= 4 && strlen($nb) >= 4 && (str_contains($na, $nb) || str_contains($nb, $na))) {
        return true;
    }
    similar_text($na, $nb, $pct);
    return $pct >= 80.0;
}

$db = Database::getInstance();
if (!$db->isConnected()) {
    fwrite(STDERR, "ERROR: Database connection failed.\n");
    exit(1);
}

$orgs = $db->fetchAll("SELECT organization_id, COUNT(*) AS entries FROM lab_entries GROUP BY organization_id ORDER BY entries DESC");
echo "=== Organizations in connected database ===\n";
foreach ($orgs as $o) {
    echo "  {$o['organization_id']}: {$o['entries']} lab_entries\n";
}

$orgList = $targetOrg !== null
    ? [$targetOrg]
    : array_map(static fn($r) => (string)$r['organization_id'], $orgs);

foreach ($orgList as $orgId) {
    echo "\n============================================================\n";
    echo "AUDIT FOR ORGANIZATION: {$orgId}\n";
    echo "============================================================\n";

    // Build patients maps
    $patients = $db->fetchAll(
        "SELECT id, patient_no, title, full_name, phone, created_at FROM patients WHERE organization_id = :org",
        ['org' => $orgId]
    );
    $byNo = [];
    $byId = [];
    $byNormName = [];
    foreach ($patients as $p) {
        $pId = trim((string)($p['id'] ?? ''));
        $pNo = trim((string)($p['patient_no'] ?? ''));
        if ($pNo !== '') {
            $byNo[$pNo] = $p;
        }
        if ($pId !== '') {
            $byId[$pId] = $p;
        }
        $nn = norm_name((string)($p['full_name'] ?? ''));
        if ($nn !== '') {
            $byNormName[$nn][] = $p;
        }
    }
    echo "Patients: " . count($patients) . "\n";

    // 1. lab_entries vs patients (MR / patient_id link)
    $entries = $db->fetchAll(
        "SELECT id, lab_no, patient_id, patient_name, tests, amount, paid, status, created_at
         FROM lab_entries
         WHERE organization_id = :org
         ORDER BY created_at DESC",
        ['org' => $orgId]
    );
    echo "Lab entries: " . count($entries) . "\n";

    $entryByLabNo = [];
    $mrSwaps = [];
    $mrMinor = [];
    $mrOrphan = [];
    $mrAmbiguous = [];
    $mrViaInternalId = 0;

    foreach ($entries as $e) {
        $lNo = (string)$e['lab_no'];
        $entryByLabNo[$lNo] = $e;
        $rawPid = trim((string)($e['patient_id'] ?? ''));
        $eName = trim((string)($e['patient_name'] ?? ''));

        $matched = null;
        $matchType = '';
        if ($rawPid !== '' && isset($byNo[$rawPid]) && isset($byId[$rawPid]) && (string)$byNo[$rawPid]['id'] !== (string)$byId[$rawPid]['id']) {
            $mrAmbiguous[] = [
                'lab_no' => $lNo,
                'patient_id' => $rawPid,
                'entry_name' => $eName,
                'by_no_name' => (string)($byNo[$rawPid]['full_name'] ?? ''),
                'by_no_mr' => (string)($byNo[$rawPid]['patient_no'] ?? ''),
                'by_no_id' => (string)($byNo[$rawPid]['id'] ?? ''),
                'by_id_name' => (string)($byId[$rawPid]['full_name'] ?? ''),
                'by_id_mr' => (string)($byId[$rawPid]['patient_no'] ?? ''),
                'by_id_id' => (string)($byId[$rawPid]['id'] ?? ''),
                'created_at' => (string)($e['created_at'] ?? ''),
            ];
        }

        if ($rawPid !== '' && isset($byNo[$rawPid])) {
            $matched = $byNo[$rawPid];
            $matchType = 'patient_no';
        } elseif ($rawPid !== '' && isset($byId[$rawPid])) {
            $matched = $byId[$rawPid];
            $matchType = 'id';
            $mrViaInternalId++;
        }

        if (!$matched) {
            if ($rawPid !== '' && strtoupper($rawPid) !== 'WALK-IN') {
                $mrOrphan[] = $e;
            }
            continue;
        }

        $pName = trim((string)($matched['full_name'] ?? ''));
        if (names_look_different($eName, $pName)) {
            $altMatch = null;
            if ($matchType === 'patient_no' && isset($byId[$rawPid])) {
                $altP = $byId[$rawPid];
                if (!names_look_different($eName, (string)$altP['full_name']) || is_minor_variant($eName, (string)$altP['full_name'])) {
                    $altMatch = "MATCHES id={$altP['id']} (MR {$altP['patient_no']}, '{$altP['full_name']}')";
                }
            }
            $candidates = $byNormName[norm_name($eName)] ?? [];
            $candDesc = [];
            foreach ($candidates as $cp) {
                $candDesc[] = "MR {$cp['patient_no']}/id {$cp['id']}";
            }
            $row = [
                'lab_no' => $lNo,
                'patient_id' => $rawPid,
                'match_type' => $matchType,
                'matched_mr' => (string)($matched['patient_no'] ?? ''),
                'matched_id' => (string)($matched['id'] ?? ''),
                'entry_name' => $eName,
                'patient_name' => $pName,
                'tests' => (string)($e['tests'] ?? ''),
                'created_at' => (string)($e['created_at'] ?? ''),
                'alt_match' => $altMatch,
                'candidates' => $candDesc,
            ];
            if (is_minor_variant($eName, $pName)) {
                $mrMinor[] = $row;
            } else {
                $mrSwaps[] = $row;
            }
        }
    }

    echo "\n[1] LAB_ENTRIES -> PATIENTS (MR Link Mismatches)\n";
    echo "    Entries linked via internal patients.id (auto-resolved by new UI): {$mrViaInternalId}\n";
    echo "    Ambiguous patient_id (matches BOTH a patient_no AND a different patients.id): " . count($mrAmbiguous) . "\n";
    echo "    Orphan patient_id (no matching patient row): " . count($mrOrphan) . "\n";
    echo "    Minor spelling variants (same person): " . count($mrMinor) . "\n";
    echo "    REAL SWAPS (different patient name on MR): " . count($mrSwaps) . "\n";
    foreach ($mrSwaps as $s) {
        $extra = '';
        if (!empty($s['alt_match'])) {
            $extra .= " | NOTE: {$s['alt_match']}";
        } elseif (!empty($s['candidates'])) {
            $extra .= " | Likely true patient: " . implode(', ', $s['candidates']);
        }
        echo "      - {$s['lab_no']} ({$s['created_at']}) | pid={$s['patient_id']} ({$s['match_type']}->MR {$s['matched_mr']}/id {$s['matched_id']}) | Entry='{$s['entry_name']}' vs Patients='{$s['patient_name']}'{$extra} | Tests: {$s['tests']}\n";
    }
    if (!empty($mrOrphan)) {
        echo "    Orphan details (first 30):\n";
        foreach (array_slice($mrOrphan, 0, 30) as $o) {
            echo "      - {$o['lab_no']} ({$o['created_at']}) | pid={$o['patient_id']} | Entry='{$o['patient_name']}' | Tests: {$o['tests']}\n";
        }
    }

    // 2. results vs lab_entries
    $resGroups = $db->fetchAll(
        "SELECT r.lab_no, r.patient AS result_patient,
                COUNT(*) AS total_rows,
                SUM(CASE WHEN r.value IS NOT NULL AND TRIM(r.value) != '' AND TRIM(r.value) NOT IN ('-', '—') AND LOWER(TRIM(r.value)) != 'pending' THEN 1 ELSE 0 END) AS filled_rows,
                GROUP_CONCAT(DISTINCT r.test SEPARATOR ', ') AS tests
         FROM results r
         WHERE r.organization_id = :org
           AND r.patient IS NOT NULL AND TRIM(r.patient) != ''
         GROUP BY r.lab_no, r.patient",
        ['org' => $orgId]
    );

    $resSwapsFilled = [];
    $resSwapsEmpty = [];
    $resOrphan = [];
    foreach ($resGroups as $rg) {
        $lNo = (string)$rg['lab_no'];
        if (!isset($entryByLabNo[$lNo])) {
            if ((int)$rg['filled_rows'] > 0) {
                $resOrphan[] = $rg;
            }
            continue;
        }
        $eName = trim((string)($entryByLabNo[$lNo]['patient_name'] ?? ''));
        $rName = trim((string)($rg['result_patient'] ?? ''));
        if (names_look_different($eName, $rName) && !is_minor_variant($eName, $rName)) {
            $item = [
                'lab_no' => $lNo,
                'entry_name' => $eName,
                'result_patient' => $rName,
                'filled_rows' => (int)$rg['filled_rows'],
                'total_rows' => (int)$rg['total_rows'],
                'tests' => (string)$rg['tests'],
                'created_at' => (string)($entryByLabNo[$lNo]['created_at'] ?? ''),
            ];
            if ((int)$rg['filled_rows'] > 0) {
                $resSwapsFilled[] = $item;
            } else {
                $resSwapsEmpty[] = $item;
            }
        }
    }

    echo "\n[2] RESULTS -> LAB_ENTRIES (Swapped Lab Results)\n";
    echo "    Swapped with FILLED result values: " . count($resSwapsFilled) . "\n";
    echo "    Swapped with ONLY empty/pending rows: " . count($resSwapsEmpty) . "\n";
    echo "    Orphan filled results (lab_no deleted/missing): " . count($resOrphan) . "\n";
    foreach ($resSwapsFilled as $s) {
        echo "      - {$s['lab_no']} ({$s['created_at']}) | Entry='{$s['entry_name']}' vs Result='{$s['result_patient']}' | filled={$s['filled_rows']}/{$s['total_rows']} | Tests: {$s['tests']}\n";
    }
    foreach ($resSwapsEmpty as $s) {
        echo "      - [EMPTY] {$s['lab_no']} ({$s['created_at']}) | Entry='{$s['entry_name']}' vs Result='{$s['result_patient']}' | rows={$s['total_rows']} | Tests: {$s['tests']}\n";
    }

    // 3. imaging_scans vs lab_entries & patients
    $scans = $db->fetchAll(
        "SELECT id, scan_no, lab_no, patient_id, patient, modality, study, status, scan_date, findings
         FROM imaging_scans
         WHERE organization_id = :org
         ORDER BY scan_date DESC",
        ['org' => $orgId]
    );
    $scanLabSwaps = [];
    $scanPatSwaps = [];
    foreach ($scans as $sc) {
        $sPat = trim((string)($sc['patient'] ?? ''));
        $lNo = trim((string)($sc['lab_no'] ?? ''));
        $sPid = trim((string)($sc['patient_id'] ?? ''));

        if ($lNo !== '' && isset($entryByLabNo[$lNo])) {
            $eName = trim((string)($entryByLabNo[$lNo]['patient_name'] ?? ''));
            if (names_look_different($eName, $sPat) && !is_minor_variant($eName, $sPat)) {
                $scanLabSwaps[] = [
                    'scan_no' => $sc['scan_no'],
                    'lab_no' => $lNo,
                    'scan_patient' => $sPat,
                    'entry_name' => $eName,
                    'study' => $sc['study'],
                    'scan_date' => $sc['scan_date'],
                ];
            }
        }

        $matchedP = $byNo[$sPid] ?? $byId[$sPid] ?? null;
        if ($matchedP) {
            $pName = trim((string)($matchedP['full_name'] ?? ''));
            if (names_look_different($pName, $sPat) && !is_minor_variant($pName, $sPat)) {
                $scanPatSwaps[] = [
                    'scan_no' => $sc['scan_no'],
                    'lab_no' => $lNo,
                    'patient_id' => $sPid,
                    'matched_mr' => (string)($matchedP['patient_no'] ?? ''),
                    'scan_patient' => $sPat,
                    'patient_name' => $pName,
                    'study' => $sc['study'],
                    'scan_date' => $sc['scan_date'],
                ];
            }
        }
    }

    echo "\n[3] IMAGING_SCANS (Swapped Scans)\n";
    echo "    Total scans: " . count($scans) . "\n";
    echo "    Scan patient != lab_entries patient: " . count($scanLabSwaps) . "\n";
    foreach ($scanLabSwaps as $s) {
        echo "      - {$s['scan_no']} / {$s['lab_no']} ({$s['scan_date']}) | Scan='{$s['scan_patient']}' vs Entry='{$s['entry_name']}' | Study: {$s['study']}\n";
    }
    echo "    Scan patient != patients table (MR mismatch): " . count($scanPatSwaps) . "\n";
    foreach ($scanPatSwaps as $s) {
        echo "      - {$s['scan_no']} / {$s['lab_no']} ({$s['scan_date']}) | pid={$s['patient_id']} (MR {$s['matched_mr']}) | Scan='{$s['scan_patient']}' vs Patients='{$s['patient_name']}' | Study: {$s['study']}\n";
    }

    // 4. due_payments vs lab_entries
    $dues = [];
    try {
        $dues = $db->fetchAll(
            "SELECT id, lab_no, patient_id, patient_name, amount_paid, payment_date
             FROM due_payments
             WHERE organization_id = :org
             ORDER BY payment_date DESC",
            ['org' => $orgId]
        );
    } catch (\Throwable $e) {}

    $dueSwaps = [];
    $duePatSwaps = [];
    foreach ($dues as $dp) {
        $lNo = trim((string)($dp['lab_no'] ?? ''));
        $dName = trim((string)($dp['patient_name'] ?? ''));
        $dPid = trim((string)($dp['patient_id'] ?? ''));
        if ($lNo !== '' && isset($entryByLabNo[$lNo])) {
            $eName = trim((string)($entryByLabNo[$lNo]['patient_name'] ?? ''));
            if (names_look_different($eName, $dName) && !is_minor_variant($eName, $dName)) {
                $dueSwaps[] = [
                    'id' => $dp['id'],
                    'lab_no' => $lNo,
                    'payment_patient' => $dName,
                    'entry_name' => $eName,
                    'amount' => $dp['amount_paid'],
                    'date' => $dp['payment_date'],
                ];
            }
        }
        $matchedDp = $byNo[$dPid] ?? $byId[$dPid] ?? null;
        if ($matchedDp && $dName !== '') {
            $pName = trim((string)($matchedDp['full_name'] ?? ''));
            if (names_look_different($pName, $dName) && !is_minor_variant($pName, $dName)) {
                $duePatSwaps[] = [
                    'id' => $dp['id'],
                    'lab_no' => $lNo,
                    'patient_id' => $dPid,
                    'matched_mr' => (string)($matchedDp['patient_no'] ?? ''),
                    'payment_patient' => $dName,
                    'patient_name' => $pName,
                    'amount' => $dp['amount_paid'],
                    'date' => $dp['payment_date'],
                ];
            }
        }
    }

    echo "\n[4] DUE_PAYMENTS (Swapped Payments)\n";
    echo "    Total due payments: " . count($dues) . "\n";
    echo "    Payment patient != lab_entries patient: " . count($dueSwaps) . "\n";
    foreach ($dueSwaps as $s) {
        echo "      - {$s['id']} | {$s['lab_no']} ({$s['date']}) | Payment='{$s['payment_patient']}' Rs {$s['amount']} sitting on Entry='{$s['entry_name']}'\n";
    }
    echo "    Payment patient != patients table (MR mismatch): " . count($duePatSwaps) . "\n";
    foreach ($duePatSwaps as $s) {
        echo "      - {$s['id']} | {$s['lab_no']} ({$s['date']}) | pid={$s['patient_id']} (MR {$s['matched_mr']}) | Payment='{$s['payment_patient']}' vs Patients='{$s['patient_name']}'\n";
    }

    // 5. Shared patient_id holding 2+ distinct people in lab_entries (signature of setup.php cascading renumber)
    $pidGroups = [];
    foreach ($entries as $e) {
        $rawPid = trim((string)($e['patient_id'] ?? ''));
        if ($rawPid === '' || strtoupper($rawPid) === 'WALK-IN') {
            continue;
        }
        $pidGroups[$rawPid][] = $e;
    }
    $sharedPids = [];
    foreach ($pidGroups as $pid => $group) {
        $distinct = [];
        foreach ($group as $row) {
            $nm = trim((string)($row['patient_name'] ?? ''));
            if ($nm === '') {
                continue;
            }
            $foundExisting = false;
            foreach (array_keys($distinct) as $existingName) {
                if (!names_look_different($existingName, $nm) || is_minor_variant($existingName, $nm)) {
                    $distinct[$existingName][] = (string)$row['lab_no'];
                    $foundExisting = true;
                    break;
                }
            }
            if (!$foundExisting) {
                $distinct[$nm] = [(string)$row['lab_no']];
            }
        }
        if (count($distinct) > 1) {
            $owner = $byNo[$pid] ?? $byId[$pid] ?? null;
            $sharedPids[] = [
                'pid' => $pid,
                'owner' => $owner ? ("MR {$owner['patient_no']}/id {$owner['id']} '{$owner['full_name']}'") : 'NO MATCH',
                'people' => $distinct,
            ];
        }
    }
    echo "\n[5] SHARED PATIENT_ID COLLAPSES (2+ different people on same patient_id)\n";
    echo "    Collided patient_id groups: " . count($sharedPids) . "\n";
    foreach ($sharedPids as $sp) {
        $parts = [];
        foreach ($sp['people'] as $nm => $labs) {
            $parts[] = "'{$nm}' (" . implode(', ', $labs) . ")";
        }
        echo "      - pid={$sp['pid']} [currently {$sp['owner']}]: " . implode('  +  ', $parts) . "\n";
    }

    // 6. Foreign / unbooked tests sitting inside results for a lab_no
    $allResTests = $db->fetchAll(
        "SELECT lab_no, test,
                MAX(COALESCE(patient, '')) AS result_patient,
                SUM(CASE WHEN value IS NOT NULL AND TRIM(value) != '' AND TRIM(value) NOT IN ('-', '—') AND LOWER(TRIM(value)) != 'pending' THEN 1 ELSE 0 END) AS filled_rows
         FROM results
         WHERE organization_id = :org
         GROUP BY lab_no, test",
        ['org' => $orgId]
    );
    $foreignTests = [];
    foreach ($allResTests as $rt) {
        $lNo = (string)$rt['lab_no'];
        if (!isset($entryByLabNo[$lNo])) {
            continue;
        }
        $bookedRaw = strtolower(trim((string)($entryByLabNo[$lNo]['tests'] ?? '')));
        $rTest = trim((string)($rt['test'] ?? ''));
        if ($bookedRaw === '' || $rTest === '') {
            continue;
        }
        $rTestLow = strtolower($rTest);
        $rTestHead = strtolower(trim(explode('(', $rTest)[0]));
        if (!str_contains($bookedRaw, $rTestLow) && ($rTestHead === '' || !str_contains($bookedRaw, $rTestHead))) {
            $foreignTests[] = [
                'lab_no' => $lNo,
                'entry_name' => (string)$entryByLabNo[$lNo]['patient_name'],
                'result_patient' => (string)$rt['result_patient'],
                'foreign_test' => $rTest,
                'filled_rows' => (int)$rt['filled_rows'],
                'booked_tests' => (string)$entryByLabNo[$lNo]['tests'],
            ];
        }
    }
    echo "\n[6] FOREIGN / UNBOOKED TESTS IN RESULTS (test in results not in lab_entries.tests)\n";
    echo "    Foreign test groups: " . count($foreignTests) . "\n";
    foreach ($foreignTests as $ft) {
        $tag = $ft['filled_rows'] > 0 ? "FILLED({$ft['filled_rows']})" : 'EMPTY';
        echo "      - [{$tag}] {$ft['lab_no']} | Entry='{$ft['entry_name']}' (ResPat='{$ft['result_patient']}') | Foreign test='{$ft['foreign_test']}' | Booked='{$ft['booked_tests']}'\n";
    }
}
