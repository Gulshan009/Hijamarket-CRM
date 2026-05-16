<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Distributions';
$pageSection = 'distributions';

$msg = $err = '';

// ── POST actions ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'approve') {
            $distId = (int)($_POST['distribution_id']??0);
            // Mark as approved first
            pxAffect("UPDATE rank_profit_distributions SET status='approved', approved_by=?, updated_at=NOW() WHERE id=? AND status='pending'",
                [$admin->id, $distId]);
            try {
                $payouts = DistributionService::distribute($distId);
                AuditLogger::log('approve_distribution', ['dist_id'=>$distId, 'payouts'=>count($payouts)], $admin->id);
                $msg = 'Distribution approved and cascade completed. '.count($payouts).' payouts created.';
            } catch (\Throwable $e) {
                // Rollback to pending on failure
                pxAffect("UPDATE rank_profit_distributions SET status='pending', approved_by=NULL WHERE id=?", [$distId]);
                $err = 'Distribution failed: '.e($e->getMessage());
            }

        } elseif ($action === 'reject') {
            $distId = (int)($_POST['distribution_id']??0);
            $reason = trim($_POST['reason']??'');
            pxAffect("UPDATE rank_profit_distributions SET status='rejected', approved_by=?, rejection_reason=?, updated_at=NOW() WHERE id=? AND status='pending'",
                [$admin->id, $reason, $distId]);
            AuditLogger::log('reject_distribution', ['dist_id'=>$distId, 'reason'=>$reason], $admin->id);
            $msg = 'Distribution rejected.';

        } elseif ($action === 'create') {
            $userId = (int)($_POST['user_id']??0);
            $profit = (float)($_POST['profit_amount']??0);
            $notes  = trim($_POST['notes']??'');
            $mt5    = trim($_POST['mt5_login']??'');
            if (!$userId || $profit <= 0) {
                $err = 'User and profit amount are required.';
            } else {
                pxExec("INSERT INTO rank_profit_distributions (user_id,profit_amount,notes,mt5_login,created_by) VALUES (?,?,?,?,?)",
                    [$userId, $profit, $notes, $mt5, $admin->id]);
                AuditLogger::log('create_distribution', ['user_id'=>$userId, 'profit'=>$profit], $admin->id);
                $msg = 'Distribution created (pending approval).';
            }
        }
    }
}

// ── Single distribution view ───────────────────────────────────────────────
$viewId = (int)($_GET['view'] ?? 0);
$viewDist = null; $viewPayouts = [];
if ($viewId) {
    $viewDist   = pxRow("SELECT d.*, u.first_name, u.last_name, u.email FROM rank_profit_distributions d JOIN rank_user_profiles u ON u.id=d.user_id WHERE d.id=?", [$viewId]);
    $viewPayouts= pxRows("SELECT p.*, u.first_name, u.last_name FROM rank_income_payouts p JOIN rank_user_profiles u ON u.id=p.recipient_id WHERE p.distribution_id=? ORDER BY p.upline_level ASC", [$viewId]);
}

// ── List ───────────────────────────────────────────────────────────────────
$statusF = $_GET['status'] ?? 'all';
$userF   = (int)($_GET['user_id'] ?? 0);
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset  = ($page - 1) * $perPage;

$where = '1=1'; $params = [];
if ($statusF !== 'all') { $where .= " AND d.status=?"; $params[]=$statusF; }
if ($userF) { $where .= " AND d.user_id=?"; $params[]=$userF; }

$total = (int)pxVal("SELECT COUNT(*) FROM rank_profit_distributions d WHERE $where", $params);
$dists = pxRows("SELECT d.*, u.first_name, u.last_name FROM rank_profit_distributions d
                 JOIN rank_user_profiles u ON u.id=d.user_id
                 WHERE $where ORDER BY d.created_at DESC LIMIT $perPage OFFSET $offset", $params);
$pages = max(1,(int)ceil($total/$perPage));
$allUsers = pxRows("SELECT id, first_name, last_name, email FROM rank_user_profiles ORDER BY first_name");

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-circle-dollar-to-slot" style="color:var(--acc);margin-right:8px"></i>Distributions</h1>
    <p>Profit distributions — <?=$total?> records</p>
  </div>
  <button class="btn btn-primary btn-sm" onclick="document.getElementById('createModal').style.display='flex'">
    <i class="fa fa-plus"></i> Create Distribution
  </button>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<?php if($viewDist): ?>
<!-- Single distribution detail -->
<div class="card" style="margin-bottom:20px">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:16px">
    <div>
      <h3 style="font-size:16px;font-weight:700">Distribution #<?=$viewDist->id?></h3>
      <p style="color:var(--fg2);font-size:13px;margin-top:4px">
        <?=e($viewDist->first_name.' '.$viewDist->last_name)?> — <?=e($viewDist->email)?>
      </p>
    </div>
    <div style="display:flex;gap:10px;align-items:center">
      <?=badge($viewDist->status)?>
      <a href="<?=PX_ADMIN_URL?>/distributions.php" class="btn btn-secondary btn-sm">← Back to List</a>
    </div>
  </div>
  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));margin-bottom:16px">
    <div class="stat-card"><div class="label">Profit Amount</div><div class="value"><?=money((float)$viewDist->profit_amount)?></div></div>
    <div class="stat-card"><div class="label">Total Paid Out</div><div class="value"><?=money((float)array_sum(array_column($viewPayouts,'payout_amount')))?></div></div>
    <div class="stat-card"><div class="label">Recipients</div><div class="value"><?=count($viewPayouts)?></div></div>
    <div class="stat-card"><div class="label">Created</div><div class="value" style="font-size:13px"><?=date('d M Y',strtotime($viewDist->created_at))?></div></div>
  </div>
  <?php if($viewDist->status==='pending'): ?>
  <div style="display:flex;gap:10px;flex-wrap:wrap">
    <form method="POST" onsubmit="return confirm('Approve this distribution and cascade payments?')">
      <?=px_csrf_field()?><input type="hidden" name="action" value="approve">
      <input type="hidden" name="distribution_id" value="<?=$viewDist->id?>">
      <button type="submit" class="btn btn-success"><i class="fa fa-check"></i> Approve & Distribute</button>
    </form>
    <form method="POST" onsubmit="return confirm('Reject this distribution?')" style="display:flex;gap:8px">
      <?=px_csrf_field()?><input type="hidden" name="action" value="reject">
      <input type="hidden" name="distribution_id" value="<?=$viewDist->id?>">
      <input type="text" name="reason" class="form-control" placeholder="Rejection reason" style="max-width:220px">
      <button type="submit" class="btn btn-danger"><i class="fa fa-xmark"></i> Reject</button>
    </form>
  </div>
  <?php endif; ?>
  <?php if($viewDist->notes):?>
  <p style="color:var(--fg3);font-size:13px;margin-top:12px">Notes: <?=e($viewDist->notes)?></p>
  <?php endif;?>
