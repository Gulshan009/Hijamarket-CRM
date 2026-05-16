<?php
/**
 * Proof file proxy — serves payment proof images/PDFs directly from disk.
 * This avoids reliance on web-server aliases for /mlm/uploads/proofs/.
 * Usage: ajax_proof.php?f=proof_1_1773934093.png
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
require_mlm_admin(); // must be logged in

$file = basename(trim($_GET['f'] ?? '')); // strip any path traversal
if (!$file) { http_response_code(400); echo 'Missing file parameter'; exit; }

$path = MLM_ROOT.'/uploads/proofs/'.$file;
if (!is_file($path)) { http_response_code(404); echo 'Proof not found'; exit; }

$ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$mime = match($ext) {
    'jpg','jpeg' => 'image/jpeg',
    'png'        => 'image/png',
    'webp'       => 'image/webp',
    'pdf'        => 'application/pdf',
    default      => 'application/octet-stream',
};

header('Content-Type: '.$mime);
header('Content-Length: '.filesize($path));
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="'.rawurlencode($file).'"');
readfile($path);
exit;
