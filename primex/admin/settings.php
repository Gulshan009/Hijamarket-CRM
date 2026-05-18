﻿<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Settings';
$pageSection = 'settings';

$msg = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_rank_definitions') {
            // Update commission percentages for each rank
            $levels = $_POST['levels'] ?? [];
            foreach ($levels as $rankLevel => $data) {
                $rankLevel = (int)$rankLevel;
                $commPct   = max(0.0, (float)($data['commission_pct'] ?? 0));
                $minDep    = max(0.0, (float)($data['min_deposit'] ?? 0));
                $reqRefs   = max(1, (int)($data['direct_refs_required'] ?? 1));
                $reqRank   = isset($data['required_ref_rank']) && $data['required_ref_rank'] !== '' ? (int)$data['required_ref_rank'] : null;
                $label     = trim($data['label'] ?? '');
                pxAffect(
                    "UPDATE rank_definitions SET commission_pct=?, min_deposit=?, direct_refs_required=?,
                     required_ref_rank=?, label=?, updated_at=NOW() WHERE rank_level=?",
                    [$commPct, $minDep, $reqRefs, $reqRank, $label, $rankLevel]
                );
            }
            AuditLogger::log('update_rank_definitions', [], $admin->id);
            $msg = 'Rank definitions updated.';

        } elseif ($action === 'update_settings') {
            $keys = [
                'direct_commission_pct', 'withdrawal_multiplier', 'mt5_account_type_id',
                'mt5_primex_group', 'compounding_unlock_multiplier',
                'regular_user_share_pct', 'regular_company_share_pct',
                'profit_deduction_comment',
            ];
            foreach ($keys as $k) {
                if (isset($_POST[$k])) pxSettingSet($k, trim($_POST[$k]));
            }
            AuditLogger::log('update_settings', $_POST, $admin->id);
            $msg = 'Settings saved.';

        } elseif ($action === 'update_portal' && ($admin->role==='superadmin')) {
            $enabled = isset($_POST['primex_enabled']) ? '1' : '0';
            $theme   = preg_replace('/[^a-z0-9_-]/','', $_POST['portal_theme'] ?? 'default');
            $waNum   = preg_replace('/[^0-9+]/', '', $_POST['whatsapp_number'] ?? '');
              $waShow = isset($_POST['show_whatsapp_button']) ? '1' : '0';
              pxSettingSet('primex_enabled', $enabled);
              pxSettingSet('portal_theme', $theme);
              pxSettingSet('whatsapp_number', $waNum);
              pxSettingSet('show_whatsapp_button', $waShow);
            AuditLogger::log('update_portal', ['enabled'=>$enabled,'theme'=>$theme,'whatsapp'=>$waNum], $admin->id);
            $msg = 'Portal settings saved.';

        } elseif ($action === 'run_rank_refresh') {
            set_time_limit(120);
            $result = RankService::refreshAll();
            AuditLogger::log('run_rank_refresh', $result, $admin->id);
            $msg = 'Rank refresh complete. '.$result['users_updated'].' updates in '.$result['passes'].' passes.';
        }
    }
}

$rankDefs = pxRows("SELECT * FROM rank_definitions ORDER BY rank_level ASC");
$settings = [];
foreach (pxRows("SELECT setting_key, setting_value FROM px_settings") as $s) {
    $settings[$s->setting_key] = $s->setting_value;
}

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-sliders" style="color:var(--acc);margin-right:8px"></i>Settings</h1>
    <p>Rank definitions, commission rates, and system configuration</p>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Rank Refresh -->
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:8px"><i class="fa fa-rotate" style="color:var(--acc)"></i> Rank Refresh</h3>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">
    Recomputes ranks for ALL active users (multiple passes to handle dependent ranks).
    Run during off-peak hours for large user bases.
  </p>
  <form method="POST" onsubmit="return confirm('Recompute ALL user ranks? This may take a moment.')">
    <?=px_csrf_field()?><input type="hidden" name="action" value="run_rank_refresh">
    <button type="submit" class="btn btn-info"><i class="fa fa-rotate"></i> Run Rank Refresh</button>
  </form>
</div>

