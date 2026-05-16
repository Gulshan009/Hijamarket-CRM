<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Audit Log';
$pageSection = 'audit';

$page    = max(1,(int)($_GET['page']??1));
$perPage = 30;
$offset  = ($page-1)*$perPage;

$actionF = trim($_GET['action_filter']??'');
$where   = '1=1'; $params = [];
if ($actionF) { $where .= " AND action LIKE ?"; $params[] = '%'.$actionF.'%'; }

$total  = (int)pxVal("SELECT COUNT(*) FROM px_audit_log WHERE $where", $params);
$logs   = pxRows("SELECT * FROM px_audit_log WHERE $where ORDER BY created_at DESC LIMIT $perPage OFFSET $offset", $params);
$pages  = max(1,(int)ceil($total/$perPage));

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-shield-halved" style="color:var(--acc);margin-right:8px"></i>Audit Log</h1>
    <p><?=$total?> entries</p>
  </div>
</div>

<div class="card" style="padding:12px 16px;margin-bottom:16px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div style="flex:1;min-width:180px">
      <label class="form-label">Filter by Action</label>
      <input type="text" name="action_filter" class="form-control" placeholder="e.g. approve_distribution" value="<?=e($actionF)?>">
    </div>
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="<?=PX_ADMIN_URL?>/audit_log.php" class="btn btn-secondary btn-sm">Reset</a>
  </form>
</div>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>#</th><th>Action</th><th>Admin ID</th><th>User ID</th><th>IP</th><th>Data</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($logs as $log): ?>
    <tr>
      <td style="color:var(--fg3)"><?=$log->id?></td>
      <td><code style="font-size:12px;color:var(--sky)"><?=e($log->action)?></code></td>
      <td style="color:var(--fg3)"><?=$log->admin_id??'—'?></td>
      <td style="color:var(--fg3)">
        <?php if($log->user_id): ?>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$log->user_id?>">#<?=$log->user_id?></a>
        <?php else: ?>—<?php endif;?>
      </td>
      <td style="color:var(--fg3);font-size:12px"><?=e($log->ip??'—')?></td>
      <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:12px;color:var(--fg3)" title="<?=e($log->data_json??'')?>">
        <?=e(substr($log->data_json??'', 0, 80))?>
      </td>
      <td style="color:var(--fg3);font-size:12px;white-space:nowrap"><?=ago($log->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$logs):?><tr><td colspan="7" style="text-align:center;color:var(--fg3);padding:24px">No entries.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>&action_filter=<?=urlencode($actionF)?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>
<?php include __DIR__.'/_layout_end.php'; ?>
