<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$regUrl    = USER_URL."/register?ref={$ib->referral_code}&utm_source=ib&utm_medium=referral&utm_campaign=".urlencode($ib->referral_code);
$regUrlClean = USER_URL."/register?ref={$ib->referral_code}"; // without UTM for display
$ibRecruitUrl = IB_URL."/register?parent={$ib->referral_code}&utm_source=ib&utm_medium=recruit&utm_campaign=".urlencode($ib->referral_code);

$pageTitle='Referral Links'; $pageSection='links';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-link"></i>Referral Links</h1></div></div>

<div class="grid-2col">

<!-- Referral Code & URL -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-share-nodes"></i>Your Referral Details</h2></div>

  <div style="text-align:center;padding:24px">
    <div style="font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:1px;color:var(--fg2);margin-bottom:10px">Referral Code</div>
    <div style="font-size:42px;font-weight:800;color:var(--acc);letter-spacing:4px;font-family:monospace"><?= e($ib->referral_code) ?></div>

  </div>

  <div style="padding:0 16px">
    <div style="margin-bottom:16px">
      <label class="form-label">Registration Link</label>
      <div style="display:flex;gap:8px">
        <input type="text" id="reg-link" class="form-control" value="<?= e($regUrl) ?>" readonly style="font-size:12px">
        <button onclick="copyLink('reg-link')" class="btn btn-outline" style="white-space:nowrap"><i class="fa-solid fa-copy"></i> Copy</button>
      </div>
    </div>
  </div>

  <div style="padding:0 16px 16px">
    <div style="background:var(--bg2);padding:14px;border-radius:8px">
      <div style="font-size:12px;font-weight:600;margin-bottom:8px;color:var(--fg2)">SHARE THIS LINK</div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="https://t.me/share/url?url=<?= urlencode($regUrl) ?>&text=<?= urlencode('Join '.(dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'")?: 'ForexCRM').' and start trading today!') ?>" target="_blank" class="btn btn-outline" style="font-size:13px"><i class="fa-brands fa-telegram"></i> Telegram</a>
        <a href="https://wa.me/?text=<?= urlencode('Start trading with '.($regUrl)) ?>" target="_blank" class="btn btn-outline" style="font-size:13px"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
        <a href="mailto:?subject=Join+<?= urlencode(dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'")?: 'ForexCRM') ?>&body=<?= urlencode('Register here: '.$regUrl) ?>" class="btn btn-outline" style="font-size:13px"><i class="fa-solid fa-envelope"></i> Email</a>
      </div>
    </div>
  </div>
</div>

<!-- How It Works -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-circle-question"></i>How It Works</h2></div>
  <div style="padding:16px">
    <div style="display:flex;flex-direction:column;gap:16px">
      <?php
      $steps = [
        ['fa-share-nodes','Share Your Link','Share your unique registration link with potential clients via social media, email, or messaging apps.'],
        ['fa-user-plus','Client Registers','When a client registers using your link or referral code, they are automatically linked to your IB account.'],
        ['fa-download','Client Deposits','When the client makes a deposit and it gets approved, your commission is automatically calculated.'],
        ['fa-chart-line','Earn Commission','You earn a per-lot commission on every qualifying trade from your referred clients.'],
        ['fa-money-bill-transfer','Withdraw Earnings','Once you have earned commissions, you can request a payout to your preferred payment method.'],
      ];
      foreach($steps as $i=>[$icon,$title,$desc]): ?>
      <div style="display:flex;gap:14px;align-items:flex-start">
        <div style="width:40px;height:40px;border-radius:50%;background:var(--acc);display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:16px;color:#fff">
          <i class="fa-solid fa-<?= $icon ?>"></i>
        </div>
        <div>
          <div style="font-weight:600;font-size:14px;margin-bottom:2px"><?= e($title) ?></div>
          <div style="font-size:12px;color:var(--fg2)"><?= e($desc) ?></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <div style="background:var(--bg2);padding:14px;border-radius:8px;margin-top:18px">
      <div style="font-size:13px;font-weight:600;margin-bottom:6px">Your Stats</div>
      <div class="grid-form-2" style="font-size:12px">
        <div>Total Clients: <strong><?= dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?",[$ib->id]) ?></strong></div>
        <div>Active Clients: <strong><?= dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=? AND status='active'",[$ib->id]) ?></strong></div>
        <div>Total Earned: <strong style="color:var(--green)"><?= money((float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$ib->id])) ?></strong></div>
      </div>
    </div>
  </div>
