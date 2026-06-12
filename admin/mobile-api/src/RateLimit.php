<?php
declare(strict_types=1);

namespace Api;

use Api\Core\Response;

/**
 * Lightweight per-actor rate limiting for write endpoints, built on the CRM's
 * existing throttle helpers (isRateLimited/recordLoginFail keyed counters).
 * Each call counts as one "hit" in the window; over the cap → 429.
 */
final class RateLimit
{
    /** @return void  (emits 429 and exits when the cap is exceeded) */
    public static function hit(string $bucket, int $max, int $windowSecs): void
    {
        $key = 'mapi:' . $bucket;
        if (\isRateLimited($key, $max, $windowSecs)) {
            header('Retry-After: ' . $windowSecs);
            Response::error('Too many requests. Please slow down and try again shortly.', 429);
        }
        \recordLoginFail($key, $windowSecs);
    }

    /** Convenience: throttle a write action per authenticated user. */
    public static function write(string $role, int $userId, string $action, int $max = 15, int $windowSecs = 60): void
    {
        self::hit("{$action}:{$role}:{$userId}", $max, $windowSecs);
    }
}
