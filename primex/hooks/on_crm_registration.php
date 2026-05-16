<?php
/**
 * PrimeX — CRM Registration Hook
 *
 * Include this file in the CRM's /client/register.php AFTER a successful
 * new client registration to automatically:
 *   1. Provision a PrimeX rank profile for the new client
 *   2. Link them to their referrer (from px_referrer_id session)
 *   3. Optionally pay direct commission when they make their first deposit
 *
 * Usage in CRM register.php (after $newClientId is created):
 * ─────────────────────────────────────────────────────────
 *   $pxNewClientId = $newClientId;
 *   $pxEmail       = $email;
 *   $pxFirstName   = $firstName;
 *   $pxLastName    = $lastName;
 *   require 'path/to/primex/hooks/on_crm_registration.php';
 * ─────────────────────────────────────────────────────────
 *
 * Variables consumed from caller scope:
 *   int    $pxNewClientId  — the newly created CRM client ID
 *   string $pxEmail        — client email
 *   string $pxFirstName    — first name
 *   string $pxLastName     — last name
 *
 * Session variables consumed:
 *   $_SESSION['px_referrer_id']   — set by /primex/ref.php
 *   $_SESSION['px_referral_code'] — set by /primex/ref.php
 */

if (!defined('PX_ROOT')) {
    // Only load bootstrap if not already loaded
    require_once __DIR__.'/../config.php';
    require_once __DIR__.'/../app/services/AuditLogger.php';
    require_once __DIR__.'/../app/services/RankService.php';
    require_once __DIR__.'/../app/services/DistributionService.php';
}

(function() use ($pxNewClientId, $pxEmail, $pxFirstName, $pxLastName) {
    try {
        $clientId  = (int)($pxNewClientId ?? 0);
        $email     = strtolower(trim($pxEmail ?? ''));
        $firstName = trim($pxFirstName ?? '');
        $lastName  = trim($pxLastName  ?? '');

        if (!$clientId || !$email) return;

        // ── 1. Provision rank profile ──────────────────────────────────
        $existing = pxRow("SELECT id FROM rank_user_profiles WHERE crm_client_id=? OR email=? LIMIT 1",
                          [$clientId, $email]);
        if ($existing) {
            // Update CRM link if not set
            pxAffect("UPDATE rank_user_profiles SET crm_client_id=? WHERE id=? AND crm_client_id IS NULL",
                     [$clientId, $existing->id]);
            $profileId = (int)$existing->id;
        } else {
            $code = pxGenerateReferralCode();
            $profileId = pxExec(
                "INSERT INTO rank_user_profiles (crm_client_id, email, first_name, last_name, referral_code)
                 VALUES (?,?,?,?,?)",
                [$clientId, $email, $firstName, $lastName, $code]
            );
        }

        // ── 2. Link referral ───────────────────────────────────────────
        $referrerId = (int)($_SESSION['px_referrer_id'] ?? 0);
        $refCode    = $_SESSION['px_referral_code'] ?? '';

        if ($referrerId > 0 && $referrerId !== $profileId) {
            // Make sure referrer exists and is active
            $referrer = pxRow("SELECT id FROM rank_user_profiles WHERE id=? AND is_active=1", [$referrerId]);
            if ($referrer) {
                // Only link if not already linked
                $alreadyLinked = pxRow("SELECT id FROM rank_referral_links WHERE referee_id=?", [$profileId]);
                if (!$alreadyLinked) {
                    pxExec("INSERT INTO rank_referral_links (referrer_id, referee_id) VALUES (?,?)",
                           [$referrerId, $profileId]);

                    // Mark referral session as converted
                    if ($refCode !== '') {
                        pxAffect(
                            "UPDATE px_referral_sessions
                             SET converted=1, converted_at=NOW(), crm_client_id=?
                             WHERE referral_code=? AND referrer_id=? AND converted=0
                             ORDER BY created_at DESC LIMIT 1",
                            [$clientId, $refCode, $referrerId]
                        );
                    }

                    // Refresh referrer's rank
                    RankService::computeAndSave($referrerId);

                    // Notify referrer
                    pxNotify($referrerId, 'New Referral Joined',
                        "$firstName $lastName has joined using your referral link.",
                        'success');
                }
            }
        }

        // ── 3. Clear referral session data ────────────────────────────
        unset($_SESSION['px_referrer_id'], $_SESSION['px_referral_code']);

    } catch (\Throwable $e) {
        error_log('[PrimeX] Registration hook error: '.$e->getMessage());
    }
})();
