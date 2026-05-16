<?php
/**
 * DirectIncomeCalculator — 4% split across 4 upline positions
 * Rates read from mlm_income_rates table (column: direct_pct)
 * Fallback: [0.02, 0.01, 0.005, 0.005]
 */
class DirectIncomeCalculator
{
    private static array $fallbackDistribution = [0.02, 0.01, 0.005, 0.005];

    private static function getRates(): array
    {
        $rates = [];
        for ($i = 1; $i <= 4; $i++) {
            $row = mlmRow("SELECT direct_pct FROM mlm_income_rates WHERE level=?", [$i]);
            $rates[] = $row ? (float)$row->direct_pct : (self::$fallbackDistribution[$i-1] ?? 0);
        }
        return $rates;
    }

    public static function calculate(int $transactionId, float $amount): void
    {
        $txn = mlmRow("SELECT user_id FROM mlm_transactions WHERE id=?", [$transactionId]);
        if (!$txn) return;

        $buyerId = (int)$txn->user_id;
        $buyer = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$buyerId]);
        if (!$buyer || !$buyer->referrer_id) return;

        $upline = ReferralChainService::getUplineChain($buyerId, 4);
        $distribution = self::getRates();

        $slotIndex = 0;
        foreach ($upline as $uplineUser) {
            if ($slotIndex >= count($distribution)) break;
            // Compression: skip inactive users without consuming a slot
            if (isset($uplineUser->status) && $uplineUser->status !== 'active') continue;

            $recipientId = (int)$uplineUser->id;
            $pct = $distribution[$slotIndex];
            $commission  = round($amount * $pct, 2);
            if ($commission <= 0) { $slotIndex++; continue; }

            mlmExec(
                "INSERT INTO mlm_commissions
                 (transaction_id, user_id, source_user_id, type, amount, status, paid_at, notes)
                 VALUES (?,?,?,'direct',?,'paid',NOW(),?)",
                [$transactionId, $recipientId, $buyerId, $commission,
                 'Direct income L'.($slotIndex+1).' ('.($pct*100).'%)']
            );
            // Wallet credited here (pending commission = instant wallet credit)
            mlmAffect("UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?", [$commission, $recipientId]);
            mlmNotify($recipientId, 'Direct Income Credited', money($commission).' direct commission earned.', 'success');
            $slotIndex++;
        }
    }
}
