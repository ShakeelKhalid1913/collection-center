<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/components.php';

$message = '';
$orgId = current_user()['organization_id'] ?? 'ORG-001';
$editing = null;

// Period and Date filter handling
$period = trim((string)($_GET['period'] ?? 'monthly'));
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo = trim((string)($_GET['to'] ?? ''));
$selectedDoctor = trim((string)($_GET['doctor'] ?? 'all'));
$selectedDept = strtolower(trim((string)($_GET['dept'] ?? 'all')));
if (!in_array($selectedDept, ['all', 'laboratory', 'radiology'], true)) {
    $selectedDept = 'all';
}

if ($period === 'today' || $period === 'daily') {
    $dateFrom = date('Y-m-d');
    $dateTo = date('Y-m-d');
} elseif ($period === 'weekly') {
    $dateFrom = date('Y-m-d', strtotime('-6 days'));
    $dateTo = date('Y-m-d');
} elseif ($period === 'monthly') {
    $dateFrom = date('Y-m-01');
    $dateTo = date('Y-m-d');
} elseif ($period === 'custom' && $dateFrom !== '' && $dateTo !== '') {
    // Keep custom from & to
} else {
    if ($dateFrom === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $dateFrom = date('Y-m-01');
    }
    if ($dateTo === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $dateTo = date('Y-m-d');
    }
}

// Handle Add / Edit / Delete Commission Rates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';
    if ($action === 'delete') {
        $id = trim((string)($_POST['id'] ?? ''));
        $ok = $id !== '' && doctor_share_repo()->delete($id, $orgId);
        $message = $ok ? flash_success('Doctor share removed.') : flash_error('Could not remove doctor share.');
    } else {
        $docNameInput = trim((string)($_POST['doctor_name'] ?? ''));
        $ok = doctor_share_repo()->save([
            'id' => trim((string)($_POST['id'] ?? '')),
            'organization_id' => $orgId,
            'doctor_name' => $docNameInput,
            'department' => trim((string)($_POST['department'] ?? 'laboratory')),
            'share_type' => trim((string)($_POST['share_type'] ?? 'percent')),
            'commission_percent' => (float)($_POST['commission_percent'] ?? 0),
            'fixed_amount' => (float)($_POST['fixed_amount'] ?? 0),
            'notes' => trim((string)($_POST['notes'] ?? '')),
            'is_active' => isset($_POST['is_active']) ? 1 : 0,
        ]);
        if ($ok && $docNameInput !== '') {
            record_doctor_name($docNameInput, $orgId);
        }
        $message = $ok
            ? flash_success('Doctor commission saved.')
            : flash_error('Doctor name is required.');
    }
}

if (!empty($_GET['edit'])) {
    $editing = doctor_share_repo()->find((string)$_GET['edit']);
    if ($editing && (string)($editing['organization_id'] ?? '') !== $orgId) {
        $editing = null;
    }
}

// Load Distinct Doctors for the dropdown selector from central doctors table
$doctorOptions = [];
foreach (doctor_repo()->getNames($orgId, false) as $dName) {
    $doctorOptions[$dName] = $dName;
}
natcasesort($doctorOptions);

$shares = doctor_share_repo()->getAll($orgId);
$summary = doctor_share_repo()->commissionSummary($orgId, $dateFrom, $dateTo, $selectedDoctor, $selectedDept);

$isSpecificDoctor = ($selectedDoctor !== '' && $selectedDoctor !== 'all');
$doctorVisits = [];
$specificDoctorRate = 0.0;

if ($isSpecificDoctor) {
    $doctorVisits = doctor_share_repo()->getDoctorVisits($orgId, $selectedDoctor, $dateFrom, $dateTo, $selectedDept);
    foreach ($shares as $s) {
        if (strcasecmp(trim((string)$s['doctor_name']), trim($selectedDoctor)) === 0 && !empty($s['is_active'])) {
            $sDept = strtolower(trim((string)($s['department'] ?? 'laboratory')));
            if ($selectedDept === 'all' || $sDept === $selectedDept) {
                $specificDoctorRate = (float)$s['commission_percent'];
                break;
            }
        }
    }
    if ($specificDoctorRate === 0.0 && !empty($summary[0]['commission_percent'])) {
        $specificDoctorRate = (float)$summary[0]['commission_percent'];
    }
}

// Compute aggregate metrics
$totalVisits = 0;
$totalGross = 0.0;
$totalCollected = 0.0;
$totalCommission = 0.0;

foreach ($summary as $row) {
    $totalVisits += (int)$row['visits'];
    $totalGross += (float)$row['gross'];
    $totalCollected += (float)$row['collected'];
    $totalCommission += (float)$row['commission_amount'];
}

