<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
if ($admin->role!=='superadmin') { die('<div style="padding:40px;color:#ef4444">Access denied. Superadmin only.</div>'); }

$_mgrMlmEnabled = (dbVal("SELECT `value` FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1") !== '0');
$_mgrPxEnabled  = false;
try {
    $_mgrPx = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '');
    $_mgrPxEnabled = ($_mgrPx->query("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1")->fetchColumn() !== '0');
} catch (\Throwable $_e) {}

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act=$_POST['action']??'';

    if ($act==='add') {
        $name=trim($_POST['name']??''); $uname=trim($_POST['username']??'');
        $email=trim($_POST['email']??''); $role=$_POST['role']??'support';
        $pw=trim($_POST['password']??'');
        if (!$name||!$uname||!$pw) { $msg='Name, username, password required.'; $msgType='danger'; }
        elseif (passwordPolicyError($pw)) { $msg=passwordPolicyError($pw); $msgType='danger'; }
        elseif (dbRow("SELECT id FROM crm_admins WHERE username=?",[$uname])) { $msg='Username already taken.'; $msgType='danger'; }
        else {
            $hash=password_hash($pw,PASSWORD_BCRYPT);
            // Permissions: superadmin always full; otherwise allow_all=null or specific array
            $permsJson = null;
            if ($role !== 'superadmin') {
                $allowAll = !empty($_POST['add_allow_all']);
                $permsJson = $allowAll ? null : json_encode(array_values($_POST['add_perms'] ?? []));
            }
            $newId = dbExec("INSERT INTO crm_admins (username,password,name,email,role,permissions) VALUES (?,?,?,?,?,?)",
                [$uname,$hash,$name,$email,$role,$permsJson]);
            $permDesc = $role==='superadmin' ? 'full access' : ($permsJson===null ? 'all access' : count($_POST['add_perms']??[]).' sections');
            audit($admin->id,$admin->name,'manager_created','admin',$newId,"$name ($uname) as $role — $permDesc");
            $msg="Manager '$name' added."; $msgType='success';
        }
    } elseif ($act==='change_password') {
        $mid=(int)$_POST['manager_id']; $np=trim($_POST['new_password']??'');
        if (passwordPolicyError($np)) { $msg=passwordPolicyError($np); $msgType='danger'; }
        else {
            dbAffect("UPDATE crm_admins SET password=? WHERE id=?", [password_hash($np,PASSWORD_BCRYPT),$mid]);
            audit($admin->id,$admin->name,'manager_pw_changed','admin',$mid);
            $msg='Password changed.'; $msgType='success';
        }
    } elseif ($act==='delete') {
        $mid=(int)$_POST['manager_id'];
        if ($mid===$admin->id) { $msg="You can't delete yourself."; $msgType='danger'; }
        else {
            $m=dbRow("SELECT username FROM crm_admins WHERE id=?",[$mid]);
            dbAffect("DELETE FROM crm_admins WHERE id=?",[$mid]);
            audit($admin->id,$admin->name,'manager_deleted','admin',$mid,$m->username??'');
            $msg='Manager deleted.'; $msgType='warning';
        }
    } elseif ($act==='save_permissions') {
        $mid = (int)$_POST['manager_id'];
        if ($mid === $admin->id) { $msg = "You can't edit your own permissions here."; $msgType = 'danger'; }
        else {
            $m = dbRow("SELECT role FROM crm_admins WHERE id=?", [$mid]);
            if ($m && $m->role === 'superadmin') { $msg = 'Superadmin always has full access.'; $msgType = 'warning'; }
            else {
                $allowAll  = !empty($_POST['allow_all']);
                $permsJson = $allowAll ? null : json_encode(array_values($_POST['perms'] ?? []));
                dbAffect("UPDATE crm_admins SET permissions=? WHERE id=?", [$permsJson, $mid]);
                audit($admin->id, $admin->name, 'manager_permissions_changed', 'admin', $mid,
                    $allowAll ? 'All permissions granted' : 'Custom permissions set: '.implode(',', $_POST['perms'] ?? []));
                $msg = 'Permissions updated.'; $msgType = 'success';
            }
        }
    } elseif ($act==='toggle_role') {
        $mid=(int)$_POST['manager_id']; $newRole=$_POST['new_role']??'support';
        if ($mid===$admin->id) { $msg="Can't change your own role here."; $msgType='danger'; }
        else {
            dbAffect("UPDATE crm_admins SET role=? WHERE id=?",[$newRole,$mid]);
            audit($admin->id,$admin->name,'manager_role_changed','admin',$mid,"→ $newRole");
            $msg='Role updated.'; $msgType='success';
        }
    } elseif ($act==='save_admin_settings') {
        $mid = (int)($_POST['manager_id']??0);
        if ($mid) {
            $maskData   = isset($_POST['mask_data'])?1:0;
            $geoMode    = in_array($_POST['geo_mode']??'',['allow','deny'])?$_POST['geo_mode']:'allow';
            $rawCountries = trim($_POST['geo_countries']??'');
            $geoCountries = $rawCountries ? json_encode(array_filter(array_map('strtoupper',array_map('trim',preg_split('/[\n,]+/',$rawCountries))))) : null;
            $telegramId   = trim($_POST['telegram_chat_id']??'');
            $slackId      = trim($_POST['slack_user_id']??'');
            dbAffect("UPDATE crm_admins SET mask_data=?,geo_mode=?,geo_countries=?,telegram_chat_id=?,slack_user_id=? WHERE id=?",
                [$maskData,$geoMode,$geoCountries,$telegramId?$telegramId:null,$slackId?$slackId:null,$mid]);
            audit($admin->id,$admin->name,'admin_settings_updated','admin',$mid,"mask=$maskData geo=$geoMode");
            $msg='Admin settings saved.'; $msgType='success';
        }
    }
}

