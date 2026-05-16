<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Service Configuration';
$pageSection = 'service_config';
$ok = $err = '';
$activeTab = $_GET['tab'] ?? 'solar';
$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {

    // ---- Solar packages ----
    if ($action === 'solar_save') {
        global $mlm_db;
        $solarSvcId = (int)mlmVal("SELECT id FROM mlm_services WHERE service_type='solar'");
        foreach ($_POST['pkg'] ?? [] as $pkgId => $d) {
            if ($pkgId === 'new') {
                if (!empty($d['name']) && (float)$d['min'] > 0) {
                    mlmAffect("INSERT INTO mlm_service_packages (service_id,name,min_amount,max_amount,roi_pct,duration_months,is_active)
                               VALUES (?,?,?,?,?,?,1)",
                        [$solarSvcId,$d['name'],(float)$d['min'],(float)$d['max'],(float)$d['roi']/100,(int)$d['months']]);
                    AuditLogger::log('create_solar_package','mlm_service_packages',null,null,$d);
                }
            } else {
                $old = mlmRow("SELECT * FROM mlm_service_packages WHERE id=? AND service_id=?",[$pkgId,$solarSvcId]);
                if ($old) {
                    mlmAffect("UPDATE mlm_service_packages SET name=?,min_amount=?,max_amount=?,roi_pct=?,duration_months=?,is_active=? WHERE id=?",
                        [$d['name'],(float)$d['min'],(float)$d['max'],(float)$d['roi']/100,(int)$d['months'],(int)isset($d['active']),$pkgId]);
                    AuditLogger::log('update_solar_package','mlm_service_packages',$pkgId,(array)$old,$d);
                }
            }
        }
        $ok = 'Solar packages saved.';
    }

    elseif ($action === 'solar_delete') {
        $id = (int)($_POST['delete_id'] ?? 0);
        $solarSvcId = (int)mlmVal("SELECT id FROM mlm_services WHERE service_type='solar'");
        $old = mlmRow("SELECT * FROM mlm_service_packages WHERE id=? AND service_id=?",[$id,$solarSvcId]);
        if ($old) {
            mlmAffect("DELETE FROM mlm_service_packages WHERE id=?",[$id]);
            AuditLogger::log('delete_solar_package','mlm_service_packages',$id,(array)$old,null);
            $ok = 'Package deleted.';
        }
    }

    // ---- Fixed deposit periods ----
    elseif ($action === 'fd_save') {
        foreach ($_POST['fd'] ?? [] as $fdId => $d) {
            if ($fdId === 'new') {
                if ($d['months'] > 0) {
                    mlmAffect("INSERT INTO mlm_fixed_periods (months,roi_pct,is_active) VALUES (?,?,1)",
                        [(int)$d['months'],(float)$d['roi']]);
                    AuditLogger::log('create_fd_period','mlm_fixed_periods',null,null,$d);
                }
            } else {
                $old = mlmRow("SELECT * FROM mlm_fixed_periods WHERE id=?",[$fdId]);
                if ($old) {
                    mlmAffect("UPDATE mlm_fixed_periods SET months=?,roi_pct=?,is_active=? WHERE id=?",
                        [(int)$d['months'],(float)$d['roi'],(int)isset($d['active']),$fdId]);
                    AuditLogger::log('update_fd_period','mlm_fixed_periods',$fdId,(array)$old,$d);
                }
            }
        }
        $ok = 'Fixed deposit periods saved.';
    }

    // ---- Property packages ----
    elseif ($action === 'property_save') {
        global $mlm_db;
        $propSvcId = (int)mlmVal("SELECT id FROM mlm_services WHERE service_type='property'");
        if (!$propSvcId) {
            $propSvcId = mlmExec("INSERT INTO mlm_services (service_type, name, is_active) VALUES ('property','Property Investment',1)");
        }
        foreach ($_POST['pkg'] ?? [] as $pkgId => $d) {
            if ($pkgId === 'new') {
                if (!empty($d['name']) && (float)$d['min'] > 0) {
                    mlmAffect("INSERT INTO mlm_service_packages (service_id,name,min_amount,max_amount,roi_pct,duration_months,is_active)
                               VALUES (?,?,?,?,?,?,1)",
                        [$propSvcId,$d['name'],(float)$d['min'],(float)$d['max'],(float)$d['roi']/100,(int)$d['months']]);
                    AuditLogger::log('create_property_package','mlm_service_packages',null,null,$d);
                }
            } else {
                $old = mlmRow("SELECT * FROM mlm_service_packages WHERE id=? AND service_id=?",[$pkgId,$propSvcId]);
                if ($old) {
                    mlmAffect("UPDATE mlm_service_packages SET name=?,min_amount=?,max_amount=?,roi_pct=?,duration_months=?,is_active=? WHERE id=?",
                        [$d['name'],(float)$d['min'],(float)$d['max'],(float)$d['roi']/100,(int)$d['months'],(int)isset($d['active']),$pkgId]);
                    AuditLogger::log('update_property_package','mlm_service_packages',$pkgId,(array)$old,$d);
                }
            }
        }
        $ok = 'Property packages saved.';
    }

    elseif ($action === 'property_delete') {
        $id = (int)($_POST['delete_id'] ?? 0);
        $propSvcId = (int)mlmVal("SELECT id FROM mlm_services WHERE service_type='property'");
        $old = mlmRow("SELECT * FROM mlm_service_packages WHERE id=? AND service_id=?",[$id,$propSvcId]);
        if ($old) {
            mlmAffect("DELETE FROM mlm_service_packages WHERE id=?",[$id]);
            AuditLogger::log('delete_property_package','mlm_service_packages',$id,(array)$old,null);
            $ok = 'Package deleted.';
        }
    }

    // ---- General service settings ----
    elseif ($action === 'settings_save') {
        // Solar cashback rate → stored directly in mlm_services
        $solarRate = max(0, min(1, (float)($_POST['solar_cashback_rate'] ?? 4) / 100));
        $oldSolarRate = mlmVal("SELECT cashback_rate FROM mlm_services WHERE service_type='solar'");
        mlmAffect("UPDATE mlm_services SET cashback_rate=? WHERE service_type='solar'", [$solarRate]);
        AuditLogger::log('update_setting','mlm_services',null,['solar_cashback_rate'=>$oldSolarRate],['solar_cashback_rate'=>$solarRate]);

        $map = [
            'property_cashback_rate'       => 'property_cashback_rate',
            'copy_trading_withdrawal_multi' => 'copy_trading_withdrawal_multiplier',
            'direct_income_total_pct'      => 'direct_income_total_pct',
        ];
        foreach ($map as $post => $key) {
            $val = (float)($_POST[$post] ?? 0);
            if ($post !== 'copy_trading_withdrawal_multi') $val /= 100;
            $old = mlmSetting($key);
            mlmSettingSet($key, $val);
            AuditLogger::log('update_setting','mlm_settings',null,$old,$val);
        }
        $ok = 'Settings saved.';
    }

    // ---- Payment details ----
    elseif ($action === 'payment_save') {
        $instructions = trim($_POST['payment_instructions'] ?? '');
        $methods      = trim($_POST['payment_methods'] ?? '');
        $old_i = mlmSetting('payment_instructions');
        $old_m = mlmSetting('payment_methods');
        mlmSettingSet('payment_instructions', $instructions);
        mlmSettingSet('payment_methods', $methods);
        AuditLogger::log('update_setting','mlm_settings',null,
            ['payment_instructions'=>$old_i,'payment_methods'=>$old_m],
            ['payment_instructions'=>$instructions,'payment_methods'=>$methods]);
        $ok = 'Payment details saved.';
    }
}

