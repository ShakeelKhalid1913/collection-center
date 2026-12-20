<?php
/**
 * Find (and optionally repair) results / imaging_scans whose patient name
 * does not match the lab_entries row sharing the same lab_no.
 *
 * Default: dry-run list only. Nothing is moved until you pass --apply or ?apply=1.
 *
 * Usage (CLI):
 *   php app/database/repair_misplaced_results.php
 *   php app/database/repair_misplaced_results.php --org=ORG-774
 *   php app/database/repair_misplaced_results.php --org=ORG-774 --apply
 *
 * Usage (browser, admin / super admin session):
 *   /database/repair_misplaced_results.php?org=ORG-774
 *   /database/repair_misplaced_results.php?org=ORG-774&apply=1
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
$apply = false;
$orgFilter = '';

if ($isCli) {
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            $apply = true;
        } elseif (str_starts_with($arg, '--org=')) {
            $orgFilter = trim(substr($arg, 6));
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
        echo "Forbidden: admin or super admin session required.\n";
        exit;
    }
    $apply = isset($_GET['apply']);
    $orgFilter = trim((string)($_GET['org'] ?? ''));
}

header_remove();
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
}

function normalize_patient_key(string $name): string
{
    $name = strtoupper(trim($name));
    $name = preg_replace('/^(MR|MRS|MS|MISS|DR|BABY|MASTER|B\/O|S\/O|D\/O|W\/O)[\.\s]+/i', '', $name) ?? $name;
    $name = preg_replace('/[^A-Z0-9]+/', '', $name) ?? $name;
    return $name;
}

function names_match(string $a, string $b): bool
{
    $ka = normalize_patient_key($a);
    $kb = normalize_patient_key($b);
    if ($ka === '' || $kb === '') {
        return false;
    }
    if ($ka === $kb) {
        return true;
    }
    // Containment handles "MARYYAM" vs "MARYAM" style typos when one is clearly a subset.
    if (strlen($ka) >= 4 && strlen($kb) >= 4 && (str_contains($ka, $kb) || str_contains($kb, $ka))) {
        return true;
    }
    similar_text($ka, $kb, $pct);
    return $pct >= 88.0;
}

function is_blank_result_value(?string $value): bool
{
    $v = trim((string)$value);
    return $v === '' || $v === '-' || $v === '—' || strcasecmp($v, 'pending') === 0;
}

$db = db();
$logs = [];
$logs[] = '=== Misplaced results / scans repair ===';
$logs[] = 'Mode: ' . ($apply ? 'APPLY (writes enabled)' : 'DRY-RUN (list only)');
$logs[] = 'Org filter: ' . ($orgFilter !== '' ? $orgFilter : '(all organizations)');
$logs[] = '';

$orgSql = $orgFilter !== '' ? ' AND organization_id = :org' : '';
$orgParam = $orgFilter !== '' ? ['org' => $orgFilter] : [];

$entries = $db->fetchAll(
    "SELECT id, organization_id, lab_no, patient_name, tests, created_at
     FROM lab_entries
     WHERE lab_no IS NOT NULL AND lab_no != ''{$orgSql}
     ORDER BY organization_id ASC, created_at ASC",
    $orgParam
);

$entryByOrgLab = [];
$entriesByOrgName = [];
foreach ($entries as $e) {
    $org = (string)$e['organization_id'];
    $lab = (string)$e['lab_no'];
    $entryByOrgLab[$org][$lab] = $e;
    $key = normalize_patient_key((string)$e['patient_name']);
    if ($key !== '') {
        $entriesByOrgName[$org][$key][] = $e;
    }
}

$logs[] = 'Lab entries loaded: ' . count($entries);

$moves = []; // proposed result moves
$scanMoves = [];
$orphanDeletes = []; // blank stub rows under a wrong/current lab_no that should go after restore

// --- Results ---
$results = $db->fetchAll(
    "SELECT id, organization_id, lab_no, patient, test, parameter, value, created_at
     FROM results
     WHERE lab_no IS NOT NULL AND lab_no != ''{$orgSql}
     ORDER BY organization_id ASC, lab_no ASC, id ASC",
    $orgParam
);

$logs[] = 'Result rows loaded: ' . count($results);
$logs[] = '';

foreach ($results as $r) {
    $org = (string)($r['organization_id'] ?? '');
    $lab = (string)$r['lab_no'];
    $patientOnResult = trim((string)($r['patient'] ?? ''));
    $entry = $entryByOrgLab[$org][$lab] ?? null;

    if ($entry === null) {
        // Orphan result: no entry owns this lab_no in this org. Try to place by patient name.
        $target = findBestEntryForPatient($entriesByOrgName[$org] ?? [], $patientOnResult, null);
        if ($target !== null) {
            $moves[] = [
                'id' => $r['id'],
                'org' => $org,
                'from' => $lab,
                'to' => (string)$target['lab_no'],
                'patient' => $patientOnResult,
                'entry_patient' => (string)$target['patient_name'],
                'test' => (string)$r['test'],
                'parameter' => (string)($r['parameter'] ?? ''),
                'value' => (string)($r['value'] ?? ''),
                'reason' => 'orphan_result_matched_by_patient',
            ];
        }
        continue;
    }

    $entryPatient = trim((string)$entry['patient_name']);
    if ($patientOnResult === '' || names_match($patientOnResult, $entryPatient)) {
        continue;
    }

    $target = findBestEntryForPatient($entriesByOrgName[$org] ?? [], $patientOnResult, $lab);
    if ($target === null) {
        $moves[] = [
            'id' => $r['id'],
            'org' => $org,
            'from' => $lab,
            'to' => '',
            'patient' => $patientOnResult,
            'entry_patient' => $entryPatient,
            'test' => (string)$r['test'],
            'parameter' => (string)($r['parameter'] ?? ''),
            'value' => (string)($r['value'] ?? ''),
            'reason' => 'mismatch_no_target_found',
        ];
        continue;
    }

    $moves[] = [
        'id' => $r['id'],
        'org' => $org,
        'from' => $lab,
        'to' => (string)$target['lab_no'],
        'patient' => $patientOnResult,
        'entry_patient' => $entryPatient,
        'test' => (string)$r['test'],
        'parameter' => (string)($r['parameter'] ?? ''),
        'value' => (string)($r['value'] ?? ''),
        'reason' => 'patient_mismatch',
    ];
}

/**
 * @param array<string, list<array<string,mixed>>> $byName
 */
