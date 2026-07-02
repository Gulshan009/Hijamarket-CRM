<?php
/**
 * Admin — IB Commission Withdrawal Requests
 * View, approve, and reject withdrawal requests submitted by IBs.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    $wid = (int)($_POST['wid'] ?? 0);

    if ($act === 'approve' && $wid) {
        $w = dbRow("SELECT * FROM crm_ib_withdrawals WHERE id=?", [$wid]);
        if ($w && $w->status === 'pending') {
            dbAffect("UPDATE crm_ib_withdrawals SET status='approved', processed_at=NOW(), processed_by=? WHERE id=?",
                [$admin->id, $wid]);
            // If wallet system active: the hold was already deducted on request; nothing more to debit
            // Mark associated pending commissions paid (FIFO)
            $remaining = (float)$w->amount;
            $comms = dbRows("SELECT id, amount FROM crm_ib_commissions WHERE ib_id=? AND status='pending' ORDER BY created_at ASC", [$w->ib_id]);
            foreach ($comms as $c) {
                if ($remaining <= 0) break;
                if ((float)$c->amount <= $remaining) {
                    dbAffect("UPDATE crm_ib_commissions SET status='paid' WHERE id=?", [$c->id]);
                    $remaining -= (float)$c->amount;
                } else { break; }
            }
            $ib = dbRow("SELECT * FROM crm_ibs WHERE id=?", [$w->ib_id]);
            notify('ib', (int)$w->ib_id, 'Withdrawal Approved', 'Your withdrawal of '.money($w->amount).' has been approved.');
            audit($admin->id, $admin->name, 'ib_withdrawal_approve', 'ib_withdrawal', $wid,
                "Approved IB #{$w->ib_id} withdrawal of ".money($w->amount));
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'ib_withdrawal.approve','entity_type'=>'ib_withdrawal','entity_id'=>$wid,
                'after_state'=>['amount'=>(float)$w->amount,'ib_id'=>(int)$w->ib_id,'status'=>'approved'],
            ]);
            $msg = "Withdrawal #{$wid} approved."; $msgType = 'success';
        }

    } elseif ($act === 'reject' && $wid) {
        $w = dbRow("SELECT * FROM crm_ib_withdrawals WHERE id=?", [$wid]);
        if ($w && $w->status === 'pending') {
            $reason = trim($_POST['reason'] ?? '');
            dbAffect("UPDATE crm_ib_withdrawals SET status='rejected', notes=CONCAT(IFNULL(notes,''), ?) WHERE id=?",
                [$reason ? "\nRejection reason: $reason" : '', $wid]);
            // Refund wallet hold if wallet system active
            try {
                $haswallet = dbVal("SELECT 1 FROM crm_ib_wallets WHERE ib_id=?", [$w->ib_id]);
                if ($haswallet) {
                    dbAffect("UPDATE crm_ib_wallets SET wallet_balance=wallet_balance+? WHERE ib_id=?",
                        [(float)$w->amount, $w->ib_id]);
                    $wAfter = dbRow("SELECT comm_balance, wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$w->ib_id]);
                    dbExec("INSERT INTO crm_ib_wallet_txns (ib_id,txn_type,amount,balance_after_comm,balance_after_wallet,note,performed_by) VALUES (?,'manual_credit',?,?,?,?,?)",
                        [$w->ib_id, (float)$w->amount, (float)($wAfter->comm_balance??0), (float)($wAfter->wallet_balance??0),
                         "Rejected withdrawal #{$wid} — funds returned", $admin->id]);
                }
            } catch(\Throwable $e){}
            notify('ib', (int)$w->ib_id, 'Withdrawal Rejected',
                'Your withdrawal of '.money($w->amount).' was rejected.'.($reason ? " Reason: $reason" : ''));
            audit($admin->id, $admin->name, 'ib_withdrawal_reject', 'ib_withdrawal', $wid,
                "Rejected IB #{$w->ib_id} withdrawal of ".money($w->amount));
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'ib_withdrawal.reject','entity_type'=>'ib_withdrawal','entity_id'=>$wid,
                'after_state'=>['amount'=>(float)$w->amount,'ib_id'=>(int)$w->ib_id,'status'=>'rejected','reason'=>$reason],
                'reversible'=>false,
            ]);
            $msg = "Withdrawal #{$wid} rejected."; $msgType = 'warning';
        }

    } elseif ($act === 'bulk_approve') {
        $ids = array_map('intval', (array)($_POST['sel'] ?? []));
        $approved = 0;
        foreach ($ids as $id) {
            $w = dbRow("SELECT * FROM crm_ib_withdrawals WHERE id=? AND status='pending'", [$id]);
            if (!$w) continue;
            dbAffect("UPDATE crm_ib_withdrawals SET status='approved', processed_at=NOW(), processed_by=? WHERE id=?", [$admin->id, $id]);
            notify('ib', (int)$w->ib_id, 'Withdrawal Approved', 'Your withdrawal of '.money($w->amount).' has been approved.');
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'ib_withdrawal.approve','entity_type'=>'ib_withdrawal','entity_id'=>$id,
                'after_state'=>['amount'=>(float)$w->amount,'ib_id'=>(int)$w->ib_id,'status'=>'approved'],
            ]);
            $approved++;
        }
        $msg = "$approved withdrawal(s) approved."; $msgType = 'success';
    }
}

// ── Filters ──────────────────────────────────────────────────────────────────
$filterStatus = $_GET['status'] ?? 'pending';
$search       = trim($_GET['q'] ?? '');
$dateFrom     = trim($_GET['date_from'] ?? '');
$dateTo       = trim($_GET['date_to'] ?? '');
$page         = max(1, (int)($_GET['pg'] ?? 1));
$perPage      = 25;

$where = ['1=1']; $params = [];
if ($filterStatus && $filterStatus !== 'all') { $where[] = 'w.status=?'; $params[] = $filterStatus; }
if ($search) {
    $where[] = "(ib.name LIKE ? OR ib.email LIKE ? OR w.method LIKE ? OR w.account_number LIKE ?)";
    $s = "%$search%"; $params = array_merge($params, [$s,$s,$s,$s]);
}
if ($dateFrom) { $where[] = "w.created_at >= ?"; $params[] = $dateFrom.' 00:00:00'; }
if ($dateTo)   { $where[] = "w.created_at <= ?"; $params[] = $dateTo.' 23:59:59'; }

$whereStr = implode(' AND ', $where);
$total = (int)dbVal("SELECT COUNT(*) FROM crm_ib_withdrawals w JOIN crm_ibs ib ON ib.id=w.ib_id WHERE $whereStr", $params);
$rows  = dbRows(
    "SELECT w.*, ib.name AS ib_name, ib.email AS ib_email, ib.id AS ib_id_val
     FROM crm_ib_withdrawals w
     JOIN crm_ibs ib ON ib.id = w.ib_id
     WHERE $whereStr ORDER BY w.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),
    $params
);
$pages = max(1, ceil($total / $perPage));

// Summary counts
$counts = [];
foreach (['pending','approved','rejected'] as $s) {
    $counts[$s] = (int)dbVal("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE status=?", [$s]);
}
$pendingTotal = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_withdrawals WHERE status='pending'");

$pageTitle = 'IB Withdrawals'; $pageSection = 'ib_withdrawals';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-money-bill-transfer"></i>IB Withdrawal Requests</h1>
    <div style="font-size:13px;color:var(--fg2)">Review and process IB commission withdrawal requests</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px">
  <div class="stat-card orange"><div class="val"><?= $counts['pending'] ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card orange"><div class="val"><?= money($pendingTotal) ?></div><div class="lbl">Pending Value</div></div>
  <div class="stat-card green"><div class="val"><?= $counts['approved'] ?></div><div class="lbl">Approved</div></div>
  <div class="stat-card red"><div class="val"><?= $counts['rejected'] ?></div><div class="lbl">Rejected</div></div>
</div>

<!-- Status tabs -->
<div style="display:flex;gap:8px;margin-bottom:14px">
  <?php foreach(['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','all'=>'All'] as $sv=>$sl): ?>
  <a href="?status=<?= $sv ?>&q=<?= urlencode($search) ?>"
     class="btn <?= $filterStatus===$sv?'btn-primary':'btn-outline' ?>" style="font-size:13px">
    <?= $sl ?>
    <?php if($sv!=='all'&&isset($counts[$sv])): ?><span style="background:rgba(255,255,255,.2);border-radius:10px;padding:1px 7px;font-size:11px;margin-left:4px"><?= $counts[$sv] ?></span><?php endif; ?>
  </a>
  <?php endforeach; ?>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:10px">
<form method="get">
  <input type="hidden" name="status" value="<?= e($filterStatus) ?>">
  <div class="filter-g"><label>Search</label><input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="IB name, email, method…"></div>
  <div class="filter-g"><label>From</label><input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="filter-g"><label>To</label><input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="?status=<?= e($filterStatus) ?>" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Clear</a>
  </div></div>
</form>
</div>

<!-- Table -->
<form method="post" id="bulk-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="bulk_approve">
<div class="card">
<?php if(!$rows): ?>
<div class="empty"><i class="fa-solid fa-inbox"></i><p>No <?= $filterStatus !== 'all' ? $filterStatus : '' ?> withdrawal requests.</p></div>
<?php else: ?>

<?php if($filterStatus === 'pending' && count($rows) > 1): ?>
<div style="padding:10px 16px;border-bottom:1px solid var(--bor);display:flex;align-items:center;gap:10px">
  <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer">
    <input type="checkbox" id="sel-all" onchange="document.querySelectorAll('input[name=\'sel[]\']').forEach(c=>c.checked=this.checked)">
    Select All
  </label>
  <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('Approve all selected?')"><i class="fa-solid fa-check"></i> Bulk Approve</button>
</div>
<?php endif; ?>

<div class="table-wrap">
<table class="data-table" style="font-size:13px">
<thead><tr>
  <?php if($filterStatus==='pending'): ?><th style="width:30px"></th><?php endif; ?>
  <th>#</th>
  <th>IB</th>
  <th>Amount</th>
  <th>Method</th>
  <th>Details</th>
  <th>Submitted</th>
  <th>Status</th>
  <th>Actions</th>
</tr></thead>
<tbody>
<?php foreach($rows as $r): ?>
<tr>
  <?php if($filterStatus==='pending'): ?>
  <td><input type="checkbox" name="sel[]" value="<?= $r->id ?>"></td>
  <?php endif; ?>
  <td style="color:var(--fg2);font-size:12px">#<?= $r->id ?></td>
  <td>
    <div style="font-weight:600"><?= e($r->ib_name) ?></div>
    <div style="font-size:11px;color:var(--fg2)"><?= e($r->ib_email) ?></div>
    <a href="ib_view.php?id=<?= (int)$r->ib_id_val ?>" style="font-size:11px;color:var(--acc)">View IB</a>
  </td>
  <td style="font-weight:800;color:var(--ora);font-size:15px"><?= money($r->amount) ?></td>
  <td style="font-size:12px"><?= e($r->method ?? '—') ?></td>
  <td style="font-size:11px;color:var(--fg2);max-width:180px">
    <?php if($r->bank_name): ?><div><?= e($r->bank_name) ?></div><?php endif; ?>
    <?php if($r->account_number): ?><div style="font-family:monospace;word-break:break-all"><?= e($r->account_number) ?></div><?php endif; ?>
    <?php if($r->account_name): ?><div><?= e($r->account_name) ?></div><?php endif; ?>
    <?php if($r->notes): ?><div style="color:var(--fg2);font-style:italic;margin-top:2px"><?= e(substr($r->notes,0,80)) ?></div><?php endif; ?>
  </td>
  <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
  <td><?= badge($r->status) ?></td>
  <td>
    <?php if($r->status === 'pending'): ?>
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <form method="post" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="wid" value="<?= $r->id ?>">
        <button type="submit" class="btn btn-xs btn-success" onclick="return confirm('Approve this withdrawal of <?= money($r->amount) ?>?')">
          <i class="fa-solid fa-check"></i> Approve
        </button>
      </form>
      <button type="button" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"
              onclick="openReject(<?= $r->id ?>, '<?= e(addslashes($r->ib_name)) ?>', '<?= e(money($r->amount)) ?>')">
        <i class="fa-solid fa-xmark"></i> Reject
      </button>
    </div>
    <?php else: ?>
    <span style="font-size:11px;color:var(--fg2)">—</span>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<?php if($pages > 1): ?>
<div class="pg">
  <div class="pg-info">Page <?= $page ?> of <?= $pages ?> (<?= number_format($total) ?> total)</div>
  <div class="pg-btns">
    <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?status=<?= e($filterStatus) ?>&q=<?= urlencode($search) ?>&pg=<?= $i ?>" class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
</div>
</form>

<!-- Reject Modal -->
<div id="reject-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9000;align-items:center;justify-content:center">
  <div style="background:var(--card);border-radius:14px;padding:24px;width:100%;max-width:440px;box-shadow:0 20px 60px rgba(0,0,0,.5)">
    <h3 style="margin:0 0 6px;font-size:16px"><i class="fa-solid fa-circle-xmark" style="color:#ef4444"></i> Reject Withdrawal</h3>
    <div id="reject-info" style="font-size:13px;color:var(--fg2);margin-bottom:14px"></div>
    <form method="post" id="reject-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reject">
      <input type="hidden" name="wid" id="reject-wid">
      <div class="form-group">
        <label class="form-label">Rejection Reason <span style="color:var(--fg2);font-size:12px">(optional)</span></label>
        <textarea name="reason" class="form-control" rows="3" placeholder="e.g. Incorrect bank details, please resubmit…"></textarea>
      </div>
      <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:8px">
        <button type="button" onclick="closeReject()" class="btn btn-outline">Cancel</button>
        <button type="submit" class="btn btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-xmark"></i> Reject</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openReject(id, name, amount) {
  document.getElementById('reject-wid').value = id;
  document.getElementById('reject-info').textContent = name + ' — ' + amount;
  var m = document.getElementById('reject-modal');
  m.style.display = 'flex';
  setTimeout(()=>m.querySelector('textarea').focus(), 50);
}
function closeReject() {
  document.getElementById('reject-modal').style.display = 'none';
}
document.getElementById('reject-modal').addEventListener('click', function(e) {
  if (e.target === this) closeReject();
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
