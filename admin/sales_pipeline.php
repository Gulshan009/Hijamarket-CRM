<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Leads contain prospect PII — hide from demo
if (isDemoMode()) { header('Location: index.php'); exit; }

// ── Stage definitions ──────────────────────────────────────────────────────────
$STAGES = [
    'new'       => ['label'=>'New',          'color'=>'var(--acc)',   'icon'=>'fa-star'],
    'contacted' => ['label'=>'Contacted',    'color'=>'var(--sky)',   'icon'=>'fa-phone'],
    'qualified' => ['label'=>'Qualified',    'color'=>'var(--green)', 'icon'=>'fa-check-circle'],
    'demo'      => ['label'=>'Demo Funded',  'color'=>'var(--ora)',   'icon'=>'fa-flask'],
    'deposited' => ['label'=>'Live · Funded','color'=>'var(--green)', 'icon'=>'fa-circle-check'],
    'lost'      => ['label'=>'Lost',         'color'=>'var(--red)',   'icon'=>'fa-times-circle'],
];

// ── POST actions ───────────────────────────────────────────────────────────────
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($isAjax ? csrf_check_ajax() : csrf_check())) {
    $act = $_POST['action'] ?? '';

    if ($act === 'move_stage') {
        $lid   = (int)$_POST['lead_id'];
        $stage = $_POST['stage'] ?? '';
        if ($lid && isset($STAGES[$stage])) {
            dbExec("UPDATE crm_leads SET pipeline_stage=?,last_contact=NOW() WHERE id=?", [$stage, $lid]);
            audit($admin->id, $admin->name, 'lead_stage_moved', 'lead', $lid, "→ {$STAGES[$stage]['label']}");
            if ($stage === 'deposited') {
                dbExec("UPDATE crm_leads SET status='converted' WHERE id=? AND status != 'converted'", [$lid]);
            }
            // JSON response for AJAX drag-drop
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['ok'=>true]);
                exit;
            }
            $msg = 'Lead moved to '.$STAGES[$stage]['label'].'.'; $msgType='success';
        }
    }

    elseif ($act === 'set_hot') {
        $lid = (int)$_POST['lead_id'];
        $hot = (int)($_POST['is_hot'] ?? 0);
        dbExec("UPDATE crm_leads SET is_hot=? WHERE id=?", [$hot, $lid]);
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok'=>true]);
            exit;
        }
    }

    elseif ($act === 'update_lead') {
        $lid    = (int)$_POST['lead_id'];
        $stage  = $_POST['stage'] ?? 'new';
        $hot    = isset($_POST['is_hot']) ? 1 : 0;
        $est    = strlen($_POST['est_ticket_size'] ?? '') ? (float)$_POST['est_ticket_size'] : null;
        $next   = trim($_POST['next_action'] ?? '');
        $owner  = (int)($_POST['assigned_to'] ?? 0) ?: null;
        if ($lid && isset($STAGES[$stage])) {
            dbExec("UPDATE crm_leads SET pipeline_stage=?,is_hot=?,est_ticket_size=?,next_action=?,assigned_to=?,last_contact=NOW() WHERE id=?",
                [$stage,$hot,$est,$next,$owner,$lid]);
            audit($admin->id,$admin->name,'lead_updated','lead',$lid,"stage:{$stage}, hot:{$hot}");
            $msg='Lead updated.'; $msgType='success';
        }
    }
}

// ── Filter ─────────────────────────────────────────────────────────────────────
$ownerFilter = (int)($_GET['owner'] ?? 0);
$hotOnly     = !empty($_GET['hot']);

$where  = 'WHERE 1=1'; $params = [];
if ($ownerFilter) { $where .= ' AND l.assigned_to=?'; $params[] = $ownerFilter; }
if ($hotOnly)     { $where .= ' AND l.is_hot=1'; }

// Load all leads for kanban (no pagination — kanban shows all)
$allLeads = dbRows(
    "SELECT l.*,
        a.name AS admin_name
     FROM crm_leads l
     LEFT JOIN crm_admins a ON a.id=l.assigned_to
     $where
     ORDER BY l.is_hot DESC, l.created_at DESC",
    $params
);

// Group by stage
$byStage = [];
foreach ($STAGES as $sk => $_) $byStage[$sk] = [];
foreach ($allLeads as $lead) {
    $s = isset($STAGES[$lead->pipeline_stage]) ? $lead->pipeline_stage : 'new';
    $byStage[$s][] = $lead;
}

