<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$status    = $_GET['status']    ?? 'all';
$type      = $_GET['type']      ?? 'all';
$date_from = trim($_GET['date_from'] ?? '');
$date_to   = trim($_GET['date_to']   ?? '');
$page      = max(1, (int)($_GET['p'] ?? 1));
$perPage   = 25;

// ── Build WHERE clause ────────────────────────────────────────────────────────
$where  = 'WHERE ic.ib_id=?';
$params = [$ib->id];
if ($status !== 'all')               { $where .= ' AND ic.status=?';           $params[] = $status; }
if ($type   !== 'all')               { $where .= ' AND ic.commission_type=?';  $params[] = $type;   }
if ($date_from !== '')               { $where .= ' AND ic.created_at >= ?';    $params[] = $date_from . ' 00:00:00'; }
if ($date_to   !== '')               { $where .= ' AND ic.created_at <= ?';    $params[] = $date_to   . ' 23:59:59'; }

// ── CSV export ────────────────────────────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="commissions_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date','Client','Type','Level','Symbol','Lots','Rate/Lot','MT5 Group','Deal ID','Amount','Status']);
    $allComms = dbRows(
        "SELECT ic.*, c.first_name, c.last_name,
                r.lot_rate
         FROM crm_ib_commissions ic
         LEFT JOIN crm_clients c ON c.id = ic.client_id
         LEFT JOIN crm_lot_commission_rates r ON r.mt5_group = ic.mt5_group AND r.level = ic.level
         $where ORDER BY ic.created_at DESC", $params
    );
    foreach ($allComms as $row) {
        fputcsv($out, [
            date('d M Y H:i', strtotime($row->created_at)),
            trim($row->first_name . ' ' . $row->last_name) ?: '—',
            $row->commission_type,
            'L' . (int)($row->level ?? 1),
            $row->symbol ?: '—',
            $row->lots > 0 ? number_format((float)$row->lots, 4) : '0',
            $row->lot_rate > 0 ? number_format((float)$row->lot_rate, 6) : '—',
            $row->mt5_group ?: '—',
            $row->deal_id > 0 ? $row->deal_id : '—',
            number_format((float)$row->amount, 2),
            $row->status,
        ]);
    }
    fclose($out);
    exit;
}

