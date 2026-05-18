<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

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

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
