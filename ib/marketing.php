<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$clientRegUrl = USER_URL.'/register?ib='.urlencode($ib->referral_code).'&utm_source=ib&utm_medium=marketing&utm_campaign='.urlencode($ib->referral_code);
$ibRecruitUrl = IB_URL.'/register?parent='.urlencode($ib->referral_code).'&utm_source=ib&utm_medium=recruit&utm_campaign='.urlencode($ib->referral_code);
$bannerCode     = '<a href="'.htmlspecialchars($clientRegUrl,ENT_QUOTES).'"><img src="http://'.$_SERVER['HTTP_HOST'].'/crm/assets/banner.png" alt="Open a Forex Account" width="728" height="90"></a>';
$emailTemplate  = "Dear Trader,\n\nI wanted to share an exciting opportunity with you.\n\nI'm currently working as an IB partner with a leading Forex broker and I'd love to invite you to join and start trading today.\n\nRegister using my referral link and receive exclusive benefits:\n\n>> {$clientRegUrl} <<\n\nBenefits of joining through my link:\n✓ Competitive spreads and low commissions\n✓ EUR/USD from 0.1 pips\n✓ Fast withdrawals\n✓ 24/7 Support\n✓ Multiple trading platforms\n\nClick the link above to open your account now – it only takes 2 minutes!\n\nBest regards,\n".e($ib->name);

$pageTitle='Marketing Materials'; $pageSection='marketing';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-bullhorn"></i>Marketing Materials</h1>
    <div class="breadcrumb">Tools to grow your client base and sub-IB network</div></div>
</div>

<!-- Referral Links -->
<div class="grid-2" style="gap:16px;margin-bottom:16px">

  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-user-plus"></i>Client Referral Link</h2></div>
    <div class="card-body">
      <p style="font-size:13px;color:var(--muted);margin-bottom:10px">Share this link with traders to register them under your IB account. You'll earn commission on all their trades.</p>
      <div class="form-group">
        <label>Your Referral Code</label>
        <div class="flex-row">
          <input type="text" class="form-control" id="ibCode" value="<?= e($ib->referral_code) ?>" readonly>
          <button class="btn btn-outline" onclick="copy('ibCode',this)"><i class="fa-solid fa-copy"></i></button>
        </div>
      </div>
      <div class="form-group">
        <label>Registration URL</label>
        <div class="flex-row">
          <input type="text" class="form-control" id="clientUrl" value="<?= e($clientRegUrl) ?>" readonly style="font-size:12px;font-family:monospace">
          <button class="btn btn-primary" onclick="copy('clientUrl',this)"><i class="fa-solid fa-copy"></i> Copy</button>
        </div>
      </div>
      <div style="margin-top:10px;padding:10px;background:rgba(108,140,255,0.08);border-radius:6px;border-left:3px solid var(--acc)">
        <div style="font-size:12px;font-weight:600;margin-bottom:4px"><i class="fa-solid fa-circle-info"></i> How it works</div>
        <div style="font-size:12px;color:var(--muted)">When a trader registers via your link, they're linked to your IB account permanently. You earn a per-lot commission on their trading volume.</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-sitemap"></i>Sub-IB Recruitment Link</h2></div>
    <div class="card-body">
      <p style="font-size:13px;color:var(--muted);margin-bottom:10px">Share this link with other IB partners to recruit them under your network. Build a multi-tier IB hierarchy.</p>
      <div class="form-group">
        <label>IB Registration URL</label>
        <div class="flex-row">
          <input type="text" class="form-control" id="ibUrl" value="<?= e($ibRecruitUrl) ?>" readonly style="font-size:12px;font-family:monospace">
          <button class="btn btn-primary" onclick="copy('ibUrl',this)"><i class="fa-solid fa-copy"></i> Copy</button>
        </div>
      </div>
      <div style="margin-top:10px;padding:10px;background:rgba(34,197,94,0.1);border-radius:6px;border-left:3px solid #22c55e">
        <div style="font-size:12px;font-weight:600;margin-bottom:4px"><i class="fa-solid fa-circle-info"></i> Sub-IB Benefits</div>
        <div style="font-size:12px;color:var(--muted)">Sub-IBs you recruit manage their own client base. Track all your sub-IBs and their performance in the <a href="<?= IB_BASE ?>/sub_ibs.php" style="color:var(--acc)">Sub-IB Network</a> section.</div>
      </div>
    </div>
  </div>
