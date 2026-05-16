<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin  = require_px_admin();
$userId = (int)($_GET['id'] ?? 0);
if (!$userId) { header('Location: '.PX_ADMIN_URL.'/users.php'); exit; }

$profile = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$userId]);
if (!$profile) { header('Location: '.PX_ADMIN_URL.'/users.php'); exit; }

$msg = $err = '';

// ── POST actions ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'deactivate') {
            pxAffect("UPDATE rank_user_profiles SET is_active=0, deactivated_at=NOW(), deactivation_reason=?, updated_at=NOW() WHERE id=?",
                [$_POST['reason']??'Admin action', $userId]);
            AuditLogger::log('deactivate_user', ['user_id'=>$userId, 'reason'=>$_POST['reason']??'Admin action'], null, $userId);
            $msg = 'User deactivated.';

        } elseif ($action === 'reactivate') {
            pxAffect("UPDATE rank_user_profiles SET is_active=1, deactivated_at=NULL, deactivation_reason=NULL, updated_at=NOW() WHERE id=?", [$userId]);
            AuditLogger::log('reactivate_user', ['user_id'=>$userId], null, $userId);
            $msg = 'User reactivated.';

        } elseif ($action === 'set_initial_deposit') {
            $amount = (float)($_POST['amount']??0);
            if ($amount <= 0) { $err = 'Amount must be positive.'; }
            else {
                pxAffect("UPDATE rank_user_profiles SET initial_deposit=?, updated_at=NOW() WHERE id=?", [$amount, $userId]);
                AuditLogger::log('set_initial_deposit', ['user_id'=>$userId, 'amount'=>$amount], null, $userId);
                $msg = 'Initial deposit updated.';
            }

        } elseif ($action === 'create_distribution') {
            $profit = (float)($_POST['profit_amount']??0);
            $notes  = trim($_POST['notes']??'');
            if ($profit <= 0) { $err = 'Profit amount must be positive.'; }
            else {
                pxExec("INSERT INTO rank_profit_distributions (user_id, profit_amount, notes, created_by) VALUES (?,?,?,?)",
                    [$userId, $profit, $notes, $admin->id]);
                AuditLogger::log('create_distribution', ['user_id'=>$userId, 'profit'=>$profit], null, $userId);
                $msg = 'Distribution created (pending).';
            }

        } elseif ($action === 'refresh_rank') {
            $newRank = RankService::computeAndSave($userId);
            AuditLogger::log('refresh_rank', ['user_id'=>$userId, 'new_rank'=>$newRank], null, $userId);
            $msg = 'Rank recomputed: Rank '.$newRank.'.';

        } elseif ($action === 'login_as_user') {
            // Impersonate this user in PrimeX user portal
            $_SESSION['px_user_id'] = $userId;
            $_SESSION['px_impersonating_admin_id'] = (int)$admin->id;
            AuditLogger::log('login_as_user', ['user_id'=>$userId, 'admin'=>$admin->id], (int)$admin->id, $userId);
            header('Location: '.PX_USER_URL.'/index.php');
            exit;
        }

        // Reload profile
        $profile = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$userId]);
    }
}

