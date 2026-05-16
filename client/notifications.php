<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Mark all as read
if (isset($_GET['mark_read'])) {
    dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='client' AND user_id=?",[$client->id]);
    header('Location: notifications.php'); exit;
}

$filter = $_GET['filter']??'all';
$page   = max(1,(int)($_GET['page']??1));
$perPage= 20;

$where="WHERE user_type='client' AND user_id=?"; $params=[$client->id];
if ($filter==='unread') { $where.=' AND is_read=0'; }
elseif ($filter==='read') { $where.=' AND is_read=1'; }

$total    = (int)dbVal("SELECT COUNT(*) FROM crm_notifications $where",$params);
$notifs   = dbRows("SELECT * FROM crm_notifications $where ORDER BY created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages    = max(1,ceil($total/$perPage));
$unreadCt = unread('client',(int)$client->id);

$pageTitle='Notifications'; $pageSection='notifications';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-bell"></i>Notifications
      <?php if($unreadCt): ?><span class="badge badge-orange" style="margin-left:8px"><?= $unreadCt ?> new</span><?php endif; ?>
    </h1>
    <div class="breadcrumb">All your account notifications</div>
  </div>
  <?php if($unreadCt): ?>
  <a href="?mark_read=1" class="btn btn-outline"><i class="fa-solid fa-check-double"></i> Mark All Read</a>
  <?php endif; ?>
</div>

<!-- Filter tabs -->
<div class="tab-bar" style="margin-bottom:14px">
  <?php foreach(['all'=>'All','unread'=>'Unread','read'=>'Read'] as $k=>$l): ?>
  <a href="?filter=<?= $k ?>" class="tab-btn<?= $filter===$k?' active':'' ?>"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <?php if(!$notifs): ?>
    <div class="empty"><i class="fa-solid fa-bell-slash"></i><p>No notifications yet.</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column">
    <?php foreach($notifs as $n):
        // Mark as read when viewed
        if (!$n->is_read) dbAffect("UPDATE crm_notifications SET is_read=1 WHERE id=?",[$n->id]);
    ?>
    <div class="notif-item<?= !$n->is_read?' notif-unread':'' ?>">
      <div class="notif-icon<?= !$n->is_read?' notif-icon-active':'' ?>">
        <i class="fa-solid fa-bell"></i>
      </div>
      <div class="notif-body">
        <div class="<?= !$n->is_read?'fw-600':'' ?>" style="margin-bottom:2px"><?= e($n->title) ?></div>
        <div class="text-sm text-muted"><?= e($n->message) ?></div>
        <?php if($n->link): ?><a href="<?= e($n->link) ?>" class="text-xs" style="color:var(--acc)">View &rarr;</a><?php endif; ?>
      </div>
      <div class="text-xs text-muted" style="white-space:nowrap"><?= ago($n->created_at) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if($pages>1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?filter=<?= $filter ?>&page=<?= $p ?>" class="pg-btn<?= $page===$p?' active':'' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div></div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
