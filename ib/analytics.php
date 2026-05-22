<?php
/**
 * IB Portal — Analytics Dashboard
 * Dual charts (accumulative line + daily bar) for every KPI.
 * Date-range picker with presets.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── Date range ────────────────────────────────────────────────────────────────
$preset   = $_GET['preset'] ?? '30';
$dateFrom = trim($_GET['from'] ?? '');
$dateTo   = trim($_GET['to']   ?? '');

if (!$dateFrom || !$dateTo) {
    $days = max(7, min(365, (int)$preset));
    $dateFrom = date('Y-m-d', strtotime("-{$days} days"));
    $dateTo   = date('Y-m-d');
}
$dfDt = $dateFrom.' 00:00:00';
$dtDt = $dateTo.' 23:59:59';

// ── Recursive IB tree ─────────────────────────────────────────────────────────
$treeStmt = $ib->pdo ?? $GLOBALS['crm_db']->prepare("
    WITH RECURSIVE ib_tree AS (
        SELECT id FROM crm_ibs WHERE id=:id
        UNION ALL
        SELECT i.id FROM crm_ibs i JOIN ib_tree t ON i.parent_ib_id=t.id WHERE t.id!=i.id
    )
    SELECT id FROM ib_tree
");
try {
    $treeStmt = $GLOBALS['crm_db']->prepare("
        WITH RECURSIVE ib_tree AS (
            SELECT id FROM crm_ibs WHERE id=:id
            UNION ALL
            SELECT i.id FROM crm_ibs i JOIN ib_tree t ON i.parent_ib_id=t.id
        )
        SELECT id FROM ib_tree
    ");
    $treeStmt->execute([':id' => $ib->id]);
    $allIbIds = array_column($treeStmt->fetchAll(PDO::FETCH_ASSOC), 'id');
} catch(\Throwable $e) {
    $allIbIds = [$ib->id];
}
$ibPh = implode(',', array_map('intval', $allIbIds ?: [$ib->id]));

// ── Build daily series ────────────────────────────────────────────────────────
function buildDailySeries(string $dateFrom, string $dateTo, string $sql, array $params, string $valueCol='v'): array {
    $rows = dbRows($sql, $params);
    $map  = [];
    foreach($rows as $r) { $map[$r->d] = (float)$r->$valueCol; }
    $series = []; $labels = []; $accum = 0;
    $daily = []; $accumSeries = [];
    $cur = strtotime($dateFrom);
    $end = strtotime($dateTo);
    while($cur <= $end) {
        $d = date('Y-m-d', $cur);
        $v = $map[$d] ?? 0;
        $accum += $v;
        $labels[]      = date('d M', $cur);
        $daily[]       = $v;
        $accumSeries[] = round($accum, 2);
        $cur = strtotime('+1 day', $cur);
    }
    return compact('labels','daily','accumSeries');
}

// Commission
$commData = buildDailySeries($dateFrom, $dateTo,
    "SELECT DATE(created_at) AS d, COALESCE(SUM(amount),0) AS v FROM crm_ib_commissions WHERE ib_id=? AND created_at BETWEEN ? AND ? GROUP BY d",
    [$ib->id, $dfDt, $dtDt]);

// Deposits from network
$depData = buildDailySeries($dateFrom, $dateTo,
    "SELECT DATE(d.created_at) AS d, COALESCE(SUM(d.amount),0) AS v FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id IN($ibPh) AND d.status='approved' AND d.created_at BETWEEN ? AND ? GROUP BY DATE(d.created_at)",
    [$dfDt, $dtDt]);

// Withdrawals
$wdData = buildDailySeries($dateFrom, $dateTo,
    "SELECT DATE(w.created_at) AS d, COALESCE(SUM(w.amount),0) AS v FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id IN($ibPh) AND w.status='approved' AND w.created_at BETWEEN ? AND ? GROUP BY DATE(w.created_at)",
    [$dfDt, $dtDt]);

// New clients
$newClData = buildDailySeries($dateFrom, $dateTo,
    "SELECT DATE(created_at) AS d, COUNT(*) AS v FROM crm_clients WHERE ib_id IN($ibPh) AND created_at BETWEEN ? AND ? GROUP BY d",
    [$dfDt, $dtDt]);

// Lots traded
$lotsData = buildDailySeries($dateFrom, $dateTo,
    "SELECT DATE(ic.created_at) AS d, COALESCE(SUM(ic.lots),0) AS v FROM crm_ib_commissions ic WHERE ic.ib_id=? AND ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ? GROUP BY d",
    [$ib->id, $dfDt, $dtDt]);

// Summary KPIs
$totComm    = array_sum($commData['daily']);
$totDep     = array_sum($depData['daily']);
$totWd      = array_sum($wdData['daily']);
$totNewCl   = (int)array_sum($newClData['daily']);
$totLots    = array_sum($lotsData['daily']);

$pageTitle = 'Analytics'; $pageSection = 'analytics';
ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-line"></i>Analytics Dashboard</h1>
    <div style="font-size:13px;color:var(--fg2)">Performance charts with accumulative and daily breakdown</div>
  </div>
</div>

<!-- Date Range Presets -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center">
  <span style="font-size:12px;color:var(--fg2);font-weight:600">PERIOD:</span>
  <?php foreach([7=>'7 Days',14=>'14 Days',30=>'30 Days',90=>'90 Days',180=>'6 Months',365=>'1 Year'] as $d=>$lbl): ?>
  <a href="?preset=<?= $d ?>" style="padding:5px 12px;border-radius:20px;border:1.5px solid <?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc)':'var(--bor)' ?>;background:<?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc-g)':'var(--card)' ?>;color:<?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12px;font-weight:600"><?= $lbl ?></a>
  <?php endforeach; ?>
  <form method="get" style="display:flex;gap:6px;align-items:center;margin-left:8px">
    <input type="date" name="from" class="form-control" style="height:32px;font-size:12px;width:135px" value="<?= e($dateFrom) ?>">
    <span style="color:var(--fg2)">→</span>
    <input type="date" name="to" class="form-control" style="height:32px;font-size:12px;width:135px" value="<?= e($dateTo) ?>">
    <button type="submit" class="btn btn-primary" style="height:32px;font-size:12px;padding:0 12px"><i class="fa-solid fa-filter"></i></button>
  </form>
</div>

<!-- KPI Summary strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card purple"><div class="val"><?= money($totComm) ?></div><div class="lbl">Commission Earned</div></div>
  <div class="stat-card green"><div class="val"><?= money($totDep) ?></div><div class="lbl">Network Deposits</div></div>
  <div class="stat-card orange"><div class="val"><?= money($totWd) ?></div><div class="lbl">Network Withdrawals</div></div>
  <div class="stat-card blue"><div class="val"><?= $totNewCl ?></div><div class="lbl">New Clients</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totLots,2) ?></div><div class="lbl">Lots Traded</div></div>
</div>

<!-- Chart macros -->
<?php
$chartDefs = [
    ['Commission', $commData, '#a78bfa', 'money'],
    ['Network Deposits', $depData, '#10b981', 'money'],
    ['Network Withdrawals', $wdData, '#ef4444', 'money'],
    ['New Clients', $newClData, '#3b82f6', 'number'],
    ['Lots Traded', $lotsData, '#f59e0b', 'number'],
];
?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(480px,1fr));gap:16px">
<?php foreach($chartDefs as $i=>[$title,$data,$color,$fmt]):
  $cid = 'chart_'.preg_replace('/\W+/','_',strtolower($title));
?>
<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2 style="color:<?= $color ?>"><?= $title ?></h2>
    <div id="<?= $cid ?>_total" style="font-size:13px;font-weight:700;color:<?= $color ?>"></div>
  </div>
  <div style="padding:14px">
    <!-- Toggle: Accumulative / Daily -->
    <div style="display:flex;gap:6px;margin-bottom:10px">
      <button class="tab-btn active" id="<?= $cid ?>_btn_acc" onclick="switchChart('<?= $cid ?>','acc')" style="padding:4px 12px;font-size:11px">
        Accumulative
      </button>
      <button class="tab-btn" id="<?= $cid ?>_btn_daily" onclick="switchChart('<?= $cid ?>','daily')" style="padding:4px 12px;font-size:11px">
        Daily
      </button>
    </div>
    <canvas id="<?= $cid ?>" height="180"></canvas>
  </div>
</div>
<script>
(function(){
  var labels = <?= json_encode($data['labels']) ?>;
  var daily  = <?= json_encode($data['daily']) ?>;
  var accum  = <?= json_encode($data['accumSeries']) ?>;
  var color  = '<?= $color ?>';
  var fmt    = '<?= $fmt ?>';
  var ctx    = document.getElementById('<?= $cid ?>').getContext('2d');
  var currentMode = 'acc';

  function fmtVal(v) {
    if (fmt === 'money') return '$' + parseFloat(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
    return parseFloat(v).toLocaleString(undefined,{maximumFractionDigits:2});
  }

  var chart = new Chart(ctx, {
    type: 'line',
    data: {
      labels: labels,
      datasets: [{
        label: '<?= $title ?>',
        data: accum,
        borderColor: color,
        backgroundColor: color + '18',
        fill: true,
        tension: 0.4,
        pointRadius: labels.length > 30 ? 0 : 3,
        borderWidth: 2,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: { label: ctx => fmtVal(ctx.parsed.y) }
        }
      },
      scales: {
        y: { ticks: { callback: v => fmtVal(v), font: { size: 10 } }, grid: { color: 'rgba(128,128,128,.08)' } },
        x: { ticks: { maxTicksLimit: 8, font: { size: 10 } }, grid: { display: false } }
      }
    }
  });

  // Update total label
  var totalEl = document.getElementById('<?= $cid ?>_total');
  if (totalEl) totalEl.textContent = fmtVal(accum.length ? accum[accum.length-1] : 0);

  window.switchChart = window.switchChart || function(id, mode) {
    var c = window['_chart_'+id];
    if (!c) return;
    var info = window['_chartdata_'+id];
    var isMoney = info.fmt === 'money';
    if (mode === 'acc') {
      c.config.type = 'line';
      c.data.datasets[0].data = info.accum;
      c.data.datasets[0].fill = true;
      c.data.datasets[0].tension = 0.4;
      c.data.datasets[0].backgroundColor = info.color + '18';
    } else {
      c.config.type = 'bar';
      c.data.datasets[0].data = info.daily;
      c.data.datasets[0].fill = false;
      c.data.datasets[0].tension = 0;
      c.data.datasets[0].backgroundColor = info.color + 'aa';
    }
    c.update();
    document.getElementById(id+'_btn_acc').classList.toggle('active', mode==='acc');
    document.getElementById(id+'_btn_daily').classList.toggle('active', mode==='daily');
  };

  window['_chart_<?= $cid ?>']    = chart;
  window['_chartdata_<?= $cid ?>'] = { accum: accum, daily: daily, color: color, fmt: fmt };
})();
</script>
<?php endforeach; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