$managers = dbRows("SELECT * FROM crm_admins ORDER BY created_at DESC");

$allNavKeys = [
    'OPERATIONS'    => ['dashboard'=>'Dashboard','clients'=>'Clients','leads'=>'Leads','sales_pipeline'=>'Sales Pipeline'],
    'FINANCE'       => ['deposits'=>'Deposits','withdrawals'=>'Withdrawals','exchanges'=>'Exchanges','transfers'=>'Transfers','bonuses'=>'Bonuses','balance_ops'=>'Balance Ops','scheduled_reports'=>'Scheduled Reports','bulk_operations'=>'Bulk Operations'],
    'GROWTH'        => ['savings'=>'Savings Programs','cashback'=>'Cashback','announcements'=>'Announcements'],
    'COMPLIANCE'    => ['kyc'=>'KYC Review','kyc_levels'=>'KYC Levels','accreditation_tests'=>'Accred. Tests','client_requests'=>'Client Requests'],
    'RISK'          => ['risk_dashboard'=>'Risk Dashboard','risk_analysis'=>'Robot & Scalp Scan','leverage_requests'=>'Leverage Requests'],
    'COPY TRADING'  => [
        'ct_leaderboard'=>'Leaderboard','ct_masters'=>'Master Profiles','ct_subscriptions'=>'Subscriptions',
        'ct_fee_plans'=>'Fee Plans','ct_promo_codes'=>'Promo Codes','ct_pamm'=>'PAMM',
        'ct_robots'=>'Trading Robots','ct_symbol_mapping'=>'Symbol Mapping','ct_business_partners'=>'Business Partners',
        'ct_settings_admin'=>'CT Settings','copy_trading'=>'Legacy CT','copy_trading_advanced'=>'Advanced CT','trade_monitor'=>'Trade Monitor',
    ],
    'PARTNERS'      => ['portal_access'=>'Portal Access','ibs'=>'IB Partners','ib_tree'=>'IB Network Tree','ib_group_commissions'=>'IB Group Rates','ib_trade_commissions'=>'Trade Commission','ib_commission_regen'=>'Regen Commissions','ib_assign_unlinked'=>'Unlinked Clients','ib_referral_import'=>'Import Referrals','data_import'=>'Legacy Data Import'],
    'ACCOUNTS'      => ['trading_accounts'=>'Trading Accounts','create_mt5_account'=>'Create MT5 Account','positions'=>'All Positions','account_orders'=>'Orders & Positions','mt5_accounts_info'=>'MT5 Accounts Info','account_types'=>'Account Types','account_groups'=>'Account Groups','account_rights'=>'Account Rights','account_cleanup'=>'Account Cleanup','group_management'=>'Group Management','instruments'=>'Instruments','payment_methods'=>'Payment Methods'],
    'SUPPORT'       => ['tickets'=>'Support Tickets','broadcast'=>'Broadcast','banners'=>'Banners'],
    'ANALYTICS'     => ['reports'=>'Reports'],
    'CLIENT CONFIG' => ['client_types'=>'Client Types','jurisdictions'=>'Jurisdictions','event_notifications'=>'Event Notifications','email_templates'=>'Email Templates','sms_providers'=>'SMS Providers'],
    'AuroMarket'    => ['mlm_dashboard'=>'MLM Dashboard','mlm_overview'=>'Business Overview','mlm_users'=>'MLM Users','mlm_transactions'=>'MLM Transactions','mlm_commissions'=>'Commissions','mlm_withdrawals'=>'MLM Withdrawals','mlm_ct_masters'=>'CT Masters','mlm_ct_profit'=>'Profit Deduction','mlm_investments'=>'Service Investments','mlm_svc_config'=>'Services & Packages','mlm_levels'=>'Level Config','mlm_rates'=>'Income Rates','mlm_cashback'=>'Cashback Release','mlm_matching'=>'Matching Income','mlm_reparent'=>'Re-parent User','mlm_reports'=>'MLM Reports','mlm_audit'=>'MLM Audit Log','mlm_income_guide'=>'Income Guide'],
    'PrimeX'        => ['px_dashboard'=>'PrimeX Dashboard','px_users'=>'PrimeX Users','px_dist'=>'Distributions','px_withdrawals'=>'PX Withdrawals','px_deposits'=>'PX Deposits','px_pay_methods'=>'PX Pay Methods','px_links'=>'Referral Links','px_masters'=>'PX Masters','px_ct_profit'=>'PX Profit Deduction','px_reports'=>'PrimeX Reports','px_settings'=>'PrimeX Settings','px_audit'=>'PX Audit Log'],
    'ADMIN'         => ['login_as'=>'Login As User','managers'=>'Managers','notifications'=>'Notifications','audit_log'=>'Audit Log','action_journal'=>'Action Journal','settings'=>'Settings'],
];
if (!$_mgrMlmEnabled) unset($allNavKeys['AuroMarket']);
if (!$_mgrPxEnabled)  unset($allNavKeys['PrimeX']);

