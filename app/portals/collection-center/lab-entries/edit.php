<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../../../includes/layout.php';
require_once __DIR__ . '/../../../includes/components.php';

$orgId = current_user()['organization_id'] ?? 'ORG-001';
$message = '';
$labNo = trim((string)($_GET['lab_no'] ?? $_POST['lab_no'] ?? ''));
$searchQuery = trim((string)($_GET['q'] ?? ''));

$entry = $labNo !== '' ? lab_repo()->findByLabNo($labNo) : null;

// Handle saving entry edits (demographics, doctor, tests, bill)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['lab_no'])) {
    $postLabNo = trim((string)$_POST['lab_no']);
    $existingEntry = lab_repo()->findByLabNo($postLabNo);

    if ($existingEntry) {
        $canonLabNo = (string)($existingEntry['lab_no'] ?? $postLabNo);
        $entryOrgId = (string)($existingEntry['organization_id'] ?? $orgId);

        if (isset($_POST['toggle_bill_lock'])) {
            $lockAction = (string)$_POST['toggle_bill_lock'];
            if ($lockAction === 'lock') {
                lab_repo()->lockBill($canonLabNo, current_user()['name'] ?? 'Staff', $entryOrgId);
                audit_log('LOCK_BILL', 'lab_entries', $canonLabNo, 'Bill locked from collection center editor by ' . (current_user()['name'] ?? 'Staff'));
                header('Location: /portals/lab-entries/edit.php?lab_no=' . urlencode($canonLabNo) . '&bill_locked=1');
                exit;
            } elseif ($lockAction === 'unlock') {
                if (!is_admin_user()) {
                    $message = flash_error('Security Restriction: Only an Admin account can unlock a locked bill.');
                } else {
                    lab_repo()->unlockBill($canonLabNo, $entryOrgId);
                    audit_log('UNLOCK_BILL', 'lab_entries', $canonLabNo, 'Bill unlocked from collection center editor by Admin ' . (current_user()['name'] ?? 'Admin'));
                    header('Location: /portals/lab-entries/edit.php?lab_no=' . urlencode($canonLabNo) . '&bill_unlocked=1');
                    exit;
                }
            }
        }

        $isBillLocked = !empty($existingEntry['is_bill_locked']);
        if ($isBillLocked && !isset($_POST['toggle_bill_lock'])) {
            $message = flash_error(is_admin_user()
                ? 'Bill Lock: Patient name, payment, and bill fields are locked. Click "Unlock Bill (Admin)" first to edit this entry.'
                : 'Security Lock: This bill is locked. Patient name, payment, and tests cannot be changed until an Admin unlocks this bill.');
            $entry = $existingEntry;
        } else {
            $patientName = trim((string)($_POST['patient_name'] ?? $existingEntry['patient_name'] ?? ''));
            $patientAge = trim((string)($_POST['age'] ?? ''));
            $patientGender = trim((string)($_POST['gender'] ?? ''));
            $patientPhone = trim((string)($_POST['phone'] ?? ''));

            $typedDoc = trim((string)($_POST['doctor'] ?? ''));
            $selectedDoc = resolve_doctor_name($_POST['doctor_id'] ?? '');
            $doctor = $typedDoc !== '' ? $typedDoc : $selectedDoc;
            if ($doctor === '') {
                $doctor = (string)($existingEntry['doctor'] ?? 'Walk-in / Self');
            } else {
                record_doctor_name($doctor, $entryOrgId);
            }

            $postedTestsRaw = $_POST['tests'] ?? [];
            if (!is_array($postedTestsRaw)) {
                $postedTestsRaw = $postedTestsRaw !== '' ? [$postedTestsRaw] : [];
            }
            $postedTestsClean = array_values(array_filter(array_map('trim', $postedTestsRaw)));

            if ($postedTestsClean === []) {
                $message = flash_error('Please select at least one test for this visit before saving.');
                $entry = $existingEntry;
            } else {
                $catalog = resolve_catalog_from_post($_POST);
                $newTests = (string)($catalog['tests'] ?? '');
                $amount = $catalog['amount'] > 0 ? $catalog['amount'] : (float)($_POST['amount'] ?? $existingEntry['amount']);
                $paid = isset($_POST['paid']) ? (float)$_POST['paid'] : (float)$existingEntry['paid'];
                $discount = isset($_POST['discount']) ? (float)$_POST['discount'] : (float)$existingEntry['discount'];
                $priority = trim((string)($_POST['priority'] ?? $existingEntry['priority'] ?? 'Normal'));
                $notes = trim((string)($_POST['clinical'] ?? $existingEntry['clinical_notes'] ?? ''));

                // 1. Update patient demographics in patients table
                $patientId = (string)($existingEntry['patient_id'] ?? '');
                $p = $patientId !== '' ? patient_repo()->findById($patientId, $entryOrgId) : null;
                if (!$p && $patientName !== '') {
                    $p = db()->fetchOne("SELECT * FROM patients WHERE full_name = :p AND organization_id = :org LIMIT 1", [
                        'p' => $patientName,
                        'org' => $entryOrgId,
                    ]);
                }

                $resolvedMrForLog = $patientId;
                if ($p && !empty($p['id'])) {
                    $pKey = trim((string)($p['patient_no'] ?? '')) !== '' ? (string)$p['patient_no'] : (string)$p['id'];
                    $resolvedMrForLog = $pKey;
                    patient_repo()->update($pKey, [
                        'full_name' => $patientName,
                        'age' => $patientAge,
                        'gender' => $patientGender,
                        'phone' => $patientPhone,
                        'referring_doctor' => $doctor,
                    ], $entryOrgId);
                } else {
                    $newP = patient_repo()->create([
                        'patient_no' => $patientId !== '' ? $patientId : null,
                        'organization_id' => $entryOrgId,
                        'full_name' => $patientName,
                        'age' => $patientAge,
                        'gender' => $patientGender,
                        'phone' => $patientPhone,
                        'referring_doctor' => $doctor,
                    ]);
                    $resolvedMr = trim((string)($newP['patient_no'] ?? $newP['id'] ?? ''));
                    if ($resolvedMr !== '') {
                        $resolvedMrForLog = $resolvedMr;
                    }
                    if ($resolvedMr !== '' && $patientId === '') {
                        $patientId = $resolvedMr;
                        db()->execute("UPDATE lab_entries SET patient_id = :pid WHERE lab_no = :lab_no AND organization_id = :org", [
                            'pid' => $patientId,
                            'lab_no' => $canonLabNo,
                            'org' => $entryOrgId,
                        ]);
                    }
                }

                // 2. Update lab_entries record
                $updateFields = [
                    'patient_name' => $patientName,
                    'tests' => $newTests,
                    'doctor' => $doctor,
                    'priority' => $priority,
                    'amount' => $amount,
                    'paid' => $paid,
                    'discount' => $discount,
                    'clinical_notes' => $notes,
                ];
                if (isset($_POST['route_id']) && trim((string)$_POST['route_id']) !== '') {
                    $updateFields['route'] = resolve_route_label($_POST['route_id']);
                }

                $ok = lab_repo()->updateEntry($canonLabNo, $updateFields, $entryOrgId);

                // If additional payment was collected on a later day via Edit Entry & Bill, log it in due_payments
                if ($ok) {
                    $oldPaid = (float)($existingEntry['paid'] ?? 0);
                    $bookingDate = !empty($existingEntry['created_at']) ? date('Y-m-d', strtotime((string)$existingEntry['created_at'])) : date('Y-m-d');
                    if ($paid > $oldPaid && $bookingDate !== date('Y-m-d')) {
                        try {
                            dues_repo();
                            $diffPaid = $paid - $oldPaid;
                            $prevDue = max(0.0, (float)$amount - $oldPaid);
                            $remDue = max(0.0, (float)$amount - $paid);
                            db()->execute(
                                "INSERT INTO due_payments (id, organization_id, lab_no, patient_id, patient_name, amount_paid, previous_due, remaining_due, payment_mode, receipt_no, notes, collected_by, payment_date)
                                 VALUES (:id, :org_id, :lab_no, :pid, :pname, :amt, :prev, :rem, 'Cash', :rcp, 'Collected via Edit Entry & Bill', :by, :payment_date)",
                                [
                                    'id' => 'PAY-' . date('ymd') . '-' . rand(1000, 9999),
                                    'org_id' => $entryOrgId,
                                    'lab_no' => $canonLabNo,
                                    'pid' => $resolvedMrForLog,
                                    'pname' => $patientName,
                                    'amt' => $diffPaid,
                                    'prev' => $prevDue,
                                    'rem' => $remDue,
                                    'rcp' => 'RCP-EDIT-' . rand(10000, 99999),
                                    'by' => current_user()['name'] ?? 'Staff',
                                    'payment_date' => date('Y-m-d H:i:s'),
                                ]
                            );
                        } catch (\Throwable $ignored) {}
                    }
                }

                // Sync imaging scans if attached to this visit
                try {
                    db()->execute("UPDATE imaging_scans SET doctor = :doc, patient = :p WHERE lab_no = :lab_no AND organization_id = :org", [
                        'doc' => $doctor,
                        'p' => $patientName,
                        'lab_no' => $canonLabNo,
                        'org' => $entryOrgId,
                    ]);
                } catch (\Throwable $ignored) {}

                if ($ok) {
                    // 3. Update patient name on results table & sync catalog tests
                    try {
                        db()->execute("UPDATE results SET patient = :p WHERE lab_no = :lab_no AND organization_id = :org", [
                            'p' => $patientName,
                            'lab_no' => $canonLabNo,
                            'org' => $entryOrgId,
                        ]);
                    } catch (\Throwable $ignored) {}

                    result_repo()->pruneRemovedTests($canonLabNo, $newTests, $entryOrgId);
                    result_repo()->ensureResultsInitialized(
                        $canonLabNo,
                        $newTests,
                        $patientName,
                        $entryOrgId
                    );

                    // Prune imaging_scans rows whose study was removed from this visit
                    try {
                        $keptTestsLower = array_map(
                            static fn (string $t): string => strtolower(trim($t)),
                            split_tests_string($newTests, $entryOrgId)
                        );
                        $linkedScans = db()->fetchAll(
                            "SELECT id, study FROM imaging_scans WHERE lab_no = :lab_no AND organization_id = :org",
                            ['lab_no' => $canonLabNo, 'org' => $entryOrgId]
                        );
                        foreach ($linkedScans as $ls) {
                            $stLow = strtolower(trim((string)($ls['study'] ?? '')));
                            $stillPresent = false;
                            foreach ($keptTestsLower as $kt) {
                                if ($kt !== '' && ($stLow === $kt || str_contains($stLow, $kt) || str_contains($kt, $stLow))) {
                                    $stillPresent = true;
                                    break;
                                }
                            }
                            if (!$stillPresent) {
                                db()->execute("DELETE FROM imaging_scans WHERE id = :id", ['id' => $ls['id']]);
                            }
                        }
                    } catch (\Throwable $ignored) {}

                    audit_log('UPDATE_ENTRY', 'lab_entries', $canonLabNo, "Edited demographics & billing slip for {$patientName} (Collection Center)");

                    $submitAction = trim((string)($_POST['submit_action'] ?? 'save'));
                    if ($submitAction === 'print_slip') {
                        header('Location: /portals/receipts.php?lab_no=' . urlencode($canonLabNo));
                        exit;
                    }
                    if ($submitAction === 'edit_report') {
                        header('Location: /portals/results/entry.php?lab_no=' . urlencode($canonLabNo));
                        exit;
                    }

                    $slipUrl = '/portals/receipts.php?lab_no=' . urlencode($canonLabNo);
                    $reportUrl = '/portals/results/entry.php?lab_no=' . urlencode($canonLabNo);

                    $message = '<div class="mb-4 p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900 flex flex-wrap items-center justify-between gap-3 shadow-sm">'
                        . '<div class="flex items-center gap-2">'
                        . '<i class="fa-solid fa-circle-check text-emerald-600 text-lg"></i>'
                        . '<span><strong>Changes Saved!</strong> Patient demographics, bill, and test entry have been updated for ' . e($patientName) . '.</span>'
                        . '</div>'
                        . '<div class="flex flex-wrap items-center gap-2">'
                        . '<a href="' . e($slipUrl) . '" target="_blank" class="btn btn-secondary text-xs font-bold bg-white text-emerald-800 border-emerald-300"><i class="fa-solid fa-receipt mr-1"></i> Print Updated Slip</a>'
                        . '<a href="' . e($reportUrl) . '" class="btn btn-secondary text-xs font-bold bg-white text-amber-800 border-amber-300"><i class="fa-solid fa-file-pen mr-1"></i> Edit Report</a>'
                        . '</div>'
                        . '</div>';

                    $entry = lab_repo()->findByLabNo($canonLabNo, $entryOrgId);
                } else {
                    $message = flash_error('Could not update entry.');
                }
            }
        }
    }
}