// KPI stats (week)
$weekAgo   = date('Y-m-d', strtotime('-7 days'));
$newWeek   = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE created_at >= ?", [$weekAgo]);
$hotCount  = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE is_hot=1");
$converted = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE pipeline_stage='deposited'");
$total     = (int)dbVal("SELECT COUNT(*) FROM crm_leads");
$lostCount = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE pipeline_stage='lost'");
$convRate  = $total > 0 ? round($converted / $total * 100, 1) : 0;
$avgTicket = (float)dbVal("SELECT COALESCE(AVG(est_ticket_size),0) FROM crm_leads WHERE est_ticket_size IS NOT NULL");
$funnelVal = (float)dbVal("SELECT COALESCE(SUM(est_ticket_size),0) FROM crm_leads WHERE pipeline_stage NOT IN ('lost','deposited') AND est_ticket_size IS NOT NULL");

$admins    = dbRows("SELECT id,name FROM crm_admins ORDER BY name");

$pageTitle = 'Sales Pipeline'; $pageSection = 'sales_pipeline';
ob_start(); ?>

<style>
.kanban-wrap{display:grid;grid-template-columns:repeat(6,minmax(230px,1fr));gap:10px;height:calc(100vh - 260px);overflow-x:auto;padding:0 2px}
.kanban-col{display:flex;flex-direction:column;background:var(--glass);border:1px solid var(--glass-bor);border-radius:var(--r);overflow:hidden;min-height:0}
.kanban-col-hdr{padding:10px 12px;border-bottom:1px solid var(--glass-bor);display:flex;align-items:center;gap:8px;flex-shrink:0}
.kanban-col-body{flex:1;overflow-y:auto;padding:8px;display:flex;flex-direction:column;gap:7px}
.kanban-card{padding:10px 12px;background:var(--glass2);border:1px solid var(--glass-bor);border-radius:var(--rs);cursor:pointer;transition:all var(--tr);position:relative}
.kanban-card:hover{border-color:rgba(108,140,255,.3);transform:translateY(-1px);box-shadow:var(--sh-glow)}
.kanban-card.hot{border-left:2px solid var(--red)}
.kanban-card:not(.hot){border-left:2px solid transparent}
.kanban-card .card-name{font-size:12.5px;font-weight:600;color:var(--fg);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.kanban-card .card-meta{font-size:10.5px;color:var(--fg2);margin-top:3px}
.kanban-card .card-ticket{font-size:13px;font-weight:700;color:var(--fg);font-family:monospace}
.kanban-card .card-next{font-size:10px;color:var(--acc);padding-top:6px;border-top:1px solid var(--glass-bor);margin-top:6px;display:flex;align-items:center;gap:4px}
.funnel-bar{display:flex;align-items:center;gap:6px;margin-bottom:14px;overflow-x:auto;padding-bottom:4px}
.funnel-seg{height:22px;display:flex;align-items:center;padding:0 10px;font-size:11px;font-weight:600;border-radius:3px;white-space:nowrap;border-left:2px solid;flex-shrink:0}
.kpi-strip{display:grid;grid-template-columns:repeat(6,1fr);gap:1px;background:var(--glass-bor);border:1px solid var(--glass-bor);border-radius:var(--r);overflow:hidden;margin-bottom:14px}
.kpi-cell{background:var(--glass);padding:12px 14px}
.kpi-cell .v{font-size:18px;font-weight:700;color:var(--fg);font-family:monospace;letter-spacing:-.3px;margin-top:4px}
.kpi-cell .l{font-size:10px;color:var(--fg2);text-transform:uppercase;letter-spacing:.7px}
.kpi-cell .s{font-size:11px;color:var(--fg2);margin-top:1px}
</style>

<div class="page-hdr" style="margin-bottom:12px">
  <div>
    <h1><i class="fa-solid fa-chart-kanban"></i>Sales Pipeline</h1>
    <div class="breadcrumb">Sales · Lead funnel &amp; conversion tracking</div>
  </div>
  <div class="page-hdr-right">
    <?php if($hotCount): ?><span class="badge badge-red" style="font-size:11px"><i class="fa-solid fa-fire"></i> <?= $hotCount ?> hot</span><?php endif; ?>
    <form method="GET" style="display:flex;gap:6px">
      <select name="owner" class="form-control" style="height:34px;font-size:12px;width:160px" onchange="this.form.submit()">
        <option value="">All Agents</option>
        <?php foreach($admins as $ag): ?>
        <option value="<?= $ag->id ?>" <?= $ownerFilter===$ag->id?'selected':'' ?>><?= e($ag->name) ?></option>
        <?php endforeach; ?>
      </select>
      <label class="btn btn-outline" style="gap:6px;height:34px;font-size:12px;cursor:pointer">
        <input type="checkbox" name="hot" value="1" <?= $hotOnly?'checked':'' ?> onchange="this.form.submit()" style="accent-color:var(--red);width:14px;height:14px"> Hot only
      </label>
      <?php if($ownerFilter||$hotOnly): ?><a href="sales_pipeline.php" class="btn btn-outline" style="height:34px;font-size:12px">Clear</a><?php endif; ?>
    </form>
    <a href="leads.php" class="btn btn-outline" style="height:34px;font-size:12px"><i class="fa-solid fa-list"></i> List View</a>
    <button class="btn btn-primary" style="height:34px;font-size:12px" onclick="document.getElementById('addLeadModal').classList.add('open')"><i class="fa-solid fa-plus"></i> Add Lead</button>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<!-- KPI Strip -->
<div class="kpi-strip">
  <?php foreach([
    ['New (7d)',       $newWeek,   null],
    ['Hot Leads',      $hotCount,  null],
    ['Live Funded',    $converted, null],
    ['Conv. Rate',     $convRate.'%', null],
    ['Avg. Ticket',    money($avgTicket), null],
    ['Funnel Value',   money($funnelVal), 'weighted active'],
  ] as [$lbl,$val,$sub]): ?>
  <div class="kpi-cell">
    <div class="l"><?= $lbl ?></div>
    <div class="v"><?= $val ?></div>
    <?php if($sub): ?><div class="s"><?= $sub ?></div><?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<!-- Funnel Bar -->
<div class="funnel-bar">
  <?php foreach($STAGES as $sk=>$sd): if($sk==='lost') continue; $cnt=count($byStage[$sk]); ?>
  <div class="funnel-seg" style="background:<?= $sd['color'] ?>18;border-color:<?= $sd['color'] ?>;color:<?= $sd['color'] ?>">
    <?= $sd['label'] ?> <span style="margin-left:6px;opacity:.7;font-family:monospace"><?= $cnt ?></span>
  </div>
  <?php if($sk!=='deposited'): ?><span style="color:var(--fg2);font-size:12px">›</span><?php endif; endforeach; ?>
  <span style="margin-left:6px;color:var(--fg2);font-size:11px"><?= $lostCount ?> lost</span>
</div>

<!-- Kanban Board -->
<div class="kanban-wrap" id="kanban">
<?php foreach($STAGES as $sk=>$sd):
    $cards = $byStage[$sk];
    $stageVal = 0;
    foreach($cards as $c) $stageVal += (float)($c->est_ticket_size ?? 0);
?>
<div class="kanban-col" data-stage="<?= $sk ?>">
  <div class="kanban-col-hdr" style="border-top:2px solid <?= $sd['color'] ?>">
    <i class="fa-solid <?= $sd['icon'] ?>" style="font-size:11px;color:<?= $sd['color'] ?>"></i>
    <span style="font-size:12px;font-weight:700;color:var(--fg);flex:1"><?= $sd['label'] ?></span>
    <span style="font-size:11px;color:var(--fg2);font-family:monospace"><?= count($cards) ?></span>
    <?php if($stageVal>0): ?><span style="font-size:10.5px;color:<?= $sd['color'] ?>;font-family:monospace"><?= money($stageVal) ?></span><?php endif; ?>
  </div>
  <div class="kanban-col-body">
    <?php foreach($cards as $lead): ?>
    <div class="kanban-card <?= $lead->is_hot?'hot':'' ?>"
         data-lead-id="<?= $lead->id ?>"
         onclick="openLeadEdit(<?= htmlspecialchars(json_encode([
            'id'         => (int)$lead->id,
            'name'       => ($lead->first_name??'').' '.($lead->last_name??''),
            'email'      => $lead->email ?? '',
            'phone'      => $lead->phone ?? '',
            'country'    => $lead->country ?? '',
            'source'     => $lead->source ?? '',
            'stage'      => $lead->pipeline_stage ?? 'new',
            'is_hot'     => (int)($lead->is_hot ?? 0),
            'est_ticket' => $lead->est_ticket_size ?? '',
            'next_action'=> $lead->next_action ?? '',
            'assigned_to'=> (int)($lead->assigned_to ?? 0),
            'agent'      => $lead->admin_name ?? '',
         ]), ENT_QUOTES) ?>)">
      <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px">
        <span class="kanban-card card-name" style="flex:1"><?= e(trim(($lead->first_name??'').' '.($lead->last_name??''))) ?></span>
        <?php if($lead->is_hot): ?><i class="fa-solid fa-fire" style="color:var(--red);font-size:10px"></i><?php endif; ?>
      </div>
      <div class="kanban-card card-meta">
        <?php if($lead->country): ?><span style="font-size:10px"><?= e($lead->country) ?></span> ·<?php endif; ?>
        <span><?= e($lead->source ?? '') ?></span>
        <?php if($lead->admin_name): ?> · <span style="color:var(--acc)"><?= e($lead->admin_name) ?></span><?php endif; ?>
      </div>
      <div style="display:flex;align-items:center;justify-content:space-between;margin-top:6px">
        <?php if($lead->est_ticket_size): ?>
        <span class="kanban-card card-ticket"><?= money($lead->est_ticket_size) ?></span>
        <?php else: ?>
        <span style="font-size:11px;color:var(--fg2)">No est. value</span>
        <?php endif; ?>
        <span style="font-size:10.5px;color:var(--fg2)"><?= ago($lead->created_at) ?></span>
      </div>
      <?php if($lead->next_action): ?>
      <div class="kanban-card card-next"><i class="fa-solid fa-bolt" style="font-size:9px"></i><?= e($lead->next_action) ?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endforeach; ?>
