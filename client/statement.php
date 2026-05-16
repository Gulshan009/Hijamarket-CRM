<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$dateFrom = $_GET['date_from']??date('Y-m-01');
$dateTo   = $_GET['date_to']??date('Y-m-d');

// Build unified transaction list
$deposits = dbRows(
    "SELECT 'deposit' AS txn_type, id, mt5_login, amount, method, status, created_at, processed_at, admin_notes, notes FROM crm_deposits
     WHERE client_id=? AND DATE(created_at)>=? AND DATE(created_at)<=?
     ORDER BY created_at DESC",
    [$client->id,$dateFrom,$dateTo]
);
$withdrawals = dbRows(
    "SELECT 'withdrawal' AS txn_type, id, mt5_login, amount, method, status, created_at, processed_at, admin_notes, notes FROM crm_withdrawals
     WHERE client_id=? AND DATE(created_at)>=? AND DATE(created_at)<=?
     ORDER BY created_at DESC",
    [$client->id,$dateFrom,$dateTo]
);
$balanceOps = dbRows(
    "SELECT 'balance_op' AS txn_type, id, mt5_login, amount, op_type AS method, status, created_at, created_at AS processed_at, comment AS admin_notes, comment AS notes FROM crm_balance_ops
     WHERE client_id=? AND DATE(created_at)>=? AND DATE(created_at)<=?
     ORDER BY created_at DESC",
    [$client->id,$dateFrom,$dateTo]
);

// Merge and sort all by created_at desc
$all = array_merge($deposits,$withdrawals,$balanceOps);
usort($all, fn($a,$b)=>strtotime($b->created_at)-strtotime($a->created_at));

// Totals for summary
$totalDep = array_sum(array_map(fn($r)=>$r->txn_type==='deposit'&&$r->status==='approved'?(float)$r->amount:0,$all));
$totalWit = array_sum(array_map(fn($r)=>$r->txn_type==='withdrawal'&&$r->status==='approved'?(float)$r->amount:0,$all));
$pendingDep = array_sum(array_map(fn($r)=>$r->txn_type==='deposit'&&$r->status==='pending'?(float)$r->amount:0,$all));
$restoredDep = 0; $restoredWit = 0; $restoredDepAmt = 0; $restoredWitAmt = 0;
foreach($all as $_r) {
    if(str_starts_with($_r->notes ?? '', 'Restored from MT5') || str_starts_with($_r->notes ?? '', 'Restored:') || in_array($_r->method ?? '', ['deposit_restore','withdrawal_restore'])) {
        if($_r->txn_type==='deposit' || $_r->method==='deposit_restore') { $restoredDep++; $restoredDepAmt += (float)$_r->amount; }
        if($_r->txn_type==='withdrawal' || $_r->method==='withdrawal_restore') { $restoredWit++; $restoredWitAmt += (float)$_r->amount; }
    }
}

// CSV export
if (isset($_GET['export'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="statement_'.$dateFrom.'_'.$dateTo.'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out,['Date','Type','MT5 Account','Method','Amount','Status','Notes']);
    foreach($all as $r) {
        fputcsv($out,[
            date('Y-m-d H:i',strtotime($r->created_at)),
            ucfirst($r->txn_type),
            $r->mt5_login??'',
            $r->method??'-',
            '$'.number_format($r->amount,2),
            ucfirst($r->status),
            $r->admin_notes??''
        ]);
    }
    fclose($out); exit;
}

$pageTitle='Account Statement'; $pageSection='statement';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-file-invoice-dollar"></i>Account Statement</h1>
    <div class="breadcrumb">All your financial activity</div></div>
  <a href="?<?= http_build_query(array_merge($_GET,['export'=>1])) ?>" class="btn btn-outline"><i class="fa-solid fa-download"></i> Export CSV</a>
</div>

<!-- Date filter -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="GET" class="flex-row" style="flex-wrap:wrap">
    <div><label class="form-label">From</label>
      <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control" style="width:145px"></div>
    <div><label class="form-label">To</label>
      <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control" style="width:145px"></div>
    <button class="btn btn-primary" type="submit" style="align-self:flex-end"><i class="fa-solid fa-search"></i> Filter</button>
    <a href="statement.php" class="btn btn-outline" style="align-self:flex-end">Reset</a>
  </form>
</div>

<!-- Summary cards -->
<div class="stats-grid">
  <div class="stat-card green"><div class="val"><?= money($totalDep) ?></div><div class="lbl">Approved Deposits</div></div>
  <div class="stat-card red"><div class="val"><?= money($totalWit) ?></div><div class="lbl">Approved Withdrawals</div></div>
  <div class="stat-card"><div class="val"><?= money($totalDep-$totalWit) ?></div><div class="lbl">Net Flow</div></div>
  <div class="stat-card orange"><div class="val"><?= money($pendingDep) ?></div><div class="lbl">Pending Deposits</div></div>
  <?php if($restoredDep || $restoredWit): ?>
  <div class="stat-card" style="border-left:3px solid var(--ora)"><div class="val"><?= $restoredDep + $restoredWit ?></div><div class="lbl">MT5 Restored</div><div class="sub"><?= $restoredDep ?> dep (<?= money($restoredDepAmt) ?>) · <?= $restoredWit ?> wd (<?= money($restoredWitAmt) ?>)</div></div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-header">
    <h2>Transactions (<?= count($all) ?>)</h2>
    <a href="?<?= http_build_query(array_merge($_GET,['export'=>1])) ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-file-csv"></i> CSV</a>
  </div>
  <?php if(!$all): ?>
    <div class="empty"><i class="fa-solid fa-file-invoice-dollar"></i><p>No transactions in this period.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr><th>Date</th><th>Type</th><th>MT5</th><th>Method/Operation</th><th>Amount</th><th>Status</th><th>Notes</th></tr></thead>
    <tbody>
    <?php foreach($all as $r):
        $isCredit = ($r->txn_type==='deposit') || ($r->txn_type==='balance_op' && in_array($r->method??'',['deposit','credit','bonus','correction']));
        $isDebit  = ($r->txn_type==='withdrawal');
    ?>
    <tr>
      <td class="tbl-sub" style="white-space:nowrap"><?= date('Y-m-d H:i',strtotime($r->created_at)) ?></td>
      <td>
        <?php if($r->txn_type==='deposit'): ?><span class="badge badge-green">Deposit</span>
        <?php elseif($r->txn_type==='withdrawal'): ?><span class="badge badge-red">Withdrawal</span>
        <?php else: ?><span class="badge badge-info">Balance Op</span>
        <?php endif; ?>
        <?php if(str_starts_with($r->notes ?? '', 'Restored from MT5') || str_starts_with($r->notes ?? '', 'Restored:') || in_array($r->method ?? '', ['deposit_restore','withdrawal_restore'])): ?>
          <span class="badge badge-orange" style="font-size:9px"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored</span>
        <?php endif; ?>
      </td>
      <td style="font-size:12px"><code><?= $r->mt5_login ?? '—' ?></code></td>
      <td class="tbl-sub"><?= e($r->method??'-') ?></td>
      <td class="<?= $isDebit?'text-red':($r->status==='approved'?'text-green':'') ?> fw-600">
        <?= $isDebit?'-':'+' ?><?= money($r->amount) ?>
      </td>
      <td><?= badge($r->status) ?></td>
      <td class="tbl-sub"><?= e($r->admin_notes?:'-') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
