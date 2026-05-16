<?php
/**
 * PrimeX — DistributionService
 *
 * Handles profit distribution with differential commission cascade:
 *  - Walk upline chain (max 7 levels)
 *  - Apply rank-based differential rule (anti-double-dipping)
 *  - Credit recipient wallets
 *  - Enforce withdrawal limits + auto-deactivation
 */
class DistributionService
{
    // ── Distribute profit to upline chain ─────────────────────────────────
    /**
     * Executes the rank commission cascade for an approved distribution.
     * Marks the distribution record as 'distributed' when done.
     *
     * Returns array of payout records created.
     */
    public static function distribute(int $distributionId): array
    {
        global $px_db;

        $dist = pxRow(
            "SELECT * FROM rank_profit_distributions WHERE id=? AND status='approved'",
            [$distributionId]
        );
        if (!$dist) {
            throw new \RuntimeException("Distribution #{$distributionId} not found or not in approved status.");
        }

        $traderId     = (int) $dist->user_id;
        $profitAmount = (float) $dist->profit_amount;
        $uplineChain  = RankService::getUplineChain($traderId, PX_MAX_RANK);

        $payouts       = [];
        $alreadyPaidPct = 0.0;

        $px_db->beginTransaction();

        try {
            foreach ($uplineChain as $upline) {
                // Skip inactive uplines but continue chain
                if (!$upline->is_active) continue;

                $uplineRank = $upline->rank;
                if ($uplineRank === 0) continue; // unranked upline earns nothing

                $entitledPct   = RankService::commissionPct($uplineRank);
                $effectivePct  = max(0.0, $entitledPct - $alreadyPaidPct);

                if ($effectivePct <= 0) continue; // nothing to pay

                $payoutAmount = round($profitAmount * $effectivePct / 100, 2);

                // Record the payout
                $payoutId = pxExec(
                    "INSERT INTO rank_income_payouts
                        (distribution_id, trader_id, recipient_id, upline_level,
                         recipient_rank, entitled_pct, already_paid_pct, effective_pct,
                         profit_amount, payout_amount)
                     VALUES (?,?,?,?,?,?,?,?,?,?)",
                    [
                        $distributionId, $traderId, $upline->user_id, $upline->level,
                        $uplineRank, $entitledPct, $alreadyPaidPct, $effectivePct,
                        $profitAmount, $payoutAmount,
                    ]
                );

                // Credit the recipient's withdrawal wallet
                pxAffect(
                    "UPDATE rank_user_profiles
                     SET withdrawal_wallet = withdrawal_wallet + ?,
                         total_profit_earned = total_profit_earned + ?,
                         updated_at = NOW()
                     WHERE id = ?",
                    [$payoutAmount, $payoutAmount, $upline->user_id]
                );

                // Notify recipient
                pxNotify(
                    $upline->user_id,
                    'Rank Commission Received',
                    sprintf('You earned $%.2f rank commission (Level %d, %.1f%% effective rate).',
                        $payoutAmount, $upline->level, $effectivePct),
                    'success'
                );

                // Check withdrawal limit → auto-deactivate if reached
                self::checkWithdrawalLimit((int) $upline->user_id);

                $alreadyPaidPct = $entitledPct; // next upline calculates above this
                $payouts[] = [
                    'id'           => $payoutId,
                    'recipient_id' => $upline->user_id,
                    'level'        => $upline->level,
                    'payout_amount'=> $payoutAmount,
                    'effective_pct'=> $effectivePct,
                ];
            }

            // Mark distribution as distributed
            pxAffect(
                "UPDATE rank_profit_distributions
                 SET status='distributed', distributed_at=NOW(), updated_at=NOW()
                 WHERE id=?",
                [$distributionId]
            );

            $px_db->commit();

        } catch (\Throwable $e) {
            $px_db->rollBack();
            throw $e;
        }

        return $payouts;
    }

