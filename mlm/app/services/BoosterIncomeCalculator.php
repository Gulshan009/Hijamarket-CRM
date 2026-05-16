<?php
/**
 * BoosterIncomeCalculator
 * Triggered when buyer's direct referrer:
 *   1. Has an active investment
 *   2. Has referred 2+ direct users within last 15 days
 * Reward: 10% of buyer's own earned commissions from this transaction.
 */
class BoosterIncomeCalculator
{
    public static function calculate(int $transactionId, float $amount): void
    {
        $txn = mlmRow("SELECT user_id FROM mlm_transactions WHERE id=?", [$transactionId]);
        if (!$txn) return;

        $buyerId = (int)$txn->user_id;
        $buyer   = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$buyerId]);
        if (!$buyer || !$buyer->referrer_id) return;

        $boosterUserId = (int)$buyer->referrer_id;

        // 1. Does booster have an active investment?
        $hasInvestment = (int)mlmVal(
            "SELECT COUNT(*) FROM mlm_transactions
             WHERE user_id=? AND status IN ('completed','locked','matured')",
            [$boosterUserId]
        );
        if (!$hasInvestment) return;

        // 2. Get booster config for their level
        $boosterUser = mlmRow("SELECT current_level FROM mlm_users WHERE id=?", [$boosterUserId]);
        $level = max(1, (int)($boosterUser->current_level ?? 1));
        $rates = mlmRow("SELECT booster_pct, booster_ref_threshold, booster_days_window FROM mlm_income_rates WHERE level=?", [$level]);
        $refThreshold = $rates ? (int)$rates->booster_ref_threshold : 2;
        $daysWindow   = $rates ? (int)$rates->booster_days_window   : 15;
        $boosterPct   = $rates ? (float)$rates->booster_pct          : 0.10;

        // 3. Count refs in rolling window
        $recentRefs = (int)mlmVal(
            "SELECT COUNT(*) FROM mlm_users
             WHERE referrer_id=? AND created_at >= NOW() - INTERVAL ? DAY",
            [$boosterUserId, $daysWindow]
        );
        if ($recentRefs < $refThreshold) return;

        // 4. Calculate 10% of buyer's own commissions from this transaction
        $buyerCommissions = (float)mlmVal(
            "SELECT COALESCE(SUM(amount),0) FROM mlm_commissions
             WHERE transaction_id=? AND user_id=?",
            [$transactionId, $buyerId]
        );
        if ($buyerCommissions <= 0) {
            // No fallback to full transaction amount — booster should be based on actual earned commissions only
            return;
        }

        $boosterCommission = round($buyerCommissions * $boosterPct, 2);
        if ($boosterCommission <= 0) return;

        mlmExec(
            "INSERT INTO mlm_commissions
             (transaction_id, user_id, source_user_id, type, amount, status, paid_at, notes)
             VALUES (?,?,?,'booster',?,'paid',NOW(),?)",
            [$transactionId, $boosterUserId, $buyerId, $boosterCommission,
             "Booster income ({$recentRefs} refs in last {$daysWindow}d)"]
        );
        mlmAffect("UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?", [$boosterCommission, $boosterUserId]);
        mlmNotify($boosterUserId, 'Booster Income Credited', money($boosterCommission).' booster commission earned!', 'success');
    }
}