function findBestEntryForPatient(array $byName, string $patientName, ?string $excludeLabNo): ?array
{
    $want = normalize_patient_key($patientName);
    if ($want === '') {
        return null;
    }

    $candidates = [];
    foreach ($byName as $key => $list) {
        if ($key === $want || (strlen($want) >= 4 && strlen($key) >= 4 && (str_contains($key, $want) || str_contains($want, $key)))) {
            foreach ($list as $e) {
                if ($excludeLabNo !== null && (string)$e['lab_no'] === $excludeLabNo) {
                    continue;
                }
                $candidates[] = $e;
            }
            continue;
        }
        similar_text($key, $want, $pct);
        if ($pct >= 88.0) {
            foreach ($list as $e) {
                if ($excludeLabNo !== null && (string)$e['lab_no'] === $excludeLabNo) {
                    continue;
                }
                $candidates[] = $e;
            }
        }
    }

    if ($candidates === []) {
        return null;
    }

    // Prefer the most recent entry for that patient (renumber usually left results on an older number).
    usort($candidates, static function (array $a, array $b): int {
        return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
    });
    return $candidates[0];
}

$logs[] = '--- Result mismatches / orphans ---';
if ($moves === []) {
    $logs[] = '(none)';
} else {
    $movable = 0;
    $unresolved = 0;
    foreach ($moves as $m) {
        $valPreview = mb_substr(preg_replace('/\s+/', ' ', (string)$m['value']) ?? '', 0, 40);
        $arrow = $m['to'] !== '' ? "{$m['from']} -> {$m['to']}" : "{$m['from']} -> ???";
        $logs[] = sprintf(
            "[%s] %s | result=%s | entry_has=%s | %s / %s = %s | %s",
            $m['org'],
            $arrow,
            $m['patient'],
            $m['entry_patient'],
            $m['test'],
            $m['parameter'],
            $valPreview,
            $m['reason']
        );
        if ($m['to'] !== '') {
            $movable++;
        } else {
            $unresolved++;
        }
    }
    $logs[] = '';
    $logs[] = "Result rows to move: {$movable}; unresolved mismatches: {$unresolved}";
}

