<?php
declare(strict_types=1);

namespace Api;

/**
 * Expo push delivery. Stores device tokens in crm_push_tokens and sends via the
 * Expo Push API (https://docs.expo.dev/push-notifications/sending-notifications/).
 * Best-effort: failures are logged, never thrown into a request flow.
 */
final class Push
{
    private const EXPO_ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    /** Register / refresh a device token for an owner. */
    public static function register(string $userType, int $userId, string $token, ?string $platform): void
    {
        // Same token may move between accounts (shared device) — rebind it.
        \dbAffect(
            "INSERT INTO crm_push_tokens (user_type,user_id,token,platform,created_at,updated_at)
             VALUES (?,?,?,?,NOW(),NOW())
             ON DUPLICATE KEY UPDATE user_type=VALUES(user_type), user_id=VALUES(user_id),
                                     platform=VALUES(platform), updated_at=NOW()",
            [$userType, $userId, $token, $platform]
        );
    }

    public static function unregister(string $token): void
    {
        \dbAffect("DELETE FROM crm_push_tokens WHERE token=?", [$token]);
    }

    /**
     * Send a notification to every device registered to an owner.
     * @param array<string,mixed> $data optional data payload (e.g. deep-link target)
     */
    public static function send(string $userType, int $userId, string $title, string $body, array $data = []): void
    {
        $tokens = \dbRows("SELECT token FROM crm_push_tokens WHERE user_type=? AND user_id=?", [$userType, $userId]);
        if (!$tokens) return;

        $messages = [];
        foreach ($tokens as $t) {
            if (!str_starts_with($t->token, 'ExponentPushToken') && !str_starts_with($t->token, 'ExpoPushToken')) continue;
            $msg = [
                'to'    => $t->token,
                'title' => $title,
                'body'  => $body,
                'sound' => 'default',
                'channelId' => 'default',
            ];
            // Expo requires `data` to be an object; omit it when empty so an empty
            // PHP array doesn't serialize to [] and trip Expo's validator.
            if (!empty($data)) $msg['data'] = $data;
            $messages[] = $msg;
        }
        if (!$messages) return;

        self::post($messages);
    }

    /** @param array<int,array<string,mixed>> $messages */
    private static function post(array $messages): void
    {
        try {
            $ch = curl_init(self::EXPO_ENDPOINT);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode(array_values($messages)),
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_ENCODING       => '', // let curl negotiate + auto-decompress gzip
                CURLOPT_TIMEOUT        => 8,
            ];
            // This PHP build ships no CA bundle; pin the one we vendored at repo root
            // (outside the web root) so TLS to exp.host verifies properly.
            $ca = __DIR__ . '/../../../cacert.pem';
            if (is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
            curl_setopt_array($ch, $opts);
            $res  = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            // Expo replies with per-message receipts; prune tokens it reports dead.
            $decoded = json_decode((string)$res, true);
            foreach (($decoded['data'] ?? []) as $i => $receipt) {
                if (($receipt['status'] ?? '') === 'error'
                    && ($receipt['details']['error'] ?? '') === 'DeviceNotRegistered') {
                    $dead = $messages[$i]['to'] ?? null;
                    if ($dead) self::unregister($dead);
                }
            }
            if ($code >= 400) error_log('[push] Expo HTTP ' . $code . ' ' . substr((string)$res, 0, 300));
        } catch (\Throwable $e) {
            error_log('[push] send failed: ' . $e->getMessage());
        }
    }
}
