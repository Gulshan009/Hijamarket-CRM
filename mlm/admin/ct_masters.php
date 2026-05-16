<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'CT Masters';
$pageSection = 'ct_masters';
$ok = $err = '';

// ── POST Actions ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_master') {
        $mt5Login = (int)($_POST['mt5_login'] ?? 0);
        $label    = trim($_POST['label'] ?? '');
        $maxSlots = (int)($_POST['max_slots'] ?? 100);
        $svcType  = in_array($_POST['service_type'] ?? '', ['copy_trading','robofund']) ? $_POST['service_type'] : 'copy_trading';
        if ($mt5Login <= 0) { $err = 'Invalid MT5 login.'; }
        else {
            $exists = mlmRow("SELECT id FROM mlm_ct_masters WHERE mt5_login=?", [$mt5Login]);
            if ($exists) { $err = 'Master MT5 #'.$mt5Login.' already exists.'; }
            else {
                mlmExec(
                    "INSERT INTO mlm_ct_masters (mt5_login, label, service_type, max_slots) VALUES (?,?,?,?)",
                    [$mt5Login, $label ?: 'Master #'.$mt5Login, $svcType, $maxSlots]
                );
                AuditLogger::log('add_ct_master','mlm_ct_masters',0,[],['mt5_login'=>$mt5Login,'label'=>$label,'service_type'=>$svcType,'by'=>$admin->name]);
                $ok = 'Master account MT5 #'.$mt5Login.' ('.$svcType.') added successfully.';
            }
        }

    } elseif ($action === 'toggle_master') {
        $masterId  = (int)($_POST['master_id'] ?? 0);
        $newStatus = $_POST['new_status'] === 'active' ? 'active' : 'inactive';
        mlmAffect("UPDATE mlm_ct_masters SET status=? WHERE id=?", [$newStatus, $masterId]);
        $ok = 'Master #'.$masterId.' set to '.$newStatus.'.';

    } elseif ($action === 'update_master') {
        $masterId = (int)($_POST['master_id'] ?? 0);
        $label    = trim($_POST['label'] ?? '');
        $maxSlots = (int)($_POST['max_slots'] ?? 100);
        $notes    = trim($_POST['notes'] ?? '');
        mlmAffect("UPDATE mlm_ct_masters SET label=?, max_slots=?, notes=? WHERE id=?", [$label, $maxSlots, $notes ?: null, $masterId]);
        $ok = 'Master #'.$masterId.' updated.';

    } elseif ($action === 'record_profit') {
        $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
        $profit    = (float)($_POST['profit_amount'] ?? 0);
        $year      = (int)($_POST['profit_year'] ?? date('Y'));
        $month     = (int)($_POST['profit_month'] ?? date('n'));
        $notes     = trim($_POST['notes'] ?? '');
        if ($profit <= 0) { $err = 'Profit must be positive.'; }
        else {
            $result = CTMasterService::recordProfit($mt5AcctId, $profit, $year, $month, $notes);
            if ($result['success'] ?? false) { $ok = 'Profit of '.money($profit).' recorded for account #'.$mt5AcctId.'.'; }
            else { $err = $result['error'] ?? 'Failed to record profit.'; }
        }

    } elseif ($action === 'bulk_record_profit') {
        $masterId = (int)($_POST['master_id'] ?? 0);
        $year     = (int)($_POST['profit_year'] ?? date('Y'));
        $month    = (int)($_POST['profit_month'] ?? date('n'));
        $notes    = trim($_POST['notes'] ?? '');
        $accounts = CTMasterService::getMasterAccounts($masterId);
        $recorded = 0;
        $errors   = [];
        foreach ($accounts as $acct) {
            $profitKey = 'profit_'.(int)$acct->id;
            $pAmt = (float)($_POST[$profitKey] ?? 0);
            if ($pAmt > 0) {
                $r = CTMasterService::recordProfit((int)$acct->id, $pAmt, $year, $month, $notes);
                if ($r['success'] ?? false) { $recorded++; }
                else { $errors[] = 'Login #'.(int)$acct->mt5_login.': '.($r['error']??'error'); }
            }
        }
        if ($recorded > 0) { $ok = $recorded.' profit(s) recorded for '.date('F Y', mktime(0,0,0,$month,1,$year)).'.'; }
        if ($errors) { $err = implode(' | ', $errors); }

    } elseif ($action === 'credit_profit') {
        $profitId = (int)($_POST['profit_id'] ?? 0);
        $result   = CTMasterService::creditProfit($profitId, (int)$admin->id);
        if ($result['success'] ?? false) { $ok = 'Profit of '.money($result['amount']).' credited to user\'s withdrawal wallet.'; }
        else { $err = $result['error'] ?? 'Failed to credit.'; }

    } elseif ($action === 'bulk_credit') {
        $year  = (int)($_POST['credit_year'] ?? date('Y'));
        $month = (int)($_POST['credit_month'] ?? date('n'));
        $result = CTMasterService::bulkCredit($year, $month, (int)$admin->id);
        $ok = $result['credited'].' of '.$result['total'].' profits credited for '.date('F Y', mktime(0,0,0,$month,1,$year)).'.';
        if ($result['errors']) { $err = implode(' | ', array_slice($result['errors'], 0, 5)); }

    } elseif ($action === 'assign_master') {
        $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
        $masterId  = (int)($_POST['master_id'] ?? 0) ?: null;
        $result    = CTMasterService::assignToMaster($mt5AcctId, $masterId);
        if ($result['success'] ?? false) { $ok = 'Account assigned to Master #'.$result['master_login'].'.'; }
        else { $err = $result['error'] ?? 'Failed to assign.'; }

    } elseif ($action === 'remove_from_master') {
        $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
        CTMasterService::removeFromMaster($mt5AcctId);
        $ok = 'Account removed from master.';

    } elseif ($action === 'change_master') {
        $mt5AcctId   = (int)($_POST['mt5_account_id'] ?? 0);
        $newMasterId = (int)($_POST['new_master_id'] ?? 0) ?: null;
        // Remove from current master, then assign to new
        CTMasterService::removeFromMaster($mt5AcctId);
        $result = CTMasterService::assignToMaster($mt5AcctId, $newMasterId);
        if ($result['success'] ?? false) {
            $ok = 'Account reassigned to Master #'.$result['master_login'].'.';
        } else {
            $err = $result['error'] ?? 'Failed to reassign master.';
        }
    }
}

