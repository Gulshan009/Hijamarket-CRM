<?php
/**
 * PrimeX — Profit Deduction Cron
 * Runs periodically to deduct profits from MT5 accounts and distribute to wallets.
 *
 * For each active px_mt5_account:
 *  1. Fetch recent deals from MT5 API to calculate net profit since last run
 *  2. Withdraw the profit from MT5 account via balance withdraw API
 *  3. Regular mode: split 50/50 into regular_wallet + company_profit_wallet
 *  4. Compounding mode: 50% stays in MT5, 50% withdrawn to company_profit_wallet
 *  5. Log everything in px_profit_deductions
 *
 * Usage: php deduct_profits.php
 * Recommended: Run every hour or as needed
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php'; // loads config + RankService + DistributionService

$logFile = dirname(__DIR__).'/logs/profit_deduction_'.date('Y-m-d').'.log';
function clog(string $m): void {
    global $logFile;
    $line = '['.date('Y-m-d H:i:s').'] '.$m.PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND);
    echo $line;
}

clog('=== Profit Deduction Cron Start ===');

$multiplier    = (float)pxSetting('compounding_unlock_multiplier', '2');
$userSharePct  = (float)pxSetting('regular_user_share_pct', '50');
$compSharePct  = (float)pxSetting('regular_company_share_pct', '50');
$deductComment = pxSetting('profit_deduction_comment', 'PrimeX Profit Distribution');

// Get all active accounts with copy-trading subscriptions
$accounts = pxRows(
    "SELECT a.*, m.mt5_login AS master_login, m.display_name AS master_name
     FROM px_mt5_accounts a
     JOIN px_masters m ON m.id = a.master_id
     WHERE a.status = 'active' AND a.master_id IS NOT NULL"
);

clog('Active accounts to process: '.count($accounts));

$processedCount = 0;
$totalDeducted  = 0.0;
$errors         = 0;

foreach ($accounts as $acct) {
    $login = (int)$acct->mt5_login;
    $acctId = (int)$acct->id;
    $userId = (int)$acct->user_id;

    // Determine the period: last deduction → now
    $lastDeduction = pxRow(
        "SELECT period_to FROM px_profit_deductions WHERE account_id=? AND status='applied' ORDER BY period_to DESC LIMIT 1",
        [$acctId]
    );
    $periodFrom = $lastDeduction ? $lastDeduction->period_to : $acct->created_at;
    $periodTo   = date('Y-m-d H:i:s');

    // Fetch deals from MT5 API for this period
    $fromTs = strtotime($periodFrom);
    $toTs   = strtotime($periodTo);

    // Skip if period is too short (< 5 min)
    if (($toTs - $fromTs) < 300) {
        continue;
    }

    $dealRes = mt5Get("/api/deal/{$login}/range?from=".urlencode(date('Y-m-d\TH:i:s', $fromTs))."&to=".urlencode(date('Y-m-d\TH:i:s', $toTs)));

    if (empty($dealRes['success'])) {
        clog("WARN: Failed to fetch deals for MT5 $login: ".($dealRes['error'] ?? 'Unknown'));
        $errors++;
        continue;
    }

    // Calculate net profit from closed deals (action=DEAL_BALANCE excluded)
    $deals = $dealRes['deals'] ?? $dealRes['data'] ?? $dealRes ?? [];
    if (!is_array($deals)) {
        clog("WARN: No deals array for MT5 $login");
        continue;
    }

    $netProfit = 0.0;
    $dealIds = [];
    foreach ($deals as $deal) {
        if (!is_array($deal)) continue;
        $action = $deal['action'] ?? $deal['Action'] ?? '';
        // Include only buy/sell close deals (not balance ops)
        if (stripos($action, 'BALANCE') !== false || stripos($action, 'CREDIT') !== false) continue;
        $profit = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
        $commission = (float)($deal['commission'] ?? $deal['Commission'] ?? 0);
        $swap = (float)($deal['swap'] ?? $deal['Swap'] ?? 0);
        $netProfit += $profit + $commission + $swap;
        $dealIds[] = $deal['deal'] ?? $deal['Deal'] ?? $deal['id'] ?? '';
    }

    if ($netProfit <= 0) {
        clog("MT5 $login: No positive profit in period (net: ".number_format($netProfit,2).")");
        continue;
    }

    clog("MT5 $login: Gross profit = \$".number_format($netProfit,2)." from ".count($dealIds)." deal(s)");

    // Ensure wallet exists
    $wallet = pxEnsureWallet($userId, $acctId);

    // Distribute based on mode
    $regularShare     = 0.0;
    $companyShare     = 0.0;
    $compoundingShare = 0.0;
    $withdrawAmount   = 0.0;

    if ($acct->mode === 'regular') {
        $regularShare   = round($netProfit * ($userSharePct / 100), 2);
        $companyShare   = round($netProfit - $regularShare, 2);
        $withdrawAmount = round($netProfit, 2);

    } elseif ($acct->mode === 'compounding') {
        // Compounding: 50% stays in MT5, 50% withdrawn to company wallet
        $companyShare   = round($netProfit * 0.50, 2);
        $withdrawAmount = $companyShare; // Only withdraw the company portion
    }

    if ($withdrawAmount <= 0) {
        clog("MT5 $login: Nothing to withdraw (mode={$acct->mode})");
        continue;
    }

    // Withdraw from MT5 account
    $withdrawRes = mt5Post('/api/balance/withdraw', [
        'login'   => $login,
        'amount'  => $withdrawAmount,
        'comment' => $deductComment,
    ]);

    if (empty($withdrawRes['success'])) {
        clog("ERROR: MT5 withdraw failed for $login: ".($withdrawRes['error'] ?? 'Unknown'));
        $errors++;
        continue;
    }

    clog("MT5 $login: Withdrew \$".number_format($withdrawAmount,2)." from balance");

    if ($acct->mode === 'regular') {
        pxAffect(
            "UPDATE px_wallets SET regular_wallet = regular_wallet + ?,
                                   company_profit_wallet = company_profit_wallet + ?,
                                   total_profit_credited = total_profit_credited + ?
             WHERE account_id = ?",
            [$regularShare, $companyShare, $netProfit, $acctId]
        );
        clog("MT5 $login [REGULAR]: User wallet +\$".number_format($regularShare,2).", Company +\$".number_format($companyShare,2));

    } elseif ($acct->mode === 'compounding') {
        // 50% withdrawn → company_profit_wallet; 50% remains in MT5 (not withdrawn)
        pxAffect(
            "UPDATE px_wallets SET company_profit_wallet = company_profit_wallet + ?,
                                   total_profit_credited = total_profit_credited + ?
             WHERE account_id = ?",
            [$companyShare, $netProfit, $acctId]
        );

        // Check if compounding should unlock
        $updatedWallet = pxRow("SELECT * FROM px_wallets WHERE account_id=?", [$acctId]);
        $unlockTarget = (float)$acct->principal * $multiplier;
        if (!$updatedWallet->compounding_unlocked && (float)$updatedWallet->total_profit_credited >= $unlockTarget) {
            pxAffect("UPDATE px_wallets SET compounding_unlocked = 1 WHERE account_id=?", [$acctId]);
            pxNotify($userId, 'Compounding Wallet Unlocked! 🎉',
                "Your compounding wallet for MT5 {$acct->mt5_login} is now unlocked! Total profit has reached ".money((float)$updatedWallet->total_profit_credited).".",
                'success');
            clog("MT5 $login [COMPOUNDING]: *** WALLET UNLOCKED *** (profit ".number_format((float)$updatedWallet->total_profit_credited,2)." >= target ".number_format($unlockTarget,2).")");
        } else {
            clog("MT5 $login [COMPOUNDING]: Company wallet +\$".number_format($companyShare,2).", \$".number_format(round($netProfit * 0.50, 2),2)." stays in MT5 (total profit: ".number_format((float)$updatedWallet->total_profit_credited,2)." / target: ".number_format($unlockTarget,2).")");
        }
    }

    // Log the deduction
    pxExec(
        "INSERT INTO px_profit_deductions (user_id, account_id, mt5_login, gross_profit, deducted_amount,
            regular_share, company_share, compounding_share, deal_id, period_from, period_to, status, applied_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,'applied',0)",
        [$userId, $acctId, (string)$login, $netProfit, $withdrawAmount,
         $regularShare, $companyShare, $compoundingShare,
         implode(',', array_slice($dealIds, 0, 10)), $periodFrom, $periodTo]
    );
    // Trigger rank level distribution from the company's collected share
    if ($companyShare > 0) {
        try {
            $distPayouts = DistributionService::autoDistribute(
                $userId,
                $companyShare,
                "MT5 #{$login} profit {$periodFrom}→{$periodTo}",
                (string)$login
            );
            if ($distPayouts) {
                clog("MT5 $login: Level commissions distributed to ".count($distPayouts)." upline(s)");
            }
        } catch (\Throwable $ex) {
            clog("WARN: Level distribution failed for MT5 $login: ".$ex->getMessage());
        }
    }
    $processedCount++;
    $totalDeducted += $netProfit;
}

clog("=== Profit Deduction Cron Complete ===");
clog("Processed: $processedCount accounts | Total deducted: \$".number_format($totalDeducted,2)." | Errors: $errors");