</div>

<!-- QR Code Section -->
<div class="card" style="margin-top:0">
  <div class="card-header"><h2><i class="fa-solid fa-qrcode"></i>QR Code</h2></div>
  <div style="padding:20px;text-align:center">
    <p style="font-size:13px;color:var(--fg2);margin-bottom:16px">Share your QR code for easy mobile sign-ups. Clients scan it to open your registration link instantly.</p>
    <div style="display:flex;gap:20px;justify-content:center;flex-wrap:wrap;align-items:flex-start">
      <div>
        <div style="font-size:12px;font-weight:600;color:var(--fg2);margin-bottom:8px;text-transform:uppercase;letter-spacing:.5px">Client Registration QR</div>
        <div id="qr-client" style="background:#fff;padding:12px;border-radius:12px;display:inline-block;box-shadow:0 2px 12px rgba(0,0,0,.12)"></div>
        <div style="margin-top:10px">
          <button onclick="downloadQR('qr-client','client-referral-qr')" class="btn btn-outline btn-sm"><i class="fa-solid fa-download"></i> Download PNG</button>
        </div>
      </div>
      <div>
        <div style="font-size:12px;font-weight:600;color:var(--fg2);margin-bottom:8px;text-transform:uppercase;letter-spacing:.5px">IB Recruitment QR</div>
        <div id="qr-ib" style="background:#fff;padding:12px;border-radius:12px;display:inline-block;box-shadow:0 2px 12px rgba(0,0,0,.12)"></div>
        <div style="margin-top:10px">
          <button onclick="downloadQR('qr-ib','ib-recruit-qr')" class="btn btn-outline btn-sm"><i class="fa-solid fa-download"></i> Download PNG</button>
        </div>
      </div>
    </div>
    <div style="margin-top:16px;font-size:12px;color:var(--fg2)">
      <i class="fa-solid fa-info-circle"></i> Print these QR codes on business cards, brochures, or display at events.
    </div>
  </div>
</div>

</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function copyLink(id) {
    var el = document.getElementById(id);
    el.select(); el.setSelectionRange(0,99999);
    try { document.execCommand('copy'); } catch(e) { navigator.clipboard.writeText(el.value); }
    toast('Link copied!','success');
}

// Generate QR codes
var clientUrl = <?= json_encode($regUrl) ?>;
var ibUrl     = <?= json_encode($ibRecruitUrl) ?>;

new QRCode(document.getElementById('qr-client'), {
  text: clientUrl, width: 180, height: 180,
  colorDark: '#1c2444', colorLight: '#ffffff',
  correctLevel: QRCode.CorrectLevel.H
});
new QRCode(document.getElementById('qr-ib'), {
  text: ibUrl, width: 180, height: 180,
  colorDark: '#1c2444', colorLight: '#ffffff',
  correctLevel: QRCode.CorrectLevel.H
});

function downloadQR(containerId, filename) {
  var container = document.getElementById(containerId);
  var canvas = container.querySelector('canvas');
  if (!canvas) {
    // QRCode may render as img first
    var img = container.querySelector('img');
    if (img) {
      var a = document.createElement('a');
      a.href = img.src;
      a.download = filename + '.png';
      a.click();
    }
    return;
  }
  var a = document.createElement('a');
  a.href = canvas.toDataURL('image/png');
  a.download = filename + '.png';
  a.click();
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