$solarPkgs    = mlmRows("SELECT p.* FROM mlm_service_packages p JOIN mlm_services s ON s.id=p.service_id WHERE s.service_type='solar' ORDER BY p.min_amount");
$fdPeriods    = mlmRows("SELECT * FROM mlm_fixed_periods ORDER BY months");
$propertyPkgs = mlmRows("SELECT p.* FROM mlm_service_packages p JOIN mlm_services s ON s.id=p.service_id WHERE s.service_type='property' ORDER BY p.min_amount");
$solarCbRate       = (float)(mlmVal("SELECT cashback_rate FROM mlm_services WHERE service_type='solar'") ?? 0.04) * 100;
$propertyCbRate    = (float)mlmSetting('property_cashback_rate') * 100;
$ctMulti           = (float)mlmSetting('copy_trading_withdrawal_multiplier') ?: 2.0;
$directPct         = (float)mlmSetting('direct_income_total_pct') * 100;
$payInstructions   = mlmSetting('payment_instructions');
$payMethods        = mlmSetting('payment_methods') ?: 'Bank Transfer,USDT (TRC20),USDT (ERC20)';

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Service Configuration</h1><p>Solar packages, fixed deposit periods, and service-level settings</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<div style="display:flex;gap:4px;margin-bottom:16px;border-bottom:1px solid var(--bor)">
  <?php foreach(['solar'=>'Solar Packages','fd'=>'Fixed Deposit','property'=>'Property Packages','settings'=>'Settings','payment'=>'Payment Details'] as $t=>$l): ?>
  <a href="?tab=<?=$t?>" style="padding:8px 18px;border-radius:8px 8px 0 0;font-size:13px;text-decoration:none;font-weight:500;<?=$activeTab===$t?'background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc);border-bottom:none':'color:var(--fg2)'?>"><?=$l?></a>
  <?php endforeach; ?>
