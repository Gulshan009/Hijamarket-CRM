<?php
// Admin panel layout — $pageTitle, $pageSection, $admin must be set before include
$_pxTheme = pxSetting('portal_theme','default');
?><!DOCTYPE html><html lang="en"<?=($_pxTheme&&$_pxTheme!=='default')?' data-theme="'.e($_pxTheme).'"':''?>><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<script>!function(){var t=localStorage.getItem('px_admin_theme');if(t&&t!=='default')document.documentElement.setAttribute('data-theme',t);else if(t==='default')document.documentElement.removeAttribute('data-theme')}()</script>
<title><?=e($pageTitle??'Admin')?> — <?=PX_BRAND?> Admin</title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>
/* ── Layout shell ── */
.px-wrap{display:flex;min-height:100vh;width:100%}
.px-sidebar{width:var(--sw);background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-right:1px solid var(--bor);display:flex;flex-direction:column;position:fixed;top:0;left:0;height:100vh;overflow-y:auto;z-index:200;transition:transform .28s cubic-bezier(.4,0,.2,1)}
.px-main{margin-left:var(--sw);flex:1;padding:28px;min-width:0}
/* ── Sidebar pieces ── */
.sidebar-logo{padding:20px 18px 14px;border-bottom:1px solid var(--bor);display:flex;align-items:center;gap:12px;flex-shrink:0}
.sidebar-logo .logo-icon{width:38px;height:38px;background:linear-gradient(135deg,#6c8cff,#a78bfa);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;color:#fff}
.sidebar-logo .brand{font-weight:800;font-size:16px;color:var(--fg)}
.sidebar-logo .brand span{display:block;font-size:10px;font-weight:500;color:var(--fg2);letter-spacing:.5px}
.sidebar-nav{padding:12px 8px;flex:1;overflow-y:auto}
.sidebar-nav a{display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:10px;color:var(--fg2);font-size:13px;text-decoration:none;transition:var(--tr);margin-bottom:2px;white-space:nowrap}
.sidebar-nav a:hover{background:var(--glass-hover);color:var(--fg)}
.sidebar-nav a.active{background:rgba(108,140,255,.12);color:var(--acc);border:1px solid rgba(108,140,255,.25)}
.sidebar-nav a i{width:18px;text-align:center;font-size:14px;flex-shrink:0}
.sidebar-nav .nav-section{font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--muted,#4f5672);padding:10px 12px 4px;margin-top:4px}
.sidebar-footer{padding:14px 16px;border-top:1px solid var(--bor);flex-shrink:0}
/* ── Mobile topbar ── */
.px-topbar{display:none;position:fixed;top:0;left:0;right:0;height:56px;background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-bottom:1px solid var(--bor);z-index:150;align-items:center;padding:0 16px;gap:14px}
.px-topbar .brand-text{font-weight:800;font-size:15px;color:var(--fg);flex:1}
.mob-ham{background:none;border:1px solid var(--bor);border-radius:8px;width:38px;height:38px;color:var(--fg2);cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:15px}
.mob-ham:hover{background:var(--glass-hover);color:var(--fg)}
/* ── Sidebar overlay ── */
.px-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:190;backdrop-filter:blur(2px)}
.px-overlay.open{display:block}
/* ── Cards & shared components ── */
.card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:20px;margin-bottom:16px}
.badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.3px;gap:4px}
.badge-green,.badge-success{background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.badge-red,.badge-danger{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.badge-orange,.badge-warning{background:rgba(251,191,36,.12);color:#fbbf24;border:1px solid rgba(251,191,36,.2)}
.badge-info,.badge-primary{background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc)}
.badge-secondary{background:rgba(255,255,255,.06);color:var(--fg2);border:1px solid var(--bor)}
.alert{padding:12px 16px;border-radius:10px;font-size:13px;margin-bottom:14px;display:flex;align-items:flex-start;gap:10px;line-height:1.5}
.alert-success{background:rgba(52,211,153,.08);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.alert-danger{background:rgba(248,113,113,.08);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.alert-warning{background:rgba(245,158,11,.08);color:#f59e0b;border:1px solid rgba(245,158,11,.25)}
.alert-info{background:rgba(99,102,241,.08);color:#818cf8;border:1px solid rgba(99,102,241,.2)}
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;cursor:pointer;border:1px solid transparent;transition:var(--tr);font-family:inherit;line-height:1.3;white-space:nowrap}
.btn-primary{background:var(--acc);color:#fff}.btn-primary:hover{filter:brightness(1.12)}
.btn-success{background:rgba(52,211,153,.15);color:#34d399;border:1px solid rgba(52,211,153,.25)}.btn-success:hover{background:rgba(52,211,153,.25)}
.btn-danger{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}.btn-danger:hover{background:rgba(248,113,113,.2)}
.btn-secondary{background:rgba(255,255,255,.06);color:var(--fg2);border:1px solid var(--bor)}.btn-secondary:hover{background:var(--glass-hover);color:var(--fg)}
.btn-info{background:rgba(56,189,248,.12);color:#38bdf8;border:1px solid rgba(56,189,248,.22)}.btn-info:hover{background:rgba(56,189,248,.22)}
.btn-sm{padding:6px 12px;font-size:12px;gap:5px;border-radius:8px}
.btn:disabled,.btn[disabled]{opacity:.35;cursor:not-allowed;pointer-events:none;filter:none}
.form-group{margin-bottom:16px}
.form-label,.form-group>label{display:block;font-size:13px;font-weight:500;color:var(--fg2);margin-bottom:6px}
.form-control{display:block;width:100%;background:rgba(255,255,255,.05);border:1px solid var(--bor);border-radius:8px;padding:9px 12px;font-size:13px;color:var(--fg);font-family:inherit;outline:none;transition:border-color .2s;box-sizing:border-box}
.form-control:focus{border-color:var(--acc)}
select.form-control option{background:var(--bg);color:var(--fg)}
/* ── Page header + stat grid ── */
.page-header{margin-bottom:24px;display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px}
.page-header h1{font-size:22px;font-weight:700;color:var(--fg)}
.page-header p{color:var(--fg2);font-size:13px;margin-top:4px}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:16px;margin-bottom:24px}
.stat-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:18px 20px}
.stat-card .label{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:6px}
.stat-card .value{font-size:24px;font-weight:700;color:var(--fg)}
.stat-card .sub{font-size:12px;color:var(--fg3);margin-top:3px}
.tbl-wrap{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);overflow-x:auto}
.tbl-head{padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.tbl-head h3{font-size:15px;font-weight:600}
/* ── Responsive ── */
@media(max-width:768px){
  .px-topbar{display:flex}
  .px-sidebar{transform:translateX(-100%)}
  .px-sidebar.open{transform:translateX(0)}
  .px-main{margin-left:0;padding:16px;padding-top:72px}
  .page-header h1{font-size:18px}
  .stat-grid{grid-template-columns:repeat(2,1fr);gap:12px}
  .stat-card .value{font-size:20px}
}
</style>
</head>
<body>
<!-- Mobile topbar -->
<div class="px-topbar">
  <button class="mob-ham" id="mobHam"><i class="fa fa-bars"></i></button>
  <div class="brand-text"><?=PX_BRAND?> <span style="color:var(--acc);font-size:11px">Admin</span></div>
</div>
<div class="px-overlay" id="pxOverlay"></div>
<div class="px-wrap">
<!-- Sidebar -->
<nav class="px-sidebar" id="pxSidebar">
  <div class="sidebar-logo">
    <div class="logo-icon"><i class="fa fa-crown"></i></div>
    <div class="brand"><?=PX_BRAND?><span>Rank Management</span></div>
  </div>
  <div class="sidebar-nav">
    <span class="nav-section">Overview</span>
    <a href="<?=PX_ADMIN_URL?>/index.php" class="<?=$pageSection==='dashboard'?'active':''?>"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="<?=PX_ADMIN_URL?>/distributions.php" class="<?=$pageSection==='distributions'?'active':''?>"><i class="fa fa-circle-dollar-to-slot"></i> Distributions</a>
    <a href="<?=PX_ADMIN_URL?>/reports.php" class="<?=$pageSection==='reports'?'active':''?>"><i class="fa fa-chart-pie"></i> Reports</a>
    <span class="nav-section">Users</span>
    <a href="<?=PX_ADMIN_URL?>/users.php" class="<?=$pageSection==='users'?'active':''?>"><i class="fa fa-users"></i> All Users</a>
    <a href="<?=PX_ADMIN_URL?>/withdrawals.php" class="<?=$pageSection==='withdrawals'?'active':''?>"><i class="fa fa-money-bill-transfer"></i> Withdrawals</a>
    <a href="<?=PX_ADMIN_URL?>/deposits.php" class="<?=$pageSection==='deposits'?'active':''?>"><i class="fa fa-plus-circle"></i> Deposits</a>
    <a href="<?=PX_ADMIN_URL?>/payment_methods.php" class="<?=$pageSection==='payment_methods'?'active':''?>"><i class="fa fa-credit-card"></i> Payment Methods</a>
    <a href="<?=PX_ADMIN_URL?>/link_referral.php" class="<?=$pageSection==='referral_links'?'active':''?>"><i class="fa fa-link"></i> Referral Links</a>
    <span class="nav-section">Trading</span>
    <a href="<?=PX_ADMIN_URL?>/masters.php" class="<?=$pageSection==='masters'?'active':''?>"><i class="fa fa-user-tie"></i> Masters</a>
    <a href="<?=PX_ADMIN_URL?>/ct_profit_deduction.php" class="<?=$pageSection==='ct_profit_deduction'?'active':''?>"><i class="fa fa-money-bill-transfer"></i> Profit Deduction</a>
    <span class="nav-section">Config</span>
    <a href="<?=PX_ADMIN_URL?>/settings.php" class="<?=$pageSection==='settings'?'active':''?>"><i class="fa fa-sliders"></i> Settings</a>
    <a href="<?=PX_ADMIN_URL?>/audit_log.php" class="<?=$pageSection==='audit'?'active':''?>"><i class="fa fa-shield-halved"></i> Audit Log</a>
  </div>
  <div class="sidebar-footer">
    <!-- Theme switcher -->
    <?php $curTheme = pxSetting('portal_theme','default'); ?>
    <div style="margin-bottom:10px">
      <div style="font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-palette" style="margin-right:5px"></i>Theme</div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php foreach(['default'=>['#6c8cff','Default'],'emerald'=>['#10b981','Emerald'],'rose'=>['#f472b6','Rose'],'light'=>['#94a3b8','Light'],'marigold'=>['#f5a623','Marigold']] as $tk=>[$tc,$tl]): ?>
        <button type="button" onclick="pxSetTheme('<?=$tk?>')" title="<?=$tl?>"
          style="width:26px;height:26px;border-radius:50%;background:<?=$tc?>;border:2px solid <?=$curTheme===$tk?'#fff':'transparent'?>;cursor:pointer;transition:.2s;flex-shrink:0"
          id="px-theme-btn-<?=$tk?>"></button>
        <?php endforeach; ?>
      </div>
    </div>
    <div style="font-size:12px;color:var(--fg3);margin-bottom:8px">
      <i class="fa fa-user-shield" style="margin-right:6px"></i><?=e($admin->name)?>
      <span class="badge badge-info" style="margin-left:6px;font-size:10px"><?=e($admin->role??'admin')?></span>
    </div>
    <a href="<?=PX_ADMIN_URL?>/logout.php" class="btn btn-secondary btn-sm" style="width:100%;justify-content:center">
      <i class="fa fa-right-from-bracket"></i> Logout
    </a>
    <a href="<?=CRM_ADMIN_URL?>/index.php" class="btn btn-secondary btn-sm" style="width:100%;justify-content:center;margin-top:6px">
      <i class="fa fa-arrow-left"></i> Back to CRM
    </a>
  </div>
</nav>
<!-- Main content area starts here — close in _layout_end.php -->
<main class="px-main">
<script>
  const ham=document.getElementById('mobHam'),ov=document.getElementById('pxOverlay'),sb=document.getElementById('pxSidebar');
  if(ham){ham.addEventListener('click',()=>{sb.classList.toggle('open');ov.classList.toggle('open')});
  ov.addEventListener('click',()=>{sb.classList.remove('open');ov.classList.remove('open')})};
  // Theme switcher
  (function(){
    var saved=localStorage.getItem('px_admin_theme')||<?=json_encode(pxSetting('portal_theme','default'))?> ;
    if(saved&&saved!=='default')document.documentElement.setAttribute('data-theme',saved);
  })();
  function pxSetTheme(t){
    if(t==='default')document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme',t);
    localStorage.setItem('px_admin_theme',t);
    document.querySelectorAll('[id^=px-theme-btn-]').forEach(function(b){
      var isActive=b.id==='px-theme-btn-'+t;
      b.style.borderColor=isActive?'#fff':'transparent';
      b.style.boxShadow=isActive?'0 0 0 2px rgba(255,255,255,.3)':'';
    });
  }
  // Apply saved theme on load (before paint)
  document.addEventListener('DOMContentLoaded',function(){var t=localStorage.getItem('px_admin_theme')||'default';pxSetTheme(t);});
</script>
