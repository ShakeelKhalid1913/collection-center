<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../../../includes/layout.php';
require_once __DIR__ . '/../../../includes/components.php';

$message = '';
$labNo = trim((string)($_GET['lab_no'] ?? $_POST['lab_no'] ?? ''));
$entry = $labNo !== '' ? lab_repo()->findByLabNo($labNo) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['lab_no'])) {
    $postLabNo = trim($_POST['lab_no']);
    $existingEntry = lab_repo()->findByLabNo($postLabNo);

    if ($existingEntry) {
        $canonLabNo = (string)($existingEntry['lab_no'] ?? $postLabNo);
        $entryOrgId = (string)($existingEntry['organization_id'] ?? (current_user()['organization_id'] ?? 'ORG-001'));

        if (isset($_POST['toggle_bill_lock'])) {
            $lockAction = (string)$_POST['toggle_bill_lock'];
            if ($lockAction === 'lock') {
                lab_repo()->lockBill($canonLabNo, current_user()['name'] ?? 'Staff', $entryOrgId);
                audit_log('LOCK_BILL', 'lab_entries', $canonLabNo, "Bill locked from collection center editor by " . (current_user()['name'] ?? 'Staff'));
                header('Location: /portals/lab-entries/edit.php?lab_no=' . urlencode($canonLabNo) . '&bill_locked=1');
                exit;
            } elseif ($lockAction === 'unlock') {
                if (!is_admin_user()) {
                    $message = flash_error('Security Restriction: Only an Admin account can unlock a locked bill.');
                } else {
                    lab_repo()->unlockBill($canonLabNo, $entryOrgId);
                    audit_log('UNLOCK_BILL', 'lab_entries', $canonLabNo, "Bill unlocked from collection center editor by Admin " . (current_user()['name'] ?? 'Admin'));
                    header('Location: /portals/lab-entries/edit.php?lab_no=' . urlencode($canonLabNo) . '&bill_unlocked=1');
                    exit;
                }
            }
        }

        if (!empty($existingEntry['is_bill_locked']) && !isset($_POST['toggle_bill_lock'])) {
            $message = flash_error(is_admin_user()
                ? 'Bill Lock: Payment, tests, and patient name are locked. Click "Unlock Bill (Admin)" first to edit this entry.'
                : 'Security Lock: This bill is locked. Payment, tests, and patient name cannot be changed until an Admin unlocks this bill.');
            $entry = $existingEntry;
        } else {
        $catalog = resolve_catalog_from_post($_POST);
        $doctor = resolve_doctor_name($_POST['doctor_id'] ?? '');

        if (trim((string)($catalog['tests'] ?? '')) === '') {
            $message = flash_error('Please select at least one test for this visit before saving.');
            $entry = $existingEntry;
        } else {
        $newTests = (string)$catalog['tests'];
        $amount = $catalog['amount'] > 0 ? $catalog['amount'] : (float)($_POST['amount'] ?? $existingEntry['amount']);
        $paid = (float)($_POST['paid'] ?? $existingEntry['paid']);
        $discount = (float)($_POST['discount'] ?? $existingEntry['discount']);

        $ok = lab_repo()->updateEntry($canonLabNo, [
            'tests' => $newTests,
            'doctor' => $doctor,
            'route' => resolve_route_label($_POST['route_id'] ?? ''),
            'priority' => $_POST['priority'] ?? 'Normal',
            'amount' => $amount,
            'paid' => $paid,
            'discount' => $discount,
            'clinical_notes' => $_POST['clinical'] ?? '',
        ], $entryOrgId);

        if ($ok) {
            // Remove result rows for tests that were unselected, then initialize any newly added tests
            result_repo()->pruneRemovedTests($canonLabNo, $newTests, $entryOrgId);
            result_repo()->ensureResultsInitialized(
                $canonLabNo,
                $newTests,
                $existingEntry['patient_name'],
                $entryOrgId
            );

            $message = flash_success("Lab entry {$canonLabNo} updated successfully! Tests assigned: {$newTests}");
            $entry = lab_repo()->findByLabNo($canonLabNo, $entryOrgId);
        } else {
            $message = flash_error('Failed to update lab entry.');
        }
        }
        }
    }
}

