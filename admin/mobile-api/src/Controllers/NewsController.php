<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Market intelligence reads: cached market news and the economic calendar.
 * Both are populated out-of-band by cron (cron/fetch_market_news.php and
 * cron/fetch_economic_calendar.php) from config-driven free feeds, and may also
 * be curated by admins directly in the tables. Endpoints just serve the cache.
 */
final class NewsController
{
    /** GET /v1/client/news?limit=30&category=news|analysis — latest cached headlines. */
    public static function news(Request $req): void
    {
        $limit = min(60, max(5, $req->int('limit', 30)));
        $cat   = $req->str('category');
        if ($cat !== '' && in_array($cat, ['news', 'analysis'], true)) {
            $rows = \dbRows(
                "SELECT title, url, source, summary, image_url, published_at
                 FROM crm_market_news WHERE category=? ORDER BY COALESCE(published_at, created_at) DESC LIMIT {$limit}",
                [$cat]
            );
        } else {
            $rows = \dbRows(
                "SELECT title, url, source, summary, image_url, published_at
                 FROM crm_market_news ORDER BY COALESCE(published_at, created_at) DESC LIMIT {$limit}"
            );
        }
        Response::ok(array_map(fn($r) => [
            'title'        => $r->title,
            'url'          => $r->url,
            'source'       => $r->source,
            'summary'      => $r->summary,
            'image_url'    => $r->image_url,
            'published_at' => $r->published_at,
        ], $rows));
    }

    /** GET /v1/client/calendar?days=7&impact=high — upcoming economic events. */
    public static function calendar(Request $req): void
    {
        $days   = min(30, max(1, $req->int('days', 7)));
        $impact = strtolower($req->str('impact'));
        $params = [];
        $where  = "event_time >= DATE_SUB(NOW(), INTERVAL 12 HOUR) AND event_time <= DATE_ADD(NOW(), INTERVAL ? DAY)";
        $params[] = $days;
        if (in_array($impact, ['low', 'medium', 'high'], true)) { $where .= " AND impact=?"; $params[] = $impact; }

        $rows = \dbRows(
            "SELECT event_time, country, currency, title, impact, actual, forecast, previous
             FROM crm_economic_events WHERE {$where} ORDER BY event_time ASC LIMIT 200",
            $params
        );
        Response::ok(array_map(fn($r) => [
            'event_time' => $r->event_time,
            'country'    => $r->country,
            'currency'   => $r->currency,
            'title'      => $r->title,
            'impact'     => $r->impact,
            'actual'     => $r->actual,
            'forecast'   => $r->forecast,
            'previous'   => $r->previous,
        ], $rows));
    }
}
