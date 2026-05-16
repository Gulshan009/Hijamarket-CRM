<?php
/**
 * User-scoped proof viewer — serves only proofs belonging to the logged-in user.
 * Usage: ajax_proof.php?f=proof_42_1773934093.png
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$file = basename(trim($_GET['f'] ?? ''));
if (!$file) { http_response_code(400); echo 'Missing file parameter'; exit; }

// Security: file must start with proof_{user_id}_ to belong to this user
$expectedPrefix = 'proof_'.(int)$user->id.'_';
if (!str_starts_with($file, $expectedPrefix)) {
    http_response_code(403); echo 'Access denied'; exit;
}

// Also verify it exists in the DB as belonging to this user
$exists = mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions WHERE user_id=? AND payment_proof=?",
    [(int)$user->id, $file]
);
if (!$exists) { http_response_code(403); echo 'Access denied'; exit; }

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
