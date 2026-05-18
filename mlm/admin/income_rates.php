<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Income Rates';
$pageSection = 'income_rates';
$ok = $err = '';
$activeTab = $_GET['tab'] ?? 'level';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    global $mlm_db;
    $mlm_db->beginTransaction();
    try {
        for ($lvl = 1; $lvl <= MLM_MAX_LEVELS; $lvl++) {
            $old = mlmRow("SELECT * FROM mlm_income_rates WHERE level=?", [$lvl]);
            $data = [
                'level_income_pct'           => (float)($_POST['level_pct'][$lvl] ?? 0) / 100,
                'level_income_indirect_pct'  => (float)($_POST['level_indirect_pct'][$lvl] ?? 0) / 100,
                'booster_pct'                => (float)($_POST['booster_pct'][$lvl] ?? 10) / 100,
                'booster_ref_threshold'      => (int)($_POST['booster_refs'][$lvl] ?? 2),
                'booster_days_window'        => (int)($_POST['booster_days'][$lvl] ?? 15),
                'matching_volume_threshold'  => (float)($_POST['match_vol'][$lvl] ?? 0),
                'matching_pct'               => (float)($_POST['match_pct'][$lvl] ?? 0) / 100,
            ];
            mlmAffect(
                "INSERT INTO mlm_income_rates
                 (level, level_income_pct, level_income_indirect_pct, booster_pct, booster_ref_threshold, booster_days_window, matching_volume_threshold, matching_pct)
                 VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
                 level_income_pct=VALUES(level_income_pct),
                 level_income_indirect_pct=VALUES(level_income_indirect_pct),
                 booster_pct=VALUES(booster_pct), booster_ref_threshold=VALUES(booster_ref_threshold),
                 booster_days_window=VALUES(booster_days_window),
                 matching_volume_threshold=VALUES(matching_volume_threshold),
                 matching_pct=VALUES(matching_pct)",
                [$lvl, ...array_values($data)]
            );
            AuditLogger::log('update_income_rates', 'mlm_income_rates', $lvl,
                $old ? (array)$old : null, $data
            );
        }
        // FD Referral rate (stored in mlm_settings, not per-level)
        if (isset($_POST['fd_referral_pct'])) {
            $fdPct = max(0, min(100, (float)$_POST['fd_referral_pct'])) / 100;
            mlmAffect(
                "INSERT INTO mlm_settings (setting_key, setting_value) VALUES ('fd_referral_pct',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)",
                [number_format($fdPct, 4, '.', '')]
            );
        }
        $mlm_db->commit();
        $ok = 'Income rates saved.';
    } catch (Exception $e) {
        $mlm_db->rollBack();
        $err = $e->getMessage();
    }
}

$rates = mlmRows("SELECT * FROM mlm_income_rates ORDER BY level");
$ratesByLevel = [];
foreach ($rates as $r) $ratesByLevel[(int)$r->level] = $r;

// Ensure all 20 levels exist with defaults
for ($i=1;$i<=20;$i++) {
    if (!isset($ratesByLevel[$i])) {
        $ratesByLevel[$i] = (object)['level'=>$i,'level_income_pct'=>0.01,'level_income_indirect_pct'=>0.005,'booster_pct'=>0.10,'booster_ref_threshold'=>2,'booster_days_window'=>15,'matching_volume_threshold'=>0,'matching_pct'=>0];
    }
}

