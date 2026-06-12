<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Auth;
use Api\Core\Jwt;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Login / 2FA / token lifecycle for client, ib and admin accounts.
 * Mirrors the bcrypt + TOTP/email-OTP logic of the web portals, but stateless.
 */
final class AuthController
{
    private const TABLES = [
        'client' => 'crm_clients',
        'ib'     => 'crm_ibs',
        'admin'  => 'crm_admins',
    ];

    /** POST /v1/auth/login  { role, email|username, password } */
    public static function login(Request $req): void
    {
        $role  = strtolower($req->str('role', 'client'));
        $table = self::TABLES[$role] ?? null;
        if (!$table) Response::error('Invalid account type', 422);

        $login = strtolower($req->str('email') ?: $req->str('username'));
        $pass  = (string)$req->input('password', '');
        if ($login === '' || $pass === '') Response::error('Email and password are required', 422);

        // Throttle brute-force on this public endpoint (reuses CRM helpers).
        $rlKey = \loginRateKey($role . ':' . $login);
        if (\isRateLimited($rlKey)) {
            Response::error('Too many failed attempts. Please wait 15 minutes.', 429);
        }

        // admins authenticate by username; clients/ibs by email
        $col = $role === 'admin' ? 'username' : 'email';
        $row = \dbRow("SELECT * FROM {$table} WHERE {$col}=?", [$login]);

        if (!$row || !password_verify($pass, $row->password)) {
            $remaining = max(0, 5 - \recordLoginFail($rlKey));
            Response::error(
                $remaining > 0 ? "Invalid credentials. {$remaining} attempt(s) remaining." : 'Too many failed attempts. Please wait 15 minutes.',
                401
            );
        }
        \clearLoginFails($rlKey);

        // Status gates
        if ($role === 'client' && ($row->status ?? '') === 'suspended') {
            Response::forbidden('Your account is suspended. Contact support.');
        }
        if ($role === 'ib' && ($row->status ?? '') !== 'active') {
            Response::forbidden('Your IB account is not active yet.');
        }
        if ($role === 'admin' && !empty($row->locked_until) && strtotime($row->locked_until) > time()) {
            Response::forbidden('Account temporarily locked. Try again later.');
        }

        // ── TOTP 2FA (clients) ────────────────────────────────────────────────
        if ($role === 'client' && !empty($row->two_factor_enabled) && !empty($row->two_factor_secret)) {
            $challenge = self::issueChallenge($role, (int)$row->id, 'totp');
            Response::ok([
                'twofa'     => 'totp',
                'challenge' => $challenge,
                'message'   => 'Enter the 6-digit code from your authenticator app',
            ]);
        }

        self::completeLogin($role, $row);
    }

    /** POST /v1/auth/2fa  { challenge, code } */
    public static function twofa(Request $req): void
    {
        $challenge = $req->str('challenge');
        $code      = preg_replace('/\D/', '', $req->str('code'));
        $claims    = Jwt::verify($challenge);

        if (!$claims || ($claims['typ'] ?? '') !== '2fa') {
            Response::error('Challenge expired, please log in again', 401);
        }
        $role  = (string)$claims['role'];
        $table = self::TABLES[$role] ?? null;
        $row   = $table ? \dbRow("SELECT * FROM {$table} WHERE id=?", [(int)$claims['sub']]) : null;
        if (!$row) Response::error('Account not found', 404);

        $ok = false;
        if (($claims['method'] ?? '') === 'totp' && !empty($row->two_factor_secret)) {
            $ok = strlen($code) === 6 && \totp_verify($row->two_factor_secret, $code);
            if (!$ok) {
                // backup codes (8-char, case-insensitive)
                $raw     = strtoupper($req->str('code'));
                $backups = json_decode($row->two_factor_backup_codes ?? '[]', true) ?: [];
                $idx     = array_search($raw, array_map('strtoupper', $backups), true);
                if ($idx !== false) {
                    array_splice($backups, $idx, 1);
                    \dbAffect("UPDATE crm_clients SET two_factor_backup_codes=? WHERE id=?", [json_encode($backups), $row->id]);
                    $ok = true;
                }
            }
        }
        if (!$ok) Response::error('Incorrect verification code', 401);

        self::completeLogin($role, $row);
    }

