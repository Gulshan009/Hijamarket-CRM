<?php
/**
 * AJAX endpoint — PrimeX Copy Trading Profit Fetch, Deduct & Revert
 *
 * Actions:
 *   get_slave_accounts  — List active follower accounts under a master (DB only, instant)
 *   fetch_profits_chunk — Fetch profit from MT5 API for a batch of accounts
 *   deduct              — Deduct profit for a single account (withdraw from MT5 + credit wallets)
 *   bulk_deduct         — Deduct profits for multiple accounts
 *   revert              — Revert a previously applied deduction
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

// CSRF check
$csrfToken = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($csrfToken) || !hash_equals($_SESSION['_px_csrf'] ?? '', $csrfToken)) {
    echo json_encode(['success' => false, 'error' => 'CSRF token invalid. Reload the page.']);
    exit;
}
// Rotate CSRF
$_SESSION['_px_csrf'] = bin2hex(random_bytes(32));
$newCsrf = $_SESSION['_px_csrf'];

$action = $_POST['action'] ?? '';

// ── Settings ──────────────────────────────────────────────────────────────────
$userSharePct  = (float)pxSetting('regular_user_share_pct', '50');
$compSharePct  = (float)pxSetting('regular_company_share_pct', '50');
$multiplier    = (float)pxSetting('compounding_unlock_multiplier', '2');
$deductComment = pxSetting('profit_deduction_comment', 'PrimeX Profit Distribution');

// ══════════════════════════════════════════════════════════════════════════════
// GET SLAVE ACCOUNTS (DB only — no MT5 calls)
// ══════════════════════════════════════════════════════════════════════════════
if ($action === 'get_slave_accounts') {
    $masterId = (int)($_POST['master_id'] ?? 0);
    if (!$masterId) {
        echo json_encode(['success' => false, 'error' => 'Select a master account.', '_csrf' => $newCsrf]);
        exit;
    }
    $accounts = pxRows(
        "SELECT a.id AS account_id, a.mt5_login, a.user_id, a.principal, a.mode,
                u.first_name, u.last_name, u.email,
                COALESCE(w.regular_wallet,0) AS regular_wallet,
                COALESCE(w.compounding_wallet,0) AS compounding_wallet
         FROM px_mt5_accounts a
         JOIN rank_user_profiles u ON u.id = a.user_id
         LEFT JOIN px_wallets w ON w.account_id = a.id
         WHERE a.master_id=? AND a.status='active'
         ORDER BY a.mt5_login",
        [$masterId]
    );
    $list = [];
    foreach ($accounts as $a) {
        $list[] = [
            'account_id'  => (int)$a->account_id,
            'mt5_login'   => (int)$a->mt5_login,
            'user_id'     => (int)$a->user_id,
            'user_name'   => $a->first_name . ' ' . $a->last_name,
            'email'       => $a->email,
            'principal'   => (float)$a->principal,
            'mode'        => $a->mode,
            'wallet'      => $a->mode === 'compounding' ? (float)$a->compounding_wallet : (float)$a->regular_wallet,
        ];
    }
    echo json_encode(['success' => true, 'accounts' => $list, 'total' => count($list), '_csrf' => $newCsrf]);
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// FETCH PROFITS CHUNK (MT5 API calls in batch)
// ══════════════════════════════════════════════════════════════════════════════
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
    $accounts = pxRows(
        "SELECT a.id AS account_id, a.mt5_login, a.user_id, a.principal, a.mode,
                u.first_name, u.last_name, u.email,
                COALESCE(w.regular_wallet,0) AS regular_wallet,
                COALESCE(w.compounding_wallet,0) AS compounding_wallet
         FROM px_mt5_accounts a
         JOIN rank_user_profiles u ON u.id = a.user_id
         LEFT JOIN px_wallets w ON w.account_id = a.id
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

        $login = (int)$acct->mt5_login;

        // Fetch deals from MT5 API
        $fromTs = $dateFrom . 'T00:00:00';
        $toTs   = $dateTo   . 'T23:59:59';
        $dealRes = mt5Get("/api/deal/{$login}/range?from=" . urlencode($fromTs) . "&to=" . urlencode($toTs));

        $profit = 0.0;
        $trades = 0;
        $balance = 0.0;
        $equity  = 0.0;
        $error   = null;

        if (!empty($dealRes['success'])) {
            $deals = $dealRes['deals'] ?? $dealRes['data'] ?? $dealRes ?? [];
            if (is_array($deals)) {
                foreach ($deals as $deal) {
                    if (!is_array($deal)) continue;
                    $action2 = $deal['action'] ?? $deal['Action'] ?? '';
                    if (stripos($action2, 'BALANCE') !== false || stripos($action2, 'CREDIT') !== false) continue;
                    $profit += (float)($deal['profit'] ?? $deal['Profit'] ?? 0)
                             + (float)($deal['commission'] ?? $deal['Commission'] ?? 0)
                             + (float)($deal['swap'] ?? $deal['Swap'] ?? 0);
                    $trades++;
                }
            }
            // Try to get live balance/equity
            $infoRes = mt5Get("/api/User/{$login}");
            if (!empty($infoRes['success'])) {
                $balance = (float)($infoRes['balance'] ?? $infoRes['Balance'] ?? 0);
                $equity  = (float)($infoRes['equity']  ?? $infoRes['Equity']  ?? 0);
            }
        } else {
            $error = $dealRes['error'] ?? 'MT5 API error';
            $errors++;
        }

        // Check for existing deduction in this period
        $existing = pxRow(
            "SELECT id, status, deducted_amount FROM px_profit_deductions
             WHERE account_id=? AND period_from=? AND period_to=? AND status='applied'",
            [$acctId, $dateFrom, $dateTo]
        );

        $wallet = $acct->mode === 'compounding' ? (float)$acct->compounding_wallet : (float)$acct->regular_wallet;

        $results[] = [
            'account_id'       => (int)$acct->account_id,
            'mt5_login'        => (int)$acct->mt5_login,
            'user_id'          => (int)$acct->user_id,
            'user_name'        => $acct->first_name . ' ' . $acct->last_name,
            'email'            => $acct->email,
            'principal'        => (float)$acct->principal,
            'mode'             => $acct->mode,
            'wallet'           => $wallet,
            'profit'           => round($profit, 2),
            'trades'           => $trades,
            'balance'          => round($balance, 2),
            'equity'           => round($equity, 2),
            'error'            => $error,
            'already_deducted' => $existing ? true : false,
            'existing_profit_id' => $existing ? (int)$existing->id : null,
            'existing_amount'  => $existing ? (float)$existing->deducted_amount : null,
        ];

        if (!$error) { $totalP += round($profit, 2); }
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

// ══════════════════════════════════════════════════════════════════════════════
// DEDUCT SINGLE ACCOUNT
// ══════════════════════════════════════════════════════════════════════════════
if ($action === 'deduct') {
    $acctId   = (int)($_POST['account_id'] ?? 0);
    $profit   = (float)($_POST['profit'] ?? 0);
    $dateFrom = trim($_POST['date_from'] ?? '');
    $dateTo   = trim($_POST['date_to']   ?? '');

    if (!$acctId || $profit <= 0 || !$dateFrom || !$dateTo) {
        echo json_encode(['success' => false, 'error' => 'Missing required fields.', '_csrf' => $newCsrf]);
        exit;
    }

    // Load account
    $acct = pxRow("SELECT * FROM px_mt5_accounts WHERE id=? AND status='active'", [$acctId]);
    if (!$acct) {
        echo json_encode(['success' => false, 'error' => 'Account not found or inactive.', '_csrf' => $newCsrf]);
        exit;
    }

    // Check for duplicate
    $dup = pxRow(
        "SELECT id FROM px_profit_deductions WHERE account_id=? AND period_from=? AND period_to=? AND status='applied'",
        [$acctId, $dateFrom, $dateTo]
    );
    if ($dup) {
        echo json_encode(['success' => false, 'error' => 'Already deducted for this period.', '_csrf' => $newCsrf]);
        exit;
    }

    // Withdraw from MT5 — amount depends on mode
    $profit = round($profit, 2);
    $regularShare     = 0.0;
    $companyShare     = 0.0;
    $compoundingShare = 0.0;
    $withdrawAmount   = 0.0;
    $mode = $acct->mode ?? 'regular';

    if ($mode === 'regular') {
        $regularShare   = round($profit * ($userSharePct / 100), 2);
        $companyShare   = round($profit - $regularShare, 2);
        $withdrawAmount = $profit;
    } elseif ($mode === 'compounding') {
        // Compounding: 50% stays in MT5, 50% withdrawn to company wallet
        $companyShare   = round($profit * 0.50, 2);
        $withdrawAmount = $companyShare;
    }

    $withdrawRes = mt5Post('/api/balance/withdraw', [
        'login'   => (int)$acct->mt5_login,
        'amount'  => $withdrawAmount,
        'comment' => $deductComment,
    ]);

    if (empty($withdrawRes['success'])) {
        echo json_encode(['success' => false, 'error' => 'MT5 withdraw failed: ' . ($withdrawRes['error'] ?? 'Unknown'), '_csrf' => $newCsrf]);
        exit;
    }

    // Ensure wallet exists
    $wallet = pxEnsureWallet((int)$acct->user_id, $acctId);

    if ($mode === 'regular') {
        pxAffect(
            "UPDATE px_wallets SET regular_wallet = regular_wallet + ?,
                                   company_profit_wallet = company_profit_wallet + ?,
                                   total_profit_credited = total_profit_credited + ?
             WHERE account_id = ?",
            [$regularShare, $companyShare, $profit, $acctId]
        );
    } elseif ($mode === 'compounding') {
        // 50% withdrawn → company_profit_wallet; 50% remains in MT5
        pxAffect(
            "UPDATE px_wallets SET company_profit_wallet = company_profit_wallet + ?,
                                   total_profit_credited = total_profit_credited + ?
             WHERE account_id = ?",
            [$companyShare, $profit, $acctId]
        );

        // Check unlock
        $updatedWallet = pxRow("SELECT * FROM px_wallets WHERE account_id=?", [$acctId]);
        $unlockTarget = (float)$acct->principal * $multiplier;
        if (!$updatedWallet->compounding_unlocked && (float)$updatedWallet->total_profit_credited >= $unlockTarget) {
            pxAffect("UPDATE px_wallets SET compounding_unlocked = 1 WHERE account_id=?", [$acctId]);
            pxNotify((int)$acct->user_id, 'Compounding Wallet Unlocked! 🎉',
                "Your compounding wallet for MT5 {$acct->mt5_login} is now unlocked!",
                'success');
        }
    }

    // Log deduction
    $profitId = pxExec(
        "INSERT INTO px_profit_deductions (user_id, account_id, mt5_login, gross_profit, deducted_amount,
            regular_share, company_share, compounding_share, period_from, period_to, status, applied_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,'applied',?)",
        [(int)$acct->user_id, $acctId, $acct->mt5_login, $profit, $withdrawAmount,
         $regularShare, $companyShare, $compoundingShare, $dateFrom, $dateTo, (int)$admin->id]
    );

    AuditLogger::log('ct_profit_deduct', [
        'profit_id' => $profitId,
        'account_id' => $acctId,
        'mt5_login'  => $acct->mt5_login,
        'profit'     => $profit,
        'mode'       => $mode,
        'period'     => "{$dateFrom} to {$dateTo}",
    ], (int)$admin->id, (int)$acct->user_id);

    // Trigger level distribution from company share
    $levelPayouts = 0;
    if ($companyShare > 0) {
        try {
            $distPayouts = DistributionService::autoDistribute(
                (int)$acct->user_id,
                $companyShare,
                "CT Profit: MT5 #{$acct->mt5_login} ({$dateFrom} to {$dateTo})",
                $acct->mt5_login,
                (int)$admin->id
            );
            $levelPayouts = count($distPayouts);
        } catch (\Throwable $e) { /* non-fatal — deduction already applied */ }
    }

    echo json_encode([
        'success'          => true,
        'profit_id'        => $profitId,
        'mode'             => $mode,
        'regular_share'    => $regularShare,
        'company_share'    => $companyShare,
        'compounding_share'=> $compoundingShare,
        'level_payouts'    => $levelPayouts,
        '_csrf'            => $newCsrf,
    ]);
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// BULK DEDUCT
// ══════════════════════════════════════════════════════════════════════════════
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

    $deducted    = 0;
    $totalAmount = 0.0;
    $errs        = [];

    foreach ($accounts as $item) {
        $acctId = (int)($item['account_id'] ?? 0);
        $profit = round((float)($item['profit'] ?? 0), 2);
        if ($acctId <= 0 || $profit <= 0) continue;

        $acct = pxRow("SELECT * FROM px_mt5_accounts WHERE id=? AND status='active'", [$acctId]);
        if (!$acct) { $errs[] = "Account #{$acctId} not found"; continue; }

        // Check duplicate
        $dup = pxRow(
            "SELECT id FROM px_profit_deductions WHERE account_id=? AND period_from=? AND period_to=? AND status='applied'",
            [$acctId, $dateFrom, $dateTo]
        );
        if ($dup) { $errs[] = "MT5 #{$acct->mt5_login} already deducted"; continue; }

        // Withdraw from MT5
        $withdrawRes = mt5Post('/api/balance/withdraw', [
            'login'   => (int)$acct->mt5_login,
            'amount'  => $profit,
            'comment' => $deductComment,
        ]);
        if (empty($withdrawRes['success'])) {
            $errs[] = "MT5 #{$acct->mt5_login} withdraw failed";
            continue;
        }

        // Ensure wallet
        pxEnsureWallet((int)$acct->user_id, $acctId);

        // Split based on mode
        $regularShare     = 0.0;
        $companyShare     = 0.0;
        $compoundingShare = 0.0;
        $withdrawAmount   = 0.0;
        $mode = $acct->mode ?? 'regular';

        if ($mode === 'regular') {
            $regularShare   = round($profit * ($userSharePct / 100), 2);
            $companyShare   = round($profit - $regularShare, 2);
            $withdrawAmount = $profit;
        } elseif ($mode === 'compounding') {
            // Compounding: 50% stays in MT5, 50% withdrawn to company wallet
            $companyShare   = round($profit * 0.50, 2);
            $withdrawAmount = $companyShare;
        }

        // Withdraw from MT5
        $withdrawRes = mt5Post('/api/balance/withdraw', [
            'login'   => (int)$acct->mt5_login,
            'amount'  => $withdrawAmount,
            'comment' => $deductComment,
        ]);
        if (empty($withdrawRes['success'])) {
            $errs[] = "MT5 #{$acct->mt5_login} withdraw failed";
            continue;
        }

        if ($mode === 'regular') {
            pxAffect(
                "UPDATE px_wallets SET regular_wallet = regular_wallet + ?,
                                       company_profit_wallet = company_profit_wallet + ?,
                                       total_profit_credited = total_profit_credited + ?
                 WHERE account_id = ?",
                [$regularShare, $companyShare, $profit, $acctId]
            );
        } elseif ($mode === 'compounding') {
            // 50% withdrawn → company_profit_wallet; 50% remains in MT5
            pxAffect(
                "UPDATE px_wallets SET company_profit_wallet = company_profit_wallet + ?,
                                       total_profit_credited = total_profit_credited + ?
                 WHERE account_id = ?",
                [$companyShare, $profit, $acctId]
            );
            // Check unlock
            $updatedWallet = pxRow("SELECT * FROM px_wallets WHERE account_id=?", [$acctId]);
            $unlockTarget = (float)$acct->principal * $multiplier;
            if ($updatedWallet && !$updatedWallet->compounding_unlocked && (float)$updatedWallet->total_profit_credited >= $unlockTarget) {
                pxAffect("UPDATE px_wallets SET compounding_unlocked = 1 WHERE account_id=?", [$acctId]);
                pxNotify((int)$acct->user_id, 'Compounding Wallet Unlocked! 🎉',
                    "Your compounding wallet for MT5 {$acct->mt5_login} is now unlocked!",
                    'success');
            }
        }

        pxExec(
            "INSERT INTO px_profit_deductions (user_id, account_id, mt5_login, gross_profit, deducted_amount,
                regular_share, company_share, compounding_share, period_from, period_to, status, applied_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,'applied',?)",
            [(int)$acct->user_id, $acctId, $acct->mt5_login, $profit, $withdrawAmount,
             $regularShare, $companyShare, $compoundingShare, $dateFrom, $dateTo, (int)$admin->id]
        );

        // Trigger level distribution from company share
        if ($companyShare > 0) {
            try {
                DistributionService::autoDistribute(
                    (int)$acct->user_id,
                    $companyShare,
                    "Bulk CT: MT5 #{$acct->mt5_login} ({$dateFrom} to {$dateTo})",
                    $acct->mt5_login,
                    (int)$admin->id
                );
            } catch (\Throwable $e) { /* non-fatal */ }
        }

        $deducted++;
        $totalAmount += $withdrawAmount;
    }

    AuditLogger::log('ct_profit_bulk_deduct', [
        'master_id'    => $masterId,
        'period'       => "{$dateFrom} to {$dateTo}",
        'deducted'     => $deducted,
        'total_amount' => $totalAmount,
        'errors'       => count($errs),
    ], (int)$admin->id);

    echo json_encode([
        'success'  => $deducted > 0,
        'deducted' => $deducted,
        'amount'   => round($totalAmount, 2),
        'errors'   => $errs,
        '_csrf'    => $newCsrf,
    ]);
    exit;
}

