<?php
declare(strict_types=1);

namespace Api;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Idempotency for money-moving POSTs. The client sends a unique `Idempotency-Key`
 * header per submit; a double-tap (same key) never performs the action twice.
 *
 * Flow:
 *   Idempotency::begin($req, 'deposit');   // replays stored response, or reserves the key
 *   ... perform the action, build $payload ...
 *   Idempotency::finish($key, 200, $payload);  // persists the result for replays
 *   Response::json($payload, 200);
 *
 * If no key is supplied, begin() returns null and the action proceeds unguarded
 * (so older clients still work), but apps SHOULD always send a key.
 */
final class Idempotency
{
    /** Reserve the key. Replays the stored response on duplicate; returns the key or null. */
    public static function begin(Request $req, string $endpoint): ?string
    {
        $key = $req->header('Idempotency-Key');
        if (!$key) return null;
        if (strlen($key) > 80) $key = substr($key, 0, 80);

        try {
            \dbAffect(
                "INSERT INTO crm_mobile_idempotency (idem_key,user_type,user_id,endpoint,created_at)
                 VALUES (?,?,?,?,NOW())",
                [$key, $req->role(), $req->userId(), $endpoint]
            );
            return $key; // fresh key reserved — proceed
        } catch (\PDOException $e) {
            // Duplicate key → this is a retry. Replay the stored result if ready.
            $prev = \dbRow("SELECT status_code, response_json FROM crm_mobile_idempotency WHERE idem_key=?", [$key]);
            if ($prev && $prev->response_json !== null) {
                Response::json(json_decode($prev->response_json, true), (int)$prev->status_code);
            }
            // First request still in flight (no result yet)
            Response::error('A request with this key is already being processed', 409);
        }
    }

    /** Persist the final response so later retries with the same key replay it. */
    public static function finish(?string $key, int $status, array $payload): void
    {
        if (!$key) return;
        try {
            \dbAffect(
                "UPDATE crm_mobile_idempotency SET status_code=?, response_json=? WHERE idem_key=?",
                [$status, json_encode($payload), $key]
            );
        } catch (\Throwable $e) { /* non-fatal */ }
    }
}
