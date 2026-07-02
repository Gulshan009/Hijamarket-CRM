<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// MT5 data — aggregate across all accounts
$clientAccounts = getClientAccounts($client->id);

// ── Hide MLM copy-trading MT5 accounts (managed via MLM portal only) ─────────
try {
    $mlmLogins = array_map('intval', array_column(
        dbRows(
            "SELECT mt5_login FROM mlm_system.mlm_mt5_accounts
             WHERE user_id = (SELECT id FROM mlm_system.mlm_users WHERE crm_client_id = ? LIMIT 1)",
            [$client->id]
        ),
        'mt5_login'
    ));
    if ($mlmLogins) {
        $clientAccounts = array_values(array_filter(
            $clientAccounts,
            fn($a) => !in_array((int)$a->mt5_login, $mlmLogins, true)
        ));
    }
} catch (\Throwable $e) {
    error_log('[CRM] MLM cross-db filter (dashboard) failed: ' . $e->getMessage());
}

$mt5All   = [];    // login => api data
$mt5      = [];    // primary account data (for backward compat)
$positions= [];    // all positions across all accounts
$aggBalance = 0; $aggEquity = 0; $aggFreeMargin = 0; $aggMarginLevel = 0;
foreach ($clientAccounts as $_acc) {
    $_login = (int)$_acc->mt5_login;
    $_data  = apiGet("/api/account/$_login") ?: [];
    $mt5All[$_login] = $_data;
    if ($_acc->is_primary) $mt5 = $_data;
    $aggBalance    += (float)($_data['balance']??0);
    $aggEquity     += (float)($_data['equity']??0);
    $aggFreeMargin += (float)($_data['freeMargin']??0);
    // positions
    $_posR = apiGet("/api/position/$_login");
    foreach (($_posR['positions']??[]) as $_p) {
        $_p['_mt5_login'] = $_login;
        $positions[] = $_p;
    }
}
if (!$mt5 && $client->mt5_login) $mt5 = apiGet("/api/account/{$client->mt5_login}") ?: [];

$pendingDep = dbCount("SELECT COUNT(*) FROM crm_deposits WHERE client_id=? AND status='pending'",[$client->id]);
$pendingWd  = dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=? AND status='pending'",[$client->id]);
$totalDep   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=? AND status='approved'",[$client->id]);
$totalWd    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE client_id=? AND status='approved'",[$client->id]);

// Balance history from approved deposits/withdrawals for the chart (last 30 days, daily net)
$chartDays = 30;
$chartLabels = $chartValues = [];
$running = 0;
$dailyDeps = dbRows(
    "SELECT DATE(created_at) AS d, SUM(amount) AS tot FROM crm_deposits WHERE client_id=? AND status='approved' AND created_at >= DATE_SUB(NOW(),INTERVAL ? DAY) GROUP BY DATE(created_at) ORDER BY d",
    [$client->id, $chartDays]
);
$dailyWds = dbRows(
    "SELECT DATE(created_at) AS d, SUM(amount) AS tot FROM crm_withdrawals WHERE client_id=? AND status='approved' AND created_at >= DATE_SUB(NOW(),INTERVAL ? DAY) GROUP BY DATE(created_at) ORDER BY d",
    [$client->id, $chartDays]
);
$depMap = []; foreach($dailyDeps as $dd) $depMap[$dd->d] = (float)$dd->tot;
$wdMap  = []; foreach($dailyWds  as $dw) $wdMap[$dw->d]  = (float)$dw->tot;
// Seed running balance from history before the window
$pastBalance = (float)dbVal(
    "SELECT COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount ELSE 0 END),0) - COALESCE((SELECT SUM(w.amount) FROM crm_withdrawals w WHERE w.client_id=? AND w.status='approved' AND w.created_at < DATE_SUB(NOW(),INTERVAL ? DAY)),0) FROM crm_deposits d WHERE d.client_id=? AND d.status='approved' AND d.created_at < DATE_SUB(NOW(),INTERVAL ? DAY)",
    [$client->id, $chartDays, $client->id, $chartDays]
);
$running = $pastBalance;
for ($i=$chartDays; $i>=0; $i--) {
    $d = date('Y-m-d', strtotime("-{$i} days"));
    $running += ($depMap[$d]??0) - ($wdMap[$d]??0);
    $chartLabels[] = date('d M', strtotime($d));
    $chartValues[] = round($running, 2);
}