    /** POST /v1/auth/refresh  { refresh_token } */
    public static function refresh(Request $req): void
    {
        $token = $req->str('refresh_token') ?: ($req->bearerToken() ?? '');
        $auth  = Auth::resolve($token, 'refresh');
        if (!$auth) Response::unauthorized('Invalid or expired refresh token');

        // Rotate: the presented refresh jti must still be live.
        $claims = \Api\Core\Jwt::verify($token) ?: [];
        $jti    = (string)($claims['jti'] ?? '');
        $tv     = (int)($auth['row']->mobile_token_version ?? 0);

        $tokens = $jti ? Auth::rotateSession($auth['role'], $auth['id'], $jti, $auth['row']->password, $tv) : null;
        if (!$tokens) {
            // Unknown/replayed jti → likely a stolen, already-rotated token. Revoke
            // every session + token for this account as a safety measure.
            \dbAffect("UPDATE " . (['client'=>'crm_clients','ib'=>'crm_ibs','admin'=>'crm_admins'][$auth['role']])
                . " SET mobile_token_version = mobile_token_version + 1 WHERE id=?", [$auth['id']]);
            Auth::killSessions($auth['role'], $auth['id']);
            Response::unauthorized('Session expired, please sign in again');
        }
        Response::ok($tokens);
    }

    /** GET /v1/auth/me  (protected) */
    public static function me(Request $req): void
    {
        Response::ok(self::publicProfile($req->role(), $req->auth['row']));
    }

    /** POST /v1/auth/logout  (protected) — revokes the issued JWTs server-side. */
    public static function logout(Request $req): void
    {
        $table = self::TABLES[$req->role()] ?? null;
        if ($table) {
            // Bumping the token version invalidates every access+refresh token
            // already issued to this account (logout truly logs out).
            \dbAffect("UPDATE {$table} SET mobile_token_version = mobile_token_version + 1 WHERE id=?", [$req->userId()]);
        }
        Auth::killSessions($req->role(), $req->userId());
        // For clients also rotate the web session token.
        if ($req->role() === 'client') {
            \dbAffect("UPDATE crm_clients SET session_token=NULL WHERE id=?", [$req->userId()]);
        }
        Response::ok(null, null, 'Logged out');
    }

    /** POST /v1/auth/change-password  { current_password, new_password } (protected) */
    public static function changePassword(Request $req): void
    {
        $table = self::TABLES[$req->role()];
        $row   = $req->auth['row'];
        $cur   = (string)$req->input('current_password', '');
        $new   = (string)$req->input('new_password', '');

        if (!password_verify($cur, $row->password)) Response::error('Current password is incorrect', 422);
        if (strlen($new) < 8) Response::error('New password must be at least 8 characters', 422);

        $hash = password_hash($new, PASSWORD_DEFAULT);
        \dbAffect("UPDATE {$table} SET password=? WHERE id=?", [$hash, $req->userId()]);

        // Invalidate every existing session (pwv also changes), then start a fresh
        // one so the current device stays logged in.
        Auth::killSessions($req->role(), $req->userId());
        $tokens = Auth::startSession($req->role(), $req->userId(), $hash, (int)($row->mobile_token_version ?? 0));
        Response::ok($tokens, null, 'Password updated');
    }

