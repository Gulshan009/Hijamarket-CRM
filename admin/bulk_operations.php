<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('bulk_operations');

/* ── AJAX proxy — all bulk calls route server-side to avoid CORS/localhost issues ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax_bulk'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    // Dry-run is allowed in demo mode for preview; real execution is blocked
    if (isDemoMode() && empty($_POST['dry_run'])) {
        echo json_encode(['ok'=>false,'demo_blocked'=>true,'msg'=>'View-only demo mode — use Dry Run to preview results.']); exit;
    }

    $op      = $_POST['op']      ?? '';
    $dryRun  = !empty($_POST['dry_run']);
    $comment = substr(trim($_POST['comment'] ?? ''), 0, 200);

    /* ── Parse logins + amounts from textarea ─────────────────────────────── */
    function parseLoginAmounts(string $raw, float $defaultAmount = 0): array {
        $rows = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts = preg_split('/[\t,\s]+/', $line, 2);
            $login = (int)$parts[0];
            if ($login <= 0) continue;
            $amount = isset($parts[1]) ? (float)$parts[1] : $defaultAmount;
            if ($amount > 0) $rows[] = ['login'=>$login,'amount'=>$amount];
        }
        return $rows;
    }

    function parseLogins(string $raw): array {
        $logins = [];
        foreach (preg_split('/[\r\n\t,\s]+/', $raw) as $tok) {
            $l = (int)$tok;
            if ($l > 0) $logins[] = $l;
        }
        return array_values(array_unique($logins));
    }

    function bulkApiPost(string $ep, array $body): array {
        return \apiPost($ep, $body);
    }

    /* ── Balance bulk ops ─────────────────────────────────────────────────── */
    $extendedOpEndpoints = [
        'charge'                   => 'charge',
        'commission'               => 'commission',
        'commission_daily'         => 'commission/daily',
        'commission_monthly'       => 'commission/monthly',
        'interest'                 => 'interest',
        'dividend'                 => 'dividend',
        'dividend_franked'         => 'dividend/franked',
        'tax'                      => 'tax',
        'agent_commission'         => 'agent-commission',
        'agent_commission_daily'   => 'agent-commission/daily',
        'agent_commission_monthly' => 'agent-commission/monthly',
        'stop_out_compensation'    => 'stop-out-compensation',
    ];

    if (in_array($op, ['deposit','withdraw','credit','credit-remove','bonus'], true) || isset($extendedOpEndpoints[$op])) {
        $raw    = $_POST['logins_amounts'] ?? '';
        $fixed  = (float)($_POST['fixed_amount'] ?? 0);
        $rows   = parseLoginAmounts($raw, $fixed);
        if (empty($rows)) { echo json_encode(['ok'=>false,'msg'=>'No valid login/amount pairs found']); exit; }
        $items    = array_map(fn($r) => ['login'=>$r['login'],'amount'=>$r['amount'],'comment'=>$comment], $rows);
        $endpoint = $extendedOpEndpoints[$op] ?? $op;
        $r        = bulkApiPost("/api/bulk/balance/{$endpoint}", ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    if ($op === 'fix-balance') {
        $raw   = $_POST['logins_amounts'] ?? '';
        $rows  = parseLoginAmounts($raw);
        if (empty($rows)) { echo json_encode(['ok'=>false,'msg'=>'No valid login/target pairs found']); exit; }
        $items = array_map(fn($r) => ['login'=>$r['login'],'amount'=>$r['amount'],'comment'=>$comment], $rows);
        $r     = bulkApiPost('/api/bulk/balance/fix-balance', ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    if ($op === 'transfer') {
        $raw   = $_POST['transfer_pairs'] ?? '';
        $items = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $parts = preg_split('/[\t,\s]+/', trim($line), 3);
            if (count($parts) < 3) continue;
            $from = (int)$parts[0]; $to = (int)$parts[1]; $amt = (float)$parts[2];
            if ($from > 0 && $to > 0 && $amt > 0) $items[] = ['fromLogin'=>$from,'toLogin'=>$to,'amount'=>$amt,'comment'=>$comment];
        }
        if (empty($items)) { echo json_encode(['ok'=>false,'msg'=>'No valid transfer pairs (format: fromLogin toLogin amount)']); exit; }
        $r = bulkApiPost('/api/bulk/balance/transfer', ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    /* ── User bulk ops ────────────────────────────────────────────────────── */
    if ($op === 'leverage') {
        $raw   = $_POST['logins_amounts'] ?? '';
        $fixed = (int)($_POST['fixed_leverage'] ?? 100);
        $items = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $parts = preg_split('/[\t,\s]+/', trim($line), 2);
            $login = (int)($parts[0] ?? 0);
            $lev   = isset($parts[1]) ? (int)$parts[1] : $fixed;
            if ($login > 0 && $lev > 0) $items[] = ['login'=>$login,'leverage'=>$lev];
        }
        if (empty($items)) { echo json_encode(['ok'=>false,'msg'=>'No valid login/leverage pairs']); exit; }
        $r = bulkApiPost('/api/bulk/user/leverage', ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    if ($op === 'group') {
        $raw   = $_POST['logins_raw'] ?? '';
        $group = trim($_POST['target_group'] ?? '');
        if (!$group) { echo json_encode(['ok'=>false,'msg'=>'Target group is required']); exit; }
        $logins = parseLogins($raw);
        if (empty($logins)) { echo json_encode(['ok'=>false,'msg'=>'No valid logins']); exit; }
        $items = array_map(fn($l) => ['login'=>$l,'group'=>$group], $logins);
        $r = bulkApiPost('/api/bulk/user/group', ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    if ($op === 'password-reset') {
        $raw  = $_POST['logins_raw'] ?? '';
        $pw   = trim($_POST['new_password'] ?? '');
        $type = in_array($_POST['pw_type']??'main',['main','investor']) ? $_POST['pw_type'] : 'main';
        if (!$pw) { echo json_encode(['ok'=>false,'msg'=>'New password is required']); exit; }
        $logins = parseLogins($raw);
        if (empty($logins)) { echo json_encode(['ok'=>false,'msg'=>'No valid logins']); exit; }
        $items = array_map(fn($l) => ['login'=>$l,'password'=>$pw,'type'=>$type], $logins);
        $r = bulkApiPost('/api/bulk/user/password-reset', ['items'=>$items,'dryRun'=>$dryRun]);
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    /* ── Trade bulk ops ───────────────────────────────────────────────────── */
    if ($op === 'close-all') {
        $raw   = $_POST['logins_raw'] ?? '';
        $logins = parseLogins($raw);
        if (empty($logins)) { echo json_encode(['ok'=>false,'msg'=>'No valid logins']); exit; }
        if (count($logins) === 1) {
            $r = apiPost('/api/trade/close-all/'.$logins[0], []);
        } else {
            $r = bulkApiPost('/api/trade/bulk-close-all', ['logins'=>$logins]);
        }
        echo json_encode(['ok'=>true,'data'=>$r]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown operation']); exit;
}

/* ── Load groups for dropdown ─────────────────────────────────────────────── */
$groupsRes = apiGet('/api/user/groups');
$mtGroups  = $groupsRes['groups'] ?? [];

$pageTitle   = 'Bulk Operations';
$pageSection = 'bulk_operations';
ob_start(); ?>
<?php demoViewOnlyNotice(); ?>

<div class="toast-wrap" id="tw"></div>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-layer-group" style="color:var(--pur)"></i> Bulk Operations</h1>
    <div class="breadcrumb">Apply balance, user, and trade operations to hundreds of accounts at once</div>
  </div>
</div>

<!-- Tab bar -->
<div class="tab-bar" style="margin-bottom:20px">
  <button class="tab-btn active" id="tab-btn-balance" onclick="switchTab('balance')"><i class="fa-solid fa-coins"></i> Balance</button>
  <button class="tab-btn" id="tab-btn-user"    onclick="switchTab('user')"><i class="fa-solid fa-users-gear"></i> User / Account</button>
  <button class="tab-btn" id="tab-btn-trade"   onclick="switchTab('trade')"><i class="fa-solid fa-chart-line"></i> Positions</button>
</div>

<!-- ══════════════════════════════════════════════════════
     BALANCE TAB
     ══════════════════════════════════════════════════════ -->
<div id="tab-balance">

  <!-- Op selector -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-header"><h2><i class="fa-solid fa-coins"></i> Select Balance Operation</h2></div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:10px">
      <?php
      $balOps = [
        ['deposit',      'arrow-down',   'var(--green)', 'Deposit'],
        ['withdraw',     'arrow-up',     'var(--red)',   'Withdraw'],
        ['credit',       'chart-line',   'var(--acc)',   'Add Credit'],
        ['credit-remove','circle-minus', 'var(--ora)',   'Remove Credit'],
        ['bonus',        'gift',         'var(--pur)',   'Bonus'],
        ['fix-balance',  'bullseye',     'var(--sky)',   'Fix Balance'],
        ['transfer',     'arrows-left-right','var(--fg2)','Transfer'],
      ];
      foreach ($balOps as $i => [$val, $ico, $clr, $lbl]):
      ?>
      <label style="cursor:pointer;margin:0" for="balop_<?= $val ?>">
        <input type="radio" name="bal_op" id="balop_<?= $val ?>" value="<?= $val ?>"
               class="bal-op-radio" style="display:none" onchange="onBalOpChange()"
               <?= $i===0?'checked':'' ?>>
        <div class="bal-op-card" id="boc_<?= $val ?>"
             style="border:2px solid var(--bor);border-radius:10px;padding:14px;text-align:center;transition:.2s;background:var(--inp)<?= $i===0?';border-color:var(--acc);background:var(--acc-g)':'' ?>">
          <i class="fa-solid fa-<?= $ico ?>" style="font-size:22px;color:<?= $clr ?>;display:block;margin-bottom:6px"></i>
          <div style="font-size:12px;font-weight:700"><?= $lbl ?></div>
        </div>
      </label>
      <?php endforeach; ?>
    </div>
    <div style="font-size:12px;font-weight:700;color:var(--fg2);margin:16px 0 10px;text-transform:uppercase;letter-spacing:.04em">Extended Finance Operations</div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:10px">
      <?php
      $financeOps = [
        ['charge',                   'file-invoice-dollar', 'var(--red)',  'Charge / Fee'],
        ['commission',               'percent',             'var(--acc)',  'Commission'],
        ['commission_daily',         'percent',             'var(--acc)',  'Daily Commission'],
        ['commission_monthly',       'percent',             'var(--acc)',  'Monthly Commission'],
        ['interest',                 'piggy-bank',          'var(--green)','Interest'],
        ['dividend',                 'hand-holding-dollar', 'var(--green)','Dividend'],
        ['dividend_franked',         'hand-holding-dollar', 'var(--green)','Franked Dividend'],
        ['tax',                      'landmark',            'var(--ora)',  'Tax'],
        ['agent_commission',         'user-tie',            'var(--pur)',  'Agent Commission'],
        ['agent_commission_daily',   'user-tie',            'var(--pur)',  'Agent Daily Commission'],
        ['agent_commission_monthly', 'user-tie',            'var(--pur)',  'Agent Monthly Commission'],
        ['stop_out_compensation',    'shield-halved',       'var(--sky)',  'Stop Out Compensation'],
      ];
      foreach ($financeOps as [$val, $ico, $clr, $lbl]):
      ?>
      <label style="cursor:pointer;margin:0" for="balop_<?= $val ?>">
        <input type="radio" name="bal_op" id="balop_<?= $val ?>" value="<?= $val ?>"
               class="bal-op-radio" style="display:none" onchange="onBalOpChange()">
        <div class="bal-op-card" id="boc_<?= $val ?>"
             style="border:2px solid var(--bor);border-radius:10px;padding:14px;text-align:center;transition:.2s;background:var(--inp)">
          <i class="fa-solid fa-<?= $ico ?>" style="font-size:22px;color:<?= $clr ?>;display:block;margin-bottom:6px"></i>
          <div style="font-size:12px;font-weight:700"><?= $lbl ?></div>
        </div>
      </label>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Input panels (shown/hidden based on selected op) -->
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">

    <!-- Standard ops: login + amount pairs -->
    <div class="card" id="panel-std-balance">
      <div class="card-header"><h2 id="bal-input-title"><i class="fa-solid fa-list"></i> Accounts & Amounts</h2></div>
      <div class="form-group">
        <label>One per line: <code>login amount</code> &nbsp;or use Fixed Amount for all</label>
        <textarea id="bal_logins_amounts" class="form-control" rows="10"
          placeholder="100001 500&#10;100002 250&#10;100003 1000"></textarea>
        <div class="form-hint">Format: MT5_login&lt;tab or space&gt;amount — or just login (uses Fixed Amount below)</div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Fixed Amount (applied when no amount on line)</label>
          <input type="number" id="bal_fixed_amount" class="form-control" step="0.01" min="0" placeholder="e.g. 100">
        </div>
        <div class="form-group">
          <label>Comment (MT5 deal comment)</label>
          <input type="text" id="bal_comment" class="form-control" placeholder="Bulk operation reason…" maxlength="200">
        </div>
      </div>
    </div>

    <!-- Fix balance panel: login + TARGET balance -->
    <div class="card" id="panel-fix-balance" style="display:none">
      <div class="card-header"><h2><i class="fa-solid fa-bullseye"></i> Accounts & Target Balances</h2></div>
      <div class="form-group">
        <label>One per line: <code>login target_balance</code></label>
        <textarea id="fix_logins_targets" class="form-control" rows="10"
          placeholder="100001 10000&#10;100002 5000&#10;100003 2500"></textarea>
        <div class="form-hint">System fetches current balance and applies correction to reach target amount.</div>
      </div>
      <div class="form-group">
        <label>Comment</label>
        <input type="text" id="fix_comment" class="form-control" placeholder="Balance reconciliation…" maxlength="200">
      </div>
    </div>

    <!-- Transfer panel: from to amount -->
    <div class="card" id="panel-transfer" style="display:none">
      <div class="card-header"><h2><i class="fa-solid fa-arrows-left-right"></i> Transfer Pairs</h2></div>
      <div class="form-group">
        <label>One per line: <code>fromLogin toLogin amount</code></label>
        <textarea id="transfer_pairs" class="form-control" rows="10"
          placeholder="100001 100002 500&#10;100003 100004 250"></textarea>
        <div class="form-hint">Each line = one transfer. Funds move from left account to right account.</div>
      </div>
      <div class="form-group">
        <label>Comment</label>
        <input type="text" id="transfer_comment" class="form-control" placeholder="Internal transfer reason…" maxlength="200">
      </div>
    </div>

    <!-- Execute panel -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Execute</h2></div>
      <div class="alert alert-warning" style="margin-bottom:14px">
        <i class="fa-solid fa-triangle-exclamation"></i>
        Always run <strong>Dry Run</strong> first to preview results before applying to live accounts.
      </div>
      <div class="toggle-wrap" style="margin-bottom:16px">
        <input type="checkbox" id="bal_dry_run" checked>
        <span class="toggle-lbl">Dry Run (preview only — no changes applied)<span class="toggle-hint">Uncheck to execute for real</span></span>
      </div>
      <div id="bal_preview_count" style="font-size:13px;color:var(--fg2);margin-bottom:14px"></div>
      <button class="btn btn-primary" id="bal_run_btn" onclick="runBalance()" style="width:100%;margin-bottom:8px">
        <i class="fa-solid fa-bolt"></i> Run Bulk Operation
      </button>
      <button class="btn btn-outline" onclick="clearBalResults()" style="width:100%">
        <i class="fa-solid fa-xmark"></i> Clear Results
      </button>
      <div id="bal_result_summary" style="margin-top:14px;display:none"></div>
    </div>
  </div>

  <!-- Results table -->
  <div class="card" id="bal_results_card" style="display:none;margin-top:16px;padding:0">
    <div class="card-header" style="padding:14px 16px">
      <h2><i class="fa-solid fa-table-list"></i> Results</h2>
      <button class="btn btn-sm btn-outline" onclick="exportBalCsv()"><i class="fa-solid fa-download"></i> Export CSV</button>
    </div>
    <div class="table-wrap">
      <table id="bal_results_table">
        <thead><tr><th>Login</th><th>Amount</th><th>Status</th><th>Deal ID</th><th>Message</th></tr></thead>
        <tbody id="bal_results_tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     USER TAB
     ══════════════════════════════════════════════════════ -->
<div id="tab-user" style="display:none">
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">

    <!-- Leverage -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-sliders" style="color:var(--acc)"></i> Bulk Leverage Change</h2></div>
      <div class="form-group">
        <label>Accounts (one per line: login or login leverage)</label>
        <textarea id="lev_logins" class="form-control" rows="7" placeholder="100001&#10;100002&#10;100003 500"></textarea>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Default Leverage (when not on line)</label>
          <select id="lev_fixed" class="form-control">
            <?php foreach([50,100,200,300,400,500,1000,2000] as $l): ?>
            <option value="<?= $l ?>" <?= $l===100?'selected':'' ?>><?= $l ?>:1</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end">
          <div class="toggle-wrap" style="margin-bottom:8px"><input type="checkbox" id="lev_dry" checked><span class="toggle-lbl">Dry Run</span></div>
          <button class="btn btn-primary" onclick="runUser('leverage')" style="width:100%"><i class="fa-solid fa-bolt"></i> Apply</button>
        </div>
      </div>
      <div id="lev_result" style="margin-top:10px"></div>
    </div>

    <!-- Group change -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-layer-group" style="color:var(--green)"></i> Bulk Group Change</h2></div>
      <div class="form-group">
        <label>MT5 Logins (one per line)</label>
        <textarea id="grp_logins" class="form-control" rows="7" placeholder="100001&#10;100002&#10;100003"></textarea>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Target Group *</label>
          <select id="grp_target" class="form-control">
            <option value="">— select group —</option>
            <?php foreach ($mtGroups as $g): $gn = is_string($g)?$g:($g['name']??''); ?>
            <option value="<?= e($gn) ?>"><?= e($gn) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" id="grp_target_manual" class="form-control" style="margin-top:6px" placeholder="Or type group name manually">
        </div>
        <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end">
          <div class="toggle-wrap" style="margin-bottom:8px"><input type="checkbox" id="grp_dry" checked><span class="toggle-lbl">Dry Run</span></div>
          <button class="btn btn-success" onclick="runUser('group')" style="width:100%"><i class="fa-solid fa-bolt"></i> Move Accounts</button>
        </div>
      </div>
      <div id="grp_result" style="margin-top:10px"></div>
    </div>

    <!-- Password reset -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-key" style="color:var(--ora)"></i> Bulk Password Reset</h2></div>
      <div class="alert alert-danger" style="margin-bottom:12px"><i class="fa-solid fa-triangle-exclamation"></i> Notify clients after applying. This cannot be undone.</div>
      <div class="form-group">
        <label>MT5 Logins (one per line)</label>
        <textarea id="pw_logins" class="form-control" rows="6" placeholder="100001&#10;100002"></textarea>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>New Password *</label>
          <input type="text" id="pw_password" class="form-control" placeholder="New password for all accounts">
        </div>
        <div class="form-group">
          <label>Password Type</label>
          <select id="pw_type" class="form-control">
            <option value="main">Main (trading)</option>
            <option value="investor">Investor (read-only)</option>
          </select>
        </div>
      </div>
      <div class="toggle-wrap" style="margin-bottom:8px"><input type="checkbox" id="pw_dry" checked><span class="toggle-lbl">Dry Run</span></div>
      <button class="btn btn-warning" onclick="runUser('password-reset')" style="width:100%"><i class="fa-solid fa-bolt"></i> Reset Passwords</button>
      <div id="pw_result" style="margin-top:10px"></div>
    </div>

    <!-- Bulk results placeholder -->
    <div class="card" id="user_results_card" style="display:none;padding:0">
      <div class="card-header" style="padding:14px 16px">
        <h2><i class="fa-solid fa-table-list"></i> Last Operation Results</h2>
      </div>
      <div class="table-wrap">
        <table><thead><tr><th>Login</th><th>Status</th><th>Message</th></tr></thead>
        <tbody id="user_results_tbody"></tbody></table>
      </div>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     TRADE / POSITIONS TAB
     ══════════════════════════════════════════════════════ -->
<div id="tab-trade" style="display:none">
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start">

    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-xmark" style="color:var(--red)"></i> Bulk Close All Positions</h2></div>
      <div class="alert alert-danger" style="margin-bottom:12px">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <strong>Danger zone.</strong> This immediately closes ALL open positions at market price for every listed account. Use only in emergencies.
      </div>
      <div class="form-group">
        <label>MT5 Logins (one per line)</label>
        <textarea id="close_logins" class="form-control" rows="10" placeholder="100001&#10;100002&#10;100003"></textarea>
      </div>
      <button class="btn btn-danger" onclick="runCloseAll()" style="width:100%;margin-top:4px">
        <i class="fa-solid fa-xmark"></i> Close All Positions
      </button>
      <div id="close_result" style="margin-top:12px"></div>
    </div>

    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i> How Bulk Close Works</h2></div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <p><strong style="color:var(--fg)">Single account:</strong> When one login is listed, calls <code>POST /api/trade/close-all/{login}</code> which iterates and closes each position individually.</p>
        <p style="margin-top:10px"><strong style="color:var(--fg)">Multiple accounts:</strong> Calls <code>POST /api/trade/bulk-close-all</code> with all logins. Positions are closed sequentially per account.</p>
        <p style="margin-top:10px"><strong style="color:var(--fg)">Partial success:</strong> If some positions fail to close (e.g. market closed), others continue. The response shows per-position results.</p>
        <p style="margin-top:10px"><strong style="color:var(--fg)">No dry run:</strong> Close-all is immediate. Double-check your login list before executing.</p>
      </div>
    </div>

    <div class="card" id="close_results_card" style="display:none;padding:0">
      <div class="card-header" style="padding:14px 16px">
        <h2><i class="fa-solid fa-table-list"></i> Close Results</h2>
      </div>
      <div class="table-wrap">
        <table><thead><tr><th>Account</th><th>Positions</th><th>Closed</th><th>Failed</th><th>Message</th></tr></thead>
        <tbody id="close_results_tbody"></tbody></table>
      </div>
    </div>
  </div>
</div>

<style>
.bal-op-card{cursor:pointer}
.bal-op-card:hover{border-color:var(--acc)!important;background:var(--acc-g)!important}
</style>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const CSRF='<?= csrf_token() ?>';
let _balResultsData=[];

/* ── Tab switching ──────────────────────────────────────────────────────── */
function switchTab(t){
  ['balance','user','trade'].forEach(function(id){
    document.getElementById('tab-'+id).style.display=id===t?'':'none';
    document.getElementById('tab-btn-'+id).classList.toggle('active',id===t);
  });
}

/* ── Balance op selector ────────────────────────────────────────────────── */
function onBalOpChange(){
  var op=document.querySelector('.bal-op-radio:checked').value;
  document.querySelectorAll('.bal-op-card').forEach(function(el){
    el.style.borderColor='var(--bor)';el.style.background='var(--inp)';
  });
  var sel=document.getElementById('boc_'+op);
  if(sel){sel.style.borderColor='var(--acc)';sel.style.background='var(--acc-g)';}
  document.getElementById('panel-std-balance').style.display=['fix-balance','transfer'].includes(op)?'none':'';
  document.getElementById('panel-fix-balance').style.display=op==='fix-balance'?'':'none';
  document.getElementById('panel-transfer').style.display=op==='transfer'?'':'none';
  var titles={deposit:'Accounts & Deposit Amounts',withdraw:'Accounts & Withdrawal Amounts',credit:'Accounts & Credit Amounts','credit-remove':'Accounts & Credit Removal Amounts',bonus:'Accounts & Bonus Amounts',
    charge:'Accounts & Charge Amounts',commission:'Accounts & Commission Amounts',commission_daily:'Accounts & Daily Commission Amounts',commission_monthly:'Accounts & Monthly Commission Amounts',
    interest:'Accounts & Interest Amounts',dividend:'Accounts & Dividend Amounts',dividend_franked:'Accounts & Franked Dividend Amounts',tax:'Accounts & Tax Amounts',
    agent_commission:'Accounts & Agent Commission Amounts',agent_commission_daily:'Accounts & Agent Daily Commission Amounts',agent_commission_monthly:'Accounts & Agent Monthly Commission Amounts',
    stop_out_compensation:'Accounts & Stop Out Compensation Amounts'};
  var t=document.getElementById('bal-input-title');if(t)t.innerHTML='<i class="fa-solid fa-list"></i> '+(titles[op]||'Accounts & Amounts');
}

/* ── Run bulk balance ───────────────────────────────────────────────────── */
function runBalance(){
  var op=document.querySelector('.bal-op-radio:checked').value;
  var btn=document.getElementById('bal_run_btn');
  btn.disabled=true;btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Running…';

  var fd={_ajax_bulk:1,op:op,_csrf:CSRF};
  fd.dry_run=document.getElementById('bal_dry_run').checked?'1':'';
  fd.comment=document.getElementById('bal_comment').value||'Bulk '+op;

  if(op==='fix-balance'){
    fd.logins_amounts=document.getElementById('fix_logins_targets').value;
    fd.comment=document.getElementById('fix_comment').value||'Balance fix';
  } else if(op==='transfer'){
    fd.transfer_pairs=document.getElementById('transfer_pairs').value;
    fd.comment=document.getElementById('transfer_comment').value||'Internal transfer';
  } else {
    fd.logins_amounts=document.getElementById('bal_logins_amounts').value;
    fd.fixed_amount=document.getElementById('bal_fixed_amount').value||0;
  }

  fetch('bulk_operations',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(fd)})
  .then(function(r){return r.json();})
  .then(function(res){
    btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-bolt"></i> Run Bulk Operation';
    if(!res.ok){toast(res.msg||'Error','error');return;}
    var d=res.data;
    var isDry=d.dryRun;
    _balResultsData=d.results||d.accounts||[];
    renderBalResults(_balResultsData,d,isDry,op);
  }).catch(function(e){btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-bolt"></i> Run Bulk Operation';toast('Network error','error');});
}

function renderBalResults(results,summary,isDry,op){
  var tbody=document.getElementById('bal_results_tbody');
  tbody.innerHTML='';
  results.forEach(function(r){
    var ok=r.ok;
    var login=r.login||r.from||'—';
    var amount=r.amount||r.adjustment||0;
    var dealId=r.dealId||r.withdrawDealId||'—';
    var msg=r.msg||r.error||'';
    tbody.innerHTML+='<tr>'+
      '<td><code>'+login+(r.to?'→'+r.to:'')+'</code></td>'+
      '<td style="font-weight:700;color:'+(amount>=0?'var(--green)':'var(--red)')+'">'+
        (amount>=0?'+':'')+Number(amount).toFixed(2)+'</td>'+
      '<td><span class="badge '+(ok?'badge-green':'badge-red')+'">'+(ok?'OK':'Failed')+'</span></td>'+
      '<td class="mono text-sm">'+(ok&&dealId&&dealId!=='—'?dealId:'—')+'</td>'+
      '<td class="text-sm text-muted">'+esc(msg)+'</td></tr>';
  });
  document.getElementById('bal_results_card').style.display='';
  var s=document.getElementById('bal_result_summary');s.style.display='';
  var cls=isDry?'alert-info':((summary.failedCount||0)>0?'alert-warning':'alert-success');
  s.innerHTML='<div class="alert '+cls+'">'+
    '<i class="fa-solid fa-'+(isDry?'eye':((summary.failedCount||0)>0?'triangle-exclamation':'check-circle'))+'"></i> '+
    (isDry?'<strong>Dry run preview</strong> — no changes applied. ':''+
    '<strong>Executed.</strong> ')+
    'Success: '+(summary.successCount||0)+' | Failed: '+(summary.failedCount||0)+
    (summary.totalAmount?(' | Total: $'+Number(summary.totalAmount).toFixed(2)):'')+
    '</div>';
}

function clearBalResults(){
  document.getElementById('bal_results_card').style.display='none';
  document.getElementById('bal_result_summary').style.display='none';
}

function exportBalCsv(){
  if(!_balResultsData.length) return;
  var rows=['Login,Amount,Status,DealId,Message'];
  _balResultsData.forEach(function(r){rows.push([r.login||r.from,r.amount||r.adjustment||0,r.ok?'OK':'Failed',r.dealId||'','"'+(r.msg||'').replace(/"/g,"'")+'"'].join(','));});
  var a=document.createElement('a');a.href='data:text/csv;charset=utf-8,'+encodeURIComponent(rows.join('\n'));a.download='bulk_result_'+Date.now()+'.csv';a.click();
}

/* ── Run user ops ───────────────────────────────────────────────────────── */
function runUser(op){
  var fd={_ajax_bulk:1,op:op,_csrf:CSRF};
  var resultEl=document.getElementById(op==='leverage'?'lev_result':op==='group'?'grp_result':'pw_result');
  resultEl.innerHTML='<div style="color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Running…</div>';

  if(op==='leverage'){
    fd.logins_amounts=document.getElementById('lev_logins').value;
    fd.fixed_leverage=document.getElementById('lev_fixed').value;
    fd.dry_run=document.getElementById('lev_dry').checked?'1':'';
  } else if(op==='group'){
    fd.logins_raw=document.getElementById('grp_logins').value;
    fd.target_group=document.getElementById('grp_target_manual').value||document.getElementById('grp_target').value;
    fd.dry_run=document.getElementById('grp_dry').checked?'1':'';
  } else {
    fd.logins_raw=document.getElementById('pw_logins').value;
    fd.new_password=document.getElementById('pw_password').value;
    fd.pw_type=document.getElementById('pw_type').value;
    fd.dry_run=document.getElementById('pw_dry').checked?'1':'';
  }

  fetch('bulk_operations',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(fd)})
  .then(function(r){return r.json();})
  .then(function(res){
    if(!res.ok){resultEl.innerHTML='<div class="alert alert-danger">'+esc(res.msg||'Error')+'</div>';return;}
    var d=res.data;var isDry=d.dryRun;
    resultEl.innerHTML='<div class="alert '+(isDry?'alert-info':((d.failedCount||0)>0?'alert-warning':'alert-success'))+'">'+
      (isDry?'Dry run: ':'Executed: ')+'✓ '+d.successCount+' | ✗ '+(d.failedCount||0)+'</div>';
    renderUserResults(d.results||[]);
  }).catch(function(){resultEl.innerHTML='<div class="alert alert-danger">Network error</div>';});
}

function renderUserResults(results){
  var tbody=document.getElementById('user_results_tbody');tbody.innerHTML='';
  results.forEach(function(r){
    tbody.innerHTML+='<tr><td><code>'+(r.login||'—')+'</code></td>'+
      '<td><span class="badge '+(r.ok?'badge-green':'badge-red')+'">'+(r.ok?'OK':'Failed')+'</span></td>'+
      '<td class="text-sm text-muted">'+esc(r.msg||'')+'</td></tr>';
  });
  document.getElementById('user_results_card').style.display=results.length?'':'none';
}

/* ── Run close-all ──────────────────────────────────────────────────────── */
function runCloseAll(){
  var logins=document.getElementById('close_logins').value.trim();
  if(!logins){toast('Enter at least one login','error');return;}
  if(!confirm('Close ALL open positions for the listed accounts? This CANNOT be undone.'))return;
  var resultEl=document.getElementById('close_result');
  resultEl.innerHTML='<div style="color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Closing positions…</div>';
  fetch('bulk_operations',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({_ajax_bulk:1,op:'close-all',logins_raw:logins,_csrf:CSRF})})
  .then(function(r){return r.json();})
  .then(function(res){
    if(!res.ok){resultEl.innerHTML='<div class="alert alert-danger">'+esc(res.msg||'Error')+'</div>';return;}
    var d=res.data;
    var accs=d.accounts||[];
    if(d.closed!==undefined) accs=[{login:d.login,positionsFound:d.closed+d.failed,closed:d.closed,failed:d.failed,msg:d.message}];
    var tbody=document.getElementById('close_results_tbody');tbody.innerHTML='';
    accs.forEach(function(a){
      tbody.innerHTML+='<tr>'+
        '<td><code>'+(a.login||'—')+'</code></td>'+
        '<td>'+(a.positionsFound||0)+'</td>'+
        '<td style="color:var(--green);font-weight:700">'+(a.closed||0)+'</td>'+
        '<td style="color:var(--red)">'+(a.failed||0)+'</td>'+
        '<td class="text-sm text-muted">'+esc(a.msg||'')+'</td></tr>';
    });
    document.getElementById('close_results_card').style.display=accs.length?'':'none';
    var tot=d.totalClosed||d.closed||0;var fail=d.totalFailed||d.failed||0;
    resultEl.innerHTML='<div class="alert '+(fail>0?'alert-warning':'alert-success')+'">'+
      'Closed: '+tot+' positions | Failed: '+fail+'</div>';
  }).catch(function(){resultEl.innerHTML='<div class="alert alert-danger">Network error</div>';});
}

/* ── Utilities ──────────────────────────────────────────────────────────── */
function toast(msg,type){var w=document.getElementById('tw');var t=document.createElement('div');t.className='toast toast-'+(type==='error'?'error':'success');t.innerHTML='<i class="fa-solid fa-'+(type==='error'?'circle-xmark':'circle-check')+'"></i> '+msg;w.appendChild(t);setTimeout(function(){t.remove();},4200);}
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php'; ?>
