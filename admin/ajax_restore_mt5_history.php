<?php
/**
 * Admin AJAX — Restore MT5 Transaction History
 *
 * Fetches balance-type deals (deposits/withdrawals) from the MT5 server
 * for a given MT5 login and imports them into CRM tables.
 *
 * Deduplication: skips any deal whose deal_id already exists in crm_deposits or crm_withdrawals.
 *
 * Usage:  POST  ajax_restore_mt5_history.php
 *   Body:  client_id, mt5_login, [date_from], [date_to]
 *
 * Response: JSON { success, imported_deposits, imported_withdrawals, skipped, errors[], summary }
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

$clientId = (int)($_POST['client_id'] ?? 0);
$mt5Login = (int)($_POST['mt5_login'] ?? 0);
$dateFrom = trim($_POST['date_from'] ?? '');
$dateTo   = trim($_POST['date_to']   ?? '');

if (!$clientId || !$mt5Login) {
    echo json_encode(['success' => false, 'error' => 'Missing client_id or mt5_login']);
    exit;
}

// Verify the client owns this MT5 account
$acc = dbRow("SELECT * FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$clientId, $mt5Login]);
if (!$acc) {
    echo json_encode(['success' => false, 'error' => "MT5 #$mt5Login is not linked to client #$clientId"]);
    exit;
}

$_demoCl = isDemoMode() ? ' AND is_demo=1' : '';
$client = dbRow("SELECT * FROM crm_clients WHERE id=?$_demoCl", [$clientId]);
if (!$client) {
    echo json_encode(['success' => false, 'error' => 'Client not found']);
    exit;
}

// Default: fetch from account creation (2020-01-01) to today if no dates given
if (!$dateFrom) $dateFrom = '2020-01-01';
if (!$dateTo)   $dateTo   = date('Y-m-d');

// Validate date format
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    echo json_encode(['success' => false, 'error' => 'Invalid date format. Use YYYY-MM-DD']);
    exit;
}

// ── Fetch deals from MT5 API ──────────────────────────────────────────────────
$dealRes = apiGetLong("/api/deal/{$mt5Login}/range?from={$dateFrom}&to={$dateTo}");

if (!($dealRes['success'] ?? false)) {
    echo json_encode([
        'success' => false,
        'error'   => 'Failed to fetch deals from MT5: ' . ($dealRes['error'] ?? $dealRes['message'] ?? 'Unknown error')
    ]);
    exit;
}

$deals = $dealRes['deals'] ?? [];

// ── Get existing deal_ids already in CRM to avoid duplicates ──────────────────
$existingDepDeals = [];
$rows = dbRows("SELECT deal_id FROM crm_deposits WHERE client_id=? AND deal_id IS NOT NULL AND deal_id > 0", [$clientId]);
foreach ($rows as $r) $existingDepDeals[(int)$r->deal_id] = true;

$existingWdDeals = [];
$rows = dbRows("SELECT deal_id FROM crm_withdrawals WHERE client_id=? AND deal_id IS NOT NULL AND deal_id > 0", [$clientId]);
foreach ($rows as $r) $existingWdDeals[(int)$r->deal_id] = true;

$existingBalOps = [];
$rows = dbRows("SELECT deal_id FROM crm_balance_ops WHERE client_id=? AND deal_id IS NOT NULL AND deal_id > 0", [$clientId]);
foreach ($rows as $r) $existingBalOps[(int)$r->deal_id] = true;

// ── Map MT5 deal action types ─────────────────────────────────────────────────
// Action 2 = Balance (deposit/withdrawal depending on profit sign)
// Action 3 = Credit
// Action 5 = Correction
// Action 6 = Bonus
$balanceActionNames = [
    'DEAL_BALANCE'    => 'Balance',
    'DEAL_CREDIT'     => 'Credit',
    'DEAL_CORRECTION' => 'Correction',
    'DEAL_BONUS'      => 'Bonus',
];
// Also handle numeric action field
$balanceActionNums = [2 => 'Balance', 3 => 'Credit', 5 => 'Correction', 6 => 'Bonus'];

$importedDeposits    = 0;
$importedWithdrawals = 0;
$importedBalOps      = 0;
$skipped             = 0;
$errors              = [];
$details             = [];

foreach ($deals as $deal) {
    $dealId  = (int)($deal['dealId'] ?? $deal['DealId'] ?? $deal['deal'] ?? 0);
    $action  = $deal['action']  ?? $deal['Action']  ?? '';
    $profit  = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
    $comment = (string)($deal['comment'] ?? $deal['Comment'] ?? '');
    $time    = $deal['time'] ?? $deal['Time'] ?? null;
    $symbol  = (string)($deal['symbol'] ?? $deal['Symbol'] ?? '');

    if (!$dealId) continue;

    // Determine if this is a balance-type deal
    $isBalance = false;
    $opType    = '';

    if (is_string($action)) {
        $actionUpper = strtoupper($action);
        foreach ($balanceActionNames as $key => $name) {
            if (strpos($actionUpper, $key) !== false || $actionUpper === $key) {
                $isBalance = true;
                $opType = $name;
                break;
            }
        }
        // Also check for "Balance", "Credit" as plain string
        if (!$isBalance) {
            $map = ['BALANCE' => 'Balance', 'CREDIT' => 'Credit', 'CORRECTION' => 'Correction', 'BONUS' => 'Bonus'];
            if (isset($map[$actionUpper])) {
                $isBalance = true;
                $opType = $map[$actionUpper];
            }
        }
    } elseif (is_numeric($action)) {
        $actionNum = (int)$action;
        if (isset($balanceActionNums[$actionNum])) {
            $isBalance = true;
            $opType = $balanceActionNums[$actionNum];
        }
    }

    if (!$isBalance || abs($profit) < 0.01) continue;

    // Parse deal timestamp
    $dealTime = $time ? date('Y-m-d H:i:s', strtotime($time)) : date('Y-m-d H:i:s');

    $amount = abs($profit);

    if ($profit > 0) {
        // ── DEPOSIT (positive balance operation) ──────────────────────────
        if (isset($existingDepDeals[$dealId]) || isset($existingBalOps[$dealId])) {
            $skipped++;
            continue;
        }

        // Insert into crm_deposits as approved (already on MT5)
        try {
            $depId = dbExec(
                "INSERT INTO crm_deposits (client_id, mt5_login, amount, currency, method, reference, notes, status, processed_at, deal_id, created_at)
                 VALUES (?, ?, ?, 'USD', 'MT5 Transfer', ?, ?, 'approved', ?, ?, ?)",
                [
                    $clientId, $mt5Login, $amount,
                    "Deal #$dealId",
                    "Restored from MT5 — $opType" . ($comment ? ": $comment" : ''),
                    $dealTime, $dealId, $dealTime
                ]
            );
            $importedDeposits++;

            // Insert into crm_balance_ops log
            dbExec(
                "INSERT INTO crm_balance_ops (client_id, mt5_login, op_type, amount, deal_id, comment, performed_by, status, created_at)
                 VALUES (?, ?, 'deposit_restore', ?, ?, ?, ?, 'ok', ?)",
                [$clientId, $mt5Login, $amount, $dealId, "Restored: $opType" . ($comment ? " — $comment" : ''), $admin->id, $dealTime]
            );
            $importedBalOps++;

            $details[] = ['type' => 'deposit', 'deal_id' => $dealId, 'amount' => $amount, 'date' => $dealTime, 'op' => $opType];

        } catch (\Throwable $e) {
            $errors[] = "Deposit deal #$dealId: " . $e->getMessage();
        }

    } else {
        // ── WITHDRAWAL (negative balance operation) ───────────────────────
        if (isset($existingWdDeals[$dealId]) || isset($existingBalOps[$dealId])) {
            $skipped++;
            continue;
        }

        try {
            dbExec(
                "INSERT INTO crm_withdrawals (client_id, mt5_login, amount, currency, method, notes, status, processed_at, deal_id, created_at)
                 VALUES (?, ?, ?, 'USD', 'MT5 Transfer', ?, 'approved', ?, ?, ?)",
                [
                    $clientId, $mt5Login, $amount,
                    "Restored from MT5 — $opType" . ($comment ? ": $comment" : ''),
                    $dealTime, $dealId, $dealTime
                ]
            );
            $importedWithdrawals++;

            // Insert into crm_balance_ops log
            dbExec(
                "INSERT INTO crm_balance_ops (client_id, mt5_login, op_type, amount, deal_id, comment, performed_by, status, created_at)
                 VALUES (?, ?, 'withdrawal_restore', ?, ?, ?, ?, 'ok', ?)",
                [$clientId, $mt5Login, -$amount, $dealId, "Restored: $opType" . ($comment ? " — $comment" : ''), $admin->id, $dealTime]
            );
            $importedBalOps++;

            $details[] = ['type' => 'withdrawal', 'deal_id' => $dealId, 'amount' => $amount, 'date' => $dealTime, 'op' => $opType];

        } catch (\Throwable $e) {
            $errors[] = "Withdrawal deal #$dealId: " . $e->getMessage();
        }
    }
}

// ── Audit log ─────────────────────────────────────────────────────────────────
$totalImported = $importedDeposits + $importedWithdrawals;
audit($admin->id, $admin->name, 'restore_mt5_history', 'client', $clientId,
    "Restored MT5 history for login #$mt5Login: {$importedDeposits} deposits, {$importedWithdrawals} withdrawals, {$skipped} skipped ($dateFrom → $dateTo)");

echo json_encode([
    'success'              => true,
    'total_deals'          => count($deals),
    'imported_deposits'    => $importedDeposits,
    'imported_withdrawals' => $importedWithdrawals,
    'imported_balance_ops' => $importedBalOps,
    'skipped'              => $skipped,
    'errors'               => $errors,
    'details'              => array_slice($details, 0, 50), // limit response size
    'summary'              => "$totalImported transactions imported ($importedDeposits deposits, $importedWithdrawals withdrawals). $skipped already existed."
]);