$referrals   = RankService::getDirectReferrals($userId);
$upline      = RankService::getUplineChain($userId);
$dists       = pxRows("SELECT * FROM rank_profit_distributions WHERE user_id=? ORDER BY created_at DESC LIMIT 20", [$userId]);
$payouts     = pxRows("SELECT p.*, u.first_name, u.last_name FROM rank_income_payouts p
                        JOIN rank_user_profiles u ON u.id=p.trader_id
                        WHERE p.recipient_id=? ORDER BY p.created_at DESC LIMIT 20", [$userId]);
$withdrawals = pxRows("SELECT * FROM rank_withdrawals WHERE user_id=? ORDER BY created_at DESC LIMIT 10", [$userId]);
$mt5accounts = pxRows(
    "SELECT a.*, m.display_name AS master_name
     FROM px_mt5_accounts a
     LEFT JOIN px_masters m ON m.id=a.master_id
     WHERE a.user_id=? ORDER BY a.created_at DESC",
    [$userId]
);

$walletInfo      = pxTotalWithdrawalLimit($userId);
$limit           = $walletInfo['total_limit'];
$remainingLimit  = $walletInfo['remaining'];

$pageTitle   = e($profile->first_name.' '.$profile->last_name);
$pageSection = 'users';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><?=e($profile->first_name.' '.$profile->last_name)?></h1>
    <p><?=e($profile->email)?> &nbsp;|&nbsp;
      <?php if($profile->current_rank > 0): ?>
        <span class="badge badge-primary">Rank <?=$profile->current_rank?> — <?=RankService::rankLabel((int)$profile->current_rank)?></span>
      <?php else: ?><span class="badge badge-secondary">Unranked</span><?php endif; ?>
      &nbsp;<?=badge($profile->is_active ? 'active' : 'inactive')?>
    </p>
  </div>
  <a href="<?=PX_ADMIN_URL?>/users.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> Back</a>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Stats row -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr))">
  <div class="stat-card"><div class="label">Initial Deposit</div><div class="value"><?=money((float)$profile->initial_deposit)?></div></div>
  <div class="stat-card"><div class="label">Rank Wallet</div><div class="value"><?=money((float)$profile->withdrawal_wallet)?></div></div>
  <div class="stat-card"><div class="label">Total Earned</div><div class="value"><?=money((float)$profile->total_profit_earned)?></div></div>
  <div class="stat-card"><div class="label">Total Withdrawn</div><div class="value"><?=money((float)$profile->total_withdrawn)?></div></div>
  <div class="stat-card"><div class="label">Withdrawal Limit</div><div class="value"><?=money($limit)?></div><div class="sub"><?=money($remainingLimit)?> remaining</div></div>
  <div class="stat-card"><div class="label">Direct Referrals</div><div class="value"><?=count($referrals)?></div></div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px" class="two-col">

  <!-- Admin Actions -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-sliders" style="color:var(--acc)"></i> Admin Actions</h3>

    <!-- Refresh rank -->
    <form method="POST" style="margin-bottom:10px">
      <?=px_csrf_field()?><input type="hidden" name="action" value="refresh_rank">
      <button type="submit" class="btn btn-info btn-sm" style="width:100%"><i class="fa fa-rotate"></i> Recompute Rank</button>
    </form>

    <!-- Login as user -->
    <form method="POST" style="margin-bottom:10px" onsubmit="return confirm('Login as this user in PrimeX portal?')">
      <?=px_csrf_field()?><input type="hidden" name="action" value="login_as_user">
      <button type="submit" class="btn btn-primary btn-sm" style="width:100%"><i class="fa fa-right-to-bracket"></i> Login as User</button>
    </form>

    <!-- Set initial deposit -->
    <form method="POST" style="display:flex;gap:8px;margin-bottom:10px">
      <?=px_csrf_field()?><input type="hidden" name="action" value="set_initial_deposit">
      <input type="number" name="amount" step="0.01" class="form-control" placeholder="Initial Deposit ($)" style="flex:1">
      <button type="submit" class="btn btn-secondary btn-sm">Set</button>
    </form>

    <!-- Deactivate / Reactivate -->
    <?php if($profile->is_active): ?>
    <form method="POST" style="display:flex;gap:8px;margin-bottom:10px"
          onsubmit="return confirm('Deactivate this user?')">
      <?=px_csrf_field()?><input type="hidden" name="action" value="deactivate">
      <input type="text" name="reason" class="form-control" placeholder="Reason (optional)" style="flex:1">
      <button type="submit" class="btn btn-danger btn-sm">Deactivate</button>
    </form>
    <?php else: ?>
    <form method="POST" onsubmit="return confirm('Reactivate this user?')">
      <?=px_csrf_field()?><input type="hidden" name="action" value="reactivate">
      <button type="submit" class="btn btn-success btn-sm" style="width:100%"><i class="fa fa-circle-check"></i> Reactivate</button>
    </form>
    <?php if($profile->deactivation_reason):?>
    <p style="font-size:12px;color:var(--fg3);margin-top:8px">Reason: <?=e($profile->deactivation_reason)?></p>
    <?php endif;?>
    <?php endif; ?>

    <!-- Create distribution -->
    <hr style="border-color:var(--bor);margin:14px 0">
    <h4 style="font-size:13px;font-weight:600;margin-bottom:10px">Create Profit Distribution</h4>
    <form method="POST">
      <?=px_csrf_field()?><input type="hidden" name="action" value="create_distribution">
      <div class="form-group">
        <label class="form-label">Profit Amount ($)</label>
        <input type="number" name="profit_amount" step="0.01" class="form-control" required>
      </div>
      <div class="form-group">
        <label class="form-label">Notes</label>
        <input type="text" name="notes" class="form-control" placeholder="Optional notes">
      </div>
      <button type="submit" class="btn btn-primary btn-sm" style="width:100%">
        <i class="fa fa-plus"></i> Create Distribution
      </button>
    </form>
  </div>

  <!-- Upline chain -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-sitemap" style="color:var(--acc)"></i> Upline Chain</h3>
    <?php if($upline): ?>
    <?php foreach($upline as $u): ?>
    <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--bor)">
      <span class="badge badge-secondary">L<?=$u->level?></span>
      <div style="flex:1">
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$u->user_id?>" style="font-size:13px;font-weight:600"><?=e($u->name)?></a>
        <div style="font-size:11px;color:var(--fg3)">
          <?=RankService::rankLabel($u->rank)?>
          <?php if(!$u->is_active):?><span class="badge badge-secondary" style="font-size:10px">Inactive</span><?php endif;?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    <?php else: ?>
    <p style="color:var(--fg3);font-size:13px">No upline — top of chain.</p>
    <?php endif; ?>
    <?php if($mt5accounts): ?>
    <div style="margin-top:16px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:8px">MT5 Accounts (<?=count($mt5accounts)?>)</div>
      <?php foreach($mt5accounts as $mt5a): ?>
      <div style="padding:10px 12px;background:rgba(108,140,255,.06);border-radius:10px;border:1px solid var(--bor-acc);margin-bottom:6px">
        <div style="display:flex;justify-content:space-between;align-items:center">
          <div style="font-size:14px;font-weight:600">#<?=e($mt5a->mt5_login)?></div>
          <span class="badge <?=$mt5a->status==='active'?'badge-green':($mt5a->status==='closed'?'badge-danger':'badge-warning')?>"><?=e($mt5a->status)?></span>
        </div>
        <div style="font-size:12px;color:var(--fg3);margin-top:4px">
          <?php if($mt5a->mode): ?>Mode: <strong><?=ucfirst($mt5a->mode)?></strong> | <?php endif; ?>
          <?php if($mt5a->master_name): ?>Master: <?=e($mt5a->master_name)?> | <?php endif; ?>
          Principal: <?=money((float)$mt5a->principal)?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- Direct referrals -->
