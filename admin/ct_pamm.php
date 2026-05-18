<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $msg = 'CSRF error'; $msgType = 'danger'; goto RENDER; }
    $act = $_POST['action'] ?? '';

    if ($act === 'update_pamm_settings') {
        $id = (int)($_POST['master_id'] ?? 0);
        $rollover_type   = in_array($_POST['rollover_type'] ?? '', ['manual','scheduled','both']) ? $_POST['rollover_type'] : 'manual';
        $rollover_hour   = max(0, min(23, (int)($_POST['rollover_hour'] ?? 0)));
        $rollover_freeze = max(0, min(60, (int)($_POST['rollover_freeze_min'] ?? 0)));
        $alloc_method    = in_array($_POST['pamm_allocation_method'] ?? '', ['realloc_on_deposit_withdrawal','no_action_on_deposit'])
                           ? $_POST['pamm_allocation_method'] : 'realloc_on_deposit_withdrawal';
        dbAffect(
            "UPDATE ct_master_profiles SET rollover_type=?, rollover_hour=?, rollover_freeze_min=?, pamm_allocation_method=? WHERE id=? AND account_type='pamm'",
            [$rollover_type, $rollover_hour, $rollover_freeze, $alloc_method, $id]
        );
        audit($admin->id, $admin->name, 'ct_pamm_settings_update', 'ct_master', $id, "rollover_type=$rollover_type, hour=$rollover_hour");
        $msg = 'PAMM settings updated.'; $msgType = 'success';

    } elseif ($act === 'execute_pamm_request') {
        $id = (int)($_POST['request_id'] ?? 0);
        $req = dbRow("SELECT * FROM ct_pamm_requests WHERE id=?", [$id]);
        if (!$req || $req->status !== 'pending') { $msg = 'Request not found or already processed.'; $msgType = 'danger'; goto RENDER; }
        dbAffect(
            "UPDATE ct_pamm_requests SET status='executed', executed_at=NOW(), executed_by=? WHERE id=?",
            [$admin->id, $id]
        );
        audit($admin->id, $admin->name, 'ct_pamm_request_execute', 'ct_pamm_request', $id, "Executed {$req->request_type} of {$req->amount} {$req->currency}");
        $msg = 'Request executed successfully.'; $msgType = 'success';

    } elseif ($act === 'cancel_pamm_request') {
        $id   = (int)($_POST['request_id'] ?? 0);
        $req  = dbRow("SELECT * FROM ct_pamm_requests WHERE id=?", [$id]);
        if (!$req || $req->status !== 'pending') { $msg = 'Request not found or already processed.'; $msgType = 'danger'; goto RENDER; }
        $note = trim($_POST['cancel_note'] ?? 'Cancelled by admin');
        dbAffect(
            "UPDATE ct_pamm_requests SET status='cancelled', notes=? WHERE id=?",
            [$note, $id]
        );
        audit($admin->id, $admin->name, 'ct_pamm_request_cancel', 'ct_pamm_request', $id, "Cancelled: $note");
        $msg = 'Request cancelled.'; $msgType = 'success';

    } elseif ($act === 'execute_rollover') {
        $masterId = (int)($_POST['master_id'] ?? 0);
        $count = (int)dbVal("SELECT COUNT(*) FROM ct_pamm_requests WHERE master_profile_id=? AND status='pending'", [$masterId]);
        if ($count === 0) { $msg = 'No pending requests for this master.'; $msgType = 'danger'; goto RENDER; }
        dbAffect(
            "UPDATE ct_pamm_requests SET status='executed', executed_at=NOW(), executed_by=? WHERE master_profile_id=? AND status='pending'",
            [$admin->id, $masterId]
        );
        audit($admin->id, $admin->name, 'ct_pamm_rollover_execute', 'ct_master', $masterId, "Manually executed rollover — $count requests marked executed");
        $msg = "Rollover executed: $count pending request(s) marked as executed."; $msgType = 'success';
    }
}

