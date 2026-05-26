<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$client = require_client();
ct_ensureTables();

$msg = $msgType = '';
$clientAccounts = getClientAccounts($client->id);

// ── AJAX handlers ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'Session expired, please refresh.']); exit; }
    $act = $_POST['action'] ?? '';
    $id  = (int)($_POST['sub_id'] ?? 0);

    if ($act === 'pause') {
        $sub = ct_getSubscription($id);
        if (!$sub || (int)$sub->client_id !== (int)$client->id) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        [$ok,$err] = ct_pauseSubscription($id, $client->email);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Subscription paused':$err]);
        exit;
    }
    if ($act === 'resume') {
        $sub = ct_getSubscription($id);
        if (!$sub || (int)$sub->client_id !== (int)$client->id) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        [$ok,$err] = ct_resumeSubscription($id, $client->email);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Subscription resumed':$err]);
        exit;
    }
    if ($act === 'cancel') {
        $sub = ct_getSubscription($id);
        if (!$sub || (int)$sub->client_id !== (int)$client->id) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        [$ok,$err] = ct_cancelSubscription($id, trim($_POST['reason']??''), $client->email);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?'Subscription cancelled':$err]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Subscribe form ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg='Form expired. Please try again.'; $msgType='danger'; goto RENDER; }

    $masterId  = (int)($_POST['master_id'] ?? 0);
    $planId    = (int)($_POST['plan_id'] ?? 0) ?: null;
    $followerLogin = (int)($_POST['follower_login'] ?? 0);
    $followerPwd   = trim($_POST['follower_pwd'] ?? '');
    $alertEmail    = trim($_POST['alert_email'] ?? '');

    if (!$masterId || !$followerLogin || !$followerPwd) {
        $msg = 'Please fill in all required fields.'; $msgType = 'danger'; goto RENDER;
    }

    $master = ct_getMaster($masterId);
    if (!$master || !$master->is_public) { $msg = 'Invalid master selected.'; $msgType = 'danger'; goto RENDER; }

    // Cannot use the same account as follower for a master that it IS
    if ((int)$followerLogin === (int)$master->mt5_login) {
        $msg = 'Your follower account cannot be the same as the master account.'; $msgType = 'danger'; goto RENDER;
    }

    // Verify the follower account belongs to this client
    $clientLogins = array_map(fn($a) => (int)$a->mt5_login, $clientAccounts);
    if (!in_array($followerLogin, $clientLogins)) {
        $msg = 'The follower login must be one of your linked MT5 accounts.'; $msgType = 'danger'; goto RENDER;
    }

    // Check if already subscribed to this master
    $existing = dbVal(
        "SELECT id FROM ct_user_subscriptions WHERE client_id=? AND master_profile_id=? AND status NOT IN ('cancelled','rejected')",
        [$client->id, $masterId]
    );
    if ($existing) { $msg = 'You already have an active or pending subscription to this master.'; $msgType = 'warning'; goto RENDER; }

    // Get plan defaults
    $plan = $planId ? ct_getPlan($planId) : null;
    $d = [
        'master_profile_id' => $masterId,
        'plan_id'           => $planId,
        'follower_mt5_login'=> $followerLogin,
        'follower_mt5_pwd'  => $followerPwd,
        'copy_mode'         => $plan?->copy_mode ?? ($_POST['copy_mode'] ?? 'ratio'),
        'lot_multiplier'    => $plan?->lot_multiplier ?? (float)($_POST['lot_multiplier'] ?? 1),
        'min_lots'          => $plan?->min_lots ?? (float)($_POST['min_lots'] ?? 0.01),
        'max_lots'          => $plan?->max_lots ?? (float)($_POST['max_lots'] ?? 0),
        'copy_sltp'         => $plan?->copy_sltp ?? !empty($_POST['copy_sltp']),
        'reverse_trading'   => !empty($_POST['reverse_trading']),
        'copy_pending'      => $plan?->copy_pending ?? !empty($_POST['copy_pending']),
        'equity_stop_pct'   => $plan?->equity_stop_pct ?? (float)($_POST['equity_stop_pct'] ?? 0),
        'alert_email'       => $alertEmail ?: $client->email,
    ];

    $newId = ct_createSubscription($client->id, $d);
    ct_log($newId, 'create', '', 'pending', $client->email, 'Submitted via client portal');

    // Notify admin
    dbExec("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at) VALUES ('admin',0,'New Copy Trading Request',?,'/admin/ct_subscriptions?status=pending',NOW())",
        ["Client {$client->first_name} {$client->last_name} has submitted a copy trading subscription request."]);

    $msg = '✅ Your copy trading subscription request has been submitted! Our team will review and activate it shortly.';
    $msgType = 'success';
}

RENDER:
$mySubs   = ct_getClientSubscriptions($client->id);
$masters  = ct_getMasters(true); // public & verified only
$plans    = ct_getPlans(true);
$activeSub = current(array_filter($mySubs, fn($s) => in_array($s->status, ['active','paused','pending'])));

