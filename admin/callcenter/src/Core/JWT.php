<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal, dependency-free JWT (HS256).
 * Constant-time signature comparison prevents timing attacks.
 */
final class JWT
{
    private string $secret;
    private int    $ttl;

    public function __construct(string $secret, int $ttl = 28800)
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('JWT secret must be at least 32 characters');
        }
        $this->secret = $secret;
        $this->ttl    = $ttl;
    }

    /** Issue a signed JWT containing $payload claims. */
    public function encode(array $payload): string
    {
        $now = time();
        $payload = array_merge($payload, [
            'iat' => $now,
            'exp' => $now + $this->ttl,
            'jti' => bin2hex(random_bytes(16)),
        ]);

        $header  = $this->b64url(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
        $body    = $this->b64url(json_encode($payload));
        $sig     = $this->sign("$header.$body");

        return "$header.$body.$sig";
    }

    /**
     * Validate token and return claims.
     * Throws \RuntimeException on any failure — callers must catch.
     */
    public function decode(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Malformed token');
        }

        [$header, $body, $sig] = $parts;

        if (!hash_equals($this->sign("$header.$body"), $sig)) {
            throw new \RuntimeException('Invalid signature');
        }

        $claims = json_decode($this->b64urlDecode($body), true);
        if (!is_array($claims)) {
            throw new \RuntimeException('Invalid payload');
        }

        if (($claims['exp'] ?? 0) < time()) {
            throw new \RuntimeException('Token expired');
        }

        return $claims;
    }

    /** Extract claims WITHOUT verifying (for debugging / non-auth reads). */
    public function peek(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        $claims = json_decode($this->b64urlDecode($parts[1]), true);
        return is_array($claims) ? $claims : null;
    }

    private function sign(string $data): string
    {
        return $this->b64url(hash_hmac('sha256', $data, $this->secret, true));
    }

    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
