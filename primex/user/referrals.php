<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$referrals = RankService::getDirectReferrals((int)$user->id);
$pageTitle   = 'My Referrals';
$pageSection = 'referrals';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-users" style="color:var(--acc);margin-right:8px"></i>My Referrals</h1>
    <p><?=count($referrals)?> direct referrals</p>
  </div>
</div>

<div class="card" style="margin-bottom:20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap">
  <div>
    <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:4px">Your Referral Link</div>
    <div style="font-size:13px;color:var(--fg3)">
      Share your link with new users so they appear here as your direct referrals.
    </div>
  </div>
  <div style="font-size:12px;color:var(--fg3)">Contact admin to get your referral link/code.</div>
</div>

<?php if($referrals): ?>
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Direct Referrals</h3></div>
  <table>
    <thead>
      <tr>
        <th>Name</th><th>Rank</th><th>Initial Deposit</th><th>Status</th><th>Counts Towards Your Rank?</th><th>Joined</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($referrals as $r): ?>
    <?php $countable = $r->is_active && ($r->current_rank > 0 || (float)$r->initial_deposit >= 500); ?>
    <tr>
      <td>
        <div style="font-weight:600"><?=e($r->first_name.' '.$r->last_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div>
      </td>
      <td>
        <?php if($r->current_rank > 0): ?>
          <span class="badge badge-primary">Rank <?=$r->current_rank?></span>
        <?php else: ?>
          <span class="badge badge-secondary">Unranked</span>
        <?php endif;?>
      </td>
      <td><?=money((float)$r->initial_deposit)?></td>
      <td><?=badge($r->is_active ? 'active' : 'inactive')?></td>
      <td>
        <?php if($countable): ?>
          <span class="badge badge-green"><i class="fa fa-check"></i> Yes</span>
        <?php else: ?>
          <span class="badge badge-secondary">No</span>
        <?php endif;?>
      </td>
      <td style="color:var(--fg3)"><?=date('d M Y', strtotime($r->joined_at))?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php else: ?>
<div class="card" style="text-align:center;padding:40px">
  <div style="font-size:40px;margin-bottom:12px;opacity:.4">👥</div>
  <h3 style="font-size:16px;margin-bottom:8px">No referrals yet</h3>
  <p style="color:var(--fg2);font-size:13px">Invite people to join PrimeX using your referral link to start earning.</p>
</div>
<?php endif;?>
<?php include __DIR__.'/_layout_end.php';?>
