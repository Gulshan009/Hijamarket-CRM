<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle = 'Income & Commissions';
$pageSection = 'commissions';

$type   = $_GET['type'] ?? '';
$status = $_GET['status'] ?? '';
$page   = max(1,(int)($_GET['page']??1));
$limit  = 25;
$offset = ($page-1)*$limit;

$where = "WHERE c.user_id=?";
$params = [(int)$user->id];
if ($type && in_array($type,['direct','level','booster','cashback','fd_referral'])) { $where.=" AND c.type=?"; $params[]=$type; }
if ($status && in_array($status,['pending','paid','cancelled'])) { $where.=" AND c.status=?"; $params[]=$status; }

$total = (int)mlmVal("SELECT COUNT(*) FROM mlm_commissions c $where", $params);
$rows  = mlmRows("SELECT c.*, u.first_name, u.last_name FROM mlm_commissions c
                  LEFT JOIN mlm_users u ON u.id=c.source_user_id
                  $where ORDER BY c.created_at DESC LIMIT $limit OFFSET $offset", $params);

$totals = mlmRows("SELECT type, SUM(amount) as total FROM mlm_commissions WHERE user_id=? GROUP BY type", [(int)$user->id]);
$byType = [];
foreach ($totals as $t) $byType[$t->type] = (float)$t->total;

/* ── CSV export ── */
if (!empty($_GET['export_csv'])) {
    $allRows = mlmRows("SELECT c.*, u.first_name, u.last_name, u.email AS source_email
                        FROM mlm_commissions c
                        LEFT JOIN mlm_users u ON u.id=c.source_user_id
                        $where ORDER BY c.created_at DESC", $params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="commissions_'.date('Ymd').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['Type','Amount','From Name','From Email','Notes','Status','Date']);
    foreach ($allRows as $r) {
        fputcsv($out, [
            ucfirst($r->type),
            number_format((float)$r->amount, 2, '.', ''),
            trim(($r->first_name??'').' '.($r->last_name??'')),
            $r->source_email ?? '',
            $r->notes ?? '',
            $r->status,
            $r->created_at,
        ]);
    }
    fclose($out);
    exit;
}

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Income & Commissions</h1><p>All your earned commissions across all income types</p></div>
  <a href="?<?=http_build_query(array_merge($_GET,['export_csv'=>1]))?>" class="btn btn-sm" style="background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.25)">
    <i class="fa fa-file-csv"></i> Download CSV
  </a>
</div>

<!-- Summary cards -->
<div class="stat-grid">
  <?php
  $typeInfo=[
    'direct'     =>['Direct Business Income','badge-info','#6c8cff'],
    'level'      =>['Total Level Income','badge-green','#34d399'],
    'booster'    =>['Booster Income','badge-orange','#f59e0b'],
    'fd_referral'=>['FD Referral Income','badge-warning','#fbbf24'],
    'cashback'   =>['Cashback','badge-info','#38bdf8'],
  ];
  foreach($typeInfo as $t=>[$label,$badge,$color]):?>
  <div class="stat-card" style="border-color:<?=$color?>33">
    <div class="label"><?=$label?></div>
    <div class="value" style="color:<?=$color?>"><?=money($byType[$t]??0)?></div>
    <div class="sub">
      <a href="?type=<?=$t?>" style="color:var(--fg3);font-size:11px">Filter →</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- Filters -->
<div style="background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:14px 18px;margin-bottom:16px;display:flex;gap:12px;flex-wrap:wrap;align-items:center">
  <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <select name="type" class="form-control" style="width:auto;padding:6px 10px">
      <option value="">All Types</option>
      <?php foreach(array_keys($typeInfo) as $t): ?>
      <option value="<?=$t?>" <?=$type===$t?'selected':''?>><?=ucfirst($t)?></option>
      <?php endforeach; ?>
    </select>
    <select name="status" class="form-control" style="width:auto;padding:6px 10px">
      <option value="">All Status</option>
      <option value="pending" <?=$status==='pending'?'selected':''?>>Pending</option>
      <option value="paid" <?=$status==='paid'?'selected':''?>>Paid</option>
    </select>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
    <?php if($type||$status): ?><a href="commissions.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)">Clear</a><?php endif; ?>
  </form>
  <span style="color:var(--fg2);font-size:13px;margin-left:auto"><?=$total?> records</span>
</div>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>Type</th><th>Amount</th><th>From User</th><th>Notes</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>
    <?php if($rows): ?>
    <?php foreach($rows as $r):
      [$label,$badge,$color]=$typeInfo[$r->type]??['Unknown','badge-secondary','var(--fg)'];
    ?>
    <tr>
      <td><span class="badge <?=$badge?>"><?=e(ucfirst($r->type))?></span></td>
      <td style="color:var(--green);font-weight:600"><?=money((float)$r->amount)?></td>
      <td style="color:var(--fg2)"><?=$r->first_name?e($r->first_name.' '.($r->last_name??'')):'—'?></td>
      <td style="color:var(--fg3);font-size:12px"><?=e(substr($r->notes??'',0,60))?></td>
      <td><?=badge($r->status)?></td>
      <td style="color:var(--fg2)"><?=date('d M Y H:i',strtotime($r->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php else: ?>
    <tr><td colspan="6" style="text-align:center;padding:32px;color:var(--fg2)">No commissions yet. Refer users and make investments to start earning!</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Pagination -->
<?php if($total > $limit): ?>
<div style="display:flex;gap:6px;justify-content:center;margin-top:16px">
  <?php $pages=ceil($total/$limit); for($i=1;$i<=$pages;$i++): ?>
  <a href="?<?=http_build_query(array_merge($_GET,['page'=>$i]))?>" class="btn btn-sm" style="<?=$i===$page?'background:var(--acc);color:#fff':'background:rgba(255,255,255,.06)'?>"><?=$i?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