// After a planned move, clear destination placeholders that were auto-created when the
// report was opened under the wrong lab_no (blank stubs AND auto-default qualitative values
// that collide with an incoming restored test/parameter).
$incomingByDest = [];
foreach ($moves as $m) {
    if ($m['to'] === '') {
        continue;
    }
    $key = $m['org'] . '|' . $m['to'];
    $incomingByDest[$key]['org'] = $m['org'];
    $incomingByDest[$key]['lab'] = $m['to'];
    $tp = strtolower(trim($m['test']) . '|' . trim($m['parameter']));
    $incomingByDest[$key]['tests'][$tp] = true;
    $incomingByDest[$key]['test_names'][strtolower(trim($m['test']))] = true;
}
foreach ($incomingByDest as $dest) {
    $existing = $db->fetchAll(
        "SELECT id, patient, test, parameter, value, created_at
         FROM results
         WHERE organization_id = :org AND lab_no = :lab",
        ['org' => $dest['org'], 'lab' => $dest['lab']]
    );
    foreach ($existing as $row) {
        $tp = strtolower(trim((string)$row['test']) . '|' . trim((string)($row['parameter'] ?? '')));
        $tName = strtolower(trim((string)$row['test']));
        $blank = is_blank_result_value($row['value'] ?? null);
        $collides = isset($dest['tests'][$tp]) || isset($dest['test_names'][$tName]);
        // Keep destination rows that already have real values for tests we are NOT restoring.
        if (!$blank && !$collides) {
            continue;
        }
        $orphanDeletes[] = [
            'id' => $row['id'],
            'org' => $dest['org'],
            'lab' => $dest['lab'],
            'patient' => (string)$row['patient'],
            'test' => (string)$row['test'],
            'parameter' => (string)($row['parameter'] ?? ''),
            'reason' => $blank
                ? 'blank_stub_on_destination_before_restore'
                : 'replaced_by_restored_result',
        ];
    }
}

$logs[] = '';
$logs[] = '--- Blank stubs that would be removed on destination after restore ---';
if ($orphanDeletes === []) {
    $logs[] = '(none)';
} else {
    foreach ($orphanDeletes as $d) {
        $logs[] = sprintf(
            "[%s] %s | %s | %s / %s | %s",
            $d['org'],
            $d['lab'],
            $d['patient'],
            $d['test'],
            $d['parameter'],
            $d['reason']
        );
    }
    $logs[] = 'Blank stubs to delete: ' . count($orphanDeletes);
}

// --- Imaging scans ---
$scans = $db->fetchAll(
    "SELECT id, organization_id, lab_no, scan_no, patient, study, created_at
     FROM imaging_scans
     WHERE lab_no IS NOT NULL AND lab_no != ''{$orgSql}
     ORDER BY organization_id ASC, lab_no ASC, id ASC",
    $orgParam
);

$logs[] = '';
$logs[] = 'Imaging scans with lab_no loaded: ' . count($scans);
$logs[] = '--- Scan mismatches ---';