</div>

<?php if ($activeTab === 'solar'): ?>
<form method="POST">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="solar_save">
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Solar Investment Packages</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save All</button>
    </div>
    <table>
      <thead><tr><th>Name</th><th>Min ($)</th><th>Max ($)</th><th>ROI %</th><th>Months</th><th>Active</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($solarPkgs as $p): ?>
      <tr>
        <td><input type="text" name="pkg[<?=$p->id?>][name]" class="form-control form-control-sm" value="<?=e($p->name)?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][min]" class="form-control form-control-sm" style="width:100px" value="<?=(float)$p->min_amount?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][max]" class="form-control form-control-sm" style="width:100px" value="<?=(float)$p->max_amount?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][roi]" class="form-control form-control-sm" style="width:80px" step="0.01" value="<?=round((float)$p->roi_pct*100,2)?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][months]" class="form-control form-control-sm" style="width:70px" value="<?=(int)$p->duration_months?>"></td>
        <td><input type="checkbox" name="pkg[<?=$p->id?>][active]" <?=$p->is_active?'checked':''?>></td>
        <td>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this package?')">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="solar_delete">
            <input type="hidden" name="delete_id" value="<?=$p->id?>">
            <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-trash"></i></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <!-- New row -->
      <tr style="background:rgba(108,140,255,.04)">
        <td><input type="text" name="pkg[new][name]" class="form-control form-control-sm" placeholder="New package name"></td>
        <td><input type="number" name="pkg[new][min]" class="form-control form-control-sm" style="width:100px" placeholder="0"></td>
        <td><input type="number" name="pkg[new][max]" class="form-control form-control-sm" style="width:100px" placeholder="0"></td>
        <td><input type="number" name="pkg[new][roi]" class="form-control form-control-sm" style="width:80px" step="0.01" placeholder="0"></td>
        <td><input type="number" name="pkg[new][months]" class="form-control form-control-sm" style="width:70px" value="12"></td>
        <td><input type="checkbox" name="pkg[new][active]" checked></td>
        <td><span style="color:var(--fg2);font-size:12px">New</span></td>
      </tr>
      </tbody>
    </table>
  </div>
</form>

<?php elseif ($activeTab === 'fd'): ?>
<form method="POST">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="fd_save">
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Fixed Deposit Periods</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save All</button>
    </div>
    <table>
      <thead><tr><th>Months</th><th>ROI %</th><th>Monthly ROI %</th><th>Active</th></tr></thead>
      <tbody>
      <?php foreach ($fdPeriods as $p): ?>
      <tr>
        <td><?=(int)$p->months?> months<input type="hidden" name="fd[<?=$p->id?>][months]" value="<?=(int)$p->months?>"></td>
        <td><input type="number" name="fd[<?=$p->id?>][roi]" class="form-control form-control-sm" style="width:90px" step="0.01" value="<?=round((float)$p->roi_pct,2)?>"></td>
        <td style="color:var(--fg2);font-size:12px"><?=round((float)$p->monthly_roi_pct,4)?>%/mo</td>
        <td><input type="checkbox" name="fd[<?=$p->id?>][active]" <?=$p->is_active?'checked':''?>></td>
      </tr>
      <?php endforeach; ?>
      <tr style="background:rgba(108,140,255,.04)">
        <td><input type="number" name="fd[new][months]" class="form-control form-control-sm" style="width:80px" placeholder="months"></td>
        <td><input type="number" name="fd[new][roi]" class="form-control form-control-sm" style="width:90px" step="0.01" placeholder="0"></td>
        <td colspan="2"><span style="color:var(--fg2);font-size:12px">New period</span></td>
      </tr>
      </tbody>
    </table>
  </div>
</form>

