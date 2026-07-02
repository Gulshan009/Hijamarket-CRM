<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── Commission structure popup (one-time, shown on first login after approval) ──
$showCommissionPopup = false;
$popupGlobalRate    = 0.0;
$popupIbGroupRates  = [];
$popupGlobalRates   = [];
try {
    $popupFlag = (int)dbVal("SELECT show_commission_popup FROM crm_ibs WHERE id=?", [$ib->id]);
    if ($popupFlag) {
        $showCommissionPopup = true;
        $popupGlobalRate    = (float)dbVal("SELECT global_lot_rate FROM crm_ibs WHERE id=?", [$ib->id]);
        $popupIbGroupRates  = dbRows("SELECT mt5_group, level, lot_rate FROM crm_ib_group_rates WHERE ib_id=? AND lot_rate>0 ORDER BY mt5_group, level", [$ib->id]);
        $popupGlobalRates   = dbRows("SELECT mt5_group, level, lot_rate FROM crm_lot_commission_rates ORDER BY mt5_group, level");
        // Clear the flag — popup is shown only once
        dbAffect("UPDATE crm_ibs SET show_commission_popup=0 WHERE id=?", [$ib->id]);
    }
} catch (\Throwable $_pe) { /* column may not exist yet — safe to skip */ }

$totalClients  = dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?",[$ib->id]);
$activeClients = dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=? AND status='active'",[$ib->id]);
$totalEarned   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$ib->id]);
$pendingComm   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$ib->id]);
$paidComm      = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='paid'",[$ib->id]);
$thisMonth     = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())",[$ib->id]);

$recentComms   = dbRows("SELECT ic.*,c.first_name,c.last_name FROM crm_ib_commissions ic LEFT JOIN crm_clients c ON c.id=ic.client_id WHERE ic.ib_id=? ORDER BY ic.created_at DESC LIMIT 8",[$ib->id]);
$recentClients = dbRows("SELECT * FROM crm_clients WHERE ib_id=? ORDER BY created_at DESC LIMIT 6",[$ib->id]);
$pendingWd     = dbCount("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE ib_id=? AND status='pending'",[$ib->id]);

