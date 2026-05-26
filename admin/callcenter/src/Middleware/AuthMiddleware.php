<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\{DB, JWT, Request, Response};

/**
 * Validates the Bearer JWT and attaches the user record to the request.
 * Optionally enforces minimum role level.
 *
 * Role levels:  caller=10  manager=50  admin=80  superadmin=100
 */
final class AuthMiddleware
{
    private static array $levelMap = [
        'caller'     => 10,
        'admin'      => 80,
        'manager'    => 50,
        'superadmin' => 100,
    ];

    /** Returns a closure usable as router middleware. */
    public static function require(int $minLevel = 10): \Closure
    {
        return function (Request $req) use ($minLevel): void {
            $token = $req->bearer();
            if ($token === null) {
                Response::error('Authentication required', 401);
            }

            $cfg = require dirname(__DIR__, 2) . '/config/config.php';
            $jwt = new JWT($cfg['jwt']['secret'], $cfg['jwt']['ttl']);

            try {
                $claims = $jwt->decode($token);
            } catch (\Throwable $e) {
                Response::error('Invalid or expired token', 401);
            }

            // Check session hasn't been revoked (stored in LogedUsers table)
            $session = DB::fetchOne(
                "SELECT UserID FROM LogedUsers WHERE LoginKey = ? AND UserID = ? LIMIT 1",
                [$claims['jti'], $claims['sub']]
            );
            if (!$session) {
                Response::error('Session expired or logged out', 401);
            }

            // Load user from LoginDetails
            $user = DB::fetchOne(
                "SELECT ld.*, ud.Mobile, ud.Email, ud.Designation, ud.Department, ud.Permission
                 FROM LoginDetails ld
                 LEFT JOIN UserDetails ud ON ud.UserID = ld.UserID AND ud.CompanyID = ld.CompanyID
                 WHERE ld.UserID = ? AND ld.CompanyID = ? LIMIT 1",
                [$claims['sub'], $claims['comp']]
            );

            if (!$user || (int) $user['UserStatus'] !== 1) {
                Response::error('User account is inactive', 403);
            }

            // Role-level check
            $designation = strtolower($user['Designation'] ?? 'caller');
            $level = self::resolveLevel($designation);
            if ($level < $minLevel) {
                Response::error('Insufficient permissions', 403);
            }

            $req->user = array_merge($user, ['_level' => $level, '_jti' => $claims['jti']]);
        };
    }

    /** Convenience wrappers */
    public static function caller(): \Closure    { return self::require(10); }
    public static function manager(): \Closure   { return self::require(50); }
    public static function admin(): \Closure     { return self::require(80); }
    public static function superadmin(): \Closure { return self::require(100); }

    private static function resolveLevel(string $designation): int
    {
        foreach (self::$levelMap as $role => $level) {
            if (str_contains($designation, $role)) return $level;
        }
        return 10; // default: caller
    }
}
