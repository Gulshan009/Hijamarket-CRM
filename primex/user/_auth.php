<?php
/**
 * PrimeX User Authentication
 *
 * Accepts CRM client session (shared CRMSID) or standalone px_user session.
 * Auto-provisions a rank profile on first access.
 */
function require_px_user(): object
{
    // Portal disabled check — redirect non-admins out
    if (pxSetting('primex_enabled','1') === '0') {
        $returnUrl = CRM_USER_URL.'/index.php';
        header('Location: '.$returnUrl); exit;
    }
    // 1. Admin impersonation
    if (!empty($_SESSION['px_user_id']) && !empty($_SESSION['px_impersonating_admin_id'])) {
        $user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [(int)$_SESSION['px_user_id']]);
        if ($user && $user->is_active) return $user;
    }

    // 2. CRM client session passthrough
    if (!empty($_SESSION['crm_client_id'])) {
        $crmClientId = (int)$_SESSION['crm_client_id'];

        // Exact match
        $user = pxRow("SELECT * FROM rank_user_profiles WHERE crm_client_id=?", [$crmClientId]);
        if ($user) { $_SESSION['px_user_id'] = $user->id; return $user; }

        // Fallback: email match or auto-provision
        $crmClient = crmRow("SELECT id, email, first_name, last_name FROM crm_clients WHERE id=?", [$crmClientId]);
        if (!$crmClient || !$crmClient->email) {
            header('Location: '.CRM_USER_URL.'/login.php'); exit;
        }
        $email = strtolower(trim($crmClient->email));

        $user = pxRow("SELECT * FROM rank_user_profiles WHERE email=?", [$email]);
        if ($user) {
            pxAffect("UPDATE rank_user_profiles SET crm_client_id=? WHERE id=?", [$crmClientId, $user->id]);
            $_SESSION['px_user_id'] = $user->id;
            return $user;
        }

        // Auto-provision a rank profile
        $fn   = trim($crmClient->first_name ?? '');
        $ln   = trim($crmClient->last_name  ?? '');
        $code = pxGenerateReferralCode();
        $newId = pxExec(
            "INSERT INTO rank_user_profiles (crm_client_id, email, first_name, last_name, referral_code) VALUES (?,?,?,?,?)",
            [$crmClientId, $email, $fn, $ln, $code]
        );
        $user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$newId]);
        $_SESSION['px_user_id'] = $newId;
        return $user;
    }

    // 3. Standalone px_user session
    if (!empty($_SESSION['px_user_id'])) {
        $user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [(int)$_SESSION['px_user_id']]);
        if ($user) return $user;
    }

    header('Location: '.CRM_USER_URL.'/login.php'); exit;
}
