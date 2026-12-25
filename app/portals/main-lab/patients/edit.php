<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../../../includes/layout.php';
require_once __DIR__ . '/../../../includes/components.php';

$message = '';
$orgId = current_user()['organization_id'] ?? 'ORG-001';
$patientId = trim((string)($_GET['id'] ?? $_GET['patient_no'] ?? $_POST['id'] ?? ''));
$patient = $patientId !== '' ? patient_repo()->findById($patientId, $orgId) : null;
$patientKey = $patient ? (trim((string)($patient['patient_no'] ?? '')) !== '' ? (string)$patient['patient_no'] : (string)$patient['id']) : '';
$lockedBillLabNos = $patient ? patient_repo()->getLockedBillLabNos($patientKey, $orgId) : [];
$hasLockedBill = !empty($lockedBillLabNos);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $patient) {
    $existingTitle = trim((string)($patient['title'] ?? ''));
    $existingFullName = trim((string)($patient['full_name'] ?? $patient['name'] ?? ''));
    $fullName = $hasLockedBill ? $existingFullName : trim((string)($_POST['full_name'] ?? ''));
    $submittedTitle = trim((string)($_POST['title'] ?? $existingTitle));
    $submittedName = trim((string)($_POST['full_name'] ?? $existingFullName));

    if ($hasLockedBill && ($submittedName !== $existingFullName || $submittedTitle !== $existingTitle)) {
        $message = flash_error('Bill Lock: Patient name/title cannot be changed while bill(s) ' . e(implode(', ', $lockedBillLabNos)) . ' are locked. Unlock the bill from an Admin ID first.');
    } elseif ($fullName === '') {
        $message = flash_error('Patient full name is required.');
    } else {
        $doctor = trim((string)($_POST['doctor'] ?? ''));
        if ($doctor !== '') {
            record_doctor_name($doctor, $orgId);
        }
        $updatePayload = [
            'relation_of' => trim((string)($_POST['relation_of'] ?? '')),
            'phone' => (string)($_POST['phone'] ?? ''),
            'age' => (int)($_POST['age'] ?? 0),
            'gender' => (string)($_POST['gender'] ?? 'Male'),
            'cnic' => (string)($_POST['cnic'] ?? ''),
            'blood_group' => (string)($_POST['blood_group'] ?? ''),
            'email' => (string)($_POST['email'] ?? ''),
            'dob' => !empty($_POST['dob']) ? (string)$_POST['dob'] : null,
            'doctor' => $doctor,
            'referring_doctor' => $doctor,
            'address' => (string)($_POST['address'] ?? ''),
            'city' => (string)($_POST['city'] ?? ''),
            'notes' => (string)($_POST['notes'] ?? ''),
        ];
        if (!$hasLockedBill) {
            $updatePayload['title'] = $submittedTitle;
            $updatePayload['full_name'] = $fullName;
        }
        $ok = patient_repo()->update($patientKey, $updatePayload, $orgId);

        if ($ok) {
            $patient = patient_repo()->findById($patientKey, $orgId);
            $message = flash_success($hasLockedBill
                ? 'Patient details updated (name remained locked due to Bill Lock on ' . e(implode(', ', $lockedBillLabNos)) . ').'
                : 'Patient details and referring doctor updated successfully! Any associated reports and bills have been updated.');
        } else {
            $message = flash_error('Failed to update patient details.');
        }
    }
}

if (!$patient) {
    $content = page_header('Edit Patient', 'Patient record not found.');
    $content .= card('<div class="p-6 text-slate-600"><p class="mb-4">No patient was found for the requested ID.</p>' . btn_secondary('/portals/patients/records.php', 'Back to Patient Records') . '</div>');
    render_page('Edit Patient', 'main-lab', 'records', $content);
    exit;
}

$titles = [
    'Mr' => 'Mr', 'Mrs' => 'Mrs', 'Ms' => 'Ms', 'Miss' => 'Miss',
    'Dr' => 'Dr', 'Baby' => 'Baby', 'Master' => 'Master',
];

$blood = [
    '' => '— Select —', 'A+' => 'A+', 'A-' => 'A-', 'B+' => 'B+', 'B-' => 'B-',
    'AB+' => 'AB+', 'AB-' => 'AB-', 'O+' => 'O+', 'O-' => 'O-', 'Unknown' => 'Unknown',
];

$docVal = (string)($patient['referring_doctor'] ?? $patient['emergency_name'] ?? '');
$mrNo = (string)($patient['patient_no'] ?? $patient['id']);
$patIdStr = (string)$patient['id'];

