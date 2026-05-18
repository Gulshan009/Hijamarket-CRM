<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Helper: get setting value with default ───────────────────────────────────
function ctSetting(string $key, string $default = ''): string {
    $v = dbVal("SELECT svalue FROM ct_settings WHERE skey=?", [$key]);
    return $v !== false && $v !== null ? (string)$v : $default;
}

function ctSave(string $key, string $value): void {
    dbAffect(
        "INSERT INTO ct_settings (skey, svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)",
        [$key, $value]
    );
}

// ── POST ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $msg = 'CSRF error'; $msgType = 'danger'; goto RENDER; }
    $act = $_POST['action'] ?? '';

    if ($act === 'save_subscription_controls') {
        ctSave('show_risk_ratio',           !empty($_POST['show_risk_ratio']) ? '1' : '0');
        ctSave('allow_edit_risk_ratio',     !empty($_POST['allow_edit_risk_ratio']) ? '1' : '0');
        ctSave('min_risk_ratio',            (string)max(0.01, min(10, (float)($_POST['min_risk_ratio'] ?? 0.1))));
        ctSave('max_risk_ratio',            (string)max(0.01, min(10, (float)($_POST['max_risk_ratio'] ?? 5))));
        ctSave('show_allocation_method',    !empty($_POST['show_allocation_method']) ? '1' : '0');
        ctSave('show_close_position_btn',   !empty($_POST['show_close_position_btn']) ? '1' : '0');
        ctSave('show_detach_position_btn',  !empty($_POST['show_detach_position_btn']) ? '1' : '0');
        ctSave('show_pause_copying_btn',    !empty($_POST['show_pause_copying_btn']) ? '1' : '0');
        ctSave('show_reverse_copy',         !empty($_POST['show_reverse_copy']) ? '1' : '0');
        audit($admin->id, $admin->name, 'ct_settings_save', 'ct_settings', 0, 'Saved subscription control settings');
        $msg = 'Investor subscription controls saved.'; $msgType = 'success';

    } elseif ($act === 'save_fee_calculation') {
        $perfMethod = in_array($_POST['perf_fee_method'] ?? '', ['sum_pnl','realized_only','realized_plus_float_loss'])
                      ? $_POST['perf_fee_method'] : 'sum_pnl';
        ctSave('perf_fee_method',           $perfMethod);
        ctSave('trade_fee_consider_loss',   !empty($_POST['trade_fee_consider_loss']) ? '1' : '0');
        $mgmtBasis  = in_array($_POST['management_fee_basis'] ?? '', ['balance','equity']) ? $_POST['management_fee_basis'] : 'balance';
        ctSave('management_fee_basis',      $mgmtBasis);
        $mgmtPeriod = in_array($_POST['management_fee_period'] ?? '', ['annual','period']) ? $_POST['management_fee_period'] : 'annual';
        ctSave('management_fee_period',     $mgmtPeriod);
        audit($admin->id, $admin->name, 'ct_settings_save', 'ct_settings', 0, 'Saved fee calculation settings');
        $msg = 'Fee calculation settings saved.'; $msgType = 'success';

    } elseif ($act === 'save_fee_limits') {
        ctSave('max_performance_fee_pct',   (string)max(0, (float)($_POST['max_performance_fee_pct'] ?? 50)));
        ctSave('max_management_fee_pct',    (string)max(0, (float)($_POST['max_management_fee_pct'] ?? 5)));
        ctSave('max_trade_fee_per_lot',     (string)max(0, (float)($_POST['max_trade_fee_per_lot'] ?? 10)));
        ctSave('max_subscription_fee',      (string)max(0, (float)($_POST['max_subscription_fee'] ?? 500)));
        ctSave('max_joining_fee',           (string)max(0, (float)($_POST['max_joining_fee'] ?? 1000)));
        audit($admin->id, $admin->name, 'ct_settings_save', 'ct_settings', 0, 'Saved fee limit settings');
        $msg = 'Fee limits saved.'; $msgType = 'success';

    } elseif ($act === 'save_copy_behavior') {
        ctSave('leaderboard_enabled',             !empty($_POST['leaderboard_enabled']) ? '1' : '0');
        ctSave('stats_page_enabled',              !empty($_POST['stats_page_enabled']) ? '1' : '0');
        ctSave('trading_report_enabled',          !empty($_POST['trading_report_enabled']) ? '1' : '0');
        ctSave('copy_open_positions_default',     !empty($_POST['copy_open_positions_default']) ? '1' : '0');
        ctSave('copy_losing_only_default',        !empty($_POST['copy_losing_only_default']) ? '1' : '0');
        ctSave('subscription_tracking_default',   !empty($_POST['subscription_tracking_default']) ? '1' : '0');
        audit($admin->id, $admin->name, 'ct_settings_save', 'ct_settings', 0, 'Saved copy behavior settings');
        $msg = 'Copy trading behavior settings saved.'; $msgType = 'success';

    } elseif ($act === 'save_account_types') {
        ctSave('enable_copy_trading', !empty($_POST['enable_copy_trading']) ? '1' : '0');
        ctSave('enable_mam',          !empty($_POST['enable_mam']) ? '1' : '0');
        ctSave('enable_pamm',         !empty($_POST['enable_pamm']) ? '1' : '0');
        audit($admin->id, $admin->name, 'ct_settings_save', 'ct_settings', 0, 'Saved account type settings');
        $msg = 'Account type settings saved.'; $msgType = 'success';
    }
}

