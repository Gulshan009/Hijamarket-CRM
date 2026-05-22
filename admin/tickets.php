<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $tid = (int)($_POST['tid']??0);
    $act = $_POST['action']??'';
    if ($tid && $act==='status') {
        $allowedStatuses = ['open','in_progress','resolved','closed'];
        $newStatus = $_POST['status'] ?? 'open';
        if (!in_array($newStatus, $allowedStatuses)) $newStatus = 'open';
        dbAffect("UPDATE crm_tickets SET status=?,updated_at=NOW() WHERE id=?",[$newStatus,$tid]);
        $msg='Ticket status updated.'; $msgType='success';
    }
}

$status = $_GET['status']??'open';
$type   = $_GET['type']??'';
$search = trim($_GET['q']??'');
$page   = max(1,(int)($_GET['p']??1));
$perPage= 25;

$where='WHERE 1=1'; $params=[];
if (isDemoMode()) { $where.=" AND (t.user_type!='client' OR t.user_id IN (SELECT id FROM crm_clients WHERE is_demo=1))"; }
if ($status && $status!=='all') { $where.=' AND t.status=?'; $params[]=$status; }
if ($type)   { $where.=' AND t.user_type=?'; $params[]=$type; }
if ($search) { $where.=' AND (t.subject LIKE ? OR c.email LIKE ? OR ib.email LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s]); }

$sort    = $_GET['sort'] ?? 'updated';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$tSorts  = ['id'=>'t.id','subject'=>'t.subject','status'=>'t.status','priority'=>'t.priority','updated'=>'t.updated_at','created'=>'t.created_at'];
$tSort   = $tSorts[$sort] ?? 't.updated_at';
$total   = dbCount("SELECT COUNT(*) FROM crm_tickets t LEFT JOIN crm_clients c ON t.user_type='client' AND c.id=t.user_id LEFT JOIN crm_ibs ib ON t.user_type='ib' AND ib.id=t.user_id $where",$params);
$tickets = dbRows("SELECT t.*,
    CASE WHEN t.user_type='client' THEN CONCAT(c.first_name,' ',c.last_name) ELSE ib.name END AS user_name,
    CASE WHEN t.user_type='client' THEN c.email ELSE ib.email END AS user_email,
    (SELECT COUNT(*) FROM crm_ticket_messages m WHERE m.ticket_id=t.id) AS msg_count
  FROM crm_tickets t
  LEFT JOIN crm_clients c ON t.user_type='client' AND c.id=t.user_id
  LEFT JOIN crm_ibs ib ON t.user_type='ib' AND ib.id=t.user_id
  $where ORDER BY $tSort $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$_tdd = isDemoMode() ? " AND (user_type!='client' OR user_id IN (SELECT id FROM crm_clients WHERE is_demo=1))" : '';
$cnt = [];
foreach(['open','in_progress','resolved','closed'] as $s)
    $cnt[$s] = dbCount("SELECT COUNT(*) FROM crm_tickets WHERE status=?$_tdd",[$s]);

$pageTitle='Support Tickets'; $pageSection='tickets';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-headset"></i>Support Tickets</h1></div></div>

<div class="summary-strip">
  <a href="?status=open"        class="<?= $status=='open'?'active':'' ?>"><i class="fa-solid fa-envelope-open"></i> Open <span class="badge badge-info"><?= $cnt['open'] ?></span></a>
  <a href="?status=in_progress" class="<?= $status=='in_progress'?'active':'' ?>"><i class="fa-solid fa-spinner"></i> In Progress <span class="badge badge-orange"><?= $cnt['in_progress'] ?></span></a>
  <a href="?status=resolved"    class="<?= $status=='resolved'?'active':'' ?>"><i class="fa-solid fa-circle-check"></i> Resolved <span class="badge badge-green"><?= $cnt['resolved'] ?></span></a>
  <a href="?status=closed"      class="<?= $status=='closed'?'active':'' ?>"><i class="fa-solid fa-lock"></i> Closed <span class="badge badge-secondary"><?= $cnt['closed'] ?></span></a>
  <a href="?status=all"         class="<?= $status=='all'?'active':'' ?>"><i class="fa-solid fa-list"></i> All</a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="card">
  <div class="card-header" style="gap:10px">
    <h2><i class="fa-solid fa-list"></i><?= $total ?> tickets</h2>
    <form method="get" style="display:flex;gap:8px;flex:1;max-width:360px">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="text" name="q" class="form-control" placeholder="Search subject / email…" value="<?= e($search) ?>">
      <select name="type" class="form-control" style="max-width:110px">
        <option value="">All Types</option><option value="client" <?= $type=='client'?'selected':'' ?>>Client</option><option value="ib" <?= $type=='ib'?'selected':'' ?>>IB</option>
      </select>
      <button type="submit" class="btn btn-primary">Go</button>
    </form>
  </div>

  <?php if(!$tickets): ?><div class="empty"><i class="fa-solid fa-headset"></i><p>No tickets found.</p></div><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <?php
      function thTkt($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'p'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thTkt('#','id',$sort,$dir,$_GET) ?>
      <?php thTkt('Subject','subject',$sort,$dir,$_GET) ?>
      <th>From</th><th>Type</th>
      <?php thTkt('Priority','priority',$sort,$dir,$_GET) ?>
      <th>Messages</th>
      <?php thTkt('Status','status',$sort,$dir,$_GET) ?>
      <?php thTkt('Last Update','updated',$sort,$dir,$_GET) ?>
      <th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach($tickets as $t): ?>
    <tr>
      <td class="text-muted tbl-mono"><?= $t->id ?></td>
      <td><a href="ticket_view.php?id=<?= $t->id ?>" class="fw-600 text-acc"><?= e($t->subject) ?></a></td>
      <td class="tbl-client"><div><?= e($t->user_name??'—') ?></div><div class="tbl-sub"><?= e($t->user_email??'') ?></div></td>
      <td><?= badge($t->user_type) ?></td>
      <td><?= badge($t->priority) ?></td>
      <td class="tbl-center"><?= $t->msg_count ?></td>
      <td><?= badge($t->status) ?></td>
      <td class="text-sm text-muted"><?= date('d M Y H:i',strtotime($t->updated_at)) ?></td>
      <td>
        <a href="ticket_view.php?id=<?= $t->id ?>" class="btn btn-xs btn-primary"><i class="fa-solid fa-reply"></i></a>
        <form method="post" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="tid" value="<?= $t->id ?>"><input type="hidden" name="action" value="status">
          <?php if($t->status==='open'||$t->status==='in_progress'): ?>
          <button name="status" value="resolved" class="btn btn-xs btn-success" title="Resolve"><i class="fa-solid fa-check"></i></button>
          <button name="status" value="closed"   class="btn btn-xs btn-outline" title="Close"><i class="fa-solid fa-lock"></i></button>
          <?php endif; ?>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if($pages>1): ?><div class="pg"><span></span><div class="pg-btns"><?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++):?><a href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&sort=<?= e($sort) ?>&dir=<?= strtolower($dir) ?>&p=<?= $i ?>" class="pg-btn <?= $i==$page?'active':'' ?>"><?= $i ?></a><?php endfor; ?></div></div><?php endif; ?>
  <?php endif; ?>
</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