// If no entry is chosen yet, display lookup search & list of recent entries
if (!$entry) {
    $recentVisits = lab_repo()->getEntriesWithPatients($orgId, 50);
    if ($searchQuery !== '') {
        $qLower = strtolower($searchQuery);
        $recentVisits = array_filter($recentVisits, static function ($row) use ($qLower) {
            return str_contains(strtolower((string)($row['lab_no'] ?? '')), $qLower)
                || str_contains(strtolower((string)($row['patient_name'] ?? '')), $qLower)
                || str_contains(strtolower((string)($row['mr_no'] ?? '')), $qLower)
                || str_contains(strtolower((string)($row['phone'] ?? '')), $qLower);
        });
    }

    $rowsHtml = '';
    foreach ($recentVisits as $v) {
        $vLab = e((string)$v['lab_no']);
        $vName = e((string)($v['patient_name'] ?? $v['full_name'] ?? '—'));
        $vMr = e((string)($v['mr_no'] ?? '—'));
        $vAge = e((string)($v['age'] ?? '—'));
        $vGender = e((string)($v['gender'] ?? '—'));
        $vTests = e(normalize_tests_list((string)($v['tests'] ?? '')));
        $vAmount = number_format((float)($v['amount'] ?? 0));
        $vPaid = number_format((float)($v['paid'] ?? 0));
        $vDate = format_date($v['created_at'] ?? null);

        $editUrl = '/portals/lab-entries/edit.php?lab_no=' . urlencode((string)$v['lab_no']);
        $slipUrl = '/portals/receipts.php?lab_no=' . urlencode((string)$v['lab_no']);
        $reportUrl = '/portals/results/entry.php?lab_no=' . urlencode((string)$v['lab_no']);

        $rowsHtml .= <<<HTML
        <tr class="hover:bg-slate-50 transition-colors border-b border-slate-100">
            <td class="px-4 py-3 font-mono font-bold text-teal-800">{$vLab}</td>
            <td class="px-4 py-3 font-semibold text-slate-900">
                {$vName}
                <div class="text-xs font-normal text-slate-500 font-mono">MR: {$vMr} &middot; {$vAge} / {$vGender}</div>
            </td>
            <td class="px-4 py-3 text-xs text-slate-700 max-w-xs truncate" title="{$vTests}">{$vTests}</td>
            <td class="px-4 py-3 text-right text-xs">
                <span class="font-bold text-slate-900">Rs. {$vAmount}</span>
                <div class="text-[11px] text-emerald-700 font-medium">Paid: Rs. {$vPaid}</div>
            </td>
            <td class="px-4 py-3 text-xs text-slate-500 whitespace-nowrap">{$vDate}</td>
            <td class="px-4 py-3 text-right whitespace-nowrap">
                <div class="inline-flex items-center gap-1.5">
                    <a href="{$editUrl}" class="btn btn-primary text-xs py-1 px-2.5 font-bold shadow-2xs" title="Edit Patient Info, Age & Bill"><i class="fa-solid fa-user-pen mr-1"></i> Edit Entry</a>
                    <a href="{$slipUrl}" target="_blank" class="btn btn-secondary text-xs py-1 px-2 font-medium" title="Print Bill Slip"><i class="fa-solid fa-receipt text-slate-600"></i></a>
                    <a href="{$reportUrl}" class="btn btn-secondary text-xs py-1 px-2 font-medium" title="Edit Test Results"><i class="fa-solid fa-file-pen text-amber-600"></i></a>
                </div>
            </td>
        </tr>
        HTML;
    }

    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="6" class="p-8 text-center text-slate-500">No visits matched your search.</td></tr>';
    }

    $searchQuerySafe = e($searchQuery);
    $content = page_header(
        'Edit Entry & Bill',
        'Find any patient visit to correct name, age, gender, phone, doctor, tests, or billing slip details.',
        '<a href="/portals/lab-entries/new.php" class="btn btn-primary"><i class="fa-solid fa-plus mr-1"></i> Book Tests</a>'
    );

    $content .= <<<HTML
    <div class="space-y-4">
        <div class="p-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs">
            <form method="get" class="flex flex-wrap items-center gap-3">
                <div class="flex-1 min-w-[260px] relative">
                    <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400"></i>
                    <input type="text" name="q" value="{$searchQuerySafe}" placeholder="Search Lab No / Token, MR No, Phone, or Patient Name..." class="field pl-9 w-full text-sm">
                </div>
                <button type="submit" class="btn btn-secondary font-semibold"><i class="fa-solid fa-filter mr-1"></i> Find Visit</button>
                <a href="/portals/lab-entries/edit.php" class="btn btn-secondary font-medium">Clear</a>
            </form>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden">
            <div class="px-5 py-3.5 bg-slate-50 border-b border-slate-200/80 flex items-center justify-between">
                <span class="text-xs font-bold uppercase tracking-wider text-slate-700">Recent Visits</span>
                <span class="text-xs text-slate-500">Select any visit to edit patient demographics &amp; reprint bill</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-100/75 text-[11px] uppercase tracking-wider text-slate-600 border-b border-slate-200">
                        <tr>
                            <th class="px-4 py-2.5">Lab No</th>
                            <th class="px-4 py-2.5">Patient Details</th>
                            <th class="px-4 py-2.5">Tests Booked</th>
                            <th class="px-4 py-2.5 text-right">Bill</th>
                            <th class="px-4 py-2.5">Date</th>
                            <th class="px-4 py-2.5 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>{$rowsHtml}</tbody>
                </table>
            </div>
        </div>
    </div>
    HTML;

    render_page('Edit Entry & Bill', 'collection-center', 'edit-entry', $content);
    exit;
}

