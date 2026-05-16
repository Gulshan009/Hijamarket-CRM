<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$uplineChain = RankService::getUplineChain((int)$user->id, PX_MAX_RANK);

$pageTitle   = 'Rank Tree';
$pageSection = 'tree';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-sitemap" style="color:var(--acc);margin-right:8px"></i>Rank Tree</h1>
    <p>Your upline chain (max <?=PX_MAX_RANK?> levels) — shows who earns differential commissions from your trades</p>
  </div>
</div>

<!-- You (bottom of chain) -->
<div class="card" style="margin-bottom:10px;border-color:var(--bor-acc);background:rgba(108,140,255,.04)">
  <div style="display:flex;align-items:center;gap:14px">
    <div style="width:44px;height:44px;background:linear-gradient(135deg,var(--acc),var(--pur));border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:18px;color:#fff;flex-shrink:0">
      <i class="fa fa-user"></i>
    </div>
    <div>
      <div style="font-size:15px;font-weight:700"><?=e($user->first_name.' '.$user->last_name)?> <span style="font-size:12px;color:var(--fg3)">(You)</span></div>
      <div style="font-size:12px;color:var(--fg3)">
        <?=RankService::rankLabel((int)$user->current_rank)?>
        &nbsp;|&nbsp; Earns: <?=pct(RankService::commissionPct((int)$user->current_rank))?> on own trades
      </div>
    </div>
    <div style="margin-left:auto"><span class="badge badge-primary">Level 0 (You)</span></div>
  </div>
</div>

<?php if($uplineChain): ?>
<div style="text-align:center;color:var(--fg3);font-size:12px;margin:6px 0"><i class="fa fa-arrow-up"></i> Upline Chain</div>

<?php foreach($uplineChain as $u): ?>
<div class="card" style="margin-bottom:10px;<?=!$u->is_active?'opacity:.55;':'';?>">
  <div style="display:flex;align-items:center;gap:14px">
    <span class="badge badge-secondary" style="width:32px;text-align:center;flex-shrink:0">L<?=$u->level?></span>
    <div style="width:40px;height:40px;background:rgba(108,140,255,.12);border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:15px;color:var(--acc);flex-shrink:0">
      <i class="fa fa-user"></i>
    </div>
    <div style="flex:1">
      <div style="font-size:14px;font-weight:600"><?=e($u->name)?></div>
      <div style="font-size:12px;color:var(--fg3)">
        <?=RankService::rankLabel($u->rank)?>
        &nbsp;|&nbsp; Commission: <?=pct(RankService::commissionPct($u->rank))?>
        <?php if(!$u->is_active):?> &nbsp;<span class="badge badge-secondary" style="font-size:10px">Inactive</span><?php endif;?>
      </div>
    </div>
    <div style="text-align:right;font-size:12px;color:var(--fg3)">
      <?php
      // Show differential info
      $levelBelow = $u->level > 1 ? $uplineChain[$u->level-2] : null;
      $prevPct = $levelBelow ? RankService::commissionPct($levelBelow->rank) : 0;
      $myPct   = RankService::commissionPct($u->rank);
      $effPct  = max(0, $myPct - $prevPct);
      ?>
      <div>Effective: <strong style="color:var(--acc)"><?=pct($effPct)?></strong></div>
      <div style="color:var(--fg3)">(<?=pct($myPct)?> − <?=pct($prevPct)?> below)</div>
    </div>
  </div>
</div>
<?php endforeach;?>

<div class="card" style="margin-top:16px;background:rgba(255,255,255,.02)">
  <h4 style="font-size:13px;font-weight:600;margin-bottom:10px"><i class="fa fa-circle-info" style="color:var(--acc)"></i> How Differential Commissions Work</h4>
  <p style="color:var(--fg2);font-size:13px;line-height:1.7">
    When you generate profit, it cascades UP this chain. Each upline member earns only the
    <strong>increment above</strong> what was already paid to someone below them — this prevents double-dipping.
    For example: if your direct referrer (L1) is Rank 3 (30%), they earn 30%.
    Their referrer (L2) at Rank 5 (50%) earns only 50%−30% = 20%.
  </p>
</div>

<?php else: ?>
<div class="card" style="text-align:center;padding:40px">
  <div style="font-size:40px;margin-bottom:12px;opacity:.4">🌳</div>
  <h3 style="font-size:16px;margin-bottom:8px">You are at the top of the chain</h3>
  <p style="color:var(--fg2);font-size:13px">No one referred you. You are a root node in the PrimeX network.</p>
</div>
<?php endif;?>
<?php include __DIR__.'/_layout_end.php';?>
