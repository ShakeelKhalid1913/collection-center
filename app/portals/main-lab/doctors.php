<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/components.php';

$orgId = current_user()['organization_id'] ?? 'ORG-001';
$message = '';
$editing = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $mode = (string)($_POST['reassign_mode'] ?? 'walkin');
        $replaceWith = trim((string)($_POST['replace_with'] ?? ''));
        $res = doctor_repo()->deleteDoctor($id, $orgId, $mode, $replaceWith);
        if (!empty($res['success'])) {
            $message = flash_success('Doctor deleted. Existing patients & records updated to: ' . e((string)($res['reassigned_to'] ?? 'Walk-in / Self')) . '.');
        } else {
            $message = flash_error((string)($res['error'] ?? 'Could not delete doctor.'));
        }
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $payload = [
            'organization_id' => $orgId,
            'name' => trim((string)($_POST['name'] ?? '')),
            'specialty' => trim((string)($_POST['specialty'] ?? '')),
            'phone' => trim((string)($_POST['phone'] ?? '')),
            'opd_fee' => (float)($_POST['opd_fee'] ?? 0),
            'commission_percent' => (float)($_POST['commission_percent'] ?? 0),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ];
        if ($id > 0) {
            $mode = (string)($_POST['reassign_mode'] ?? 'rename');
            $replaceWith = trim((string)($_POST['replace_with'] ?? ''));
            $res = doctor_repo()->updateDoctor($id, $orgId, $payload, $mode, $replaceWith);
            if (!empty($res['success'])) {
                $message = flash_success('Doctor updated.');
            } else {
                $message = flash_error((string)($res['error'] ?? 'Could not update doctor.'));
            }
        } else {
            $res = doctor_repo()->create($payload);
            if (!empty($res['success'])) {
                $message = flash_success('Doctor added.');
            } else {
                $message = flash_error((string)($res['error'] ?? 'Could not add doctor.'));
            }
        }
    }
}

if (!empty($_GET['edit'])) {
    $editing = doctor_repo()->find((int)$_GET['edit'], $orgId);
}

$doctors = doctor_repo()->getAll($orgId, false);
$usageCounts = doctor_repo()->getUsageCounts($orgId);

// Options for "Replace with existing doctor" dropdown
$otherDoctorOpts = [];
foreach ($doctors as $d) {
    $dName = (string)$d['name'];
    if ($editing && (int)$d['id'] === (int)$editing['id']) {
        continue;
    }
    $otherDoctorOpts[$dName] = $dName;
}

$rows = [];
foreach ($doctors as $d) {
    $id = (int)$d['id'];
    $name = (string)$d['name'];
    $visits = (int)($usageCounts[strtolower(trim($name))] ?? 0);
    $nameJs = htmlspecialchars(json_encode($name), ENT_QUOTES, 'UTF-8');

    $rows[] = [
        '<strong>' . e($name) . '</strong>',
        e((string)($d['specialty'] ?: '—')),
        e((string)($d['phone'] ?: '—')),
        'Rs ' . number_format((float)($d['opd_fee'] ?? 0), 0),
        number_format((float)($d['commission_percent'] ?? 0), 1) . '%',
        '<span class="font-mono font-bold text-slate-700">' . $visits . '</span>',
        !empty($d['is_active']) ? status_badge('active') : '<span class="badge-default">Inactive</span>',
        '<div class="flex flex-wrap gap-1.5">' .
            '<a href="?edit=' . $id . '" class="btn btn-secondary text-xs px-2.5 py-1"><i class="fa-solid fa-pen mr-1"></i> Edit</a>' .
            '<button type="button" onclick="openDeleteDoctorModal(' . $id . ', ' . $nameJs . ')" class="btn btn-secondary text-xs px-2.5 py-1 text-rose-700"><i class="fa-solid fa-trash mr-1"></i> Delete</button>' .
        '</div>',
    ];
}

$valId = (int)($editing['id'] ?? 0);
$valName = (string)($editing['name'] ?? '');
$valSpec = (string)($editing['specialty'] ?? '');
$valPhone = (string)($editing['phone'] ?? '');
$valFee = (string)($editing['opd_fee'] ?? '0');
$valComm = (string)($editing['commission_percent'] ?? '0');
$valActive = $editing === null || !empty($editing['is_active']);

$replaceSelectHtml = '<option value="">— Select Existing Doctor —</option>';
foreach ($doctors as $d) {
    $dn = (string)$d['name'];
    $replaceSelectHtml .= '<option value="' . e($dn) . '">' . e($dn) . '</option>';
}

$editReassignHtml = '';
if ($editing !== null) {
    $editReplaceOpts = '<option value="">— Select Existing Doctor —</option>';
    foreach ($otherDoctorOpts as $optName) {
        $editReplaceOpts .= '<option value="' . e($optName) . '">' . e($optName) . '</option>';
    }
    $editReassignHtml = <<<HTML
    <div class="p-3 rounded-xl bg-amber-50 border border-amber-200 space-y-2">
        <div class="text-xs font-bold text-amber-900">Existing Patients / Orders Handling</div>
        <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
            <input type="radio" name="reassign_mode" value="rename" checked onclick="toggleEditReplace(false)">
            <span>Keep / update existing patients to this doctor's name</span>
        </label>
        <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
            <input type="radio" name="reassign_mode" value="replace" onclick="toggleEditReplace(true)">
            <span>Replace existing patients with another doctor</span>
        </label>
        <div id="edit-replace-wrap" class="hidden pl-5">
            <select name="replace_with" class="field text-xs">{$editReplaceOpts}</select>
        </div>
        <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
            <input type="radio" name="reassign_mode" value="walkin" onclick="toggleEditReplace(false)">
            <span>Change existing patients to <strong>Walk-in / Self</strong></span>
        </label>
    </div>
HTML;
}

