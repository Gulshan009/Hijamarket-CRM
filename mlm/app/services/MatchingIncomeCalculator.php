<?php
/**
 * MatchingIncomeCalculator — Per-transaction upline matching income
 *
 * Walks the upline chain when a transaction completes. For each upline member
 * whose monthly team volume meets the threshold defined in mlm_income_rates,
 * pays matching_pct × transaction_amount as matching commission.
 *
 * Caps total payout per transaction at 20% of the transaction amount.
 * Compresses inactive (non-active) users in the chain.
 */
class MatchingIncomeCalculator
{
    public static function calculate(int $transactionId, float $amount): void
    {
        $txn = mlmRow("SELECT user_id FROM mlm_transactions WHERE id=?", [$transactionId]);
        if (!$txn) return;

        $buyerId  = (int)$txn->user_id;
        $year     = (int)date('Y');
        $month    = (int)date('n');

        // Walk upline up to MAX_LEVELS to find potential matching earners
        $uplineChain = ReferralChainService::getUplineChain($buyerId, MLM_MAX_LEVELS);

        $totalMatchingPaid = 0.0;
        $maxMatchingPerTxn = $amount * 0.20; // Cap total matching payout at 20% of transaction

        foreach ($uplineChain as $uplineUser) {
            if ($totalMatchingPaid >= $maxMatchingPerTxn) break; // Enforce cap
            $uplineId    = (int)$uplineUser->id;
            $uplineLevel = (int)$uplineUser->current_level;
            if ($uplineLevel < 1) continue;
            // Compression: skip inactive users
            if (isset($uplineUser->status) && $uplineUser->status !== 'active') continue;

            $rates = mlmRow(
                "SELECT matching_volume_threshold, matching_pct FROM mlm_income_rates WHERE level=?",
                [$uplineLevel]
            );
            if (!$rates || (float)$rates->matching_pct <= 0) continue;

            $threshold = (float)$rates->matching_volume_threshold;
            $pct       = (float)$rates->matching_pct;

            // Get monthly downline team volume
            $teamVolume = ReferralChainService::getTeamVolumeForMonth($uplineId, $year, $month);

            if ($threshold > 0 && $teamVolume < $threshold) continue;

            // Matching income = transaction amount × matching %
            $commission = round($amount * $pct, 2);
            $commission = min($commission, $maxMatchingPerTxn - $totalMatchingPaid); // Enforce remaining cap
            if ($commission <= 0) continue;

            // Prevent double-pay for same transaction + upline pair
            $alreadyPaid = (int)mlmVal(
                "SELECT COUNT(*) FROM mlm_commissions WHERE transaction_id=? AND user_id=? AND type='matching'",
                [$transactionId, $uplineId]
            );
            if ($alreadyPaid) continue;

            mlmExec(
                "INSERT INTO mlm_commissions
                 (transaction_id, user_id, source_user_id, type, amount, status, notes)
                 VALUES (?,?,?,'matching',?,'pending',?)",
                [$transactionId, $uplineId, $buyerId, $commission,
                 "Matching L{$uplineLevel} team vol=".money($teamVolume)." pct=".round($pct*100,2)."%"]
            );
            mlmAffect("UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?", [$commission, $uplineId]);
            mlmNotify($uplineId, 'Matching Income Credited', money($commission).' matching income (L'.$uplineLevel.').', 'success');
            $totalMatchingPaid += $commission;
        }
    }
}