    /** POST /v1/auth/forgot-password  { email } — emails a 6-digit reset code. */
    public static function forgotPassword(Request $req): void
    {
        $email = strtolower($req->str('email'));
        \Api\RateLimit::hit('forgot:' . ($email ?: ($_SERVER['REMOTE_ADDR'] ?? 'x')), 5, 900);

        if ($email !== '') {
            $cl = \dbRow("SELECT id, first_name, email FROM crm_clients WHERE email=?", [$email]);
            if ($cl) {
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                \dbAffect("UPDATE crm_clients SET mobile_otp=?, mobile_otp_exp=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=?", [$code, $cl->id]);
                try {
                    $brand = \setting('brand_name', defined('CRM_BRAND') ? CRM_BRAND : 'HijaMarket');
                    $body  = '<p>Hello <strong>' . \e($cl->first_name) . '</strong>,</p>'
                           . '<p>Your password reset code is:</p>'
                           . '<p style="font-size:30px;font-weight:800;letter-spacing:8px;color:#111827;text-align:center;margin:20px 0">' . $code . '</p>'
                           . '<p>This code expires in <strong>10 minutes</strong>. If you did not request this, ignore this email.</p>';
                    \sendEmail($cl->email, "Password reset code — {$brand}", \emailTemplate('Reset your password', $body, $brand), $cl->first_name);
                } catch (\Throwable $e) { error_log('[mobile-api] reset email failed: ' . $e->getMessage()); }
            }
        }
        // Never reveal whether the email exists.
        Response::ok(null, null, 'If that email is registered, a reset code has been sent.');
    }

    /** POST /v1/auth/reset-password  { email, code, new_password } */
    public static function resetPassword(Request $req): void
    {
        $email = strtolower($req->str('email'));
        $code  = preg_replace('/\D/', '', $req->str('code'));
        $new   = (string)$req->input('new_password', '');
        \Api\RateLimit::hit('reset:' . ($email ?: ($_SERVER['REMOTE_ADDR'] ?? 'x')), 10, 900);

        if ($email === '' || $code === '' || strlen($new) < 8) {
            Response::error('Email, code and a new password (min 8 chars) are required', 422);
        }
        $cl = \dbRow("SELECT id, mobile_otp, mobile_otp_exp FROM crm_clients WHERE email=?", [$email]);
        if (!$cl || !$cl->mobile_otp || !hash_equals((string)$cl->mobile_otp, $code)) {
            Response::error('Invalid or expired reset code', 401);
        }
        // Expiry checked in SQL so set + check use the same (MySQL) clock — avoids
        // cross-process timezone skew between PHP time() and MySQL NOW().
        $live = \dbRow("SELECT 1 ok FROM crm_clients WHERE id=? AND mobile_otp_exp > NOW()", [$cl->id]);
        if (!$live) {
            Response::error('Reset code has expired. Please request a new one.', 401);
        }

        $hash = password_hash($new, PASSWORD_DEFAULT);
        \dbAffect(
            "UPDATE crm_clients SET password=?, mobile_otp=NULL, mobile_otp_exp=NULL,
                    mobile_token_version = mobile_token_version + 1 WHERE id=?",
            [$hash, $cl->id]
        );
        Response::ok(null, null, 'Password updated. Please sign in with your new password.');
    }