RENDER:
// Load all current settings
$s = [
    'show_risk_ratio'               => ctSetting('show_risk_ratio', '1'),
    'allow_edit_risk_ratio'         => ctSetting('allow_edit_risk_ratio', '1'),
    'min_risk_ratio'                => ctSetting('min_risk_ratio', '0.1'),
    'max_risk_ratio'                => ctSetting('max_risk_ratio', '5'),
    'show_allocation_method'        => ctSetting('show_allocation_method', '1'),
    'show_close_position_btn'       => ctSetting('show_close_position_btn', '1'),
    'show_detach_position_btn'      => ctSetting('show_detach_position_btn', '1'),
    'show_pause_copying_btn'        => ctSetting('show_pause_copying_btn', '1'),
    'show_reverse_copy'             => ctSetting('show_reverse_copy', '1'),
    'perf_fee_method'               => ctSetting('perf_fee_method', 'sum_pnl'),
    'trade_fee_consider_loss'       => ctSetting('trade_fee_consider_loss', '0'),
    'management_fee_basis'          => ctSetting('management_fee_basis', 'balance'),
    'management_fee_period'         => ctSetting('management_fee_period', 'annual'),
    'max_performance_fee_pct'       => ctSetting('max_performance_fee_pct', '50'),
    'max_management_fee_pct'        => ctSetting('max_management_fee_pct', '5'),
    'max_trade_fee_per_lot'         => ctSetting('max_trade_fee_per_lot', '10'),
    'max_subscription_fee'          => ctSetting('max_subscription_fee', '500'),
    'max_joining_fee'               => ctSetting('max_joining_fee', '1000'),
    'leaderboard_enabled'           => ctSetting('leaderboard_enabled', '1'),
    'stats_page_enabled'            => ctSetting('stats_page_enabled', '1'),
    'trading_report_enabled'        => ctSetting('trading_report_enabled', '1'),
    'copy_open_positions_default'   => ctSetting('copy_open_positions_default', '1'),
    'copy_losing_only_default'      => ctSetting('copy_losing_only_default', '0'),
    'subscription_tracking_default' => ctSetting('subscription_tracking_default', '1'),
    'enable_copy_trading'           => ctSetting('enable_copy_trading', '1'),
    'enable_mam'                    => ctSetting('enable_mam', '1'),
    'enable_pamm'                   => ctSetting('enable_pamm', '1'),
];

$pageTitle   = 'Copy Trading Settings';
$pageSection = 'ct_settings_admin';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4">
  <i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?>
</div>
<?php endif; ?>