    // ── Check & enforce withdrawal limit ──────────────────────────────────
    /**
     * If total_withdrawn >= (2 × initial_deposit), deactivate the user.
     */
    public static function checkWithdrawalLimit(int $userId): void
    {
        $profile = pxRow(
            "SELECT initial_deposit, total_withdrawn, is_active FROM rank_user_profiles WHERE id=?",
            [$userId]
        );
        if (!$profile || !$profile->is_active) return;

        $limit = (float)$profile->initial_deposit * PX_WITHDRAWAL_MULTIPLIER;
        if ($limit > 0 && (float)$profile->total_withdrawn >= $limit) {
            pxAffect(
                "UPDATE rank_user_profiles
                 SET is_active=0, deactivated_at=NOW(),
                     deactivation_reason='Withdrawal limit reached (2× initial deposit)',
                     updated_at=NOW()
                 WHERE id=?",
                [$userId]
            );
            pxNotify(
                $userId,
                'Account Deactivated',
                'Your rank account has been deactivated as you have reached the maximum withdrawal limit (2× initial deposit).',
                'warning'
            );
            // Re-compute rank (inactive user no longer counts toward others' ranks)
            RankService::computeAndSave($userId);
        }
    }

    // ── Process withdrawal request ─────────────────────────────────────────
    /**
     * Validates and records a withdrawal from the rank wallet.
     * Transfers the amount (updates wallet balance + total_withdrawn).
     * Note: actual transfer to main CRM wallet is done via CRM integration later.
     */
    public static function processWithdrawal(int $userId, float $amount): array
    {
        $profile = pxRow(
            "SELECT id, initial_deposit, withdrawal_wallet, total_withdrawn, is_active
             FROM rank_user_profiles WHERE id=?",
            [$userId]
        );
        if (!$profile) return ['success'=>false, 'error'=>'Profile not found.'];
        if (!$profile->is_active) return ['success'=>false, 'error'=>'Your rank account is inactive.'];

        $withdrawalWallet = (float) $profile->withdrawal_wallet;
        $totalWithdrawn   = (float) $profile->total_withdrawn;
        $limit            = (float) $profile->initial_deposit * PX_WITHDRAWAL_MULTIPLIER;
        $remainingLimit   = max(0.0, $limit - $totalWithdrawn);

        if ($amount <= 0)                  return ['success'=>false, 'error'=>'Amount must be positive.'];
        if ($amount > $withdrawalWallet)   return ['success'=>false, 'error'=>sprintf('Insufficient wallet balance ($%.2f available).', $withdrawalWallet)];
        if ($amount > $remainingLimit)     return ['success'=>false, 'error'=>sprintf('Exceeds remaining withdrawal limit ($%.2f remaining).', $remainingLimit)];

        // Record the withdrawal
        $wdId = pxExec(
            "INSERT INTO rank_withdrawals (user_id, amount, status) VALUES (?,?,'pending')",
            [$userId, $amount]
        );

        // Deduct from wallet immediately (pending admin approval transfers to CRM)
        pxAffect(
            "UPDATE rank_user_profiles
             SET withdrawal_wallet = withdrawal_wallet - ?,
                 total_withdrawn   = total_withdrawn   + ?,
                 updated_at        = NOW()
             WHERE id=?",
            [$amount, $amount, $userId]
        );

        // Check auto-deactivation
        self::checkWithdrawalLimit($userId);

        // Refresh rank in case deactivation changed things
        RankService::computeAndSave($userId);

        pxNotify($userId, 'Withdrawal Requested',
            sprintf('Your withdrawal request of $%.2f has been submitted and is pending admin approval.', $amount));

        return ['success'=>true, 'withdrawal_id'=>$wdId];
    }

    // ── Pay direct commission (5% on referral deposit) ────────────────────
    public static function payDirectCommission(int $referrerId, int $refereeId, float $depositAmount): float
    {
        $pct        = (float) pxSetting('direct_commission_pct', (string)PX_DIRECT_COMMISSION_PCT);
        $commission = round($depositAmount * $pct / 100, 2);
        if ($commission <= 0) return 0.0;

        pxExec(
            "INSERT INTO rank_direct_commissions
                (referrer_id, referee_id, deposit_amount, commission_pct, commission)
             VALUES (?,?,?,?,?)",
            [$referrerId, $refereeId, $depositAmount, $pct, $commission]
        );

        pxAffect(
            "UPDATE rank_user_profiles
             SET withdrawal_wallet           = withdrawal_wallet + ?,
                 direct_commissions_earned   = direct_commissions_earned + ?,
                 total_profit_earned         = total_profit_earned + ?,
                 updated_at = NOW()
             WHERE id=?",
            [$commission, $commission, $commission, $referrerId]
        );

        pxNotify($referrerId, 'Direct Referral Bonus',
            sprintf('You earned a $%.2f direct referral commission (%s%%) from a new referral deposit.', $commission, $pct));

        return $commission;
    }

