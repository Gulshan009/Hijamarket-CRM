<?php
/**
 * CTMasterService — Copy Trading Master Account Management
 *
 * Manages assignment of user MT5 accounts to master accounts,
 * monthly profit recording, and crediting to user withdrawal wallets.
 */
class CTMasterService
{
    /**
     * Get an available master account (one with capacity or the least loaded).
     * @param string $serviceType 'copy_trading' or 'robofund'
     */
    public static function getAvailableMaster(string $serviceType = 'copy_trading'): ?object
    {
        // Prefer a master that is active, matches service_type, and has capacity
        return mlmRow(
            "SELECT m.*, (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') AS current_count
             FROM mlm_ct_masters m
             WHERE m.status='active' AND m.service_type=?
               AND (m.max_slots=0 OR (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') < m.max_slots)
             ORDER BY current_count ASC, m.id ASC LIMIT 1",
            [$serviceType]
        );
    }

    /**
     * Assign an MT5 account to a master. Auto-picks if masterId is null.
     */
    public static function assignToMaster(int $mt5AccountId, ?int $masterId = null): array
    {
        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AccountId]);
        if (!$acct) return ['success' => false, 'error' => 'MT5 account not found'];

        if ($acct->master_id) {
            return ['success' => false, 'error' => 'Already assigned to master #' . $acct->master_id];
        }

        $svcType = $acct->service_type ?? 'copy_trading';

        if ($masterId) {
            $master = mlmRow("SELECT * FROM mlm_ct_masters WHERE id=? AND status='active'", [$masterId]);
        } else {
            $master = self::getAvailableMaster($svcType);
        }

        if (!$master) {
            return ['success' => false, 'error' => 'No available ' . ($svcType === 'robofund' ? 'RoboTrade' : 'Copy Trading') . ' master account'];
        }

        mlmAffect("UPDATE mlm_mt5_accounts SET master_id=? WHERE id=?", [(int)$master->id, $mt5AccountId]);
        return ['success' => true, 'master_id' => (int)$master->id, 'master_login' => (int)$master->mt5_login];
    }

    /**
     * Remove an MT5 account from its master.
     */
    public static function removeFromMaster(int $mt5AccountId): bool
    {
        return mlmAffect("UPDATE mlm_mt5_accounts SET master_id=NULL WHERE id=?", [$mt5AccountId]) > 0;
    }

