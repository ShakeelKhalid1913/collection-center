<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$user = current_user();
$orgId = $user['organization_id'] ?? 'ORG-001';

$name = trim((string)($_POST['name'] ?? $_GET['name'] ?? ''));

if ($name !== '') {
    record_doctor_name($name, $orgId);
    echo json_encode(['success' => true, 'doctor' => $name]);
    exit;
}

// Return list of saved doctors from central doctors table
$savedDoctors = [];
try {
    $savedDoctors = doctor_repo()->getNames($orgId);
} catch (\Throwable) {}

echo json_encode(['success' => true, 'doctors' => $savedDoctors]);