$pageTitle   = 'Copy Trading';
$pageSection = 'copy_trading';
ob_start();
?>
<!-- CSRF token for JS -->
<meta name="csrf-token" content="<?= csrf_token() ?>">

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4" id="ct-alert">
  <i class="fa-solid fa-<?= $msgType==='success'?'check-circle':($msgType==='warning'?'triangle-exclamation':'exclamation-circle') ?>"></i>
  <?= $msg ?>
</div>
<?php endif; ?>

<!-- ── Hero ────────────────────────────────────────────────────── -->
<div class="ct-hero mb-5">
  <div class="ct-hero-content">
    <div class="ct-hero-icon"><i class="fa-solid fa-code-fork" style="transform:rotate(90deg)"></i></div>
    <div>
      <h1 class="ct-hero-title">Copy Trading</h1>
      <p class="ct-hero-sub">Follow expert traders and automatically mirror their trades on your account.</p>
    </div>
  </div>
  <div class="ct-hero-stats">
    <div class="ct-hero-stat">
      <span><?= count($masters) ?></span>
      <small>Expert Traders</small>
    </div>
    <div class="ct-hero-stat">
      <span><?= (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE status='active'") ?></span>
      <small>Active Followers</small>
    </div>
  </div>
</div>

<!-- ── My Subscriptions ─────────────────────────────────────────── -->
<?php if (!empty($mySubs)): ?>
<section class="ct-section mb-5">
  <h2 class="ct-section-title"><i class="fa-solid fa-user-check"></i> My Subscriptions</h2>

  <div class="my-subs-grid">
    <?php foreach ($mySubs as $sub): ?>
    <?php
    $stColors = ['active'=>'#22c55e','pending'=>'#f59e0b','paused'=>'#4f8cff','cancelled'=>'#6b7280','rejected'=>'#ef4444'];
    $stIcons  = ['active'=>'fa-circle-check','pending'=>'fa-clock','paused'=>'fa-pause','cancelled'=>'fa-circle-xmark','rejected'=>'fa-ban'];
    $stColor  = $stColors[$sub->status] ?? '#6b7280';
    ?>
    <div class="mysub-card<?= in_array($sub->status,['cancelled','rejected'])?' mysub-card--dead':'' ?>" id="sc-<?= $sub->id ?>">
      <div class="mysub-header">
        <div class="mysub-master">
          <div class="mysub-avatar" style="background:<?= $stColor ?>22;color:<?= $stColor ?>">
            <i class="fa-solid fa-crown"></i>
          </div>
          <div>
            <div class="mysub-name"><?= e($sub->master_name) ?></div>
            <div class="mysub-login">MT5 #<?= $sub->master_mt5 ?></div>
          </div>
        </div>
        <div style="text-align:right">
          <div class="mysub-status" style="color:<?= $stColor ?>">
            <i class="fa-solid <?= $stIcons[$sub->status] ?>"></i>
            <?= ucfirst($sub->status) ?>
          </div>
          <div style="font-size:11px;color:var(--muted);margin-top:3px"><?= date('d M Y', strtotime($sub->requested_at)) ?></div>
        </div>
      </div>

      <div class="mysub-details">
        <div class="mysub-detail"><i class="fa-solid fa-user"></i> Follower: <strong>MT5 #<?= $sub->follower_mt5_login ?></strong></div>
        <div class="mysub-detail"><i class="fa-solid fa-layer-group"></i> Plan: <strong><?= $sub->plan_name ? e($sub->plan_name) : 'Custom' ?></strong></div>
        <div class="mysub-detail"><i class="fa-solid fa-sliders"></i> Mode: <strong><?= ucfirst($sub->copy_mode) ?> <?= (float)$sub->lot_multiplier ?>×</strong></div>
        <?php if ($sub->perf_fee_pct > 0): ?>
        <div class="mysub-detail"><i class="fa-solid fa-percent"></i> Perf fee: <strong><?= (float)$sub->perf_fee_pct ?>%</strong></div>
        <?php else: ?>
        <div class="mysub-detail" style="color:var(--muted)"><i class="fa-solid fa-percent"></i> No perf fee</div>
        <?php endif; ?>
      </div>

      <?php if ($sub->status === 'pending'): ?>
      <div class="mysub-pending-note">
        <i class="fa-solid fa-clock-rotate-left"></i>
        Your request is pending admin review. We'll notify you once it's approved.
      </div>
      <?php endif; ?>

      <?php if (in_array($sub->status, ['active','paused'])): ?>
      <div class="mysub-actions">
        <?php if ($sub->status === 'active'): ?>
        <button class="btn btn-sm btn-warning" onclick="pauseSub(<?= $sub->id ?>,this)"><i class="fa-solid fa-pause"></i> Pause</button>
        <?php else: ?>
        <button class="btn btn-sm btn-success" onclick="resumeSub(<?= $sub->id ?>,this)"><i class="fa-solid fa-play"></i> Resume</button>
        <?php endif; ?>
        <button class="btn btn-sm btn-outline btn-danger-hover" onclick="openCancelModal(<?= $sub->id ?>)"><i class="fa-solid fa-stop"></i> Cancel</button>
      </div>
      <?php endif; ?>

      <?php if ($sub->status_reason): ?>
      <div class="mysub-reason"><i class="fa-solid fa-circle-info"></i> <?= e($sub->status_reason) ?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- ── Browse Masters ─────────────────────────────────────────────── -->
<section class="ct-section">
  <div class="ct-section-header">
    <h2 class="ct-section-title"><i class="fa-solid fa-crown" style="color:var(--gold,#f59e0b)"></i> Available Expert Traders</h2>
    <?php if (!empty($masters)): ?>
    <div class="ct-filter-row">
      <button class="ct-filter-btn active" data-risk="">All</button>
      <button class="ct-filter-btn" data-risk="low"><i class="fa-solid fa-shield" style="color:#22c55e"></i> Low Risk</button>
      <button class="ct-filter-btn" data-risk="medium"><i class="fa-solid fa-shield-halved" style="color:#f59e0b"></i> Medium</button>
      <button class="ct-filter-btn" data-risk="high"><i class="fa-solid fa-fire" style="color:#ef4444"></i> High</button>
    </div>
    <?php endif; ?>
  </div>

  <?php if (empty($masters)): ?>
  <div class="ct-empty">
    <i class="fa-solid fa-crown fa-2x mb-3" style="opacity:.3"></i>
    <h3>No Expert Traders Available</h3>
    <p>Check back soon — our team is onboarding professional traders.</p>
  </div>
  <?php else: ?>
  <div class="masters-grid">
    <?php foreach ($masters as $m):
      $riskCol  = ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'][$m->risk_level] ?? '#888';
      $followers = ct_masterFollowerCount($m->id);
      $hasActive = (bool)array_filter($mySubs, fn($s) => (int)$s->master_profile_id===(int)$m->id && in_array($s->status,['active','paused','pending']));
    ?>
    <div class="master-item" data-risk="<?= $m->risk_level ?>">
      <div class="mi-header">
        <div class="mi-avatar" style="background:<?= $riskCol ?>22">
          <?php if ($m->avatar_url): ?>
          <img src="<?= e($m->avatar_url) ?>" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:12px">
          <?php else: ?>
          <i class="fa-solid fa-crown" style="color:<?= $riskCol ?>"></i>
          <?php endif; ?>
        </div>
        <div class="mi-title">
          <div class="mi-name">
            <?= e($m->display_name) ?>
            <?php if ($m->is_verified): ?><i class="fa-solid fa-badge-check" style="color:var(--acc);font-size:13px" title="Verified Trader"></i><?php endif; ?>
          </div>
          <div class="mi-strategy"><?= ucfirst(str_replace('-',' ',$m->strategy_type)) ?></div>
        </div>
        <?= ct_riskBadge($m->risk_level) ?>
      </div>

      <?php if ($m->bio): ?>
      <p class="mi-bio"><?= e(mb_substr($m->bio, 0, 130)).(mb_strlen($m->bio)>130?'…':'') ?></p>
      <?php endif; ?>

      <div class="mi-stats" id="mis-<?= $m->id ?>">
        <div class="mi-stat"><i class="fa-solid fa-user-group"></i> <?= $followers ?> followers</div>
        <div class="mi-stat"><i class="fa-solid fa-percent"></i> <?= $m->perf_fee_pct ?>% perf fee</div>
        <div class="mi-stat"><i class="fa-solid fa-coins"></i> <?= e($m->currency) ?></div>
        <?php if ($m->min_balance > 0): ?>
        <div class="mi-stat"><i class="fa-solid fa-shield-halved"></i> Min $<?= number_format($m->min_balance) ?></div>
        <?php endif; ?>
        <button class="btn btn-xs btn-outline" onclick="loadStats(<?= $m->id ?>,<?= $m->mt5_login ?>)" title="Load live stats">
          <i class="fa-solid fa-chart-line"></i>
        </button>
      </div>

      <?php if ($hasActive): ?>
      <div class="mi-subscribed"><i class="fa-solid fa-circle-check"></i> Already following this trader</div>
      <?php else: ?>
      <button class="btn btn-primary mi-subscribe-btn" onclick="openSubscribeModal(<?= $m->id ?>, '<?= e(addslashes($m->display_name)) ?>', <?= $m->min_balance ?>)">
        <i class="fa-solid fa-plus"></i> Subscribe
      </button>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- ══════════ Subscribe Modal ══════════════════════════════════════ -->
<div class="modal-overlay" id="subscribeModal" onclick="if(event.target===this)closeSubscribeModal()">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h2 id="subModalTitle"><i class="fa-solid fa-plus-circle" style="color:var(--acc)"></i> Subscribe to <span id="subMasterName"></span></h2>
      <button class="modal-close" onclick="closeSubscribeModal()"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="POST" id="subscribeForm">
      <?= csrf_field() ?>
      <input type="hidden" name="master_id" id="sub_master_id" value="0">

      <div class="modal-body">

        <!-- Step indicator -->
        <div class="sub-steps mb-4">
          <div class="sub-step active" id="sstep-1"><span>1</span> Account</div>
          <div class="sub-step-line"></div>
          <div class="sub-step" id="sstep-2"><span>2</span> Plan</div>
          <div class="sub-step-line"></div>
          <div class="sub-step" id="sstep-3"><span>3</span> Settings</div>
        </div>

        <!-- Step 1: Account selection -->
        <div id="sub-step-1">
          <h4 class="step-heading"><i class="fa-solid fa-user"></i> Your Follower Account</h4>
          <p class="step-desc">Select the MT5 account that will copy this trader's trades.</p>

          <div class="form-group mb-3">
            <label class="form-label required">Follower MT5 Account</label>
            <select name="follower_login" id="sub_follower_login" class="form-control" required>
              <option value="">— Select your account —</option>
              <?php foreach ($clientAccounts as $acc): ?>
              <option value="<?= $acc->mt5_login ?>">MT5 #<?= $acc->mt5_login ?> (<?= e($acc->mt5_group ?? 'Main') ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group mb-3">
            <label class="form-label required">MT5 Investor Password</label>
            <div class="input-icon-wrap">
              <i class="inp-icon fa-solid fa-lock"></i>
              <input type="password" name="follower_pwd" id="sub_follower_pwd" class="form-control" required placeholder="Your MT5 investor password">
            </div>
            <small class="form-hint"><i class="fa-solid fa-shield-halved" style="color:var(--green)"></i> Your investor password gives read-only access. Your funds are safe.</small>
          </div>

          <div id="min-balance-warning" class="alert alert-warning" style="display:none">
            <i class="fa-solid fa-triangle-exclamation"></i>
            This trader requires a minimum account balance. Please ensure your account has sufficient funds.
          </div>

          <div class="step-nav">
            <button type="button" class="btn btn-primary" onclick="goStep(2)">Next: Choose Plan <i class="fa-solid fa-arrow-right"></i></button>
          </div>
        </div>

        <!-- Step 2: Plan selection -->
        <div id="sub-step-2" style="display:none">
          <h4 class="step-heading"><i class="fa-solid fa-layer-group"></i> Choose a Plan</h4>
          <p class="step-desc">Select the service plan that suits your needs.</p>

          <div class="plans-picker" id="plans-picker">
            <?php
            $plansForSub = $plans;
            if (empty($plansForSub)):
            ?>
            <div class="plan-option selected" data-plan-id="">
              <div class="po-header">
                <div class="po-name">Standard Access</div>
                <div class="po-price">Free</div>
              </div>
              <div class="po-desc">Default copy trading settings. Customise in the next step.</div>
            </div>
            <?php else: ?>
            <?php foreach ($plansForSub as $p):
              $feats = $p->features ? json_decode($p->features, true) : [];
            ?>
            <div class="plan-option" data-plan-id="<?= $p->id ?>"
                 data-copy-mode="<?= e($p->copy_mode) ?>"
                 data-lot-mult="<?= $p->lot_multiplier ?>"
                 data-min-lots="<?= $p->min_lots ?>"
                 data-max-lots="<?= $p->max_lots ?>"
                 data-copy-sltp="<?= $p->copy_sltp ?>"
                 data-copy-pending="<?= $p->copy_pending ?>"
                 data-equity-stop="<?= $p->equity_stop_pct ?>"
                 onclick="selectPlan(this)">
              <div class="po-header">
                <div class="po-name"><?= e($p->plan_name) ?></div>
                <div class="po-price"><?= $p->monthly_fee > 0 ? '$'.number_format($p->monthly_fee,2).'/mo' : 'Free' ?></div>
              </div>
              <?php if ($p->description): ?><div class="po-desc"><?= e($p->description) ?></div><?php endif; ?>
              <div class="po-perf-fee"><i class="fa-solid fa-percent"></i> <?= $p->perf_fee_pct ?>% performance fee</div>
              <?php if ($feats): ?>
              <ul class="po-features">
                <?php foreach (array_slice($feats, 0, 3) as $f): ?>
                <li><i class="fa-solid fa-check" style="color:var(--green)"></i> <?= e($f) ?></li>
                <?php endforeach; ?>
              </ul>
              <?php endif; ?>
              <div class="po-check"><i class="fa-solid fa-circle-check"></i> Selected</div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <input type="hidden" name="plan_id" id="sub_plan_id" value="">

          <div class="step-nav">
            <button type="button" class="btn btn-outline" onclick="goStep(1)"><i class="fa-solid fa-arrow-left"></i> Back</button>
            <button type="button" class="btn btn-primary" onclick="goStep(3)">Next: Settings <i class="fa-solid fa-arrow-right"></i></button>
          </div>
        </div>

        <!-- Step 3: Copy settings -->
        <div id="sub-step-3" style="display:none">
          <h4 class="step-heading"><i class="fa-solid fa-sliders"></i> Copy Settings</h4>
          <p class="step-desc">Customise how trades are sized and managed on your account.</p>

          <div class="form-grid-2 mb-3">
            <div class="form-group">
              <label class="form-label">Copy Mode</label>
              <select name="copy_mode" id="sub_copy_mode" class="form-control">
                <option value="ratio">Proportional (Ratio)</option>
                <option value="fixed">Fixed Lots</option>
                <option value="equity">Equity-Based</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Lot Multiplier</label>
              <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-xmark"></i>
              <input type="number" name="lot_multiplier" id="sub_lot_mult" class="form-control" value="1.0" min="0.01" step="0.01" max="100"></div>
            </div>
          </div>

          <div class="form-grid-2 mb-3">
            <div class="form-group">
              <label class="form-label">Min Lots</label>
              <input type="number" name="min_lots" id="sub_min_lots" class="form-control" value="0.01" min="0.01" step="0.01">
            </div>
            <div class="form-group">
              <label class="form-label">Max Lots <small style="font-weight:400">(0 = unlimited)</small></label>
              <input type="number" name="max_lots" id="sub_max_lots" class="form-control" value="0" min="0" step="0.01">
            </div>
          </div>

          <div class="form-group mb-3">
            <label class="form-label">Equity Stop % <small style="font-weight:400">(0 = disabled)</small></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-shield-halved"></i>
            <input type="number" name="equity_stop_pct" id="sub_eq_stop" class="form-control" value="0" min="0" max="100" step="1"></div>
            <small class="form-hint">Auto-pause and close positions if your account equity drops below this % of balance.</small>
          </div>

          <div class="form-group mb-3">
            <label class="form-label">Alert Email <small style="font-weight:400">(for notifications)</small></label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-envelope"></i>
            <input type="email" name="alert_email" id="sub_alert_email" class="form-control" value="<?= e($client->email ?? '') ?>" placeholder="your@email.com"></div>
          </div>

          <div style="background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:4px 14px;margin-bottom:16px">
            <label class="toggle-label py-2 border-bottom" style="border-color:var(--bor)!important">
              <input type="checkbox" name="copy_sltp" id="sub_copy_sltp" value="1" checked>
              <span class="toggle-switch"></span>
              <span><strong>Copy SL/TP</strong> <small style="font-weight:400">— copy stop-loss and take-profit levels</small></span>
            </label>
            <label class="toggle-label py-2 border-bottom" style="border-color:var(--bor)!important">
              <input type="checkbox" name="copy_pending" id="sub_copy_pending" value="1">
              <span class="toggle-switch"></span>
              <span><strong>Copy Pending Orders</strong> <small style="font-weight:400">— mirror limit/stop orders</small></span>
            </label>
            <label class="toggle-label py-2">
              <input type="checkbox" name="reverse_trading" id="sub_reverse" value="1">
              <span class="toggle-switch"></span>
              <span><strong>Reverse Direction</strong> <small style="font-weight:400">— BUY becomes SELL (hedging)</small></span>
            </label>
          </div>

          <!-- Summary -->
          <div class="sub-summary" id="sub-summary">
            <div class="ss-title"><i class="fa-solid fa-check-circle" style="color:var(--green)"></i> Subscription Summary</div>
            <div class="ss-row"><span>Master:</span><strong id="ss-master">—</strong></div>
            <div class="ss-row"><span>Follower account:</span><strong id="ss-follower">—</strong></div>
            <div class="ss-row"><span>Plan:</span><strong id="ss-plan">Custom</strong></div>
            <div class="ss-row"><span>Copy mode:</span><strong id="ss-mode">—</strong></div>
          </div>

          <div class="step-nav">
            <button type="button" class="btn btn-outline" onclick="goStep(2)"><i class="fa-solid fa-arrow-left"></i> Back</button>
            <button type="submit" class="btn btn-primary" id="sub-submit-btn">
              <i class="fa-solid fa-paper-plane"></i> Submit Subscription Request
            </button>
          </div>
        </div>

      </div>
    </form>
  </div>
</div>

<!-- ── Cancel Modal ──────────────────────────────────────────────── -->
<div class="modal-overlay" id="clientCancelModal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <div class="modal-header">
      <h2><i class="fa-solid fa-stop" style="color:var(--red)"></i> Cancel Subscription</h2>
      <button class="modal-close" onclick="document.getElementById('clientCancelModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <input type="hidden" id="ccSubId" value="0">
      <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">
        <i class="fa-solid fa-triangle-exclamation" style="color:var(--ora)"></i>
        Cancelling will stop copy trading immediately. Your existing open positions will <strong>not</strong> be closed automatically.
      </p>
      <div class="form-group">
        <label class="form-label">Reason <small style="font-weight:400">(optional)</small></label>
        <textarea id="ccReason" class="form-control" rows="2" placeholder="Why are you cancelling?"></textarea>
      </div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="document.getElementById('clientCancelModal').classList.remove('open')">Keep Subscription</button>
      <button class="btn btn-danger" onclick="confirmClientCancel()"><i class="fa-solid fa-stop"></i> Cancel Subscription</button>
    </div>
  </div>
</div>

<!-- ═══════════════ STYLES ═══════════════════════════════════════ -->
<style>
/* Hero */
.ct-hero{background:linear-gradient(135deg,rgba(79,140,255,.08) 0%,transparent 60%);border:1px solid var(--bor);border-radius:16px;padding:28px 32px;display:flex;justify-content:space-between;align-items:center;gap:20px;flex-wrap:wrap}
.ct-hero-content{display:flex;align-items:center;gap:18px}
.ct-hero-icon{width:56px;height:56px;border-radius:16px;background:linear-gradient(135deg,var(--acc),rgba(79,140,255,.5));display:flex;align-items:center;justify-content:center;font-size:24px;color:#fff;flex-shrink:0;box-shadow:0 4px 16px rgba(79,140,255,.3)}
.ct-hero-title{font-size:26px;font-weight:800;letter-spacing:-.3px;margin-bottom:4px}
.ct-hero-sub{font-size:14px;color:var(--fg2)}
.ct-hero-stats{display:flex;gap:24px}
.ct-hero-stat{text-align:center}
.ct-hero-stat span{font-size:28px;font-weight:800;color:var(--acc);display:block;line-height:1}
.ct-hero-stat small{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}

/* Sections */
.ct-section{margin-bottom:32px}
.ct-section-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px}
.ct-section-title{font-size:18px;font-weight:700;display:flex;align-items:center;gap:8px}
.ct-filter-row{display:flex;gap:6px;flex-wrap:wrap}
.ct-filter-btn{padding:6px 14px;border-radius:20px;border:1px solid var(--bor);background:var(--bg2);color:var(--fg2);font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:5px;transition:.2s}
.ct-filter-btn:hover,.ct-filter-btn.active{border-color:var(--acc);color:var(--acc);background:rgba(79,140,255,.07)}
.ct-empty{text-align:center;padding:60px 20px;color:var(--muted);background:var(--bg2);border:1px solid var(--bor);border-radius:14px}

/* My subscriptions */
.my-subs-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px}
.mysub-card{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:18px;transition:.2s}
.mysub-card:hover{border-color:var(--acc)}
.mysub-header{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px}
.mysub-master{display:flex;align-items:center;gap:10px}
.mysub-avatar{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0}
.mysub-name{font-size:14px;font-weight:700;color:var(--fg)}
.mysub-login{font-size:11px;color:var(--muted)}
.mysub-status{font-size:12px;font-weight:700;display:flex;align-items:center;gap:5px}
.mysub-details{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:12px}
.mysub-detail{font-size:12px;color:var(--fg2);display:flex;align-items:center;gap:5px}
.mysub-detail strong{color:var(--fg)}
.mysub-pending-note{font-size:12px;color:var(--ora);background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:8px 12px;margin-bottom:10px;display:flex;align-items:center;gap:7px}
.mysub-actions{display:flex;gap:6px;flex-wrap:wrap}
.mysub-reason{font-size:12px;color:var(--muted);margin-top:8px;display:flex;align-items:center;gap:5px}
.btn-danger-hover:hover{background:var(--red);color:#fff;border-color:var(--red)}
.mysub-card--dead{opacity:.55;filter:grayscale(.4)}

/* Masters grid */
.masters-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px}
.master-item{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:20px;transition:.2s;position:relative;overflow:hidden}
.master-item:hover{border-color:var(--acc);transform:translateY(-2px);box-shadow:0 8px 24px rgba(0,0,0,.2)}
.mi-header{display:flex;align-items:flex-start;gap:12px;margin-bottom:12px}
.mi-avatar{width:48px;height:48px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0;overflow:hidden}
.mi-name{font-size:15px;font-weight:700;color:var(--fg);display:flex;align-items:center;gap:6px;margin-bottom:3px}
.mi-strategy{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.4px}
.mi-bio{font-size:13px;color:var(--fg2);margin-bottom:12px;line-height:1.5}
.mi-stats{display:flex;gap:10px;flex-wrap:wrap;font-size:12px;color:var(--fg2);padding:10px 0;border-top:1px solid var(--bor);border-bottom:1px solid var(--bor);margin-bottom:14px;align-items:center}
.mi-stat{display:flex;align-items:center;gap:4px}
.mi-subscribe-btn{width:100%}
.mi-subscribed{font-size:12px;color:var(--green);font-weight:600;display:flex;align-items:center;gap:6px;padding:8px 12px;background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.2);border-radius:8px}

