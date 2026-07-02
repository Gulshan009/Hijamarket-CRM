<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

// ── AJAX: undo ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'Invalid session token, please refresh.']); exit; }
    $jid = (int)($_POST['id'] ?? 0);
    $result = undo_action($jid, $admin);
    echo json_encode($result);
    exit;
}

$filterAction = trim($_GET['action_filter']??'');
$filterStatus = trim($_GET['status']??'');
$filterEntity = trim($_GET['entity_type']??'');
$dateFrom     = trim($_GET['date_from']??date('Y-m-01'));
$dateTo       = trim($_GET['date_to']??date('Y-m-d'));
$search       = trim($_GET['q']??'');
$page         = max(1,(int)($_GET['page']??1));
$perPage      = 40;

$where='WHERE 1=1'; $params=[];
if (isDemoMode()) {
    $where.=' AND actor_id=?'; $params[]=$admin->id;
}
if($filterAction){$where.=' AND action_type=?';$params[]=$filterAction;}
if($filterStatus){$where.=' AND status=?';$params[]=$filterStatus;}
if($filterEntity){$where.=' AND entity_type=?';$params[]=$filterEntity;}
if($dateFrom){$where.=' AND DATE(created_at)>=?';$params[]=$dateFrom;}
if($dateTo){$where.=' AND DATE(created_at)<=?';$params[]=$dateTo;}
if($search){$where.=' AND (entity_id LIKE ? OR action_type LIKE ? OR actor_name LIKE ? OR mt5_login LIKE ?)';$s="%$search%";$params=array_merge($params,[$s,$s,$s,$s]);}

$total=(int)dbVal("SELECT COUNT(*) FROM crm_action_journal $where",$params);
$logs=dbRows("SELECT * FROM crm_action_journal $where ORDER BY created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages=max(1,ceil($total/$perPage));

$actionTypes = dbRows("SELECT DISTINCT action_type FROM crm_action_journal ORDER BY action_type");
$entityTypes = dbRows("SELECT DISTINCT entity_type FROM crm_action_journal WHERE entity_type<>'' ORDER BY entity_type");

$pageTitle='Action Journal'; $pageSection='action_journal';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-rotate-left"></i>Action Journal</h1>
    <div class="breadcrumb">Reversible action history — undo state-changing operations in an emergency</div></div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>
<?php if($admin->role !== 'superadmin'): ?>
<div class="alert alert-warning">Only superadmins can undo actions. You can view the journal but the Undo button is disabled.</div>
<?php endif; ?>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="GET" class="flex-row" style="flex-wrap:wrap">
    <input name="q" value="<?= e($search) ?>" placeholder="Search action / actor / MT5 login…" class="form-control" style="flex:1;min-width:180px">
    <select name="action_filter" class="form-control" style="width:200px">
      <option value="">All Action Types</option>
      <?php foreach($actionTypes as $a): ?>
      <option value="<?= e($a->action_type) ?>" <?= $filterAction===$a->action_type?'selected':'' ?>><?= e($a->action_type) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="entity_type" class="form-control" style="width:160px">
      <option value="">All Entities</option>
      <?php foreach($entityTypes as $a): ?>
      <option value="<?= e($a->entity_type) ?>" <?= $filterEntity===$a->entity_type?'selected':'' ?>><?= e($a->entity_type) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="status" class="form-control" style="width:140px">
      <option value="">All Statuses</option>
      <?php foreach(['active','reversed','irreversible','failed'] as $st): ?>
      <option value="<?= $st ?>" <?= $filterStatus===$st?'selected':'' ?>><?= ucfirst($st) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control" style="width:140px">
    <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control" style="width:140px">
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-search"></i></button>
    <a href="action_journal.php" class="btn btn-outline">Reset</a>
  </form>
</div>

<div class="card">
  <div class="card-header"><h2>Journal Entries (<?= number_format($total) ?>)</h2></div>
  <?php if(!$logs): ?>
    <div class="empty"><i class="fa-solid fa-rotate-left"></i><p>No journal entries found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>MT5</th><th>Before → After</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach($logs as $l): ?>
    <tr id="jrow-<?= $l->id ?>">
      <td class="tbl-sub" style="white-space:nowrap"><?= date('Y-m-d H:i', strtotime($l->created_at)) ?></td>
      <td class="fw-600"><?= e($l->actor_name?:'System') ?><div class="tbl-sub"><?= e($l->actor_type) ?></div></td>
      <td><code class="text-xs" style="background:var(--bor);padding:2px 6px;border-radius:4px"><?= e($l->action_type) ?></code></td>
      <td class="tbl-sub"><?php if($l->entity_type): ?><?= e($l->entity_type) ?><?php if($l->entity_id): ?> #<?= e($l->entity_id) ?><?php endif; ?><?php endif; ?></td>
      <td class="mono tbl-sub"><?= $l->mt5_login ? e((string)$l->mt5_login) : '-' ?></td>
      <td class="tbl-sub" style="max-width:280px;font-size:11px">
        <?php if($l->before_state): ?><div><strong>Before:</strong> <code><?= e($l->before_state) ?></code></div><?php endif; ?>
        <?php if($l->after_state): ?><div><strong>After:</strong> <code><?= e($l->after_state) ?></code></div><?php endif; ?>
      </td>
      <td>
        <?php
          $badgeClass = ['active'=>'badge-success','reversed'=>'badge-info','irreversible'=>'badge-muted','failed'=>'badge-danger'][$l->status] ?? 'badge-muted';
        ?>
        <span class="badge <?= $badgeClass ?>"><?= e($l->status) ?></span>
        <?php if($l->status==='reversed'): ?>
          <div class="tbl-sub" style="margin-top:4px">by <?= e($l->reversed_by_name?:'-') ?><br><?= $l->reversed_at?date('Y-m-d H:i',strtotime($l->reversed_at)):'' ?></div>
        <?php endif; ?>
      </td>
      <td>
        <?php if($l->status==='active' && $l->reverse_action): ?>
          <button class="btn btn-sm btn-danger jaf-undo" data-id="<?= $l->id ?>" <?= $admin->role!=='superadmin'?'disabled title="Superadmin only"':'' ?>>
            <i class="fa-solid fa-rotate-left"></i> Undo
          </button>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if($pages>1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>" class="pg-btn<?= $page===$p?' active':'' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div></div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<script>
document.querySelectorAll('.jaf-undo').forEach(btn => {
  btn.addEventListener('click', () => {
    if (!confirm('Undo this action? This will attempt to automatically reverse it (e.g. re-debit/re-credit MT5, revert status, etc.).')) return;
    btn.disabled = true;
    const fd = new FormData();
    fd.append('_ajax','1');
    fd.append('_csrf', '<?= csrf_token() ?>');
    fd.append('id', btn.dataset.id);
    fetch('action_journal.php', {method:'POST', body:fd})
      .then(r=>r.json())
      .then(d=>{
        alert(d.msg || (d.ok ? 'Done' : 'Failed'));
        if (d.ok) location.reload();
        else btn.disabled = false;
      })
      .catch(()=>{ alert('Request failed'); btn.disabled = false; });
  });
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
