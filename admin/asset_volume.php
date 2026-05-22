<?php
/**
 * Admin — Asset-Class Volume Analysis
 * Trading volume in lots broken down by asset category per client,
 * with date range filtering and export.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$dateFrom = trim($_GET['date_from'] ?? date('Y-m-01'));
$dateTo   = trim($_GET['date_to']   ?? date('Y-m-d'));
$search   = trim($_GET['q'] ?? '');
$groupBy  = in_array($_GET['groupby']??'client', ['client','symbol','ib']) ? ($_GET['groupby']??'client') : 'client';
$page     = max(1, (int)($_GET['pg'] ?? 1));
$pp       = 50;

$ASSET_CLASSES = ['forex','metals','energy','indices','stocks','crypto','other'];
$ASSET_COLORS  = ['forex'=>'#3b82f6','metals'=>'#f59e0b','energy'=>'#ef4444','indices'=>'#10b981','stocks'=>'#8b5cf6','crypto'=>'#f97316','other'=>'#6b7280'];

// ── Classify symbol into asset class ─────────────────────────────────────────
function classifySymbol(string $sym, array &$mapCache): string {
    if (isset($mapCache[$sym])) return $mapCache[$sym];
    // Try pattern match from DB
    static $patterns = null;
    if ($patterns === null) {
        $rows = dbRows("SELECT symbol_pattern, asset_class FROM crm_symbol_asset_map ORDER BY LENGTH(symbol_pattern) DESC");
        $patterns = $rows;
    }
    foreach($patterns as $p) {
        $pat = str_replace('%','.*',preg_quote($p->symbol_pattern,'#'));
        if (preg_match('#^'.$pat.'$#i', $sym)) {
            $mapCache[$sym] = $p->asset_class;
            return $p->asset_class;
        }
    }
    $mapCache[$sym] = 'other';
    return 'other';
}

$symbolCache = [];

// ── Build query ───────────────────────────────────────────────────────────────
$_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
$having = '';
$qParams = [$dateFrom.' 00:00:00', $dateTo.' 23:59:59'];
$qSearch = '';
if ($search) {
    $qSearch = " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR ic.symbol LIKE ?)";
    $s = "%$search%";
    $qParams = array_merge($qParams, [$s,$s,$s,$s]);
}

// Aggregate lots by client + symbol
$rows = dbRows(
    "SELECT ic.client_id, ic.symbol, COALESCE(SUM(ic.lots),0) AS total_lots, COALESCE(SUM(ic.amount),0) AS total_comm,
            c.first_name, c.last_name, c.email, c.mt5_login, c.ib_id,
            ib.name AS ib_name
     FROM crm_ib_commissions ic
     JOIN crm_clients c ON c.id=ic.client_id
     LEFT JOIN crm_ibs ib ON ib.id=c.ib_id
     WHERE ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ?
     AND ic.symbol != '' AND ic.lots > 0 $qSearch $_dc
     GROUP BY ic.client_id, ic.symbol
     ORDER BY total_lots DESC",
    $qParams
);

// Process into per-client asset-class buckets
$clientData = [];
$totalsByClass = array_fill_keys($ASSET_CLASSES, 0);

foreach($rows as $r) {
    $class = classifySymbol($r->symbol, $symbolCache);
    $cid = $r->client_id;
    if (!isset($clientData[$cid])) {
        $clientData[$cid] = [
            'id'      => $cid,
            'name'    => trim($r->first_name.' '.$r->last_name),
            'email'   => $r->email,
            'mt5'     => $r->mt5_login,
            'ib'      => $r->ib_name,
            'classes' => array_fill_keys($ASSET_CLASSES, 0),
            'total'   => 0,
            'comm'    => 0,
        ];
    }
    $clientData[$cid]['classes'][$class] += (float)$r->total_lots;
    $clientData[$cid]['total']           += (float)$r->total_lots;
    $clientData[$cid]['comm']            += (float)$r->total_comm;
    $totalsByClass[$class]               += (float)$r->total_lots;
}

// Sort by total lots desc
uasort($clientData, fn($a,$b) => $b['total'] <=> $a['total']);
$grandTotal = array_sum($totalsByClass);
$totalClients = count($clientData);

// Paginate
$pagedData = array_slice($clientData, ($page-1)*$pp, $pp, true);
$pages = max(1, ceil($totalClients / $pp));

// CSV export
if (isset($_GET['export'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="asset_volume_'.date('Ymd').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, array_merge(['Client','Email','MT5','IB'], array_map('ucfirst',$ASSET_CLASSES), ['Total Lots','Commission']));
    foreach($clientData as $d) {
        fputcsv($out, array_merge([$d['name'],$d['email'],$d['mt5'],$d['ib']??'—'],
            array_map(fn($c)=>number_format($c,2), $d['classes']),
            [number_format($d['total'],2), number_format($d['comm'],2)]));
    }
    fclose($out); exit;
}

$pageTitle = 'Asset Volume'; $pageSection = 'asset_volume';
ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-column"></i>Asset-Class Volume Analysis</h1>
    <div style="font-size:13px;color:var(--fg2)">Trading volume in lots broken down by instrument category per client</div>
  </div>
  <a href="?<?= http_build_query(array_merge($_GET,['export'=>1])) ?>" class="btn btn-outline"><i class="fa-solid fa-download"></i> Export CSV</a>
</div>

<!-- Global totals by class -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:16px">
  <?php foreach($ASSET_CLASSES as $cls):
    $lots = $totalsByClass[$cls];
    $pct  = $grandTotal > 0 ? round($lots/$grandTotal*100,1) : 0;
  ?>
  <div class="stat-card" style="border-top:3px solid <?= $ASSET_COLORS[$cls] ?>">
    <div class="val" style="color:<?= $ASSET_COLORS[$cls] ?>;font-size:18px"><?= number_format($lots,2) ?></div>
    <div class="lbl" style="font-weight:700"><?= ucfirst($cls) ?></div>
    <div style="font-size:11px;color:var(--fg2)"><?= $pct ?>% of total</div>
  </div>
  <?php endforeach; ?>
  <div class="stat-card blue"><div class="val"><?= number_format($grandTotal,2) ?></div><div class="lbl">Grand Total</div><div style="font-size:11px;color:var(--fg2)"><?= $totalClients ?> clients</div></div>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:10px">
<form method="get">
  <div class="filter-g"><label>Search</label><input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Client, email, symbol…"></div>
  <div class="filter-g"><label>From</label><input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="filter-g"><label>To</label><input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="asset_volume.php" class="btn btn-outline">Clear</a>
  </div></div>
</form>
</div>

<div class="card">
<?php if(!$pagedData): ?>
<div class="empty"><i class="fa-solid fa-chart-bar"></i><p>No trading volume found for the selected period.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:12px">
<thead><tr>
  <th>Client</th>
  <th>MT5</th>
  <th>IB</th>
  <?php foreach($ASSET_CLASSES as $cls): ?>
  <th style="text-align:right;color:<?= $ASSET_COLORS[$cls] ?>"><?= ucfirst($cls) ?></th>
  <?php endforeach; ?>
  <th style="text-align:right">Total Lots</th>
  <th style="text-align:right">Commission</th>
</tr></thead>
<tbody>
<?php foreach($pagedData as $d): ?>
<tr>
  <td>
    <a href="client_view.php?id=<?= $d['id'] ?>" style="font-weight:600"><?= e($d['name']) ?></a>
    <div style="font-size:11px;color:var(--fg2)"><?= e($d['email']) ?></div>
  </td>
  <td><code style="font-size:11px"><?= $d['mt5'] ? '#'.$d['mt5'] : '—' ?></code></td>
  <td style="font-size:12px;color:var(--fg2)"><?= e($d['ib']??'Direct') ?></td>
  <?php foreach($ASSET_CLASSES as $cls):
    $v = $d['classes'][$cls];
    $pct = $d['total'] > 0 ? $v/$d['total']*100 : 0;
  ?>
  <td style="text-align:right;font-size:12px">
    <?php if($v > 0): ?>
    <div style="font-weight:700;color:<?= $ASSET_COLORS[$cls] ?>"><?= number_format($v,2) ?></div>
    <div style="width:100%;height:3px;background:<?= $ASSET_COLORS[$cls] ?>33;border-radius:2px;margin-top:2px">
      <div style="width:<?= min(100,$pct) ?>%;height:100%;background:<?= $ASSET_COLORS[$cls] ?>;border-radius:2px"></div>
    </div>
    <?php else: ?>
    <span style="opacity:.3">—</span>
    <?php endif; ?>
  </td>
  <?php endforeach; ?>
  <td style="text-align:right;font-weight:700"><?= number_format($d['total'],2) ?></td>
  <td style="text-align:right;color:var(--ora);font-weight:700"><?= money($d['comm']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if($pages > 1): ?>
<div class="pg"><div class="pg-info">Page <?= $page ?>/<?= $pages ?></div>
<div class="pg-btns">
<?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
<a href="?<?= http_build_query(array_merge($_GET,['pg'=>$i])) ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?=$i?></a>
<?php endfor; ?>
</div></div>
<?php endif; ?>
<?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