<!-- ── Header ──────────────────────────────────────────────────────── -->
<div class="page-header mb-4">
  <div>
    <h1 class="page-title"><i class="fa-solid fa-sliders" style="color:var(--acc)"></i> Copy Trading Settings</h1>
    <p class="page-sub">Global configuration for the copy trading platform — applies across all account types</p>
  </div>
</div>

<?php
// ── Helper macros ─────────────────────────────────────────────────────────────
function toggleRow(string $key, string $label, string $desc, array $s): void { ?>
<label class="setting-toggle">
  <div class="st-text">
    <span class="st-label"><?= htmlspecialchars($label, ENT_QUOTES) ?></span>
    <?php if ($desc): ?><span class="st-desc"><?= htmlspecialchars($desc, ENT_QUOTES) ?></span><?php endif; ?>
  </div>
  <div class="st-control">
    <label class="toggle-switch-wrap">
      <input type="checkbox" name="<?= htmlspecialchars($key, ENT_QUOTES) ?>" value="1" <?= $s[$key]==='1' ? 'checked' : '' ?>>
      <span class="ts-slider"></span>
    </label>
  </div>
</label>
<?php } ?>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- CARD 1: Investor Subscription Controls                              -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<form method="POST" class="settings-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_subscription_controls">
  <div class="card settings-card mb-4">
    <div class="card-header">
      <h3><i class="fa-solid fa-user-gear" style="color:var(--acc)"></i> Investor Subscription Controls</h3>
      <p class="card-sub">Control what investors can see and change on their copy trading dashboard</p>
    </div>
    <div class="card-body">
      <?php toggleRow('show_risk_ratio', 'Show Risk Ratio', 'Display the risk ratio input on the investor subscription form', $s) ?>
      <?php toggleRow('allow_edit_risk_ratio', 'Allow Investors to Edit Risk Ratio', 'Let investors change their risk ratio after subscribing', $s) ?>

      <div class="setting-row-inline">
        <div class="form-group">
          <label class="form-label">Min Risk Ratio</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-arrow-down-short-wide"></i>
          <input type="number" name="min_risk_ratio" class="form-control" value="<?= e($s['min_risk_ratio']) ?>" min="0.01" max="10" step="0.01"></div>
        </div>
        <div class="form-group">
          <label class="form-label">Max Risk Ratio</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-arrow-up-wide-short"></i>
          <input type="number" name="max_risk_ratio" class="form-control" value="<?= e($s['max_risk_ratio']) ?>" min="0.01" max="10" step="0.01"></div>
        </div>
      </div>

      <div class="setting-divider"></div>
      <?php toggleRow('show_allocation_method', 'Show Allocation Method', 'Allow investor to choose allocation method when subscribing', $s) ?>
      <?php toggleRow('show_close_position_btn', 'Show Close Position Button', 'Display the close position button in the investor portal', $s) ?>
      <?php toggleRow('show_detach_position_btn', 'Show Detach Position Button', 'Allow investors to detach from copy trading while keeping positions', $s) ?>
      <?php toggleRow('show_pause_copying_btn', 'Show Pause Copying Button', 'Let investors pause copy trading without cancelling subscription', $s) ?>
      <?php toggleRow('show_reverse_copy', 'Show Reverse Copy Toggle', 'Allow investors to enable reverse copy trading', $s) ?>
    </div>
    <div class="card-footer">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Subscription Controls</button>
    </div>
  </div>
