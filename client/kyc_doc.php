<?php
while (ob_get_level()) ob_end_clean();

require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$file = isset($_GET['f']) ? basename($_GET['f']) : '';

if (!$file || !preg_match('/^[a-zA-Z0-9_\-\.]+$/', $file)) {
    http_response_code(400); exit;
}

// Verify the document belongs to this client
$doc = dbRow("SELECT id FROM crm_documents WHERE client_id=? AND stored_name=? LIMIT 1", [$client->id, $file]);
if (!$doc) {
    http_response_code(403); exit;
}

$path    = realpath(KYC_DIR . $file);
$allowed = realpath(KYC_DIR);

if (!$path || !$allowed || substr($path, 0, strlen($allowed)) !== $allowed || !is_file($path)) {
    http_response_code(404); exit;
}

$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'pdf'  => 'application/pdf',
][$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime, true);
header('Content-Disposition: inline; filename="' . addslashes($file) . '"', true);
header('Cache-Control: private, max-age=3600', true);
header('X-Content-Type-Options: nosniff', true);
header_remove('Content-Encoding');

$size = filesize($path);
if ($size !== false) {
    header('Content-Length: ' . $size, true);
}

readfile($path);
exit;