if (!$entry) {
    $content = page_header('Edit Lab Entry', 'No entry specified.');
    $content .= card('<p class="p-6 text-slate-600">Please select an entry from <a href="/portals/lab-entries/pending.php" class="text-teal-700 underline font-semibold">Pending Entries</a> or <a href="/portals/lab-entries/history.php" class="text-teal-700 underline font-semibold">Entries History</a> to edit its assigned tests.</p>');
    render_page('Edit Lab Entry', 'collection-center', 'pending', $content);
    exit;
}

$patient = patient_repo()->findById((string)($entry['patient_id'] ?? '')) ?: [];
$mrNo = $patient['patient_no'] ?? ($entry['patient_id'] ?? '—');
$patientName = $entry['patient_name'] ?? '—';
$currentTests = $entry['tests'] ?? '';

$doctorOpts = ['' => '— Select referring doctor —'];
foreach (mock('mock_doctors') as $d) {
    $doctorOpts[$d['id']] = $d['name'] . ' (' . $d['specialty'] . ')';
}

$routeOpts = [];
foreach (mock('mock_routes') as $r) {
    $routeOpts[$r['id']] = $r['label'];
}

$currentDoctorId = '';
foreach (mock('mock_doctors') as $d) {
    if ($d['name'] === ($entry['doctor'] ?? '')) {
        $currentDoctorId = $d['id'];
        break;
    }
}

$currentRouteId = '';
foreach (mock('mock_routes') as $r) {
    if ($r['label'] === ($entry['route'] ?? '')) {
        $currentRouteId = $r['id'];
        break;
    }
}

$isBillLocked = !empty($entry['is_bill_locked']);
$isAdmin = is_admin_user();
$billLockedBy = e((string)($entry['bill_locked_by'] ?? 'Staff'));
$billLockedAt = !empty($entry['bill_locked_at']) ? date('d M Y, h:i A', strtotime((string)$entry['bill_locked_at'])) : '';

if (isset($_GET['bill_locked'])) {
    $message = flash_success('Bill has been locked. Payment, tests, and patient name are protected until unlocked by Admin.');
} elseif (isset($_GET['bill_unlocked'])) {
    $message = flash_success('Bill has been unlocked by Admin.');
}

$lockBannerHtml = '';
if ($isBillLocked) {
    $adminUnlockHtml = $isAdmin
        ? '<form method="post" class="inline"><input type="hidden" name="lab_no" value="' . e($entry['lab_no']) . '"><button type="submit" name="toggle_bill_lock" value="unlock" class="btn btn-secondary text-xs font-bold text-rose-800 bg-white border border-rose-300 hover:bg-rose-100 py-2 px-3.5"><i class="fa-solid fa-lock-open mr-1.5 text-rose-600"></i> Unlock Bill (Admin)</button></form>'
        : '<span class="inline-flex items-center gap-1.5 text-xs font-bold text-rose-800 bg-white px-3 py-2 rounded-xl border border-rose-200"><i class="fa-solid fa-shield-halved text-rose-600"></i> Locked (Admin Only)</span>';
    $lockBannerHtml = '<div class="mb-4 p-3.5 bg-rose-50 border-2 border-rose-300 rounded-2xl flex flex-wrap items-center justify-between gap-3 text-rose-900">'
        . '<div><div class="text-sm font-extrabold text-rose-950"><i class="fa-solid fa-lock text-rose-600 mr-1.5"></i> BILL LOCKED — Payment &amp; Name Protected</div>'
        . '<div class="text-xs text-rose-800">Locked on ' . $billLockedAt . ' by <strong>' . $billLockedBy . '</strong>. Unlock from Admin first to modify tests or payments.</div></div>'
        . '<div>' . $adminUnlockHtml . '</div></div>';
}