</div>

<!-- ── Lead Edit / Move Modal ──────────────────────────────────────────────── -->
<div class="modal-overlay" id="leadEditModal">
  <div class="modal" style="max-width:460px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-user-pen"></i> <span id="leadEditName">Lead</span></h3>
      <button class="modal-close" onclick="closeLeadEdit()">✕</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="leadEditForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_lead">
        <input type="hidden" name="lead_id" id="editLeadId">

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="form-group">
            <label>Pipeline Stage</label>
            <select name="stage" id="editStage" class="form-control">
              <?php foreach($STAGES as $sk=>$sd): ?>
              <option value="<?= $sk ?>"><?= $sd['label'] ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Assigned Agent</label>
            <select name="assigned_to" id="editAgent" class="form-control">
              <option value="">Unassigned</option>
              <?php foreach($admins as $ag): ?>
              <option value="<?= $ag->id ?>"><?= e($ag->name) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Est. Ticket (USD)</label>
            <input type="number" step="0.01" min="0" name="est_ticket_size" id="editTicket" class="form-control" placeholder="0.00">
          </div>
          <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-bottom:0;padding-bottom:8px">
              <input type="checkbox" name="is_hot" value="1" id="editHot" style="width:16px;height:16px;accent-color:var(--red)">
              <i class="fa-solid fa-fire" style="color:var(--red)"></i> Mark as Hot
            </label>
          </div>
          <div class="form-group" style="grid-column:1/-1">
            <label>Next Action</label>
            <input name="next_action" id="editNext" class="form-control" placeholder="e.g. Call back at 15:00, Send KYC docs…">
          </div>
        </div>

        <div id="editLeadInfo" style="padding:12px 14px;background:var(--glass2);border:1px solid var(--glass-bor);border-radius:var(--rs);font-size:12px;color:var(--fg2);margin-bottom:4px"></div>

        <div class="modal-footer">
          <a id="editLeadViewLink" href="#" class="btn btn-outline"><i class="fa-solid fa-arrow-up-right-from-square"></i> View Lead</a>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── Add Lead Modal ─────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="addLeadModal">
  <div class="modal" style="max-width:500px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-user-plus"></i> Add Lead</h3>
      <button class="modal-close" onclick="document.getElementById('addLeadModal').classList.remove('open')">✕</button>
    </div>
    <div class="modal-body">
      <form method="POST" action="leads.php">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="form-group"><label>First Name *</label><input name="first_name" class="form-control" required></div>
          <div class="form-group"><label>Last Name</label><input name="last_name" class="form-control"></div>
          <div class="form-group"><label>Email</label><input type="email" name="email" class="form-control"></div>
          <div class="form-group"><label>Phone</label><input name="phone" class="form-control"></div>
          <div class="form-group"><label>Country</label><input name="country" class="form-control" placeholder="e.g. AE, GB, IN"></div>
          <div class="form-group"><label>Source</label>
            <select name="source" class="form-control">
              <option value="website">Website</option>
              <option value="referral">Referral</option>
              <option value="google_cpc">Google CPC</option>
              <option value="facebook">Facebook</option>
              <option value="telegram">Telegram</option>
              <option value="webinar">Webinar</option>
              <option value="ib_referral">IB Referral</option>
              <option value="direct">Direct</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="form-group" style="grid-column:1/-1"><label>Notes</label><textarea name="notes" class="form-control" rows="2" placeholder="Initial notes…"></textarea></div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline" onclick="document.getElementById('addLeadModal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Lead</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// Lead edit modal
function openLeadEdit(data) {
  document.getElementById('editLeadId').value  = data.id;
  document.getElementById('editStage').value   = data.stage || 'new';
  document.getElementById('editAgent').value   = data.assigned_to || '';
  document.getElementById('editTicket').value  = data.est_ticket || '';
  document.getElementById('editHot').checked   = data.is_hot == 1;
  document.getElementById('editNext').value    = data.next_action || '';
  document.getElementById('leadEditName').textContent = data.name || 'Lead';
  document.getElementById('editLeadViewLink').href = 'lead_view.php?id=' + data.id;
  var info = [];
  if (data.email)   info.push('<i class="fa-solid fa-envelope"></i> ' + data.email);
  if (data.phone)   info.push('<i class="fa-solid fa-phone"></i> ' + data.phone);
  if (data.country) info.push('<i class="fa-solid fa-globe"></i> ' + data.country);
  if (data.source)  info.push('<i class="fa-solid fa-tag"></i> ' + data.source);
  document.getElementById('editLeadInfo').innerHTML = info.join('  ·  ') || 'No contact details';
  document.getElementById('leadEditModal').classList.add('open');
}
function closeLeadEdit() {
  document.getElementById('leadEditModal').classList.remove('open');
}

// Close modals on overlay click
document.addEventListener('click', function(e) {
  ['leadEditModal','addLeadModal'].forEach(function(id){
    var el = document.getElementById(id);
    if (e.target === el) el.classList.remove('open');
  });
});

// Drag-and-drop (native HTML5)
(function(){
  var dragging = null;
  document.querySelectorAll('.kanban-card').forEach(function(card){
    card.setAttribute('draggable','true');
    card.addEventListener('dragstart',function(e){
      dragging = card;
      e.dataTransfer.effectAllowed = 'move';
      setTimeout(function(){ card.style.opacity='.4'; },0);
    });
    card.addEventListener('dragend',function(){
      card.style.opacity = '';
      dragging = null;
      document.querySelectorAll('.kanban-col').forEach(function(c){ c.classList.remove('drag-over'); });
    });
  });
  document.querySelectorAll('.kanban-col').forEach(function(col){
    col.addEventListener('dragover',function(e){ e.preventDefault(); e.dataTransfer.dropEffect='move'; col.classList.add('drag-over'); });
    col.addEventListener('dragleave',function(){ col.classList.remove('drag-over'); });
    col.addEventListener('drop',function(e){
      e.preventDefault();
      col.classList.remove('drag-over');
      if (!dragging) return;
      var leadId = dragging.getAttribute('data-lead-id');
      var stage  = col.getAttribute('data-stage');
      if (!leadId || !stage) return;
      // Optimistic UI: move the card
      col.querySelector('.kanban-col-body').appendChild(dragging);
      // Server persist
      var fd = new FormData();
      fd.append('action','move_stage');
      fd.append('lead_id',leadId);
      fd.append('stage',stage);
      fd.append('_csrf','<?= csrf_token() ?>');
      fetch(window.location.pathname,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd})
        .then(function(r){ return r.json(); })
        .then(function(d){ if(!d.ok) location.reload(); });
    });
  });
  // Drag-over highlight style
  var style = document.createElement('style');
  style.textContent = '.kanban-col.drag-over{border-color:var(--bor-acc)!important;background:var(--acc-g)!important}';
  document.head.appendChild(style);
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