// Prepare Rate Table rows for configuration view
$shareRows = [];
foreach ($shares as $s) {
    $id = (string)$s['id'];
    $deptVal = strtolower(trim((string)($s['department'] ?? 'laboratory')));
    $deptBadge = $deptVal === 'radiology'
        ? '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200">Radiology</span>'
        : '<span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-teal-50 text-teal-700 border border-teal-200">Laboratory</span>';
    $sType = strtolower(trim((string)($s['share_type'] ?? 'percent')));
    $rateText = $sType === 'fixed'
        ? ('Rs ' . number_format((float)($s['fixed_amount'] ?? 0), 0) . ' / study')
        : (number_format((float)$s['commission_percent'], 1) . '%');

    $shareRows[] = [
        '<strong>' . e((string)$s['doctor_name']) . '</strong>',
        $deptBadge,
        e($rateText),
        e((string)($s['notes'] ?: '—')),
        !empty($s['is_active']) ? status_badge('active') : '<span class="badge-default">Inactive</span>',
        '<div class="flex flex-wrap gap-2">' .
            '<a href="?edit=' . urlencode($id) . '&period=' . urlencode($period) . '&from=' . urlencode($dateFrom) . '&to=' . urlencode($dateTo) . '&doctor=' . urlencode($selectedDoctor) . '" class="btn btn-secondary text-xs"><i class="fa-solid fa-pen mr-1"></i> Edit</a>' .
            '<form method="post" onsubmit="return confirm(\'Remove this doctor share?\');">' .
            '<input type="hidden" name="action" value="delete">' .
            '<input type="hidden" name="id" value="' . e($id) . '">' .
            '<button type="submit" class="btn btn-secondary text-xs text-rose-700"><i class="fa-solid fa-trash mr-1"></i></button>' .
            '</form></div>',
    ];
}

// Branding details for printable statement
$settings = branding_settings($orgId);
$labName = $settings['name'] ?? 'Diagnostic Center & Laboratory';
$labPhone = $settings['phone'] ?? '';
$labAddress = $settings['address'] ?? '';

$displayDateFrom = date('d M Y', strtotime($dateFrom));
$displayDateTo = date('d M Y', strtotime($dateTo));
$dateRangeText = ($displayDateFrom === $displayDateTo) ? $displayDateFrom : ($displayDateFrom . ' to ' . $displayDateTo);
$doctorHeading = $isSpecificDoctor ? $selectedDoctor : 'All Referring Doctors';

$valName = (string)($editing['doctor_name'] ?? '');
$valDept = strtolower((string)($editing['department'] ?? 'laboratory'));
$valShareType = strtolower((string)($editing['share_type'] ?? 'percent'));
$valPercent = (string)($editing['commission_percent'] ?? '10');
$valFixed = (string)($editing['fixed_amount'] ?? '0');
$valNotes = (string)($editing['notes'] ?? '');
$valActive = $editing === null || !empty($editing['is_active']);

// Period option selected helper
$selPeriodToday = ($period === 'today' || $period === 'daily') ? 'selected' : '';
$selPeriodWeekly = ($period === 'weekly') ? 'selected' : '';
$selPeriodMonthly = ($period === 'monthly') ? 'selected' : '';
$selPeriodCustom = ($period === 'custom') ? 'selected' : '';

$headerAction = '<div class="flex items-center gap-2">' .
    '<button type="button" onclick="window.print()" class="btn btn-primary text-xs font-bold py-2 px-4 shadow-sm inline-flex items-center gap-1.5"><i class="fa-solid fa-print"></i> Print Doctor Share</button>' .
    '</div>';

