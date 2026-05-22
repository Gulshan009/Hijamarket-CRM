<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('onboarding');

// ── AJAX handlers ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_ajax();
    $act = $_POST['action'] ?? '';

    if ($act === 'save') {
        $id    = (int)($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $desc  = trim($_POST['description'] ?? '');
        $icon  = trim($_POST['icon'] ?? 'fa-circle-check');
        $order = (int)($_POST['step_order'] ?? 99);
        $key   = trim($_POST['trigger_key'] ?? '');
        $reward= trim($_POST['reward_text'] ?? '');
        $active= isset($_POST['is_active']) ? 1 : 0;

        if (!$title) { jsonResp(['success'=>false,'error'=>'Title is required']); }

        if ($id) {
            dbAffect("UPDATE crm_onboarding_steps SET title=?,description=?,icon=?,step_order=?,trigger_key=?,reward_text=?,is_active=? WHERE id=?",
                [$title,$desc,$icon,$order,$key?:null,$reward?:null,$active,$id]);
            audit($admin->id,$admin->name,'update','onboarding_step',$id,"Updated: $title");
        } else {
            $id = dbExec("INSERT INTO crm_onboarding_steps (title,description,icon,step_order,trigger_key,reward_text,is_active) VALUES (?,?,?,?,?,?,?)",
                [$title,$desc,$icon,$order,$key?:null,$reward?:null,$active]);
            audit($admin->id,$admin->name,'create','onboarding_step',$id,"Created: $title");
        }
        jsonResp(['success'=>true,'id'=>$id]);
    }

    if ($act === 'toggle') {
        $id  = (int)($_POST['id'] ?? 0);
        $val = (int)($_POST['is_active'] ?? 0);
        dbAffect("UPDATE crm_onboarding_steps SET is_active=? WHERE id=?",[$val,$id]);
        jsonResp(['success'=>true]);
    }

    if ($act === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        dbAffect("DELETE FROM crm_onboarding_steps WHERE id=?",[$id]);
        dbAffect("DELETE FROM crm_client_onboarding WHERE step_id=?",[$id]);
        audit($admin->id,$admin->name,'delete','onboarding_step',$id,'Deleted step');
        jsonResp(['success'=>true]);
    }

    if ($act === 'reorder') {
        $ids = json_decode($_POST['ids'] ?? '[]', true);
        if (is_array($ids)) {
            foreach ($ids as $pos => $sid) {
                dbAffect("UPDATE crm_onboarding_steps SET step_order=? WHERE id=?",[$pos+1,(int)$sid]);
            }
        }
        jsonResp(['success'=>true]);
    }

    jsonResp(['success'=>false,'error'=>'Unknown action']);
}

$steps = dbRows("SELECT * FROM crm_onboarding_steps ORDER BY step_order ASC");

