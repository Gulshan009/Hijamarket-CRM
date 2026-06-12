<?php
declare(strict_types=1);

/**
 * Price-alert checker — run on a short interval (Task Scheduler, e.g. every
 * minute). Loads active alerts, fetches current quotes from the MT5 bridge in
 * one batch, and for any alert whose level has been crossed: flips it to
 * 'triggered', records a notification, and pushes to the client's devices.
 *
 *   php C:\crm\cron\price_alert_check.php
 */

require_once __DIR__ . '/../config.php';

// Load the mobile-API Push helper (namespaced \Api\Push).
require_once __DIR__ . '/../admin/mobile-api/src/Push.php';

$alerts = dbRows("SELECT id, client_id, symbol, condition_type AS cond, price FROM crm_price_alerts WHERE is_active=1 AND is_fired=0 LIMIT 2000");
if (!$alerts) { echo "no active alerts\n"; exit; }

// Batch-fetch quotes for the distinct symbols.
$symbols = array_values(array_unique(array_map(fn($a) => strtoupper($a->symbol), $alerts)));
$res     = apiPost('/api/symbol/ticks', $symbols);
$quotes  = [];
foreach (($res['ticks'] ?? []) as $t) {
    $sym = strtoupper($t['symbol'] ?? $t['Symbol'] ?? '');
    if ($sym === '') continue;
    $bid = (float)($t['bid'] ?? $t['Bid'] ?? 0);
    $ask = (float)($t['ask'] ?? $t['Ask'] ?? 0);
    $last = (float)($t['last'] ?? $t['Last'] ?? 0);
    $quotes[$sym] = $last > 0 ? $last : ($bid > 0 ? $bid : $ask);
}

$fired = 0;
foreach ($alerts as $a) {
    $px = $quotes[strtoupper($a->symbol)] ?? 0;
    if ($px <= 0) continue;
    $target = (float)$a->price;
    $hit = ($a->cond === 'above') ? ($px >= $target) : ($px <= $target);
    if (!$hit) continue;

    // Atomic claim so two overlapping runs can't fire the same alert twice.
    $claimed = dbAffect(
        "UPDATE crm_price_alerts SET is_fired=1, fired_at=NOW() WHERE id=? AND is_active=1 AND is_fired=0",
        [$a->id]
    );
    if (!$claimed) continue;

    $arrow = $a->cond === 'above' ? '↑' : '↓';
    $title = "Price alert: {$a->symbol}";
    $body  = sprintf('%s %s %s (now %s)', $a->symbol, $arrow, rtrim(rtrim(number_format($target, 5, '.', ''), '0'), '.'), rtrim(rtrim(number_format($px, 5, '.', ''), '0'), '.'));

    dbAffect(
        "INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
         VALUES ('client',?,?,?, '/markets', NOW())",
        [$a->client_id, $title, $body]
    );

    try { \Api\Push::send('client', (int)$a->client_id, $title, $body, ['type' => 'price_alert', 'symbol' => $a->symbol]); }
    catch (\Throwable $e) { error_log('[price_alert] push failed: ' . $e->getMessage()); }

    $fired++;
}

echo "checked " . count($alerts) . " alerts, fired {$fired}\n";
