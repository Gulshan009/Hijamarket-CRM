<?php
/**
 * Onboarding checklist widget for client dashboard.
 * Include after $client is set: include __DIR__.'/_onboarding_widget.php';
 * Outputs HTML directly.
 */
if (!isset($client)) return;

try {
    $steps = dbRows("SELECT s.*, o.completed_at FROM crm_onboarding_steps s
        LEFT JOIN crm_client_onboarding o ON o.step_id=s.id AND o.client_id=?
        WHERE s.is_active=1 ORDER BY s.step_order ASC", [$client->id]);
} catch (\Throwable $e) { return; }

if (!$steps) return;

// Action links per trigger_key
$stepLinks = [
    'email_verified' => USER_BASE.'/profile',
    'kyc_approved'   => USER_BASE.'/documents',
    'first_deposit'  => USER_BASE.'/deposit',
    'mt5_linked'     => USER_BASE.'/trading_accounts',
    'first_ct_sub'   => USER_BASE.'/copy_trading',
];

// Auto-complete steps based on triggers
$triggers = [
    'email_verified' => (int)($client->email_verified ?? 0) === 1,
    'kyc_approved'   => ($client->kyc_status ?? '') === 'approved',
    'first_deposit'  => (bool)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id=? AND status='approved'", [$client->id]),
    'mt5_linked'     => (bool)(int)($client->mt5_login ?? 0),
    'first_ct_sub'   => (function() use ($client) {
        try { return (bool)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE client_id=? AND status='active'", [$client->id]); }
        catch (\Throwable $e) { return false; }
    })(),
];

$completed = 0;
foreach ($steps as &$step) {
    if ($step->completed_at) { $completed++; continue; }
    // Auto-complete via trigger
    if ($step->trigger_key && isset($triggers[$step->trigger_key]) && $triggers[$step->trigger_key]) {
        try {
            dbExec("INSERT IGNORE INTO crm_client_onboarding (client_id, step_id) VALUES (?,?)", [$client->id, $step->id]);
            $step->completed_at = date('Y-m-d H:i:s');
            $completed++;
        } catch (\Throwable $e) {}
    }
}
unset($step);

$total   = count($steps);
$pct     = $total > 0 ? round($completed / $total * 100) : 0;
$allDone = $completed >= $total;

// Don't show widget if all steps complete and it's been more than 7 days
if ($allDone) {
    $firstDone = min(array_map(fn($s) => $s->completed_at ? strtotime($s->completed_at) : time(), $steps));
    if (time() - $firstDone > 7 * 86400) return;
}

// Respect manual dismissal (session-level, resets on next login)
$dismissKey = 'onboarding_dismissed_'.$client->id;
if (!empty($_SESSION[$dismissKey])) return;
?>
<div id="onboarding-widget" style="margin-bottom:20px;background:var(--card);border:1px solid var(--bor);border-radius:var(--r);box-shadow:var(--sh);overflow:hidden">
  <div style="padding:18px 22px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:12px">
    <div>
      <div style="font-weight:700;font-size:14px">
        <?= $allDone ? '🎉 Account Setup Complete!' : 'Get Started — Account Setup' ?>
      </div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= $completed ?> of <?= $total ?> steps completed</div>
    </div>
    <div style="display:flex;align-items:center;gap:12px">
      <div style="font-size:20px;font-weight:800;color:var(--acc)"><?= $pct ?>%</div>
      <button onclick="dismissOnboarding()" title="Hide checklist" style="background:none;border:none;cursor:pointer;color:var(--fg2);font-size:16px;padding:4px;line-height:1"><i class="fa-solid fa-xmark"></i></button>
    </div>
  </div>
  <!-- Progress bar -->
  <div style="height:4px;background:var(--bor)">
    <div style="height:100%;background:linear-gradient(90deg,var(--acc),var(--acc2));width:<?= $pct ?>%;transition:width .6s ease"></div>
  </div>
  <!-- Steps -->
  <div style="padding:16px 22px;display:flex;flex-direction:column;gap:10px">
    <?php foreach ($steps as $s):
      $done = (bool)$s->completed_at;
    ?>
    <div style="display:flex;align-items:center;gap:14px">
      <div style="width:32px;height:32px;border-radius:50%;background:<?= $done?'var(--green-g)':'var(--inp)' ?>;border:1px solid <?= $done?'var(--bor-green)':'var(--bor)' ?>;display:flex;align-items:center;justify-content:center;flex-shrink:0;color:<?= $done?'var(--green)':'var(--fg2)' ?>">
        <?php if ($done): ?><i class="fa-solid fa-check" style="font-size:13px"></i>
        <?php else: ?><i class="fa-solid <?= e($s->icon) ?>" style="font-size:13px"></i><?php endif; ?>
      </div>
      <div style="flex:1;<?= $done?'opacity:.6':'' ?>">
        <div style="font-weight:600;font-size:13px<?= $done?';text-decoration:line-through':'' ?>"><?= e($s->title) ?></div>
        <?php if ($s->description && !$done): ?>
        <div style="font-size:12px;color:var(--fg2);margin-top:1px"><?= e($s->description) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($done): ?>
        <div style="text-align:right">
          <span class="badge badge-green badge-nd" style="font-size:10px">Done</span>
          <?php if ($s->reward_text): ?><div style="font-size:10px;color:var(--green);margin-top:3px"><?= e($s->reward_text) ?></div><?php endif; ?>
        </div>
      <?php else: ?>
      <div style="text-align:right;flex-shrink:0">
        <?php $actionUrl = $stepLinks[$s->trigger_key ?? ''] ?? null; ?>
        <?php if ($actionUrl): ?>
        <a href="<?= e($actionUrl) ?>" class="btn btn-primary btn-sm" style="font-size:11px;padding:4px 10px;white-space:nowrap">Go &rarr;</a>
        <?php else: ?>
        <span class="badge badge-orange badge-nd" style="font-size:10px">Pending</span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function dismissOnboarding() {
  var w = document.getElementById('onboarding-widget');
  if (w) { w.style.transition='opacity .3s'; w.style.opacity='0'; setTimeout(function(){ w.remove(); },300); }
  fetch('ajax_dismiss_onboarding.php', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':document.querySelector('meta[name=csrf-token]')?.content||''}});
}
</script>
