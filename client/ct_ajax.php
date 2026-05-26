<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$client = require_client();

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($action === 'master_stats') {
    $login = (int)($_GET['login'] ?? 0);
    if (!$login) { echo json_encode(['ok'=>false]); exit; }

    // Verify master is public
    $master = dbRow("SELECT id FROM ct_master_profiles WHERE mt5_login=? AND is_public=1 AND status='active' LIMIT 1", [$login]);
    if (!$master) { echo json_encode(['ok'=>false]); exit; }

    // Try live stats from MT5 API
    $hist = apiGet("/api/history/{$login}?limit=500");
    $deals = $hist['deals'] ?? $hist['history'] ?? [];

    $trades = 0; $wins = 0; $pnl = 0.0;
    foreach ($deals as $d) {
        $profit = (float)($d['profit'] ?? $d['Profit'] ?? 0);
        $type   = $d['type'] ?? $d['Type'] ?? '';
        if (is_numeric($type) ? (int)$type <= 1 : in_array(strtolower($type), ['buy','sell','0','1'])) {
            $trades++;
            if ($profit > 0) $wins++;
            $pnl += $profit;
        }
    }

    // Open positions
    $openData = apiGet("/api/positions/{$login}");
    $open = is_array($openData) ? count($openData) : 0;

    echo json_encode([
        'ok'       => true,
        'trades'   => $trades,
        'win_rate' => $trades > 0 ? round($wins / $trades * 100, 1) : 0,
        'pnl'      => round($pnl, 2),
        'open'     => $open,
    ]);
    exit;
}

echo json_encode(['ok'=>false,'msg'=>'Unknown action']);
