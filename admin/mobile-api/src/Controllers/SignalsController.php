<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Trade ideas + technical sentiment.
 *  - signals(): admin-curated trade ideas from crm_trading_signals.
 *  - sentiment(): a momentum-based technical bias per symbol, derived from the
 *    bridge's recent bars (last close vs its SMA). Labelled "technical bias"
 *    rather than crowd positioning, since it's computed from price, not flow.
 */
final class SignalsController
{
    /** GET /v1/client/signals?status=active */
    public static function signals(Request $req): void
    {
        $status = in_array($req->str('status', 'active'), ['active', 'closed', 'cancelled'], true) ? $req->str('status', 'active') : 'active';
        $rows = \dbRows(
            "SELECT id, symbol, direction, entry, stop_loss, take_profit, timeframe, rationale, status, result, created_at
             FROM crm_trading_signals WHERE status=? ORDER BY id DESC LIMIT 60",
            [$status]
        );
        Response::ok(array_map(fn($r) => [
            'id'          => (int)$r->id,
            'symbol'      => $r->symbol,
            'direction'   => $r->direction,
            'entry'       => $r->entry !== null ? (float)$r->entry : null,
            'stop_loss'   => $r->stop_loss !== null ? (float)$r->stop_loss : null,
            'take_profit' => $r->take_profit !== null ? (float)$r->take_profit : null,
            'timeframe'   => $r->timeframe,
            'rationale'   => $r->rationale,
            'status'      => $r->status,
            'result'      => $r->result,
            'created_at'  => $r->created_at,
        ], $rows));
    }

    /** GET /v1/client/sentiment?symbols=EURUSD,XAUUSD — technical bias per symbol. */
    public static function sentiment(Request $req): void
    {
        $raw = $req->str('symbols');
        $symbols = array_slice(array_filter(array_map(fn($s) => strtoupper(trim($s)), explode(',', $raw))), 0, 12);
        if (!$symbols) Response::ok([]);

        $out = [];
        foreach ($symbols as $sym) {
            $res  = \apiGet('/api/chart/' . rawurlencode($sym) . '/last?count=50&days=10');
            $bars = $res['bars'] ?? [];
            if (count($bars) < 10) { $out[] = ['symbol' => $sym, 'bias' => 'neutral', 'score' => 0, 'long_pct' => 50]; continue; }

            $closes = array_map(fn($b) => (float)($b['close'] ?? $b['Close'] ?? 0), $bars);
            $n      = count($closes);
            $period = min(20, $n);
            $sma    = array_sum(array_slice($closes, -$period)) / $period;
            $last   = end($closes);
            $score  = $sma > 0 ? round((($last - $sma) / $sma) * 100, 2) : 0; // % above/below SMA
            $bias   = $score > 0.05 ? 'bullish' : ($score < -0.05 ? 'bearish' : 'neutral');
            // Map score (~±2%) to a 0..100 long/short split for a simple bar.
            $longPct = (int)max(5, min(95, round(50 + $score * 20)));
            $out[] = ['symbol' => $sym, 'bias' => $bias, 'score' => $score, 'long_pct' => $longPct];
        }
        Response::ok($out);
    }
}
