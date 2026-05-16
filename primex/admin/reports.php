<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Reports';
$pageSection = 'reports';

// ── CSV export ─────────────────────────────────────────────────────────────
$export = $_GET['export'] ?? '';
if ($export) {
    header('Content-Type: text/csv; charset=utf-8');
    $fn = 'primex_'.preg_replace('/[^a-z0-9_]/','',$export).'_'.date('Ymd').'.csv';
    header('Content-Disposition: attachment; filename="'.$fn.'"');
    $out = fopen('php://output', 'w');

    if ($export === 'top_earners') {
        fputcsv($out, ['User ID','Name','Email','Current Rank','Total Earned','Total Withdrawn','Wallet Balance','Direct Commissions','Joined']);
        $rows = pxRows("SELECT id,first_name,last_name,email,current_rank,total_profit_earned,total_withdrawn,withdrawal_wallet,direct_commissions_earned,joined_at FROM rank_user_profiles ORDER BY total_profit_earned DESC LIMIT 500");
        foreach($rows as $r) {
            fputcsv($out, [(int)$r->id,"{$r->first_name} {$r->last_name}",$r->email,(int)$r->current_rank,(float)$r->total_profit_earned,(float)$r->total_withdrawn,(float)$r->withdrawal_wallet,(float)$r->direct_commissions_earned,$r->joined_at]);
        }
    } elseif ($export === 'distributions') {
        fputcsv($out, ['ID','User ID','Name','Email','Profit Amount','Status','Created','Distributed At']);
        $rows = pxRows("SELECT d.*,u.first_name,u.last_name,u.email FROM rank_profit_distributions d JOIN rank_user_profiles u ON u.id=d.user_id ORDER BY d.created_at DESC LIMIT 2000");
        foreach($rows as $r) {
            fputcsv($out, [(int)$r->id,(int)$r->user_id,"{$r->first_name} {$r->last_name}",$r->email,(float)$r->profit_amount,$r->status,$r->created_at,$r->distributed_at]);
        }
    } elseif ($export === 'withdrawals') {
        fputcsv($out, ['ID','User ID','Name','Email','Amount','Status','Requested','Processed']);
        $rows = pxRows("SELECT w.*,u.first_name,u.last_name,u.email FROM rank_withdrawals w JOIN rank_user_profiles u ON u.id=w.user_id ORDER BY w.created_at DESC LIMIT 2000");
        foreach($rows as $r) {
            fputcsv($out, [(int)$r->id,(int)$r->user_id,"{$r->first_name} {$r->last_name}",$r->email,(float)$r->amount,$r->status,$r->created_at,$r->processed_at]);
        }
    }
    fclose($out); exit;
}

// ── Stats ──────────────────────────────────────────────────────────────────
// Monthly distributions (last 12 months)
$monthlyDist = pxRows(
    "SELECT DATE_FORMAT(distributed_at,'%Y-%m') as month,
            COUNT(*) as cnt,
            SUM(profit_amount) as total_profit
     FROM rank_profit_distributions d
     WHERE status='distributed' AND distributed_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
     GROUP BY month
     ORDER BY month DESC"
);
// Fetch monthly payouts separately to avoid only_full_group_by issues
$monthlyPaid = [];
$paidRows = pxRows(
    "SELECT DATE_FORMAT(created_at,'%Y-%m') as month, COALESCE(SUM(payout_amount),0) as total_paid
     FROM rank_income_payouts
     WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
     GROUP BY month"
);
foreach ($paidRows as $pr) { $monthlyPaid[$pr->month] = (float)$pr->total_paid; }
// Attach paid amounts to each distribution month
foreach ($monthlyDist as &$md) { $md->total_paid = $monthlyPaid[$md->month] ?? 0.0; }
unset($md);

// Monthly withdrawals
$monthlyWd = pxRows(
    "SELECT DATE_FORMAT(created_at,'%Y-%m') as month, COUNT(*) as cnt, SUM(amount) as total
     FROM rank_withdrawals WHERE status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
     GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY month DESC"
);

// Top earners
$topEarners = pxRows(
    "SELECT id,first_name,last_name,email,current_rank,total_profit_earned,total_withdrawn,withdrawal_wallet,
            (SELECT COUNT(*) FROM rank_referral_links WHERE referrer_id=rank_user_profiles.id) as direct_refs
     FROM rank_user_profiles ORDER BY total_profit_earned DESC LIMIT 20"
);

