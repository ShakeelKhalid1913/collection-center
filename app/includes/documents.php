<?php

declare(strict_types=1);

/**
 * Shared helpers for printable receipts & lab reports (header/footer branding).
 * Report layout: brand → compact patient grid → department title → results.
 */

/**
 * Compact stacked label/value cell for the report patient header.
 * When $optional is true, empty / dash values are omitted to save space.
 * Pass raw (unescaped) values — this helper escapes for output.
 */
function report_meta_cell(string $label, string $value, bool $strong = false, bool $optional = false): string
{
    $trimmed = trim($value);
    if ($optional && ($trimmed === '' || $trimmed === '—')) {
        return '';
    }
    $display = $trimmed !== '' ? e($trimmed) : '—';
    $valClass = 'lab-report__val';
    if ($strong) {
        $valClass .= ' lab-report__val--strong';
    }
    if (strcasecmp($label, 'Patient Name') === 0) {
        $valClass .= ' lab-report__val--patient';
    }
    return '<div class="lab-report__cell">'
        . '<span class="lab-report__lbl">' . e($label) . '</span>'
        . '<span class="' . $valClass . '">' . $display . '</span>'
        . '</div>';
}

/**
 * Shared patient header grid — same markup/CSS for lab report and patient bill.
 *
 * @param 'report'|'bill' $context Reserved; header fields stay identical on both documents.
 */
/**
 * Resolve the staff member who originally created/booked a lab entry.
 * Never falls back to the currently viewing user.
 */
function resolve_entry_creator_name(?array $entry): string
{
    if (!$entry) {
        return '—';
    }

    $raw = trim((string)($entry['created_by'] ?? ''));
    if ($raw !== '') {
        // If a user ID was stored instead of display name, resolve it from users table
        try {
            $u = db()->fetchOne("SELECT name, email FROM users WHERE id = :id LIMIT 1", ['id' => $raw]);
            if ($u) {
                $uName = trim((string)($u['name'] ?? $u['email'] ?? ''));
                if ($uName !== '') {
                    return $uName;
                }
            }
        } catch (\Throwable $ignored) {}
        return $raw;
    }

    // Fallback for older records created before created_by was populated: check audit_logs
    $labNo = trim((string)($entry['lab_no'] ?? ''));
    $orgId = trim((string)($entry['organization_id'] ?? ''));
    if ($labNo !== '') {
        try {
            $sql = "SELECT user_name, user_id FROM audit_logs
                    WHERE entity_type = 'lab_entries' AND entity_id = :lab_no
                      AND action IN ('CREATE_ENTRY', 'PROCESS_PAYMENT')";
            $params = ['lab_no' => $labNo];
            if ($orgId !== '') {
                $sql .= " AND organization_id = :org";
                $params['org'] = $orgId;
            }
            $sql .= " ORDER BY CASE WHEN action = 'CREATE_ENTRY' THEN 0 ELSE 1 END, created_at ASC LIMIT 1";
            $log = db()->fetchOne($sql, $params);
            if ($log) {
                $logName = trim((string)($log['user_name'] ?? ''));
                if ($logName !== '' && strcasecmp($logName, 'System') !== 0) {
                    return $logName;
                }
                $logUid = trim((string)($log['user_id'] ?? ''));
                if ($logUid !== '') {
                    $u = db()->fetchOne("SELECT name, email FROM users WHERE id = :id LIMIT 1", ['id' => $logUid]);
                    if ($u && !empty($u['name'])) {
                        return trim((string)$u['name']);
                    }
                }
            }
        } catch (\Throwable $ignored) {}
    }

    return '—';
}

function build_patient_document_meta(array $patient, ?array $entry, string $context = 'report'): string
{
    $isBillContext = ($context === 'bill');
    $mrNo = (string)($patient['id'] ?? ($entry['patient_id'] ?? '—'));
    $pname = (string)($patient['name'] ?? ($entry['patient_name'] ?? '—'));
    $fhName = trim((string)($patient['relation_of'] ?? ''));
    $age = (string)($patient['age'] ?? '—');
    $gender = (string)($patient['gender'] ?? '—');
    $ageGender = trim(
        ($age !== '—' && $age !== '' ? $age . ' years' : '—')
        . ($gender !== '—' && $gender !== '' ? ' / ' . $gender : ''),
        ' /'
    );
    $phoneP = ($patient['phone'] ?? '') !== '' ? (string)$patient['phone'] : '—';
    $patientAddress = ($patient['address'] ?? '') !== '' ? (string)$patient['address'] : '—';
    $cnic = trim((string)($patient['cnic'] ?? ''));

    $labNo = (string)($entry['lab_no'] ?? '');
    $labNoDisplay = $labNo !== '' ? $labNo : '—';
    $registeredAt = trim((string)($entry['branch'] ?? ''));
    $regIso = $entry['created_at'] ?? null;
    $recIso = $entry['received_at'] ?? $entry['transit_updated_at'] ?? $entry['created_at'] ?? null;
    $repIso = $entry['reported_at'] ?? $entry['updated_at'] ?? null;

    $regTs = $regIso ? strtotime((string)$regIso) : time();
    $recTs = $recIso ? strtotime((string)$recIso) : $regTs;
    $repTs = $repIso ? strtotime((string)$repIso) : time();
    if ($recTs >= $repTs) {
        $recTs = $repTs - 600;
    }

    $receivedOn = date('d-M-Y g:i A', $recTs);
    $registeredOn = format_datetime_report($regIso);
    $reportedOn = date('d-M-Y g:i A', $repTs);

    $patientDoctor = trim((string)($patient['referring_doctor'] ?? ''));
    if ($patientDoctor === '' || preg_match('/^walk[- ]*in|^self$/i', $patientDoctor)) {
        if (!empty($patient['emergency_name']) && !preg_match('/^walk[- ]*in|^self$/i', (string)$patient['emergency_name'])) {
            $patientDoctor = trim((string)$patient['emergency_name']);
        }
    }

    $entryDoctor = trim((string)($entry['doctor'] ?? ''));

    if ($entryDoctor !== '' && !preg_match('/^walk[- ]*in|^self$/i', $entryDoctor)) {
        $doctorRaw = $entryDoctor;
    } elseif ($patientDoctor !== '' && !preg_match('/^walk[- ]*in|^self$/i', $patientDoctor)) {
        $doctorRaw = $patientDoctor;
    } else {
        $doctorRaw = $entryDoctor !== '' ? $entryDoctor : ($patientDoctor !== '' ? $patientDoctor : 'Walk-in / Self');
    }

    // Client order: Age up (was under MR), MR where Phone was, Phone under Age.
    // Route / Priority removed from printed report.
    $metaCells = report_meta_cell('Patient Name', $pname, true)
        . report_meta_cell('Age / Gender', $ageGender)
        . report_meta_cell('Father / Husband Name', $fhName !== '' ? $fhName : '—')
        . report_meta_cell('MR No', $mrNo, true)
        . report_meta_cell('Doctor Name', $doctorRaw, true)
        . report_meta_cell('Phone', $phoneP)
        . report_meta_cell('Address', $patientAddress)
        . report_meta_cell('Case No', $labNoDisplay)
        . report_meta_cell('Registered at', $registeredAt !== '' ? $registeredAt : '—')
        . report_meta_cell('Received on', $receivedOn)
        . report_meta_cell('Registered On', $registeredOn)
        . (!$isBillContext
            ? report_meta_cell('Reported On', $reportedOn)
            : report_meta_cell('Prepared By', resolve_entry_creator_name($entry)));

    if ($cnic !== '') {
        $metaCells .= report_meta_cell('CNIC', $cnic, false, true);
    }
    if (!empty($patient['blood_group'])) {
        $metaCells .= report_meta_cell('Blood group', (string)$patient['blood_group'], false, true);
    }
    if (!empty($patient['email'])) {
        $metaCells .= report_meta_cell('Email', (string)$patient['email'], false, true);
    }

    return '<div class="lab-report__meta">' . $metaCells . '</div>';
}

function supported_document_fonts(): array
{
    return [
        'times_bold_italic' => [
            'name' => 'Times New Roman (Bold Italic Clinical)',
            'family' => "'Times New Roman', Times, Georgia, serif",
            'weight' => '700',
            'style' => 'italic',
        ],
        'times' => [
            'name' => 'Times New Roman (Regular)',
            'family' => "'Times New Roman', Times, Georgia, serif",
            'weight' => '400',
            'style' => 'normal',
        ],
        'times_bold' => [
            'name' => 'Times New Roman (Bold)',
            'family' => "'Times New Roman', Times, Georgia, serif",
            'weight' => '700',
            'style' => 'normal',
        ],
        'arial' => [
            'name' => 'Arial / Helvetica (Modern Clean)',
            'family' => "Arial, Helvetica, 'Segoe UI', sans-serif",
            'weight' => '500',
            'style' => 'normal',
        ],
        'arial_bold' => [
            'name' => 'Arial (Bold)',
            'family' => "Arial, Helvetica, 'Segoe UI', sans-serif",
            'weight' => '700',
            'style' => 'normal',
        ],
        'calibri' => [
            'name' => 'Calibri (Clean Office)',
            'family' => "Calibri, Carlito, 'Segoe UI', sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'inter' => [
            'name' => 'Inter / Roboto (Digital Sans-Serif)',
            'family' => "Inter, Roboto, -apple-system, sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'georgia' => [
            'name' => 'Georgia (Elegant Serif)',
            'family' => "Georgia, 'Times New Roman', serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'segoe' => [
            'name' => 'Segoe UI (Standard Windows)',
            'family' => "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'monospace' => [
            'name' => 'Consolas / Monospace (Laboratory Analyzer)',
            'family' => "Consolas, 'Liberation Mono', Courier, monospace",
            'weight' => '600',
            'style' => 'normal',
        ],
        'poppins' => [
            'name' => 'Poppins (Modern Clean Geometric)',
            'family' => "'Poppins', 'Segoe UI', -apple-system, sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'open_sans' => [
            'name' => 'Open Sans (Neutral Highly Readable)',
            'family' => "'Open Sans', Arial, Helvetica, sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'merriweather' => [
            'name' => 'Merriweather (Distinguished Editorial Serif)',
            'family' => "'Merriweather', Georgia, serif",
            'weight' => '700',
            'style' => 'normal',
        ],
        'courier' => [
            'name' => 'Courier Prime (Typewriter Clinical)',
            'family' => "'Courier Prime', 'Courier New', Courier, monospace",
            'weight' => '700',
            'style' => 'normal',
        ],
        'trebuchet' => [
            'name' => 'Trebuchet MS (Clear Diagnostic Sans)',
            'family' => "'Trebuchet MS', 'Lucida Sans Unicode', sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'century_gothic' => [
            'name' => 'Century Gothic (Spacious Geometric)',
            'family' => "'Century Gothic', 'Apple Gothic', sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
        'tahoma' => [
            'name' => 'Tahoma (Compact Technical)',
            'family' => "Tahoma, Verdana, sans-serif",
            'weight' => '600',
            'style' => 'normal',
        ],
    ];
}

function supported_document_font_sizes(): array
{
    return [
        'compact' => [
            'name' => 'Compact (12.5px / High Density)',
            'size' => '12.5px',
            'line_height' => '1.30',
        ],
        'normal' => [
            'name' => 'Normal (13.5px / Clean Standard)',
            'size' => '13.5px',
            'line_height' => '1.34',
        ],
        'base' => [
            'name' => 'Base (14px / Crisp Default)',
            'size' => '14px',
            'line_height' => '1.34',
        ],
        'standard' => [
            'name' => 'Standard (14.5px / Enhanced Readable)',
            'size' => '14.5px',
            'line_height' => '1.36',
        ],
        'medium' => [
            'name' => 'Medium (15px / Enhanced Visibility)',
            'size' => '15px',
            'line_height' => '1.38',
        ],
    ];
}

function branding_settings(?string $orgId = null): array
{
    $orgId = $orgId ?? (current_user()['organization_id'] ?? 'ORG-001');
    $set = setting_repo()->getSettings($orgId);
    $hasImage = !empty($set['has_header_image']) || !empty($set['header_image_mime']);

    $footer = trim((string)($set['footer_text'] ?? ''));
    if (preg_match('/electronically verified|queries call reception/i', $footer)) {
        $footer = 'Get well soon.';
    }

    $billFooter = trim((string)($set['bill_footer_text'] ?? ''));
    if ($billFooter === '' || preg_match('/electronically verified|queries call reception/i', $billFooter)) {
        $billFooter = 'Get well soon.';
    }

    return [
        'organization_id' => $orgId,
        'name' => $set['lab_name'] ?? 'Lab Dash Pro Diagnostics',
        'address' => $set['address'] ?? '',
        'phone' => $set['phone'] ?? '',
        'email' => $set['email'] ?? '',
        'header' => $set['header_text'] ?? '',
        'footer' => $footer,
        'imaging_footer' => trim((string)($set['imaging_footer_text'] ?? '')),
        'imaging_disclaimer' => trim((string)($set['imaging_disclaimer'] ?? '')),
        'logo_text' => $set['logo_text'] ?? 'LDP',
        'bill_header' => $set['bill_header_text'] ?? $set['header_text'] ?? '',
        'bill_footer' => $billFooter,
        'has_header_image' => $hasImage,
        'header_image_url' => $hasImage
            ? '/branding-header.php?org=' . rawurlencode($orgId) . '&v=' . (int)($set['header_image_ver'] ?? 1)
            : '',
        'header_image_position' => \App\Repositories\SettingRepository::normalizeHeaderImagePosition(
            (string)($set['header_image_position'] ?? 'left')
        ),
        'header_layout_json' => (string)($set['header_layout_json'] ?? ''),
        'header_layout' => $set['header_layout'] ?? (!empty($set['header_layout_json']) ? json_decode((string)$set['header_layout_json'], true) : null),
        'has_footer_image' => !empty($set['has_footer_image']) || !empty($set['footer_image_mime']),
        'footer_image_url' => (!empty($set['has_footer_image']) || !empty($set['footer_image_mime']))
            ? '/branding-footer.php?org=' . rawurlencode($orgId) . '&v=' . (int)($set['footer_image_ver'] ?? 1)
            : '',
        'footer_layout_json' => (string)($set['footer_layout_json'] ?? ''),
        'footer_layout' => $set['footer_layout'] ?? (!empty($set['footer_layout_json']) ? json_decode((string)$set['footer_layout_json'], true) : null),
        'report_font' => (string)($set['report_font'] ?? 'times_bold_italic'),
        'bill_font' => (string)($set['bill_font'] ?? 'times_bold_italic'),
        'report_font_size' => (string)($set['report_font_size'] ?? 'normal'),
        'bill_font_size' => (string)($set['bill_font_size'] ?? 'normal'),
        'graph_font' => (string)($set['graph_font'] ?? 'arial'),
        'graph_font_size' => (string)($set['graph_font_size'] ?? 'normal'),
        'report_param_size' => (string)($set['report_param_size'] ?? '15px'),
        'report_param_weight' => (string)($set['report_param_weight'] ?? '700'),
        'show_single_test_headers' => !empty($set['show_single_test_headers']),
        'hide_pending_tests' => !isset($set['hide_pending_tests']) || !empty($set['hide_pending_tests']),
        'hide_report_title_bar' => !empty($set['hide_report_title_bar']),
        'lab_no_prefix' => (string)($set['lab_no_prefix'] ?? 'L-'),
        'next_lab_seq' => isset($set['next_lab_seq']) && $set['next_lab_seq'] !== null ? (int)$set['next_lab_seq'] : null,
    ];
}

/**
 * Process uploaded letterhead PNG/JPEG/WebP from $_FILES['header_image'].
 * @return array{ok: bool, error?: string, saved?: bool, cleared?: bool}
 */
function process_header_image_upload(string $orgId): array
{
    if (!empty($_POST['remove_header_image'])) {
        setting_repo()->clearHeaderImage($orgId);
        return ['ok' => true, 'cleared' => true];
    }

    if (empty($_FILES['header_image']) || !is_array($_FILES['header_image'])) {
        return ['ok' => true, 'saved' => false];
    }

    $file = $_FILES['header_image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'saved' => false];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Header image upload failed. Try again.'];
    }

    $maxBytes = 2 * 1024 * 1024; // 2 MB
    if (($file['size'] ?? 0) > $maxBytes) {
        return ['ok' => false, 'error' => 'Header image must be 2 MB or smaller.'];
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }

    $info = @getimagesize($tmp);
    if ($info === false) {
        return ['ok' => false, 'error' => 'File is not a valid image.'];
    }

    $mime = $info['mime'] ?? '';
    $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Use PNG, JPG, or WebP for the header image.'];
    }

    $binary = file_get_contents($tmp);
    if ($binary === false || $binary === '') {
        return ['ok' => false, 'error' => 'Could not read uploaded image.'];
    }

    // Ensure a settings row exists before storing the blob
    $existing = setting_repo()->getSettings($orgId);
    if ($existing === []) {
        setting_repo()->save(['name' => 'Lab'], $orgId);
    }

    if (!setting_repo()->saveHeaderImage($orgId, $binary, $mime)) {
        return ['ok' => false, 'error' => 'Could not save header image. Re-run /database/setup.php if columns are missing.'];
    }

    return ['ok' => true, 'saved' => true];
}

/**
 * Process uploaded letterhead footer PNG/JPEG/WebP from $_FILES['footer_image'].
 * @return array{ok: bool, error?: string, saved?: bool, cleared?: bool}
 */
function process_footer_image_upload(string $orgId): array
{
    if (!empty($_POST['remove_footer_image'])) {
        setting_repo()->clearFooterImage($orgId);
        return ['ok' => true, 'cleared' => true];
    }

    if (empty($_FILES['footer_image']) || !is_array($_FILES['footer_image'])) {
        return ['ok' => true, 'saved' => false];
    }

    $file = $_FILES['footer_image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'saved' => false];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Footer image upload failed. Try again.'];
    }

    $maxBytes = 2 * 1024 * 1024; // 2 MB
    if (($file['size'] ?? 0) > $maxBytes) {
        return ['ok' => false, 'error' => 'Footer image must be 2 MB or smaller.'];
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }

    $info = @getimagesize($tmp);
    if ($info === false) {
        return ['ok' => false, 'error' => 'File is not a valid image.'];
    }

    $mime = $info['mime'] ?? '';
    $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Use PNG, JPG, or WebP for the footer image.'];
    }

    $binary = file_get_contents($tmp);
    if ($binary === false || $binary === '') {
        return ['ok' => false, 'error' => 'Could not read uploaded footer image.'];
    }

    $existing = setting_repo()->getSettings($orgId);
    if ($existing === []) {
        setting_repo()->save(['name' => 'Lab'], $orgId);
    }

    if (!setting_repo()->saveFooterImage($orgId, $binary, $mime)) {
        return ['ok' => false, 'error' => 'Could not save footer image.'];
    }

    return ['ok' => true, 'saved' => true];
}

/**
 * Shared save for Admin / CC / Lab branding forms (text + optional PNG header & footer).
 * @return array{ok: bool, message: string}
 */
