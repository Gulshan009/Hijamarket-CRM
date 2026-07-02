<?php
$unread = isset($ib) ? unread('ib',(int)$ib->id) : 0;
$brand  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= e($pageTitle??'IB Portal') ?> — <?= e($brand) ?> Partners</title>
<?php include __DIR__.'/../_style.php'; ?>
<style>
/* IB amber accent — only active when user hasn't chosen a theme */
html:not([data-theme]){--acc:#e09028;--acc2:#d48320;--acc-g:rgba(224,144,40,.12);--bor-acc:rgba(224,144,40,.25);--acc-glow:0 0 20px rgba(224,144,40,.15)}
html:not([data-theme]) .sidebar-brand{background:linear-gradient(135deg,rgba(180,83,9,.2),rgba(217,119,6,.1));border-bottom-color:rgba(217,119,6,.15)}
html:not([data-theme]) .sidebar-brand i{filter:drop-shadow(0 0 8px rgba(217,119,6,.4))}
html:not([data-theme]) .nav-item.active,html:not([data-theme]) .sidebar-nav a.active{background:rgba(224,144,40,.12);border-color:rgba(224,144,40,.25);box-shadow:0 4px 24px rgba(224,144,40,.12)}
</style>
</head>
<body<?php if(!empty($_SESSION['crm_impersonating_admin_id'])) echo ' class="impersonating"'; ?>>
<?php if(!empty($_SESSION['crm_impersonating_admin_id'])): ?>
<div class="impersonation-bar">
  <span><i class="fa-solid fa-user-lock"></i> <strong>Admin Mode:</strong> Viewing as IB partner <strong><?= e($ib->name??'') ?></strong></span>
  <a href="<?= ADMIN_URL ?>/end_impersonation"><i class="fa-solid fa-arrow-left"></i> Return to Admin</a>
</div>
<?php endif; ?>
<aside class="sidebar" id="sidebar">
  <div class="sidebar-header">
    <div class="sidebar-brand"><i class="fa-solid fa-handshake"></i><span><?= e($brand) ?> Partners</span></div>
    <button class="toggle-btn" onclick="sidebar()" title="Collapse sidebar"><i class="fa-solid fa-angles-left"></i></button>
  </div>
  <nav class="sidebar-nav">
    <a href="<?= IB_BASE ?>/index"       class="nav-item <?= ($pageSection??'')==='home'?'active':'' ?>"       title="Dashboard"><i class="fa-solid fa-gauge"></i><span class="nav-label">Dashboard</span></a>
    <a href="<?= IB_BASE ?>/clients"     class="nav-item <?= ($pageSection??'')==='clients'?'active':'' ?>"     title="My Clients"><i class="fa-solid fa-users"></i><span class="nav-label">My Clients</span></a>
    <a href="<?= IB_BASE ?>/sub_ibs"     class="nav-item <?= ($pageSection??'')==='sub_ibs'?'active':'' ?>"     title="Sub-IB Network"><i class="fa-solid fa-sitemap"></i><span class="nav-label">Sub-IB Network</span></a>
    <a href="<?= IB_BASE ?>/network"     class="nav-item <?= ($pageSection??'')==='network'?'active':'' ?>"     title="Network Tree"><i class="fa-solid fa-network-wired"></i><span class="nav-label">Network Tree</span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= IB_BASE ?>/commissions" class="nav-item <?= ($pageSection??'')==='commissions'?'active':'' ?>" title="Commissions"><i class="fa-solid fa-percent"></i><span class="nav-label">Commissions</span></a>
    <a href="<?= IB_BASE ?>/analytics"       class="nav-item <?= ($pageSection??'')==='analytics'?'active':'' ?>"       title="Analytics"><i class="fa-solid fa-chart-line"></i><span class="nav-label">Analytics</span></a>
    <a href="<?= IB_BASE ?>/client_activity" class="nav-item <?= ($pageSection??'')==='client_activity'?'active':'' ?>" title="Client Activity"><i class="fa-solid fa-tower-broadcast"></i><span class="nav-label">Live Activity</span></a>
    <a href="<?= IB_BASE ?>/reports"              class="nav-item <?= ($pageSection??'')==='ib_reports'?'active':'' ?>"            title="Reports"><i class="fa-solid fa-chart-bar"></i><span class="nav-label">Reports</span></a>
    <a href="<?= IB_BASE ?>/commission_calculator" class="nav-item <?= ($pageSection??'')==='commission_calculator'?'active':'' ?>" title="Commission Calculator"><i class="fa-solid fa-calculator"></i><span class="nav-label">Calculator</span></a>
    <a href="<?= IB_BASE ?>/withdrawal"            class="nav-item <?= ($pageSection??'')==='withdrawal'?'active':'' ?>"            title="Withdraw"><i class="fa-solid fa-money-bill-transfer"></i><span class="nav-label">Withdraw</span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= IB_BASE ?>/links"             class="nav-item <?= ($pageSection??'')==='links'?'active':'' ?>"             title="Default Link"><i class="fa-solid fa-link"></i><span class="nav-label">Default Link</span></a>
    <a href="<?= IB_BASE ?>/referral_links"   class="nav-item <?= ($pageSection??'')==='referral_links'?'active':'' ?>"   title="Custom Links"><i class="fa-solid fa-diagram-project"></i><span class="nav-label">Custom Links</span></a>
    <a href="<?= IB_BASE ?>/marketing"          class="nav-item <?= ($pageSection??'')==='marketing'?'active':'' ?>"          title="Marketing"><i class="fa-solid fa-bullhorn"></i><span class="nav-label">Marketing</span></a>
    <a href="<?= IB_BASE ?>/materials"          class="nav-item <?= ($pageSection??'')==='materials'?'active':'' ?>"          title="Materials Library"><i class="fa-solid fa-photo-film"></i><span class="nav-label">Materials Library</span></a>
    <a href="<?= IB_BASE ?>/economic_calendar" class="nav-item <?= ($pageSection??'')==='economic_calendar'?'active':'' ?>" title="Economic Calendar"><i class="fa-solid fa-calendar-days"></i><span class="nav-label">Econ. Calendar</span></a>
    <a href="<?= IB_BASE ?>/profile"     class="nav-item <?= ($pageSection??'')==='profile'?'active':'' ?>"     title="Profile"><i class="fa-solid fa-user-gear"></i><span class="nav-label">Profile</span></a>
    <div class="sidebar-sep"></div>
    <a href="<?= USER_BASE ?>/index" class="nav-item" title="Switch to Client Portal" style="color:var(--fg2)"><i class="fa-solid fa-arrow-left"></i><span class="nav-label">Client Portal</span></a>
  </nav>
  <div class="sidebar-footer">
    <a href="<?= IB_BASE ?>/logout" class="logout-btn"><i class="fa-solid fa-right-from-bracket"></i><span class="nav-label">Sign Out</span></a>
  </div>
</aside>
<div class="main-wrapper" id="main-wrapper">
  <header class="topbar">
    <div class="top-bar-left">
      <button class="mobile-menu-btn" onclick="mobileSidebar()"><i class="fa-solid fa-bars"></i></button>
      <span class="top-bar-title"><?= e($pageTitle??'IB Portal') ?></span>
    </div>
    <div class="topbar-right">
      <a href="<?= USER_BASE ?>/index" class="btn btn-sm" style="background:rgba(99,102,241,.12);border:1px solid rgba(99,102,241,.3);color:#818cf8;display:flex;align-items:center;gap:6px;padding:6px 12px;border-radius:7px;font-size:.82rem;text-decoration:none" title="Switch to Client Portal">
        <i class="fa-solid fa-arrow-left"></i><span>Client Portal</span>
      </a>
      <!-- Live Clocks -->
      <div id="crm-comm-clock" onclick="crmTzToggle()" title="Click to change your local timezone" style="display:flex;flex-direction:column;align-items:flex-end;cursor:pointer;padding:4px 10px;border-radius:7px;border:1px solid var(--bor);background:rgba(16,185,129,.08);gap:1px;min-width:130px">
        <span style="font-size:10px;color:#10b981;font-weight:700;letter-spacing:.3px;text-transform:uppercase"><ck-tz class="ck-tz">UTC+3 Commission</ck-tz></span>
        <span class="ck-time" style="font-family:monospace;font-size:13px;font-weight:700;color:var(--fg);letter-spacing:.5px">--:--:--</span>
      </div>
      <div id="crm-local-clock" onclick="crmTzToggle()" title="Your local time — click to change timezone" style="display:flex;flex-direction:column;align-items:flex-end;cursor:pointer;padding:4px 10px;border-radius:7px;border:1px solid var(--bor);background:var(--inp);gap:1px;min-width:110px">
        <span class="ck-tz" style="font-size:10px;color:var(--fg2);font-weight:600;letter-spacing:.3px">Local</span>
        <span class="ck-time" style="font-family:monospace;font-size:13px;font-weight:700;color:var(--fg);letter-spacing:.5px">--:--:--</span>
      </div>
      <a href="<?= IB_BASE ?>/notifications" class="notif-btn" title="Notifications" style="position:relative">
        <i class="fa-solid fa-bell"></i>
        <?php if($unread>0): ?><span class="notif-dot"></span><?php endif; ?>
      </a>
      <button type="button" class="theme-switcher-btn" onclick="toggleThemeMenu(this)" title="Switch color theme">
        <i class="fa-solid fa-palette"></i> Theme
      </button>
      <div class="user-chip"><i class="fa-solid fa-handshake"></i><span><?= e($ib->name??'IB Partner') ?></span></div>
    </div>
  </header>
  <main class="page-content">
    <?php
    $_banners = ($pageSection ?? '') === 'home' ? getActiveBanners('ibs') : [];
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
          style="position:absolute;top:8px;right:8px;background:rgba(0,0,0,.55);color:#fff;border:none;border-radius:50%;width:26px;height:26px;cursor:pointer;font-size:14px;line-height:1;display:flex;align-items:center;justify-content:center"
          title="Dismiss">&times;</button>
      </div>
      <?php endforeach; ?>
    </div>
    <script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
    function dismissBanner(id) {
      const el = document.getElementById('promo-'+id);
      if (el) el.style.display = 'none';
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
    if (isset($ib) && !isDemoMode()):
        $_anns = getActiveAnnouncements('ibs', 'ib', $ib->id, $ib->email ?? '');
        if ($_anns):
            $_csrf = csrf_token();
    ?>
    <?php foreach ($_anns as $_ann): ?>
    <?php if ($_ann->type === 'required'): ?>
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
    document.addEventListener('DOMContentLoaded', function() {
      <?php foreach ($_anns as $_a): if ($_a->type !== 'required'): ?>
      annTrack(<?= $_a->id ?>, 'viewed');
      <?php endif; endforeach; ?>
    });
    </script>
    <?php endif; endif; ?>
    <div class="container"><?= $content ?></div>
  </main>
</div>

</body></html>
