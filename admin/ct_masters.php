<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$admin = require_admin('ct_masters');
ct_ensureTables();

$msg = $msgType = '';

// ── AJAX handlers ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'toggle_blocked') {
        $id = (int)($_POST['id'] ?? 0);
        $m  = ct_getMaster($id);
        if (!$m) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = $m->is_blocked ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_blocked=?,updated_at=NOW() WHERE id=?", [$new,$id]);
        audit($admin->id,$admin->name,'ct_master_toggle_blocked','ct_master',$id,"Set is_blocked=$new for MT5 #{$m->mt5_login}");
        echo json_encode(['ok'=>true,'is_blocked'=>$new]);
        exit;
    }

    if ($act === 'toggle_public') {
        $id = (int)($_POST['id'] ?? 0);
        $m  = ct_getMaster($id);
        if (!$m) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = $m->is_public ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_public=?,updated_at=NOW() WHERE id=?", [$new,$id]);
        audit($admin->id,$admin->name,'ct_master_toggle_public','ct_master',$id,"Set is_public=$new for MT5 #{$m->mt5_login}");
        echo json_encode(['ok'=>true,'is_public'=>$new]);
        exit;
    }

    if ($act === 'toggle_verified') {
        $id = (int)($_POST['id'] ?? 0);
        $m  = ct_getMaster($id);
        if (!$m) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = $m->is_verified ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_verified=?,updated_at=NOW() WHERE id=?", [$new,$id]);
        audit($admin->id,$admin->name,'ct_master_toggle_verified','ct_master',$id,"Set is_verified=$new for MT5 #{$m->mt5_login}");
        echo json_encode(['ok'=>true,'is_verified'=>$new]);
        exit;
    }

    if ($act === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $ok = ct_deleteMaster($id);
        if (!$ok) { echo json_encode(['ok'=>false,'msg'=>'Cannot delete — master has active subscriptions']); exit; }
        audit($admin->id,$admin->name,'ct_master_delete','ct_master',$id,'Deleted master profile');
        echo json_encode(['ok'=>true]);
        exit;
    }

    if ($act === 'get_stats') {
        $login = (int)($_POST['mt5_login'] ?? 0);
        echo json_encode(ct_masterLiveStats($login));
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Form submissions (non-AJAX) ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg = 'CSRF error'; $msgType = 'danger'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';

    if ($act === 'create' || $act === 'edit') {
        $d = [
            'mt5_login'            => (int)($_POST['mt5_login'] ?? 0),
            'display_name'         => trim($_POST['display_name'] ?? ''),
            'bio'                  => trim($_POST['bio'] ?? ''),
            'strategy_type'        => $_POST['strategy_type'] ?? 'mixed',
            'risk_level'           => in_array($_POST['risk_level']??'',['low','medium','high']) ? $_POST['risk_level'] : 'medium',
            'currency'             => trim($_POST['currency'] ?? 'USD'),
            'master_password'      => trim($_POST['master_password'] ?? 'manager_auth') ?: 'manager_auth',
            'is_public'            => !empty($_POST['is_public']) ? 1 : 0,
            'is_verified'          => !empty($_POST['is_verified']) ? 1 : 0,
            'min_balance'          => max(0, (float)($_POST['min_balance'] ?? 0)),
            'perf_fee_pct'         => max(0, min(100, (float)($_POST['perf_fee_pct'] ?? 20))),
            'avatar_url'           => trim($_POST['avatar_url'] ?? '') ?: null,
            'account_type'         => in_array($_POST['account_type']??'',['copy_trading','mam','pamm']) ? $_POST['account_type'] : 'copy_trading',
            'is_on_leaderboard'    => !empty($_POST['is_on_leaderboard']) ? 1 : 0,
            'subscription_code'    => trim($_POST['subscription_code'] ?? '') ?: null,
            'daily_risk_pct'       => strlen(trim($_POST['daily_risk_pct'] ?? '')) ? max(0, (float)$_POST['daily_risk_pct']) : null,
            'loss_limit'           => strlen(trim($_POST['loss_limit'] ?? '')) ? max(0, (float)$_POST['loss_limit']) : null,
            'max_dd_limit_pct'     => strlen(trim($_POST['max_dd_limit_pct'] ?? '')) ? max(0, (float)$_POST['max_dd_limit_pct']) : null,
            'copy_open_positions'  => !empty($_POST['copy_open_positions']) ? 1 : 0,
            'copy_losing_only'     => !empty($_POST['copy_losing_only']) ? 1 : 0,
        ];
        if (!$d['mt5_login'] || !$d['display_name']) {
            $msg = 'MT5 login and display name are required.'; $msgType = 'danger'; goto RENDER;
        }
        if ($act === 'create') {
            $exists = dbVal("SELECT id FROM ct_master_profiles WHERE mt5_login=?", [$d['mt5_login']]);
            if ($exists) { $msg = 'A master profile for MT5 login '.$d['mt5_login'].' already exists.'; $msgType = 'danger'; goto RENDER; }
            $id = ct_createMaster($d);
            audit($admin->id,$admin->name,'ct_master_create','ct_master',$id,"Created profile for MT5 #{$d['mt5_login']}");
            $msg = 'Master profile created successfully.'; $msgType = 'success';
        } else {
            $id = (int)($_POST['edit_id'] ?? 0);
            ct_updateMaster($id, $d);
            audit($admin->id,$admin->name,'ct_master_edit','ct_master',$id,"Updated profile for MT5 #{$d['mt5_login']}");
            $msg = 'Master profile updated.'; $msgType = 'success';
        }
    } elseif ($act === 'approve_application') {
        $appId = (int)($_POST['app_id'] ?? 0);
        $app   = dbRow("SELECT * FROM ct_master_profiles WHERE id=? AND status='pending'", [$appId]);
        if ($app) {
            dbAffect("UPDATE ct_master_profiles SET status='active', is_public=1, is_verified=1, updated_at=NOW() WHERE id=?", [$appId]);
            notify('client', (int)$app->client_id, 'Signal Provider Application Approved',
                'Congratulations! Your application to become a signal provider has been approved. Your profile is now live on the leaderboard.',
                'become_master.php');
            audit($admin->id,$admin->name,'ct_master_approve','ct_master',$appId,"Approved application for client #{$app->client_id} MT5 #{$app->mt5_login}");
            $msg = 'Application approved — master profile is now live.'; $msgType = 'success';
        }
    } elseif ($act === 'reject_application') {
        $appId  = (int)($_POST['app_id'] ?? 0);
        $reason = trim($_POST['reject_reason'] ?? 'Your application did not meet our current criteria.');
        $app    = dbRow("SELECT * FROM ct_master_profiles WHERE id=? AND status='pending'", [$appId]);
        if ($app) {
            dbAffect("UPDATE ct_master_profiles SET status='rejected', updated_at=NOW() WHERE id=?", [$appId]);
            notify('client', (int)$app->client_id, 'Signal Provider Application Update',
                "Your application has been reviewed. {$reason}",
                'become_master.php');
            audit($admin->id,$admin->name,'ct_master_reject','ct_master',$appId,"Rejected application for client #{$app->client_id}");
            $msg = 'Application rejected.'; $msgType = 'warning';
        }
    }
}