RENDER:
// ── Data ─────────────────────────────────────────────────────────────────────
$pammMasters = dbRows(
    "SELECT m.*,
            (SELECT COUNT(*) FROM ct_user_subscriptions s WHERE s.master_profile_id=m.id AND s.status IN ('active','paused')) AS investors_count
     FROM ct_master_profiles m
     WHERE m.account_type='pamm'
     ORDER BY m.display_name"
);

$filterType  = $_GET['type'] ?? 'all';
$typeWhere   = '';
if ($filterType === 'deposit')    $typeWhere = "AND r.request_type='deposit'";
if ($filterType === 'withdrawal') $typeWhere = "AND r.request_type='withdrawal'";

$pammRequests = dbRows(
    "SELECT r.*,
            c.first_name, c.last_name, c.email AS client_email,
            m.display_name AS master_name, m.mt5_login AS master_mt5,
            adm.name AS executor_name
     FROM ct_pamm_requests r
     LEFT JOIN crm_clients c  ON c.id = r.client_id
     LEFT JOIN ct_master_profiles m ON m.id = r.master_profile_id
     LEFT JOIN crm_admins adm ON adm.id = r.executed_by
     WHERE 1=1 $typeWhere
     ORDER BY FIELD(r.status,'pending','executed','cancelled'), r.created_at DESC
     LIMIT 500"
);

$totalPammMasters   = count($pammMasters);
$totalPammInvestors = array_sum(array_column($pammMasters, 'investors_count'));
$pendingPammReqs    = (int)dbVal("SELECT COUNT(*) FROM ct_pamm_requests WHERE status='pending'");
$totalPammAum       = (float)dbVal("SELECT COALESCE(SUM(aum_usd),0) FROM ct_master_profiles WHERE account_type='pamm'");

$activeTab = $_GET['tab'] ?? 'masters';

$pageTitle   = 'PAMM Management';
$pageSection = 'ct_pamm';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4">
  <i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?>
</div>
<?php endif; ?>

<!-- ── Header ──────────────────────────────────────────────────────── -->
<div class="page-header mb-4">
  <div>
    <h1 class="page-title"><i class="fa-solid fa-chart-pie" style="color:var(--purple,#a78bfa)"></i> PAMM Management</h1>
    <p class="page-sub">Manage PAMM master accounts, rollover settings, and investor deposit/withdrawal requests</p>
  </div>
</div>

