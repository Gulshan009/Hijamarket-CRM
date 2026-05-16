<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Referral Links';
$pageSection = 'referral_links';

$msg = $err = '';

// ── POST actions ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'link') {
            $referrerId = (int)($_POST['referrer_id']??0);
            $refereeId  = (int)($_POST['referee_id']??0);
            if (!$referrerId || !$refereeId) {
                $err = 'Both referrer and referee are required.';
            } elseif ($referrerId === $refereeId) {
                $err = 'User cannot be their own referrer.';
            } else {
                $referer = pxRow("SELECT id FROM rank_user_profiles WHERE id=?", [$referrerId]);
                $referee = pxRow("SELECT id FROM rank_user_profiles WHERE id=?", [$refereeId]);
                if (!$referer || !$referee) {
                    $err = 'One or both users not found.';
                } else {
                    $existing = pxRow("SELECT id FROM rank_referral_links WHERE referee_id=?", [$refereeId]);
                    if ($existing) {
                        pxAffect("UPDATE rank_referral_links SET referrer_id=? WHERE referee_id=?", [$referrerId,$refereeId]);
                        $msg = 'Referral link updated (referee was already linked — referrer changed).';
                    } else {
                        pxExec("INSERT INTO rank_referral_links (referrer_id, referee_id) VALUES (?,?)", [$referrerId,$refereeId]);
                        $msg = 'Referral link created successfully.';
                    }
                    RankService::computeAndSave($referrerId);
                    AuditLogger::log('link_referral', ['referrer_id'=>$referrerId,'referee_id'=>$refereeId], $admin->id);
                }
            }

        } elseif ($action === 'unlink') {
            $refereeId = (int)($_POST['referee_id']??0);
            if (!$refereeId) {
                $err = 'Referee ID required.';
            } else {
                $link = pxRow("SELECT * FROM rank_referral_links WHERE referee_id=?", [$refereeId]);
                if (!$link) {
                    $err = 'No referral link found for that user.';
                } else {
                    pxAffect("DELETE FROM rank_referral_links WHERE referee_id=?", [$refereeId]);
                    // Recompute old referrer's rank
                    RankService::computeAndSave((int)$link->referrer_id);
                    AuditLogger::log('unlink_referral', ['referee_id'=>$refereeId,'old_referrer_id'=>$link->referrer_id], $admin->id);
                    $msg = 'Referral link removed.';
                }
            }
        }
    }
}

// ── Search ─────────────────────────────────────────────────────────────────
$searchQ = trim($_GET['search'] ?? '');
$results = [];
if ($searchQ !== '') {
    $like = "%$searchQ%";
    $results = pxRows(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.current_rank,
                u.referral_code, u.is_active,
                (SELECT GROUP_CONCAT(r.id) FROM rank_referral_links l JOIN rank_user_profiles r ON r.id=l.referee_id WHERE l.referrer_id=u.id) as referee_ids,
                (SELECT r2.first_name FROM rank_referral_links l2 JOIN rank_user_profiles r2 ON r2.id=l2.referrer_id WHERE l2.referee_id=u.id LIMIT 1) as referrer_first,
                (SELECT r2.last_name  FROM rank_referral_links l2 JOIN rank_user_profiles r2 ON r2.id=l2.referrer_id WHERE l2.referee_id=u.id LIMIT 1) as referrer_last,
                (SELECT r2.id        FROM rank_referral_links l2 JOIN rank_user_profiles r2 ON r2.id=l2.referrer_id WHERE l2.referee_id=u.id LIMIT 1) as referrer_id
         FROM rank_user_profiles u
         WHERE u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR u.referral_code LIKE ?
         ORDER BY u.joined_at DESC LIMIT 50",
        [$like,$like,$like,$like]
    );
}