</form>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- CARD 2: Fee Calculation Settings                                    -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<form method="POST" class="settings-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_fee_calculation">
  <div class="card settings-card mb-4">
    <div class="card-header">
      <h3><i class="fa-solid fa-percent" style="color:var(--ora)"></i> Fee Calculation Settings</h3>
      <p class="card-sub">Define how performance and management fees are calculated and collected</p>
    </div>
    <div class="card-body">
      <div class="setting-item">
        <div class="si-label">
          <span class="st-label">Performance Fee Method</span>
          <span class="st-desc">Determines how PnL is calculated for performance fee deduction</span>
        </div>
        <div class="si-control">
          <select name="perf_fee_method" class="form-control" style="max-width:320px">
            <option value="sum_pnl"                  <?= $s['perf_fee_method']==='sum_pnl' ? 'selected' : '' ?>>Sum PnL (all closed trades)</option>
            <option value="realized_only"             <?= $s['perf_fee_method']==='realized_only' ? 'selected' : '' ?>>Realized Only (closed trades)</option>
            <option value="realized_plus_float_loss"  <?= $s['perf_fee_method']==='realized_plus_float_loss' ? 'selected' : '' ?>>Realized + Floating Loss</option>
          </select>
        </div>
      </div>

      <?php toggleRow('trade_fee_consider_loss', 'Trade Fee Counts as Loss', 'If enabled, trade fees paid are counted against the HWM/PnL when calculating performance fees', $s) ?>

      <div class="setting-item">
        <div class="si-label">
          <span class="st-label">Management Fee Basis</span>
          <span class="st-desc">Whether management fee is calculated on account balance or equity</span>
        </div>
        <div class="si-control">
          <select name="management_fee_basis" class="form-control" style="max-width:200px">
            <option value="balance" <?= $s['management_fee_basis']==='balance' ? 'selected' : '' ?>>Balance</option>
            <option value="equity"  <?= $s['management_fee_basis']==='equity'  ? 'selected' : '' ?>>Equity</option>
          </select>
        </div>
      </div>

      <div class="setting-item">
        <div class="si-label">
          <span class="st-label">Management Fee Period</span>
          <span class="st-desc">How the management fee percentage is interpreted and charged</span>
        </div>
        <div class="si-control">
          <select name="management_fee_period" class="form-control" style="max-width:260px">
            <option value="annual"  <?= $s['management_fee_period']==='annual'  ? 'selected' : '' ?>>Annual % (prorated daily)</option>
            <option value="period"  <?= $s['management_fee_period']==='period'  ? 'selected' : '' ?>>Period % (per billing cycle)</option>
          </select>
        </div>
      </div>
    </div>
    <div class="card-footer">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Fee Calculation</button>
    </div>
  </div>
</form>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- CARD 3: Fee Limits                                                  -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<form method="POST" class="settings-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_fee_limits">
  <div class="card settings-card mb-4">
    <div class="card-header">
      <h3><i class="fa-solid fa-shield-halved" style="color:var(--red)"></i> Fee Limits</h3>
      <p class="card-sub">Maximum fee values that master traders are allowed to set on their plans</p>
    </div>
    <div class="card-body">
      <div class="setting-row-inline">
        <div class="form-group">
          <label class="form-label">Max Performance Fee %</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
          <input type="number" name="max_performance_fee_pct" class="form-control" value="<?= e($s['max_performance_fee_pct']) ?>" min="0" max="100" step="0.5"></div>
          <small class="form-hint">e.g. 50 = masters cannot charge more than 50% perf fee</small>
        </div>
        <div class="form-group">
          <label class="form-label">Max Management Fee %</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
          <input type="number" name="max_management_fee_pct" class="form-control" value="<?= e($s['max_management_fee_pct']) ?>" min="0" max="100" step="0.1"></div>
        </div>
      </div>
      <div class="setting-row-inline">
        <div class="form-group">
          <label class="form-label">Max Trade Fee per Lot ($)</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
          <input type="number" name="max_trade_fee_per_lot" class="form-control" value="<?= e($s['max_trade_fee_per_lot']) ?>" min="0" step="0.01"></div>
        </div>
        <div class="form-group">
          <label class="form-label">Max Subscription Fee ($)</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
          <input type="number" name="max_subscription_fee" class="form-control" value="<?= e($s['max_subscription_fee']) ?>" min="0" step="0.01"></div>
          <small class="form-hint">Monthly subscription cap</small>
        </div>
      </div>
      <div class="setting-row-inline" style="max-width:320px">
        <div class="form-group">
          <label class="form-label">Max Joining Fee ($)</label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
          <input type="number" name="max_joining_fee" class="form-control" value="<?= e($s['max_joining_fee']) ?>" min="0" step="0.01"></div>
          <small class="form-hint">One-time joining fee cap</small>
        </div>
      </div>
    </div>
    <div class="card-footer">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Fee Limits</button>
    </div>
  </div>
