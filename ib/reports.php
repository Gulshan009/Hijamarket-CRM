<?php
/**
 * IB Portal — Reports & Commission Analytics
 * EC Markets-style: date range, generate report, direct vs all clients,
 * asset-class breakdown, per-client table, UTC+3 commission timezone.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── Date range ────────────────────────────────────────────────────────────────
$preset   = $_GET['preset'] ?? 'this_month';
$fromDate = trim($_GET['from'] ?? '');
$toDate   = trim($_GET['to']   ?? '');
$scope    = ($_GET['scope'] ?? 'all') === 'direct' ? 'direct' : 'all';

if (!$fromDate || !$toDate) {
    [$fromDate, $toDate] = match($preset) {
        'last_week'  => [date('Y-m-d',strtotime('last monday -7 days')), date('Y-m-d',strtotime('last sunday'))],
        'last_month' => [date('Y-m-01',strtotime('-1 month')), date('Y-m-t',strtotime('-1 month'))],
        'last_3'     => [date('Y-m-d',strtotime('-3 months')), date('Y-m-d')],
        'last_6'     => [date('Y-m-d',strtotime('-6 months')), date('Y-m-d')],
        'ytd'        => [date('Y-01-01'), date('Y-m-d')],
        'all'        => ['2000-01-01', date('Y-m-d')],
        default      => [date('Y-m-01'), date('Y-m-d')], // this_month
    };
}
$dfDt = $fromDate.' 00:00:00';
$dtDt = $toDate.' 23:59:59';

// ── CSV export ────────────────────────────────────────────────────────────────
if (isset($_GET['export'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="ib_commission_report_'.date('Ymd').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['Date (UTC+3)','Client','Email','Symbol','Asset Class','Lots','Level','Rate/Lot','Commission ($)','MT5 Group','Deal ID','Status']);
    $rows = dbRows("SELECT ic.*, CONCAT(c.first_name,' ',c.last_name) AS client_name, c.email AS client_email
        FROM crm_ib_commissions ic LEFT JOIN crm_clients c ON c.id=ic.client_id
        WHERE ic.ib_id=? AND ic.created_at BETWEEN ? AND ? ORDER BY ic.created_at DESC",
        [$ib->id, $dfDt, $dtDt]);
    foreach($rows as $r) {
        // UTC+3 timestamp
        $dt = new DateTime($r->created_at, new DateTimeZone('UTC'));
        $dt->modify('+3 hours');
        fputcsv($out, [
            $dt->format('d M Y H:i'), $r->client_name, $r->client_email,
            $r->symbol??'', _resolveAssetClass($r->symbol??''), $r->lots??0,
            'L'.($r->level??1), '', number_format((float)$r->amount,2),
            $r->mt5_group??'', $r->deal_id??'', $r->status
        ]);
    }
    fclose($out); exit;
}

// ── Recursive IB tree ─────────────────────────────────────────────────────────
try {
    $treeStmt = $GLOBALS['crm_db']->prepare("
        WITH RECURSIVE ib_tree AS (SELECT id FROM crm_ibs WHERE id=:id
            UNION ALL SELECT i.id FROM crm_ibs i JOIN ib_tree t ON i.parent_ib_id=t.id)
        SELECT id FROM ib_tree");
    $treeStmt->execute([':id'=>$ib->id]);
    $allIbIds = array_column($treeStmt->fetchAll(PDO::FETCH_ASSOC),'id');
} catch(\Throwable $e) { $allIbIds = [$ib->id]; }
$ibPh = implode(',', array_map('intval', $allIbIds ?: [$ib->id]));

$_rdc = isDemoMode() ? ' AND c.is_demo=1' : '';

// ── Report data ───────────────────────────────────────────────────────────────
// Commission in period (this IB only, or full tree)
$commWhere = $scope === 'direct'
    ? "WHERE ic.ib_id=? AND ic.created_at BETWEEN ? AND ?"
    : "WHERE ic.ib_id IN($ibPh) AND ic.created_at BETWEEN ? AND ?";
$commParams = $scope === 'direct'
    ? [$ib->id, $dfDt, $dtDt]
    : [$dfDt, $dtDt];

$totalComm  = (float)dbVal("SELECT COALESCE(SUM(ic.amount),0) FROM crm_ib_commissions ic $commWhere", $commParams);
$totalLots  = (float)dbVal("SELECT COALESCE(SUM(ic.lots),0) FROM crm_ib_commissions ic WHERE ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ? AND ic.ib_id=?", [$dfDt,$dtDt,$ib->id]);

// New clients in period (direct + tree)
$newDirect = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id=? AND created_at BETWEEN ? AND ?$_rdc", [$ib->id,$dfDt,$dtDt]);
$newAll    = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id IN($ibPh) AND created_at BETWEEN ? AND ?$_rdc", [$dfDt,$dtDt]);

// Deposits/Withdrawals from network
$netDep = (float)dbVal("SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id IN($ibPh) AND d.status='approved' AND d.created_at BETWEEN ? AND ?$_rdc", [$dfDt,$dtDt]);
$netWd  = (float)dbVal("SELECT COALESCE(SUM(w.amount),0) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id IN($ibPh) AND w.status='approved' AND w.created_at BETWEEN ? AND ?$_rdc", [$dfDt,$dtDt]);

// Asset-class breakdown
$assetRows = [];
try {
    $assetRaw = dbRows("SELECT ic.symbol, COALESCE(SUM(ic.lots),0) AS lots, COALESCE(SUM(ic.amount),0) AS comm
        FROM crm_ib_commissions ic WHERE ic.ib_id=? AND ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ? AND ic.symbol!=''
        GROUP BY ic.symbol", [$ib->id,$dfDt,$dtDt]);
    $byClass = [];
    foreach($assetRaw as $r) {
        $cls = _resolveAssetClass($r->symbol);
        $byClass[$cls] = ($byClass[$cls]??['lots'=>0,'comm'=>0]);
        $byClass[$cls]['lots'] += (float)$r->lots;
        $byClass[$cls]['comm'] += (float)$r->comm;
    }
    $assetRows = $byClass;
} catch(\Throwable $e) {}

// Per-client commission breakdown
$clientBreakdown = dbRows("SELECT ic.client_id, CONCAT(c.first_name,' ',c.last_name) AS client_name, c.email,
    COALESCE(SUM(ic.lots),0) AS lots, COALESCE(SUM(ic.amount),0) AS comm, COUNT(DISTINCT ic.deal_id) AS trades,
    COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=ic.client_id AND d.status='approved'),0) AS total_dep,
    COALESCE((SELECT SUM(w.amount) FROM crm_withdrawals w WHERE w.client_id=ic.client_id AND w.status='approved'),0) AS total_wd
    FROM crm_ib_commissions ic JOIN crm_clients c ON c.id=ic.client_id
    WHERE ic.ib_id=? AND ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ?$_rdc
    GROUP BY ic.client_id ORDER BY comm DESC LIMIT 50", [$ib->id,$dfDt,$dtDt]);

// Daily chart
$chartLabels = $chartComm = $chartDep = [];
$accumComm = 0;
for($cur=strtotime($fromDate); $cur<=strtotime($toDate); $cur=strtotime('+1 day',$cur)) {
    $d = date('Y-m-d',$cur);
    $dv = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND DATE(created_at)=?", [$ib->id,$d]);
    $accumComm += $dv;
    $chartLabels[] = date('d M',$cur);
    $chartComm[]   = round($accumComm,2);
    $chartDep[]    = $dv;
}

$ASSET_COLORS = ['forex'=>'#3b82f6','metals'=>'#f59e0b','energy'=>'#ef4444','indices'=>'#10b981','stocks'=>'#8b5cf6','crypto'=>'#f97316','other'=>'#6b7280'];

$pageTitle='IB Reports'; $pageSection='ib_reports';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-bar"></i>Commission Reports</h1>
    <div style="font-size:13px;color:var(--fg2)">All times shown in <strong>UTC+3</strong> (Commission Timezone)</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="?from=<?= e($fromDate) ?>&to=<?= e($toDate) ?>&scope=<?= e($scope) ?>&export=1"
       class="btn btn-outline"><i class="fa-solid fa-download"></i> Export CSV</a>
  </div>
</div>

<!-- Date Range Controls -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center">
  <span style="font-size:12px;color:var(--fg2);font-weight:600">PERIOD:</span>
  <?php foreach(['this_month'=>'This Month','last_month'=>'Last Month','last_3'=>'3 Months','last_6'=>'6 Months','ytd'=>'YTD','all'=>'All Time'] as $p=>$l): ?>
  <a href="?preset=<?=$p?>&scope=<?=e($scope)?>" style="padding:5px 12px;border-radius:20px;border:1.5px solid <?= $preset===$p&&!($_GET['from']??'')?'var(--acc)':'var(--bor)' ?>;background:<?= $preset===$p&&!($_GET['from']??'')?'var(--acc-g)':'var(--card)' ?>;color:<?= $preset===$p&&!($_GET['from']??'')?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12px;font-weight:600"><?=$l?></a>
  <?php endforeach; ?>
  <form method="get" style="display:flex;gap:6px;align-items:center">
    <input type="hidden" name="scope" value="<?=e($scope)?>">
    <input type="date" name="from" class="form-control" style="height:32px;font-size:12px;width:135px" value="<?=e($fromDate)?>">
    <span style="color:var(--fg2)">→</span>
    <input type="date" name="to" class="form-control" style="height:32px;font-size:12px;width:135px" value="<?=e($toDate)?>">
    <button type="submit" class="btn btn-primary" style="height:32px;font-size:12px;padding:0 12px"><i class="fa-solid fa-filter"></i></button>
  </form>
  <span style="color:var(--bor)">|</span>
  <a href="?preset=<?=$preset?>&from=<?=e($fromDate)?>&to=<?=e($toDate)?>&scope=direct" style="padding:5px 12px;border-radius:20px;border:1.5px solid <?=$scope==='direct'?'var(--acc)':'var(--bor)'?>;background:<?=$scope==='direct'?'var(--acc-g)':'transparent'?>;color:<?=$scope==='direct'?'var(--acc)':'var(--fg)'?>;text-decoration:none;font-size:12px;font-weight:600"><i class="fa-solid fa-user"></i> Direct Only</a>
  <a href="?preset=<?=$preset?>&from=<?=e($fromDate)?>&to=<?=e($toDate)?>&scope=all" style="padding:5px 12px;border-radius:20px;border:1.5px solid <?=$scope==='all'?'var(--acc)':'var(--bor)'?>;background:<?=$scope==='all'?'var(--acc-g)':'transparent'?>;color:<?=$scope==='all'?'var(--acc)':'var(--fg)'?>;text-decoration:none;font-size:12px;font-weight:600"><i class="fa-solid fa-users"></i> All Clients</a>
</div>

<!-- Report Summary KPIs -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px">
  <div class="stat-card purple"><div class="val"><?= money($totalComm) ?></div><div class="lbl">Total Commission</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalLots,2) ?></div><div class="lbl">Lots Traded</div></div>
  <div class="stat-card green"><div class="val"><?= $newDirect ?> / <?= $newAll ?></div><div class="lbl">New Clients (Direct/All)</div></div>
  <div class="stat-card blue"><div class="val"><?= money($netDep) ?></div><div class="lbl">Network Deposits</div></div>
  <div class="stat-card orange"><div class="val"><?= money($netWd) ?></div><div class="lbl">Network Withdrawals</div></div>
  <div class="stat-card <?= $netDep-$netWd>=0?'green':'red' ?>"><div class="val"><?= money($netDep-$netWd) ?></div><div class="lbl">Net Retained</div></div>
</div>

<div class="grid-2" style="gap:16px;margin-bottom:16px">

<!-- Commission Chart -->
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap">
    <h2><i class="fa-solid fa-chart-line" style="color:#a78bfa"></i> Commission — <?= e($fromDate) ?> to <?= e($toDate) ?></h2>
    <div style="display:flex;gap:6px">
      <button class="tab-btn active" id="btn_acc_comm" onclick="switchRptChart('acc')" style="padding:3px 10px;font-size:11px">Accumulative</button>
      <button class="tab-btn" id="btn_daily_comm" onclick="switchRptChart('daily')" style="padding:3px 10px;font-size:11px">Daily</button>
    </div>
  </div>
  <div style="padding:12px"><canvas id="commChart" height="180"></canvas></div>
</div>

<!-- Asset Class Breakdown -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-chart-pie"></i> Volume by Asset Class</h2></div>
  <?php if(!$assetRows): ?>
  <div class="empty"><i class="fa-solid fa-chart-pie"></i><p>No trade data in this period.</p></div>
  <?php else: ?>
  <div style="padding:14px">
  <?php
  $totalAllLots = array_sum(array_column($assetRows,'lots'));
  foreach($assetRows as $cls=>$av):
    $pct = $totalAllLots>0 ? round($av['lots']/$totalAllLots*100,1) : 0;
    $col = $ASSET_COLORS[$cls] ?? '#6b7280';
  ?>
  <div style="margin-bottom:12px">
    <div style="display:flex;justify-content:space-between;margin-bottom:4px;font-size:12.5px">
      <span style="font-weight:700;color:<?= $col ?>;text-transform:capitalize"><?= $cls ?></span>
      <span><strong><?= number_format($av['lots'],2) ?> lots</strong> · <?= money($av['comm']) ?> · <span style="color:var(--fg2)"><?= $pct ?>%</span></span>
    </div>
    <div style="height:6px;background:var(--inp);border-radius:4px;overflow:hidden">
      <div style="width:<?= $pct ?>%;height:100%;background:<?= $col ?>;border-radius:4px;transition:width .5s"></div>
    </div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<!-- Per-Client Breakdown Table -->
<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-users"></i> Per-Client Breakdown (<?= count($clientBreakdown) ?> clients)</h2>
    <a href="?from=<?=e($fromDate)?>&to=<?=e($toDate)?>&scope=<?=e($scope)?>&export=1" class="btn btn-sm btn-outline"><i class="fa-solid fa-download"></i> Export</a>
  </div>
  <?php if(!$clientBreakdown): ?>
  <div class="empty"><i class="fa-solid fa-users"></i><p>No commission data in this period.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>Client</th>
    <th style="text-align:right">Lots Traded</th>
    <th style="text-align:right">Trades</th>
    <th style="text-align:right">Deposits</th>
    <th style="text-align:right">Withdrawals</th>
    <th style="text-align:right">Retained</th>
    <th style="text-align:right">Commission</th>
  </tr></thead>
  <tbody>
  <?php foreach($clientBreakdown as $cb):
    $retained = (float)$cb->total_dep - (float)$cb->total_wd;
  ?>
  <tr>
    <td>
      <div style="font-weight:600"><?= e($cb->client_name) ?></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e($cb->email) ?></div>
    </td>
    <td style="text-align:right;font-weight:700"><?= number_format((float)$cb->lots,2) ?></td>
    <td style="text-align:right;color:var(--fg2)"><?= number_format($cb->trades) ?></td>
    <td style="text-align:right;color:#10b981"><?= money($cb->total_dep) ?></td>
    <td style="text-align:right;color:#ef4444"><?= money($cb->total_wd) ?></td>
    <td style="text-align:right;color:<?= $retained>=0?'#10b981':'#ef4444' ?>;font-weight:600"><?= money($retained) ?></td>
    <td style="text-align:right;font-weight:700;color:#a78bfa"><?= money($cb->comm) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot style="background:var(--inp)">
  <tr style="font-weight:700">
    <td>TOTAL</td>
    <td style="text-align:right"><?= number_format(array_sum(array_column((array)$clientBreakdown,'lots')),2) ?></td>
    <td style="text-align:right"><?= number_format(array_sum(array_column((array)$clientBreakdown,'trades'))) ?></td>
    <td style="text-align:right;color:#10b981"><?= money($netDep) ?></td>
    <td style="text-align:right;color:#ef4444"><?= money($netWd) ?></td>
    <td style="text-align:right"><?= money($netDep-$netWd) ?></td>
    <td style="text-align:right;color:#a78bfa"><?= money($totalComm) ?></td>
  </tr>
  </tfoot>
  </table></div>
  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _rptChart = null;
var _rptAccum = <?= json_encode($chartComm) ?>;
var _rptDaily = <?= json_encode($chartDep) ?>;
var _rptLabels = <?= json_encode($chartLabels) ?>;

(function(){
  var ctx = document.getElementById('commChart').getContext('2d');
  _rptChart = new Chart(ctx, {
    type:'line',
    data:{ labels:_rptLabels, datasets:[{ label:'Commission ($)', data:_rptAccum, borderColor:'#a78bfa', backgroundColor:'rgba(167,139,250,.12)', fill:true, tension:0.4, borderWidth:2, pointRadius:_rptLabels.length>30?0:3 }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>'$'+c.parsed.y.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}}}, scales:{ x:{ticks:{maxTicksLimit:8,font:{size:10}},grid:{color:'rgba(128,128,128,.06)'}}, y:{ticks:{font:{size:10},callback:v=>'$'+v},grid:{color:'rgba(128,128,128,.06)'}} } }
  });
})();

function switchRptChart(mode) {
  _rptChart.config.type = mode==='acc' ? 'line' : 'bar';
  _rptChart.data.datasets[0].data = mode==='acc' ? _rptAccum : _rptDaily;
  _rptChart.data.datasets[0].fill = mode==='acc';
  _rptChart.data.datasets[0].tension = mode==='acc' ? 0.4 : 0;
  _rptChart.data.datasets[0].backgroundColor = mode==='acc' ? 'rgba(167,139,250,.12)' : 'rgba(167,139,250,.7)';
  _rptChart.update();
  document.getElementById('btn_acc_comm').classList.toggle('active',mode==='acc');
  document.getElementById('btn_daily_comm').classList.toggle('active',mode==='daily');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
