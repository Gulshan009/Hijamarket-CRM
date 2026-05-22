<?php
/**
 * Admin — IB Tier / Level Commission Structure
 * Define per-level commission rates for the IB tree.
 * Level 1 = direct IB, Level 2 = sub-IB, etc. up to 20 levels.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_rates') {
        // Bulk save: rates[level][asset_class] = rate
        $rates = $_POST['rates'] ?? [];
        $saved = 0;
        foreach ($rates as $level => $assetRates) {
            $level = max(1, min(20, (int)$level));
            foreach ($assetRates as $asset => $rate) {
                $asset = preg_replace('/[^a-z_]/', '', strtolower($asset));
                $rate  = max(0, (float)$rate);
                try {
                    dbExec("INSERT INTO crm_ib_tier_rates (level, asset_class, rate_per_lot) VALUES (?,?,?)
                            ON DUPLICATE KEY UPDATE rate_per_lot=?, updated_at=NOW()",
                        [$level, $asset, $rate, $rate]);
                    $saved++;
                } catch(\Throwable $e){}
            }
        }
        $msg = "Saved $saved rate entries."; $msgType = 'success';

    } elseif ($act === 'toggle_level') {
        $level = (int)($_POST['level'] ?? 0);
        dbAffect("UPDATE crm_ib_tier_rates SET is_active=1-is_active WHERE level=?", [$level]);
        header("Location: ib_tier_rates"); exit;

    } elseif ($act === 'delete_level') {
        $level = (int)($_POST['level'] ?? 0);
        dbAffect("DELETE FROM crm_ib_tier_rates WHERE level=?", [$level]);
        $msg = "Level $level rates deleted."; $msgType = 'warning';
    }
}

// Load existing rates
$rawRates = dbRows("SELECT * FROM crm_ib_tier_rates ORDER BY level, asset_class");
$rateMap = []; // [level][asset_class] = rate
foreach($rawRates as $r) {
    $rateMap[(int)$r->level][$r->asset_class] = $r;
}

// Asset classes
$assetClasses = ['all','forex','metals','energy','indices','stocks','crypto','other'];

// Commission stats by level
$levelStats = dbRows(
    "SELECT level, COUNT(*) AS deals, SUM(amount) AS total, SUM(lots) AS lots, COUNT(DISTINCT ib_id) AS ibs
     FROM crm_ib_commissions GROUP BY level ORDER BY level"
) ?: [];
$levelStatMap = [];
foreach($levelStats as $s) $levelStatMap[(int)$s->level] = $s;

// Max level with data
$maxLevel = $levelStatMap ? max(array_keys($levelStatMap)) : 5;
$maxLevel = max($maxLevel, 5); // show at least 5 levels

$pageTitle = 'IB Tier Rates'; $pageSection = 'ib_tier_rates';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-network-wired"></i>IB Tier Commission Rates</h1>
    <div style="font-size:13px;color:var(--fg2)">Configure per-level commission rates for the multi-tier IB network</div>
  </div>
</div>

<!-- Level Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin-bottom:18px">
  <?php foreach($levelStatMap as $lvl => $s): ?>
  <div class="stat-card">
    <div style="font-size:10.5px;font-weight:700;color:var(--fg2);margin-bottom:4px">LEVEL <?= $lvl ?></div>
    <div class="val" style="font-size:18px"><?= money($s->total) ?></div>
    <div class="lbl"><?= number_format($s->deals) ?> deals · <?= $s->ibs ?> IBs</div>
  </div>
  <?php endforeach; ?>
  <?php if(!$levelStatMap): ?>
  <div class="stat-card"><div class="val">—</div><div class="lbl">No commission data yet</div></div>
  <?php endif; ?>
</div>

<!-- Tier Rate Matrix -->
<form method="post">
<?= csrf_field() ?>
<input type="hidden" name="action" value="save_rates">

<div class="card" style="margin-bottom:16px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-table"></i>Rate Matrix (per lot, USD)</h2>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save All Rates</button>
  </div>
  <div style="padding:0 16px 16px;overflow-x:auto">
  <table style="width:100%;border-collapse:collapse;font-size:12.5px;min-width:700px">
  <thead>
  <tr style="border-bottom:2px solid var(--bor)">
    <th style="padding:10px 12px;text-align:left;width:80px">Level</th>
    <?php foreach($assetClasses as $cls): ?>
    <th style="padding:10px 12px;text-align:center;color:var(--fg2);font-size:11.5px;text-transform:uppercase;letter-spacing:.5px">
      <?= ucfirst($cls) ?>
    </th>
    <?php endforeach; ?>
    <th style="width:80px"></th>
  </tr>
  </thead>
  <tbody>
  <?php for($lvl=1; $lvl<=$maxLevel; $lvl++):
    $stats = $levelStatMap[$lvl] ?? null;
    $hasRates = isset($rateMap[$lvl]);
  ?>
  <tr style="border-bottom:1px solid var(--bor);<?= !$hasRates?'opacity:.6':'' ?>">
    <td style="padding:8px 12px">
      <div style="font-weight:800;font-size:16px">L<?= $lvl ?></div>
      <?php if($stats): ?>
      <div style="font-size:10.5px;color:var(--fg2)"><?= $stats->ibs ?> IBs<br><?= number_format($stats->deals) ?> deals</div>
      <?php endif; ?>
    </td>
    <?php foreach($assetClasses as $cls):
      $existing = $rateMap[$lvl][$cls] ?? null;
      $val = $existing ? (float)$existing->rate_per_lot : 0;
    ?>
    <td style="padding:6px 8px;text-align:center">
      <input type="number" name="rates[<?= $lvl ?>][<?= $cls ?>]"
             value="<?= $val ?>" min="0" max="100" step="0.01"
             style="width:70px;background:var(--inp);border:1px solid <?= $val>0?'var(--acc)':'var(--bor)' ?>;border-radius:6px;padding:5px 8px;font-size:12.5px;text-align:center;color:var(--fg)"
             oninput="this.style.borderColor=parseFloat(this.value)>0?'var(--acc)':'var(--bor)'">
    </td>
    <?php endforeach; ?>
    <td style="padding:6px 8px;text-align:right">
      <form method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_level"><input type="hidden" name="level" value="<?= $lvl ?>">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"
                onclick="return confirm('Delete all rates for Level <?= $lvl ?>?')">
          <i class="fa-solid fa-trash"></i>
        </button>
      </form>
    </td>
  </tr>
  <?php endfor; ?>
  <!-- Add new level row -->
  <?php if($maxLevel < 20): ?>
  <tr style="border-bottom:1px solid var(--bor)">
    <td style="padding:8px 12px">
      <div style="font-weight:800;font-size:16px;color:var(--fg2)">L<?= $maxLevel+1 ?></div>
      <div style="font-size:10px;color:var(--fg2)">New level</div>
    </td>
    <?php foreach($assetClasses as $cls): ?>
    <td style="padding:6px 8px;text-align:center">
      <input type="number" name="rates[<?= $maxLevel+1 ?>][<?= $cls ?>]" value="0" min="0" max="100" step="0.01"
             style="width:70px;background:var(--inp);border:1px solid var(--bor);border-radius:6px;padding:5px 8px;font-size:12.5px;text-align:center;color:var(--fg)"
             oninput="this.style.borderColor=parseFloat(this.value)>0?'var(--acc)':'var(--bor)'">
    </td>
    <?php endforeach; ?>
    <td></td>
  </tr>
  <?php endif; ?>
  </tbody>
  </table>
  </div>
  <div style="padding:0 16px 14px;font-size:12px;color:var(--fg2)">
    <i class="fa-solid fa-circle-info" style="color:var(--acc)"></i>
    Set to <strong>0</strong> to disable a level. The <strong>all</strong> column is used as a fallback if no asset-specific rate is set.
    Rates are applied per lot traded. Higher levels = deeper in the IB chain (sub-IBs of sub-IBs).
  </div>
</div>

<div style="display:flex;justify-content:flex-end">
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save All Rates</button>
</div>

</form>

<!-- Commission history by level chart -->
<?php if($levelStats): ?>
<div class="card" style="margin-top:16px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i>Commission Distribution by Level</h2></div>
  <div style="padding:16px"><canvas id="tier-chart" height="80"></canvas></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
new Chart(document.getElementById('tier-chart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode(array_map(fn($s)=>'Level '.$s->level, $levelStats)) ?>,
    datasets: [
      { label:'Commission', data:<?= json_encode(array_map(fn($s)=>round((float)$s->total,2), $levelStats)) ?>,
        backgroundColor:'rgba(108,140,255,.5)', borderColor:'#6c8cff', borderWidth:1 },
      { label:'Lots', data:<?= json_encode(array_map(fn($s)=>round((float)$s->lots,2), $levelStats)) ?>,
        backgroundColor:'rgba(16,185,129,.4)', borderColor:'#10b981', borderWidth:1, yAxisID:'y2' },
    ]
  },
  options: {
    responsive:true, maintainAspectRatio:true,
    interaction:{mode:'index',intersect:false},
    plugins:{legend:{labels:{color:'rgba(255,255,255,.7)',boxWidth:10,font:{size:11}}}},
    scales:{
      x:{ticks:{color:'rgba(255,255,255,.5)',font:{size:11}},grid:{color:'rgba(255,255,255,.05)'}},
      y:{ticks:{color:'rgba(255,255,255,.5)',font:{size:11},callback:v=>'$'+v.toLocaleString()},grid:{color:'rgba(255,255,255,.07)'}},
      y2:{position:'right',ticks:{color:'rgba(255,255,255,.3)',font:{size:10}},grid:{display:false}}
    }
  }
});
</script>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
