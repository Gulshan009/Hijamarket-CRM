<?php
/**
 * FdReferralIncomeCalculator
 *
 * Pays a flat referral bonus to the buyer's DIRECT referrer only
 * when a Fixed Deposit (service_type = 'fixed_deposit') transaction is created.
 *
 * Rate is stored in mlm_settings.fd_referral_pct (default 5%).
 * Only triggers for FD transactions — Copy Trading and Robofund use
 * DirectIncomeCalculator instead.
 *
 * Credited to: wallet_balance (pending, withdrawable after admin approval).
 */
class FdReferralIncomeCalculator
{
    /** Default referral rate if not set in mlm_settings */
    private const DEFAULT_PCT = 0.05;

    /**
     * Get the configured FD referral rate.
     */
    public static function getRate(): float
    {
        $val = mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='fd_referral_pct'");
        return $val !== false && $val !== null ? (float)$val : self::DEFAULT_PCT;
    }

    /**
     * Calculate and credit FD referral income to the buyer's direct referrer.
     *
     * @param int   $transactionId  The mlm_transactions.id
     * @param float $amount         The FD investment amount
     */
    public static function calculate(int $transactionId, float $amount): void
    {
        $txn = mlmRow(
            "SELECT user_id, service_type FROM mlm_transactions WHERE id=?",
            [$transactionId]
        );
        if (!$txn || $txn->service_type !== 'fixed_deposit') return;

        $buyerId = (int)$txn->user_id;
        $buyer   = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$buyerId]);
        if (!$buyer || !$buyer->referrer_id) return;

        $referrerId = (int)$buyer->referrer_id;
        $rate       = self::getRate();
        $commission = round($amount * $rate, 2);
        if ($commission <= 0) return;

        // Duplicate guard — only one FD referral per transaction per referrer
        $exists = mlmVal(
            "SELECT id FROM mlm_commissions
             WHERE transaction_id=? AND user_id=? AND type='fd_referral'",
            [$transactionId, $referrerId]
        );
        if ($exists) return;

        mlmExec(
            "INSERT INTO mlm_commissions
             (transaction_id, user_id, source_user_id, type, amount, status, paid_at, notes)
             VALUES (?,?,?,'fd_referral',?,'paid',NOW(),?)",
            [
                $transactionId,
                $referrerId,
                $buyerId,
                $commission,
                'FD referral income '.round($rate * 100, 2).'% of '.money($amount).' FD',
            ]
        );

        mlmAffect(
            "UPDATE mlm_users SET wallet_balance = wallet_balance + ? WHERE id = ?",
            [$commission, $referrerId]
        );

        mlmNotify(
            $referrerId,
            'FD Referral Income Credited',
            money($commission).' FD referral income from a new Fixed Deposit by your referral.',
            'success',
            MLM_USER_URL.'/commissions.php'
        );
    }
}
