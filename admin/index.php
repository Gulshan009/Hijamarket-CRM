<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('dashboard');
$pageTitle = 'Dashboard'; $pageSection = 'dashboard';

// Demo: scope all queries to demo data only
$_dc  = isDemoMode() ? ' AND is_demo=1' : '';
$_dcd = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$_dcj = isDemoMode() ? ' AND c.is_demo=1' : '';

$mlmEnabled = (dbVal("SELECT `value` FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1") !== '0');
$pxEnabled  = false;
try {
    $_pxChk = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '');
    $pxEnabled = ($_pxChk->query("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1")->fetchColumn() !== '0');
} catch (\Throwable $_e) {}

$totalClients   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE 1=1$_dc");
$activeClients  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active'$_dc");
$pendingClients = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='pending'$_dc");
$totalIbs       = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE status='active'" . (isDemoMode() ? ' AND is_demo=1' : ''));
$pendingDep     = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'$_dcd");
$pendingWit     = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending'$_dcd");
$todayDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at)=CURDATE()$_dcd");
$monthDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND MONTH(processed_at)=MONTH(NOW()) AND YEAR(processed_at)=YEAR(NOW())$_dcd");
$totalDep       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved'$_dcd");
$totalWit       = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'$_dcd");
$totalIbWit     = isDemoMode() ? 0.0 : (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_withdrawals WHERE status='approved'");
$netInvestment  = $totalDep - $totalWit - $totalIbWit;
$pendingKyc     = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending'$_dcd");
$openTix        = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status='open'" . (isDemoMode() ? " AND user_id IN (SELECT id FROM crm_clients WHERE is_demo=1)" : ''));

$recentClients    = dbRows("SELECT * FROM crm_clients WHERE 1=1$_dc ORDER BY created_at DESC LIMIT 8");
$recentDeps       = dbRows("SELECT d.*,c.first_name,c.last_name,c.email FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE 1=1$_dcj ORDER BY d.created_at DESC LIMIT 8");
$recentWits       = dbRows("SELECT w.*,c.first_name,c.last_name FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE w.status='pending'$_dcj ORDER BY w.created_at DESC LIMIT 6");
$newLeads         = isDemoMode() ? 0 : (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status='new'");
// Stale pending items — items overdue > 3 days
$staleWits     = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)$_dcd");
$staleClients  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)$_dc");
$staleKyc      = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)$_dcd");
$staleDeposits = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending' AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)$_dcd");
// CT profit reminder — only relevant when MLM is enabled
$ctProfitThisMonth = 0; $ctActiveAccounts = 0; $ctProfitDue = false;
if ($mlmEnabled) {
    try {
        $ctProfitThisMonth = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_ct_profits WHERE profit_year=YEAR(NOW()) AND profit_month=MONTH(NOW()) AND status='credited'");
        $ctActiveAccounts  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_mt5_accounts WHERE master_id IS NOT NULL AND status='active'");
        $ctProfitDue = ($ctActiveAccounts > 0 && $ctProfitThisMonth === 0 && (int)date('d') > 7);
    } catch (Throwable $e) { /* MLM DB not available */ }
}