// ── Data ──────────────────────────────────────────────────────────────────────
$tab        = $_GET['tab'] ?? 'masters';
$masters    = CTMasterService::getAllMasters();
$stats      = CTMasterService::getStats();
$viewMaster = null;
$viewAccts  = [];
if (!empty($_GET['view'])) {
    $viewMaster = mlmRow("SELECT * FROM mlm_ct_masters WHERE id=?", [(int)$_GET['view']]);
    if ($viewMaster) {
        $viewAccts = CTMasterService::getMasterAccounts((int)$viewMaster->id);
    }
}

// Unassigned CT/RoboTrade accounts
$unassigned = mlmRows(
    "SELECT a.*, u.first_name, u.last_name, u.email
     FROM mlm_mt5_accounts a JOIN mlm_users u ON u.id=a.user_id
     WHERE a.master_id IS NULL AND a.status='active'
     ORDER BY a.service_type ASC, a.created_at DESC"
);

// Recent profits
$recentProfits = mlmRows(
    "SELECT p.*, a.mt5_login, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email,
            m.label AS master_label
     FROM mlm_ct_profits p
     JOIN mlm_mt5_accounts a ON a.id=p.mt5_account_id
     JOIN mlm_users u ON u.id=p.user_id
     LEFT JOIN mlm_ct_masters m ON m.id=p.master_id
     ORDER BY p.created_at DESC LIMIT 50"
);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Copy Trading / RoboTrade Masters</h1><p>Manage master accounts, assign users, record & credit profits</p></div>
</div>

