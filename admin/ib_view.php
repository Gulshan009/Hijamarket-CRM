<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$id = (int)($_GET['id']??0);
if (!$id) { header('Location: ibs.php'); exit; }

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='update_ib') {
        $prevIbStatus = dbVal("SELECT status FROM crm_ibs WHERE id=?", [$id]);
        $newIbStatus  = $_POST['status'] ?? 'pending';
        dbAffect("UPDATE crm_ibs SET name=?,phone=?,country=?,global_lot_rate=?,commission_type='lot',status=?,notes=? WHERE id=?",
            [trim($_POST['name']??''),trim($_POST['phone']??''),trim($_POST['country']??''),(float)($_POST['global_lot_rate']??0),$newIbStatus,trim($_POST['notes']??''),$id]);
        // Flag the IB to see their commission structure popup on next login
        if ($newIbStatus === 'active' && $prevIbStatus !== 'active') {
            try { dbAffect("UPDATE crm_ibs SET show_commission_popup=1 WHERE id=?", [$id]); } catch(\Throwable $_e){}
        }
        $msg='IB updated.'; $msgType='success';
    } elseif ($act==='pay_commission') {
        $wId = (int)($_POST['wid']??0);
        $w = dbRow("SELECT * FROM crm_ib_withdrawals WHERE id=? AND ib_id=?",[$wId,$id]);
        if ($w && $w->status==='pending') {
            dbAffect("UPDATE crm_ib_withdrawals SET status='approved',processed_by=?,processed_at=NOW() WHERE id=?",[$admin->id,$wId]);
            dbAffect("UPDATE crm_ibs SET withdrawn_commission=withdrawn_commission+? WHERE id=?",[(float)$w->amount,$id]);
            dbAffect("UPDATE crm_ib_commissions SET status='paid' WHERE ib_id=? AND status='pending' LIMIT 999999",[$id]);
            notify('ib',$id,'Commission Paid','Your commission withdrawal of $'.number_format($w->amount,2).' has been processed.');
            $msg='Commission withdrawal approved.'; $msgType='success';
        }
    } elseif ($act==='reject_withdrawal') {
        $wId = (int)($_POST['wid']??0);
        dbAffect("UPDATE crm_ib_withdrawals SET status='rejected',processed_by=?,processed_at=NOW() WHERE id=? AND ib_id=?",[$admin->id,$wId,$id]);
        $msg='Withdrawal rejected.'; $msgType='warning';
    }
}

$ib = dbRow("SELECT * FROM crm_ibs WHERE id=?",[$id]);
if (!$ib) { header('Location: ibs.php'); exit; }
// Demo: block access to real IB profiles
if (isDemoMode() && !($ib->is_demo ?? 0)) { header('Location: ibs.php'); exit; }

