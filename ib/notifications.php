<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

if (isset($_GET['mark_read'])) {
    dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='ib' AND user_id=?", [$ib->id]);
    header('Location: '.IB_BASE.'/notifications'); exit;
}

$filter  = $_GET['filter'] ?? 'all';
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$where   = "WHERE user_type='ib' AND user_id=?"; $params = [$ib->id];
if ($filter === 'unread') { $where .= ' AND is_read=0'; }
if ($filter === 'read')   { $where .= ' AND is_read=1'; }

$total   = (int)dbVal("SELECT COUNT(*) FROM crm_notifications $where", $params);
$notifs  = dbRows("SELECT * FROM crm_notifications $where ORDER BY created_at DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $params);
$pages   = max(1, ceil($total / $perPage));
$unreadCt = unread('ib', (int)$ib->id);

// Mark viewed ones as read
foreach ($notifs as $n) {
    if (!$n->is_read) dbAffect("UPDATE crm_notifications SET is_read=1 WHERE id=?", [$n->id]);
}

$pageTitle = 'Notifications'; $pageSection = 'notifications';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-bell"></i>Notifications
      <?php if ($unreadCt): ?><span class="badge badge-orange" style="margin-left:8px"><?= $unreadCt ?> new</span><?php endif; ?>
    </h1>
    <div class="breadcrumb">Your IB partner notifications</div>
  </div>
  <?php if ($unreadCt): ?>
  <a href="?mark_read=1" class="btn btn-outline"><i class="fa-solid fa-check-double"></i> Mark All Read</a>
  <?php endif; ?>
</div>

<div style="display:flex;gap:8px;margin-bottom:14px">
  <?php foreach (['all' => 'All', 'unread' => 'Unread', 'read' => 'Read'] as $k => $l): ?>
  <a href="?filter=<?= $k ?>" class="btn <?= $filter === $k ? 'btn-primary btn-sm' : 'btn-outline btn-sm' ?>"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<div class="card" style="padding:0">
  <?php if (!$notifs): ?>
  <div class="empty" style="padding:40px"><i class="fa-solid fa-bell-slash"></i><p>No notifications yet.</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column">
    <?php foreach ($notifs as $n): ?>
    <div style="display:flex;align-items:flex-start;gap:14px;padding:14px 18px;border-bottom:1px solid var(--glass-bor);<?= !$n->is_read ? 'background:rgba(108,140,255,.04)' : '' ?>">
      <div style="width:36px;height:36px;border-radius:50%;background:<?= !$n->is_read ? 'var(--acc-g)' : 'rgba(255,255,255,.05)' ?>;border:1px solid <?= !$n->is_read ? 'var(--bor-acc)' : 'var(--glass-bor)' ?>;display:flex;align-items:center;justify-content:center;flex-shrink:0">
        <i class="fa-solid fa-bell" style="font-size:14px;color:<?= !$n->is_read ? 'var(--acc)' : 'var(--fg2)' ?>"></i>
      </div>
      <div style="flex:1;min-width:0">
        <div style="font-weight:<?= !$n->is_read ? '700' : '500' ?>;font-size:13.5px;color:var(--fg);margin-bottom:3px"><?= e($n->title) ?></div>
        <div style="font-size:12.5px;color:var(--fg2);line-height:1.5"><?= e($n->message) ?></div>
        <?php if ($n->link): ?><a href="<?= e($n->link) ?>" style="font-size:12px;color:var(--acc);margin-top:4px;display:inline-block">View details →</a><?php endif; ?>
        <div style="font-size:11px;color:var(--muted);margin-top:5px"><?= ago($n->created_at) ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if ($pages > 1): ?>
  <div style="display:flex;justify-content:center;gap:5px;padding:14px">
    <?php for ($p = 1; $p <= $pages; $p++): ?>
    <a href="?filter=<?= e($filter) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p === $page ? 'btn-primary' : 'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