</div>

<?php if($viewPayouts): ?>
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3>Upline Payouts (Cascade)</h3></div>
  <table>
    <thead><tr><th>Level</th><th>Recipient</th><th>Rank</th><th>Entitled %</th><th>Already Paid %</th><th>Effective %</th><th>Payout</th></tr></thead>
    <tbody>
    <?php foreach($viewPayouts as $p): ?>
    <tr>
      <td><span class="badge badge-secondary">L<?=$p->upline_level?></span></td>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$p->recipient_id?>"><?=e($p->first_name.' '.$p->last_name)?></a></td>
      <td>Rank <?=$p->recipient_rank?></td>
      <td><?=pct((float)$p->entitled_pct)?></td>
      <td><?=pct((float)$p->already_paid_pct)?></td>
      <td><strong><?=pct((float)$p->effective_pct)?></strong></td>
      <td><strong style="color:var(--green)"><?=money((float)$p->payout_amount)?></strong></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- Filters -->
<div class="card" style="padding:14px 18px;margin-bottom:16px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div>
      <label class="form-label">Status</label>
      <select name="status" class="form-control">
        <?php foreach(['all','pending','approved','distributed','rejected'] as $s): ?>
        <option value="<?=$s?>" <?=$statusF===$s?'selected':''?>><?=ucfirst($s)?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="<?=PX_ADMIN_URL?>/distributions.php" class="btn btn-secondary btn-sm">Reset</a>
  </form>
</div>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>#</th><th>User</th><th>Amount</th><th>Status</th><th>MT5</th><th>Created</th><th>Distributed</th><th></th></tr></thead>
    <tbody>
    <?php foreach($dists as $d): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$d->id?></td>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$d->user_id?>"><?=e($d->first_name.' '.$d->last_name)?></a></td>
      <td><strong><?=money((float)$d->profit_amount)?></strong></td>
      <td><?=badge($d->status)?></td>
      <td style="color:var(--fg3)"><?=e($d->mt5_login??'—')?></td>
      <td style="color:var(--fg3)"><?=ago($d->created_at)?></td>
      <td style="color:var(--fg3)"><?=$d->distributed_at?ago($d->distributed_at):'—'?></td>
      <td>
        <a href="?view=<?=$d->id?>" class="btn btn-secondary btn-sm">View</a>
        <?php if($d->status==='pending'): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Approve?')">
            <?=px_csrf_field()?><input type="hidden" name="action" value="approve">
            <input type="hidden" name="distribution_id" value="<?=$d->id?>">
            <button class="btn btn-success btn-sm"><i class="fa fa-check"></i></button>
          </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$dists):?><tr><td colspan="8" style="text-align:center;color:var(--fg3);padding:24px">None found.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>&status=<?=urlencode($statusF)?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<!-- Create Distribution Modal -->
<div id="createModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:999;align-items:center;justify-content:center;padding:20px">
  <div class="card" style="width:100%;max-width:480px;position:relative">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:16px">Create Distribution</h3>
    <form method="POST">
      <?=px_csrf_field()?><input type="hidden" name="action" value="create">
      <div class="form-group">
        <label class="form-label">User</label>
        <select name="user_id" class="form-control" required>
          <option value="">Select user…</option>
          <?php foreach($allUsers as $u): ?>
          <option value="<?=$u->id?>"><?=e($u->first_name.' '.$u->last_name)?> — <?=e($u->email)?></option>
          <?php endforeach;?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Profit Amount ($)</label>
        <input type="number" name="profit_amount" step="0.01" class="form-control" required>
      </div>
      <div class="form-group">
        <label class="form-label">MT5 Login (optional)</label>
        <input type="text" name="mt5_login" class="form-control" placeholder="e.g. 12345678">
      </div>
      <div class="form-group">
        <label class="form-label">Notes</label>
        <input type="text" name="notes" class="form-control">
      </div>
      <div style="display:flex;gap:10px">
        <button type="submit" class="btn btn-primary" style="flex:1"><i class="fa fa-plus"></i> Create</button>
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('createModal').style.display='none'">Cancel</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