<!-- ── Stats ───────────────────────────────────────────────────────── -->
<div class="stats-grid mb-4" style="grid-template-columns:repeat(4,1fr)">
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(167,139,250,.15);color:var(--purple,#a78bfa)"><i class="fa-solid fa-chart-pie"></i></div>
    <div class="stat-info">
      <div class="stat-val"><?= $totalPammMasters ?></div>
      <div class="stat-lbl">PAMM Masters</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(79,140,255,.15);color:var(--acc)"><i class="fa-solid fa-user-group"></i></div>
    <div class="stat-info">
      <div class="stat-val"><?= $totalPammInvestors ?></div>
      <div class="stat-lbl">PAMM Investors</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(251,191,36,.15);color:var(--ora)"><i class="fa-solid fa-clock"></i></div>
    <div class="stat-info">
      <div class="stat-val"><?= $pendingPammReqs ?></div>
      <div class="stat-lbl">Pending Requests</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(34,197,94,.15);color:var(--gre)"><i class="fa-solid fa-dollar-sign"></i></div>
    <div class="stat-info">
      <div class="stat-val">$<?= number_format($totalPammAum, 0) ?></div>
      <div class="stat-lbl">Total PAMM AUM</div>
    </div>
  </div>
</div>

<!-- ── Tabs ────────────────────────────────────────────────────────── -->
<div class="tab-bar mb-4">
  <a href="?tab=masters" class="tab-item <?= $activeTab==='masters'?'active':'' ?>">
    <i class="fa-solid fa-chart-pie"></i> PAMM Masters
    <span class="tab-badge"><?= $totalPammMasters ?></span>
  </a>
  <a href="?tab=requests" class="tab-item <?= $activeTab==='requests'?'active':'' ?>">
    <i class="fa-solid fa-list-check"></i> PAMM Requests
    <?php if ($pendingPammReqs > 0): ?>
    <span class="tab-badge tab-badge-orange"><?= $pendingPammReqs ?></span>
    <?php endif; ?>
  </a>
</div>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- TAB 1: PAMM Masters                                                 -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<?php if ($activeTab === 'masters'): ?>
<?php if (empty($pammMasters)): ?>
<div class="empty">
  <i class="fa-solid fa-chart-pie fa-2x mb-3" style="opacity:.3"></i>
  <h3>No PAMM Masters</h3>
  <p>No master profiles with account_type='pamm' exist yet. Create them in Master Profiles with the PAMM type.</p>
</div>
<?php else: ?>
<div class="card">
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>MT5 Login</th>
          <th>Display Name</th>
          <th>Rollover Type</th>
          <th>Allocation Method</th>
          <th>Investors</th>
          <th>AUM (USD)</th>
          <th>Return %</th>
          <th>Drawdown %</th>
          <th>Score</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pammMasters as $m): ?>
        <tr>
          <td><span style="font-family:monospace;color:var(--acc)">#<?= $m->mt5_login ?></span></td>
          <td>
            <div style="font-weight:600"><?= e($m->display_name) ?></div>
            <?php if ($m->is_verified): ?><span class="badge badge-green" style="font-size:10px"><i class="fa-solid fa-badge-check"></i> Verified</span><?php endif; ?>
          </td>
          <td>
            <?php
            $rtBadge = ['manual'=>'badge-orange','scheduled'=>'badge-green','both'=>'badge'];
            $rtLabel = ['manual'=>'Manual','scheduled'=>'Scheduled','both'=>'Both'];
            ?>
            <span class="badge <?= $rtBadge[$m->rollover_type] ?? 'badge' ?>"><?= $rtLabel[$m->rollover_type] ?? e($m->rollover_type) ?></span>
            <?php if ($m->rollover_type !== 'manual'): ?>
            <div style="font-size:11px;color:var(--muted);margin-top:2px">Hour: <?= (int)$m->rollover_hour ?>:00 | Freeze: <?= (int)$m->rollover_freeze_min ?>m</div>
            <?php endif; ?>
          </td>
          <td>
            <span style="font-size:12px;color:var(--fg2)">
              <?= $m->pamm_allocation_method === 'no_action_on_deposit' ? 'No Action on Deposit' : 'Realloc on Dep/Wdw' ?>
            </span>
          </td>
          <td><strong><?= (int)$m->investors_count ?></strong></td>
          <td><strong>$<?= number_format((float)$m->aum_usd, 0) ?></strong></td>
          <td>
            <?php $ret = (float)$m->return_total_pct; ?>
            <span style="color:<?= $ret >= 0 ? 'var(--gre)' : 'var(--red)' ?>;font-weight:600">
              <?= $ret >= 0 ? '+' : '' ?><?= number_format($ret, 2) ?>%
            </span>
          </td>
          <td>
            <span style="color:var(--red);font-weight:600"><?= number_format((float)$m->max_drawdown_pct, 2) ?>%</span>
          </td>
          <td><?= number_format((float)$m->score, 1) ?></td>
          <td>
            <?php if ($m->is_blocked): ?>
            <span class="badge badge-red"><i class="fa-solid fa-ban"></i> Blocked</span>
            <?php else: ?>
            <span class="badge badge-green"><i class="fa-solid fa-circle-check"></i> Active</span>
            <?php endif; ?>
            <?php if (!$m->is_public): ?><br><span class="badge" style="font-size:10px;margin-top:2px"><i class="fa-solid fa-eye-slash"></i> Hidden</span><?php endif; ?>
          </td>
          <td>
            <div style="display:flex;gap:5px;flex-wrap:wrap">
              <a href="?tab=requests&master=<?= $m->id ?>" class="btn btn-sm btn-outline">
                <i class="fa-solid fa-list-check"></i> Requests
              </a>
              <form method="POST" style="display:inline" onsubmit="return confirm('Execute rollover and mark all pending requests for this master as executed?')">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="execute_rollover">
                <input type="hidden" name="master_id" value="<?= $m->id ?>">
                <button type="submit" class="btn btn-sm btn-success">
                  <i class="fa-solid fa-play"></i> Execute Rollover
                </button>
              </form>
              <button class="btn btn-sm btn-primary" onclick="openPammEditModal(<?= htmlspecialchars(json_encode([
                'id'                   => $m->id,
                'display_name'         => $m->display_name,
                'rollover_type'        => $m->rollover_type,
                'rollover_hour'        => (int)$m->rollover_hour,
                'rollover_freeze_min'  => (int)$m->rollover_freeze_min,
                'pamm_allocation_method' => $m->pamm_allocation_method,
              ]), ENT_QUOTES) ?>)">
                <i class="fa-solid fa-pen"></i> Edit Settings
              </button>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════════════ -->
