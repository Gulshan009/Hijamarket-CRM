<?php
/**
 * AJAX endpoint — Copy Trading Profit Fetch, Deduct & Revert
 *
 * Actions:
 *   fetch_profits  — Fetch profit from MT5 API for all accounts under a master
 *   deduct         — Deduct (record+credit) profit for a single account
 *   bulk_deduct    — Deduct profits for all accounts with positive profit
 *   revert         — Revert a previously credited profit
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
// Rotate CSRF after check
$_SESSION['_mlm_csrf'] = bin2hex(random_bytes(32));
$newCsrf = $_SESSION['_mlm_csrf'];

$action = $_POST['action'] ?? '';

// ── Fetch profits from MT5 API ────────────────────────────────────────────────
// ── Get slave account list (DB only — no MT5 calls, instant) ─────────────────
if ($action === 'get_slave_accounts') {
    $masterId = (int)($_POST['master_id'] ?? 0);
    if (!$masterId) {
        echo json_encode(['success' => false, 'error' => 'Select a master account.', '_csrf' => $newCsrf]);
        exit;
    }
    $accounts = mlmRows(
        "SELECT a.id AS account_id, a.mt5_login, a.user_id, a.initial_deposit, a.current_equity,
                u.first_name, u.last_name, u.email, u.withdrawal_wallet
         FROM mlm_mt5_accounts a
         JOIN mlm_users u ON u.id = a.user_id
         WHERE a.master_id=? AND a.status='active'
         ORDER BY a.mt5_login",
        [$masterId]
    );
    $list = [];
    foreach ($accounts as $a) {
        $list[] = [
            'account_id'      => (int)$a->account_id,
            'mt5_login'       => (int)$a->mt5_login,
            'user_id'         => (int)$a->user_id,
            'user_name'       => $a->first_name . ' ' . $a->last_name,
            'email'           => $a->email,
            'initial_deposit' => (float)$a->initial_deposit,
            'current_equity'  => (float)$a->current_equity,
            'wallet'          => (float)$a->withdrawal_wallet,
        ];
    }
    echo json_encode(['success' => true, 'accounts' => $list, 'total' => count($list), '_csrf' => $newCsrf]);
    exit;
}

// ── Fetch profits for a chunk of accounts (MT5 API calls) ────────────────────
if ($action === 'fetch_profits_chunk') {
    $dateFrom   = trim($_POST['date_from'] ?? '');
    $dateTo     = trim($_POST['date_to']   ?? '');
    $accountIds = json_decode($_POST['account_ids'] ?? '[]', true);

    if (!$dateFrom || !$dateTo || !is_array($accountIds) || empty($accountIds)) {
        echo json_encode(['success' => false, 'error' => 'Missing parameters.', '_csrf' => $newCsrf]);
        exit;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        echo json_encode(['success' => false, 'error' => 'Invalid date format.', '_csrf' => $newCsrf]);
        exit;
    }
    $accountIds = array_slice(array_filter(array_map('intval', $accountIds), fn($id) => $id > 0), 0, 100);
    if (empty($accountIds)) {
        echo json_encode(['success' => false, 'error' => 'No valid account IDs.', '_csrf' => $newCsrf]);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
    $accounts = mlmRows(
        "SELECT a.id AS account_id, a.mt5_login, a.user_id, a.initial_deposit, a.current_equity,
                u.first_name, u.last_name, u.email, u.withdrawal_wallet
         FROM mlm_mt5_accounts a
         JOIN mlm_users u ON u.id = a.user_id
         WHERE a.id IN ($placeholders)",
        $accountIds
    );

    $acctMap = [];
    foreach ($accounts as $a) $acctMap[(int)$a->account_id] = $a;

    $results = [];
    $totalP  = 0.0;
    $errors  = 0;

    foreach ($accountIds as $acctId) {
        $acct = $acctMap[$acctId] ?? null;
        if (!$acct) continue;

        $r      = CTMasterService::fetchAccountProfit((int)$acct->mt5_login, $dateFrom, $dateTo);
        $profit = (float)($r['profit'] ?? 0);

        $existing = mlmRow(
            "SELECT id, status, profit_amount FROM mlm_ct_profits
             WHERE mt5_account_id=? AND period_from=? AND period_to=? AND status IN ('recorded','credited')",
            [$acctId, $dateFrom, $dateTo]
        );

        $results[] = [
            'account_id'       => (int)$acct->account_id,
            'mt5_login'        => (int)$acct->mt5_login,
            'user_id'          => (int)$acct->user_id,
            'user_name'        => $acct->first_name . ' ' . $acct->last_name,
            'email'            => $acct->email,
            'initial_deposit'  => (float)$acct->initial_deposit,
            'current_equity'   => (float)$acct->current_equity,
            'wallet'           => (float)$acct->withdrawal_wallet,
            'profit'           => $profit,
            'trades'           => $r['trades'] ?? 0,
            'balance'          => $r['balance'] ?? 0,
            'equity'           => $r['equity'] ?? 0,
            'error'            => $r['error'] ?? null,
            'already_deducted' => $existing ? true : false,
            'existing_profit_id' => $existing ? (int)$existing->id : null,
            'existing_status'  => $existing ? $existing->status : null,
            'existing_amount'  => $existing ? (float)$existing->profit_amount : null,
        ];

        if ($r['success'] ?? false) { $totalP += $profit; } else { $errors++; }
    }

    echo json_encode([
        'success'      => true,
        'accounts'     => $results,
        'total_profit' => round($totalP, 2),
        'error_count'  => $errors,
        '_csrf'        => $newCsrf,
    ]);
    exit;
}

// ── Deduct profit for a single account ────────────────────────────────────────
if ($action === 'deduct') {
    $mt5AccountId = (int)($_POST['account_id'] ?? 0);
    $profit       = (float)($_POST['profit'] ?? 0);
    $dateFrom     = trim($_POST['date_from'] ?? '');
    $dateTo       = trim($_POST['date_to']   ?? '');

    if (!$mt5AccountId || $profit <= 0 || !$dateFrom || !$dateTo) {
        echo json_encode(['success' => false, 'error' => 'Missing required fields.', '_csrf' => $newCsrf]);
        exit;
    }

    $result = CTMasterService::deductProfit(
        $mt5AccountId, $profit, $dateFrom, $dateTo, (int)$admin->id
    );

    AuditLogger::log('ct_profit_deduct', 'mlm_ct_profits', $result['profit_id'] ?? 0, [], [
        'mt5_account_id' => $mt5AccountId,
        'profit' => $profit,
        'period' => "{$dateFrom} to {$dateTo}",
        'by' => $admin->name,
    ]);

    $result['_csrf'] = $newCsrf;
    echo json_encode($result);
    exit;
}

// ── Bulk deduct profits ───────────────────────────────────────────────────────
if ($action === 'bulk_deduct') {
    $masterId = (int)($_POST['master_id'] ?? 0);
    $dateFrom = trim($_POST['date_from'] ?? '');
    $dateTo   = trim($_POST['date_to']   ?? '');
    $data     = $_POST['accounts'] ?? '[]';
    $accounts = json_decode($data, true);

    if (!$masterId || !$dateFrom || !$dateTo || !is_array($accounts)) {
        echo json_encode(['success' => false, 'error' => 'Missing required fields.', '_csrf' => $newCsrf]);
        exit;
    }

    $result = CTMasterService::bulkDeduct($masterId, $accounts, $dateFrom, $dateTo, (int)$admin->id);

    AuditLogger::log('ct_profit_bulk_deduct', 'mlm_ct_profits', 0, [], [
        'master_id' => $masterId,
        'period' => "{$dateFrom} to {$dateTo}",
        'deducted' => $result['deducted'],
        'total_amount' => $result['amount'],
        'by' => $admin->name,
    ]);

    $result['_csrf'] = $newCsrf;
    echo json_encode($result);
    exit;
}

// ── Revert a credited profit ──────────────────────────────────────────────────
if ($action === 'revert') {
    $profitId = (int)($_POST['profit_id'] ?? 0);
    if (!$profitId) {
        echo json_encode(['success' => false, 'error' => 'Missing profit ID.', '_csrf' => $newCsrf]);
        exit;
    }

    $result = CTMasterService::revertProfit($profitId, (int)$admin->id);

    AuditLogger::log('ct_profit_revert', 'mlm_ct_profits', $profitId, [], [
        'amount' => $result['amount'] ?? 0,
        'user_id' => $result['user_id'] ?? 0,
        'level_reversed' => $result['level_commissions_reverted'] ?? 0,
        'by' => $admin->name,
    ]);

    $result['_csrf'] = $newCsrf;
    echo json_encode($result);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action: ' . $action, '_csrf' => $newCsrf]);