$pageTitle='Staff Managers'; $pageSection='managers';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-user-shield"></i>Staff Managers</h1>
    <div class="breadcrumb">Manage admin users and their permissions</div></div>
  <button class="btn btn-primary" onclick="document.getElementById('addModal').classList.add('open')"><i class="fa-solid fa-plus"></i> Add Manager</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="card">
  <div class="card-header"><h2>Admin Accounts (<?= count($managers) ?>)</h2></div>
  <table class="data-table">
    <thead><tr><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Last Login</th><th>Data Mask</th><th>Permissions</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($managers as $m): ?>
    <tr>
      <td><strong><?= e($m->name) ?></strong><?php if($m->id===$admin->id): ?> <span class="badge badge-info">You</span><?php endif; ?></td>
      <td style="font-family:monospace;font-size:13px"><?= e($m->username) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($m->email?:'-') ?></td>
      <td>
        <?php if($m->id!==$admin->id): ?>
        <form method="POST" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="action" value="toggle_role"><input type="hidden" name="manager_id" value="<?= $m->id ?>">
          <select name="new_role" onchange="this.form.submit()" class="form-control" style="padding:3px 6px;font-size:12px;width:120px">
            <?php foreach(['superadmin','admin','support'] as $r): ?>
            <option value="<?= $r ?>" <?= $m->role===$r?'selected':'' ?>><?= ucfirst($r) ?></option>
            <?php endforeach; ?>
          </select>
        </form>
        <?php else: ?><?= badge($m->role) ?><?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--muted)"><?= $m->last_login ? ago($m->last_login) : 'Never' ?></td>
      <td>
        <?php if($m->mask_data??0): ?><span class="badge badge-orange" style="font-size:11px"><i class="fa-solid fa-eye-slash"></i> Masked</span>
        <?php else: ?><span class="badge" style="font-size:11px">Visible</span><?php endif; ?>
        <?php if(!empty($m->geo_countries)): ?><div style="font-size:11px;color:var(--fg2);margin-top:2px"><?= $m->geo_mode==='allow'?'Allow:':'Deny:' ?> <?= e(implode(',',array_slice(json_decode($m->geo_countries,true)??[],0,3))) ?>…</div><?php endif; ?>
      </td>
      <td>
        <?php if($m->role === 'superadmin'): ?>
        <span class="badge badge-green" style="font-size:11px">Full Access</span>
        <?php else:
          $mPerms = $m->permissions !== null ? json_decode($m->permissions, true) : null;
        ?>
        <?php if($mPerms === null): ?>
        <span class="badge badge-info" style="font-size:11px">All Access</span>
        <?php else: ?>
        <span class="badge badge-orange" style="font-size:11px"><?= count($mPerms) ?> sections</span>
        <?php endif; ?>
        <?php if($m->id !== $admin->id): ?>
        &nbsp;<button class="btn btn-xs btn-outline" onclick="openPermModal(<?= $m->id ?>)"><i class="fa-solid fa-lock"></i> Edit</button>
        <?php endif; ?>
        <?php endif; ?>
      </td>
      <td>
        <div style="display:flex;gap:6px">
          <button class="btn btn-xs btn-outline" onclick="document.getElementById('pwModal<?= $m->id ?>').classList.add('open')" title="Change password"><i class="fa-solid fa-key"></i></button>
          <button class="btn btn-xs btn-outline" onclick="openAdminSettings(<?= (int)$m->id ?>,<?= (int)($m->mask_data??0) ?>,'<?= e($m->geo_mode??'allow') ?>',<?= e($m->geo_countries ?: 'null') ?>,'<?= e($m->telegram_chat_id??'') ?>','<?= e($m->slack_user_id??'') ?>')" title="Admin settings"><i class="fa-solid fa-sliders"></i></button>
          <?php if($m->id!==$admin->id): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this manager?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="manager_id" value="<?= $m->id ?>">
            <button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
          </form>
          <?php endif; ?>
        </div>
        <!-- Change Password Modal per manager -->
        <div class="modal-overlay" id="pwModal<?= $m->id ?>">
          <div class="modal" style="max-width:380px">
            <div class="modal-header"><h3>Change Password — <?= e($m->name) ?></h3><button class="modal-close">✕</button></div>
            <div class="modal-body">
              <form method="POST">
                <?= csrf_field() ?><input type="hidden" name="action" value="change_password"><input type="hidden" name="manager_id" value="<?= $m->id ?>">
                <div class="form-group"><label>New Password</label><input type="password" name="new_password" class="form-control" required minlength="8"></div>
                <div class="modal-footer"><button class="btn btn-primary" type="submit">Set Password</button></div>
              </form>
            </div>
          </div>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<!-- Add Manager Modal -->
