<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\RateLimit;
use Api\Idempotency;
use Api\Core\Request;
use Api\Core\Response;

/**
 * In-app trade terminal — places/closes/modifies orders on the MT5WebAPI bridge.
 *
 * Mirrors the bridge's TradeController (buy/sell, limits/stops, close, partial
 * close, SL/TP modify, cancel pending) but client-scoped: every endpoint first
 * verifies the {login} belongs to the authenticated client. Writes are rate
 * limited; order placement is idempotent so a double-tap can't open two trades.
 *
 * Note: the bridge's market/pending order endpoints take no SL/TP, so when the
 * ticket supplies them we place the order first, then best-effort apply SL/TP to
 * the freshly-opened position (matched by symbol, newest ticket). The response
 * reports slTpApplied so the UI can surface a "set it manually" hint if needed.
 */
final class TradeController
{
    private static function ownLogin(Request $req): int
    {
        $login = (int)$req->param('login');
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$req->userId(), $login])) {
            Response::forbidden('That account is not yours');
        }
        return $login;
    }

    /** GET /v1/client/accounts/{login}/positions — open positions + account snapshot + P&L totals */
    public static function positions(Request $req): void
    {
        $login   = self::ownLogin($req);
        $profile = \apiGet("/api/account/{$login}/profile");
        if (!empty($profile['error'])) Response::error('Could not load positions from the trading server', 502);

        $positions = $profile['openPositions'] ?? [];
        $profit = 0.0; $swap = 0.0;
        foreach ($positions as $p) { $profit += (float)($p['profit'] ?? 0); $swap += (float)($p['swap'] ?? 0); }

        Response::ok([
            'account'   => $profile['account'] ?? null,
            'positions' => $positions,
            'totals'    => [
                'open'      => count($positions),
                'profit'    => round($profit, 2),
                'swap'      => round($swap, 2),
                'net'       => round($profit + $swap, 2),
            ],
        ]);
    }

    /** GET /v1/client/accounts/{login}/orders — pending (limit/stop) orders */
    public static function orders(Request $req): void
    {
        $login = self::ownLogin($req);
        $res   = \apiGet("/api/trade/orders/{$login}");
        if (!empty($res['error'])) Response::error('Could not load pending orders', 502);
        Response::ok(['orders' => $res['orders'] ?? []]);
    }

    /**
     * POST /v1/client/accounts/{login}/orders
     * { symbol, volume, side: buy|sell, kind: market|limit|stop, price?, sl?, tp? }
     */
    public static function placeOrder(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'trade', 30, 60);
        $login  = self::ownLogin($req);

        $symbol = strtoupper(trim($req->str('symbol')));
        $volume = (float)$req->input('volume', 0);
        $side   = $req->str('side') === 'sell' ? 'sell' : 'buy';
        $kind   = in_array($req->str('kind', 'market'), ['market', 'limit', 'stop'], true) ? $req->str('kind', 'market') : 'market';
        $price  = (float)$req->input('price', 0);
        $sl     = (float)$req->input('sl', 0);
        $tp     = (float)$req->input('tp', 0);

        if ($symbol === '')                 Response::error('Choose a symbol', 422);
        if ($volume < 0.01 || $volume > 500) Response::error('Volume must be between 0.01 and 500 lots', 422);
        if ($kind !== 'market' && $price <= 0) Response::error('Enter a trigger price for a pending order', 422);

        // Map (side, kind) → bridge endpoint + OrderType string.
        if ($kind === 'market') {
            $path = $side === 'buy' ? '/api/trade/buy' : '/api/trade/sell';
            $body = ['login' => $login, 'symbol' => $symbol, 'volume' => $volume];
        } else {
            $orderType = strtoupper("OP_{$side}_{$kind}"); // OP_BUY_LIMIT, OP_SELL_STOP, ...
            $path = '/api/trade/order';
            $body = ['login' => $login, 'symbol' => $symbol, 'volume' => $volume, 'price' => $price, 'orderType' => $orderType];
        }

        $idem = Idempotency::begin($req, 'trade');
        $res  = \apiPost($path, $body);
        if (empty($res['success'])) {
            $payload = ['success' => false, 'message' => $res['error'] ?? $res['message'] ?? 'The trading server rejected the order'];
            Idempotency::finish($idem, 502, $payload);
            Response::json($payload, 502);
        }

        // Best-effort SL/TP on a freshly-opened market position.
        $slTpApplied = false;
        if ($kind === 'market' && ($sl > 0 || $tp > 0)) {
            $ticket = self::newestPositionTicket($login, $symbol);
            if ($ticket > 0) {
                $mod = \apiPost('/api/trade/modify/sltp', [
                    'login' => $login, 'ticket' => $ticket, 'symbol' => $symbol, 'sl' => $sl, 'tp' => $tp,
                ]);
                $slTpApplied = !empty($mod['success']);
            }
        }

        $payload = [
            'success' => true,
            'data'    => [
                'dealId'      => $res['dealId'] ?? null,
                'symbol'      => $symbol,
                'side'        => $side,
                'kind'        => $kind,
                'volume'      => $volume,
                'slTpApplied' => $slTpApplied,
            ],
            'message' => $kind === 'market' ? 'Order executed' : 'Pending order placed',
        ];
        Idempotency::finish($idem, 200, $payload);
        Response::json($payload, 200);
    }

    /** POST /v1/client/accounts/{login}/positions/{ticket}/close  { volume? } — full or partial close */
    public static function closePosition(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'trade', 30, 60);
        $login  = self::ownLogin($req);
        $ticket = (int)$req->param('ticket');
        if ($ticket <= 0) Response::error('Invalid position ticket', 422);

        $volume = (float)$req->input('volume', 0);
        if ($volume > 0) {
            $res = \apiPost('/api/trade/partial-close', ['login' => $login, 'ticket' => $ticket, 'volume' => $volume]);
        } else {
            $res = \apiPost('/api/trade/close', ['login' => $login, 'ticket' => $ticket]);
        }
        if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'Could not close the position', 502);
        Response::ok(['dealId' => $res['dealId'] ?? null], null, $volume > 0 ? 'Position partially closed' : 'Position closed');
    }

    /** POST /v1/client/accounts/{login}/demo-reset — reset a DEMO account's balance to the default. */
    public static function demoReset(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'demo_reset', 5, 300);
        $login = self::ownLogin($req);

        // Only allowed on accounts whose group is a demo type.
        $acct = \dbRow("SELECT mt5_group FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$req->userId(), $login]);
        $grp  = $acct ? \dbRow("SELECT account_type FROM crm_account_groups WHERE mt5_group=?", [$acct->mt5_group]) : null;
        if (!$grp || $grp->account_type !== 'demo') Response::error('Balance reset is only available on demo accounts', 422);

        $target = (float)\setting('demo_default_balance', '10000');
        $live   = \apiGet("/api/account/{$login}");
        $bal    = (float)($live['balance'] ?? $live['Balance'] ?? 0);
        $delta  = round($target - $bal, 2);

        if (abs($delta) >= 0.01) {
            $path = $delta > 0 ? '/api/balance/deposit' : '/api/balance/withdraw';
            $res  = \apiPost($path, ['login' => $login, 'amount' => abs($delta), 'comment' => 'Demo balance reset']);
            if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'Could not reset the demo balance', 502);
        }
        Response::ok(['balance' => $target], null, 'Demo balance reset to ' . number_format($target, 2));
    }

    /** POST /v1/client/accounts/{login}/close-all — close every open position on the account. */
    public static function closeAll(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'trade', 30, 60);
        $login = self::ownLogin($req);
        $res   = \apiPost("/api/trade/close-all/{$login}", []);
        if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'Could not close all positions', 502);
        Response::ok(['closed' => $res['closed'] ?? $res['count'] ?? null], null, 'All positions closed');
    }

    /** POST /v1/client/accounts/{login}/positions/{ticket}/sltp  { symbol, sl?, tp? } */
    public static function modifySltp(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'trade', 30, 60);
        $login  = self::ownLogin($req);
        $ticket = (int)$req->param('ticket');
        $symbol = strtoupper(trim($req->str('symbol')));
        $sl     = (float)$req->input('sl', 0);
        $tp     = (float)$req->input('tp', 0);
        if ($ticket <= 0 || $symbol === '') Response::error('Ticket and symbol are required', 422);

        $res = \apiPost('/api/trade/modify/sltp', ['login' => $login, 'ticket' => $ticket, 'symbol' => $symbol, 'sl' => $sl, 'tp' => $tp]);
        if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'Could not update SL/TP', 502);
        Response::ok(['sl' => $sl, 'tp' => $tp], null, 'Stop loss / take profit updated');
    }

    /** DELETE /v1/client/accounts/{login}/orders/{ticket} — cancel a pending order */
    public static function cancelOrder(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'trade', 30, 60);
        self::ownLogin($req);
        $ticket = (int)$req->param('ticket');
        if ($ticket <= 0) Response::error('Invalid order ticket', 422);

        $res = \apiDelete("/api/trade/order/{$ticket}");
        if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'Could not cancel the order', 502);
        Response::ok(null, null, 'Pending order cancelled');
    }

    // ── Quotes (read-only market data for the watchlist + order ticket) ──────────

    /** GET /v1/client/symbols — tradable symbol list */
    public static function symbols(Request $req): void
    {
        $res = \apiGet('/api/symbol');
        Response::ok(['symbols' => $res['symbols'] ?? []]);
    }

    /** GET /v1/client/symbols/{name} — full contract specs for one symbol */
    public static function symbolDetail(Request $req): void
    {
        $name = strtoupper(trim($req->param('name')));
        if ($name === '') Response::error('Symbol required', 422);
        $sym  = \apiGet('/api/symbol/' . rawurlencode($name));
        if (!empty($sym['error'])) Response::error('Unknown symbol', 404);
        $tick = \apiGet('/api/symbol/' . rawurlencode($name) . '/tick');
        Response::ok([
            'symbol' => $sym,
            'tick'   => empty($tick['error']) ? $tick : null,
        ]);
    }

    /** GET /v1/client/symbols/{name}/bars?count=120&days=30 — OHLCV bars for charting */
    public static function bars(Request $req): void
    {
        $name  = strtoupper(trim($req->param('name')));
        if ($name === '') Response::error('Symbol required', 422);
        $count = min(500, max(20, $req->int('count', 120)));
        $days  = min(365, max(1, $req->int('days', 30)));
        $res   = \apiGet('/api/chart/' . rawurlencode($name) . "/last?count={$count}&days={$days}");
        if (!empty($res['error'])) Response::error('No chart data for that symbol', 502);
        Response::ok(['symbol' => $name, 'bars' => $res['bars'] ?? []]);
    }

    /** GET /v1/client/symbols/{name}/sessions — trading sessions */
    public static function sessions(Request $req): void
    {
        $name = strtoupper(trim($req->param('name')));
        if ($name === '') Response::error('Symbol required', 422);
        $res  = \apiGet('/api/symbol/' . rawurlencode($name) . '/sessions');
        Response::ok(empty($res['error']) ? $res : ['sessions' => []]);
    }

    /** GET /v1/client/symbols/{name}/tick — current bid/ask for one symbol */
    public static function tick(Request $req): void
    {
        $name = strtoupper(trim($req->param('name')));
        if ($name === '') Response::error('Symbol required', 422);
        $res = \apiGet('/api/symbol/' . rawurlencode($name) . '/tick');
        if (!empty($res['error'])) Response::error('No quote for that symbol', 404);
        Response::ok($res);
    }

    /** POST /v1/client/ticks  { symbols: [..] } — batch quotes for the watchlist */
    public static function ticks(Request $req): void
    {
        $symbols = $req->input('symbols', []);
        if (!is_array($symbols) || !$symbols) Response::ok(['ticks' => []]);
        $symbols = array_slice(array_values(array_map(fn($s) => strtoupper(trim((string)$s)), $symbols)), 0, 50);
        $res = \apiPost('/api/symbol/ticks', $symbols);
        Response::ok(['ticks' => $res['ticks'] ?? []]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────

    /** Newest open position ticket for a symbol, used to attach SL/TP post-fill. */
    private static function newestPositionTicket(int $login, string $symbol): int
    {
        $profile = \apiGet("/api/account/{$login}/profile");
        $best = 0;
        foreach (($profile['openPositions'] ?? []) as $p) {
            if (strtoupper((string)($p['symbol'] ?? '')) !== $symbol) continue;
            $t = (int)($p['ticket'] ?? 0);
            if ($t > $best) $best = $t;
        }
        return $best;
    }
}
