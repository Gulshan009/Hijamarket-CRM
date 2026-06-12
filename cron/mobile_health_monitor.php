<?php
/**
 * Mobile API health monitor — run on a schedule (Windows Task Scheduler every
 * 2–5 min) to alert admins when the API, DB, or MT5 bridge degrades.
 *
 *   php C:\crm\cron\mobile_health_monitor.php
 *
 * Alerts are de-duped: one email/Telegram per incident, and a recovery notice
 * when it comes back. State is kept in logs/mobile_health_state.json.
 */
require_once __DIR__ . '/../config.php';

$base  = (defined('MT5_API_URL') ? '' : ''); // mobile API is local; hit it via loopback
$url   = 'http://127.0.0.1/mobile-api/v1/health';
// If the site isn't reachable on plain http loopback, fall back to checking pieces directly.

function http_get_json(string $url, int $timeout = 8): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_HEADER => false]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'json' => $r ? (json_decode($r, true) ?: []) : []];
}

// ── Probe ─────────────────────────────────────────────────────────────────────
$problems = [];

// DB
try { dbRow('SELECT 1 ok'); } catch (\Throwable $e) { $problems[] = 'Database unreachable: ' . $e->getMessage(); }

// MT5 bridge
$mt5 = apiGet('/api/health');
if (!empty($mt5['error'])) $problems[] = 'MT5 bridge unreachable: ' . $mt5['error'];

// API endpoint (best-effort; loopback host header may vary)
$h = http_get_json($url);
if ($h['code'] !== 200 && $h['code'] !== 0) $problems[] = "Mobile API /health returned HTTP {$h['code']}";

// ── De-dupe + alert ─────────────────────────────────────────────────────────────
$stateFile = __DIR__ . '/../logs/mobile_health_state.json';
$prev = is_file($stateFile) ? (json_decode(@file_get_contents($stateFile), true) ?: []) : [];
$wasDown = !empty($prev['down']);
$isDown  = !empty($problems);

function alertAdmins(string $subject, string $body): void {
    $admins = dbRows("SELECT email, telegram_chat_id FROM crm_admins WHERE email IS NOT NULL AND email<>''");
    foreach ($admins as $a) {
        try { sendEmail($a->email, $subject, '<pre>' . e($body) . '</pre>'); } catch (\Throwable $e) {}
    }
    // Telegram (if a bot token is configured)
    $tok = $_ENV['TELEGRAM_BOT_TOKEN'] ?? getenv('TELEGRAM_BOT_TOKEN') ?: '';
    if ($tok) {
        foreach ($admins as $a) {
            if (empty($a->telegram_chat_id)) continue;
            @file_get_contents("https://api.telegram.org/bot{$tok}/sendMessage?chat_id={$a->telegram_chat_id}&text=" . urlencode($subject . "\n" . $body));
        }
    }
}

if ($isDown && !$wasDown) {
    alertAdmins('🔴 HijaMarket Mobile API DEGRADED', "Detected at " . date('c') . ":\n- " . implode("\n- ", $problems));
} elseif (!$isDown && $wasDown) {
    alertAdmins('🟢 HijaMarket Mobile API RECOVERED', 'All checks passing again at ' . date('c'));
}

@file_put_contents($stateFile, json_encode(['down' => $isDown, 'problems' => $problems, 'at' => date('c')]));
echo ($isDown ? "DOWN: " . implode('; ', $problems) : "OK") . "\n";