/* Subscribe modal steps */
.sub-steps{display:flex;align-items:center;gap:0}
.sub-step{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:var(--muted)}
.sub-step span{width:26px;height:26px;border-radius:50%;border:2px solid var(--bor);display:flex;align-items:center;justify-content:center;font-size:11px;transition:.2s}
.sub-step.active{color:var(--acc)}
.sub-step.active span{background:var(--acc);border-color:var(--acc);color:#fff}
.sub-step.done span{background:var(--green);border-color:var(--green);color:#fff}
.sub-step-line{flex:1;height:2px;background:var(--bor);margin:0 10px}
.step-heading{font-size:15px;font-weight:700;margin-bottom:6px;display:flex;align-items:center;gap:8px}
.step-desc{font-size:13px;color:var(--muted);margin-bottom:18px}
.step-nav{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}

/* Plan picker */
.plans-picker{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin-bottom:16px}
.plan-option{background:var(--inp);border:2px solid var(--bor);border-radius:12px;padding:16px;cursor:pointer;transition:.2s;position:relative}
.plan-option:hover{border-color:var(--acc)}
.plan-option.selected{border-color:var(--acc);background:rgba(79,140,255,.08)}
.po-header{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:8px}
.po-name{font-size:15px;font-weight:700;color:var(--fg)}
.po-price{font-size:13px;color:var(--acc);font-weight:600}
.po-desc{font-size:12px;color:var(--fg2);margin-bottom:8px}
.po-perf-fee{font-size:11px;color:var(--muted);margin-bottom:8px;display:flex;align-items:center;gap:4px}
.po-features{list-style:none;padding:0;margin:0;font-size:12px;color:var(--fg2)}
.po-features li{display:flex;align-items:center;gap:5px;padding:1px 0}
.po-check{display:none;position:absolute;top:10px;right:10px;color:var(--acc);font-size:16px}
.plan-option.selected .po-check{display:block}

/* Summary box */
.sub-summary{background:rgba(79,140,255,.06);border:1px solid rgba(79,140,255,.2);border-radius:10px;padding:14px 16px;margin-bottom:16px}
.ss-title{font-size:13px;font-weight:700;color:var(--acc);margin-bottom:10px;display:flex;align-items:center;gap:7px}
.ss-row{display:flex;justify-content:space-between;font-size:13px;padding:3px 0}
.ss-row span{color:var(--muted)}
.ss-row strong{color:var(--fg)}

/* Toggle labels */
.toggle-label{display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;padding:8px 0}
.toggle-label input{display:none}
.toggle-switch{width:40px;height:22px;background:var(--bor);border-radius:11px;position:relative;flex-shrink:0;transition:.2s}
.toggle-switch::before{content:'';position:absolute;width:16px;height:16px;background:#fff;border-radius:50%;top:3px;left:3px;transition:.2s;box-shadow:0 1px 3px rgba(0,0,0,.3)}
.toggle-label input:checked+.toggle-switch{background:var(--acc)}
.toggle-label input:checked+.toggle-switch::before{transform:translateX(18px)}
.form-hint{font-size:11px;color:var(--muted);margin-top:4px;display:block}
.required::after{content:' *';color:var(--red)}
.modal-lg{max-width:620px}
.form-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:600px){
  .form-grid-2,.plans-picker{grid-template-columns:1fr}
  .ct-hero{padding:20px}
  .ct-hero-title{font-size:20px}
  .sub-steps .sub-step{font-size:0}
  .sub-steps .sub-step span{font-size:11px}
  .masters-grid,.my-subs-grid{grid-template-columns:1fr}
}
/* Input with leading icon */
.input-icon-wrap{position:relative}
.input-icon-wrap .form-control{padding-left:38px}
.inp-icon{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--fg2);font-size:13px;pointer-events:none;z-index:1}
/* Modal h2 in header (theme only defines h3) */
.modal-header h2{font-size:16px;font-weight:700;display:flex;align-items:center;gap:9px;letter-spacing:-.1px;color:var(--fg);margin:0;flex:1;min-width:0}
/* Utility */
.mb-3{margin-bottom:12px!important}.mb-4{margin-bottom:18px!important}.mb-5{margin-bottom:28px!important}
.py-2{padding-top:8px!important;padding-bottom:8px!important}
.border-bottom{border-bottom:1px solid var(--bor)!important}
</style>

<!-- ═════════════════ SCRIPTS ═════════════════════════════════════ -->
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = document.querySelector('meta[name="csrf-token"]').content;
let currentMasterName = '';

// ── Master browsing filter ─────────────────────────────────────
document.querySelectorAll('.ct-filter-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        document.querySelectorAll('.ct-filter-btn').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        const risk = this.dataset.risk;
        document.querySelectorAll('.master-item').forEach(item => {
            item.style.display = !risk || item.dataset.risk === risk ? '' : 'none';
        });
    });
});

