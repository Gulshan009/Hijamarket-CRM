<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// Sub-IBs are IBs who signed up with this IB's referral code OR have parent_ib_id set
$subIbs = dbRows("SELECT i.*,
    (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS total_clients,
    (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS total_earned,
    (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.status='pending') AS pending_comm,
    (SELECT IFNULL(SUM(ic.lots),0)   FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade') AS total_lots
    FROM crm_ibs i WHERE i.parent_ib_id=? ORDER BY i.created_at DESC",[$ib->id]);

$totalSubIbs    = count($subIbs);
$totalSubClients= array_sum(array_column($subIbs,'total_clients'));
$totalSubEarned = array_sum(array_column($subIbs,'total_earned'));
$totalSubLots   = array_sum(array_column($subIbs,'total_lots'));

$pageTitle='Sub-IB Network'; $pageSection='sub_ibs';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-sitemap"></i>Sub-IB Network</h1>
    <div class="breadcrumb">IBs who registered under your referral code</div></div>
  <a href="<?= IB_BASE ?>/links.php" class="btn btn-primary"><i class="fa-solid fa-link"></i> Share IB Link</a>
</div>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:16px">
  <div class="stat-card"><div class="val"><?= $totalSubIbs ?></div><div class="lbl">Sub-IBs</div></div>
  <div class="stat-card green"><div class="val"><?= $totalSubClients ?></div><div class="lbl">Their Clients</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($totalSubLots,2) ?></div><div class="lbl">Their Lots</div></div>
  <div class="stat-card"><div class="val"><?= money($totalSubEarned) ?></div><div class="lbl">Their Commissions</div></div>
  <div class="stat-card orange"><div class="val"><?= e($ib->referral_code) ?></div><div class="lbl">Your IB Code</div></div>
</div>

<!-- IB Recruitment URL -->
<div class="card" style="margin-bottom:14px">
  <div class="card-header"><h2><i class="fa-solid fa-link"></i>Recruit Sub-IBs</h2></div>
  <div class="card-body">
    <?php $regUrl = IB_URL.'/register?parent='.urlencode($ib->referral_code); ?>
    <p style="font-size:13px;color:var(--muted);margin-bottom:10px">Share this link with other IB partners to recruit them under your network:</p>
    <div style="display:flex;gap:8px;align-items:center">
      <input type="text" value="<?= e($regUrl) ?>" class="form-control" id="ibRecruit" readonly style="font-family:monospace;font-size:12px">
      <button class="btn btn-primary" onclick="navigator.clipboard.writeText(document.getElementById('ibRecruit').value);this.textContent='Copied!'"><i class="fa-solid fa-copy"></i> Copy</button>
    </div>
  </div>
</div>

<!-- Sub-IB List -->
<div class="card">
  <div class="card-header"><h2>Sub-IB Partners (<?= $totalSubIbs ?>)</h2></div>
  <?php if(!$subIbs): ?>
    <div class="empty"><i class="fa-solid fa-sitemap"></i><p>No sub-IBs yet. Share your IB recruitment link to grow your network!</p></div>
  <?php else: ?>
  <table class="data-table">
    <thead><tr><th>Name</th><th>Email</th><th>Code</th><th>Status</th><th>Clients</th><th>Lots</th><th>Earned</th><th>Pending</th><th>Joined</th><th></th></tr></thead>
    <tbody>
    <?php foreach($subIbs as $s): ?>
    <tr>
      <td><strong><?= e($s->name) ?></strong></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($s->email) ?></td>
      <td><code style="background:var(--bor);padding:2px 6px;border-radius:4px;font-size:12px"><?= e($s->referral_code) ?></code></td>
      <td><?= badge($s->status) ?></td>
      <td><?= $s->total_clients ?></td>
      <td style="font-weight:600"><?= number_format((float)$s->total_lots,2) ?></td>
      <td class="text-green"><?= money($s->total_earned) ?></td>
      <td class="text-orange"><?= money($s->pending_comm) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($s->created_at) ?></td>
      <td><a href="sub_ib_view.php?id=<?= $s->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-magnifying-glass"></i> View</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
