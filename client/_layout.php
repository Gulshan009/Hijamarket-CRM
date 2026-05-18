<?php
// $pageTitle, $pageSection, $content, $client must be defined before including this
$unread = isset($client) ? unread('client',(int)$client->id) : 0;
$brand  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= e($pageTitle??'Portal') ?> — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head>
<body<?php if(!empty($_SESSION['crm_impersonating_admin_id'])) echo ' class="impersonating"'; ?>>
<?php if(!empty($_SESSION['crm_impersonating_admin_id'])): ?>
<div class="impersonation-bar">
  <span><i class="fa-solid fa-user-lock"></i> <strong>Admin Mode:</strong> Viewing as client <strong><?= e(($client->first_name??'').' '.($client->last_name??'')) ?></strong></span>
  <a href="<?= ADMIN_URL ?>/end_impersonation"><i class="fa-solid fa-arrow-left"></i> Return to Admin</a>
</div>
<?php endif; ?>
<aside class="sidebar" id="sidebar">
  <div class="sidebar-header">
    <a class="brand" href="<?= USER_BASE ?>/index"><i class="fa-solid fa-chart-pie"></i><span><?= e($brand) ?></span></a>
    <button class="toggle-btn" id="sidebar-toggle" onclick="sidebar()" title="Collapse sidebar"><i class="fa-solid fa-chevron-left"></i></button>
  </div>
  <nav class="sidebar-nav">
    <a href="<?= USER_BASE ?>/index"           class="nav-item <?= ($pageSection??'')==='home'?'active':'' ?>" title="Dashboard"><i class="fa-solid fa-gauge"></i><span class="nav-label">Dashboard</span></a>
    <a href="<?= USER_BASE ?>/deposit"         class="nav-item <?= ($pageSection??'')==='deposit'?'active':'' ?>" title="Deposit"><i class="fa-solid fa-download"></i><span class="nav-label">Deposit</span></a>
    <a href="<?= USER_BASE ?>/withdrawal"      class="nav-item <?= ($pageSection??'')==='withdrawal'?'active':'' ?>" title="Withdraw"><i class="fa-solid fa-upload"></i><span class="nav-label">Withdraw</span></a>
    <a href="<?= USER_BASE ?>/transactions"    class="nav-item <?= ($pageSection??'')==='transactions'?'active':'' ?>" title="Transactions"><i class="fa-solid fa-clock-rotate-left"></i><span class="nav-label">Transactions</span></a>
    <a href="<?= USER_BASE ?>/statement"       class="nav-item <?= ($pageSection??'')==='statement'?'active':'' ?>" title="Statement"><i class="fa-solid fa-file-invoice-dollar"></i><span class="nav-label">Statement</span></a>
    <a href="<?= USER_BASE ?>/trading_history" class="nav-item <?= ($pageSection??'')==='trading_history'?'active':'' ?>" title="Trading History"><i class="fa-solid fa-chart-line"></i><span class="nav-label">Trading History</span></a>
    <a href="<?= USER_BASE ?>/ct_leaderboard" class="nav-item <?= ($pageSection??'')==='ct_leaderboard'?'active':'' ?>" title="Leaderboard">
      <i class="fa-solid fa-trophy"></i><span class="nav-label">Leaderboard</span>
    </a>
    <a href="<?= USER_BASE ?>/copy_trading"    class="nav-item <?= in_array($pageSection??'',['copy_trading','copy_status'])?'active':'' ?>" title="My Subscriptions">
      <i class="fa-solid fa-code-fork" style="transform:rotate(90deg)"></i>
      <span class="nav-label">My Copy Trading</span>
    </a>
    <a href="<?= USER_BASE ?>/trading_accounts" class="nav-item <?= ($pageSection??'')==='trading_accounts'?'active':'' ?>" title="Trading Accounts"><i class="fa-solid fa-chart-column"></i><span class="nav-label">Trading Accounts</span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= USER_BASE ?>/mt5_password"    class="nav-item <?= ($pageSection??'')==='mt5_password'?'active':'' ?>" title="MT5 Password"><i class="fa-solid fa-key"></i><span class="nav-label">MT5 Password</span></a>
    <a href="<?= USER_BASE ?>/leverage_request" class="nav-item <?= ($pageSection??'')==='leverage_request'?'active':'' ?>" title="Change Leverage"><?php $pendLev=(int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE client_id=? AND status='pending'",[$client->id??0]); ?><i class="fa-solid fa-sliders"></i><span class="nav-label">Change Leverage<?php if($pendLev): ?> <span class="nav-badge"><?= $pendLev ?></span><?php endif; ?></span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= USER_BASE ?>/notifications"   class="nav-item <?= ($pageSection??'')==='notifications'?'active':'' ?>" title="Notifications"><i class="fa-solid fa-bell"></i><span class="nav-label">Notifications<?php if($unread): ?> <span class="nav-badge"><?= $unread ?></span><?php endif; ?></span></a>
    <a href="<?= USER_BASE ?>/profile"         class="nav-item <?= ($pageSection??'')==='profile'?'active':'' ?>" title="Profile"><i class="fa-solid fa-user-gear"></i><span class="nav-label">Profile</span></a>
    <a href="<?= USER_BASE ?>/documents"       class="nav-item <?= ($pageSection??'')==='documents'?'active':'' ?>" title="KYC Documents"><i class="fa-solid fa-id-card"></i><span class="nav-label">KYC Documents</span></a>
    <a href="<?= USER_BASE ?>/support"         class="nav-item <?= ($pageSection??'')==='support'?'active':'' ?>" title="Support"><i class="fa-solid fa-headset"></i><span class="nav-label">Support</span></a>
    <a href="<?= USER_BASE ?>/contests"        class="nav-item <?= ($pageSection??'')==='contests'?'active':'' ?>" title="Contests"><i class="fa-solid fa-trophy"></i><span class="nav-label">Contests</span></a>
    <a href="<?= USER_BASE ?>/statement_pdf"   class="nav-item <?= ($pageSection??'')==='statement'?'active':'' ?>" title="Statement"><i class="fa-solid fa-file-invoice"></i><span class="nav-label">Statement</span></a>
    <div class="sidebar-sep"></div>
    <?php if(dbVal("SELECT value FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1", []) !== '0'): ?>
    <a href="/mlm/user/" class="nav-item" title="Auro Network" style="color:#a78bfa"><i class="fa-solid fa-diagram-project" style="color:#a78bfa"></i><span class="nav-label" style="color:#a78bfa;font-weight:600">Auro Network</span></a>
    <?php endif; ?>
    <?php
    // Show PrimeX link only when portal is enabled (check primex_rank.px_settings directly)
    $_pxOn = '1';
    try { $_pxOn = (string)(dbVal("SELECT setting_value FROM primex_rank.px_settings WHERE setting_key='primex_enabled' LIMIT 1") ?? '1'); } catch(Throwable $e) {}
    if($_pxOn !== '0'):
    ?>
    <a href="/primex/user/" class="nav-item <?= ($pageSection??'')==='px_home'?'active':'' ?>" title="PrimeX Ranks" style="color:#f59e0b"><i class="fa-solid fa-crown" style="color:#f59e0b"></i><span class="nav-label" style="color:#f59e0b;font-weight:600">PrimeX Ranks</span></a>
    <?php endif; ?>
    <div class="sidebar-sep"></div>
    <?php
    $_navIb = isset($client) ? dbRow("SELECT id,status FROM crm_ibs WHERE (client_id=? AND client_id>0) OR (client_id=0 AND email=?) ORDER BY FIELD(status,'active','pending','suspended') LIMIT 1", [$client->id ?? 0, $client->email ?? '']) : null;
    ?>
    <?php if($_navIb && $_navIb->status==='active'): ?>
    <a href="<?= USER_BASE ?>/ib_portal_access" class="nav-item" title="IB Portal" style="color:#e09028"><i class="fa-solid fa-handshake" style="color:#e09028"></i><span class="nav-label" style="color:#e09028;font-weight:600">IB Portal</span></a>
    <?php else: ?>
    <a href="<?= USER_BASE ?>/ib_apply" class="nav-item <?= ($pageSection??'')==='ib_apply'?'active':'' ?>" title="Become an IB"><i class="fa-solid fa-handshake"></i><span class="nav-label">Become an IB</span></a>
    <?php endif; ?>
  </nav>
  <div class="sidebar-footer">
    <a href="<?= USER_BASE ?>/logout" class="logout-btn" title="Sign Out"><i class="fa-solid fa-right-from-bracket"></i><span class="nav-label">Sign Out</span></a>
  </div>
</aside>
<div class="main-wrapper" id="main-wrapper">
  <header class="topbar">
    <div class="top-bar-left">
      <button class="mobile-menu-btn" onclick="mobileSidebar()" aria-label="Toggle menu"><i class="fa-solid fa-bars"></i></button>
      <span class="top-bar-title"><?= e($pageTitle??'Portal') ?></span>
    </div>
    <div class="topbar-right">
      <a href="<?= USER_BASE ?>/deposit" class="notif-btn" title="Deposit" style="color:var(--green)">
        <i class="fa-solid fa-download"></i>
      </a>
      <a href="<?= USER_BASE ?>/withdrawal" class="notif-btn" title="Withdraw" style="color:var(--ora)">
        <i class="fa-solid fa-upload"></i>
      </a>
      <a href="<?= USER_BASE ?>/notifications" class="notif-btn" title="Notifications" style="position:relative">
        <i class="fa-solid fa-bell"></i>
        <?php if($unread>0): ?><span class="notif-dot"></span><?php endif; ?>
      </a>
      <a href="<?= USER_BASE ?>/support" class="notif-btn" title="Support">
        <i class="fa-solid fa-headset"></i>
      </a>
      <button type="button" class="theme-switcher-btn" onclick="toggleThemeMenu(this)" title="Switch color theme">
        <i class="fa-solid fa-palette"></i> Theme
      </button>
      <div class="user-chip">
        <i class="fa-solid fa-circle-user"></i>
        <span><?= e(($client->first_name??'').' '.($client->last_name??'')) ?></span>
        <?php if(isset($client) && $client->mt5_login):
        $_acctCount = count(getClientAccounts($client->id));
      ?><small style="color:var(--fg2);font-weight:400">MT5: <?= $client->mt5_login ?><?= $_acctCount>1?' +'.($_acctCount-1):'' ?></small><?php endif; ?>
      </div>
    </div>
  </header>
  <main class="page-content">
    <?php
    $_banners = getActiveBanners('clients');
    if ($_banners): ?>
    <div id="promo-banners" style="margin-bottom:16px">
      <?php foreach($_banners as $_b): ?>
      <div class="promo-banner-wrap" id="promo-<?= (int)$_b->id ?>"
        style="position:relative;border-radius:10px;overflow:hidden;margin-bottom:10px;box-shadow:0 2px 12px rgba(0,0,0,.18)">
        <?php if($_b->link_url && preg_match('#^https?://#i',$_b->link_url)): ?>
          <a href="<?= e($_b->link_url) ?>" target="_blank" rel="noopener noreferrer">
            <img src="<?= e($_b->image_url) ?>" alt="<?= e($_b->title) ?>" loading="lazy"
              style="width:100%;display:block;max-height:200px;object-fit:cover">
          </a>
        <?php else: ?>
          <img src="<?= e($_b->image_url) ?>" alt="<?= e($_b->title) ?>" loading="lazy"
            style="width:100%;display:block;max-height:200px;object-fit:cover">
        <?php endif; ?>
        <button onclick="dismissBanner(<?= (int)$_b->id ?>)"
          style="position:absolute;top:8px;right:8px;background:rgba(0,0,0,.55);color:#fff;border:none;border-radius:50%;width:26px;height:26px;cursor:pointer;font-size:14px;line-height:1;display:flex;align-items:center;justify-content:center"
          title="Dismiss">&times;</button>
      </div>
      <?php endforeach; ?>
    </div>
    <script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
    function dismissBanner(id) {
      const el = document.getElementById('promo-'+id);
      if (el) el.style.display='none';
      try { const d=JSON.parse(sessionStorage.getItem('dismissed_banners')||'[]'); d.push(id); sessionStorage.setItem('dismissed_banners',JSON.stringify(d)); } catch(e){}
    }
    try {
      const d = JSON.parse(sessionStorage.getItem('dismissed_banners')||'[]');
      d.forEach(id=>{ const el=document.getElementById('promo-'+id); if(el) el.style.display='none'; });
    } catch(e){}
    </script>
    <?php endif; ?>
    <div class="container"><?= $content ?></div>
  </main>
</div>
<?php
// ── Live Chat Widget ─────────────────────────────────────────────────────────
if (setting('live_chat_enabled','1') === '1' && isset($client)):
    $_chatGreeting = setting('live_chat_greeting','Hi! How can we help you today?');
    $_chatOffline  = setting('live_chat_offline_msg','We are offline right now. Leave a message.');
    // Get or create active session
    $_chatSess = null;
    try { $_chatSess = dbRow("SELECT * FROM crm_chat_sessions WHERE client_id=? AND status IN ('waiting','active') ORDER BY started_at DESC LIMIT 1", [$client->id]); } catch(\Throwable $e){}
?>
<div id="chat-widget" style="position:fixed;bottom:<?= (setting('support_whatsapp') && setting('show_whatsapp_button','1')==='1') ? '90' : '24' ?>px;right:24px;z-index:9998;font-family:Inter,sans-serif">
  <!-- Chat toggle button -->
  <button id="chat-toggle-btn" onclick="toggleChat()"
    style="width:52px;height:52px;border-radius:50%;background:var(--acc);border:none;color:#fff;font-size:20px;cursor:pointer;box-shadow:0 4px 20px rgba(37,99,235,.45);display:flex;align-items:center;justify-content:center;transition:all .2s;position:relative">
    <i class="fa-solid fa-comments" id="chat-icon-open"></i>
    <i class="fa-solid fa-xmark" id="chat-icon-close" style="display:none"></i>
    <span id="chat-unread-badge" style="display:none;position:absolute;top:0;right:0;background:var(--red);color:#fff;font-size:9px;font-weight:700;width:18px;height:18px;border-radius:50%;align-items:center;justify-content:center"></span>
  </button>

  <!-- Chat panel -->
  <div id="chat-panel" style="display:none;position:absolute;bottom:64px;right:0;width:320px;background:var(--glass);backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);border-radius:16px;box-shadow:var(--sh-lg);overflow:hidden">
    <!-- Header -->
    <div style="background:var(--acc);padding:14px 16px;color:#fff">
      <div style="font-weight:700;font-size:14px"><?= e(setting('brand_name',CRM_BRAND)) ?> Support</div>
      <div style="font-size:11px;opacity:.85;margin-top:2px">
        <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#4ade80;margin-right:4px;box-shadow:0 0 6px #4ade80"></span>
        Online — typically replies in minutes
      </div>
    </div>
    <!-- Messages -->
    <div id="chat-msg-area" style="height:240px;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:10px;background:var(--bg)">
      <div style="background:var(--glass);border:1px solid var(--glass-bor);border-radius:12px 12px 12px 0;padding:10px 14px;font-size:13px;max-width:85%;color:var(--fg)">
        <div style="font-size:10px;color:var(--fg2);margin-bottom:4px;font-weight:700">Support</div>
        <?= e($_chatGreeting) ?>
      </div>
    </div>
    <!-- Input -->
    <div style="padding:10px;border-top:1px solid var(--glass-bor);background:var(--glass);display:flex;gap:8px">
      <input type="text" id="chat-msg-input" placeholder="Type a message…" maxlength="1000"
        style="flex:1;padding:8px 12px;border:1px solid var(--glass-bor);border-radius:20px;background:var(--inp);color:var(--fg);font-size:13px;font-family:inherit;outline:none"
        onkeydown="if(event.key==='Enter'){sendChatMsg();event.preventDefault()}">
      <button onclick="sendChatMsg()" style="background:var(--acc);border:none;color:#fff;width:36px;height:36px;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0">
        <i class="fa-solid fa-paper-plane" style="font-size:13px"></i>
      </button>
    </div>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
(function(){
var chatOpen = false;
var sessionId = <?= $_chatSess ? (int)$_chatSess->id : 'null' ?>;
var lastMsgId = 0;
var pollTimer = null;
var csrf = '<?= csrf_token() ?>';
var clientId = <?= (int)($client->id ?? 0) ?>;

window.toggleChat = function() {
  chatOpen = !chatOpen;
  document.getElementById('chat-panel').style.display = chatOpen ? 'block' : 'none';
  document.getElementById('chat-icon-open').style.display = chatOpen ? 'none' : 'block';
  document.getElementById('chat-icon-close').style.display = chatOpen ? 'block' : 'none';
  if (chatOpen) {
    if (!sessionId) openSession();
    else { fetchMsgs(); if (!pollTimer) pollTimer = setInterval(fetchMsgs, 4000); }
    document.getElementById('chat-msg-input').focus();
  } else {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }
};

function openSession() {
  var fd = new FormData();
  fd.set('action','open_chat'); fd.set('_csrf',csrf);
  fetch('<?= USER_BASE ?>/ajax_chat',{method:'POST',body:fd})
    .then(r=>r.json()).then(d=>{
      if (d.session_id) { sessionId = d.session_id; fetchMsgs(); pollTimer = setInterval(fetchMsgs, 4000); }
    }).catch(()=>{});
}

function fetchMsgs() {
  if (!sessionId) return;
  var fd = new FormData();
  fd.set('action','get_messages'); fd.set('session_id',sessionId); fd.set('last_id',lastMsgId); fd.set('_csrf',csrf);
  fetch('<?= USER_BASE ?>/ajax_chat',{method:'POST',body:fd})
    .then(r=>r.json()).then(d=>{
      if (!d.messages) return;
      var area = document.getElementById('chat-msg-area');
      d.messages.forEach(m=>{
        lastMsgId = Math.max(lastMsgId, m.id);
        var isAdmin = m.sender_type !== 'client';
        var div = document.createElement('div');
        div.style.cssText = 'display:flex;justify-content:'+(isAdmin?'flex-start':'flex-end');
        div.innerHTML = '<div style="background:'+(isAdmin?'var(--glass)':'var(--acc-g)')+
          ';border:1px solid '+(isAdmin?'var(--glass-bor)':'var(--bor-acc)')+
          ';border-radius:'+(isAdmin?'12px 12px 12px 0':'12px 12px 0 12px')+
          ';padding:8px 12px;max-width:82%;font-size:13px;color:var(--fg)">'+
          (isAdmin?'<div style="font-size:10px;font-weight:700;color:var(--fg2);margin-bottom:3px">Support</div>':'')+
          m.message.replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\n/g,'<br>')+'</div>';
        area.appendChild(div);
      });
      if (d.messages.length) area.scrollTop = area.scrollHeight;
      // Badge
      var unread = d.unread || 0;
      var badge = document.getElementById('chat-unread-badge');
      badge.style.display = (unread > 0 && !chatOpen) ? 'flex' : 'none';
      badge.textContent = unread;
    }).catch(()=>{});
}

window.sendChatMsg = function() {
  var input = document.getElementById('chat-msg-input');
  var msg = input.value.trim();
  if (!msg) return;
  input.value = '';
  if (!sessionId) { openSession(); return; }
  var fd = new FormData();
  fd.set('action','send_message'); fd.set('session_id',sessionId); fd.set('message',msg); fd.set('_csrf',csrf);
  var area = document.getElementById('chat-msg-area');
  var div = document.createElement('div');
  div.style.cssText = 'display:flex;justify-content:flex-end';
  div.innerHTML = '<div style="background:var(--acc-g);border:1px solid var(--bor-acc);border-radius:12px 12px 0 12px;padding:8px 12px;max-width:82%;font-size:13px;color:var(--fg)">'+msg.replace(/</g,'&lt;')+'</div>';
  area.appendChild(div);
  area.scrollTop = area.scrollHeight;
  fetch('<?= USER_BASE ?>/ajax_chat',{method:'POST',body:fd}).then(()=>fetchMsgs()).catch(()=>{});
};
})();
</script>
<?php endif; ?>

<?php
$_waNum = setting('support_whatsapp');
$_waShow = setting('show_whatsapp_button','1');
if ($_waNum && $_waShow==='1'):
  $_waLink = 'https://wa.me/'.ltrim(preg_replace('/[^0-9+]/','',$_waNum),'+');
?>
<a href="<?= e($_waLink) ?>" target="_blank" rel="noopener noreferrer"
   title="Chat with us on WhatsApp"
   style="position:fixed;bottom:24px;right:24px;z-index:9999;width:56px;height:56px;background:#25D366;border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 20px rgba(37,211,102,.45);text-decoration:none;transition:transform .2s,box-shadow .2s"
   onmouseover="this.style.transform='scale(1.12)';this.style.boxShadow='0 6px 28px rgba(37,211,102,.6)'"
   onmouseout="this.style.transform='scale(1)';this.style.boxShadow='0 4px 20px rgba(37,211,102,.45)'">
  <i class="fa-brands fa-whatsapp" style="font-size:28px;color:#fff;line-height:1"></i>
</a>
<?php endif; ?>
</body></html>
