<?php
/**
 * IB Portal – Bulk MT5 live data for multiple logins.
 * GET ?logins=123,456,789
 * Returns JSON map: { "123": {balance, equity, profit, margin}, ... }
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
header('Content-Type: application/json');

$ib = require_ib();

// Parse and sanitise requested logins
$raw    = $_GET['logins'] ?? '';
$logins = array_filter(array_map('intval', explode(',', $raw)));
if (!$logins) { echo '{}'; exit; }

// Security: only allow logins that belong to this IB's clients
$placeholders = implode(',', array_fill(0, count($logins), '?'));
$params = array_merge([$ib->id], $logins);
$allowed = dbRows(
    "SELECT DISTINCT ca.mt5_login
     FROM crm_client_accounts ca
     JOIN crm_clients c ON c.id = ca.client_id
     WHERE c.ib_id = ? AND ca.mt5_login IN($placeholders)",
    $params
);
$allowedSet = array_flip(array_column((array)$allowed, 'mt5_login'));

$result = [];
foreach ($logins as $login) {
    if (!isset($allowedSet[$login])) continue;

    $ctx = stream_context_create(['http' => ['timeout' => 4, 'ignore_errors' => true]]);
    $raw = @file_get_contents(API_URL . '/api/account/' . $login . '/profile', false, $ctx);
    if ($raw === false) {
        $result[$login] = null;
        continue;
    }
    $d = json_decode($raw, true);
    if (!$d || !isset($d['Balance'])) {
        $result[$login] = null;
        continue;
    }
    $balance = (float)($d['Balance'] ?? 0);
    $equity  = (float)($d['Equity']  ?? $balance);
    $result[$login] = [
        'balance' => round($balance, 2),
        'equity'  => round($equity,  2),
        'profit'  => round($equity - $balance, 2),
        'margin'  => round((float)($d['Margin'] ?? 0), 2),
    ];
}

echo json_encode($result);