$fdReferralPct = (float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='fd_referral_pct'") ?? 0.05);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Income Rates</h1><p>Configure commission rates for all 4 income types</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<!-- Direct Income Info (hardcoded) -->
<div class="card" style="margin-bottom:20px;border-color:rgba(108,140,255,.2)">
  <h3 style="font-size:14px;font-weight:600;margin-bottom:10px"><i class="fa fa-lock" style="color:var(--acc)"></i> Direct Income — Fixed Distribution (not editable)</h3>
  <div style="display:flex;gap:16px;flex-wrap:wrap">
    <?php foreach([['L1 (Direct Referrer)','2%'],['L2 Upline','1%'],['L3 Upline','0.5%'],['L4 Upline','0.5%']] as [$l,$p]): ?>
    <div style="background:rgba(108,140,255,.08);border:1px solid rgba(108,140,255,.15);border-radius:10px;padding:10px 16px;text-align:center">
      <div style="font-size:11px;color:var(--fg2)"><?=$l?></div>
      <div style="font-size:18px;font-weight:700;color:var(--acc)"><?=$p?></div>
    </div>
    <?php endforeach; ?>
    <div style="align-self:center;color:var(--fg2);font-size:13px">= 4% total per transaction</div>
  </div>
</div>

<!-- Tabs -->
<div style="display:flex;gap:4px;margin-bottom:16px;border-bottom:1px solid var(--bor);padding-bottom:0">
  <?php foreach(['level'=>'Level Income','booster'=>'Booster Income','fd_referral'=>'FD Referral Income'] as $t=>$l): ?>
  <a href="?tab=<?=$t?>" style="padding:8px 18px;border-radius:8px 8px 0 0;font-size:13px;text-decoration:none;font-weight:500;<?=$activeTab===$t?'background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc);border-bottom:none':'color:var(--fg2)'?>"><?=$l?></a>
  <?php endforeach; ?>
</div>

<form method="POST">
  <?=csrf_field()?>

  <?php if($activeTab==='level'): ?>
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Level Income — % per depth position in upline chain</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save</button>
    </div>
    <div style="padding:10px 18px;font-size:12px;color:var(--fg2);background:rgba(108,140,255,.04);border-bottom:1px solid var(--bor)">
      <i class="fa fa-info-circle" style="color:var(--acc)"></i>
      When a user earns cashback or CT profit, each position in their upline chain (depth 1–20) receives this % of the earning.
      Depth 1 = direct referrer, Depth 2 = referrer's referrer, etc.
    </div>
    <table>
      <thead><tr><th>Depth</th><th>Rate %</th><th style="color:var(--fg2);font-weight:400;font-size:12px">Description</th></tr></thead>
      <tbody>
      <?php for($lvl=1;$lvl<=MLM_MAX_LEVELS;$lvl++): $r=$ratesByLevel[$lvl]; ?>
      <tr>
        <td><span class="badge badge-info">Depth <?=$lvl?></span><?php if($lvl===1):?> <span style="font-size:11px;color:var(--fg2)">(Direct Referrer)</span><?php endif;?></td>
        <td><div style="display:flex;align-items:center;gap:4px">
          <input type="number" name="level_pct[<?=$lvl?>]" class="form-control" style="width:90px" min="0" max="100" step="0.01" value="<?=round((float)$r->level_income_pct*100,2)?>">
          <span style="color:var(--fg2)">%</span></div></td>
        <td style="color:var(--fg2);font-size:12px"><?=$lvl===1?'Direct sponsor of the earner':'Upline position '.$lvl.' from the earner'?></td>
      </tr>
      <?php endfor; ?>
      </tbody>
    </table>
  </div>

  <?php elseif($activeTab==='booster'): ?>
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Booster Income — per level config</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save</button>
    </div>
    <table>
      <thead><tr><th>Level</th><th>Booster %</th><th>Min Refs</th><th>Days Window</th></tr></thead>
      <tbody>
      <?php for($lvl=1;$lvl<=MLM_MAX_LEVELS;$lvl++): $r=$ratesByLevel[$lvl]; ?>
      <tr>
        <td><span class="badge badge-orange">L<?=$lvl?></span></td>
        <td><div style="display:flex;align-items:center;gap:4px">
          <input type="number" name="booster_pct[<?=$lvl?>]" class="form-control" style="width:80px" min="0" max="100" step="0.1" value="<?=round((float)$r->booster_pct*100,1)?>">
          <span style="color:var(--fg2)">%</span></div></td>
        <td><input type="number" name="booster_refs[<?=$lvl?>]" class="form-control" style="width:80px" min="1" value="<?=(int)$r->booster_ref_threshold?>"></td>
        <td><input type="number" name="booster_days[<?=$lvl?>]" class="form-control" style="width:80px" min="1" value="<?=(int)$r->booster_days_window?>"></td>
        <!-- Keep other fields in hidden inputs -->
        <input type="hidden" name="level_pct[<?=$lvl?>]" value="<?=round((float)$r->level_income_pct*100,2)?>">
      </tr>
      <?php endfor; ?>
      </tbody>
    </table>
  </div>

  <?php elseif($activeTab==='matching'): ?>
  <!-- Per-Transaction Matching Income has been disabled -->
  <div class="alert alert-warning"><i class="fa fa-info-circle"></i> Per-Transaction Matching Income is disabled in this system. Binary Matching Income (admin batch) is still available via the <a href="matching_income.php" style="color:var(--acc)">Matching Income</a> page.</div>
  <?php endif; ?>

  <?php if($activeTab==='fd_referral'): ?>
  <div class="card" style="max-width:540px">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-landmark" style="color:#f59e0b"></i> FD Referral Income</h3>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:18px;line-height:1.6">
      When a user makes a <strong>Fixed Deposit</strong> investment, their direct referrer (L1 only)
      earns a flat percentage of the FD amount. This is paid immediately to the referrer's
      wallet balance as a pending commission.
    </p>
    <div style="background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:10px;padding:14px 18px;margin-bottom:18px">
      <div style="font-size:12px;color:var(--muted);margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px">Current Rate</div>
      <div style="font-size:28px;font-weight:700;color:#f59e0b"><?=round($fdReferralPct*100,2)?>%</div>
      <div style="font-size:12px;color:var(--fg2);margin-top:4px">of FD amount → direct referrer's wallet</div>
    </div>
    <div class="form-group">
      <label class="form-label">FD Referral Rate (%)</label>
      <div style="display:flex;align-items:center;gap:8px">
        <input type="number" name="fd_referral_pct" class="form-control" style="width:120px"
               min="0" max="100" step="0.01" value="<?=round($fdReferralPct*100,2)?>">
        <span style="color:var(--fg2);font-size:13px">% of FD amount to direct referrer</span>
      </div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Rate</button>
  </div>
  <?php endif; ?>
</form>
<?php include __DIR__.'/_layout_end.php'; ?>
