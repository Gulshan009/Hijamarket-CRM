<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('dashboard');
$pageTitle = 'Dashboard'; $pageSection = 'dashboard';

$totalClients   = (int)dbVal("SELECT COUNT(*) FROM crm_clients");
$activeClients  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active'");
$pendingClients = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='pending'");
$totalIbs       = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE status='active'");
$pendingDep     = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'");
$pendingWit     = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending'");
$todayDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at)=CURDATE()");
$monthDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND MONTH(processed_at)=MONTH(NOW()) AND YEAR(processed_at)=YEAR(NOW())");
$totalDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved'");
$totalWit       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'");
$totalIbWit     = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_withdrawals WHERE status='approved'");
$netInvestment  = $totalDep - $totalWit - $totalIbWit;
$pendingKyc     = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending'");
$openTix        = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status='open'");

$recentClients    = dbRows("SELECT * FROM crm_clients ORDER BY created_at DESC LIMIT 8");
$recentDeps       = dbRows("SELECT d.*,c.first_name,c.last_name,c.email FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id ORDER BY d.created_at DESC LIMIT 8");
$recentWits       = dbRows("SELECT w.*,c.first_name,c.last_name FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE w.status='pending' ORDER BY w.created_at DESC LIMIT 6");
$newLeads         = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status='new'");
// Stale pending items — items overdue > 3 days
$staleWits     = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)");
$staleClients  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)");
$staleKyc      = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)");
$staleDeposits = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)");
// CT profit reminder — if no profit credited this month and there are active CT accounts
$ctProfitThisMonth = 0; $ctActiveAccounts = 0; $ctProfitDue = false;
try {
    $ctProfitThisMonth = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_ct_profits WHERE profit_year=YEAR(NOW()) AND profit_month=MONTH(NOW()) AND status='credited'");
    $ctActiveAccounts  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_mt5_accounts WHERE master_id IS NOT NULL AND status='active'");
    $ctProfitDue = ($ctActiveAccounts > 0 && $ctProfitThisMonth === 0 && (int)date('d') > 7);
} catch (Throwable $e) { /* MLM DB not available */ }

// --- MLM / AuroMarket stats (cross-database, fail gracefully) ---
$mlmStats = ['users'=>0,'invested'=>'$0','pendingTxns'=>0,'ctMasters'=>0,'ctAssigned'=>0,'pendingWd'=>0];
try {
    $mlmStats['users']      = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_users");
    $mlmStats['invested']   = money((float)dbVal("SELECT COALESCE(SUM(amount),0) FROM mlm_system.mlm_transactions WHERE status IN ('completed','locked','matured')"));
    $mlmStats['pendingTxns']= (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_transactions WHERE status='pending'");
    $mlmStats['ctMasters']  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_ct_masters WHERE status='active'");
    $mlmStats['ctAssigned'] = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_mt5_accounts WHERE master_id IS NOT NULL AND status='active'");
    $mlmStats['pendingWd']  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_withdrawals WHERE status='pending'");
} catch (Throwable $e) { /* MLM DB not available — silent fail */ }

// --- MT5 API live stats (non-fatal, fail gracefully) ---
$apiHealth=['mt5Connected'=>false,'isRunning'=>false,'isPaused'=>false,'activeSubscriptions'=>0,'totalSubscriptions'=>0,'totalCopiedTrades'=>0,'totalFailedTrades'=>0,'lastError'=>null];
$mt5ApiOffline = false;
try {
    $hs = apiGet('/api/health');
    if (!empty($hs['error'])) { $mt5ApiOffline = true; throw new Exception($hs['error']); }
    $cs = apiGet('/api/copytrading/status');
    if($hs && !isset($hs['error'])) $apiHealth['mt5Connected'] = (bool)($hs['mt5Connected']??$hs['connected']??false);
    if($cs && !isset($cs['error'])) {
        $apiHealth['isRunning']         = !(bool)($cs['isPaused']??false);
        $apiHealth['isPaused']          = (bool)($cs['isPaused']??false);
        $apiHealth['totalCopiedTrades'] = (int)($cs['totalCopiedTrades']??0);
        $apiHealth['totalFailedTrades'] = (int)($cs['totalFailedTrades']??0);
        $apiHealth['lastError']         = $cs['lastError']??null;
        $apiHealth['mt5Connected']      = (bool)($cs['mt5Connected']??$apiHealth['mt5Connected']);
    }
    // Load actual subscription list for an accurate active/total count
    $sr = apiGet('/api/copytrading/subscriptions');
    if ($sr && isset($sr['subscriptions'])) {
        $allDashSubs = $sr['subscriptions'];
        $apiHealth['totalSubscriptions']  = count($allDashSubs);
        $apiHealth['activeSubscriptions'] = count(array_filter($allDashSubs, fn($s) => $s['isActive'] ?? $s['is_active'] ?? false));
    }
} catch(Exception $e) { $mt5ApiOffline = true; /* API offline — silent fail */ }

// Chart data – monthly deposits vs withdrawals (last 6 months)
$chartLabels = $chartDep = $chartWit = $chartReg = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $chartLabels[] = date('M Y', strtotime("-$i months"));
    $chartDep[]    = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE_FORMAT(processed_at,'%Y-%m')=?",[$m]);
    $chartWit[]    = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE_FORMAT(processed_at,'%Y-%m')=?",[$m]);
    $chartReg[]    = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE DATE_FORMAT(created_at,'%Y-%m')=?",[$m]);
}