// Top referrers
$topReferrers = pxRows(
    "SELECT u.id, u.first_name, u.last_name, u.email, u.current_rank,
            COUNT(rl.id) as total_refs,
            SUM(u2.initial_deposit) as total_deposit_volume,
            (SELECT COALESCE(SUM(dc.commission),0) FROM rank_direct_commissions dc WHERE dc.referrer_id=u.id) as direct_comms
     FROM rank_user_profiles u
     JOIN rank_referral_links rl ON rl.referrer_id=u.id
     JOIN rank_user_profiles u2  ON u2.id=rl.referee_id
     GROUP BY u.id ORDER BY total_refs DESC LIMIT 20"
);

// Rank level distribution
$rankDist = pxRows(
    "SELECT current_rank, COUNT(*) as cnt FROM rank_user_profiles GROUP BY current_rank ORDER BY current_rank ASC"
);

// Payout breakdown by rank level
$payoutByRank = pxRows(
    "SELECT recipient_rank, COUNT(*) as payout_count, SUM(payout_amount) as total_paid, AVG(effective_pct) as avg_pct
     FROM rank_income_payouts GROUP BY recipient_rank ORDER BY recipient_rank ASC"
);

// Totals
$totals = [
    'distributed'   => (float)pxVal("SELECT COALESCE(SUM(profit_amount),0) FROM rank_profit_distributions WHERE status='distributed'"),
    'total_paid'    => (float)pxVal("SELECT COALESCE(SUM(payout_amount),0) FROM rank_income_payouts"),
    'total_wd'      => (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM rank_withdrawals WHERE status='approved'"),
    'direct_comms'  => (float)pxVal("SELECT COALESCE(SUM(commission),0) FROM rank_direct_commissions"),
    'ref_clicks'    => (int)pxVal("SELECT COUNT(*) FROM px_referral_sessions"),
    'ref_converts'  => (int)pxVal("SELECT COUNT(*) FROM px_referral_sessions WHERE converted=1"),
];

include __DIR__.'/_layout.php';
?>
<style>
.chart-bar-wrap{display:flex;flex-direction:column;gap:6px;margin-top:14px}
.chart-bar-row{display:flex;align-items:center;gap:10px}
.chart-bar-label{font-size:12px;color:var(--fg2);width:60px;flex-shrink:0;text-align:right}
.chart-bar-outer{flex:1;background:rgba(255,255,255,.05);border-radius:4px;height:20px;overflow:hidden}
.chart-bar-inner{height:100%;border-radius:4px;background:linear-gradient(90deg,#6c8cff,#a78bfa);transition:width .6s ease}
.chart-bar-val{font-size:12px;color:var(--fg2);width:80px;flex-shrink:0;text-align:left}
@media(max-width:768px){.two-col{grid-template-columns:1fr!important}}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-chart-pie" style="color:var(--acc);margin-right:8px"></i>Reports</h1>
    <p>System-wide analytics and performance data</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="?export=top_earners" class="btn btn-secondary btn-sm"><i class="fa fa-download"></i> Earners CSV</a>
    <a href="?export=distributions" class="btn btn-secondary btn-sm"><i class="fa fa-download"></i> Distributions CSV</a>
    <a href="?export=withdrawals" class="btn btn-secondary btn-sm"><i class="fa fa-download"></i> Withdrawals CSV</a>
  </div>
</div>

<!-- Summary stats -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(170px,1fr));margin-bottom:24px">
  <div class="stat-card">
    <div class="label">Total Distributed</div>
    <div class="value"><?=money($totals['distributed'])?></div>
    <div class="sub">Profit processed</div>
  </div>
  <div class="stat-card">
    <div class="label">Rank Income Paid</div>
    <div class="value"><?=money($totals['total_paid'])?></div>
    <div class="sub">To all uplines</div>
  </div>
  <div class="stat-card">
    <div class="label">Direct Commissions</div>
    <div class="value"><?=money($totals['direct_comms'])?></div>
    <div class="sub">5% signup bonuses</div>
  </div>
  <div class="stat-card">
    <div class="label">Total Withdrawn</div>
    <div class="value"><?=money($totals['total_wd'])?></div>
    <div class="sub">Approved withdrawals</div>
  </div>
  <div class="stat-card">
    <div class="label">Ref Link Clicks</div>
    <div class="value"><?=$totals['ref_clicks']?></div>
    <div class="sub"><?=$totals['ref_converts']?> converted</div>
  </div>
  <div class="stat-card">
    <div class="label">Conversion Rate</div>
    <div class="value"><?=$totals['ref_clicks']>0 ? round($totals['ref_converts']/$totals['ref_clicks']*100,1) : 0?>%</div>
    <div class="sub">Referral link performance</div>
  </div>
</div>

<div class="two-col" style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">
  <!-- Monthly distributions chart -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:4px"><i class="fa fa-circle-dollar-to-slot" style="color:var(--acc);margin-right:8px"></i>Monthly Distributions</h3>
    <p style="font-size:12px;color:var(--fg2);margin-bottom:0">Last 12 months</p>
    <?php
    $maxDist = empty($monthlyDist) ? 1 : max(array_map(fn($r)=>(float)$r->total_profit, $monthlyDist));
    ?>
    <div class="chart-bar-wrap">
    <?php foreach($monthlyDist as $m): ?>
      <div class="chart-bar-row">
        <div class="chart-bar-label"><?=e(substr($m->month,5))?></div>
        <div class="chart-bar-outer">
          <div class="chart-bar-inner" style="width:<?=$maxDist>0?round((float)$m->total_profit/$maxDist*100):0?>%"></div>
        </div>
        <div class="chart-bar-val"><?=money((float)$m->total_profit)?></div>
      </div>
    <?php endforeach; ?>
    <?php if(empty($monthlyDist)): ?>
      <div style="text-align:center;color:var(--fg3);padding:30px 0;font-size:13px">No data yet</div>
    <?php endif; ?>
    </div>
  </div>

  <!-- Rank distribution -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:4px"><i class="fa fa-chart-bar" style="color:var(--acc);margin-right:8px"></i>Rank Distribution</h3>
    <p style="font-size:12px;color:var(--fg2);margin-bottom:0">Current rank levels across all users</p>
    <?php
    $maxRankCnt = empty($rankDist) ? 1 : max(array_map(fn($r)=>(int)$r->cnt, $rankDist));
    $rankLabels = ['Unranked','Bronze','Silver','Gold','Platinum','Diamond','Elite','Crown'];
    $rankColors = ['#6b7280','#cd7f32','#c0c0c0','#ffd700','#e5e4e2','#00bcd4','#9c27b0','#ffd700'];
    ?>
    <div class="chart-bar-wrap">
    <?php foreach($rankDist as $rd): ?>
      <?php $rl = (int)$rd->current_rank; $lbl = $rankLabels[$rl] ?? "Rank $rl"; ?>
      <div class="chart-bar-row">
        <div class="chart-bar-label" style="font-size:11px"><?=e($lbl)?></div>
        <div class="chart-bar-outer">
          <div class="chart-bar-inner" style="width:<?=$maxRankCnt>0?round((int)$rd->cnt/$maxRankCnt*100):0?>%;background:<?=$rankColors[$rl]??'#6c8cff'?>33;border-left:3px solid <?=$rankColors[$rl]??'#6c8cff'?>"></div>
        </div>
        <div class="chart-bar-val"><?=(int)$rd->cnt?> users</div>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Payout breakdown by recipient rank -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3><i class="fa fa-layer-group" style="margin-right:8px;color:var(--sky)"></i>Payout Breakdown by Recipient Rank</h3></div>
  <table>
    <thead><tr><th>Rank</th><th>Label</th><th>Payout Count</th><th>Total Paid</th><th>Avg Effective %</th></tr></thead>
    <tbody>
    <?php foreach($payoutByRank as $p): ?>
    <?php $lbl = $rankLabels[(int)$p->recipient_rank] ?? 'Rank '.$p->recipient_rank; ?>
    <tr>
      <td><span class="badge badge-info">Rank <?=$p->recipient_rank?></span></td>
      <td style="color:var(--fg2)"><?=e($lbl)?></td>
      <td><?=number_format((int)$p->payout_count)?></td>
      <td><strong><?=money((float)$p->total_paid)?></strong></td>
      <td><?=round((float)$p->avg_pct,2)?>%</td>
    </tr>
    <?php endforeach; ?>
    <?php if(empty($payoutByRank)): ?>
    <tr><td colspan="5" style="text-align:center;color:var(--fg3);padding:30px">No payouts yet</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Top earners -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head">
    <h3><i class="fa fa-trophy" style="margin-right:8px;color:var(--sky)"></i>Top 20 Earners (by Total Rank Income)</h3>
    <a href="?export=top_earners" class="btn btn-secondary btn-sm"><i class="fa fa-download"></i> Export</a>
  </div>
  <table>
    <thead><tr><th>#</th><th>User</th><th>Rank</th><th>Refs</th><th>Total Earned</th><th>Total Withdrawn</th><th>Wallet</th></tr></thead>
    <tbody>
    <?php foreach($topEarners as $i=>$u): ?>
    <tr>
      <td style="color:var(--fg3)"><?=$i+1?></td>
      <td>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$u->id?>" style="font-weight:600;color:var(--fg)"><?=e($u->first_name.' '.$u->last_name)?></a>
        <div style="font-size:12px;color:var(--fg3)"><?=e($u->email)?></div>
      </td>
      <td><?=$u->current_rank>0?"<span class='badge badge-info'>Rank {$u->current_rank}</span>":'<span style="color:var(--fg3)">—</span>'?></td>
      <td style="color:var(--fg2)"><?=(int)$u->direct_refs?></td>
      <td><strong style="color:#34d399"><?=money((float)$u->total_profit_earned)?></strong></td>
      <td style="color:var(--fg2)"><?=money((float)$u->total_withdrawn)?></td>
      <td><?=money((float)$u->withdrawal_wallet)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(empty($topEarners)): ?>
    <tr><td colspan="7" style="text-align:center;color:var(--fg3);padding:30px">No earnings data yet</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Top referrers -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3><i class="fa fa-users" style="margin-right:8px;color:var(--sky)"></i>Top 20 Referrers</h3></div>
  <table>
    <thead><tr><th>#</th><th>User</th><th>Rank</th><th>Direct Refs</th><th>Refs Deposit Volume</th><th>Direct Comms</th></tr></thead>
    <tbody>
    <?php foreach($topReferrers as $i=>$u): ?>
    <tr>
      <td style="color:var(--fg3)"><?=$i+1?></td>
      <td>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$u->id?>" style="font-weight:600;color:var(--fg)"><?=e($u->first_name.' '.$u->last_name)?></a>
        <div style="font-size:12px;color:var(--fg3)"><?=e($u->email)?></div>
      </td>
      <td><?=$u->current_rank>0?"<span class='badge badge-info'>Rank {$u->current_rank}</span>":'<span style="color:var(--fg3)">—</span>'?></td>
      <td><strong><?=(int)$u->total_refs?></strong></td>
      <td><?=money((float)$u->total_deposit_volume)?></td>
      <td style="color:#34d399"><?=money((float)$u->direct_comms)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(empty($topReferrers)): ?>
    <tr><td colspan="6" style="text-align:center;color:var(--fg3);padding:30px">No referral data yet</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Monthly withdrawals chart -->
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:4px"><i class="fa fa-money-bill-transfer" style="color:var(--acc);margin-right:8px"></i>Monthly Withdrawals (Approved)</h3>
  <?php $maxWd = empty($monthlyWd)?1:max(array_map(fn($r)=>(float)$r->total,$monthlyWd)); ?>
  <div class="chart-bar-wrap" style="margin-top:16px">
  <?php foreach($monthlyWd as $m): ?>
    <div class="chart-bar-row">
      <div class="chart-bar-label"><?=e(substr($m->month,5))?></div>
      <div class="chart-bar-outer">
        <div class="chart-bar-inner" style="width:<?=$maxWd>0?round((float)$m->total/$maxWd*100):0?>%;background:linear-gradient(90deg,#34d399,#059669)"></div>
      </div>
      <div class="chart-bar-val"><?=money((float)$m->total)?> <span style="color:var(--fg3)">(<?=$m->cnt?>)</span></div>
    </div>
  <?php endforeach; ?>
  <?php if(empty($monthlyWd)): ?><div style="text-align:center;color:var(--fg3);padding:20px;font-size:13px">No data yet</div><?php endif; ?>
  </div>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