function save_branding_request(string $orgId): array
{
    $ok = setting_repo()->save([
        'name' => $_POST['name'] ?? '',
        'phone' => $_POST['phone'] ?? '',
        'email' => $_POST['email'] ?? '',
        'address' => $_POST['address'] ?? '',
        'header' => $_POST['header'] ?? '',
        'footer' => $_POST['footer'] ?? '',
        'imaging_footer' => $_POST['imaging_footer'] ?? '',
        'imaging_disclaimer' => $_POST['imaging_disclaimer'] ?? '',
        'logo_text' => $_POST['logo'] ?? 'HLP',
        'bill_header' => $_POST['bill_header'] ?? '',
        'bill_footer' => $_POST['bill_footer'] ?? '',
        'header_image_position' => $_POST['header_image_position'] ?? 'left',
        'header_layout_json' => isset($_POST['header_layout_json']) ? (string)$_POST['header_layout_json'] : null,
        'footer_layout_json' => isset($_POST['footer_layout_json']) ? (string)$_POST['footer_layout_json'] : null,
        'report_font' => $_POST['report_font'] ?? 'times_bold_italic',
        'bill_font' => $_POST['bill_font'] ?? 'times_bold_italic',
        'report_font_size' => $_POST['report_font_size'] ?? 'normal',
        'bill_font_size' => $_POST['bill_font_size'] ?? 'normal',
        'report_param_size' => $_POST['report_param_size'] ?? '15px',
        'report_param_weight' => $_POST['report_param_weight'] ?? '700',
        'show_single_test_headers' => !empty($_POST['show_single_test_headers']),
        'hide_pending_tests' => !empty($_POST['hide_pending_tests']),
        'hide_report_title_bar' => !empty($_POST['hide_report_title_bar']),
        'lab_no_prefix' => isset($_POST['lab_no_prefix']) ? trim((string)$_POST['lab_no_prefix']) : null,
        'next_lab_seq' => (isset($_POST['next_lab_seq']) && trim((string)$_POST['next_lab_seq']) !== '') ? max(1, (int)$_POST['next_lab_seq']) : null,
    ], $orgId);

    if (!$ok) {
        return ['ok' => false, 'message' => 'Could not save branding. If columns are missing, re-run /database/setup.php once.'];
    }

    $img = process_header_image_upload($orgId);
    if (!$img['ok']) {
        return ['ok' => false, 'message' => $img['error'] ?? 'Header image could not be saved.'];
    }

    $fImg = process_footer_image_upload($orgId);
    if (!$fImg['ok']) {
        return ['ok' => false, 'message' => $fImg['error'] ?? 'Footer image could not be saved.'];
    }

    $notes = [];
    if (!empty($img['cleared'])) $notes[] = 'header image removed';
    if (!empty($img['saved'])) $notes[] = 'header image updated';
    if (!empty($fImg['cleared'])) $notes[] = 'footer image removed';
    if (!empty($fImg['saved'])) $notes[] = 'footer image updated';

    $msg = 'Branding saved — used on bills and lab reports.';
    if (!empty($notes)) {
        $msg = 'Branding saved (' . implode(', ', $notes) . ').';
    }
    return ['ok' => true, 'message' => $msg];
}

function branding_header_image_field(array $settings): string
{
    $pos = \App\Repositories\SettingRepository::normalizeHeaderImagePosition(
        (string)($settings['header_image_position'] ?? 'left')
    );

    $layout = $settings['header_layout'] ?? null;
    if (is_string($layout) && $layout !== '') {
        $layout = json_decode($layout, true);
    }

    $canvasH = 110;
    if (isset($layout['canvas_h'])) {
        $canvasH = max(60, min(350, (int)$layout['canvas_h']));
    }

    $logoX = 15;
    $logoY = 10;
    $logoW = 240;
    $logoH = 70;
    $logoXPct = null;
    $logoWPct = null;
    if (!empty($layout['logo']) && is_array($layout['logo'])) {
        $logoX = max(0, min(700, (int)($layout['logo']['x'] ?? 15)));
        $logoY = max(0, min($canvasH - 20, (int)($layout['logo']['y'] ?? 10)));
        $logoW = max(60, min(760, (int)($layout['logo']['w'] ?? 240)));
        $logoH = max(25, min($canvasH, (int)($layout['logo']['h'] ?? 70)));
        if (isset($layout['logo']['x_pct'])) {
            $logoXPct = max(0.0, min(95.0, (float)$layout['logo']['x_pct']));
        }
        if (isset($layout['logo']['w_pct'])) {
            $logoWPct = max(8.0, min(100.0, (float)$layout['logo']['w_pct']));
        }
    } elseif ($pos === 'center') {
        $logoX = 260;
    } elseif ($pos === 'right') {
        $logoX = 500;
    }
    if ($logoXPct === null) {
        $logoXPct = round(($logoX / 760) * 100, 2);
    }
    if ($logoWPct === null) {
        $logoWPct = round(($logoW / 760) * 100, 2);
    }

    $qrSize = 60;
    $qrX = 685;
    $qrY = 10;
    $qrXPct = null;
    if (!empty($layout['qr']) && is_array($layout['qr'])) {
        $qrSize = max(35, min(140, (int)($layout['qr']['size'] ?? 60)));
        $qrX = max(0, min(760 - $qrSize, (int)($layout['qr']['x'] ?? 685)));
        $qrY = max(0, min(max(0, $canvasH - $qrSize), (int)($layout['qr']['y'] ?? 10)));
        if (isset($layout['qr']['x_pct'])) {
            $qrXPct = max(0.0, min(95.0, (float)$layout['qr']['x_pct']));
        }
    } elseif ($pos === 'right') {
        $qrX = 20;
    }
    if ($qrXPct === null) {
        $qrXPct = round(($qrX / 760) * 100, 2);
    }

    $initialData = [
        'canvas_h' => $canvasH,
        'logo' => [
            'x' => $logoX,
            'y' => $logoY,
            'w' => $logoW,
            'h' => $logoH,
            'x_pct' => $logoXPct,
            'w_pct' => $logoWPct,
        ],
        'qr' => [
            'x' => $qrX,
            'y' => $qrY,
            'size' => $qrSize,
            'x_pct' => $qrXPct,
        ],
    ];
    $layoutJson = htmlspecialchars((string)json_encode($initialData), ENT_QUOTES, 'UTF-8');

    $preview = '';
    $logoInnerHtml = '';
    if (!empty($settings['has_header_image']) && !empty($settings['header_image_url'])) {
        $url = e($settings['header_image_url']);
        $preview = <<<HTML
        <div class="branding-header-preview mt-3 pt-3 border-t border-slate-200">
            <p class="text-xs font-medium text-slate-600 mb-2">Current header image</p>
            <img src="{$url}" alt="Lab header" class="branding-header-preview__img">
            <label class="mt-2 flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="remove_header_image" value="1" class="rounded border-slate-300">
                Remove header image (use text letterhead only)
            </label>
        </div>
        HTML;

        $logoInnerHtml = '<img id="builder-logo-preview-img" src="' . $url . '" alt="Header Logo" draggable="false" style="max-height:100%;max-width:100%;object-fit:contain;pointer-events:none;">';
    } else {
        $logoText = e($settings['name'] ?? 'LAB LOGO / LETTERHEAD');
        $logoInnerHtml = '<div id="builder-logo-preview-text" class="flex flex-col items-center justify-center w-full h-full pointer-events-none text-teal-700 text-center select-none p-1">'
            . '<span class="font-bold text-xs uppercase tracking-wider">' . $logoText . '</span>'
            . '<span class="text-[10px] text-slate-400 mt-0.5">(Upload letterhead image below)</span>'
            . '</div>';
    }

    $qrInnerHtml = '<div class="flex items-center justify-center w-full h-full pointer-events-none select-none p-1">'
        . '<svg viewBox="0 0 24 24" width="100%" height="100%" fill="none" stroke="#0284c7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">'
        . '<rect x="3" y="3" width="7" height="7"></rect>'
        . '<rect x="14" y="3" width="7" height="7"></rect>'
        . '<rect x="3" y="14" width="7" height="7"></rect>'
        . '<rect x="7" y="7" width="1" height="1"></rect>'
        . '<rect x="17" y="7" width="1" height="1"></rect>'
        . '<rect x="7" y="17" width="1" height="1"></rect>'
        . '<line x1="14" y1="14" x2="14" y2="14.01"></line>'
        . '<line x1="17" y1="14" x2="17" y2="17"></line>'
        . '<line x1="14" y1="17" x2="17" y2="17"></line>'
        . '<line x1="20" y1="14" x2="20" y2="20"></line>'
        . '</svg>'
        . '</div>';

    return <<<HTML
    <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3 header-builder-wrap">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                    <i class="fa-solid fa-arrows-up-down-left-right text-teal-600"></i> Header Logo &amp; QR Canvas
                </p>
                <p class="text-xs text-slate-500 mt-0.5">Drag to reposition elements or use the bottom-right corner to resize.</p>
            </div>
            <div class="flex items-center gap-2">
                <label for="builder-h-slider" class="text-xs font-medium text-slate-600 select-none">Height: <span id="builder-h-val" class="font-bold text-teal-700">{$canvasH}px</span></label>
                <input type="range" id="builder-h-slider" min="60" max="220" step="5" value="{$canvasH}" class="w-24 accent-teal-600 cursor-pointer" title="Adjust canvas height">
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-xs">
            <span class="text-slate-400 font-medium mr-1 uppercase text-[10px] tracking-wider">Presets:</span>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-builder-preset="left">Logo Left · QR Right</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-builder-preset="center">Logo Center · QR Right</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-builder-preset="right">Logo Right · QR Left</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-builder-preset="default">Default</button>
        </div>

        <input type="hidden" name="header_layout_json" id="header_layout_json" value='{$layoutJson}'>
        <input type="hidden" name="header_image_position" id="header_image_position" value="{$pos}">

        <!-- Interactive Drag & Drop Canvas -->
        <div id="header-builder-canvas" class="header-builder-canvas" style="height: {$canvasH}px;">
            <div id="drag-item-logo" class="builder-item builder-item--logo" data-x-pct="{$logoXPct}" data-w-pct="{$logoWPct}" style="left: {$logoXPct}%; top: {$logoY}px; width: {$logoWPct}%; height: {$logoH}px;" title="Drag to move header logo">
                <span class="builder-badge">Logo</span>
                {$logoInnerHtml}
                <div class="builder-resize-handle" data-handle="se" title="Drag to resize">⤡</div>
            </div>

            <div id="drag-item-qr" class="builder-item builder-item--qr" data-x-pct="{$qrXPct}" style="left: {$qrXPct}%; top: {$qrY}px; width: {$qrSize}px; height: {$qrSize}px;" title="Drag to move QR code">
                <span class="builder-badge builder-badge--qr">QR</span>
                {$qrInnerHtml}
                <div class="builder-resize-handle" data-handle="se" title="Drag to resize">⤡</div>
            </div>
        </div>

        <div class="text-[11px] text-slate-400 flex items-center justify-between pt-0.5">
            <span>Renders proportionally on print and PDF</span>
            <span id="builder-coords-status" class="font-mono text-[10px]"></span>
        </div>

        {$preview}

        <div class="mt-3 pt-3 border-t border-slate-200">
            <label class="field-label" for="header_image">Header Logo Image <span class="text-slate-400 font-normal">(PNG, JPG, or WebP)</span></label>
            <input type="file" id="header_image" name="header_image" accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-800 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-slate-700">
        </div>
    </div>
    HTML;
}

function branding_footer_image_field(array $settings): string
{
    $layout = $settings['footer_layout'] ?? null;
    if (is_string($layout) && $layout !== '') {
        $layout = json_decode($layout, true);
    }

    $canvasH = 80;
    if (isset($layout['canvas_h'])) {
        $canvasH = max(40, min(220, (int)$layout['canvas_h']));
    }

    $imgX = 10;
    $imgY = 10;
    $imgW = 740;
    $imgH = 60;
    if (!empty($layout['image']) && is_array($layout['image'])) {
        $imgX = max(0, min(700, (int)($layout['image']['x'] ?? 10)));
        $imgY = max(0, min($canvasH - 20, (int)($layout['image']['y'] ?? 10)));
        $imgW = max(60, min(760, (int)($layout['image']['w'] ?? 740)));
        $imgH = max(20, min($canvasH, (int)($layout['image']['h'] ?? 60)));
    }

    $initialData = [
        'canvas_h' => $canvasH,
        'image' => [
            'x' => $imgX,
            'y' => $imgY,
            'w' => $imgW,
            'h' => $imgH,
            'x_pct' => round(($imgX / 760) * 100, 2),
            'w_pct' => round(($imgW / 760) * 100, 2),
        ],
    ];
    $layoutJson = htmlspecialchars((string)json_encode($initialData), ENT_QUOTES, 'UTF-8');

    $preview = '';
    $imgInnerHtml = '';
    if (!empty($settings['has_footer_image']) && !empty($settings['footer_image_url'])) {
        $url = e($settings['footer_image_url']);
        $preview = <<<HTML
        <div class="branding-footer-preview mt-3 pt-3 border-t border-slate-200">
            <p class="text-xs font-semibold text-slate-600 mb-2">Current footer image</p>
            <img src="{$url}" alt="Lab footer" class="max-h-24 max-w-full rounded border border-slate-200 object-contain p-1 bg-white">
            <label class="mt-2 flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="remove_footer_image" value="1" class="rounded border-slate-300">
                Remove footer image
            </label>
        </div>
        HTML;

        $imgInnerHtml = '<img id="builder-footer-preview-img" src="' . $url . '" alt="Footer Banner" draggable="false" style="max-height:100%;max-width:100%;object-fit:contain;pointer-events:none;">';
    } else {
        $footerText = e($settings['footer'] ?: 'LAB FOOTER / LETTERHEAD BANNER');
        $imgInnerHtml = '<div id="builder-footer-preview-text" class="flex flex-col items-center justify-center w-full h-full pointer-events-none text-sky-700 text-center select-none p-1">'
            . '<span class="font-bold text-xs uppercase tracking-wider">' . $footerText . '</span>'
            . '<span class="text-[10px] text-slate-400 mt-0.5">(Upload letterhead footer image below)</span>'
            . '</div>';
    }

    return <<<HTML
    <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3 footer-builder-wrap">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="text-xs font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                    <i class="fa-solid fa-arrows-up-down-left-right text-sky-600"></i> Footer Banner Canvas
                </p>
                <p class="text-xs text-slate-500 mt-0.5">Position and resize your footer banner on the canvas.</p>
            </div>
            <div class="flex items-center gap-2">
                <label for="footer-builder-h-slider" class="text-xs font-medium text-slate-600 select-none">Height: <span id="footer-builder-h-val" class="font-bold text-sky-700">{$canvasH}px</span></label>
                <input type="range" id="footer-builder-h-slider" min="40" max="200" step="5" value="{$canvasH}" class="w-24 accent-sky-600 cursor-pointer" title="Adjust footer canvas height">
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-xs">
            <span class="text-slate-400 font-medium mr-1 uppercase text-[10px] tracking-wider">Presets:</span>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-footer-preset="full">Full Width</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-footer-preset="center">Center Banner</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-footer-preset="left">Left Banner</button>
            <button type="button" class="btn btn-secondary text-xs py-1 px-2.5" data-footer-preset="default">Default</button>
        </div>

        <input type="hidden" name="footer_layout_json" id="footer_layout_json" value='{$layoutJson}'>

        <!-- Footer Interactive Canvas -->
        <div id="footer-builder-canvas" class="footer-builder-canvas" style="height: {$canvasH}px;">
            <div id="drag-item-footer-img" class="builder-item builder-item--footer-img" style="left: {$imgX}px; top: {$imgY}px; width: {$imgW}px; height: {$imgH}px;" title="Drag to move footer image">
                <span class="builder-badge builder-badge--footer">Footer Banner</span>
                {$imgInnerHtml}
                <div class="builder-resize-handle" data-handle="se" title="Drag to resize">⤡</div>
            </div>
        </div>

        <div class="text-[11px] text-slate-400 flex items-center justify-between pt-0.5">
            <span>Renders proportionally on print and PDF</span>
            <span id="footer-builder-coords-status" class="font-mono text-[10px]"></span>
        </div>

        {$preview}

        <div class="mt-3 pt-3 border-t border-slate-200">
            <label class="field-label" for="footer_image">Footer Banner Image <span class="text-slate-400 font-normal">(PNG, JPG, or WebP)</span></label>
            <input type="file" id="footer_image" name="footer_image" accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" class="block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-800 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-slate-700">
        </div>
    </div>
    HTML;
}

/**
 * @return array{settings: array, patient: array, entry: ?array, lines: array, report_title: string}
 */
