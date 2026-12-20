<?php
/**
 * Targeted repair for the two client cases only:
 *   1) MARYYAM  MR 1155 / L-10147 — restore results stuck under L-10200
 *   2) MUSTEHSIN MR 1210 / L-10202 — remove foreign Typhidot / X-ray rows
 *
 * Default: dry-run. Pass --apply or ?apply=1 to write.
 *   php app/database/repair_client_cases.php
 *   php app/database/repair_client_cases.php --apply
 *   /database/repair_client_cases.php?apply=1
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
$apply = false;

if ($isCli) {
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            $apply = true;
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
    $apply = isset($_GET['apply']);
    header('Content-Type: text/plain; charset=utf-8');
}

$org = 'ORG-774';
$db = db();
$logs = [];
$logs[] = '=== Client-case repair (Maryam + Mustehsin only) ===';
$logs[] = 'Mode: ' . ($apply ? 'APPLY' : 'DRY-RUN');
$logs[] = '';

function name_key(string $name): string
{
    $name = strtoupper(trim($name));
    $name = preg_replace('/^(MR|MRS|MS|MISS|DR|BABY|MASTER)[\.\s]+/i', '', $name) ?? $name;
    return preg_replace('/[^A-Z0-9]+/', '', $name) ?? $name;
}

function is_blank(?string $v): bool
{
    $v = trim((string)$v);
    return $v === '' || $v === '-' || $v === '—' || strcasecmp($v, 'pending') === 0;
}

function patient_matches(string $rowName, array $allowedKeys): bool
{
    $k = name_key($rowName);
    if ($k === '') {
        return false;
    }
    foreach ($allowedKeys as $want) {
        if ($k === $want || str_contains($k, $want) || str_contains($want, $k)) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------------
// 1) MARYYAM — L-10147
// ---------------------------------------------------------------------------
$maryamLab = 'L-10147';
$wrongLab = 'L-10200';
$maryamKeys = ['MARYYAM', 'MARYAM'];

$entry = $db->fetchOne(
    "SELECT lab_no, patient_name, tests FROM lab_entries WHERE organization_id = :org AND lab_no = :lab LIMIT 1",
    ['org' => $org, 'lab' => $maryamLab]
);
if (!$entry) {
    $logs[] = "FAIL: {$maryamLab} not found in {$org}";
} else {
    $logs[] = "Maryam entry: {$maryamLab} = " . (string)$entry['patient_name'];
}

$toMove = $db->fetchAll(
    "SELECT id, lab_no, patient, test, parameter, value
     FROM results
     WHERE organization_id = :org AND lab_no = :lab",
    ['org' => $org, 'lab' => $wrongLab]
);
$maryamMove = [];
foreach ($toMove as $r) {
    if (patient_matches((string)$r['patient'], $maryamKeys)) {
        $maryamMove[] = $r;
    }
}
$logs[] = "Maryam result rows under {$wrongLab} to move -> {$maryamLab}: " . count($maryamMove);

$destRows = $db->fetchAll(
    "SELECT id, patient, test, parameter, value
     FROM results
     WHERE organization_id = :org AND lab_no = :lab",
    ['org' => $org, 'lab' => $maryamLab]
);
$maryamDelete = [];
$incomingTests = [];
foreach ($maryamMove as $r) {
    $incomingTests[strtolower(trim((string)$r['test']))] = true;
}
foreach ($destRows as $r) {
    $t = strtolower(trim((string)$r['test']));
    $blank = is_blank($r['value'] ?? null);
    $collides = isset($incomingTests[$t]);
    if ($blank || $collides) {
        $maryamDelete[] = $r;
    }
}
$logs[] = "Stub/fake rows on {$maryamLab} to delete before restore: " . count($maryamDelete);

// ---------------------------------------------------------------------------
// 2) MUSTEHSIN — L-10202 — strip foreign results + scans
// ---------------------------------------------------------------------------
$mustLab = 'L-10202';
$mustKeys = ['MUSTEHSIN', 'MUSTEHSAN', 'MUSTEHSEEN'];

$mustEntry = $db->fetchOne(
    "SELECT lab_no, patient_name, tests FROM lab_entries WHERE organization_id = :org AND lab_no = :lab LIMIT 1",
    ['org' => $org, 'lab' => $mustLab]
);
if (!$mustEntry) {
    $logs[] = "FAIL: {$mustLab} not found in {$org}";
} else {
    $logs[] = "Mustehsin entry: {$mustLab} = " . (string)$mustEntry['patient_name'];
}

$mustResults = $db->fetchAll(
    "SELECT id, patient, test, parameter, value
     FROM results
     WHERE organization_id = :org AND lab_no = :lab",
    ['org' => $org, 'lab' => $mustLab]
);
$mustDeleteResults = [];
foreach ($mustResults as $r) {
    $p = trim((string)$r['patient']);
    // Keep only rows that belong to Mustehsin (or blank patient on his entry).
    if ($p !== '' && !patient_matches($p, $mustKeys)) {
        $mustDeleteResults[] = $r;
    }
}
$logs[] = "Foreign result rows on {$mustLab} to remove: " . count($mustDeleteResults);
foreach ($mustDeleteResults as $r) {
    $logs[] = "  - result patient=" . $r['patient'] . " | " . $r['test'] . " / " . ($r['parameter'] ?? '') . " = " . mb_substr((string)($r['value'] ?? ''), 0, 40);
}

$mustScans = $db->fetchAll(
    "SELECT id, scan_no, patient, study
     FROM imaging_scans
     WHERE organization_id = :org AND lab_no = :lab",
    ['org' => $org, 'lab' => $mustLab]
);
$mustDetachScans = [];
foreach ($mustScans as $s) {
    $p = trim((string)$s['patient']);
    if ($p !== '' && !patient_matches($p, $mustKeys)) {
        $mustDetachScans[] = $s;
    }
}
$logs[] = "Foreign scans on {$mustLab} to detach: " . count($mustDetachScans);
foreach ($mustDetachScans as $s) {
    $logs[] = "  - scan " . $s['scan_no'] . " patient=" . $s['patient'] . " | " . $s['study'];
}

// ---------------------------------------------------------------------------
// APPLY
// ---------------------------------------------------------------------------
if ($apply) {
    $logs[] = '';
    $logs[] = '--- Applying ---';

    foreach ($maryamDelete as $r) {
        $db->execute(
            'DELETE FROM results WHERE id = :id AND organization_id = :org AND lab_no = :lab',
            ['id' => $r['id'], 'org' => $org, 'lab' => $maryamLab]
        );
    }
    foreach ($maryamMove as $r) {
        $db->execute(
            'UPDATE results SET lab_no = :to WHERE id = :id AND organization_id = :org AND lab_no = :from',
            ['to' => $maryamLab, 'id' => $r['id'], 'org' => $org, 'from' => $wrongLab]
        );
    }

    foreach ($mustDeleteResults as $r) {
        $db->execute(
            'DELETE FROM results WHERE id = :id AND organization_id = :org AND lab_no = :lab',
            ['id' => $r['id'], 'org' => $org, 'lab' => $mustLab]
        );
    }
    foreach ($mustDetachScans as $s) {
        $db->execute(
            'UPDATE imaging_scans SET lab_no = NULL WHERE id = :id AND organization_id = :org',
            ['id' => $s['id'], 'org' => $org]
        );
    }

    try {
        audit_log(
            'REPAIR_CLIENT_CASES',
            'lab_entries',
            $org,
            sprintf(
                'Maryam: moved %d from %s->%s, deleted %d stubs; Mustehsin: removed %d foreign results, detached %d scans',
                count($maryamMove),
                $wrongLab,
                $maryamLab,
                count($maryamDelete),
                count($mustDeleteResults),
                count($mustDetachScans)
            )
        );
    } catch (\Throwable) {}

    $logs[] = 'Done.';
    $logs[] = 'Maryam moved: ' . count($maryamMove) . '; stubs deleted: ' . count($maryamDelete);
    $logs[] = 'Mustehsin foreign results removed: ' . count($mustDeleteResults) . '; scans detached: ' . count($mustDetachScans);
} else {
    $logs[] = '';
    $logs[] = 'DRY-RUN only. Re-run with --apply or ?apply=1 to write these two cases.';
}

echo implode("\n", $logs) . "\n";