// P&L from open positions
$floatPnL = 0;
foreach($positions as $pos) $floatPnL += (float)($pos['profit']??0);

// Pending leverage request
$pendingLevReq = dbRow("SELECT * FROM crm_leverage_requests WHERE client_id=? AND status='pending'",[$client->id]);

$recentDeps = dbRows("SELECT * FROM crm_deposits WHERE client_id=? ORDER BY created_at DESC LIMIT 5",[$client->id]);
$recentWds  = dbRows("SELECT * FROM crm_withdrawals WHERE client_id=? ORDER BY created_at DESC LIMIT 5",[$client->id]);
$notifications = dbRows("SELECT * FROM crm_notifications WHERE user_type='client' AND user_id=? ORDER BY created_at DESC LIMIT 8",[$client->id]);
// IB account check
$clientIb = dbRow("SELECT id,status,referral_code,commission_rate,total_commission,withdrawn_commission FROM crm_ibs WHERE (client_id=? AND client_id>0) OR (client_id=0 AND email=?) ORDER BY FIELD(status,'active','pending','suspended') LIMIT 1", [$client->id, $client->email]);

// Mark notifications read
dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='client' AND user_id=?",[$client->id]);

$welcomeMsg = dbVal("SELECT `value` FROM crm_settings WHERE `key`='welcome_message'") ?: '';

// Wallet balance
$walletBalance = 0.0;
try { $walletBalance = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [$client->id]) ?? 0); } catch (\Throwable $_e) {}

$pageTitle='Dashboard'; $pageSection='home';
ob_start(); ?>

<?php if($client->status==='pending'): ?>
<div class="alert alert-warning" style="margin-bottom:18px"><i class="fa-solid fa-clock"></i><strong>Account Pending:</strong> Your account is awaiting admin approval. This usually takes 1-2 business days.</div>
<?php endif; ?>
<?php if($client->kyc_status==='none'||$client->kyc_status==='rejected'): ?>
<div class="alert alert-info" style="margin-bottom:18px"><i class="fa-solid fa-id-card"></i><strong>KYC Required:</strong> Please <a href="documents.php" style="color:#fff;text-decoration:underline">upload your identity documents</a> to unlock full account features.</div>
<?php endif; ?>
<?php if($pendingLevReq): ?>
<div class="alert alert-warning" style="margin-bottom:18px"><i class="fa-solid fa-sliders"></i><strong>Leverage Request Pending:</strong> Your request for 1:<?= $pendingLevReq->requested_leverage ?> leverage is under review. <a href="leverage_request.php" style="color:#fff;text-decoration:underline">View status</a></div>
<?php endif; ?>
<?php if(empty($clientAccounts) && $client->status==='active'): ?>
<div class="alert alert-info" style="margin-bottom:18px"><i class="fa-solid fa-chart-column"></i><strong>No Trading Account:</strong> You don't have an MT5 account yet. <a href="trading_accounts.php" style="color:#fff;font-weight:600;text-decoration:underline">Open one now →</a></div>
<?php endif; ?>
<?php if(isset($clientIb) && $clientIb && $clientIb->status==='active'): ?>
<div style="background:rgba(224,144,40,0.08);border:1px solid rgba(224,144,40,0.25);border-radius:8px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;gap:12px">
  <i class="fa-solid fa-handshake" style="color:#e09028;font-size:18px;flex-shrink:0"></i>
  <div><strong style="color:#e09028">IB Account Active</strong> &nbsp;—&nbsp; <span style="font-size:13px;color:var(--fg2)">Referral code: <code><?= e($clientIb->referral_code) ?></code> &nbsp;|&nbsp; Earned: <?= money((float)$clientIb->total_commission) ?></span></div>
  <a href="ib_portal_access.php" class="btn btn-sm" style="margin-left:auto;background:#e09028;color:#fff;border:none">IB Portal →</a>
