<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Users';
$pageSection = 'users';
$ok = $err = '';

// Handle level override
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $uid     = (int)($_POST['uid'] ?? 0);
    $newLvl  = max(0, min(MLM_MAX_LEVELS, (int)($_POST['new_level'] ?? 0)));
    $u       = mlmRow("SELECT * FROM mlm_users WHERE id=?", [$uid]);
    if ($u) {
        $old = (int)$u->current_level;
        mlmAffect("UPDATE mlm_users SET current_level=? WHERE id=?", [$newLvl, $uid]);
        mlmAffect("INSERT INTO mlm_level_history (user_id, from_level, to_level, reason, promoted_at) VALUES (?,?,?,'admin_override',NOW())", [$uid,$old,$newLvl]);
        AuditLogger::log('override_user_level','mlm_users',$uid,['level'=>$old],['level'=>$newLvl]);
        $ok = "Level updated for ".e($u->first_name.' '.$u->last_name)." → L{$newLvl}.";
    }
}

$q      = trim($_GET['q'] ?? '');
$status = $_GET['status'] ?? '';
$page   = max(1,(int)($_GET['p'] ?? 1));
$limit  = 30;
$offset = ($page-1)*$limit;

$conds = ['1=1'];
$params = [];
if ($q) { $conds[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE ? OR u.email LIKE ? OR u.referral_code LIKE ?)"; $qp="%$q%"; $params=array_merge($params,[$qp,$qp,$qp]); }
if ($status==='active') $conds[] = "u.status='active'";
elseif ($status==='inactive') $conds[] = "u.status!='active'";
elseif ($status==='kyc') $conds[]="u.kyc_status='pending'";

$where = implode(' AND ',$conds);
$total = (int)mlmVal("SELECT COUNT(*) FROM mlm_users u WHERE $where", $params);
$pages = max(1,ceil($total/$limit));

$users = mlmRows("
    SELECT u.*,
           CONCAT(u.first_name,' ',u.last_name) AS full_name,
           (SELECT COUNT(*) FROM mlm_referrals r WHERE r.referrer_id=u.id) direct_refs,
           (SELECT COUNT(*) FROM mlm_transactions t WHERE t.user_id=u.id AND t.status IN ('pending','locked')) active_txns,
           (SELECT COALESCE(SUM(tc.amount),0) FROM mlm_commissions tc WHERE tc.user_id=u.id AND tc.status='paid') total_earned
    FROM mlm_users u WHERE $where
    ORDER BY u.created_at DESC LIMIT $limit OFFSET $offset
", $params);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Users</h1><p>Manage all MLM system members</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>

<!-- Filters -->
<form method="GET" style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap">
  <input type="text" name="q" id="liveSearch" class="form-control" style="width:260px" placeholder="Name, email, referral code..." value="<?=e($q)?>">
  <select name="status" class="form-control" style="width:150px">
    <option value="">All Status</option>
    <option value="active" <?=$status==='active'?'selected':''?>>Active</option>
    <option value="inactive" <?=$status==='inactive'?'selected':''?>>Inactive</option>
    <option value="kyc" <?=$status==='kyc'?'selected':''?>>KYC Pending</option>
  </select>
  <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> Search</button>
  <?php if($q||$status):?><a href="users.php" class="btn btn-secondary">Clear</a><?php endif; ?>
  <span style="margin-left:auto;align-self:center;color:var(--fg2);font-size:13px"><?=number_format($total)?> results</span>
</form>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>#</th><th>User</th><th>Referral Code</th><th>Level</th><th>Direct Refs</th><th>Active Investments</th><th>Total Earned</th><th>Wallet</th><th>KYC</th><th>Joined</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if(empty($users)):?>
    <tr><td colspan="11" style="text-align:center;color:var(--fg2);padding:30px">No users found.</td></tr>
    <?php else: foreach ($users as $u): ?>
    <tr>
      <td style="color:var(--fg2)"><?=$u->id?></td>
      <td>
        <a href="user_view.php?id=<?=$u->id?>" style="color:var(--acc);font-weight:600"><?=e($u->full_name)?></a>
        <br><small style="color:var(--fg2)"><?=e($u->email)?></small>
      </td>
      <td><code style="background:var(--acc-g);padding:2px 6px;border-radius:4px"><?=e($u->referral_code)?></code></td>
      <td><?=badge('L'.(int)$u->current_level, (int)$u->current_level >= 10 ? 'primary' : 'secondary')?></td>
      <td><?=(int)$u->direct_refs?></td>
      <td><?=(int)$u->active_txns?></td>
      <td style="color:var(--green)">$<?=number_format((float)$u->total_earned,2)?></td>
      <td>$<?=number_format((float)$u->wallet_balance,2)?></td>
      <td><?php $ks=['approved'=>'success','pending'=>'warning','rejected'=>'danger','not_submitted'=>'secondary'];
              echo badge(ucfirst(str_replace('_',' ',$u->kyc_status??'not_submitted')),$ks[$u->kyc_status??'not_submitted']??'secondary'); ?></td>
      <td><?=ago($u->created_at)?></td>
      <td style="white-space:nowrap">
        <div style="display:inline-flex;gap:6px;align-items:center">
          <a href="user_view.php?id=<?=$u->id?>" class="btn btn-secondary btn-sm" title="View User"><i class="fa fa-eye"></i></a>
          <a href="login_as_user.php?id=<?=$u->id?>" class="btn btn-info btn-sm" title="Login As User" onclick="return confirm('Login as this user in the MLM portal?')"><i class="fa fa-sign-in"></i></a>
          <button class="btn btn-warning btn-sm" title="Override Level" onclick="openLevelModal(<?=$u->id?>,<?=(int)$u->current_level?>,<?=e(json_encode($u->full_name))?>)">
            <i class="fa fa-arrows-v"></i>
          </button>
        </div>
      </td>
    </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  <?php if($pages>1): ?>
  <div style="display:flex;gap:6px;padding:16px;justify-content:center;flex-wrap:wrap">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?q=<?=urlencode($q)?>&status=<?=urlencode($status)?>&p=<?=$i?>" class="badge <?=$i===$page?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 10px"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Level Override Modal -->
<div id="lvlModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center">
  <div class="card" style="width:360px">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">Override Level</h3>
    <p id="lvlModalName" style="color:var(--fg2);margin-bottom:12px"></p>
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="uid" id="lvlUid">
      <div class="form-group">
        <label>New Level (0–<?=MLM_MAX_LEVELS?>)</label>
        <input type="number" name="new_level" id="lvlInput" class="form-control" min="0" max="<?=MLM_MAX_LEVELS?>" required>
      </div>
      <div style="display:flex;gap:8px">
        <button type="submit" class="btn btn-warning" style="flex:1"><i class="fa fa-check"></i> Override</button>
        <button type="button" class="btn btn-secondary" onclick="closeLvl()">Cancel</button>
      </div>
    </form>
  </div>
</div>
<script>
function openLevelModal(id, current, name) {
  document.getElementById('lvlUid').value = id;
  document.getElementById('lvlInput').value = current;
  document.getElementById('lvlModalName').textContent = name + ' — Current: L'+current;
  document.getElementById('lvlModal').style.display='flex';
}
function closeLvl() { document.getElementById('lvlModal').style.display='none'; }
document.getElementById('lvlModal').addEventListener('click',function(e){if(e.target===this)closeLvl();});
// ── Live search ──────────────────────────────────────────────────────────
(function(){
  var inp = document.getElementById('liveSearch');
  var form = inp ? inp.closest('form') : null;
  if(!inp||!form) return;
  var debounce;
  inp.addEventListener('input', function(){
    var q = this.value.toLowerCase().trim();
    document.querySelectorAll('table tbody tr').forEach(function(tr){
      tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
    clearTimeout(debounce);
    debounce = setTimeout(function(){ form.submit(); }, 700);
  });
})();
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