ob_start(); ?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-gauge-high"></i>Dashboard</h1>
<?php if($mt5ApiOffline): ?>
<div class="alert alert-danger" style="display:flex;align-items:center;gap:14px;padding:14px 18px;margin:0 0 4px">
  <i class="fa-solid fa-plug-circle-xmark" style="font-size:20px;flex-shrink:0"></i>
  <div style="flex:1">
    <strong>MT5 WebAPI is offline.</strong>
    Account sync, deposits to MT5, copy trading and other live features are unavailable.
  </div>
  <a href="settings.php?tab=mt5" class="btn btn-sm btn-danger" style="flex-shrink:0"><i class="fa-solid fa-gear"></i> Fix Now</a>
</div>
<?php endif; ?>
<?php
$actionItems = [];
if ($staleWits > 0)     $actionItems[] = ['label' => "$staleWits withdrawal".($staleWits>1?'s':'')." pending >3 days", 'href' => 'withdrawals.php', 'icon' => 'fa-upload'];
if ($staleClients > 0)  $actionItems[] = ['label' => "$staleClients client".($staleClients>1?'s':'')." awaiting activation >3 days", 'href' => 'clients.php?status=pending', 'icon' => 'fa-user-clock'];
if ($staleDeposits > 0) $actionItems[] = ['label' => "$staleDeposits deposit".($staleDeposits>1?'s':'')." unreviewed >3 days", 'href' => 'deposits.php', 'icon' => 'fa-download'];
if ($staleKyc > 0)      $actionItems[] = ['label' => "$staleKyc KYC document".($staleKyc>1?'s':'')." pending review >3 days", 'href' => 'kyc.php', 'icon' => 'fa-id-card'];
if ($ctProfitDue)       $actionItems[] = ['label' => "CT profit deduction not done this month ($ctActiveAccounts accounts)", 'href' => '/mlm/admin/ct_profit_deduction.php', 'icon' => 'fa-circle-dollar-to-slot'];
?>
<?php if(!empty($actionItems)): ?>
<div style="background:rgba(251,113,133,.08);border:1px solid rgba(251,113,133,.35);border-radius:12px;padding:14px 18px;margin-bottom:18px">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
    <i class="fa-solid fa-triangle-exclamation" style="color:#f87171;font-size:16px"></i>
    <span style="font-weight:700;color:#f87171;font-size:14px">Action Required — <?= count($actionItems) ?> item<?= count($actionItems)>1?'s':'' ?> overdue</span>
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:8px">
    <?php foreach($actionItems as $item): ?>
    <a href="<?= e($item['href']) ?>" style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;background:rgba(248,113,113,.15);border:1px solid rgba(248,113,113,.3);border-radius:8px;color:#fca5a5;font-size:12px;text-decoration:none">
      <i class="fa-solid <?= e($item['icon']) ?>" style="font-size:11px"></i><?= e($item['label']) ?> →
    </a>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
    <div class="breadcrumb">Welcome back, <?= e($admin->name) ?> · <?= date('l, d M Y') ?></div>
  </div>
  <a href="clients.php" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Client</a>