</div>
<?php endif; ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-gauge"></i>Welcome back, <?= e($client->first_name) ?>!</h1></div></div>

<?php include __DIR__.'/_onboarding_widget.php'; ?>

<!-- Stats -->
<div id="live-kpi-strip" class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px">
  <div class="stat-card green">
    <div class="val" id="live-balance"><?= $clientAccounts ? money($aggBalance) : '<span style="font-size:14px;color:var(--fg2)">Not linked</span>' ?></div>
    <div class="lbl">Total Balance<?= count($clientAccounts)>1?' ('.count($clientAccounts).' accts)':'' ?> <button onclick="pollLivePnl()" style="background:none;border:none;color:var(--fg2);cursor:pointer;font-size:10px;padding:0 2px" title="Refresh"><i class="fa-solid fa-arrows-rotate fa-xs" id="live-refresh-icon"></i></button></div>
  </div>
  <div class="stat-card" id="live-equity-card" style="border-top:3px solid <?= $aggEquity<$aggBalance?'#ef4444':'#10b981' ?>">
    <div class="val" id="live-equity"><?= $clientAccounts ? money($aggEquity) : '—' ?></div>
    <div class="lbl">Total Equity</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= count($positions) ?></div>
    <div class="lbl">Open Positions</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($totalDep) ?></div>
    <div class="lbl">Total Deposited</div>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($totalWd) ?></div>
    <div class="lbl">Total Withdrawn</div>
  </div>
  <div class="stat-card <?= $floatPnL>=0?'green':'red' ?>">
    <div class="val"><?= ($floatPnL>=0?'+':'').money($floatPnL) ?></div>
    <div class="lbl">Open P&amp;L</div>
  </div>
  <a href="wallet.php" class="stat-card" style="border-top:3px solid #10b981;text-decoration:none;cursor:pointer">
    <div class="val" style="color:#10b981"><?= money($walletBalance) ?></div>
    <div class="lbl">Wallet Balance</div>
  </a>
  <div class="stat-card purple">
    <div class="val"><?= badge($client->kyc_status) ?></div>
    <div class="lbl">KYC Status</div>
  </div>
</div>

<!-- Balance / Equity Chart -->
<?php if(!empty($clientAccounts) && (isset($mt5['balance'])||count($chartValues)>1)): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-area"></i>Balance History (30 Days)</h2>
    <div style="font-size:13px;color:var(--fg2)">Based on deposits &amp; withdrawals</div>
  </div>
  <div style="padding:10px"><canvas id="balChart" height="100"></canvas></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  const labels = <?= json_encode($chartLabels) ?>;
  const values = <?= json_encode($chartValues) ?>;
  const ctx = document.getElementById('balChart').getContext('2d');
  const grad = ctx.createLinearGradient(0,0,0,200);
  grad.addColorStop(0,'rgba(108,140,255,0.35)');
  grad.addColorStop(1,'rgba(108,140,255,0)');
  new Chart(ctx,{
    type:'line',
    data:{
      labels,
      datasets:[{
        label:'Balance ($)',
        data:values,
        borderColor:'#6c8cff',
        backgroundColor:grad,
        fill:true,
        tension:0.35,
        pointRadius:2,
        pointHoverRadius:5,
        borderWidth:2,
      }]
    },
    options:{
      responsive:true,
      interaction:{intersect:false,mode:'index'},
      plugins:{legend:{display:false},tooltip:{callbacks:{label:ctx=>'$ '+ctx.parsed.y.toLocaleString('en',{minimumFractionDigits:2})}}},
      scales:{
        x:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'#8899bb',font:{size:11},maxTicksLimit:10}},
        y:{grid:{color:'rgba(255,255,255,.04)'},ticks:{color:'#8899bb',font:{size:11},callback:v=>'$'+v.toLocaleString()}}
      }
    }
  });
})();
</script>
<?php endif; ?>