</div>

<!-- Email Template -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-envelope"></i>Email Invitation Template</h2></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--muted);margin-bottom:10px">Copy and personalize this email to send to potential clients:</p>
    <div style="position:relative">
      <textarea id="emailTpl" class="form-control" rows="14" readonly style="font-family:monospace;font-size:12px;line-height:1.6;background:var(--bg-card)"><?= htmlspecialchars($emailTemplate,ENT_QUOTES) ?></textarea>
      <button class="btn btn-primary" onclick="copy('emailTpl',this)" style="position:absolute;top:8px;right:8px">
        <i class="fa-solid fa-copy"></i> Copy Email
      </button>
    </div>
  </div>
</div>

<!-- Banner Code -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-image"></i>Website Banner Code</h2></div>
  <div class="card-body">
    <p style="font-size:13px;color:var(--muted);margin-bottom:10px">Embed this HTML snippet on your website or blog:</p>
    <div style="position:relative">
      <textarea id="bannerCode" class="form-control" rows="3" readonly style="font-family:monospace;font-size:12px;background:var(--bg-card)"><?= htmlspecialchars($bannerCode,ENT_QUOTES) ?></textarea>
      <button class="btn btn-outline" onclick="copy('bannerCode',this)" style="position:absolute;top:8px;right:8px">
        <i class="fa-solid fa-copy"></i> Copy
      </button>
    </div>
    <p style="font-size:11px;color:var(--muted);margin-top:8px"><i class="fa-solid fa-circle-info"></i> Replace the image path with your own banner image URL. Standard sizes: 728×90 (Leaderboard), 300×250 (Medium Rectangle), 160×600 (Wide Skyscraper)</p>
  </div>
</div>

<!-- Tips -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-lightbulb"></i>IB Best Practices</h2></div>
  <div class="card-body">
    <div class="grid-3" style="gap:16px">
      <div style="padding:16px;background:var(--glass);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:20px;margin-bottom:8px"><i class="fa-solid fa-users" style="color:var(--acc)"></i></div>
        <div style="font-weight:600;margin-bottom:6px">Build Your Network</div>
        <ul style="font-size:12px;color:var(--muted);line-height:1.8;padding-left:16px">
          <li>Join forex trading groups and forums</li>
          <li>Create educational content on YouTube/TikTok</li>
          <li>Build a trading blog or website</li>
          <li>Host local trading workshops</li>
          <li>Leverage social media (Twitter, Telegram)</li>
        </ul>
      </div>
      <div style="padding:16px;background:var(--glass);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:20px;margin-bottom:8px"><i class="fa-solid fa-chart-line" style="color:#22c55e"></i></div>
        <div style="font-weight:600;margin-bottom:6px">Retain Clients</div>
        <ul style="font-size:12px;color:var(--muted);line-height:1.8;padding-left:16px">
          <li>Provide regular market analysis</li>
          <li>Send weekly/monthly trading signals</li>
          <li>Offer one-on-one trading mentorship</li>
          <li>Build a private Telegram/Discord group</li>
          <li>Follow up with inactive clients</li>
        </ul>
      </div>
      <div style="padding:16px;background:var(--glass);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:20px;margin-bottom:8px"><i class="fa-solid fa-money-bills" style="color:#f59e0b"></i></div>
        <div style="font-weight:600;margin-bottom:6px">Maximise Commissions</div>
        <ul style="font-size:12px;color:var(--muted);line-height:1.8;padding-left:16px">
          <li>Recruit active traders, not just any client</li>
          <li>Help clients fund higher volumes </li>
          <li>Recruit sub-IBs to earn from their network</li>
          <li>Focus on serious traders with larger accounts</li>
          <li>Help clients with deposit/withdrawal issues fast</li>
        </ul>
      </div>
    </div>
  </div>