$billLockNotice = '';
$titleFieldHtml = title_input_field('Title', 'title', $patient['title'] ?? '');
$nameFieldHtml = form_field('Full name', 'full_name', 'text', $patient['full_name'] ?? $patient['name'] ?? '', 'Legal / CNIC name');
if ($hasLockedBill) {
    $lockedListSafe = e(implode(', ', $lockedBillLabNos));
    $billLockNotice = '<div class="mx-4 mt-4 sm:mx-6 p-3.5 bg-rose-50 border border-rose-300 rounded-2xl text-xs text-rose-900 font-semibold flex items-center gap-2.5">'
        . '<i class="fa-solid fa-lock text-rose-600 text-sm"></i>'
        . '<span><strong>Bill Lock Active (' . $lockedListSafe . '):</strong> Patient Title and Full Name cannot be changed while a bill is locked. An Admin must unlock the bill first to rename this patient.</span>'
        . '</div>';
    $titleFieldHtml = form_field('Title (Bill Locked)', 'title_locked_display', 'text', $patient['title'] ?? '', '', true, 'readonly disabled style="background:#f1f5f9;cursor:not-allowed;"')
        . '<input type="hidden" name="title" value="' . e((string)($patient['title'] ?? '')) . '">';
    $nameFieldHtml = form_field('Full name (Bill Locked)', 'full_name_locked_display', 'text', $patient['full_name'] ?? $patient['name'] ?? '', '', false, 'readonly disabled style="background:#f1f5f9;cursor:not-allowed;"')
        . '<input type="hidden" name="full_name" value="' . e((string)($patient['full_name'] ?? $patient['name'] ?? '')) . '">';
}

$form = '<form method="post">' .
    '<input type="hidden" name="id" value="' . e($patientKey) . '">' .
    card(
        panel_head('Edit patient details', 'MR No: ' . $mrNo) .
        $billLockNotice .
        '<p class="form-section-note">Update patient demographic info or referring doctor. Changes to doctor will automatically sync to this patient’s unlocked lab reports.</p>' .
        '<div class="grid gap-4 p-4 sm:grid-cols-2 lg:grid-cols-3 sm:p-6">' .
        form_field('MR Number', 'patient_no_display', 'text', $mrNo, '', true, 'readonly disabled style="background:#f1f5f9;cursor:not-allowed;"') .
        $titleFieldHtml .
        $nameFieldHtml .
        form_field('Father / Husband Name', 'relation_of', 'text', $patient['relation_of'] ?? '', 'F/H name', true) .
        form_field('Mobile (primary)', 'phone', 'tel', $patient['phone'] ?? '', '03xx-xxxxxxx') .
        form_field('Age', 'age', 'number', (string)($patient['age'] ?? ''), 'Years', true) .
        select_field('Gender', 'gender', ['Male' => 'Male', 'Female' => 'Female', 'Other' => 'Other'], $patient['gender'] ?? 'Male') .
        form_field('Date of birth', 'dob', 'date', $patient['dob'] ?? '', '', true) .
        form_field('CNIC / B-Form / Passport', 'cnic', 'text', $patient['cnic'] ?? '', 'xxxxx-xxxxxxx-x', true) .
        select_field('Blood group', 'blood_group', $blood, $patient['blood_group'] ?? '', true) .
        form_field('Email', 'email', 'email', $patient['email'] ?? '', '', true) .
        form_field("Doctor's Name / Referring Doctor", 'doctor', 'text', $docVal, 'e.g. Dr. Fatima Noor / Walk-in / Self', true) .
        '<div class="sm:col-span-2 lg:col-span-3">' .
        form_field('Address', 'address', 'text', $patient['address'] ?? '', 'House, street, area, city', true) .
        '</div>' .
        select_field('City', 'city', [
            'Faisalabad' => 'Faisalabad',
            'Islamabad' => 'Islamabad',
            'Karachi' => 'Karachi',
            'Lahore' => 'Lahore',
            'Other' => 'Other',
        ], $patient['city'] ?? 'Faisalabad', true) .
        '<div class="sm:col-span-2 lg:col-span-3">' .
        textarea_field('Internal notes', 'notes', $patient['internal_notes'] ?? $patient['notes'] ?? '', 'Staff only', 3, true) .
        '</div>' .
        '</div>' .
        '<div class="sticky-actions">' .
        btn_submit('Save Changes', '', 'fa-solid fa-check') .
        btn_secondary('/portals/patients/history.php?id=' . urlencode($mrNo), 'View History', 'fa-solid fa-clock-rotate-left') .
        btn_secondary('/portals/patients/records.php', 'Back to Records', 'fa-solid fa-arrow-left') .
        '</div>'
    ) . '</form>';

$content = page_header('Edit Patient', 'Update patient profile and referring doctor for ' . ($patient['full_name'] ?? $patient['name'] ?? $mrNo));
$content .= $message . $form;

render_page('Edit Patient', 'main-lab', 'records', $content);
