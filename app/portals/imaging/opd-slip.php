<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/components.php';
require_once __DIR__ . '/../../includes/documents.php';

$orgId = current_user()['organization_id'] ?? 'ORG-001';
$message = '';

$settings = branding_settings($orgId);
$patients = patient_repo()->getAll($orgId, 50);

$slipNo = 'OPD-' . date('ymd') . '-' . rand(100, 999);
$dateStr = date('d-M-Y h:i A');

try {
    $pdo = \App\Database\Database::getInstance()->getPdo();
    if ($pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS opd_slips (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            organization_id VARCHAR(64) NOT NULL,
            slip_no VARCHAR(64) NOT NULL,
            token_no INT NOT NULL,
            slip_date DATE NOT NULL,
            doctor_name VARCHAR(255) NOT NULL,
            patient_id INT NULL,
            patient_name VARCHAR(255) NOT NULL,
            mr_no VARCHAR(64) NULL,
            age VARCHAR(32) NULL,
            gender VARCHAR(32) NULL,
            phone VARCHAR(64) NULL,
            department VARCHAR(128) NULL,
            fee DECIMAL(12,2) DEFAULT 0,
            discount DECIMAL(12,2) DEFAULT 0,
            net_fee DECIMAL(12,2) DEFAULT 0,
            pay_mode VARCHAR(32) DEFAULT 'Cash',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_opd_org_doc_date (organization_id, doctor_name, slip_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $opdCols = array_column($pdo->query("SHOW COLUMNS FROM opd_slips")->fetchAll(\PDO::FETCH_ASSOC), 'Field');
        if (!in_array('patient_id', $opdCols, true)) {
            $pdo->exec("ALTER TABLE opd_slips ADD COLUMN patient_id INT NULL AFTER doctor_name");
        }
    }
} catch (\Throwable $ignored) {}

// Handle form submission / generation
$printedSlip = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate_opd') {
    $patientName = trim((string)($_POST['patient_name'] ?? 'Walk-in Patient'));
    $patientAge = trim((string)($_POST['age'] ?? ''));
    $patientGender = trim((string)($_POST['gender'] ?? 'Male'));
    $patientPhone = trim((string)($_POST['phone'] ?? ''));
    $patientMr = trim((string)($_POST['mr_no'] ?? ''));

    $docSelect = trim((string)($_POST['doctor_id'] ?? ''));
    $customDoc = trim((string)($_POST['custom_doctor'] ?? ''));
    if ($customDoc !== '') {
        $doctorName = $customDoc;
    } elseif ($docSelect !== '') {
        $resolved = resolve_doctor_name($docSelect);
        $doctorName = ($resolved !== '' && $resolved !== 'Walk-in / Self') ? $resolved : $docSelect;
    } else {
        $doctorName = 'Walk-in / Self';
    }
    if ($doctorName !== '' && $doctorName !== 'Walk-in / Self') {
        record_doctor_name($doctorName, $orgId);
    }

    // Link OPD visit to patient's MR record in patients table (or register walk-in)
    $linkedPatientId = null;
    if ($patientMr !== '') {
        $matchedPat = patient_repo()->findById($patientMr, $orgId);
        if ($matchedPat) {
            $linkedPatientId = (int)$matchedPat['id'];
            $patientMr = (string)($matchedPat['patient_no'] ?? $patientMr);
        }
    }
    if ($linkedPatientId === null) {
        $newPat = patient_repo()->create([
            'patient_no' => preg_match('/^\d+$/', $patientMr) ? $patientMr : '',
            'full_name' => $patientName,
            'phone' => $patientPhone,
            'age' => (int)($patientAge ?: 0),
            'gender' => $patientGender,
            'referring_doctor' => $doctorName,
            'branch' => 'OPD-01',
            'created_by' => current_user()['id'] ?? null,
            'organization_id' => $orgId,
        ]);
        if (!empty($newPat['success'])) {
            $linkedPatientId = (int)($newPat['id'] ?? 0) ?: null;
            $patientMr = (string)($newPat['patient_no'] ?? $patientMr);
        } elseif ($patientMr === '') {
            $patientMr = patient_repo()->getNextMrNumber($orgId);
        }
    }

    $dept = trim((string)($_POST['department'] ?? 'General OPD'));
    $fee = (float)($_POST['fee'] ?? 1000);
    $discount = (float)($_POST['discount'] ?? 0);
    $netFee = max(0, $fee - $discount);
    $payMode = trim((string)($_POST['pay_mode'] ?? 'Cash'));

    $bp = trim((string)($_POST['vital_bp'] ?? ''));
    $pulse = trim((string)($_POST['vital_pulse'] ?? ''));
    $temp = trim((string)($_POST['vital_temp'] ?? ''));
    $weight = trim((string)($_POST['vital_weight'] ?? ''));
    $complaints = trim((string)($_POST['complaints'] ?? ''));

    // Daily resetting sequential token per doctor within organization
    $todayDate = date('Y-m-d');
    $tokenNo = 1;
    try {
        $tokRow = db()->fetchOne(
            "SELECT COALESCE(MAX(token_no), 0) AS max_tok FROM opd_slips WHERE organization_id = :org AND LOWER(TRIM(doctor_name)) = LOWER(TRIM(:doc)) AND slip_date = :dt",
            ['org' => $orgId, 'doc' => $doctorName, 'dt' => $todayDate]
        );
        $tokenNo = (int)($tokRow['max_tok'] ?? 0) + 1;
        db()->execute(
            "INSERT INTO opd_slips (organization_id, slip_no, token_no, slip_date, doctor_name, patient_id, patient_name, mr_no, age, gender, phone, department, fee, discount, net_fee, pay_mode)
             VALUES (:org, :slip_no, :token_no, :dt, :doc, :pid, :pname, :mr, :age, :gender, :phone, :dept, :fee, :disc, :net, :pay)",
            [
                'org' => $orgId,
                'slip_no' => $slipNo,
                'token_no' => $tokenNo,
                'dt' => $todayDate,
                'doc' => $doctorName,
                'pid' => $linkedPatientId,
                'pname' => $patientName,
                'mr' => $patientMr,
                'age' => $patientAge,
                'gender' => $patientGender,
                'phone' => $patientPhone,
                'dept' => $dept,
                'fee' => $fee,
                'disc' => $discount,
                'net' => $netFee,
                'pay' => $payMode,
            ]
        );
    } catch (\Throwable $ignored) {}

    $printedSlip = [
        'slip_no' => $slipNo,
        'token_no' => $tokenNo,
        'date' => $dateStr,
        'patient_name' => $patientName,
        'mr_no' => $patientMr,
        'age' => $patientAge,
        'gender' => $patientGender,
        'phone' => $patientPhone,
        'doctor' => $doctorName,
        'dept' => $dept,
        'fee' => $fee,
        'discount' => $discount,
        'net' => $netFee,
        'pay_mode' => $payMode,
        'bp' => $bp,
        'pulse' => $pulse,
        'temp' => $temp,
        'weight' => $weight,
        'complaints' => $complaints,
    ];

    audit_log('GENERATE_OPD_SLIP', 'opd', $slipNo, "Generated OPD Slip for {$patientName} with {$doctorName} (Rs. {$netFee})");
}

// Doctor dropdown options (strictly from this organization's central doctors table)
$docOptsHtml = '<option value="">— Select Doctor (or type below) —</option>';
try {
    foreach (doctor_repo()->getAll($orgId, true) as $d) {
        $dn = trim((string)($d['name'] ?? ''));
        if ($dn === '') {
            continue;
        }
        $spec = trim((string)($d['specialty'] ?? ''));
        $label = $spec !== '' ? "{$dn} ({$spec})" : $dn;
        $docOptsHtml .= '<option value="' . e($dn) . '">' . e($label) . '</option>';
    }
} catch (\Throwable $ignored) {}

// Existing patient dropdown options (optional auto-fill)
$patientOptsHtml = '<option value="">— Walk-in / Type Manually —</option>';
foreach ($patients as $pt) {
    $ptName = format_patient_name((string)($pt['title'] ?? ''), (string)($pt['full_name'] ?? ''));
    $ptMr = (string)($pt['patient_no'] ?? $pt['id'] ?? '');
    $ptAge = (string)($pt['age'] ?? '');
    $ptGender = (string)($pt['gender'] ?? 'Male');
    $ptPhone = (string)($pt['phone'] ?? '');
    $patientOptsHtml .= '<option value="' . e($ptMr) . '"'
        . ' data-name="' . e($ptName) . '"'
        . ' data-mr="' . e($ptMr) . '"'
        . ' data-age="' . e($ptAge) . '"'
        . ' data-gender="' . e($ptGender) . '"'
        . ' data-phone="' . e($ptPhone) . '">'
        . e($ptMr . ' — ' . $ptName . ($ptPhone !== '' ? ' (' . $ptPhone . ')' : ''))
        . '</option>';
}

$printBoxHtml = '';
if ($printedSlip !== null) {
    $printHeader = render_standard_fixed_header($settings);
    $printFooter = render_branded_footer($settings, false);

    $printBoxHtml = <<<HTML
    <div class="mb-6 p-4 bg-emerald-50 border border-emerald-200 rounded-2xl flex items-center justify-between no-print">
        <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-xl bg-emerald-600 text-white flex items-center justify-center text-lg"><i class="fa-solid fa-check"></i></span>
            <div>
                <strong class="text-emerald-900 block text-sm">OPD Consultation Slip Generated (#{$printedSlip['slip_no']} &middot; Token #{$printedSlip['token_no']})</strong>
                <span class="text-xs text-emerald-700">Patient: {$printedSlip['patient_name']} (MR: {$printedSlip['mr_no']}) &middot; Doctor: {$printedSlip['doctor']} &middot; Fee: Rs. {$printedSlip['net']}</span>
            </div>
        </div>
        <button onclick="window.print()" class="btn btn-primary px-4 py-2 text-xs font-bold shadow-md flex items-center gap-2">
            <i class="fa-solid fa-print"></i> Print OPD Slip (A4 / Thermal)
        </button>
    </div>

    <div class="bg-white rounded-2xl shadow-xl border border-slate-200 mx-auto mb-8 print-area opd-slip-print print-container font-sans text-slate-800 print:shadow-none print:border-none" style="width: 210mm; max-width: 100%; min-height: 268mm; padding: 8mm 12mm; display: flex; flex-direction: column; justify-content: space-between; box-sizing: border-box;">
        <div>
            <!-- Standard Fixed Letterhead Header -->
            {$printHeader}

            <!-- Compact Slip Header Ribbon -->
            <div class="border-y-2 border-slate-900 py-1.5 my-1.5 flex items-center justify-between text-xs">
                <div class="flex items-center gap-2">
                    <span class="text-[11px] font-black uppercase tracking-wider bg-slate-900 text-white px-2 py-0.5 rounded">OPD TOKEN # {$printedSlip['token_no']}</span>
                    <span class="text-[11px] font-bold text-slate-600">Slip: <strong class="font-mono text-slate-900">{$printedSlip['slip_no']}</strong></span>
                </div>
                <div class="text-[11px] font-semibold text-slate-600">
                    Date: <span class="font-mono text-slate-900">{$printedSlip['date']}</span>
                </div>
            </div>

            <!-- Compact Patient & Consultant Meta Grid -->
            <div class="grid grid-cols-2 gap-3 bg-slate-50 p-2.5 rounded-lg border border-slate-200 text-xs leading-snug">
                <div>
                    <p><span class="text-slate-500 font-bold uppercase text-[10px]">Patient:</span> <strong class="text-slate-900 text-sm">{$printedSlip['patient_name']}</strong></p>
                    <p class="mt-0.5"><span class="text-slate-500 font-bold uppercase text-[10px]">MR No:</span> <span class="font-mono font-bold text-slate-800">{$printedSlip['mr_no']}</span> &middot; <span class="text-slate-500 font-bold uppercase text-[10px]">Age/Sex:</span> <span class="font-bold">{$printedSlip['age']} / {$printedSlip['gender']}</span> &middot; <span class="font-mono">{$printedSlip['phone']}</span></p>
                </div>
                <div class="text-right">
                    <p><span class="text-slate-500 font-bold uppercase text-[10px]">Consultant:</span> <strong class="text-teal-900 text-sm">{$printedSlip['doctor']}</strong></p>
                    <p class="mt-0.5"><span class="font-bold text-slate-700">{$printedSlip['dept']}</span> &middot; <span class="font-bold text-emerald-800">Fee: Rs. {$printedSlip['net']} ({$printedSlip['pay_mode']})</span></p>
                </div>
            </div>

            <!-- Compact Patient Vitals Bar -->
            <div class="grid grid-cols-4 gap-2 my-1.5 py-1.5 px-2 bg-blue-50/50 rounded-lg border border-blue-100 text-center text-[11px]">
                <div><span class="text-[9px] text-blue-600 font-bold uppercase">BP:</span> <strong class="text-slate-800">{$printedSlip['bp']}</strong></div>
                <div><span class="text-[9px] text-blue-600 font-bold uppercase">Pulse:</span> <strong class="text-slate-800">{$printedSlip['pulse']}</strong></div>
                <div><span class="text-[9px] text-blue-600 font-bold uppercase">Temp:</span> <strong class="text-slate-800">{$printedSlip['temp']}</strong></div>
                <div><span class="text-[9px] text-blue-600 font-bold uppercase">Weight:</span> <strong class="text-slate-800">{$printedSlip['weight']}</strong></div>
            </div>

            <!-- Doctor Clinical Notes & Full A4 Rx Pad -->
            <div class="border-t border-slate-300 pt-2 mt-2">
                <div class="flex items-center justify-between text-xs font-bold text-slate-400 mb-2 border-b border-dashed border-slate-200 pb-1">
                    <span><i class="fa-solid fa-stethoscope text-teal-600 mr-1"></i> CLINICAL ASSESSMENT / DIAGNOSIS</span>
                    <span class="text-2xl font-serif font-black text-slate-900">℞</span>
                </div>
                <div class="text-xs text-slate-700 italic">
                    {$printedSlip['complaints']}
                </div>
            </div>
        </div>

        <div>
            <!-- Doctor Signature Block -->
            <div class="flex justify-end items-end pb-3 text-xs">
                <div class="text-center w-56 border-t border-slate-400 pt-1">
                    <strong class="block text-slate-800">{$printedSlip['doctor']}</strong>
                    <span class="text-[10px] text-slate-500">Consultant Physician Signature</span>
                </div>
            </div>

            <!-- Letterhead Footer -->
            {$printFooter}
        </div>
    </div>
HTML;
}

$content = <<<HTML
<div class="space-y-6">
    {$printBoxHtml}

    <div class="bg-white rounded-3xl border border-slate-200/90 shadow-card p-6 no-print">
        <div class="flex items-center gap-3 border-b border-slate-100 pb-4 mb-6">
            <span class="w-10 h-10 rounded-2xl bg-teal-100 text-teal-700 flex items-center justify-center text-lg font-bold">
                <i class="fa-solid fa-user-doctor"></i>
            </span>
            <div>
                <h2 class="text-lg font-black text-slate-900 tracking-tight">Generate Doctor OPD Consultation Slip</h2>
                <p class="text-xs text-slate-500">Create official patient checkup slip, doctor selection, vitals, and prescription token</p>
            </div>
        </div>

        <form method="post" class="space-y-6">
            <input type="hidden" name="action" value="generate_opd">

            <!-- Section 1: Patient Details -->
            <div>
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 mb-3">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-400"><i class="fa-solid fa-user mr-1 text-teal-600"></i> Patient Demographics</h3>
                    <div class="sm:w-72">
                        <select id="opd_existing_patient" onchange="fillOpdPatient(this)" class="field text-xs font-semibold">
                            {$patientOptsHtml}
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div>
                        <label class="field-label" for="patient_name">Patient Full Name *</label>
                        <input type="text" id="patient_name" name="patient_name" required class="field text-xs font-bold" placeholder="e.g. Muhammad Bilal">
                    </div>
                    <div>
                        <label class="field-label" for="mr_no">MR / Card No</label>
                        <input type="text" id="mr_no" name="mr_no" class="field text-xs font-mono" placeholder="MR-29381">
                    </div>
                    <div>
                        <label class="field-label" for="age">Age</label>
                        <input type="number" id="age" name="age" class="field text-xs" placeholder="35">
                    </div>
                    <div>
                        <label class="field-label" for="gender">Gender</label>
                        <select id="gender" name="gender" class="field text-xs font-semibold">
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>
                <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="field-label" for="phone">Contact Phone / WhatsApp</label>
                        <input type="text" id="phone" name="phone" class="field text-xs" placeholder="+92 300 1234567">
                    </div>
                    <div>
                        <label class="field-label" for="complaints">Chief Complaints / Presenting Symptoms</label>
                        <input type="text" id="complaints" name="complaints" class="field text-xs" placeholder="e.g. Chest discomfort, palpitations, fever for 3 days">
                    </div>
                </div>
            </div>

            <!-- Section 2: Consultant Doctor & Department -->
            <div class="border-t border-slate-100 pt-5">
                <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-400 mb-3"><i class="fa-solid fa-user-doctor mr-1 text-indigo-600"></i> Consultant Doctor &amp; Specialty</h3>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label class="field-label" for="doctor_id">Select Doctor *</label>
                        <select id="doctor_id" name="doctor_id" class="field text-xs font-bold">
                            {$docOptsHtml}
                        </select>
                    </div>
                    <div>
                        <label class="field-label" for="custom_doctor">Or Type New / Visiting Doctor</label>
                        <input type="text" id="custom_doctor" name="custom_doctor" class="field text-xs" placeholder="Dr. First Last, Specialist">
                    </div>
                    <div>
                        <label class="field-label" for="department">Clinic Room / Specialty</label>
                        <select id="department" name="department" class="field text-xs">
                            <option value="General OPD">General OPD / Physician</option>
                            <option value="Medicine">Medicine / Internal Medicine</option>
                            <option value="Pediatrics">Pediatrics (Child Specialist)</option>
                            <option value="Gynecology & Obstetrics">Gynecology &amp; Obstetrics</option>
                            <option value="General Surgery">General Surgery</option>
                            <option value="Orthopedics">Orthopedics</option>
                            <option value="Cardiology">Cardiology (ECG / Echo)</option>
                            <option value="ENT">ENT (Ear, Nose &amp; Throat)</option>
                            <option value="Dermatology">Dermatology (Skin)</option>
                            <option value="Ophthalmology (Eye)">Ophthalmology (Eye)</option>
                            <option value="Urology">Urology</option>
                            <option value="Neurology">Neurology</option>
                            <option value="Pulmonology">Pulmonology (Chest)</option>
                            <option value="Psychiatry">Psychiatry</option>
                            <option value="Dental">Dental</option>
                            <option value="Radiology & Ultrasound">Radiology &amp; Ultrasound</option>
                            <option value="Emergency / OPD">Emergency / OPD</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Section 3: Vitals & Fees -->
            <div class="border-t border-slate-100 pt-5">
                <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-400 mb-3"><i class="fa-solid fa-heart-pulse mr-1 text-rose-600"></i> Patient Clinical Vitals &amp; Billing</h3>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-4">
                    <div>
                        <label class="field-label" for="vital_bp">Blood Pressure (BP)</label>
                        <input type="text" id="vital_bp" name="vital_bp" class="field text-xs font-mono" placeholder="120/80 mmHg">
                    </div>
                    <div>
                        <label class="field-label" for="vital_pulse">Pulse Rate (bpm)</label>
                        <input type="text" id="vital_pulse" name="vital_pulse" class="field text-xs font-mono" placeholder="78 bpm">
                    </div>
                    <div>
                        <label class="field-label" for="vital_temp">Temperature</label>
                        <input type="text" id="vital_temp" name="vital_temp" class="field text-xs font-mono" placeholder="98.6 °F">
                    </div>
                    <div>
                        <label class="field-label" for="vital_weight">Weight (kg)</label>
                        <input type="text" id="vital_weight" name="vital_weight" class="field text-xs font-mono" placeholder="68 kg">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label class="field-label" for="fee">Consultation Fee (PKR)</label>
                        <input type="number" id="fee" name="fee" value="1000" class="field text-xs font-bold font-mono">
                    </div>
                    <div>
                        <label class="field-label" for="discount">Discount (PKR)</label>
                        <input type="number" id="discount" name="discount" value="0" class="field text-xs font-mono">
                    </div>
                    <div>
                        <label class="field-label" for="pay_mode">Payment Mode</label>
                        <select id="pay_mode" name="pay_mode" class="field text-xs font-semibold">
                            <option value="Cash">Cash</option>
                            <option value="JazzCash / EasyPaisa">JazzCash / EasyPaisa</option>
                            <option value="Bank / Card">Bank / Credit Card</option>
                            <option value="Complimentary / Free">Complimentary / Free</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100 flex items-center justify-end gap-3">
                <button type="submit" class="btn btn-primary px-6 py-2.5 text-xs font-extrabold shadow-md flex items-center gap-2">
                    <i class="fa-solid fa-file-invoice"></i> Generate &amp; Print OPD Slip
                </button>
            </div>
        </form>
    </div>
</div>
<script>
function fillOpdPatient(sel) {
    const opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) return;
    document.getElementById('patient_name').value = opt.getAttribute('data-name') || '';
    document.getElementById('mr_no').value = opt.getAttribute('data-mr') || '';
    document.getElementById('age').value = opt.getAttribute('data-age') || '';
    const g = opt.getAttribute('data-gender') || 'Male';
    const gSel = document.getElementById('gender');
    if (gSel) gSel.value = g;
    const ph = document.getElementById('phone');
    if (ph) ph.value = opt.getAttribute('data-phone') || '';
}
</script>
HTML;

render_page('Doctor OPD Slip', 'imaging', 'opd-slip', $content);
