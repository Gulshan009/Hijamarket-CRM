<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\RateLimit;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Per-client market personalisation: an editable watchlist of symbols and
 * price alerts. Alerts are checked out-of-band by cron/price_alert_check.php,
 * which pushes a notification when a level is crossed and flips the alert to
 * 'triggered'.
 */
final class MarketController
{
    private const DEFAULT_WATCH = ['EURUSD', 'GBPUSD', 'USDJPY', 'XAUUSD', 'BTCUSD'];

    private static function listName(Request $req): string
    {
        $n = trim($req->str('list')) ?: 'Default';
        return substr($n, 0, 60);
    }

    /** GET /v1/client/watchlists — the client's list names (with counts). */
    public static function watchlists(Request $req): void
    {
        $cid  = $req->userId();
        $rows = \dbRows("SELECT list_name, COUNT(*) AS n FROM crm_watchlist WHERE client_id=? GROUP BY list_name ORDER BY list_name", [$cid]);
        if (!$rows) {
            $i = 0;
            foreach (self::DEFAULT_WATCH as $s) {
                \dbAffect("INSERT IGNORE INTO crm_watchlist (client_id,list_name,symbol,sort_order,created_at) VALUES (?,'Default',?,?,NOW())", [$cid, $s, $i++]);
            }
            $rows = \dbRows("SELECT list_name, COUNT(*) AS n FROM crm_watchlist WHERE client_id=? GROUP BY list_name ORDER BY list_name", [$cid]);
        }
        Response::ok(array_map(fn($r) => ['name' => $r->list_name, 'count' => (int)$r->n], $rows));
    }

    /** POST /v1/client/watchlists { name } — create an empty named list (placeholder seed). */
    public static function createList(Request $req): void
    {
        $cid  = $req->userId();
        $name = substr(trim($req->str('name')), 0, 60);
        if ($name === '') Response::error('Enter a list name', 422);
        if ((int)(\dbRow("SELECT COUNT(DISTINCT list_name) n FROM crm_watchlist WHERE client_id=?", [$cid])->n ?? 0) >= 10) {
            Response::error('You can have at most 10 watchlists', 422);
        }
        // A list exists once it has at least one symbol; seed with a common default.
        \dbAffect("INSERT IGNORE INTO crm_watchlist (client_id,list_name,symbol,sort_order,created_at) VALUES (?,?,?,0,NOW())", [$cid, $name, 'EURUSD']);
        Response::created(['name' => $name], 'Watchlist created');
    }

    /** DELETE /v1/client/watchlists/{name} — delete an entire list (not the Default). */
    public static function deleteList(Request $req): void
    {
        $cid  = $req->userId();
        $name = substr(trim($req->param('name')), 0, 60);
        if ($name === 'Default') Response::error('The default watchlist cannot be deleted', 422);
        \dbAffect("DELETE FROM crm_watchlist WHERE client_id=? AND list_name=?", [$cid, $name]);
        Response::ok(null, null, 'Watchlist deleted');
    }

    /** GET /v1/client/watchlist?list=Default — symbols in one list (seeded on first use). */
    public static function watchlist(Request $req): void
    {
        $cid  = $req->userId();
        $list = self::listName($req);
        $rows = \dbRows("SELECT symbol FROM crm_watchlist WHERE client_id=? AND list_name=? ORDER BY sort_order, id", [$cid, $list]);
        if (!$rows && $list === 'Default') {
            $i = 0;
            foreach (self::DEFAULT_WATCH as $s) {
                \dbAffect("INSERT IGNORE INTO crm_watchlist (client_id,list_name,symbol,sort_order,created_at) VALUES (?,'Default',?,?,NOW())", [$cid, $s, $i++]);
            }
            $rows = \dbRows("SELECT symbol FROM crm_watchlist WHERE client_id=? AND list_name='Default' ORDER BY sort_order, id", [$cid]);
        }
        Response::ok(['list' => $list, 'symbols' => array_map(fn($r) => $r->symbol, $rows)]);
    }

