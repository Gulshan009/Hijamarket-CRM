<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Audit Log';
$pageSection = 'audit_log';

$q      = trim($_GET['q'] ?? '');
$action = trim($_GET['action'] ?? '');
$entity = trim($_GET['entity'] ?? '');
$page   = max(1,(int)($_GET['p'] ?? 1));
$limit  = 50;
$offset = ($page-1)*$limit;

$conds  = ['1=1'];
$params = [];
if ($q) { $conds[]="(al.action LIKE ? OR al.admin_name LIKE ?)"; $qp="%$q%"; array_push($params,$qp,$qp); }
if ($action) { $conds[]="al.action=?"; $params[]=$action; }
if ($entity) { $conds[]="al.entity=?"; $params[]=$entity; }

$where = implode(' AND ',$conds);
$total = (int)mlmVal("SELECT COUNT(*) FROM mlm_audit_log al WHERE $where", $params);
$pages = max(1,ceil($total/$limit));

$logs = mlmRows("
    SELECT al.* FROM mlm_audit_log al WHERE $where
    ORDER BY al.created_at DESC LIMIT $limit OFFSET $offset
", $params);

// Distinct actions and entities for filters
$distinctActions = mlmRows("SELECT DISTINCT action FROM mlm_audit_log ORDER BY action");
$distinctEntities = mlmRows("SELECT DISTINCT entity FROM mlm_audit_log ORDER BY entity");

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Audit Log</h1><p>Track all admin actions and changes to the system</p></div>
</div>

<form method="GET" style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap">
  <input type="text" name="q" class="form-control" style="width:220px" placeholder="Action or admin name..." value="<?=e($q)?>">
  <select name="action" class="form-control" style="width:220px">
    <option value="">All Actions</option>
    <?php foreach ($distinctActions as $a): ?>
    <option value="<?=e($a->action)?>" <?=$action===$a->action?'selected':''?>><?=e(str_replace('_',' ',$a->action))?></option>
    <?php endforeach; ?>
  </select>
  <select name="entity" class="form-control" style="width:200px">
    <option value="">All Entities</option>
    <?php foreach ($distinctEntities as $en): ?>
    <option value="<?=e($en->entity)?>" <?=$entity===$en->entity?'selected':''?>><?=e($en->entity)?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i></button>
  <?php if($q||$action||$entity):?><a href="audit_log.php" class="btn btn-secondary">Clear</a><?php endif; ?>
  <span style="align-self:center;color:var(--fg2);font-size:13px;margin-left:auto"><?=number_format($total)?> entries</span>
</form>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Entity</th><th>Entity ID</th><th>Changes</th><th>IP</th></tr></thead>
    <tbody>
    <?php if(empty($logs)): ?>
    <tr><td colspan="7" style="text-align:center;color:var(--fg2);padding:30px">No audit records found.</td></tr>
    <?php else: foreach ($logs as $log): ?>
    <tr>
      <td style="font-size:12px;white-space:nowrap">
        <?=date('Y-m-d H:i', strtotime($log->created_at))?>
      </td>
      <td>
        <strong style="font-size:13px"><?=e($log->admin_name ?? 'System')?></strong>
        <?php if($log->admin_id): ?><br><small style="color:var(--fg2)">ID: <?=(int)$log->admin_id?></small><?php endif; ?>
      </td>
      <td>
        <?php
        $actionColor = match(true) {
            str_contains($log->action,'delete') => 'danger',
            str_contains($log->action,'create') => 'success',
            str_contains($log->action,'approve') || str_contains($log->action,'pay') => 'primary',
            str_contains($log->action,'reject') => 'warning',
            default => 'secondary',
        };
        echo badge(str_replace('_',' ',$log->action), $actionColor);
        ?>
      </td>
      <td style="color:var(--fg2);font-size:13px"><?=e($log->entity ?? '—')?></td>
      <td style="color:var(--fg2);font-size:13px"><?=e($log->entity_id ?? '—')?></td>
      <td style="max-width:320px">
        <?php if ($log->old_value || $log->new_value): ?>
        <details>
          <summary style="cursor:pointer;font-size:12px;color:var(--acc)">View diff</summary>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:6px">
            <?php if ($log->old_value): ?>
            <div>
              <div style="font-size:10px;color:var(--fg2);margin-bottom:4px">BEFORE</div>
              <pre style="font-size:11px;background:rgba(239,68,68,.07);padding:6px;border-radius:6px;white-space:pre-wrap;max-height:120px;overflow-y:auto"><?=e(is_string($log->old_value)?$log->old_value:json_encode(json_decode($log->old_value),JSON_PRETTY_PRINT))?></pre>
            </div>
            <?php endif; ?>
            <?php if ($log->new_value): ?>
            <div>
              <div style="font-size:10px;color:var(--fg2);margin-bottom:4px">AFTER</div>
              <pre style="font-size:11px;background:rgba(34,197,94,.07);padding:6px;border-radius:6px;white-space:pre-wrap;max-height:120px;overflow-y:auto"><?=e(is_string($log->new_value)?$log->new_value:json_encode(json_decode($log->new_value),JSON_PRETTY_PRINT))?></pre>
            </div>
            <?php endif; ?>
          </div>
        </details>
        <?php else: ?>
        <span style="color:var(--fg2);font-size:12px">—</span>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?=e($log->ip_address ?? '—')?></td>
    </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  <?php if($pages>1): ?>
  <div style="display:flex;gap:6px;padding:16px;justify-content:center;flex-wrap:wrap">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?q=<?=urlencode($q)?>&action=<?=urlencode($action)?>&entity=<?=urlencode($entity)?>&p=<?=$i?>" class="badge <?=$i===$page?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 10px"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>
<?php include __DIR__.'/_layout_end.php'; ?>
