<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Users';
$pageSection = 'users';

$search  = trim($_GET['search'] ?? '');
$rankF   = isset($_GET['rank']) && $_GET['rank'] !== '' ? (int)$_GET['rank'] : null;
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset  = ($page - 1) * $perPage;

$where  = '1=1';
$params = [];
if ($search !== '') {
    $where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $likeS = '%'.$search.'%';
    $params[] = $likeS; $params[] = $likeS; $params[] = $likeS;
}
if ($rankF !== null) {
    $where .= " AND u.current_rank = ?";
    $params[] = $rankF;
}

$total = (int)pxVal("SELECT COUNT(*) FROM rank_user_profiles u WHERE $where", $params);
$users = pxRows("SELECT u.*, (SELECT COUNT(*) FROM rank_referral_links rl WHERE rl.referrer_id=u.id) AS direct_refs
                 FROM rank_user_profiles u WHERE $where
                 ORDER BY u.joined_at DESC LIMIT $perPage OFFSET $offset", $params);
$pages    = max(1, (int)ceil($total / $perPage));
$rankDefs = pxRows("SELECT rank_level, label FROM rank_definitions ORDER BY rank_level");

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-users" style="color:var(--acc);margin-right:8px"></i>Users</h1>
    <p>All <?=$total?> rank participants</p>
  </div>
</div>

<!-- Filters -->
<div class="card" style="padding:14px 18px;margin-bottom:18px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div style="flex:1;min-width:180px">
      <label class="form-label">Search</label>
      <input type="text" name="search" class="form-control" placeholder="Name or email…" value="<?=e($search)?>">
    </div>
    <div style="min-width:140px">
      <label class="form-label">Rank</label>
      <select name="rank" class="form-control">
        <option value="">All Ranks</option>
        <option value="0" <?=$rankF===0?'selected':''?>>Unranked</option>
        <?php foreach($rankDefs as $rd): ?>
        <option value="<?=$rd->rank_level?>" <?=$rankF===$rd->rank_level?'selected':''?>>
          Rank <?=$rd->rank_level?> — <?=e($rd->label)?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="<?=PX_ADMIN_URL?>/users.php" class="btn btn-secondary btn-sm">Reset</a>
  </form>
</div>

<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>ID</th><th>Name</th><th>Email</th><th>Rank</th>
        <th>Initial Deposit</th><th>Wallet</th><th>Direct Refs</th>
        <th>Status</th><th>Joined</th><th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($users as $u): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$u->id?></td>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$u->id?>"><?=e($u->first_name.' '.$u->last_name)?></a></td>
      <td style="color:var(--fg2)"><?=e($u->email)?></td>
      <td>
        <?php if($u->current_rank > 0): ?>
          <span class="badge badge-primary">Rank <?=$u->current_rank?></span>
        <?php else: ?>
          <span class="badge badge-secondary">Unranked</span>
        <?php endif; ?>
      </td>
      <td><?=money((float)$u->initial_deposit)?></td>
      <td><?=money((float)$u->withdrawal_wallet)?></td>
      <td style="text-align:center"><?=$u->direct_refs?></td>
      <td><?=badge($u->is_active ? 'active' : 'inactive')?></td>
      <td style="color:var(--fg3)"><?=date('d M Y', strtotime($u->joined_at))?></td>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$u->id?>" class="btn btn-secondary btn-sm">View</a></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$users):?>
    <tr><td colspan="10" style="text-align:center;color:var(--fg3);padding:24px">No users found.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Pagination -->
<?php if($pages > 1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:18px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>&search=<?=urlencode($search)?>&rank=<?=$rankF??''?>"
     class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