// --- MLM / AuroMarket stats (only when MLM is enabled) ---
$mlmStats = ['users'=>0,'invested'=>'$0','pendingTxns'=>0,'ctMasters'=>0,'ctAssigned'=>0,'pendingWd'=>0];
if ($mlmEnabled) {
    try {
        $mlmStats['users']      = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_users");
        $mlmStats['invested']   = money((float)dbVal("SELECT COALESCE(SUM(amount),0) FROM mlm_system.mlm_transactions WHERE status IN ('completed','locked','matured')"));
        $mlmStats['pendingTxns']= (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_transactions WHERE status='pending'");
        $mlmStats['ctMasters']  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_ct_masters WHERE status='active'");
        $mlmStats['ctAssigned'] = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_mt5_accounts WHERE master_id IS NOT NULL AND status='active'");
        $mlmStats['pendingWd']  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_withdrawals WHERE status='pending'");
    } catch (Throwable $e) { /* MLM DB not available — silent fail */ }
}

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

// Dashboard chart data — daily for last 30 days with accumulative series
$chartDays   = (int)($_GET['chart_days'] ?? 30);
$chartDays   = max(7, min(365, $chartDays));
$chartLabels = $chartDep = $chartWit = $chartReg = $chartComm = [];
$chartDepAccum = $chartWitAccum = $chartRegAccum = $chartCommAccum = [];
$depRunning = $witRunning = $regRunning = $commRunning = 0;
for ($i = $chartDays - 1; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $chartLabels[] = date('d M', strtotime($d));
    $dv = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at)=?$_dcd", [$d]);
    $wv = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(processed_at)=?$_dcd", [$d]);
    $rv = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE DATE(created_at)=?$_dc", [$d]);
    $cv = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE DATE(created_at)=?", [$d]);
    $chartDep[]  = $dv; $depRunning  += $dv; $chartDepAccum[]  = round($depRunning, 2);
    $chartWit[]  = $wv; $witRunning  += $wv; $chartWitAccum[]  = round($witRunning, 2);
    $chartReg[]  = $rv; $regRunning  += $rv; $chartRegAccum[]  = $regRunning;
    $chartComm[] = $cv; $commRunning += $cv; $chartCommAccum[] = round($commRunning, 2);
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
if ($mlmEnabled && $ctProfitDue) $actionItems[] = ['label' => "CT profit deduction not done this month ($ctActiveAccounts accounts)", 'href' => '/mlm/admin/ct_profit_deduction.php', 'icon' => 'fa-circle-dollar-to-slot'];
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

<?php if ($mlmEnabled): ?>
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
<?php endif; ?>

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

<!-- Live Activity Feed -->
<div class="card" style="margin-top:18px;margin-bottom:0">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2 style="margin:0;display:flex;align-items:center;gap:8px">
      <i class="fa-solid fa-tower-broadcast" style="color:var(--acc)"></i>
      Live Activity Feed
      <span id="feed-dot" style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;animation:ssePulse 2s infinite;margin-left:4px"></span>
    </h2>
    <div style="display:flex;align-items:center;gap:8px">
      <span id="feed-ts" style="font-size:11px;color:var(--fg2)"></span>
      <button onclick="loadFeed(true)" class="btn btn-xs btn-outline"><i class="fa-solid fa-arrows-rotate" id="feed-refresh-ico"></i></button>
    </div>
  </div>
  <div id="activity-feed" style="padding:0;max-height:380px;overflow-y:auto">
    <div style="padding:20px;text-align:center;color:var(--fg2);font-size:13px">
      <i class="fa-solid fa-spinner fa-spin"></i> Loading activity…
    </div>
  </div>
</div>
<style>@keyframes ssePulse{0%,100%{opacity:1}50%{opacity:.3}}</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
var _since = 0, _timer = null, _icons = {
  registration:'fa-user-plus',deposit:'fa-arrow-down-to-line',
  withdrawal:'fa-arrow-up-from-line',kyc:'fa-id-card',ticket:'fa-headset'
};

function timeSince(ts) {
  var s = Math.floor(Date.now()/1000 - ts);
  if (s < 60) return s + 's ago';
  if (s < 3600) return Math.floor(s/60)+'m ago';
  if (s < 86400) return Math.floor(s/3600)+'h ago';
  return Math.floor(s/86400)+'d ago';
}

function renderFeed(events) {
  var el = document.getElementById('activity-feed');
  if (!events || !events.length) {
    el.innerHTML = '<div style="padding:24px;text-align:center;color:var(--fg2);font-size:13px"><i class="fa-solid fa-inbox"></i><p>No recent activity</p></div>';
    return;
  }
  var html = '';
  events.forEach(function(ev) {
    html += '<a href="'+ev.link+'" style="display:flex;align-items:flex-start;gap:12px;padding:11px 16px;border-bottom:1px solid var(--bor);text-decoration:none;color:var(--fg);transition:.15s" onmouseover="this.style.background=\'var(--inp)\'" onmouseout="this.style.background=\'\'">'+
      '<div style="width:34px;height:34px;border-radius:9px;background:'+ev.color+'18;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px">'+
        '<i class="fa-solid '+ev.icon+'" style="font-size:13px;color:'+ev.color+'"></i>'+
      '</div>'+
      '<div style="flex:1;min-width:0">'+
        '<div style="font-size:12.5px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+ev.title+'</div>'+
        '<div style="font-size:11.5px;color:var(--fg2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+ev.body+'</div>'+
        (ev.sub?'<div style="font-size:11px;color:var(--fg2)">' + ev.sub + '</div>':'')+
      '</div>'+
      '<div style="font-size:11px;color:var(--fg2);white-space:nowrap;flex-shrink:0;margin-top:3px">'+timeSince(ev.ts)+'</div>'+
    '</a>';
  });
  el.innerHTML = html;
}

function loadFeed(force) {
  var ico = document.getElementById('feed-refresh-ico');
  if (ico) ico.classList.add('fa-spin');
  var url = 'ajax_activity_feed.php?limit=20'+((!force && _since)?'&since='+_since:'');
  fetch(url, {credentials:'same-origin'})
    .then(r=>r.json())
    .then(function(d) {
      if (d.ok) {
        renderFeed(d.events);
        if (d.latest > _since) _since = d.latest;
        var ts = document.getElementById('feed-ts');
        if (ts) ts.textContent = 'Updated '+new Date().toLocaleTimeString();
      }
    })
    .catch(function(){
      var dot = document.getElementById('feed-dot');
      if (dot) { dot.style.background='#ef4444'; dot.style.animation='none'; }
    })
    .finally(function(){
      if (ico) ico.classList.remove('fa-spin');
    });
}

// Load now, then poll every 30s
loadFeed(true);
_timer = setInterval(function(){ loadFeed(false); }, 30000);

// Pause polling when tab is hidden
document.addEventListener('visibilitychange', function() {
  if (document.visibilityState === 'hidden') clearInterval(_timer);
  else { loadFeed(true); _timer = setInterval(function(){ loadFeed(false); }, 30000); }
});
})();
</script>