$ccFsOpen = $isBillLocked ? '<fieldset disabled style="border:none;margin:0;padding:0;min-width:0;" class="space-y-6 opacity-85">' : '';
$ccFsClose = $isBillLocked ? '</fieldset>' : '';
$ccActionsLeft = $isBillLocked
    ? '<button type="button" disabled class="btn btn-secondary opacity-60 cursor-not-allowed"><i class="fa-solid fa-lock mr-1"></i> Bill Locked</button><a href="/portals/lab-entries/pending.php" class="btn btn-secondary">Back</a>'
    : '<button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk mr-1"></i> Save Updated Tests</button>'
      . '<button type="submit" name="toggle_bill_lock" value="lock" onclick="return confirm(\'Lock this bill? Payment and patient name cannot be changed until unlocked by Admin.\');" class="btn btn-secondary text-amber-800 bg-amber-50 border-amber-300 font-bold text-xs"><i class="fa-solid fa-lock mr-1 text-amber-600"></i> Lock Bill</button>'
      . '<a href="/portals/lab-entries/pending.php" class="btn btn-secondary">Cancel</a>';

$content = page_header(
    'Edit Assigned Tests &amp; Entry',
    "Lab No: {$entry['lab_no']} · Patient: {$patientName} (MR No: {$mrNo})"
);
$content .= $message;
$content .= $lockBannerHtml;

$content .= card(
    '<form method="post" data-billing class="p-4 sm:p-6 space-y-6">' .
    '<input type="hidden" name="lab_no" value="' . e($entry['lab_no']) . '">' .
    $ccFsOpen .
    
    // Patient Banner
    '<div class="grid gap-3 sm:grid-cols-3 p-4 bg-teal-50 border border-teal-200 rounded-lg text-sm">' .
    '<div><span class="text-teal-700 font-bold block text-xs uppercase">Patient Name</span><strong class="text-slate-900 text-base">' . e($patientName) . '</strong></div>' .
    '<div><span class="text-teal-700 font-bold block text-xs uppercase">MR Number</span><strong class="text-slate-900 font-mono text-base">' . e($mrNo) . '</strong></div>' .
    '<div><span class="text-teal-700 font-bold block text-xs uppercase">Currently Assigned Tests</span><span class="inline-block px-2 py-0.5 rounded bg-teal-200 text-teal-900 font-bold text-xs">' . e($currentTests) . '</span></div>' .
    '</div>' .

    // Doctor & Route
    '<div class="grid gap-4 sm:grid-cols-3 pt-2">' .
    select_field('Referring doctor', 'doctor_id', $doctorOpts, $currentDoctorId, true) .
    select_field('Route / Bench', 'route_id', $routeOpts, $currentRouteId, true) .
    select_field('Priority', 'priority', ['Normal' => 'Normal', 'Urgent' => 'Urgent', 'STAT' => 'STAT'], $entry['priority'] ?? 'Normal') .
    '</div>' .

    // Catalog Picker
    '<div class="border-t border-slate-200 pt-4">' .
    '<h3 class="font-bold text-slate-800 text-base mb-1">Select / Update Tests for this Patient</h3>' .
    '<p class="text-xs text-slate-500 mb-3">Check or uncheck tests below. Searching and filtering is supported. You can select single tests (e.g. CBC, FBS) or packages.</p>' .
    catalog_picker('pathology', split_tests_string((string)$currentTests)) .
    '</div>' .

    // Billing details
    '<div class="border-t border-slate-200 pt-4 grid gap-6 sm:grid-cols-2">' .
    '<div>' .
    textarea_field('Clinical notes (optional)', 'clinical', $entry['clinical_notes'] ?? '', 'Notes...', 3, true) .
    '</div>' .
    billing_panel((float)($entry['discount'] ?? 0), (float)($entry['paid'] ?? 0)) .
    '</div>' .
    $ccFsClose .

    // Actions
    '<div class="border-t border-slate-200 pt-4 flex flex-wrap gap-3 items-center justify-between">' .
    '<div class="flex flex-wrap gap-2">' .
    $ccActionsLeft .
    '</div>' .
    '<div class="flex gap-2">' .
    '<a href="/portals/receipts.php?lab_no=' . urlencode($entry['lab_no']) . '" class="btn btn-secondary text-xs"><i class="fa-solid fa-receipt mr-1"></i> Receipt</a>' .
    '<a href="/portals/reports/preview.php?lab_no=' . urlencode($entry['lab_no']) . '" class="btn btn-secondary text-xs"><i class="fa-solid fa-file-medical mr-1"></i> Report</a>' .
    '</div>' .
    '</div>' .

    '</form>',
    'overflow-hidden'
);

render_page('Edit Lab Entry', 'collection-center', 'pending', $content);
