<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

// Ensure referral code exists (backfill for old accounts)
if (empty($user->referral_code)) {
    $code = pxGenerateReferralCode();
    pxAffect("UPDATE rank_user_profiles SET referral_code=? WHERE id=?", [$code, $user->id]);
    $user->referral_code = $code;
}

$siteUrl    = rtrim(pxSetting('site_url', 'http://'.$_SERVER['HTTP_HOST']), '/');
$referralUrl = $siteUrl.'/primex/ref.php?code='.urlencode($user->referral_code);

// Stats
$totalClicks      = (int)pxVal("SELECT COUNT(*) FROM px_referral_sessions WHERE referrer_id=?", [$user->id]);
$totalConversions = (int)pxVal("SELECT COUNT(*) FROM px_referral_sessions WHERE referrer_id=? AND converted=1", [$user->id]);
$totalRefs        = (int)pxVal("SELECT COUNT(*) FROM rank_referral_links WHERE referrer_id=?", [$user->id]);
$totalCommissions = (float)pxVal("SELECT COALESCE(SUM(commission),0) FROM rank_direct_commissions WHERE referrer_id=?", [$user->id]);

// Recent referrals
$refs = pxRows(
    "SELECT u.first_name, u.last_name, u.email, u.current_rank, u.initial_deposit, u.is_active, u.joined_at
     FROM rank_referral_links rl
     JOIN rank_user_profiles u ON u.id = rl.referee_id
     WHERE rl.referrer_id = ?
     ORDER BY u.joined_at DESC LIMIT 30",
    [$user->id]
);

// Recent click sessions
$sessions = pxRows(
    "SELECT * FROM px_referral_sessions WHERE referrer_id=? ORDER BY created_at DESC LIMIT 20",
    [$user->id]
);

$pageTitle   = 'My Referral Link';
$pageSection = 'invite';
include __DIR__.'/_layout.php';
?>
<style>
.ref-box{background:var(--card);border:1px solid var(--bor-acc);border-radius:var(--r);padding:24px;margin-bottom:24px;position:relative;overflow:hidden}
.ref-box::before{content:'';position:absolute;top:-40px;right:-40px;width:140px;height:140px;border-radius:50%;background:radial-gradient(circle,rgba(108,140,255,.15) 0%,transparent 70%);pointer-events:none}
.ref-link-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}
.ref-link-input{flex:1;min-width:200px;background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:10px;padding:10px 14px;font-size:13px;color:var(--fg);font-family:monospace;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.code-pill{display:inline-flex;align-items:center;gap:8px;background:rgba(108,140,255,.1);border:1px solid rgba(108,140,255,.2);border-radius:10px;padding:8px 16px;font-family:monospace;font-size:18px;font-weight:700;letter-spacing:3px;color:var(--acc);margin-top:10px}
.steps{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:16px;margin-top:20px}
.step{background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:12px;padding:18px;position:relative}
.step .num{width:28px;height:28px;border-radius:50%;background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;margin-bottom:12px}
.step h4{font-size:14px;font-weight:600;margin-bottom:6px}
.step p{color:var(--fg2);font-size:12px;line-height:1.6}
.rank-chip{display:inline-block;background:var(--acc-g);color:var(--acc);border-radius:6px;font-size:11px;padding:2px 7px;font-weight:600;border:1px solid var(--bor-acc)}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-share-nodes" style="color:var(--acc);margin-right:8px"></i>My Referral Link</h1>
    <p>Share your unique link to invite others and earn rank commissions</p>
  </div>
</div>

<!-- Stats -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr))">
  <div class="stat-card">
    <div class="label">Total Referrals</div>
    <div class="value"><?=$totalRefs?></div>
    <div class="sub">Users linked to you</div>
  </div>
  <div class="stat-card">
    <div class="label">Link Clicks</div>
    <div class="value"><?=$totalClicks?></div>
    <div class="sub">Times your link was opened</div>
  </div>
  <div class="stat-card">
    <div class="label">Conversions</div>
    <div class="value"><?=$totalConversions?></div>
    <div class="sub">Registered after your link</div>
  </div>
  <div class="stat-card">
    <div class="label">Direct Commissions</div>
    <div class="value"><?=money($totalCommissions)?></div>
    <div class="sub">5% signup bonuses earned</div>
  </div>
</div>

