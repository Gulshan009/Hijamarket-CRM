<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Notifications';
$pageSection = 'notifications';

$page  = max(1,(int)($_GET['page']??1));
$limit = 20;
$offset= ($page-1)*$limit;

// Mark all as read when visiting
mlmAffect("UPDATE mlm_notifications SET is_read=1 WHERE user_id=?", [(int)$user->id]);

$total         = (int)mlmVal("SELECT COUNT(*) FROM mlm_notifications WHERE user_id=?", [(int)$user->id]);
$notifications = mlmRows(
    "SELECT * FROM mlm_notifications WHERE user_id=? ORDER BY created_at DESC LIMIT $limit OFFSET $offset",
    [(int)$user->id]
);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1><i class="fa fa-bell" style="color:var(--acc)"></i> Notifications</h1><p>All your account alerts and updates — <?=number_format($total)?> total</p></div>
  <?php if ($total > 0): ?>
  <form method="POST" action="">
    <?=csrf_field()?>
    <input type="hidden" name="_mark_read" value="1">
  </form>
  <?php endif; ?>
</div>

<div style="max-width:760px">
<?php if($notifications):
  $icons =['success'=>'fa-circle-check','info'=>'fa-circle-info','warning'=>'fa-triangle-exclamation','danger'=>'fa-circle-xmark'];
  $colors=['success'=>'#34d399',         'info'=>'var(--acc)',     'warning'=>'#f59e0b',                'danger'=>'#f87171'];
  $bgs   =['success'=>'rgba(52,211,153,.1)','info'=>'rgba(108,140,255,.1)','warning'=>'rgba(245,158,11,.1)','danger'=>'rgba(248,113,113,.1)'];
  $borders=['success'=>'rgba(52,211,153,.25)','info'=>'rgba(108,140,255,.25)','warning'=>'rgba(245,158,11,.25)','danger'=>'rgba(248,113,113,.25)'];

  foreach($notifications as $n):
    $icon   = $icons[$n->type]  ?? 'fa-bell';
    $color  = $colors[$n->type] ?? 'var(--fg2)';
    $bg     = $bgs[$n->type]    ?? 'rgba(255,255,255,.04)';
    $border = $borders[$n->type]?? 'var(--bor)';
    $hasLink= !empty($n->link);
    $fullMsg= nl2br(e($n->message));  // preserve line breaks in message
    $tagOpen  = $hasLink ? 'a href="'.e($n->link).'"' : 'div';
    $tagClose = $hasLink ? 'a' : 'div';
    $cardStyle= 'display:flex;gap:14px;align-items:flex-start;padding:0;background:var(--card);border:1px solid '.$border
               .';border-radius:14px;margin-bottom:10px;overflow:hidden;text-decoration:none;color:inherit;'
               .($hasLink?'cursor:pointer;':'').'transition:all .18s';
?>
<<?=$tagOpen?> style="<?=$cardStyle?>">
  <!-- Color stripe -->
  <div style="width:5px;flex-shrink:0;background:<?=$color?>;align-self:stretch;border-radius:0"></div>

  <!-- Icon -->
  <div style="padding:14px 4px 14px 0;flex-shrink:0">
    <div style="width:40px;height:40px;border-radius:50%;background:<?=$bg?>;display:flex;align-items:center;justify-content:center;border:1px solid <?=$border?>">
      <i class="fa <?=$icon?>" style="color:<?=$color?>;font-size:16px"></i>
    </div>
  </div>

  <!-- Content -->
  <div style="flex:1;padding:14px 0;min-width:0">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:10px;margin-bottom:6px;flex-wrap:wrap">
      <div style="font-weight:700;font-size:14px;color:var(--fg)"><?=e($n->title)?></div>
      <div style="display:flex;align-items:center;gap:8px;flex-shrink:0">
        <span style="font-size:11px;color:var(--fg3)"><?=date('d M Y · H:i', strtotime($n->created_at))?></span>
        <span style="font-size:11px;color:var(--fg3);background:rgba(255,255,255,.05);border:1px solid var(--bor);border-radius:20px;padding:1px 7px"><?=ago($n->created_at)?></span>
        <span style="display:inline-flex;align-items:center;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;background:<?=$bg?>;color:<?=$color?>;border:1px solid <?=$border?>"><?=$n->type?></span>
      </div>
    </div>

    <!-- Full message, with line-breaks preserved -->
    <div style="font-size:13px;color:var(--fg2);line-height:1.65;word-break:break-word"><?=$fullMsg?></div>

    <?php if($hasLink): ?>
    <div style="margin-top:10px">
      <span style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:<?=$color?>;font-weight:600">
        <i class="fa fa-arrow-right-long" style="font-size:11px"></i> View Details
      </span>
    </div>
    <?php endif; ?>
  </div>

  <!-- Right padding -->
  <div style="width:16px;flex-shrink:0"></div>
</<?=$hasLink?'a':'div'?>>

<?php endforeach; ?>

<!-- Pagination -->
<?php if ($total > $limit): ?>
<div style="display:flex;gap:6px;justify-content:center;margin-top:20px;flex-wrap:wrap">
  <?php $pages = ceil($total/$limit); for ($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>" class="btn btn-sm" style="<?=$i===$page?'background:var(--acc);color:#fff':'background:rgba(255,255,255,.06)'?>"><?=$i?></a>
  <?php endfor; ?>
</div>
<div style="text-align:center;margin-top:10px;font-size:12px;color:var(--fg3)">
  Showing <?=($offset+1)?>–<?=min($offset+$limit,$total)?> of <?=number_format($total)?> notifications
</div>
<?php endif; ?>

<?php else: ?>
<div class="card" style="text-align:center;padding:48px 24px">
  <i class="fa fa-bell-slash" style="font-size:40px;color:var(--fg3);opacity:.3;margin-bottom:16px;display:block"></i>
  <h3 style="color:var(--fg2);margin-bottom:8px">No notifications yet</h3>
  <p style="color:var(--fg3);font-size:13px">You'll see your account alerts and updates here as they come in.</p>
</div>
<?php endif; ?>
</div>

<style>
a[style*="cursor:pointer"]:hover { background: rgba(255,255,255,.03) !important; transform: translateY(-1px); box-shadow: 0 4px 20px rgba(0,0,0,.2); }
</style>

<?php include __DIR__.'/_layout_end.php'; ?>

