<?php
/**
 * PrimeX Admin — Deposit Management
 * Approve/reject deposit requests. On approval: credit MT5 balance + update principal.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();

$msg = $err = '';

// ── Actions ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $action = $_POST['action'] ?? '';
    $depId  = (int)($_POST['deposit_id'] ?? 0);
    $dep    = pxRow("SELECT * FROM px_deposits WHERE id=?", [$depId]);

    if (!$dep) {
        $err = 'Deposit not found.';
    } elseif ($action === 'approve' && $dep->status === 'pending') {
        // 1. Credit MT5 account via API
        $mt5Res = mt5Post('/api/balance/deposit', [
            'login'   => (int)$dep->mt5_login,
            'amount'  => (float)$dep->amount,
            'comment' => 'PrimeX Deposit #'.$dep->id,
        ]);

        if (!empty($mt5Res['success'])) {
            // 2. Update deposit status
            pxAffect("UPDATE px_deposits SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?",
                [$admin->id, $depId]);

            // 3. Update account principal
            pxAffect("UPDATE px_mt5_accounts SET principal = principal + ? WHERE id=?",
                [(float)$dep->amount, $dep->account_id]);

            // 4. Update user total_principal
            pxAffect("UPDATE rank_user_profiles SET total_principal = total_principal + ? WHERE id=?",
                [(float)$dep->amount, $dep->user_id]);

            $msg = "Deposit #{$depId} approved. ".money((float)$dep->amount)." credited to MT5 {$dep->mt5_login}.";
            pxNotify($dep->user_id, 'Deposit Approved', "Your deposit of ".money((float)$dep->amount)." for MT5 {$dep->mt5_login} has been approved and credited.", 'success');
            pxAudit('deposit_approve', ['deposit_id'=>$depId, 'amount'=>$dep->amount, 'mt5_login'=>$dep->mt5_login], $admin->id, $dep->user_id);
        } else {
            $err = "MT5 balance deposit failed: ".($mt5Res['error'] ?? $mt5Res['message'] ?? 'Unknown error').". Deposit NOT approved.";
        }
    } elseif ($action === 'reject' && $dep->status === 'pending') {
        $reason = trim($_POST['reject_reason'] ?? 'Rejected by admin');
        pxAffect("UPDATE px_deposits SET status='rejected', notes=CONCAT(COALESCE(notes,''),' [Rejected: ',?,' ]'), approved_by=?, approved_at=NOW() WHERE id=?",
            [$reason, $admin->id, $depId]);
        $msg = "Deposit #{$depId} rejected.";
        pxNotify($dep->user_id, 'Deposit Rejected', "Your deposit of ".money((float)$dep->amount)." was rejected. Reason: $reason", 'warning');
        pxAudit('deposit_reject', ['deposit_id'=>$depId, 'reason'=>$reason], $admin->id, $dep->user_id);
    }
}

// Filters
$statusFilter = $_GET['status'] ?? 'pending';
$where = "WHERE 1=1";
$params = [];
if ($statusFilter && $statusFilter !== 'all') {
    $where .= " AND d.status=?";
    $params[] = $statusFilter;
}
$search = trim($_GET['search'] ?? '');
if ($search) {
    $where .= " AND (d.mt5_login LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $params = array_merge($params, ["%$search%","%$search%","%$search%","%$search%"]);
}

$page    = max(1,(int)($_GET['page']??1));
$perPage = 30;
$offset  = ($page-1)*$perPage;
$total   = (int)pxVal("SELECT COUNT(*) FROM px_deposits d JOIN rank_user_profiles u ON u.id=d.user_id $where", $params);
$deps    = pxRows(
    "SELECT d.*, u.first_name, u.last_name, u.email, a.label AS acct_label, a.mode
     FROM px_deposits d
     JOIN rank_user_profiles u ON u.id=d.user_id
     LEFT JOIN px_mt5_accounts a ON a.id=d.account_id
     $where
     ORDER BY FIELD(d.status,'pending','approved','rejected'), d.created_at DESC
     LIMIT $perPage OFFSET $offset",
    $params
);
$pages = max(1,(int)ceil($total/$perPage));

// Stats
$pendingCount = (int)pxVal("SELECT COUNT(*) FROM px_deposits WHERE status='pending'");
$pendingAmount = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM px_deposits WHERE status='pending'");
$approvedTotal = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM px_deposits WHERE status='approved'");

$pageTitle   = 'Deposit Management';
$pageSection = 'deposits';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-plus-circle" style="color:var(--acc);margin-right:8px"></i>Deposit Management</h1>
    <p>Approve or reject user deposit requests</p>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Stats -->
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card">
    <div class="label">Pending Deposits</div>
    <div class="value" style="color:#fbbf24"><?=$pendingCount?></div>
    <div class="sub"><?=money($pendingAmount)?> total</div>
  </div>
  <div class="stat-card">
    <div class="label">Total Approved</div>
    <div class="value"><?=money($approvedTotal)?></div>
  </div>
  <div class="stat-card">
    <div class="label">Showing</div>
    <div class="value"><?=$total?></div>
    <div class="sub"><?=e($statusFilter)?> deposits</div>
  </div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:16px;padding:14px 18px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div class="form-group" style="margin-bottom:0;min-width:120px">
      <label class="form-label">Status</label>
      <select name="status" class="form-control">
        <?php foreach(['pending','approved','rejected','all'] as $s): ?>
        <option value="<?=$s?>" <?=$statusFilter===$s?'selected':''?>><?=ucfirst($s)?></option>
        <?php endforeach;?>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0;flex:1;min-width:160px">
      <label class="form-label">Search</label>
      <input type="text" name="search" class="form-control" value="<?=e($search)?>" placeholder="Login, name, email…">
    </div>
    <button class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
  </form>
</div>

<!-- Table -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Deposits (<?=$total?>)</h3></div>
  <table>
    <thead>
      <tr><th>#</th><th>User</th><th>MT5</th><th>Mode</th><th>Amount</th><th>Method</th><th>Status</th><th>Date</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach($deps as $d): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$d->id?></td>
      <td>
        <strong><?=e($d->first_name.' '.$d->last_name)?></strong>
        <br><small style="color:var(--fg3)"><?=e($d->email)?></small>
      </td>
      <td><strong><?=e($d->mt5_login)?></strong><br><small style="color:var(--fg3)"><?=e($d->acct_label)?></small></td>
      <td><?php if($d->mode):?><span class="badge <?=$d->mode==='compounding'?'badge-info':'badge-primary'?>"><?=ucfirst($d->mode)?></span><?php endif;?></td>
      <td><strong style="color:var(--green)"><?=money((float)$d->amount)?></strong></td>
      <td style="color:var(--fg2)"><?=e($d->method)?></td>
      <td><?=badge($d->status)?></td>
      <td style="color:var(--fg3)"><?=ago($d->created_at)?></td>
      <td>
        <?php if($d->status === 'pending'): ?>
        <div style="display:flex;gap:4px;flex-wrap:wrap">
          <form method="POST" style="display:inline" onsubmit="return confirm('Approve this deposit? MT5 balance will be credited.')">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="approve">
            <input type="hidden" name="deposit_id" value="<?=$d->id?>">
            <button class="btn btn-sm btn-success"><i class="fa fa-check"></i> Approve</button>
          </form>
          <form method="POST" style="display:inline" onsubmit="return confirm('Reject this deposit?')">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="deposit_id" value="<?=$d->id?>">
            <input type="hidden" name="reject_reason" value="Rejected by admin">
            <button class="btn btn-sm btn-danger"><i class="fa fa-times"></i> Reject</button>
          </form>
        </div>
        <?php else: ?>
        <span style="color:var(--fg3);font-size:12px"><?=$d->approved_at ? ago($d->approved_at) : '—'?></span>
        <?php endif;?>
      </td>
    </tr>
    <?php endforeach;?>
    <?php if(!$deps):?><tr><td colspan="9" style="text-align:center;color:var(--fg3);padding:24px">No deposits found.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1):?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?status=<?=e($statusFilter)?>&search=<?=urlencode($search)?>&page=<?=$i?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>

<?php include __DIR__.'/_layout_end.php'; ?>