// ── CSV download ────────────────────────────────────────────────────────────
if (isset($_GET['download_csv'])) {
    $allClients     = dbRows("SELECT c.*,COALESCE(SUM(d.amount),0) AS total_dep FROM crm_clients c LEFT JOIN crm_deposits d ON d.client_id=c.id AND d.status='approved' WHERE c.ib_id=? GROUP BY c.id ORDER BY c.created_at DESC",[$id]);
    $allCommissions = dbRows("SELECT ic.*,c.first_name,c.last_name FROM crm_ib_commissions ic LEFT JOIN crm_clients c ON c.id=ic.client_id WHERE ic.ib_id=? ORDER BY ic.created_at DESC",[$id]);
    $allWithdrawals = dbRows("SELECT * FROM crm_ib_withdrawals WHERE ib_id=? ORDER BY created_at DESC",[$id]);
    $totalEarned2   = dbCount("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$id]);
    $pendingComm2   = dbCount("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$id]);

    $slug = preg_replace('/[^a-z0-9]+/i', '_', $ib->name);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ib_report_' . $slug . '_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-cache');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM for Excel

    // IB Profile
    fputcsv($out, ['IB PROFILE']);
    fputcsv($out, ['ID', 'Name', 'Email', 'Phone', 'Country', 'Referral Code', 'Lot Rate', 'Status', 'Total Earned', 'Pending Commission', 'Joined']);
    fputcsv($out, [
        $ib->id, $ib->name, $ib->email, $ib->phone??'', $ib->country??'',
        $ib->referral_code??'', $ib->global_lot_rate??0, $ib->status,
        number_format((float)$totalEarned2, 2), number_format((float)$pendingComm2, 2),
        date('d M Y', strtotime($ib->created_at))
    ]);

    // Clients
    fputcsv($out, []);
    fputcsv($out, ['REFERRED CLIENTS']);
    fputcsv($out, ['Client ID', 'First Name', 'Last Name', 'Email', 'Phone', 'Country', 'MT5 Login', 'Status', 'Total Deposits', 'Joined']);
    foreach ($allClients as $c) {
        fputcsv($out, [
            $c->id, $c->first_name, $c->last_name, $c->email,
            $c->phone??'', $c->country??'', $c->mt5_login??'',
            $c->status, number_format((float)$c->total_dep, 2),
            date('d M Y', strtotime($c->created_at))
        ]);
    }

    // Commissions
    fputcsv($out, []);
    fputcsv($out, ['COMMISSION HISTORY']);
    fputcsv($out, ['Date', 'Client', 'Type', 'Amount', 'Status']);
    foreach ($allCommissions as $c) {
        fputcsv($out, [
            date('d M Y H:i', strtotime($c->created_at)),
            $c->first_name.' '.$c->last_name,
            $c->commission_type??'deposit',
            number_format((float)$c->amount, 2),
            $c->status
        ]);
    }

    // Withdrawals
    fputcsv($out, []);
    fputcsv($out, ['WITHDRAWAL REQUESTS']);
    fputcsv($out, ['Date', 'Amount', 'Method', 'Status', 'Processed At']);
    foreach ($allWithdrawals as $w) {
        fputcsv($out, [
            date('d M Y H:i', strtotime($w->created_at)),
            number_format((float)$w->amount, 2),
            $w->method??'Bank Transfer',
            $w->status,
            $w->processed_at ? date('d M Y H:i', strtotime($w->processed_at)) : ''
        ]);
    }

    fclose($out);
    exit;
}

// ── Level-wise network clients via recursive CTE ─────────────────────────
$clvlFilter = (int)($_GET['clvl'] ?? 0);
$csearch    = trim($_GET['cq'] ?? '');
$cpage      = max(1, (int)($_GET['cp'] ?? 1));
$cperPage   = 20;

$ibTreeStmt = $crm_db->prepare("
    WITH RECURSIVE ib_tree AS (
        SELECT id, 0 AS lvl FROM crm_ibs WHERE id = :ibid
        UNION ALL
        SELECT i.id, t.lvl + 1 FROM crm_ibs i JOIN ib_tree t ON i.parent_ib_id = t.id WHERE t.lvl < 19
    )
    SELECT id, lvl+1 AS level FROM ib_tree");
$ibTreeStmt->execute([':ibid' => $id]);
$ibTreeRows = $ibTreeStmt->fetchAll(PDO::FETCH_ASSOC);

$ibLvlMap = []; $lvlIbMap = []; $maxLvl = 0;
foreach ($ibTreeRows as $row) {
    $ibLvlMap[(int)$row['id']] = (int)$row['level'];
    $lvlIbMap[(int)$row['level']][] = (int)$row['id'];
    if ((int)$row['level'] > $maxLvl) $maxLvl = (int)$row['level'];
}

$lvlStats = [];
if ($ibLvlMap) {
    $ph = implode(',', array_keys($ibLvlMap));
    $stRows = $crm_db->query("
        SELECT c.ib_id, COUNT(c.id) AS cnt,
               COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount ELSE 0 END),0) AS dep_total
        FROM crm_clients c LEFT JOIN crm_deposits d ON d.client_id=c.id
        WHERE c.ib_id IN($ph) GROUP BY c.ib_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($stRows as $r) {
        $lvl = $ibLvlMap[(int)$r['ib_id']] ?? 0;
        if (!isset($lvlStats[$lvl])) $lvlStats[$lvl] = ['cnt'=>0,'dep'=>0];
        $lvlStats[$lvl]['cnt'] += (int)$r['cnt'];
        $lvlStats[$lvl]['dep'] += (float)$r['dep_total'];
    }
    ksort($lvlStats);
}
$totalNetworkClients = array_sum(array_column($lvlStats,'cnt'));
$totalNetworkDeposits = array_sum(array_column($lvlStats,'dep'));

$activeIbIds = ($clvlFilter > 0 && isset($lvlIbMap[$clvlFilter])) ? $lvlIbMap[$clvlFilter] : array_keys($ibLvlMap);
if (!$activeIbIds) $activeIbIds = [0];
$ph2    = implode(',', $activeIbIds);
$_ibvdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$cWhere = "c.ib_id IN($ph2)$_ibvdc"; $cParams = [];
if ($csearch) { $cWhere .= ' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)'; $s="%$csearch%"; $cParams=[$s,$s,$s]; }
$lvlCase = 'CASE'; foreach ($ibLvlMap as $ibId=>$lvl) $lvlCase.=" WHEN c.ib_id=$ibId THEN $lvl"; $lvlCase.=' ELSE 0 END';
$lvlColors = ['var(--acc)','var(--green)','var(--ora)','#a78bfa','#22d3ee','#fb7185','#34d399','#fbbf24','#60a5fa','#f472b6'];

$cTotal  = $ibLvlMap ? (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE $cWhere", $cParams) : 0;
$cPages  = max(1, ceil($cTotal / $cperPage));
$cpage   = min($cpage, $cPages);
$coffset = ($cpage - 1) * $cperPage;
$levelClients = $ibLvlMap ? dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.status, c.mt5_login, c.created_at, c.ib_id,
            $lvlCase AS client_level,
            COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved'),0) AS total_dep
     FROM crm_clients c WHERE $cWhere
     ORDER BY client_level ASC, c.created_at DESC LIMIT $cperPage OFFSET $coffset", $cParams) : [];

$commissions = dbRows("SELECT ic.*,c.first_name,c.last_name FROM crm_ib_commissions ic LEFT JOIN crm_clients c ON c.id=ic.client_id WHERE ic.ib_id=?$_ibvdc ORDER BY ic.created_at DESC LIMIT 50",[$id]);
$withdrawals = dbRows("SELECT * FROM crm_ib_withdrawals WHERE ib_id=? ORDER BY created_at DESC LIMIT 20",[$id]);
$totalEarned    = dbCount("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$id]);
$pendingComm    = dbCount("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$id]);
$directDeposits  = dbCount("SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id=? AND d.status='approved'",[$id]);
$totalDeposits   = $totalNetworkDeposits ?: $directDeposits;
// Full-tree withdrawals
if ($ibLvlMap) {
    $wPh = implode(',', array_keys($ibLvlMap));
    $totalWithdrawals = (float)dbVal("SELECT COALESCE(SUM(w.amount),0) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id IN($wPh) AND w.status='approved'");
} else {
    $totalWithdrawals = dbCount("SELECT COALESCE(SUM(w.amount),0) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE c.ib_id=? AND w.status='approved'",[$id]);
}
$activeClients  = dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=? AND status='active'",[$id]);
$subIbCount     = dbCount("SELECT COUNT(*) FROM crm_ibs WHERE parent_ib_id=?",[$id]);
$totalLots      = dbCount("SELECT COALESCE(SUM(lots),0) FROM crm_ib_commissions WHERE ib_id=?",[$id]);

$pageTitle='IB: '.e($ib->name); $pageSection='ibs';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-handshake"></i><?= e($ib->name) ?></h1><div class="breadcrumb"><a href="ibs.php">IB Partners</a> / #<?= $id ?></div></div>
  <div class="flex-row">
    <a href="ib_commission_regen.php" class="btn btn-outline" style="border-color:var(--ora);color:var(--ora)"><i class="fa-solid fa-arrows-rotate"></i> Regen Commissions</a>
    <a href="ib_group_commissions.php" class="btn btn-outline"><i class="fa-solid fa-percent"></i> Group Rates</a>
    <a href="?id=<?= $id ?>&download_csv=1" class="btn btn-outline"><i class="fa-solid fa-file-arrow-down"></i> Download Report</a>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card"><div class="val"><?= number_format($totalNetworkClients) ?></div><div class="lbl">Network Clients</div></div>
  <div class="stat-card blue"><div class="val"><?= (int)$activeClients ?></div><div class="lbl">Active Clients</div></div>
  <div class="stat-card green"><div class="val"><?= money($totalDeposits) ?></div><div class="lbl">Network Deposits</div></div>
  <div class="stat-card orange"><div class="val"><?= money($totalWithdrawals) ?></div><div class="lbl">Network Withdrawals</div></div>
  <div class="stat-card purple"><div class="val"><?= money($totalEarned) ?></div><div class="lbl">Total Earned</div></div>
  <div class="stat-card"><div class="val"><?= money($pendingComm) ?></div><div class="lbl">Pending Commission</div></div>
  <div class="stat-card green"><div class="val"><?= number_format((float)$totalLots,2) ?></div><div class="lbl">Total Lots</div></div>
  <div class="stat-card blue"><div class="val"><?= (int)$subIbCount ?></div><div class="lbl">Sub-IBs</div></div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:320px 1fr">

<!-- Edit form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>IB Info</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="update_ib">
    <div class="form-group"><label class="form-label">Name</label><input type="text" name="name" class="form-control" required value="<?= e($ib->name) ?>"></div>
    <div class="form-group"><label class="form-label">Email (read-only)</label><input type="text" class="form-control" value="<?= e($ib->email) ?>" readonly style="opacity:.6"></div>
    <div class="form-group"><label class="form-label">Phone</label><input type="text" name="phone" class="form-control" value="<?= e($ib->phone??'') ?>"></div>
    <div class="form-group"><label class="form-label">Country</label><input type="text" name="country" class="form-control" value="<?= e($ib->country??'') ?>"></div>
    <div class="form-group" id="ib-lot-row">
      <label class="form-label">Global Lot Rate ($ per lot)</label>
      <input type="number" name="global_lot_rate" class="form-control" value="<?= $ib->global_lot_rate??0 ?>" min="0" step="0.0001" placeholder="e.g. 2.50">
      <div class="form-hint">Used as fallback when no level-specific or group-specific lot rate is set</div>
    </div>
    <div class="form-group"><label class="form-label">Status</label>
      <select name="status" class="form-control">
        <option value="pending"   <?= $ib->status=='pending'?'selected':'' ?>>Pending</option>
        <option value="active"    <?= $ib->status=='active'?'selected':'' ?>>Active</option>
        <option value="suspended" <?= $ib->status=='suspended'?'selected':'' ?>>Suspended</option>
      </select>
    </div>
    <div class="form-group"><label class="form-label">Referral Code</label><input type="text" class="form-control" value="<?= e($ib->referral_code??'') ?>" readonly style="opacity:.6"></div>
    <div class="form-group"><label class="form-label">Notes</label><textarea name="notes" class="form-control" rows="3"><?= e($ib->notes??'') ?></textarea></div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-save"></i> Update</button>
  </form>
</div>

<!-- Right column -->
<div>
<!-- ── Level-wise Clients ─────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i>Network Clients (<?= number_format($totalNetworkClients) ?>)</h2>
    <?php if($maxLvl>0): ?><span style="font-size:.8rem;color:var(--fg2)"><?= $maxLvl ?> level<?= $maxLvl!=1?'s':'' ?> deep</span><?php endif; ?>
  </div>

  <!-- Level summary cards -->
  <?php if($lvlStats): ?>
  <div style="display:flex;gap:8px;flex-wrap:wrap;padding:12px 16px;border-bottom:1px solid var(--bor)">
    <a href="?id=<?= $id ?>&cq=<?= urlencode($csearch) ?>&clvl=0" style="text-decoration:none">
      <div style="min-width:80px;background:var(--bg2);border:2px solid <?= !$clvlFilter?'var(--acc)':'var(--bor)' ?>;border-radius:10px;padding:8px 12px;text-align:center;cursor:pointer">
        <div style="font-size:1.1rem;font-weight:700"><?= number_format($totalNetworkClients) ?></div>
        <div style="font-size:.7rem;color:var(--fg2);font-weight:600;margin-top:2px">All</div>
      </div>
    </a>
    <?php foreach($lvlStats as $lvl=>$st):
      $lc = $lvlColors[($lvl-1) % count($lvlColors)]; $isAct = ($clvlFilter===$lvl);
    ?>
    <a href="?id=<?= $id ?>&cq=<?= urlencode($csearch) ?>&clvl=<?= $lvl ?>" style="text-decoration:none">
      <div style="min-width:80px;background:var(--bg2);border:2px solid <?= $isAct?$lc:'var(--bor)' ?>;border-radius:10px;padding:8px 12px;text-align:center;cursor:pointer;transition:border-color .15s">
        <div style="font-size:1.1rem;font-weight:700;color:<?= $lc ?>"><?= number_format($st['cnt']) ?></div>
        <div style="font-size:.7rem;color:var(--fg2);font-weight:600;margin-top:2px">Level <?= $lvl ?></div>
        <div style="font-size:.68rem;color:var(--fg3)"><?= money($st['dep']) ?></div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- Search / filter bar -->
  <div style="padding:10px 16px;border-bottom:1px solid var(--bor)">
    <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="id" value="<?= $id ?>">
      <?php if($clvlFilter): ?><input type="hidden" name="clvl" value="<?= $clvlFilter ?>"><?php endif; ?>
      <input type="text" name="cq" class="form-control" placeholder="Search client name / email…" value="<?= e($csearch) ?>" style="max-width:260px">
      <button type="submit" class="btn btn-outline" style="padding:6px 14px"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
      <?php if($csearch||$clvlFilter): ?><a href="?id=<?= $id ?>" class="btn btn-outline" style="padding:6px 14px">Clear</a><?php endif; ?>
      <span style="margin-left:auto;color:var(--fg2);font-size:.83rem"><?= number_format($cTotal) ?> client<?= $cTotal!=1?'s':'' ?></span>
    </form>
  </div>

  <?php if(!$levelClients): ?>
  <div class="empty"><i class="fa-solid fa-user-group"></i><p>No clients found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr>
        <th style="width:52px">Level</th>
        <th>Name</th><th>Email</th><th>MT5</th>
        <th>Status</th><th>Total Deposits</th><th>Joined</th><th></th>
      </tr></thead>
      <tbody>
      <?php foreach($levelClients as $c):
        $lvl = (int)$c->client_level;
        $lc  = $lvlColors[max(0,$lvl-1) % count($lvlColors)];
      ?>
      <tr>
        <td style="text-align:center">
          <span title="Level <?= $lvl ?>" style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;background:<?= $lc ?>22;color:<?= $lc ?>;font-size:.72rem;font-weight:700;border:1px solid <?= $lc ?>55">L<?= $lvl ?></span>
        </td>
        <td><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc);font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a></td>
        <td style="font-size:.83rem;color:var(--fg2)"><?= e($c->email) ?></td>
        <td><code style="font-size:.8rem"><?= $c->mt5_login ?: '—' ?></code></td>
        <td><?= badge($c->status) ?></td>
        <td style="font-weight:600;color:var(--green)"><?= money($c->total_dep) ?></td>
        <td style="font-size:.8rem;color:var(--fg2)"><?= date('d M Y',strtotime($c->created_at)) ?></td>
        <td><?php if($c->mt5_login): ?>
          <button class="btn btn-xs btn-outline" style="border-color:var(--acc);color:var(--acc)"
            onclick="ibViewMt5(<?= (int)$c->mt5_login ?>, '<?= e(addslashes($c->first_name.' '.$c->last_name)) ?>')">
            <i class="fa-solid fa-satellite-dish"></i> Live
          </button>
        <?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if($cPages > 1): ?>
  <div class="pg">
    <div class="pg-info">Page <?= $cpage ?> of <?= $cPages ?></div>
    <div class="pg-btns">
      <?php for($i=max(1,$cpage-3);$i<=min($cPages,$cpage+3);$i++): ?>
      <a href="?id=<?= $id ?>&cq=<?= urlencode($csearch) ?>&clvl=<?= $clvlFilter ?>&cp=<?= $i ?>"
         class="pg-btn<?= $i===$cpage?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Commissions -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-percent"></i>Commission History</h2></div>
  <?php if(!$commissions): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No commissions yet.</p></div><?php else: ?>
  <div style="overflow-x:auto"><table><thead><tr><th>Date</th><th>Client</th><th>Type</th><th>Level</th><th>Symbol</th><th>Lots</th><th>MT5 Group</th><th>Amount</th><th>Status</th></tr></thead><tbody>
  <?php foreach($commissions as $c): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($c->created_at)) ?></td>
    <td style="font-size:13px"><?= e($c->first_name.' '.$c->last_name) ?></td>
    <td><?php if(($c->commission_type??'deposit')==='trade'): ?><span class="badge badge-green"><i class="fa-solid fa-chart-line"></i> Trade</span><?php else: ?><span class="badge badge-orange"><i class="fa-solid fa-piggy-bank"></i> Deposit</span><?php endif; ?></td>
    <td style="text-align:center"><span style="background:rgba(108,140,255,0.12);color:var(--acc);padding:2px 7px;border-radius:10px;font-size:11px">L<?= (int)($c->level??1) ?></span></td>
    <td style="font-weight:600;font-size:12px"><?= !empty($c->symbol) ? e($c->symbol) : '—' ?></td>
    <td style="text-align:right;color:var(--acc);font-weight:600;font-size:12px"><?= ($c->lots??0) > 0 ? number_format((float)$c->lots, 2) : '—' ?></td>
    <td><code style="font-size:11px;color:var(--fg2)"><?= !empty($c->mt5_group) ? e($c->mt5_group) : '—' ?></code></td>
    <td class="text-green"><?= money($c->amount) ?></td>
    <td><?= badge($c->status) ?></td>
  </tr><?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- Withdrawal Requests -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-money-bill-transfer"></i>Withdrawal Requests</h2></div>
  <?php if(!$withdrawals): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawal requests.</p></div><?php else: ?>
  <table><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Status</th><th>Action</th></tr></thead><tbody>
  <?php foreach($withdrawals as $w): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y',strtotime($w->created_at)) ?></td>
    <td class="text-orange" style="font-weight:700"><?= money($w->amount) ?></td>
    <td style="font-size:12px"><?= e($w->method??'Bank Transfer') ?></td>
    <td><?= badge($w->status) ?></td>
    <td>
      <?php if($w->status==='pending'): ?>
      <form method="post" style="display:inline" onsubmit="return confirm('Approve commission payment?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="pay_commission"><input type="hidden" name="wid" value="<?= $w->id ?>">
        <button type="submit" class="btn btn-xs btn-success"><i class="fa-solid fa-check"></i></button>
      </form>
      <form method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="reject_withdrawal"><input type="hidden" name="wid" value="<?= $w->id ?>">
        <button type="submit" class="btn btn-xs btn-danger"><i class="fa-solid fa-xmark"></i></button>
      </form>
      <?php endif; ?>
    </td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

</div></div>
<!-- MT5 Live Data Modal -->
<div class="modal-overlay" id="ib-mt5-modal">
  <div class="modal" style="max-width:660px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-satellite-dish"></i> Live MT5 Data &mdash; <span id="ib-mt5-modal-label"></span></h3>
      <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
    </div>
    <div class="modal-body" id="ib-mt5-modal-body"></div>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function renderMt5Detail(data){
  if(data.error)return '<div class="alert alert-danger">'+data.error+'</div>';
  const a=data.account||data, ps=data.openPositions||[], dc=data.recentDealsCount??'&mdash;';
  const fmt=v=>'$'+parseFloat(v||0).toFixed(2);
  const ml=parseFloat(a.margin||a.Margin||0)>0?Math.round(parseFloat(a.equity||a.Equity||0)/parseFloat(a.margin||a.Margin||0)*100)+'%':'&mdash;';
  let html=`<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;font-size:13px;margin-bottom:14px">
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Login</div><strong>#${a.login||a.Login}</strong></div>
    <div style="background:rgba(34,197,94,.1);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Balance</div><strong style="color:#22c55e">${fmt(a.balance||a.Balance)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Equity</div><strong>${fmt(a.equity||a.Equity)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Free Margin</div><strong>${fmt(a.marginFree||a.MarginFree)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Leverage</div><strong>1:${a.leverage||a.Leverage||'&mdash;'}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Group</div><strong>${a.group||a.Group||'&mdash;'}</strong></div>
    </div><div style="display:grid;grid-template-columns:repeat(2,1fr);gap:6px;font-size:12px;margin-bottom:12px">
    <div><span style="color:var(--fg2)">Name:</span> <strong>${a.name||a.Name||'&mdash;'}</strong></div>
    <div><span style="color:var(--fg2)">Currency:</span> <strong>${a.currency||a.Currency||'USD'}</strong></div>
    <div><span style="color:var(--fg2)">Margin Level:</span> <strong>${ml}</strong></div>
    <div><span style="color:var(--fg2)">Recent Deals (7d):</span> <strong>${dc}</strong></div>
  </div>`;
  if(ps.length){
    html+=`<div style="font-size:11px;font-weight:600;margin-bottom:6px;color:var(--fg2)">OPEN POSITIONS (${ps.length})</div><div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:11px"><thead><tr style="background:rgba(0,0,0,.15)"><th style="padding:5px 7px">Ticket</th><th style="padding:5px 7px">Symbol</th><th style="padding:5px 7px;text-align:right">Volume</th><th style="padding:5px 7px;text-align:right">P&amp;L</th></tr></thead><tbody>`;
    ps.forEach(p=>{const pnl=parseFloat(p.profit||p.Profit||0);html+=`<tr><td style="padding:4px 7px;color:var(--fg2)">${p.ticket||p.Ticket}</td><td style="padding:4px 7px;font-weight:600">${p.symbol||p.Symbol}</td><td style="padding:4px 7px;text-align:right">${parseFloat(p.volume||p.Volume||0).toFixed(2)}</td><td style="padding:4px 7px;text-align:right;color:${pnl>=0?'#22c55e':'#ef4444'};font-weight:600">${pnl>=0?'+':''}${pnl.toFixed(2)}</td></tr>`;});
    html+='</tbody></table></div>';
  } else { html+='<p style="color:var(--fg2);font-size:12px;margin:0"><i class="fa-solid fa-inbox"></i> No open positions.</p>'; }
  return html;
}
function ibViewMt5(login, name){
  document.getElementById('ib-mt5-modal-label').textContent = name+' (#'+login+')';
  document.getElementById('ib-mt5-modal-body').innerHTML = '<div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin"></i> Fetching live data from MT5 Manager…</div>';
  document.getElementById('ib-mt5-modal').classList.add('open');
  fetch('/ajax_mt5_account?login='+login)
    .then(r=>r.json())
    .then(d=>{ document.getElementById('ib-mt5-modal-body').innerHTML = renderMt5Detail(d); })
    .catch(()=>{ document.getElementById('ib-mt5-modal-body').innerHTML = '<div class="alert alert-danger">Failed to reach MT5 Manager.</div>'; });
}
</script><?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