$activeChecked = $valActive ? ' checked' : '';
$formTitle = $editing ? 'Edit Doctor' : 'Add New Doctor';
$cancelBtn = $editing ? '<a href="/portals/doctors.php" class="btn btn-secondary text-xs">Cancel</a>' : '';

$formHtml = <<<HTML
<form method="post" class="space-y-4">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="{$valId}">
    <div>
        <label class="field-label" for="doc_name">Doctor Name *</label>
        <input type="text" id="doc_name" name="name" value="{$valName}" required class="field text-sm font-semibold" placeholder="e.g. Dr. Haziq Ali">
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label class="field-label" for="doc_spec">Specialty / Qualification</label>
            <input type="text" id="doc_spec" name="specialty" value="{$valSpec}" class="field text-xs" placeholder="e.g. MBBS, FCPS">
        </div>
        <div>
            <label class="field-label" for="doc_phone">Phone</label>
            <input type="text" id="doc_phone" name="phone" value="{$valPhone}" class="field text-xs" placeholder="0300-...">
        </div>
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label class="field-label" for="doc_fee">OPD Fee (Rs)</label>
            <input type="number" step="1" min="0" id="doc_fee" name="opd_fee" value="{$valFee}" class="field text-xs">
        </div>
        <div>
            <label class="field-label" for="doc_comm">Commission (%)</label>
            <input type="number" step="0.5" min="0" max="100" id="doc_comm" name="commission_percent" value="{$valComm}" class="field text-xs">
        </div>
    </div>
    {$editReassignHtml}
    <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
        <input type="checkbox" name="is_active" value="1"{$activeChecked}>
        <span>Active (show in registration &amp; OPD dropdowns)</span>
    </label>
    <div class="flex items-center gap-2 pt-1">
        <button type="submit" class="btn btn-primary text-xs font-bold px-4 py-2">{$formTitle}</button>
        {$cancelBtn}
    </div>
</form>
HTML;

$modalHtml = <<<HTML
<div id="delete-doctor-modal" class="fixed inset-0 z-50 hidden bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-6 space-y-4">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-extrabold text-slate-900">Delete Doctor: <span id="del-doc-name" class="text-rose-600"></span></h3>
            <button type="button" onclick="closeDeleteDoctorModal()" class="text-slate-400 hover:text-slate-700 text-lg">&times;</button>
        </div>
        <p class="text-xs text-slate-600">Choose what should happen to all existing patients, lab orders, and OPD slips assigned to this doctor:</p>
        <form method="post" class="space-y-3">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="del-doc-id" value="">
            <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer">
                <input type="radio" name="reassign_mode" value="walkin" checked onclick="toggleDeleteReplace(false)" class="mt-0.5">
                <div class="text-xs">
                    <strong class="block text-slate-900">Change to Walk-in / Self</strong>
                    <span class="text-slate-500">All existing patients &amp; orders of this doctor will become Walk-in / Self.</span>
                </div>
            </label>
            <label class="flex items-start gap-2.5 p-3 rounded-xl border border-slate-200 hover:bg-slate-50 cursor-pointer">
                <input type="radio" name="reassign_mode" value="replace" onclick="toggleDeleteReplace(true)" class="mt-0.5">
                <div class="text-xs w-full">
                    <strong class="block text-slate-900">Replace with Existing Doctor</strong>
                    <span class="text-slate-500 block mb-2">Move all existing patients &amp; orders to another doctor.</span>
                    <select id="del-replace-select" name="replace_with" class="field text-xs hidden" disabled>
                        {$replaceSelectHtml}
                    </select>
                </div>
            </label>
            <div class="flex justify-end gap-2 pt-2">
                <button type="button" onclick="closeDeleteDoctorModal()" class="btn btn-secondary text-xs">Cancel</button>
                <button type="submit" class="btn bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold px-4 py-2 rounded-xl">Confirm Delete</button>
            </div>
        </form>
    </div>
</div>
<script>
function toggleEditReplace(show) {
    const el = document.getElementById('edit-replace-wrap');
    if (el) el.classList.toggle('hidden', !show);
}
function toggleDeleteReplace(show) {
    const sel = document.getElementById('del-replace-select');
    if (!sel) return;
    sel.classList.toggle('hidden', !show);
    sel.disabled = !show;
    sel.required = show;
}
function openDeleteDoctorModal(id, name) {
    document.getElementById('del-doc-id').value = id;
    document.getElementById('del-doc-name').textContent = name;
    const sel = document.getElementById('del-replace-select');
    if (sel) {
        Array.from(sel.options).forEach(opt => {
            opt.hidden = (opt.value && opt.value.toLowerCase() === name.toLowerCase());
        });
        sel.value = '';
    }
    toggleDeleteReplace(false);
    document.querySelector('#delete-doctor-modal input[value="walkin"]').checked = true;
    document.getElementById('delete-doctor-modal').classList.remove('hidden');
}
function closeDeleteDoctorModal() {
    document.getElementById('delete-doctor-modal').classList.add('hidden');
}
</script>
HTML;

$content = page_header('Doctors Directory', 'Manage referring & OPD doctors for this organization.');
$content .= $message;
$content .= '<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">'
    . '<div>' . card($formHtml, 'p-5', $formTitle) . '</div>'
    . '<div class="lg:col-span-2">' . card(data_table(['Doctor Name', 'Specialty', 'Phone', 'OPD Fee', 'Share %', 'Orders', 'Status', 'Actions'], $rows), 'overflow-hidden', 'Organization Doctors (' . count($doctors) . ')') . '</div>'
    . '</div>';
$content .= $modalHtml;

render_page('Doctors Directory', 'main-lab', 'doctors', $content);
