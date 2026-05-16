<?php
/**
 * CashbackCalculator — monthly admin-controlled cashback release
 * 100% cap: max cashback = invested amount
 *
 * Level income rule:
 *   When a user earns cashback, each upline referrer earns
 *   level_income_pct  (direct) or level_income_indirect_pct (indirect) of that cashback amount.
 *   e.g. $4 cashback → L1 direct referrer earns 10% = $0.40
 */
class CashbackCalculator
{
    /**
     * Release monthly cashback for all eligible users/transactions.
     * Also fires level income on cashback for all upline referrers.
     * Returns summary array.
     */
    public static function releaseMonthly(int $year, int $month, ?int $adminId = null): array
    {
        $transactions = mlmRows(
            "SELECT t.*, s.cashback_rate, s.service_type as stype
             FROM mlm_transactions t
             JOIN mlm_services s ON s.service_type = t.service_type
             WHERE t.status IN ('completed','locked')
               AND t.service_type IN ('solar','property','fixed_deposit')
               AND t.total_cashback_paid < t.amount",
            []
        );

        $totalReleased     = 0.0;
        $totalLevelIncome  = 0.0;
        $count = 0;

        foreach ($transactions as $txn) {
            // Skip if this period was already released
            $alreadyReleased = (int)mlmVal(
                "SELECT COUNT(*) FROM mlm_cashback_releases
                 WHERE transaction_id=? AND release_year=? AND release_month=? AND (is_reverted=0 OR is_reverted IS NULL)",
                [(int)$txn->id, $year, $month]
            );
            if ($alreadyReleased) continue;

            $accrued = self::calculateAccrual($txn, $year, $month);
            if ($accrued <= 0) continue;

            // Apply 100% cap
            $remainingCap = max(0, (float)$txn->amount - (float)$txn->total_cashback_paid);
            $accrued = min($accrued, $remainingCap);
            if ($accrued <= 0) continue;

            global $mlm_db;
            $mlm_db->beginTransaction();
            try {
                // Record cashback release
                $releaseId = mlmExec(
                    "INSERT INTO mlm_cashback_releases
                     (transaction_id, user_id, amount, release_year, release_month, released_by)
                     VALUES (?,?,?,?,?,?)",
                    [(int)$txn->id, (int)$txn->user_id, $accrued, $year, $month, $adminId]
                );

                // Update total cashback paid
                mlmAffect(
                    "UPDATE mlm_transactions SET total_cashback_paid=total_cashback_paid+? WHERE id=?",
                    [$accrued, (int)$txn->id]
                );

                // Auto-mature solar/property when 100% cashback cap is reached
                if (in_array($txn->service_type, ['solar', 'property'])) {
                    $newPaid = (float)$txn->total_cashback_paid + $accrued;
                    if ($newPaid >= (float)$txn->amount - 0.001) {
                        mlmAffect(
                            "UPDATE mlm_transactions SET status='matured' WHERE id=? AND status='completed'",
                            [(int)$txn->id]
                        );
                        mlmNotify((int)$txn->user_id, 'Investment Complete 🎉',
                            ucfirst($txn->service_type).' investment of '.money((float)$txn->amount)
                            .' has reached 100% cashback and is now permanently deactivated. '
                            .'No further cashback will be issued. You may now withdraw your earnings.',
                            'success', MLM_USER_URL.'/my_investments.php');
                    }
                }

                // Credit user wallet
                mlmAffect(
                    "UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?",
                    [$accrued, (int)$txn->user_id]
                );

                // Commission record for the investor (type=cashback)
                mlmExec(
                    "INSERT INTO mlm_commissions
                     (cashback_id, transaction_id, user_id, source_user_id, type, amount, status, notes, paid_at)
                     VALUES (?,?,?,NULL,'cashback',?,'paid',?,NOW())",
                    [$releaseId, (int)$txn->id, (int)$txn->user_id, $accrued,
                     ucfirst($txn->service_type).' cashback '.$year.'-'.str_pad($month,2,'0',STR_PAD_LEFT)]
                );

                // Distribute level income to upline based on this cashback amount
                $levelTotal = self::distributeCashbackLevelIncome($txn, $accrued, $releaseId);

                // Persist the distributed total back to the release record
                if ($levelTotal > 0) {
                    mlmAffect(
                        "UPDATE mlm_cashback_releases SET level_income_total=? WHERE id=?",
                        [$levelTotal, $releaseId]
                    );
                }

                $mlm_db->commit();

                mlmNotify((int)$txn->user_id, 'Cashback Released ✅',
                    money($accrued).' cashback credited from your '.ucfirst($txn->service_type).' investment.',
                    'success', MLM_USER_URL.'/my_investments.php');

                $totalReleased    += $accrued;
                $totalLevelIncome += $levelTotal;
                $count++;

            } catch (Exception $e) {
                $mlm_db->rollBack();
                error_log('[MLM] CashbackRelease error txn#'.(int)$txn->id.': '.$e->getMessage());
            }
        }

        return [
            'total'        => $totalReleased,
            'level_income' => $totalLevelIncome,
            'count'        => $count,
            'year'         => $year,
            'month'        => $month,
        ];
    }

