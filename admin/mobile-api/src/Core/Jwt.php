<?php
declare(strict_types=1);

namespace Api\Core;

/**
 * Minimal, dependency-free HS256 JWT (sign + verify).
 * Tokens carry: sub (id), role (client|ib|admin), typ (access|refresh), iat, exp.
 */
final class Jwt
{
    private static function secret(): string
    {
        $s = $_ENV['MOBILE_JWT_SECRET'] ?? getenv('MOBILE_JWT_SECRET') ?: '';
        if ($s === '' || $s === false || strlen((string)$s) < 16) {
            // Fail closed: a missing/weak secret means forgeable tokens. Only allow
            // a throwaway secret in an explicit development environment.
            if (($_ENV['APP_ENV'] ?? getenv('APP_ENV')) === 'development') {
                return 'dev-only-insecure-secret-0123456789';
            }
            error_log('[mobile-api] FATAL: MOBILE_JWT_SECRET missing or too short');
            throw new \RuntimeException('Authentication is not configured on the server');
        }
        return (string)$s;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64d(string $txt): string
    {
        return base64_decode(strtr($txt, '-_', '+/')) ?: '';
    }

    /** @param array<string,mixed> $claims */
    public static function issue(array $claims, int $ttlSeconds): string
    {
        $now = time();
        $payload = $claims + ['iat' => $now, 'exp' => $now + $ttlSeconds];
        $header  = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body    = self::b64(json_encode($payload));
        $sig     = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));
        return "$header.$body.$sig";
    }

    /**
     * Verify signature + expiry. Returns claims array on success, null on failure.
     * @return array<string,mixed>|null
     */
    public static function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        [$header, $body, $sig] = $parts;

        $expected = self::b64(hash_hmac('sha256', "$header.$body", self::secret(), true));
        if (!hash_equals($expected, $sig)) return null;

        $claims = json_decode(self::b64d($body), true);
        if (!is_array($claims)) return null;
        if (($claims['exp'] ?? 0) < time()) return null;

        return $claims;
    }
}