<!-- TAB 2: PAMM Requests                                                -->
<!-- ═══════════════════════════════════════════════════════════════════ -->
<?php if ($activeTab === 'requests'): ?>
<div class="alert alert-info mb-3" style="background:rgba(79,140,255,.1);border:1px solid rgba(79,140,255,.25);border-radius:10px;padding:12px 16px;font-size:13px;color:var(--fg2)">
  <i class="fa-solid fa-circle-info" style="color:var(--acc)"></i>
  <strong>Note:</strong> PAMM deposits/withdrawals are processed during rollover. Execute manually or wait for the scheduled rollover.
</div>

<!-- Filter by type -->
<div class="ct-filters mb-3" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <span style="font-size:13px;color:var(--muted);font-weight:600">Filter:</span>
  <a href="?tab=requests&type=all" class="btn btn-sm <?= $filterType==='all'?'btn-primary':'btn-outline' ?>">All</a>
  <a href="?tab=requests&type=deposit" class="btn btn-sm <?= $filterType==='deposit'?'btn-primary':'btn-outline' ?>">
    <i class="fa-solid fa-download"></i> Deposits
  </a>
  <a href="?tab=requests&type=withdrawal" class="btn btn-sm <?= $filterType==='withdrawal'?'btn-primary':'btn-outline' ?>">
    <i class="fa-solid fa-upload"></i> Withdrawals
  </a>
</div>

<?php if (empty($pammRequests)): ?>
<div class="empty">
  <i class="fa-solid fa-list-check fa-2x mb-3" style="opacity:.3"></i>
  <h3>No PAMM Requests</h3>
  <p>No PAMM deposit or withdrawal requests match the current filter.</p>