    /**
     * POST /v1/auth/register
     * { first_name, last_name, email, password, phone?, country?, referral_code? }
     * Creates a pending client, resolves any IB/client referral, and emails a
     * 6-digit verification code. Mirrors the web client/register.php flow.
     */
    public static function register(Request $req): void
    {
        \Api\RateLimit::hit('register:' . ($_SERVER['REMOTE_ADDR'] ?? 'x'), 10, 900);

        $first = trim($req->str('first_name'));
        $last  = trim($req->str('last_name'));
        $email = strtolower(trim($req->str('email')));
        $pass  = (string)$req->input('password', '');
        $phone = trim($req->str('phone'));
        $country = trim($req->str('country'));
        $ref   = trim($req->str('referral_code'));

        if ($first === '' || $last === '' || $email === '' || $pass === '') {
            Response::error('First name, last name, email and password are required', 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) Response::error('Enter a valid email address', 422);
        if (strlen($pass) < 8) Response::error('Password must be at least 8 characters', 422);
        if (\dbRow("SELECT id FROM crm_clients WHERE email=?", [$email])) {
            Response::error('An account with this email already exists', 409);
        }

        // Resolve referral: IB base code → custom link → client personal ref_code.
        $ibId = 0; $referrerClientId = 0;
        if ($ref !== '') {
            $ibByCode = \dbRow("SELECT id FROM crm_ibs WHERE referral_code=? AND status='active'", [$ref]);
            if ($ibByCode) {
                $ibId = (int)$ibByCode->id;
            } else {
                $link = \dbRow("SELECT ib_id FROM crm_ib_referral_links WHERE code=? AND is_active=1", [$ref]);
                if ($link) $ibId = (int)$link->ib_id;
                else {
                    $rc = \dbRow("SELECT id FROM crm_clients WHERE ref_code=?", [$ref]);
                    if ($rc) $referrerClientId = (int)$rc->id;
                }
            }
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        \dbAffect(
            "INSERT INTO crm_clients
              (first_name,last_name,email,password,phone,country,ib_id,status,kyc_status,
               email_verified,email_verify_token,mobile_otp,mobile_otp_exp,created_at)
             VALUES (?,?,?,?,?,?,?,'pending','none',0,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE),NOW())",
            [$first, $last, $email, password_hash($pass, PASSWORD_BCRYPT), $phone, $country, $ibId,
             bin2hex(random_bytes(32)), $code]
        );
        global $crm_db;
        $clientId = (int)$crm_db->lastInsertId();

        if ($ibId) {
            \dbAffect("UPDATE crm_ibs SET total_clients=total_clients+1, total_conversions=total_conversions+1 WHERE id=?", [$ibId]);
        }
        if ($referrerClientId > 0 && $referrerClientId !== $clientId) {
            try { \dbAffect("INSERT IGNORE INTO crm_client_referrals (referrer_id, referred_id) VALUES (?,?)", [$referrerClientId, $clientId]); }
            catch (\Throwable $e) {}
        }

        // Notify admins for review (matches the web flow).
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New Client Registered',?, '/admin/clients.php', NOW())",
            ["{$first} {$last} registered from the mobile app and is pending review."]);

        self::sendVerifyEmail($email, $first, $code);

        Response::created(
            ['email' => $email, 'verification_required' => true],
            'Account created. Enter the 6-digit code we emailed to verify your address.'
        );
    }

    /** POST /v1/auth/verify-email  { email, code } — marks the email verified. */
    public static function verifyEmail(Request $req): void
    {
        $email = strtolower(trim($req->str('email')));
        $code  = preg_replace('/\D/', '', $req->str('code'));
        \Api\RateLimit::hit('verify:' . ($email ?: ($_SERVER['REMOTE_ADDR'] ?? 'x')), 10, 900);

        if ($email === '' || $code === '') Response::error('Email and code are required', 422);
        $cl = \dbRow("SELECT id, first_name, mobile_otp, email_verified FROM crm_clients WHERE email=?", [$email]);
        if (!$cl) Response::error('Invalid or expired code', 401);
        if ((int)$cl->email_verified === 1) Response::ok(['verified' => true], null, 'Email already verified');
        if (!$cl->mobile_otp || !hash_equals((string)$cl->mobile_otp, $code)) Response::error('Invalid or expired code', 401);

        $live = \dbRow("SELECT 1 ok FROM crm_clients WHERE id=? AND mobile_otp_exp > NOW()", [$cl->id]);
        if (!$live) Response::error('Code has expired. Request a new one.', 401);

        \dbAffect("UPDATE crm_clients SET email_verified=1, mobile_otp=NULL, mobile_otp_exp=NULL WHERE id=?", [$cl->id]);
        Response::ok(['verified' => true], null, 'Email verified. Your account is pending approval; we will notify you once it is active.');
    }

