<?php
/**
 * PrimeX — Public Referral Landing Page
 * URL: /primex/ref.php?code=XXXXXXXX
 *
 * - Validates the referral code
 * - Records the visit in px_referral_sessions
 * - Stores referrer info in session (picked up by CRM registration hook)
 * - Redirects to CRM registration page
 */
require_once __DIR__.'/bootstrap.php';

$code     = trim($_GET['code'] ?? '');
$referrer = null;

if ($code !== '') {
    $referrer = pxRow(
        "SELECT id, first_name, last_name, email, current_rank, referral_code
         FROM rank_user_profiles WHERE referral_code=? AND is_active=1",
        [$code]
    );
}

// Log the visit (even for invalid codes, for monitoring)
if ($referrer) {
    pxExec(
        "INSERT INTO px_referral_sessions (referral_code, referrer_id, visitor_ip, user_agent)
         VALUES (?,?,?,?)",
        [
            $code,
            $referrer->id,
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        ]
    );

    // Store in session so CRM registration can pick it up
    $_SESSION['px_referrer_id']    = (int) $referrer->id;
    $_SESSION['px_referral_code']  = $code;
}

// Determine where to send the user
$registerUrl = CRM_USER_URL.'/register.php';
if (!empty($_GET['redirect'])) {
    // Allow override for specific CRM flows, but sanitise
    $parsed = parse_url($_GET['redirect']);
    if (empty($parsed['host']) || in_array($parsed['host'], [$_SERVER['HTTP_HOST']], true)) {
        $registerUrl = htmlspecialchars_decode($_GET['redirect']);
    }
}

// If no valid code, redirect straight to register
if (!$referrer) {
    header('Location: '.$registerUrl);
    exit;
}

// Build referral rank label
$rankLabel = '';
if ($referrer->current_rank > 0) {
    $def = pxRow("SELECT label FROM rank_definitions WHERE rank_level=?", [$referrer->current_rank]);
    $rankLabel = "Rank {$referrer->current_rank}".($def ? " ({$def->label})" : '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>You're Invited — <?=PX_BRAND?></title>
<?php include __DIR__.'/_style.php'; ?>
<style>
body {
  background: var(--bg);
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 100vh;
  padding: 20px;
}
.invite-card {
  background: var(--card);
  border: 1px solid var(--bor);
  border-radius: 24px;
  padding: 40px 36px;
  max-width: 460px;
  width: 100%;
  text-align: center;
  position: relative;
  overflow: hidden;
}
.invite-card::before {
  content: '';
  position: absolute;
  top: -60px; left: 50%;
  transform: translateX(-50%);
  width: 220px; height: 220px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(108,140,255,.18) 0%, transparent 70%);
  pointer-events: none;
}
.crown-icon {
  width: 72px; height: 72px;
  border-radius: 50%;
  background: linear-gradient(135deg, #6c8cff, #a78bfa);
  display: flex; align-items: center; justify-content: center;
  font-size: 30px; color: #fff;
  margin: 0 auto 20px;
}
.brand-name {
  font-size: 13px; font-weight: 700;
  letter-spacing: 2px; text-transform: uppercase;
  color: var(--acc); margin-bottom: 8px;
}
h1 { font-size: 26px; font-weight: 800; color: var(--fg); margin-bottom: 8px; }
.sub { color: var(--fg2); font-size: 14px; line-height: 1.6; margin-bottom: 24px; }
.referrer-badge {
  background: rgba(108,140,255,.08);
  border: 1px solid rgba(108,140,255,.2);
  border-radius: 14px;
  padding: 16px 20px;
  margin-bottom: 28px;
  display: flex; align-items: center; gap: 14px; text-align: left;
}
.referrer-avatar {
  width: 44px; height: 44px; border-radius: 50%;
  background: linear-gradient(135deg, #6c8cff, #a78bfa);
  display: flex; align-items: center; justify-content: center;
  font-size: 18px; color: #fff; font-weight: 700; flex-shrink: 0;
}
.referrer-badge .name { font-weight: 700; font-size: 15px; color: var(--fg); }
.referrer-badge .rank { font-size: 12px; color: var(--acc); margin-top: 2px; }
.perks { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 28px; }
.perk {
  background: rgba(255,255,255,.03);
  border: 1px solid var(--bor);
  border-radius: 12px; padding: 14px 12px;
}
.perk .perk-icon { font-size: 20px; color: var(--acc); margin-bottom: 8px; }
.perk .perk-label { font-size: 12px; color: var(--fg); font-weight: 600; line-height: 1.4; }
.btn-cta {
  display: block; width: 100%; padding: 14px;
  background: var(--acc); color: #fff;
  border-radius: 12px; text-decoration: none;
  font-size: 16px; font-weight: 700; letter-spacing: .3px;
  transition: var(--tr); border: none; cursor: pointer;
  font-family: inherit;
}
.btn-cta:hover { filter: brightness(1.12); }
.code-note { font-size: 12px; color: var(--fg3); margin-top: 14px; line-height: 1.5; }
</style>
</head>
<body>
<div class="invite-card">
  <div class="crown-icon"><i class="fa fa-crown"></i></div>
  <div class="brand-name"><?=PX_BRAND?></div>
  <h1>You're Invited!</h1>
  <p class="sub">You've been personally invited to join the <?=PX_BRAND?> Rank System — an exclusive community built on performance and passive income.</p>

  <div class="referrer-badge">
    <div class="referrer-avatar"><?=strtoupper(substr($referrer->first_name,0,1).''.substr($referrer->last_name,0,1))?></div>
    <div>
      <div class="name"><?=e($referrer->first_name.' '.substr($referrer->last_name,0,1))?>.</div>
      <div class="rank">
        <?php if($rankLabel): ?>
          <i class="fa fa-star" style="margin-right:4px"></i><?=e($rankLabel)?>
        <?php else: ?>
          <i class="fa fa-user" style="margin-right:4px"></i>Member
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="perks">
    <div class="perk">
      <div class="perk-icon"><i class="fa fa-arrow-trend-up"></i></div>
      <div class="perk-label">Rank-Based<br>Commissions</div>
    </div>
    <div class="perk">
      <div class="perk-icon"><i class="fa fa-users"></i></div>
      <div class="perk-label">7-Level<br>Network</div>
    </div>
    <div class="perk">
      <div class="perk-icon"><i class="fa fa-handshake"></i></div>
      <div class="perk-label">5% Direct<br>Bonus</div>
    </div>
    <div class="perk">
      <div class="perk-icon"><i class="fa fa-shield-halved"></i></div>
      <div class="perk-label">Secure &amp;<br>Transparent</div>
    </div>
  </div>

  <a href="<?=e($registerUrl)?>" class="btn-cta">
    <i class="fa fa-right-to-bracket" style="margin-right:8px"></i>Create Your Account
  </a>
  <p class="code-note">
    Invite code: <strong style="color:var(--acc);font-family:monospace"><?=e($code)?></strong>
    &nbsp;&middot;&nbsp; This code will be linked to your account automatically.
  </p>
</div>
</body>
</html>