$content = '<style>
@media print {
    @page {
        size: A4 portrait !important;
        margin: 0 !important;
    }
    html, body {
        background: #ffffff !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        height: auto !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .no-print, .no-print *, #sidebar, #sidebar-backdrop, .app-sidebar, .app-topbar, .wa-float {
        display: none !important;
        height: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
        border: none !important;
    }
    .main-content-wrapper, .app-main {
        margin: 0 !important;
        padding: 0 !important;
        background: #ffffff !important;
        min-height: auto !important;
    }
    .print-area, .closing-slip-print {
        display: block !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 auto !important;
        padding: 0 !important;
        border: none !important;
        box-shadow: none !important;
        background: #ffffff !important;
    }
    .closing-slip-sheet {
        width: 100% !important;
        min-height: 275mm !important;
        box-sizing: border-box !important;
        padding: 8mm 10mm 10mm 10mm !important;
        display: flex !important;
        flex-direction: column !important;
        justify-content: space-between !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
        page-break-after: auto !important;
        break-after: auto !important;
        background: #ffffff !important;
    }
    .closing-slip-sheet.page-break {
        page-break-after: always !important;
        break-after: page !important;
    }
    .closing-slip-sheet:last-child {
        page-break-after: auto !important;
        break-after: auto !important;
    }
    .closing-slip-content {
        flex: 1 1 auto !important;
    }
    .closing-slip-signatures {
        flex: 0 0 auto !important;
        margin-top: auto !important;
        padding-top: 6mm !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    }
    .print-table th, .print-table td {
        padding: 4.5px 6px !important;
        font-size: 10px !important;
        line-height: 1.25 !important;
    }
    .print-table th {
        background-color: #f1f5f9 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .print-card-metric {
        background-color: #f8fafc !important;
        border: 1px solid #cbd5e1 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
}
@media screen {
    .closing-slip-sheet {
        min-height: 275mm;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .closing-slip-content {
        flex: 1 1 auto;
    }
    .closing-slip-signatures {
        margin-top: auto;
    }
}
</style>';

$content .= '<div class="no-print">' . page_header(
    "Doctor's Share",
    'Calculate referral commissions, filter by date ranges & doctor, and print payout statements.',
    $headerAction,
    'fa-solid fa-user-doctor'
) . '</div>';

$content .= $message;

$activeTab = $editing !== null ? 'add' : trim((string)($_GET['tab'] ?? 'statement'));
if (!in_array($activeTab, ['statement', 'add', 'configure'], true)) {
    $activeTab = 'statement';
}
$sharesCount = count($shares);
$addTabLabel = $editing ? 'Edit Doctor Share' : 'Add Doctor Share';

$clsStmt = $activeTab === 'statement' ? 'bg-slate-900 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100';
$clsAdd  = $activeTab === 'add'       ? 'bg-slate-900 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100';
$clsCfg  = $activeTab === 'configure' ? 'bg-slate-900 text-white shadow-xs' : 'text-slate-600 hover:bg-slate-100';

$hideStmt = $activeTab === 'statement' ? '' : ' hidden';
$hideAdd  = $activeTab === 'add'       ? '' : ' hidden';
$hideCfg  = $activeTab === 'configure' ? '' : ' hidden';

$content .= <<<HTML
<div class="no-print mb-5">
    <div class="inline-flex flex-wrap items-center gap-1.5 p-1.5 bg-white border border-slate-200/90 rounded-2xl shadow-xs">
        <button type="button" data-ds-tab="statement" onclick="switchDoctorShareTab('statement')" class="ds-tab-btn px-4 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer {$clsStmt}">
            <i class="fa-solid fa-file-invoice-dollar mr-1.5"></i> Share Statement
        </button>
        <button type="button" data-ds-tab="add" onclick="switchDoctorShareTab('add')" class="ds-tab-btn px-4 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer {$clsAdd}">
            <i class="fa-solid fa-user-plus mr-1.5"></i> {$addTabLabel}
        </button>
        <button type="button" data-ds-tab="configure" onclick="switchDoctorShareTab('configure')" class="ds-tab-btn px-4 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer {$clsCfg}">
            <i class="fa-solid fa-sliders mr-1.5"></i> Configured Rates ({$sharesCount})
        </button>
    </div>
</div>
<div id="ds-panel-statement" class="{$hideStmt}">
HTML;

// Top Filter Bar
$selDeptAll = $selectedDept === 'all' ? ' selected' : '';
$selDeptLab = $selectedDept === 'laboratory' ? ' selected' : '';
$selDeptRad = $selectedDept === 'radiology' ? ' selected' : '';

$doctorSelectHtml = '<option value="all"' . (!$isSpecificDoctor ? ' selected' : '') . '>-- All Referring Doctors --</option>';
foreach ($doctorOptions as $doc) {
    $sel = (strcasecmp($selectedDoctor, $doc) === 0) ? ' selected' : '';
    $doctorSelectHtml .= '<option value="' . e($doc) . '"' . $sel . '>' . e($doc) . '</option>';
}

$content .= <<<HTML
<div class="no-print mb-6">
    <div class="bg-white border border-slate-200/90 rounded-2xl p-4 shadow-card">
        <form method="get" class="flex flex-wrap items-end gap-3.5" id="doctorShareFilterForm">
            <div>
                <label class="field-label text-[11px] mb-1 font-bold text-slate-700" for="period">Summary Period</label>
                <select id="period" name="period" class="field text-xs font-semibold py-1.5" onchange="handlePeriodChange(this.value)">
                    <option value="today" {$selPeriodToday}>Today</option>
                    <option value="weekly" {$selPeriodWeekly}>Weekly (Last 7 Days)</option>
                    <option value="monthly" {$selPeriodMonthly}>Monthly (This Month)</option>
                    <option value="custom" {$selPeriodCustom}>Custom Date Range</option>
                </select>
            </div>
            <div>
                <label class="field-label text-[11px] mb-1 font-bold text-slate-700" for="from">From Date</label>
                <input type="date" id="from" name="from" class="field text-xs font-semibold py-1.5" value="{$dateFrom}">
            </div>
            <div>
                <label class="field-label text-[11px] mb-1 font-bold text-slate-700" for="to">To Date</label>
                <input type="date" id="to" name="to" class="field text-xs font-semibold py-1.5" value="{$dateTo}">
            </div>
            <div>
                <label class="field-label text-[11px] mb-1 font-bold text-slate-700" for="dept">Department</label>
                <select id="dept" name="dept" class="field text-xs font-semibold py-1.5" onchange="this.form.submit()">
                    <option value="all" {$selDeptAll}>All Departments</option>
                    <option value="laboratory" {$selDeptLab}>Laboratory</option>
                    <option value="radiology" {$selDeptRad}>Radiology</option>
                </select>
            </div>
            <div class="min-w-[220px]">
                <label class="field-label text-[11px] mb-1 font-bold text-slate-700" for="doctor">Filter Doctor</label>
                <select id="doctor" name="doctor" class="field text-xs font-semibold py-1.5 w-full" onchange="this.form.submit()">
                    {$doctorSelectHtml}
                </select>
            </div>
            <div class="flex items-center gap-2 pt-1">
                <button type="submit" class="btn btn-primary text-xs py-2 px-4 shadow-sm font-bold inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-calculator"></i> Calculate / Filter
                </button>
                <button type="button" onclick="window.print()" class="btn btn-secondary text-xs py-2 px-3.5 shadow-sm font-bold inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-print"></i> Print
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function handlePeriodChange(val) {
    const today = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const fmt = (d) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    
    const fromInput = document.getElementById('from');
    const toInput = document.getElementById('to');
    
    if (val === 'today' || val === 'daily') {
        fromInput.value = fmt(today);
        toInput.value = fmt(today);
    } else if (val === 'weekly') {
        const last7 = new Date();
        last7.setDate(today.getDate() - 6);
        fromInput.value = fmt(last7);
        toInput.value = fmt(today);
    } else if (val === 'monthly') {
        const firstDay = new Date(today.getFullYear(), today.getMonth(), 1);
        fromInput.value = fmt(firstDay);
        toInput.value = fmt(today);
    }
    if (val !== 'custom') {
        document.getElementById('doctorShareFilterForm')?.submit();
    }
}
</script>
HTML;

// Metrics formatting
$fmtGross = format_money($totalGross);
$fmtCollected = format_money($totalCollected);
$fmtCommission = format_money($totalCommission);

// Signatures HTML (sticks firmly to bottom of every page)
$signatureBlockHtml = <<<HTML
<div class="closing-slip-signatures grid grid-cols-2 gap-8 pt-6 mt-6 border-t border-slate-300 text-xs">
    <div>
        <div class="border-t border-slate-400 w-48 pt-1 text-center font-bold">Desk Cashier / Accounts</div>
        <div class="text-[10px] text-slate-400 text-center">Prepared &amp; Verified</div>
    </div>
    <div class="text-right">
        <div class="border-t border-slate-400 w-48 ml-auto pt-1 text-center font-bold">Referring Doctor / Recipient</div>
        <div class="text-[10px] text-slate-400 text-center">Acknowledged &amp; Received</div>
    </div>
</div>
HTML;

// Generate Paginated Printable Sheets (20 rows per sheet, footer sticks to bottom)
$sheetsHtml = '';

if ($isSpecificDoctor) {
    $chunks = !empty($doctorVisits) ? array_chunk($doctorVisits, 20) : [[]];
    $totalPages = count($chunks);
    $globalIdx = 0;

    $calcVisitsGross = 0.0;
    $calcVisitsPaid = 0.0;
    $calcVisitsShare = 0.0;

    foreach ($chunks as $pageIdx => $chunkItems) {
        $pageNum = $pageIdx + 1;
        $isFirst = ($pageNum === 1);
        $isLast = ($pageNum === $totalPages);
        $pageClass = 'closing-slip-sheet' . (!$isLast ? ' page-break' : '');

        // Header for this sheet
        if ($isFirst) {
            $headerHtml = <<<HTML
            <div class="border-b-2 border-slate-900 pb-3 mb-4">
                <div class="flex items-center justify-between text-xs text-slate-500 mb-1">
                    <span class="font-bold text-slate-700 uppercase tracking-wider">DOCTOR REFERRAL SHARE STATEMENT</span>
                    <span class="font-mono font-bold text-slate-800">Page {$pageNum} of {$totalPages}</span>
                </div>
                <h1 class="text-xl font-black uppercase text-slate-900 tracking-wider">{$labName}</h1>
                <div class="text-xs text-slate-600 font-medium">{$labAddress} &bull; {$labPhone}</div>
                <div class="mt-2.5 pt-2.5 border-t border-slate-200 flex flex-wrap items-center justify-between text-xs text-slate-700">
                    <div>
                        <span class="text-slate-400 font-semibold uppercase text-[10px] block">Doctor Name</span>
                        <strong class="text-sm font-bold text-slate-900">{$doctorHeading}</strong>
                    </div>
                    <div class="text-right">
                        <span class="text-slate-400 font-semibold uppercase text-[10px] block">Period Range</span>
                        <span class="font-mono text-slate-800 font-semibold">{$dateRangeText}</span>
                    </div>
                </div>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 mb-4">
                <div class="print-card-metric bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-slate-400 block tracking-wider">Total Patients</span>
                    <strong class="text-base font-black text-slate-900 font-mono">{$totalVisits}</strong>
                </div>
                <div class="print-card-metric bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-slate-400 block tracking-wider">Gross Billed</span>
                    <strong class="text-base font-black text-slate-700 font-mono">{$fmtGross}</strong>
                </div>
                <div class="print-card-metric bg-emerald-50/70 border border-emerald-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-emerald-600 block tracking-wider">Collected Cash</span>
                    <strong class="text-base font-black text-emerald-800 font-mono">{$fmtCollected}</strong>
                </div>
                <div class="print-card-metric bg-teal-50 border border-teal-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-teal-700 block tracking-wider">Share Due ({$specificDoctorRate}%)</span>
                    <strong class="text-base font-black text-teal-900 font-mono">{$fmtCommission}</strong>
                </div>
            </div>
HTML;
        } else {
            $headerHtml = <<<HTML
            <div class="border-b-2 border-slate-900 pb-2 mb-3">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-black uppercase text-slate-900 tracking-wider">{$labName}</h3>
                        <div class="text-[11px] text-slate-600">Doctor Share Statement &bull; {$doctorHeading} &bull; {$dateRangeText}</div>
                    </div>
                    <div class="text-right text-xs">
                        <span class="font-mono font-bold text-slate-800 block">Page {$pageNum} of {$totalPages}</span>
                        <span class="text-[10px] text-slate-500">Rate: {$specificDoctorRate}%</span>
                    </div>
                </div>
            </div>
HTML;
        }

        $visitRowsHtml = '';
        if (!empty($chunkItems)) {
            foreach ($chunkItems as $v) {
                $globalIdx++;
                $vLabNo = e((string)($v['lab_no'] ?? '—'));
                $vDate = date('d M Y', strtotime((string)$v['created_at']));
                $vPatient = e((string)($v['patient_name'] ?? '—'));
                $vTests = e((string)($v['tests'] ?? '—'));
                $vGross = (float)($v['amount'] ?? 0);
                $vPaid = (float)($v['paid'] ?? 0);
                $vShare = isset($v['doctor_share']) ? (float)$v['doctor_share'] : round($vPaid * $specificDoctorRate / 100, 0);

                $calcVisitsGross += $vGross;
                $calcVisitsPaid += $vPaid;
                $calcVisitsShare += $vShare;

                $visitRowsHtml .= '<tr class="border-b border-slate-100">' .
                    '<td class="py-1.5 px-2 font-mono text-slate-400">' . $globalIdx . '</td>' .
                    '<td class="py-1.5 px-2 whitespace-nowrap text-slate-600">' . $vDate . '</td>' .
                    '<td class="py-1.5 px-2 font-mono font-bold text-slate-800 whitespace-nowrap">' . $vLabNo . '</td>' .
                    '<td class="py-1.5 px-2 font-semibold text-slate-900">' . $vPatient . '</td>' .
                    '<td class="py-1.5 px-2 text-slate-600 max-w-xs truncate" title="' . $vTests . '">' . $vTests . '</td>' .
                    '<td class="py-1.5 px-2 font-mono text-right text-slate-600">' . format_money($vGross) . '</td>' .
                    '<td class="py-1.5 px-2 font-mono text-right font-bold text-emerald-700">' . format_money($vPaid) . '</td>' .
                    '<td class="py-1.5 px-2 font-mono text-right font-black text-slate-900">' . format_money($vShare) . '</td>' .
                    '</tr>';
            }
        }

        $tableFootHtml = '';
        if ($isLast && !empty($chunkItems)) {
            $tableFootHtml = '<tfoot class="bg-slate-50 font-bold border-t-2 border-slate-300 text-slate-900">' .
                '<tr>' .
                '<td colspan="5" class="py-2 px-2 uppercase text-[10px] text-right">Total Payout Summary:</td>' .
                '<td class="py-2 px-2 text-right font-mono">' . format_money($calcVisitsGross) . '</td>' .
                '<td class="py-2 px-2 text-right font-mono text-emerald-800">' . format_money($calcVisitsPaid) . '</td>' .
                '<td class="py-2 px-2 text-right font-mono text-xs font-black text-slate-900">' . format_money($calcVisitsShare) . '</td>' .
                '</tr>' .
                '</tfoot>';
        }

        $tableBodyHtml = $visitRowsHtml !== ''
            ? $visitRowsHtml
            : '<tr><td colspan="8" class="py-8 text-center text-xs text-slate-400">No patient visits recorded for ' . e($selectedDoctor) . ' in this date range.</td></tr>';

        $screenDivider = (!$isLast) ? '<div class="no-print my-6 border-b-2 border-dashed border-slate-300"></div>' : '';

        $sheetsHtml .= <<<HTML
        <div class="{$pageClass}">
            <div class="closing-slip-content">
                {$headerHtml}
                <div class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="print-table w-full text-left text-xs border-collapse">
                        <thead class="bg-slate-100 text-slate-700 uppercase font-bold text-[9px] tracking-wider border-b border-slate-200">
                            <tr>
                                <th class="py-2 px-2">#</th>
                                <th class="py-2 px-2">Date</th>
                                <th class="py-2 px-2">Lab No</th>
                                <th class="py-2 px-2">Patient Name</th>
                                <th class="py-2 px-2">Tests / Studies</th>
                                <th class="py-2 px-2 text-right">Gross</th>
                                <th class="py-2 px-2 text-right">Collected</th>
                                <th class="py-2 px-2 text-right">Doctor Share</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            {$tableBodyHtml}
                        </tbody>
                        {$tableFootHtml}
                    </table>
                </div>
            </div>
            {$signatureBlockHtml}
        </div>
        {$screenDivider}
HTML;
    }
} else {
    // Consolidated summary for All Doctors (chunked 20 doctors per sheet)
    $chunks = !empty($summary) ? array_chunk($summary, 20) : [[]];
    $totalPages = count($chunks);

    foreach ($chunks as $pageIdx => $chunkItems) {
        $pageNum = $pageIdx + 1;
        $isFirst = ($pageNum === 1);
        $isLast = ($pageNum === $totalPages);
        $pageClass = 'closing-slip-sheet' . (!$isLast ? ' page-break' : '');

        if ($isFirst) {
            $headerHtml = <<<HTML
            <div class="border-b-2 border-slate-900 pb-3 mb-4">
                <div class="flex items-center justify-between text-xs text-slate-500 mb-1">
                    <span class="font-bold text-slate-700 uppercase tracking-wider">DOCTOR REFERRAL SHARE STATEMENT</span>
                    <span class="font-mono font-bold text-slate-800">Page {$pageNum} of {$totalPages}</span>
                </div>
                <h1 class="text-xl font-black uppercase text-slate-900 tracking-wider">{$labName}</h1>
                <div class="text-xs text-slate-600 font-medium">{$labAddress} &bull; {$labPhone}</div>
                <div class="mt-2.5 pt-2.5 border-t border-slate-200 flex flex-wrap items-center justify-between text-xs text-slate-700">
                    <div>
                        <span class="text-slate-400 font-semibold uppercase text-[10px] block">Doctor Scope</span>
                        <strong class="text-sm font-bold text-slate-900">All Referring Doctors</strong>
                    </div>
                    <div class="text-right">
                        <span class="text-slate-400 font-semibold uppercase text-[10px] block">Period Range</span>
                        <span class="font-mono text-slate-800 font-semibold">{$dateRangeText}</span>
                    </div>
                </div>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5 mb-4">
                <div class="print-card-metric bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-slate-400 block tracking-wider">Total Patients</span>
                    <strong class="text-base font-black text-slate-900 font-mono">{$totalVisits}</strong>
                </div>
                <div class="print-card-metric bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-slate-400 block tracking-wider">Gross Billed</span>
                    <strong class="text-base font-black text-slate-700 font-mono">{$fmtGross}</strong>
                </div>
                <div class="print-card-metric bg-emerald-50/70 border border-emerald-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-emerald-600 block tracking-wider">Collected Cash</span>
                    <strong class="text-base font-black text-emerald-800 font-mono">{$fmtCollected}</strong>
                </div>
                <div class="print-card-metric bg-teal-50 border border-teal-200 rounded-xl p-2.5">
                    <span class="text-[9px] uppercase font-bold text-teal-700 block tracking-wider">Total Share Due</span>
                    <strong class="text-base font-black text-teal-900 font-mono">{$fmtCommission}</strong>
                </div>
            </div>
HTML;
        } else {
            $headerHtml = <<<HTML
            <div class="border-b-2 border-slate-900 pb-2 mb-3">
                <div class="flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-black uppercase text-slate-900 tracking-wider">{$labName}</h3>
                        <div class="text-[11px] text-slate-600">Doctor Share Statement &bull; All Referring Doctors &bull; {$dateRangeText}</div>
                    </div>
                    <div class="text-right text-xs">
                        <span class="font-mono font-bold text-slate-800 block">Page {$pageNum} of {$totalPages}</span>
                        <span class="text-[10px] text-slate-500">Master Summary</span>
                    </div>
                </div>
            </div>
HTML;
        }

        $summaryTableRows = '';
        if (!empty($chunkItems)) {
            foreach ($chunkItems as $row) {
                $docName = (string)($row['doctor'] ?? 'Walk-in / Self');
                $rateStr = $row['configured']
                    ? number_format((float)$row['commission_percent'], 1) . '%'
                    : '<span class="text-amber-700 text-[10px] font-bold uppercase bg-amber-50 px-1 py-0.5 rounded border border-amber-200">Not set</span>';

                $summaryTableRows .= '<tr class="border-b border-slate-100">' .
                    '<td class="py-2 px-2.5 font-bold text-slate-900">' .
                        '<a href="?period=' . urlencode($period) . '&from=' . urlencode($dateFrom) . '&to=' . urlencode($dateTo) . '&dept=' . urlencode($selectedDept) . '&doctor=' . urlencode($docName) . '" class="text-teal-700 hover:underline">' . e($docName) . '</a>' .
                    '</td>' .
                    '<td class="py-2 px-2.5 font-mono text-center text-slate-700">' . e((string)$row['visits']) . '</td>' .
                    '<td class="py-2 px-2.5 font-mono text-right text-slate-600">' . format_money((float)$row['gross']) . '</td>' .
                    '<td class="py-2 px-2.5 font-mono text-right font-bold text-emerald-700">' . format_money((float)$row['collected']) . '</td>' .
                    '<td class="py-2 px-2.5 text-center font-mono">' . $rateStr . '</td>' .
                    '<td class="py-2 px-2.5 font-mono text-right font-black text-slate-900">' . format_money((float)$row['commission_amount']) . '</td>' .
                    '</tr>';
            }
        }

        $tableFootHtml = '';
        if ($isLast && !empty($chunkItems)) {
            $tableFootHtml = '<tfoot class="bg-slate-50 font-bold border-t-2 border-slate-300 text-slate-900">' .
                '<tr>' .
                '<td class="py-2 px-2.5 uppercase text-[10px]">Grand Total:</td>' .
                '<td class="py-2 px-2.5 text-center font-mono">' . $totalVisits . '</td>' .
                '<td class="py-2 px-2.5 text-right font-mono">Rs ' . $fmtGross . '</td>' .
                '<td class="py-2 px-2.5 text-right font-mono text-emerald-800">Rs ' . $fmtCollected . '</td>' .
                '<td class="py-2 px-2.5 text-center">—</td>' .
                '<td class="py-2 px-2.5 text-right font-mono text-xs font-black text-slate-900">Rs ' . $fmtCommission . '</td>' .
                '</tr>' .
                '</tfoot>';
        }

        $tableBodyHtml = $summaryTableRows !== ''
            ? $summaryTableRows
            : '<tr><td colspan="6" class="py-8 text-center text-xs text-slate-400">No lab entries found in this date range.</td></tr>';

        $screenDivider = (!$isLast) ? '<div class="no-print my-6 border-b-2 border-dashed border-slate-300"></div>' : '';

        $sheetsHtml .= <<<HTML
        <div class="{$pageClass}">
            <div class="closing-slip-content">
                {$headerHtml}
                <div class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="print-table w-full text-left text-xs border-collapse">
                        <thead class="bg-slate-100 text-slate-700 uppercase font-bold text-[9px] tracking-wider border-b border-slate-200">
                            <tr>
                                <th class="py-2 px-2.5">Doctor Name</th>
                                <th class="py-2 px-2.5 text-center">Visits</th>
                                <th class="py-2 px-2.5 text-right">Gross Billed</th>
                                <th class="py-2 px-2.5 text-right">Collected Paid</th>
                                <th class="py-2 px-2.5 text-center">Rate %</th>
                                <th class="py-2 px-2.5 text-right">Doctor Share Due</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            {$tableBodyHtml}
                        </tbody>
                        {$tableFootHtml}
                    </table>
                </div>
            </div>
            {$signatureBlockHtml}
        </div>
        {$screenDivider}
HTML;
    }
}

// Print container wrapper
$content .= <<<HTML
<div class="mt-6 bg-white border border-slate-200/90 rounded-3xl p-6 shadow-card print:border-none print:shadow-none print:p-0 print:m-0 print-area closing-slip-print">
    {$sheetsHtml}
</div>
</div>
HTML;

// Add / Edit Doctor Share Tab Panel
$content .= '<div id="ds-panel-add" class="no-print mt-2' . $hideAdd . '">';

$deptOpts = ['laboratory' => 'Laboratory (Pathology)', 'radiology' => 'Radiology (US / X-Ray / ECG / CT / MRI)'];
$shareTypeOpts = ['percent' => 'Percentage (%)', 'fixed' => 'Fixed Amount (Rs. per study)'];

$content .= card(
    panel_head($editing ? 'Edit doctor commission rate' : 'Add doctor commission rate') .
    '<form method="post" class="space-y-4 p-4 sm:p-6">' .
    '<input type="hidden" name="action" value="save">' .
    ($editing ? '<input type="hidden" name="id" value="' . e((string)$editing['id']) . '">' : '') .
    doctor_input_field('Doctor name', 'doctor_name', $valName, false, 'Select or type doctor name') .
    '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' .
        select_field('Department', 'department', $deptOpts, $valDept) .
        select_field('Share Type', 'share_type', $shareTypeOpts, $valShareType) .
    '</div>' .
    '<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">' .
        form_field('Commission % (if Percentage)', 'commission_percent', 'number', $valPercent, 'e.g. 20, 30, 40, 50 for Lab or 10, 20 for Radiology', false, 'min="0" max="100" step="0.1"') .
        form_field('Fixed Amount Rs. (if Fixed)', 'fixed_amount', 'number', $valFixed, 'e.g. 200 per study (Radiology)', false, 'min="0" step="1"') .
    '</div>' .
    textarea_field('Notes', 'notes', $valNotes, 'Optional agreement notes', 2, true) .
    '<label class="flex items-center gap-2 text-sm text-slate-700">' .
    '<input type="checkbox" name="is_active" value="1" class="rounded border-slate-300"' . ($valActive ? ' checked' : '') . '> Active' .
    '</label>' .
    '<div class="flex flex-wrap gap-2">' .
    btn_submit($editing ? 'Update commission' : 'Save commission') .
    ($editing ? btn_secondary('/portals/doctors-share.php?tab=configure', 'Cancel') : '') .
    '</div></form>'
);
$content .= '</div>';

$content .= '<div id="ds-panel-configure" class="no-print mt-2' . $hideCfg . '">';
$content .= card(
    panel_head('Configured commission rates (' . count($shares) . ')') .
    (count($shareRows) > 0
        ? data_table(['Doctor', 'Department', 'Rate / Share', 'Notes', 'Status', 'Actions'], $shareRows)
        : '<p class="p-4 text-sm text-slate-500">No doctor rates configured yet.</p>'),
    'overflow-hidden'
);
$content .= '</div>';

$content .= <<<HTML
<script>
function switchDoctorShareTab(tab) {
    ['statement', 'add', 'configure'].forEach(t => {
        const panel = document.getElementById('ds-panel-' + t);
        if (panel) panel.classList.toggle('hidden', t !== tab);
    });
    document.querySelectorAll('.ds-tab-btn').forEach(btn => {
        const active = btn.getAttribute('data-ds-tab') === tab;
        btn.classList.toggle('bg-slate-900', active);
        btn.classList.toggle('text-white', active);
        btn.classList.toggle('shadow-xs', active);
        btn.classList.toggle('text-slate-600', !active);
        btn.classList.toggle('hover:bg-slate-100', !active);
    });
}
</script>
HTML;

render_page("Doctor's Share", 'main-lab', 'doctors-share', $content);