<div class="modal-overlay" id="addModal">
  <div class="modal" style="max-width:700px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-user-plus"></i> Add Manager</h3>
      <button class="modal-close">✕</button>
    </div>
    <form method="POST">
      <?= csrf_field() ?><input type="hidden" name="action" value="add">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:0 18px">
        <div class="form-group"><label class="form-label">Full Name *</label><input name="name" class="form-control" required placeholder="Jane Smith"></div>
        <div class="form-group"><label class="form-label">Username *</label><input name="username" class="form-control" required placeholder="jane.smith"></div>
        <div class="form-group"><label class="form-label">Email</label><input name="email" type="email" class="form-control" placeholder="jane@company.com"></div>
        <div class="form-group">
          <label class="form-label">Role</label>
          <select name="role" id="add-role" class="form-control" onchange="onAddRoleChange(this.value)">
            <option value="support">Support</option>
            <option value="admin">Admin</option>
            <option value="superadmin">Superadmin</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Password *</label><input type="password" name="password" class="form-control" required minlength="8" placeholder="Min. 8 characters, letters & numbers"></div>
      </div>

      <!-- Permissions section — hidden when role=superadmin -->
      <div id="add-perms-section" style="margin:14px 18px 0;padding:16px;border:1px solid var(--bor);border-radius:10px;background:rgba(108,140,255,.03)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
          <strong style="font-size:13px"><i class="fa-solid fa-lock" style="color:var(--acc)"></i> Module Access</strong>
          <span style="font-size:12px;color:var(--muted)">Choose which sections this manager can see</span>
        </div>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:12px;padding:8px;background:rgba(108,140,255,.08);border-radius:6px;cursor:pointer">
          <input type="checkbox" name="add_allow_all" id="add-allow-all" onchange="toggleAddPermAll(this)">
          <span style="font-weight:600;font-size:13px">Full access — allow all sections (no restrictions)</span>
        </label>
        <div id="add-perm-checkboxes" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:5px;max-height:320px;overflow-y:auto;padding-right:4px">
          <?php foreach($allNavKeys as $section => $items): ?>
          <div style="grid-column:1/-1;margin-top:8px;font-size:10px;font-weight:700;color:var(--acc);text-transform:uppercase;letter-spacing:1px"><?= $section ?></div>
          <?php foreach($items as $key => $label): ?>
          <label class="add-perm-cb-wrap" style="display:flex;align-items:center;gap:6px;padding:5px 8px;border:1px solid var(--bor);border-radius:5px;cursor:pointer;font-size:12px">
            <input type="checkbox" name="add_perms[]" value="<?= $key ?>" class="add-perm-cb" checked>
            <?= $label ?>
          </label>
          <?php endforeach; ?>
          <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:10px;margin-top:10px">
          <button type="button" class="btn btn-sm btn-outline" onclick="setAddPerms(true)"><i class="fa-solid fa-check-double"></i> Select All</button>
          <button type="button" class="btn btn-sm btn-outline" onclick="setAddPerms(false)"><i class="fa-solid fa-xmark"></i> Deselect All</button>
        </div>
      </div>

      <div class="modal-footer" style="margin:0 18px">
        <button type="button" class="btn btn-outline" onclick="closeModal('addModal')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-user-plus"></i> Create Manager</button>
      </div>
    </form>
  </div>