// Client financial totals from CRM DB (full IB tree)
$ibTreeStmt = $crm_db->prepare("
    WITH RECURSIVE ib_tree AS (
        SELECT id FROM crm_ibs WHERE id = :ibid
        UNION ALL
        SELECT i.id FROM crm_ibs i JOIN ib_tree t ON i.parent_ib_id = t.id
    )
    SELECT id FROM ib_tree");
$ibTreeStmt->execute([':ibid' => $ib->id]);
$allTreeIbIds = array_column($ibTreeStmt->fetchAll(PDO::FETCH_ASSOC), 'id');
if ($allTreeIbIds) {
    $tph = implode(',', array_map('intval', $allTreeIbIds));
    $clientDeposits    = (float)dbVal("SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id IN($tph) AND d.status='approved'");
    $clientWithdrawals = (float)dbVal("SELECT COALESCE(SUM(w.amount),0) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id IN($tph) AND w.status='approved'");
} else {
    $clientDeposits    = (float)dbVal("SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id=? AND d.status='approved'",[$ib->id]);
    $clientWithdrawals = (float)dbVal("SELECT COALESCE(SUM(w.amount),0) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id=? AND w.status='approved'",[$ib->id]);
}
$mt5AccountCount   = (int)dbVal("SELECT COUNT(DISTINCT ca.mt5_login) FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id WHERE c.ib_id=? AND ca.mt5_login>0 AND ca.status='active'",[$ib->id]);

// Notifications
dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='ib' AND user_id=?",[$ib->id]);

$pageTitle='IB Dashboard'; $pageSection='home';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-gauge"></i>Partner Dashboard</h1><div style="font-size:13px;color:var(--fg2)">Code: <code><?= e($ib->referral_code) ?></code></div></div>
  <a href="links.php" class="btn btn-primary"><i class="fa-solid fa-link"></i> My Referral Link</a>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px">
  <div class="stat-card"><div class="val"><?= $totalClients ?></div><div class="lbl">Total Clients</div></div>
  <div class="stat-card green"><div class="val"><?= $activeClients ?></div><div class="lbl">Active Clients</div></div>
  <div class="stat-card green"><div class="val"><?= money($clientDeposits) ?></div><div class="lbl">Network Deposits</div></div>
  <div class="stat-card orange"><div class="val"><?= money($clientWithdrawals) ?></div><div class="lbl">Network Withdrawals</div></div>
  <div class="stat-card purple"><div class="val"><?= money($totalEarned) ?></div><div class="lbl">Total Earned</div></div>
  <div class="stat-card orange"><div class="val"><?= money($pendingComm) ?></div><div class="lbl">Pending Commission</div></div>
  <div class="stat-card purple"><div class="val"><?= money($thisMonth) ?></div><div class="lbl">This Month</div></div>
  <div class="stat-card <?= $pendingWd?'orange':'' ?>"><div class="val"><?= $pendingWd ?></div><div class="lbl">Pending Withdrawals</div></div>
</div>

<!-- MT5 Live Stats (loaded asynchronously) -->
<?php if($mt5AccountCount > 0): ?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px" id="mt5-stats-grid">
  <div class="stat-card blue" id="mt5-balance-card">
    <div class="val" id="mt5-balance"><span class="mt5-spin"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.9rem"></i></span></div>
    <div class="lbl">Clients' MT5 Balance</div>
  </div>
  <div class="stat-card blue" id="mt5-equity-card">
    <div class="val" id="mt5-equity"><span class="mt5-spin"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.9rem"></i></span></div>
    <div class="lbl">Clients' MT5 Equity</div>
  </div>
  <div class="stat-card" id="mt5-margin-card">
    <div class="val" id="mt5-margin"><span class="mt5-spin"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.9rem"></i></span></div>
    <div class="lbl">Used Margin</div>
  </div>
  <div class="stat-card" id="mt5-positions-card">
    <div class="val" id="mt5-positions"><span class="mt5-spin"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.9rem"></i></span></div>
    <div class="lbl">Open Positions</div>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  function fmt(n){return'$'+n.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}
  fetch('<?= IB_BASE ?>/ajax_mt5_stats.php')
    .then(r=>r.json())
    .then(d=>{
      document.getElementById('mt5-balance').textContent   = fmt(d.balance);
      document.getElementById('mt5-equity').textContent    = fmt(d.equity);
      document.getElementById('mt5-margin').textContent    = fmt(d.margin);
      document.getElementById('mt5-positions').textContent = d.open_positions;
      if(d.errors>0&&d.accounts_fetched<d.accounts_total){
        var note=document.createElement('div');
        note.style.cssText='font-size:.72rem;color:var(--fg3);text-align:center;margin-top:-10px;margin-bottom:12px';
        note.textContent='MT5 data: '+d.accounts_fetched+'/'+d.accounts_total+' accounts loaded';
        document.getElementById('mt5-stats-grid').after(note);
      }
    })
    .catch(()=>{
      ['mt5-balance','mt5-equity','mt5-margin','mt5-positions'].forEach(function(id){
        document.getElementById(id).innerHTML='<span style="font-size:.8rem;color:var(--fg3)">N/A</span>';
      });
    });
})();
</script>
<?php endif; ?>

<div class="grid-2col">

<!-- Recent Commissions -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-percent"></i>Recent Commissions</h2><a href="commissions.php" class="btn btn-sm btn-outline">All</a></div>
  <?php if(!$recentComms): ?>
  <div class="empty"><i class="fa-solid fa-percent"></i><p>No commissions yet.<br>Start referring clients to earn!</p></div>
  <?php else: ?>
  <table><thead><tr><th>Date</th><th>Client</th><th>Amount</th><th>Status</th></tr></thead><tbody>
  <?php foreach($recentComms as $c): ?><tr>
    <td class="tbl-sub"><?= date('d M Y',strtotime($c->created_at)) ?></td>
    <td><?= e($c->first_name.' '.$c->last_name) ?></td>
    <td class="text-green fw-600"><?= money($c->amount) ?></td>
    <td><?= badge($c->status) ?></td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Recent Clients -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-users"></i>Recent Referrals</h2><a href="clients.php" class="btn btn-sm btn-outline">All</a></div>
  <?php if(!$recentClients): ?>
  <div class="empty"><i class="fa-solid fa-user-plus"></i><p>No clients yet. Share your referral link!</p></div>
  <?php else: ?>
  <table><thead><tr><th>Name</th><th>Country</th><th>Status</th><th>Joined</th></tr></thead><tbody>
  <?php foreach($recentClients as $c): ?><tr>
    <td class="fw-500"><?= e($c->first_name.' '.$c->last_name) ?></td>
    <td class="tbl-sub"><?= e($c->country??'—') ?></td>
    <td><?= badge($c->status) ?></td>
    <td class="tbl-sub"><?= date('d M Y',strtotime($c->created_at)) ?></td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Quick Actions -->