// -------------------------------------------------------------
// Form to Edit Selected Entry
// -------------------------------------------------------------
$entryOrgId = (string)($entry['organization_id'] ?? $orgId);
$patient = patient_repo()->findById((string)($entry['patient_id'] ?? ''), $entryOrgId);
if (!$patient && !empty($entry['patient_name'])) {
    $patient = db()->fetchOne("SELECT * FROM patients WHERE full_name = :p AND organization_id = :org LIMIT 1", [
        'p' => $entry['patient_name'],
        'org' => $entryOrgId,
    ]);
}
if (!$patient) {
    $patient = [];
}

$mrNo = (string)($patient['patient_no'] ?? ($entry['patient_id'] ?? '—'));
$patientName = (string)($entry['patient_name'] ?? ($patient['full_name'] ?? ''));
$patientAge = (string)($patient['age'] ?? '');
$patientGender = (string)($patient['gender'] ?? 'Male');
$patientPhone = (string)($patient['phone'] ?? '');
$currentTests = (string)($entry['tests'] ?? '');

$currentDoctorId = '';
foreach (mock('mock_doctors') as $d) {
    if (strcasecmp($d['name'], (string)($entry['doctor'] ?? '')) === 0) {
        $currentDoctorId = $d['id'];
        break;
    }
}