</div>

<!-- MT5 / Copy Engine Status Bar -->
<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:18px;padding:12px 16px;background:var(--glass);border:1px solid var(--bor);border-radius:12px;backdrop-filter:blur(10px)">
  <span style="font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-right:4px">System Status</span>
  <span class="badge badge-<?= $apiHealth['mt5Connected']?'active':'danger' ?>" style="font-size:12px;padding:4px 10px">
    <i class="fa-solid fa-circle" style="font-size:8px;margin-right:4px"></i>MT5 <?= $apiHealth['mt5Connected']?'Connected':'Disconnected' ?>
  </span>
  <span class="badge badge-<?= $apiHealth['isRunning']&&!$apiHealth['isPaused']?'active':'warning' ?>" style="font-size:12px;padding:4px 10px">
    <i class="fa-solid <?= $apiHealth['isPaused']?'fa-pause':'fa-play' ?>" style="font-size:8px;margin-right:4px"></i>Copy Engine <?= $apiHealth['isPaused']?'Paused':'Running' ?>
  </span>
  <span style="font-size:12px;color:var(--muted)"><i class="fa-solid fa-link" style="margin-right:4px"></i><?= $apiHealth['activeSubscriptions'] ?> active<?= $apiHealth['totalSubscriptions']>$apiHealth['activeSubscriptions']?' / '.$apiHealth['totalSubscriptions'].' total':'' ?> sub<?= $apiHealth['activeSubscriptions']!=1?'s':'' ?></span>
  <span style="font-size:12px;color:var(--muted)"><i class="fa-solid fa-copy" style="margin-right:4px"></i><?= number_format($apiHealth['totalCopiedTrades']) ?> trades copied</span>
  <?php if($apiHealth['totalFailedTrades']>0): ?>
  <span style="font-size:12px;color:var(--red)"><i class="fa-solid fa-triangle-exclamation" style="margin-right:4px"></i><?= $apiHealth['totalFailedTrades'] ?> failed</span>
  <?php endif; ?>
  <?php if($apiHealth['lastError']): ?>
  <span style="font-size:11px;color:var(--red);max-width:min(300px,100%);text-overflow:ellipsis;overflow:hidden;white-space:nowrap" title="<?= e($apiHealth['lastError']) ?>">
    <i class="fa-solid fa-bug" style="margin-right:4px"></i><?= e(substr($apiHealth['lastError'],0,60)) ?>…
  </span>
  <?php endif; ?>
  <a href="copy_trading.php" class="btn btn-sm btn-outline" style="margin-left:auto">Copy Trading →</a>
  <a href="copy_trading_advanced.php" class="btn btn-sm btn-primary" style="margin-left:6px"><i class="fa-solid fa-layer-group"></i> Advanced CT →</a>
</div>

<div class="stats-grid">
  <div class="stat-card"><div class="val"><?= $totalClients ?></div><div class="lbl">Total Clients</div><div class="sub"><?= $activeClients ?> active · <?= $pendingClients ?> pending</div></div>
  <div class="stat-card green"><div class="val"><?= money($totalDep) ?></div><div class="lbl">Total Deposits</div><div class="sub">Today: <?= money($todayDep) ?></div></div>
  <div class="stat-card orange"><div class="val"><?= $pendingDep ?></div><div class="lbl">Pending Deposits</div><div class="sub"><a href="deposits.php" style="color:var(--ora)">Review →</a></div></div>
  <div class="stat-card red"><div class="val"><?= $pendingWit ?></div><div class="lbl">Pending Withdrawals</div><div class="sub"><a href="withdrawals.php" style="color:var(--red)">Review →</a></div></div>
  <div class="stat-card"><div class="val"><?= money($monthDep) ?></div><div class="lbl">Month Deposits</div><div class="sub">Net investment: <?= money($netInvestment) ?></div></div>
  <div class="stat-card purple"><div class="val"><?= $pendingKyc ?></div><div class="lbl">KYC Pending</div><div class="sub"><a href="kyc.php" style="color:var(--pur)">Review →</a></div></div>
  <div class="stat-card"><div class="val"><?= $totalIbs ?></div><div class="lbl">Active IBs</div><div class="sub"><a href="ibs.php" style="color:var(--acc)">Manage →</a></div></div>
  <div class="stat-card orange"><div class="val"><?= $openTix ?></div><div class="lbl">Open Tickets</div><div class="sub"><a href="tickets.php" style="color:var(--ora)">View →</a></div></div>
  <?php if($newLeads>0): ?>
  <div class="stat-card" style="border-color:var(--acc)"><div class="val" style="color:var(--acc)"><?= $newLeads ?></div><div class="lbl">New Leads</div><div class="sub"><a href="leads.php" style="color:var(--acc)">Manage →</a></div></div>
  <?php endif; ?>
  <div class="stat-card"><div class="val"><?= $apiHealth['activeSubscriptions'] ?></div><div class="lbl">Active Copy Subs</div><div class="sub"><?= $apiHealth['totalSubscriptions']>$apiHealth['activeSubscriptions']?$apiHealth['totalSubscriptions'].' total · ':'' ?><a href="copy_trading.php" style="color:var(--acc)">Manage →</a> · <a href="copy_trading_advanced.php" style="color:var(--acc)">Advanced →</a></div></div>