<div class="card" style="grid-column:1/-1">
  <div class="card-header"><h2><i class="fa-solid fa-bolt"></i>Quick Actions</h2></div>
  <div class="quick-action-grid">
    <a href="links.php"       class="quick-action"><i class="fa-solid fa-link"></i>Referral Link</a>
    <a href="commissions.php" class="quick-action"><i class="fa-solid fa-money-bill-trend-up"></i>Commissions</a>
    <a href="withdrawal.php"  class="quick-action primary"><i class="fa-solid fa-money-bill-transfer"></i>Withdraw</a>
    <a href="clients.php"     class="quick-action"><i class="fa-solid fa-users"></i>My Clients</a>
  </div>
</div>

</div>

<?php if ($showCommissionPopup): ?>
<!-- ── Commission Structure Welcome Popup ─────────────────────────────────── -->
<div id="ib-comm-popup-overlay" style="position:fixed;inset:0;background:rgba(0,0,0,.65);backdrop-filter:blur(4px);z-index:9999;display:flex;align-items:center;justify-content:center;padding:16px" onclick="if(event.target===this)this.remove()">
  <div style="background:var(--bg2);border:1px solid var(--bor);border-radius:16px;max-width:660px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 24px 64px rgba(0,0,0,.55);animation:ibPopupIn .25s ease">

    <!-- Header -->
    <div style="padding:22px 26px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:flex-start;gap:14px">
      <div style="width:46px;height:46px;border-radius:12px;background:rgba(224,144,40,.15);border:1px solid rgba(224,144,40,.3);display:flex;align-items:center;justify-content:center;flex-shrink:0">
        <i class="fa-solid fa-handshake" style="color:#e09028;font-size:20px"></i>
      </div>
      <div style="flex:1">
        <div style="font-size:17px;font-weight:700;color:var(--fg);margin-bottom:3px">Welcome to the IB Program, <?= e($ib->name) ?>!</div>
        <div style="font-size:13px;color:var(--fg2)">Your partner account has been approved. Here&rsquo;s your commission structure.</div>
      </div>
      <button onclick="document.getElementById('ib-comm-popup-overlay').remove()" style="background:none;border:none;color:var(--fg2);cursor:pointer;font-size:18px;padding:4px;flex-shrink:0;line-height:1" title="Close">&times;</button>
    </div>

    <!-- Referral Code -->
    <div style="margin:16px 26px 0;padding:12px 16px;background:rgba(224,144,40,.08);border:1px solid rgba(224,144,40,.25);border-radius:10px;display:flex;align-items:center;gap:12px">
      <i class="fa-solid fa-link" style="color:#e09028;flex-shrink:0"></i>
      <div style="flex:1">
        <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">Your Referral Code</div>
        <div style="font-size:17px;font-weight:700;font-family:monospace;color:#e09028;letter-spacing:3px"><?= e($ib->referral_code) ?></div>
      </div>
      <button id="ib-copy-ref-btn" onclick="ibCopyRef()" style="background:rgba(224,144,40,.15);border:1px solid rgba(224,144,40,.3);color:#e09028;border-radius:7px;padding:6px 14px;cursor:pointer;font-size:12px;font-weight:600;white-space:nowrap">
        <i class="fa-solid fa-copy"></i> Copy
      </button>
    </div>

    <!-- Commission Rates -->
    <div style="padding:18px 26px 22px">
      <div style="font-size:12px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.6px;margin-bottom:12px">
        <i class="fa-solid fa-percent" style="color:var(--acc);margin-right:5px"></i>Your Commission Structure
      </div>

      <?php if ($popupIbGroupRates): ?>
      <!-- IB-specific group overrides (personalised) -->
      <div style="font-size:12px;color:#10b981;font-weight:600;margin-bottom:8px"><i class="fa-solid fa-star" style="margin-right:4px"></i>Your personal rates (override the standard grid)</div>
      <div style="border:1px solid var(--bor);border-radius:10px;overflow:hidden;margin-bottom:14px">
        <table style="width:100%;border-collapse:collapse;font-size:13px">
          <thead><tr style="background:var(--bg)">
            <th style="padding:8px 12px;text-align:left;color:var(--fg2);font-weight:600">MT5 Group</th>
            <th style="padding:8px 12px;text-align:center;color:var(--fg2);font-weight:600">Level</th>
            <th style="padding:8px 12px;text-align:right;color:var(--fg2);font-weight:600">Rate / Lot</th>
          </tr></thead>
          <tbody>
          <?php foreach ($popupIbGroupRates as $pr): ?>
          <tr style="border-top:1px solid var(--bor)">
            <td style="padding:8px 12px;font-family:monospace"><?= e($pr->mt5_group) ?></td>
            <td style="padding:8px 12px;text-align:center">L<?= (int)$pr->level ?></td>
            <td style="padding:8px 12px;text-align:right;font-weight:700;color:#10b981">$<?= number_format((float)$pr->lot_rate, 4) ?>/lot</td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <?php if ($popupGlobalRate > 0): ?>
      <!-- Global IB flat rate -->
      <div style="padding:12px 16px;background:rgba(16,185,129,.08);border:1px solid rgba(16,185,129,.25);border-radius:10px;margin-bottom:14px;display:flex;align-items:center;gap:12px">
        <i class="fa-solid fa-circle-dollar-to-slot" style="color:#10b981;font-size:20px;flex-shrink:0"></i>
        <div>
          <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Your Flat Commission Rate</div>
          <div style="font-size:20px;font-weight:800;color:#10b981">$<?= number_format($popupGlobalRate, 4) ?> <span style="font-size:13px;font-weight:400;color:var(--fg2)">per lot traded by your clients</span></div>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($popupGlobalRates): ?>
      <!-- Standard global rate grid -->
      <?php if ($popupIbGroupRates || $popupGlobalRate > 0): ?>
      <div style="font-size:12px;color:var(--fg2);font-weight:600;margin-bottom:8px"><i class="fa-solid fa-table" style="margin-right:4px"></i>Standard rate grid (applies where no personal override is set)</div>
      <?php else: ?>
      <div style="font-size:12px;color:var(--fg2);font-weight:600;margin-bottom:8px"><i class="fa-solid fa-table" style="margin-right:4px"></i>Standard commission rates</div>
      <?php endif; ?>
      <div style="border:1px solid var(--bor);border-radius:10px;overflow:hidden;margin-bottom:14px">
        <table style="width:100%;border-collapse:collapse;font-size:13px">
          <thead><tr style="background:var(--bg)">
            <th style="padding:8px 12px;text-align:left;color:var(--fg2);font-weight:600">MT5 Group</th>
            <th style="padding:8px 12px;text-align:center;color:var(--fg2);font-weight:600">Level</th>
            <th style="padding:8px 12px;text-align:right;color:var(--fg2);font-weight:600">Rate / Lot</th>
          </tr></thead>
          <tbody>
          <?php foreach ($popupGlobalRates as $pr): ?>
          <tr style="border-top:1px solid var(--bor)">
            <td style="padding:8px 12px;font-family:monospace"><?= e($pr->mt5_group) ?></td>
            <td style="padding:8px 12px;text-align:center">L<?= (int)$pr->level ?></td>
            <td style="padding:8px 12px;text-align:right;font-weight:600;color:var(--fg)"><?php if((float)$pr->lot_rate > 0): ?>$<?= number_format((float)$pr->lot_rate, 4) ?>/lot<?php else: ?><span style="color:var(--fg2)">—</span><?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php elseif (!$popupIbGroupRates && !$popupGlobalRate): ?>
      <!-- No rates configured yet -->
      <div style="padding:14px 16px;background:var(--glass);border:1px solid var(--bor);border-radius:10px;margin-bottom:14px;text-align:center;color:var(--fg2);font-size:13px">
        <i class="fa-solid fa-circle-info" style="margin-right:6px"></i>
        Your personalised commission rates will be shared with you by the team shortly.
      </div>
      <?php endif; ?>

      <!-- CTA buttons -->
      <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:4px">
        <a href="<?= IB_BASE ?>/links" class="btn btn-primary" style="flex:1;text-align:center;min-width:130px">
          <i class="fa-solid fa-link"></i> Get Referral Link
        </a>
        <a href="<?= IB_BASE ?>/commission_calculator" class="btn btn-outline" style="flex:1;text-align:center;min-width:130px">
          <i class="fa-solid fa-calculator"></i> Calculator
        </a>
        <button onclick="document.getElementById('ib-comm-popup-overlay').remove()" class="btn btn-outline" style="flex:1;min-width:130px">
          <i class="fa-solid fa-check"></i> Got it
        </button>
      </div>
    </div>
  </div>
</div>
<style>@keyframes ibPopupIn{from{opacity:0;transform:translateY(12px) scale(.97)}to{opacity:1;transform:none}}</style>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function ibCopyRef() {
    var code = '<?= e($ib->referral_code) ?>';
    var btn  = document.getElementById('ib-copy-ref-btn');
    var orig = btn ? btn.innerHTML : '';
    function flash() { if (btn) { btn.innerHTML = '<i class="fa-solid fa-check"></i> Copied!'; setTimeout(function(){ btn.innerHTML = orig; }, 1600); } }
    if (navigator.clipboard) { navigator.clipboard.writeText(code).then(flash).catch(function(){}); }
    else { var t=document.createElement('textarea');t.value=code;document.body.appendChild(t);t.select();try{document.execCommand('copy');}catch(e){}t.remove();flash(); }
}
</script>
<?php endif; ?>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