    /**
     * Record monthly profit for an individual MT5 account.
     */
    public static function recordProfit(int $mt5AccountId, float $profit, int $year, int $month, string $notes = ''): array
    {
        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AccountId]);
        if (!$acct) return ['success' => false, 'error' => 'MT5 account not found'];

        // Prevent duplicate for same month
        $exists = mlmRow(
            "SELECT id FROM mlm_ct_profits WHERE mt5_account_id=? AND profit_year=? AND profit_month=?",
            [$mt5AccountId, $year, $month]
        );
        if ($exists) {
            return ['success' => false, 'error' => "Profit already recorded for $year-$month"];
        }

        $id = mlmExec(
            "INSERT INTO mlm_ct_profits (mt5_account_id, user_id, master_id, profit_amount, profit_year, profit_month, notes)
             VALUES (?,?,?,?,?,?,?)",
            [$mt5AccountId, (int)$acct->user_id, $acct->master_id ?: null, $profit, $year, $month, $notes ?: null]
        );

        return ['success' => true, 'profit_id' => $id];
    }

    /**
     * Credit a recorded profit to the user's withdrawal wallet.
     */
    public static function creditProfit(int $profitId, ?int $adminId = null): array
    {
        $p = mlmRow("SELECT * FROM mlm_ct_profits WHERE id=? AND status='recorded'", [$profitId]);
        if (!$p) return ['success' => false, 'error' => 'Profit not found or already credited'];

        global $mlm_db;
        try {
            $mlm_db->beginTransaction();

            mlmAffect(
                "UPDATE mlm_ct_profits SET status='credited', credited_at=NOW(), credited_by=? WHERE id=?",
                [$adminId, $profitId]
            );

            mlmAffect(
                "UPDATE mlm_users SET withdrawal_wallet=withdrawal_wallet+? WHERE id=?",
                [(float)$p->profit_amount, (int)$p->user_id]
            );

            // Distribute level income to upline INSIDE the transaction for atomicity
            $origTxnId = (int)mlmVal(
                "SELECT id FROM mlm_transactions WHERE mt5_account_id=? AND service_type='copy_trading' ORDER BY id LIMIT 1",
                [(int)$p->mt5_account_id]
            );
            LevelIncomeCalculator::distributeOnEarnings(
                (int)$p->user_id,
                (float)$p->profit_amount,
                'ct_profit',
                $origTxnId ?: null,
                $profitId
            );

            $mlm_db->commit();

            // Notify user
            $monthName = date('F Y', mktime(0, 0, 0, (int)$p->profit_month, 1, (int)$p->profit_year));
            mlmNotify(
                (int)$p->user_id,
                'Copy Trading Profit Credited 💰',
                'Your copy trading profit of ' . money((float)$p->profit_amount) . ' for ' . $monthName . ' has been credited to your withdrawal wallet.',
                'success',
                MLM_USER_URL . '/withdrawals.php'
            );

            return ['success' => true, 'amount' => (float)$p->profit_amount, 'user_id' => (int)$p->user_id];
        } catch (\Exception $e) {
            $mlm_db->rollBack();
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Bulk credit all recorded (uncredited) profits for a given month.
     */
    public static function bulkCredit(int $year, int $month, ?int $adminId = null): array
    {
        $profits = mlmRows(
            "SELECT id FROM mlm_ct_profits WHERE profit_year=? AND profit_month=? AND status='recorded'",
            [$year, $month]
        );

        $credited = 0;
        $errors   = [];
        foreach ($profits as $p) {
            $result = self::creditProfit((int)$p->id, $adminId);
            if ($result['success'] ?? false) {
                $credited++;
            } else {
                $errors[] = "Profit #{$p->id}: " . ($result['error'] ?? 'unknown');
            }
        }

        return ['credited' => $credited, 'total' => count($profits), 'errors' => $errors];
    }

    /**
     * Get all master accounts with slot counts.
     */
    /**
     * Get all master accounts with slot counts.
     * @param string|null $serviceType Filter by service_type, or null for all
     */
    public static function getAllMasters(?string $serviceType = null): array
    {
        $where = '';
        $params = [];
        if ($serviceType) {
            $where = 'WHERE m.service_type=?';
            $params = [$serviceType];
        }
        return mlmRows(
            "SELECT m.*,
                    (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') AS active_slots,
                    (SELECT COALESCE(SUM(p.profit_amount),0) FROM mlm_ct_profits p WHERE p.master_id=m.id AND p.status='credited') AS total_profit_credited,
                    (SELECT COALESCE(SUM(p.profit_amount),0) FROM mlm_ct_profits p WHERE p.master_id=m.id AND p.status='recorded') AS pending_profit
             FROM mlm_ct_masters m
             $where
             ORDER BY m.service_type ASC, m.status ASC, m.id ASC",
            $params
        );
    }

    /**
     * Get aggregate stats for the admin overview.
     */
    public static function getStats(): array
    {
        $totalMasters     = (int)mlmVal("SELECT COUNT(*) FROM mlm_ct_masters WHERE status='active'");
        $totalAssigned    = (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts WHERE master_id IS NOT NULL AND status='active'");
        $totalProfitRec   = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE status='recorded'");
        $totalProfitCred  = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE status='credited'");
        $totalWalletBal   = (float)mlmVal("SELECT COALESCE(SUM(withdrawal_wallet),0) FROM mlm_users WHERE withdrawal_wallet > 0");

        return [
            'total_masters'         => $totalMasters,
            'total_assigned'        => $totalAssigned,
            'profit_recorded'       => $totalProfitRec,
            'profit_credited'       => $totalProfitCred,
            'total_wallet_balance'  => $totalWalletBal,
        ];
    }

    /**
     * Get accounts under a master with user info.
     */
    public static function getMasterAccounts(int $masterId): array
    {
        return mlmRows(
            "SELECT a.*, u.first_name, u.last_name, u.email, u.withdrawal_wallet,
                    (SELECT COALESCE(SUM(p.profit_amount),0) FROM mlm_ct_profits p WHERE p.mt5_account_id=a.id AND p.status='credited') AS total_credited
             FROM mlm_mt5_accounts a
             JOIN mlm_users u ON u.id = a.user_id
             WHERE a.master_id=? AND a.status='active'
             ORDER BY a.created_at DESC",
            [$masterId]
        );
    }

    // ── Profit Fetch & Deduction System ───────────────────────────────────────

    /**
     * Fetch profit for a single MT5 account from the API for a date range.
     * Returns deal summary with total profit (closed P/L, not balance ops).
     */
    public static function fetchAccountProfit(int $mt5Login, string $dateFrom, string $dateTo): array
    {
        // ── 1) Always fetch live balance/equity from MT5 first ─────────────────
        // Use the profile endpoint which returns both balance and equity
        $acctRes = mt5Get("/api/account/{$mt5Login}/profile");
        $balance = 0.0;
        $equity  = 0.0;
        if ($acctRes['success'] ?? false) {
            $info    = $acctRes['account'] ?? $acctRes; // profile wraps under 'account' key
            $balance = (float)($info['balance'] ?? $info['Balance'] ?? 0);
            $equity  = (float)($info['equity']  ?? $info['Equity']  ?? $balance);
        }
        // Fallback: plain accounts endpoint
        if ($balance == 0.0 && $equity == 0.0) {
            $acctRes2 = mt5Get("/api/accounts/{$mt5Login}");
            if ($acctRes2['success'] ?? false) {
                $equity  = (float)($acctRes2['equity']  ?? $acctRes2['Equity']  ?? 0);
                $balance = (float)($acctRes2['balance'] ?? $acctRes2['Balance'] ?? $equity);
            }
        }

        // ── 2) Fetch closed P/L from deal history ──────────────────────────────
        $res = mt5GetLong("/api/deal/{$mt5Login}/range?from={$dateFrom}&to={$dateTo}");
        if (!($res['success'] ?? false)) {
            // Return balance/equity even on deals error so table always shows live MT5 data
            return [
                'success' => false,
                'error'   => $res['error'] ?? $res['message'] ?? 'MT5 API error',
                'balance' => $balance,
                'equity'  => $equity,
                'profit'  => 0.0,
                'trades'  => 0,
            ];
        }

        $deals  = $res['deals'] ?? [];
        $profit = 0.0;
        $trades = 0;

        foreach ($deals as $deal) {
            $action = $deal['action'] ?? $deal['Action'] ?? '';
            $symbol = (string)($deal['symbol'] ?? $deal['Symbol'] ?? '');
            $pnl    = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);

            // Only count real trade deals (buy/sell), not balance/credit operations
            // Action 0=Buy, 1=Sell are trade deals; symbol must be non-empty
            $isTrade = false;
            if (is_numeric($action)) {
                $isTrade = in_array((int)$action, [0, 1], true);
            } else {
                $actionUpper = strtoupper((string)$action);
                $isTrade = in_array($actionUpper, ['BUY', 'SELL', 'DEAL_BUY', 'DEAL_SELL'], true);
            }

            if ($isTrade && $symbol !== '') {
                $profit += $pnl;
                $trades++;
            }
        }

        return [
            'success'     => true,
            'profit'      => round($profit, 2),
            'trades'      => $trades,
            'balance'     => $balance,
            'equity'      => $equity,
            'deals_count' => count($deals),
        ];
    }

    /**
     * Fetch profits for all accounts under a master for a date range.
     */
    public static function fetchMasterProfits(int $masterId, string $dateFrom, string $dateTo): array
    {
        $accounts = mlmRows(
            "SELECT a.*, u.first_name, u.last_name, u.email, u.withdrawal_wallet
             FROM mlm_mt5_accounts a
             JOIN mlm_users u ON u.id = a.user_id
             WHERE a.master_id=? AND a.status='active'
             ORDER BY a.mt5_login",
            [$masterId]
        );

        $results  = [];
        $totalP   = 0.0;
        $errors   = 0;

        foreach ($accounts as $acct) {
            $r = self::fetchAccountProfit((int)$acct->mt5_login, $dateFrom, $dateTo);
            $profit = $r['profit'] ?? 0;
            $results[] = [
                'account_id'  => (int)$acct->id,
                'mt5_login'   => (int)$acct->mt5_login,
                'user_id'     => (int)$acct->user_id,
                'user_name'   => $acct->first_name . ' ' . $acct->last_name,
                'email'       => $acct->email,
                'initial_deposit' => (float)$acct->initial_deposit,
                'current_equity'  => (float)$acct->current_equity,
                'wallet'      => (float)$acct->withdrawal_wallet,
                'profit'      => (float)$profit,
                'trades'      => $r['trades'] ?? 0,
                'balance'     => $r['balance'] ?? 0,
                'equity'      => $r['equity'] ?? 0,
                'error'       => $r['error'] ?? null,
            ];
            if ($r['success'] ?? false) {
                $totalP += (float)$profit;
            } else {
                $errors++;
            }
        }

        return [
            'success'      => true,
            'accounts'     => $results,
            'total_profit' => round($totalP, 2),
            'total_count'  => count($accounts),
            'error_count'  => $errors,
        ];
    }

    /**
     * Deduct (record + credit) profit for an account from a date range fetch.
     * Combines recordProfit + creditProfit into one atomic operation.
     */
    public static function deductProfit(
        int $mt5AccountId, float $profit, string $dateFrom, string $dateTo,
        float $fetchedBalance, float $fetchedEquity, ?int $adminId = null, string $notes = ''
    ): array
    {
        if ($profit <= 0) return ['success' => false, 'error' => 'Profit must be positive'];

        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AccountId]);
        if (!$acct) return ['success' => false, 'error' => 'MT5 account not found'];

        // Prevent duplicate deduction for exact same date range
        $exists = mlmRow(
            "SELECT id FROM mlm_ct_profits WHERE mt5_account_id=? AND period_from=? AND period_to=? AND status IN ('recorded','credited')",
            [$mt5AccountId, $dateFrom, $dateTo]
        );
        if ($exists) {
            return ['success' => false, 'error' => "Profit already deducted for {$dateFrom} to {$dateTo}"];
        }

        // ── Fetch live balance/equity & withdraw from MT5 ────────────────────
        $mt5Login = (int)$acct->mt5_login;

        // Live snapshot taken immediately before withdrawal
        $acctInfo    = mt5Get("/api/account/{$mt5Login}/profile");
        $liveBalance = 0.0;
        $liveEquity  = 0.0;
        if ($acctInfo['success'] ?? false) {
            $info        = $acctInfo['account'] ?? $acctInfo;
            $liveBalance = (float)($info['balance'] ?? $info['Balance'] ?? 0);
            $liveEquity  = (float)($info['equity']  ?? $info['Equity']  ?? $liveBalance);
        }
        if ($liveBalance == 0.0 && $liveEquity == 0.0) {
            $acctInfo2   = mt5Get("/api/accounts/{$mt5Login}");
            if ($acctInfo2['success'] ?? false) {
                $liveEquity  = (float)($acctInfo2['equity']  ?? $acctInfo2['Equity']  ?? 0);
                $liveBalance = (float)($acctInfo2['balance'] ?? $acctInfo2['Balance'] ?? $liveEquity);
            } else {
                $liveBalance = $fetchedBalance;
                $liveEquity  = $fetchedEquity;
            }
        }
        // Final fallback to browser-passed values if both endpoints returned zero
        if ($liveBalance == 0.0 && $liveEquity == 0.0) {
            $liveBalance = $fetchedBalance;
            $liveEquity  = $fetchedEquity;
        }

        $mt5Res = mt5Post('/api/balance/withdraw', [
            'login'   => $mt5Login,
            'amount'  => $profit,
            'comment' => "CT profit deduction {$dateFrom} to {$dateTo}",
        ]);
        if (!($mt5Res['success'] ?? false)) {
            $mt5Err = $mt5Res['error'] ?? $mt5Res['message'] ?? 'MT5 API withdrawal failed';
            return ['success' => false, 'error' => "MT5 withdraw failed for #{$mt5Login}: {$mt5Err}"];
        }

        $year  = (int)date('Y', strtotime($dateFrom));
        $month = (int)date('n', strtotime($dateFrom));

        global $mlm_db;
        try {
            $mlm_db->beginTransaction();

            // Insert profit record as 'credited' directly (deduction = immediate credit)
            $profitId = mlmExec(
                "INSERT INTO mlm_ct_profits
                 (mt5_account_id, user_id, master_id, profit_amount, profit_year, profit_month,
                  period_from, period_to, fetched_balance, fetched_equity,
                  status, credited_at, credited_by, notes)
                 VALUES (?,?,?,?,?,?,?,?,?,?,'credited',NOW(),?,?)",
                [
                    $mt5AccountId, (int)$acct->user_id, $acct->master_id ?: null,
                    $profit, $year, $month,
                    $dateFrom, $dateTo, $liveBalance, $liveEquity,
                    $adminId,
                    $notes ?: "Profit deduction {$dateFrom} to {$dateTo}"
                ]
            );

            // Credit to user's withdrawal wallet
            mlmAffect(
                "UPDATE mlm_users SET withdrawal_wallet=withdrawal_wallet+? WHERE id=?",
                [$profit, (int)$acct->user_id]
            );

            // Distribute level income to upline chain (commission trigger)
            $origTxnId = (int)mlmVal(
                "SELECT id FROM mlm_transactions WHERE mt5_account_id=? AND service_type='copy_trading' ORDER BY id LIMIT 1",
                [$mt5AccountId]
            );
            LevelIncomeCalculator::distributeOnEarnings(
                (int)$acct->user_id,
                $profit,
                'ct_profit',
                $origTxnId ?: null,
                $profitId
            );

            $mlm_db->commit();

            // Notify user
            $periodLabel = date('d M Y', strtotime($dateFrom)) . ' — ' . date('d M Y', strtotime($dateTo));
            mlmNotify(
                (int)$acct->user_id,
                'Copy Trading Profit Credited 💰',
                'Your copy trading profit of ' . money($profit) . ' for period ' . $periodLabel . ' has been credited to your withdrawal wallet.',
                'success',
                MLM_USER_URL . '/withdrawals.php'
            );

            return ['success' => true, 'profit_id' => $profitId, 'amount' => $profit, 'user_id' => (int)$acct->user_id, 'live_balance' => $liveBalance, 'live_equity' => $liveEquity];
        } catch (\Exception $e) {
            $mlm_db->rollBack();
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Bulk deduct profits for all accounts with positive profit under a master.
     */
    public static function bulkDeduct(
        int $masterId, array $accountProfits, string $dateFrom, string $dateTo, ?int $adminId = null
    ): array
    {
        $deducted = 0;
        $skipped  = 0;
        $errors   = [];
        $totalAmt = 0.0;

        foreach ($accountProfits as $ap) {
            $acctId = (int)($ap['account_id'] ?? 0);
            $profit = (float)($ap['profit'] ?? 0);
            $balance = (float)($ap['balance'] ?? 0);
            $equity  = (float)($ap['equity'] ?? 0);

            if ($profit <= 0 || $acctId <= 0) {
                $skipped++;
                continue;
            }

            $r = self::deductProfit($acctId, $profit, $dateFrom, $dateTo, $balance, $equity, $adminId);
            if ($r['success'] ?? false) {
                $deducted++;
                $totalAmt += $profit;
            } else {
                $errors[] = "Acct #{$acctId}: " . ($r['error'] ?? 'unknown');
            }
        }

        return [
            'deducted' => $deducted,
            'skipped'  => $skipped,
            'total'    => count($accountProfits),
            'amount'   => round($totalAmt, 2),
            'errors'   => $errors,
        ];
    }

    /**
     * Revert a credited profit — removes amount from wallet and reverses level income.
     */
    public static function revertProfit(int $profitId, ?int $adminId = null): array
    {
        $p = mlmRow("SELECT * FROM mlm_ct_profits WHERE id=? AND status='credited'", [$profitId]);
        if (!$p) return ['success' => false, 'error' => 'Profit not found or not in credited status'];

        // ── Deposit profit back to MT5 account ──────────────────────────────
        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [(int)$p->mt5_account_id]);
        if ($acct) {
            $mt5Login = (int)$acct->mt5_login;
            $mt5Res = mt5Post('/api/balance/deposit', [
                'login'   => $mt5Login,
                'amount'  => (float)$p->profit_amount,
                'comment' => "CT profit revert #" . $profitId,
            ]);
            if (!($mt5Res['success'] ?? false)) {
                $mt5Err = $mt5Res['error'] ?? $mt5Res['message'] ?? 'MT5 API deposit failed';
                return ['success' => false, 'error' => "MT5 deposit-back failed for #{$mt5Login}: {$mt5Err}"];
            }
        }

        global $mlm_db;
        try {
            $mlm_db->beginTransaction();

            // Mark as reverted
            mlmAffect(
                "UPDATE mlm_ct_profits SET status='reverted', reverted_at=NOW(), reverted_by=? WHERE id=?",
                [$adminId, $profitId]
            );

            // Deduct from user's withdrawal wallet (floor at 0)
            mlmAffect(
                "UPDATE mlm_users SET withdrawal_wallet=GREATEST(0, withdrawal_wallet-?) WHERE id=?",
                [(float)$p->profit_amount, (int)$p->user_id]
            );

            // Reverse level income commissions that were generated from this profit
            $commissions = mlmRows(
                "SELECT id, user_id, amount FROM mlm_commissions
                 WHERE type='level' AND source_user_id=? AND notes LIKE '%ct_profit%'
                   AND notes LIKE ? AND status='paid'",
                [(int)$p->user_id, '%' . money((float)$p->profit_amount) . '%']
            );

            // More precise: find commissions linked to this profit_id via the ref field
            // The LevelIncomeCalculator stores profit_id as the 5th param, let's search by profit record context
            $levelCommissions = mlmRows(
                "SELECT id, user_id, amount FROM mlm_commissions
                 WHERE type='level' AND source_user_id=? AND notes LIKE '%CT profit%'
                   AND ABS(TIMESTAMPDIFF(SECOND, paid_at, ?)) < 5
                   AND status='paid'",
                [(int)$p->user_id, $p->credited_at]
            );

            foreach ($levelCommissions as $c) {
                mlmAffect("UPDATE mlm_commissions SET status='reverted', notes=CONCAT(notes,' [REVERTED]') WHERE id=?", [(int)$c->id]);
                mlmAffect(
                    "UPDATE mlm_users SET withdrawal_wallet=GREATEST(0, withdrawal_wallet-?) WHERE id=?",
                    [(float)$c->amount, (int)$c->user_id]
                );
            }

            $mlm_db->commit();

            // Notify user
            $periodLabel = $p->period_from
                ? date('d M Y', strtotime($p->period_from)) . ' — ' . date('d M Y', strtotime($p->period_to))
                : date('M Y', mktime(0, 0, 0, (int)$p->profit_month, 1, (int)$p->profit_year));
            mlmNotify(
                (int)$p->user_id,
                'Profit Reverted',
                'Your copy trading profit of ' . money((float)$p->profit_amount) . ' for ' . $periodLabel . ' has been reverted.',
                'warning',
                MLM_USER_URL . '/withdrawals.php'
            );

            return [
                'success' => true,
                'amount'  => (float)$p->profit_amount,
                'user_id' => (int)$p->user_id,
                'level_commissions_reverted' => count($levelCommissions),
            ];
        } catch (\Exception $e) {
            $mlm_db->rollBack();
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get profit deduction history for a master with filters.
     */
    public static function getProfitHistory(int $masterId, ?string $status = null, int $limit = 100): array
    {
        $where = "p.master_id = ?";
        $params = [$masterId];
        if ($status) {
            $where .= " AND p.status = ?";
            $params[] = $status;
        }
        return mlmRows(
            "SELECT p.*, a.mt5_login, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email
             FROM mlm_ct_profits p
             JOIN mlm_mt5_accounts a ON a.id = p.mt5_account_id
             JOIN mlm_users u ON u.id = p.user_id
             WHERE {$where}
             ORDER BY p.created_at DESC LIMIT ?",
            array_merge($params, [$limit])
        );
    }
}