// ── Live stats ─────────────────────────────────────────────────
function loadStats(masterId, mt5Login) {
    const el = document.getElementById('mis-' + masterId);
    fetch('<?= USER_BASE ?>/ct_ajax?action=master_stats&login=' + mt5Login + '&_csrf=' + CSRF)
    .then(r => r.json()).then(d => {
        if (!d.ok) return;
        const pnlColor = d.pnl >= 0 ? 'var(--green)' : 'var(--red)';
        el.innerHTML = `
            <div class="mi-stat" title="Total trades"><i class="fa-solid fa-receipt" style="color:var(--acc)"></i> <strong>${d.trades}</strong> trades</div>
            <div class="mi-stat" title="Win rate"><i class="fa-solid fa-bullseye" style="color:var(--green)"></i> <strong>${d.win_rate}%</strong> win</div>
            <div class="mi-stat" style="color:${pnlColor}" title="P&L"><i class="fa-solid fa-dollar-sign"></i> <strong>$${parseFloat(d.pnl).toFixed(2)}</strong></div>
            <div class="mi-stat" title="Open positions"><i class="fa-solid fa-chart-candlestick" style="color:var(--ora)"></i> <strong>${d.open}</strong> open</div>`;
    });
}

// ── Subscribe flow ─────────────────────────────────────────────
function openSubscribeModal(masterId, masterName, minBalance) {
    document.getElementById('sub_master_id').value = masterId;
    document.getElementById('subMasterName').textContent = masterName;
    currentMasterName = masterName;
    document.getElementById('sub-summary').style.display = 'none';
    if (minBalance > 0) document.getElementById('min-balance-warning').style.display = '';
    else document.getElementById('min-balance-warning').style.display = 'none';
    // Reset form
    document.getElementById('subscribeForm').reset();
    document.getElementById('sub_plan_id').value = '';
    document.querySelectorAll('.plan-option').forEach(p => p.classList.remove('selected'));
    if (document.querySelector('.plan-option')) document.querySelector('.plan-option').classList.add('selected');
    goStep(1);
    document.getElementById('subscribeModal').classList.add('open');
}