// ── All recent links ────────────────────────────────────────────────────────
$page    = max(1,(int)($_GET['page']??1));
$perPage = 25;
$offset  = ($page-1)*$perPage;
$total   = (int)pxVal("SELECT COUNT(*) FROM rank_referral_links");
$links   = pxRows(
    "SELECT rl.*,
            rr.first_name as ref_fn, rr.last_name as ref_ln, rr.email as ref_email, rr.current_rank as ref_rank,
            re.first_name as ee_fn,  re.last_name  as ee_ln,  re.email  as ee_email,  re.current_rank as ee_rank, re.is_active as ee_active
     FROM rank_referral_links rl
     JOIN rank_user_profiles rr ON rr.id=rl.referrer_id
     JOIN rank_user_profiles re ON re.id=rl.referee_id
     ORDER BY rl.created_at DESC LIMIT $perPage OFFSET $offset"
);
$pages = max(1,(int)ceil($total/$perPage));

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-link" style="color:var(--acc);margin-right:8px"></i>Referral Links</h1>
    <p>Manage referrer → referee relationships. <?=$total?> links total.</p>
  </div>
  <button class="btn btn-primary" onclick="document.getElementById('linkModal').style.display='flex'">
    <i class="fa fa-plus"></i> Link Users
  </button>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-circle-check"></i><?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-xmark"></i><?=e($err)?></div><?php endif;?>

<!-- Search -->
<div class="card" style="padding:14px 16px;margin-bottom:16px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div style="flex:1;min-width:200px">
      <label class="form-label">Search User (name, email, or code)</label>
      <input type="text" name="search" class="form-control" placeholder="john@example.com" value="<?=e($searchQ)?>">
    </div>
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <?php if($searchQ):?><a href="<?=PX_ADMIN_URL?>/link_referral.php" class="btn btn-secondary btn-sm">Clear</a><?php endif;?>
  </form>
</div>

<!-- Search results -->
<?php if($searchQ !== '' && !empty($results)): ?>
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head">
    <h3>Search Results (<?=count($results)?>)</h3>
  </div>
  <table>
    <thead>
      <tr>
        <th>User</th><th>Rank</th><th>Referral Code</th><th>Their Referrer</th><th>Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($results as $u): ?>
    <tr>
      <td>
        <div style="font-weight:600"><?=e($u->first_name.' '.$u->last_name)?></div>
        <div style="font-size:12px;color:var(--fg3)"><?=e($u->email)?></div>
        <div style="font-size:11px;color:var(--fg3)">#<?=$u->id?></div>
      </td>
      <td><?=$u->current_rank>0?"<span class='badge badge-info'>Rank {$u->current_rank}</span>":'<span style="color:var(--fg3)">—</span>'?></td>
      <td><code style="font-family:monospace;font-size:13px;color:var(--acc)"><?=e($u->referral_code)?></code></td>
      <td>
        <?php if($u->referrer_id): ?>
          <div style="font-weight:600"><?=e($u->referrer_first.' '.$u->referrer_last)?></div>
          <div style="font-size:12px;color:var(--fg3)">#<?=$u->referrer_id?></div>
        <?php else: ?>
          <span style="color:var(--fg3);font-size:12px">Unlinked</span>
        <?php endif; ?>
      </td>
      <td>
        <button class="btn btn-secondary btn-sm" onclick="setReferee(<?=$u->id?>, '<?=e($u->first_name.' '.$u->last_name)?>')">
          <i class="fa fa-link"></i> Set Referrer
        </button>
        <?php if($u->referrer_id): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Unlink this user from their referrer?')">
          <?=px_csrf_field()?>
          <input type="hidden" name="action" value="unlink">
          <input type="hidden" name="referee_id" value="<?=$u->id?>">
          <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-unlink"></i> Unlink</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php elseif($searchQ !== ''): ?>
<div class="card" style="text-align:center;padding:30px;color:var(--fg3)">No users found for "<?=e($searchQ)?>"</div>
<?php endif; ?>

