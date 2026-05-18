<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$admin = require_admin('ct_plans');
ct_ensureTables();

$msg = $msgType = '';

// ── AJAX ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'toggle_active') {
        $id = (int)$_POST['id'];
        $p  = ct_getPlan($id);
        if (!$p) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = $p->is_active ? 0 : 1;
        dbAffect("UPDATE ct_service_plans SET is_active=? WHERE id=?", [$new,$id]);
        echo json_encode(['ok'=>true,'is_active'=>$new]);
        exit;
    }
    if ($act === 'delete') {
        $id  = (int)$_POST['id'];
        $cnt = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE plan_id=?",[$id]);
        if ($cnt > 0) { echo json_encode(['ok'=>false,'msg'=>"Cannot delete — $cnt subscriptions use this plan"]); exit; }
        dbAffect("DELETE FROM ct_service_plans WHERE id=?",[$id]);
        audit($admin->id,$admin->name,'ct_plan_delete','ct_plan',$id,'Deleted service plan');
        echo json_encode(['ok'=>true]);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown']); exit;
}

// ── Form ─────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg='CSRF error'; $msgType='danger'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';
    $featuresRaw = array_filter(array_map('trim', explode("\n", $_POST['features_text'] ?? '')));

    $d = [
        'plan_name'       => trim($_POST['plan_name'] ?? ''),
        'description'     => trim($_POST['description'] ?? ''),
        'monthly_fee'     => max(0, (float)($_POST['monthly_fee'] ?? 0)),
        'perf_fee_pct'    => max(0, min(100, (float)($_POST['perf_fee_pct'] ?? 20))),
        'copy_mode'       => in_array($_POST['copy_mode']??'',['ratio','fixed','equity']) ? $_POST['copy_mode'] : 'ratio',
        'lot_multiplier'  => max(0.01, (float)($_POST['lot_multiplier'] ?? 1)),
        'min_lots'        => max(0.01, (float)($_POST['min_lots'] ?? 0.01)),
        'max_lots'        => max(0, (float)($_POST['max_lots'] ?? 0)),
        'copy_sltp'       => !empty($_POST['copy_sltp']) ? 1 : 0,
        'copy_pending'    => !empty($_POST['copy_pending']) ? 1 : 0,
        'equity_stop_pct' => max(0, min(100, (float)($_POST['equity_stop_pct'] ?? 0))),
        'features'        => $featuresRaw ? json_encode(array_values($featuresRaw)) : null,
        'is_active'       => !empty($_POST['is_active']) ? 1 : 0,
        'sort_order'      => (int)($_POST['sort_order'] ?? 0),
    ];

    if (!$d['plan_name']) { $msg='Plan name is required.'; $msgType='danger'; goto RENDER; }

    if ($act === 'create') {
        $id = ct_createPlan($d);
        audit($admin->id,$admin->name,'ct_plan_create','ct_plan',$id,"Created plan: {$d['plan_name']}");
        $msg = 'Service plan created.'; $msgType = 'success';
    } elseif ($act === 'edit') {
        $id = (int)($_POST['edit_id'] ?? 0);
        ct_updatePlan($id, $d);
        audit($admin->id,$admin->name,'ct_plan_edit','ct_plan',$id,"Updated plan: {$d['plan_name']}");
        $msg = 'Plan updated.'; $msgType = 'success';
    }
}

RENDER:
$plans = ct_getPlans(false);

$pageTitle   = 'Service Plans';
$pageSection = 'ct_plans';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4"><i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?></div>
<?php endif; ?>

<div class="page-header mb-4">
  <div>
    <h1 class="page-title"><i class="fa-solid fa-layer-group" style="color:var(--purple,#a78bfa)"></i> Service Plans</h1>
    <p class="page-sub">Define the copy trading tiers available to your clients</p>
  </div>
  <button class="btn btn-primary" onclick="openCreatePlan()"><i class="fa-solid fa-plus"></i> New Plan</button>