</div>

<!-- Permissions Modal -->
<div class="modal-overlay" id="permModal">
  <div class="modal" style="max-width:600px">
    <div class="modal-header"><h3><i class="fa-solid fa-lock"></i> Edit Nav Permissions</h3><button class="modal-close">✕</button></div>
    <form method="POST" id="permForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_permissions">
      <input type="hidden" name="manager_id" id="perm-manager-id">
      <div style="padding:14px 18px">
        <p style="margin:0 0 12px;font-size:13px;color:var(--muted)">
          Select which admin panel sections this manager can access. Unchecked sections will be hidden from their sidebar.
        </p>
        <label style="display:flex;align-items:center;gap:8px;margin-bottom:14px;padding:8px;background:rgba(108,140,255,0.06);border-radius:6px;cursor:pointer">
          <input type="checkbox" name="allow_all" id="perm-allow-all" onchange="togglePermAll(this)">
          <span style="font-weight:600">Allow access to all sections (no restrictions)</span>
        </label>
        <div id="perm-checkboxes" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:6px;max-height:380px;overflow-y:auto;padding-right:4px">
          <?php foreach($allNavKeys as $section => $items): ?>
          <div style="grid-column:1/-1;margin-top:8px;font-size:10px;font-weight:700;color:var(--acc);text-transform:uppercase;letter-spacing:1px"><?= $section ?></div>
          <?php foreach($items as $key => $label): ?>
          <label class="perm-item" style="display:flex;align-items:center;gap:6px;padding:5px 8px;border:1px solid var(--bor);border-radius:5px;cursor:pointer;font-size:13px" data-key="<?= $key ?>">
            <input type="checkbox" name="perms[]" value="<?= $key ?>" class="perm-cb">
            <?= $label ?>
          </label>
          <?php endforeach; ?>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Permissions</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// Permissions per manager, keyed by manager ID
var managerPerms = {<?php foreach($managers as $m):
  if ($m->role !== 'superadmin' && $m->id !== $admin->id):
    $mp = $m->permissions !== null ? json_decode($m->permissions, true) : null;
    echo $m->id.':{perms:'.($mp === null ? 'null' : json_encode($mp)).'},';
  endif;
endforeach; ?>};