$labNoSafe = e((string)$entry['lab_no']);
$patientSafe = e($patientName);
$ageSafe = e($patientAge);
$phoneSafe = e($patientPhone);
$mrSafe = e($mrNo);
$doctorSafe = e((string)($entry['doctor'] ?? ''));

$slipUrl = '/portals/receipts.php?lab_no=' . urlencode((string)$entry['lab_no']);
$reportUrl = '/portals/results/entry.php?lab_no=' . urlencode((string)$entry['lab_no']);
$fullProfileUrl = ($mrNo !== '' && $mrNo !== '—') ? '/portals/patients/edit.php?id=' . urlencode($mrNo) : '';

$isBillLocked = !empty($entry['is_bill_locked']);
$isAdmin = is_admin_user();
$billLockedBy = e((string)($entry['bill_locked_by'] ?? 'Staff'));
$billLockedAt = !empty($entry['bill_locked_at']) ? date('d M Y, h:i A', strtotime((string)$entry['bill_locked_at'])) : '';

if (isset($_GET['bill_locked'])) {
    $message = flash_success('Bill has been locked. Employees can no longer modify this visit.');
}
if (isset($_GET['bill_unlocked'])) {
    $message = flash_success('Bill has been unlocked by Admin.');
}

$lockBannerHtml = '';
if ($isBillLocked) {
    $adminActionHtml = $isAdmin
        ? '<form method="post" class="inline"><input type="hidden" name="lab_no" value="' . $labNoSafe . '"><button type="submit" name="toggle_bill_lock" value="unlock" class="btn btn-secondary text-xs font-bold text-rose-800 bg-white border border-rose-300 hover:bg-rose-100 shadow-2xs py-2 px-3.5"><i class="fa-solid fa-lock-open mr-1.5 text-rose-600"></i> Unlock Bill (Admin)</button></form>'
        : '<span class="inline-flex items-center gap-1.5 text-xs font-bold text-rose-800 bg-white px-3 py-2 rounded-xl border border-rose-200 shadow-2xs"><i class="fa-solid fa-shield-halved text-rose-600"></i> Locked (Admin Only)</span>';

    $lockSubtext = $isAdmin
        ? 'Locked on ' . $billLockedAt . ' by <strong>' . $billLockedBy . '</strong>. Patient name, tests, and payment fields are locked until you click <strong>Unlock Bill</strong>.'
        : 'Locked on ' . $billLockedAt . ' by <strong>' . $billLockedBy . '</strong>. Patient name, tests, and payment cannot be changed while locked. Only an Admin account can unlock.';

    $lockBannerHtml = <<<HTML
    <div class="mb-4 p-3.5 bg-rose-50 border-2 border-rose-300 rounded-2xl flex flex-wrap items-center justify-between gap-3 text-rose-900 shadow-xs">
        <div class="flex items-center gap-2.5">
            <span class="w-8 h-8 rounded-xl bg-rose-600 text-white flex items-center justify-center font-bold text-sm shadow-xs">
                <i class="fa-solid fa-lock"></i>
            </span>
            <div>
                <div class="text-sm font-extrabold text-rose-950 flex items-center gap-1.5">
                    BILL LOCKED <span class="text-[10px] uppercase font-bold tracking-wider px-2 py-0.5 rounded-full bg-rose-200 text-rose-900">Payment &amp; Name Protected</span>
                </div>
                <div class="text-xs text-rose-800">{$lockSubtext}</div>
            </div>
        </div>
        <div>{$adminActionHtml}</div>
    </div>
HTML;
}

