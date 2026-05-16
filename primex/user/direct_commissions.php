<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$comms = pxRows("SELECT dc.*, u.first_name, u.last_name, u.email
                  FROM rank_direct_commissions dc
                  JOIN rank_user_profiles u ON u.id=dc.referee_id
                  WHERE dc.referrer_id=? ORDER BY dc.paid_at DESC", [$user->id]);
$totalComm = (float)pxVal("SELECT SUM(commission) FROM rank_direct_commissions WHERE referrer_id=?", [$user->id]);

$pageTitle   = 'Direct Commissions';
$pageSection = 'directcomm';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-handshake" style="color:var(--acc);margin-right:8px"></i>Direct Commissions</h1>
    <p>5% bonuses when your direct referrals make their initial deposit</p>
  </div>
</div>

<?php if($comms): ?>
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr));margin-bottom:20px">
  <div class="stat-card">
    <div class="label">Total Earned</div>
    <div class="value"><?=money($totalComm)?></div>
    <div class="sub">Lifetime direct commissions</div>
  </div>
  <div class="stat-card">
    <div class="label">Paying Referrals</div>
    <div class="value"><?=count($comms)?></div>
  </div>
</div>
<?php endif;?>

<div class="tbl-wrap">
  <div class="tbl-head"><h3>Direct Commission History</h3></div>
  <table>
    <thead>
      <tr><th>Referral</th><th>Deposit Amount</th><th>Commission Rate</th><th>Commission Earned</th><th>Date</th></tr>
    </thead>
    <tbody>
    <?php foreach($comms as $c): ?>
    <tr>
      <td>
        <div style="font-weight:600"><?=e($c->first_name.' '.$c->last_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($c->email)?></div>
      </td>
      <td><?=money((float)$c->deposit_amount)?></td>
      <td><?=pct((float)$c->commission_pct)?></td>
      <td><strong style="color:var(--green)"><?=money((float)$c->commission)?></strong></td>
      <td style="color:var(--fg3)"><?=ago($c->paid_at)?></td>
    </tr>
    <?php endforeach;?>
    <?php if(!$comms):?>
    <tr><td colspan="5" style="text-align:center;color:var(--fg3);padding:30px">
      No direct commissions yet. You earn <?=pxSetting('direct_commission_pct','5')?>% when a direct referral makes their initial deposit.
    </td></tr>
    <?php endif;?>
    </tbody>
  </table>
</div>
<?php include __DIR__.'/_layout_end.php';?>