<!-- Referral link box -->
<div class="ref-box">
  <h2 style="font-size:17px;font-weight:700;margin-bottom:4px"><i class="fa fa-link" style="color:var(--acc);margin-right:8px"></i>Your Unique Referral Link</h2>
  <p style="color:var(--fg2);font-size:13px">Anyone who registers via this link will be linked as your referral.</p>

  <div style="margin-top:14px">
    <div style="font-size:12px;color:var(--fg2);margin-bottom:6px;font-weight:500">Your Referral Code</div>
    <div class="code-pill">
      <i class="fa fa-tag" style="font-size:14px"></i>
      <?=e($user->referral_code)?>
    </div>
  </div>

  <div class="ref-link-row">
    <input type="text" id="refLinkInput" class="ref-link-input" value="<?=e($referralUrl)?>" readonly onclick="this.select()">
    <button class="btn btn-primary" onclick="copyRefLink()" id="copyBtn">
      <i class="fa fa-copy"></i> Copy Link
    </button>
    <?php
    $waUrl = 'https://wa.me/?text='.urlencode("Join me on ".PX_BRAND." and start earning rank commissions! Register here: ".$referralUrl);
    $tgUrl = 'https://t.me/share/url?url='.urlencode($referralUrl).'&text='.urlencode("Join me on ".PX_BRAND." and start earning rank commissions!");
    ?>
    <a href="<?=e($waUrl)?>" target="_blank" class="btn btn-success" title="Share via WhatsApp">
      <i class="fa-brands fa-whatsapp"></i> WhatsApp
    </a>
    <a href="<?=e($tgUrl)?>" target="_blank" class="btn btn-secondary" title="Share via Telegram">
      <i class="fa-brands fa-telegram"></i> Telegram
    </a>
  </div>
</div>

<!-- How it works -->
<div class="card" style="margin-bottom:24px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:4px"><i class="fa fa-circle-question" style="color:var(--acc);margin-right:8px"></i>How Referrals Work</h3>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:16px">Follow these steps to grow your network and earn commissions</p>
  <div class="steps">
    <div class="step">
      <div class="num">1</div>
      <h4>Share Your Link</h4>
      <p>Send your unique referral link to friends, clients, or on social media.</p>
    </div>
    <div class="step">
      <div class="num">2</div>
      <h4>They Register</h4>
      <p>When they click your link and register on the CRM, they're automatically linked to you.</p>
    </div>
    <div class="step">
      <div class="num">3</div>
      <h4>They Deposit</h4>
      <p>When they make their initial deposit into their Rank Account, you earn a <strong>5% direct commission</strong>.</p>
    </div>
    <div class="step">
      <div class="num">4</div>
      <h4>Earn Ongoing Income</h4>
      <p>As they generate profit, you receive <strong>rank-based differential commissions</strong> — up to <?=PX_MAX_RANK*10?>% at Rank <?=PX_MAX_RANK?>.</p>
    </div>
  </div>
</div>

<!-- My Referrals table -->
<div class="tbl-wrap" style="margin-bottom:24px">
  <div class="tbl-head">
    <h3><i class="fa fa-users" style="margin-right:8px;color:var(--sky)"></i>My Referrals (<?=$totalRefs?>)</h3>
  </div>
  <?php if(empty($refs)): ?>
  <div style="padding:40px;text-align:center;color:var(--fg3)">
    <i class="fa fa-user-plus" style="font-size:32px;margin-bottom:12px;display:block;opacity:.3"></i>
    No referrals yet. Share your link to get started!
  </div>
  <?php else: ?>
  <table>
    <thead><tr><th>User</th><th>Rank</th><th>Initial Deposit</th><th>Status</th><th>Joined</th></tr></thead>
    <tbody>
    <?php foreach($refs as $r): ?>
    <tr>
      <td>
        <div style="font-weight:600"><?=e($r->first_name.' '.$r->last_name)?></div>
        <div style="font-size:12px;color:var(--fg3)"><?=e($r->email)?></div>
      </td>
      <td>
        <?php if($r->current_rank > 0): ?>
          <span class="rank-chip">Rank <?=$r->current_rank?></span>
        <?php else: ?>
          <span style="color:var(--fg3);font-size:12px">Unranked</span>
        <?php endif; ?>
      </td>
      <td><?=$r->initial_deposit > 0 ? money((float)$r->initial_deposit) : '<span style="color:var(--fg3)">—</span>'?></td>
      <td><?=badge($r->is_active ? 'active' : 'inactive')?></td>
      <td style="color:var(--fg3);font-size:12px;white-space:nowrap"><?=ago($r->joined_at)?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<!-- Recent link sessions -->
<?php if(!empty($sessions)): ?>
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa fa-mouse-pointer" style="margin-right:8px;color:var(--sky)"></i>Recent Link Activity</h3>
  </div>
  <table>
    <thead><tr><th>Date</th><th>IP</th><th>Converted</th></tr></thead>
    <tbody>
    <?php foreach($sessions as $s): ?>
    <tr>
      <td style="color:var(--fg3);font-size:12px;white-space:nowrap"><?=ago($s->created_at)?></td>
      <td style="font-family:monospace;font-size:12px"><?=e($s->visitor_ip??'—')?></td>
      <td><?=$s->converted ? '<span class="badge badge-success">Yes</span>' : '<span class="badge badge-secondary">No</span>'?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<script>
function copyRefLink() {
  var inp = document.getElementById('refLinkInput');
  inp.select(); inp.setSelectionRange(0, 99999);
  navigator.clipboard.writeText(inp.value).then(function() {
    var btn = document.getElementById('copyBtn');
    btn.innerHTML = '<i class="fa fa-check"></i> Copied!';
    btn.style.background = '#34d399';
    setTimeout(function() {
      btn.innerHTML = '<i class="fa fa-copy"></i> Copy Link';
      btn.style.background = '';
    }, 2200);
  });
}
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
