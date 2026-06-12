<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Auth;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Account security for clients: TOTP 2FA (stateless enrollment), recent login
 * devices, and active app sessions. Reuses the CRM's TOTP helpers.
 */
final class SecurityController
{
    /** GET /v1/client/security */
    public static function overview(Request $req): void
    {
        $cid = $req->userId();
        $r   = $req->auth['row'];
        $devices = \dbRows(
            "SELECT os, browser, ip_address, country, city, login_status, created_at
             FROM crm_client_devices WHERE client_id=? ORDER BY id DESC LIMIT 10", [$cid]
        );
        $sessions = \dbRows(
            "SELECT id, created_at, last_used_at FROM crm_mobile_sessions WHERE user_type='client' AND user_id=? ORDER BY id DESC", [$cid]
        );
        Response::ok([
            'two_factor_enabled' => (int)($r->two_factor_enabled ?? 0) === 1,
            'devices'            => $devices,
            'sessions'           => $sessions,
            'active_sessions'    => count($sessions),
        ]);
    }

    /** POST /v1/client/security/2fa/setup — returns a fresh secret + otpauth URI (not yet enabled). */
    public static function twofaSetup(Request $req): void
    {
        if ((int)($req->auth['row']->two_factor_enabled ?? 0) === 1) Response::error('Two-factor is already enabled', 409);
        $secret = \totp_new_secret();
        $email  = rawurlencode((string)$req->auth['row']->email);
        $issuer = rawurlencode(defined('CRM_BRAND') ? CRM_BRAND : 'HijaMarket');
        Response::ok([
            'secret'       => $secret,
            'otpauth_uri'  => "otpauth://totp/{$issuer}:{$email}?secret={$secret}&issuer={$issuer}&digits=6&period=30",
        ]);
    }

    /** POST /v1/client/security/2fa/enable  { secret, code } */
    public static function twofaEnable(Request $req): void
    {
        $secret = preg_replace('/\s+/', '', $req->str('secret'));
        $code   = preg_replace('/\D/', '', $req->str('code'));
        if ($secret === '' || !\totp_verify($secret, $code)) Response::error('Incorrect code — check your authenticator app', 401);

        // One-time backup codes (shown once)
        $backups = [];
        for ($i = 0; $i < 8; $i++) $backups[] = strtoupper(bin2hex(random_bytes(4)));
        \dbAffect("UPDATE crm_clients SET two_factor_secret=?, two_factor_enabled=1, two_factor_backup_codes=? WHERE id=?",
            [$secret, json_encode($backups), $req->userId()]);
        Response::ok(['backup_codes' => $backups], null, 'Two-factor authentication enabled');
    }

    /** POST /v1/client/security/2fa/disable  { code } */
    public static function twofaDisable(Request $req): void
    {
        $row = \dbRow("SELECT two_factor_secret FROM crm_clients WHERE id=?", [$req->userId()]);
        $code = preg_replace('/\D/', '', $req->str('code'));
        if (!$row || empty($row->two_factor_secret) || !\totp_verify($row->two_factor_secret, $code)) {
            Response::error('Incorrect authenticator code', 401);
        }
        \dbAffect("UPDATE crm_clients SET two_factor_enabled=0, two_factor_secret=NULL, two_factor_backup_codes=NULL WHERE id=?", [$req->userId()]);
        Response::ok(null, null, 'Two-factor authentication disabled');
    }

    /** POST /v1/client/security/sessions/revoke-all — sign out of every device (incl. this one). */
    public static function revokeSessions(Request $req): void
    {
        \dbAffect("UPDATE crm_clients SET mobile_token_version = mobile_token_version + 1 WHERE id=?", [$req->userId()]);
        Auth::killSessions('client', $req->userId());
        Response::ok(null, null, 'Signed out of all devices');
    }
}
