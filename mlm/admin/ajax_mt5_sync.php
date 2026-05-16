<?php
/**
 * AJAX endpoint — MT5 Account Sync (equity + balance operations)
 *
 * Actions:
 *   sync_account  — Sync a single MT5 account (equity + deposits/withdrawals from deal history)
 *   sync_master   — Sync all accounts under a master
 *   sync_all      — Sync all active MT5 accounts
 *   fetch_details — Fetch detailed balance operation breakdown for an account
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

// CSRF check
$csrfToken = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($csrfToken) || !hash_equals($_SESSION['_mlm_csrf'] ?? '', $csrfToken)) {
    echo json_encode(['success' => false, 'error' => 'CSRF token invalid. Reload the page.']);
    exit;
}
$_SESSION['_mlm_csrf'] = bin2hex(random_bytes(32));
$newCsrf = $_SESSION['_mlm_csrf'];

$action = $_POST['action'] ?? '';

// ── Sync single account ────────────────────────────────────────────────────────
if ($action === 'sync_account') {
    $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
    if (!$mt5AcctId) {
        echo json_encode(['success' => false, 'error' => 'Missing mt5_account_id', '_csrf' => $newCsrf]);
        exit;
    }

    $result = MT5SyncService::syncAccount($mt5AcctId);
    $result['_csrf'] = $newCsrf;
    echo json_encode($result);
    exit;
}

// ── Sync all accounts under a master ────────────────────────────────────────────
if ($action === 'sync_master') {
    $masterId = (int)($_POST['master_id'] ?? 0);
    if (!$masterId) {
        echo json_encode(['success' => false, 'error' => 'Missing master_id', '_csrf' => $newCsrf]);
        exit;
    }

    $accounts = mlmRows(
        "SELECT id FROM mlm_mt5_accounts WHERE master_id=? AND status='active'",
        [$masterId]
    );

    $synced = 0; $errors = [];
    foreach ($accounts as $a) {
        $r = MT5SyncService::syncAccount((int)$a->id);
        if ($r['success'] ?? false) {
            $synced++;
        } else {
            $errors[] = "Account #{$a->id}: " . ($r['error'] ?? 'unknown');
        }
    }

    echo json_encode([
        'success' => true,
        'synced'  => $synced,
        'total'   => count($accounts),
        'errors'  => array_slice($errors, 0, 10),
        '_csrf'   => $newCsrf,
    ]);
    exit;
}

// ── Sync ALL active accounts ────────────────────────────────────────────────────
if ($action === 'sync_all') {
    $count = MT5SyncService::syncAll();
    echo json_encode([
        'success' => true,
        'synced'  => $count,
        '_csrf'   => $newCsrf,
    ]);
    exit;
}

// ── Fetch detailed balance operations breakdown ──────────────────────────────────
if ($action === 'fetch_details') {
    $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
    $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AcctId]);
    if (!$acct) {
        echo json_encode(['success' => false, 'error' => 'Account not found', '_csrf' => $newCsrf]);
        exit;
    }

    $ops = MT5SyncService::fetchBalanceOps((int)$acct->mt5_login, $acct->created_at ?? '2020-01-01');
    $wInfo = MT5SyncService::getWithdrawalInfo($mt5AcctId);

    echo json_encode([
        'success'     => true,
        'mt5_login'   => (int)$acct->mt5_login,
        'balance_ops' => $ops,
        'withdrawal_info' => $wInfo,
        '_csrf'       => $newCsrf,
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action', '_csrf' => $newCsrf]);