<div class="grid-2">

<!-- Quick Actions -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-bolt"></i>Quick Actions</h2></div>
  <div class="grid-form-2" style="padding:4px">
    <a href="deposit.php"          class="btn btn-primary"  style="text-align:center;padding:18px"><i class="fa-solid fa-download" style="display:block;font-size:24px;margin-bottom:6px"></i>Deposit</a>
    <a href="withdrawal.php"       class="btn btn-warning"  style="text-align:center;padding:18px"><i class="fa-solid fa-upload" style="display:block;font-size:24px;margin-bottom:6px"></i>Withdraw</a>
    <a href="wallet.php"           class="btn btn-outline"  style="text-align:center;padding:18px;border-color:#10b981;color:#10b981"><i class="fa-solid fa-wallet" style="display:block;font-size:24px;margin-bottom:6px"></i>My Wallet<?php if($walletBalance>0): ?><br><small style="font-size:10px;opacity:.8"><?= money($walletBalance) ?></small><?php endif; ?></a>
    <a href="documents.php"        class="btn btn-outline"  style="text-align:center;padding:18px"><i class="fa-solid fa-id-card-clip" style="display:block;font-size:24px;margin-bottom:6px"></i>Upload KYC</a>
    <a href="support.php"          class="btn btn-outline"  style="text-align:center;padding:18px"><i class="fa-solid fa-headset" style="display:block;font-size:24px;margin-bottom:6px"></i>Support</a>
    <a href="mt5_password.php"     class="btn btn-outline"  style="text-align:center;padding:14px"><i class="fa-solid fa-key" style="display:block;font-size:20px;margin-bottom:4px"></i><span style="font-size:12px">MT5 Password</span></a>
    <a href="leverage_request.php" class="btn btn-outline"  style="text-align:center;padding:14px"><i class="fa-solid fa-sliders" style="display:block;font-size:20px;margin-bottom:4px"></i><span style="font-size:12px">Change Leverage</span></a>
    <a href="trading_accounts.php" class="btn btn-outline"  style="text-align:center;padding:14px"><i class="fa-solid fa-chart-column" style="display:block;font-size:20px;margin-bottom:4px"></i><span style="font-size:12px">Trading Accounts</span></a>
    <?php if(isset($clientIb)&&$clientIb&&$clientIb->status==='active'): ?>
    <a href="ib_portal_access.php" class="btn btn-outline"  style="text-align:center;padding:14px;color:#e09028;border-color:rgba(224,144,40,0.3)"><i class="fa-solid fa-handshake" style="display:block;font-size:20px;margin-bottom:4px;color:#e09028"></i><span style="font-size:12px">IB Portal</span></a>
    <?php else: ?>
    <a href="ib_apply.php"         class="btn btn-outline"  style="text-align:center;padding:14px"><i class="fa-solid fa-handshake" style="display:block;font-size:20px;margin-bottom:4px"></i><span style="font-size:12px">Become an IB</span></a>
    <?php endif; ?>
  </div>
</div>