</form>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- CARD 4: Copy Trading Behavior                                       -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<form method="POST" class="settings-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_copy_behavior">
  <div class="card settings-card mb-4">
    <div class="card-header">
      <h3><i class="fa-solid fa-copy" style="color:var(--gre)"></i> Copy Trading Behavior</h3>
      <p class="card-sub">Default behaviors, feature toggles, and visibility settings for the copy trading platform</p>
    </div>
    <div class="card-body">
      <?php toggleRow('leaderboard_enabled', 'Leaderboard Enabled', 'Show the public master trader leaderboard to clients', $s) ?>
      <?php toggleRow('stats_page_enabled', 'Statistics Page Enabled', 'Show detailed statistics page for master traders', $s) ?>
      <?php toggleRow('trading_report_enabled', 'Trading Report Enabled', 'Allow generation and viewing of trading reports', $s) ?>

      <div class="setting-divider"></div>
      <div class="setting-section-label">Default Settings for New Subscriptions</div>

      <?php toggleRow('copy_open_positions_default', 'Copy Open Positions to New Investors', 'When a new investor subscribes, immediately copy any open positions from the master', $s) ?>
      <?php toggleRow('copy_losing_only_default', 'Copy Losing Positions Only', 'Default to only copying trades that are currently at a loss', $s) ?>
      <?php toggleRow('subscription_tracking_default', 'Enable Subscription Tracking', 'Track investor subscription metrics and copy performance by default', $s) ?>
    </div>
    <div class="card-footer">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Copy Behavior</button>
    </div>
  </div>
</form>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- CARD 5: Account Types                                               -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<form method="POST" class="settings-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_account_types">
  <div class="card settings-card mb-4">
    <div class="card-header">
      <h3><i class="fa-solid fa-layer-group" style="color:var(--purple,#a78bfa)"></i> Account Types</h3>
      <p class="card-sub">Enable or disable specific account type offerings platform-wide</p>
    </div>
    <div class="card-body">
      <div class="account-types-grid">
        <label class="account-type-card <?= $s['enable_copy_trading']==='1'?'enabled':'' ?>">
          <input type="checkbox" name="enable_copy_trading" value="1" <?= $s['enable_copy_trading']==='1'?'checked':'' ?> onchange="this.closest('.account-type-card').classList.toggle('enabled',this.checked)">
          <div class="atc-icon" style="background:rgba(79,140,255,.15);color:var(--acc)"><i class="fa-solid fa-copy"></i></div>
          <div class="atc-name">Copy Trading</div>
          <div class="atc-desc">Standard 1:1 copy trading where investor trades mirror the master</div>
          <div class="atc-status"></div>
        </label>
        <label class="account-type-card <?= $s['enable_mam']==='1'?'enabled':'' ?>">
          <input type="checkbox" name="enable_mam" value="1" <?= $s['enable_mam']==='1'?'checked':'' ?> onchange="this.closest('.account-type-card').classList.toggle('enabled',this.checked)">
          <div class="atc-icon" style="background:rgba(34,197,94,.15);color:var(--gre)"><i class="fa-solid fa-network-wired"></i></div>
          <div class="atc-name">MAM</div>
          <div class="atc-desc">Multi-Account Manager — single master manages multiple sub-accounts directly</div>
          <div class="atc-status"></div>
        </label>
        <label class="account-type-card <?= $s['enable_pamm']==='1'?'enabled':'' ?>">
          <input type="checkbox" name="enable_pamm" value="1" <?= $s['enable_pamm']==='1'?'checked':'' ?> onchange="this.closest('.account-type-card').classList.toggle('enabled',this.checked)">
          <div class="atc-icon" style="background:rgba(167,139,250,.15);color:var(--purple,#a78bfa)"><i class="fa-solid fa-chart-pie"></i></div>
          <div class="atc-name">PAMM</div>
          <div class="atc-desc">Percentage Allocation Management Module — pooled fund with proportional allocation</div>
          <div class="atc-status"></div>
        </label>
      </div>
    </div>
    <div class="card-footer">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Account Types</button>
    </div>
  </div>