</div>

<!-- QR Code Card -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-qrcode"></i>QR Codes — Scan to Register</h2></div>
  <div style="padding:20px">
    <p style="font-size:13px;color:var(--muted);margin-bottom:16px">Print or share QR codes for quick registration — perfect for business cards, events, and social media stories.</p>
    <div style="display:flex;gap:24px;flex-wrap:wrap;justify-content:flex-start;align-items:flex-start">
      <div style="text-align:center">
        <div style="font-size:12px;font-weight:700;color:var(--fg2);margin-bottom:10px;text-transform:uppercase;letter-spacing:.6px">Client Registration</div>
        <div id="mktg-qr-client" style="background:#fff;padding:10px;border-radius:10px;display:inline-block;box-shadow:0 2px 10px rgba(0,0,0,.12)"></div>
        <div style="margin-top:10px;display:flex;gap:8px;justify-content:center">
          <button onclick="dlQR('mktg-qr-client','client-qr')" class="btn btn-sm btn-outline"><i class="fa-solid fa-download"></i> PNG</button>
          <button onclick="copy('mktg-client-url',this)" class="btn btn-sm btn-primary"><i class="fa-solid fa-copy"></i> Link</button>
          <input type="hidden" id="mktg-client-url" value="<?= e($clientRegUrl) ?>">
        </div>
      </div>
      <div style="text-align:center">
        <div style="font-size:12px;font-weight:700;color:var(--fg2);margin-bottom:10px;text-transform:uppercase;letter-spacing:.6px">IB Recruitment</div>
        <div id="mktg-qr-ib" style="background:#fff;padding:10px;border-radius:10px;display:inline-block;box-shadow:0 2px 10px rgba(0,0,0,.12)"></div>
        <div style="margin-top:10px;display:flex;gap:8px;justify-content:center">
          <button onclick="dlQR('mktg-qr-ib','ib-qr')" class="btn btn-sm btn-outline"><i class="fa-solid fa-download"></i> PNG</button>
          <button onclick="copy('mktg-ib-url',this)" class="btn btn-sm btn-primary"><i class="fa-solid fa-copy"></i> Link</button>
          <input type="hidden" id="mktg-ib-url" value="<?= e($ibRecruitUrl) ?>">
        </div>
      </div>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function copy(id,btn){
  var el=document.getElementById(id);
  var val = el.tagName === 'TEXTAREA' || el.tagName === 'INPUT' ? el.value : el.textContent;
  navigator.clipboard.writeText(val).then(function(){
    var orig=btn.innerHTML;btn.innerHTML='<i class="fa-solid fa-check"></i> Copied!';
    setTimeout(function(){btn.innerHTML=orig;},2000);
  });
}

new QRCode(document.getElementById('mktg-qr-client'), {
  text: <?= json_encode($clientRegUrl) ?>, width:160, height:160,
  colorDark:'#1c2444', colorLight:'#ffffff', correctLevel: QRCode.CorrectLevel.H
});
new QRCode(document.getElementById('mktg-qr-ib'), {
  text: <?= json_encode($ibRecruitUrl) ?>, width:160, height:160,
  colorDark:'#1c2444', colorLight:'#ffffff', correctLevel: QRCode.CorrectLevel.H
});

function dlQR(id, name) {
  var c = document.getElementById(id);
  var canvas = c.querySelector('canvas');
  var img = c.querySelector('img');
  var a = document.createElement('a');
  a.download = name + '.png';
  if (canvas) { a.href = canvas.toDataURL('image/png'); }
  else if (img) { a.href = img.src; }
  else return;
  a.click();
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