    /** POST /v1/auth/resend-verification  { email } — re-issues the code. */
    public static function resendVerification(Request $req): void
    {
        $email = strtolower(trim($req->str('email')));
        \Api\RateLimit::hit('resendv:' . ($email ?: ($_SERVER['REMOTE_ADDR'] ?? 'x')), 5, 900);
        if ($email !== '') {
            $cl = \dbRow("SELECT id, first_name, email_verified FROM crm_clients WHERE email=?", [$email]);
            if ($cl && (int)$cl->email_verified === 0) {
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                \dbAffect("UPDATE crm_clients SET mobile_otp=?, mobile_otp_exp=DATE_ADD(NOW(),INTERVAL 30 MINUTE) WHERE id=?", [$code, $cl->id]);
                self::sendVerifyEmail($email, $cl->first_name, $code);
            }
        }
        Response::ok(null, null, 'If that email needs verification, a new code has been sent.');
    }

    private static function sendVerifyEmail(string $email, ?string $name, string $code): void
    {
        try {
            $brand = \setting('brand_name', defined('CRM_BRAND') ? CRM_BRAND : 'HijaMarket');
            $body  = '<p>Hello <strong>' . \e($name ?: 'there') . '</strong>,</p>'
                   . '<p>Welcome to ' . \e($brand) . '. Your verification code is:</p>'
                   . '<p style="font-size:30px;font-weight:800;letter-spacing:8px;color:#111827;text-align:center;margin:20px 0">' . $code . '</p>'
                   . '<p>This code expires in <strong>30 minutes</strong>.</p>';
            \sendEmail($email, "Verify your email — {$brand}", \emailTemplate('Verify your email', $body, $brand), $name ?: '');
        } catch (\Throwable $e) { error_log('[mobile-api] verify email failed: ' . $e->getMessage()); }
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private static function completeLogin(string $role, object $row): never
    {
        $table = self::TABLES[$role];
        \dbAffect("UPDATE {$table} SET last_login=NOW() WHERE id=?", [$row->id]);

        $tokens  = Auth::startSession($role, (int)$row->id, $row->password, (int)($row->mobile_token_version ?? 0));
        $profile = self::publicProfile($role, $row);
        Response::ok($tokens + ['user' => $profile]);
    }

    private static function issueChallenge(string $role, int $id, string $method): string
    {
        return Jwt::issue(['sub' => $id, 'role' => $role, 'typ' => '2fa', 'method' => $method], 300);
    }

    public static function publicProfile(string $role, object $r): array
    {
        return match ($role) {
            'client' => [
                'id'         => (int)$r->id,
                'role'       => 'client',
                'email'      => $r->email,
                'name'       => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                'first_name' => $r->first_name,
                'last_name'  => $r->last_name,
                'phone'      => $r->phone,
                'country'    => $r->country,
                'status'     => $r->status,
                'kyc_status' => $r->kyc_status,
                'mt5_login'  => (int)($r->mt5_login ?? 0),
                'ib_id'      => (int)($r->ib_id ?? 0),
            ],
            'ib' => [
                'id'                   => (int)$r->id,
                'role'                 => 'ib',
                'email'                => $r->email,
                'name'                 => $r->name,
                'phone'                => $r->phone,
                'country'              => $r->country,
                'status'               => $r->status,
                'referral_code'        => $r->referral_code,
                'commission_type'      => $r->commission_type,
                'total_commission'     => (float)$r->total_commission,
                'withdrawn_commission' => (float)$r->withdrawn_commission,
            ],
            'admin' => [
                'id'       => (int)$r->id,
                'role'     => 'admin',
                'username' => $r->username,
                'name'     => $r->name,
                'email'    => $r->email,
                'adminRole'=> $r->role,
            ],
            default => ['id' => (int)$r->id, 'role' => $role],
        };
    }
}