// ══════════════════════════════════════════════════════════════════════════════
// REVERT
// ══════════════════════════════════════════════════════════════════════════════
if ($action === 'revert') {
    $profitId = (int)($_POST['profit_id'] ?? 0);
    if (!$profitId) {
        echo json_encode(['success' => false, 'error' => 'Missing profit ID.', '_csrf' => $newCsrf]);
        exit;
    }

    $record = pxRow("SELECT * FROM px_profit_deductions WHERE id=? AND status='applied'", [$profitId]);
    if (!$record) {
        echo json_encode(['success' => false, 'error' => 'Deduction not found or already reverted.', '_csrf' => $newCsrf]);
        exit;
    }

    $acctId = (int)$record->account_id;
    $userId = (int)$record->user_id;

    // Deposit back to MT5
    $depositRes = mt5Post('/api/balance/deposit', [
        'login'   => (int)$record->mt5_login,
        'amount'  => (float)$record->deducted_amount,
        'comment' => 'PrimeX Profit Revert #' . $profitId,
    ]);

    if (empty($depositRes['success'])) {
        echo json_encode(['success' => false, 'error' => 'MT5 deposit-back failed: ' . ($depositRes['error'] ?? 'Unknown'), '_csrf' => $newCsrf]);
        exit;
    }

    // Reverse wallet credits — handles both old and new compounding logic
    $regularShare     = (float)$record->regular_share;
    $companyShare     = (float)$record->company_share;
    $compoundingShare = (float)$record->compounding_share;
    $grossProfit      = (float)$record->gross_profit;

    // Single update reverses all wallet types
    pxAffect(
        "UPDATE px_wallets SET regular_wallet = GREATEST(0, regular_wallet - ?),
                               company_profit_wallet = GREATEST(0, company_profit_wallet - ?),
                               compounding_wallet = GREATEST(0, compounding_wallet - ?),
                               total_profit_credited = GREATEST(0, total_profit_credited - ?)
         WHERE account_id = ?",
        [$regularShare, $companyShare, $compoundingShare, $grossProfit, $acctId]
    );

    // Mark as reverted
    pxAffect("UPDATE px_profit_deductions SET status='reverted', reverted_at=NOW(), notes=CONCAT(COALESCE(notes,''), ' [Reverted by admin]') WHERE id=?", [$profitId]);

    AuditLogger::log('ct_profit_revert', [
        'profit_id' => $profitId,
        'account_id' => $acctId,
        'amount'     => (float)$record->deducted_amount,
        'mt5_login'  => $record->mt5_login,
    ], (int)$admin->id, $userId);

    echo json_encode([
        'success'  => true,
        'amount'   => (float)$record->deducted_amount,
        'user_id'  => $userId,
        '_csrf'    => $newCsrf,
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action: ' . $action, '_csrf' => $newCsrf]);