$headerActions = '<div class="flex flex-wrap items-center gap-2">'
    . '<a href="/portals/lab-entries/edit.php" class="btn btn-secondary text-xs font-semibold"><i class="fa-solid fa-arrow-left mr-1"></i> Change Patient</a>'
    . ($fullProfileUrl !== '' ? '<a href="' . e($fullProfileUrl) . '" class="btn btn-secondary text-xs font-semibold"><i class="fa-solid fa-address-card mr-1"></i> Full Patient Profile</a>' : '')
    . '<a href="' . e($slipUrl) . '" target="_blank" class="btn btn-secondary text-xs font-semibold"><i class="fa-solid fa-receipt mr-1"></i> Patient Slip</a>'
    . '<a href="' . e($reportUrl) . '" class="btn btn-secondary text-xs font-semibold text-amber-800 bg-amber-50 hover:bg-amber-100 border-amber-300"><i class="fa-solid fa-file-pen mr-1 text-amber-600"></i> Edit Report</a>'
    . '</div>';

$content = page_header(
    'Edit Entry & Bill Slip',
    "Lab No {$entry['lab_no']} · {$patientName} · MR {$mrNo}",
    $headerActions
);

$content .= $message;
$content .= $lockBannerHtml;

$editFieldsetOpen = $isBillLocked ? '<fieldset disabled style="border:none;margin:0;padding:0;min-width:0;" class="space-y-4 opacity-85">' : '';
$editFieldsetClose = $isBillLocked ? '</fieldset>' : '';