</div>

<!-- ── Plan Cards ─────────────────────────────────────────────── -->
<?php if (empty($plans)): ?>
<div class="empty-card">
  <i class="fa-solid fa-layer-group fa-2x mb-3" style="opacity:.3"></i>
  <h3>No Service Plans Yet</h3>
  <p>Create your first service plan to let clients choose a copy trading tier.</p>
  <button class="btn btn-primary mt-2" onclick="openCreatePlan()"><i class="fa-solid fa-plus"></i> Create First Plan</button>
</div>
<?php else: ?>
<div class="plans-grid">
  <?php foreach ($plans as $p):
    $features = $p->features ? json_decode($p->features, true) : [];
    $subCount = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE plan_id=? AND status IN ('active','paused','pending')", [$p->id]);
  ?>
  <div class="plan-card <?= !$p->is_active ? 'inactive' : '' ?>" id="pc-<?= $p->id ?>">
    <div class="pc-header">
      <div class="pc-icon"><i class="fa-solid fa-layer-group"></i></div>
      <div>
        <div class="pc-name"><?= e($p->plan_name) ?></div>
        <div class="pc-price"><?= $p->monthly_fee > 0 ? '$'.number_format($p->monthly_fee,2).'/mo' : 'Free' ?></div>
      </div>
      <div style="margin-left:auto">
        <?php if (!$p->is_active): ?><span class="badge badge-secondary">Inactive</span><?php else: ?><span class="badge badge-green">Active</span><?php endif; ?>
      </div>
    </div>

    <?php if ($p->description): ?>
    <p class="pc-desc"><?= e(mb_substr($p->description,0,100)).(mb_strlen($p->description)>100?'…':'') ?></p>
    <?php endif; ?>

    <div class="pc-params">
      <span title="Performance fee"><i class="fa-solid fa-percent" style="color:var(--ora)"></i> <?= $p->perf_fee_pct ?>% fee</span>
      <span title="Copy mode"><i class="fa-solid fa-layer-group" style="color:var(--acc)"></i> <?= ucfirst($p->copy_mode) ?></span>
      <span title="Lot multiplier"><i class="fa-solid fa-times" style="color:var(--gre)"></i> <?= $p->lot_multiplier ?>× lots</span>
      <?php if ($p->equity_stop_pct > 0): ?><span title="Equity stop"><i class="fa-solid fa-shield-halved" style="color:var(--red)"></i> <?= $p->equity_stop_pct ?>% stop</span><?php endif; ?>
      <?php if ($p->copy_sltp): ?><span><i class="fa-solid fa-crosshairs" style="color:var(--gre)"></i> SL/TP</span><?php endif; ?>
      <?php if ($p->copy_pending): ?><span><i class="fa-solid fa-clock-rotate-left" style="color:var(--acc)"></i> Pending</span><?php endif; ?>
    </div>

    <?php if ($features): ?>
    <ul class="pc-features">
      <?php foreach (array_slice($features, 0, 4) as $f): ?>
      <li><i class="fa-solid fa-check" style="color:var(--gre)"></i> <?= e($f) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <div class="pc-footer">
      <span class="pc-subs"><i class="fa-solid fa-user-group"></i> <?= $subCount ?> subscribers</span>
      <div style="display:flex;gap:6px">
        <button class="btn btn-sm btn-outline" onclick="openEditPlan(<?= $p->id ?>)"><i class="fa-solid fa-pen"></i></button>
        <button class="btn btn-sm btn-<?= $p->is_active?'warning':'success' ?>" onclick="togglePlanActive(<?= $p->id ?>,this)">
          <?= $p->is_active ? '<i class="fa-solid fa-pause"></i> Deactivate' : '<i class="fa-solid fa-play"></i> Activate' ?>
        </button>
        <?php if ($subCount === 0): ?>
        <button class="btn btn-sm btn-danger" onclick="deletePlan(<?= $p->id ?>,this)"><i class="fa-solid fa-trash"></i></button>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── Plan Modal ─────────────────────────────────────────────── -->