function openPermModal(mid) {
    document.getElementById('perm-manager-id').value = mid;
    const data = managerPerms[mid] || {};
    const perms = data.perms; // null = all access, array = specific keys
    const allowAll = document.getElementById('perm-allow-all');
    allowAll.checked = perms === null;
    document.querySelectorAll('.perm-cb').forEach(cb => {
        cb.checked = perms === null || (Array.isArray(perms) && perms.includes(cb.value));
        cb.disabled = perms === null;
    });
    document.getElementById('permModal').classList.add('open');
}
function togglePermAll(cb) {
    document.querySelectorAll('.perm-cb').forEach(c => {
        c.checked = cb.checked;
        c.disabled = cb.checked;
    });
}
function onAddRoleChange(role) {
    const section = document.getElementById('add-perms-section');
    if (role === 'superadmin') {
        section.style.opacity = '.4';
        section.style.pointerEvents = 'none';
        section.querySelector('strong').innerHTML = '<i class="fa-solid fa-crown" style="color:#f59e0b"></i> Superadmin — Full access to everything (cannot restrict)';
    } else {
        section.style.opacity = '';
        section.style.pointerEvents = '';
        section.querySelector('strong').innerHTML = '<i class="fa-solid fa-lock" style="color:var(--acc)"></i> Module Access';
    }
}
function toggleAddPermAll(cb) {
    document.querySelectorAll('.add-perm-cb').forEach(c => {
        c.checked  = cb.checked;
        c.disabled = cb.checked;
    });
}
function setAddPerms(state) {
    document.getElementById('add-allow-all').checked = false;
    document.querySelectorAll('.add-perm-cb').forEach(c => { c.checked = state; c.disabled = false; });
}
function openAdminSettings(mid, maskData, geoMode, geoCountriesJson, telegramId, slackId) {
    document.getElementById('as-manager-id').value = mid;
    document.getElementById('as-mask-data').checked = !!maskData;
    document.getElementById('as-geo-mode').value = geoMode;
    let countries = '';
    try { const arr = JSON.parse(geoCountriesJson); if(Array.isArray(arr)) countries = arr.join('\n'); } catch(e){}
    document.getElementById('as-geo-countries').value = countries;
    document.getElementById('as-telegram').value = telegramId || '';
    document.getElementById('as-slack').value = slackId || '';
    document.getElementById('adminSettingsModal').classList.add('open');
}
</script>

<!-- Admin Settings Modal -->
<div class="modal-overlay" id="adminSettingsModal">
  <div class="modal" style="max-width:500px">
    <div class="modal-header"><h3><i class="fa-solid fa-sliders"></i> Admin Settings</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
    <form method="post" style="padding:0 18px 18px">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_admin_settings">
      <input type="hidden" name="manager_id" id="as-manager-id" value="">
      <div style="margin:16px 0;padding:14px;background:rgba(255,255,255,.03);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;color:var(--fg2);margin-bottom:10px">Data Privacy</div>
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
          <input type="checkbox" name="mask_data" id="as-mask-data">
          <span style="font-size:13px">Mask client personal data <small style="color:var(--fg2)">(names, emails, phones shown as ****)</small></span>
        </label>
      </div>
      <div style="margin-bottom:14px;padding:14px;background:rgba(255,255,255,.03);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;color:var(--fg2);margin-bottom:10px">Geographic Filtering</div>
        <div class="form-group">
          <label class="form-label">Mode</label>
          <select name="geo_mode" id="as-geo-mode" class="form-control">
            <option value="allow">Allow only listed countries</option>
            <option value="deny">Deny listed countries (allow rest)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Countries <small style="color:var(--fg2)">(ISO codes, one per line. Empty = no restriction)</small></label>
          <textarea name="geo_countries" id="as-geo-countries" class="form-control" rows="4" placeholder="US&#10;GB&#10;AE&#10;IN" style="font-family:monospace"></textarea>
        </div>
      </div>
      <div style="margin-bottom:14px;padding:14px;background:rgba(255,255,255,.03);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:12px;font-weight:700;text-transform:uppercase;color:var(--fg2);margin-bottom:10px">Notification Channels</div>
        <div class="form-group"><label class="form-label">Telegram Chat ID</label><input type="text" name="telegram_chat_id" id="as-telegram" class="form-control" placeholder="e.g. -1001234567890"></div>
        <div class="form-group"><label class="form-label">Slack User/Channel ID</label><input type="text" name="slack_user_id" id="as-slack" class="form-control" placeholder="e.g. U1234567 or #alerts"></div>
      </div>
      <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save Settings</button>
    </form>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