<!-- Rank Definitions -->
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-crown" style="color:var(--acc)"></i> Rank Definitions</h3>
  <form method="POST">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="update_rank_definitions">
    <div style="overflow-x:auto">
    <table>
      <thead>
        <tr>
          <th>Rank</th><th>Label</th><th>Min Direct Refs</th>
          <th>Min Deposit ($)</th><th>Required Ref Rank</th><th>Commission %</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach($rankDefs as $rd): ?>
      <tr>
        <td><span class="badge badge-primary">Rank <?=$rd->rank_level?></span></td>
        <td><input type="text" name="levels[<?=$rd->rank_level?>][label]" value="<?=e($rd->label)?>" class="form-control" style="min-width:100px"></td>
        <td><input type="number" name="levels[<?=$rd->rank_level?>][direct_refs_required]" value="<?=$rd->direct_refs_required?>" class="form-control" style="max-width:80px" min="1"></td>
        <td><input type="number" name="levels[<?=$rd->rank_level?>][min_deposit]" value="<?=$rd->min_deposit?>" class="form-control" style="max-width:100px" step="0.01" min="0"></td>
        <td>
          <select name="levels[<?=$rd->rank_level?>][required_ref_rank]" class="form-control" style="min-width:120px">
            <option value="">None (base rank)</option>
            <?php for($r=1;$r<=PX_MAX_RANK;$r++): ?>
            <option value="<?=$r?>" <?=((int)$rd->required_ref_rank===$r)?'selected':''?>>Rank <?=$r?></option>
            <?php endfor;?>
          </select>
        </td>
        <td>
          <input type="number" name="levels[<?=$rd->rank_level?>][commission_pct]" value="<?=$rd->commission_pct?>"
                 class="form-control" style="max-width:90px" step="0.01" min="0" max="100">
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <div style="margin-top:14px">
      <button type="submit" class="btn btn-primary"><i class="fa fa-floppy-disk"></i> Save Rank Definitions</button>
    </div>
  </form>
</div>

<?php if(($admin->role??'')==='superadmin'): ?>
<!-- Portal Control (Superadmin only) -->
<div class="card" style="margin-bottom:20px;border-color:rgba(248,113,113,.25)">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:4px"><i class="fa fa-toggle-on" style="color:#f87171"></i> Portal Control <span class="badge badge-danger" style="margin-left:8px;font-size:10px">Superadmin</span></h3>
  <p style="font-size:12px;color:var(--fg2);margin-bottom:16px">Enable or completely disable the PrimeX portal for all users. When disabled, the portal link is hidden in the client sidebar and users cannot access any user-facing PrimeX pages. Admins can always access the admin panel.</p>
  <form method="POST">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="update_portal">
    <div class="grid-2col" style="align-items:end;gap:20px">
      <div class="form-group" style="margin:0">
        <label class="form-label">Portal Status</label>
        <label style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:10px;cursor:pointer">
          <input type="checkbox" name="primex_enabled" value="1" <?=($settings['primex_enabled']??'1')==='1'?'checked':''?>
                 style="width:18px;height:18px;accent-color:var(--acc);cursor:pointer">
          <span style="font-size:13px;font-weight:600;color:var(--fg)">
            <?=($settings['primex_enabled']??'1')==='1'?'<span style="color:#34d399"><i class="fa fa-circle-check"></i> Portal is Enabled</span>':'<span style="color:#f87171"><i class="fa fa-circle-xmark"></i> Portal is Disabled</span>'?>
          </span>
        </label>
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label">Portal Theme <small>(applied to all PrimeX pages)</small></label>
        <select name="portal_theme" class="form-control">
          <?php
          $themes = ['default'=>'Default (Blue/Dark)','emerald'=>'Midnight Emerald','rose'=>'Neon Rose','light'=>'Light Mode','marigold'=>'Marigold Yellow'];
          $curTheme = $settings['portal_theme'] ?? 'default';
          foreach($themes as $tk=>$tl): ?>
          <option value="<?=$tk?>" <?=$curTheme===$tk?'selected':''?>><?=e($tl)?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="margin:0;grid-column:1/-1">
        <label class="form-label"><i class="fa-brands fa-whatsapp" style="color:#25D366"></i> WhatsApp Support Number <small style="font-weight:400;color:var(--fg3)">(with country code, e.g. +971501234567)</small></label>
        <input type="text" name="whatsapp_number" class="form-control" placeholder="+971501234567" value="<?=e($settings['whatsapp_number']??'')?>">
        <div style="margin-top:6px">
          <label style="font-weight:400;font-size:13px"><input type="checkbox" name="show_whatsapp_button" value="1" <?= ($settings['show_whatsapp_button']??'1')==='1'?'checked':'' ?>> Show WhatsApp button in user panel</label>
        </div>
        <div style="font-size:11px;color:var(--fg3);margin-top:4px">A floating WhatsApp button appears on all user portal pages. Leave blank to hide it.</div>
      </div>
    </div>
    <div style="margin-top:14px">
      <button type="submit" class="btn btn-danger"><i class="fa fa-floppy-disk"></i> Save Portal Settings</button>
    </div>
  </form>