<!-- All links list -->
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3>All Referral Links</h3>
    <span style="font-size:12px;color:var(--fg3)">Page <?=$page?> of <?=$pages?></span>
  </div>
  <table>
    <thead>
      <tr><th>Referrer</th><th>Referee</th><th>Referee Rank</th><th>Status</th><th>Linked</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach($links as $lk): ?>
    <tr>
      <td>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$lk->referrer_id?>" style="font-weight:600;color:var(--fg)"><?=e($lk->ref_fn.' '.$lk->ref_ln)?></a>
        <div style="font-size:11px;color:var(--fg3)"><?=e($lk->ref_email)?> &middot; Rank <?=$lk->ref_rank?></div>
      </td>
      <td>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$lk->referee_id?>" style="font-weight:600;color:var(--fg)"><?=e($lk->ee_fn.' '.$lk->ee_ln)?></a>
        <div style="font-size:11px;color:var(--fg3)"><?=e($lk->ee_email)?></div>
      </td>
      <td><?=$lk->ee_rank>0?"<span class='badge badge-info'>Rank {$lk->ee_rank}</span>":'<span style="color:var(--fg3)">0</span>'?></td>
      <td><?=badge($lk->ee_active ? 'active' : 'inactive')?></td>
      <td style="color:var(--fg3);font-size:12px;white-space:nowrap"><?=ago($lk->created_at)?></td>
      <td>
        <form method="POST" style="display:inline" onsubmit="return confirm('Remove this referral link?')">
          <?=px_csrf_field()?>
          <input type="hidden" name="action" value="unlink">
          <input type="hidden" name="referee_id" value="<?=$lk->referee_id?>">
          <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-trash"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if($pages > 1): ?>
  <div style="padding:14px 18px;display:flex;gap:8px;flex-wrap:wrap">
    <?php for($p=1;$p<=$pages;$p++): ?>
      <a href="?page=<?=$p?><?=$searchQ?'&search='.urlencode($searchQ):''?>"
         class="btn btn-sm <?=$p===$page?'btn-primary':'btn-secondary'?>"><?=$p?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Link Users Modal -->
<div id="linkModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:1000;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(4px)">
  <div style="background:var(--card);border:1px solid var(--bor);border-radius:20px;padding:28px;max-width:460px;width:100%;position:relative">
    <button onclick="document.getElementById('linkModal').style.display='none'" style="position:absolute;top:16px;right:16px;background:none;border:none;color:var(--fg2);font-size:18px;cursor:pointer"><i class="fa fa-xmark"></i></button>
    <h2 style="font-size:17px;font-weight:700;margin-bottom:6px"><i class="fa fa-link" style="color:var(--acc);margin-right:8px"></i>Link Users</h2>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:20px">Manually create or update a referral relationship</p>
    <form method="POST">
      <?=px_csrf_field()?>
      <input type="hidden" name="action" value="link">
      <div class="form-group">
        <label class="form-label">Referrer ID <span style="color:var(--fg3)">(who gets the commissions)</span></label>
        <input type="number" id="referrerInput" name="referrer_id" class="form-control" placeholder="User ID" required>
      </div>
      <div class="form-group">
        <label class="form-label">Referee ID <span style="color:var(--fg3)">(the new user being linked)</span></label>
        <input type="number" id="refereeInput" name="referee_id" class="form-control" placeholder="User ID" required>
      </div>
      <div class="alert alert-info" style="font-size:12px">
        <i class="fa fa-circle-info"></i>
        If the referee already has a referrer, it will be <strong>replaced</strong> with the new one. Use with caution.
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center">
        <i class="fa fa-link"></i> Create Referral Link
      </button>
    </form>
  </div>
</div>

<script>
function setReferee(id, name) {
  document.getElementById('refereeInput').value = id;
  document.getElementById('referrerInput').focus();
  document.getElementById('linkModal').style.display = 'flex';
}
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