function closeSubscribeModal() {
    document.getElementById('subscribeModal').classList.remove('open');
}

function goStep(n) {
    [1,2,3].forEach(i => {
        document.getElementById('sub-step-' + i).style.display = i === n ? '' : 'none';
        const el = document.getElementById('sstep-' + i);
        el.classList.toggle('active', i === n);
        el.classList.toggle('done', i < n);
    });
    if (n === 3) updateSummary();
}

function selectPlan(el) {
    document.querySelectorAll('.plan-option').forEach(p => p.classList.remove('selected'));
    el.classList.add('selected');
    document.getElementById('sub_plan_id').value = el.dataset.planId || '';
    // Apply plan defaults to step 3 fields
    if (el.dataset.copyMode) document.getElementById('sub_copy_mode').value = el.dataset.copyMode;
    if (el.dataset.lotMult)  document.getElementById('sub_lot_mult').value  = el.dataset.lotMult;
    if (el.dataset.minLots)  document.getElementById('sub_min_lots').value  = el.dataset.minLots;
    if (el.dataset.maxLots)  document.getElementById('sub_max_lots').value  = el.dataset.maxLots;
    document.getElementById('sub_copy_sltp').checked    = el.dataset.copySltp   == '1';
    document.getElementById('sub_copy_pending').checked = el.dataset.copyPending == '1';
    if (el.dataset.equityStop) document.getElementById('sub_eq_stop').value = el.dataset.equityStop;
}

