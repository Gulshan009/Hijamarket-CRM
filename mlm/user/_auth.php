<?php
function require_mlm_user(): object {
    // ── MLM system-wide enable/disable check ────────────────────────────
    // Admins impersonating a user can still access even when disabled
    if (empty($_SESSION['mlm_impersonating_admin_id'])) {
        $mlmEnabled = crmVal("SELECT value FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1");
        if ($mlmEnabled === '0') {
            http_response_code(503);
            $brand = crmVal("SELECT value FROM crm_settings WHERE `key`='brand_name' LIMIT 1") ?: 'ForexCRM';
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>MLM Unavailable &mdash; '.$brand.'</title>
<style>*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0a0d14;font-family:system-ui,sans-serif;color:#e2e8f0}
.box{text-align:center;padding:48px 40px;max-width:440px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.08);border-radius:20px}
.icon{font-size:52px;margin-bottom:20px;opacity:.6}h1{font-size:22px;font-weight:700;margin-bottom:12px}p{color:#94a3b8;font-size:14px;line-height:1.7;margin-bottom:24px}
.back{display:inline-flex;align-items:center;gap:8px;padding:10px 22px;background:#6c8cff;color:#fff;border-radius:8px;text-decoration:none;font-size:14px;font-weight:600}
.back:hover{background:#8ca4ff}</style></head><body>
<div class="box"><div class="icon">🔒</div>
<h1>Auro Network Unavailable</h1>
<p>The Auro Network / Investment Network is currently disabled by the administrator.<br>Your funds and data are safe. Please check back later.</p>
<a href="'.CRM_USER_URL.'" class="back">← Back to Portal</a></div></body></html>';
            exit;
        }
    }

    // Allow admin impersonation (admin set mlm_user_id directly via login_as_user.php)
    if (!empty($_SESSION['mlm_user_id']) && !empty($_SESSION['mlm_impersonating_admin_id'])) {
        $user = mlmRow(
            "SELECT id, email, first_name, last_name, phone, country, current_level,
                    kyc_status, status, wallet_balance, withdrawal_wallet, total_invested, referral_code, referrer_id, crm_client_id
             FROM mlm_users WHERE id=?",
            [(int)$_SESSION['mlm_user_id']]
        );
        if ($user && $user->status !== 'suspended') return $user;
    }

    // Require CRM client session — MLM is only accessible via CRM login
    if (!empty($_SESSION['crm_client_id'])) {
        $crmClientId = (int)$_SESSION['crm_client_id'];

        // 1. Exact match by crm_client_id
        $user = mlmRow(
            "SELECT id, email, first_name, last_name, phone, country, current_level,
                    kyc_status, status, wallet_balance, withdrawal_wallet, total_invested, referral_code, referrer_id, crm_client_id
             FROM mlm_users WHERE crm_client_id=? AND status != 'suspended'",
            [$crmClientId]
        );
        if ($user) {
            $_SESSION['mlm_user_id'] = $user->id;
            return $user;
        }

        // 2. Fetch CRM client details for email match / auto-provision
        $crmClient = crmRow(
            "SELECT id, email, first_name, last_name, phone, country FROM crm_clients WHERE id=?",
            [$crmClientId]
        );
        if (!$crmClient || !$crmClient->email) {
            header('Location: '.CRM_USER_URL.'/login'); exit;
        }
        $email = strtolower(trim($crmClient->email));

        // 3. Fallback: match by email (accounts created before CRM integration)
        $user = mlmRow(
            "SELECT id, email, first_name, last_name, phone, country, current_level,
                    kyc_status, status, wallet_balance, withdrawal_wallet, total_invested, referral_code, referrer_id, crm_client_id
             FROM mlm_users WHERE email=? AND status != 'suspended'",
            [$email]
        );
        if ($user) {
            // Auto-link for future fast lookups
            mlmAffect("UPDATE mlm_users SET crm_client_id=? WHERE id=?", [$crmClientId, $user->id]);
            $user->crm_client_id = $crmClientId;
            $_SESSION['mlm_user_id'] = $user->id;
            return $user;
        }

        // 4. Auto-provision: create MLM account instantly from CRM data
        $fn   = trim($crmClient->first_name ?? '');
        $ln   = trim($crmClient->last_name  ?? '');
        $phone   = $crmClient->phone   ?? null;
        $country = $crmClient->country ?? null;

        // Generate unique referral code
        do {
            $refCode = strtoupper(substr(md5($email.microtime()), 0, 8));
        } while (mlmVal("SELECT COUNT(*) FROM mlm_users WHERE referral_code=?", [$refCode]));

        // Random password hash (user authenticates via CRM, never needs this)
        $passwordHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);

        mlmAffect(
            "INSERT INTO mlm_users
                (crm_client_id, email, first_name, last_name, phone, country,
                 referral_code, password_hash, status, kyc_status, email_verified, created_at)
             VALUES (?,?,?,?,?,?,?,?,'active','none',1,NOW())",
            [$crmClientId, $email, $fn ?: $email, $ln, $phone, $country, $refCode, $passwordHash]
        );
        $newId = (int)mlmVal("SELECT id FROM mlm_users WHERE crm_client_id=?", [$crmClientId]);

        $user = mlmRow(
            "SELECT id, email, first_name, last_name, phone, country, current_level,
                    kyc_status, status, wallet_balance, withdrawal_wallet, total_invested, referral_code, referrer_id, crm_client_id
             FROM mlm_users WHERE id=?",
            [$newId]
        );
        if ($user) {
            $_SESSION['mlm_user_id'] = $user->id;
            return $user;
        }
    }

    // No CRM session — send to CRM client login
    header('Location: '.CRM_USER_URL.'/login?redirect='.urlencode(MLM_USER_URL.'/')); exit;
}