</div>

<!-- AuroMarket / MLM Quick Stats -->
<div style="margin-bottom:18px">
  <div style="font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:1px;margin-bottom:10px"><i class="fa-solid fa-diagram-project"></i> AuroMarket (MLM)</div>
  <div class="stats-grid">
    <div class="stat-card" style="border-color:rgba(245,158,11,.25)"><div class="val" style="color:#f59e0b"><?= $mlmStats['users'] ?></div><div class="lbl">MLM Users</div><div class="sub"><a href="/mlm/admin/users.php" style="color:#f59e0b">Manage →</a></div></div>
    <div class="stat-card" style="border-color:rgba(52,211,153,.25)"><div class="val" style="color:var(--green)"><?= $mlmStats['invested'] ?></div><div class="lbl">Total Invested</div><div class="sub"><a href="/mlm/admin/business_overview.php" style="color:var(--green)">Overview →</a></div></div>
    <?php if($mlmStats['pendingTxns']>0): ?>
    <div class="stat-card" style="border-color:rgba(251,191,36,.3)"><div class="val" style="color:#fbbf24"><?= $mlmStats['pendingTxns'] ?></div><div class="lbl">Pending Investments</div><div class="sub"><a href="/mlm/admin/transactions.php?status=pending" style="color:#fbbf24">Review →</a></div></div>
    <?php endif; ?>
    <div class="stat-card"><div class="val"><?= $mlmStats['ctMasters'] ?></div><div class="lbl">CT Masters</div><div class="sub"><?= $mlmStats['ctAssigned'] ?> accounts assigned · <a href="/mlm/admin/ct_masters.php" style="color:var(--acc)">Manage →</a></div></div>
    <?php if($mlmStats['pendingWd']>0): ?>
    <div class="stat-card" style="border-color:rgba(248,113,113,.25)"><div class="val" style="color:var(--red)"><?= $mlmStats['pendingWd'] ?></div><div class="lbl">MLM Pending Withdrawals</div><div class="sub"><a href="/mlm/admin/withdrawals.php" style="color:var(--red)">Process →</a></div></div>
    <?php endif; ?>
  </div>
</div>

<div class="grid-2col">

<div class="card" style="margin-bottom:0">
  <div class="card-header">
    <h2><i class="fa-solid fa-download"></i>Recent Deposits</h2>
    <a href="deposits.php" class="btn btn-sm btn-outline">View All</a>
  </div>
  <?php if(!$recentDeps): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposits yet</p></div><?php else: ?>
  <div class="table-wrap"><table><thead><tr><th>Client</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>
  <?php foreach($recentDeps as $r): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $r->client_id ?>" style="color:var(--acc)"><?= e($r->first_name.' '.$r->last_name) ?></a></td>
    <td class="text-green"><?= money($r->amount) ?></td>
    <td><?= badge($r->status) ?></td>
    <td class="text-muted" style="font-size:12px"><?= ago($r->created_at) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<div class="card" style="margin-bottom:0">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i>Recent Registrations</h2>
    <a href="clients.php" class="btn btn-sm btn-outline">View All</a>
  </div>
  <?php if(!$recentClients): ?><div class="empty"><i class="fa-solid fa-user-slash"></i><p>No clients yet</p></div><?php else: ?>
  <div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Status</th><th>KYC</th></tr></thead><tbody>
  <?php foreach($recentClients as $c): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc)"><?= e($c->first_name.' '.$c->last_name) ?></a></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($c->email) ?></td>
    <td><?= badge($c->status) ?></td>
    <td><?= badge($c->kyc_status) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

