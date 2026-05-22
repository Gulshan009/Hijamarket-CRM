<?php
/**
 * Admin — Brokerage Settlement Log
 * Every commission payment recorded with a unique settlement ID,
 * deal reference, status, and batch grouping.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Auto-provision table
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_settlement_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        settlement_id VARCHAR(50) NOT NULL,
        ib_id INT UNSIGNED NOT NULL,
        client_id INT UNSIGNED NOT NULL,
        deal_id INT UNSIGNED NOT NULL DEFAULT 0,
        mt5_login INT UNSIGNED NOT NULL DEFAULT 0,
        symbol VARCHAR(20) NOT NULL DEFAULT '',
        lots DECIMAL(18,4) NOT NULL DEFAULT 0,
        commission DECIMAL(18,2) NOT NULL DEFAULT 0,
        currency VARCHAR(10) NOT NULL DEFAULT 'USD',
        level TINYINT UNSIGNED NOT NULL DEFAULT 1,
        mt5_group VARCHAR(100) NOT NULL DEFAULT '',
        asset_class VARCHAR(30) NOT NULL DEFAULT '',
        status ENUM('pending','success','failed','reversed') NOT NULL DEFAULT 'pending',
        settled_at DATETIME NULL,
        note VARCHAR(500) NOT NULL DEFAULT '',
        batch_id VARCHAR(50) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ib(ib_id), INDEX idx_client(client_id), INDEX idx_deal(deal_id),
        INDEX idx_settlement(settlement_id), INDEX idx_status(status), INDEX idx_date(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

// ── Helper: sync commissions to settlement log ─────────────────────────────
function syncCommissionsToSettlement(): array {
    $existing = dbRows("SELECT DISTINCT deal_id FROM crm_settlement_log WHERE deal_id>0");
    $existingDeals = array_column((array)$existing,'deal_id');

    $comms = dbRows("SELECT ic.*, c.mt5_login FROM crm_ib_commissions ic
        LEFT JOIN crm_clients c ON c.id=ic.client_id
        WHERE ic.commission_type='trade' AND ic.deal_id>0
        ORDER BY ic.created_at DESC LIMIT 5000");

    $new = 0;
    foreach($comms as $c) {
        if (in_array((int)$c->deal_id, $existingDeals)) continue;
        $batchId = 'BATCH-'.date('Ymd', strtotime($c->created_at));
        $settlId = 'STL-'.strtoupper(substr(md5($c->ib_id.$c->deal_id.$c->client_id), 0, 12));
        dbExec("INSERT IGNORE INTO crm_settlement_log
            (settlement_id,ib_id,client_id,deal_id,mt5_login,symbol,lots,commission,level,mt5_group,status,settled_at,batch_id,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$settlId,(int)$c->ib_id,(int)$c->client_id,(int)$c->deal_id,
             (int)($c->mt5_login??0),$c->symbol??'',(float)$c->lots,
             (float)$c->amount,(int)($c->level??1),$c->mt5_group??'',
             $c->status==='paid'?'success':'pending',
             $c->status==='paid'?$c->created_at:null,
             $batchId,$c->created_at]);
        $new++;
    }
    return [$new, count($comms)];
}

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'sync') {
        [$new, $total] = syncCommissionsToSettlement();
        audit($admin->id,$admin->name,'settlement_sync','system',0,"Synced $new new settlement records from $total commissions");
        $msg = "Sync complete: $new new settlement records created from $total commission records."; $msgType='success';
    } elseif ($act === 'mark_settled') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        if ($ids) {
            $ph = implode(',', array_fill(0,count($ids),'?'));
            dbAffect("UPDATE crm_settlement_log SET status='success',settled_at=NOW() WHERE id IN($ph)", $ids);
            audit($admin->id,$admin->name,'settlement_mark_settled','system',0,count($ids)." records marked settled");
            $msg = count($ids)." settlement records marked as Success."; $msgType='success';
        }
    } elseif ($act === 'mark_failed') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        if ($ids) {
            $ph = implode(',', array_fill(0,count($ids),'?'));
            dbAffect("UPDATE crm_settlement_log SET status='failed' WHERE id IN($ph)", $ids);
            $msg = count($ids)." records marked Failed."; $msgType='warning';
        }
    }
}

// Filters
$search   = trim($_GET['q'] ?? '');
$status   = $_GET['status'] ?? '';
$ibId     = (int)($_GET['ib_id'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$batchId  = trim($_GET['batch_id'] ?? '');
$page     = max(1,(int)($_GET['pg']??1)); $pp=50;

$where = ['1=1']; $params = [];
if ($search) { $where[] = "(sl.settlement_id LIKE ? OR sl.symbol LIKE ?)"; $s="%$search%"; $params=[$s,$s]; }
if ($status) { $where[] = "sl.status=?"; $params[]=$status; }
if ($ibId)   { $where[] = "sl.ib_id=?"; $params[]=$ibId; }
if ($dateFrom){ $where[] = "sl.created_at >= ?"; $params[]=$dateFrom.' 00:00:00'; }
if ($dateTo)  { $where[] = "sl.created_at <= ?"; $params[]=$dateTo.' 23:59:59'; }
if ($batchId) { $where[] = "sl.batch_id=?"; $params[]=$batchId; }

$_dc = isDemoMode() ? " AND c.is_demo=1" : "";
$wStr = implode(' AND ', $where);
$total = (int)dbVal("SELECT COUNT(*) FROM crm_settlement_log sl JOIN crm_clients c ON c.id=sl.client_id WHERE $wStr$_dc", $params);
$rows  = dbRows("SELECT sl.*, ib.name AS ib_name, c.first_name, c.last_name, c.email
    FROM crm_settlement_log sl
    JOIN crm_ibs ib ON ib.id=sl.ib_id
    JOIN crm_clients c ON c.id=sl.client_id
    WHERE $wStr$_dc
    ORDER BY sl.created_at DESC
    LIMIT $pp OFFSET ".(($page-1)*$pp), $params);
$pages = max(1,ceil($total/$pp));

// Summary stats
$stats = dbRow("SELECT COALESCE(SUM(commission),0) AS total, SUM(status='success') AS success_cnt, SUM(status='pending') AS pending_cnt, SUM(status='failed') AS failed_cnt, COUNT(*) AS total_cnt FROM crm_settlement_log");

// Batch list
$batches = dbRows("SELECT batch_id, COUNT(*) AS cnt, SUM(commission) AS total, MIN(created_at) AS date FROM crm_settlement_log GROUP BY batch_id ORDER BY date DESC LIMIT 10");

$pageTitle='Settlement Log'; $pageSection='settlement_log';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-receipt"></i>Brokerage Settlement Log</h1>
    <div style="font-size:13px;color:var(--fg2)">Every commission payment with unique Settlement ID, deal reference, and audit trail</div>
  </div>
  <div style="display:flex;gap:8px">
    <form method="post"><<?= csrf_field() ?><input type="hidden" name="action" value="sync">
      <button type="submit" class="btn btn-outline"><i class="fa-solid fa-arrows-rotate"></i> Sync from Commissions</button>
    </form>
    <a href="?export=csv&<?= http_build_query($_GET) ?>" class="btn btn-outline"><i class="fa-solid fa-download"></i> Export CSV</a>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- Summary Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:16px">
  <div class="stat-card"><div class="val"><?= number_format((int)$stats->total_cnt) ?></div><div class="lbl">Total Records</div></div>
  <div class="stat-card green"><div class="val"><?= number_format((int)$stats->success_cnt) ?></div><div class="lbl">Settled</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format((int)$stats->pending_cnt) ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card red"><div class="val"><?= number_format((int)$stats->failed_cnt) ?></div><div class="lbl">Failed</div></div>
  <div class="stat-card purple"><div class="val"><?= money((float)$stats->total) ?></div><div class="lbl">Total Commission</div></div>
</div>

<!-- Recent Batches -->
<?php if($batches): ?>
<div class="card" style="margin-bottom:14px">
  <div class="card-header"><h2><i class="fa-solid fa-layer-group"></i>Recent Settlement Batches</h2></div>
  <div class="table-wrap"><table class="data-table" style="font-size:12px">
  <thead><tr><th>Batch ID</th><th>Date</th><th>Records</th><th>Total Commission</th><th></th></tr></thead>
  <tbody>
  <?php foreach($batches as $b): ?>
  <tr>
    <td><code style="font-size:11px"><?= e($b->batch_id) ?></code></td>
    <td style="color:var(--fg2)"><?= date('d M Y', strtotime($b->date)) ?></td>
    <td><?= number_format($b->cnt) ?></td>
    <td style="font-weight:700;color:var(--acc)"><?= money($b->total) ?></td>
    <td><a href="?batch_id=<?= urlencode($b->batch_id) ?>" class="btn btn-xs btn-outline">View</a></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:8px">
<form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="text" name="q" class="form-control" placeholder="Settlement ID, symbol…" value="<?= e($search) ?>" style="min-width:180px">
  <select name="status" class="form-control" style="width:120px">
    <option value="">All Status</option>
    <option value="pending" <?= $status==='pending'?'selected':'' ?>>Pending</option>
    <option value="success" <?= $status==='success'?'selected':'' ?>>Success</option>
    <option value="failed"  <?= $status==='failed' ?'selected':'' ?>>Failed</option>
    <option value="reversed"<?= $status==='reversed'?'selected':'' ?>>Reversed</option>
  </select>
  <input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>">
  <input type="date" name="date_to"   class="form-control" value="<?= e($dateTo) ?>">
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
  <a href="settlement_log.php" class="btn btn-outline">Clear</a>
</form>
</div>

<form method="post" id="settlForm">
<?= csrf_field() ?>
<div id="settlBulkBar" style="display:none;padding:10px 16px;background:var(--acc-g);border:1px solid var(--bor-acc);border-radius:10px;margin-bottom:10px;display:none;align-items:center;gap:10px;flex-wrap:wrap">
  <span id="settlCount" style="font-size:12px;font-weight:600;color:var(--acc)">0 selected</span>
  <div style="flex:1"></div>
  <button type="submit" name="action" value="mark_settled" class="btn btn-sm btn-primary"><i class="fa-solid fa-check"></i> Mark Settled</button>
  <button type="submit" name="action" value="mark_failed"  class="btn btn-sm btn-outline"><i class="fa-solid fa-xmark"></i> Mark Failed</button>
</div>

<div class="card">
<?php if(!$rows): ?>
<div class="empty"><i class="fa-solid fa-receipt"></i>
  <p>No settlement records found. Click "Sync from Commissions" to import from existing commission data.</p>
</div>
<?php else: ?>
<div class="table-wrap"><table class="data-table" style="font-size:12px">
<thead><tr>
  <th style="width:36px"><input type="checkbox" id="settlAll" style="accent-color:var(--acc);width:15px;height:15px"></th>
  <th>Settlement ID</th>
  <th>Deal ID</th>
  <th>IB</th>
  <th>Client</th>
  <th>Symbol</th>
  <th>Lots</th>
  <th>Commission</th>
  <th>Level</th>
  <th>Status</th>
  <th>Settled At</th>
  <th>Batch</th>
</tr></thead>
<tbody>
<?php foreach($rows as $r):
  $statColors = ['pending'=>'#f59e0b','success'=>'#10b981','failed'=>'#ef4444','reversed'=>'#6b7280'];
  $col = $statColors[$r->status] ?? 'var(--fg2)';
?>
<tr>
  <td><input type="checkbox" name="sel[]" value="<?= $r->id ?>" class="settl-sel" style="accent-color:var(--acc);width:15px;height:15px"></td>
  <td><code style="font-size:10px;color:var(--acc)"><?= e($r->settlement_id) ?></code></td>
  <td><code style="font-size:10px"><?= $r->deal_id ?: '—' ?></code></td>
  <td><a href="ib_view.php?id=<?= $r->ib_id ?>" style="font-size:12px"><?= e($r->ib_name) ?></a></td>
  <td><a href="client_view.php?id=<?= $r->client_id ?>" style="font-size:12px"><?= e($r->first_name.' '.$r->last_name) ?></a></td>
  <td style="font-weight:700;font-size:12px"><?= e($r->symbol) ?></td>
  <td style="font-size:12px"><?= number_format((float)$r->lots,2) ?></td>
  <td style="font-weight:700;color:var(--acc)"><?= money($r->commission) ?></td>
  <td style="text-align:center"><span style="background:rgba(108,140,255,.12);color:var(--acc);padding:2px 7px;border-radius:8px;font-size:10px;font-weight:700">L<?= $r->level ?></span></td>
  <td><span style="color:<?= $col ?>;font-weight:700;font-size:11px"><?= strtoupper($r->status) ?></span></td>
  <td style="font-size:11px;color:var(--fg2)"><?= $r->settled_at ? date('d M Y H:i', strtotime($r->settled_at)) : '—' ?></td>
  <td><code style="font-size:10px;color:var(--fg2)"><?= e($r->batch_id) ?></code></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>

<?php if($pages>1): ?>
<div class="pg"><div class="pg-info"><?= number_format($total) ?> records · Page <?= $page ?>/<?= $pages ?></div>
<div class="pg-btns">
<?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
<a href="?<?= http_build_query(array_merge($_GET,['pg'=>$i])) ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?=$i?></a>
<?php endfor; ?>
</div></div>
<?php endif; ?>
<?php endif; ?>
</div>
</form>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var bar=document.getElementById('settlBulkBar'), cnt=document.getElementById('settlCount'), selAll=document.getElementById('settlAll');
function updateBar(){var n=document.querySelectorAll('.settl-sel:checked').length;cnt.textContent=n+' selected';bar.style.display=n?'flex':'none';}
selAll&&selAll.addEventListener('change',function(){document.querySelectorAll('.settl-sel').forEach(cb=>cb.checked=selAll.checked);updateBar();});
document.querySelectorAll('.settl-sel').forEach(cb=>cb.addEventListener('change',updateBar));
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
