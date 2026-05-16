<?php
/**
 * PrimeX — On Rank Deposit Hook
 *
 * Call this when a user makes their initial deposit into their
 * rank MT5 account. It will:
 *   1. Update their initial_deposit in rank_user_profiles
 *   2. Pay the 5% direct commission to their referrer
 *   3. Refresh the referrer's rank
 *
 * Usage (in your deposit processing code):
 * ─────────────────────────────────────────────────────────
 *   $pxCrmClientId  = $clientId;   // CRM client ID
 *   $pxDepositAmount = 1000.00;   // amount deposited
 *   require 'path/to/primex/hooks/on_rank_deposit.php';
 * ─────────────────────────────────────────────────────────
 */

if (!defined('PX_ROOT')) {
    require_once __DIR__.'/../config.php';
    require_once __DIR__.'/../app/services/AuditLogger.php';
    require_once __DIR__.'/../app/services/RankService.php';
    require_once __DIR__.'/../app/services/DistributionService.php';
}

(function() use ($pxCrmClientId, $pxDepositAmount) {
    try {
        $clientId = (int)($pxCrmClientId ?? 0);
        $amount   = (float)($pxDepositAmount ?? 0);

        if (!$clientId || $amount <= 0) return;

        $profile = pxRow("SELECT * FROM rank_user_profiles WHERE crm_client_id=?", [$clientId]);
        if (!$profile) return;

        $profileId = (int)$profile->id;

        // ── 1. Set initial deposit (only if not already set) ───────────
        if ((float)$profile->initial_deposit <= 0) {
            pxAffect("UPDATE rank_user_profiles SET initial_deposit=?, updated_at=NOW() WHERE id=?",
                     [$amount, $profileId]);

            // ── 2. Pay 5% direct commission to referrer ────────────────
            $link = pxRow("SELECT referrer_id FROM rank_referral_links WHERE referee_id=?", [$profileId]);
            if ($link) {
                $referrerId = (int)$link->referrer_id;
                $referrer   = pxRow("SELECT id, is_active FROM rank_user_profiles WHERE id=?", [$referrerId]);
                if ($referrer && $referrer->is_active) {
                    DistributionService::payDirectCommission($referrerId, $profileId, $amount);
                    // Refresh referrer rank (might have qualified now)
                    RankService::computeAndSave($referrerId);
                }
            }
        }

    } catch (\Throwable $e) {
        error_log('[PrimeX] Deposit hook error: '.$e->getMessage());
    }
})();
