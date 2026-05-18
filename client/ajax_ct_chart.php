<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_client(); // ensures logged in

header('Content-Type: application/json');

$mt5 = (int)($_GET['mt5']??0);
$period = $_GET['period']??'all';

if (!$mt5) { echo json_encode(['labels'=>[],'values',[]]); exit; }

// Try to get history from MT5 API
$limit = match($period) {
    '7d'  => 50,
    '30d' => 150,
    '90d' => 300,
    default => 500,
};
$hist = apiGet("/api/history/{$mt5}?limit={$limit}");
$deals = $hist['deals'] ?? $hist['history'] ?? [];

if (!$deals) {
    // Try equity history from our DB (stored by cron)
    $masterId = dbVal("SELECT id FROM ct_master_profiles WHERE mt5_login=?",[$mt5]);
    if ($masterId) {
        $since = match($period) {
            '7d'  => date('Y-m-d', strtotime('-7 days')),
            '30d' => date('Y-m-d', strtotime('-30 days')),
            '90d' => date('Y-m-d', strtotime('-90 days')),
            default => '2000-01-01',
        };
        $rows = dbRows("SELECT DATE(recorded_at) AS d, AVG(equity) AS eq FROM ct_master_equity_history WHERE master_profile_id=? AND recorded_at>=? GROUP BY DATE(recorded_at) ORDER BY d ASC",[$masterId,$since]);
        if ($rows) {
            $labels = array_map(fn($r)=>date('d M',strtotime($r->d)), $rows);
            $values = array_map(fn($r)=>round((float)$r->eq,2), $rows);
            echo json_encode(['labels'=>$labels,'values'=>$values]);
            exit;
        }
    }
    echo json_encode(['labels'=>[],'values'=>[]]);
    exit;
}

// Process deals into equity curve
$points = [];
$running = 0;
foreach ($deals as $d) {
    $profit = (float)($d['profit']??$d['Profit']??0);
    $time   = $d['time']??$d['Time']??$d['created_at']??0;
    if (!$time) continue;
    $ts     = is_numeric($time) ? (int)$time : strtotime($time);
    // filter by period
    if ($period==='7d'  && $ts < time()-7*86400)  continue;
    if ($period==='30d' && $ts < time()-30*86400) continue;
    if ($period==='90d' && $ts < time()-90*86400) continue;
    $running += $profit;
    $points[$ts] = $running;
}
ksort($points);

$labels=[]; $values=[];
foreach($points as $ts=>$eq) {
    $labels[] = date($period==='7d'?'D d':'d M', $ts);
    $values[] = round($eq, 2);
}

echo json_encode(['labels'=>$labels,'values'=>$values]);
