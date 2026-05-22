<?php
/**
 * Admin — Commission Rate Matrix
 * Per account group × asset class × commission type × level
 * EC Markets-style granular rate configuration.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── Auto-provision tables ──────────────────────────────────────────────────
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_asset_class_rates (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mt5_group       VARCHAR(100) NOT NULL,
        asset_class     ENUM('forex','metals','energy','indices','stocks','crypto','other') NOT NULL,
        commission_type ENUM('lot','spread','fixed') NOT NULL DEFAULT 'lot',
        level           TINYINT UNSIGNED NOT NULL DEFAULT 1,
        rate            DECIMAL(18,6) NOT NULL DEFAULT 0,
        max_rate        DECIMAL(18,6) NOT NULL DEFAULT 0,
        is_enabled      TINYINT(1) NOT NULL DEFAULT 1,
        updated_by      INT UNSIGNED NULL,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_combo (mt5_group, asset_class, commission_type, level),
        INDEX idx_group(mt5_group)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    dbExec("CREATE TABLE IF NOT EXISTS crm_symbol_asset_map (
        id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        symbol_pattern VARCHAR(40) NOT NULL,
        asset_class    ENUM('forex','metals','energy','indices','stocks','crypto','other') NOT NULL,
        INDEX idx_sym(symbol_pattern)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Seed defaults if empty
    $mc = dbVal("SELECT COUNT(*) FROM crm_symbol_asset_map");
    if (!$mc) {
        $seeds = [
            ['EUR%','forex'],['USD%','forex'],['GBP%','forex'],['JPY%','forex'],
            ['AUD%','forex'],['NZD%','forex'],['CHF%','forex'],['%USD','forex'],
            ['%EUR','forex'],['%JPY','forex'],['XAU%','metals'],['XAG%','metals'],
            ['GOLD%','metals'],['SILVER%','metals'],['OIL%','energy'],
            ['BRENT%','energy'],['WTI%','energy'],['USOIL%','energy'],
            ['SPX%','indices'],['NDX%','indices'],['DAX%','indices'],
            ['US30%','indices'],['US500%','indices'],['NAS%','indices'],
            ['BTC%','crypto'],['ETH%','crypto'],['LTC%','crypto'],
            ['XRP%','crypto'],['BNB%','crypto'],
        ];
        foreach($seeds as [$pat,$cls]) dbExec("INSERT IGNORE INTO crm_symbol_asset_map (symbol_pattern,asset_class) VALUES (?,?)", [$pat,$cls]);
    }
} catch(\Throwable $e) {}

$ASSET_CLASSES = ['forex'=>'Forex','metals'=>'Metals','energy'=>'Energy','indices'=>'Indices','stocks'=>'Stocks','crypto'=>'Crypto','other'=>'Other'];
$COMM_TYPES    = ['lot'=>'$/Lot','spread'=>'Spread %','fixed'=>'Fixed $'];
$ASSET_ICONS   = ['forex'=>'fa-dollar-sign','metals'=>'fa-coins','energy'=>'fa-bolt','indices'=>'fa-chart-line','stocks'=>'fa-building-columns','crypto'=>'fa-bitcoin-sign','other'=>'fa-circle'];
$ASSET_COLORS  = ['forex'=>'#3b82f6','metals'=>'#f59e0b','energy'=>'#ef4444','indices'=>'#10b981','stocks'=>'#8b5cf6','crypto'=>'#f97316','other'=>'#6b7280'];

$msg = $msgType = '';
$activeGroup = trim($_GET['group'] ?? '');
$activeClass = trim($_GET['class'] ?? 'forex');
$levels = range(1, min(IB_MAX_LEVELS, 10));

// ── POST: save rates ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_rates') {
        $group = trim($_POST['mt5_group'] ?? '');
        $class = $_POST['asset_class'] ?? 'forex';
        $ctype = in_array($_POST['commission_type']??'lot', array_keys($COMM_TYPES)) ? $_POST['commission_type'] : 'lot';
        $saved = 0;
        foreach($levels as $lvl) {
            $rate    = (float)($_POST["rate_{$lvl}"]    ?? 0);
            $max     = (float)($_POST["max_rate_{$lvl}"]?? 0);
            $enabled = isset($_POST["enabled_{$lvl}"]) ? 1 : 0;
            dbExec("INSERT INTO crm_asset_class_rates (mt5_group,asset_class,commission_type,level,rate,max_rate,is_enabled,updated_by)
                    VALUES (?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE rate=VALUES(rate),max_rate=VALUES(max_rate),is_enabled=VALUES(is_enabled),updated_by=VALUES(updated_by)",
                [$group,$class,$ctype,$lvl,$rate,$max,$enabled,$admin->id]);
            $saved++;
        }
        audit($admin->id,$admin->name,'save_asset_class_rates','system',0,"Group:$group Class:$class Type:$ctype");
        $msg = "Rates saved ($saved levels)."; $msgType = 'success';
        $activeGroup = $group;
        $activeClass = $class;
    } elseif ($act === 'save_symbol_map') {
        $pattern = trim($_POST['symbol_pattern'] ?? '');
        $class   = $_POST['asset_class'] ?? 'forex';
        if ($pattern) {
            dbExec("INSERT INTO crm_symbol_asset_map (symbol_pattern,asset_class) VALUES (?,?) ON DUPLICATE KEY UPDATE asset_class=VALUES(asset_class)",
                [$pattern,$class]);
            $msg = "Symbol mapping saved."; $msgType = 'success';
        }
    } elseif ($act === 'delete_symbol_map') {
        dbAffect("DELETE FROM crm_symbol_asset_map WHERE id=?", [(int)($_POST['map_id']??0)]);
        $msg = 'Mapping removed.'; $msgType = 'success';
    }
}

// ── Data ──────────────────────────────────────────────────────────────────
$accountGroups = [];
try {
    $agRows = dbRows("SELECT DISTINCT mt5_group FROM crm_account_types WHERE enabled=1 AND mt5_group != '' ORDER BY mt5_group");
    $accountGroups = array_column((array)$agRows, 'mt5_group');
    // Also pull from API
    $apiGroups = apiGet('/api/groups');
    $apiGroupNames = [];
    foreach(($apiGroups['groups']??$apiGroups??[]) as $g) {
        $name = is_array($g) ? ($g['name']??$g['Group']??'') : $g;
        if ($name) $apiGroupNames[] = $name;
    }
    $accountGroups = array_unique(array_merge($accountGroups, $apiGroupNames));
    sort($accountGroups);
} catch(\Throwable $e) {}

if (!$activeGroup && $accountGroups) $activeGroup = $accountGroups[0];

// Current rates for active group
$currentRates = [];
if ($activeGroup) {
    $rRows = dbRows("SELECT * FROM crm_asset_class_rates WHERE mt5_group=? ORDER BY asset_class,commission_type,level", [$activeGroup]);
    foreach($rRows as $r) {
        $currentRates[$r->asset_class][$r->commission_type][(int)$r->level] = $r;
    }
}

// Symbol map
$symbolMaps = dbRows("SELECT * FROM crm_symbol_asset_map ORDER BY asset_class, symbol_pattern");

$pageTitle = 'Commission Rates'; $pageSection = 'commission_rates';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-percent"></i>Commission Rate Matrix</h1>
    <div style="font-size:13px;color:var(--fg2)">Per account group × asset class × commission type × IB level — EC Markets style</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-2" style="gap:16px">

<!-- Left: Group + Asset Class selector -->
<div>
<!-- Account Group Tabs -->
<div class="card" style="margin-bottom:14px">
  <div class="card-header"><h2><i class="fa-solid fa-layer-group"></i>Account Groups</h2></div>
  <div style="padding:12px;display:flex;gap:8px;flex-wrap:wrap">
    <?php foreach($accountGroups as $grp): ?>
    <a href="?group=<?= urlencode($grp) ?>&class=<?= urlencode($activeClass) ?>"
       style="padding:8px 14px;border-radius:8px;border:1.5px solid <?= $activeGroup===$grp?'var(--acc)':'var(--bor)' ?>;background:<?= $activeGroup===$grp?'var(--acc-g)':'var(--card)' ?>;color:<?= $activeGroup===$grp?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600;white-space:nowrap">
      <?= e($grp) ?>
    </a>
    <?php endforeach; ?>
    <?php if(!$accountGroups): ?>
    <div style="font-size:13px;color:var(--fg2);padding:8px">No account groups found. <a href="account_types.php">Configure account types</a> first.</div>
    <?php endif; ?>
  </div>
</div>

<!-- Symbol → Asset Class Mapping -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-map"></i>Symbol → Asset Class Mapping</h2></div>
  <div style="padding:14px">
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_symbol_map">
      <input type="text" name="symbol_pattern" class="form-control" placeholder="Symbol pattern e.g. XAUUSD, BTC%, EUR%" style="flex:1;min-width:120px" required>
      <select name="asset_class" class="form-control" style="width:130px">
        <?php foreach($ASSET_CLASSES as $k=>$v): ?>
        <option value="<?= $k ?>"><?= $v ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary" style="height:38px">Add</button>
    </form>
    <div class="table-wrap" style="max-height:240px;overflow-y:auto">
    <table class="data-table" style="font-size:12px">
    <thead><tr><th>Pattern</th><th>Class</th><th></th></tr></thead>
    <tbody>
    <?php foreach($symbolMaps as $sm): ?>
    <tr>
      <td><code><?= e($sm->symbol_pattern) ?></code></td>
      <td><span style="color:<?= $ASSET_COLORS[$sm->asset_class]??'var(--fg)' ?>;font-weight:600"><?= $ASSET_CLASSES[$sm->asset_class]??$sm->asset_class ?></span></td>
      <td>
        <form method="post" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_symbol_map"><input type="hidden" name="map_id" value="<?= $sm->id ?>">
          <button type="submit" class="btn btn-xs" style="background:rgba(239,68,68,.1);color:#ef4444;border-color:rgba(239,68,68,.2)"><i class="fa-solid fa-trash"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </div>
</div>
</div>

<!-- Right: Rate matrix for selected group -->
<div>
<?php if($activeGroup): ?>

<!-- Asset Class Tabs -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
  <?php foreach($ASSET_CLASSES as $cls=>$lbl): ?>
  <a href="?group=<?= urlencode($activeGroup) ?>&class=<?= $cls ?>"
     style="display:flex;align-items:center;gap:6px;padding:7px 14px;border-radius:20px;border:1.5px solid <?= $activeClass===$cls?$ASSET_COLORS[$cls]:'var(--bor)' ?>;background:<?= $activeClass===$cls?$ASSET_COLORS[$cls].'22':'var(--card)' ?>;color:<?= $activeClass===$cls?$ASSET_COLORS[$cls]:'var(--fg2)' ?>;text-decoration:none;font-size:12.5px;font-weight:700">
    <i class="fa-solid <?= $ASSET_ICONS[$cls]?> " style="font-size:11px"></i> <?= $lbl ?>
  </a>
  <?php endforeach; ?>
</div>

<!-- Commission Type Tabs + Rate Grid -->
<?php foreach($COMM_TYPES as $ctype=>$ctLabel): ?>
<div class="card" style="margin-bottom:14px">
  <div class="card-header">
    <h2 style="color:<?= $ASSET_COLORS[$activeClass]??'var(--acc)' ?>">
      <i class="fa-solid <?= $ASSET_ICONS[$activeClass] ?> "></i>
      <?= $ASSET_CLASSES[$activeClass] ?> — <?= $ctLabel ?>
    </h2>
    <span style="font-size:12px;color:var(--fg2)">Group: <strong><?= e($activeGroup) ?></strong></span>
  </div>
  <form method="post" style="padding:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_rates">
    <input type="hidden" name="mt5_group" value="<?= e($activeGroup) ?>">
    <input type="hidden" name="asset_class" value="<?= $activeClass ?>">
    <input type="hidden" name="commission_type" value="<?= $ctype ?>">
    <div class="table-wrap" style="margin:0">
    <table class="data-table" style="margin:0;font-size:12.5px">
    <thead><tr>
      <th>Level</th>
      <th>Rate (<?= $ctLabel ?>)</th>
      <th>Max Rate</th>
      <th style="text-align:center">Active</th>
    </tr></thead>
    <tbody>
    <?php foreach($levels as $lvl):
      $row = $currentRates[$activeClass][$ctype][$lvl] ?? null;
      $rate    = $row ? (float)$row->rate    : 0;
      $maxRate = $row ? (float)$row->max_rate : 0;
      $enabled = $row ? (int)$row->is_enabled : 0;
      $lc = ['var(--acc)','#10b981','#f59e0b','#8b5cf6','#ec4899','#06b6d4','#ef4444','#84cc16','#a78bfa','#fb7185'];
    ?>
    <tr>
      <td>
        <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:<?= $lc[($lvl-1)%count($lc)] ?>22;color:<?= $lc[($lvl-1)%count($lc)] ?>;font-size:11px;font-weight:700;border:1px solid <?= $lc[($lvl-1)%count($lc)] ?>55">L<?= $lvl ?></span>
      </td>
      <td>
        <input type="number" name="rate_<?= $lvl ?>" step="0.000001" min="0" value="<?= $rate > 0 ? number_format($rate,6,'.','') : '' ?>"
               class="form-control" style="width:110px;text-align:right;font-family:monospace"
               placeholder="0.00">
      </td>
      <td>
        <input type="number" name="max_rate_<?= $lvl ?>" step="0.000001" min="0" value="<?= $maxRate > 0 ? number_format($maxRate,6,'.','') : '' ?>"
               class="form-control" style="width:110px;text-align:right;font-family:monospace"
               placeholder="No limit">
        <div style="font-size:10px;color:var(--fg2);margin-top:2px">0 = no limit</div>
      </td>
      <td style="text-align:center">
        <label style="display:inline-flex;align-items:center;cursor:pointer;gap:6px">
          <input type="checkbox" name="enabled_<?= $lvl ?>" <?= $enabled ? 'checked' : '' ?> style="accent-color:var(--acc);width:16px;height:16px">
          <span style="font-size:11px;color:var(--fg2)">On</span>
        </label>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table>
    </div>
    <div style="padding:12px 14px;border-top:1px solid var(--bor);display:flex;justify-content:flex-end">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save <?= $ctLabel ?> Rates</button>
    </div>
  </form>
</div>
<?php endforeach; ?>

<!-- Summary: current rates for this group+class -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-table-list"></i>Full Rate Summary — <?= e($activeGroup) ?></h2></div>
  <div class="table-wrap"><table class="data-table" style="font-size:12px">
  <thead><tr><th>Asset Class</th><th>Type</th><?php foreach($levels as $l): ?><th style="text-align:center">L<?= $l ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach($ASSET_CLASSES as $cls=>$clsLabel): foreach($COMM_TYPES as $ct=>$ctLbl):
    $hasData = false;
    foreach($levels as $l) { if(isset($currentRates[$cls][$ct][$l]) && $currentRates[$cls][$ct][$l]->rate > 0) { $hasData=true; break; } }
    if (!$hasData) continue;
  ?>
  <tr>
    <td style="color:<?= $ASSET_COLORS[$cls]??'var(--fg)' ?>;font-weight:700"><?= $clsLabel ?></td>
    <td style="font-size:11px;color:var(--fg2)"><?= $ctLbl ?></td>
    <?php foreach($levels as $l):
      $r = $currentRates[$cls][$ct][$l] ?? null;
      $rate = $r ? (float)$r->rate : 0;
      $on   = $r ? (int)$r->is_enabled : 0;
    ?>
    <td style="text-align:center;font-size:11px">
      <?php if($rate > 0): ?>
      <span style="color:<?= $on?'#10b981':'#ef4444' ?>;font-weight:700"><?= number_format($rate,4) ?></span>
      <?php if(!$on): ?><span style="font-size:9px;color:#ef4444"> OFF</span><?php endif; ?>
      <?php else: ?><span style="opacity:.3">—</span><?php endif; ?>
    </td>
    <?php endforeach; ?>
  </tr>
  <?php endforeach; endforeach; ?>
  </tbody></table></div>
</div>

<?php else: ?>
<div class="card"><div style="padding:30px;text-align:center;color:var(--fg2)">
  <i class="fa-solid fa-percent" style="font-size:40px;margin-bottom:12px"></i>
  <div>Select an account group on the left to configure rates.</div>
</div></div>
<?php endif; ?>
</div>

</div><!-- /grid -->

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