<!-- Dashboard Chart Controls -->
<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:18px;margin-bottom:10px">
  <span style="font-size:12px;font-weight:700;color:var(--fg2)">CHART PERIOD:</span>
  <?php foreach([7=>'7d',14=>'14d',30=>'30d',90=>'90d',180=>'6mo',365=>'1yr'] as $d=>$lbl): ?>
  <a href="?chart_days=<?= $d ?>" style="padding:4px 11px;border-radius:16px;border:1.5px solid <?= $chartDays===$d?'var(--acc)':'var(--bor)' ?>;background:<?= $chartDays===$d?'var(--acc-g)':'transparent' ?>;color:<?= $chartDays===$d?'var(--acc)':'var(--fg2)' ?>;text-decoration:none;font-size:12px;font-weight:600"><?= $lbl ?></a>
  <?php endforeach; ?>
  <span style="margin-left:auto;font-size:12px;color:var(--fg2)">Showing last <?= $chartDays ?> days</span>
</div>

<!-- Dual Charts Grid -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(440px,1fr));gap:14px;margin-bottom:18px">

<?php
$dashCharts = [
  ['dep',  'Deposits',       $chartDep,  $chartDepAccum,  '#10b981','money'],
  ['wit',  'Withdrawals',    $chartWit,  $chartWitAccum,  '#ef4444','money'],
  ['comm', 'Commissions',    $chartComm, $chartCommAccum, '#a78bfa','money'],
  ['reg',  'New Clients',    $chartReg,  $chartRegAccum,  '#3b82f6','number'],
];
foreach($dashCharts as [$id,$title,$daily,$accum,$color,$fmt]):
?>
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
    <h2 style="color:<?= $color ?>"><?= $title ?></h2>
    <div style="display:flex;gap:6px;align-items:center">
      <span style="font-size:12px;color:var(--fg2)">Total: <strong style="color:<?= $color ?>"><?= $fmt==='money'?money(array_sum($daily)):number_format(array_sum($daily)) ?></strong></span>
      <button class="tab-btn active" id="btn_acc_<?= $id ?>" onclick="switchDashChart('<?= $id ?>','acc')" style="padding:3px 10px;font-size:11px">Accum.</button>
      <button class="tab-btn" id="btn_daily_<?= $id ?>" onclick="switchDashChart('<?= $id ?>','daily')" style="padding:3px 10px;font-size:11px">Daily</button>
    </div>
  </div>
  <div style="padding:12px"><canvas id="chart_<?= $id ?>" height="160"></canvas></div>
</div>
<script>
window._dashCharts = window._dashCharts || {};
(function(){
  var data = { labels:<?= json_encode($chartLabels) ?>, daily:<?= json_encode($daily) ?>, accum:<?= json_encode($accum) ?>, color:'<?= $color ?>', fmt:'<?= $fmt ?>' };
  var ctx = document.getElementById('chart_<?= $id ?>').getContext('2d');
  var c = new Chart(ctx, {
    type:'line',
    data:{ labels:data.labels, datasets:[{ label:'<?= $title ?>', data:data.accum, borderColor:data.color, backgroundColor:data.color+'15', fill:true, tension:0.4, borderWidth:2, pointRadius:data.labels.length>30?0:2 }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{ legend:{display:false}, tooltip:{callbacks:{label:c=>data.fmt==='money'?'$'+c.parsed.y.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):c.parsed.y.toLocaleString() }}}, scales:{ x:{ticks:{maxTicksLimit:8,font:{size:10}},grid:{color:'rgba(128,128,128,.06)'}}, y:{ticks:{font:{size:10},callback:v=>data.fmt==='money'?'$'+v:v},grid:{color:'rgba(128,128,128,.06)'}} } }
  });
  window._dashCharts['<?= $id ?>'] = { chart:c, data:data };
})();
</script>
<?php endforeach; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function switchDashChart(id, mode) {
  var dc = window._dashCharts[id]; if(!dc) return;
  var c = dc.chart, d = dc.data;
  if (mode === 'acc') {
    c.config.type = 'line';
    c.data.datasets[0].data = d.accum;
    c.data.datasets[0].fill = true;
    c.data.datasets[0].tension = 0.4;
    c.data.datasets[0].backgroundColor = d.color+'15';
  } else {
    c.config.type = 'bar';
    c.data.datasets[0].data = d.daily;
    c.data.datasets[0].fill = false;
    c.data.datasets[0].tension = 0;
    c.data.datasets[0].backgroundColor = d.color+'99';
  }
  c.update();
  document.getElementById('btn_acc_'+id).classList.toggle('active', mode==='acc');
  document.getElementById('btn_daily_'+id).classList.toggle('active', mode==='daily');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
