<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$admin = require_admin('ct_subscriptions');
ct_ensureTables();

$msg = $msgType = '';

// ── AJAX ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';
    $id  = (int)($_POST['sub_id'] ?? 0);

    if ($act === 'approve') {
        [$ok, $err] = ct_activateSubscription($id, $admin->id, $admin->name);
        echo json_encode(['ok'=>$ok, 'msg'=>$ok?'Subscription activated and copy trading started':$err]);
        if ($ok) audit($admin->id,$admin->name,'ct_sub_approve','ct_subscription',$id,'Approved and activated');
        exit;
    }
    if ($act === 'reject') {
        $reason = trim($_POST['reason'] ?? '');
        [$ok, $err] = ct_rejectSubscription($id, $reason, $admin->id, $admin->name);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Subscription rejected':$err]);
        if ($ok) audit($admin->id,$admin->name,'ct_sub_reject','ct_subscription',$id,"Rejected: $reason");
        exit;
    }
    if ($act === 'pause') {
        [$ok, $err] = ct_pauseSubscription($id, $admin->name);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Paused':$err]);
        exit;
    }
    if ($act === 'resume') {
        [$ok, $err] = ct_resumeSubscription($id, $admin->name);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Resumed':$err]);
        exit;
    }
    if ($act === 'cancel') {
        $reason = trim($_POST['reason'] ?? '');
        [$ok, $err] = ct_cancelSubscription($id, $reason, $admin->name);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Cancelled':$err]);
        if ($ok) audit($admin->id,$admin->name,'ct_sub_cancel','ct_subscription',$id,"Cancelled: $reason");
        exit;
    }
    if ($act === 'get_logs') {
        $logs = ct_getSubLogs($id);
        echo json_encode(['ok'=>true,'logs'=>array_map(fn($l)=>(array)$l,$logs)]);
        exit;
    }
    if ($act === 'bulk_approve') {
        $ids = json_decode($_POST['ids'] ?? '[]', true);
        $ok_count = 0; $errors = [];
        foreach ((array)$ids as $sid) {
            [$ok, $err] = ct_activateSubscription((int)$sid, $admin->id, $admin->name);
            if ($ok) $ok_count++; else $errors[] = "#{$sid}: {$err}";
        }
        echo json_encode(['ok'=>true,'approved'=>$ok_count,'errors'=>$errors]);
        exit;
    }
    // ── New B2Copy actions ───────────────────────────────────────────
    if ($act === 'resync') {
        $sub = dbRow("SELECT * FROM ct_user_subscriptions WHERE id=?",[$id]);
        if (!$sub || $sub->status !== 'active') { echo json_encode(['ok'=>false,'msg'=>'Subscription not active']); exit; }
        dbAffect("UPDATE ct_user_subscriptions SET resync_requested=1 WHERE id=?",[$id]);
        audit($admin->id,$admin->name,'ct_resync','ct_subscription',$id,'Resync positions requested');
        echo json_encode(['ok'=>true,'msg'=>'Resync queued — cron will copy open positions shortly']);
        exit;
    }
    if ($act === 'change_fee_plan') {
        $planId = (int)($_POST['plan_id']??0);
        $sub = dbRow("SELECT master_profile_id FROM ct_user_subscriptions WHERE id=?",[$id]);
        if (!$sub || !$planId) { echo json_encode(['ok'=>false,'msg'=>'Invalid parameters']); exit; }
        $plan = dbRow("SELECT id,plan_name FROM ct_service_plans WHERE id=? AND is_active=1",[$planId]);
        if (!$plan) { echo json_encode(['ok'=>false,'msg'=>'Fee plan not found']); exit; }
        dbAffect("UPDATE ct_user_subscriptions SET fee_plan_id=?,plan_id=? WHERE id=?",[$planId,$planId,$id]);
        audit($admin->id,$admin->name,'ct_change_fee_plan','ct_subscription',$id,"Changed to plan #{$planId}: {$plan->plan_name}");
        echo json_encode(['ok'=>true,'msg'=>"Fee plan changed to {$plan->plan_name}"]);
        exit;
    }
    if ($act === 'pay_fees_now') {
        $sub = dbRow("SELECT s.*,m.display_name AS master_name FROM ct_user_subscriptions s JOIN ct_master_profiles m ON m.id=s.master_profile_id WHERE s.id=? AND s.status='active'",[$id]);
        if (!$sub) { echo json_encode(['ok'=>false,'msg'=>'Active subscription not found']); exit; }
        // Get fee plan
        $planId = $sub->fee_plan_id ?: $sub->plan_id;
        $plan   = $planId ? dbRow("SELECT * FROM ct_service_plans WHERE id=?",[$planId]) : null;
        $amount = $plan ? (float)($plan->monthly_fee??0) : 0;
        if ($amount <= 0) { echo json_encode(['ok'=>false,'msg'=>'No subscription fee configured for this plan']); exit; }
        dbExec("INSERT INTO ct_fee_records (subscription_id,master_profile_id,client_id,fee_type,amount,period_start,period_end,status,collected_at)
                VALUES (?,?,?,'subscription',?,CURDATE(),CURDATE(),'collected',NOW())",
            [$id,$sub->master_profile_id,$sub->client_id,$amount]);
        dbAffect("UPDATE ct_user_subscriptions SET total_fees_paid=total_fees_paid+?,last_fee_paid_at=NOW() WHERE id=?",[$amount,$id]);
        notify('client',$sub->client_id,'Fee Collected',"A subscription fee of $".number_format($amount,2)." has been collected for your copy trading subscription to {$sub->master_name}.");
        audit($admin->id,$admin->name,'ct_pay_fees','ct_subscription',$id,"Manual fee collection: \$$amount");
        echo json_encode(['ok'=>true,'msg'=>"$".number_format($amount,2)." fee collected successfully"]);
        exit;
    }
    if ($act === 'save_sub_settings') {
        $allocMethod = in_array($_POST['allocation_method']??'',['prop_balance','prop_equity','prop_balance_ratio','prop_equity_ratio','fixed_lot','ratio_multiplier'])?$_POST['allocation_method']:'prop_equity_ratio';
        $riskRatio   = max(0.01,min(10,(float)($_POST['risk_ratio']??1.0)));
        $riskLimit   = (float)($_POST['subscription_risk_limit']??0) ?: null;
        dbAffect("UPDATE ct_user_subscriptions SET allocation_method=?,risk_ratio=?,subscription_risk_limit=? WHERE id=?",
            [$allocMethod,$riskRatio,$riskLimit,$id]);
        audit($admin->id,$admin->name,'ct_sub_settings','ct_subscription',$id,"alloc=$allocMethod ratio=$riskRatio limit=$riskLimit");
        echo json_encode(['ok'=>true,'msg'=>'Subscription settings saved']);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

$filterStatus = $_GET['status'] ?? '';
$filterMaster = (int)($_GET['master'] ?? 0);
$subs  = ct_getSubscriptions($filterStatus);
$counts = ct_subscriptionCounts();
$masters = ct_getMasters();

// Apply master filter in PHP (simpler than dynamic SQL)
if ($filterMaster) {
    $subs = array_values(array_filter($subs, fn($s) => (int)$s->master_profile_id === $filterMaster));
}

$pageTitle   = 'Copy Trading Subscriptions';
$pageSection = 'ct_subscriptions';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4"><i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- ── Page Header ────────────────────────────────────────────────── -->
<div class="page-header mb-4">
  <div>
    <h1 class="page-title"><i class="fa-solid fa-users" style="color:var(--acc)"></i> Copy Trading Subscriptions</h1>
    <p class="page-sub">Manage client subscription requests — approve, reject, pause, and monitor</p>
  </div>
</div>

<!-- ── Stats ─────────────────────────────────────────────────────── -->
<div class="ct-stats-row mb-4">
  <?php $statDef = [
    ['pending',   'fa-clock',         'var(--ora)', 'Pending'],
    ['active',    'fa-circle-check',  'var(--gre)', 'Active'],
    ['paused',    'fa-pause',         'var(--acc)', 'Paused'],
    ['cancelled', 'fa-circle-xmark',  'var(--muted)', 'Cancelled'],
    ['rejected',  'fa-ban',           'var(--red)', 'Rejected'],
  ]; ?>
  <?php foreach ($statDef as [$st,$icon,$col,$lbl]): ?>
  <a href="?status=<?= $st ?>" class="ct-stat <?= $filterStatus===$st?'active':'' ?>">
    <i class="fa-solid <?= $icon ?>" style="color:<?= $col ?>"></i>
    <span class="ct-stat-num" style="color:<?= $col ?>"><?= $counts[$st] ?></span>
    <span class="ct-stat-lbl"><?= $lbl ?></span>
  </a>
  <?php endforeach; ?>
  <a href="?" class="ct-stat <?= !$filterStatus?'active':'' ?>">
    <i class="fa-solid fa-list" style="color:var(--fg2)"></i>
    <span class="ct-stat-num"><?= $counts['total'] ?></span>
    <span class="ct-stat-lbl">All</span>
  </a>
</div>

<!-- ── Filters ─────────────────────────────────────────────────── -->
<div class="ct-filters mb-3">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <select class="form-control form-control-sm" onchange="location='?status=<?= urlencode($filterStatus) ?>&master='+this.value" style="min-width:200px">
      <option value="0">All Masters</option>
      <?php foreach ($masters as $m): ?>
      <option value="<?= $m->id ?>" <?= $filterMaster===$m->id?'selected':'' ?>><?= e($m->display_name) ?> (#<?= $m->mt5_login ?>)</option>
      <?php endforeach; ?>
    </select>
    <input type="text" class="form-control form-control-sm" id="ct-search" placeholder="Search client, login…" style="max-width:220px" oninput="filterTable(this.value)">
    <?php if ($filterStatus === 'pending' && !empty($subs)): ?>
    <button class="btn btn-sm btn-success" onclick="bulkApprove()">
      <i class="fa-solid fa-check-double"></i> Approve All Pending
    </button>
    <?php endif; ?>
  </div>
</div>

<!-- ── Table ─────────────────────────────────────────────────────── -->
<?php if (empty($subs)): ?>
<div class="empty-card">
  <i class="fa-solid fa-users fa-2x mb-3" style="opacity:.3"></i>
  <h3>No subscriptions found</h3>
  <p>No copy trading subscriptions match the current filter.</p>
</div>
<?php else: ?>
<div class="card" style="overflow:visible">
  <div class="table-wrapper">
    <table id="ct-sub-table">
      <thead>
        <tr>
          <th><input type="checkbox" id="check-all" onchange="toggleAllChecks(this.checked)"></th>
          <th><i class="fa-solid fa-user"></i> Client</th>
          <th><i class="fa-solid fa-crown" style="color:var(--gold,#f59e0b)"></i> Master</th>
          <th><i class="fa-solid fa-layer-group"></i> Plan</th>
          <th><i class="fa-solid fa-circle-dot"></i> Status</th>
          <th><i class="fa-solid fa-sliders"></i> Settings</th>
          <th><i class="fa-regular fa-clock"></i> Requested</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($subs as $s): ?>
        <tr class="sub-row" data-id="<?= $s->id ?>" data-status="<?= $s->status ?>"
            data-search="<?= strtolower(e($s->first_name.' '.$s->last_name.' '.$s->client_email.' '.$s->follower_mt5_login.' '.$s->master_name)) ?>">
          <td><input type="checkbox" class="sub-check" value="<?= $s->id ?>"></td>
          <td>
            <div class="fw-600"><?= e($s->first_name.' '.$s->last_name) ?></div>
            <div class="text-muted text-xs"><?= e($s->client_email) ?></div>
            <div class="text-xs" style="color:var(--acc)">Follower: MT5 #<?= $s->follower_mt5_login ?></div>
          </td>
          <td>
            <div class="fw-600"><?= e($s->master_name) ?></div>
            <div class="text-muted text-xs">MT5 #<?= $s->master_mt5 ?></div>
            <?= ct_riskBadge($s->risk_level) ?>
          </td>
          <td>
            <?php if ($s->plan_name): ?>
            <span class="badge badge-purple"><?= e($s->plan_name) ?></span>
            <?php else: ?>
            <span class="text-muted text-xs">Custom</span>
            <?php endif; ?>
          </td>
          <td>
            <?php
            $stBadge = ['pending'=>'badge-orange','active'=>'badge-green','paused'=>'badge-info',
                        'cancelled'=>'badge-secondary','rejected'=>'badge-red'];
            $stIcon  = ['pending'=>'fa-clock','active'=>'fa-circle-check','paused'=>'fa-pause',
                        'cancelled'=>'fa-circle-xmark','rejected'=>'fa-ban'];
            ?>
            <span class="badge <?= $stBadge[$s->status]??'badge-secondary' ?>">
              <i class="fa-solid <?= $stIcon[$s->status]??'fa-circle' ?>"></i> <?= ucfirst($s->status) ?>
            </span>
            <?php if ($s->api_subscription_id): ?>
            <div class="text-muted text-xs mt-1">Engine #<?= $s->api_subscription_id ?></div>
            <?php endif; ?>
          </td>
          <td class="text-xs text-muted">
            <div><?= e(ucwords(str_replace('_',' ',$s->allocation_method??'prop_equity_ratio'))) ?></div>
            <div>Ratio: <strong><?= number_format($s->risk_ratio??1,2) ?></strong></div>
            <?php if(!empty($s->subscription_risk_limit)): ?>
            <div style="color:var(--red)">Limit: $<?= number_format($s->subscription_risk_limit,0) ?></div>
            <?php endif; ?>
            <?php if(!empty($s->total_fees_paid)): ?>
            <div style="color:var(--fg2)">Fees paid: $<?= number_format($s->total_fees_paid,2) ?></div>
            <?php endif; ?>
            <?php if(!empty($s->hwm_value)): ?><div style="color:var(--fg2)">HWM: $<?= number_format($s->hwm_value,2) ?></div><?php endif; ?>
            <?php if($s->risk_limit_triggered??0): ?><span class="badge badge-red" style="font-size:9px">⚠ Risk Triggered</span><?php endif; ?>
          </td>
          <td class="text-xs text-muted"><?= ago($s->requested_at) ?></td>
          <td>
            <div class="sub-actions">
              <?php if ($s->status === 'pending'): ?>
              <button class="btn btn-xs btn-success" onclick="approveSub(<?= $s->id ?>,this)" title="Approve">
                <i class="fa-solid fa-check"></i> Approve
              </button>
              <button class="btn btn-xs btn-danger" onclick="openRejectModal(<?= $s->id ?>)" title="Reject">
                <i class="fa-solid fa-xmark"></i>
              </button>
              <?php elseif ($s->status === 'active'): ?>
              <button class="btn btn-xs btn-warning" onclick="pauseSub(<?= $s->id ?>,this)" title="Pause"><i class="fa-solid fa-pause"></i></button>
              <button class="btn btn-xs btn-outline" onclick="resyncSub(<?= $s->id ?>,this)" title="Resync open positions"><i class="fa-solid fa-arrows-rotate"></i></button>
              <button class="btn btn-xs btn-outline" onclick="payFees(<?= $s->id ?>,this)" title="Collect fees now"><i class="fa-solid fa-dollar-sign"></i></button>
              <button class="btn btn-xs btn-outline" onclick="openSubSettings(<?= $s->id ?>,<?= e(json_encode(['allocation_method'=>$s->allocation_method??'prop_equity_ratio','risk_ratio'=>$s->risk_ratio??1,'risk_limit'=>$s->subscription_risk_limit??'','plan_id'=>$s->fee_plan_id??$s->plan_id??''])) ?>)" title="Edit settings"><i class="fa-solid fa-sliders"></i></button>
              <button class="btn btn-xs btn-danger" onclick="openCancelModal(<?= $s->id ?>)" title="Cancel"><i class="fa-solid fa-stop"></i></button>
              <?php elseif ($s->status === 'paused'): ?>
              <button class="btn btn-xs btn-success" onclick="resumeSub(<?= $s->id ?>,this)" title="Resume"><i class="fa-solid fa-play"></i> Resume</button>
              <button class="btn btn-xs btn-danger" onclick="openCancelModal(<?= $s->id ?>)" title="Cancel"><i class="fa-solid fa-stop"></i></button>
              <?php endif; ?>
              <button class="btn btn-xs btn-outline" onclick="viewLogs(<?= $s->id ?>)" title="View audit log"><i class="fa-solid fa-timeline"></i></button>
              <?php if ($s->admin_notes): ?>
              <span title="<?= e($s->admin_notes) ?>" style="cursor:help"><i class="fa-solid fa-note-sticky" style="color:var(--ora)"></i></span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- ── Reject Modal ─────────────────────────────────────────────── -->
<div class="modal-overlay" id="rejectModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <div class="modal-header">
      <h2><i class="fa-solid fa-ban" style="color:var(--red)"></i> Reject Subscription</h2>
      <button class="modal-close" onclick="document.getElementById('rejectModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <input type="hidden" id="rejectSubId" value="0">
      <div class="form-group">
        <label class="form-label required">Reason for Rejection</label>
        <textarea id="rejectReason" class="form-control" rows="3" placeholder="Explain why this subscription is being rejected…"></textarea>
      </div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="document.getElementById('rejectModal').classList.remove('open')">Cancel</button>
      <button class="btn btn-danger" onclick="confirmReject()"><i class="fa-solid fa-ban"></i> Reject Subscription</button>
    </div>
  </div>
</div>

<!-- ── Cancel Modal ─────────────────────────────────────────────── -->
<div class="modal-overlay" id="cancelModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <div class="modal-header">
      <h2><i class="fa-solid fa-stop" style="color:var(--red)"></i> Cancel Subscription</h2>
      <button class="modal-close" onclick="document.getElementById('cancelModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <input type="hidden" id="cancelSubId" value="0">
      <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">This will stop all copy trading for this subscription. Open positions will NOT be closed automatically.</p>
      <div class="form-group">
        <label class="form-label">Reason <small style="font-weight:400">(optional)</small></label>
        <textarea id="cancelReason" class="form-control" rows="2" placeholder="Reason for cancellation…"></textarea>
      </div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="document.getElementById('cancelModal').classList.remove('open')">Keep Active</button>
      <button class="btn btn-danger" onclick="confirmCancel()"><i class="fa-solid fa-stop"></i> Cancel Subscription</button>
    </div>
  </div>
</div>

<!-- ── Logs Modal ─────────────────────────────────────────────────── -->
<div class="modal-overlay" id="logsModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal" style="max-width:620px">
    <div class="modal-header">
      <h2><i class="fa-solid fa-timeline" style="color:var(--acc)"></i> Subscription Audit Log</h2>
      <button class="modal-close" onclick="document.getElementById('logsModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-body" id="logsContent">
      <div class="loading-state"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</div>
    </div>
  </div>
</div>

<style>
.ct-stats-row{display:flex;gap:10px;flex-wrap:wrap}
.ct-stat{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:12px 18px;display:flex;align-items:center;gap:10px;text-decoration:none;transition:.2s;cursor:pointer}
.ct-stat:hover,.ct-stat.active{border-color:var(--acc);background:rgba(79,140,255,.07)}
.ct-stat-num{font-size:20px;font-weight:800;color:var(--fg1)}
.ct-stat-lbl{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}
.sub-actions{display:flex;gap:5px;flex-wrap:wrap;align-items:center}
.fw-600{font-weight:600}
.text-xs{font-size:11px}
.mt-1{margin-top:4px}
.ct-filters{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:12px 16px}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';

function filterTable(q) {
    q = q.toLowerCase();
    document.querySelectorAll('.sub-row').forEach(r => {
        r.style.display = !q || r.dataset.search.includes(q) ? '' : 'none';
    });
}

function toggleAllChecks(checked) {
    document.querySelectorAll('.sub-check').forEach(c => c.checked = checked);
}

function approveSub(id, btn) {
    if (!confirm('Approve and activate this subscription? Copy trading will start immediately.')) return;
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    post({action:'approve',sub_id:id}).then(d => {
        if (d.ok) { showToast(d.msg, 'success'); setTimeout(()=>location.reload(), 1000); }
        else { showToast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}

function pauseSub(id, btn) {
    const orig = btn.innerHTML; btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    post({action:'pause',sub_id:id}).then(d=>{
        if(d.ok){showToast('Subscription paused','success');setTimeout(()=>location.reload(),800);}
        else{showToast(d.msg||'Failed','error');btn.disabled=false;btn.innerHTML=orig;}
    });
}

function resumeSub(id, btn) {
    const orig = btn.innerHTML; btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    post({action:'resume',sub_id:id}).then(d=>{
        if(d.ok){showToast('Subscription resumed','success');setTimeout(()=>location.reload(),800);}
        else{showToast(d.msg||'Failed','error');btn.disabled=false;btn.innerHTML=orig;}
    });
}

function openRejectModal(id) {
    document.getElementById('rejectSubId').value = id;
    document.getElementById('rejectReason').value = '';
    document.getElementById('rejectModal').classList.add('open');
}

function confirmReject() {
    const id = document.getElementById('rejectSubId').value;
    const reason = document.getElementById('rejectReason').value.trim();
    if (!reason) { showToast('Please provide a rejection reason','warning'); return; }
    post({action:'reject',sub_id:id,reason}).then(d=>{
        if(d.ok){document.getElementById('rejectModal').classList.remove('open');showToast('Subscription rejected','success');setTimeout(()=>location.reload(),800);}
        else{showToast(d.msg||'Failed','error');}
    });
}

function openCancelModal(id) {
    document.getElementById('cancelSubId').value = id;
    document.getElementById('cancelReason').value = '';
    document.getElementById('cancelModal').classList.add('open');
}

function confirmCancel() {
    const id = document.getElementById('cancelSubId').value;
    const reason = document.getElementById('cancelReason').value.trim();
    post({action:'cancel',sub_id:id,reason}).then(d=>{
        if(d.ok){document.getElementById('cancelModal').classList.remove('open');showToast('Subscription cancelled','success');setTimeout(()=>location.reload(),800);}
        else{showToast(d.msg||'Failed','error');}
    });
}

function viewLogs(id) {
    document.getElementById('logsModal').classList.add('open');
    document.getElementById('logsContent').innerHTML = '<div class="loading-state"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</div>';
    post({action:'get_logs',sub_id:id}).then(d=>{
        if(!d.ok||!d.logs?.length){document.getElementById('logsContent').innerHTML='<p style="color:var(--muted);font-size:13px">No log entries.</p>';return;}
        const icons={activate:'fa-check-circle',pause:'fa-pause',resume:'fa-play',cancel:'fa-stop',reject:'fa-ban',create:'fa-plus-circle'};
        const cols={activate:'var(--gre)',pause:'var(--ora)',resume:'var(--gre)',cancel:'var(--red)',reject:'var(--red)',create:'var(--acc)'};
        document.getElementById('logsContent').innerHTML = '<div class="timeline">'+d.logs.map(l=>`
            <div class="tl-item">
                <div class="tl-dot" style="background:${cols[l.action]||'var(--muted)'}">
                    <i class="fa-solid ${icons[l.action]||'fa-circle'}"></i>
                </div>
                <div class="tl-body">
                    <div class="tl-title">${l.action.charAt(0).toUpperCase()+l.action.slice(1)}
                        ${l.old_status?`<span class="badge badge-secondary" style="font-size:10px">${l.old_status}</span>→<span class="badge" style="font-size:10px">${l.new_status}</span>`:''}
                    </div>
                    ${l.notes?`<div class="tl-note">${l.notes}</div>`:''}
                    <div class="tl-meta">by ${l.performed_by||'—'} · ${l.created_at}</div>
                </div>
            </div>`).join('')+'</div>';
    });
}

function bulkApprove() {
    const checked = [...document.querySelectorAll('.sub-check:checked')].map(c=>c.value);
    if (!checked.length) { showToast('No subscriptions selected','warning'); return; }
    if (!confirm(`Approve and activate ${checked.length} subscription(s)?`)) return;
    post({action:'bulk_approve',ids:JSON.stringify(checked)}).then(d=>{
        if(d.ok){showToast(`Approved ${d.approved} subscription(s)`+(d.errors?.length?` (${d.errors.length} failed)`:''),'success');setTimeout(()=>location.reload(),1200);}
        else{showToast(d.msg||'Failed','error');}
    });
}

function post(data) {
    data._ajax = 1; data._csrf = CSRF;
    return fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams(data)}).then(r=>r.json());
}
function resyncSub(id, btn) {
    if (!confirm('Request position resync for this subscription? The cron engine will copy all open master positions.')) return;
    btn.disabled = true;
    post({action:'resync', sub_id:id}).then(d=>{
        showToast(d.msg, d.ok?'success':'danger');
        btn.disabled = false;
    });
}
function payFees(id, btn) {
    if (!confirm('Collect subscription fee now for this subscription?')) return;
    btn.disabled = true;
    post({action:'pay_fees_now', sub_id:id}).then(d=>{
        showToast(d.msg, d.ok?'success':'danger');
        btn.disabled = false;
        if (d.ok) setTimeout(()=>location.reload(), 1200);
    });
}
function openSubSettings(id, settings) {
    document.getElementById('ss-sub-id').value = id;
    document.getElementById('ss-alloc').value = settings.allocation_method || 'prop_equity_ratio';
    document.getElementById('ss-ratio').value = settings.risk_ratio || 1;
    document.getElementById('ss-limit').value = settings.risk_limit || '';
    document.getElementById('ss-plan').value  = settings.plan_id || '';
    document.getElementById('sub-settings-modal').classList.add('open');
}
function saveSubSettings(btn) {
    const id = document.getElementById('ss-sub-id').value;
    btn.disabled = true;
    post({
        action: 'save_sub_settings', sub_id: id,
        allocation_method: document.getElementById('ss-alloc').value,
        risk_ratio: document.getElementById('ss-ratio').value,
        subscription_risk_limit: document.getElementById('ss-limit').value,
        plan_id: document.getElementById('ss-plan').value,
    }).then(d=>{
        showToast(d.msg, d.ok?'success':'danger');
        btn.disabled = false;
        if (d.ok) { document.getElementById('sub-settings-modal').classList.remove('open'); setTimeout(()=>location.reload(),800); }
    });
}
</script>

<!-- Sub Settings Modal -->
<div class="modal-overlay" id="sub-settings-modal">
  <div class="modal" style="max-width:440px">
    <div class="modal-header"><h3><i class="fa-solid fa-sliders"></i> Subscription Settings</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
    <div style="padding:16px 18px;display:flex;flex-direction:column;gap:12px">
      <input type="hidden" id="ss-sub-id">
      <div class="form-group">
        <label class="form-label">Allocation Method</label>
        <select id="ss-alloc" class="form-control">
          <option value="prop_equity_ratio">Proportional to Equity × Ratio (default)</option>
          <option value="prop_balance_ratio">Proportional to Balance × Ratio</option>
          <option value="prop_equity">Proportional to Equity</option>
          <option value="prop_balance">Proportional to Balance</option>
          <option value="fixed_lot">Fixed Lot</option>
          <option value="ratio_multiplier">Ratio Multiplier</option>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Risk Ratio <small style="color:var(--fg2)">(0.1 – 10.0)</small></label>
        <input type="number" id="ss-ratio" class="form-control" min="0.01" max="10" step="0.1" value="1">
      </div>
      <div class="form-group">
        <label class="form-label">Subscription Risk Limit ($) <small style="color:var(--fg2)">(leave blank = no limit)</small></label>
        <input type="number" id="ss-limit" class="form-control" min="0" step="1" placeholder="e.g. 500">
      </div>
      <div class="form-group">
        <label class="form-label">Fee Plan ID <small style="color:var(--fg2)">(override)</small></label>
        <input type="number" id="ss-plan" class="form-control" min="0" placeholder="Leave blank for default">
      </div>
      <button class="btn btn-primary" onclick="saveSubSettings(this)"><i class="fa-solid fa-save"></i> Save Settings</button>
    </div>
  </div>
</div>

<style>
.timeline{display:flex;flex-direction:column;gap:12px}
.tl-item{display:flex;gap:12px;align-items:flex-start}
.tl-dot{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:12px;color:#fff;flex-shrink:0}
.tl-title{font-size:13px;font-weight:600;color:var(--fg1);display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.tl-note{font-size:12px;color:var(--fg2);margin-top:2px}
.tl-meta{font-size:11px;color:var(--muted);margin-top:2px}
.loading-state{text-align:center;padding:30px;color:var(--muted);font-size:13px}
</style>
<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
