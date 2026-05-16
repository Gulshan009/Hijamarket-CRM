<?php
// Admin panel layout — $pageTitle, $pageSection, $admin must be set before include
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($pageTitle??'Admin')?> — <?=MLM_BRAND?> Admin</title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>
/* ── Layout shell ── */
.mlm-wrap{display:flex;min-height:100vh;width:100%}
.mlm-sidebar{width:var(--sw);background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-right:1px solid var(--bor);display:flex;flex-direction:column;position:fixed;top:0;left:0;height:100vh;overflow-y:auto;z-index:200;transition:transform .28s cubic-bezier(.4,0,.2,1)}
.mlm-main{margin-left:var(--sw);flex:1;padding:28px;min-width:0}
/* ── Sidebar pieces ── */
.sidebar-logo{padding:20px 18px 14px;border-bottom:1px solid var(--bor);display:flex;align-items:center;gap:12px;flex-shrink:0}
.sidebar-logo .logo-icon{width:36px;height:36px;background:linear-gradient(135deg,#f59e0b,#ef4444);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0}
.sidebar-nav{padding:12px 8px;flex:1;overflow-y:auto}
.sidebar-nav a{display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:10px;color:var(--fg2);font-size:13px;text-decoration:none;transition:var(--tr);margin-bottom:2px;white-space:nowrap}
.sidebar-nav a:hover{background:var(--glass-hover);color:var(--fg)}
.sidebar-nav a.active{background:rgba(245,158,11,.12);color:#f59e0b;border:1px solid rgba(245,158,11,.25)}
.sidebar-nav a i{width:18px;text-align:center;font-size:14px;flex-shrink:0}
.sidebar-nav .nav-section{font-size:10px;text-transform:uppercase;letter-spacing:1px;color:var(--muted,#4f5672);padding:10px 12px 4px;margin-top:4px}
.sidebar-footer{padding:14px 16px;border-top:1px solid var(--bor);flex-shrink:0}
/* ── Mobile topbar ── */
.mlm-topbar{display:none;position:fixed;top:0;left:0;right:0;height:56px;background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-bottom:1px solid var(--bor);z-index:150;align-items:center;padding:0 16px;gap:14px}
.mlm-topbar .brand-text{font-weight:800;font-size:15px;color:var(--fg);flex:1}
.mlm-topbar .brand-text span{color:var(--ora);font-size:11px;margin-left:4px}
.mob-ham{background:none;border:1px solid var(--bor);border-radius:8px;width:38px;height:38px;color:var(--fg2);cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:15px}
.mob-ham:hover{background:var(--glass-hover);color:var(--fg)}
/* ── Sidebar overlay ── */
.mlm-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:190;backdrop-filter:blur(2px)}
.mlm-overlay.open{display:block}
/* ── Shared components ── */
.card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:20px;margin-bottom:16px}
.badge{display:inline-flex;align-items:center;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.3px;gap:4px}
.badge-success,.badge-green{background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.badge-danger,.badge-red{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.badge-warning,.badge-orange{background:rgba(251,191,36,.12);color:#fbbf24;border:1px solid rgba(251,191,36,.2)}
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
/* ── Page content pieces ── */
.page-header{margin-bottom:24px;display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px}
.page-header h1{font-size:22px;font-weight:700;color:var(--fg)}
.page-header p{color:var(--fg2);font-size:13px;margin-top:4px}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:16px;margin-bottom:24px}
.stat-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:18px 20px}
.stat-card .label{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:6px}
.stat-card .value{font-size:24px;font-weight:700;color:var(--fg)}
.stat-card .sub{font-size:12px;color:var(--fg3);margin-top:3px}
.tbl-wrap{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);overflow-x:auto;-webkit-overflow-scrolling:touch}
.tbl-wrap-inner{overflow-x:auto;-webkit-overflow-scrolling:touch}
.tbl-wrap table{min-width:600px}
.tbl-head{padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.tbl-head h3{font-size:15px;font-weight:600}
.mlm-theme-toggle{display:flex;align-items:center;gap:8px;padding:8px 12px;border-radius:10px;background:rgba(255,255,255,.03);border:1px solid var(--bor);margin-bottom:8px}
.mlm-theme-toggle .th-icon{font-size:12px;color:var(--fg3);flex-shrink:0}
.mlm-theme-dots{display:flex;gap:6px;margin-left:auto}
.mlm-theme-dots button{width:22px;height:22px;border-radius:50%;border:2px solid transparent;cursor:pointer;transition:.2s;padding:0;position:relative}
.mlm-theme-dots button:hover{transform:scale(1.18);box-shadow:0 0 10px rgba(255,255,255,.15)}
.mlm-theme-dots button.active{border-color:rgba(255,255,255,.8);box-shadow:0 0 12px rgba(255,255,255,.25)}
/* ── Responsive ── */
@media(max-width:900px){
  .mlm-main{padding:20px}
  .stat-grid{grid-template-columns:repeat(auto-fill,minmax(160px,1fr))}
}
@media(max-width:768px){
  .mlm-topbar{display:flex}
  .mlm-sidebar{transform:translateX(-100%)}
  .mlm-sidebar.open{transform:translateX(0)}
  .mlm-main{margin-left:0;padding:16px;padding-top:72px}
  .page-header{margin-bottom:16px}
  .page-header h1{font-size:18px}
  .stat-grid{grid-template-columns:repeat(2,1fr);gap:12px}
  .stat-card{padding:14px}
  .stat-card .value{font-size:20px}
  .tbl-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
  .tbl-head{padding:12px 14px}
  .btn-sm{padding:6px 10px;font-size:12px}
  .card{padding:16px}
  .form-control{font-size:16px}/* prevent iOS zoom */
}
@media(max-width:480px){
  .stat-grid{grid-template-columns:1fr 1fr}
  .mlm-main{padding:12px;padding-top:68px}
  .page-header{flex-direction:column;align-items:flex-start}
  .card{padding:14px}
}
</style>
</head><body>
<!-- Mobile topbar -->
<div class="mlm-topbar">
  <button class="mob-ham" onclick="mlmToggleSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
  <div class="brand-text"><?=e(MLM_BRAND)?><span>Admin</span></div>
  <a href="<?=MLM_ADMIN_URL?>/logout.php" style="color:var(--red);font-size:13px;display:flex;align-items:center;gap:6px;padding:7px 12px;border:1px solid rgba(248,113,113,.2);border-radius:8px;background:rgba(248,113,113,.07)">
    <i class="fa fa-right-from-bracket"></i>
  </a>
</div>
<!-- Sidebar overlay -->
<div class="mlm-overlay" id="mlm-overlay" onclick="mlmToggleSidebar()"></div>
<div class="mlm-wrap">
<aside class="mlm-sidebar" id="mlm-sidebar">
  <div class="sidebar-logo">
    <div class="logo-icon"><i class="fa fa-shield-halved" style="color:#fff"></i></div>
    <div style="font-weight:700;font-size:14px;color:var(--fg)"><?=e(MLM_BRAND)?> <span style="font-size:11px;color:var(--ora)">Admin</span></div>
    <button class="mob-ham" onclick="mlmToggleSidebar()" style="margin-left:auto;display:none" id="sidebar-close"><i class="fa fa-xmark"></i></button>
  </div>
  <nav class="sidebar-nav">
    <?php $s=$pageSection??''; $base=MLM_ADMIN_URL;
    $sections=[
      'OVERVIEW'  => [['index','fa-gauge-high','Dashboard'],['business_overview','fa-chart-pie','Business Overview'],['users','fa-users','Users'],['transactions','fa-list','Transactions']],
      'CONFIG'    => [['level_requirements','fa-layer-group','Level Requirements'],['income_rates','fa-percent','Income Rates'],['service_config','fa-boxes-stacked','Services & Packages']],
      'COPY TRADE'=> [['ct_masters','fa-chart-line','CT Masters'],['ct_profit_deduction','fa-money-bill-transfer','Profit Deduction']],
      'FINANCE'   => [['service_investments','fa-briefcase','Service Investments'],['cashback_release','fa-circle-dollar-to-slot','Cashback Release'],['matching_income','fa-arrows-split-up-and-left','Matching Income'],['commissions','fa-chart-bar','Commissions'],['withdrawals','fa-upload','Withdrawals']],
      'TOOLS'     => [['user_reparent','fa-code-branch','Re-parent User'],['income_guide','fa-book-open','Income Guide']],
      'REPORTS'   => [['reports','fa-chart-pie','Reports']],
      'AUDIT'     => [['audit_log','fa-clipboard-check','Audit Log']],
    ];
    foreach($sections as $secTitle=>$items):?>
    <span class="nav-section"><?=e($secTitle)?></span>
    <?php foreach($items as [$page,$icon,$label]):?>
    <a href="<?=$base?>/<?=$page?>.php" class="<?=$s===$page?'active':''?>" onclick="if(window.innerWidth<=768)mlmToggleSidebar()">
      <i class="fa <?=e($icon)?>"></i> <?=e($label)?>
    </a>
    <?php endforeach; endforeach; ?>
  </nav>
  <div class="sidebar-footer">
    <div style="font-size:12px;color:var(--fg3);margin-bottom:10px">
      <i class="fa fa-user-shield"></i> <?=e($admin->name)?>
      <span class="badge badge-orange" style="margin-left:6px"><?=e($admin->role)?></span>
    </div>
    <div class="mlm-theme-toggle">
      <i class="fa fa-palette th-icon"></i>
      <span style="font-size:11px;color:var(--fg3)">Theme</span>
      <div class="mlm-theme-dots">
        <button id="mlm-t-default" onclick="setTheme('default');mlmMT('default')" title="Blue" style="background:linear-gradient(135deg,#6c8cff,#4a6ef5)"></button>
        <button id="mlm-t-emerald" onclick="setTheme('emerald');mlmMT('emerald')" title="Emerald" style="background:linear-gradient(135deg,#10b981,#059669)"></button>
        <button id="mlm-t-rose" onclick="setTheme('rose');mlmMT('rose')" title="Rose" style="background:linear-gradient(135deg,#f472b6,#db2777)"></button>
        <button id="mlm-t-light" onclick="setTheme('light');mlmMT('light')" title="Light" style="background:linear-gradient(135deg,#e2e8f0,#c7d2fe)"></button>
        <button id="mlm-t-marigold" onclick="setTheme('marigold');mlmMT('marigold')" title="Marigold" style="background:linear-gradient(135deg,#f5a623,#e89410)"></button>
      </div>
    </div>
    <a href="<?=CRM_ADMIN_URL?>" class="btn btn-sm" style="width:100%;justify-content:center;margin-bottom:6px;background:rgba(108,140,255,.1);color:#6c8cff;border:1px solid rgba(108,140,255,.2)">
      <i class="fa fa-arrow-left"></i> Back to CRM Admin
    </a>
    <a href="<?=MLM_BASE_URL?>/migrate.php" class="btn btn-sm" style="width:100%;justify-content:center;margin-bottom:6px;background:rgba(251,191,36,.08);color:#fbbf24;border:1px solid rgba(251,191,36,.2)">
      <i class="fa fa-database"></i> DB Migrations
    </a>
    <a href="<?=$base?>/logout.php" class="btn btn-sm" style="width:100%;justify-content:center;background:rgba(248,113,113,.1);color:#f87171;border:1px solid rgba(248,113,113,.2)">
      <i class="fa fa-right-from-bracket"></i> Logout
    </a>
  </div>
</aside>
<main class="mlm-main">
<script>
function mlmToggleSidebar(){var s=document.getElementById('mlm-sidebar'),o=document.getElementById('mlm-overlay'),c=document.getElementById('sidebar-close');s.classList.toggle('open');o.classList.toggle('open');if(c)c.style.display=s.classList.contains('open')?'flex':'none';}
function mlmMT(k){['default','emerald','rose','light','marigold'].forEach(function(t){var b=document.getElementById('mlm-t-'+t);if(!b)return;if(t===k){b.classList.add('active');}else{b.classList.remove('active');}});}
document.addEventListener('DOMContentLoaded',function(){mlmMT(localStorage.getItem(typeof _themeKey!=='undefined'?_themeKey:'crm_theme_admin')||'default');});
</script>
<?php
if (!empty($_SESSION['mlm_admin_flash'])):
    foreach ($_SESSION['mlm_admin_flash'] as $f): ?>
    <div class="alert alert-<?=e($f['type'])?>" style="margin-bottom:16px">
      <?=e($f['msg'])?>
    </div>
<?php endforeach;
    unset($_SESSION['mlm_admin_flash']);
endif;
?>