function load_document_context(?string $labNo, ?string $orgId = null): array
{
    $effectiveOrg = $orgId ?: current_org_id();
    $entry = ($labNo !== null && $labNo !== '') ? lab_repo()->findByLabNo($labNo, $effectiveOrg) : null;

    if (!$entry) {
        if ($labNo !== null && $labNo !== '') {
            return [
                'settings' => branding_settings($orgId ?: current_org_id()),
                'patient' => [
                    'id' => '',
                    'name' => 'Not Found',
                    'title' => '',
                    'age' => '',
                    'gender' => '',
                    'phone' => '',
                    'cnic' => '',
                    'blood_group' => '',
                    'email' => '',
                    'address' => '',
                    'relation_of' => '',
                    'referring_doctor' => '',
                ],
                'entry' => null,
                'lines' => [],
                'report_title' => 'DIAGNOSTIC REPORT',
                'signatories' => [],
                'specimen' => 'Serum',
                'not_found' => true,
                'searched_lab_no' => $labNo,
            ];
        }
        $checkOrg = $orgId ?: current_org_id();
        $all = lab_repo()->getAll($checkOrg);
        $entry = $all[0] ?? null;
    }

    $entryOrgId = (string)($entry['organization_id'] ?? ($orgId ?: current_org_id()));
    $settings = branding_settings($entryOrgId);

    $patient = [
        'id' => '',
        'name' => '—',
        'title' => '',
        'age' => '',
        'gender' => '',
        'phone' => '',
        'cnic' => '',
        'blood_group' => '',
        'email' => '',
        'address' => '',
        'relation_of' => '',
        'referring_doctor' => '',
    ];

    if ($entry) {
        $patient['name'] = format_patient_name('', (string)($entry['patient_name'] ?? '—'));
        $patient['id'] = $entry['patient_id'] ?? '';
        $p = patient_repo()->findById((string)($entry['patient_id'] ?? ''), $entryOrgId);
        if (!$p && !empty($entry['patient_name'])) {
            $matches = patient_repo()->search((string)$entry['patient_name'], $settings['organization_id'] ?? 'ORG-001');
            if (!empty($matches)) {
                $p = $matches[0];
            }
        }
        if ($p) {
            $patient = [
                'id' => $p['patient_no'] ?? $p['id'] ?? '',
                'name' => format_patient_name((string)($p['title'] ?? ''), (string)($p['full_name'] ?? '')),
                'title' => $p['title'] ?? '',
                'age' => (string)($p['age'] ?? ''),
                'gender' => $p['gender'] ?? '',
                'phone' => $p['phone'] ?? '',
                'cnic' => $p['cnic'] ?? '',
                'blood_group' => $p['blood_group'] ?? '',
                'email' => $p['email'] ?? '',
                'address' => $p['address'] ?? '',
                'relation_of' => $p['relation_of'] ?? '',
                'emergency_name' => $p['emergency_name'] ?? '',
                'referring_doctor' => $p['referring_doctor'] ?? $p['emergency_name'] ?? '',
            ];
        }
    }

    $lines = [];
    $deptHint = '';
    $allBookedTests = [];
    $testsWithEnteredResults = [];

    if ($entry) {
        $labNo = (string)$entry['lab_no'];
        $docOrgId = $entryOrgId !== '' ? $entryOrgId : ($settings['organization_id'] ?? 'ORG-001');
        // Report view is read-only: never create, delete, or auto-fill result rows here.
        ensure_graph_catalog_ready();
        $results = result_repo()->getResultsByLabNo($labNo, $docOrgId);

        // Populate distinct sample received_at and result verified_at timestamps for report metadata
        if (empty($entry['received_at'])) {
            $sampleRow = db()->fetchOne(
                "SELECT received_at FROM samples WHERE lab_no = :lab_no AND organization_id = :org AND received_at IS NOT NULL AND received_at != '' ORDER BY created_at DESC LIMIT 1",
                ['lab_no' => $labNo, 'org' => $entryOrgId]
            );
            if (!empty($sampleRow['received_at'])) {
                $entry['received_at'] = (string)$sampleRow['received_at'];
            }
        }
        if (empty($entry['reported_at'])) {
            $latestVerifiedAt = null;
            foreach ($results as $r) {
                $vAt = trim((string)($r['verified_at'] ?? ''));
                if ($vAt !== '' && ($latestVerifiedAt === null || strcmp($vAt, $latestVerifiedAt) > 0)) {
                    $latestVerifiedAt = $vAt;
                }
            }
            if ($latestVerifiedAt !== null) {
                $entry['reported_at'] = $latestVerifiedAt;
            }
        }

        $hidePending = !isset($settings['hide_pending_tests']) || !empty($settings['hide_pending_tests']);
        $allBookedTests = split_tests_string((string)($entry['tests'] ?? ''), $docOrgId);

        // Identify tests that have at least one explicitly entered result value (not empty, not dash, not 'pending')
        foreach ($results as $r) {
            $raw = trim((string)($r['value'] ?? ''));
            $tName = trim((string)($r['test'] ?? ''));
            $isScreeningTest = preg_match('/hiv|hbsag|hcv|vdrl|tpha|screening|serology/i', $tName . ' ' . ($r['parameter'] ?? ''));
            if ($raw !== '' && $raw !== '-' && $raw !== '—' && strcasecmp($raw, 'pending') !== 0) {
                if ($tName !== '') {
                    $testsWithEnteredResults[$tName] = true;
                    $testsWithEnteredResults[strtolower($tName)] = true;
                }
            } elseif ($isScreeningTest) {
                if ($tName !== '') {
                    $testsWithEnteredResults[$tName] = true;
                    $testsWithEnteredResults[strtolower($tName)] = true;
                }
            }
        }

        $testTitles = array_unique(array_filter(array_column($results, 'test')));
        $testMethodologies = [];
        $testCatalogMeta = [];
        foreach ($testTitles as $tt) {
            $tObj = test_repo()->findByCode($tt, $docOrgId);
            $testCatalogMeta[$tt] = $tObj;
            if ($tObj && !empty($tObj['methodology'])) {
                $testMethodologies[$tt] = trim((string)$tObj['methodology']);
            }
        }

        foreach ($results as $r) {
            if (($r['value'] ?? '') === '' && ($r['parameter'] ?? '') === '') {
                continue;
            }
            // Skip parameters the lab unchecked (Show = off) or tests hidden from report (print_page = 0)
            if (isset($r['is_visible']) && (int)$r['is_visible'] === 0) {
                continue;
            }
            if (isset($r['print_page']) && (int)$r['print_page'] === 0) {
                continue;
            }
            $tTitle = $r['test'] ?? '';
            $rawVal = trim((string)($r['value'] ?? ''));

            $tObj = $testCatalogMeta[$tTitle] ?? null;
            $pCount = $tObj ? count(test_repo()->getParameters((string)$tObj['id'])) : -1;
            $paramName = $r['parameter'] ?: ($tTitle !== '' ? $tTitle : 'Result');
            if ($pCount === 0 && $tObj) {
                $paramName = $tObj['name'] ?: $tTitle;
            }

            $deptInfo = get_test_department_info($tTitle, $tObj['category'] ?? null);
            $isImaging = $deptInfo['is_imaging'];
            $isMicro = $deptInfo['is_microbiology'];
            $hasRef = $deptInfo['has_reference_ranges'];

            $hasRowRef = array_key_exists('reference_range', $r) && $r['reference_range'] !== null;
            if (!$hasRef) {
                $refRange = '';
            } elseif ($hasRowRef) {
                $refRange = trim((string)$r['reference_range']);
            } else {
                $refRange = trim((string)($tObj['reference_value'] ?? $tObj['normal_value'] ?? $tObj['normal_range'] ?? ''));
            }
            if (preg_match('/\b(uce|urine complete|urine c\/e|urine ce)\b/i', $tTitle)) {
                $refRange = '—';
            }
            $isCbcDoc = (bool)preg_match('/\b(cbc|complete blood|haematology|hematology)\b/i', $tTitle);
            $hasNumRange = preg_match('/^[0-9]/', $refRange) || preg_match('/[0-9]+\s*[\-–]\s*[0-9]+/', $refRange);
            $isScreening = !$isCbcDoc && !$hasNumRange && (bool)preg_match('/hiv|hbsag|hcv|vdrl|tpha|pylori|malaria|\bmp\b|screening|serology/i', $tTitle . ' ' . $paramName);

            $hasExplicitValue = ($rawVal !== '' && $rawVal !== '-' && $rawVal !== '—' && strcasecmp($rawVal, 'pending') !== 0);

            // If hide_pending_tests rule is enabled:
            // 1. If test has NO entered results across all parameters, hide entire test from report
            // 2. If a specific parameter has no entered value, do not print it as 'Pending'
            if ($hidePending) {
                $hasEntered = !empty($testsWithEnteredResults[$tTitle]) || !empty($testsWithEnteredResults[strtolower($tTitle)]);
                if (!$hasEntered && !$isScreening) {
                    continue;
                }
                if (!$hasExplicitValue) {
                    continue;
                }
            }

            if ($deptHint === '' && !empty($deptInfo['department_name'])) {
                $deptHint = $deptInfo['department_name'];
            }

            $resVal = $hasExplicitValue ? $rawVal : '';
            if (!$hidePending && ($resVal === '' || strcasecmp($resVal, 'pending') === 0)) {
                if ($isScreening) {
                    $resVal = 'Negative';
                } elseif (preg_match('/negative/i', $refRange)) {
                    $resVal = 'Negative';
                } elseif (preg_match('/done/i', $refRange)) {
                    $resVal = $refRange;
                } else {
                    $resVal = 'Pending';
                }
            }

            $lines[] = [
                'test_title' => $tTitle,
                'department_code' => $deptInfo['department_code'],
                'department_name' => $deptInfo['department_name'],
                'department_title' => $deptInfo['department_title'],
                'has_ref_range' => $hasRef,
                'section' => ($pCount === 0) ? '' : ($r['section'] ?? ''),
                'test' => $paramName,
                'result' => $resVal,
                'unit' => $isImaging ? (string)($r['unit'] ?? '') : (($hasRef && ($r['unit'] !== '' && $r['unit'] !== '—')) ? $r['unit'] : ($hasRef ? ($tObj['unit'] ?? '—') : '')),
                'range' => $isImaging ? (string)($r['reference_range'] ?? 'left') : $refRange,
                'sub_table' => ($pCount === 0) ? '' : ($r['sub_table'] ?? ''),
                'result_note' => ($pCount === 0) ? '' : ($r['result_note'] ?? ''),
                'methodology' => $testMethodologies[$tTitle] ?? '',
                'flag' => $r['flag'] ?? '',
                'print_page' => max(1, (int)($r['print_page'] ?? 1)),
                'show_graph' => $tObj !== null && isset($tObj['show_graph']) && (int)$tObj['show_graph'] === 1,
                'is_imaging' => $isImaging,
                'is_microbiology' => $isMicro,
            ];
        }

        if ($lines === [] && !$hidePending) {
            $tests = split_tests_string((string)($entry['tests'] ?? ''), $docOrgId);
            foreach ($tests as $tName) {
                $meta = null;
                foreach (mock('mock_tests') as $t) {
                    if (strcasecmp($t['name'], $tName) === 0 || strcasecmp($t['code'], $tName) === 0) {
                        $meta = $t;
                        break;
                    }
                }
                if ($meta && $deptHint === '' && isset(TEST_DEPARTMENTS[$meta['category'] ?? ''])) {
                    $deptHint = $meta['category'];
                }
                $deptInfo = get_test_department_info($tName, $meta['category'] ?? null);
                $isImaging = $deptInfo['is_imaging'];
                $isMicro = $deptInfo['is_microbiology'];
                $hasRef = $deptInfo['has_reference_ranges'];

                $fallbackRange = $hasRef ? (string)($meta['range'] ?? '') : '';
                $fallbackRes = 'Pending';
                if (preg_match('/negative/i', $fallbackRange)) {
                    $fallbackRes = 'Negative';
                } elseif (preg_match('/non[\s-]*reactive/i', $fallbackRange)) {
                    $fallbackRes = 'Non-Reactive';
                } elseif (preg_match('/done/i', $fallbackRange)) {
                    $fallbackRes = $fallbackRange;
                }

                $lines[] = [
                    'test_title' => $tName,
                    'department_code' => $deptInfo['department_code'],
                    'department_name' => $deptInfo['department_name'],
                    'department_title' => $deptInfo['department_title'],
                    'has_ref_range' => $hasRef,
                    'section' => '',
                    'test' => $tName,
                    'result' => $fallbackRes,
                    'unit' => $hasRef ? ($meta['unit'] ?? '—') : '',
                    'range' => $fallbackRange,
                    'sub_table' => '',
                    'flag' => '',
                    'print_page' => 1,
                    'is_imaging' => $isImaging,
                    'is_microbiology' => $isMicro,
                ];
            }
        }
    }

    // Determine department title + specimen
    $specimen = '';
    if ($deptHint === '' && $entry) {
        $tests = split_tests_string((string)($entry['tests'] ?? ''), $entryOrgId);
        foreach ($tests as $tName) {
            foreach (mock('mock_tests') as $t) {
                if (strcasecmp($t['name'], $tName) === 0 || strcasecmp($t['code'], $tName) === 0) {
                    $deptHint = $t['category'] ?? '';
                    $specimen = (string)($t['sample'] ?? '');
                    break 2;
                }
            }
        }
    }
    if ($specimen === '' && $entry) {
        $tests = split_tests_string((string)($entry['tests'] ?? ''), $entryOrgId);
        foreach ($tests as $tName) {
            foreach (mock('mock_tests') as $t) {
                if (strcasecmp($t['name'], $tName) === 0 || strcasecmp($t['code'], $tName) === 0) {
                    $specimen = (string)($t['sample'] ?? '');
                    break 2;
                }
            }
        }
    }

    $reportTitle = department_report_heading($deptHint);

    return [
        'settings' => $settings,
        'patient' => $patient,
        'entry' => $entry,
        'lines' => $lines,
        'report_title' => $reportTitle,
        'specimen' => $specimen !== '' && $specimen !== '—' ? $specimen : 'Serum',
        'signatories' => setting_repo()->getSignatories($settings['organization_id'] ?? 'ORG-001'),
        'total_booked_tests' => count($allBookedTests),
        'entered_tests_count' => count($testsWithEnteredResults),
        'pending_tests_count' => max(0, count($allBookedTests) - count($testsWithEnteredResults)),
        'is_partial' => count($testsWithEnteredResults) > 0 && count($testsWithEnteredResults) < count($allBookedTests),
    ];
}

/**
 * Sample-style department heading for the report title bar.
 */
function department_report_heading(string $category): string
{
    $map = [
        'Biochemistry' => 'DEPARTMENT OF CHEMICAL PATHOLOGY',
        'Chemistry' => 'DEPARTMENT OF CHEMICAL PATHOLOGY',
        'Chemical Pathology' => 'DEPARTMENT OF CHEMICAL PATHOLOGY',
        'Special Chemistry' => 'DEPARTMENT OF SPECIAL CHEMISTRY',
        'Hematology' => 'DEPARTMENT OF HAEMATOLOGY',
        'Microbiology' => 'DEPARTMENT OF MICROBIOLOGY',
        'Histopathology' => 'DEPARTMENT OF HISTOPATHOLOGY',
        'Pathology' => 'DEPARTMENT OF PATHOLOGY',
        'Serology' => 'DEPARTMENT OF SEROLOGY',
        'Immunology' => 'DEPARTMENT OF IMMUNOLOGY',
        'Molecular' => 'DEPARTMENT OF MOLECULAR PATHOLOGY',
        'Endocrinology' => 'DEPARTMENT OF ENDOCRINOLOGY',
        'Clinical Pathology' => 'DEPARTMENT OF CLINICAL PATHOLOGY',
        'Report Profile' => 'DIAGNOSTIC REPORT',
        'Radiology' => 'DEPARTMENT OF RADIOLOGY',
    ];
    if ($category !== '' && isset($map[$category])) {
        return $map[$category];
    }
    if ($category !== '') {
        return 'DEPARTMENT OF ' . strtoupper($category);
    }
    return 'DIAGNOSTIC REPORT';
}

function format_datetime_report(?string $iso): string
{
    if (!$iso) {
        return date('d-M-Y g:i A');
    }
    $ts = strtotime($iso);
    return $ts ? date('d-M-Y g:i A', $ts) : $iso;
}

function format_date_report(?string $iso = null): string
{
    if (!$iso) {
        return date('d-M-Y');
    }
    $ts = strtotime($iso);
    return $ts ? date('d-M-Y', $ts) : date('d-M-Y');
}

function render_letterhead_image(array $settings): string
{
    if (empty($settings['has_header_image']) || empty($settings['header_image_url'])) {
        return '';
    }
    $url = e($settings['header_image_url']);
    $alt = e(($settings['name'] ?? 'Lab') . ' header');
    return '<div class="lab-letterhead-image"><img src="' . $url . '" alt="' . $alt . '" class="lab-letterhead-image__img"></div>';
}

function render_standard_fixed_header(array $settings): string
{
    $letterhead = render_letterhead_image($settings);
    $logoImg = brand_logo('brand-logo brand-logo--report');
    $imgPos = \App\Repositories\SettingRepository::normalizeHeaderImagePosition(
        (string)($settings['header_image_position'] ?? 'left')
    );

    $layout = $settings['header_layout'] ?? null;
    if (is_string($layout) && $layout !== '') {
        $layout = json_decode($layout, true);
    }

    if (is_array($layout) && (!empty($layout['logo']) || isset($layout['canvas_h']))) {
        $canvasH = max(60, min(350, (int)($layout['canvas_h'] ?? 110)));
        $logoConf = $layout['logo'] ?? [];
        $logoXPct = isset($logoConf['x_pct']) ? (float)$logoConf['x_pct'] : round(((float)($logoConf['x'] ?? 15) / 760) * 100, 2);
        $logoY = max(0, (int)($logoConf['y'] ?? 10));
        $logoW = max(50, min(760, (int)($logoConf['w'] ?? 240)));
        $logoWPct = isset($logoConf['w_pct']) ? max(8.0, min(100.0, (float)$logoConf['w_pct'])) : round(($logoW / 760) * 100, 2);
        $logoH = max(20, min(300, (int)($logoConf['h'] ?? 70)));

        $logoInner = $letterhead !== ''
            ? $letterhead
            : '<div class="lab-report__mark lab-report__mark--logo" style="width:100%;height:100%;display:flex;align-items:center;">' . $logoImg . '</div>';

        return '<div class="lab-report__top lab-report__top--custom" style="height:' . $canvasH . 'px;min-height:' . $canvasH . 'px;">'
            . '<div class="lab-report__banner lab-report__banner--custom" style="left:' . $logoXPct . '%;top:' . $logoY . 'px;width:' . $logoWPct . '%;height:' . $logoH . 'px;">'
            . $logoInner
            . '</div>'
            . '</div>';
    }

    if ($letterhead !== '') {
        return '<div class="lab-report__top lab-report__top--banner lab-report__top--img-' . e($imgPos) . '" style="min-height:80px;">'
            . '<div class="lab-report__banner">' . $letterhead . '</div>'
            . '</div>';
    }

    return '<div class="lab-report__top lab-report__top--img-' . e($imgPos) . '" style="min-height:55px;">'
        . '<div class="lab-report__letterhead">'
        . '<div class="lab-report__brand lab-report__brand--img-' . e($imgPos) . ' lab-report__brand--logo-only">'
        . '<div class="lab-report__mark lab-report__mark--logo">' . $logoImg . '</div>'
        . '</div>'
        . '</div>'
        . '</div>';
}

function render_document_top_header_with_qr(array $settings, string $labNoRaw, bool $compactForBill = false): string
{
    $letterhead = render_letterhead_image($settings);
    $logoImg = brand_logo('brand-logo brand-logo--report');

    $orgParam = trim((string)($settings['organization_id'] ?? ''));
    $qrQuery = 'lab_no=' . rawurlencode($labNoRaw) . ($orgParam !== '' ? '&org=' . rawurlencode($orgParam) : '');
    $qrPayload = $labNoRaw !== ''
        ? (isset($_SERVER['HTTP_HOST'])
            ? (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
                . '://' . $_SERVER['HTTP_HOST']
                . '/track.php?' . $qrQuery)
            : $labNoRaw)
        : ($settings['name'] ?? 'Lab Report');
    $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=72x72&margin=0&data=' . rawurlencode($qrPayload);
    $qrHtml = '<div class="lab-report__qr"><img src="' . e($qrUrl) . '" alt="Report QR" width="56" height="56"></div>';

    $imgPos = \App\Repositories\SettingRepository::normalizeHeaderImagePosition(
        (string)($settings['header_image_position'] ?? 'left')
    );

    $layout = $settings['header_layout'] ?? null;
    if (is_string($layout) && $layout !== '') {
        $layout = json_decode($layout, true);
    }

    if (is_array($layout) && (!empty($layout['logo']) || isset($layout['canvas_h']))) {
        $canvasH = max(60, min(350, (int)($layout['canvas_h'] ?? 110)));
        $logoConf = $layout['logo'] ?? [];
        $logoXPct = isset($logoConf['x_pct']) ? (float)$logoConf['x_pct'] : round(((float)($logoConf['x'] ?? 15) / 760) * 100, 2);
        $logoY = max(0, (int)($logoConf['y'] ?? 10));
        $logoW = max(50, min(760, (int)($logoConf['w'] ?? 240)));
        $logoWPct = isset($logoConf['w_pct']) ? max(8.0, min(100.0, (float)$logoConf['w_pct'])) : round(($logoW / 760) * 100, 2);
        $logoH = max(20, min(300, (int)($logoConf['h'] ?? 70)));

        $qrConf = $layout['qr'] ?? [];
        $qrXPct = isset($qrConf['x_pct']) ? (float)$qrConf['x_pct'] : round(((float)($qrConf['x'] ?? 685) / 760) * 100, 2);
        $qrY = max(0, (int)($qrConf['y'] ?? 10));
        $qrSize = max(35, min(200, (int)($qrConf['size'] ?? 56)));

        if ($compactForBill) {
            // Trim unused blank top & bottom canvas margin so 5.5-inch bill paper fits every line cleanly
            $trimTop = min($logoY, $qrY);
            if ($trimTop > 2) {
                $logoY -= ($trimTop - 2);
                $qrY -= ($trimTop - 2);
            }
            $contentBottom = max($logoY + $logoH, $qrY + $qrSize) + 4;
            if ($contentBottom < $canvasH) {
                $canvasH = max(56, $contentBottom);
            }
        }

        $logoInner = $letterhead !== ''
            ? $letterhead
            : '<div class="lab-report__mark lab-report__mark--logo" style="width:100%;height:100%;display:flex;align-items:center;">' . $logoImg . '</div>';

        return '<div class="lab-report__top lab-report__top--custom" style="height:' . $canvasH . 'px;min-height:' . $canvasH . 'px;">'
            . '<div class="lab-report__banner lab-report__banner--custom" style="left:' . $logoXPct . '%;top:' . $logoY . 'px;width:' . $logoWPct . '%;height:' . $logoH . 'px;">'
            . $logoInner
            . '</div>'
            . '<div class="lab-report__qr lab-report__qr--custom" style="left:' . $qrXPct . '%;top:' . $qrY . 'px;width:' . $qrSize . 'px;height:' . $qrSize . 'px;">'
            . '<img src="' . e($qrUrl) . '" alt="Report QR" width="' . $qrSize . '" height="' . $qrSize . '">'
            . '</div>'
            . '</div>';
    }

    if ($letterhead !== '') {
        return '<div class="lab-report__top lab-report__top--banner lab-report__top--img-' . e($imgPos) . '" style="min-height:90px;">'
            . '<div class="lab-report__banner">' . $letterhead . '</div>'
            . $qrHtml
            . '</div>';
    }

    return '<div class="lab-report__top lab-report__top--img-' . e($imgPos) . '" style="min-height:55px;">'
        . '<div class="lab-report__letterhead">'
        . '<div class="lab-report__brand lab-report__brand--img-' . e($imgPos) . ' lab-report__brand--logo-only">'
        . '<div class="lab-report__mark lab-report__mark--logo">' . $logoImg . '</div>'
        . '</div>'
        . '</div>'
        . $qrHtml
        . '</div>';
}