    /**
     * Distribute level income to all upline referrers based on the cashback amount.
     * Rate is determined by DEPTH POSITION in the upline chain (1-20).
     * Returns total level income distributed.
     */
    private static function distributeCashbackLevelIncome(object $txn, float $cashbackAmount, int $releaseId): float
    {
        $userId = (int)$txn->user_id;
        $buyer  = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$userId]);
        if (!$buyer || !$buyer->referrer_id) return 0.0;

        // Pre-load depth-based rates
        $allRates = [];
        $rateRows = mlmRows("SELECT level, level_income_pct FROM mlm_income_rates WHERE level_income_pct > 0 ORDER BY level");
        foreach ($rateRows as $rr) {
            $allRates[(int)$rr->level] = (float)$rr->level_income_pct;
        }
        if (empty($allRates)) return 0.0;

        $uplineChain      = ReferralChainService::getUplineChain($userId, MLM_MAX_LEVELS);
        $totalDistributed = 0.0;

        $depth = 0;
        foreach ($uplineChain as $uplineUser) {
            $depth++;
            if ($depth > MLM_MAX_LEVELS) break;

            $uplineId = (int)$uplineUser->id;

            // Rate by depth position
            $pct = $allRates[$depth] ?? 0.0;
            if ($pct <= 0) continue;

            $income = round($cashbackAmount * $pct, 2);
            if ($income <= 0) continue;

            mlmExec(
                "INSERT INTO mlm_commissions
                 (cashback_id, transaction_id, user_id, source_user_id, type, amount, status, notes, paid_at)
                 VALUES (?,?,?,?,'level',?,'paid',?,NOW())",
                [$releaseId, (int)$txn->id, $uplineId, $userId, $income,
                 'Cashback level income depth '.$depth
                 .' ('.round($pct*100,2).'% of '.money($cashbackAmount).')']
            );

            mlmAffect(
                "UPDATE mlm_users SET withdrawal_wallet=withdrawal_wallet+? WHERE id=?",
                [$income, $uplineId]
            );

            mlmNotify($uplineId, 'Level Income — Cashback 💰',
                money($income).' level income (depth '.$depth.') from '.ucfirst($txn->service_type)
                .' cashback released to a referral.',
                'success', MLM_USER_URL.'/commissions.php');

            $totalDistributed += $income;
        }

        return $totalDistributed;
    }

    /**
     * Revert a single cashback release.
     * Deducts the cashback from user wallet, cancels all commissions
     * derived from this release (including upline level income), and
     * rolls back total_cashback_paid on the transaction.
     */
    public static function revertRelease(int $releaseId, int $adminId): array
    {
        global $mlm_db;
        try {
        $release = mlmRow(
            "SELECT * FROM mlm_cashback_releases WHERE id=? AND (is_reverted IS NULL OR is_reverted=0)",
            [$releaseId]
        );
        if (!$release) {
            return ['ok' => false, 'msg' => 'Release #'.$releaseId.' not found or already reverted.'];
        }

        $mlm_db->beginTransaction();
        try {
            // Reverse investor cashback from wallet
            mlmAffect(
                "UPDATE mlm_users SET wallet_balance=GREATEST(0, wallet_balance-?) WHERE id=?",
                [(float)$release->amount, (int)$release->user_id]
            );

            // Roll back total_cashback_paid on transaction
            mlmAffect(
                "UPDATE mlm_transactions SET total_cashback_paid=GREATEST(0, total_cashback_paid-?) WHERE id=?",
                [(float)$release->amount, (int)$release->transaction_id]
            );

            // Reverse all commissions tied to this cashback release (cashback + level income)
            $comms = mlmRows(
                "SELECT * FROM mlm_commissions WHERE cashback_id=? AND status IN ('paid','pending')",
                [$releaseId]
            );
            foreach ($comms as $c) {
                // Cashback goes to wallet_balance, level income goes to withdrawal_wallet
                $walletCol = ($c->type === 'cashback') ? 'wallet_balance' : 'withdrawal_wallet';
                mlmAffect(
                    "UPDATE mlm_users SET {$walletCol}=GREATEST(0, {$walletCol}-?) WHERE id=?",
                    [(float)$c->amount, (int)$c->user_id]
                );
                mlmAffect(
                    "UPDATE mlm_commissions SET status='cancelled' WHERE id=?",
                    [(int)$c->id]
                );
                // Notify affected users (level income recipients only, investor notified separately)
                if ($c->type !== 'cashback') {
                    mlmNotify((int)$c->user_id, 'Level Income Reversed',
                        money((float)$c->amount).' cashback level income has been reversed by admin. Wallet deducted.',
                        'warning');
                }
            }

            // Mark release as reverted
            mlmAffect(
                "UPDATE mlm_cashback_releases SET is_reverted=1, reverted_by=?, reverted_at=NOW() WHERE id=?",
                [$adminId, $releaseId]
            );

            $mlm_db->commit();

            // Notify investor
            mlmNotify((int)$release->user_id, 'Cashback Reversed',
                money((float)$release->amount).' cashback has been reversed by admin. Your wallet has been adjusted.',
                'danger');

            AuditLogger::log('revert_cashback', 'mlm_cashback_releases', $releaseId,
                ['amount' => $release->amount, 'user_id' => $release->user_id],
                ['reverted_by' => $adminId]);

            return [
                'ok'  => true,
                'msg' => 'Cashback release #'.$releaseId.' reverted. '.money((float)$release->amount).' deducted from wallet.',
            ];

        } catch (Exception $e) {
            $mlm_db->rollBack();
            return ['ok' => false, 'msg' => 'DB error: '.$e->getMessage()];
        }
        } catch (Exception $outer) {
            return ['ok' => false, 'msg' => 'Error: '.$outer->getMessage().
                ' — Run <a href="'.MLM_ADMIN_URL.'/../run_db_fix.php">run_db_fix.php</a> if DB migrations are missing.'];
        }
    }

    /**
     * Calculate pro-rated cashback for a custom date range.
     * days = diff between dateFrom and dateTo (non-inclusive of start = exclusive end formula).
     * Example: invested $1000 on March 16. Admin sets period_from=2026-03-16, period_to=2026-03-30
     * → diff.days = 14 → Daily rate = 4% / 30 → cashback = 1000 * (0.04/30) * 14 = $18.67
     */
    public static function calculateCustomRange(object $txn, string $dateFrom, string $dateTo): float
    {
        $from = new DateTime($dateFrom);
        $to   = new DateTime($dateTo);
        $days = (int)$from->diff($to)->days; // non-inclusive (period_to exclusive)

        if ($days <= 0) return 0.0;

        // Use the "from" month to determine the divisor (days in that month)
        $daysInMonth = (int)date('t', mktime(0, 0, 0, (int)$from->format('n'), 1, (int)$from->format('Y')));

        switch ($txn->service_type) {
            case 'solar':
            case 'property':
                $monthlyRate = (float)($txn->cashback_rate ?? 0.04);
                $dailyRate   = $monthlyRate / $daysInMonth;
                return round((float)$txn->amount * $dailyRate * $days, 2);

            case 'fixed_deposit':
                if (!$txn->period_months || !$txn->roi_pct) return 0.0;
                $monthlyROI = (float)$txn->roi_pct / max(1, (int)$txn->period_months);
                $dailyRate  = ($monthlyROI / 100) / $daysInMonth;
                return round((float)$txn->amount * $dailyRate * $days, 2);

            default:
                return 0.0;
        }
    }

    /**
     * Release cashback for a SINGLE investment with a custom date range.
     * Used by admin to release pro-rated cashback (e.g., for mid-month investors).
     */
    public static function releaseForInvestment(int $txnId, string $periodFrom, string $periodTo, int $adminId): array
    {
        $txn = mlmRow(
            "SELECT t.*, s.cashback_rate FROM mlm_transactions t
             JOIN mlm_services s ON s.service_type = t.service_type
             WHERE t.id=? AND t.status IN ('completed','locked')",
            [$txnId]
        );
        if (!$txn) {
            return ['ok' => false, 'msg' => 'Investment not found or not active.'];
        }
        if (!in_array($txn->service_type, ['solar', 'property', 'fixed_deposit'])) {
            return ['ok' => false, 'msg' => 'This service type does not support manual cashback release.'];
        }

        // Validate dates
        $from = DateTime::createFromFormat('Y-m-d', $periodFrom);
        $to   = DateTime::createFromFormat('Y-m-d', $periodTo);
        if (!$from || !$to || $to < $from) {
            return ['ok' => false, 'msg' => 'Invalid date range. period_to must be after period_from.'];
        }

        // Check for overlapping (non-reverted) release for this transaction
        $overlap = (int)mlmVal(
            "SELECT COUNT(*) FROM mlm_cashback_releases
             WHERE transaction_id=? AND (is_reverted=0 OR is_reverted IS NULL)
               AND period_from IS NOT NULL
               AND period_from <= ? AND period_to >= ?",
            [$txnId, $periodTo, $periodFrom]
        );
        if ($overlap > 0) {
            return ['ok' => false, 'msg' => 'A cashback release for an overlapping period already exists for this investment.'];
        }

        $accrued = self::calculateCustomRange($txn, $periodFrom, $periodTo);
        if ($accrued <= 0) {
            return ['ok' => false, 'msg' => 'Calculated cashback is $0.00. Check dates and investment amount.'];
        }

        // Apply 100% cap
        $remainingCap = max(0.0, (float)$txn->amount - (float)$txn->total_cashback_paid);
        $accrued      = min($accrued, $remainingCap);
        if ($accrued <= 0) {
            return ['ok' => false, 'msg' => 'This investment has already reached its 100% cashback cap.'];
        }

        $year  = (int)$from->format('Y');
        $month = (int)$from->format('n');

        global $mlm_db;
        $mlm_db->beginTransaction();
        try {
            $releaseId = mlmExec(
                "INSERT INTO mlm_cashback_releases
                 (transaction_id, user_id, amount, release_year, release_month,
                  period_from, period_to, released_by, notes)
                 VALUES (?,?,?,?,?,?,?,?,?)",
                [(int)$txn->id, (int)$txn->user_id, $accrued, $year, $month,
                 $periodFrom, $periodTo, $adminId,
                 'Custom range: '.$periodFrom.' to '.$periodTo]
            );

            // Update total cashback paid
            mlmAffect(
                "UPDATE mlm_transactions SET total_cashback_paid=total_cashback_paid+? WHERE id=?",
                [$accrued, (int)$txn->id]
            );

            // Check 100% cap → auto-mature solar/property
            if (in_array($txn->service_type, ['solar', 'property'])) {
                $newPaid = (float)$txn->total_cashback_paid + $accrued;
                if ($newPaid >= (float)$txn->amount - 0.001) {
                    mlmAffect(
                        "UPDATE mlm_transactions SET status='matured' WHERE id=? AND status='completed'",
                        [(int)$txn->id]
                    );
                    mlmNotify((int)$txn->user_id, 'Investment Complete 🎉',
                        ucfirst(str_replace('_', ' ', $txn->service_type))
                        .' investment of '.money((float)$txn->amount)
                        .' has reached 100% cashback. Investment closed.',
                        'success', MLM_USER_URL.'/my_investments.php');
                }
            }

            // Credit investor wallet
            mlmAffect(
                "UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?",
                [$accrued, (int)$txn->user_id]
            );

            // Commission record for the investor
            mlmExec(
                "INSERT INTO mlm_commissions
                 (cashback_id, transaction_id, user_id, source_user_id, type, amount, status, notes, paid_at)
                 VALUES (?,?,?,NULL,'cashback',?,'paid',?,NOW())",
                [$releaseId, (int)$txn->id, (int)$txn->user_id, $accrued,
                 ucfirst(str_replace('_', ' ', $txn->service_type)).' cashback '.$periodFrom.' – '.$periodTo]
            );

            // Distribute level income to upline
            $levelTotal = self::distributeCashbackLevelIncome($txn, $accrued, $releaseId);

            $mlm_db->commit();

            mlmNotify((int)$txn->user_id, 'Cashback Released ✅',
                money($accrued).' cashback credited from your '.ucfirst(str_replace('_', ' ', $txn->service_type))
                .' investment (period: '.$periodFrom.' to '.$periodTo.').',
                'success', MLM_USER_URL.'/my_investments.php');

            AuditLogger::log('release_cashback_single', 'mlm_cashback_releases', $releaseId, null, [
                'txn_id'      => $txnId,
                'amount'      => $accrued,
                'period_from' => $periodFrom,
                'period_to'   => $periodTo,
                'admin_id'    => $adminId,
            ]);

            return [
                'ok'         => true,
                'msg'        => money($accrued).' cashback released for '.($periodFrom.' → '.$periodTo).'. Level income also distributed.',
                'amount'     => $accrued,
                'level'      => $levelTotal,
                'release_id' => $releaseId,
            ];

        } catch (Exception $e) {
            $mlm_db->rollBack();
            return ['ok' => false, 'msg' => 'DB error: '.$e->getMessage()];
        }
    }

    /**
     * Release standard monthly cashback for ALL active investments in a specific service.
     * Same logic as releaseMonthly() but filtered to one service type.
     */
    public static function releaseForService(string $serviceType, int $year, int $month, int $adminId): array
    {
        $periodFrom = sprintf('%04d-%02d-01', $year, $month);
        $periodTo   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

        $transactions = mlmRows(
            "SELECT t.*, s.cashback_rate
             FROM mlm_transactions t
             JOIN mlm_services s ON s.service_type = t.service_type
             WHERE t.status IN ('completed','locked')
               AND t.service_type = ?
               AND t.total_cashback_paid < t.amount",
            [$serviceType]
        );

        $totalReleased = 0.0;
        $levelTotal    = 0.0;
        $count         = 0;
        $skipped       = 0;

        foreach ($transactions as $txn) {
            // Skip if already released for this month (standard or overlapping period)
            $already = (int)mlmVal(
                "SELECT COUNT(*) FROM mlm_cashback_releases
                 WHERE transaction_id=? AND release_year=? AND release_month=?
                   AND (is_reverted=0 OR is_reverted IS NULL)
                   AND period_from IS NULL",
                [(int)$txn->id, $year, $month]
            );
            if ($already > 0) { $skipped++; continue; }

            $accrued = self::calculateAccrual($txn, $year, $month);
            if ($accrued <= 0) { $skipped++; continue; }

            $remainingCap = max(0.0, (float)$txn->amount - (float)$txn->total_cashback_paid);
            $accrued      = min($accrued, $remainingCap);
            if ($accrued <= 0) { $skipped++; continue; }

            global $mlm_db;
            $mlm_db->beginTransaction();
            try {
                $releaseId = mlmExec(
                    "INSERT INTO mlm_cashback_releases
                     (transaction_id, user_id, amount, release_year, release_month,
                      period_from, period_to, released_by)
                     VALUES (?,?,?,?,?,?,?,?)",
                    [(int)$txn->id, (int)$txn->user_id, $accrued, $year, $month,
                     $periodFrom, $periodTo, $adminId]
                );

                mlmAffect(
                    "UPDATE mlm_transactions SET total_cashback_paid=total_cashback_paid+? WHERE id=?",
                    [$accrued, (int)$txn->id]
                );

                if (in_array($txn->service_type, ['solar', 'property'])) {
                    $newPaid = (float)$txn->total_cashback_paid + $accrued;
                    if ($newPaid >= (float)$txn->amount - 0.001) {
                        mlmAffect(
                            "UPDATE mlm_transactions SET status='matured' WHERE id=? AND status='completed'",
                            [(int)$txn->id]
                        );
                    }
                }

                mlmAffect(
                    "UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?",
                    [$accrued, (int)$txn->user_id]
                );

                mlmExec(
                    "INSERT INTO mlm_commissions
                     (cashback_id, transaction_id, user_id, source_user_id, type, amount, status, notes, paid_at)
                     VALUES (?,?,?,NULL,'cashback',?,'paid',?,NOW())",
                    [$releaseId, (int)$txn->id, (int)$txn->user_id, $accrued,
                     ucfirst(str_replace('_', ' ', $serviceType)).' cashback '.$year.'-'.str_pad($month, 2, '0', STR_PAD_LEFT)]
                );

                $lv = self::distributeCashbackLevelIncome($txn, $accrued, $releaseId);
                $mlm_db->commit();

                mlmNotify((int)$txn->user_id, 'Cashback Released ✅',
                    money($accrued).' cashback credited from your '.ucfirst(str_replace('_', ' ', $serviceType)).' investment.',
                    'success', MLM_USER_URL.'/my_investments.php');

                $totalReleased += $accrued;
                $levelTotal    += $lv;
                $count++;

            } catch (Exception $e) {
                $mlm_db->rollBack();
                error_log('[MLM] releaseForService error txn#'.(int)$txn->id.': '.$e->getMessage());
            }
        }

        return [
            'total'        => $totalReleased,
            'level_income' => $levelTotal,
            'count'        => $count,
            'skipped'      => $skipped,
        ];
    }

    /**
     * Calculate monthly accrual for a transaction.
     */
    public static function calculateAccrual(object $txn, int $year, int $month): float
    {
        switch ($txn->service_type) {
            case 'solar':
            case 'property':
                $rate = (float)($txn->cashback_rate ?? 0.04);
                if (!isset($txn->cashback_rate) || $txn->cashback_rate === null) {
                    error_log('[CashbackCalculator] Using default 4% rate for txn #'.($txn->id ?? 'unknown').' - no cashback_rate set');
                }
                return round((float)$txn->amount * $rate, 2);

            case 'fixed_deposit':
                $investDate  = new DateTime($txn->created_at);
                // Use last day of the release month for accurate month diff
                $releaseDate = new DateTime("{$year}-{$month}-01");
                $releaseDate->modify('last day of this month');
                $monthOfInvestment = ((int)$releaseDate->format('Y') - (int)$investDate->format('Y')) * 12
                    + ((int)$releaseDate->format('n') - (int)$investDate->format('n')) + 1;

                if ($txn->period_months && $monthOfInvestment > (int)$txn->period_months) return 0;
                if ($txn->period_months && $monthOfInvestment < 1) return 0;

                $roi = (float)($txn->roi_pct ?? 200);
                $monthlyROI = $roi / max(1, (int)$txn->period_months);
                return round((float)$txn->amount * ($monthlyROI / 100), 2);

            default:
                return 0;
        }
    }

    /**
     * Estimate pending cashback for this month (not yet released).
     */
    public static function getPendingTotal(): float
    {
        $rows = mlmRows(
            "SELECT t.amount, t.total_cashback_paid, t.service_type, t.period_months, t.roi_pct, t.created_at
             FROM mlm_transactions t
             WHERE t.status IN ('completed','locked')
               AND t.service_type IN ('solar','property','fixed_deposit')
               AND t.total_cashback_paid < t.amount"
        );
        $pending = 0.0;
        $year    = (int)date('Y');
        $month   = (int)date('n');
        foreach ($rows as $t) {
            $accrual   = self::calculateAccrual($t, $year, $month);
            $remaining = max(0, (float)$t->amount - (float)$t->total_cashback_paid);
            $pending  += min($accrual, $remaining);
        }
        return $pending;
    }

    /**
     * Dry-run preview: return per-investment cashback details for a given period
     * without actually releasing anything.
     *
     * @return array{items: array, total: float, count: int}
     */
    public static function preview(int $year, int $month): array
    {
        $transactions = mlmRows(
            "SELECT t.*, s.cashback_rate, s.service_type as stype,
                    u.first_name, u.last_name, u.email,
                    p.name AS pkg_name
             FROM mlm_transactions t
             JOIN mlm_services s ON s.service_type = t.service_type
             JOIN mlm_users u ON u.id = t.user_id
             LEFT JOIN mlm_service_packages p ON p.id = t.package_id
             WHERE t.status IN ('completed','locked')
               AND t.service_type IN ('solar','property','fixed_deposit')
               AND t.total_cashback_paid < t.amount",
            []
        );

        $items = [];
        $total = 0.0;

        foreach ($transactions as $txn) {
            // Skip if already released for this period
            $alreadyReleased = (int)mlmVal(
                "SELECT COUNT(*) FROM mlm_cashback_releases
                 WHERE transaction_id=? AND release_year=? AND release_month=? AND (is_reverted=0 OR is_reverted IS NULL)",
                [(int)$txn->id, $year, $month]
            );
            if ($alreadyReleased) continue;

            $accrued = self::calculateAccrual($txn, $year, $month);
            if ($accrued <= 0) continue;

            // Apply 100% cap
            $remainingCap = max(0, (float)$txn->amount - (float)$txn->total_cashback_paid);
            $accrued = min($accrued, $remainingCap);
            if ($accrued <= 0) continue;

            $paidPct = round(((float)$txn->total_cashback_paid / max(0.01, (float)$txn->amount)) * 100, 1);
            $afterPct = round((((float)$txn->total_cashback_paid + $accrued) / max(0.01, (float)$txn->amount)) * 100, 1);
            $willMature = ($afterPct >= 99.9);

            $items[] = [
                'txn_id'         => (int)$txn->id,
                'user_id'        => (int)$txn->user_id,
                'user_name'      => trim($txn->first_name . ' ' . $txn->last_name),
                'user_email'     => $txn->email,
                'service_type'   => $txn->service_type,
                'pkg_name'       => $txn->pkg_name ?? ucwords(str_replace('_', ' ', $txn->service_type)),
                'invested'       => (float)$txn->amount,
                'paid_so_far'    => (float)$txn->total_cashback_paid,
                'paid_pct'       => $paidPct,
                'cashback_now'   => $accrued,
                'after_pct'      => $afterPct,
                'will_mature'    => $willMature,
                'remaining_cap'  => $remainingCap,
            ];
            $total += $accrued;
        }

        // Sort by cashback amount descending
        usort($items, fn($a, $b) => $b['cashback_now'] <=> $a['cashback_now']);

        return [
            'items' => $items,
            'total' => $total,
            'count' => count($items),
        ];
    }
}
