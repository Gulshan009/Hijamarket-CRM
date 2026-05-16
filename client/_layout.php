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
    <a href="<?= USER_BASE ?>/copy_status"     class="nav-item <?= ($pageSection??'')==='copy_status'?'active':'' ?>" title="Copy Trading"><i class="fa-solid fa-copy"></i><span class="nav-label">Copy Trading</span></a>
    <a href="<?= USER_BASE ?>/trading_accounts" class="nav-item <?= ($pageSection??'')==='trading_accounts'?'active':'' ?>" title="Trading Accounts"><i class="fa-solid fa-chart-column"></i><span class="nav-label">Trading Accounts</span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= USER_BASE ?>/mt5_password"    class="nav-item <?= ($pageSection??'')==='mt5_password'?'active':'' ?>" title="MT5 Password"><i class="fa-solid fa-key"></i><span class="nav-label">MT5 Password</span></a>
    <a href="<?= USER_BASE ?>/leverage_request" class="nav-item <?= ($pageSection??'')==='leverage_request'?'active':'' ?>" title="Change Leverage"><?php $pendLev=(int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE client_id=? AND status='pending'",[$client->id??0]); ?><i class="fa-solid fa-sliders"></i><span class="nav-label">Change Leverage<?php if($pendLev): ?> <span class="nav-badge"><?= $pendLev ?></span><?php endif; ?></span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= USER_BASE ?>/notifications"   class="nav-item <?= ($pageSection??'')==='notifications'?'active':'' ?>" title="Notifications"><i class="fa-solid fa-bell"></i><span class="nav-label">Notifications<?php if($unread): ?> <span class="nav-badge"><?= $unread ?></span><?php endif; ?></span></a>
    <a href="<?= USER_BASE ?>/profile"         class="nav-item <?= ($pageSection??'')==='profile'?'active':'' ?>" title="Profile"><i class="fa-solid fa-user-gear"></i><span class="nav-label">Profile</span></a>
    <a href="<?= USER_BASE ?>/documents"       class="nav-item <?= ($pageSection??'')==='documents'?'active':'' ?>" title="KYC Documents"><i class="fa-solid fa-id-card"></i><span class="nav-label">KYC Documents</span></a>
    <a href="<?= USER_BASE ?>/support"         class="nav-item <?= ($pageSection??'')==='support'?'active':'' ?>" title="Support"><i class="fa-solid fa-headset"></i><span class="nav-label">Support</span></a>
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
    <script>
    function dismissBanner(id) {
      const el = document.getElementById('promo-'+id);
      if (el) el.style.display='none';
      // Remember dismissed in sessionStorage so it stays hidden on page reload within session
      try { const d=JSON.parse(sessionStorage.getItem('dismissed_banners')||'[]'); d.push(id); sessionStorage.setItem('dismissed_banners',JSON.stringify(d)); } catch(e){}
    }
    // Auto-hide previously dismissed banners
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
