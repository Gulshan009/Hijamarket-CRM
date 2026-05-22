<?php
/**
 * SSE stream — live position summary pushed to admin positions page.
 * Emits a 'positions' event every 10 seconds with aggregated MT5 data.
 * Closes cleanly after 4 minutes (browser auto-reconnects via EventSource).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';

// Auth — if session expired, close the stream gracefully
$admin = null;
try {
    $admin = require_admin();
} catch (\Throwable $e) {
    http_response_code(403);
    exit;
}

// SSE headers
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no'); // disable nginx proxy buffering
header('Connection: keep-alive');

// Disable PHP time limit & output buffering
set_time_limit(300);
ignore_user_abort(false);
while (ob_get_level()) ob_end_flush();
flush();

// ── Helper: build position summary ──────────────────────────────────────────
function _ssePositionSummary(): array {
    try {
        $_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
        $accounts = dbRows(
            "SELECT ca.mt5_login FROM crm_client_accounts ca
             JOIN crm_clients c ON c.id = ca.client_id
             WHERE ca.mt5_login > 0 AND ca.status='active'$_dc"
        );
        $activeAccounts = count($accounts);
        $loginMap = array_column((array)$accounts, 'mt5_login');

        $totalBalance = 0; $totalEquity = 0; $floatingPL = 0;
        $openPositions = 0; $totalLots = 0;

        // Try all-positions endpoint
        $res = apiGet('/api/positions/all');
        $rawPositions = $res['positions'] ?? null;

        if ($rawPositions !== null) {
            foreach ($rawPositions as $p) {
                $floatingPL  += (float)($p['Profit'] ?? $p['profit'] ?? 0);
                $totalLots   += (float)($p['Volume'] ?? $p['volume'] ?? 0);
                $openPositions++;
            }
        }

        // Try aggregate balance endpoint
        $summary = apiGet('/api/accounts/summary');
        if (isset($summary['totalBalance'])) {
            $totalBalance = (float)$summary['totalBalance'];
            $totalEquity  = (float)($summary['totalEquity'] ?? $totalBalance);
        } else {
            // Sample first 50 accounts for balance totals
            $sampled = array_slice($loginMap, 0, 50);
            foreach ($sampled as $login) {
                $acct = apiGet("/api/account/$login");
                $totalBalance += (float)($acct['balance'] ?? $acct['Balance'] ?? 0);
                $totalEquity  += (float)($acct['equity']  ?? $acct['Equity']  ?? 0);
            }
        }

        return [
            'ok'             => true,
            'active_accounts'=> $activeAccounts,
            'open_positions' => $openPositions,
            'total_lots'     => round($totalLots, 2),
            'total_balance'  => round($totalBalance, 2),
            'total_equity'   => round($totalEquity, 2),
            'floating_pl'    => round($floatingPL, 2),
            'ts'             => time(),
        ];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'ts' => time()];
    }
}

// ── SSE loop ─────────────────────────────────────────────────────────────────
$startTime = time();
$maxRuntime = 240; // 4 minutes — browser EventSource reconnects automatically
$interval   = 10;  // seconds between pushes
$eventId    = 0;

// Send initial heartbeat immediately
echo "retry: 5000\n"; // tell browser to reconnect after 5s if stream drops
flush();

while (!connection_aborted() && (time() - $startTime) < $maxRuntime) {
    $data = _ssePositionSummary();

    echo 'id: '.(++$eventId)."\n";
    echo "event: positions\n";
    echo 'data: '.json_encode($data)."\n\n";

    if (ob_get_level()) ob_flush();
    flush();

    if (connection_aborted()) break;
    sleep($interval);
}

// Graceful close — browser will reconnect automatically
echo "event: close\ndata: timeout\n\n";
if (ob_get_level()) ob_flush();
flush();