<?php if($ok):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-xmark"></i> <?=e($err)?></div><?php endif; ?>

<!-- Overview Stats -->
<div class="stat-grid">
  <div class="stat-card accent"><div class="label">Active Masters</div><div class="value"><?=$stats['total_masters']?></div></div>
  <div class="stat-card green"><div class="label">Assigned Accounts</div><div class="value"><?=$stats['total_assigned']?></div></div>
  <div class="stat-card" style="border-color:rgba(245,158,11,.25)"><div class="label">Pending Profits</div><div class="value" style="color:var(--ora)"><?=money($stats['profit_recorded'])?></div><div class="sub">Recorded, not credited</div></div>
  <div class="stat-card" style="border-color:rgba(52,211,153,.25)"><div class="label">Total Credited</div><div class="value" style="color:var(--green)"><?=money($stats['profit_credited'])?></div></div>
  <div class="stat-card"><div class="label">Wallet Balances</div><div class="value"><?=money($stats['total_wallet_balance'])?></div><div class="sub">All users combined</div></div>
</div>

<!-- Tab navigation -->
<div style="display:flex;gap:4px;margin-bottom:20px;flex-wrap:wrap">
  <?php foreach(['masters'=>'Master Accounts','unassigned'=>'Unassigned','profits'=>'Profit Records','bulk'=>'Bulk Operations'] as $tk=>$tl): ?>
  <a href="?tab=<?=$tk?><?=$viewMaster?'&view='.(int)$viewMaster->id:''?>"
     style="padding:7px 14px;border-radius:8px;font-size:13px;text-decoration:none;font-weight:500;<?=$tab===$tk?'background:var(--acc-g);color:var(--acc);border:1px solid rgba(99,102,241,.3)':'background:var(--card);border:1px solid var(--bor);color:var(--fg2)'?>">
    <?=$tl?>
  </a>
  <?php endforeach; ?>
</div>

<?php if($tab === 'masters'): ?>
<!-- ═══ MASTER ACCOUNTS TAB ═══ -->

<!-- Add Master Form -->
<div class="card" style="max-width:600px;margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-plus-circle" style="color:var(--acc)"></i> Add Master Account</h3>
  <form method="POST" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="add_master">
    <div style="flex:1;min-width:150px"><label class="form-label">MT5 Login</label><input type="number" name="mt5_login" class="form-control" required placeholder="e.g. 5001234"></div>
    <div style="flex:1;min-width:150px"><label class="form-label">Label</label><input type="text" name="label" class="form-control" placeholder="e.g. Master Alpha"></div>
    <div style="flex:1;min-width:140px">
      <label class="form-label">Service Type</label>
      <select name="service_type" class="form-control">
        <option value="copy_trading">Copy Trading</option>
        <option value="robofund">RoboTrade</option>
      </select>
    </div>
    <div style="flex:1;min-width:120px"><label class="form-label">Max Slots</label><input type="number" name="max_slots" class="form-control" value="100" min="0"></div>
    <button type="submit" class="btn btn-primary btn-sm" style="height:39px;white-space:nowrap"><i class="fa fa-plus"></i> Add</button>
  </form>
</div>