// Completion stats
$totalClients   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active'");
$completedAll   = (int)dbVal("SELECT COUNT(DISTINCT client_id) FROM crm_client_onboarding co
    JOIN crm_onboarding_steps s ON s.id=co.step_id
    GROUP BY co.client_id HAVING COUNT(DISTINCT co.step_id)=(SELECT COUNT(*) FROM crm_onboarding_steps WHERE is_active=1)");

$triggerKeys = ['email_verified','kyc_approved','first_deposit','mt5_linked','first_ct_sub','ib_applied'];

$pageTitle = 'Onboarding Steps'; $pageSection = 'onboarding';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-list-check"></i> Client Onboarding</h1>
    <p class="page-sub">Configure the setup checklist shown on every client dashboard.</p>
  </div>
  <button class="btn btn-primary" onclick="openStep(null)"><i class="fa-solid fa-plus"></i> Add Step</button>
</div>

<!-- Stats strip -->
<div class="summary-strip" style="margin-bottom:24px">
  <div class="summary-item"><span class="s-lbl">Total Steps</span><strong><?= count($steps) ?></strong></div>
  <div class="summary-item"><span class="s-lbl">Active</span><strong><?= count(array_filter($steps,fn($s)=>$s->is_active)) ?></strong></div>
  <div class="summary-item"><span class="s-lbl">Active Clients</span><strong><?= $totalClients ?></strong></div>
  <div class="summary-item"><span class="s-lbl">Fully Completed</span><strong><?= $completedAll ?></strong></div>
</div>

<!-- Steps table -->
<div class="card" style="padding:0">
  <div style="padding:18px 22px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between">
    <h2 style="margin:0;font-size:15px"><i class="fa-solid fa-grip-lines"></i> Steps (drag to reorder)</h2>
    <span style="font-size:12px;color:var(--fg2)">Changes save automatically</span>
  </div>
  <?php if (!$steps): ?>
  <div class="empty"><i class="fa-solid fa-list-check"></i><p>No steps yet. Add your first onboarding step.</p></div>
  <?php else: ?>
  <div id="steps-sortable">
    <?php foreach ($steps as $s): ?>
    <div class="step-row" data-id="<?= $s->id ?>" style="display:flex;align-items:center;gap:14px;padding:14px 22px;border-bottom:1px solid var(--bor);cursor:grab;transition:background .15s">
      <i class="fa-solid fa-grip-vertical" style="color:var(--fg3);font-size:14px;flex-shrink:0"></i>
      <div style="width:36px;height:36px;border-radius:10px;background:var(--acc-g);display:flex;align-items:center;justify-content:center;flex-shrink:0">
        <i class="fa-solid <?= e($s->icon) ?>" style="color:var(--acc);font-size:14px"></i>
      </div>
      <div style="flex:1;min-width:0">
        <div style="font-weight:600;font-size:13px"><?= e($s->title) ?></div>
        <?php if ($s->description): ?>
        <div style="font-size:12px;color:var(--fg2);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($s->description) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($s->trigger_key): ?>
      <span class="badge badge-secondary badge-nd" style="font-size:11px;white-space:nowrap"><?= e($s->trigger_key) ?></span>
      <?php endif; ?>
      <?php if ($s->reward_text): ?>
      <span style="font-size:11px;color:var(--green)"><i class="fa-solid fa-gift"></i> <?= e($s->reward_text) ?></span>
      <?php endif; ?>

      <!-- Completion count -->
      <?php $cnt = (int)dbVal("SELECT COUNT(*) FROM crm_client_onboarding WHERE step_id=?",[$s->id]); ?>
      <span style="font-size:11px;color:var(--fg2);white-space:nowrap"><?= $cnt ?> done</span>

      <!-- Toggle -->
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;color:var(--fg2);white-space:nowrap">
        <input type="checkbox" class="step-toggle" data-id="<?= $s->id ?>" <?= $s->is_active?'checked':'' ?> style="accent-color:var(--acc)">
        Active
      </label>

      <div style="display:flex;gap:6px;flex-shrink:0">
        <button class="btn btn-sm btn-outline" onclick='openStep(<?= json_encode($s) ?>)'><i class="fa-solid fa-pencil"></i></button>
        <button class="btn btn-sm" style="background:var(--red-g);color:var(--red);border:1px solid var(--red)" onclick="deleteStep(<?= $s->id ?>,<?= json_encode($s->title) ?>)"><i class="fa-solid fa-trash"></i></button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Per-step completion breakdown -->
<div class="card" style="margin-top:20px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i> Completion Breakdown</h2></div>
  <div style="display:flex;flex-direction:column;gap:10px;padding-top:4px">
    <?php
    $activeSteps = array_filter($steps, fn($s) => $s->is_active);
    foreach ($activeSteps as $s):
        $cnt = (int)dbVal("SELECT COUNT(*) FROM crm_client_onboarding WHERE step_id=?",[$s->id]);
        $pct = $totalClients > 0 ? round($cnt / $totalClients * 100) : 0;
    ?>
    <div style="display:flex;align-items:center;gap:12px">
      <div style="width:180px;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($s->title) ?></div>
      <div style="flex:1;background:var(--inp);border-radius:4px;height:8px;overflow:hidden">
        <div style="height:100%;width:<?= $pct ?>%;background:linear-gradient(90deg,var(--acc),var(--acc2));transition:width .6s"></div>
      </div>
      <div style="width:60px;text-align:right;font-size:12px;color:var(--fg2)"><?= $cnt ?> / <?= $totalClients ?></div>
      <div style="width:40px;text-align:right;font-weight:700;font-size:13px;color:var(--acc)"><?= $pct ?>%</div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Modal -->
<div id="step-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:9999;display:none;align-items:center;justify-content:center;padding:16px">
  <div style="background:var(--card);border:1px solid var(--bor);border-radius:var(--r);width:100%;max-width:520px;box-shadow:var(--sh-lg)">
    <div style="padding:20px 24px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between">
      <h3 id="modal-title" style="margin:0;font-size:16px">Add Step</h3>
      <button onclick="closeModal()" style="background:none;border:none;cursor:pointer;color:var(--fg2);font-size:18px"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form id="step-form" style="padding:24px;display:flex;flex-direction:column;gap:16px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="f-id" value="">

      <div class="form-group">
        <label class="form-label">Title <span style="color:var(--red)">*</span></label>
        <input type="text" name="title" id="f-title" class="form-control" required placeholder="e.g. Verify Your Email">
      </div>
      <div class="form-group">
        <label class="form-label">Description</label>
        <input type="text" name="description" id="f-desc" class="form-control" placeholder="Short helper text shown below the title">
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label class="form-label">Icon <small style="color:var(--fg2)">(FA solid class)</small></label>
          <div style="display:flex;gap:8px;align-items:center">
            <input type="text" name="icon" id="f-icon" class="form-control" placeholder="fa-circle-check" oninput="document.getElementById('icon-preview').className='fa-solid '+this.value">
            <i id="icon-preview" class="fa-solid fa-circle-check" style="font-size:20px;color:var(--acc);width:24px;flex-shrink:0"></i>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Order</label>
          <input type="number" name="step_order" id="f-order" class="form-control" value="99" min="1">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Auto-complete Trigger</label>
        <select name="trigger_key" id="f-trigger" class="form-control">
          <option value="">— None (manual only) —</option>
          <?php foreach ($triggerKeys as $k): ?>
          <option value="<?= e($k) ?>"><?= e($k) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Reward Text <small style="color:var(--fg2)">(shown when step is completed)</small></label>
        <input type="text" name="reward_text" id="f-reward" class="form-control" placeholder="e.g. +$10 bonus unlocked">
      </div>
      <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px">
        <input type="checkbox" name="is_active" id="f-active" checked style="accent-color:var(--acc)">
        Active (visible to clients)
      </label>
      <div style="display:flex;gap:10px;justify-content:flex-end;padding-top:4px">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Step</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
var _csrf = <?= json_encode(csrf_token()) ?>;

function openStep(data) {
  document.getElementById('modal-title').textContent = data ? 'Edit Step' : 'Add Step';
  document.getElementById('f-id').value      = data ? data.id : '';
  document.getElementById('f-title').value   = data ? data.title : '';
  document.getElementById('f-desc').value    = data ? (data.description||'') : '';
  document.getElementById('f-icon').value    = data ? (data.icon||'fa-circle-check') : 'fa-circle-check';
  document.getElementById('icon-preview').className = 'fa-solid '+(data?data.icon:'fa-circle-check');
  document.getElementById('f-order').value   = data ? data.step_order : 99;
  document.getElementById('f-trigger').value = data ? (data.trigger_key||'') : '';
  document.getElementById('f-reward').value  = data ? (data.reward_text||'') : '';
  document.getElementById('f-active').checked = data ? !!parseInt(data.is_active) : true;
  var m = document.getElementById('step-modal');
  m.style.display = 'flex';
}
function closeModal() { document.getElementById('step-modal').style.display='none'; }

document.getElementById('step-form').addEventListener('submit', function(e) {
  e.preventDefault();
  var fd = new FormData(this);
  if (!document.getElementById('f-active').checked) fd.delete('is_active');
  fetch('', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':_csrf}, body:fd})
    .then(r=>r.json()).then(d=>{
      if (d.success) location.reload();
      else alert(d.error||'Save failed');
    });
});

function deleteStep(id, title) {
  if (!confirm('Delete step "'+title+'"? This also removes all client completion records for this step.')) return;
  var fd = new FormData(); fd.append('action','delete'); fd.append('id',id);
  fetch('', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':_csrf}, body:fd})
    .then(r=>r.json()).then(d=>{ if(d.success) location.reload(); });
}

// Toggle active state inline
document.querySelectorAll('.step-toggle').forEach(function(cb) {
  cb.addEventListener('change', function() {
    var fd = new FormData();
    fd.append('action','toggle'); fd.append('id',this.dataset.id); fd.append('is_active',this.checked?1:0);
    fetch('', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':_csrf}, body:fd});
  });
});

// Drag-to-reorder (vanilla, no library needed)
(function(){
  var list = document.getElementById('steps-sortable');
  if (!list) return;
  var dragged;
  list.querySelectorAll('.step-row').forEach(function(row){
    row.draggable = true;
    row.addEventListener('dragstart', function(){ dragged=this; this.style.opacity='.4'; });
    row.addEventListener('dragend',   function(){ this.style.opacity='1'; saveOrder(); });
    row.addEventListener('dragover',  function(e){ e.preventDefault(); var r=this.getBoundingClientRect(); if(e.clientY<r.top+r.height/2) list.insertBefore(dragged,this); else list.insertBefore(dragged,this.nextSibling); });
  });
  function saveOrder(){
    var ids = Array.from(list.querySelectorAll('.step-row')).map(function(r){ return r.dataset.id; });
    var fd = new FormData(); fd.append('action','reorder'); fd.append('ids',JSON.stringify(ids));
    fetch('', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':_csrf}, body:fd});
  }
})();

// Close modal on backdrop click
document.getElementById('step-modal').addEventListener('click', function(e){ if(e.target===this) closeModal(); });
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
