<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\{DB, Request, Response};

/**
 * DB-backed rate limiter — no Redis required for MVP.
 * Uses the `rate_limits` table (see schema.sql: CREATE TABLE rate_limits).
 * Upgrade path: swap DB::* calls with Redis INCR/EXPIRE for 1M+ req/s scale.
 */
final class RateLimiter
{
    public static function login(): \Closure
    {
        $cfg = require dirname(__DIR__, 2) . '/config/config.php';
        return self::limit('login', $cfg['rate_limit']['login']['max'], $cfg['rate_limit']['login']['window']);
    }

    public static function api(): \Closure
    {
        $cfg = require dirname(__DIR__, 2) . '/config/config.php';
        return self::limit('api', $cfg['rate_limit']['api']['max'], $cfg['rate_limit']['api']['window']);
    }

    private static function limit(string $action, int $max, int $windowSeconds): \Closure
    {
        return function (Request $req) use ($action, $max, $windowSeconds): void {
            $keyHash = hash('sha256', $req->ip() . '|' . $action);
            $now     = date('Y-m-d H:i:s');
            $cutoff  = date('Y-m-d H:i:s', time() - $windowSeconds);

            // Attempt upsert: if row exists and is within window, increment
            DB::execute(
                "INSERT INTO rate_limits (key_hash, action, request_count, window_start)
                 VALUES (?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE
                   request_count = IF(window_start < ?, 1, request_count + 1),
                   window_start  = IF(window_start < ?, ?, window_start)",
                [$keyHash, $action, $now, $cutoff, $cutoff, $now]
            );

            $row = DB::fetchOne(
                "SELECT request_count FROM rate_limits WHERE key_hash = ? AND action = ?",
                [$keyHash, $action]
            );

            if ($row && (int) $row['request_count'] > $max) {
                http_response_code(429);
                header('Retry-After: ' . $windowSeconds);
                echo json_encode([
                    'success' => false,
                    'message' => 'Too many requests. Please slow down.',
                ]);
                exit;
            }
        };
    }
}
