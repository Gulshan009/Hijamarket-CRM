<?php
/**
 * CommissionProcessor — Orchestrator
 * Called after every transaction commit.
 * Runs all 4 income calculators in dependency order.
 */
class CommissionProcessor
{
    public static function process(int $transactionId, float $amount): void
    {
        // Wrap in DB transaction for atomicity
        global $mlm_db;
        try {
            $mlm_db->beginTransaction();

            // Determine service type for this transaction
            $txnRow = mlmRow("SELECT service_type FROM mlm_transactions WHERE id=?", [$transactionId]);
            $serviceType = $txnRow ? $txnRow->service_type : 'copy_trading';

            // Income routing:
            //   fixed_deposit → FD Referral Income (flat % to direct referrer) + Booster + Matching
            //   copy_trading / robofund → Direct Income (4% split 4 levels) + Booster + Matching
            // NOTE: Level income is NOT calculated at investment time.
            // It triggers when earnings (cashback/CT profit) are credited:
            //   - CashbackCalculator::releaseMonthly()  → solar/property/FD
            //   - CTMasterService::creditProfit()        → copy trading
            if ($serviceType === 'fixed_deposit') {
                FdReferralIncomeCalculator::calculate($transactionId, $amount);
            } else {
                // copy_trading, robofund, and all other types
                DirectIncomeCalculator::calculate($transactionId, $amount);
            }
            BoosterIncomeCalculator::calculate($transactionId, $amount);
            // Per-transaction matching income — DISABLED (not required in this system).
            // MatchingIncomeCalculator::calculate($transactionId, $amount);

            $mlm_db->commit();
        } catch (Exception $e) {
            $mlm_db->rollBack();
            error_log('[MLM] CommissionProcessor error txn#'.$transactionId.': '.$e->getMessage());
            throw $e;
        }

        // Check level advancement for the buyer's referrer (outside transaction)
        ReferralChainService::clearCache();
        LevelAdvancementService::checkAfterTransaction(
            (int)mlmVal("SELECT user_id FROM mlm_transactions WHERE id=?", [$transactionId])
        );
    }
}