</div>

<?php if($recentWits): ?>
<div class="card" style="margin-top:18px;margin-bottom:0">
  <div class="card-header">
    <h2><i class="fa-solid fa-upload text-red"></i>Pending Withdrawals</h2>
    <a href="withdrawals.php" class="btn btn-sm btn-danger">Process All</a>
  </div>
  <div class="table-wrap"><table><thead><tr><th>Client</th><th>MT5 Login</th><th>Amount</th><th>Method</th><th>Date</th><th>Action</th></tr></thead><tbody>
  <?php foreach($recentWits as $w): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $w->client_id ?>" style="color:var(--acc)"><?= e($w->first_name.' '.$w->last_name) ?></a></td>
    <td style="font-family:monospace">#<?= $w->mt5_login ?></td>
    <td class="text-red"><?= money($w->amount) ?></td>
    <td style="font-size:12px"><?= e($w->method??'—') ?></td>
    <td class="text-muted" style="font-size:12px"><?= ago($w->created_at) ?></td>
    <td><a href="withdrawals.php?id=<?= $w->id ?>" class="btn btn-xs btn-danger">Review</a></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
</div>
<?php endif; ?>

<!-- Revenue Charts -->
<div class="grid-2-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Revenue Overview (Last 6 Months)</h2>
      <a href="reports.php" class="btn btn-sm btn-outline">Full Reports</a></div>
    <div class="card-body"><canvas id="revChart" height="180"></canvas></div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-user-plus"></i>New Clients Monthly</h2></div>
    <div class="card-body"><canvas id="regChart" height="180"></canvas></div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  const labels = <?= json_encode($chartLabels) ?>;
  const depData = <?= json_encode($chartDep) ?>;
  const witData = <?= json_encode($chartWit) ?>;
  const regData = <?= json_encode($chartReg) ?>;

  new Chart(document.getElementById('revChart').getContext('2d'), {
    type: 'line',
    data: {
      labels: labels,
      datasets: [
        { label: 'Deposits', data: depData, borderColor:'#22c55e', backgroundColor:'rgba(34,197,94,0.1)', tension:0.3, fill:true, borderWidth:2, pointRadius:3 },
        { label: 'Withdrawals', data: witData, borderColor:'#f87171', backgroundColor:'rgba(248,113,113,0.08)', tension:0.3, fill:true, borderWidth:2, pointRadius:3 }
      ]
    },
    options: {
      responsive:true, maintainAspectRatio:false,
      plugins: { legend:{ labels:{ color:'#ccc', font:{size:12} } } },
      scales: {
        x: { grid:{ color:'rgba(255,255,255,0.05)' }, ticks:{ color:'#aaa', font:{size:11} } },
        y: { grid:{ color:'rgba(255,255,255,0.05)' }, ticks:{ color:'#aaa', font:{size:11}, callback: v=>'$'+v } }
      }
    }
  });

  new Chart(document.getElementById('regChart').getContext('2d'), {
    type: 'bar',
    data: {
      labels: labels,
      datasets: [{ label: 'New Clients', data: regData, backgroundColor:'rgba(108,140,255,0.7)', borderColor:'#6c8cff', borderWidth:1, borderRadius:4 }]
    },
    options: {
      responsive:true, maintainAspectRatio:false,
      plugins: { legend:{ display:false } },
      scales: {
        x: { grid:{ color:'rgba(255,255,255,0.05)' }, ticks:{ color:'#aaa', font:{size:11} } },
        y: { grid:{ color:'rgba(255,255,255,0.05)' }, ticks:{ color:'#aaa', font:{size:11} } }
      }
    }
  });
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