<!-- Account Info -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Account Info</h2></div>
  <div class="info-table">
    <?php foreach($clientAccounts as $_acc):
      $_d = $mt5All[(int)$_acc->mt5_login] ?? [];
    ?>
    <div class="info-row" style="border-top:1px solid var(--bor);padding-top:8px;margin-top:4px">
      <div class="info-key">MT5 #<?= $_acc->mt5_login ?><?= $_acc->is_primary?' ⭐':'' ?></div>
      <div class="info-val">
        <?= money((float)($_d['balance']??0)) ?>
        &nbsp;|&nbsp; 1:<?= $_d['leverage']??'—' ?>
        <?php if($_acc->label): ?><small style="color:var(--fg2)">(<?= e($_acc->label) ?>)</small><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if(empty($clientAccounts)): ?>
    <div class="info-row"><div class="info-key">MT5 Login</div><div class="info-val">—</div></div>
    <?php endif; ?>
    <div class="info-row"><div class="info-key">Account Status</div><div class="info-val"><?= badge($client->status) ?></div></div>
  </div>
</div>

<!-- Recent Deposits -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-download"></i>Recent Deposits</h2><a href="transactions.php?type=deposit" class="btn btn-sm btn-outline">View All</a></div>
  <?php if(!$recentDeps): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposits yet.</p></div><?php else: ?>
  <table><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Status</th></tr></thead><tbody>
  <?php foreach($recentDeps as $d): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y',strtotime($d->created_at)) ?></td>
    <td class="text-green" style="font-weight:600"><?= money($d->amount) ?></td>
    <td style="font-size:12px"><?= e($d->method??'—') ?></td>
    <td><?= badge($d->status) ?></td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Notifications -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-bell"></i>Notifications</h2></div>
  <?php if(!$notifications): ?><div class="empty"><i class="fa-solid fa-bell"></i><p>No notifications.</p></div><?php else: ?>
  <?php foreach($notifications as $n): ?>
  <div style="padding:10px 16px;border-bottom:1px solid var(--bor);display:flex;gap:10px">
    <i class="fa-solid fa-circle-dot" style="color:var(--acc);font-size:8px;margin-top:6px;flex-shrink:0"></i>
    <div>
      <div style="font-weight:600;font-size:13px"><?= e($n->title) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= e($n->message) ?></div>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px"><?= date('d M Y H:i',strtotime($n->created_at)) ?></div>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>

</div>

<?php if($clientAccounts): ?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _liveTimer = null;
var _pollActive = false;

function fmtM(n){var v=parseFloat(n)||0;return(v<0?'-$':'$')+Math.abs(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}

function pollLivePnl() {
  if (_pollActive) return;
  _pollActive = true;
  var icon = document.getElementById('live-refresh-icon');
  if(icon) icon.classList.add('fa-spin');
  // Use our IB MT5 bulk endpoint
  var logins = <?= json_encode(array_map(fn($a)=>(int)$a->mt5_login, array_filter($clientAccounts,fn($a)=>$a->mt5_login>0))) ?>;
  if (!logins.length) { _pollActive=false; return; }
  fetch('<?= USER_BASE ?>/ajax_ct_chart.php?action=live_pnl&logins='+logins.join(','))
    .then(r=>r.json())
    .then(function(d){
      var totalBal=0, totalEq=0;
      logins.forEach(function(l){ if(d[l]){totalBal+=parseFloat(d[l].balance||0);totalEq+=parseFloat(d[l].equity||0);} });
      var balEl=document.getElementById('live-balance'), eqEl=document.getElementById('live-equity'), eqCard=document.getElementById('live-equity-card');
      if(balEl) balEl.textContent=fmtM(totalBal);
      if(eqEl)  eqEl.textContent=fmtM(totalEq);
      if(eqCard) eqCard.style.borderTopColor=totalEq>=totalBal?'#10b981':'#ef4444';
    })
    .catch(function(){})
    .finally(function(){ _pollActive=false; var ic=document.getElementById('live-refresh-icon'); if(ic)ic.classList.remove('fa-spin'); });
}

// Auto-poll every 60s
_liveTimer = setInterval(pollLivePnl, 60000);
// Initial poll after 2 seconds (let page finish loading)
setTimeout(pollLivePnl, 2000);
</script>
<?php endif; ?>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