    /** POST /v1/client/watchlist  { symbol, list? } */
    public static function addWatch(Request $req): void
    {
        $cid    = $req->userId();
        $list   = self::listName($req);
        $symbol = strtoupper(trim($req->str('symbol')));
        if ($symbol === '' || strlen($symbol) > 32) Response::error('Enter a valid symbol', 422);

        $count = (int)(\dbRow("SELECT COUNT(*) AS n FROM crm_watchlist WHERE client_id=? AND list_name=?", [$cid, $list])->n ?? 0);
        if ($count >= 50) Response::error('This watchlist is full (max 50 symbols)', 422);

        \dbAffect("INSERT IGNORE INTO crm_watchlist (client_id,list_name,symbol,sort_order,created_at) VALUES (?,?,?,?,NOW())", [$cid, $list, $symbol, $count]);
        Response::created(['symbol' => $symbol, 'list' => $list], 'Added to watchlist');
    }

    /** DELETE /v1/client/watchlist/{symbol}?list=Default */
    public static function removeWatch(Request $req): void
    {
        $cid    = $req->userId();
        $list   = self::listName($req);
        $symbol = strtoupper(trim($req->param('symbol')));
        \dbAffect("DELETE FROM crm_watchlist WHERE client_id=? AND list_name=? AND symbol=?", [$cid, $list, $symbol]);
        Response::ok(null, null, 'Removed from watchlist');
    }

    /** GET /v1/client/alerts — price alerts for this client (newest active first) */
    public static function alerts(Request $req): void
    {
        $rows = \dbRows(
            "SELECT id, symbol, condition_type, price, is_active, is_fired, note, created_at, fired_at
             FROM crm_price_alerts WHERE client_id=? ORDER BY (is_active=1 AND is_fired=0) DESC, id DESC LIMIT 100",
            [$req->userId()]
        );
        $out = array_map(function ($r) {
            return [
                'id'         => (int)$r->id,
                'symbol'     => $r->symbol,
                'condition'  => $r->condition_type,
                'price'      => (float)$r->price,
                'status'     => $r->is_fired ? 'triggered' : ($r->is_active ? 'active' : 'cancelled'),
                'note'       => $r->note,
                'created_at' => $r->created_at,
                'fired_at'   => $r->fired_at,
            ];
        }, $rows);
        Response::ok($out);
    }

    /** POST /v1/client/alerts  { symbol, condition: above|below, price, note? } */
    public static function createAlert(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'alert', 20, 60);
        $cid    = $req->userId();
        $symbol = strtoupper(trim($req->str('symbol')));
        $cond   = $req->str('condition') === 'below' ? 'below' : 'above';
        $price  = (float)$req->input('price', 0);
        if ($symbol === '') Response::error('Choose a symbol', 422);
        if ($price <= 0)    Response::error('Enter a target price greater than zero', 422);

        $active = (int)(\dbRow("SELECT COUNT(*) AS n FROM crm_price_alerts WHERE client_id=? AND is_active=1 AND is_fired=0", [$cid])->n ?? 0);
        if ($active >= 50) Response::error('You already have the maximum of 50 active alerts', 422);

        \dbAffect(
            "INSERT INTO crm_price_alerts (client_id,symbol,condition_type,price,is_active,is_fired,note,created_at)
             VALUES (?,?,?,?,1,0,?,NOW())",
            [$cid, $symbol, $cond, $price, $req->str('note') ?: null]
        );
        global $crm_db;
        Response::created(['id' => (int)$crm_db->lastInsertId()], 'Price alert created');
    }

    /** DELETE /v1/client/alerts/{id} — cancel an active alert */
    public static function deleteAlert(Request $req): void
    {
        $id = (int)$req->param('id');
        \dbAffect("UPDATE crm_price_alerts SET is_active=0 WHERE id=? AND client_id=? AND is_active=1 AND is_fired=0", [$id, $req->userId()]);
        Response::ok(null, null, 'Alert cancelled');
    }
}