function render_branded_header(array $settings, bool $forBill = false): string
{
    $imageHtml = render_letterhead_image($settings);
    $name = e($settings['name'] ?? '');
    $header = e($forBill ? (($settings['bill_header'] ?? '') ?: ($settings['header'] ?? '')) : ($settings['header'] ?? ''));
    $address = e($settings['address'] ?? '');
    $phone = e($settings['phone'] ?? '');

    $tag = $header !== '' ? $header : 'Quality diagnostics you can trust';
    $contact = $address;
    if ($phone !== '') {
        $contact .= ($contact !== '' ? ' · ' : '') . $phone;
    }

    // PNG letterhead on top; keep contact line under it. Text logo only when no image.
    if ($imageHtml !== '') {
        return <<<HTML
    <div class="lab-doc-brand lab-doc-brand--image">
        {$imageHtml}
        <div class="lab-doc-brand__text lab-doc-brand__text--under-image">
            <p class="lab-doc-brand__contact">{$contact}</p>
        </div>
    </div>
    HTML;
    }

    $logoImg = brand_logo('brand-logo brand-logo--report');
    return <<<HTML
    <div class="lab-doc-brand">
        <div class="lab-doc-brand__logo">{$logoImg}</div>
        <div class="lab-doc-brand__text">
            <p class="lab-doc-brand__name">{$name}</p>
            <p class="lab-doc-brand__tag">{$tag}</p>
            <p class="lab-doc-brand__contact">{$contact}</p>
        </div>
    </div>
    HTML;
}

function render_branded_footer(array $settings, bool $forBill = false, string $department = 'laboratory'): string
{
    $imgHtml = '';
    if (!empty($settings['has_footer_image']) && !empty($settings['footer_image_url'])) {
        $imgHtml = '<div class="lab-report__footer-custom mb-2 text-center"><img src="' . e($settings['footer_image_url']) . '" alt="Footer Letterhead" style="max-height:60px;max-width:100%;object-fit:contain;"></div>';
    }

    if ($department === 'imaging') {
        $rawFooter = trim((string)($settings['imaging_footer'] ?? ''));
        if ($rawFooter === '') {
            $rawFooter = 'Diagnostic Center & Imaging — For scan appointments or image queries contact reception.';
        }
    } else {
        $rawFooter = trim((string)($forBill ? (!empty($settings['bill_footer']) ? $settings['bill_footer'] : ($settings['footer'] ?? '')) : ($settings['footer'] ?? '')));
        if ($forBill) {
            if ($rawFooter === '' || preg_match('/electronically verified|queries call reception/i', $rawFooter)) {
                $rawFooter = 'Get well soon.';
            }
        } elseif ($rawFooter !== '' && preg_match('/electronically verified|queries call reception/i', $rawFooter)) {
            $rawFooter = 'Get well soon.';
        }
    }
    $footer = e($rawFooter);
    $labLine = $footer !== ''
        ? '<p class="lab-report__lab-note">' . $footer . '</p>'
        : '';
    return $imgHtml . $labLine;
}

