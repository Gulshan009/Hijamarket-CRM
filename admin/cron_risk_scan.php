<?php
/**
 * Cron: Automated Risk Scan
 * Run every 15 minutes: php admin/cron_risk_scan.php
 * Fires fireEventNotification('risk_alert') for any triggered thresholds.
 */
if (php_sapi_name() !== 'cli' && !isset($_GET['cron_key'])) { http_response_code(403); exit; }
if (isset($_GET['cron_key']) && $_GET['cron_key'] !== (getenv('CRON_KEY') ?: 'changeme')) { http_response_code(403); exit; }

require_once __DIR__.'/../config.php';

// Load alert configs
$configs = [];
try {
    $cfgRows = dbRows("SELECT * FROM crm_risk_alert_config WHERE is_active=1");
    foreach($cfgRows as $c) $configs[$c->alert_type][] = $c;
} catch(\Throwable $e) { echo "No risk_alert_config table yet.\n"; exit; }

if (!$configs) { echo "No active alert configs.\n"; exit; }

$alertCount = 0;
$scanned    = 0;

$accounts = dbRows("SELECT ca.mt5_login, ca.client_id, c.first_name, c.last_name, c.email
    FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id
    WHERE ca.mt5_login>0 AND ca.status='active' AND c.is_demo=0
    ORDER BY c.id LIMIT 500");

foreach($accounts as $acc) {
    $login = (int)$acc->mt5_login;
    $d = apiGet("/api/account/$login");
    if (!$d || isset($d['error'])) continue;
    $scanned++;

    $bal = (float)($d['balance']??0);
    $eq  = (float)($d['equity']??0);
    $ml  = (float)($d['marginLevel']??0);
    if ($bal <= 0) continue;
    $plPct = (($eq - $bal) / $bal) * 100;

    foreach($configs as $type => $cfgList) {
        foreach($cfgList as $cfg) {
            $actual = match($type) {
                'floating_pl_pct','equity_drop' => $plPct,
                'margin_level' => $ml,
                default => 0,
            };
            $triggered = match($cfg->comparison) {
                'lt'  => $actual < (float)$cfg->threshold_value,
                'gt'  => $actual > (float)$cfg->threshold_value,
                'lte' => $actual <= (float)$cfg->threshold_value,
                'gte' => $actual >= (float)$cfg->threshold_value,
                default => false,
            };
            if (!$triggered) continue;

            fireEventNotification('risk_alert', [
                'client_id'   => $acc->client_id,
                'mt5_login'   => $login,
                'alert_type'  => $type,
                'severity'    => $cfg->severity,
                'label'       => $cfg->label,
                'actual'      => round($actual, 2),
                'threshold'   => (float)$cfg->threshold_value,
                'balance'     => round($bal, 2),
                'equity'      => round($eq, 2),
            ]);
            $alertCount++;
            echo "[{$cfg->severity}] {$acc->first_name} {$acc->last_name} (MT5 #{$login}) — {$cfg->label}: {$actual} (threshold {$cfg->threshold_value})\n";
        }
    }
}

echo "Scan complete. Scanned: $scanned accounts, Alerts fired: $alertCount\n";
