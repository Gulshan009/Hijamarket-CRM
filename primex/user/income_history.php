<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$page    = max(1,(int)($_GET['page']??1));
$perPage = 20;
$offset  = ($page-1)*$perPage;

$total   = (int)pxVal("SELECT COUNT(*) FROM rank_income_payouts WHERE recipient_id=?", [$user->id]);
$history = pxRows("SELECT p.*, u.first_name, u.last_name FROM rank_income_payouts p
                   JOIN rank_user_profiles u ON u.id=p.trader_id
                   WHERE p.recipient_id=? ORDER BY p.created_at DESC LIMIT $perPage OFFSET $offset", [$user->id]);
$pages   = max(1,(int)ceil($total/$perPage));

$totalEarned = (float)pxVal("SELECT SUM(payout_amount) FROM rank_income_payouts WHERE recipient_id=?", [$user->id]);

$pageTitle   = 'Income History';
$pageSection = 'income';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-arrow-trend-up" style="color:var(--acc);margin-right:8px"></i>Income History</h1>
    <p><?=$total?> payouts — lifetime total: <strong><?=money($totalEarned)?></strong></p>
  </div>
</div>

<div class="tbl-wrap">
  <div class="tbl-head"><h3>Rank Commission Payouts</h3></div>
  <table>
    <thead>
      <tr>
        <th>From Trader</th><th>Upline Level</th><th>Entitled %</th>
        <th>Paid Below %</th><th>Effective %</th><th>Profit Base</th><th>You Received</th><th>Date</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($history as $p): ?>
    <tr>
      <td><?=e($p->first_name.' '.$p->last_name)?></td>
      <td><span class="badge badge-secondary">L<?=$p->upline_level?></span></td>
      <td style="color:var(--fg3)"><?=pct((float)$p->entitled_pct)?></td>
      <td style="color:var(--fg3)"><?=pct((float)$p->already_paid_pct)?></td>
      <td><strong><?=pct((float)$p->effective_pct)?></strong></td>
      <td style="color:var(--fg3)"><?=money((float)$p->profit_amount)?></td>
      <td><strong style="color:var(--green)"><?=money((float)$p->payout_amount)?></strong></td>
      <td style="color:var(--fg3);white-space:nowrap"><?=ago($p->created_at)?></td>
    </tr>
    <?php endforeach;?>
    <?php if(!$history):?>
    <tr><td colspan="8" style="text-align:center;color:var(--fg3);padding:30px">
      No income yet. Income is distributed when traders in your downline generate profit and admin approves the distribution.
    </td></tr>
    <?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>
<?php include __DIR__.'/_layout_end.php';?>