// ── Paginated commission rows (with rate join) ────────────────────────────────
$total = dbCount("SELECT COUNT(*) FROM crm_ib_commissions ic $where", $params);
$comms = dbRows(
    "SELECT ic.*, c.first_name, c.last_name,
            r.lot_rate
     FROM crm_ib_commissions ic
     LEFT JOIN crm_clients c ON c.id = ic.client_id
     LEFT JOIN crm_lot_commission_rates r ON r.mt5_group = ic.mt5_group AND r.level = ic.level
     $where ORDER BY ic.created_at DESC
     LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$pages = max(1, ceil($total / $perPage));

// ── Overall stats ─────────────────────────────────────────────────────────────
$totalEarned = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?", [$ib->id]);
$tradComm    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND commission_type='trade'", [$ib->id]);
$pendingComm = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",        [$ib->id]);
$paidComm    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='paid'",           [$ib->id]);
$totalLots   = (float)dbVal("SELECT COALESCE(SUM(lots),0)   FROM crm_ib_commissions WHERE ib_id=? AND commission_type='trade'", [$ib->id]);

// ── Per-symbol breakdown (trade commissions only, respects date/status filters) ─
$symbolWhere  = str_replace('WHERE ic.ib_id=?', "WHERE ic.ib_id=? AND ic.commission_type='trade' AND ic.symbol != ''", $where);
$symbolRows   = dbRows(
    "SELECT ic.symbol, ic.level, ic.mt5_group,
            COUNT(*) AS trades,
            COALESCE(SUM(ic.lots),0) AS total_lots,
            COALESCE(SUM(ic.amount),0) AS total_amount,
            MAX(r.lot_rate) AS lot_rate
     FROM crm_ib_commissions ic
     LEFT JOIN crm_lot_commission_rates r ON r.mt5_group = ic.mt5_group AND r.level = ic.level
     $symbolWhere
     GROUP BY ic.symbol, ic.level, ic.mt5_group
     ORDER BY total_amount DESC",
    $params
);

// ── Wallet balances ───────────────────────────────────────────────────────────
$walletRow = null;
try {
    $walletRow = dbRow("SELECT comm_balance, wallet_balance, total_earned, total_split FROM crm_ib_wallets WHERE ib_id=?", [$ib->id]);
} catch(\Throwable $e) {}

$pageTitle = 'Commissions'; $pageSection = 'commissions';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-percent"></i>Commission History</h1></div>
  <a href="withdrawal.php" class="btn btn-primary"><i class="fa-solid fa-money-bill-transfer"></i> Request Withdrawal</a>
</div>

<!-- Wallet Balances -->
<?php if($walletRow): ?>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">
  <div style="background:linear-gradient(135deg,rgba(167,139,250,.15),rgba(167,139,250,.05));border:1px solid rgba(167,139,250,.3);border-radius:12px;padding:16px">
    <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:#a78bfa;margin-bottom:6px">
      <i class="fa-solid fa-coins"></i> Commission Account
    </div>
    <div style="font-size:26px;font-weight:800;color:#a78bfa"><?= money($walletRow->comm_balance) ?></div>
    <div style="font-size:12px;color:var(--fg2);margin-top:4px">Earned commissions, pending split to wallet</div>
  </div>
  <div style="background:linear-gradient(135deg,rgba(16,185,129,.15),rgba(16,185,129,.05));border:1px solid rgba(16,185,129,.3);border-radius:12px;padding:16px">
    <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:#10b981;margin-bottom:6px">
      <i class="fa-solid fa-wallet"></i> Withdrawal Wallet
    </div>
    <div style="font-size:26px;font-weight:800;color:#10b981"><?= money($walletRow->wallet_balance) ?></div>
    <div style="font-size:12px;color:var(--fg2);margin-top:4px">Available to withdraw &mdash; <a href="withdrawal.php" style="color:#10b981;font-weight:600">Withdraw now →</a></div>
  </div>
</div>
<?php endif; ?>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-card green"><div class="val"><?= money($totalEarned) ?></div><div class="lbl">Total Earned</div></div>
  <div class="stat-card orange"><div class="val"><?= money($tradComm) ?></div><div class="lbl">Trade Commission</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalLots, 2) ?></div><div class="lbl">Total Lots</div></div>
  <div class="stat-card blue"><div class="val"><?= money($pendingComm) ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card"><div class="val"><?= money($paidComm) ?></div><div class="lbl">Paid Out</div></div>
</div>

<!-- Per-Symbol Breakdown -->
<?php if(!empty($symbolRows)): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-pie"></i>Lot Commission Breakdown by Symbol</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Symbol</th><th>Level</th><th>MT5 Group</th><th>Trades</th><th>Total Lots</th><th>Rate / Lot</th><th>Total Earned</th></tr></thead>
      <tbody>
      <?php foreach($symbolRows as $sr): ?>
      <tr>
        <td class="fw-600"><?= e($sr->symbol) ?></td>
        <td class="tbl-center"><span class="badge-nd text-xs" style="background:rgba(108,140,255,0.12);color:var(--acc);padding:2px 7px;border-radius:10px">L<?= (int)$sr->level ?></span></td>
        <td><code class="text-xs text-muted"><?= e($sr->mt5_group) ?></code></td>
        <td class="tbl-center text-muted"><?= (int)$sr->trades ?></td>
        <td class="fw-600" style="color:var(--acc)"><?= number_format((float)$sr->total_lots, 2) ?></td>
        <td class="text-muted text-xs"><?= $sr->lot_rate > 0 ? '$'.number_format((float)$sr->lot_rate, 4).'/lot' : '—' ?></td>
        <td class="text-green fw-700"><?= money($sr->total_amount) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- Filters -->
<form method="get" style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap;align-items:flex-end">
  <input type="hidden" name="status" value="<?= e($status) ?>">
  <input type="hidden" name="type"   value="<?= e($type) ?>">
  <div>
    <label class="form-label text-xs text-muted" style="margin-bottom:3px">From Date</label>
    <input type="date" name="date_from" class="form-control" style="width:150px" value="<?= e($date_from) ?>">
  </div>
  <div>
    <label class="form-label text-xs text-muted" style="margin-bottom:3px">To Date</label>
    <input type="date" name="date_to" class="form-control" style="width:150px" value="<?= e($date_to) ?>">
  </div>
  <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter</button>
  <?php if($date_from || $date_to): ?>
  <a href="?status=<?= e($status) ?>&type=<?= e($type) ?>" class="btn btn-sm" style="background:rgba(255,80,80,0.12);color:#f87171"><i class="fa-solid fa-xmark"></i> Clear</a>
  <?php endif; ?>
