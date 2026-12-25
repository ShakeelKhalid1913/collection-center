<?php
/**
 * Move due_payments whose patient does not match the lab entry currently holding that lab_no.
 *
 * Default: dry-run. Pass --apply or ?apply=1 to write.
 *   /database/repair_misplaced_due_payments.php?org=ORG-774
 *   /database/repair_misplaced_due_payments.php?org=ORG-774&apply=1
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
$apply = false;
$orgFilter = 'ORG-774';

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
        echo "Forbidden\n";
        exit;
    }
    $apply = isset($_GET['apply']);
    $orgFilter = trim((string)($_GET['org'] ?? 'ORG-774'));
    header('Content-Type: text/plain; charset=utf-8');
}

function due_name_key(string $name): string
{
    $name = strtoupper(trim($name));
    $name = preg_replace('/^(MR|MRS|MS|MISS|DR|BABY|MASTER)[\.\s]+/i', '', $name) ?? $name;
    return preg_replace('/[^A-Z0-9]+/', '', $name) ?? $name;
}

$db = db();
$logs = [];
$logs[] = '=== Misplaced due payments ===';
$logs[] = 'Mode: ' . ($apply ? 'APPLY' : 'DRY-RUN');
$logs[] = 'Org: ' . $orgFilter;
$logs[] = '';

$entries = $db->fetchAll(
    "SELECT id, lab_no, patient_id, patient_name, created_at
     FROM lab_entries
     WHERE organization_id = :org",
    ['org' => $orgFilter]
);

$byLab = [];
$byName = [];
foreach ($entries as $e) {
    $byLab[(string)$e['lab_no']] = $e;
    $key = due_name_key((string)$e['patient_name']);
    if ($key !== '') {
        $byName[$key][] = $e;
    }
}

$payments = $db->fetchAll(
    "SELECT id, lab_no, patient_id, patient_name, amount_paid, payment_date
     FROM due_payments
     WHERE organization_id = :org
     ORDER BY payment_date ASC",
    ['org' => $orgFilter]
);

$moves = [];
$unresolved = [];

foreach ($payments as $p) {
    $lab = (string)$p['lab_no'];
    $payName = (string)$p['patient_name'];
    $payKey = due_name_key($payName);
    $entry = $byLab[$lab] ?? null;

    if ($entry !== null && due_name_key((string)$entry['patient_name']) === $payKey) {
        continue;
    }
    if ($payKey === '') {
        $unresolved[] = $p + ['reason' => 'blank_patient'];
        continue;
    }

    $candidates = $byName[$payKey] ?? [];
    if ($candidates === []) {
        $unresolved[] = $p + ['reason' => 'no_matching_entry', 'current_patient' => $entry['patient_name'] ?? '(no entry)'];
        continue;
    }

    $payTs = strtotime((string)$p['payment_date']) ?: 0;
    usort($candidates, static function (array $a, array $b) use ($payTs): int {
        $aTs = strtotime((string)$a['created_at']) ?: 0;
        $bTs = strtotime((string)$b['created_at']) ?: 0;
        $aBefore = $aTs > 0 && $payTs > 0 && $aTs <= $payTs + 86400;
        $bBefore = $bTs > 0 && $payTs > 0 && $bTs <= $payTs + 86400;
        if ($aBefore !== $bBefore) {
            return $aBefore ? -1 : 1;
        }
        return abs($aTs - $payTs) <=> abs($bTs - $payTs);
    });

    $target = $candidates[0];
    if ((string)$target['lab_no'] === $lab) {
        continue;
    }

    $moves[] = [
        'id' => (string)$p['id'],
        'from' => $lab,
        'to' => (string)$target['lab_no'],
        'patient' => $payName,
        'amount' => (string)$p['amount_paid'],
        'date' => (string)$p['payment_date'],
        'current_patient' => (string)($entry['patient_name'] ?? '(no entry)'),
        'target_patient_id' => (string)($target['patient_id'] ?? ''),
    ];
}

if ($moves === []) {
    $logs[] = 'No mismatched payments to move.';
} else {
    foreach ($moves as $m) {
        $logs[] = sprintf(
            '%s | %s -> %s | payment patient=%s | lab now belongs to=%s | Rs %s | %s',
            $m['id'],
            $m['from'],
            $m['to'],
            $m['patient'],
            $m['current_patient'],
            $m['amount'],
            $m['date']
        );
    }
    $logs[] = 'Payments to move: ' . count($moves);
}

$logs[] = '';
if ($unresolved === []) {
    $logs[] = 'Unresolved: none';
} else {
    $logs[] = 'Unresolved (left untouched):';
    foreach ($unresolved as $u) {
        $logs[] = sprintf(
            '%s | %s | patient=%s | Rs %s | %s',
            $u['id'],
            $u['lab_no'],
            $u['patient_name'],
            $u['amount_paid'],
            $u['reason']
        );
    }
}

if ($apply) {
    $logs[] = '';
    $logs[] = '--- Applying ---';
    $n = 0;
    foreach ($moves as $m) {
        $db->execute(
            'UPDATE due_payments
             SET lab_no = :to, patient_id = :pid
             WHERE id = :id AND organization_id = :org AND lab_no = :from',
            [
                'to' => $m['to'],
                'pid' => $m['target_patient_id'],
                'id' => $m['id'],
                'org' => $orgFilter,
                'from' => $m['from'],
            ]
        );
        $n++;
    }
    try {
        audit_log('REPAIR_DUE_PAYMENTS', 'due_payments', $orgFilter, "Moved {$n} misplaced due payments");
    } catch (\Throwable) {}
    $logs[] = "Moved: {$n}";
} else {
    $logs[] = '';
    $logs[] = 'DRY-RUN only. Re-run with ?apply=1 after checking the list.';
}

echo implode("\n", $logs) . "\n";
