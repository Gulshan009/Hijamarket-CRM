<?php
/**
 * IB Portal Auto-Login — allows a logged-in client to seamlessly switch
 * to their linked IB portal without a separate password.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Find active IB account linked to this client
$ib = dbRow(
    "SELECT id, status FROM crm_ibs
     WHERE client_id=? AND client_id>0 AND status='active' LIMIT 1",
    [$client->id]
);
if (!$ib) {
    // Fallback: match by email (handles IBs created before client_id column existed)
    $ib = dbRow(
        "SELECT id, status FROM crm_ibs
         WHERE email=? AND status='active' LIMIT 1",
        [$client->email]
    );
}

if (!$ib || $ib->status !== 'active') {
    header('Location: '.USER_BASE.'/ib_apply.php?err=notactive');
    exit;
}

// Set IB session (does not destroy the client session)
$_SESSION['crm_ib_id'] = (int)$ib->id;

// Update last login timestamp
dbAffect("UPDATE crm_ibs SET last_login=NOW() WHERE id=?", [$ib->id]);

// Determine target page (whitelist only)
$allowed = ['index','commissions','clients','links','network','sub_ibs','reports','withdrawal','marketing','profile'];
$goto    = preg_replace('/[^a-z_]/', '', strtolower($_GET['goto'] ?? 'index'));
if (!in_array($goto, $allowed, true)) $goto = 'index';

header("Location: ".IB_BASE."/{$goto}.php");
exit;
