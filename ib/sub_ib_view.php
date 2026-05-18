<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── Security: target must be anywhere in current IB's downline ───────────────
// Walk up via parent_ib_id until we reach the current IB (allowed) or root (denied)
function isInDownline(int $targetId, int $rootId): bool {
    $visited = [];
    $cur = $targetId;
    while ($cur && !isset($visited[$cur])) {
        $visited[$cur] = true;
        $parent = (int)dbVal("SELECT parent_ib_id FROM crm_ibs WHERE id=?", [$cur]);
        if ($parent === $rootId) return true;
        $cur = $parent;
    }
    return false;
}

$subIbId = (int)($_GET['id'] ?? 0);
$sub = $subIbId ? dbRow("SELECT * FROM crm_ibs WHERE id=?", [$subIbId]) : null;
if (!$sub || (!($sub->parent_ib_id == $ib->id) && !isInDownline($subIbId, $ib->id))) {
    http_response_code(403);
    die('Access denied — this IB is not in your network.');
}

// ── Build breadcrumb trail (from sub up to current IB) ───────────────────────
$breadcrumbs = [];
$cur = $sub;
while ($cur && (int)$cur->id !== (int)$ib->id) {
    array_unshift($breadcrumbs, $cur);
    $cur = $cur->parent_ib_id ? dbRow("SELECT * FROM crm_ibs WHERE id=?", [(int)$cur->parent_ib_id]) : null;
}

// ── Filters ──────────────────────────────────────────────────────────────────
$period = $_GET['period'] ?? 'all';
switch ($period) {
    case 'this_month': $fromDate = date('Y-m-01'); $toDate = date('Y-m-d'); break;
    case 'last_3':     $fromDate = date('Y-m-d', strtotime('-3 months')); $toDate = date('Y-m-d'); break;
    case 'last_6':     $fromDate = date('Y-m-d', strtotime('-6 months')); $toDate = date('Y-m-d'); break;
    default:           $fromDate = '2000-01-01'; $toDate = date('Y-m-d'); break;
}

// ── Summary stats for this sub-IB ────────────────────────────────────────────
$totalClients = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?", [$sub->id]);
$totalEarned  = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?", [$sub->id]);
$pendingComm  = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$sub->id]);
$paidComm     = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='paid'", [$sub->id]);
$totalLots    = (float)dbVal("SELECT IFNULL(SUM(lots),0)  FROM crm_ib_commissions WHERE ib_id=? AND commission_type='trade'", [$sub->id]);
$thisMonth    = (float)dbVal(
    "SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND DATE_FORMAT(created_at,'%Y-%m')=?",
    [$sub->id, date('Y-m')]);

// ── Clients of this sub-IB with their trading stats ──────────────────────────
$clients = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.mt5_login, c.status, c.created_at,
        IFNULL(SUM(CASE WHEN ic.commission_type='trade' THEN ic.lots  ELSE 0 END),0)   AS lots_traded,
        IFNULL(SUM(ic.amount),0)                                                        AS comm_generated,
        MAX(ic.created_at)                                                              AS last_activity
     FROM crm_clients c
     LEFT JOIN crm_ib_commissions ic ON ic.client_id=c.id AND ic.ib_id=?
     WHERE c.ib_id=?
     GROUP BY c.id
     ORDER BY comm_generated DESC",
    [$sub->id, $sub->id]);

// ── Commission history in selected period ────────────────────────────────────
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 30;
$commTotal = (int)dbVal(
    "SELECT COUNT(*) FROM crm_ib_commissions ic
     WHERE ic.ib_id=? AND DATE(ic.created_at) BETWEEN ? AND ?",
    [$sub->id, $fromDate, $toDate]);
$commissions = dbRows(
    "SELECT ic.*, CONCAT(c.first_name,' ',c.last_name) AS client_name
     FROM crm_ib_commissions ic
     LEFT JOIN crm_clients c ON c.id=ic.client_id
     WHERE ic.ib_id=? AND DATE(ic.created_at) BETWEEN ? AND ?
     ORDER BY ic.created_at DESC
     LIMIT $perPage OFFSET ".(($page-1)*$perPage),
    [$sub->id, $fromDate, $toDate]);
$pages = max(1, ceil($commTotal / $perPage));

// ── Monthly chart data (last 6 months) ───────────────────────────────────────
$chartLabels = $chartLots = $chartComm = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $chartLabels[] = date('M Y', strtotime("-$i months"));
    $chartComm[]   = (float)dbVal(
        "SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND DATE_FORMAT(created_at,'%Y-%m')=?",
        [$sub->id, $m]);
    $chartLots[]   = (float)dbVal(
        "SELECT IFNULL(SUM(lots),0) FROM crm_ib_commissions WHERE ib_id=? AND commission_type='trade' AND DATE_FORMAT(created_at,'%Y-%m')=?",
        [$sub->id, $m]);
}

