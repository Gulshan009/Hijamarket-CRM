<?php
/**
 * AJAX endpoint: returns rich MT5 account info as JSON for admin use.
 * Called by viewAccount() in trading_accounts.php and the MT5 lookup tool.
 *
 * GET  ?login=XXXXXX   — returns full account details from MT5 Manager:
 *   account        → { login, name, email, group, balance, equity, margin,
 *                      marginFree, credit, leverage, currency, registration, rights }
 *   openPositions  → [ { ticket, symbol, volume, profit, swap, … } ]
 *   recentDealsCount → int
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

header('Content-Type: application/json');

$login = (int)($_GET['login'] ?? 0);
if (!$login) { echo json_encode(['error' => 'Invalid login']); exit; }

// In demo mode, only allow looking up MT5 logins that belong to demo clients
if (isDemoMode()) {
    $isDemo = dbVal(
        "SELECT 1 FROM crm_clients c WHERE c.is_demo=1 AND (c.mt5_login=? OR EXISTS (SELECT 1 FROM crm_client_accounts ca WHERE ca.client_id=c.id AND ca.mt5_login=?))",
        [$login, $login]
    );
    if (!$isDemo) {
        echo json_encode(['error' => 'Account not available in demo mode.']);
        exit;
    }
}

// ── 1. Fetch rich profile (account + open positions + recent deal count) ──
$profile = apiGet("/api/account/$login/profile");
if (!($profile['success'] ?? false)) {
    echo json_encode(['error' => $profile['error'] ?? $profile['message'] ?? 'Account not found on MT5 server.']);
    exit;
}

$account = $profile['account'] ?? $profile; // profile wraps under 'account' key

// ── 2. Enrich with UserInfo (registration date, rights) ──
$user = apiGet("/api/user/$login");
if ($user['success'] ?? false) {
    $account['registration'] = $user['registration'] ?? null;
    $account['rights']       = $user['rights']       ?? null;
}

unset($account['success']);

echo json_encode([
    'account'          => $account,
    'openPositions'    => $profile['openPositions']    ?? [],
    'recentDealsCount' => $profile['recentDealsCount'] ?? 0,
]);
