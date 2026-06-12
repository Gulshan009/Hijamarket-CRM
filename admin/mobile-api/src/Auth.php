<?php
declare(strict_types=1);

namespace Api;

use Api\Core\Jwt;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Token issuing + middleware guards for the three identity tables.
 *
 *   client -> crm_clients
 *   ib     -> crm_ibs
 *   admin  -> crm_admins
 *
 * Access tokens are short-lived (2h); refresh tokens long-lived (60d).
 * Each token embeds `pwv` — a fingerprint of the account's password hash — so
 * changing the password (or an admin force-reset) invalidates existing tokens.
 */
final class Auth
{
    public const ACCESS_TTL  = 2 * 3600;        // 2 hours
    public const REFRESH_TTL = 30 * 24 * 3600;  // 30 days

    private const TABLES = [
        'client' => 'crm_clients',
        'ib'     => 'crm_ibs',
        'admin'  => 'crm_admins',
    ];

    public static function pwFingerprint(string $hash): string
    {
        return substr(hash('sha256', $hash), 0, 16);
    }

    /**
     * Issue an access+refresh pair. The refresh token carries a one-time `jti`
     * that must match a live row in crm_mobile_sessions, enabling rotation +
     * stolen-token reuse detection.
     */
    public static function tokensFor(string $role, int $id, string $passwordHash, int $tokenVersion = 0, ?string $jti = null): array
    {
        $pwv  = self::pwFingerprint($passwordHash);
        $base = ['sub' => $id, 'role' => $role, 'pwv' => $pwv, 'tv' => $tokenVersion];
        $refreshClaims = $base + ['typ' => 'refresh'];
        if ($jti) $refreshClaims['jti'] = $jti;
        return [
            'access_token'  => Jwt::issue($base + ['typ' => 'access'],  self::ACCESS_TTL),
            'refresh_token' => Jwt::issue($refreshClaims, self::REFRESH_TTL),
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TTL,
        ];
    }

    /** Begin a device session: create a refresh jti and issue the first token pair. */
    public static function startSession(string $role, int $id, string $passwordHash, int $tokenVersion = 0): array
    {
        $jti = bin2hex(random_bytes(16));
        \dbAffect(
            "INSERT INTO crm_mobile_sessions (user_type,user_id,jti,created_at,last_used_at) VALUES (?,?,?,NOW(),NOW())",
            [$role, $id, $jti]
        );
        return self::tokensFor($role, $id, $passwordHash, $tokenVersion, $jti);
    }

    /**
     * Rotate a refresh token: the presented jti must be live. Returns a new token
     * pair (with a fresh jti) on success, or null if the jti is unknown — which
     * means it was already rotated or is being replayed (reuse → revoke everything).
     */
    public static function rotateSession(string $role, int $id, string $oldJti, string $passwordHash, int $tokenVersion): ?array
    {
        $deleted = \dbAffect("DELETE FROM crm_mobile_sessions WHERE jti=? AND user_type=? AND user_id=?", [$oldJti, $role, $id]);
        if ($deleted === 0) return null; // unknown/old jti → reuse or already rotated
        $newJti = bin2hex(random_bytes(16));
        \dbAffect(
            "INSERT INTO crm_mobile_sessions (user_type,user_id,jti,created_at,last_used_at) VALUES (?,?,?,NOW(),NOW())",
            [$role, $id, $newJti]
        );
        return self::tokensFor($role, $id, $passwordHash, $tokenVersion, $newJti);
    }

    /** Drop all device sessions for an account (logout / password change). */
    public static function killSessions(string $role, int $id): void
    {
        \dbAffect("DELETE FROM crm_mobile_sessions WHERE user_type=? AND user_id=?", [$role, $id]);
    }

    /**
     * Resolve a verified token to a live DB row. Returns
     * ['id'=>int,'role'=>string,'row'=>object] or null if invalid/stale.
     * @param string $expectType 'access' or 'refresh'
     */
    public static function resolve(string $token, string $expectType = 'access'): ?array
    {
        $claims = Jwt::verify($token);
        if (!$claims) return null;
        if (($claims['typ'] ?? '') !== $expectType) return null;

        $role = (string)($claims['role'] ?? '');
        $table = self::TABLES[$role] ?? null;
        if (!$table) return null;

        $id = (int)($claims['sub'] ?? 0);
        $row = \dbRow("SELECT * FROM {$table} WHERE id=?", [$id]);
        if (!$row) return null;

        // Password-change invalidation
        if (($claims['pwv'] ?? '') !== self::pwFingerprint($row->password)) return null;

        // Explicit revocation (logout / security event) via token version
        if ((int)($claims['tv'] ?? 0) !== (int)($row->mobile_token_version ?? 0)) return null;

        // Status checks per role
        if ($role === 'client' && ($row->status ?? '') === 'suspended') return null;
        if ($role === 'ib'     && ($row->status ?? '') !== 'active')     return null;

        return ['id' => $id, 'role' => $role, 'row' => $row];
    }

    /** Middleware factory: require a valid access token, optionally restricted to roles. */
    public static function require(string ...$roles): callable
    {
        return function (Request $req) use ($roles): void {
            $token = $req->bearerToken();
            if (!$token) Response::unauthorized('Missing bearer token');

            $auth = self::resolve($token, 'access');
            if (!$auth) Response::unauthorized('Invalid or expired token');

            if ($roles && !in_array($auth['role'], $roles, true)) {
                Response::forbidden('This endpoint is not available for your account type');
            }
            $req->auth = $auth;
        };
    }
}
