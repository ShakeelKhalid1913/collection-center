<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/components.php';

$message = '';
$orgId = current_organization_id();
$isSuper = is_super_admin();
$isAdmin = is_admin_user();
$q = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (!$isAdmin) {
        require_permission('delete_records');
    }
    $labNo = trim((string)($_POST['lab_no'] ?? ''));
    $postOrgId = trim((string)($_POST['entry_org_id'] ?? $orgId));
    if ($labNo === '') {
        $message = flash_error('Lab number is required.');
    } else {
        $targetOrg = ($isSuper && $postOrgId !== '') ? $postOrgId : $orgId;
        $entryToDelete = lab_repo()->findByLabNo($labNo, $targetOrg);
        if (!$entryToDelete && $isSuper) {
            $entryToDelete = lab_repo()->findByLabNo($labNo, null);
        }
        if (!$entryToDelete) {
            $message = flash_error('Entry ' . $labNo . ' was not found.');
        } else {
            $isLocked = !empty($entryToDelete['is_bill_locked']) || !empty($entryToDelete['is_report_locked']);
            if ($isLocked && !$isAdmin) {
                $message = flash_error('Security Restriction: This record is locked (Bill/Report Lock). Only an Admin account can unlock or delete locked records.');
            } else {
                $deleteOrg = (string)($entryToDelete['organization_id'] ?? $targetOrg);
                $canonLab = (string)($entryToDelete['lab_no'] ?? $labNo);
                $ok = lab_repo()->deleteByLabNo($canonLab, $deleteOrg, $isSuper);
                if ($ok) {
                    audit_log('DELETE_ENTRY', 'lab_entries', $canonLab, "Permanently deleted lab entry and associated records");
                    $message = flash_success('Entry ' . $canonLab . ' deleted permanently (including results, samples, and dues).');
                } else {
                    $message = flash_error('Could not delete entry. Check lab number and try again.');
                }
            }
        }
    }
}

$entries = lab_repo()->searchEntries($orgId, $q, null, null, null, 150);
$rows = [];
foreach ($entries as $e) {
    $labNo = (string)$e['lab_no'];
    $entryOrg = (string)($e['organization_id'] ?? $orgId);
    $lockBadges = '';
    if (!empty($e['is_bill_locked'])) {
        $lockBadges .= ' <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 text-[10px] font-bold"><i class="fa-solid fa-lock text-[9px]"></i> Bill</span>';
    }
    if (!empty($e['is_report_locked'])) {
        $lockBadges .= ' <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold"><i class="fa-solid fa-lock text-[9px]"></i> Report</span>';
    }
    $isRowLocked = !empty($e['is_bill_locked']) || !empty($e['is_report_locked']);
    $actionCell = ($isRowLocked && !$isAdmin)
        ? '<span class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 text-slate-500 text-xs font-bold" title="Locked — only Admin ID can delete"><i class="fa-solid fa-shield-halved text-rose-500"></i> Admin Only</span>'
        : '<form method="post" onsubmit="return confirm(\'Permanently delete entry ' . e($labNo) . '?\');">'
            . '<input type="hidden" name="action" value="delete">'
            . '<input type="hidden" name="lab_no" value="' . e($labNo) . '">'
            . '<input type="hidden" name="entry_org_id" value="' . e($entryOrg) . '">'
            . '<button type="submit" class="btn btn-secondary text-xs text-rose-700 hover:bg-rose-50 border-rose-200"><i class="fa-solid fa-trash mr-1"></i> Delete</button>'
            . '</form>';

    $rows[] = [
        '<strong class="font-mono text-teal-800">' . e($labNo) . '</strong>' . $lockBadges,
        e((string)($e['patient_name'] ?? '—')),
        e((string)($e['tests'] ?? '—')),
        e((string)($e['doctor'] ?? '—')),
        status_badge((string)($e['status'] ?? 'pending')),
        e(format_money((float)($e['amount'] ?? 0))),
        e(format_date((string)($e['created_at'] ?? ''))),
        $actionCell,
    ];
}

$content = page_header('Delete Entry', $isAdmin ? 'Admin Access: Search and permanently delete lab entries (including locked bills/reports).' : 'Search and delete unlocked lab entries.');
$content .= $message;
$content .= card(
    '<form method="get" class="flex flex-wrap items-end gap-3 p-4">' .
    '<div class="min-w-[220px] flex-1">' .
    '<label class="field-label" for="q">Search lab no / patient / doctor</label>' .
    '<input type="search" id="q" name="q" class="field" value="' . e($q) . '" placeholder="e.g. L-2026-0891 or Ayesha">' .
    '</div>' .
    '<button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>' .
    '</form>'
);

$content .= '<div class="mt-4">' . card(
    panel_head('Patient entries (' . count($entries) . ')') .
    (count($rows) > 0
        ? data_table(['Lab No', 'Patient', 'Tests', 'Doctor', 'Status', 'Amount', 'Date', ''], $rows)
        : '<p class="p-4 text-sm text-slate-500">No entries found.</p>'),
    'overflow-hidden'
) . '</div>';

render_page('Delete Entry', current_portal() ?: 'main-lab', 'delete-entry', $content);