<?php if($referrals): ?>
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3>Direct Referrals (<?=count($referrals)?>)</h3></div>
  <table>
    <thead><tr><th>Name</th><th>Email</th><th>Rank</th><th>Deposit</th><th>Status</th><th>Joined</th></tr></thead>
    <tbody>
    <?php foreach($referrals as $r): ?>
    <tr>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$r->id?>"><?=e($r->first_name.' '.$r->last_name)?></a></td>
      <td style="color:var(--fg2)"><?=e($r->email)?></td>
      <td><?=$r->current_rank>0?'<span class="badge badge-primary">Rank '.$r->current_rank.'</span>':'<span class="badge badge-secondary">Unranked</span>'?></td>
      <td><?=money((float)$r->initial_deposit)?></td>
      <td><?=badge($r->is_active?'active':'inactive')?></td>
      <td style="color:var(--fg3)"><?=date('d M Y',strtotime($r->joined_at))?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- Distributions -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3>Distributions</h3>
    <a href="<?=PX_ADMIN_URL?>/distributions.php?user_id=<?=$userId?>" class="btn btn-secondary btn-sm">All</a>
  </div>
  <table>
    <thead><tr><th>#</th><th>Profit</th><th>Status</th><th>MT5</th><th>Notes</th><th>Date</th><th></th></tr></thead>
    <tbody>
    <?php foreach($dists as $d): ?>
    <tr>
      <td>#<?=$d->id?></td>
      <td><strong><?=money((float)$d->profit_amount)?></strong></td>
      <td><?=badge($d->status)?></td>
      <td style="color:var(--fg3)"><?=e($d->mt5_login??'—')?></td>
      <td style="color:var(--fg3);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?=e($d->notes??'')?></td>
      <td style="color:var(--fg3)"><?=ago($d->created_at)?></td>
      <td><a href="<?=PX_ADMIN_URL?>/distributions.php?view=<?=$d->id?>" class="btn btn-secondary btn-sm">View</a></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$dists):?><tr><td colspan="7" style="text-align:center;color:var(--fg3);padding:20px">None</td></tr><?php endif;?>
    </tbody>
  </table>
</div>

<!-- Income payouts received -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3>Rank Income Received</h3></div>
  <table>
    <thead><tr><th>From Trader</th><th>Level</th><th>Rank at Time</th><th>Effective %</th><th>Amount</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($payouts as $p): ?>
    <tr>
      <td><?=e($p->first_name.' '.$p->last_name)?></td>
      <td><span class="badge badge-secondary">L<?=$p->upline_level?></span></td>
      <td>Rank <?=$p->recipient_rank?></td>
      <td><?=pct((float)$p->effective_pct)?></td>
      <td><strong style="color:var(--green)"><?=money((float)$p->payout_amount)?></strong></td>
      <td style="color:var(--fg3)"><?=ago($p->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$payouts):?><tr><td colspan="6" style="text-align:center;color:var(--fg3);padding:20px">None</td></tr><?php endif;?>
    </tbody>
  </table>
</div>

<style>@media(max-width:768px){.two-col{grid-template-columns:1fr!important}}</style>

<?php include __DIR__.'/_layout_end.php'; ?>