function updateSummary() {
    const follower = document.getElementById('sub_follower_login');
    const planEl   = document.querySelector('.plan-option.selected');
    document.getElementById('sub-summary').style.display = '';
    document.getElementById('ss-master').textContent = currentMasterName;
    document.getElementById('ss-follower').textContent = 'MT5 #' + (follower.value || '—');
    document.getElementById('ss-plan').textContent = planEl ? (planEl.querySelector('.po-name')?.textContent || 'Custom') : 'Custom';
    const modeEl = document.getElementById('sub_copy_mode');
    document.getElementById('ss-mode').textContent = modeEl.options[modeEl.selectedIndex].text + ' ' + document.getElementById('sub_lot_mult').value + '×';
}

// ── My subscriptions actions ───────────────────────────────────
function pauseSub(id, btn) {
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    ajax({action:'pause', sub_id:id}).then(d => {
        if (d.ok) { toast('Subscription paused', 'success'); setTimeout(()=>location.reload(), 800); }
        else { toast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}
function resumeSub(id, btn) {
    const orig = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    ajax({action:'resume', sub_id:id}).then(d => {
        if (d.ok) { toast('Subscription resumed', 'success'); setTimeout(()=>location.reload(), 800); }
        else { toast(d.msg||'Failed','error'); btn.disabled=false; btn.innerHTML=orig; }
    });
}
function openCancelModal(id) {
    document.getElementById('ccSubId').value = id;
    document.getElementById('ccReason').value = '';
    document.getElementById('clientCancelModal').classList.add('open');
}
function confirmClientCancel() {
    const id = document.getElementById('ccSubId').value;
    const reason = document.getElementById('ccReason').value;
    ajax({action:'cancel', sub_id:id, reason}).then(d => {
        if (d.ok) {
            document.getElementById('clientCancelModal').classList.remove('open');
            toast('Subscription cancelled', 'success');
            setTimeout(() => location.reload(), 800);
        } else { toast(d.msg||'Failed','error'); }
    });
}

function ajax(data) {
    data._ajax = 1; data._csrf = CSRF;
    return fetch('', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams(data)}).then(r => r.json());
}

// Form submission spinner
document.getElementById('subscribeForm').addEventListener('submit', function() {
    const btn = document.getElementById('sub-submit-btn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting…';
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