<?php elseif ($activeTab === 'property'): ?>
<form method="POST">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="property_save">
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Property Investment Packages</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save All</button>
    </div>
    <table>
      <thead><tr><th>Name</th><th>Min ($)</th><th>Max ($)</th><th>Cashback %</th><th>Months</th><th>Active</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($propertyPkgs as $p): ?>
      <tr>
        <td><input type="text" name="pkg[<?=$p->id?>][name]" class="form-control form-control-sm" value="<?=e($p->name)?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][min]" class="form-control form-control-sm" style="width:100px" value="<?=(float)$p->min_amount?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][max]" class="form-control form-control-sm" style="width:100px" value="<?=(float)$p->max_amount?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][roi]" class="form-control form-control-sm" style="width:80px" step="0.01" value="<?=round((float)$p->roi_pct*100,2)?>"></td>
        <td><input type="number" name="pkg[<?=$p->id?>][months]" class="form-control form-control-sm" style="width:70px" value="<?=(int)$p->duration_months?>"></td>
        <td><input type="checkbox" name="pkg[<?=$p->id?>][active]" <?=$p->is_active?'checked':''?>></td>
        <td>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this package?')">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="property_delete">
            <input type="hidden" name="delete_id" value="<?=$p->id?>">
            <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-trash"></i></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <!-- New row -->
      <tr style="background:rgba(108,140,255,.04)">
        <td><input type="text" name="pkg[new][name]" class="form-control form-control-sm" placeholder="New package name"></td>
        <td><input type="number" name="pkg[new][min]" class="form-control form-control-sm" style="width:100px" placeholder="0"></td>
        <td><input type="number" name="pkg[new][max]" class="form-control form-control-sm" style="width:100px" placeholder="0"></td>
        <td><input type="number" name="pkg[new][roi]" class="form-control form-control-sm" style="width:80px" step="0.01" placeholder="0"></td>
        <td><input type="number" name="pkg[new][months]" class="form-control form-control-sm" style="width:70px" value="12"></td>
        <td><input type="checkbox" name="pkg[new][active]" checked></td>
        <td><span style="color:var(--fg2);font-size:12px">New</span></td>
      </tr>
      </tbody>
    </table>
  </div>
</form>

<?php elseif ($activeTab === 'settings'): ?>
<form method="POST">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="settings_save">
  <div class="card" style="max-width:540px">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:18px">General Service Settings</h3>
    <div class="form-group">
      <label>Solar Monthly Cashback Rate</label>
      <div style="display:flex;align-items:center;gap:6px">
        <input type="number" name="solar_cashback_rate" class="form-control" style="width:110px" step="0.01" min="0" max="100" value="<?=round($solarCbRate,2)?>">
        <span style="color:var(--fg2)">%</span>
      </div>
      <small class="form-text">Monthly cashback percentage for Solar investments (e.g. 4 = 4%). Subject to 100% cap on original investment.</small>
    </div>
    <div class="form-group">
      <label>Direct Income Total % (per transaction)</label>
      <div style="display:flex;align-items:center;gap:6px">
        <input type="number" name="direct_income_total_pct" class="form-control" style="width:110px" step="0.01" value="<?=round($directPct,2)?>">
        <span style="color:var(--fg2)">%</span>
      </div>
      <small class="form-text">Split 2/1/0.5/0.5 across 4 levels. Changing this only affects CommissionProcessor logic if you also update DirectIncomeCalculator constants.</small>
    </div>
    <div class="form-group">
      <label>Property Cashback Rate</label>
      <div style="display:flex;align-items:center;gap:6px">
        <input type="number" name="property_cashback_rate" class="form-control" style="width:110px" step="0.01" value="<?=round($propertyCbRate,2)?>">
        <span style="color:var(--fg2)">%</span>
      </div>
      <small class="form-text">Annual cashback rate on property investments. Subject to 100% cap on original investment.</small>
    </div>
    <div class="form-group">
      <label>Copy Trading Withdrawal Multiplier</label>
      <input type="number" name="copy_trading_withdrawal_multi" class="form-control" style="width:110px" step="0.1" min="1" value="<?=(float)$ctMulti?>">
      <small class="form-text">e.g. 2 = max withdrawal = 2× initial deposit (profit only above that cap).</small>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Settings</button>
  </div>
</form>

<?php elseif ($activeTab === 'payment'): ?>
<form method="POST">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="payment_save">
  <div class="card" style="max-width:600px">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:6px">Payment Details &amp; Instructions</h3>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:20px">This text is shown to users on the investment page so they know where to send their payment.</p>

    <div class="form-group">
      <label>Payment Methods (comma-separated, shown in dropdown)</label>
      <input type="text" name="payment_methods" class="form-control" value="<?=e($payMethods)?>" placeholder="Bank Transfer,USDT (TRC20),USDT (ERC20)">
      <small class="form-text">These appear as options in the user's investment form.</small>
    </div>

    <div class="form-group">
      <label>Payment Instructions / Account Details</label>
      <textarea name="payment_instructions" class="form-control" rows="10"
        placeholder="Example:
Bank Transfer:
  Bank: XYZ Bank
  Account Name: Company Ltd
  Account No: 1234567890
  SWIFT/IFSC: ABC123

USDT TRC20:
  Address: TXxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx

USDT ERC20:
  Address: 0xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxAbcd

Please include your registered email as the payment note/memo."><?=htmlspecialchars($payInstructions)?></textarea>
      <small class="form-text">Plain text. Use line breaks for formatting. Shown in a styled box on the investment form.</small>
    </div>

    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Payment Details</button>
  </div>
</form>
<?php endif; ?>
<?php include __DIR__.'/_layout_end.php'; ?>
