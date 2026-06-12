<?php
declare(strict_types=1);

/**
 * Market-news fetcher — run every ~15 minutes (Task Scheduler). Pulls one or
 * more RSS/Atom feeds (config-driven, so there's no vendor lock-in) into
 * crm_market_news, de-duplicating on the item URL. Old rows are pruned.
 *
 * Configure feeds in crm_settings.news_feed_url (comma-separated RSS URLs).
 *
 *   php C:\crm\cron\fetch_market_news.php
 */

require_once __DIR__ . '/../config.php';

$raw = trim((string)setting('news_feed_url', ''));
if ($raw === '') { echo "no news_feed_url configured (set crm_settings.news_feed_url)\n"; exit; }
$feeds = array_filter(array_map('trim', explode(',', $raw)));

$added = 0;
foreach ($feeds as $feed) {
    $ch = curl_init($feed);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'HijaMarketBot/1.0',
        CURLOPT_CAINFO         => 'C:/crm/cacert.pem',
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if (!$body) { error_log("[news] fetch failed for {$feed}: {$err}"); continue; }

    $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
    if (!$xml) { error_log("[news] parse failed for {$feed}"); continue; }

    // RSS 2.0 (channel/item) and Atom (entry) shapes.
    $items = $xml->channel->item ?? $xml->item ?? $xml->entry ?? [];
    $source = (string)($xml->channel->title ?? $xml->title ?? parse_url($feed, PHP_URL_HOST) ?? '');

    foreach ($items as $it) {
        $title = trim((string)($it->title ?? ''));
        $link  = (string)($it->link->attributes()['href'] ?? $it->link ?? $it->guid ?? '');
        $link  = trim($link);
        if ($title === '' || $link === '') continue;

        $desc  = trim(strip_tags((string)($it->description ?? $it->summary ?? '')));
        if (strlen($desc) > 500) $desc = substr($desc, 0, 497) . '…';
        $pubRaw = (string)($it->pubDate ?? $it->published ?? $it->updated ?? '');
        $pub    = $pubRaw ? date('Y-m-d H:i:s', strtotime($pubRaw) ?: time()) : date('Y-m-d H:i:s');

        $img = '';
        if (isset($it->enclosure)) $img = (string)($it->enclosure->attributes()['url'] ?? '');
        if ($img === '') {
            $media = $it->children('media', true);
            if ($media && isset($media->content)) $img = (string)($media->content->attributes()['url'] ?? '');
        }

        $aff = dbAffect(
            "INSERT IGNORE INTO crm_market_news (title,url,source,summary,image_url,published_at,created_at)
             VALUES (?,?,?,?,?,?,NOW())",
            [$title, $link, $source, $desc ?: null, $img ?: null, $pub]
        );
        if ($aff) $added++;
    }
}

// Keep the table lean (last 200 items).
dbAffect("DELETE FROM crm_market_news WHERE id NOT IN (SELECT id FROM (SELECT id FROM crm_market_news ORDER BY COALESCE(published_at,created_at) DESC LIMIT 200) t)", []);

echo "added {$added} news items from " . count($feeds) . " feed(s)\n";