</div>
<?php else: ?>
<div class="card">
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>#ID</th>
          <th>Client</th>
          <th>Master</th>
          <th>Type</th>
          <th>Amount</th>
          <th>Status</th>
          <th>Date</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($pammRequests as $r): ?>
        <tr>
          <td><span style="font-family:monospace;color:var(--muted)">#<?= $r->id ?></span></td>
          <td>
            <?php if ($r->client_id): ?>
            <a href="client_view.php?id=<?= $r->client_id ?>" style="font-weight:600;color:var(--acc)">
              <?= e(trim($r->first_name.' '.$r->last_name)) ?: '—' ?>
            </a>
            <div style="font-size:11px;color:var(--muted)"><?= e($r->client_email) ?></div>
            <?php else: ?>
            <span class="text-muted">—</span>
            <?php endif; ?>
          </td>
          <td>
            <div style="font-weight:600"><?= e($r->master_name) ?></div>
            <div style="font-size:11px;color:var(--muted)">MT5 #<?= $r->master_mt5 ?></div>
          </td>
          <td>
            <?php if ($r->request_type === 'deposit'): ?>
            <span class="badge badge-green"><i class="fa-solid fa-download"></i> Deposit</span>
            <?php else: ?>
            <span class="badge badge-orange"><i class="fa-solid fa-upload"></i> Withdrawal</span>
            <?php endif; ?>
          </td>
          <td>
            <strong><?= money((float)$r->amount) ?></strong>
            <span style="font-size:11px;color:var(--muted)"><?= e($r->currency) ?></span>
          </td>
          <td>
            <?php if ($r->status === 'pending'): ?>
            <span class="badge badge-orange"><i class="fa-solid fa-clock"></i> Pending</span>
            <?php elseif ($r->status === 'executed'): ?>
            <span class="badge badge-green"><i class="fa-solid fa-check-circle"></i> Executed</span>
            <?php if ($r->executed_at): ?>
            <div style="font-size:11px;color:var(--muted);margin-top:2px"><?= ago($r->executed_at) ?></div>
            <?php endif; ?>
            <?php if ($r->executor_name): ?>
            <div style="font-size:11px;color:var(--muted)">by <?= e($r->executor_name) ?></div>
            <?php endif; ?>
            <?php elseif ($r->status === 'cancelled'): ?>
            <span class="badge badge-red"><i class="fa-solid fa-ban"></i> Cancelled</span>
            <?php if ($r->notes): ?>
            <div style="font-size:11px;color:var(--muted);margin-top:2px" title="<?= e($r->notes) ?>">
              <?= e(mb_substr($r->notes, 0, 40)).(mb_strlen($r->notes)>40?'…':'') ?>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <span class="badge"><?= e($r->status) ?></span>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;color:var(--muted)"><?= ago($r->created_at) ?></td>
          <td>
            <?php if ($r->status === 'pending'): ?>
            <div style="display:flex;gap:5px;flex-wrap:wrap">
              <form method="POST" style="display:inline" onsubmit="return confirm('Execute this PAMM request now?')">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="execute_pamm_request">
                <input type="hidden" name="request_id" value="<?= $r->id ?>">
                <button type="submit" class="btn btn-sm btn-success">
                  <i class="fa-solid fa-check"></i> Execute
                </button>
              </form>
              <button class="btn btn-sm btn-danger" onclick="openCancelReqModal(<?= $r->id ?>)">
                <i class="fa-solid fa-ban"></i> Cancel
              </button>
            </div>
            <?php else: ?>
            <span style="font-size:12px;color:var(--muted)">—</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- ── Edit PAMM Settings Modal ─────────────────────────────────────── -->
<div class="modal-overlay" id="pammEditModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal" style="max-width:500px">
    <div class="modal-header">
      <h2><i class="fa-solid fa-chart-pie" style="color:var(--purple,#a78bfa)"></i> PAMM Settings — <span id="pammModalName"></span></h2>
      <button class="modal-close" onclick="document.getElementById('pammEditModal').classList.remove('open')">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_pamm_settings">
      <input type="hidden" name="master_id" id="pammMasterId" value="0">
      <input type="hidden" name="tab" value="masters">

      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Rollover Type</label>
          <select name="rollover_type" id="pammRolloverType" class="form-control" onchange="toggleRolloverHour(this.value)">
            <option value="manual">Manual</option>
            <option value="scheduled">Scheduled</option>
            <option value="both">Both (Manual + Scheduled)</option>
          </select>
        </div>
        <div id="rolloverHourRow" class="form-row" style="display:none">
          <div class="form-group">
            <label class="form-label">Rollover Hour (0–23 UTC)</label>
            <input type="number" name="rollover_hour" id="pammRolloverHour" class="form-control" value="0" min="0" max="23">
          </div>
          <div class="form-group">
            <label class="form-label">Freeze Window (minutes before rollover)</label>
            <input type="number" name="rollover_freeze_min" id="pammFreezeMins" class="form-control" value="30" min="0" max="60">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Allocation Method</label>
          <select name="pamm_allocation_method" id="pammAllocMethod" class="form-control">
            <option value="realloc_on_deposit_withdrawal">Reallocate on Deposit / Withdrawal</option>
            <option value="no_action_on_deposit">No Action on Deposit</option>
          </select>
          <small style="font-size:11px;color:var(--muted);margin-top:4px;display:block">
            Controls how investor balances are re-weighted when deposits or withdrawals occur between rollovers.
          </small>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="document.getElementById('pammEditModal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Settings</button>
      </div>
    </form>
  </div>
