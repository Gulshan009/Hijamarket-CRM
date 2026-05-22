<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$filterAdmin  = (int)($_GET['admin_id']??0);
$filterAction = trim($_GET['action_filter']??'');
$dateFrom     = trim($_GET['date_from']??date('Y-m-01'));
$dateTo       = trim($_GET['date_to']??date('Y-m-d'));
$search       = trim($_GET['q']??'');
$page         = max(1,(int)($_GET['page']??1));
$perPage      = 40;

$where='WHERE 1=1'; $params=[];
if (isDemoMode()) {
    // Only expose this demo admin's own (no-op) audit entries — keeps real user activity private
    $where.=' AND admin_id=?'; $params[]=$admin->id;
}
if($filterAdmin){$where.=' AND admin_id=?';$params[]=$filterAdmin;}
if($filterAction){$where.=' AND action=?';$params[]=$filterAction;}
if($dateFrom){$where.=' AND DATE(created_at)>=?';$params[]=$dateFrom;}
if($dateTo){$where.=' AND DATE(created_at)<=?';$params[]=$dateTo;}
if($search){$where.=' AND (details LIKE ? OR action LIKE ? OR admin_name LIKE ?)';$s="%$search%";$params=array_merge($params,[$s,$s,$s]);}

$total=(int)dbVal("SELECT COUNT(*) FROM crm_audit_log $where",$params);
$logs=dbRows("SELECT * FROM crm_audit_log $where ORDER BY created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages=max(1,ceil($total/$perPage));

$admins=dbRows("SELECT id,name FROM crm_admins ORDER BY name");
$actions=dbRows("SELECT DISTINCT action FROM crm_audit_log ORDER BY action");

$pageTitle='Audit Log'; $pageSection='audit_log';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-clipboard-list"></i>Audit Log</h1>
    <div class="breadcrumb">Full admin activity trail</div></div>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="GET" class="flex-row" style="flex-wrap:wrap">
    <input name="q" value="<?= e($search) ?>" placeholder="Search…" class="form-control" style="flex:1;min-width:160px">
    <select name="admin_id" class="form-control" style="width:160px">
      <option value="0">All Admins</option>
      <?php foreach($admins as $a): ?>
      <option value="<?= $a->id ?>" <?= $filterAdmin===$a->id?'selected':'' ?>><?= e($a->name) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="action_filter" class="form-control" style="width:160px">
      <option value="">All Actions</option>
      <?php foreach($actions as $a): ?>
      <option value="<?= e($a->action) ?>" <?= $filterAction===$a->action?'selected':'' ?>><?= e($a->action) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control" style="width:140px">
    <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control" style="width:140px">
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-search"></i></button>
    <a href="audit_log.php" class="btn btn-outline">Reset</a>
  </form>
</div>

<div class="card">
  <div class="card-header"><h2>Events (<?= number_format($total) ?>)</h2></div>
  <?php if(!$logs): ?>
    <div class="empty"><i class="fa-solid fa-clipboard-list"></i><p>No audit events found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Entity</th><th>Details</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach($logs as $l): ?>
    <tr>
      <td class="tbl-sub" style="white-space:nowrap"><?= date('Y-m-d H:i', strtotime($l->created_at)) ?></td>
      <td class="fw-600"><?= e($l->admin_name??'System') ?></td>
      <td><code class="text-xs" style="background:var(--bor);padding:2px 6px;border-radius:4px"><?= e($l->action) ?></code></td>
      <td class="tbl-sub"><?php if($l->entity_type&&$l->entity_id): ?><?= e($l->entity_type) ?> #<?= $l->entity_id ?><?php endif; ?></td>
      <td class="tbl-sub" style="max-width:300px"><?= e($l->details?:'-') ?></td>
      <td class="mono tbl-sub"><?= e($l->ip?:'-') ?></td>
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

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