</form>

<div style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap;align-items:center">
  <div class="summary-strip" style="margin-bottom:0">
    <a href="?status=all&type=<?= e($type) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>"     class="<?= $status==='all'?'active':'' ?>"><i class="fa-solid fa-list"></i> All Status</a>
    <a href="?status=pending&type=<?= e($type) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>" class="<?= $status==='pending'?'active':'' ?>"><i class="fa-solid fa-clock"></i> Pending</a>
    <a href="?status=paid&type=<?= e($type) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>"    class="<?= $status==='paid'?'active':'' ?>"><i class="fa-solid fa-circle-check"></i> Paid</a>
  </div>
  <div class="summary-strip" style="margin-bottom:0">
    <a href="?type=all&status=<?= e($status) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>"   class="<?= $type==='all'?'active':'' ?>">All Types</a>
    <a href="?type=trade&status=<?= e($status) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>" class="<?= $type==='trade'?'active':'' ?>"><i class="fa-solid fa-chart-line"></i> Trade (Lot)</a>
    <a href="?type=ib&status=<?= e($status) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>"    class="<?= $type==='ib'?'active':'' ?>"><i class="fa-solid fa-piggy-bank"></i> IB / Deposit</a>
  </div>
  <div style="margin-left:auto">
    <a href="?<?= http_build_query(array_merge($_GET, ['export_csv'=>1])) ?>" class="btn btn-sm" style="background:rgba(34,197,94,0.12);color:#22c55e;border:1px solid rgba(34,197,94,0.3)">
      <i class="fa-solid fa-file-csv"></i> Export CSV
    </a>
  </div>
</div>

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i><?= $total ?> records</h2></div>
  <?php if(!$comms): ?>
  <div class="empty"><i class="fa-solid fa-percent"></i><p>No commission records found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Date</th>
          <th>Client</th>
          <th>Type</th>
          <th>Level</th>
          <th>Symbol</th>
          <th>Lots</th>
          <th>Rate/Lot</th>
          <th>Deal ID</th>
          <th>MT5 Group</th>
          <th>Amount</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach($comms as $c): ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($c->created_at)) ?></td>
        <td><?= e(trim($c->first_name . ' ' . $c->last_name) ?: '—') ?></td>
        <td>
          <?php if(($c->commission_type??'') === 'trade'): ?>
          <span class="badge badge-green"><i class="fa-solid fa-chart-line"></i> Trade</span>
          <?php else: ?>
          <span class="badge badge-orange"><i class="fa-solid fa-piggy-bank"></i> IB</span>
          <?php endif; ?>
        </td>
        <td class="tbl-center">
          <span class="badge-nd text-xs" style="background:rgba(108,140,255,0.12);color:var(--acc);padding:2px 7px;border-radius:10px">L<?= (int)($c->level??1) ?></span>
        </td>
        <td class="fw-600"><?= $c->symbol ? e($c->symbol) : '—' ?></td>
        <td class="tbl-right" style="color:var(--acc);font-weight:600">
          <?php if($c->lots > 0): ?>
          <?= number_format((float)$c->lots, 2) ?>
          <?php else: ?>
          <span class="text-muted">—</span>
          <?php endif; ?>
        </td>
        <td class="tbl-right text-muted text-xs">
          <?= (isset($c->lot_rate) && $c->lot_rate > 0) ? '$'.number_format((float)$c->lot_rate, 4) : '—' ?>
        </td>
        <td class="text-xs text-muted tbl-center">
          <?= ($c->deal_id > 0) ? '<code class="text-xs">'.(int)$c->deal_id.'</code>' : '—' ?>
        </td>
        <td><code class="text-xs text-muted"><?= $c->mt5_group ? e($c->mt5_group) : '—' ?></code></td>
        <td class="text-green fw-700" style="white-space:nowrap">
          <?= money($c->amount) ?>
          <?php if($c->lots > 0 && isset($c->lot_rate) && $c->lot_rate > 0): ?>
          <div class="text-xs text-muted" style="font-weight:400"><?= number_format((float)$c->lots,2) ?> × $<?= number_format((float)$c->lot_rate,4) ?></div>
          <?php endif; ?>
        </td>
        <td><?= badge($c->status) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if($pages>1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?status=<?= e($status) ?>&type=<?= e($type) ?>&date_from=<?= e($date_from) ?>&date_to=<?= e($date_to) ?>&p=<?= $i ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div></div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