foreach ($scans as $s) {
    $org = (string)($s['organization_id'] ?? '');
    $lab = (string)$s['lab_no'];
    $scanPatient = trim((string)($s['patient'] ?? ''));
    $entry = $entryByOrgLab[$org][$lab] ?? null;
    if ($entry === null) {
        $target = findBestEntryForPatient($entriesByOrgName[$org] ?? [], $scanPatient, null);
        $scanMoves[] = [
            'id' => $s['id'],
            'org' => $org,
            'scan_no' => (string)$s['scan_no'],
            'from' => $lab,
            'to' => $target ? (string)$target['lab_no'] : '',
            'patient' => $scanPatient,
            'entry_patient' => $target ? (string)$target['patient_name'] : '(no entry)',
            'study' => (string)$s['study'],
            'reason' => $target ? 'orphan_scan_matched_by_patient' : 'orphan_scan_no_target',
            'action' => $target ? 'move' : 'detach',
        ];
        continue;
    }

    $entryPatient = trim((string)$entry['patient_name']);
    if ($scanPatient === '' || names_match($scanPatient, $entryPatient)) {
        continue;
    }

    $target = findBestEntryForPatient($entriesByOrgName[$org] ?? [], $scanPatient, $lab);
    $scanMoves[] = [
        'id' => $s['id'],
        'org' => $org,
        'scan_no' => (string)$s['scan_no'],
        'from' => $lab,
        'to' => $target ? (string)$target['lab_no'] : '',
        'patient' => $scanPatient,
        'entry_patient' => $entryPatient,
        'study' => (string)$s['study'],
        'reason' => $target ? 'patient_mismatch' : 'mismatch_detach',
        'action' => $target ? 'move' : 'detach',
    ];
}

if ($scanMoves === []) {
    $logs[] = '(none)';
} else {
    foreach ($scanMoves as $m) {
        $arrow = $m['action'] === 'detach'
            ? "{$m['from']} -> (detach lab_no)"
            : "{$m['from']} -> {$m['to']}";
        $logs[] = sprintf(
            "[%s] %s | scan=%s | result_patient=%s | entry_has=%s | %s | %s",
            $m['org'],
            $arrow,
            $m['scan_no'],
            $m['patient'],
            $m['entry_patient'],
            $m['study'],
            $m['reason']
        );
    }
    $logs[] = 'Scan rows to fix: ' . count($scanMoves);
}

// --- Apply ---
$moved = 0;
$detached = 0;
$deleted = 0;
if ($apply) {
    $logs[] = '';
    $logs[] = '--- Applying ---';

    foreach ($orphanDeletes as $d) {
        $db->execute('DELETE FROM results WHERE id = :id AND organization_id = :org', [
            'id' => $d['id'],
            'org' => $d['org'],
        ]);
        $deleted++;
    }

    foreach ($moves as $m) {
        if ($m['to'] === '') {
            continue;
        }
        $db->execute(
            'UPDATE results SET lab_no = :to WHERE id = :id AND organization_id = :org AND lab_no = :from',
            [
                'to' => $m['to'],
                'id' => $m['id'],
                'org' => $m['org'],
                'from' => $m['from'],
            ]
        );
        $moved++;
    }

    foreach ($scanMoves as $m) {
        if ($m['action'] === 'move' && $m['to'] !== '') {
            $db->execute(
                'UPDATE imaging_scans SET lab_no = :to WHERE id = :id AND organization_id = :org AND lab_no = :from',
                [
                    'to' => $m['to'],
                    'id' => $m['id'],
                    'org' => $m['org'],
                    'from' => $m['from'],
                ]
            );
            $moved++;
        } elseif ($m['action'] === 'detach') {
            $db->execute(
                "UPDATE imaging_scans SET lab_no = NULL WHERE id = :id AND organization_id = :org",
                ['id' => $m['id'], 'org' => $m['org']]
            );
            $detached++;
        }
    }

    try {
        audit_log(
            'REPAIR_MISPLACED',
            'results',
            $orgFilter !== '' ? $orgFilter : 'ALL',
            "Moved {$moved} rows, detached {$detached} scans, deleted {$deleted} blank stubs"
        );
    } catch (\Throwable) {}

    $logs[] = "Moved: {$moved}; detached scans: {$detached}; blank stubs deleted: {$deleted}";
} else {
    $logs[] = '';
    $logs[] = 'DRY-RUN complete. Re-run with --apply or ?apply=1 after reviewing the list above.';
}

echo implode("\n", $logs) . "\n";