</form>

<style>
.page-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px}
.page-title{font-size:22px;font-weight:800;display:flex;align-items:center;gap:10px;margin:0}
.page-sub{font-size:13px;color:var(--muted);margin-top:4px}

/* Card layout */
.settings-card{border-radius:14px;overflow:hidden}
.settings-card .card-header{border-bottom:1px solid var(--bor);padding:16px 20px}
.settings-card .card-header h3{margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px}
.card-sub{font-size:12px;color:var(--muted);margin-top:4px}
.settings-card .card-body{padding:0}
.settings-card .card-footer{border-top:1px solid var(--bor);padding:14px 20px;display:flex;justify-content:flex-end}

/* Toggle rows */
.setting-toggle{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 20px;border-bottom:1px solid var(--bor);cursor:pointer;transition:background .15s}
.setting-toggle:last-child{border-bottom:none}
.setting-toggle:hover{background:rgba(255,255,255,.02)}
.st-text{flex:1}
.st-label{display:block;font-size:13px;font-weight:600;color:var(--fg1)}
.st-desc{display:block;font-size:12px;color:var(--muted);margin-top:2px}
.st-control{flex-shrink:0}

/* Toggle switch */
.toggle-switch-wrap{display:flex;align-items:center;cursor:pointer}
.toggle-switch-wrap input{display:none}
.ts-slider{width:44px;height:24px;background:var(--bor);border-radius:12px;position:relative;transition:background .2s;display:block;flex-shrink:0}
.ts-slider::before{content:'';position:absolute;width:18px;height:18px;background:#fff;border-radius:50%;top:3px;left:3px;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.3)}
.toggle-switch-wrap input:checked + .ts-slider{background:var(--acc)}
.toggle-switch-wrap input:checked + .ts-slider::before{transform:translateX(20px)}

/* Inline select/other settings */
.setting-item{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 20px;border-bottom:1px solid var(--bor)}
.setting-item:last-child{border-bottom:none}
.si-label{flex:1}
.si-control{flex-shrink:0}

/* Two-column number inputs */
.setting-row-inline{display:grid;grid-template-columns:1fr 1fr;gap:14px;padding:14px 20px;border-bottom:1px solid var(--bor)}
.setting-row-inline:last-child{border-bottom:none}
.form-hint{font-size:11px;color:var(--muted);margin-top:4px;display:block}

/* Divider and section label */
.setting-divider{height:1px;background:var(--bor);margin:4px 0}
.setting-section-label{font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.8px;padding:10px 20px 4px}

/* Account type cards */
.account-types-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;padding:20px}
.account-type-card{background:var(--bg1);border:2px solid var(--bor);border-radius:12px;padding:20px;cursor:pointer;transition:.2s;display:flex;flex-direction:column;align-items:center;text-align:center;gap:10px;position:relative}
.account-type-card input{position:absolute;opacity:0;width:0;height:0}
.account-type-card:hover{border-color:rgba(79,140,255,.4)}
.account-type-card.enabled{border-color:var(--acc);background:rgba(79,140,255,.04)}
.atc-icon{width:52px;height:52px;border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:22px}
.atc-name{font-size:15px;font-weight:700;color:var(--fg1)}
.atc-desc{font-size:12px;color:var(--muted);line-height:1.5}
.atc-status::before{content:'Disabled';font-size:11px;color:var(--muted);font-weight:600;padding:3px 10px;background:var(--bor);border-radius:8px}
.account-type-card.enabled .atc-status::before{content:'Enabled';color:var(--gre);background:rgba(34,197,94,.15)}

/* Input icon */
.input-icon-wrap{position:relative}
.inp-icon{position:absolute;left:10px;top:50%;transform:translateY(-50%);font-size:13px;color:var(--muted);pointer-events:none}
.input-icon-wrap .form-control{padding-left:32px}

@media(max-width:700px){
  .account-types-grid{grid-template-columns:1fr}
  .setting-row-inline{grid-template-columns:1fr}
  .setting-item{flex-direction:column;align-items:flex-start}
}
</style>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