function render_report_signatories(array $signatories): string
{
    if (empty($signatories)) {
        return '';
    }
    $html = '<div class="lab-report__signatories">';
    foreach ($signatories as $sig) {
        $name = e(trim((string)($sig['name'] ?? '')));
        $qualsRaw = trim((string)($sig['qualifications'] ?? ''));
        $desigRaw = trim((string)($sig['designation'] ?? ''));

        // Max 2 detail lines under the name (box stays ~3 lines tall)
        $details = [];
        foreach (preg_split('/\R/', $qualsRaw) ?: [] as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            $details[] = $line;
            if (count($details) >= 2) {
                break;
            }
        }
        if ($desigRaw !== '' && count($details) < 2) {
            $flat = strtolower(implode(' ', $details));
            if ($flat === '' || !str_contains($flat, strtolower($desigRaw))) {
                $details[] = $desigRaw;
            }
        }
        // Prefer designation as 2nd line when quals were long/noisy
        if ($desigRaw !== '' && count($details) >= 2) {
            $last = $details[count($details) - 1];
            if (strcasecmp($last, $desigRaw) !== 0 && str_contains(strtolower($desigRaw), strtolower($last))) {
                $details[count($details) - 1] = $desigRaw;
            }
        }
        $details = array_slice($details, 0, 2);

        $html .= '<div class="lab-report__signatory">';
        $html .= '<div class="lab-report__signatory-name">' . $name . '</div>';
        foreach ($details as $d) {
            $html .= '<div class="lab-report__signatory-line">' . e($d) . '</div>';
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Compact clinical lab report (Infinity-style header / clean B&W table).
 * Supports page grouping: lines with print_page produce independent sheets.
 *
 * @param array{hide_header?:bool,hide_qr?:bool,hide_all?:bool} $options
 */
function render_report_document(
    array $settings,
    array $patient,
    array $resultLines,
    ?array $entry = null,
    string $reportTitle = 'DIAGNOSTIC REPORT',
    array $signatories = [],
    string $specimen = 'Serum',
    array $options = []
): string {
    // Keep every parameter of the same test on one sheet (stops Urine/UCE splitting mid-panel).
    $pageByTest = [];
    foreach ($resultLines as $line) {
        $tKey = strtolower(trim((string)($line['test_title'] ?? $line['test'] ?? '')));
        if ($tKey === '') {
            continue;
        }
        $pageNo = max(1, (int)($line['print_page'] ?? 1));
        if (!isset($pageByTest[$tKey]) || $pageNo < $pageByTest[$tKey]) {
            $pageByTest[$tKey] = $pageNo;
        }
    }
    $rawPages = [];
    foreach ($resultLines as $line) {
        $tKey = strtolower(trim((string)($line['test_title'] ?? $line['test'] ?? '')));
        $pageNo = $pageByTest[$tKey] ?? max(1, (int)($line['print_page'] ?? 1));
        $line['print_page'] = $pageNo;
        $rawPages[$pageNo][] = $line;
    }
    if ($rawPages === []) {
        $rawPages[1] = [];
    }
    ksort($rawPages, SORT_NUMERIC);

    // Department-wise separation: Radiology imaging studies (Ultrasound, X-Ray, ECG) must NEVER be mixed on the same sheet as Pathology lab tables
    $pages = [];
    $sheetNum = 1;
    foreach ($rawPages as $pNo => $pLines) {
        $labLines = [];
        $imagingLines = [];
        foreach ($pLines as $l) {
            if (!empty($l['is_imaging'])) {
                $imagingLines[] = $l;
            } else {
                $labLines[] = $l;
            }
        }
        if (!empty($labLines) && !empty($imagingLines)) {
            $pages[$sheetNum++] = $labLines;
            foreach ($imagingLines as $imgL) {
                $pages[$sheetNum++] = [$imgL];
            }
        } else {
            $pages[$sheetNum++] = $pLines;
        }
    }
    $totalPages = count($pages);

    $sheets = '';
    $index = 0;
    foreach ($pages as $pageNo => $pageLines) {
        $index++;
        $sheets .= render_report_sheet(
            $settings,
            $patient,
            $pageLines,
            $entry,
            $reportTitle,
            $signatories,
            $specimen,
            $index,
            $totalPages,
            $index < $totalPages,
            $options
        );
    }

    return '<div class="print-stack" data-print-stack>' . $sheets . '</div>';
}

/**
 * Department classification and reference value requirements:
 * - Radiology (Ultrasound, X-Ray, ECG, CT scan): Reference range/normal values DO NOT apply.
 * - Microbiology: Reference range/normal values DO NOT apply.
 * - Histopathology: Reference range/normal values DO NOT apply.
 * - Chemistry, Hematology, Special Chemistry, etc.: Reference ranges/normal values DO apply.
 */
function get_test_department_info(string $testTitle, ?string $category = null): array
{
    $title = trim($testTitle);
    $cat = $category !== null ? trim($category) : '';

    // 1. Radiology / Imaging / Ultrasound / ECG / X-Ray / CT
    if (in_array(strtolower($cat), ['radiology', 'imaging', 'cardiology'], true)
        || preg_match('/(ultrasound|\bx[\s-]*ray\b|xray|ecg|ekg|ct scan|computed tomography|doppler|mri|radiology|sonograph|echocardiogra|mammograph)/i', $title)
    ) {
        $deptTitle = 'DEPARTMENT OF RADIOLOGY & DIAGNOSTIC IMAGING';
        if (preg_match('/(echo|echocardiogra)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF CARDIOLOGY & ECHOCARDIOGRAPHY (2D ECHO)';
        } elseif (preg_match('/(ultrasound|sonograph|doppler)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF RADIOLOGY & ULTRASONOGRAPHY';
        } elseif (preg_match('/(ecg|ekg|electrocardiogra)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF CARDIOLOGY & ELECTROCARDIOGRAPHY (ECG)';
        } elseif (preg_match('/(mri|magnetic resonance)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF MRI & ADVANCED IMAGING';
        } elseif (preg_match('/(ct scan|computed tomography)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF COMPUTED TOMOGRAPHY (CT SCAN)';
        } elseif (preg_match('/(\bx[\s-]*ray\b|xray|radiography)/i', $title)) {
            $deptTitle = 'DEPARTMENT OF RADIOLOGY (DIGITAL X-RAY)';
        }
        return [
            'department_code' => 'radiology',
            'department_name' => 'Radiology & Imaging',
            'department_title' => $deptTitle,
            'has_reference_ranges' => false,
            'is_imaging' => true,
            'is_microbiology' => false,
        ];
    }

    // 2. Microbiology & Parasitology
    if (in_array(strtolower($cat), ['microbiology', 'parasitology'], true)
        || preg_match('/(microbiology|culture|sensitivity|c\/s|c & s|gram stain|afb|zn stain|fungal|swab|urine c\/s|blood c\/s|stool c\/s|pus c\/s|sputum c\/s)/i', $title)
    ) {
        return [
            'department_code' => 'microbiology',
            'department_name' => 'Microbiology',
            'department_title' => 'DEPARTMENT OF MICROBIOLOGY',
            'has_reference_ranges' => false,
            'is_imaging' => false,
            'is_microbiology' => true,
        ];
    }

    // 3. Histopathology & Cytopathology
    if (in_array(strtolower($cat), ['histopathology', 'cytopathology'], true)
        || preg_match('/(histopath|biopsy|cytology|pap smear|fnac)/i', $title)
    ) {
        return [
            'department_code' => 'histopathology',
            'department_name' => 'Histopathology',
            'department_title' => 'DEPARTMENT OF HISTOPATHOLOGY',
            'has_reference_ranges' => false,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    // 4. Hematology
    if (in_array(strtolower($cat), ['hematology'], true)
        || preg_match('/(hematology|haematology|cbc|complete blood|haemoglobin|hemoglobin|esr|platelet|pt|inr|aptt|blood group|coagulation|peripheral film)/i', $title)
    ) {
        return [
            'department_code' => 'hematology',
            'department_name' => 'Hematology',
            'department_title' => 'DEPARTMENT OF HAEMATOLOGY',
            'has_reference_ranges' => true,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    // 5. Special Chemistry & Endocrinology & Immunology
    if (in_array(strtolower($cat), ['special chemistry', 'endocrinology', 'immunology', 'molecular'], true)
        || preg_match('/(special chemistry|tft|thyroid|tsh|ft3|ft4|hba1c|troponin|vitamin|ferritin|hormone|psa|beta hcg|prolactin|cortisol|insulin)/i', $title)
    ) {
        return [
            'department_code' => 'special_chemistry',
            'department_name' => 'Special Chemistry',
            'department_title' => 'DEPARTMENT OF SPECIAL CHEMISTRY',
            'has_reference_ranges' => true,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    // 6. Chemical Pathology / Biochemistry / Chemistry
    if (in_array(strtolower($cat), ['biochemistry', 'chemistry', 'chemical pathology', 'clinical pathology'], true)
        || preg_match('/(chemistry|biochemistry|lft|rft|lipid|glucose|sugar|urea|creatinine|bilirubin|electrolytes|uric acid|alt|ast|alp)/i', $title)
    ) {
        return [
            'department_code' => 'chemistry',
            'department_name' => 'Chemical Pathology',
            'department_title' => 'DEPARTMENT OF CHEMICAL PATHOLOGY',
            'has_reference_ranges' => true,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    // 7. Serology
    if (in_array(strtolower($cat), ['serology'], true)
        || preg_match('/(serology|elisa|hcv|hbsag|hiv|vdrl|widal|typhidot|ra factor|crp|aso)/i', $title)
    ) {
        return [
            'department_code' => 'serology',
            'department_name' => 'Serology',
            'department_title' => 'DEPARTMENT OF SEROLOGY & IMMUNOLOGY',
            'has_reference_ranges' => true,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    if (preg_match('/\b(uce|urine|stool|semen|fluid)\b/i', $title)) {
        return [
            'department_code' => 'clinical_pathology',
            'department_name' => 'Clinical Pathology',
            'department_title' => 'DEPARTMENT OF CLINICAL PATHOLOGY',
            'has_reference_ranges' => true,
            'is_imaging' => false,
            'is_microbiology' => false,
        ];
    }

    $isNonDeptCat = ($cat === '' || preg_match('/^(report profile|profile|package|general|other)$/i', $cat));
    $rawCat = $isNonDeptCat ? 'Pathology' : $cat;
    return [
        'department_code' => 'pathology',
        'department_name' => $rawCat,
        'department_title' => department_report_heading($rawCat),
        'has_reference_ranges' => true,
        'is_imaging' => false,
        'is_microbiology' => false,
    ];
}

/**
 * Determine whether a test belongs to Radiology/Imaging (Ultrasound, X-Ray, ECG, CT Scan)
 * that should be rendered as a full-page narrative report without lab reference columns.
 */
function is_narrative_imaging_test(string $testName, ?string $category = null): bool
{
    $info = get_test_department_info($testName, $category);
    return !empty($info['is_imaging']);
}

/**
 * One-time catalog setup: keep graphs on for tests that already printed graphs,
 * and leave every other test unchecked so staff can add tests themselves.
 */
function ensure_graph_catalog_ready(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $cols = array_column(db()->fetchAll('SHOW COLUMNS FROM tests'), 'Field');
        if (!in_array('show_graph', $cols, true)) {
            db()->execute('ALTER TABLE tests ADD COLUMN show_graph TINYINT(1) NOT NULL DEFAULT 0');
        }

        db()->execute(
            "CREATE TABLE IF NOT EXISTS graph_settings_meta (
                id TINYINT NOT NULL PRIMARY KEY,
                catalog_ready TINYINT(1) NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $meta = db()->fetchOne('SELECT catalog_ready FROM graph_settings_meta WHERE id = 1');
        if ($meta && (int)($meta['catalog_ready'] ?? 0) === 1) {
            return;
        }

        $tests = db()->fetchAll('SELECT id, name FROM tests');
        foreach ($tests as $t) {
            $name = (string)($t['name'] ?? '');
            $on = is_graph_eligible_test($name, $name) ? 1 : 0;
            db()->execute('UPDATE tests SET show_graph = :sg WHERE id = :id', [
                'sg' => $on,
                'id' => (string)$t['id'],
            ]);
        }

        db()->execute(
            'INSERT INTO graph_settings_meta (id, catalog_ready) VALUES (1, 1)
             ON DUPLICATE KEY UPDATE catalog_ready = 1'
        );
    } catch (\Throwable $ignored) {
    }
}

/**
 * Determine whether a given test or biomarker is eligible for the vertical ladder graphical report.
 */
function is_graph_eligible_test(string $testTitle, string $paramName): bool
{
    $combined = strtoupper($testTitle . ' ' . $paramName);

    // 1. Lipid Profile
    if (str_contains($combined, 'LIPID')
        || str_contains($combined, 'CHOLESTEROL')
        || str_contains($combined, 'TRIGLYCERIDE')
        || str_contains($combined, 'HDL')
        || str_contains($combined, 'LDL')
        || str_contains($combined, 'VLDL')
    ) {
        return true;
    }

    // 2. RFTS (Renal / Kidney Function Tests)
    if (str_contains($combined, 'RFT')
        || str_contains($combined, 'RENAL')
        || str_contains($combined, 'KIDNEY')
        || str_contains($combined, 'CREATININE')
        || str_contains($combined, 'UREA')
        || str_contains($combined, 'BUN')
        || str_contains($combined, 'URIC ACID')
        || str_contains($combined, 'URATE')
    ) {
        return true;
    }

    // 3. LFTS (Liver Function Tests)
    if (str_contains($combined, 'LFT')
        || str_contains($combined, 'LIVER')
        || str_contains($combined, 'HEPATIC')
        || str_contains($combined, 'BILIRUBIN')
        || str_contains($combined, 'SGPT')
        || str_contains($combined, 'ALT')
        || str_contains($combined, 'SGOT')
        || str_contains($combined, 'AST')
        || str_contains($combined, 'ALKALINE PHOSPHATASE')
        || str_contains($combined, 'ALP')
        || str_contains($combined, 'TOTAL PROTEIN')
        || str_contains($combined, 'ALBUMIN')
        || str_contains($combined, 'GLOBULIN')
        || str_contains($combined, 'A/G RATIO')
    ) {
        return true;
    }

    // 4. HbA1c
    if (str_contains($combined, 'HBA1C')
        || str_contains($combined, 'GLYCATED')
        || str_contains($combined, 'A1C')
        || str_contains($combined, 'AVERAGE GLUCOSE')
        || str_contains($combined, 'EAG')
    ) {
        return true;
    }

    // 5. Thyroid Profile (TFTs)
    if (str_contains($combined, 'THYROID')
        || str_contains($combined, 'TFT')
        || str_contains($combined, 'TSH')
        || str_contains($combined, 'FT3')
        || str_contains($combined, 'FT4')
        || str_contains($combined, 'FREE T3')
        || str_contains($combined, 'FREE T4')
        || str_contains($combined, 'TOTAL T3')
        || str_contains($combined, 'TOTAL T4')
        || preg_match('/\bT3\b|\bT4\b/', $combined)
    ) {
        return true;
    }

    // 6. Electrolytes
    if (str_contains($combined, 'ELECTROLYTE')
        || str_contains($combined, 'SODIUM')
        || str_contains($combined, 'POTASSIUM')
        || str_contains($combined, 'CHLORIDE')
        || str_contains($combined, 'CALCIUM')
        || str_contains($combined, 'BICARBONATE')
        || preg_match('/\bNA\b|\bK\b|\bCL\b|\bCA\b|\bHCO3\b/', $combined)
    ) {
        return true;
    }

    // 7. ELISA (HCV, HBV/HBsAg, HIV, HEV)
    if (str_contains($combined, 'ELISA')
        || str_contains($combined, 'HCV')
        || str_contains($combined, 'HEV')
        || str_contains($combined, 'HBSAG')
        || str_contains($combined, 'HBV')
        || str_contains($combined, 'HIV')
        || str_contains($combined, 'S/CO')
        || str_contains($combined, 'INDEX')
        || str_contains($combined, 'COI')
        || str_contains($combined, 'CUTOFF')
    ) {
        return true;
    }

    return false;
}

/**
 * Render clinical vertical ladder chart report matching visual layout in reference image.
 * Features:
 * - Left column: Parameter title & formatted interpretation ranges
 * - Middle column: Vertical ladder scale with horizontal grid lines, value marker badge, and normal/high legend
 * - Right column: Large prominent numeric readout with unit
 */
function render_parameter_gauge(
    string $paramName,
    float $numVal,
    string $unit,
    string $rangeRaw,
    string $flag,
    string $subText
): string {
    $paramLower = strtolower($paramName);
    $flagLower = strtolower($flag);
    $rangeStr = trim($rangeRaw);

    $minScale = 0.0;
    $maxScale = 100.0;
    $ticks = [];
    $isLow = false;
    $isHigh = false;
    $normalText = '';
    $lowText = '';
    $highText = '';
    $defaultSubText = '';

    // 1. Total Cholesterol
    if (str_contains($paramLower, 'cholesterol') && !str_contains($paramLower, 'hdl') && !str_contains($paramLower, 'ldl') && !str_contains($paramLower, 'ratio')) {
        $maxScale = max(250.0, ceil($numVal / 50.0) * 50.0);
        $step = $maxScale / 5.0;
        $ticks = [$maxScale, $maxScale - $step, $maxScale - ($step * 2), $maxScale - ($step * 3), $maxScale - ($step * 4), 0.0];
        $isHigh = $numVal >= 200.0;
        $normalText = 'Less Than 200.00';
        $highText = '> 200.00';
        $defaultSubText = "Less than : 200 (Desirable)\n200 - 239 : (Borderline High)\nMore than: 240 (High)";
    }
    // 2. Triglycerides
    elseif (str_contains($paramLower, 'triglyceride')) {
        $maxScale = max(350.0, ceil($numVal / 50.0) * 50.0);
        $step = 50.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal >= 200.0;
        $normalText = 'Less Than 200.00';
        $highText = '> 200.00';
        $defaultSubText = "Adults < 65 Years : < 200\nAdults > 65 Years : < 365";
    }
    // 3. HDL (Cholesterol)
    elseif (str_contains($paramLower, 'hdl')) {
        $maxScale = 40.0;
        $ticks = [40.0, 30.0, 20.0, 10.0, 0.0];
        $isLow = $numVal < 45.0;
        $isHigh = $numVal > 65.0;
        $normalText = '45.00 - 65.00';
        $lowText = '< 45.00';
        $highText = '> 65.00';
        $defaultSubText = "Male : 35 - 55\nFemale : 45 - 65\n- Without known Coronary Artery Disease More than\nOr Equal to 55: DESIRABLE\n- With known Coronary Artery Disease Less than\nOr Equal to 35: OPTIMAL";
    }
    // 4. LDL (Cholesterol)
    elseif (str_contains($paramLower, 'ldl') && !str_contains($paramLower, 'vldl')) {
        $maxScale = max(140.0, ceil($numVal / 20.0) * 20.0);
        $step = 20.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal >= 150.0;
        $normalText = 'Less Than 150.00';
        $highText = '> 150.00';
        $defaultSubText = "Desirable : < 130 (< 99 for patients with CHD)\nBorderline : 130-159\nHigh Risk : = 160";
    }
    // 5. VLDL Cholesterol
    elseif (str_contains($paramLower, 'vldl')) {
        $maxScale = max(60.0, ceil($numVal / 10.0) * 10.0);
        $step = 10.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal >= 40.0;
        $normalText = '5.00 - 40.00';
        $highText = '> 40.00';
        $defaultSubText = "Normal Range : 5.00 - 40.00 mg/dL\nHigh Level : > 40.00 mg/dL";
    }
    // 6. Creatinine (RFT)
    elseif (str_contains($paramLower, 'creatinine')) {
        $maxScale = max(3.0, ceil($numVal * 2.0) / 2.0);
        $ticks = [$maxScale, $maxScale - 0.5, $maxScale - 1.0, $maxScale - 1.5, $maxScale - 2.0, $maxScale - 2.5, 0.0];
        $isLow = $numVal < 0.6;
        $isHigh = $numVal > 1.2;
        $normalText = '0.60 - 1.20';
        $lowText = '< 0.60';
        $highText = '> 1.20';
        $defaultSubText = "Normal Male : 0.70 - 1.30 mg/dL\nNormal Female : 0.50 - 1.10 mg/dL\nImpaired Renal Function : > 1.20 mg/dL";
    }
    // 7. Urea / Blood Urea / BUN (RFT)
    elseif (str_contains($paramLower, 'urea') || str_contains($paramLower, 'bun')) {
        $isBun = str_contains($paramLower, 'bun');
        if ($isBun) {
            $maxScale = max(40.0, ceil($numVal / 10.0) * 10.0);
            $ticks = [$maxScale, $maxScale - 10, $maxScale - 20, $maxScale - 30, 0.0];
            $isHigh = $numVal > 20.0;
            $normalText = '7.00 - 20.00';
            $highText = '> 20.00';
            $defaultSubText = "Normal Range : 7.00 - 20.00 mg/dL\nElevated BUN : > 20.00 mg/dL";
        } else {
            $maxScale = max(100.0, ceil($numVal / 20.0) * 20.0);
            $ticks = [$maxScale, $maxScale - 20, $maxScale - 40, $maxScale - 60, $maxScale - 80, 0.0];
            $isHigh = $numVal > 45.0;
            $normalText = '15.00 - 45.00';
            $highText = '> 45.00';
            $defaultSubText = "Normal Range : 15.00 - 45.00 mg/dL\nElevated Urea (Azotemia) : > 45.00 mg/dL";
        }
    }
    // 8. Uric Acid (RFT)
    elseif (str_contains($paramLower, 'uric')) {
        $maxScale = max(12.0, ceil($numVal / 2.0) * 2.0);
        $ticks = [$maxScale, $maxScale - 2, $maxScale - 4, $maxScale - 6, $maxScale - 8, $maxScale - 10, 0.0];
        $isHigh = $numVal > 7.2;
        $normalText = '3.50 - 7.20';
        $highText = '> 7.20';
        $defaultSubText = "Male : 3.50 - 7.20 mg/dL\nFemale : 2.60 - 6.00 mg/dL\nHyperuricemia : > 7.20 mg/dL";
    }
    // 9. SGPT / ALT (LFT)
    elseif (str_contains($paramLower, 'sgpt') || str_contains($paramLower, 'alt')) {
        $maxScale = max(150.0, ceil($numVal / 25.0) * 25.0);
        $step = 25.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal > 45.0;
        $normalText = 'Less Than 45.00';
        $highText = '> 45.00';
        $defaultSubText = "Normal : Up to 45.00 U/L\nBorderline Elevated : 46.00 - 80.00\nMarkedly High : > 80.00 U/L";
    }
    // 10. SGOT / AST (LFT)
    elseif (str_contains($paramLower, 'sgot') || str_contains($paramLower, 'ast')) {
        $maxScale = max(120.0, ceil($numVal / 20.0) * 20.0);
        $step = 20.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal > 40.0;
        $normalText = 'Less Than 40.00';
        $highText = '> 40.00';
        $defaultSubText = "Normal : Up to 40.00 U/L\nElevated Level : > 40.00 U/L";
    }
    // 11. Bilirubin (Total / Direct / Indirect - LFT)
    elseif (str_contains($paramLower, 'bilirubin')) {
        $maxScale = max(3.0, ceil($numVal * 2.0) / 2.0);
        $ticks = [$maxScale, $maxScale - 0.5, $maxScale - 1.0, $maxScale - 1.5, $maxScale - 2.0, $maxScale - 2.5, 0.0];
        $isHigh = $numVal > 1.2;
        $normalText = '0.20 - 1.20';
        $highText = '> 1.20';
        $defaultSubText = "Normal Range : 0.20 - 1.20 mg/dL\nJaundice / Hyperbilirubinemia : > 1.20 mg/dL";
    }
    // 12. Alkaline Phosphatase / ALP (LFT)
    elseif (str_contains($paramLower, 'alkaline') || str_contains($paramLower, 'alp')) {
        $maxScale = max(350.0, ceil($numVal / 50.0) * 50.0);
        $step = 50.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal > 306.0;
        $normalText = '65.00 - 306.00';
        $highText = '> 306.00';
        $defaultSubText = "Normal Adults : 65.00 - 306.00 U/L\nElevated (Biliary / Bone) : > 306.00 U/L";
    }
    // 13. Total Protein / Albumin / Globulin (LFT)
    elseif (str_contains($paramLower, 'albumin') || str_contains($paramLower, 'protein') || str_contains($paramLower, 'globulin')) {
        $maxScale = 10.0;
        $ticks = [10.0, 8.0, 6.0, 4.0, 2.0, 0.0];
        $isLow = $numVal < 3.5;
        $isHigh = $numVal > 8.3;
        $normalText = '3.50 - 5.50';
        $lowText = '< 3.50';
        $highText = '> 5.50';
        $defaultSubText = "Albumin Normal : 3.50 - 5.50 g/dL\nTotal Protein : 6.00 - 8.30 g/dL";
    }
    // 14. HbA1c
    elseif (str_contains($paramLower, 'hba1c') || str_contains($paramLower, 'glycated') || str_contains($paramLower, 'a1c')) {
        $maxScale = max(14.0, ceil($numVal / 2.0) * 2.0);
        $step = 2.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isHigh = $numVal >= 6.5;
        $isLow = false;
        $normalText = 'Less Than 5.70 %';
        $highText = 'Diabetes >= 6.50 %';
        $defaultSubText = "Less than 5.7 % : Normal (Non-diabetic)\n5.7 - 6.4 % : Prediabetes (Borderline)\n6.5 % or More : Diabetes Mellitus";
    }
    // 15. TSH (Thyroid)
    elseif (str_contains($paramLower, 'tsh')) {
        $maxScale = max(8.0, ceil($numVal / 2.0) * 2.0);
        $step = 2.0;
        $ticks = [];
        for ($t = $maxScale; $t >= 0.0; $t -= $step) {
            $ticks[] = $t;
        }
        $isLow = $numVal < 0.40;
        $isHigh = $numVal > 4.20;
        $normalText = '0.40 - 4.20';
        $lowText = '< 0.40';
        $highText = '> 4.20';
        $defaultSubText = "Euthyroid (Normal) : 0.40 - 4.20 uIU/mL\nHyperthyroidism : < 0.40 uIU/mL\nHypothyroidism : > 4.20 uIU/mL";
    }
    // 16. Free T4 / Free T3 / Total T3 / Total T4 (Thyroid)
    elseif (str_contains($paramLower, 't3') || str_contains($paramLower, 't4')) {
        if (str_contains($paramLower, 'total t3') || (str_contains($paramLower, 't3') && !str_contains($paramLower, 'free') && $numVal > 20)) {
            $maxScale = max(250.0, ceil($numVal / 50.0) * 50.0);
            $ticks = [$maxScale, $maxScale - 50, $maxScale - 100, $maxScale - 150, $maxScale - 200, 0.0];
            $isLow = $numVal < 80.0;
            $isHigh = $numVal > 200.0;
            $normalText = '80.00 - 200.00';
            $lowText = '< 80.00';
            $highText = '> 200.00';
            $defaultSubText = "Normal Total T3 : 80.00 - 200.00 ng/dL";
        } elseif (str_contains($paramLower, 'total t4') || (str_contains($paramLower, 't4') && !str_contains($paramLower, 'free') && $numVal > 3.0)) {
            $maxScale = max(16.0, ceil($numVal / 4.0) * 4.0);
            $ticks = [$maxScale, $maxScale - 4, $maxScale - 8, $maxScale - 12, 0.0];
            $isLow = $numVal < 4.5;
            $isHigh = $numVal > 12.0;
            $normalText = '4.50 - 12.00';
            $lowText = '< 4.50';
            $highText = '> 12.00';
            $defaultSubText = "Normal Total T4 : 4.50 - 12.00 ug/dL";
        } else {
            $maxScale = max(3.0, ceil($numVal * 2.0) / 2.0);
            $ticks = [$maxScale, $maxScale - 0.5, $maxScale - 1.0, $maxScale - 1.5, $maxScale - 2.0, $maxScale - 2.5, 0.0];
            $isLow = $numVal < 0.8;
            $isHigh = $numVal > 1.8;
            $normalText = '0.80 - 1.80';
            $lowText = '< 0.80';
            $highText = '> 1.80';
            $defaultSubText = "Normal Euthyroid : 0.80 - 1.80 ng/dL\nLow Level : < 0.80 ng/dL\nHigh Level : > 1.80 ng/dL";
        }
    }
    // 17. Sodium / Na (Electrolytes)
    elseif (str_contains($paramLower, 'sodium') || preg_match('/\bna\b/', $paramLower)) {
        $minScale = 110.0;
        $maxScale = 160.0;
        $ticks = [160.0, 150.0, 140.0, 130.0, 120.0, 110.0];
        $isLow = $numVal < 135.0;
        $isHigh = $numVal > 145.0;
        $normalText = '135.00 - 145.00';
        $lowText = '< 135.00';
        $highText = '> 145.00';
        $defaultSubText = "Normal Range : 135.00 - 145.00 mEq/L\nHyponatremia : < 135.00 mEq/L\nHypernatremia : > 145.00 mEq/L";
    }
    // 18. Potassium / K (Electrolytes)
    elseif (str_contains($paramLower, 'potassium') || preg_match('/\bk\b/', $paramLower)) {
        $minScale = 0.0;
        $maxScale = 7.0;
        $ticks = [7.00, 6.00, 5.00, 4.00, 3.00, 2.00, 0.00];
        $isLow = $numVal < 3.5;
        $isHigh = $numVal > 5.1;
        $normalText = '3.50 - 5.10';
        $lowText = '< 3.50';
        $highText = '> 5.10';
        $defaultSubText = "Normal Range : 3.50 - 5.10 mEq/L\nHypokalemia : < 3.50 mEq/L\nHyperkalemia : > 5.10 mEq/L";
    }
    // 19. Chloride / Cl (Electrolytes)
    elseif (str_contains($paramLower, 'chloride') || preg_match('/\bcl\b/', $paramLower)) {
        $minScale = 70.0;
        $maxScale = 130.0;
        $ticks = [130.0, 115.0, 100.0, 85.0, 70.0];
        $isLow = $numVal < 96.0;
        $isHigh = $numVal > 108.0;
        $normalText = '96.00 - 108.00';
        $lowText = '< 96.00';
        $highText = '> 108.00';
        $defaultSubText = "Normal Range : 96.00 - 108.00 mEq/L";
    }
    // 20. Calcium (Electrolytes)
    elseif (str_contains($paramLower, 'calcium') || preg_match('/\bca\b/', $paramLower)) {
        $maxScale = 15.0;
        $ticks = [15.0, 12.0, 9.0, 6.0, 3.0, 0.0];
        $isLow = $numVal < 8.5;
        $isHigh = $numVal > 10.5;
        $normalText = '8.50 - 10.50';
        $lowText = '< 8.50';
        $highText = '> 10.50';
        $defaultSubText = "Normal Adults : 8.50 - 10.50 mg/dL";
    }
    // 21. ELISA Tests (HCV, HBsAg, HIV, HEV)
    elseif (str_contains($paramLower, 'elisa') || str_contains($paramLower, 'hcv') || str_contains($paramLower, 'hbsag') || str_contains($paramLower, 'hbv') || str_contains($paramLower, 'hiv') || str_contains($paramLower, 'hev') || str_contains($paramLower, 's/co') || str_contains($paramLower, 'coi')) {
        $maxScale = max(3.0, ceil($numVal * 2.0) / 2.0);
        $ticks = [$maxScale, $maxScale - 0.5, $maxScale - 1.0, $maxScale - 1.5, $maxScale - 2.0, $maxScale - 2.5, 0.0];
        $isHigh = $numVal >= 1.0;
        $normalText = 'Non-Reactive < 1.00';
        $highText = 'Reactive > 1.00';
        $defaultSubText = "Non-Reactive (Negative) : < 1.00 S/CO\nGreyzone / Borderline : 0.90 - 1.10\nReactive (Positive) : > 1.00 S/CO";
    }
    // 22. Generic Fallback (Dynamic parse from reference range)
    else {
        $rangeNumbers = [];
        if (preg_match_all('/([0-9]+(?:\.[0-9]+)?)/', $rangeStr, $m)) {
            $rangeNumbers = array_map('floatval', $m[1]);
        }
        if (count($rangeNumbers) >= 2) {
            $refMin = $rangeNumbers[0];
            $refMax = $rangeNumbers[1];
            $maxScale = max($refMax * 1.35, $numVal * 1.25);
            $minScale = 0.0;
            $ticks = [$maxScale, $maxScale * 0.8, $maxScale * 0.6, $maxScale * 0.4, $maxScale * 0.2, 0.0];
            $isLow = $numVal < $refMin;
            $isHigh = $numVal > $refMax;
            $normalText = number_format($refMin, 2) . ' - ' . number_format($refMax, 2);
            $lowText = '< ' . number_format($refMin, 2);
            $highText = '> ' . number_format($refMax, 2);
            $defaultSubText = "Reference Range : " . $rangeStr;
        } else {
            $maxScale = max(100.0, $numVal * 1.35);
            $minScale = 0.0;
            $ticks = [$maxScale, $maxScale * 0.75, $maxScale * 0.5, $maxScale * 0.25, 0.0];
            $isHigh = $flagLower === 'h';
            $isLow = $flagLower === 'l';
            $normalText = 'Ref: ' . $rangeStr;
            $highText = 'Elevated';
            $defaultSubText = "Reference Interval : " . $rangeStr;
        }
    }

    // Flag & Reference Range Evaluation (prioritizes test's configured reference range)
    $computedFlag = compute_result_flag((string)$numVal, $rangeStr);
    if ($computedFlag === 'H' || $flagLower === 'h' || $flagLower === 'critical') {
        $isHigh = true;
        $isLow = false;
    } elseif ($computedFlag === 'L' || $flagLower === 'l') {
        $isLow = true;
        $isHigh = false;
    }

    if ($isHigh) {
        $themeColor = '#dc2626'; // Red
    } elseif ($isLow) {
        $themeColor = '#d97706'; // Amber / Orange
    } else {
        $themeColor = '#16a34a'; // Green
    }

    $span = max(0.001, $maxScale - $minScale);
    $pct = max(6.0, min(94.0, (($numVal - $minScale) / $span) * 100.0));

    // Criteria html
    $actualSubText = $subText !== '' ? $subText : $defaultSubText;
    $criteriaLines = array_filter(array_map('trim', explode("\n", html_entity_decode($actualSubText, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    $criteriaHtml = '';
    foreach ($criteriaLines as $cl) {
        $criteriaHtml .= '<div>' . e($cl) . '</div>';
    }

    // Grid lines html
    $gridCount = count($ticks);
    $gridLinesHtml = '';
    foreach ($ticks as $idx => $t) {
        $topPct = $gridCount > 1 ? round(($idx / ($gridCount - 1)) * 100, 2) : 0;
        $tFormatted = number_format((float)$t, 2);
        $gridLinesHtml .= '<div style="position: absolute; left: 0; right: 0; top: ' . $topPct . '%; display: flex; align-items: center; pointer-events: none;">'
            . '<span style="width: 42px; text-align: right; font-size: var(--graph-small-size, 9px); color: #64748b; font-weight: 600; margin-right: 8px; flex-shrink: 0; transform: translateY(-50%);">' . $tFormatted . '</span>'
            . '<div style="flex: 1; height: 1px; background: #e2e8f0;"></div>'
            . '</div>';
    }

    // Legend html matching visual image
    if ($lowText !== '') {
        $legendHtml = '<span style="display:inline-flex;align-items:center;gap:5px;font-size:var(--graph-small-size, 9.5px);font-weight:600;color:#1e293b;"><span style="width:8px;height:8px;background:#16a34a;display:inline-block;"></span> Normal <i>' . e($normalText) . '</i></span>'
                    . '<span style="display:inline-flex;align-items:center;gap:5px;font-size:var(--graph-small-size, 9.5px);font-weight:600;color:#1e293b;"><span style="width:8px;height:8px;background:#d97706;display:inline-block;"></span> Low Level <i>' . e($lowText) . '</i></span>'
                    . '<span style="display:inline-flex;align-items:center;gap:5px;font-size:var(--graph-small-size, 9.5px);font-weight:600;color:#1e293b;"><span style="width:8px;height:8px;background:#dc2626;display:inline-block;"></span> High Level <i>' . e($highText) . '</i></span>';
    } else {
        $legendHtml = '<span style="display:inline-flex;align-items:center;gap:5px;font-size:var(--graph-small-size, 9.5px);font-weight:600;color:#1e293b;"><span style="width:8px;height:8px;background:#16a34a;display:inline-block;"></span> Normal <i>' . e($normalText) . '</i></span>'
                    . '<span style="display:inline-flex;align-items:center;gap:5px;font-size:var(--graph-small-size, 9.5px);font-weight:600;color:#1e293b;"><span style="width:8px;height:8px;background:#dc2626;display:inline-block;"></span> High Level <i>' . e($highText) . '</i></span>';
    }

    $paramNameEsc = e($paramName);
    $unitEsc = e($unit);

    $displayValBadge = (floor($numVal) == $numVal) ? (string)(int)$numVal : number_format($numVal, 1);
    $displayValRight = (floor($numVal) == $numVal && $numVal >= 10 && !str_contains($paramLower, 'ldl'))
        ? (string)(int)$numVal
        : (fmod($numVal, 1.0) == 0.0 && $numVal >= 10 && !str_contains($paramLower, 'ldl') ? (string)(int)$numVal : number_format($numVal, 2));

    return <<<HTML
<tr class="lab-report__gauge-row" style="border-bottom: 2px solid #cbd5e1; page-break-inside: avoid;">
    <td colspan="4" style="padding: 6px 4px 6px 4px !important;">
        <div style="display: grid; grid-template-columns: 28% 44% 28%; align-items: center; gap: 14px;">
            <!-- Column 1: Test Title & Clinical Interpretation -->
            <div>
                <div style="font-size: var(--graph-title-size, 13px); font-weight: 700; color: #1e293b; margin-bottom: 3px;">
                    {$paramNameEsc}
                </div>
                <div style="font-size: var(--graph-body-size, 11px); color: #334155; line-height: 1.45;">
                    {$criteriaHtml}
                </div>
            </div>

            <!-- Column 2: Vertical Ladder Chart & Reference Legend -->
            <div>
                <div style="position: relative; height: 70px; width: 100%; margin: 0 auto;">
                    <!-- Identifier on left (■ 2302) -->
                    <div style="position: absolute; left: 0; top: 50%; transform: translateY(-50%); font-size: var(--graph-body-size, 11px); font-weight: 700; color: #334155; display: flex; align-items: center; gap: 5px;">
                        <span style="display: inline-block; width: 6px; height: 6px; background: #000;"></span> 2302
                    </div>

                    <!-- Chart Grid (Ticks + Horizontal Gridlines) -->
                    <div style="margin-left: 52px; position: relative; height: 70px;">
                        {$gridLinesHtml}

                        <!-- Value Badge & Green Square Marker -->
                        <div style="position: absolute; left: 45%; bottom: {$pct}%; transform: translate(-50%, 50%); display: flex; flex-direction: column; align-items: center; z-index: 5;">
                            <span style="background: {$themeColor}; color: #ffffff; font-size: var(--graph-small-size, 9.5px); font-weight: 700; padding: 1px 5px; border-radius: 2px; box-shadow: 0 1px 3px rgba(0,0,0,0.25); white-space: nowrap;">
                                {$displayValBadge}
                            </span>
                            <span style="width: 5px; height: 5px; background: #16a34a; margin-top: 1px; display: block;"></span>
                        </div>
                    </div>
                </div>

                <!-- Bottom Legend matching image -->
                <div style="display: flex; justify-content: space-between; align-items: center; font-size: var(--graph-small-size, 9.5px); font-weight: 600; color: #1e293b; margin-top: 4px; padding-top: 2px;">
                    {$legendHtml}
                </div>
            </div>

            <!-- Column 3: Large Prominent Value Display -->
            <div style="text-align: right; padding-right: 12px;">
                <div style="font-size: var(--graph-value-size, 26px); font-weight: 700; color: {$themeColor}; line-height: 1; letter-spacing: -0.3px;">
                    {$displayValRight} <span style="font-size: var(--graph-body-size, 11px); font-weight: 600; color: {$themeColor}; margin-left: 2px;">{$unitEsc}</span>
                </div>
            </div>
        </div>
    </td>
</tr>
HTML;
}

/**
 * Build result table rows for one report page.
 */
function build_report_result_rows(
    array $resultLines,
    bool $isTwoColumn = false,
    bool $useGraph = true,
    array $settings = [],
    string $resultHeaderBox = '',
    string $resultDateStr = ''
): string
{
    $rows = '';
    $currentDept = null;
    $currentTestTitle = null;
    $currentSection = null;
    $showSirLegend = false;
    $colspan = $isTwoColumn ? 2 : 4;
    $uniqueDeptsOnPage = array_unique(array_filter(array_column($resultLines, 'department_name')));
    $showDeptSectionHeads = count($uniqueDeptsOnPage) > 1;

    // Cache or collect test-level methodologies
    $testMethodologies = [];
    foreach ($resultLines as $l) {
        $tt = trim((string)($l['test_title'] ?? ''));
        if ($tt !== '' && !empty($l['methodology']) && !isset($testMethodologies[$tt])) {
            $testMethodologies[$tt] = trim((string)$l['methodology']);
        }
    }

    $getMethodology = static function (string $title) use (&$testMethodologies): string {
        if ($title === '') {
            return '';
        }
        if (array_key_exists($title, $testMethodologies)) {
            return $testMethodologies[$title];
        }
        $meta = test_repo()->findByCode($title);
        $m = trim((string)($meta['methodology'] ?? ''));
        $testMethodologies[$title] = $m;
        return $m;
    };

    $renderMethodology = static function (string $text) use ($colspan): string {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $paras = preg_split('/\n\s*\n/', $text) ?: [$text];
        $methodologyHtml = '';
        foreach ($paras as $para) {
            $para = trim((string)$para);
            if ($para === '') continue;
            if (preg_match('/^([A-Za-z0-9\s\/\-_]+:)(.*)$/s', $para, $pm)) {
                $titlePart = trim($pm[1]);
                $contentPart = trim($pm[2] ?? '');
                $methodologyHtml .= '<div class="lab-report__methodology-heading">' . e($titlePart) . '</div>';
                if ($contentPart !== '') {
                    $methodologyHtml .= '<div class="lab-report__methodology-p">' . nl2br(e($contentPart)) . '</div>';
                }
            } else {
                $methodologyHtml .= '<div class="lab-report__methodology-p">' . nl2br(e($para)) . '</div>';
            }
        }
        if ($methodologyHtml === '') {
            return '';
        }
        return '<tr class="lab-report__methodology-row">
            <td colspan="' . $colspan . '">
                <div class="lab-report__methodology-box">
                    ' . $methodologyHtml . '
                </div>
            </td>
        </tr>';
    };

    $testRowCounts = [];
    foreach ($resultLines as $line) {
        $tt = trim((string)($line['test_title'] ?? ''));
        if ($tt === '') {
            continue;
        }
        $testRowCounts[$tt] = ($testRowCounts[$tt] ?? 0) + 1;
    }

    foreach ($resultLines as $line) {
        $deptName = trim((string)($line['department_name'] ?? ''));
        $testTitle = trim((string)($line['test_title'] ?? ''));
        $section = trim((string)($line['section'] ?? ''));
        $paramRaw = trim((string)($line['test'] ?? ''));
        $effectiveTitle = $testTitle !== '' ? $testTitle : $paramRaw;
        $isSingleLineTest = ($testTitle !== '' && ($testRowCounts[$testTitle] ?? 0) === 1);

        if ($testTitle !== '' && $testTitle !== $currentTestTitle) {
            // Render previous test's methodology before starting next test
            if ($currentTestTitle !== null) {
                $prevM = $getMethodology($currentTestTitle);
                if ($prevM !== '') {
                    $rows .= $renderMethodology($prevM);
                }
                // Spacer between tests
                $rows .= '<tr class="lab-report__test-gap"><td colspan="' . $colspan . '" style="height: 10px; padding: 0 !important; border: none !important;"></td></tr>';
                $rows .= '</tbody>';
            }
            $currentTestTitle = $testTitle;
            $currentSection = null;
            // Keep multi-parameter panels (Urine/UCE etc.) on one printed sheet when they fit.
            $rows .= '<tbody class="lab-report__test-block">';

            if ($showDeptSectionHeads && !$isSingleLineTest && $deptName !== '' && $deptName !== $currentDept) {
                $currentDept = $deptName;
                $rows .= '<tr class="lab-report__dept-head">'
                    . '<td colspan="' . $colspan . '" style="padding: 6px 2px 2px 2px !important; border: none !important; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em; color: #0f172a; border-bottom: 1px solid #cbd5e1 !important;">'
                    . e($deptName)
                    . '</td></tr>';
            }

            // Render clean panel banner only for multi-parameter tests (skip redundant heading on single-line tests)
            if (empty($line['is_imaging']) && !$isSingleLineTest) {
                $rows .= '<tr class="lab-report__test-head">'
                    . '<td colspan="' . $colspan . '" style="padding: 3px 2px 2px 2px !important; border: none !important;">'
                    . '<div class="lab-report__panel-banner" style="display: inline-block; border-top: 1.5px solid #000; border-bottom: 1.5px solid #000; margin: 2px 0 1px 0 !important; padding: 2px 4px !important;"><strong>' . e($effectiveTitle) . '</strong></div>'
                    . '</td>'
                    . '</tr>';
            }
        } elseif ($showDeptSectionHeads && !$isSingleLineTest && $deptName !== '' && $deptName !== $currentDept) {
            $currentDept = $deptName;
            $rows .= '<tr class="lab-report__dept-head">'
                . '<td colspan="' . $colspan . '" style="padding: 6px 2px 2px 2px !important; border: none !important; font-size: 11px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.05em; color: #0f172a; border-bottom: 1px solid #cbd5e1 !important;">'
                . e($deptName)
                . '</td></tr>';
        }

        if ($section !== '' && $section !== $currentSection) {
            $currentSection = $section;
            $rows .= '<tr class="lab-report__section-head"><td colspan="' . $colspan . '"><span style="display: inline-block; border-bottom: 1.5px solid #000; padding-bottom: 1px;">' . e($section) . '</span></td></tr>';
            if (preg_match('/antibiotic|sensitivity|culture/i', $section)) {
                $showSirLegend = true;
            }
        }

        $flagRaw = strtolower((string)($line['flag'] ?? ''));
        $resClass = 'lab-report__result';
        $arrow = '';
        $resultRaw = trim((string)($line['result'] ?? ''));
        if ($resultRaw === '-' || $resultRaw === '—' || $resultRaw === '') {
            $resVal = '—';
            $isPending = false;
        } else {
            $resVal = e($resultRaw);
            $isPending = strcasecmp($resultRaw, 'Pending') === 0;
        }

        $isCbc = preg_match('/\b(cbc|complete blood|haematology|hematology)\b/i', $testTitle . ' ' . $paramRaw);

        if ($isCbc) {
            if ($flagRaw === 'l') {
                $resClass .= ' lab-report__result--low';
                $arrow = ' <span class="lab-report__arrow lab-report__arrow--low">&darr;</span>';
            } elseif ($flagRaw === 'h') {
                $resClass .= ' lab-report__result--high';
                $arrow = ' <span class="lab-report__arrow lab-report__arrow--high">&uarr;</span>';
            } elseif ($flagRaw === 'critical') {
                $resClass .= ' lab-report__result--critical';
                $arrow = ' <span class="lab-report__arrow lab-report__arrow--critical">!</span>';
            } elseif (!$isPending && is_numeric($resultRaw)) {
                // In-range numeric result for CBC → green marker
                $arrow = ' <span class="lab-report__arrow lab-report__arrow--normal">&#10003;</span>';
            }
        } else {
            // Disabled & removed from every report except CBC (e.g. Urine, Chemistry, Serology)
            $arrow = '';
        }

        $unitVal = e($line['unit'] ?? '—');
        $rangeVal = e($line['range'] ?? '—');
        $paramName = e($paramRaw);

        $resNoteHtml = '';
        $resNote = trim((string)($line['result_note'] ?? ''));
        if ($resNote !== '') {
            $resNoteHtml = '<div class="lab-report__result-note">' . nl2br(e($resNote)) . '</div>';
        }

        if (!empty($line['is_imaging'])) {
            $studyTitle = $testTitle !== '' ? $testTitle : $paramRaw;
            $deptBanner = !empty($line['department_title']) ? $line['department_title'] : 'DEPARTMENT OF RADIOLOGY & DIAGNOSTIC IMAGING';
            $imagingText = ($resultRaw !== '' && $resultRaw !== '-' && $resultRaw !== '—') ? $resultRaw : 'Clinical imaging study recorded. Interpretation / report pending.';
            $rawUnit = trim((string)($line['unit'] ?? ''));
            if (preg_match('/^([0-9]+(?:\.[0-9]+)?)px$/', $rawUnit, $um)) {
                $numSz = (float)$um[1];
                // Limit font size to max 14px to guarantee 1-page fit
                $numSz = max(11.0, min(14.0, $numSz));
                $narrativeFontSize = $numSz . 'px';
            } else {
                $narrativeFontSize = 'var(--report-body-size, 13px)';
            }
            $rawRange = strtolower(trim((string)($line['range'] ?? 'left')));
            $narrativeAlign = in_array($rawRange, ['left', 'center', 'right', 'justify'], true) ? $rawRange : 'left';
            $renderedNarrative = render_narrative_markdown($imagingText);
            $rows .= '<tr class="lab-report__imaging-row">
                <td colspan="' . $colspan . '" style="padding: 2px 4px; border-bottom: none; vertical-align: top; text-align: ' . $narrativeAlign . ';">
                    <div style="text-align: center; border-bottom: 1.5px solid #0f172a; padding-bottom: 1px; margin-bottom: 3px;">
                        <strong style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.6px; color: #0f172a;">' . e($studyTitle) . '</strong>
                        <div style="font-size: 8.5px; color: #64748b; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; margin-top: 1px;">' . e($deptBanner) . '</div>
                    </div>
                    <div class="lab-report__imaging-narrative" style="font-size: ' . $narrativeFontSize . '; line-height: 1.35; padding: 2px 4px; font-family: var(--report-body-font, inherit); color: #0f172a; text-align: ' . $narrativeAlign . '; word-break: break-word;">' . $renderedNarrative . '</div>
                </td>
            </tr>';
            continue;
        }

        $testShowGraph = !empty($line['show_graph']);
        $isGraphEligible = $useGraph && $testShowGraph;
        $hasNumericVal = is_numeric($resultRaw) || (preg_match('/^([0-9]+(?:\.[0-9]+)?)/', $resultRaw, $nm) && (float)$nm[1] > 0);

        if ($isGraphEligible && $hasNumericVal && !$isTwoColumn) {
            $parsedNum = is_numeric($resultRaw) ? (float)$resultRaw : (float)$nm[1];
            $subText = (string)($line['sub_table'] ?? '');
            $rows .= render_parameter_gauge(
                $paramRaw,
                $parsedNum,
                (string)($line['unit'] ?? ''),
                (string)($line['range'] ?? ''),
                $flagRaw,
                $subText
            );
            continue;
        }

        if ($isTwoColumn) {
            // Microbiology / Narrative Pathology without Reference Ranges or Units
            $rows .= '<tr>
                <td class="lab-report__param-cell" style="width: 30%; font-weight: 700;">' . $paramName . '</td>
                <td class="' . $resClass . '" style="width: 70%; text-align: left;">' . $resVal . $arrow . $resNoteHtml . '</td>
            </tr>';
        } else {
            // Multi-column pathology table
            if (empty($line['has_ref_range'])) {
                // If a test without reference ranges (e.g. Microbiology) is in a general lab table, span result over range/unit
                $rows .= '<tr>
                    <td class="lab-report__param-cell">' . $paramName . '</td>
                    <td colspan="3" class="' . $resClass . '" style="text-align: left;">' . $resVal . $arrow . $resNoteHtml . '</td>
                </tr>';
            } else {
                $rows .= '<tr>
                    <td class="lab-report__param-cell">' . $paramName . '</td>
                    <td class="lab-report__range-cell">' . $rangeVal . '</td>
                    <td class="lab-report__unit-cell">' . $unitVal . '</td>
                    <td class="' . $resClass . '"><div style="width: 143px; text-align: center;">' . $resVal . $arrow . $resNoteHtml . '</div></td>
                </tr>';
            }
        }

        if (!empty($line['sub_table'])) {
            $subText = trim((string)$line['sub_table']);
            $currentMeth = $getMethodology($testTitle);
            $isDuplicateOfTestMeth = $currentMeth !== '' && (
                $subText === $currentMeth
                || strcasecmp(substr($subText, 0, 50), substr($currentMeth, 0, 50)) === 0
            );

            if (!$isDuplicateOfTestMeth) {
                $isMethodology = preg_match('/methodolog|comment|interpretation|principle|note\s*:/i', $subText)
                    || strlen($subText) > 200
                    || preg_match('/\.\s+[A-Z]/', $subText);

                if ($isMethodology) {
                    $rows .= $renderMethodology($subText);
                } else {
                    $subLines = explode("\n", $subText);
                    $subRowsHtml = '';
                    foreach ($subLines as $sl) {
                        $parts = explode(':', $sl, 2);
                        if (count($parts) === 2) {
                            $subRowsHtml .= '<tr><td>' . e(trim($parts[0])) . '</td><td>' . e(trim($parts[1])) . '</td></tr>';
                        }
                    }
                    if ($subRowsHtml !== '') {
                        $subTitle = $isTwoColumn ? 'Antibiotic Sensitivity / Antimicrobial Susceptibility' : 'Reference Criteria';
                        $subHead1 = $isTwoColumn ? 'Antimicrobial Agent' : 'Criteria / Parameter';
                        $subHead2 = $isTwoColumn ? 'Susceptibility' : 'Reference Range';
                        $rows .= '<tr class="lab-report__subtable-row">
                            <td colspan="' . $colspan . '">
                                <div class="lab-report__subtable-wrap">
                                    <span class="lab-report__subtable-title">' . e($subTitle) . '</span>
                                    <table class="lab-report__subtable">
                                        <thead><tr><th>' . e($subHead1) . '</th><th>' . e($subHead2) . '</th></tr></thead>
                                        <tbody>' . $subRowsHtml . '</tbody>
                                    </table>
                                </div>
                            </td>
                        </tr>';
                    }
                }
            }
        }
    }

    // Render methodology for the last test
    if ($currentTestTitle !== null) {
        $lastM = $getMethodology($currentTestTitle);
        if ($lastM !== '') {
            $rows .= $renderMethodology($lastM);
        }
        $rows .= '</tbody>';
    }

    if ($showSirLegend) {
        $rows .= '<tbody><tr class="lab-report__legend-row"><td colspan="' . $colspan . '">'
            . '<div class="lab-report__sir-legend">S = Sensitive &nbsp;|&nbsp; I = Intermediate &nbsp;|&nbsp; R = Resistant</div>'
            . '</td></tr></tbody>';
    }

    if ($rows === '') {
        $rows = '<tbody><tr><td colspan="' . $colspan . '" class="lab-report__empty">No entered test results to display. Pending tests will appear once results are entered.</td></tr></tbody>';
    }

    return $rows;
}

/**
 * One physical report sheet.
 * Page 1: full letterhead + patient info.
 * Page 2+: slim continuation bar only (no full patient block again).
 */
function render_report_sheet(
    array $settings,
    array $patient,
    array $resultLines,
    ?array $entry,
    string $reportTitle,
    array $signatories,
    string $specimen,
    int $pageIndex,
    int $totalPages,
    bool $forceBreakAfter,
    array $options = []
): string {
    $labAddress = e($settings['address'] ?? '');
    $labPhone = e($settings['phone'] ?? '');
    $labEmail = e($settings['email'] ?? '');
    $labNoRaw = (string)($entry['lab_no'] ?? '');

    $isAllImaging = !empty($resultLines) && array_reduce($resultLines, static function($carry, $l) {
        return $carry && !empty($l['is_imaging']);
    }, true);

    $isAllMicrobiology = !empty($resultLines) && array_reduce($resultLines, static function($carry, $l) {
        return $carry && !empty($l['is_microbiology']);
    }, true);

    $allNoRefRange = !empty($resultLines) && array_reduce($resultLines, static function($carry, $l) {
        return $carry && empty($l['has_ref_range']);
    }, true);

    $isTwoColumn = !$isAllImaging && ($isAllMicrobiology || $allNoRefRange);

    // Dynamic Sheet Department Title
    $deptNames = array_values(array_unique(array_filter(array_column($resultLines, 'department_name'))));
    if (count($deptNames) === 1) {
        $onlyDept = reset($deptNames);
        if ($isAllImaging) {
            $deptTitles = array_values(array_unique(array_filter(array_column($resultLines, 'department_title'))));
            $sheetTitle = !empty($deptTitles) ? reset($deptTitles) : $onlyDept;
        } else {
            $sheetTitle = $onlyDept;
        }
    } elseif (count($deptNames) > 1) {
        $sheetTitle = implode(' / ', $deptNames);
    } elseif ($isAllImaging) {
        $sheetTitle = 'ULTRASOUND / RADIOLOGY';
    } elseif ($isAllMicrobiology) {
        $sheetTitle = 'MICROBIOLOGY';
    } else {
        $sheetTitle = ($reportTitle !== '' && $reportTitle !== 'DEPARTMENT OF LABORATORY MEDICINE') ? $reportTitle : 'DIAGNOSTIC REPORT';
    }
    $title = e(strtoupper($sheetTitle));

    $resultDate = e(format_date_report(null));
    $useGraph = $options['graph_mode'] ?? true;

    $repDateTimeStr = '';
    if (!$isAllImaging) {
        $repIso = $entry['reported_at'] ?? $entry['updated_at'] ?? null;
        $repTs = $repIso ? strtotime((string)$repIso) : time();
        $repDateTimeStr = date('d-M-y   g:i A', $repTs ?: time());
    }

    $rows = build_report_result_rows($resultLines, $isTwoColumn, $useGraph, $settings, '', $repDateTimeStr);
    $pageLabel = 'Page ' . $pageIndex . ' of ' . max(1, $totalPages);
    $breakClass = $forceBreakAfter ? ' lab-report--page-break' : '';
    $isFirstPage = $pageIndex <= 1;
    $isLastPage = $pageIndex >= $totalPages;

    $brandBlock = render_document_top_header_with_qr($settings, $labNoRaw);
    $metaBlock = build_patient_document_meta($patient, $entry, 'report');
    $titleWrapHtml = '';
    if ($title !== '' && empty($settings['hide_report_title_bar'])) {
        $titleWrapHtml = <<<HTML
        <div class="lab-report__title-wrap">
            <h2 class="lab-report__title">{$title}</h2>
        </div>
        HTML;
    }
    $headerHtml = <<<HTML
    <header class="lab-report__header">
        {$brandBlock}
        {$metaBlock}
        {$titleWrapHtml}
    </header>
    HTML;

    // No "Note: lab values..." line — only interpret disclaimer + Get well soon footer
    $noteHtml = '';

    $footerBlock = '';
    $credit = '';
    $addrLine = trim($labAddress . ($labPhone !== '' ? '  ·  ' . $labPhone : '') . ($labEmail !== '' ? '  ·  ' . $labEmail : ''));
    $contactBar = $addrLine !== '' ? '<div class="lab-report__contact-bar">' . $addrLine . '</div>' : '';

    if ($isAllImaging) {
        // --- DIAGNOSTIC CENTER & IMAGING FOOTER ---
        // 1. Signatories: Consultant Radiologist / Sonologist / Cardiologist
        $imagingSigs = setting_repo()->getSignatories($settings['organization_id'] ?? 'ORG-001', 'imaging');
        $repDoc = trim((string)($entry['reporting_doctor'] ?? ''));
        $repQuals = trim((string)($entry['reporting_doctor_quals'] ?? ''));
        $repDesig = trim((string)($entry['reporting_doctor_desig'] ?? ''));
        if ($repDoc !== '') {
            $matchedSig = null;
            foreach ($imagingSigs as $isig) {
                if (strcasecmp((string)($isig['name'] ?? ''), $repDoc) === 0) {
                    $matchedSig = $isig;
                    break;
                }
            }
            if ($matchedSig) {
                if ($repQuals !== '') $matchedSig['qualifications'] = $repQuals;
                if ($repDesig !== '') $matchedSig['designation'] = $repDesig;
                $imagingSigs = [$matchedSig];
            } else {
                $imagingSigs = [
                    [
                        'name' => $repDoc,
                        'qualifications' => $repQuals !== '' ? $repQuals : 'M.B.B.S, F.C.P.S (Radiology)',
                        'designation' => $repDesig !== '' ? $repDesig : 'Consultant Radiologist & Sonologist',
                    ]
                ];
            }
        } elseif (empty($imagingSigs)) {
            $fallbackDoc = trim((string)($entry['doctor'] ?? ''));
            if ($fallbackDoc !== '' && !preg_match('/walk-in|self/i', $fallbackDoc)) {
                $imagingSigs = [
                    [
                        'name' => $fallbackDoc,
                        'qualifications' => 'M.B.B.S, F.C.P.S (Radiology)',
                        'designation' => 'Consultant Radiologist / Sonologist',
                    ]
                ];
            } else {
                $imagingSigs = [
                    [
                        'name' => 'Dr. Imran Sheikh',
                        'qualifications' => 'M.B.B.S, F.C.P.S (Radiology)',
                        'designation' => 'Consultant Radiologist & Sonologist',
                    ]
                ];
            }
        }
        $signatoriesHtml = render_report_signatories($imagingSigs);

        // 2. Clinical disclaimer — configured text always wins over hard-coded defaults
        $configuredDisclaimer = trim((string)($settings['imaging_disclaimer'] ?? ''));
        $imagingMsg = trim((string)($settings['imaging_footer'] ?? ''));
        $sheetTitleUpper = strtoupper($sheetTitle);
        if ($configuredDisclaimer !== '') {
            $disclaimerText = $configuredDisclaimer;
        } elseif ($imagingMsg !== '') {
            // Client configured the imaging footer as their report footer — do not bury it under a system default.
            $disclaimerText = '';
        } elseif (str_contains($sheetTitleUpper, 'ULTRASOUND') || str_contains($sheetTitleUpper, 'ULTRASONOGRAPHY')) {
            $disclaimerText = 'Sonographic findings are an operator-dependent diagnostic aid and must be correlated with clinical history, laboratory findings, and physical examination. Electronically verified report — not valid for medico-legal proceedings.';
        } elseif (str_contains($sheetTitleUpper, 'CARDIOLOGY') || str_contains($sheetTitleUpper, 'ECG') || str_contains($sheetTitleUpper, 'ECHOCARDIOGRAPHY')) {
            $disclaimerText = 'Electrocardiographic & Echocardiographic interpretations reflect status at the time of recording and must be clinically evaluated in context of patient hemodynamics. Electronically verified report.';
        } elseif (str_contains($sheetTitleUpper, 'MRI') || str_contains($sheetTitleUpper, 'CT SCAN')) {
            $disclaimerText = 'Advanced cross-sectional imaging interpretations are diagnostic opinions and should be correlated with clinical presentation. Electronically verified report — not valid for medico-legal proceedings unless stamped.';
        } else {
            $disclaimerText = 'Diagnostic imaging findings are an aid to clinical diagnosis and must be correlated with patient\'s clinical history. Electronically verified report — not valid for medico-legal proceedings unless stamped.';
        }
        $disclaimer = $disclaimerText !== ''
            ? '<p class="lab-report__disclaimer lab-report__disclaimer--imaging">' . e($disclaimerText) . '</p>'
            : '';

        // 3. Imaging footer note (configured branding footer)
        if ($imagingMsg !== '') {
            $footerBlock = '<p class="lab-report__lab-note lab-report__lab-note--imaging text-center text-xs text-slate-500 mt-1">' . e($imagingMsg) . '</p>';
        }
    } else {
        // --- LABORATORY MEDICINE FOOTER ---
        // 1. Signatories: Pathology & Laboratory Signatories
        $repDoc = trim((string)($entry['reporting_doctor'] ?? ''));
        $repQuals = trim((string)($entry['reporting_doctor_quals'] ?? ''));
        $repDesig = trim((string)($entry['reporting_doctor_desig'] ?? ''));
        if ($repDoc !== '') {
            $matchedSig = null;
            foreach ($signatories as $lsig) {
                if (strcasecmp((string)($lsig['name'] ?? ''), $repDoc) === 0) {
                    $matchedSig = $lsig;
                    break;
                }
            }
            if ($matchedSig) {
                if ($repQuals !== '') $matchedSig['qualifications'] = $repQuals;
                if ($repDesig !== '') $matchedSig['designation'] = $repDesig;
                $signatories = [$matchedSig];
            } else {
                $signatories = [
                    [
                        'name' => $repDoc,
                        'qualifications' => $repQuals !== '' ? $repQuals : 'Consultant Pathologist',
                        'designation' => $repDesig !== '' ? $repDesig : 'Reporting Consultant',
                    ]
                ];
            }
        }
        $signatoriesHtml = render_report_signatories($signatories);

        // 2. Laboratory disclaimer
        $disclaimer = '<p class="lab-report__disclaimer">All laboratory results should be interpreted and correlated clinically by an attending physician. Electronically verified lab report — not valid for legal proceedings unless stamped®</p>';

        // 3. Laboratory footer message
        $labFooterMsg = trim((string)($settings['footer'] ?? ''));
        if ($labFooterMsg !== '' && !preg_match('/electronically verified|queries call reception/i', $labFooterMsg)) {
            $footerBlock = '<p class="lab-report__lab-note text-center text-xs text-slate-500 mt-1">' . e($labFooterMsg) . '</p>';
        }
    }
    $customFooterHtml = '';
    if (!empty($settings['has_footer_image']) && !empty($settings['footer_image_url'])) {
        $fLayout = $settings['footer_layout'] ?? null;
        if (is_string($fLayout) && $fLayout !== '') {
            $fLayout = json_decode($fLayout, true);
        }
        $fCanvasH = max(35, min(220, (int)($fLayout['canvas_h'] ?? 70)));
        $fImgConf = $fLayout['image'] ?? [];
        $fXPct = isset($fImgConf['x_pct']) ? (float)$fImgConf['x_pct'] : 0.0;
        $fY = max(0, (int)($fImgConf['y'] ?? 0));
        $fWPct = isset($fImgConf['w_pct']) ? (float)$fImgConf['w_pct'] : 100.0;
        $fH = max(20, (int)($fImgConf['h'] ?? 60));

        $customFooterHtml = '<div class="lab-report__footer-custom" style="position:relative;height:' . $fCanvasH . 'px;min-height:' . $fCanvasH . 'px;">'
            . '<div style="position:absolute;left:' . $fXPct . '%;top:' . $fY . 'px;width:' . $fWPct . '%;height:' . $fH . 'px;display:flex;align-items:center;">'
            . '<img src="' . e($settings['footer_image_url']) . '" alt="Footer Letterhead" style="max-height:100%;max-width:100%;object-fit:contain;">'
            . '</div></div>';
    }

    $reportFontKey = $settings['report_font'] ?? 'arial';
    $allFonts = supported_document_fonts();
    $fontConf = $allFonts[$reportFontKey] ?? $allFonts['arial'] ?? reset($allFonts);
    $rFamily = $fontConf['family'];
    $rWeight = $fontConf['weight'];
    $rStyle = $fontConf['style'];

    $reportFontSizeKey = $settings['report_font_size'] ?? 'normal';
    $allFontSizes = supported_document_font_sizes();
    $fontSizeConf = $allFontSizes[$reportFontSizeKey] ?? $allFontSizes['normal'];
    $rSize = $fontSizeConf['size'];
    $rLineHeight = $fontSizeConf['line_height'];

    // Custom Param Size & Weight (strictly for main body test parameters & results)
    $paramSizeRaw = (string)($settings['report_param_size'] ?? '15px');
    $paramSize = preg_match('/^[0-9]+(?:\.[0-9]+)?$/', $paramSizeRaw) ? ($paramSizeRaw . 'px') : $paramSizeRaw;
    if ($paramSize === '') $paramSize = '15px';

    $paramWeightRaw = (string)($settings['report_param_weight'] ?? '700');
    $paramStyle = 'normal';
    if (str_ends_with($paramWeightRaw, '_italic') || $paramWeightRaw === 'italic') {
        $paramStyle = 'italic';
        $paramWeight = ($paramWeightRaw === 'italic') ? '400' : str_replace('_italic', '', $paramWeightRaw);
    } else {
        $paramWeight = $paramWeightRaw;
    }

    $graphFontKey = (string)($settings['graph_font'] ?? 'arial');
    $graphFontConf = $allFonts[$graphFontKey] ?? $allFonts['arial'] ?? $fontConf;
    $gFamily = $graphFontConf['family'];
    $gWeight = $graphFontConf['weight'];
    $gStyle = $graphFontConf['style'];
    $graphFontSizeKey = (string)($settings['graph_font_size'] ?? 'normal');
    $graphSizeConf = $allFontSizes[$graphFontSizeKey] ?? $allFontSizes['normal'];
    $gSizePx = (float)preg_replace('/[^0-9.]/', '', (string)($graphSizeConf['size'] ?? '13.5'));
    if ($gSizePx <= 0) {
        $gSizePx = 13.5;
    }
    $gTitleSize = $gSizePx . 'px';
    $gBodySize = max(10.0, $gSizePx - 1.5) . 'px';
    $gSmallSize = max(9.0, $gSizePx - 3.0) . 'px';
    $gValueSize = round($gSizePx * 1.9, 1) . 'px';

    $styleAttr = htmlspecialchars("--report-body-font: {$rFamily}; --report-body-weight: {$rWeight}; --report-body-style: {$rStyle}; --report-body-size: {$rSize}; --report-param-size: {$paramSize}; --report-param-weight: {$paramWeight}; --report-param-style: {$paramStyle}; --graph-font: {$gFamily}; --graph-font-weight: {$gWeight}; --graph-font-style: {$gStyle}; --graph-title-size: {$gTitleSize}; --graph-body-size: {$gBodySize}; --graph-small-size: {$gSmallSize}; --graph-value-size: {$gValueSize};", ENT_COMPAT, 'UTF-8');

    $reportFontStyle = <<<CSS
<style>
.lab-report .lab-report__body,
.lab-report .lab-report__body *,
.lab-report .lab-report__table,
.lab-report .lab-report__table *,
.lab-report .lab-report__table thead th,
.lab-report .lab-report__table tbody td,
.lab-report .lab-report__test-subhead th,
.lab-report .lab-report__param-cell,
.lab-report .lab-report__range-cell,
.lab-report .lab-report__unit-cell,
.lab-report .lab-report__result,
.lab-report .lab-report__result *,
.lab-report .lab-report__test-head td,
.lab-report .lab-report__sir-legend,
.lab-report .lab-report__sir-legend *,
.lab-report .lab-report__methodology-box,
.lab-report .lab-report__methodology-box *,
.lab-report .lab-report__methodology-p,
.lab-report .lab-report__comments,
.lab-report .lab-report__comments * {
    font-family: {$rFamily} !important;
}
.lab-report .lab-report__table thead th {
    font-size: calc(var(--report-body-size, 14.5px) - 1.5px) !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: 0.04em !important;
    padding-top: 5px !important;
    padding-bottom: 5px !important;
}
.lab-report .lab-report__table tbody td {
    padding-top: 2px !important;
    padding-bottom: 2px !important;
    vertical-align: middle !important;
}
.lab-report .lab-report__param-cell {
    font-size: var(--report-param-size, {$paramSize}) !important;
    font-weight: var(--report-param-weight, {$paramWeight}) !important;
    font-style: var(--report-param-style, {$paramStyle}) !important;
    color: #000000 !important;
    line-height: 1.25 !important;
}
.lab-report .lab-report__result {
    font-size: var(--report-param-size, {$paramSize}) !important;
    font-weight: var(--report-param-weight, {$paramWeight}) !important;
    font-style: var(--report-param-style, {$paramStyle}) !important;
    color: #000000 !important;
    line-height: 1.25 !important;
}
.lab-report .lab-report__range-cell {
    font-size: calc(var(--report-param-size, {$paramSize}) - 1px) !important;
    font-weight: var(--report-param-weight, {$paramWeight}) !important;
    font-style: var(--report-param-style, {$paramStyle}) !important;
    color: #000000 !important;
    white-space: pre-line !important;
    line-height: 1.25 !important;
}
.lab-report .lab-report__unit-cell {
    font-size: calc(var(--report-param-size, {$paramSize}) - 1px) !important;
    font-weight: var(--report-param-weight, {$paramWeight}) !important;
    font-style: var(--report-param-style, {$paramStyle}) !important;
    color: #000000 !important;
    line-height: 1.25 !important;
}
.lab-report .lab-report__section-head td {
    font-size: calc(var(--report-body-size, 14.5px) - 1px) !important;
    font-weight: 800 !important;
    font-style: normal !important;
    text-transform: uppercase !important;
    letter-spacing: 0.04em !important;
    padding-top: 4px !important;
    padding-bottom: 2px !important;
    color: #000000 !important;
}
.lab-report .lab-report__panel-banner {
    display: inline-block !important;
    font-size: calc(var(--report-body-size, 14.5px) + 0.5px) !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: 0.04em !important;
    border: none !important;
    border-top: 1.5px solid #000000 !important;
    border-bottom: 1.5px solid #000000 !important;
    padding: 2px 4px !important;
    margin: 3px 0 2px 0 !important;
    background: transparent !important;
}
.lab-report .lab-report__subtable-wrap {
    margin: 0.2rem 0 0.3rem 0.15rem !important;
}
.lab-report .lab-report__subtable-title {
    font-size: calc(var(--report-body-size, 14.5px) - 1.5px) !important;
    font-weight: 700 !important;
    color: #1e293b !important;
    font-style: normal !important;
    margin-bottom: 2px !important;
    display: block !important;
}
.lab-report .lab-report__subtable {
    border-collapse: collapse !important;
    font-size: 11px !important;
    width: 320px !important;
    max-width: 100% !important;
    background: #fff !important;
    border: 1px solid #475569 !important;
}
.lab-report .lab-report__subtable th,
.lab-report .lab-report__subtable td {
    padding: 1.5px 6px !important;
    border: 1px solid #64748b !important;
    font-style: normal !important;
    font-size: 10.5px !important;
    color: #000000 !important;
    line-height: 1.2 !important;
}
.lab-report .lab-report__subtable th {
    background: #f1f5f9 !important;
    color: #000000 !important;
    font-weight: 800 !important;
    text-transform: uppercase !important;
    border-bottom: 1.5px solid #000000 !important;
}
.lab-report .lab-report__imaging-row td {
    vertical-align: top !important;
    text-align: left !important;
    padding: 2px 4px !important;
}
.lab-report .lab-report__imaging-narrative {
    text-align: left !important;
    color: #0f172a !important;
    font-size: var(--report-body-size, 13px) !important;
    line-height: 1.35 !important;
}
.lab-report .lab-report__imaging-narrative ul {
    margin: 3px 0 3px 0 !important;
    padding-left: 18px !important;
    list-style-type: disc !important;
}
.lab-report .lab-report__imaging-narrative ol {
    margin: 3px 0 3px 0 !important;
    padding-left: 18px !important;
    list-style-type: decimal !important;
}
.lab-report .lab-report__imaging-narrative li {
    margin-bottom: 2px !important;
    line-height: 1.3 !important;
}
.lab-report .lab-report__imaging-narrative .narrative-spacer {
    height: 0.75em !important;
    min-height: 0.75em !important;
    display: block !important;
}
.lab-report .lab-report__disclaimer {
    font-size: 7.5px !important;
    font-weight: 400 !important;
    color: #64748b !important;
    line-height: 1.15 !important;
    margin: 0.08rem 0 0.12rem 0 !important;
}
.lab-report .lab-report__gauge-row,
.lab-report .lab-report__gauge-row * {
    font-family: {$gFamily} !important;
    font-style: {$gStyle} !important;
}
</style>
CSS;

    $tableHeadHtml = '';
    if (!$isAllImaging) {
        $headerBarcodeHtml = '';
        if ($labNoRaw !== '') {
            $headerBarcodeSvg = generate_barcode_svg($labNoRaw, 18, 2, false, 'left');
            $headerBarcodeDataUri = 'data:image/svg+xml;base64,' . base64_encode($headerBarcodeSvg);
            $headerBarcodeHtml = '<img src="' . $headerBarcodeDataUri . '" alt="Barcode" style="width: 125px; max-width: 100%; height: 14px; display: block; margin: 0 auto;" />';
        }
        $repDateFormatted = $repDateTimeStr !== '' ? strtoupper($repDateTimeStr) : strtoupper(date('d-M-y   g:i A'));

        $resultHeaderContent = <<<HTML
            <div style="display: inline-block; border-top: 1.5px solid #000000; border-bottom: 1.5px solid #000000; border-left: 1px solid #000000; border-right: 1px solid #000000; padding: 3px 8px; text-align: center;">
                <div style="font-family: 'Times New Roman', Times, Georgia, serif; font-style: italic; font-weight: 700; font-size: 13.5px; line-height: 1.1; text-align: center; margin-bottom: 3px;">Result</div>
                <div style="width: 125px; max-width: 100%; margin: 0 auto; line-height: 1; display: block;">{$headerBarcodeHtml}</div>
                <div style="font-size: 9px; font-weight: 700; font-style: italic; text-align: center; font-family: 'Source Sans 3', Calibri, Arial, sans-serif; letter-spacing: 0.02em; margin-top: 2px;">{$repDateFormatted}</div>
            </div>
HTML;

        if ($isTwoColumn) {
            $tableHeadHtml = <<<THEAD
                <thead>
                    <tr>
                        <th class="lab-report__th-test" style="width: 48%; vertical-align: middle; padding-top: 3px !important; padding-bottom: 3px !important; border-right: none !important;">TEST / INVESTIGATION</th>
                        <th rowspan="2" class="lab-report__th-result" style="width: 52%; vertical-align: top; border: none !important; padding: 0 !important;">{$resultHeaderContent}</th>
                    </tr>
                    <tr>
                        <th style="border: none !important; background: transparent !important; padding: 0 !important; height: 22px !important;"></th>
                    </tr>
                </thead>
THEAD;
        } else {
            $tableHeadHtml = <<<THEAD
                <thead>
                    <tr>
                        <th class="lab-report__th-test" style="vertical-align: middle; padding-top: 3px !important; padding-bottom: 3px !important;">TEST</th>
                        <th class="lab-report__th-range" style="vertical-align: middle; padding-top: 3px !important; padding-bottom: 3px !important;">REFERENCE RANGE</th>
                        <th class="lab-report__th-unit" style="vertical-align: middle; padding-top: 3px !important; padding-bottom: 3px !important; border-right: none !important;">UNIT</th>
                        <th rowspan="2" class="lab-report__th-result" style="vertical-align: top; border: none !important; padding: 0 !important;">{$resultHeaderContent}</th>
                    </tr>
                    <tr>
                        <th colspan="3" style="border: none !important; background: transparent !important; padding: 0 !important; height: 22px !important;"></th>
                    </tr>
                </thead>
THEAD;
        }
    }

    $denseClass = '';
    if (count($resultLines) >= 8) {
        $denseClass .= ' lab-report--dense';
    }
    if ($totalPages === 1) {
        $denseClass .= ' lab-report--single-page';
    }
    if ($isAllImaging) {
        $denseClass .= ' lab-report--imaging';
    }

    return <<<HTML
    <div class="print-area lab-report{$breakClass}{$denseClass}" style="{$styleAttr}">
        {$reportFontStyle}
        {$headerHtml}

        <section class="lab-report__body">
            <table class="lab-report__table">
                {$tableHeadHtml}
                <tbody>{$rows}</tbody>
            </table>
            {$noteHtml}
        </section>

        <footer class="lab-report__footer">
            <div class="lab-report__footer-branding">
                {$customFooterHtml}
                {$disclaimer}
                {$footerBlock}
                {$signatoriesHtml}
                {$contactBar}
            </div>
            {$credit}
        </footer>
    </div>
    HTML;
}

function receipt_line_items(array $entry, string $orgId = 'ORG-001'): array
{
    $raw = split_tests_string((string)($entry['tests'] ?? ''), $orgId);
    $items = [];
    $subtotal = 0.0;

    foreach ($raw as $name) {
        $label = normalize_test_label($name, $orgId);
        $price = 0.0;

        $test = test_repo()->findByCode($label, $orgId) ?: test_repo()->findByCode($name, $orgId);
        if ($test) {
            $price = (float)($test['price'] ?? 0);
            $label = (string)($test['name'] ?? $label);
        } else {
            foreach (test_repo()->getPackages($orgId) as $pkg) {
                if (strcasecmp((string)($pkg['name'] ?? ''), $name) === 0
                    || strcasecmp((string)($pkg['name'] ?? ''), $label) === 0
                    || strcasecmp((string)($pkg['code'] ?? ''), $name) === 0) {
                    $price = (float)($pkg['price'] ?? 0);
                    $label = (string)($pkg['name'] ?? $label);
                    break;
                }
            }
        }
        $deptMeta = get_department_meta($label, (string)($test['category'] ?? ''));
        $vialText = $deptMeta['name'];
        if ($deptMeta['id'] === 'lab') {
            $sampleType = trim((string)($test['sample_type'] ?? ''));
            $vialText = $sampleType !== '' ? $sampleType : 'Lab';
        }

        $subtotal += $price;
        $items[] = [
            'name' => $label,
            'price' => $price,
            'vial' => $vialText,
            'department' => $deptMeta['name'],
            'dept_id' => $deptMeta['id'],
            'expected' => '—',
        ];
    }

    return ['items' => $items, 'subtotal' => $subtotal];
}

function render_receipt_document(array $settings, array $entry, array $patient): string
{
    $billLabNo = trim((string)($entry['lab_no'] ?? ''));
    $headerHtml = render_document_top_header_with_qr($settings, $billLabNo, true);
    $footerHtml = render_branded_footer($settings, true);
    $orgId = (string)($settings['organization_id'] ?? current_user()['organization_id'] ?? 'ORG-001');

    $lines = receipt_line_items($entry, $orgId);
    $catalogSub = (float)$lines['subtotal'];
    $discount = (float)($entry['discount'] ?? 0);
    $storedAmount = (float)($entry['amount'] ?? 0);
    
    if ($catalogSub > 0 && count($lines['items']) > 1) {
        $subtotal = $catalogSub;
        $afterDiscount = max(0, $subtotal - $discount);
    } elseif ($storedAmount > 0) {
        $subtotal = $storedAmount + $discount;
        $afterDiscount = $storedAmount;
        if (count($lines['items']) === 1) {
            $lines['items'][0]['price'] = $subtotal;
        }
    } else {
        $subtotal = $catalogSub;
        $afterDiscount = max(0, $subtotal - $discount);
    }
    $paid = (float)($entry['paid'] ?? 0);
    $due = max(0, $afterDiscount - $paid);
    $isPaid = $due <= 0.009 && $paid > 0;

    $metaBlock = build_patient_document_meta($patient, $entry, 'bill');

    $rowsHtml = '';
    foreach ($lines['items'] as $i => $item) {
        $rowsHtml .= '<tr>'
            . '<td class="lab-bill__c-vial" style="text-align: center; font-weight: 700;">' . ($i + 1) . '</td>'
            . '<td class="lab-bill__c-test">' . e((string)$item['name']) . '</td>'
            . '<td class="lab-bill__c-exp">' . e((string)$item['expected']) . '</td>'
            . '<td class="lab-bill__c-price">' . number_format((float)$item['price'], 0) . '</td>'
            . '</tr>';
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="4" class="lab-bill__empty">No tests on this visit.</td></tr>';
    }

    $subFmt = 'Rs ' . number_format($subtotal, 0);
    $discFmt = 'Rs ' . number_format($discount, 0);
    $afterFmt = 'Rs ' . number_format($afterDiscount, 0);
    $paidFmt = 'Rs ' . number_format($paid, 0);
    $dueFmt = 'Rs ' . number_format($due, 0);
    $discPct = ($subtotal > 0 && $discount > 0) ? (int)round(($discount / $subtotal) * 100) : 0;
    if ($discount > 0) {
        $discLabel = 'Discount' . ($discPct > 0 ? ' (' . $discPct . '%)' : '');
        $discRow = '<tr><td style="color:#b91c1c;font-weight:600;">' . e($discLabel) . '</td><td style="color:#b91c1c;font-weight:700;">- ' . $discFmt . '</td></tr>';
    } else {
        $discRow = '<tr><td>Total Discount</td><td>Rs 0</td></tr>';
    }

    if ($isPaid) {
        $stamp = '<div class="lab-bill__stamp lab-bill__stamp--paid">PAID</div>';
    } elseif ($due > 0.009) {
        $stamp = '<div class="lab-bill__stamp lab-bill__stamp--due">DUE</div>';
    } else {
        $stamp = '';
    }
    $billFontKey = $settings['bill_font'] ?? 'times_bold_italic';
    $allFonts = supported_document_fonts();
    $bFontConf = $allFonts[$billFontKey] ?? $allFonts['times_bold_italic'];
    $bFamily = $bFontConf['family'];
    $bWeight = $bFontConf['weight'];
    $bStyle = $bFontConf['style'];

    $billFontSizeKey = $settings['bill_font_size'] ?? 'normal';
    $allFontSizes = supported_document_font_sizes();
    $bSizeConf = $allFontSizes[$billFontSizeKey] ?? $allFontSizes['normal'];
    $bSize = $bSizeConf['size'];
    $bLineHeight = $bSizeConf['line_height'];

    $bStyleAttr = htmlspecialchars("--bill-body-font: {$bFamily}; --bill-body-weight: {$bWeight}; --bill-body-style: {$bStyle}; --bill-body-size: {$bSize};", ENT_COMPAT, 'UTF-8');

    $billFontStyle = <<<CSS
<style>
.lab-bill {
    box-sizing: border-box !important;
    padding: 0.25rem 2rem 0.85rem !important;
}
.lab-bill .lab-bill__table,
.lab-bill .lab-bill__table *,
.lab-bill .lab-bill__table th,
.lab-bill .lab-bill__table td,
.lab-bill .lab-bill__table tbody td,
.lab-bill .lab-bill__table thead th,
.lab-bill .lab-bill__totals,
.lab-bill .lab-bill__totals *,
.lab-bill .lab-bill__totals td {
    font-family: {$bFamily} !important;
}
.lab-bill .lab-bill__table td,
.lab-bill .lab-bill__totals td {
    font-weight: {$bWeight} !important;
    font-style: {$bStyle} !important;
    font-size: {$bSize} !important;
    line-height: {$bLineHeight} !important;
}
.lab-bill__brand-footer {
    margin-top: 0.9rem;
    padding-top: 0.55rem;
    border-top: 1px solid #e2e8f0;
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
}
@media print {
    .lab-bill-container,
    .print-stack {
        margin-top: 0 !important;
        padding-top: 0 !important;
    }
    .lab-bill,
    .print-area.lab-bill {
        box-sizing: border-box !important;
        padding: 2mm 10mm 3mm !important;
        margin: 0 !important;
        width: 100% !important;
    }
    .lab-bill .lab-report__top,
    .lab-bill .lab-report__top--banner {
        min-height: 0 !important;
        margin: 0 0 2px 0 !important;
        padding: 0 !important;
    }
    .lab-bill .lab-report__top--custom {
        min-height: 0 !important;
        margin: 0 0 2px 0 !important;
        padding: 0 !important;
    }
    .lab-bill .lab-report__top--banner .lab-report__banner img,
    .lab-bill .lab-report__top--banner .lab-letterhead-image__img {
        max-height: 1.05in !important;
    }
    .lab-bill .lab-report__meta {
        gap: 0.06rem 0.5rem !important;
        padding: 0.14rem 0 !important;
        margin: 0 0 0.25rem 0 !important;
    }
    .lab-bill .lab-report__cell {
        padding: 0.02rem 0 !important;
    }
    .lab-bill .lab-report__lbl {
        font-size: 0.64rem !important;
        line-height: 1.12 !important;
        margin-bottom: 0 !important;
    }
    .lab-bill .lab-report__val {
        font-size: 0.78rem !important;
        line-height: 1.18 !important;
    }
    .lab-bill .lab-bill__table {
        margin-bottom: 0.35rem !important;
    }
    .lab-bill .lab-bill__table th {
        padding: 0.26rem 0.45rem !important;
        font-size: 0.66rem !important;
    }
    .lab-bill .lab-bill__table td {
        padding: 0.2rem 0.45rem !important;
        line-height: 1.22 !important;
    }
    .lab-bill .lab-bill__totals td {
        padding: 0.1rem 0.15rem !important;
        line-height: 1.2 !important;
    }
    .lab-bill .lab-bill__due td {
        padding-top: 0.2rem !important;
    }
    .lab-bill .lab-bill__stamp {
        width: 3.6rem !important;
        height: 3.6rem !important;
        font-size: 0.85rem !important;
        left: -4.6rem !important;
    }
    .lab-bill .lab-bill__brand-footer {
        margin-top: 0.45rem !important;
        padding-top: 0.35rem !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
}
</style>
CSS;

    return <<<HTML
    <div class="print-area lab-bill" style="{$bStyleAttr}">
        {$billFontStyle}
        {$headerHtml}
        {$metaBlock}

        <table class="lab-bill__table">
            <thead>
                <tr>
                    <th class="lab-bill__c-vial" style="width: 50px; text-align: center;">Sr #</th>
                    <th class="lab-bill__c-test">Test / Investigation</th>
                    <th class="lab-bill__c-exp">Expected Report</th>
                    <th class="lab-bill__c-price">Price (Rs)</th>
                </tr>
            </thead>
            <tbody>{$rowsHtml}</tbody>
        </table>

        <div class="lab-bill__footer-row">
            <div class="lab-bill__totals-wrap">
                {$stamp}
                <table class="lab-bill__totals">
                    <tr><td>Gross Subtotal</td><td>{$subFmt}</td></tr>
                    {$discRow}
                    <tr><td style="font-weight:700;">Net Payable</td><td style="font-weight:700;">{$afterFmt}</td></tr>
                    <tr><td>Amount Paid</td><td>{$paidFmt}</td></tr>
                    <tr class="lab-bill__due"><td>Balance Due</td><td>{$dueFmt}</td></tr>
                </table>
            </div>
        </div>

        <div class="lab-bill__brand-footer">
            <div style="font-size: 0.78rem; color: #64748b;">
                {$footerHtml}
            </div>
            <div style="text-align: right; min-width: 140px;">
                <div style="border-top: 1.5px solid #475569; padding-top: 0.2rem; font-size: 0.72rem; font-weight: 700; color: #334155; text-align: center;">Accounts / Cashier</div>
            </div>
        </div>
    </div>
    HTML;
}
