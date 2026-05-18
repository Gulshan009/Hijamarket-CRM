<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$pageTitle   = 'Trading Contests';
$pageSection = 'contests';

$msg = $msgType = '';

// ── Register for contest ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act       = $_POST['action'] ?? '';
    $contestId = (int)($_POST['contest_id'] ?? 0);

    if ($act === 'register') {
        $contest  = dbRow("SELECT * FROM crm_contests WHERE id=? AND status IN ('open','active')", [$contestId]);
        $mt5Login = (int)($_POST['mt5_login'] ?? 0);

        if (!$contest) { $msg = 'Contest not available.'; $msgType = 'danger'; }
        elseif ($contest->max_participants > 0) {
            $cnt = (int)dbVal("SELECT COUNT(*) FROM crm_contest_participants WHERE contest_id=?", [$contestId]);
            if ($cnt >= $contest->max_participants) { $msg = 'Contest is full.'; $msgType = 'danger'; }
        }
        if (!$msg) {
            $already = dbVal("SELECT id FROM crm_contest_participants WHERE contest_id=? AND client_id=?", [$contestId, $client->id]);
            if ($already) { $msg = 'You are already registered for this contest.'; $msgType = 'warning'; }
            else {
                // Get initial balance from MT5
                $mt5 = apiGet("/api/user/account?login=$mt5Login");
                $initialBal = (float)($mt5['balance'] ?? 0);
                dbExec("INSERT INTO crm_contest_participants (contest_id,client_id,mt5_login,initial_balance,current_balance) VALUES (?,?,?,?,?)",
                    [$contestId, $client->id, $mt5Login, $initialBal, $initialBal]);
                notify('client', $client->id, 'Contest Registered', "You've been registered for: {$contest->name}");
                $msg = 'Successfully registered! Good luck!'; $msgType = 'success';
            }
        }
    }
}

// ── Load contests ─────────────────────────────────────────────────────────
$contests = dbRows("SELECT c.*,
    (SELECT COUNT(*) FROM crm_contest_participants WHERE contest_id=c.id) AS participant_count,
    (SELECT id FROM crm_contest_participants WHERE contest_id=c.id AND client_id=?) AS my_entry_id
    FROM crm_contests c WHERE c.status IN ('open','active','ended') ORDER BY c.start_date DESC",
    [$client->id]);