<div class="modal-overlay" id="planModal" onclick="closePlanModal(event)">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h2><i class="fa-solid fa-layer-group" style="color:var(--purple,#a78bfa)"></i> <span id="planModalTitle">New Service Plan</span></h2>
      <button class="modal-close" onclick="document.getElementById('planModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="POST" id="planForm">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" id="planAction" value="create">
      <input type="hidden" name="edit_id" id="planEditId" value="0">

      <div class="modal-body">
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label required">Plan Name</label>
            <input type="text" name="plan_name" id="fp_name" class="form-control" required maxlength="100" placeholder="e.g. Professional">
          </div>
          <div class="form-group">
            <label class="form-label">Monthly Fee ($)</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
            <input type="number" name="monthly_fee" id="fp_fee" class="form-control" value="0" min="0" step="0.01"></div>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Description</label>
          <textarea name="description" id="fp_desc" class="form-control" rows="2" placeholder="Brief plan description…"></textarea>
        </div>
        <div class="form-grid-3">
          <div class="form-group">
            <label class="form-label">Performance Fee %</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
            <input type="number" name="perf_fee_pct" id="fp_perf" class="form-control" value="20" min="0" max="100" step="0.5"></div>
          </div>
          <div class="form-group">
            <label class="form-label">Copy Mode</label>
            <select name="copy_mode" id="fp_mode" class="form-control">
              <option value="ratio">Proportional (Ratio)</option>
              <option value="fixed">Fixed Lots</option>
              <option value="equity">Equity-Based</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Lot Multiplier</label>
            <input type="number" name="lot_multiplier" id="fp_mult" class="form-control" value="1" min="0.01" step="0.01">
          </div>
        </div>
        <div class="form-grid-3">
          <div class="form-group">
            <label class="form-label">Min Lots</label>
            <input type="number" name="min_lots" id="fp_min" class="form-control" value="0.01" min="0.01" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Max Lots <small style="font-weight:400">(0=∞)</small></label>
            <input type="number" name="max_lots" id="fp_max" class="form-control" value="0" min="0" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Equity Stop % <small style="font-weight:400">(0=off)</small></label>
            <input type="number" name="equity_stop_pct" id="fp_estop" class="form-control" value="0" min="0" max="100" step="1">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Features <small style="font-weight:400">(one per line)</small></label>
          <textarea name="features_text" id="fp_features" class="form-control" rows="4" placeholder="e.g.&#10;Copy SL/TP&#10;Equity protection&#10;Priority support"></textarea>
        </div>
        <div class="form-grid-3" style="margin-bottom:14px">
          <label class="toggle-label">
            <input type="checkbox" name="copy_sltp" id="fp_sltp" value="1" checked>
            <span class="toggle-switch"></span>
            <span>Copy SL/TP</span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="copy_pending" id="fp_pending" value="1">
            <span class="toggle-switch"></span>
            <span>Copy Pending Orders</span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="is_active" id="fp_active" value="1" checked>
            <span class="toggle-switch"></span>
            <span>Active (visible)</span>
          </label>
        </div>
        <div class="form-group">
          <label class="form-label">Sort Order <small style="font-weight:400">(lower = first)</small></label>
          <input type="number" name="sort_order" id="fp_sort" class="form-control" value="0" min="0" style="max-width:120px">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="document.getElementById('planModal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <span id="planSaveText">Create Plan</span></button>
      </div>
    </form>
  </div>
</div>