$content .= '<form method="post" data-billing class="space-y-4">' .
    '<input type="hidden" name="lab_no" value="' . $labNoSafe . '">' .
    $editFieldsetOpen;

$docSelectOpts = '<option value="">— Select from list or type below —</option>';
foreach (mock('mock_doctors') as $d) {
    $sel = (strcasecmp($d['name'], $doctorSafe) === 0 || $d['id'] === $currentDoctorId) ? ' selected' : '';
    $docSelectOpts .= '<option value="' . e($d['id']) . '"' . $sel . '>' . e($d['name']) . ' (' . e($d['specialty']) . ')</option>';
}

// Demographics Card
$content .= card(
    panel_head('Patient Demographics & Visit Details', 'Correct age, name, gender, phone, or referring doctor. These update both the bill slip and the diagnostic report.') .
    '<div class="p-4 sm:p-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-800">Patient Full Name <span class="text-rose-500">*</span></label>' .
    '<input type="text" name="patient_name" value="' . $patientSafe . '" required class="field w-full font-semibold">' .
    '</div>' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-800">Age <span class="text-rose-500">*</span></label>' .
    '<input type="text" name="age" value="' . $ageSafe . '" placeholder="e.g. 25, 45 Y" class="field w-full font-semibold">' .
    '<span class="text-[10px] text-slate-400">Printed on receipt slip &amp; report</span>' .
    '</div>' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-800">Gender</label>' .
    '<select name="gender" class="field w-full font-semibold">' .
    '<option value="Male"' . (strcasecmp($patientGender, 'Male') === 0 ? ' selected' : '') . '>Male</option>' .
    '<option value="Female"' . (strcasecmp($patientGender, 'Female') === 0 ? ' selected' : '') . '>Female</option>' .
    '<option value="Other"' . (strcasecmp($patientGender, 'Other') === 0 ? ' selected' : '') . '>Other</option>' .
    '</select>' .
    '</div>' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-800">Phone Number</label>' .
    '<input type="text" name="phone" value="' . $phoneSafe . '" placeholder="0300-1234567" class="field w-full font-mono">' .
    '</div>' .
    '<div class="sm:col-span-2">' .
    '<label class="field-label text-xs font-bold text-slate-800">Referring Doctor</label>' .
    '<select name="doctor_id" class="field w-full">' .
    $docSelectOpts .
    '</select>' .
    '<div class="mt-1.5"><input type="text" name="doctor" value="' . $doctorSafe . '" placeholder="Or type doctor name..." class="field w-full text-xs"></div>' .
    '</div>' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-800">Priority</label>' .
    '<select name="priority" class="field w-full font-semibold">' .
    '<option value="Normal"' . (($entry['priority'] ?? 'Normal') === 'Normal' ? ' selected' : '') . '>Normal</option>' .
    '<option value="Urgent"' . (($entry['priority'] ?? '') === 'Urgent' ? ' selected' : '') . '>Urgent</option>' .
    '<option value="STAT"' . (($entry['priority'] ?? '') === 'STAT' ? ' selected' : '') . '>STAT (Immediate)</option>' .
    '</select>' .
    '</div>' .
    '<div>' .
    '<label class="field-label text-xs font-bold text-slate-400">MR Number (Permanent)</label>' .
    '<input type="text" readonly disabled value="' . $mrSafe . '" class="field w-full bg-slate-100 text-slate-500 font-mono">' .
    '</div>' .
    '</div>'
);