$myActive = dbRows("SELECT p.*, c.name AS contest_name, c.type, c.end_date, c.status AS contest_status
    FROM crm_contest_participants p JOIN crm_contests c ON c.id=p.contest_id
    WHERE p.client_id=? ORDER BY p.registered_at DESC LIMIT 20", [$client->id]);

$accounts = getClientAccounts($client->id);

ob_start();
?>
<div class="page-hdr">
  <h1><i class="fa-solid fa-trophy"></i> Trading Contests</h1>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- My registrations -->
<?php if ($myActive): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list-check"></i> My Registrations</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Contest</th><th>MT5 Login</th><th>Initial Balance</th><th>Current</th><th>Profit</th><th>Rank</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($myActive as $e):
          $pct = $e->initial_balance > 0 ? (($e->current_balance - $e->initial_balance) / $e->initial_balance * 100) : 0;
        ?>
        <tr>
          <td><strong><?= e($e->contest_name) ?></strong></td>
          <td class="mono"><?= $e->mt5_login ?></td>
          <td><?= money((float)$e->initial_balance) ?></td>
          <td><?= money((float)$e->current_balance) ?></td>
          <td class="<?= $pct>=0?'text-green':'text-red' ?>"><?= ($pct>=0?'+':'').round($pct,2) ?>%</td>
          <td style="font-weight:700;font-size:16px"><?= $e->rank > 0 ? '#'.$e->rank : '—' ?></td>
          <td><?= badge($e->contest_status) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- Available contests -->
<?php if (!$contests): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-trophy"></i><h3>No contests right now</h3><p>Check back soon for upcoming trading contests!</p></div></div>
<?php endif; ?>

<?php foreach ($contests as $c):
  $statusColors = ['open'=>'badge-info','active'=>'badge-green','ended'=>'badge-secondary'];
  $now = time();
  $startTs = strtotime($c->start_date);
  $endTs   = strtotime($c->end_date);
  $isEnded = $now > $endTs;
  $canRegister = !$isEnded && !$c->my_entry_id && $c->status !== 'ended';
  $prizes = $c->prizes_json ? json_decode($c->prizes_json, true) : null;
?>
<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px">
    <div>
      <h2 style="font-size:18px;font-weight:800;margin-bottom:4px"><?= e($c->name) ?></h2>
      <div style="font-size:13px;color:var(--fg2)"><?= ucwords(str_replace('_',' ',$c->type)) ?> · <?= ucfirst($c->account_type) ?> accounts</div>
    </div>
    <span class="badge <?= $statusColors[$c->status] ?? 'badge-secondary' ?>"><?= ucfirst($c->status) ?></span>
  </div>

  <?php if ($c->description): ?>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:14px"><?= e($c->description) ?></p>
  <?php endif; ?>

  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:16px">
    <div style="text-align:center;padding:12px;background:var(--inp);border:1px solid var(--bor);border-radius:8px">
      <div style="font-size:20px;font-weight:800;color:var(--ora)"><?= money((float)$c->prize_pool, 0) ?></div>
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-top:2px">Prize Pool</div>
    </div>
    <div style="text-align:center;padding:12px;background:var(--inp);border:1px solid var(--bor);border-radius:8px">
      <div style="font-size:20px;font-weight:800;color:var(--acc)"><?= number_format($c->participant_count) ?></div>
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-top:2px">Participants</div>
    </div>
    <?php if (!$isEnded && $startTs > $now): ?>
    <div style="text-align:center;padding:12px;background:var(--inp);border:1px solid var(--bor);border-radius:8px">
      <div style="font-size:14px;font-weight:700;color:var(--pur)" id="countdown-<?= $c->id ?>">—</div>
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-top:2px">Starts In</div>
    </div>
    <?php elseif (!$isEnded): ?>
    <div style="text-align:center;padding:12px;background:var(--inp);border:1px solid var(--bor);border-radius:8px">
      <div style="font-size:14px;font-weight:700;color:var(--red)" id="countdown-<?= $c->id ?>">—</div>
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-top:2px">Ends In</div>
    </div>
    <?php endif; ?>
  </div>

  <div style="font-size:12px;color:var(--fg2);margin-bottom:14px">
    <i class="fa-solid fa-calendar"></i> <?= date('d M Y', $startTs) ?> → <?= date('d M Y', $endTs) ?>
    <?php if ($c->min_deposit > 0): ?> · Min deposit: <?= money((float)$c->min_deposit, 0) ?><?php endif; ?>
    <?php if ($c->max_participants > 0): ?> · Max <?= number_format($c->max_participants) ?> participants<?php endif; ?>
  </div>

  <?php if ($prizes): ?>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
    <?php foreach (array_slice($prizes, 0, 3) as $i => $prize): ?>
    <div style="display:flex;align-items:center;gap:6px;padding:6px 12px;background:var(--inp);border:1px solid var(--bor);border-radius:20px;font-size:12px">
      <span><?= ['🥇','🥈','🥉'][$i] ?? '#'.($i+1) ?></span>
      <span style="font-weight:700"><?= money((float)($prize['prize'] ?? 0), 0) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($c->my_entry_id): ?>
  <div class="alert alert-success" style="margin:0"><i class="fa-solid fa-check-circle"></i> You are registered for this contest!</div>
  <?php elseif ($canRegister): ?>
  <button class="btn btn-primary" onclick="openModal('modal-register-<?= $c->id ?>')">
    <i class="fa-solid fa-flag-checkered"></i> Register Now
  </button>
  <?php elseif ($isEnded): ?>
  <div style="color:var(--muted);font-size:13px">Contest has ended.</div>
  <?php endif; ?>
</div>

<!-- Register modal -->
<?php if ($canRegister): ?>
<div class="modal-overlay" id="modal-register-<?= $c->id ?>">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-trophy"></i> Register: <?= e($c->name) ?></h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="register">
      <input type="hidden" name="contest_id" value="<?= $c->id ?>">
      <div class="form-group">
        <label>Trading Account</label>
        <select name="mt5_login" class="form-control" required>
          <?php foreach($accounts as $a): ?>
          <option value="<?= $a->mt5_login ?>"><?= $a->mt5_login ?><?= $a->label?' ('.$a->label.')':'' ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-hint">Your current balance on this account will be the baseline for profit calculations.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-register-<?= $c->id ?>')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-flag-checkered"></i> Confirm Registration</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
(function(){
  var end = <?= $startTs > $now ? $startTs : $endTs ?> * 1000;
  var el  = document.getElementById('countdown-<?= $c->id ?>');
  if (!el) return;
  function update() {
    var diff = Math.max(0, Math.floor((end - Date.now()) / 1000));
    var d = Math.floor(diff/86400), h = Math.floor(diff%86400/3600), m = Math.floor(diff%3600/60), s = diff%60;
    el.textContent = d>0 ? d+'d '+h+'h' : h+'h '+String(m).padStart(2,'0')+'m '+String(s).padStart(2,'0')+'s';
    if (diff > 0) setTimeout(update, 1000);
  }
  update();
})();
</script>
<?php endforeach; ?>

<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
