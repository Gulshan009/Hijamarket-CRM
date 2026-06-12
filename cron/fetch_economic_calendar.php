<?php
declare(strict_types=1);

/**
 * Economic-calendar fetcher — run hourly (Task Scheduler). Pulls a config-driven
 * JSON feed (crm_settings.calendar_feed_url) of upcoming events into
 * crm_economic_events, de-duplicating on a stable ext_key. If no feed is
 * configured the table is simply admin-curated (the app still works).
 *
 * The mapper is tolerant of common field names (title/event, date/time,
 * impact/importance, actual/forecast/previous, country/currency).
 *
 *   php C:\crm\cron\fetch_economic_calendar.php
 */

require_once __DIR__ . '/../config.php';

$url = trim((string)setting('calendar_feed_url', ''));
if ($url === '') { echo "no calendar_feed_url configured — using admin-curated events only\n"; exit; }

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_USERAGENT      => 'HijaMarketBot/1.0',
    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    CURLOPT_CAINFO         => 'C:/crm/cacert.pem',
]);
$body = curl_exec($ch);
$err  = curl_error($ch);
curl_close($ch);
if (!$body) { error_log("[calendar] fetch failed: {$err}"); echo "fetch failed\n"; exit; }

$data = json_decode($body, true);
if (!is_array($data)) { echo "feed was not JSON\n"; exit; }
// Some feeds wrap the list (e.g. {result:[...]} or {events:[...]}).
$list = $data;
foreach (['result', 'events', 'data', 'items'] as $k) {
    if (isset($data[$k]) && is_array($data[$k])) { $list = $data[$k]; break; }
}

$pick = function (array $row, array $keys, $default = null) {
    foreach ($keys as $k) {
        foreach ([$k, ucfirst($k), strtoupper($k)] as $variant) {
            if (isset($row[$variant]) && $row[$variant] !== '') return $row[$variant];
        }
    }
    return $default;
};
$normImpact = function ($v): string {
    $v = strtolower((string)$v);
    if (str_contains($v, '3') || str_contains($v, 'high')) return 'high';
    if (str_contains($v, '2') || str_contains($v, 'med'))  return 'medium';
    return 'low';
};

$added = 0;
foreach ($list as $row) {
    if (!is_array($row)) continue;
    $title = (string)$pick($row, ['title', 'event', 'name', 'indicator']);
    if ($title === '') continue;
    $when  = (string)$pick($row, ['date', 'time', 'datetime', 'event_time', 'timestamp']);
    $ts    = is_numeric($when) ? (int)$when : (strtotime($when) ?: 0);
    if (!$ts) continue;

    $country  = (string)$pick($row, ['country', 'zone', 'region'], '');
    $currency = (string)$pick($row, ['currency', 'ccy'], '');
    $impact   = $normImpact($pick($row, ['impact', 'importance', 'volatility'], 'low'));
    $actual   = (string)$pick($row, ['actual'], '');
    $forecast = (string)$pick($row, ['forecast', 'estimate', 'consensus'], '');
    $previous = (string)$pick($row, ['previous', 'prior'], '');
    $extKey   = (string)$pick($row, ['id', 'event_id', 'key'], md5($title . $ts . $currency));

    $aff = dbAffect(
        "INSERT INTO crm_economic_events (event_time,country,currency,title,impact,actual,forecast,previous,ext_key,created_at)
         VALUES (?,?,?,?,?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE actual=VALUES(actual), forecast=VALUES(forecast), previous=VALUES(previous), impact=VALUES(impact), event_time=VALUES(event_time)",
        [date('Y-m-d H:i:s', $ts), $country ?: null, $currency ?: null, $title, $impact,
         $actual ?: null, $forecast ?: null, $previous ?: null, $extKey]
    );
    if ($aff) $added++;
}

// Drop events older than 2 days to keep the table current.
dbAffect("DELETE FROM crm_economic_events WHERE event_time < DATE_SUB(NOW(), INTERVAL 2 DAY)", []);

echo "upserted {$added} calendar events\n";
