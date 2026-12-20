<?php

declare(strict_types=1);

/**
 * Streams lab letterhead footer image from DB (PNG/JPG/WebP).
 * Used on bills, reports, and branding preview.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$orgId = trim((string)($_GET['org'] ?? ''));
if ($orgId === '') {
    $orgId = current_user()['organization_id'] ?? 'ORG-001';
}

if ($orgId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $orgId)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid organization';
    exit;
}

$img = setting_repo()->getFooterImage($orgId);
if ($img === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No footer image';
    exit;
}

$mime = preg_replace('/[^a-z0-9.+\-\/]/i', '', $img['mime']) ?: 'image/png';
header('Content-Type: ' . $mime);
header('Cache-Control: public, max-age=3600');
header('Content-Length: ' . strlen($img['data']));
echo $img['data'];
exit;