</div>
<?php endif; ?>

<!-- General Settings -->
<div class="card">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-gear" style="color:var(--acc)"></i> General Settings</h3>
  <form method="POST">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="update_settings">
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px">
      <div class="form-group">
        <label class="form-label">Direct Commission % <small>(on referee deposit)</small></label>
        <input type="number" name="direct_commission_pct" value="<?=e($settings['direct_commission_pct']??'5')?>"
               class="form-control" step="0.01" min="0" max="100">
      </div>
      <div class="form-group">
        <label class="form-label">Withdrawal Multiplier <small>(max = X Ã— initial deposit)</small></label>
        <input type="number" name="withdrawal_multiplier" value="<?=e($settings['withdrawal_multiplier']??'2')?>"
               class="form-control" step="0.01" min="1">
      </div>
      <div class="form-group">
        <label class="form-label">MT5 Account Type ID <small>(CRM account_types.id)</small></label>
        <input type="number" name="mt5_account_type_id" value="<?=e($settings['mt5_account_type_id']??'')?>"
               class="form-control" min="1" placeholder="Optional">
      </div>
      <div class="form-group">
        <label class="form-label">MT5 Group <small style="color:#f87171">*Required for account creation</small></label>
        <input type="text" name="mt5_primex_group" value="<?=e($settings['mt5_primex_group']??'')?>"
               class="form-control" placeholder="e.g. real\USD\PrimeX" style="<?=empty($settings['mt5_primex_group']??'') ? 'border-color:#f87171' : ''?>">
        <div style="font-size:11px;color:var(--fg3);margin-top:4px">The MT5 server group name for new PrimeX accounts. Must match exactly (case-sensitive).</div>
        <?php if(empty($settings['mt5_primex_group']??'')): ?>
        <div style="font-size:12px;color:#f87171;margin-top:4px"><i class="fa fa-triangle-exclamation"></i> Not configured  -  users cannot open new MT5 accounts until this is set.</div>
        <?php endif; ?>
      </div>
      <div class="form-group">
        <label class="form-label">Compounding Unlock Multiplier <small>(unlock at X Ã— principal)</small></label>
        <input type="number" name="compounding_unlock_multiplier" value="<?=e($settings['compounding_unlock_multiplier']??'2')?>"
               class="form-control" step="0.01" min="1">
      </div>
      <div class="form-group">
        <label class="form-label">Regular User Share % <small>(user's portion of deducted profit)</small></label>
        <input type="number" name="regular_user_share_pct" value="<?=e($settings['regular_user_share_pct']??'50')?>"
               class="form-control" step="0.01" min="0" max="100">
      </div>
      <div class="form-group">
        <label class="form-label">Regular Company Share % <small>(company portion; auto = 100 âˆ' user%)</small></label>
        <input type="number" name="regular_company_share_pct" value="<?=e($settings['regular_company_share_pct']??'50')?>"
               class="form-control" step="0.01" min="0" max="100">
      </div>
      <div class="form-group">
        <label class="form-label">Profit Deduction MT5 Comment</label>
        <input type="text" name="profit_deduction_comment" value="<?=e($settings['profit_deduction_comment']??'PrimeX Profit Distribution')?>"
               class="form-control" placeholder="PrimeX Profit Distribution">
      </div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa fa-floppy-disk"></i> Save Settings</button>
  </form>
</div>


<?php include __DIR__.'/_layout_end.php'; ?>