$periodLabel = ['this_month'=>'This Month','last_3'=>'Last 3 Mo','last_6'=>'Last 6 Mo','all'=>'All Time'][$period];

// ── Sub-IBs of this IB (their direct children) ───────────────────────────────
$ownSubIbs = dbRows(
    "SELECT i.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS total_clients,
        (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS total_earned,
        (SELECT IFNULL(SUM(ic.lots),0)   FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade') AS total_lots,
        (SELECT COUNT(*) FROM crm_ibs child WHERE child.parent_ib_id=i.id) AS own_sub_count
     FROM crm_ibs i WHERE i.parent_ib_id=? ORDER BY total_earned DESC",
    [$sub->id]);

$pageTitle = 'Sub-IB: '.e($sub->name); $pageSection = 'sub_ibs';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-tie"></i><?= e($sub->name) ?></h1>
    <div class="breadcrumb" style="display:flex;align-items:center;gap:4px;flex-wrap:wrap">
      <a href="sub_ibs.php" style="color:var(--fg2)">Sub-IB Network</a>
      <?php foreach ($breadcrumbs as $bc): ?>
      <span style="color:var(--muted)">&rsaquo;</span>
      <?php if ((int)$bc->id === (int)$sub->id): ?>
      <span style="color:var(--fg);font-weight:600"><?= e($bc->name) ?></span>
      <?php else: ?>
      <a href="sub_ib_view.php?id=<?= $bc->id ?>&period=<?= e($period) ?>" style="color:var(--fg2)"><?= e($bc->name) ?></a>
      <?php endif; ?>
      <?php endforeach; ?>
      <span style="color:var(--muted);font-size:12px">&mdash; <?= e($sub->email) ?> &mdash; <code><?= e($sub->referral_code) ?></code></span>
      <?= badge($sub->status) ?>
    </div>
  </div>
  <div style="display:flex;gap:8px">
    <?php foreach(['all'=>'All Time','this_month'=>'This Month','last_3'=>'Last 3 Mo','last_6'=>'Last 6 Mo'] as $v=>$l): ?>
    <a href="?id=<?= $sub->id ?>&period=<?= $v ?>" class="btn <?= $period===$v?'btn-primary':'btn-outline' ?>"><?= $l ?></a>
    <?php endforeach; ?>
  </div>
</div>

<!-- Summary Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:18px">
  <div class="stat-card green"><div class="val"><?= money($totalEarned) ?></div><div class="lbl">Total Commission</div></div>
  <div class="stat-card orange"><div class="val"><?= money($pendingComm) ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card"><div class="val"><?= money($paidComm) ?></div><div class="lbl">Paid Out</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($totalLots,2) ?></div><div class="lbl">Total Lots</div></div>
  <div class="stat-card"><div class="val"><?= $totalClients ?></div><div class="lbl">Clients</div></div>
  <div class="stat-card"><div class="val"><?= money($thisMonth) ?></div><div class="lbl">This Month</div></div>
</div>

<!-- Charts row -->
<div class="grid-2col" style="margin-bottom:18px">
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Monthly Commission</h2></div>
    <div class="card-body"><canvas id="chartComm" height="180"></canvas></div>
  </div>
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i>Monthly Lots Traded</h2></div>
    <div class="card-body"><canvas id="chartLots" height="180"></canvas></div>
  </div>
</div>

<!-- Clients Table -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i><?= e($sub->name) ?>'s Clients (<?= count($clients) ?>)</h2>
  </div>
  <?php if (empty($clients)): ?>
  <div class="empty"><i class="fa-solid fa-users"></i><p>No clients under this sub-IB yet.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead><tr><th>Client</th><th>MT5</th><th>Status</th><th>Lots Traded</th><th>Commission Generated</th><th>Last Activity</th><th>Joined</th></tr></thead>
    <tbody>
    <?php foreach ($clients as $cl): ?>
    <tr>
      <td>
        <div style="font-weight:600"><?= e($cl->first_name.' '.$cl->last_name) ?></div>
        <div style="font-size:11px;color:var(--muted)"><?= e($cl->email) ?></div>
      </td>
      <td><?php
        if ($cl->mt5_login) {
            echo '<code>'.$cl->mt5_login.'</code>';
            $extraAccts = (int)dbVal("SELECT COUNT(*) FROM crm_client_accounts WHERE client_id=? AND is_primary=0", [$cl->id]);
            if ($extraAccts > 0) echo ' <span style="font-size:11px;color:var(--acc)">+' . $extraAccts . '</span>';
        } else echo '<span style="color:var(--muted)">—</span>';
      ?></td>
      <td><?= badge($cl->status) ?></td>
      <td style="font-weight:<?= (float)$cl->lots_traded>0?'700':'400' ?>">
        <?= number_format((float)$cl->lots_traded,2) ?>
      </td>
      <td class="<?= (float)$cl->comm_generated>0?'text-green':'' ?>" style="font-weight:<?= (float)$cl->comm_generated>0?'700':'400' ?>">
        <?= money($cl->comm_generated) ?>
      </td>
      <td style="font-size:11px;color:var(--muted)">
        <?= $cl->last_activity ? ago($cl->last_activity) : '—' ?>
      </td>
      <td style="font-size:11px;color:var(--muted)"><?= date('d M Y', strtotime($cl->created_at)) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- Sub-IBs of this IB -->
<?php if (!empty($ownSubIbs)): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-sitemap"></i><?= e($sub->name) ?>'s Sub-IBs (<?= count($ownSubIbs) ?>)</h2>
  </div>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead><tr><th>Name</th><th>Email</th><th>Code</th><th>Status</th><th>Clients</th><th>Lots</th><th>Commission</th><th>Their Sub-IBs</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($ownSubIbs as $osib): ?>
    <tr>
      <td style="font-weight:600"><?= e($osib->name) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($osib->email) ?></td>
      <td><code style="background:var(--bor);padding:2px 6px;border-radius:4px;font-size:12px"><?= e($osib->referral_code) ?></code></td>
      <td><?= badge($osib->status) ?></td>
      <td><?= $osib->total_clients ?></td>
      <td style="font-weight:600"><?= number_format((float)$osib->total_lots,2) ?></td>
      <td class="text-green"><?= money($osib->total_earned) ?></td>
      <td style="color:var(--muted);font-size:12px">
        <?= $osib->own_sub_count > 0 ? '<span class="badge badge-info">'.$osib->own_sub_count.' sub-IB'.(($osib->own_sub_count)!=1?'s':'').'</span>' : '—' ?>
      </td>
      <td>
        <a href="sub_ib_view.php?id=<?= $osib->id ?>&period=<?= e($period) ?>" class="btn btn-xs btn-outline">
          <i class="fa-solid fa-magnifying-glass"></i> View
        </a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<!-- Commission History -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i>Commission History — <?= e($periodLabel) ?> (<?= $commTotal ?> entries)</h2>
  </div>
  <?php if (empty($commissions)): ?>
  <div class="empty"><i class="fa-solid fa-percent"></i><p>No commissions in this period.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead><tr><th>Date</th><th>Client</th><th>Type</th><th>Symbol</th><th>Lots</th><th>Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($commissions as $cm): ?>
    <tr>
      <td style="font-size:12px;color:var(--muted);white-space:nowrap"><?= date('d M Y H:i', strtotime($cm->created_at)) ?></td>
      <td style="font-size:13px"><?= e($cm->client_name ?: '—') ?></td>
      <td>
        <?php if ($cm->commission_type === 'trade'): ?>
        <span class="badge badge-info"><i class="fa-solid fa-chart-line"></i> Trade</span>
        <?php else: ?>
        <span class="badge badge-orange"><i class="fa-solid fa-piggy-bank"></i> Deposit</span>
        <?php endif; ?>
      </td>
      <td style="font-family:monospace;font-size:12px"><?= e($cm->symbol ?: '—') ?></td>
      <td><?= (float)($cm->lots??0)>0 ? number_format((float)$cm->lots,2) : '—' ?></td>
      <td style="font-weight:700;color:#22c55e"><?= money($cm->amount) ?></td>
      <td><?= badge($cm->status) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <!-- Pagination -->
  <?php if ($pages > 1): ?>
  <div style="display:flex;gap:6px;padding:14px 16px;flex-wrap:wrap">
    <?php for ($pg=1; $pg<=$pages; $pg++): ?>
    <a href="?id=<?= $sub->id ?>&period=<?= e($period) ?>&p=<?= $pg ?>"
       style="padding:4px 10px;border-radius:6px;font-size:13px;text-decoration:none;
              background:<?= $pg===$page?'var(--acc)':'var(--bor)' ?>;
              color:<?= $pg===$page?'#fff':'var(--fg)' ?>">
      <?= $pg ?>
    </a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  const labels = <?= json_encode($chartLabels) ?>;
  const comm   = <?= json_encode($chartComm) ?>;
  const lots   = <?= json_encode($chartLots) ?>;
  const opts   = { responsive:true, plugins:{legend:{display:false}}, scales:{y:{beginAtZero:true}} };
  new Chart(document.getElementById('chartComm'), {
    type:'line',
    data:{labels, datasets:[{data:comm,borderColor:'#22c55e',backgroundColor:'rgba(34,197,94,0.08)',
          borderWidth:2,pointRadius:4,fill:true,tension:0.35}]},
    options:{...opts, scales:{y:{beginAtZero:true, ticks:{callback:v=>'$'+v.toFixed(2)}}}}
  });
  new Chart(document.getElementById('chartLots'), {
    type:'bar',
    data:{labels, datasets:[{data:lots,backgroundColor:'rgba(108,140,255,0.6)',borderRadius:4}]},
    options:opts
  });
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