<style>
.plans-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px}
.plan-card{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:20px;transition:.2s;position:relative;overflow:hidden}
.plan-card::before{content:'';position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg,var(--purple,#a78bfa),var(--acc))}
.plan-card.inactive{opacity:.6}
.pc-header{display:flex;align-items:center;gap:12px;margin-bottom:12px}
.pc-icon{width:44px;height:44px;border-radius:12px;background:rgba(167,139,250,.12);color:var(--purple,#a78bfa);display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.pc-name{font-size:16px;font-weight:700;color:var(--fg1)}
.pc-price{font-size:13px;color:var(--acc);font-weight:600;margin-top:2px}
.pc-desc{font-size:13px;color:var(--fg2);margin-bottom:12px;line-height:1.5}
.pc-params{display:flex;gap:10px;flex-wrap:wrap;font-size:12px;color:var(--fg2);padding:8px 0;border-top:1px solid var(--bor);border-bottom:1px solid var(--bor);margin-bottom:12px}
.pc-params span{display:flex;align-items:center;gap:4px}
.pc-features{list-style:none;margin:0 0 12px;padding:0;font-size:13px;color:var(--fg2)}
.pc-features li{display:flex;align-items:center;gap:6px;padding:2px 0}
.pc-footer{display:flex;justify-content:space-between;align-items:center}
.pc-subs{font-size:12px;color:var(--muted);display:flex;align-items:center;gap:5px}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';
const plans = <?= json_encode(array_column($plans, null, 'id')) ?>;

function openCreatePlan() {
    document.getElementById('planModalTitle').textContent = 'New Service Plan';
    document.getElementById('planAction').value = 'create';
    document.getElementById('planSaveText').textContent = 'Create Plan';
    document.getElementById('planForm').reset();
    document.getElementById('planEditId').value = '0';
    document.getElementById('fp_active').checked = true;
    document.getElementById('fp_sltp').checked = true;
    document.getElementById('planModal').classList.add('open');
}

function openEditPlan(id) {
    const p = plans[id]; if (!p) return;
    document.getElementById('planModalTitle').textContent = 'Edit Plan';
    document.getElementById('planAction').value = 'edit';
    document.getElementById('planEditId').value = id;
    document.getElementById('planSaveText').textContent = 'Save Changes';
    document.getElementById('fp_name').value = p.plan_name;
    document.getElementById('fp_fee').value = p.monthly_fee;
    document.getElementById('fp_desc').value = p.description || '';
    document.getElementById('fp_perf').value = p.perf_fee_pct;
    document.getElementById('fp_mode').value = p.copy_mode;
    document.getElementById('fp_mult').value = p.lot_multiplier;
    document.getElementById('fp_min').value = p.min_lots;
    document.getElementById('fp_max').value = p.max_lots;
    document.getElementById('fp_estop').value = p.equity_stop_pct;
    document.getElementById('fp_sltp').checked = p.copy_sltp == 1;
    document.getElementById('fp_pending').checked = p.copy_pending == 1;
    document.getElementById('fp_active').checked = p.is_active == 1;
    document.getElementById('fp_sort').value = p.sort_order;
    const feats = p.features ? JSON.parse(p.features) : [];
    document.getElementById('fp_features').value = feats.join('\n');
    document.getElementById('planModal').classList.add('open');
}

function closePlanModal(e) { if(e.target===document.getElementById('planModal')) document.getElementById('planModal').classList.remove('open'); }

function togglePlanActive(id, btn) {
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({_ajax:1,action:'toggle_active',id,_csrf:CSRF})})
    .then(r=>r.json()).then(d=>{
        if(d.ok){showToast(d.is_active?'Plan activated':'Plan deactivated','success');setTimeout(()=>location.reload(),800);}
        else{showToast(d.msg||'Failed','error');btn.disabled=false;btn.innerHTML=orig;}
    });
}

function deletePlan(id, btn) {
    if(!confirm('Delete this plan permanently?')) return;
    const orig=btn.innerHTML; btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:new URLSearchParams({_ajax:1,action:'delete',id,_csrf:CSRF})})
    .then(r=>r.json()).then(d=>{
        if(d.ok){document.getElementById('pc-'+id).remove();showToast('Plan deleted','success');}
        else{showToast(d.msg||'Failed','error');btn.disabled=false;btn.innerHTML=orig;}
    });
}
</script>
<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