<!-- View Master Detail -->
<?php if($viewMaster): ?>
<div class="card" style="margin-bottom:20px;border-color:var(--bor-acc)">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <div>
      <h3 style="font-size:17px;font-weight:700"><?=e($viewMaster->label)?></h3>
      <div style="font-size:13px;color:var(--fg2)">
        MT5 Login #<?=(int)$viewMaster->mt5_login?> · <?=count($viewAccts)?> accounts assigned ·
        <?php if(($viewMaster->service_type??'copy_trading')==='robofund'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(244,63,94,.15);color:#f43f5e"><i class="fa fa-robot"></i> RoboTrade</span>
        <?php else: ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(99,102,241,.15);color:var(--acc)"><i class="fa fa-chart-line"></i> Copy Trading</span>
        <?php endif; ?>
      </div>
    </div>
    <div style="display:flex;gap:8px;align-items:center">
      <span class="badge <?=$viewMaster->status==='active'?'badge-green':'badge-danger'?>"><?=e($viewMaster->status)?></span>
      <a href="?tab=masters" class="btn btn-sm btn-secondary"><i class="fa fa-arrow-left"></i> Back</a>
    </div>
  </div>

  <!-- Edit master form -->
  <form method="POST" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-bottom:12px">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="update_master">
    <input type="hidden" name="master_id" value="<?=(int)$viewMaster->id?>">
    <div style="flex:1;min-width:150px"><label class="form-label">Label</label><input type="text" name="label" class="form-control" value="<?=e($viewMaster->label)?>"></div>
    <div style="flex:1;min-width:120px"><label class="form-label">Max Slots</label><input type="number" name="max_slots" class="form-control" value="<?=(int)$viewMaster->max_slots?>" min="0"></div>
    <div style="flex:1;min-width:150px"><label class="form-label">Notes</label><input type="text" name="notes" class="form-control" value="<?=e($viewMaster->notes??'')?>"></div>
    <button type="submit" class="btn btn-primary btn-sm" style="height:39px;white-space:nowrap"><i class="fa fa-save"></i> Save</button>
  </form>
  <form method="POST" style="margin-bottom:20px">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="toggle_master">
    <input type="hidden" name="master_id" value="<?=(int)$viewMaster->id?>">
    <input type="hidden" name="new_status" value="<?=$viewMaster->status==='active'?'inactive':'active'?>">
    <button type="submit" class="btn btn-sm <?=$viewMaster->status==='active'?'btn-danger':'btn-success'?>">
      <i class="fa <?=$viewMaster->status==='active'?'fa-pause':'fa-play'?>"></i> <?=$viewMaster->status==='active'?'Deactivate':'Activate'?>
    </button>
  </form>

  <!-- Accounts under this master -->
  <?php if($viewAccts): ?>
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px">
    <h3 style="font-size:15px;font-weight:600">Assigned Accounts</h3>
    <button type="button" class="btn btn-sm btn-primary" id="syncMasterBtn" onclick="syncMaster(<?=(int)$viewMaster->id?>)">
      <i class="fa fa-rotate"></i> Sync All from MT5
    </button>
  </div>
  <div class="tbl-wrap">
    <div class="tbl-wrap-inner">
    <table>
      <thead><tr>
        <th>MT5 Login</th><th>User</th><th>MT5 Deposits</th><th>First Deposit</th>
        <th>Equity</th><th>Profit</th><th>MT5 Withdrawn</th><th>2× Cap Left</th><th>Actions</th>
      </tr></thead>
      <tbody>
      <?php foreach($viewAccts as $a):
        $dep = (float)($a->mt5_total_deposits ?? $a->initial_deposit);
        $wd  = (float)($a->mt5_total_withdrawals ?? $a->total_withdrawn);
        $capLeft = max(0, ($dep * 2) - $wd);
        $isRF = ($a->service_type ?? 'copy_trading') === 'robofund';
      ?>
      <tr id="acctRow_<?=(int)$a->id?>">
        <td>
          <div style="font-weight:600">#<?=(int)$a->mt5_login?></div>
          <?php if($a->last_synced_at): ?>
          <div style="font-size:10px;color:var(--fg3)" title="Last synced"><?=ago($a->last_synced_at)?></div>
          <?php endif; ?>
        </td>
        <td>
          <div style="font-weight:500;font-size:13px"><?=e($a->first_name.' '.$a->last_name)?></div>
          <div style="font-size:11px;color:var(--fg3)"><?=e($a->email)?></div>
        </td>
        <td style="font-weight:600;color:var(--acc)"><?=money($dep)?></td>
        <td style="font-size:12px;color:var(--fg2)"><?=$a->first_deposit_at ? date('d M Y', strtotime($a->first_deposit_at)) : '—'?></td>
        <td><?=(float)$a->current_equity > 0 ? money((float)$a->current_equity) : '<span style="color:var(--fg3)">N/A</span>'?></td>
        <td style="font-weight:600"><?php if($a->profit !== null && (float)$a->current_equity > 0): ?><span style="color:<?=(float)$a->profit>=0?'var(--green)':'var(--red)'?>"><?=(float)$a->profit>=0?'+':''?><?=money((float)$a->profit)?></span><?php else: ?><span style="color:var(--fg3)">N/A</span><?php endif; ?></td>
        <td style="color:var(--ora)"><?=money($wd)?></td>
        <td>
          <?php if($isRF): ?>
            <span style="font-size:11px;color:var(--fg3)">No cap</span>
          <?php else: ?>
            <span style="font-weight:600;color:<?=$capLeft > 0 ? 'var(--green)' : 'var(--red)'?>"><?=money($capLeft)?></span>
            <div style="font-size:10px;color:var(--fg3)">of <?=money($dep * 2)?></div>
          <?php endif; ?>
        </td>
        <td>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <!-- Change Master -->
            <form method="POST" style="display:flex;gap:4px;align-items:center" onsubmit="return confirm('Reassign this account to a different master?')">
              <?=csrf_field()?>
              <input type="hidden" name="action" value="change_master">
              <input type="hidden" name="mt5_account_id" value="<?=(int)$a->id?>">
              <select name="new_master_id" class="form-control" style="width:140px;padding:4px 6px;font-size:11px">
                <option value="">Auto</option>
                <?php foreach($masters as $mx): if($mx->status!=='active' || (int)$mx->id===(int)$viewMaster->id) continue;
                  if(($mx->service_type??'copy_trading') !== ($viewMaster->service_type??'copy_trading')) continue; ?>
                <option value="<?=(int)$mx->id?>"><?=e($mx->label)?> (<?=(int)$mx->active_slots?>/<?=(int)$mx->max_slots?>)</option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-sm" style="background:rgba(99,102,241,.12);color:var(--acc);border:1px solid rgba(99,102,241,.25)" title="Change Master"><i class="fa fa-exchange-alt"></i></button>
            </form>
            <!-- Remove -->
            <form method="POST" style="display:inline">
              <?=csrf_field()?>
              <input type="hidden" name="action" value="remove_from_master">
              <input type="hidden" name="mt5_account_id" value="<?=(int)$a->id?>">
              <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Remove this account from master?')" title="Remove from Master"><i class="fa fa-xmark"></i></button>
            </form>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>

  <!-- Bulk record profits for this master -->
  <div style="margin-top:20px">
    <h4 style="font-size:14px;font-weight:600;margin-bottom:12px"><i class="fa fa-calculator" style="color:var(--ora)"></i> Record Monthly Profits</h4>
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="bulk_record_profit">
      <input type="hidden" name="master_id" value="<?=(int)$viewMaster->id?>">
      <div style="display:flex;gap:12px;margin-bottom:14px;flex-wrap:wrap">
        <div style="flex:1;min-width:80px;max-width:120px"><label class="form-label">Year</label><input type="number" name="profit_year" class="form-control" value="<?=date('Y')?>"></div>
        <div style="flex:1;min-width:100px;max-width:160px"><label class="form-label">Month</label>
          <select name="profit_month" class="form-control">
            <?php for($m=1;$m<=12;$m++): ?>
            <option value="<?=$m?>" <?=$m==(int)date('n')?'selected':''?>><?=date('F',mktime(0,0,0,$m,1))?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div style="flex:2;min-width:140px"><label class="form-label">Note (optional)</label><input type="text" name="notes" class="form-control" placeholder="e.g. Jan profits"></div>
      </div>
      <div class="tbl-wrap" style="margin-bottom:14px">
        <table>
          <thead><tr><th>MT5 Login</th><th>User</th><th>Current Equity</th><th>Profit Amount ($)</th></tr></thead>
          <tbody>
          <?php foreach($viewAccts as $a): ?>
          <tr>
            <td style="font-weight:600">#<?=(int)$a->mt5_login?></td>
            <td><?=e($a->first_name.' '.$a->last_name)?></td>
            <td><?=money((float)$a->current_equity)?></td>
            <td><input type="number" name="profit_<?=(int)$a->id?>" class="form-control" min="0" step="0.01" placeholder="0.00" style="width:140px"></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Record Profits</button>
    </form>
  </div>
  <?php else: ?>
  <p style="color:var(--fg2);padding:16px 0">No accounts assigned to this master yet.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Masters List -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>All Master Accounts</h3></div>
  <div class="tbl-wrap-inner">
  <table>
    <thead><tr><th>ID</th><th>MT5 Login</th><th>Label</th><th>Type</th><th>Slots</th><th>Status</th><th>Profit Credited</th><th>Pending</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($masters as $m): ?>
    <tr>
      <td><?=(int)$m->id?></td>
      <td style="font-weight:600">#<?=(int)$m->mt5_login?></td>
      <td><?=e($m->label)?></td>
      <td>
        <?php if(($m->service_type??'copy_trading')==='robofund'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(244,63,94,.15);color:#f43f5e"><i class="fa fa-robot"></i> RoboTrade</span>
        <?php else: ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(99,102,241,.15);color:var(--acc)"><i class="fa fa-chart-line"></i> Copy Trading</span>
        <?php endif; ?>
      </td>
      <td>
        <span style="font-weight:600"><?=(int)$m->active_slots?></span>
        <span style="color:var(--fg3)">/ <?=(int)$m->max_slots ?: '∞'?></span>
      </td>
      <td><span class="badge <?=$m->status==='active'?'badge-green':'badge-danger'?>"><?=e($m->status)?></span></td>
      <td style="color:var(--green)"><?=money((float)$m->total_profit_credited)?></td>
      <td style="color:var(--ora)"><?=money((float)$m->pending_profit)?></td>
      <td>
        <a href="?tab=masters&view=<?=(int)$m->id?>" class="btn btn-sm btn-primary"><i class="fa fa-eye"></i> View</a>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$masters): ?>
    <tr><td colspan="9" style="text-align:center;padding:24px;color:var(--fg2)">No master accounts yet. Add one above.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php elseif($tab === 'unassigned'): ?>
<!-- ═══ UNASSIGNED ACCOUNTS TAB ═══ -->

<div class="tbl-wrap">
  <div class="tbl-head"><h3>Unassigned Accounts</h3><span class="badge badge-warning"><?=count($unassigned)?> accounts</span></div>
  <div class="tbl-wrap-inner">
  <table>
    <thead><tr><th>MT5 Login</th><th>Type</th><th>User</th><th>Equity</th><th>Created</th><th>Assign</th></tr></thead>
    <tbody>
    <?php foreach($unassigned as $ua):
      $uaSvc = $ua->service_type ?? 'copy_trading';
    ?>
    <tr>
      <td style="font-weight:600">#<?=(int)$ua->mt5_login?></td>
      <td>
        <?php if($uaSvc==='robofund'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(244,63,94,.15);color:#f43f5e"><i class="fa fa-robot"></i> Robo</span>
        <?php else: ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(99,102,241,.15);color:var(--acc)"><i class="fa fa-chart-line"></i> CT</span>
        <?php endif; ?>
      </td>
      <td>
        <div style="font-weight:500;font-size:13px"><?=e($ua->first_name.' '.$ua->last_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($ua->email)?></div>
      </td>
      <td><?=money((float)$ua->current_equity)?></td>
      <td style="color:var(--fg2)"><?=ago($ua->created_at)?></td>
      <td>
        <form method="POST" style="display:flex;gap:6px;align-items:center">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="assign_master">
          <input type="hidden" name="mt5_account_id" value="<?=(int)$ua->id?>">
          <select name="master_id" class="form-control" style="width:100%;max-width:160px;padding:5px 8px;font-size:16px">
            <option value="">Auto (least loaded)</option>
            <?php foreach($masters as $mx): if($mx->status!=='active') continue;
              if(($mx->service_type??'copy_trading') !== $uaSvc) continue; ?>
            <option value="<?=(int)$mx->id?>"><?=e($mx->label)?> (<?=(int)$mx->active_slots?>/<?=(int)$mx->max_slots?>)</option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn btn-sm btn-success"><i class="fa fa-link"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$unassigned): ?>
    <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--fg2)">All accounts are assigned to masters.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php elseif($tab === 'profits'): ?>
<!-- ═══ PROFIT RECORDS TAB ═══ -->

<div class="tbl-wrap">
  <div class="tbl-head"><h3>Recent Profit Records</h3></div>
  <div class="tbl-wrap-inner">
  <table>
    <thead><tr><th>ID</th><th>MT5 Login</th><th>User</th><th>Master</th><th>Period</th><th>Amount</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($recentProfits as $p): ?>
    <tr>
      <td style="color:var(--fg2)">#<?=(int)$p->id?></td>
      <td style="font-weight:600">#<?=(int)$p->mt5_login?></td>
      <td>
        <div style="font-weight:500;font-size:13px"><?=e($p->user_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($p->email)?></div>
      </td>
      <td><?=e($p->master_label ?? '—')?></td>
      <td><?=date('M Y', mktime(0,0,0,(int)$p->profit_month,1,(int)$p->profit_year))?></td>
      <td style="font-weight:600;color:var(--green)"><?=money((float)$p->profit_amount)?></td>
      <td>
        <?php if($p->status==='recorded'): ?>
          <span class="badge badge-warning">Recorded</span>
        <?php elseif($p->status==='credited'): ?>
          <span class="badge badge-green">Credited</span>
        <?php else: ?>
          <span class="badge badge-danger">Reverted</span>
        <?php endif; ?>
      </td>
      <td>
        <?php if($p->status==='recorded'): ?>
        <form method="POST" style="display:inline">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="credit_profit">
          <input type="hidden" name="profit_id" value="<?=(int)$p->id?>">
          <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('Credit <?=money((float)$p->profit_amount)?> to user wallet?')">
            <i class="fa fa-wallet"></i> Credit
          </button>
        </form>
        <?php else: ?>
          <span style="font-size:12px;color:var(--fg3)"><?=$p->credited_at?date('d M Y', strtotime($p->credited_at)):'—'?></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentProfits): ?>
    <tr><td colspan="8" style="text-align:center;padding:24px;color:var(--fg2)">No profit records yet.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php elseif($tab === 'bulk'): ?>
<!-- ═══ BULK OPERATIONS TAB ═══ -->

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:20px">
  <!-- Bulk Credit -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-wallet" style="color:var(--green)"></i> Bulk Credit Profits</h3>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:16px">Credit all recorded (uncredited) profits for a given month to user withdrawal wallets.</p>
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="bulk_credit">
      <div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:14px">
        <div style="flex:1;min-width:80px;max-width:120px"><label class="form-label">Year</label><input type="number" name="credit_year" class="form-control" value="<?=date('Y')?>"></div>
        <div style="flex:1;min-width:100px;max-width:180px"><label class="form-label">Month</label>
          <select name="credit_month" class="form-control">
            <?php for($m=1;$m<=12;$m++): ?>
            <option value="<?=$m?>" <?=$m==(int)date('n')?'selected':''?>><?=date('F',mktime(0,0,0,$m,1))?></option>
            <?php endfor; ?>
          </select>
        </div>
      </div>
      <?php
        $pendingCount = (int)mlmVal("SELECT COUNT(*) FROM mlm_ct_profits WHERE status='recorded'");
        $pendingTotal = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE status='recorded'");
      ?>
      <div style="padding:12px;background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.15);border-radius:10px;margin-bottom:14px;font-size:13px">
        <strong style="color:var(--ora)"><?=$pendingCount?></strong> recorded profits totaling <strong style="color:var(--ora)"><?=money($pendingTotal)?></strong> pending credit.
      </div>
      <button type="submit" class="btn btn-success" onclick="return confirm('Credit all recorded profits for this month?')">
        <i class="fa fa-check-double"></i> Credit All Recorded Profits
      </button>
    </form>
  </div>

  <!-- Individual Record -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-calculator" style="color:var(--acc)"></i> Record Individual Profit</h3>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:16px">Record a profit for a single MT5 account.</p>
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="record_profit">
      <div class="form-group">
        <label class="form-label">MT5 Account</label>
        <select name="mt5_account_id" class="form-control" required>
          <option value="">Select account…</option>
          <?php
          $allCTAccts = mlmRows(
            "SELECT a.*, CONCAT(u.first_name,' ',u.last_name) AS uname, m.label AS mlabel
             FROM mlm_mt5_accounts a JOIN mlm_users u ON u.id=a.user_id
             LEFT JOIN mlm_ct_masters m ON m.id=a.master_id
             WHERE a.status='active' ORDER BY a.mt5_login"
          );
          foreach($allCTAccts as $ca): ?>
          <option value="<?=(int)$ca->id?>">#<?=(int)$ca->mt5_login?> — <?=e($ca->uname)?> <?=$ca->mlabel?'('.$ca->mlabel.')':''?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="display:flex;gap:12px">
        <div class="form-group" style="flex:1"><label class="form-label">Year</label><input type="number" name="profit_year" class="form-control" value="<?=date('Y')?>"></div>
        <div class="form-group" style="flex:1"><label class="form-label">Month</label>
          <select name="profit_month" class="form-control">
            <?php for($m=1;$m<=12;$m++): ?>
            <option value="<?=$m?>" <?=$m==(int)date('n')?'selected':''?>><?=date('F',mktime(0,0,0,$m,1))?></option>
            <?php endfor; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label class="form-label">Profit Amount ($)</label><input type="number" name="profit_amount" class="form-control" min="0.01" step="0.01" required></div>
      <div class="form-group"><label class="form-label">Notes (optional)</label><input type="text" name="notes" class="form-control" placeholder="e.g. Monthly CT return"></div>
      <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Record Profit</button>
    </form>
  </div>
</div>

<?php endif; ?>

<script>
var _csrf = '<?=$_SESSION['_mlm_csrf']??''?>';
function syncMaster(masterId) {
    var btn = document.getElementById('syncMasterBtn');
    btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Syncing…';
    var fd = new FormData();
    fd.append('action', 'sync_master');
    fd.append('master_id', masterId);
    fd.append('_csrf', _csrf);
    fetch('ajax_mt5_sync.php', {method:'POST', body:fd})
        .then(r => r.json())
        .then(d => {
            _csrf = d._csrf || _csrf;
            if (d.success) {
                btn.innerHTML = '<i class="fa fa-check"></i> Synced ' + d.synced + '/' + d.total;
                setTimeout(function(){ location.reload(); }, 1200);
            } else {
                btn.innerHTML = '<i class="fa fa-xmark"></i> Error';
                alert(d.error || 'Sync failed');
            }
        })
        .catch(function(){ btn.innerHTML = '<i class="fa fa-xmark"></i> Failed'; });
}
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
