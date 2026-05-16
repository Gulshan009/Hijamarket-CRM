<?php
// User portal layout — $pageTitle, $pageSection, $user must be set before include
$unreadNotifs = (int)pxVal("SELECT COUNT(*) FROM px_notifications WHERE user_id=? AND is_read=0", [$user->id]);
$_pxTheme = pxSetting('portal_theme','default');
?><!DOCTYPE html><html lang="en"<?=($_pxTheme&&$_pxTheme!=='default')?' data-theme="'.e($_pxTheme).'"':''?>><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<script>!function(){var t=localStorage.getItem('px_user_theme');if(t&&t!=='default')document.documentElement.setAttribute('data-theme',t);else if(t==='default')document.documentElement.removeAttribute('data-theme')}()</script>
<title><?=e($pageTitle??'Portal')?> — <?=PX_BRAND?></title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>
.px-wrap{display:flex;min-height:100vh;width:100%}
.px-sidebar{width:var(--sw);background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-right:1px solid var(--bor);display:flex;flex-direction:column;position:fixed;top:0;left:0;height:100vh;overflow-y:auto;z-index:200;transition:transform .28s cubic-bezier(.4,0,.2,1)}
.px-main{margin-left:var(--sw);flex:1;padding:28px;min-width:0}
.sidebar-logo{padding:20px 18px 14px;border-bottom:1px solid var(--bor);display:flex;align-items:center;gap:12px;flex-shrink:0}
.sidebar-logo .logo-icon{width:38px;height:38px;background:linear-gradient(135deg,#6c8cff,#a78bfa);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;color:#fff}
.sidebar-logo .brand{font-weight:800;font-size:16px;color:var(--fg)}
.sidebar-logo .brand span{display:block;font-size:10px;font-weight:500;color:var(--fg2);letter-spacing:.5px}
.sidebar-nav{padding:12px 8px;flex:1}
.sidebar-nav a{display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:10px;color:var(--fg2);font-size:13px;text-decoration:none;transition:var(--tr);margin-bottom:2px}
.sidebar-nav a:hover{background:var(--glass-hover);color:var(--fg)}
.sidebar-nav a.active{background:rgba(108,140,255,.12);color:var(--acc);border:1px solid rgba(108,140,255,.25)}
.sidebar-nav a i{width:18px;text-align:center;font-size:14px;flex-shrink:0}
.sidebar-nav .nav-section{font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);padding:10px 12px 4px;margin-top:4px}
.sidebar-footer{padding:14px 16px;border-top:1px solid var(--bor);flex-shrink:0}
.px-topbar{display:none;position:fixed;top:0;left:0;right:0;height:56px;background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-bottom:1px solid var(--bor);z-index:150;align-items:center;padding:0 16px;gap:14px}
.px-topbar .brand-text{font-weight:800;font-size:15px;color:var(--fg);flex:1}
.mob-ham{background:none;border:1px solid var(--bor);border-radius:8px;width:38px;height:38px;color:var(--fg2);cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:15px}
.px-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:190;backdrop-filter:blur(2px)}
.px-overlay.open{display:block}
.card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:20px;margin-bottom:16px}
.badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.3px}
.badge-green,.badge-success{background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.badge-red,.badge-danger{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.badge-orange,.badge-warning{background:rgba(251,191,36,.12);color:#fbbf24;border:1px solid rgba(251,191,36,.2)}
.badge-info,.badge-primary{background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc)}
.badge-secondary{background:rgba(255,255,255,.06);color:var(--fg2);border:1px solid var(--bor)}
.alert{padding:12px 16px;border-radius:10px;font-size:13px;margin-bottom:14px;display:flex;align-items:flex-start;gap:10px;line-height:1.5}
.alert-success{background:rgba(52,211,153,.08);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.alert-danger{background:rgba(248,113,113,.08);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.alert-info{background:rgba(99,102,241,.08);color:#818cf8;border:1px solid rgba(99,102,241,.2)}
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;cursor:pointer;border:1px solid transparent;transition:var(--tr);font-family:inherit;line-height:1.3;white-space:nowrap}
.btn-primary{background:var(--acc);color:#fff}.btn-primary:hover{filter:brightness(1.12)}
.btn-success{background:rgba(52,211,153,.15);color:#34d399;border:1px solid rgba(52,211,153,.25)}.btn-success:hover{background:rgba(52,211,153,.25)}
.btn-secondary{background:rgba(255,255,255,.06);color:var(--fg2);border:1px solid var(--bor)}.btn-secondary:hover{background:var(--glass-hover);color:var(--fg)}
.btn-danger{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}.btn-danger:hover{background:rgba(248,113,113,.2)}
.btn-sm{padding:6px 12px;font-size:12px;border-radius:8px}
.btn:disabled{opacity:.35;cursor:not-allowed;pointer-events:none}
.form-control{display:block;width:100%;background:rgba(255,255,255,.05);border:1px solid var(--bor);border-radius:8px;padding:9px 12px;font-size:13px;color:var(--fg);font-family:inherit;outline:none;transition:border-color .2s;box-sizing:border-box}
.form-control:focus{border-color:var(--acc)}
.form-group{margin-bottom:16px}
.form-label{display:block;font-size:13px;font-weight:500;color:var(--fg2);margin-bottom:6px}
.page-header{margin-bottom:24px;display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px}
.page-header h1{font-size:22px;font-weight:700;color:var(--fg)}
.page-header p{color:var(--fg2);font-size:13px;margin-top:4px}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:16px;margin-bottom:24px}
.stat-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:18px 20px}
.stat-card .label{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:6px}
.stat-card .value{font-size:24px;font-weight:700;color:var(--fg)}
.stat-card .sub{font-size:12px;color:var(--fg3);margin-top:3px}
.tbl-wrap{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);overflow-x:auto;margin-bottom:16px}
.tbl-head{padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:12px}
.tbl-head h3{font-size:15px;font-weight:600}
@media(max-width:768px){
  .px-topbar{display:flex}
  .px-sidebar{transform:translateX(-100%)}
  .px-sidebar.open{transform:translateX(0)}
  .px-main{margin-left:0;padding:16px;padding-top:72px}
  .stat-grid{grid-template-columns:repeat(2,1fr);gap:12px}
  .stat-card .value{font-size:20px}
}
</style>
</head>
<body>
<div class="px-topbar">
  <button class="mob-ham" id="mobHam"><i class="fa fa-bars"></i></button>
  <div class="brand-text"><?=PX_BRAND?></div>
  <?php if($unreadNotifs>0): ?>
  <span class="badge badge-danger" style="font-size:11px"><?=$unreadNotifs?> new</span>
  <?php endif;?>
</div>
<div class="px-overlay" id="pxOverlay"></div>
<div class="px-wrap">
<nav class="px-sidebar" id="pxSidebar">
  <div class="sidebar-logo">
    <div class="logo-icon"><i class="fa fa-crown"></i></div>
    <div class="brand"><?=PX_BRAND?><span>Rank System</span></div>
  </div>
  <div class="sidebar-nav">
    <span class="nav-section">My Account</span>
    <a href="<?=PX_USER_URL?>/index.php" class="<?=$pageSection==='dashboard'?'active':''?>">
      <i class="fa fa-gauge-high"></i> Dashboard
    </a>
    <a href="<?=PX_USER_URL?>/referrals.php" class="<?=$pageSection==='referrals'?'active':''?>">
      <i class="fa fa-users"></i> My Referrals
    </a>
    <a href="<?=PX_USER_URL?>/invite.php" class="<?=$pageSection==='invite'?'active':''?>">
      <i class="fa fa-share-nodes"></i> My Invite Link
    </a>
    <a href="<?=PX_USER_URL?>/rank_tree.php" class="<?=$pageSection==='tree'?'active':''?>">
      <i class="fa fa-sitemap"></i> Rank Tree
    </a>
    <span class="nav-section">Earnings</span>
    <a href="<?=PX_USER_URL?>/income_history.php" class="<?=$pageSection==='income'?'active':''?>">
      <i class="fa fa-arrow-trend-up"></i> Income History
    </a>
    <a href="<?=PX_USER_URL?>/direct_commissions.php" class="<?=$pageSection==='directcomm'?'active':''?>">
      <i class="fa fa-handshake"></i> Direct Commissions
    </a>
    <a href="<?=PX_USER_URL?>/withdrawals.php" class="<?=$pageSection==='withdrawals'?'active':''?>">
      <i class="fa fa-money-bill-transfer"></i> Withdrawals
    </a>
    <span class="nav-section">Trading</span>
    <a href="<?=PX_USER_URL?>/accounts.php" class="<?=$pageSection==='mt5_accounts'?'active':''?>">
      <i class="fa fa-chart-line"></i> MT5 Accounts
    </a>
    <a href="<?=PX_USER_URL?>/deposit.php" class="<?=$pageSection==='deposits'?'active':''?>">
      <i class="fa fa-plus-circle"></i> Deposits
    </a>
    <a href="<?=PX_USER_URL?>/wallets.php" class="<?=$pageSection==='wallets'?'active':''?>">
      <i class="fa fa-wallet"></i> My Wallets
    </a>
    <a href="<?=PX_USER_URL?>/rank_account.php" class="<?=$pageSection==='account'?'active':''?>">
      <i class="fa fa-crown"></i> Rank Account
    </a>
  </div>
  <div class="sidebar-footer">
    <!-- Theme switcher -->
    <div style="margin-bottom:10px">
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-palette" style="margin-right:5px"></i>Theme</div>
      <div style="display:flex;gap:6px">
        <?php foreach(['default'=>['#6c8cff','Default'],'emerald'=>['#10b981','Emerald'],'rose'=>['#f472b6','Rose'],'light'=>['#94a3b8','Light'],'marigold'=>['#f5a623','Marigold']] as $tk=>[$tc,$tl]): ?>
        <button type="button" onclick="pxSetTheme('<?=$tk?>')" title="<?=$tl?>"
          style="width:24px;height:24px;border-radius:50%;background:<?=$tc?>;border:2px solid transparent;cursor:pointer;transition:.2s"
          id="px-theme-btn-<?=$tk?>"></button>
        <?php endforeach; ?>
      </div>
    </div>
    <div style="font-size:12px;color:var(--fg3);margin-bottom:8px">
      <i class="fa fa-user"></i> <?=e($user->first_name.' '.$user->last_name)?>
      <?php if($user->current_rank>0):?>
        <span class="badge badge-primary" style="margin-left:6px;font-size:10px">Rank <?=$user->current_rank?></span>
      <?php endif;?>
    </div>
    <a href="<?=CRM_USER_URL?>/index.php" class="btn btn-secondary btn-sm" style="width:100%;justify-content:center">
      <i class="fa fa-arrow-left"></i> Back to Portal
    </a>
  </div>
</nav>
<main class="px-main">
<?php if(!empty($_SESSION['px_impersonating_admin_id'])): ?>
<div style="background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.3);border-radius:10px;padding:10px 16px;margin-bottom:16px;display:flex;align-items:center;gap:12px;font-size:13px;color:#fbbf24">
  <i class="fa fa-user-secret" style="font-size:16px"></i>
  <span style="flex:1"><strong>Admin Impersonation</strong> — You are viewing as <?=e($user->first_name.' '.$user->last_name)?></span>
  <a href="<?=PX_ADMIN_URL?>/end_impersonation.php" class="btn btn-sm" style="background:rgba(251,191,36,.2);color:#fbbf24;border-color:rgba(251,191,36,.3);font-size:11px">
    <i class="fa fa-sign-out-alt"></i> End Impersonation
  </a>
</div>
<?php endif; ?>
<script>
  const ham=document.getElementById('mobHam'),ov=document.getElementById('pxOverlay'),sb=document.getElementById('pxSidebar');
  if(ham){ham.addEventListener('click',()=>{sb.classList.toggle('open');ov.classList.toggle('open')});
  ov.addEventListener('click',()=>{sb.classList.remove('open');ov.classList.remove('open')})}
  // Theme switcher
  (function(){var t=localStorage.getItem('px_user_theme')||<?=json_encode(pxSetting('portal_theme','default'))?>;
    if(t&&t!=='default')document.documentElement.setAttribute('data-theme',t);
    else document.documentElement.removeAttribute('data-theme');
  })();
  function pxSetTheme(t){
    if(t==='default')document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme',t);
    localStorage.setItem('px_user_theme',t);
    document.querySelectorAll('[id^=px-theme-btn-]').forEach(function(b){
      var isActive=b.id==='px-theme-btn-'+t;
      b.style.borderColor=isActive?'#fff':'transparent';
      b.style.boxShadow=isActive?'0 0 0 2px rgba(255,255,255,.3)':'';
    });
  }
  document.addEventListener('DOMContentLoaded',function(){var t=localStorage.getItem('px_user_theme')||'default';pxSetTheme(t);});
<?php
$_pxWa = pxSetting('whatsapp_number','');
$_pxWaShow = pxSetting('show_whatsapp_button','1');
if ($_pxWa && $_pxWaShow==='1'):
  $_pxWaLink = 'https://wa.me/'.ltrim(preg_replace('/[^0-9+]/','',$_pxWa),'+');
?>
  // WhatsApp floating button
  (function(){
    var a=document.createElement('a');
    a.href=<?=json_encode($_pxWaLink)?>;
    a.target='_blank';a.rel='noopener noreferrer';
    a.title='Chat with us on WhatsApp';
    a.style.cssText='position:fixed;bottom:24px;right:24px;z-index:9999;width:56px;height:56px;background:#25D366;border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 20px rgba(37,211,102,.45);text-decoration:none;transition:transform .2s,box-shadow .2s';
    a.innerHTML='<i class="fa-brands fa-whatsapp" style="font-size:28px;color:#fff;line-height:1"></i>';
    a.onmouseover=function(){this.style.transform='scale(1.12)';this.style.boxShadow='0 6px 28px rgba(37,211,102,.6)'};
    a.onmouseout=function(){this.style.transform='scale(1)';this.style.boxShadow='0 4px 20px rgba(37,211,102,.45)'};
    document.body.appendChild(a);
  })();
<?php endif; ?>
</script>
