<?php
/**
 * Client Portal Auto-Login — allows a logged-in IB to seamlessly switch
 * to their linked client portal without a separate password.
 *
 * Mirror of ib_portal_access.php (which handles the client → IB direction).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../ib/_auth.php';
$ib = require_ib();

// Find the client account linked to this IB (by client_id, fallback by email)
$client = null;
if (!empty($ib->client_id) && (int)$ib->client_id > 0) {
    $client = dbRow(
        "SELECT id, status, session_token FROM crm_clients WHERE id=? LIMIT 1",
        [(int)$ib->client_id]
    );
}
if (!$client) {
    // Fallback: match by email (handles IBs created before client_id was linked)
    $client = dbRow(
        "SELECT id, status, session_token FROM crm_clients WHERE email=? LIMIT 1",
        [$ib->email]
    );
}

if (!$client || $client->status === 'suspended') {
    header('Location: '.IB_BASE.'/index.php?err=noclient');
    exit;
}

// Set client session (does not destroy the IB session — both coexist)
$_SESSION['crm_client_id'] = (int)$client->id;
// Match the stored session token so require_client()'s token check passes.
// If none is set yet, mint one so the session is internally consistent.
$_SESSION['crm_session_token'] = !empty($client->session_token)
    ? $client->session_token
    : rotateClientSessionToken((int)$client->id);

dbAffect("UPDATE crm_clients SET last_login=NOW() WHERE id=?", [$client->id]);

// Determine target page (whitelist only)
$allowed = ['index','deposit','withdrawal','trading_accounts','transactions','profile','ib_apply','referral'];
$goto    = preg_replace('/[^a-z_]/', '', strtolower($_GET['goto'] ?? 'index'));
if (!in_array($goto, $allowed, true)) $goto = 'index';

header("Location: ".USER_BASE."/{$goto}.php");
exit;
