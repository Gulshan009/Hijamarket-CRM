<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST actions ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    // ── Save program (create or update) ──────────────────────────────────────
    if ($act === 'save_program') {
        $progId   = (int)($_POST['program_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $platform = $_POST['platform'] ?? 'mt5';
        $period   = $_POST['period'] ?? 'monthly';

        $allowedPlatforms = ['mt4', 'mt5'];
        $allowedPeriods   = ['daily', 'weekly', 'monthly'];

        if (!$name) { $msg = 'Program name is required.'; $msgType = 'danger'; }
        elseif (!in_array($platform, $allowedPlatforms)) { $msg = 'Invalid platform.'; $msgType = 'danger'; }
        elseif (!in_array($period, $allowedPeriods)) { $msg = 'Invalid period.'; $msgType = 'danger'; }
        else {
            // Build tiers JSON
            $tierMins   = $_POST['tier_min_lots'] ?? [];
            $tierMaxes  = $_POST['tier_max_lots'] ?? [];
            $tierRates  = $_POST['tier_rate_pct'] ?? [];
            $tiers = [];
            foreach ($tierMins as $i => $tmin) {
                $tmin  = (float)$tmin;
                $tmax  = isset($tierMaxes[$i]) && $tierMaxes[$i] !== '' ? (float)$tierMaxes[$i] : null;
                $trate = (float)($tierRates[$i] ?? 0);
                if ($tmin >= 0 && $trate > 0) {
                    $tiers[] = ['min_lots' => $tmin, 'max_lots' => $tmax, 'rate_pct' => $trate];
                }
            }
            usort($tiers, fn($a, $b) => $a['min_lots'] <=> $b['min_lots']);
            $tiersJson = json_encode($tiers);

            if ($progId) {
                dbAffect("UPDATE crm_cashback_programs SET name=?,platform=?,period=?,tiers=?,updated_at=NOW() WHERE id=?",
                    [$name, $platform, $period, $tiersJson, $progId]);
                audit($admin->id, $admin->name, 'cashback_program_updated', 'cashback_program', $progId, $name);
                $msg = 'Program updated.'; $msgType = 'success';
            } else {
                $newId = dbExec("INSERT INTO crm_cashback_programs (name,platform,period,tiers,is_active,created_at) VALUES (?,?,?,?,1,NOW())",
                    [$name, $platform, $period, $tiersJson]);
                audit($admin->id, $admin->name, 'cashback_program_created', 'cashback_program', $newId, $name);
                $msg = 'Program created.'; $msgType = 'success';
            }
        }
    }

    // ── Toggle program ────────────────────────────────────────────────────────
    elseif ($act === 'toggle_program') {
        $progId = (int)($_POST['program_id'] ?? 0);
        if ($progId) {
            $cur = (int)dbVal("SELECT is_active FROM crm_cashback_programs WHERE id=?", [$progId]);
            $new = $cur ? 0 : 1;
            dbAffect("UPDATE crm_cashback_programs SET is_active=? WHERE id=?", [$new, $progId]);
            audit($admin->id, $admin->name, 'cashback_program_toggled', 'cashback_program', $progId, $new ? 'activated' : 'deactivated');
            $msg = 'Program '.($new ? 'activated' : 'deactivated').'.'; $msgType = 'success';
        }
    }

    // ── Delete program ────────────────────────────────────────────────────────
    elseif ($act === 'delete_program') {
        $progId = (int)($_POST['program_id'] ?? 0);
        if ($progId) {
            $hasPending = (int)dbVal("SELECT COUNT(*) FROM crm_cashback_records WHERE program_id=? AND status='pending'", [$progId]);
            if ($hasPending) { $msg = 'Cannot delete — program has pending records.'; $msgType = 'danger'; }
            else {
                dbAffect("DELETE FROM crm_cashback_programs WHERE id=?", [$progId]);
                audit($admin->id, $admin->name, 'cashback_program_deleted', 'cashback_program', $progId, '');
                $msg = 'Program deleted.'; $msgType = 'success';
            }
        }
    }

    // ── Pay single cashback record ────────────────────────────────────────────
    elseif ($act === 'pay_cashback') {
        $recId = (int)($_POST['record_id'] ?? 0);
        if ($recId) {
            $rec = dbRow("SELECT cr.*,c.mt5_login FROM crm_cashback_records cr JOIN crm_clients c ON c.id=cr.client_id WHERE cr.id=? AND cr.status='pending'", [$recId]);
            if ($rec && $rec->mt5_login) {
                $res = apiPost('/api/balance/deposit', [
                    'login'   => (int)$rec->mt5_login,
                    'amount'  => (float)$rec->cashback_amount,
                    'comment' => 'Cashback payout record #'.$recId,
                ]);
                if (!empty($res['success'])) {
                    dbAffect("UPDATE crm_cashback_records SET status='paid',paid_at=NOW(),deal_id=? WHERE id=?",
                        [$res['dealId'] ?? 0, $recId]);
                    notify('client', (int)$rec->client_id, 'Cashback Credited',
                        "Your cashback of ".money((float)$rec->cashback_amount)." has been credited to account #".(int)$rec->mt5_login.".");
                    audit($admin->id, $admin->name, 'cashback_paid', 'cashback_record', $recId,
                        "Client #{$rec->client_id} amount: {$rec->cashback_amount} deal: ".($res['dealId']??0));
                    $msg = 'Cashback credited to MT5 account.'; $msgType = 'success';
                } else {
                    $msg = 'MT5 credit failed: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
                }
            }
        }
    }

    // ── Bulk pay all pending ──────────────────────────────────────────────────
    elseif ($act === 'bulk_pay') {
        $progFilter = (int)($_POST['bulk_program_id'] ?? 0);
        $where  = "cr.status='pending'";
        $params = [];
        if ($progFilter) { $where .= ' AND cr.program_id=?'; $params[] = $progFilter; }
        $pending = dbRows("SELECT cr.*,c.mt5_login FROM crm_cashback_records cr JOIN crm_clients c ON c.id=cr.client_id WHERE $where ORDER BY cr.id", $params);
        $paid = $failed = 0;
        foreach ($pending as $rec) {
            if (!$rec->mt5_login) { $failed++; continue; }
            $res = apiPost('/api/balance/deposit', [
                'login'   => (int)$rec->mt5_login,
                'amount'  => (float)$rec->cashback_amount,
                'comment' => 'Cashback payout record #'.$rec->id,
            ]);
            if (!empty($res['success'])) {
                dbAffect("UPDATE crm_cashback_records SET status='paid',paid_at=NOW(),deal_id=? WHERE id=?",
                    [$res['dealId'] ?? 0, $rec->id]);
                notify('client', (int)$rec->client_id, 'Cashback Credited',
                    "Your cashback of ".money((float)$rec->cashback_amount)." has been credited to your account.");
                $paid++;
            } else { $failed++; }
        }
        audit($admin->id, $admin->name, 'cashback_bulk_paid', 'cashback_records', 0, "Paid $paid, failed $failed".($progFilter ? " for program #$progFilter" : ''));
        $msg = "Bulk pay complete: $paid credited".($failed ? ", $failed failed." : '.'); $msgType = $failed ? 'warning' : 'success';
    }
}

// ── Data ──────────────────────────────────────────────────────────────────────
$programs = dbRows("SELECT p.*,
    (SELECT COUNT(DISTINCT client_id) FROM crm_cashback_records r WHERE r.program_id=p.id AND r.status='pending') AS pending_clients,
    (SELECT COUNT(*) FROM crm_cashback_records r WHERE r.program_id=p.id) AS total_records,
    (SELECT COALESCE(SUM(r.cashback_amount),0) FROM crm_cashback_records r WHERE r.program_id=p.id AND r.status='paid') AS paid_amount
    FROM crm_cashback_programs p ORDER BY p.is_active DESC, p.created_at DESC");

$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 30;
$_cbdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$_cbdcp = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$rWhere  = "WHERE 1=1"; $rParams = [];
if (isDemoMode()) { $rWhere .= ' AND c.is_demo=1'; }
$filterProg   = (int)($_GET['prog'] ?? 0);
$filterStatus = $_GET['status'] ?? '';
if ($filterProg) { $rWhere .= ' AND r.program_id=?'; $rParams[] = $filterProg; }
if ($filterStatus && in_array($filterStatus, ['pending','paid','cancelled'])) { $rWhere .= ' AND r.status=?'; $rParams[] = $filterStatus; }

$totalRec = (int)dbVal("SELECT COUNT(*) FROM crm_cashback_records r JOIN crm_clients c ON c.id=r.client_id $rWhere", $rParams);
$records  = dbRows("SELECT r.*,
    CONCAT(c.first_name,' ',c.last_name) AS client_name, c.email AS client_email,
    p.name AS program_name, p.platform AS program_platform
    FROM crm_cashback_records r
    JOIN crm_clients c ON c.id=r.client_id
    JOIN crm_cashback_programs p ON p.id=r.program_id
    $rWhere ORDER BY r.created_at DESC LIMIT $perPage OFFSET ".(($page - 1) * $perPage), $rParams);
$pages = max(1, ceil($totalRec / $perPage));

// Stats
$totalPrograms    = (int)dbVal("SELECT COUNT(*) FROM crm_cashback_programs");
$totalPending     = (int)dbVal("SELECT COUNT(*) FROM crm_cashback_records WHERE status='pending'$_cbdcp");
$totalPaidAmount  = (float)dbVal("SELECT COALESCE(SUM(cashback_amount),0) FROM crm_cashback_records WHERE status='paid'$_cbdcp");
$pendingAmount    = (float)dbVal("SELECT COALESCE(SUM(cashback_amount),0) FROM crm_cashback_records WHERE status='pending'$_cbdcp");

$pageTitle = 'Cashback Programs'; $pageSection = 'cashback';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-circle-dollar-to-slot"></i> Cashback Programs</h1>
    <div class="breadcrumb">Manage cashback programs and client records</div>
  </div>
  <div class="page-hdr-right">
    <?php if ($totalPending > 0): ?>
    <form method="POST" style="display:inline" onsubmit="return confirm('Mark ALL <?= $totalPending ?> pending records as paid?')">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bulk_pay">
      <input type="hidden" name="bulk_program_id" value="0">
      <button class="btn btn-success"><i class="fa-solid fa-check-double"></i> Bulk Pay All (<?= $totalPending ?>)</button>
    </form>
    <?php endif; ?>
    <button class="btn btn-primary" onclick="openProgramModal()"><i class="fa-solid fa-plus"></i> New Program</button>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="val"><?= $totalPrograms ?></div>
    <div class="lbl">Total Programs</div>
    <i class="fa-solid fa-layer-group stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= $totalPending ?></div>
    <div class="lbl">Pending Records</div>
    <i class="fa-solid fa-clock stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($pendingAmount) ?></div>
    <div class="lbl">Pending Amount</div>
    <i class="fa-solid fa-hourglass-half stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= money($totalPaidAmount) ?></div>
    <div class="lbl">Total Paid</div>
    <i class="fa-solid fa-circle-check stat-icon"></i>
  </div>
</div>

<!-- ── Programs Table ─────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-layer-group"></i> Programs <span class="badge badge-secondary" style="font-size:11px"><?= count($programs) ?></span></h2>
    <button class="btn btn-sm btn-primary" onclick="openProgramModal()"><i class="fa-solid fa-plus"></i> New Program</button>
  </div>
  <?php if (!$programs): ?>
  <div class="empty"><i class="fa-solid fa-circle-dollar-to-slot"></i><p>No cashback programs yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>Name</th>
      <th>Platform</th>
      <th>Period</th>
      <th>Tiers Summary</th>
      <th>Pending Clients</th>
      <th>Total Paid</th>
      <th>Status</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($programs as $pg): ?>
    <?php
      $tiers = json_decode($pg->tiers, true) ?: [];
      $tierSummary = '';
      if ($tiers) {
          $parts = [];
          foreach ($tiers as $t) {
              $max  = isset($t['max_lots']) && $t['max_lots'] !== null ? number_format((float)$t['max_lots'], 2) : '+';
              $parts[] = number_format((float)$t['min_lots'], 2).'–'.$max.' lots: '.$t['rate_pct'].'%';
          }
          $tierSummary = implode(', ', array_slice($parts, 0, 2)).(count($parts) > 2 ? ' +'.( count($parts)-2).' more' : '');
      }
    ?>
    <tr>
      <td style="font-weight:600"><?= e($pg->name) ?></td>
      <td>
        <?= strtoupper($pg->platform) === 'MT5'
            ? '<span class="badge badge-info">MT5</span>'
            : '<span class="badge badge-secondary">MT4</span>' ?>
      </td>
      <td style="font-size:12px"><?= ucfirst($pg->period) ?></td>
      <td style="font-size:11.5px;color:var(--fg2);max-width:240px">
        <?= $tierSummary ? e($tierSummary) : '<span class="text-muted">No tiers</span>' ?>
      </td>
      <td style="text-align:center">
        <?php if ($pg->pending_clients > 0): ?>
          <span class="badge badge-orange"><?= $pg->pending_clients ?></span>
        <?php else: ?>
          <span class="text-muted">0</span>
        <?php endif; ?>
      </td>
      <td style="font-weight:600;color:var(--green)"><?= money((float)$pg->paid_amount) ?></td>
      <td><?= $pg->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-secondary">Inactive</span>' ?></td>
      <td>
        <div style="display:flex;gap:4px;flex-wrap:wrap">
          <button class="btn btn-xs btn-outline" onclick="editProgram(<?= htmlspecialchars(json_encode($pg), ENT_QUOTES) ?>)" title="Edit"><i class="fa-solid fa-pen"></i></button>
          <form method="POST" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_program">
            <input type="hidden" name="program_id" value="<?= $pg->id ?>">
            <button class="btn btn-xs <?= $pg->is_active ? 'btn-warning' : 'btn-success' ?>" title="<?= $pg->is_active ? 'Deactivate' : 'Activate' ?>">
              <i class="fa-solid <?= $pg->is_active ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i>
            </button>
          </form>
          <?php if ($pg->pending_clients > 0): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Pay all pending records for this program?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_pay">
            <input type="hidden" name="bulk_program_id" value="<?= $pg->id ?>">
            <button class="btn btn-xs btn-success" title="Pay All Pending"><i class="fa-solid fa-check-double"></i></button>
          </form>
          <?php endif; ?>
          <?php if (!$pg->pending_clients && !$pg->total_records): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this program?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_program">
            <input type="hidden" name="program_id" value="<?= $pg->id ?>">
            <button class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
          </form>
          <?php endif; ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- ── Cashback Records ────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header" style="flex-wrap:wrap;gap:10px">
    <h2><i class="fa-solid fa-receipt"></i> Cashback Records <span class="badge badge-secondary" style="font-size:11px"><?= number_format($totalRec) ?></span></h2>
    <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap">
      <select name="prog" class="form-control" style="width:180px">
        <option value="">All Programs</option>
        <?php foreach ($programs as $pg): ?>
        <option value="<?= $pg->id ?>" <?= $filterProg === (int)$pg->id ? 'selected' : '' ?>><?= e($pg->name) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status" class="form-control" style="width:130px">
        <option value="">All Statuses</option>
        <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="paid"    <?= $filterStatus === 'paid'    ? 'selected' : '' ?>>Paid</option>
        <option value="cancelled" <?= $filterStatus === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm">Filter</button>
      <?php if ($filterProg || $filterStatus): ?><a href="cashback.php" class="btn btn-outline btn-sm">Reset</a><?php endif; ?>
    </form>
  </div>
  <?php if (!$records): ?>
  <div class="empty"><i class="fa-solid fa-receipt"></i><p>No cashback records found.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>Client</th>
      <th>MT5 Login</th>
      <th>Program</th>
      <th>Lots Traded</th>
      <th>Cashback</th>
      <th>Period</th>
      <th>Status</th>
      <th>Paid At</th>
      <th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach ($records as $rec): ?>
    <tr>
      <td>
        <a href="client_view.php?id=<?= $rec->client_id ?>" style="color:var(--acc);font-weight:500"><?= e($rec->client_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($rec->client_email) ?></div>
      </td>
      <td style="font-family:monospace;font-size:13px"><?= $rec->mt5_login ?: '—' ?></td>
      <td>
        <div style="font-size:13px;font-weight:500"><?= e($rec->program_name) ?></div>
        <div style="font-size:11px;color:var(--fg2)"><?= strtoupper($rec->program_platform) ?></div>
      </td>
      <td style="font-weight:600"><?= number_format((float)$rec->lots_traded, 2) ?></td>
      <td style="font-weight:700;color:var(--green)"><?= money((float)$rec->cashback_amount) ?></td>
      <td style="font-size:12px;color:var(--fg2)">
        <?= $rec->period_start ? date('d M', strtotime($rec->period_start)) : '—' ?>
        <?= $rec->period_end ? ' – '.date('d M Y', strtotime($rec->period_end)) : '' ?>
      </td>
      <td><?= badge($rec->status) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= $rec->paid_at ? ago($rec->paid_at) : '—' ?></td>
      <td>
        <?php if ($rec->status === 'pending'): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Mark this cashback as paid?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="pay_cashback">
          <input type="hidden" name="record_id" value="<?= $rec->id ?>">
          <button class="btn btn-xs btn-success"><i class="fa-solid fa-check"></i> Pay</button>
        </form>
        <?php else: ?>
        <span style="font-size:11px;color:var(--fg2)">—</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++): ?>
    <a href="?<?= http_build_query(array_merge($_GET, ['p' => $i])) ?>" class="pg-btn<?= $page === $i ? ' active' : '' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div></div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- ── Program Modal ──────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="programModal">
  <div class="modal" style="max-width:600px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-circle-dollar-to-slot"></i> <span id="programModalTitle">New Cashback Program</span></h3>
      <button class="modal-close" onclick="closeProgramModal()">&#10005;</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="programForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_program">
        <input type="hidden" name="program_id" id="programId" value="">

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
          <div class="form-group" style="grid-column:1/-1">
            <label class="form-label">Program Name *</label>
            <input name="name" id="pg_name" class="form-control" placeholder="e.g. Standard MT5 Monthly Cashback" required>
          </div>
          <div class="form-group">
            <label class="form-label">Platform</label>
            <select name="platform" id="pg_platform" class="form-control">
              <option value="mt5">MT5</option>
              <option value="mt4">MT4</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Calculation Period</label>
            <select name="period" id="pg_period" class="form-control">
              <option value="monthly">Monthly</option>
              <option value="weekly">Weekly</option>
              <option value="daily">Daily</option>
            </select>
          </div>
        </div>

        <!-- Tiers editor -->
        <div style="margin-top:10px">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
            <label class="form-label" style="margin:0">Cashback Tiers</label>
            <button type="button" class="btn btn-sm btn-outline" onclick="addCbTier()"><i class="fa-solid fa-plus"></i> Add Tier</button>
          </div>
          <div style="background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:var(--rs);padding:12px">
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:8px;margin-bottom:6px">
              <span style="font-size:11px;font-weight:600;color:var(--fg2);text-transform:uppercase">Min Lots</span>
              <span style="font-size:11px;font-weight:600;color:var(--fg2);text-transform:uppercase">Max Lots</span>
              <span style="font-size:11px;font-weight:600;color:var(--fg2);text-transform:uppercase">Rate (%)</span>
              <span></span>
            </div>
            <div id="cbTiersContainer"></div>
            <div id="cbTiersEmpty" style="font-size:12px;color:var(--fg2);padding:6px 0">No tiers yet — click Add Tier to begin.</div>
          </div>
          <div style="font-size:11px;color:var(--fg2);margin-top:6px"><i class="fa-solid fa-circle-info"></i> Leave Max Lots blank for open-ended top tier. Rate is percentage of cashback on lots traded.</div>
        </div>

        <div class="modal-footer" style="margin-top:18px">
          <button type="button" class="btn btn-outline" onclick="closeProgramModal()">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save Program</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE, ENT_QUOTES) ?>">
var cbTierCount = 0;

function openProgramModal() {
  document.getElementById('programModalTitle').textContent = 'New Cashback Program';
  document.getElementById('programId').value = '';
  document.getElementById('programForm').reset();
  document.getElementById('cbTiersContainer').innerHTML = '';
  cbTierCount = 0;
  document.getElementById('cbTiersEmpty').style.display = '';
  document.getElementById('programModal').classList.add('open');
}
function closeProgramModal() {
  document.getElementById('programModal').classList.remove('open');
}

function addCbTier(minLots, maxLots, ratePct) {
  document.getElementById('cbTiersEmpty').style.display = 'none';
  var c = document.getElementById('cbTiersContainer');
  var idx = cbTierCount++;
  var row = document.createElement('div');
  row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:8px;margin-bottom:6px';
  row.id = 'cbtier_' + idx;
  row.innerHTML =
    '<input type="number" step="0.01" min="0" name="tier_min_lots[]" class="form-control" placeholder="0.00" value="' + (minLots !== undefined ? minLots : '') + '" style="font-size:13px">'
    + '<input type="number" step="0.01" min="0" name="tier_max_lots[]" class="form-control" placeholder="open" value="' + (maxLots !== null && maxLots !== undefined ? maxLots : '') + '" style="font-size:13px">'
    + '<input type="number" step="0.01" min="0.001" name="tier_rate_pct[]" class="form-control" placeholder="0.00" value="' + (ratePct !== undefined ? ratePct : '') + '" style="font-size:13px">'
    + '<button type="button" class="btn btn-xs btn-danger" onclick="removeCbTier(' + idx + ')"><i class="fa-solid fa-times"></i></button>';
  c.appendChild(row);
}

function removeCbTier(idx) {
  var el = document.getElementById('cbtier_' + idx);
  if (el) el.remove();
  if (document.getElementById('cbTiersContainer').children.length === 0) {
    document.getElementById('cbTiersEmpty').style.display = '';
  }
}

function editProgram(pg) {
  document.getElementById('programModalTitle').textContent = 'Edit Program';
  document.getElementById('programId').value = pg.id;
  document.getElementById('pg_name').value = pg.name || '';
  document.getElementById('pg_platform').value = pg.platform || 'mt5';
  document.getElementById('pg_period').value = pg.period || 'monthly';

  // Reset tiers
  document.getElementById('cbTiersContainer').innerHTML = '';
  cbTierCount = 0;
  document.getElementById('cbTiersEmpty').style.display = '';

  if (pg.tiers) {
    var tiers = typeof pg.tiers === 'string' ? JSON.parse(pg.tiers) : pg.tiers;
    if (Array.isArray(tiers) && tiers.length > 0) {
      document.getElementById('cbTiersEmpty').style.display = 'none';
      tiers.forEach(function(t) {
        addCbTier(t.min_lots, t.max_lots, t.rate_pct);
      });
    }
  }

  document.getElementById('programModal').classList.add('open');
}

// Close on overlay click
document.addEventListener('click', function(e) {
  var el = document.getElementById('programModal');
  if (e.target === el) el.classList.remove('open');
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
