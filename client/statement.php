<?php
/**
 * Client Portal — Account Statement (P&L + Transaction History)
 * Shows deposits, withdrawals, balance ops with running balance and CSV export.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$dateFrom = trim($_GET['date_from'] ?? date('Y-m-01'));
$dateTo   = trim($_GET['date_to']   ?? date('Y-m-d'));
$type     = in_array($_GET['type']??'', ['all','deposits','withdrawals']) ? $_GET['type'] : 'all';
$mt5Login = (int)($_GET['login'] ?? 0);

// Client MT5 accounts
$accounts = getClientAccounts($client->id);
if ($client->mt5_login && !array_filter($accounts, fn($a)=>(int)$a->mt5_login===(int)$client->mt5_login)) {
    $leg = new stdClass(); $leg->mt5_login=$client->mt5_login; $leg->is_primary=1; $leg->label='Primary';
    array_unshift($accounts, $leg);
}
$loginFilter = $mt5Login ?: null;

// ── Fetch transactions ────────────────────────────────────────────────────────
$transactions = [];

if ($type === 'all' || $type === 'deposits') {
    $q = "SELECT id,'deposit' AS txn_type, amount, method, status, processed_at AS txn_date, mt5_login, reference AS ref
          FROM crm_deposits
          WHERE client_id=? AND status='approved' AND DATE(processed_at) BETWEEN ? AND ?";
    $p = [$client->id, $dateFrom, $dateTo];
    if ($loginFilter) { $q .= ' AND mt5_login=?'; $p[] = $loginFilter; }
    foreach (dbRows($q, $p) as $r) {
        $transactions[] = ['date'=>$r->txn_date,'type'=>'deposit','label'=>'Deposit via '.($r->method??'—'),
            'amount'=>(float)$r->amount,'direction'=>'IN','ref'=>$r->ref??'','login'=>$r->mt5_login,'id'=>$r->id];
    }
}

if ($type === 'all' || $type === 'withdrawals') {
    $q = "SELECT id,'withdrawal' AS txn_type, amount, method, status, processed_at AS txn_date, mt5_login
          FROM crm_withdrawals
          WHERE client_id=? AND status='approved' AND DATE(processed_at) BETWEEN ? AND ?";
    $p = [$client->id, $dateFrom, $dateTo];
    if ($loginFilter) { $q .= ' AND mt5_login=?'; $p[] = $loginFilter; }
    foreach (dbRows($q, $p) as $r) {
        $transactions[] = ['date'=>$r->txn_date,'type'=>'withdrawal','label'=>'Withdrawal via '.($r->method??'—'),
            'amount'=>(float)$r->amount,'direction'=>'OUT','ref'=>'','login'=>$r->mt5_login,'id'=>$r->id];
    }
}

if ($type === 'all') {
    try {
        $q = "SELECT op_type, amount, mt5_login, comment, created_at AS txn_date
              FROM crm_balance_ops WHERE client_id=? AND status='ok' AND DATE(created_at) BETWEEN ? AND ?";
        $p = [$client->id, $dateFrom, $dateTo];
        if ($loginFilter) { $q .= ' AND mt5_login=?'; $p[] = $loginFilter; }
        foreach (dbRows($q, $p) as $r) {
            $dir = in_array($r->op_type, ['withdraw','credit_remove']) ? 'OUT' : 'IN';
            $transactions[] = ['date'=>$r->txn_date,'type'=>'adjustment',
                'label'=>ucfirst(str_replace('_',' ',$r->op_type)).($r->comment?' — '.$r->comment:''),
                'amount'=>(float)$r->amount,'direction'=>$dir,'ref'=>'','login'=>$r->mt5_login,'id'=>0];
        }
    } catch(\Throwable $e){}
}

usort($transactions, fn($a,$b) => strcmp($b['date'], $a['date']));

$totalIn  = array_sum(array_map(fn($t)=>$t['direction']==='IN'?(float)$t['amount']:0, $transactions));
$totalOut = array_sum(array_map(fn($t)=>$t['direction']==='OUT'?(float)$t['amount']:0, $transactions));
$netFlow  = $totalIn - $totalOut;

// Compute running balance (oldest→newest), then display newest first
$runBalance = 0;
$reversed   = array_reverse($transactions);
foreach($reversed as &$t) {
    $runBalance += $t['direction']==='IN' ? $t['amount'] : -$t['amount'];
    $t['_bal'] = $runBalance;
}
unset($t);
$displayTxns = array_reverse($reversed);

// ── CSV export ────────────────────────────────────────────────────────────────
if (!empty($_GET['export'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="statement_'.date('Ymd').'.csv"');
    header('Cache-Control: no-cache');
    echo "Date,Type,Description,MT5 Account,Direction,Amount (USD),Running Balance\n";
    foreach ($displayTxns as $t) {
        echo implode(',', [
            '"'.date('Y-m-d H:i', strtotime($t['date'])).'"',
            '"'.ucfirst($t['type']).'"',
            '"'.str_replace('"','""',$t['label']).'"',
            '"'.($t['login']??'').'"',
            '"'.$t['direction'].'"',
            '"'.number_format($t['amount'],2).'"',
            '"'.number_format($t['_bal'],2).'"',
        ])."\n";
    }
    exit;
}

$brand    = defined('CRM_BRAND') ? CRM_BRAND : 'Platform';
$pageTitle = 'Account Statement'; $pageSection = 'statement';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-file-invoice-dollar"></i>Account Statement</h1>
    <div style="font-size:13px;color:var(--fg2)">Transaction history — deposits, withdrawals &amp; adjustments</div>
  </div>
  <div style="display:flex;gap:8px">
    <a href="?date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&type=<?= urlencode($type) ?>&login=<?= (int)$loginFilter ?>&export=1"
       class="btn btn-outline"><i class="fa-solid fa-download"></i> CSV</a>
    <button onclick="window.print()" class="btn btn-outline"><i class="fa-solid fa-print"></i> Print</button>
  </div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:16px">
<form method="get" style="padding:12px 16px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
  <div class="form-group" style="margin:0"><label class="form-label" style="font-size:11.5px">From</label>
    <input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="form-group" style="margin:0"><label class="form-label" style="font-size:11.5px">To</label>
    <input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <div class="form-group" style="margin:0"><label class="form-label" style="font-size:11.5px">Type</label>
    <select name="type" class="form-control">
      <option value="all" <?= $type==='all'?'selected':'' ?>>All</option>
      <option value="deposits" <?= $type==='deposits'?'selected':'' ?>>Deposits</option>
      <option value="withdrawals" <?= $type==='withdrawals'?'selected':'' ?>>Withdrawals</option>
    </select></div>
  <?php if(count($accounts)>1): ?>
  <div class="form-group" style="margin:0"><label class="form-label" style="font-size:11.5px">Account</label>
    <select name="login" class="form-control">
      <option value="">All</option>
      <?php foreach($accounts as $a): ?>
      <option value="<?= (int)$a->mt5_login ?>" <?= $loginFilter===(int)$a->mt5_login?'selected':'' ?>>
        #<?= (int)$a->mt5_login ?><?= $a->is_primary?' ⭐':'' ?>
      </option>
      <?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <div style="display:flex;gap:6px;align-items:flex-end">
    <?php foreach([
      ['This Mo',  date('Y-m-01'), date('Y-m-d')],
      ['Last Mo',  date('Y-m-01',strtotime('-1 month')), date('Y-m-t',strtotime('-1 month'))],
      ['Q',        date('Y-m-d',strtotime('-3 months')), date('Y-m-d')],
      ['YTD',      date('Y-01-01'), date('Y-m-d')],
    ] as [$lbl,$fr,$to]): ?>
    <a href="?date_from=<?= $fr ?>&date_to=<?= $to ?>&type=<?= urlencode($type) ?>"
       class="btn btn-xs <?= $dateFrom===$fr&&$dateTo===$to?'btn-primary':'btn-outline' ?>"><?= $lbl ?></a>
    <?php endforeach; ?>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i></button>
  </div>
</form>
</div>

<!-- Summary -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card green"><div class="val"><?= money($totalIn) ?></div><div class="lbl">Total Deposits</div></div>
  <div class="stat-card red"><div class="val"><?= money($totalOut) ?></div><div class="lbl">Total Withdrawals</div></div>
  <div class="stat-card <?= $netFlow>=0?'green':'red' ?>">
    <div class="val"><?= ($netFlow>=0?'+':'').money($netFlow) ?></div><div class="lbl">Net</div>
  </div>
  <div class="stat-card blue"><div class="val"><?= count($transactions) ?></div><div class="lbl">Transactions</div></div>
</div>

<!-- Print header -->
<div id="print-hdr" style="display:none;margin-bottom:16px">
  <h2 style="margin:0;font-size:18px"><?= e($brand) ?> — Account Statement</h2>
  <p style="color:#666;font-size:12px;margin:4px 0">
    Client: <?= e($client->first_name.' '.$client->last_name) ?> (<?= e($client->email) ?>)<br>
    Period: <?= date('d M Y',strtotime($dateFrom)) ?> – <?= date('d M Y',strtotime($dateTo)) ?>
  </p>
</div>

<!-- Statement Table -->
<div class="card">
<?php if(!$displayTxns): ?>
<div class="empty"><i class="fa-solid fa-inbox"></i><p>No transactions found for this period.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:13px" id="stmt-table">
<thead><tr>
  <th>Date</th>
  <th>Description</th>
  <th>Account</th>
  <th style="text-align:right">Debit</th>
  <th style="text-align:right">Credit</th>
  <th style="text-align:right">Balance</th>
</tr></thead>
<tbody>
<?php foreach($displayTxns as $t):
  $typeColors = ['deposit'=>'#10b981','withdrawal'=>'#ef4444','adjustment'=>'#6c8cff'];
  $col = $typeColors[$t['type']] ?? 'var(--fg)';
?>
<tr>
  <td style="white-space:nowrap;font-size:12px;color:var(--fg2)"><?= date('d M Y H:i', strtotime($t['date'])) ?></td>
  <td>
    <div style="font-size:12.5px;font-weight:600"><?= e($t['label']) ?></div>
    <?php if($t['ref']): ?><div style="font-size:10.5px;color:var(--fg2)">Ref: <?= e($t['ref']) ?></div><?php endif; ?>
    <span style="font-size:10px;background:<?= $col ?>18;color:<?= $col ?>;border-radius:8px;padding:1px 6px"><?= ucfirst($t['type']) ?></span>
  </td>
  <td style="font-family:monospace;font-size:12px"><?= $t['login'] ? '#'.$t['login'] : '—' ?></td>
  <td style="text-align:right;color:#ef4444;font-weight:600">
    <?= $t['direction']==='OUT' ? money($t['amount']) : '—' ?>
  </td>
  <td style="text-align:right;color:#10b981;font-weight:600">
    <?= $t['direction']==='IN' ? money($t['amount']) : '—' ?>
  </td>
  <td style="text-align:right;font-weight:700;color:<?= $t['_bal']>=0?'var(--fg)':'#ef4444' ?>"><?= money($t['_bal']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
<tfoot>
<tr style="background:var(--inp);font-weight:700;font-size:13px">
  <td colspan="3" style="padding:10px 14px">TOTALS (<?= date('d M Y',strtotime($dateFrom)).' – '.date('d M Y',strtotime($dateTo)) ?>)</td>
  <td style="text-align:right;padding:10px 14px;color:#ef4444"><?= money($totalOut) ?></td>
  <td style="text-align:right;padding:10px 14px;color:#10b981"><?= money($totalIn) ?></td>
  <td style="text-align:right;padding:10px 14px;color:<?= $netFlow>=0?'#10b981':'#ef4444' ?>"><?= ($netFlow>=0?'+':'').money($netFlow) ?></td>
</tr>
</tfoot>
</table>
</div>
<?php endif; ?>
</div>

<style>
@media print {
  .sidebar,.topbar,.page-hdr .btn,.card-header .btn,.filter-bar,form,.stats-grid,#print-hdr+*+*>div:first-child { display:none !important; }
  #print-hdr { display:block !important; }
  body{background:#fff;color:#000;font-size:11px}
  .card{box-shadow:none;border:1px solid #ccc;border-radius:0}
  .data-table td,.data-table th{padding:5px 8px;font-size:11px}
}
</style>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
