<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── AJAX handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'toggle_robot') {
        $id = (int)($_POST['id'] ?? 0);
        $r  = dbRow("SELECT id, status FROM ct_trading_robots WHERE id=?", [$id]);
        if (!$r) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = ($r->status === 'active') ? 'paused' : 'active';
        dbExec("UPDATE ct_trading_robots SET status=? WHERE id=?", [$new, $id]);
        echo json_encode(['ok'=>true,'status'=>$new]);
        exit;
    }

    if ($act === 'delete_robot') {
        $id = (int)($_POST['id'] ?? 0);
        dbExec("DELETE FROM ct_trading_robots WHERE id=?", [$id]);
        echo json_encode(['ok'=>true]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Form submissions ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg = 'CSRF error'; $msgType = 'danger'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';

    if ($act === 'save_robot') {
        $editId = (int)($_POST['edit_id'] ?? 0);

        // Parse instruments JSON from posted rows
        $symbols = $_POST['instr_symbol'] ?? [];
        $ratios  = $_POST['instr_ratio']  ?? [];
        $instruments = [];
        foreach ($symbols as $i => $sym) {
            $sym = trim($sym);
            if ($sym === '') continue;
            $instruments[] = ['symbol' => $sym, 'ratio_pct' => (float)($ratios[$i] ?? 0)];
        }

        $d = [
            'master_profile_id'  => (int)($_POST['master_profile_id'] ?? 0),
            'name'               => trim($_POST['name'] ?? ''),
            'status'             => in_array($_POST['status'] ?? '', ['active','paused','stopped']) ? $_POST['status'] : 'paused',
            'min_interval_min'   => max(1, (int)($_POST['min_interval_min'] ?? 1)),
            'max_interval_min'   => max(1, (int)($_POST['max_interval_min'] ?? 60)),
            'min_duration_min'   => max(1, (int)($_POST['min_duration_min'] ?? 1)),
            'max_duration_min'   => max(1, (int)($_POST['max_duration_min'] ?? 60)),
            'open_chance_pct'    => min(100, max(1, (int)($_POST['open_chance_pct'] ?? 50))),
            'buy_chance_pct'     => min(100, max(1, (int)($_POST['buy_chance_pct'] ?? 50))),
            'min_volume_lots'    => max(0.01, (float)($_POST['min_volume_lots'] ?? 0.01)),
            'max_volume_lots'    => max(0.01, (float)($_POST['max_volume_lots'] ?? 1.0)),
            'instruments'        => $instruments ? json_encode($instruments) : '[]',
        ];

        if (!$d['master_profile_id'] || !$d['name']) {
            $msg = 'Master account and robot name are required.'; $msgType = 'danger'; goto RENDER;
        }

        if ($editId > 0) {
            dbExec(
                "UPDATE ct_trading_robots SET
                    master_profile_id=?, name=?, status=?,
                    min_interval_min=?, max_interval_min=?,
                    min_duration_min=?, max_duration_min=?,
                    open_chance_pct=?, buy_chance_pct=?,
                    min_volume_lots=?, max_volume_lots=?,
                    instruments=?
                 WHERE id=?",
                array_merge(array_values($d), [$editId])
            );
            $msg = 'Robot updated.'; $msgType = 'success';
        } else {
            dbExec(
                "INSERT INTO ct_trading_robots
                    (master_profile_id, name, status,
                     min_interval_min, max_interval_min,
                     min_duration_min, max_duration_min,
                     open_chance_pct, buy_chance_pct,
                     min_volume_lots, max_volume_lots,
                     instruments, created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())",
                array_values($d)
            );
            $msg = 'Robot created.'; $msgType = 'success';
        }
    }
}

RENDER:
$robots  = dbRows(
    "SELECT r.*, m.display_name, m.mt5_login
     FROM ct_trading_robots r
     LEFT JOIN ct_master_profiles m ON m.id = r.master_profile_id
     ORDER BY r.id DESC"
);
$masters = dbRows("SELECT id, display_name, mt5_login FROM ct_master_profiles WHERE is_blocked=0 ORDER BY display_name ASC");

$totalRobots  = count($robots);
$activeCount  = count(array_filter($robots, fn($r) => $r->status === 'active'));
$pausedCount  = count(array_filter($robots, fn($r) => $r->status === 'paused'));
$stoppedCount = count(array_filter($robots, fn($r) => $r->status === 'stopped'));

$pageTitle   = 'Trading Robots';
$pageSection = 'ct_robots';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4"><i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- ── Warning ────────────────────────────────────────────────── -->
<div class="robot-warning mb-4">
  <i class="fa-solid fa-triangle-exclamation"></i>
  <div>
    <strong>Live Trading Warning</strong>
    Trading robots execute real trades on live MT5 accounts. Use only on demo/test accounts unless you fully understand the risk parameters.
  </div>
</div>

<!-- ── Header ─────────────────────────────────────────────────── -->
<div class="page-header mb-4">
  <div>
    <h1 class="page-title"><i class="fa-solid fa-robot" style="color:var(--acc)"></i> Trading Robots</h1>
    <p class="page-sub">Automated trade simulators attached to master copy trading accounts</p>
  </div>
  <button class="btn btn-primary" onclick="openRobotModal()"><i class="fa-solid fa-plus"></i> New Robot</button>
</div>

<!-- ── Stats ──────────────────────────────────────────────────── -->
<div class="stats-strip mb-4">
  <div class="stat-pill"><span><?= $totalRobots ?></span><small>Total Robots</small></div>
  <div class="stat-pill green"><span><?= $activeCount ?></span><small>Active</small></div>
  <div class="stat-pill orange"><span><?= $pausedCount ?></span><small>Paused</small></div>
  <div class="stat-pill red"><span><?= $stoppedCount ?></span><small>Stopped</small></div>
</div>

<!-- ── Robots Table ───────────────────────────────────────────── -->
<?php if (empty($robots)): ?>
<div class="empty-card">
  <i class="fa-solid fa-robot fa-2x mb-3" style="opacity:.3"></i>
  <h3>No Trading Robots</h3>
  <p>Create a robot to simulate automated trading on a master account.</p>
  <button class="btn btn-primary mt-2" onclick="openRobotModal()"><i class="fa-solid fa-plus"></i> Create First Robot</button>
</div>
<?php else: ?>
<div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>ID</th>
        <th>Master Account</th>
        <th>Robot Name</th>
        <th>Status</th>
        <th>Interval</th>
        <th>Buy / Open %</th>
        <th>Volume (lots)</th>
        <th>Instruments</th>
        <th>Last Run</th>
        <th>Next Run</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($robots as $r):
        $instruments = $r->instruments ? json_decode($r->instruments, true) : [];
        $instrCount  = count($instruments);
        $statusClass = match($r->status) { 'active' => 'badge-green', 'paused' => 'badge-orange', default => 'badge-red' };
      ?>
      <tr id="row-<?= $r->id ?>">
        <td class="text-muted">#<?= $r->id ?></td>
        <td>
          <a href="ct_master_view.php?id=<?= $r->master_profile_id ?>" class="link-acc">
            <?= e($r->display_name ?? 'Unknown') ?>
          </a>
          <div class="text-muted text-xs">MT5 #<?= $r->mt5_login ?></div>
        </td>
        <td><strong><?= e($r->name) ?></strong></td>
        <td><span class="badge <?= $statusClass ?>"><?= ucfirst($r->status) ?></span></td>
        <td class="text-sm"><?= $r->min_interval_min ?>–<?= $r->max_interval_min ?> min</td>
        <td class="text-sm"><?= $r->buy_chance_pct ?>% / <?= $r->open_chance_pct ?>%</td>
        <td class="text-sm"><?= $r->min_volume_lots ?>–<?= $r->max_volume_lots ?></td>
        <td>
          <?php if ($instrCount > 0): ?>
            <span class="badge badge-secondary" title="<?= e(implode(', ', array_column($instruments, 'symbol'))) ?>">
              <?= $instrCount ?> symbol<?= $instrCount !== 1 ? 's' : '' ?>
            </span>
          <?php else: ?>
            <span class="text-muted text-xs">—</span>
          <?php endif; ?>
        </td>
        <td class="text-xs text-muted"><?= $r->last_run_at ? ago($r->last_run_at) : '—' ?></td>
        <td class="text-xs text-muted"><?= $r->next_run_at ? ago($r->next_run_at) : '—' ?></td>
        <td>
          <div class="action-btns">
            <button class="btn btn-sm btn-outline" onclick="openEditModal(<?= $r->id ?>)" title="Edit">
              <i class="fa-solid fa-pen"></i>
            </button>
            <button class="btn btn-sm btn-<?= $r->status === 'active' ? 'warning' : 'success' ?>"
                    onclick="toggleRobot(<?= $r->id ?>, this)"
                    title="<?= $r->status === 'active' ? 'Pause' : 'Resume' ?>">
              <i class="fa-solid fa-<?= $r->status === 'active' ? 'pause' : 'play' ?>"></i>
            </button>
            <button class="btn btn-sm btn-danger" onclick="deleteRobot(<?= $r->id ?>, this)" title="Delete">
              <i class="fa-solid fa-trash"></i>
            </button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ── Robot Modal ────────────────────────────────────────────── -->
<div class="modal-overlay" id="robotModal" onclick="closeRobotModalOverlay(event)">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h2><i class="fa-solid fa-robot" style="color:var(--acc)"></i> <span id="robotModalTitle">New Trading Robot</span></h2>
      <button class="modal-close" onclick="closeRobotModal()"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="POST" id="robotForm">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" value="save_robot">
      <input type="hidden" name="edit_id" id="robotEditId" value="0">

      <div class="modal-body">

        <!-- Master + Name -->
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label required">Master Account</label>
            <select name="master_profile_id" id="rf_master" class="form-control" required>
              <option value="">— Select master —</option>
              <?php foreach ($masters as $m): ?>
              <option value="<?= $m->id ?>"><?= e($m->display_name) ?> (MT5 #<?= $m->mt5_login ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label required">Robot Name</label>
            <input type="text" name="name" id="rf_name" class="form-control" required maxlength="100" placeholder="e.g. EURUSD Scalper v1">
          </div>
        </div>

        <!-- Status -->
        <div class="form-group" style="max-width:200px">
          <label class="form-label">Initial Status</label>
          <select name="status" id="rf_status" class="form-control">
            <option value="paused">Paused (safe default)</option>
            <option value="active">Active</option>
            <option value="stopped">Stopped</option>
          </select>
        </div>

        <!-- Intervals -->
        <div class="form-section-label">Trade Timing</div>
        <div class="form-grid-4">
          <div class="form-group">
            <label class="form-label">Min Interval (min)</label>
            <input type="number" name="min_interval_min" id="rf_min_int" class="form-control" value="5" min="1">
            <small class="form-hint">Min minutes between trades</small>
          </div>
          <div class="form-group">
            <label class="form-label">Max Interval (min)</label>
            <input type="number" name="max_interval_min" id="rf_max_int" class="form-control" value="60" min="1">
          </div>
          <div class="form-group">
            <label class="form-label">Min Hold (min)</label>
            <input type="number" name="min_duration_min" id="rf_min_dur" class="form-control" value="5" min="1">
            <small class="form-hint">Min position hold time</small>
          </div>
          <div class="form-group">
            <label class="form-label">Max Hold (min)</label>
            <input type="number" name="max_duration_min" id="rf_max_dur" class="form-control" value="120" min="1">
          </div>
        </div>

        <!-- Chances -->
        <div class="form-section-label">Trade Probability</div>
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label">Open Chance % <small style="font-weight:400">(1–100)</small></label>
            <div class="range-input-wrap">
              <input type="range" name="open_chance_pct" id="rf_open_range" min="1" max="100" value="50"
                     oninput="document.getElementById('rf_open_num').value=this.value">
              <input type="number" id="rf_open_num" class="form-control range-num" value="50" min="1" max="100"
                     oninput="document.getElementById('rf_open_range').value=this.value"
                     onchange="document.getElementById('rf_open_range').value=this.value">
            </div>
            <small class="form-hint">Probability of opening a trade on each robot tick</small>
          </div>
          <div class="form-group">
            <label class="form-label">Buy Chance % <small style="font-weight:400">(1–100)</small></label>
            <div class="range-input-wrap">
              <input type="range" name="buy_chance_pct" id="rf_buy_range" min="1" max="100" value="50"
                     oninput="document.getElementById('rf_buy_num').value=this.value">
              <input type="number" id="rf_buy_num" class="form-control range-num" value="50" min="1" max="100"
                     oninput="document.getElementById('rf_buy_range').value=this.value"
                     onchange="document.getElementById('rf_buy_range').value=this.value">
            </div>
            <small class="form-hint">When a trade opens, probability it is a BUY (vs SELL)</small>
          </div>
        </div>

        <!-- Volume -->
        <div class="form-section-label">Volume</div>
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label">Min Volume (lots)</label>
            <input type="number" name="min_volume_lots" id="rf_min_vol" class="form-control" value="0.01" min="0.01" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Max Volume (lots)</label>
            <input type="number" name="max_volume_lots" id="rf_max_vol" class="form-control" value="1.00" min="0.01" step="0.01">
          </div>
        </div>

        <!-- Instruments -->
        <div class="form-section-label">
          Instruments
          <small style="font-weight:400;color:var(--muted);font-size:11px">(ratio% must total 100)</small>
        </div>
        <div id="instrTable">
          <div class="instr-header">
            <span>Symbol</span>
            <span>Ratio %</span>
            <span></span>
          </div>
          <div id="instrRows">
            <!-- rows injected by JS -->
          </div>
        </div>
        <button type="button" class="btn btn-outline btn-sm mt-2" onclick="addInstrRow()">
          <i class="fa-solid fa-plus"></i> Add Symbol
        </button>
        <div id="instrRatioWarn" class="instr-warn" style="display:none">
          <i class="fa-solid fa-triangle-exclamation"></i> Ratios must total 100%
          (currently <span id="instrRatioTotal">0</span>%)
        </div>

      </div><!-- /modal-body -->

      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeRobotModal()">Cancel</button>
        <button type="submit" class="btn btn-primary" id="robotSaveBtn">
          <i class="fa-solid fa-save"></i> <span id="robotSaveText">Create Robot</span>
        </button>
      </div>
    </form>
  </div>
</div>

<style>
.robot-warning{background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.3);border-radius:10px;padding:14px 18px;display:flex;align-items:flex-start;gap:12px;font-size:13px;color:var(--fg1)}
.robot-warning i{color:var(--red,#ef4444);font-size:18px;margin-top:1px;flex-shrink:0}
.robot-warning strong{display:block;margin-bottom:2px;color:var(--red,#ef4444)}
.page-title{font-size:22px;font-weight:800;display:flex;align-items:center;gap:10px}
.page-sub{font-size:13px;color:var(--muted);margin-top:4px}
.page-header{display:flex;align-items:center;justify-content:space-between;gap:12px}
.stats-strip{display:flex;gap:12px;flex-wrap:wrap}
.stat-pill{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:12px 20px;display:flex;align-items:center;gap:10px}
.stat-pill span{font-size:22px;font-weight:800;color:var(--fg1)}
.stat-pill small{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}
.stat-pill.green span{color:var(--gre)}
.stat-pill.orange span{color:var(--ora,#f59e0b)}
.stat-pill.red span{color:var(--red)}
.empty-card{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:60px 40px;text-align:center;color:var(--muted)}
.action-btns{display:flex;gap:4px;white-space:nowrap}
.text-xs{font-size:11px}
.text-sm{font-size:13px}
.text-muted{color:var(--muted)}
.link-acc{color:var(--acc);text-decoration:none;font-size:13px;font-weight:600}
.link-acc:hover{text-decoration:underline}
.modal-xl{max-width:780px}
.form-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.form-grid-4{display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:14px}
.form-section-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--muted);margin:16px 0 8px;border-bottom:1px solid var(--bor);padding-bottom:6px}
.form-hint{font-size:11px;color:var(--muted);margin-top:3px;display:block}
.required::after{content:' *';color:var(--red)}
.range-input-wrap{display:flex;align-items:center;gap:10px}
.range-input-wrap input[type=range]{flex:1;accent-color:var(--acc)}
.range-num{width:70px;flex-shrink:0}
.instr-header{display:grid;grid-template-columns:1fr 100px 32px;gap:8px;font-size:11px;font-weight:600;text-transform:uppercase;color:var(--muted);padding:0 2px 4px;border-bottom:1px solid var(--bor);margin-bottom:6px}
.instr-row{display:grid;grid-template-columns:1fr 100px 32px;gap:8px;align-items:center;margin-bottom:6px}
.instr-row input{font-size:13px}
.instr-warn{font-size:12px;color:var(--red);margin-top:6px;display:flex;align-items:center;gap:6px}
@media(max-width:700px){.form-grid-2,.form-grid-4{grid-template-columns:1fr}}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';
const robotsData = <?= json_encode(array_column($robots, null, 'id')) ?>;

// ── Instrument rows ───────────────────────────────────────────────────────────
function addInstrRow(symbol='', ratio='') {
    const row = document.createElement('div');
    row.className = 'instr-row';
    row.innerHTML = `
        <input type="text" name="instr_symbol[]" class="form-control" placeholder="e.g. EURUSD" value="${symbol}" oninput="updateRatioTotal()">
        <input type="number" name="instr_ratio[]" class="form-control" placeholder="%" value="${ratio}" min="0" max="100" step="0.1" oninput="updateRatioTotal()">
        <button type="button" class="btn btn-sm btn-danger" onclick="this.parentElement.remove();updateRatioTotal()">
            <i class="fa-solid fa-times"></i>
        </button>`;
    document.getElementById('instrRows').appendChild(row);
    updateRatioTotal();
}

function updateRatioTotal() {
    const inputs = document.querySelectorAll('#instrRows input[name="instr_ratio[]"]');
    let total = 0;
    inputs.forEach(i => { total += parseFloat(i.value) || 0; });
    total = Math.round(total * 10) / 10;
    document.getElementById('instrRatioTotal').textContent = total;
    document.getElementById('instrRatioWarn').style.display = (total !== 100 && inputs.length > 0) ? 'flex' : 'none';
}

// ── Modal open/close ──────────────────────────────────────────────────────────
function openRobotModal() {
    document.getElementById('robotModalTitle').textContent = 'New Trading Robot';
    document.getElementById('robotSaveText').textContent   = 'Create Robot';
    document.getElementById('robotEditId').value = '0';
    document.getElementById('robotForm').reset();
    document.getElementById('instrRows').innerHTML = '';
    // Default 3 instrument rows
    addInstrRow();
    addInstrRow();
    // Reset ranges
    document.getElementById('rf_open_range').value = 50;
    document.getElementById('rf_open_num').value   = 50;
    document.getElementById('rf_buy_range').value  = 50;
    document.getElementById('rf_buy_num').value    = 50;
    document.getElementById('robotModal').classList.add('open');
}

function openEditModal(id) {
    const r = robotsData[id];
    if (!r) return;
    document.getElementById('robotModalTitle').textContent = 'Edit Robot';
    document.getElementById('robotSaveText').textContent   = 'Save Changes';
    document.getElementById('robotEditId').value = id;
    document.getElementById('rf_master').value   = r.master_profile_id;
    document.getElementById('rf_name').value     = r.name;
    document.getElementById('rf_status').value   = r.status;
    document.getElementById('rf_min_int').value  = r.min_interval_min;
    document.getElementById('rf_max_int').value  = r.max_interval_min;
    document.getElementById('rf_min_dur').value  = r.min_duration_min;
    document.getElementById('rf_max_dur').value  = r.max_duration_min;
    document.getElementById('rf_open_range').value = r.open_chance_pct;
    document.getElementById('rf_open_num').value   = r.open_chance_pct;
    document.getElementById('rf_buy_range').value  = r.buy_chance_pct;
    document.getElementById('rf_buy_num').value    = r.buy_chance_pct;
    document.getElementById('rf_min_vol').value  = r.min_volume_lots;
    document.getElementById('rf_max_vol').value  = r.max_volume_lots;

    document.getElementById('instrRows').innerHTML = '';
    try {
        const instrs = r.instruments ? JSON.parse(r.instruments) : [];
        instrs.forEach(i => addInstrRow(i.symbol, i.ratio_pct));
    } catch(e) {}
    if (document.querySelectorAll('#instrRows .instr-row').length === 0) addInstrRow();
    updateRatioTotal();
    document.getElementById('robotModal').classList.add('open');
}

function closeRobotModal() {
    document.getElementById('robotModal').classList.remove('open');
}

function closeRobotModalOverlay(e) {
    if (e.target === document.getElementById('robotModal')) closeRobotModal();
}

// ── Toggle / Delete ───────────────────────────────────────────────────────────
function toggleRobot(id, btn) {
    const orig = btn.innerHTML; btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1, action:'toggle_robot', id, _csrf:CSRF})})
    .then(r=>r.json()).then(d=>{
        if (d.ok) {
            showToast(d.status === 'active' ? 'Robot resumed' : 'Robot paused', 'success');
            setTimeout(()=>location.reload(), 600);
        } else {
            showToast(d.msg||'Error','error'); btn.disabled=false; btn.innerHTML=orig;
        }
    });
}

function deleteRobot(id, btn) {
    if (!confirm('Delete this robot permanently? This cannot be undone.')) return;
    const orig = btn.innerHTML; btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1, action:'delete_robot', id, _csrf:CSRF})})
    .then(r=>r.json()).then(d=>{
        if (d.ok) {
            document.getElementById('row-'+id)?.remove();
            showToast('Robot deleted','success');
        } else {
            showToast(d.msg||'Error','error'); btn.disabled=false; btn.innerHTML=orig;
        }
    });
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