</div>

<!-- ── Cancel Request Modal ─────────────────────────────────────────── -->
<div class="modal-overlay" id="cancelReqModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal" style="max-width:440px">
    <div class="modal-header">
      <h2><i class="fa-solid fa-ban" style="color:var(--red)"></i> Cancel PAMM Request</h2>
      <button class="modal-close" onclick="document.getElementById('cancelReqModal').classList.remove('open')">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="cancel_pamm_request">
      <input type="hidden" name="request_id" id="cancelReqId" value="0">
      <input type="hidden" name="tab" value="requests">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Cancellation Note <small style="font-weight:400">(optional)</small></label>
          <textarea name="cancel_note" class="form-control" rows="2" placeholder="Reason for cancellation…"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="document.getElementById('cancelReqModal').classList.remove('open')">Back</button>
        <button type="submit" class="btn btn-danger"><i class="fa-solid fa-ban"></i> Cancel Request</button>
      </div>
    </form>
  </div>
</div>

<style>
.page-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px}
.page-title{font-size:22px;font-weight:800;display:flex;align-items:center;gap:10px;margin:0}
.page-sub{font-size:13px;color:var(--muted);margin-top:4px}
.tab-bar{display:flex;gap:2px;border-bottom:2px solid var(--bor)}
.tab-item{display:flex;align-items:center;gap:7px;padding:10px 18px;font-size:13px;font-weight:600;color:var(--fg2);text-decoration:none;border-radius:8px 8px 0 0;border:1px solid transparent;border-bottom:none;transition:.15s;position:relative;bottom:-2px}
.tab-item:hover{color:var(--fg1);background:var(--bg2)}
.tab-item.active{color:var(--acc);background:var(--bg2);border-color:var(--bor);border-bottom-color:var(--bg2)}
.tab-badge{background:var(--bor);color:var(--fg2);border-radius:10px;padding:1px 7px;font-size:11px;font-weight:700}
.tab-badge-orange{background:rgba(251,191,36,.2);color:var(--ora)}
.stat-card{background:var(--bg2);border:1px solid var(--bor);border-radius:12px;padding:16px;display:flex;align-items:center;gap:14px}
.stat-icon{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.stat-val{font-size:22px;font-weight:800;color:var(--fg1)}
.stat-lbl{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}
.ct-filters{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:12px 16px}
.empty{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:60px 40px;text-align:center;color:var(--muted)}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openPammEditModal(data) {
    document.getElementById('pammModalName').textContent   = data.display_name;
    document.getElementById('pammMasterId').value          = data.id;
    document.getElementById('pammRolloverType').value      = data.rollover_type;
    document.getElementById('pammRolloverHour').value      = data.rollover_hour;
    document.getElementById('pammFreezeMins').value        = data.rollover_freeze_min;
    document.getElementById('pammAllocMethod').value       = data.pamm_allocation_method;
    toggleRolloverHour(data.rollover_type);
    document.getElementById('pammEditModal').classList.add('open');
}

function toggleRolloverHour(type) {
    document.getElementById('rolloverHourRow').style.display = (type === 'manual') ? 'none' : 'grid';
}

function openCancelReqModal(reqId) {
    document.getElementById('cancelReqId').value = reqId;
    document.getElementById('cancelReqModal').classList.add('open');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
