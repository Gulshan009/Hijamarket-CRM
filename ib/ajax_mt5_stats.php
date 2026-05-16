<?php
/**
 * IB Portal – Live MT5 aggregate stats for all clients under this IB.
 * Returns: combined balance, equity, open margin, open positions count.
 * Called via AJAX from the IB dashboard.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
header('Content-Type: application/json');

$ib = require_ib();

// Gather all active MT5 logins for IB's clients
$logins = dbRows(
    "SELECT DISTINCT ca.mt5_login
     FROM crm_client_accounts ca
     JOIN crm_clients c ON c.id = ca.client_id
     WHERE c.ib_id = ? AND ca.mt5_login > 0 AND ca.status = 'active'",
    [$ib->id]
);

$totalBalance   = 0.0;
$totalEquity    = 0.0;
$totalMargin    = 0.0;
$totalPositions = 0;
$fetched        = 0;
$errors         = 0;

foreach ($logins as $row) {
    $login = (int)$row->mt5_login;
    if (!$login) continue;

    $ctx = stream_context_create(['http' => [
        'timeout'       => 4,
        'ignore_errors' => true,
    ]]);
    $url = API_URL . '/api/account/' . $login . '/profile';
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) { $errors++; continue; }

    $data = json_decode($raw, true);
    if (!$data || !isset($data['Balance'])) { $errors++; continue; }

    $totalBalance   += (float)($data['Balance']   ?? 0);
    $totalEquity    += (float)($data['Equity']     ?? 0);
    $totalMargin    += (float)($data['Margin']     ?? 0);
    $totalPositions += (int)  ($data['OpenPositions'] ?? count($data['Positions'] ?? []));
    $fetched++;
}

echo json_encode([
    'balance'        => round($totalBalance,   2),
    'equity'         => round($totalEquity,    2),
    'margin'         => round($totalMargin,    2),
    'open_positions' => $totalPositions,
    'accounts_fetched' => $fetched,
    'accounts_total'   => count($logins),
    'errors'           => $errors,
]);
