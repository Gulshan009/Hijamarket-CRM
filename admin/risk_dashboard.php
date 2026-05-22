<?php
/**
 * Risk Management Dashboard
 * Shows: margin call clients, top open position exposure, net cash flow, flagged clients, equity alerts.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── Demo scope helpers ────────────────────────────────────────
$_rd  = isDemoMode() ? ' AND is_demo=1' : '';
$_rdd = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';

// ── Aggregate CRM stats ───────────────────────────────────────
$activeClients   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active' AND mt5_login>0$_rd");
$flaggedClients  = isDemoMode() ? [] : dbRows("SELECT id,first_name,last_name,email,mt5_login,flag_reason FROM crm_clients WHERE is_flagged=1 ORDER BY updated_at DESC LIMIT 20");

// Net cash flow today
$depositToday  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(created_at)=CURDATE()$_rdd");
$withdrawToday = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(created_at)=CURDATE()$_rdd");
$netFlowToday  = $depositToday - $withdrawToday;

// Net cash flow this month
$depositMonth  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())$_rdd");
$withdrawMonth = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())$_rdd");

// Pending counts
$pendingDep = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'$_rdd");
$pendingWit = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending'$_rdd");

// Leverage requests pending
$pendingLev = (int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE status='pending'");

// ── Fetch MT5 margin data — cached 5 minutes in session ──────────
// Prevents N+1 API calls (2× per client) from hammering MT5 on every load.
// Force-refresh by appending ?refresh=1 to the URL.
$_riskCacheKey = '_risk_cache';
$_riskCacheTS  = '_risk_cache_ts';
$_riskTTL      = 300; // 5 minutes
$_forceRefresh = !empty($_GET['refresh']);

if ($_forceRefresh || empty($_SESSION[$_riskCacheKey]) || (time() - ($_SESSION[$_riskCacheTS] ?? 0)) > $_riskTTL) {
    $clients = dbRows("SELECT id,first_name,last_name,mt5_login,email FROM crm_clients WHERE status='active' AND mt5_login>0$_rd ORDER BY mt5_login LIMIT 200");
    $loginToClient = [];
    foreach ($clients as $c) $loginToClient[(int)$c->mt5_login] = $c;
    $secondaryAccts = dbRows("SELECT ca.mt5_login, c.id, c.first_name, c.last_name, c.email
        FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id
        WHERE c.status='active' AND ca.status='active' AND ca.mt5_login != COALESCE(c.mt5_login,0)$_rd
        ORDER BY ca.mt5_login LIMIT 300");
    foreach ($secondaryAccts as $sa) {
        if (!isset($loginToClient[(int)$sa->mt5_login])) $loginToClient[(int)$sa->mt5_login] = $sa;
    }

    $_riskData = ['mc'=>[],'ar'=>[],'pl'=>0.0,'pos'=>0,'exp'=>['buy_lots'=>0,'sell_lots'=>0],'computed_at'=>time()];
    foreach (array_keys($loginToClient) as $_login) {
        $c = $loginToClient[$_login];
        try {
            $acct = apiGet("/api/account/{$_login}");
            if (!isset($acct['balance'])) continue;
            $equity=$acct['equity']??0; $margin=$acct['margin']??0; $balance=$acct['balance']??0;
            $ml = $margin>0 ? round($equity/$margin*100,1) : 0;
            $posRes    = apiGet("/api/position/{$_login}");
            $positions = $posRes['positions'] ?? [];
            $clientPL  = (float)array_sum(array_column($positions,'profit'));
            $openCount = count($positions);
            $_riskData['pl']  += $clientPL;
            $_riskData['pos'] += $openCount;
            foreach ($positions as $p) {
                $lots=(float)($p['volume']??0);
                if(($p['type']??0)==0) $_riskData['exp']['buy_lots']+=$lots;
                else $_riskData['exp']['sell_lots']+=$lots;
            }
            $info = ['id'=>$c->id,'name'=>$c->first_name.' '.$c->last_name,'email'=>$c->email,
                'mt5_login'=>$_login,'balance'=>$balance,'equity'=>$equity,'margin'=>$margin,
                'margin_level'=>$ml,'open_positions'=>$openCount,'float_pl'=>round($clientPL,2),
                'leverage'=>$acct['leverage']??'—'];
            if ($margin>0&&$ml<120)      $_riskData['mc'][]=$info;
            elseif ($margin>0&&$ml<200) $_riskData['ar'][]=$info;
        } catch (\Throwable $e) {}
    }
    usort($_riskData['mc'], fn($a,$b)=>$a['margin_level']<=>$b['margin_level']);
    usort($_riskData['ar'], fn($a,$b)=>$a['margin_level']<=>$b['margin_level']);
    $_SESSION[$_riskCacheKey] = $_riskData;
    $_SESSION[$_riskCacheTS]  = time();
} else {
    $_riskData = $_SESSION[$_riskCacheKey];
}

$marginCallClients  = $_riskData['mc'];
$atRiskClients      = $_riskData['ar'];
$totalNetPL         = $_riskData['pl'];
$totalOpenPositions = $_riskData['pos'];
$totalExposure      = $_riskData['exp'];
$_cacheAge          = max(0, time() - ($_SESSION[$_riskCacheTS] ?? time()));
unset($_riskData, $_riskCacheKey, $_riskCacheTS, $_riskTTL, $_forceRefresh);

// Recent audit log events for risk-relevant actions
$riskAudit = dbRows("SELECT * FROM crm_audit_log WHERE action IN ('CLIENT_FLAGGED','MT5_PASSWORD_RESET','MT5_LEVERAGE_CHANGE') ORDER BY created_at DESC LIMIT 15");

$pageTitle = 'Risk Dashboard'; $pageSection = 'risk_dashboard';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-shield-halved"></i>Risk Management Dashboard</h1>
  <div style="font-size:13px;color:var(--fg2)">Live broker risk overview — refreshes on page load</div></div>
  <div style="display:flex;align-items:center;gap:8px">
    <span style="font-size:11px;color:var(--fg2)"><i class="fa-solid fa-clock"></i> Cached <?= $_cacheAge ?>s ago (5 min TTL)</span>
    <a href="?refresh=1" class="btn btn-outline btn-sm"><i class="fa-solid fa-rotate"></i> Force Refresh</a>
  </div>
</div>

<!-- KPI cards -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin-bottom:18px">
  <div class="stat-card <?= count($marginCallClients)?'red':'' ?>">
    <div class="val"><?= count($marginCallClients) ?></div>
    <div class="lbl">Margin Call Risk <small style="font-size:10px">(< 120%)</small></div>
  </div>
  <div class="stat-card <?= count($atRiskClients)?'orange':'' ?>">
    <div class="val"><?= count($atRiskClients) ?></div>
    <div class="lbl">At-Risk Clients <small style="font-size:10px">(120-200%)</small></div>
  </div>
  <div class="stat-card <?= $totalNetPL>=0?'green':'red' ?>">
    <div class="val"><?= $totalNetPL>=0?'+':'' ?><?= money($totalNetPL) ?></div>
    <div class="lbl">Clients' Float P&L</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= $totalOpenPositions ?></div>
    <div class="lbl">Open Positions</div>
  </div>
  <div class="stat-card <?= $netFlowToday>=0?'green':'red' ?>">
    <div class="val"><?= $netFlowToday>=0?'+':'' ?><?= money($netFlowToday) ?></div>
    <div class="lbl">Net Flow Today</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($depositMonth-$withdrawMonth) ?></div>
    <div class="lbl">Net Flow (Month)</div>
  </div>
  <div class="stat-card <?= count($flaggedClients)?'orange':'' ?>">
    <div class="val"><?= count($flaggedClients) ?></div>
    <div class="lbl">Flagged Clients</div>
  </div>
  <div class="stat-card <?= $pendingLev?'purple':'' ?>">
    <div class="val"><?= $pendingLev ?></div>
    <div class="lbl">Pending Leverage Req</div>
  </div>
</div>

<!-- Net Exposure -->
<div class="card" style="margin-bottom:14px">
  <div class="card-header"><h2><i class="fa-solid fa-scale-balanced"></i>Aggregate Client Exposure</h2></div>
  <div class="grid-3" style="padding:12px 0">
    <div style="text-align:center">
      <div style="font-size:24px;font-weight:700;color:var(--green)"><?= number_format($totalExposure['buy_lots'],2) ?></div>
      <div class="tbl-sub">Total Buy Lots</div>
    </div>
    <div style="text-align:center">
      <div style="font-size:24px;font-weight:700;color:var(--red)"><?= number_format($totalExposure['sell_lots'],2) ?></div>
      <div class="tbl-sub">Total Sell Lots</div>
    </div>
    <div style="text-align:center">
      <?php $netLots = $totalExposure['buy_lots'] - $totalExposure['sell_lots']; ?>
      <div style="font-size:24px;font-weight:700;color:<?= $netLots>=0?'var(--green)':'var(--red)' ?>"><?= $netLots>=0?'+':'' ?><?= number_format($netLots,2) ?></div>
      <div class="tbl-sub">Net Position (Buy - Sell)</div>
    </div>
  </div>
</div>

<div class="grid-2" style="gap:18px">

<!-- Margin Call Clients -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-triangle-exclamation" style="color:var(--red)"></i>Margin Call Risk (< 120%)</h2>
    <span class="badge badge-red"><?= count($marginCallClients) ?></span>
  </div>
  <?php if(!$marginCallClients): ?>
  <div class="empty"><i class="fa-solid fa-shield-check" style="color:var(--green)"></i><p style="color:var(--green)">All clients are safe — no margin call risk.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Client</th><th>MT5</th><th>Balance</th><th>Equity</th><th>Margin %</th><th>Float P&L</th></tr></thead>
    <tbody>
    <?php foreach($marginCallClients as $c): ?>
    <tr>
      <td><a href="client_view.php?id=<?= $c['id'] ?>" style="color:var(--acc);font-weight:600"><?= e($c['name']) ?></a></td>
      <td><code class="mono"><?= $c['mt5_login'] ?></code></td>
      <td><?= money($c['balance']) ?></td>
      <td><?= money($c['equity']) ?></td>
      <td><strong style="color:var(--red)"><?= $c['margin_level'] ?>%</strong></td>
      <td class="<?= $c['float_pl']>=0?'text-green fw-600':'text-red fw-600' ?>"><?= $c['float_pl']>=0?'+':'' ?><?= money($c['float_pl']) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- At-Risk Clients (120-200%) -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-exclamation-circle" style="color:var(--ora)"></i>At-Risk Clients (120%-200%)</h2>
    <span class="badge badge-orange"><?= count($atRiskClients) ?></span>
  </div>
  <?php if(!$atRiskClients): ?>
  <div class="empty"><i class="fa-solid fa-check-circle" style="color:var(--green)"></i><p style="color:var(--green)">No clients in the warning zone.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Client</th><th>MT5</th><th>Balance</th><th>Margin %</th><th>Positions</th></tr></thead>
    <tbody>
    <?php foreach(array_slice($atRiskClients,0,10) as $c): ?>
    <tr>
      <td><a href="client_view.php?id=<?= $c['id'] ?>" style="color:var(--acc);font-weight:600"><?= e($c['name']) ?></a></td>
      <td><code class="mono"><?= $c['mt5_login'] ?></code></td>
      <td><?= money($c['balance']) ?></td>
      <td><strong style="color:var(--ora)"><?= $c['margin_level'] ?>%</strong></td>
      <td><?= $c['open_positions'] ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- Flagged Clients -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-flag" style="color:var(--ora)"></i>Flagged Clients</h2></div>
  <?php if(!$flaggedClients): ?>
  <div class="empty"><i class="fa-solid fa-flag"></i><p>No flagged clients.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table><thead><tr><th>Client</th><th>MT5</th><th>Flag Reason</th><th>Action</th></tr></thead><tbody>
  <?php foreach($flaggedClients as $c): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc);font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a>
    <div class="tbl-sub"><?= e($c->email) ?></div></td>
    <td><code class="mono"><?= $c->mt5_login ?></code></td>
    <td class="tbl-sub" style="color:var(--ora)"><?= e($c->flag_reason??'—') ?></td>
    <td><a href="client_view.php?id=<?= $c->id ?>" class="btn btn-xs btn-outline">View</a></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<!-- Cash flow + pending overview -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-money-bill-transfer"></i>Cash Flow Summary</h2></div>
  <div style="padding:8px 0">
    <div class="grid-form-2">
      <div style="padding:14px;background:rgba(34,197,94,.08);border-radius:10px;border:1px solid rgba(34,197,94,.2)">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">Deposits Today</div>
        <div style="font-size:22px;font-weight:700;color:var(--green)"><?= money($depositToday) ?></div>
      </div>
      <div style="padding:14px;background:rgba(239,68,68,.08);border-radius:10px;border:1px solid rgba(239,68,68,.2)">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">Withdrawals Today</div>
        <div style="font-size:22px;font-weight:700;color:var(--red)"><?= money($withdrawToday) ?></div>
      </div>
      <div style="padding:14px;background:rgba(34,197,94,.08);border-radius:10px;border:1px solid rgba(34,197,94,.2)">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">Deposits This Month</div>
        <div style="font-size:22px;font-weight:700;color:var(--green)"><?= money($depositMonth) ?></div>
      </div>
      <div style="padding:14px;background:rgba(239,68,68,.08);border-radius:10px;border:1px solid rgba(239,68,68,.2)">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">Withdrawals This Month</div>
        <div style="font-size:22px;font-weight:700;color:var(--red)"><?= money($withdrawMonth) ?></div>
      </div>
    </div>
    <div style="margin-top:12px" class="grid-form-2">
      <a href="deposits.php?status=pending" style="padding:12px;background:rgba(251,191,36,.08);border-radius:10px;border:1px solid rgba(251,191,36,.2);text-decoration:none;display:block">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Pending Deposits</div>
        <div style="font-size:20px;font-weight:700;color:var(--ora)"><?= $pendingDep ?></div>
        <div style="font-size:11px;color:var(--acc);margin-top:2px">Click to review →</div>
      </a>
      <a href="withdrawals.php?status=pending" style="padding:12px;background:rgba(251,191,36,.08);border-radius:10px;border:1px solid rgba(251,191,36,.2);text-decoration:none;display:block">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Pending Withdrawals</div>
        <div style="font-size:20px;font-weight:700;color:var(--ora)"><?= $pendingWit ?></div>
        <div style="font-size:11px;color:var(--acc);margin-top:2px">Click to review →</div>
      </a>
    </div>
  </div>
</div>

</div><!-- /grid -->

<!-- Risk Audit Log -->
<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-clipboard-list"></i>Recent Risk Actions</h2><a href="audit_log.php" class="btn btn-sm btn-outline">Full Audit Log</a></div>
  <?php if(!$riskAudit): ?>
  <div class="empty"><i class="fa-solid fa-clipboard"></i><p>No risk events recorded.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table><thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Details</th></tr></thead><tbody>
  <?php foreach($riskAudit as $e): ?>
  <tr>
    <td class="tbl-sub"><?= date('d M H:i',strtotime($e->created_at)) ?></td>
    <td><?= e($e->admin_name) ?></td>
    <td><?= badge(strtolower(str_replace('_',' ',$e->action))) ?></td>
    <td class="tbl-sub"><?= e($e->details??'') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<?php if($pendingLev > 0): ?>
<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-sliders" style="color:var(--pur)"></i>Pending Leverage Requests</h2>
    <a href="leverage_requests.php" class="btn btn-sm btn-primary">Review All</a>
  </div>
  <?php
  $levReqs = dbRows("SELECT lr.*,c.first_name,c.last_name,c.email,c.mt5_login FROM crm_leverage_requests lr LEFT JOIN crm_clients c ON c.id=lr.client_id WHERE lr.status='pending' ORDER BY lr.created_at ASC LIMIT 10");
  if($levReqs): ?>
  <div class="table-wrap"><table><thead><tr><th>Date</th><th>Client</th><th>Current</th><th>Requested</th><th>Action</th></tr></thead><tbody>
  <?php foreach($levReqs as $lr): ?>
  <tr>
    <td class="tbl-sub"><?= date('d M Y',strtotime($lr->created_at)) ?></td>
    <td><a href="client_view.php?id=<?= $lr->client_id ?>" style="color:var(--acc)"><?= e($lr->first_name.' '.$lr->last_name) ?></a></td>
    <td>1:<?= $lr->current_leverage ?></td>
    <td class="fw-600" style="color:var(--pur)">1:<?= $lr->requested_leverage ?></td>
    <td><a href="leverage_requests.php" class="btn btn-xs btn-outline">Review</a></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
