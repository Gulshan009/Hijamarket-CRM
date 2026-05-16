<?php
/**
 * LevelIncomeCalculator
 *
 * Level income is calculated on EARNINGS (cashback / CT profit) — NOT on principal.
 *
 * ── HOW IT WORKS (Differential / Breakaway model) ────────────────────────────
 *
 * Each upline in the referral chain earns based on their OWN MLM rank level,
 * NOT their depth position.  The rate per rank is stored in
 * `mlm_income_rates.level_income_pct` and is treated as a CUMULATIVE rate.
 *
 * Each upline earns only the DIFFERENTIAL — the portion of that cumulative
 * rate not already paid to a lower-ranked (closer) upline:
 *
 *   differential_pct = upline_cumulative_pct − highest_cumulative_pct_already_paid
 *
 * Example (C earns $100 cashback):
 *   A (Rank L5, rate 27%) referred B
 *   B (Rank L3, rate 22%) referred C
 *
 *   B is direct referrer → differential = 22% − 0% = 22% → B earns $22
 *   A is grandparent    → differential = 27% − 22% = 5%  → A earns $5
 *
 * If an upline's rank rate ≤ the highest already paid, they earn nothing
 * (a higher-ranked person closer to the earner has already consumed their share).
 *
 * Level income is credited to the recipient's **withdrawal_wallet**.
 *
 * Triggered by:
 *   - CTMasterService::creditProfit()       → CT profit settlement
 *   - CashbackCalculator::releaseMonthly()  → solar / property / FD cashback
 */
class LevelIncomeCalculator
{
    /**
     * Distribute level income to upline referrers using the differential model.
     *
     * @param int       $userId        The user who earned the profit/cashback
     * @param float     $earningAmount The earning that triggers level income
     * @param string    $earningType   'ct_profit' | 'cashback' — label in commission notes
     * @param int|null  $txnId         Original transaction ID (nullable)
     * @param int|null  $refId         Source reference ID (ct_profit_id or cashback_release_id)
     * @return float    Total level income distributed across the chain
     */
    public static function distributeOnEarnings(
        int $userId, float $earningAmount, string $earningType,
        ?int $txnId = null, ?int $refId = null
    ): float
    {
        if ($earningAmount <= 0) return 0.0;

        $buyer = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$userId]);
        if (!$buyer || !$buyer->referrer_id) return 0.0;

        // Load cumulative rates by MLM rank level (level = user's own current_level)
        $allRates = [];
        $rateRows = mlmRows(
            "SELECT level, level_income_pct FROM mlm_income_rates
             WHERE level_income_pct > 0 ORDER BY level"
        );
        foreach ($rateRows as $rr) {
            $allRates[(int)$rr->level] = (float)$rr->level_income_pct;
        }
        if (empty($allRates)) return 0.0;

        $maxRate = max($allRates); // once we've paid this cumulative, stop walking

        // Upline chain: closest first. Each object has current_level.
        $uplineChain      = ReferralChainService::getUplineChain($userId, MLM_MAX_LEVELS);
        $totalDistributed = 0.0;
        $highestPaidPct   = 0.0; // cumulative rate already distributed to a lower upline

        $label = $earningType === 'ct_profit'
            ? 'CT profit'
            : ucfirst(str_replace('_', ' ', $earningType));

        foreach ($uplineChain as $uplineUser) {
            $uplineId    = (int)$uplineUser->id;
            $uplineLevel = (int)$uplineUser->current_level;

            // Cumulative rate for this upline's own rank
            $cumulativePct = $allRates[$uplineLevel] ?? 0.0;

            // Only the incremental portion above what's already been paid
            $differentialPct = round($cumulativePct - $highestPaidPct, 6);
            if ($differentialPct <= 0) {
                // This upline's rank is ≤ a closer upline's rank — they get nothing
                // Keep walking; a higher-ranked ancestor further up may still qualify
                continue;
            }

            $income = round($earningAmount * $differentialPct, 2);
            if ($income <= 0) continue;

            mlmExec(
                "INSERT INTO mlm_commissions
                 (transaction_id, user_id, source_user_id, type, amount, status, notes, paid_at)
                 VALUES (?,?,?,'level',?,'paid',?,NOW())",
                [
                    $txnId, $uplineId, $userId, $income,
                    $label . ' level income'
                    . ' (Rank L' . $uplineLevel
                    . ', rate ' . round($cumulativePct * 100, 2) . '%'
                    . ', differential ' . round($differentialPct * 100, 2) . '%'
                    . ' of ' . money($earningAmount) . ')',
                ]
            );

            // Credit to withdrawal wallet
            mlmAffect(
                "UPDATE mlm_users SET withdrawal_wallet=withdrawal_wallet+? WHERE id=?",
                [$income, $uplineId]
            );

            mlmNotify(
                $uplineId,
                'Level Income Credited',
                money($income) . ' level income (Rank L' . $uplineLevel . ') from '
                    . $label . ' earnings of your downline.',
                'success',
                MLM_USER_URL . '/commissions.php'
            );

            $totalDistributed += $income;
            $highestPaidPct    = $cumulativePct;

            // Full cumulative rate has been distributed — no more income possible
            if ($highestPaidPct >= $maxRate) break;
        }

        return $totalDistributed;
    }
}
