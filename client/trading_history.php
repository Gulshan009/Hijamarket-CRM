<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$clientAccounts = getClientAccounts($client->id);

if (empty($clientAccounts)) {
    $pageTitle='Trading History'; $pageSection='trading';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-chart-line"></i>Trading History</h1></div></div>
    <div class="alert alert-info">No MT5 trading account linked to your profile. <a href="trading_accounts.php" style="color:#fff;text-decoration:underline">Open one now</a></div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

// Determine which account to show
$selectedLogin = (int)($_GET['mt5'] ?? 0);
if (!$selectedLogin || !array_filter($clientAccounts, fn($a) => (int)$a->mt5_login === $selectedLogin)) {
    $selectedLogin = (int)$clientAccounts[0]->mt5_login; // default to primary
}

$days    = max(1,min(365,(int)($_GET['days']??30)));
$dateFrom= $_GET['date_from']??'';
$dateTo  = $_GET['date_to']??'';

// Fetch deals
if ($dateFrom && $dateTo) {
    $data = apiGet("/api/deal/{$selectedLogin}/range?from=".urlencode($dateFrom)."&to=".urlencode($dateTo));
} else {
    $data = apiGet("/api/deal/{$selectedLogin}?days=$days");
}
$deals = $data['deals'] ?? [];

// Summary from endpoint
$summary = apiGet("/api/deal/{$selectedLogin}/summary?days=$days");

$pageTitle='Trading History'; $pageSection='trading';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-line"></i>Trading History</h1>
    <div class="breadcrumb">MT5 Login: <strong><?= $selectedLogin ?></strong></div></div>
</div>

<!-- Filter bar -->
<div class="card" style="margin-bottom:14px">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <?php if(count($clientAccounts)>1): ?>
    <div>
      <label style="font-size:12px;color:var(--muted)">Account</label>
      <select name="mt5" class="form-control" style="width:170px" onchange="this.form.submit()">
        <?php foreach($clientAccounts as $_a): ?>
        <option value="<?= $_a->mt5_login ?>" <?= (int)$_a->mt5_login===$selectedLogin?'selected':'' ?>>
          #<?= $_a->mt5_login ?><?= $_a->label?' - '.e($_a->label):'' ?><?= $_a->is_primary?' ⭐':'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php else: ?>
    <input type="hidden" name="mt5" value="<?= $selectedLogin ?>">
    <?php endif; ?>
    <div>
      <label style="font-size:12px;color:var(--muted)">Quick range</label>
      <select name="days" class="form-control" style="width:130px" onchange="this.form.submit()">
        <?php foreach([7=>'Last 7 days',14=>'Last 14 days',30=>'Last 30 days',60=>'Last 60 days',90=>'Last 90 days',180=>'6 months',365=>'1 year'] as $d=>$l): ?>
        <option value="<?= $d ?>" <?= !$dateFrom&&$days==$d?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label style="font-size:12px;color:var(--muted)">From</label>
      <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control" style="width:140px">
    </div>
    <div>
      <label style="font-size:12px;color:var(--muted)">To</label>
      <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control" style="width:140px">
    </div>
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-search"></i> Filter</button>
    <a href="trading_history.php<?= count($clientAccounts)>1?'?mt5='.$selectedLogin:'' ?>" class="btn btn-outline">Reset</a>
  </form>
</div>

<!-- Performance Summary -->
<?php if(isset($summary['totalTrades'])): ?>
<div class="stats-grid">
  <div class="stat-card"><div class="val"><?= $summary['totalTrades'] ?></div><div class="lbl">Total Trades</div></div>
  <div class="stat-card green"><div class="val"><?= $summary['profitableTrades']??0 ?></div><div class="lbl">Winning</div></div>
  <div class="stat-card red"><div class="val"><?= $summary['losingTrades']??0 ?></div><div class="lbl">Losing</div></div>
  <div class="stat-card <?= ($summary['netProfit']??0)>=0?'green':'red' ?>"><div class="val"><?= ($summary['netProfit']??0)>=0?'+':'' ?><?= number_format($summary['netProfit']??0,2) ?></div><div class="lbl">Net P&L</div></div>
  <div class="stat-card"><div class="val"><?= $summary['winRatePercent']??0 ?>%</div><div class="lbl">Win Rate</div></div>
  <div class="stat-card"><div class="val"><?= number_format($summary['totalCommission']??0,2) ?></div><div class="lbl">Commission</div></div>
</div>
<?php endif; ?>

<!-- Deals Table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i>Closed Deals (<?= count($deals) ?>)</h2>
  </div>
  <?php if(!$deals): ?>
    <div class="empty"><i class="fa-solid fa-chart-line"></i><p>No closed deals in selected period.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead>
      <tr>
        <th>Deal #</th><th>Time</th><th>Symbol</th><th>Type</th><th>Volume</th>
        <th>Price</th><th>Profit</th><th>Commission</th><th>Swap</th><th>Comment</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($deals as $d):
        $profit   = (float)($d['Profit']??$d['profit']??0);
        $comm     = (float)($d['Commission']??$d['commission']??0);
        $swap     = (float)($d['Swap']??$d['swap']??0);
        $symbol   = $d['Symbol']??$d['symbol']??'';
        $volume   = $d['Volume']??$d['volume']??0;
        $price    = $d['Price']??$d['price']??0;
        $action   = $d['Action']??$d['action']??0;
        $dealId   = $d['Deal']??$d['deal']??$d['Id']??'-';
        $ts       = $d['Time']??$d['time']??0;
        if ($ts && !is_int($ts)) $ts = (int)strtotime((string)$ts);
        $comment  = $d['Comment']??$d['comment']??'';
        $types    = [0=>'Buy',1=>'Sell',2=>'Balance',3=>'Credit',4=>'Charge',5=>'Correction',6=>'Bonus',7=>'Commission'];
        $typeLabel= $types[$action]??'Unknown';
    ?>
    <tr>
      <td style="font-family:monospace;font-size:12px"><?= $dealId ?></td>
      <td style="font-size:11px;color:var(--muted)"><?= $ts ? date('Y-m-d H:i',$ts) : '-' ?></td>
      <td><strong><?= e($symbol) ?></strong></td>
      <td><span class="badge <?= strtolower($typeLabel)==='buy'?'badge-green':'badge-red' ?>"><?= $typeLabel ?></span></td>
      <td style="font-family:monospace"><?= $volume ?></td>
      <td style="font-family:monospace"><?= $price ?></td>
      <td class="<?= $profit>=0?'text-green':'text-red' ?>" style="font-weight:600">
        <?= $profit>=0?'+':'' ?><?= number_format($profit,2) ?>
      </td>
      <td style="font-size:12px;color:var(--muted)"><?= number_format($comm,2) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= number_format($swap,2) ?></td>
      <td style="font-size:11px;color:var(--muted)"><?= e(substr($comment,0,30)) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
