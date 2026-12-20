<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../../../includes/layout.php';
require_once __DIR__ . '/../../../includes/components.php';

$orgId = current_user()['organization_id'] ?? 'ORG-001';
$searchQ = trim((string)($_GET['q'] ?? ''));
$patients = $searchQ !== ''
    ? patient_repo()->search($searchQ, $orgId)
    : patient_repo()->getAll($orgId);

$rows = [];
foreach ($patients as $p) {
    $pId = (string)($p['patient_no'] ?? $p['id']);
    $name = format_patient_name((string)($p['title'] ?? ''), (string)($p['full_name'] ?? $p['name'] ?? ''));
    $phone = (string)($p['phone'] ?? '—');
    $ageGender = trim(($p['age'] ?? '—') . ' yrs / ' . ($p['gender'] ?? '—'), ' /');

    $actions = '<div class="flex items-center gap-1.5 whitespace-nowrap">' .
        '<a href="/portals/patients/history.php?id=' . urlencode($pId) . '" class="btn btn-secondary text-xs px-2.5 py-1 font-semibold"><i class="fa-solid fa-clock-rotate-left mr-1"></i> History</a>' .
        '<a href="/portals/patients/edit.php?id=' . urlencode($pId) . '" class="btn btn-secondary text-xs px-2.5 py-1 font-semibold"><i class="fa-solid fa-user-pen mr-1"></i> Edit</a>' .
        '<a href="/portals/patients/card.php?id=' . urlencode($pId) . '" class="btn btn-secondary text-xs px-2.5 py-1 font-semibold" title="Print ID Card"><i class="fa-solid fa-id-card mr-1"></i> Card</a>' .
        '<a href="/portals/lab-entries/new.php?patient_id=' . urlencode($pId) . '" class="btn btn-primary text-xs px-2.5 py-1 font-semibold"><i class="fa-solid fa-plus mr-1"></i> Book Tests</a>' .
        '</div>';

    $rows[] = [
        '<span class="font-mono font-bold text-blue-600 bg-blue-50 px-2 py-0.5 rounded-md text-xs">' . e($pId) . '</span>',
        '<span class="font-bold text-slate-800">' . e($name) . '</span>',
        '<span class="text-xs font-mono text-slate-600">' . e($phone) . '</span>',
        '<span class="text-xs text-slate-500 font-medium">' . e($ageGender) . '</span>',
        '<span class="text-xs text-slate-500">' . e((string)($p['city'] ?? '—')) . '</span>',
        $actions,
    ];
}

$searchQSafe = e($searchQ);
$searchBarHtml = <<<HTML
<div class="mb-5 p-4 bg-white rounded-3xl border border-slate-200/90 shadow-xs flex flex-col sm:flex-row items-center justify-between gap-3">
    <form method="get" class="flex-1 w-full flex items-center gap-2">
        <div class="relative flex-1">
            <i class="fa-solid fa-magnifying-glass absolute left-3.5 top-3 text-slate-400 text-sm"></i>
            <input type="text" name="q" value="{$searchQSafe}" placeholder="Search by MR Number, Name, Phone, or CNIC..." class="w-full pl-10 pr-4 py-2 text-sm font-semibold rounded-2xl border-2 border-slate-300 bg-slate-50/50 focus:bg-white focus:outline-none focus:ring-4 focus:ring-teal-500/10 focus:border-teal-600 shadow-2xs transition-all placeholder:text-slate-400">
        </div>
        <button type="submit" class="btn btn-primary text-xs font-bold px-4 py-2.5 rounded-2xl">
            <i class="fa-solid fa-search mr-1"></i> Search
        </button>
        <a href="/portals/patients/records.php" class="btn btn-secondary text-xs font-semibold px-3 py-2.5 rounded-2xl">Reset</a>
    </form>
</div>
HTML;

$content = page_header(
    'Patient Records',
    'Shared patient directory. Click History to view all tests or Book / Assign Tests to order new tests.',
    btn_primary('/portals/patients/register.php', 'Register New Patient')
);

$content .= $searchBarHtml;
$content .= card(
    panel_head(($searchQ !== '' ? 'Matching Patients' : 'All Registered Patients') . ' (' . count($patients) . ')') .
    data_table(['MR Number', 'Full Name', 'Phone', 'Age / Gender', 'City', 'Actions'], $rows),
    'overflow-hidden'
);

render_page('Patient Records', 'main-lab', 'records', $content);
