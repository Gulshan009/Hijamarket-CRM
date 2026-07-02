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
    <a href="<?= USER_BASE ?>/index" class="nav-item <?= ($pageSection??'')==='home'?'active':'' ?>" title="Dashboard"><i class="fa-solid fa-gauge"></i><span class="nav-label">Dashboard</span></a>

    <div class="section-title">Funds</div>
    <a href="<?= USER_BASE ?>/deposit"           class="nav-item <?= ($pageSection??'')==='deposit'?'active':'' ?>" title="Deposit"><i class="fa-solid fa-download"></i><span class="nav-label">Deposit</span></a>
    <a href="<?= USER_BASE ?>/wallet"            class="nav-item <?= ($pageSection??'')==='wallet'?'active':'' ?>" title="My Wallet"><?php try { $_wBal=(float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?",[$client->id??0])??0); } catch(\Throwable $_e){$_wBal=0;} ?><i class="fa-solid fa-wallet"></i><span class="nav-label">My Wallet<?php if($_wBal>0): ?> <span class="nav-badge" style="background:#10b981">$<?= number_format($_wBal,2) ?></span><?php endif; ?></span></a>
    <a href="<?= USER_BASE ?>/withdrawal"        class="nav-item <?= ($pageSection??'')==='withdrawal'?'active':'' ?>" title="Withdraw"><i class="fa-solid fa-upload"></i><span class="nav-label">Withdraw</span></a>
    <a href="<?= USER_BASE ?>/internal_transfer" class="nav-item <?= ($pageSection??'')==='internal_transfer'?'active':'' ?>" title="Internal Transfer"><i class="fa-solid fa-arrows-left-right"></i><span class="nav-label">Internal Transfer</span></a>
    <a href="<?= USER_BASE ?>/transactions"      class="nav-item <?= ($pageSection??'')==='transactions'?'active':'' ?>" title="Transactions"><i class="fa-solid fa-clock-rotate-left"></i><span class="nav-label">Transactions</span></a>
    <a href="<?= USER_BASE ?>/statement"         class="nav-item <?= ($pageSection??'')==='statement'?'active':'' ?>" title="Statement"><i class="fa-solid fa-file-invoice-dollar"></i><span class="nav-label">Statement</span></a>

    <div class="section-title">Trading</div>
    <a href="<?= USER_BASE ?>/trading_accounts"  class="nav-item <?= ($pageSection??'')==='trading_accounts'?'active':'' ?>" title="Trading Accounts"><i class="fa-solid fa-server"></i><span class="nav-label">Trading Accounts</span></a>
    <a href="<?= USER_BASE ?>/trading_history"   class="nav-item <?= ($pageSection??'')==='trading_history'?'active':'' ?>" title="Trading History"><i class="fa-solid fa-chart-line"></i><span class="nav-label">Trading History</span></a>
    <a href="<?= USER_BASE ?>/performance"       class="nav-item <?= ($pageSection??'')==='performance'?'active':'' ?>" title="Account Performance"><i class="fa-solid fa-chart-area"></i><span class="nav-label">Performance</span></a>
    <a href="<?= USER_BASE ?>/analytics"         class="nav-item <?= ($pageSection??'')==='analytics'?'active':'' ?>" title="My Analytics"><i class="fa-solid fa-chart-column"></i><span class="nav-label">My Analytics</span></a>
    <a href="<?= USER_BASE ?>/copy_trading"      class="nav-item <?= in_array($pageSection??'',['copy_trading','copy_status'])?'active':'' ?>" title="My Subscriptions"><i class="fa-solid fa-code-fork" style="transform:rotate(90deg)"></i><span class="nav-label">My Copy Trading</span></a>
    <a href="<?= USER_BASE ?>/become_master"     class="nav-item <?= ($pageSection??'')==='become_master'?'active':'' ?>" title="Become a Signal Provider"><i class="fa-solid fa-medal"></i><span class="nav-label">Become a Provider</span></a>
    <a href="<?= USER_BASE ?>/ct_leaderboard"    class="nav-item <?= ($pageSection??'')==='ct_leaderboard'?'active':'' ?>" title="Leaderboard"><i class="fa-solid fa-trophy"></i><span class="nav-label">Leaderboard</span></a>

    <div class="section-title">Account</div>
    <a href="<?= USER_BASE ?>/mt5_password"      class="nav-item <?= ($pageSection??'')==='mt5_password'?'active':'' ?>" title="MT5 Password"><i class="fa-solid fa-key"></i><span class="nav-label">MT5 Password</span></a>
    <a href="<?= USER_BASE ?>/leverage_request"  class="nav-item <?= ($pageSection??'')==='leverage_request'?'active':'' ?>" title="Change Leverage"><?php $pendLev=(int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE client_id=? AND status='pending'",[$client->id??0]); ?><i class="fa-solid fa-sliders"></i><span class="nav-label">Change Leverage<?php if($pendLev): ?> <span class="nav-badge"><?= $pendLev ?></span><?php endif; ?></span></a>
    <a href="<?= USER_BASE ?>/islamic_account"   class="nav-item <?= ($pageSection??'')==='islamic_account'?'active':'' ?>" title="Islamic Account"><i class="fa-solid fa-moon"></i><span class="nav-label">Islamic Account</span></a>
    <?php $_pendTest=(int)dbVal("SELECT COUNT(*) FROM crm_accreditation_tests t WHERE t.is_active=1 AND NOT EXISTS(SELECT 1 FROM crm_client_test_results r WHERE r.client_id=? AND r.test_id=t.id AND r.passed=1)",[$client->id??0]) ?? 0; ?>
    <?php if(function_exists('dbVal')): ?><a href="<?= USER_BASE ?>/accreditation" class="nav-item <?= ($pageSection??'')==='accreditation'?'active':'' ?>" title="Accreditation Tests"><i class="fa-solid fa-clipboard-question"></i><span class="nav-label">Tests<?php if($_pendTest): ?> <span class="nav-badge"><?= $_pendTest ?></span><?php endif; ?></span></a><?php endif; ?>

    <div class="section-title">My Profile</div>
    <a href="<?= USER_BASE ?>/profile"           class="nav-item <?= ($pageSection??'')==='profile'?'active':'' ?>" title="Profile"><i class="fa-solid fa-user-gear"></i><span class="nav-label">Profile</span></a>
    <a href="<?= USER_BASE ?>/security"          class="nav-item <?= ($pageSection??'')==='security'?'active':'' ?>" title="Security Settings"><i class="fa-solid fa-shield-halved"></i><span class="nav-label">Security</span></a>
    <a href="<?= USER_BASE ?>/documents"         class="nav-item <?= ($pageSection??'')==='documents'?'active':'' ?>" title="KYC Documents"><i class="fa-solid fa-id-card"></i><span class="nav-label">KYC Documents</span></a>
    <a href="<?= USER_BASE ?>/notifications"     class="nav-item <?= ($pageSection??'')==='notifications'?'active':'' ?>" title="Notifications"><i class="fa-solid fa-bell"></i><span class="nav-label">Notifications<?php if($unread): ?> <span class="nav-badge"><?= $unread ?></span><?php endif; ?></span></a>
    <a href="<?= USER_BASE ?>/referral"          class="nav-item <?= ($pageSection??'')==='referral'?'active':'' ?>" title="Refer a Friend"><i class="fa-solid fa-user-plus"></i><span class="nav-label">Refer a Friend</span></a>

    <div class="section-title">Resources</div>
    <a href="<?= USER_BASE ?>/economic_calendar" class="nav-item <?= ($pageSection??'')==='economic_calendar'?'active':'' ?>" title="Economic Calendar"><i class="fa-solid fa-calendar-days"></i><span class="nav-label">Econ. Calendar</span></a>
    <a href="<?= USER_BASE ?>/news"              class="nav-item <?= ($pageSection??'')==='news'?'active':'' ?>" title="Forex News"><i class="fa-solid fa-newspaper"></i><span class="nav-label">Forex News</span></a>
    <a href="<?= USER_BASE ?>/contests"          class="nav-item <?= ($pageSection??'')==='contests'?'active':'' ?>" title="Contests"><i class="fa-solid fa-ranking-star"></i><span class="nav-label">Contests</span></a>
    <a href="<?= USER_BASE ?>/help"              class="nav-item <?= ($pageSection??'')==='help'?'active':'' ?>" title="Help Center"><i class="fa-solid fa-circle-question"></i><span class="nav-label">Help Center</span></a>
    <a href="<?= USER_BASE ?>/support"           class="nav-item <?= ($pageSection??'')==='support'?'active':'' ?>" title="Support"><i class="fa-solid fa-headset"></i><span class="nav-label">Support</span></a>
    <?php
    $_navIb = isset($client) ? dbRow("SELECT id,status FROM crm_ibs WHERE (client_id=? AND client_id>0) OR (client_id=0 AND email=?) ORDER BY FIELD(status,'active','pending','suspended') LIMIT 1", [$client->id ?? 0, $client->email ?? '']) : null;
    $_mlmOn = dbVal("SELECT value FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1", []);
    $_pxOn  = '0';
    try { $_pxOn = (string)(dbVal("SELECT setting_value FROM primex_rank.px_settings WHERE setting_key='primex_enabled' LIMIT 1") ?? '0'); } catch(Throwable $e) {}
    if ($_navIb || $_mlmOn === '1' || $_pxOn === '1'):
    ?>
    <div class="section-title">Partners</div>
    <?php if($_mlmOn === '1'): ?>
    <a href="/mlm/user/" class="nav-item" title="Auro Network" style="color:#a78bfa"><i class="fa-solid fa-diagram-project" style="color:#a78bfa"></i><span class="nav-label" style="color:#a78bfa;font-weight:600">Auro Network</span></a>
    <?php endif; ?>
    <?php if($_pxOn === '1'): ?>
    <a href="/primex/user/" class="nav-item <?= ($pageSection??'')==='px_home'?'active':'' ?>" title="PrimeX Ranks" style="color:#f59e0b"><i class="fa-solid fa-crown" style="color:#f59e0b"></i><span class="nav-label" style="color:#f59e0b;font-weight:600">PrimeX Ranks</span></a>
    <?php endif; ?>
    <?php if($_navIb && $_navIb->status==='active'): ?>
    <a href="<?= USER_BASE ?>/ib_portal_access" class="nav-item" title="Switch to IB Portal" style="color:#e09028"><i class="fa-solid fa-right-left" style="color:#e09028"></i><span class="nav-label" style="color:#e09028;font-weight:600">Switch to IB Portal</span></a>
    <?php elseif (!$_navIb): ?>
    <a href="<?= USER_BASE ?>/ib_apply" class="nav-item <?= ($pageSection??'')==='ib_apply'?'active':'' ?>" title="Become an IB"><i class="fa-solid fa-handshake"></i><span class="nav-label">Become an IB</span></a>
    <?php endif; ?>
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
      <?php if($_navIb && $_navIb->status==='active'): ?>
      <a href="<?= USER_BASE ?>/ib_portal_access" class="btn btn-sm" style="background:rgba(224,144,40,.12);border:1px solid rgba(224,144,40,.3);color:#e09028;display:flex;align-items:center;gap:6px;padding:6px 12px;border-radius:7px;font-size:.82rem;text-decoration:none" title="Switch to IB Portal">
        <i class="fa-solid fa-right-left"></i><span>IB Portal</span>
      </a>
      <?php endif; ?>
      <a href="<?= USER_BASE ?>/deposit" class="notif-btn" title="Deposit" style="color:var(--green)">
        <i class="fa-solid fa-download"></i>
      </a>
      <a href="<?= USER_BASE ?>/withdrawal" class="notif-btn" title="Withdraw" style="color:var(--ora)">
        <i class="fa-solid fa-upload"></i>
      </a>
      <div id="crm-local-clock" onclick="crmTzToggle()" title="Your local time — click to change timezone" style="display:flex;flex-direction:column;align-items:flex-end;cursor:pointer;padding:4px 10px;border-radius:7px;border:1px solid var(--bor);background:var(--inp);gap:1px;min-width:110px">
        <span class="ck-tz" style="font-size:10px;color:var(--fg2);font-weight:600;letter-spacing:.3px">Local</span>
        <span class="ck-time" style="font-family:monospace;font-size:13px;font-weight:700;color:var(--fg);letter-spacing:.5px">--:--:--</span>
      </div>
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
    // Banners only show on the dashboard
    $_banners = ($pageSection ?? '') === 'home' ? getActiveBanners('clients') : [];
    if ($_banners): ?>
    <div id="promo-banners" style="margin-bottom:12px">
      <?php foreach($_banners as $_b): ?>
      <div class="promo-banner-wrap" id="promo-<?= (int)$_b->id ?>"
        style="position:relative;border-radius:8px;overflow:hidden;margin-bottom:6px;box-shadow:0 2px 8px rgba(0,0,0,.18)">
        <?php if($_b->link_url && preg_match('#^https?://#i',$_b->link_url)): ?>
          <a href="<?= e($_b->link_url) ?>" target="_blank" rel="noopener noreferrer">
            <img src="<?= e($_b->image_url) ?>" alt="<?= e($_b->title) ?>" loading="lazy"
              style="width:100%;display:block;max-height:70px;object-fit:cover">
          </a>
        <?php else: ?>
          <img src="<?= e($_b->image_url) ?>" alt="<?= e($_b->title) ?>" loading="lazy"
            style="width:100%;display:block;max-height:70px;object-fit:cover">
        <?php endif; ?>
        <button onclick="dismissBanner(<?= (int)$_b->id ?>)"
          style="position:absolute;top:6px;right:6px;background:rgba(0,0,0,.55);color:#fff;border:none;border-radius:50%;width:22px;height:22px;cursor:pointer;font-size:13px;line-height:1;display:flex;align-items:center;justify-content:center"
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
    <?php include __DIR__.'/../demo/_banner.php'; ?>
    <?php
    // ── Announcements ─────────────────────────────────────────────────────────
    if (isset($client) && !isDemoMode()):
        $_anns = getActiveAnnouncements('clients', 'client', $client->id, $client->email ?? '');
        if ($_anns):
            $_csrf = csrf_token();
    ?>
    <?php foreach ($_anns as $_ann): ?>
    <?php if ($_ann->type === 'required'): ?>
    <!-- Required announcement: modal overlay -->
    <div id="ann-modal-<?= $_ann->id ?>" style="position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px">
      <div style="background:var(--card);border:1px solid var(--bor);border-radius:var(--r);max-width:520px;width:100%;box-shadow:var(--sh-lg);overflow:hidden">
        <div style="padding:20px 24px 16px;border-bottom:1px solid var(--bor);display:flex;align-items:flex-start;gap:12px">
          <i class="fa-solid fa-circle-exclamation" style="color:var(--red);font-size:20px;margin-top:2px;flex-shrink:0"></i>
          <div style="flex:1">
            <div style="font-weight:700;font-size:16px"><?= e($_ann->title) ?></div>
            <div style="font-size:12px;color:var(--fg2);margin-top:2px">Important — please read and acknowledge</div>
          </div>
        </div>
        <div style="padding:18px 24px;font-size:14px;line-height:1.7;color:var(--fg);max-height:40vh;overflow-y:auto">
          <?= nl2br(e($_ann->body)) ?>
        </div>
        <div style="padding:14px 24px 18px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;border-top:1px solid var(--bor)">
          <?php if ($_ann->button_label && $_ann->button_url): ?>
          <a href="<?= e($_ann->button_url) ?>" target="_blank" rel="noopener"
             class="btn btn-outline btn-sm"
             onclick="annTrack(<?= $_ann->id ?>,'clicked')">
            <?= e($_ann->button_label) ?>
          </a>
          <?php endif; ?>
          <button class="btn btn-primary" style="margin-left:auto"
                  onclick="annAcknowledge(<?= $_ann->id ?>)">
            <i class="fa-solid fa-check"></i> I Acknowledge
          </button>
        </div>
      </div>
    </div>
    <?php else: ?>
    <!-- Optional announcement: dismissible bar -->
    <div id="ann-bar-<?= $_ann->id ?>" style="background:linear-gradient(135deg,var(--acc),var(--acc2));color:#fff;padding:10px 20px;display:flex;align-items:center;gap:12px;font-size:13px;position:relative">
      <i class="fa-solid fa-bullhorn" style="flex-shrink:0"></i>
      <div style="flex:1">
        <strong><?= e($_ann->title) ?></strong>
        <?php if ($_ann->body): ?>
        <span style="opacity:.85;margin-left:8px"><?= e(mb_strimwidth($_ann->body, 0, 120, '…')) ?></span>
        <?php endif; ?>
      </div>
      <?php if ($_ann->button_label && $_ann->button_url): ?>
      <a href="<?= e($_ann->button_url) ?>" target="_blank" rel="noopener"
         style="color:#fff;font-weight:600;text-decoration:underline;white-space:nowrap;flex-shrink:0"
         onclick="annTrack(<?= $_ann->id ?>,'clicked')">
        <?= e($_ann->button_label) ?> →
      </a>
      <?php endif; ?>
      <button onclick="annDismiss(<?= $_ann->id ?>)"
              style="background:rgba(255,255,255,.2);border:none;color:#fff;width:24px;height:24px;border-radius:50%;cursor:pointer;font-size:14px;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-left:4px"
              title="Dismiss">×</button>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
    <script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
    var _annCsrf = <?= json_encode($_csrf) ?>;
    function annTrack(id, action) {
      fetch('ajax_ann_view.php', {method:'POST',
        headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':_annCsrf},
        body: new URLSearchParams({id:id, action:action})
      });
    }
    function annDismiss(id) {
      var el = document.getElementById('ann-bar-'+id);
      if (el) { el.style.transition='opacity .3s'; el.style.opacity='0'; setTimeout(function(){ el.remove(); },300); }
      annTrack(id, 'dismissed');
    }
    function annAcknowledge(id) {
      var el = document.getElementById('ann-modal-'+id);
      if (el) { el.style.transition='opacity .3s'; el.style.opacity='0'; setTimeout(function(){ el.remove(); },300); }
      annTrack(id, 'viewed');
    }
    // Auto-track views on page load
    document.addEventListener('DOMContentLoaded', function() {
      <?php foreach ($_anns as $_a): if ($_a->type !== 'required'): ?>
      annTrack(<?= $_a->id ?>, 'viewed');
      <?php endif; endforeach; ?>
    });
    </script>
    <?php endif; endif; ?>
    <div class="container"><?= $content ?></div>
  </main>
<?php
// ── Legal Footer ─────────────────────────────────────────────────────────────
$_termsUrl   = setting('terms_url',   '#');
$_privacyUrl = setting('privacy_url', '#');
$_riskUrl    = setting('risk_disclosure_url', '#');
$_legalName  = setting('legal_company_name', $brand ?? CRM_BRAND);
?>
<div id="legal-footer" style="background:var(--sb-bg,#1c2444);color:rgba(255,255,255,.55);font-size:11px;line-height:1.65;padding:14px 24px;text-align:center;border-top:1px solid rgba(255,255,255,.08)">
  <div style="max-width:960px;margin:0 auto">
    <div style="margin-bottom:6px">
      <a href="<?= e($_termsUrl) ?>" target="_blank" rel="noopener" style="color:rgba(255,255,255,.7);text-decoration:none;margin:0 10px" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,.7)'">Terms &amp; Conditions</a>
      <span style="opacity:.4">|</span>
      <a href="<?= e($_privacyUrl) ?>" target="_blank" rel="noopener" style="color:rgba(255,255,255,.7);text-decoration:none;margin:0 10px" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,.7)'">Privacy Policy</a>
      <span style="opacity:.4">|</span>
      <a href="<?= e($_riskUrl) ?>" target="_blank" rel="noopener" style="color:rgba(255,255,255,.7);text-decoration:none;margin:0 10px" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='rgba(255,255,255,.7)'">Risk Disclosure</a>
    </div>
    <div style="margin-bottom:4px"><strong style="color:rgba(255,255,255,.8)">Risk Warning:</strong> Trading CFDs and Forex involves significant risk of loss and is not suitable for all investors. You may lose more than your initial investment. Please ensure you fully understand the risks involved before trading.</div>
    <div>&copy; <?= date('Y') ?> <?= e($_legalName) ?>. All rights reserved. Trading in leveraged products carries significant risk.</div>
  </div>
</div>
</div><!-- /main-wrapper -->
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