$content .= '<div class="book-layout">';
$content .= card(
    panel_head('Tests on this Visit', 'Tick or untick to add or remove tests on this patient visit.') .
    '<div class="p-3 sm:p-4">' . catalog_picker('pathology', split_tests_string(normalize_tests_list((string)$currentTests, $entryOrgId), $entryOrgId)) . '</div>',
    'overflow-hidden'
);

$actionsHtml = '';
if ($isBillLocked) {
    $actionsHtml = '<button type="button" disabled class="btn btn-secondary w-full justify-center opacity-60 cursor-not-allowed bg-slate-100 text-slate-400 border-slate-200"><i class="fa-solid fa-lock mr-1.5"></i> Bill Locked</button>'
        . '<a href="' . e($slipUrl) . '" target="_blank" class="btn btn-secondary w-full justify-center text-teal-800 bg-white border-teal-300 hover:bg-teal-50"><i class="fa-solid fa-receipt mr-1 text-teal-600"></i> Print Current Slip</a>';
} else {
    $actionsHtml = '<button type="submit" name="submit_action" value="save" class="btn btn-primary w-full justify-center"><i class="fa-solid fa-floppy-disk mr-1"></i> Save Changes</button>'
        . '<button type="submit" name="submit_action" value="print_slip" class="btn btn-secondary w-full justify-center text-teal-800 bg-white border-teal-300 hover:bg-teal-50"><i class="fa-solid fa-receipt mr-1 text-teal-600"></i> Save &amp; Print Slip</button>'
        . '<button type="submit" name="submit_action" value="edit_report" class="btn btn-secondary w-full justify-center text-amber-800 bg-white border-amber-300 hover:bg-amber-50"><i class="fa-solid fa-file-pen mr-1 text-amber-600"></i> Save &amp; Edit Report</button>'
        . '<button type="submit" name="toggle_bill_lock" value="lock" onclick="return confirm(\'Lock this bill? Once locked, payment and patient name cannot be changed until unlocked by an Admin ID.\');" class="btn btn-secondary w-full justify-center text-amber-800 bg-amber-50 border-amber-300 hover:bg-amber-100 font-bold text-xs"><i class="fa-solid fa-lock mr-1.5 text-amber-600"></i> Lock Bill (Protect Payment &amp; Name)</button>';
}

$content .= '<div class="book-layout__side space-y-3">' .
    card(
        panel_head('Discount & Billing Slip') .
        '<div class="p-4">' . billing_panel((float)($entry['discount'] ?? 0), (float)($entry['paid'] ?? 0)) . '</div>' .
        '<div class="px-4 pb-4">' .
        textarea_field('Visit Notes / Remarks', 'clinical', $entry['clinical_notes'] ?? '', 'Notes printed on administrative slip…', 3, true) .
        '</div>' .
        $editFieldsetClose .
        '<div class="sticky-actions border-t border-slate-100 flex flex-col gap-2 p-3 bg-slate-50">' .
        $actionsHtml .
        '</div>'
    ) .
    '</div>';

$content .= '</div></form>';

render_page('Edit Entry & Bill', 'collection-center', 'edit-entry', $content);
