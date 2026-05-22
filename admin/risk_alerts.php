<?php
/**
 * Admin — Risk Alert System
 * Configurable thresholds for P&L, margin level, position size.
 * Real-time monitoring across all client accounts.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── Auto-provision alert config table ─────────────────────────────────────────
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_risk_alert_config (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        alert_type      ENUM('floating_pl_pct','margin_level','position_lots','daily_pl','equity_drop') NOT NULL,
        threshold_value DECIMAL(18,4) NOT NULL,
        comparison      ENUM('lt','gt','lte','gte') NOT NULL DEFAULT 'lt',
        severity        ENUM('info','warning','critical') NOT NULL DEFAULT 'warning',
        notify_admin    TINYINT(1) NOT NULL DEFAULT 1,
        notify_client   TINYINT(1) NOT NULL DEFAULT 0,
        is_active       TINYINT(1) NOT NULL DEFAULT 1,
        label           VARCHAR(100) NOT NULL DEFAULT '',
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_type (alert_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Seed defaults
    $cnt = dbVal("SELECT COUNT(*) FROM crm_risk_alert_config");
    if (!$cnt) {
        $defaults = [
            ['floating_pl_pct', -20, 'lt', 'warning', 'Floating P&L < -20%'],
            ['floating_pl_pct', -50, 'lt', 'critical', 'Floating P&L < -50% (Critical)'],
            ['margin_level',    100, 'lt', 'critical', 'Margin Level < 100% (Margin Call Risk)'],
            ['margin_level',    200, 'lt', 'warning',  'Margin Level < 200% (Low Margin Warning)'],
            ['position_lots',    10, 'gt', 'warning',  'Single Position > 10 Lots'],
            ['equity_drop',     -30, 'lt', 'warning',  'Equity Drop > 30% from Balance'],
        ];
        foreach($defaults as [$type,$val,$cmp,$sev,$label]) {
            dbExec("INSERT IGNORE INTO crm_risk_alert_config (alert_type,threshold_value,comparison,severity,label) VALUES (?,?,?,?,?)",
                [$type,$val,$cmp,$sev,$label]);
        }
    }
} catch(\Throwable $e) {}

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save_config') {
        $types = ['floating_pl_pct','margin_level','position_lots','daily_pl','equity_drop'];
        foreach($types as $type) {
            $val   = (float)($_POST["thresh_{$type}"] ?? 0);
            $cmp   = in_array($_POST["cmp_{$type}"]??'lt',['lt','gt','lte','gte']) ? $_POST["cmp_{$type}"] : 'lt';
            $sev   = in_array($_POST["sev_{$type}"]??'warning',['info','warning','critical']) ? $_POST["sev_{$type}"] : 'warning';
            $label = trim($_POST["label_{$type}"] ?? '');
            $act2  = isset($_POST["active_{$type}"]) ? 1 : 0;
            dbExec("INSERT INTO crm_risk_alert_config (alert_type,threshold_value,comparison,severity,label,is_active)
                    VALUES (?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE threshold_value=VALUES(threshold_value),comparison=VALUES(comparison),severity=VALUES(severity),label=VALUES(label),is_active=VALUES(is_active)",
                [$type,$val,$cmp,$sev,$label,$act2]);
        }
        $msg = 'Risk alert thresholds saved.'; $msgType = 'success';
    }
}

// Load config
$configs = [];
$cfgRows = dbRows("SELECT * FROM crm_risk_alert_config");
foreach($cfgRows as $c) $configs[$c->alert_type] = $c;

// ── Run risk scan via MT5 API ─────────────────────────────────────────────────
$scan    = isset($_GET['scan']);
$alerts  = [];
$scanned = 0;

if ($scan) {
    $_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
    $accounts = dbRows("SELECT ca.mt5_login, ca.client_id, c.first_name, c.last_name, c.email
        FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id
        WHERE ca.mt5_login>0 AND ca.status='active'$_dc
        ORDER BY c.id LIMIT 300");

    foreach($accounts as $acc) {
        $login = (int)$acc->mt5_login;
        $d     = apiGet("/api/account/$login");
        if (!$d || isset($d['error'])) continue;
        $scanned++;

        $bal = (float)($d['balance']??0);
        $eq  = (float)($d['equity']??0);
        $ml  = (float)($d['marginLevel']??($d['MarginLevel']??0));

        if ($bal <= 0) continue;

        $plPct     = $bal > 0 ? (($eq - $bal) / $bal) * 100 : 0;
        $eqDrop    = $bal > 0 ? (($eq - $bal) / $bal) * 100 : 0;

        // Check each configured alert
        foreach($configs as $type => $cfg) {
            if (!$cfg->is_active) continue;
            $val = (float)$cfg->threshold_value;
            $cmp = $cfg->comparison;

            $actual = match($type) {
                'floating_pl_pct' => $plPct,
                'margin_level'    => $ml,
                'equity_drop'     => $eqDrop,
                default           => 0,
            };
            if ($actual === 0 && !in_array($type,['floating_pl_pct','margin_level','equity_drop'])) continue;

            $triggered = match($cmp) {
                'lt'  => $actual < $val,
                'gt'  => $actual > $val,
                'lte' => $actual <= $val,
                'gte' => $actual >= $val,
                default => false,
            };

            if ($triggered) {
                $alerts[] = [
                    'severity'    => $cfg->severity,
                    'type'        => $type,
                    'label'       => $cfg->label,
                    'login'       => $login,
                    'client_id'   => $acc->client_id,
                    'client_name' => trim($acc->first_name.' '.$acc->last_name),
                    'email'       => $acc->email,
                    'balance'     => $bal,
                    'equity'      => $eq,
                    'margin_level'=> $ml,
                    'actual'      => $actual,
                    'threshold'   => $val,
                ];
            }
        }

        // Check open positions for size
        $posR = apiGet("/api/position/$login");
        foreach(($posR['positions']??[]) as $pos) {
            $lots = (float)($pos['Volume']??$pos['volume']??0);
            if (isset($configs['position_lots']) && $configs['position_lots']->is_active) {
                $cfg = $configs['position_lots'];
                $triggered = match($cfg->comparison) {
                    'gt' => $lots > (float)$cfg->threshold_value, 'gte' => $lots >= (float)$cfg->threshold_value,
                    default => false,
                };
                if ($triggered) {
                    $alerts[] = [
                        'severity'    => $cfg->severity,
                        'type'        => 'position_lots',
                        'label'       => "Large Position: {$lots} lots {$pos['Symbol']}" ,
                        'login'       => $login,
                        'client_id'   => $acc->client_id,
                        'client_name' => trim($acc->first_name.' '.$acc->last_name),
                        'email'       => $acc->email,
                        'balance'     => $bal,
                        'equity'      => $eq,
                        'margin_level'=> $ml,
                        'actual'      => $lots,
                        'threshold'   => (float)$cfg->threshold_value,
                        'symbol'      => $pos['Symbol']??'',
                    ];
                }
            }
        }
    }

    // Sort: critical first
    usort($alerts, fn($a,$b) => ['critical'=>0,'warning'=>1,'info'=>2][$a['severity']] <=> ['critical'=>0,'warning'=>1,'info'=>2][$b['severity']]);
}

$severityColors = ['critical'=>'#ef4444','warning'=>'#f59e0b','info'=>'#3b82f6'];
$typeLabels = ['floating_pl_pct'=>'Floating P&L %','margin_level'=>'Margin Level','position_lots'=>'Position Size','daily_pl'=>'Daily P&L','equity_drop'=>'Equity Drop'];

$pageTitle='Risk Alerts'; $pageSection='risk_alerts';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-triangle-exclamation"></i>Risk Alert System</h1>
    <div style="font-size:13px;color:var(--fg2)">Threshold-based monitoring across all client accounts</div>
  </div>
  <a href="?scan=1" class="btn btn-primary<?= $scan?' btn-danger':'' ?>"><i class="fa-solid fa-radar<?= $scan?' fa-spin':'' ?>"></i> <?= $scan ? 'Scanning…' : 'Run Risk Scan' ?></a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if($scan && $alerts): ?>
<!-- Alert Results -->
<div style="margin-bottom:16px">
  <div style="font-size:13px;font-weight:700;margin-bottom:10px;color:var(--fg)">
    <i class="fa-solid fa-triangle-exclamation" style="color:#ef4444"></i>
    <?= count($alerts) ?> alert<?= count($alerts)>1?'s':'' ?> triggered across <?= $scanned ?> accounts scanned
  </div>
  <?php foreach($alerts as $al):
    $col = $severityColors[$al['severity']];
  ?>
  <div style="display:flex;align-items:center;gap:14px;padding:12px 16px;border-radius:10px;border:1px solid <?=$col?>33;background:<?=$col?>0d;margin-bottom:8px">
    <i class="fa-solid fa-<?= $al['severity']==='critical'?'circle-exclamation':($al['severity']==='warning'?'triangle-exclamation':'circle-info') ?>" style="color:<?=$col?>;font-size:20px;flex-shrink:0"></i>
    <div style="flex:1">
      <div style="font-weight:700;font-size:13px;color:<?=$col?>"><?= strtoupper($al['severity']) ?> — <?= e($al['label']) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px">
        <a href="client_view.php?id=<?=$al['client_id']?>" style="font-weight:600;color:var(--fg)"><?=e($al['client_name'])?></a>
        · MT5: <code>#<?=$al['login']?></code>
        · <?= $typeLabels[$al['type']]??$al['type'] ?>: <strong style="color:<?=$col?>"><?= number_format($al['actual'],1) ?></strong>
        (threshold: <?= $al['threshold'] ?>)
      </div>
      <div style="font-size:11px;color:var(--fg2);margin-top:2px">Balance: <?=money($al['balance'])?> · Equity: <?=money($al['equity'])?> · Margin Level: <?=number_format($al['margin_level'],1)?>%</div>
    </div>
    <a href="client_view.php?id=<?=$al['client_id']?>" class="btn btn-xs btn-outline">View Client</a>
  </div>
  <?php endforeach; ?>
</div>
<?php elseif($scan): ?>
<div style="background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);border-radius:10px;padding:14px 18px;margin-bottom:16px;display:flex;align-items:center;gap:10px">
  <i class="fa-solid fa-circle-check" style="color:#10b981;font-size:20px"></i>
  <div><strong style="color:#10b981">No alerts triggered</strong> — <?= $scanned ?> accounts scanned, all within thresholds.</div>
</div>
<?php endif; ?>

<!-- Threshold Configuration -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>Alert Thresholds</h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_config">
    <div class="table-wrap"><table class="data-table" style="font-size:13px">
    <thead><tr>
      <th>Alert Type</th><th>Label</th><th>Comparison</th><th>Threshold</th><th>Severity</th><th style="text-align:center">Active</th>
    </tr></thead>
    <tbody>
    <?php foreach(['floating_pl_pct'=>'Floating P&L (%)','margin_level'=>'Margin Level (%)','position_lots'=>'Position Size (Lots)','equity_drop'=>'Equity Drop (%)'] as $type=>$lbl):
      $cfg = $configs[$type] ?? null;
    ?>
    <tr>
      <td style="font-weight:600;color:var(--acc)"><?= $lbl ?></td>
      <td><input type="text" name="label_<?=$type?>" class="form-control" style="height:32px;font-size:12px" value="<?= e($cfg?$cfg->label:$lbl) ?>"></td>
      <td>
        <select name="cmp_<?=$type?>" class="form-control" style="height:32px;width:80px;font-size:12px">
          <?php foreach(['lt'=>'<','gt'=>'>','lte'=>'≤','gte'=>'≥'] as $v=>$l): ?>
          <option value="<?=$v?>" <?= ($cfg&&$cfg->comparison===$v)?'selected':'' ?>><?=$l?></option>
          <?php endforeach; ?>
        </select>
      </td>
      <td><input type="number" name="thresh_<?=$type?>" class="form-control" style="height:32px;width:100px;font-size:12px" step="0.1" value="<?= $cfg?(float)$cfg->threshold_value:'' ?>"></td>
      <td>
        <select name="sev_<?=$type?>" class="form-control" style="height:32px;width:100px;font-size:12px">
          <?php foreach(['info'=>'Info','warning'=>'Warning','critical'=>'Critical'] as $v=>$l): ?>
          <option value="<?=$v?>" <?= ($cfg&&$cfg->severity===$v)?'selected':'' ?>><?=$l?></option>
          <?php endforeach; ?>
        </select>
      </td>
      <td style="text-align:center"><input type="checkbox" name="active_<?=$type?>" style="accent-color:var(--acc);width:16px;height:16px" <?= (!$cfg||$cfg->is_active)?'checked':'' ?>></td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div style="margin-top:14px;display:flex;gap:10px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Thresholds</button>
      <a href="?scan=1" class="btn btn-outline"><i class="fa-solid fa-play"></i> Run Scan Now</a>
    </div>
  </form>
</div>

<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>How It Works</h2></div>
  <div style="padding:16px;font-size:13px;color:var(--fg2);line-height:1.8">
    <p>Click <strong>Run Risk Scan</strong> to check all active MT5 accounts against your configured thresholds. For automated scanning, run <code>php admin/cron_risk_scan.php</code> via cron (recommended: every 15 minutes).</p>
    <ul style="padding-left:20px">
      <li><strong>Floating P&L %</strong> — (Equity - Balance) / Balance × 100. Alert at e.g. &lt; -20%</li>
      <li><strong>Margin Level %</strong> — Standard margin level from MT5. Alert at e.g. &lt; 100%</li>
      <li><strong>Position Size</strong> — Single trade volume. Alert at e.g. &gt; 10 lots</li>
      <li><strong>Equity Drop %</strong> — Same as Floating P&L %. Alert at critical threshold &lt; -50%</li>
    </ul>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
