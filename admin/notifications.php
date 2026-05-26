<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$page    = max(1,(int)($_GET['p']??1));
$perPage = 30;
$total   = (int)dbVal("SELECT COUNT(*) FROM crm_notifications WHERE user_type='admin'");
$pages   = max(1,(int)ceil($total/$perPage));
$notifs  = dbRows("SELECT * FROM crm_notifications WHERE user_type='admin' ORDER BY created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage));
// Mark as read after fetching so the unread highlights show correctly
dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='admin' AND is_read=0");

$pageTitle='Notifications'; $pageSection='notifications';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-bell"></i> Notifications</h1>
    <div class="breadcrumb">All admin system notifications — <?= $total ?> total</div>
  </div>
  <?php if($total>0): ?>
  <form method="post" action="ajax_mark_notifs.php" onsubmit="this.submit();location.reload();return false;">
    <button type="submit" class="btn btn-outline"><i class="fa-solid fa-check-double"></i> Mark All Read</button>
  </form>
  <?php endif; ?>
</div>

<?php if(!$notifs): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-bell-slash"></i><p>No notifications yet.</p></div></div>
<?php else: ?>
<div class="card">
  <div style="border-bottom:1px solid var(--bor)">
    <?php foreach($notifs as $n): ?>
    <div style="padding:14px 20px;border-bottom:1px solid var(--bor);<?= !$n->is_read?'background:rgba(108,140,255,0.05)':'' ?>">
      <div style="display:flex;gap:12px;align-items:flex-start">
        <div style="margin-top:3px;color:<?= !$n->is_read?'var(--acc)':'var(--muted)' ?>">
          <i class="fa-solid fa-<?= !$n->is_read?'bell':'bell-slash' ?>" style="font-size:13px"></i>
        </div>
        <div style="flex:1;min-width:0">
          <div style="font-weight:<?= !$n->is_read?'600':'400' ?>;font-size:14px;margin-bottom:3px"><?= e($n->title) ?></div>
          <div style="font-size:13px;color:var(--fg2)"><?= e($n->message) ?></div>
          <?php if($n->link): ?>
          <a href="<?= e($n->link) ?>" style="font-size:12px;color:var(--acc);margin-top:4px;display:inline-block"><i class="fa-solid fa-arrow-right"></i> View</a>
          <?php endif; ?>
        </div>
        <div style="font-size:11px;color:var(--muted);white-space:nowrap"><?= date('d M Y H:i', strtotime($n->created_at)) ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if($pages>1): ?>
  <div class="pg">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?p=<?=$i?>" class="<?=$i==$page?'active':''?>"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