    // ── Auto-distribute company profit to upline chain ────────────────────
    /**
     * Called automatically after each MT5 profit deduction.
     *
     * The company collects a share of each deduction (company_profit_wallet).
     * That collected amount is the pool from which rank-level commissions are paid
     * to the trader's upline chain. If the trader has no ranked uplines, nothing
     * is distributed and no record is created.
     *
     * @param int         $userId        The rank_user_profiles.id of the MT5 account owner
     * @param float       $companyAmount The amount credited to company_profit_wallet
     * @param string      $notes         Human-readable context (period, MT5 login, etc.)
     * @param string|null $mt5Login      MT5 account login for traceability
     * @param int|null    $createdBy     Admin ID (or null for cron/system)
     *
     * @return array Payout records created (empty if no ranked uplines exist)
     */
    public static function autoDistribute(
        int $userId,
        float $companyAmount,
        string $notes = '',
        ?string $mt5Login = null,
        ?int $createdBy = null
    ): array {
        if ($companyAmount <= 0) return [];

        // Only proceed if the user has at least one direct referrer
        $hasReferrer = pxVal(
            "SELECT referrer_id FROM rank_referral_links WHERE referee_id = ? LIMIT 1",
            [$userId]
        );
        if (!$hasReferrer) return [];

        // Create distribution record immediately in 'approved' state (auto-system)
        $distId = pxExec(
            "INSERT INTO rank_profit_distributions
                (user_id, profit_amount, status, approved_by, notes, mt5_login, created_by)
             VALUES (?, ?, 'approved', ?, ?, ?, ?)",
            [$userId, round($companyAmount, 2), $createdBy, $notes, $mt5Login, $createdBy]
        );

        // Run the upline cascade
        return self::distribute($distId);
    }

    // ── Build dashboard summary for a user ────────────────────────────────
    public static function getUserDashboard(int $userId): array
    {
        $profile = pxRow(
            "SELECT rp.*
             FROM rank_user_profiles rp
             WHERE rp.id=?",
            [$userId]
        );
        if (!$profile) return [];

        // Get all MT5 accounts for the user
        $mt5Accounts = pxRows(
            "SELECT mt5_login FROM px_mt5_accounts WHERE user_id=? AND status='active' ORDER BY created_at ASC",
            [$userId]
        );
        $mt5Login = $mt5Accounts ? (int)$mt5Accounts[0]->mt5_login : null;

        $limit          = (float)$profile->initial_deposit * PX_WITHDRAWAL_MULTIPLIER;
        $remainingLimit = max(0.0, $limit - (float)$profile->total_withdrawn);
        $directRefs     = (int) pxVal(
            "SELECT COUNT(*) FROM rank_referral_links WHERE referrer_id=?", [$userId]
        );

        return [
            'user_id'            => (int)  $profile->id,
            'current_rank'       => (int)  $profile->current_rank,
            'rank_label'         => RankService::rankLabel((int)$profile->current_rank),
            'initial_deposit'    => (float)$profile->initial_deposit,
            'withdrawal_wallet'  => (float)$profile->withdrawal_wallet,
            'total_profit_earned'=> (float)$profile->total_profit_earned,
            'total_withdrawn'    => (float)$profile->total_withdrawn,
            'withdrawable_profit'=> (float)$profile->withdrawal_wallet,
            'withdrawal_limit'   => $limit,
            'remaining_limit'    => $remainingLimit,
            'is_active'          => (bool) $profile->is_active,
            'direct_refs'        => $directRefs,
            'mt5_login'          => $mt5Login,
            'mt5_accounts'       => array_map(fn($a) => (int)$a->mt5_login, $mt5Accounts),
        ];
    }
}