RENDER:
// Fetch pending applications from become_master.php submissions
$pendingApplications = [];
try {
    $pendingApplications = dbRows(
        "SELECT p.*, c.first_name, c.last_name, c.email, c.kyc_status,
                (SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved') AS total_dep
         FROM ct_master_profiles p
         JOIN crm_clients c ON c.id=p.client_id
         WHERE p.status='pending'
         ORDER BY p.created_at DESC"
    );
} catch (\Throwable $e) {}

$masters = ct_getMasters();

$pageTitle   = 'Master Profiles';
$pageSection = 'ct_masters';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- ── Header ─────────────────────────────────────────────────── -->
<div class="page-hdr" style="margin-bottom:18px">
  <div>
    <h1><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Master Trader Profiles</h1>
    <div style="font-size:13px;color:var(--fg2)">Define and manage master accounts available for copy trading</div>
  </div>
  <button class="btn btn-primary" onclick="openCreateModal()">
    <i class="fa-solid fa-plus"></i> Add Master Profile
  </button>
</div>

<!-- ── Pending Applications Banner ─────────────────────────────── -->
<?php if($pendingApplications): ?>
<div class="card" style="margin-bottom:18px;border-left:4px solid #f59e0b">
  <div class="card-header" style="background:rgba(245,158,11,.08)">
    <h2 style="color:#f59e0b"><i class="fa-solid fa-clock"></i> Pending Applications (<?= count($pendingApplications) ?>)</h2>
    <span style="font-size:12px;color:var(--fg2)">Clients who applied via the portal to become signal providers</span>
  </div>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>Client</th><th>MT5 Login</th><th>Display Name</th><th>Strategy</th>
    <th>Risk</th><th>Perf. Fee</th><th>KYC</th><th>Deposits</th><th>Applied</th><th>Actions</th>
  </tr></thead>
  <tbody>
  <?php foreach($pendingApplications as $app): ?>
  <tr>
    <td>
      <a href="client_view.php?id=<?= $app->client_id ?>" style="font-weight:600"><?= e($app->first_name.' '.$app->last_name) ?></a>
      <div style="font-size:11px;color:var(--fg2)"><?= e($app->email) ?></div>
    </td>
    <td><code style="font-size:11px">#<?= $app->mt5_login ?></code></td>
    <td style="font-weight:600"><?= e($app->display_name) ?></td>
    <td style="font-size:11px;color:var(--fg2);max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($app->strategy??'—') ?></td>
    <td><span style="background:<?= $app->risk_level==='low'?'rgba(16,185,129,.12)':($app->risk_level==='high'?'rgba(239,68,68,.12)':'rgba(245,158,11,.12)') ?>;color:<?= $app->risk_level==='low'?'#10b981':($app->risk_level==='high'?'#ef4444':'#f59e0b') ?>;padding:2px 8px;border-radius:8px;font-size:11px;font-weight:700"><?= ucfirst($app->risk_level) ?></span></td>
    <td style="font-weight:700;color:var(--acc)"><?= $app->perf_fee_pct ?>%</td>
    <td><?= badge($app->kyc_status) ?></td>
    <td style="font-weight:700;color:#10b981"><?= money($app->total_dep) ?></td>
    <td style="font-size:11px;color:var(--fg2)"><?= date('d M Y', strtotime($app->created_at)) ?></td>
    <td>
      <div style="display:flex;gap:6px">
        <form method="post" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="form_action" value="approve_application"><input type="hidden" name="app_id" value="<?= $app->id ?>">
          <button type="submit" class="btn btn-xs btn-primary" onclick="return confirm('Approve this application? This will activate their master profile.')"><i class="fa-solid fa-check"></i> Approve</button>
        </form>
        <button class="btn btn-xs btn-outline" style="color:#ef4444;border-color:rgba(239,68,68,.3)"
                onclick="showRejectModal(<?= $app->id ?>, '<?= e(addslashes($app->first_name.' '.$app->last_name)) ?>')">
          <i class="fa-solid fa-xmark"></i> Reject
        </button>
        <a href="client_view.php?id=<?= $app->client_id ?>&tab=accounts" class="btn btn-xs btn-outline" title="View trading history"><i class="fa-solid fa-chart-line"></i></a>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<!-- ── Stats strip ─────────────────────────────────────────────── -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card"><div class="val"><?= count($masters) ?></div><div class="lbl">Total Masters</div></div>
  <div class="stat-card green"><div class="val"><?= count(array_filter($masters, fn($m) => $m->is_public)) ?></div><div class="lbl">Public</div></div>
  <div class="stat-card blue"><div class="val"><?= count(array_filter($masters, fn($m) => $m->is_verified)) ?></div><div class="lbl">Verified</div></div>
  <div class="stat-card red"><div class="val"><?= count(array_filter($masters, fn($m) => !empty($m->is_blocked))) ?></div><div class="lbl">Blocked</div></div>
  <?php if($pendingApplications): ?>
  <div class="stat-card orange"><div class="val"><?= count($pendingApplications) ?></div><div class="lbl">Pending Applications</div></div>
  <?php endif; ?>
</div>

<!-- Reject modal -->
<div id="reject-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:10000;align-items:center;justify-content:center">
<div style="background:var(--card);border-radius:12px;padding:24px;max-width:440px;width:100%;box-shadow:0 16px 60px rgba(0,0,0,.35)">
  <div style="font-size:15px;font-weight:700;margin-bottom:14px" id="reject-modal-title">Reject Application</div>
  <form method="post" id="reject-form">
    <?= csrf_field() ?>
    <input type="hidden" name="form_action" value="reject_application">
    <input type="hidden" name="app_id" id="reject-app-id">
    <div class="form-group">
      <label class="form-label">Reason (sent to applicant)</label>
      <textarea name="reject_reason" class="form-control" rows="3" placeholder="Your application did not meet our current criteria…"></textarea>
    </div>
    <div style="display:flex;gap:10px;margin-top:16px">
      <button type="submit" class="btn btn-outline" style="border-color:rgba(239,68,68,.4);color:#ef4444"><i class="fa-solid fa-xmark"></i> Reject</button>
      <button type="button" onclick="document.getElementById('reject-modal').style.display='none'" class="btn btn-outline">Cancel</button>
    </div>
  </form>
</div>
</div>
<script>
function showRejectModal(id, name) {
  document.getElementById('reject-app-id').value = id;
  document.getElementById('reject-modal-title').textContent = 'Reject Application — ' + name;
  document.getElementById('reject-modal').style.display = 'flex';
}
document.getElementById('reject-modal').addEventListener('click', function(e){ if(e.target===this) this.style.display='none'; });
</script>

<!-- ── Masters Grid ────────────────────────────────────────────── -->
<?php if (empty($masters)): ?>
<div class="empty-card">
  <i class="fa-solid fa-crown fa-2x mb-3" style="opacity:.3"></i>
  <h3>No Master Profiles Yet</h3>
  <p>Add the first master trader profile to start offering copy trading to your clients.</p>
  <button class="btn btn-primary mt-2" onclick="openCreateModal()"><i class="fa-solid fa-plus"></i> Add First Master</button>
</div>
<?php else: ?>
<div class="master-grid">
  <?php foreach ($masters as $m): ?>
  <?php $followers = ct_masterFollowerCount($m->id); ?>
  <div class="master-card" id="mc-<?= $m->id ?>">
    <div class="mc-header">
      <div class="mc-avatar" style="background:<?= ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'][$m->risk_level].'22' ?>">
        <?php if ($m->avatar_url): ?>
          <img src="<?= e($m->avatar_url) ?>" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:12px">
        <?php else: ?>
          <i class="fa-solid fa-crown" style="color:<?= ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'][$m->risk_level] ?>"></i>
        <?php endif; ?>
      </div>
      <div class="mc-title">
        <div class="mc-name"><?= e($m->display_name) ?></div>
        <div class="mc-login">MT5 #<?= $m->mt5_login ?></div>
      </div>
      <div class="mc-badges">
        <?= ct_riskBadge($m->risk_level) ?>
        <?php if (!empty($m->is_blocked)): ?><span class="badge badge-red"><i class="fa-solid fa-ban"></i> Blocked</span><?php endif; ?>
        <?php if ($m->is_verified): ?><span class="badge badge-blue"><i class="fa-solid fa-badge-check"></i> Verified</span><?php endif; ?>
        <?php if ($m->is_public): ?><span class="badge badge-green"><i class="fa-solid fa-eye"></i> Public</span><?php else: ?><span class="badge badge-secondary"><i class="fa-solid fa-eye-slash"></i> Hidden</span><?php endif; ?>
        <?php if (!empty($m->is_on_leaderboard)): ?><span class="badge badge-purple"><i class="fa-solid fa-trophy"></i> Leaderboard</span><?php endif; ?>
        <?php if (!empty($m->account_type) && $m->account_type !== 'copy_trading'): ?><span class="badge badge-info"><?= strtoupper($m->account_type) ?></span><?php endif; ?>
      </div>
    </div>

    <?php if ($m->bio): ?>
    <p class="mc-bio"><?= e(mb_substr($m->bio, 0, 120)).(mb_strlen($m->bio)>120?'…':'') ?></p>
    <?php endif; ?>

    <div class="mc-stats-row">
      <div class="mc-stat"><i class="fa-solid fa-user-group" style="color:var(--acc)"></i> <strong><?= $followers ?></strong> followers</div>
      <div class="mc-stat"><i class="fa-solid fa-percent" style="color:var(--ora)"></i> <strong><?= $m->perf_fee_pct ?>%</strong> fee</div>
      <div class="mc-stat"><i class="fa-solid fa-coins" style="color:var(--gre)"></i> <strong><?= e($m->currency) ?></strong></div>
      <?php if ($m->min_balance > 0): ?>
      <div class="mc-stat"><i class="fa-solid fa-shield-halved" style="color:var(--gre)"></i> Min $<?= number_format($m->min_balance) ?></div>
      <?php endif; ?>
      <?php if (!empty($m->score) && $m->score > 0): ?>
      <div class="mc-stat"><i class="fa-solid fa-star" style="color:var(--gold,#f59e0b)"></i> <strong><?= number_format($m->score, 1) ?></strong> score</div>
      <?php endif; ?>
    </div>

    <div class="mc-live-stats" id="ls-<?= $m->id ?>">
      <button class="btn btn-xs btn-outline" onclick="loadLiveStats(<?= $m->id ?>,<?= $m->mt5_login ?>)">
        <i class="fa-solid fa-chart-line"></i> Load Live Stats
      </button>
    </div>

    <div class="mc-actions">
      <button class="btn btn-sm btn-outline" onclick="openEditModal(<?= $m->id ?>)"><i class="fa-solid fa-pen"></i> Edit</button>
      <button class="btn btn-sm btn-<?= $m->is_public?'warning':'success' ?>" onclick="togglePublic(<?= $m->id ?>,this)">
        <i class="fa-solid fa-<?= $m->is_public?'eye-slash':'eye' ?>"></i> <?= $m->is_public?'Hide':'Publish' ?>
      </button>
      <button class="btn btn-sm btn-<?= $m->is_verified?'secondary':'primary' ?>" onclick="toggleVerified(<?= $m->id ?>,this)">
        <i class="fa-solid fa-<?= $m->is_verified?'xmark':'badge-check' ?>"></i> <?= $m->is_verified?'Unverify':'Verify' ?>
      </button>
      <button class="btn btn-sm btn-<?= !empty($m->is_blocked)?'success':'danger' ?>" onclick="toggleBlocked(<?= $m->id ?>,this)">
        <i class="fa-solid fa-<?= !empty($m->is_blocked)?'lock-open':'ban' ?>"></i> <?= !empty($m->is_blocked)?'Unblock':'Block' ?>
      </button>
      <?php if ($followers === 0): ?>
      <button class="btn btn-sm btn-danger" onclick="deleteMaster(<?= $m->id ?>,this)"><i class="fa-solid fa-trash"></i></button>
      <?php endif; ?>
    </div>
    <div class="mc-links">
      <a href="ct_master_view.php?id=<?= $m->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-chart-line"></i> View Stats</a>
      <a href="ct_fee_plans.php?master=<?= $m->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-hand-holding-dollar"></i> Fee Plans</a>
      <a href="ct_promo_codes.php?master=<?= $m->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-tag"></i> Promo Codes</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── Create / Edit Modal ──────────────────────────────────────── -->
<div class="modal-overlay" id="masterModal" onclick="closeMasterModal(event)">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h2 id="modalTitle"><i class="fa-solid fa-crown" style="color:var(--gold,#f59e0b)"></i> <span id="modalTitleText">Add Master Profile</span></h2>
      <button class="modal-close" onclick="document.getElementById('masterModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="POST" id="masterForm">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" id="formAction" value="create">
      <input type="hidden" name="edit_id" id="editId" value="0">

      <div class="modal-body">
        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label required">MT5 Login (Account #)</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-hashtag"></i>
            <input type="number" name="mt5_login" id="f_mt5_login" class="form-control" required min="1" placeholder="e.g. 100123"></div>
          </div>
          <div class="form-group">
            <label class="form-label required">Display Name</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-user-tie"></i>
            <input type="text" name="display_name" id="f_display_name" class="form-control" required maxlength="100" placeholder="e.g. Alpha Trader"></div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Bio / Strategy Description</label>
          <textarea name="bio" id="f_bio" class="form-control" rows="3" placeholder="Describe the trading strategy, style, and goals…"></textarea>
        </div>

        <div class="form-grid-2">
          <div class="form-group">
            <label class="form-label">Account Type</label>
            <select name="account_type" id="f_account_type" class="form-control">
              <option value="copy_trading">Copy Trading</option>
              <option value="mam">MAM</option>
              <option value="pamm">PAMM</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Subscription Code <span class="form-label-optional">(optional — makes account private)</span></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-lock"></i>
            <input type="text" name="subscription_code" id="f_subscription_code" class="form-control" maxlength="64" placeholder="e.g. VIP2024"></div>
            <small class="form-hint">Clients must enter this code to subscribe. Leave blank for open access.</small>
          </div>
        </div>

        <div class="form-grid-3">
          <div class="form-group">
            <label class="form-label">Strategy Type</label>
            <select name="strategy_type" id="f_strategy_type" class="form-control">
              <option value="scalping">Scalping</option>
              <option value="swing">Swing Trading</option>
              <option value="trend" selected>Trend Following</option>
              <option value="grid">Grid</option>
              <option value="mixed">Mixed</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Risk Level</label>
            <select name="risk_level" id="f_risk_level" class="form-control">
              <option value="low">Low Risk</option>
              <option value="medium" selected>Medium Risk</option>
              <option value="high">High Risk</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Account Currency</label>
            <select name="currency" id="f_currency" class="form-control">
              <option value="USD">USD</option><option value="EUR">EUR</option>
              <option value="GBP">GBP</option><option value="JPY">JPY</option>
            </select>
          </div>
        </div>

        <div class="form-grid-3">
          <div class="form-group">
            <label class="form-label">Performance Fee %</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
            <input type="number" name="perf_fee_pct" id="f_perf_fee_pct" class="form-control" value="20" min="0" max="100" step="0.5"></div>
          </div>
          <div class="form-group">
            <label class="form-label">Min Follower Balance ($)</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
            <input type="number" name="min_balance" id="f_min_balance" class="form-control" value="0" min="0"></div>
          </div>
          <div class="form-group">
            <label class="form-label">MT5 Manager Password</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-key"></i>
            <input type="text" name="master_password" id="f_master_password" class="form-control" value="manager_auth" placeholder="manager_auth"></div>
            <small class="form-hint">Used by the copy engine API — leave as "manager_auth" for MT5 Manager-connected masters.</small>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Avatar / Profile Image URL <span class="form-label-optional">(optional)</span></label>
          <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-image"></i>
          <input type="url" name="avatar_url" id="f_avatar_url" class="form-control" placeholder="https://…"></div>
        </div>

        <!-- Risk Limits -->
        <div class="form-section-header"><i class="fa-solid fa-shield-halved"></i> Risk Limits <span class="form-label-optional">(optional)</span></div>
        <div class="form-grid-3">
          <div class="form-group">
            <label class="form-label">Daily Risk % <span class="form-label-optional">(optional)</span></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
            <input type="number" name="daily_risk_pct" id="f_daily_risk_pct" class="form-control" min="0" max="100" step="0.1" placeholder="e.g. 5"></div>
          </div>
          <div class="form-group">
            <label class="form-label">Loss Limit $ <span class="form-label-optional">(optional)</span></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
            <input type="number" name="loss_limit" id="f_loss_limit" class="form-control" min="0" step="0.01" placeholder="e.g. 1000.00"></div>
          </div>
          <div class="form-group">
            <label class="form-label">Max DD Limit % <span class="form-label-optional">(optional)</span></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-chart-line-down"></i>
            <input type="number" name="max_dd_limit_pct" id="f_max_dd_limit_pct" class="form-control" min="0" max="100" step="0.1" placeholder="e.g. 20"></div>
          </div>
        </div>

        <!-- Copy Settings (shown only in edit mode) -->
        <div id="copySettingsSection" style="display:none">
          <div class="form-section-header"><i class="fa-solid fa-copy"></i> Copy Settings</div>
          <div class="form-grid-2">
            <label class="toggle-label">
              <input type="checkbox" name="copy_open_positions" id="f_copy_open_positions" value="1">
              <span class="toggle-switch"></span>
              <span><strong>Copy Open Positions to New Investors</strong></span>
            </label>
            <label class="toggle-label">
              <input type="checkbox" name="copy_losing_only" id="f_copy_losing_only" value="1">
              <span class="toggle-switch"></span>
              <span><strong>Copy Losing Positions Only</strong></span>
            </label>
          </div>
        </div>

        <div class="form-grid-2" style="margin-top:6px">
          <label class="toggle-label">
            <input type="checkbox" name="is_verified" id="f_is_verified" value="1">
            <span class="toggle-switch"></span>
            <span><strong>Verified</strong> <small>— shows verified badge on profile</small></span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="is_public" id="f_is_public" value="1">
            <span class="toggle-switch"></span>
            <span><strong>Publicly Listed</strong> <small>— visible to all clients</small></span>
          </label>
        </div>
        <div class="form-grid-2" style="margin-top:10px">
          <label class="toggle-label">
            <input type="checkbox" name="is_on_leaderboard" id="f_is_on_leaderboard" value="1">
            <span class="toggle-switch"></span>
            <span><strong>Show on Leaderboard</strong></span>
          </label>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="document.getElementById('masterModal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary" id="masterSubmitBtn">
          <i class="fa-solid fa-save"></i> <span id="masterSubmitText">Create Profile</span>
        </button>
      </div>
    </form>
  </div>
</div>

<style>
.master-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(340px,1fr)); gap:16px; }
.master-card { background:var(--bg2); border:1px solid var(--bor); border-radius:14px; padding:20px; transition:.2s; }
.master-card:hover { border-color:var(--acc); box-shadow:0 4px 20px rgba(0,0,0,.2); }
.mc-header { display:flex; align-items:flex-start; gap:14px; margin-bottom:12px; }
.mc-avatar { width:52px; height:52px; border-radius:12px; display:flex; align-items:center; justify-content:center; font-size:22px; flex-shrink:0; }
.mc-title .mc-name { font-size:15px; font-weight:700; color:var(--fg1); }
.mc-title .mc-login { font-size:12px; color:var(--muted); margin-top:2px; }
.mc-badges { display:flex; gap:4px; flex-wrap:wrap; margin-left:auto; }
.mc-bio { font-size:13px; color:var(--fg2); margin-bottom:12px; line-height:1.5; }
.mc-stats-row { display:flex; gap:12px; flex-wrap:wrap; padding:10px 0; border-top:1px solid var(--bor); border-bottom:1px solid var(--bor); margin-bottom:12px; }
.mc-stat { font-size:12px; color:var(--fg2); display:flex; align-items:center; gap:5px; }
.mc-live-stats { margin-bottom:12px; font-size:13px; }
.mc-actions { display:flex; gap:6px; flex-wrap:wrap; }
.stats-strip { display:flex; gap:12px; flex-wrap:wrap; }
.stat-pill { background:var(--bg2); border:1px solid var(--bor); border-radius:10px; padding:12px 20px; display:flex; align-items:center; gap:10px; }
.stat-pill span { font-size:22px; font-weight:800; color:var(--fg1); }
.stat-pill small { font-size:11px; color:var(--muted); text-transform:uppercase; letter-spacing:.5px; }
.stat-pill.green span { color:var(--gre); }
.stat-pill.blue span { color:var(--acc); }
.stat-pill.red span { color:var(--red,#ef4444); }
.empty-card { background:var(--bg2); border:1px solid var(--bor); border-radius:14px; padding:60px 40px; text-align:center; color:var(--muted); }
.form-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
.form-grid-3 { display:grid; grid-template-columns:1fr 1fr 1fr; gap:14px; }
.toggle-label { display:flex; align-items:center; gap:10px; cursor:pointer; font-size:13px; }
.toggle-label input { display:none; }
.toggle-switch { width:40px; height:22px; background:var(--bor); border-radius:11px; position:relative; flex-shrink:0; transition:background .2s; }
.toggle-switch::before { content:''; position:absolute; width:16px; height:16px; background:#fff; border-radius:50%; top:3px; left:3px; transition:transform .2s; box-shadow:0 1px 3px rgba(0,0,0,.3); }
.toggle-label input:checked + .toggle-switch { background:var(--acc); }
.toggle-label input:checked + .toggle-switch::before { transform:translateX(18px); }
.form-hint { font-size:11px; color:var(--muted); margin-top:4px; display:block; }
.required::after { content:' *'; color:var(--red); }
.mc-links { display:flex; gap:6px; flex-wrap:wrap; margin-top:8px; padding-top:8px; border-top:1px solid var(--bor); }
.form-section-header { font-size:12px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:.6px; margin:14px 0 8px; display:flex; align-items:center; gap:6px; }
.form-label-optional { font-size:10px; color:var(--muted); font-weight:400; text-transform:none; }
.page-title { font-size:22px; font-weight:800; display:flex; align-items:center; gap:10px; }
.page-sub { font-size:13px; color:var(--muted); margin-top:4px; }
.modal-lg { max-width:680px; }
@media(max-width:700px){.form-grid-2,.form-grid-3{grid-template-columns:1fr;}.master-grid{grid-template-columns:1fr;}}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';
const masters = <?= json_encode(array_column($masters, null, 'id')) ?>;

function openCreateModal() {
    document.getElementById('modalTitleText').textContent = 'Add Master Profile';
    document.getElementById('formAction').value = 'create';
    document.getElementById('masterSubmitText').textContent = 'Create Profile';
    document.getElementById('masterForm').reset();
    document.getElementById('editId').value = '0';
    document.getElementById('copySettingsSection').style.display = 'none';
    document.getElementById('masterModal').classList.add('open');
}

function openEditModal(id) {
    const m = masters[id];
    if (!m) return;
    document.getElementById('modalTitleText').textContent = 'Edit Master Profile';
    document.getElementById('formAction').value = 'edit';
    document.getElementById('editId').value = id;
    document.getElementById('masterSubmitText').textContent = 'Save Changes';
    document.getElementById('f_mt5_login').value = m.mt5_login;
    document.getElementById('f_display_name').value = m.display_name;
    document.getElementById('f_bio').value = m.bio || '';
    document.getElementById('f_strategy_type').value = m.strategy_type;
    document.getElementById('f_risk_level').value = m.risk_level;
    document.getElementById('f_currency').value = m.currency;
    document.getElementById('f_master_password').value = m.master_password || 'manager_auth';
    document.getElementById('f_perf_fee_pct').value = m.perf_fee_pct;
    document.getElementById('f_min_balance').value = m.min_balance;
    document.getElementById('f_avatar_url').value = m.avatar_url || '';
    document.getElementById('f_is_verified').checked = m.is_verified == 1;
    document.getElementById('f_is_public').checked = m.is_public == 1;
    // New fields
    document.getElementById('f_account_type').value = m.account_type || 'copy_trading';
    document.getElementById('f_is_on_leaderboard').checked = m.is_on_leaderboard == 1;
    document.getElementById('f_subscription_code').value = m.subscription_code || '';
    document.getElementById('f_daily_risk_pct').value = m.daily_risk_pct ?? '';
    document.getElementById('f_loss_limit').value = m.loss_limit ?? '';
    document.getElementById('f_max_dd_limit_pct').value = m.max_dd_limit_pct ?? '';
    document.getElementById('f_copy_open_positions').checked = m.copy_open_positions == 1;
    document.getElementById('f_copy_losing_only').checked = m.copy_losing_only == 1;
    document.getElementById('copySettingsSection').style.display = '';
    document.getElementById('masterModal').classList.add('open');
}

function closeMasterModal(e) {
    if (e.target === document.getElementById('masterModal'))
        document.getElementById('masterModal').classList.remove('open');
}

function togglePublic(id, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1,action:'toggle_public',id,_csrf:CSRF}) })
    .then(r=>r.json()).then(d => {
        if (d.ok) { showToast(d.is_public ? 'Master published' : 'Master hidden', 'success'); setTimeout(()=>location.reload(),800); }
        else { showToast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}

function toggleVerified(id, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1,action:'toggle_verified',id,_csrf:CSRF}) })
    .then(r=>r.json()).then(d => {
        if (d.ok) { showToast(d.is_verified ? 'Master verified' : 'Verification removed', 'success'); setTimeout(()=>location.reload(),800); }
        else { showToast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}

function toggleBlocked(id, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1,action:'toggle_blocked',id,_csrf:CSRF}) })
    .then(r=>r.json()).then(d => {
        if (d.ok) { showToast(d.is_blocked ? 'Master blocked' : 'Master unblocked', 'success'); setTimeout(()=>location.reload(),800); }
        else { showToast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}

function deleteMaster(id, btn) {
    if (!confirm('Delete this master profile? This cannot be undone.')) return;
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1,action:'delete',id,_csrf:CSRF}) })
    .then(r=>r.json()).then(d => {
        if (d.ok) { document.getElementById('mc-'+id).remove(); showToast('Master deleted','success'); }
        else { showToast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}

function loadLiveStats(id, mt5Login) {
    const el = document.getElementById('ls-'+id);
    el.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Loading…';
    fetch('', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1,action:'get_stats',mt5_login:mt5Login,_csrf:CSRF}) })
    .then(r=>r.json()).then(d => {
        const pnlColor = d.pnl >= 0 ? 'var(--gre)' : 'var(--red)';
        el.innerHTML = `
            <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:12px">
                <span><i class="fa-solid fa-receipt" style="color:var(--acc)"></i> <strong>${d.trades}</strong> trades</span>
                <span><i class="fa-solid fa-bullseye" style="color:var(--gre)"></i> <strong>${d.win_rate}%</strong> win</span>
                <span style="color:${pnlColor}"><i class="fa-solid fa-dollar-sign"></i> <strong>$${d.pnl.toFixed(2)}</strong> P&L</span>
                <span><i class="fa-solid fa-chart-candlestick" style="color:var(--ora)"></i> <strong>${d.open}</strong> open</span>
            </div>`;
    });
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
