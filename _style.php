<?php $__sp=basename(dirname($_SERVER['PHP_SELF']??'')); $__tk=in_array($__sp,['admin','ib'])?'crm_theme_'.$__sp:'crm_theme_client'; ?><script>!function(){var t=localStorage.getItem('<?=$__tk?>');if(t&&t!=='default')document.documentElement.setAttribute('data-theme',t)}()</script>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* ═══════════════════════════════════════════════════════
   GLASSMORPHISM THEME v2 — ForexCRM
   ═══════════════════════════════════════════════════════ */
:root{
    /* ─ Background ─ */
    --bg:#060910; --bg2:rgba(12,16,30,.8); --bg-mesh:radial-gradient(ellipse at 20% 0%,rgba(79,140,255,.10) 0%,transparent 50%),radial-gradient(ellipse at 80% 100%,rgba(167,139,250,.08) 0%,transparent 50%),radial-gradient(ellipse at 50% 50%,rgba(34,197,94,.05) 0%,transparent 60%);

    /* ─ Glass ─ */
    --glass:rgba(13,17,32,.58); --glass2:rgba(18,23,44,.65); --glass3:rgba(22,28,52,.5);
    --glass-b:blur(20px); --glass-bor:rgba(255,255,255,.07);
    --glass-hi:rgba(255,255,255,.04); --glass-hover:rgba(79,140,255,.07);

    /* ─ Semantic ─ */
    --card:rgba(15,19,35,.68); --card2:rgba(22,27,50,.62);
    --inp:rgba(18,23,44,.75); --inp-focus:rgba(79,140,255,.1);

    /* ─ Accent ─ */
    --acc:#6c8cff; --acc2:#5a7aff; --acc3:#4a6ef5;
    --acc-g:rgba(108,140,255,.13); --acc-glow:0 0 24px rgba(108,140,255,.18);

    /* ─ Semantic colors ─ */
    --green:#34d399; --green2:#22c55e; --green-g:rgba(52,211,153,.11);
    --red:#f87171;   --red2:#ef4444;   --red-g:rgba(248,113,113,.11);
    --ora:#fbbf24;   --ora2:#f59e0b;   --ora-g:rgba(251,191,36,.11);
    --pur:#a78bfa;   --pur2:#8b5cf6;   --pur-g:rgba(167,139,250,.11);
    --sky:#38bdf8;   --sky-g:rgba(56,189,248,.11);

    /* ─ Text ─ */
    --fg:#edf0f7; --fg2:#6b7394; --fg3:#8892b0; --muted:#4f5672;

    /* ─ Borders ─ */
    --bor:rgba(255,255,255,.07); --bor2:rgba(255,255,255,.04); --bor3:rgba(255,255,255,.02);
    --bor-acc:rgba(108,140,255,.28); --bor-green:rgba(52,211,153,.25);
    --bor-red:rgba(248,113,113,.25); --bor-ora:rgba(251,191,36,.25);

    /* ─ Compat aliases (old names) ─ */
    --primary:var(--acc); --border:var(--bor); --bg-body:var(--bg); --card-bg:var(--card); --fg-secondary:var(--fg2);

    /* ─ Radii & Shadows ─ */
    --r:16px; --rs:10px; --rr:22px; --rxs:7px;
    --sh:0 8px 32px rgba(0,0,0,.45),0 0 0 1px rgba(255,255,255,.04);
    --sh-lg:0 20px 60px rgba(0,0,0,.55),0 0 0 1px rgba(255,255,255,.05);
    --sh-glow:0 4px 28px rgba(108,140,255,.15);
    --sh-up:0 -4px 24px rgba(0,0,0,.3);
    --tr:.22s cubic-bezier(.4,0,.2,1);

    /* ─ Sidebar width ─ */
    --sw:262px; --sw-c:68px;
}

/* ═══════════════════════════════════════════════════════
   COLOR THEMES
   ═══════════════════════════════════════════════════════ */

/* ── Midnight Emerald ── */
[data-theme="emerald"]{
    --acc:#10b981;--acc2:#059669;--acc3:#047857;
    --acc-g:rgba(16,185,129,.13);--acc-glow:0 0 24px rgba(16,185,129,.18);
    --bor-acc:rgba(16,185,129,.28);
    --sh-glow:0 4px 28px rgba(16,185,129,.15);
    --bg-mesh:radial-gradient(ellipse at 20% 0%,rgba(16,185,129,.10) 0%,transparent 50%),radial-gradient(ellipse at 80% 100%,rgba(5,150,105,.08) 0%,transparent 50%),radial-gradient(ellipse at 50% 50%,rgba(52,211,153,.06) 0%,transparent 60%);
}
[data-theme="emerald"] .bg-orb-1{background:rgba(16,185,129,.13)}
[data-theme="emerald"] .bg-orb-2{background:rgba(5,150,105,.1)}
[data-theme="emerald"] .bg-orb-3{background:rgba(52,211,153,.08)}
[data-theme="emerald"] .nav-item.active,[data-theme="emerald"] .sidebar-nav a.active{background:rgba(16,185,129,.12)!important}
[data-theme="emerald"] code,[data-theme="emerald"] kbd{background:rgba(16,185,129,.1);border-color:rgba(16,185,129,.18);color:#6ee7b7}

/* ── Neon Rose ── */
[data-theme="rose"]{
    --acc:#f472b6;--acc2:#ec4899;--acc3:#db2777;
    --acc-g:rgba(244,114,182,.13);--acc-glow:0 0 24px rgba(244,114,182,.18);
    --bor-acc:rgba(244,114,182,.28);
    --sh-glow:0 4px 28px rgba(244,114,182,.15);
    --bg-mesh:radial-gradient(ellipse at 20% 0%,rgba(244,114,182,.10) 0%,transparent 50%),radial-gradient(ellipse at 80% 100%,rgba(236,72,153,.08) 0%,transparent 50%),radial-gradient(ellipse at 50% 50%,rgba(219,39,119,.05) 0%,transparent 60%);
}
[data-theme="rose"] .bg-orb-1{background:rgba(244,114,182,.13)}
[data-theme="rose"] .bg-orb-2{background:rgba(236,72,153,.1)}
[data-theme="rose"] .bg-orb-3{background:rgba(219,39,119,.07)}
[data-theme="rose"] .nav-item.active,[data-theme="rose"] .sidebar-nav a.active{background:rgba(244,114,182,.12)!important}
[data-theme="rose"] code,[data-theme="rose"] kbd{background:rgba(244,114,182,.1);border-color:rgba(244,114,182,.18);color:#fbb6ce}

/* ── Light Theme ── */
[data-theme="light"]{
    --bg:#f8f9fc; --bg2:#fff; --bg-mesh:radial-gradient(ellipse at 20% 0%,rgba(79,140,255,.05) 0%,transparent 50%),radial-gradient(ellipse at 80% 100%,rgba(167,139,250,.04) 0%,transparent 50%);
    --glass:rgba(255,255,255,.7); --glass2:rgba(255,255,255,.85); --glass3:rgba(245,247,251,.9);
    --glass-b:blur(16px); --glass-bor:rgba(79,140,255,.12); --glass-hi:rgba(255,255,255,.3); --glass-hover:rgba(79,140,255,.05);
    --card:rgba(255,255,255,.5); --card2:rgba(245,247,251,.7);
    --inp:rgba(255,255,255,.6); --inp-focus:rgba(79,140,255,.08);
    --acc:#4f8cff; --acc2:#3d7ae8; --acc3:#2d5fcc;
    --acc-g:rgba(79,140,255,.15); --acc-glow:0 0 24px rgba(79,140,255,.15);
    --bor-acc:rgba(79,140,255,.35); --sh-glow:0 4px 28px rgba(79,140,255,.12);
    --fg:#1a1d2e; --fg2:#4b5069; --muted:#9ca3af;
    --sh:0 4px 16px rgba(0,0,0,.06),0 0 0 1px rgba(79,140,255,.08);
    --sh-lg:0 12px 40px rgba(0,0,0,.08),0 0 0 1px rgba(79,140,255,.1);
    --red:#ef4444; --green:#22c55e; --ora:#f59e0b;
}
[data-theme="light"] .bg-orb-1{background:rgba(79,140,255,.06)}
[data-theme="light"] .bg-orb-2{background:rgba(167,139,250,.04)}
[data-theme="light"] .bg-orb-3{background:rgba(52,211,153,.03)}
[data-theme="light"] .nav-item.active,[data-theme="light"] .sidebar-nav a.active{background:rgba(79,140,255,.12)!important}
[data-theme="light"] code,[data-theme="light"] kbd{background:rgba(79,140,255,.1);border-color:rgba(79,140,255,.22);color:#3d7ae8}
[data-theme="light"] body{color:var(--fg);background:var(--bg)}
[data-theme="light"] .sidebar{background:rgba(255,255,255,.5);border-right-color:rgba(79,140,255,.1)}
[data-theme="light"] .topbar,.top-bar{background:rgba(255,255,255,.6);border-bottom-color:rgba(79,140,255,.1)}
[data-theme="light"] input,[data-theme="light"] textarea,[data-theme="light"] select{background:rgba(255,255,255,.8);color:var(--fg);border-color:rgba(79,140,255,.15)}
[data-theme="light"] input:focus,[data-theme="light"] textarea:focus,[data-theme="light"] select:focus{border-color:rgba(79,140,255,.3);background:#fff}
[data-theme="light"] .btn-outline{color:var(--acc);border-color:var(--acc)}
[data-theme="light"] .btn-outline:hover{background:var(--acc-g)}
[data-theme="light"] table tr:nth-child(even){background:rgba(79,140,255,.04)}
[data-theme="light"] table tr:hover{background:rgba(79,140,255,.08)}
[data-theme="light"] a:not(.btn){color:var(--acc)}
[data-theme="light"] .badge-orange{background:rgba(245,158,11,.2);color:#b45309}
[data-theme="light"] .badge-green{background:rgba(34,197,94,.2);color:#166534}
[data-theme="light"] .badge-red{background:rgba(239,68,68,.2);color:#b91c1c}
/* Light theme: fix invisible placeholders, options, toggles, scrollbar, modal controls */
[data-theme="light"] .form-control{color-scheme:light}
[data-theme="light"] .form-control::placeholder{color:#9ca3af}
[data-theme="light"] select.form-control option{background:#fff !important;color:#1a1d2e !important}
[data-theme="light"] select.form-control optgroup{background:#f8f9fc !important;color:#4b5069 !important}
[data-theme="light"] ::-webkit-scrollbar-thumb{background:rgba(79,140,255,.25)}
[data-theme="light"] ::-webkit-scrollbar-thumb:hover{background:rgba(79,140,255,.45)}
[data-theme="light"] .modal-close{background:rgba(0,0,0,.05);border-color:rgba(0,0,0,.1);color:var(--fg2)}
[data-theme="light"] .toggle-wrap input[type=checkbox]{background:rgba(0,0,0,.12);border-color:rgba(0,0,0,.15)}
[data-theme="light"] .btn-outline{background:rgba(79,140,255,.06);color:var(--acc3);border-color:rgba(79,140,255,.35)}
[data-theme="light"] .btn-outline:hover{background:var(--acc-g);color:var(--acc2)}
[data-theme="light"] .tab-btn{color:var(--fg2)}
[data-theme="light"] .tab-btn.active{background:var(--acc);color:#fff;border-color:var(--acc2)}
[data-theme="light"] .tab-btn:hover{background:var(--acc-g);color:var(--acc2);border-color:var(--bor-acc)}
[data-theme="light"] .summary-strip a{color:var(--fg2)}
[data-theme="light"] .summary-strip a.active{background:var(--acc);color:#fff;border-color:var(--acc2)}
[data-theme="light"] .summary-strip a:hover{color:var(--acc2)}
[data-theme="light"] .nav-label,[data-theme="light"] .nav-item{color:var(--fg2)}
[data-theme="light"] .section-title{color:var(--muted)}
[data-theme="light"] th{color:var(--fg2);background:rgba(79,140,255,.06)}
[data-theme="light"] td{color:var(--fg)}
[data-theme="light"] .card-header h2,[data-theme="light"] .card h2{color:var(--fg)}
[data-theme="light"] .stat-card .val{color:var(--fg)}
[data-theme="light"] .stat-card .lbl{color:var(--fg2)}
[data-theme="light"] .page-hdr h1{color:var(--fg)}
[data-theme="light"] .modal-header h3{color:var(--fg)}
[data-theme="light"] .modal-body,.modal-body *:not(.badge):not(.btn):not(a):not(code){color:var(--fg)}
[data-theme="light"] .top-bar{background:rgba(255,255,255,.95) !important}
[data-theme="light"] .sidebar{background:rgba(255,255,255,.97) !important}
[data-theme="light"] .breadcrumb{color:var(--fg2)}

/* ── Marigold Yellow ── */
[data-theme="marigold"]{
    --acc:#f5a623;--acc2:#e89410;--acc3:#c97d08;
    --acc-g:rgba(245,166,35,.13);--acc-glow:0 0 24px rgba(245,166,35,.20);
    --bor-acc:rgba(245,166,35,.30);
    --sh-glow:0 4px 28px rgba(245,166,35,.18);
    --bg-mesh:radial-gradient(ellipse at 20% 0%,rgba(245,166,35,.11) 0%,transparent 50%),radial-gradient(ellipse at 80% 100%,rgba(232,148,16,.09) 0%,transparent 50%),radial-gradient(ellipse at 50% 50%,rgba(251,191,36,.07) 0%,transparent 60%);
}
[data-theme="marigold"] .bg-orb-1{background:rgba(245,166,35,.14)}
[data-theme="marigold"] .bg-orb-2{background:rgba(232,148,16,.10)}
[data-theme="marigold"] .bg-orb-3{background:rgba(201,125,8,.07)}
[data-theme="marigold"] .nav-item.active,[data-theme="marigold"] .sidebar-nav a.active{background:rgba(245,166,35,.14)!important}
[data-theme="marigold"] code,[data-theme="marigold"] kbd{background:rgba(245,166,35,.10);border-color:rgba(245,166,35,.20);color:#fde68a}

*{margin:0;padding:0;box-sizing:border-box}
::-webkit-scrollbar{width:5px;height:5px}
::-webkit-scrollbar-track{background:transparent}
::-webkit-scrollbar-thumb{background:rgba(255,255,255,.09);border-radius:10px}
::-webkit-scrollbar-thumb:hover{background:rgba(255,255,255,.16)}
html{scroll-behavior:smooth}
body{font-family:'Inter',-apple-system,BlinkMacSystemFont,sans-serif;background:var(--bg);color:var(--fg);min-height:100vh;line-height:1.55;-webkit-font-smoothing:antialiased;display:flex;background-image:var(--bg-mesh);background-attachment:fixed;font-size:14px}
a{color:inherit;text-decoration:none}

/* ─ Code ─ */
code,kbd{background:rgba(108,140,255,.1);border:1px solid rgba(108,140,255,.18);color:#a5b4fc;padding:1px 7px;border-radius:5px;font-family:'JetBrains Mono','Fira Code','Courier New',monospace;font-size:12px}

/* ─ Animated mesh BG orbs ─ */
.bg-orb{position:fixed;border-radius:50%;filter:blur(100px);opacity:.3;pointer-events:none;z-index:0;animation:orbFloat 22s ease-in-out infinite alternate}
.bg-orb-1{width:460px;height:460px;background:rgba(108,140,255,.14);top:-130px;left:-80px;animation-delay:0s}
.bg-orb-2{width:400px;height:400px;background:rgba(167,139,250,.11);bottom:-110px;right:-50px;animation-delay:-8s}
.bg-orb-3{width:300px;height:300px;background:rgba(52,211,153,.08);top:40%;left:50%;animation-delay:-16s}
@keyframes orbFloat{0%{transform:translate(0,0) scale(1)}50%{transform:translate(28px,-22px) scale(1.07)}100%{transform:translate(-14px,26px) scale(.94)}}

/* ━━━ SIDEBAR ━━━ */
.sidebar{width:var(--sw);height:100vh;background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-right:1px solid var(--glass-bor);position:fixed;left:0;top:0;display:flex;flex-direction:column;transition:width .3s var(--tr);z-index:100;overflow:hidden}
.sidebar.collapsed{width:var(--sw-c)}
.sidebar.collapsed .nav-label,.sidebar.collapsed .section-title,.sidebar.collapsed .brand-text,.sidebar.collapsed .sidebar-footer-text,.sidebar.collapsed .sidebar-brand span{display:none}
.sidebar.collapsed .nav-item{justify-content:center;padding:10px}
.sidebar.collapsed .nav-item i{margin:0;font-size:16px}
.sidebar-header{padding:18px 16px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--glass-bor);min-height:64px;flex-shrink:0}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--acc);font-size:16px;font-weight:800;letter-spacing:-.2px}
.brand i{font-size:20px;filter:drop-shadow(0 0 10px rgba(108,140,255,.5));flex-shrink:0}
.sidebar-brand{display:flex;align-items:center;gap:10px;padding:18px 16px 16px;font-size:15px;font-weight:800;color:var(--acc);border-bottom:1px solid var(--glass-bor);letter-spacing:-.2px;flex-shrink:0}
.sidebar-brand i{font-size:20px;filter:drop-shadow(0 0 10px rgba(108,140,255,.5))}
.toggle-btn{background:rgba(255,255,255,.05);border:1px solid var(--glass-bor);color:var(--fg2);width:30px;height:30px;border-radius:8px;cursor:pointer;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:all var(--tr)}
.toggle-btn:hover{background:rgba(255,255,255,.09);color:var(--fg);border-color:rgba(255,255,255,.12)}
.toggle-btn i{font-size:11px;transition:transform .3s}
.sidebar.collapsed .toggle-btn i{transform:rotate(180deg)}
.sidebar-nav{flex:1;overflow-y:auto;padding:14px 10px;scrollbar-width:thin}
.sidebar-sep{height:1px;background:var(--glass-bor);margin:10px 6px}
.section-title{font-size:9px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:1.4px;padding:0 12px;margin:16px 0 6px;display:flex;align-items:center;gap:6px}
.section-title::after{content:'';flex:1;height:1px;background:var(--bor2)}
.nav-item,.sidebar-nav a{display:flex;align-items:center;gap:10px;padding:8px 12px;color:var(--fg2);text-decoration:none;border-radius:var(--rs);font-size:12.5px;font-weight:500;transition:all var(--tr);margin-bottom:1px;position:relative;border:1px solid transparent;white-space:nowrap}
.nav-item:hover,.sidebar-nav a:hover{background:var(--glass-hover);color:var(--fg);border-color:rgba(255,255,255,.04)}
.nav-item.active,.sidebar-nav a.active{background:rgba(108,140,255,.14);color:#fff;border-color:var(--bor-acc);box-shadow:var(--sh-glow)}
.nav-item.active i,.sidebar-nav a.active i{color:var(--acc);filter:drop-shadow(0 0 6px rgba(108,140,255,.4))}
.nav-item i,.sidebar-nav a i{width:18px;text-align:center;font-size:14px;flex-shrink:0;color:inherit}
.nav-label{flex:1}
.nav-badge{background:rgba(248,113,113,.22);color:var(--red);font-size:9.5px;font-weight:700;padding:1px 7px;border-radius:10px;margin-left:auto;flex-shrink:0}
.nav-badge.blue{background:var(--acc-g);color:var(--acc)}
.nav-badge.green{background:var(--green-g);color:var(--green)}
.sidebar-footer{padding:12px;border-top:1px solid var(--glass-bor);flex-shrink:0}
.sidebar-logout,.logout-btn{display:flex;align-items:center;gap:9px;padding:9px 12px;color:var(--fg2);text-decoration:none;border-radius:var(--rs);font-size:12.5px;font-weight:500;transition:all var(--tr);width:100%;border:1px solid transparent}
.sidebar-logout:hover,.logout-btn:hover{background:rgba(248,113,113,.09);color:var(--red);border-color:rgba(248,113,113,.18)}
.sidebar-logout i,.logout-btn i{width:18px;text-align:center;font-size:14px;flex-shrink:0}

/* ━━━ MAIN WRAPPER ━━━ */
.main-wrapper{flex:1;margin-left:var(--sw);min-height:100vh;display:flex;flex-direction:column;transition:margin-left .3s var(--tr);overflow-x:clip;position:relative;z-index:1}
.main-wrapper.collapsed{margin-left:var(--sw-c)}

/* ━━━ TOPBAR ━━━ */
.topbar,.top-bar{height:62px;background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border-bottom:1px solid var(--glass-bor);display:flex;align-items:center;justify-content:space-between;padding:0 28px;position:sticky;top:0;z-index:50;flex-shrink:0}
.top-bar-left,.topbar-left{display:flex;align-items:center;gap:12px;font-size:14px;font-weight:600;color:var(--fg)}
.top-bar-right,.topbar-right{display:flex;align-items:center;gap:12px}
.top-bar-title{font-size:15px;font-weight:700;color:var(--fg);letter-spacing:-.2px}
.notif-btn{position:relative;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.12);color:var(--fg2);width:38px;height:38px;border-radius:var(--rs);cursor:pointer;display:flex;align-items:center;justify-content:center;text-decoration:none;transition:all var(--tr);font-size:15px}
.notif-btn:hover{border-color:var(--bor-acc);color:var(--acc);background:var(--acc-g);transform:translateY(-1px)}
.notif-dot{position:absolute;top:6px;right:6px;width:8px;height:8px;border-radius:50%;background:var(--red);box-shadow:0 0 8px rgba(248,113,113,.7);animation:pulse 2s ease infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.5}}
.user-chip{display:flex;align-items:center;gap:8px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.10);border-radius:var(--rs);padding:7px 14px;font-size:13px;font-weight:600;color:var(--fg);backdrop-filter:blur(8px)}
.user-chip i{color:var(--acc);filter:drop-shadow(0 0 4px rgba(108,140,255,.3))}
/* Theme switcher button — distinct pill style so it's always obvious */
.theme-switcher-btn{display:inline-flex;align-items:center;gap:7px;background:rgba(108,140,255,.25);border:1.5px solid var(--acc);border-radius:20px;padding:8px 18px;font-size:12.5px;font-weight:700;color:#fff;cursor:pointer;transition:all var(--tr);letter-spacing:.2px;box-shadow:0 0 16px rgba(108,140,255,.18);margin-right:8px}
.theme-switcher-btn:hover{background:rgba(108,140,255,.35);box-shadow:0 0 24px rgba(108,140,255,.28);transform:translateY(-2px);border-color:#fff}
.theme-switcher-btn i{font-size:13px}
.topbar-user{display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600}
.topbar-user i{color:var(--acc)}
.menu-toggle{background:rgba(255,255,255,.04);border:1px solid var(--glass-bor);color:var(--fg2);width:38px;height:38px;border-radius:var(--rs);cursor:pointer;display:none;align-items:center;justify-content:center}
.page-content{flex:1;padding:0}

/* ━━━ CONTAINER ━━━ */
.container{padding:28px 32px;width:100%;box-sizing:border-box;max-width:1600px}

/* ━━━ PAGE HEADER ━━━ */
.page-hdr{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:28px;flex-wrap:wrap;gap:14px}
.page-hdr h1{font-size:21px;font-weight:800;letter-spacing:-.4px;display:flex;align-items:center;gap:10px}
.page-hdr h1 i{color:var(--acc);filter:drop-shadow(0 0 8px rgba(108,140,255,.35));font-size:18px}
.page-hdr-right{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.breadcrumb{font-size:12px;color:var(--fg2);margin-top:5px;display:flex;align-items:center;gap:6px}
.breadcrumb a{color:var(--acc);text-decoration:none}
.breadcrumb a:hover{text-decoration:underline}
.breadcrumb-sep{color:var(--muted);font-size:10px}

/* ━━━ STAT CARDS ━━━ */
.stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(185px,1fr));gap:16px;margin-bottom:26px}
.stat-card{background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);border-radius:var(--r);padding:22px 24px;transition:all var(--tr);position:relative;overflow:hidden;cursor:default}
.stat-card::before{content:'';position:absolute;top:0;left:0;right:0;height:2px;background:linear-gradient(90deg,var(--acc),rgba(108,140,255,.3));opacity:0;transition:opacity var(--tr)}
.stat-card::after{content:'';position:absolute;inset:0;background:linear-gradient(135deg,rgba(255,255,255,.025) 0%,transparent 50%);pointer-events:none}
.stat-card:hover{border-color:rgba(108,140,255,.2);transform:translateY(-2px);box-shadow:var(--sh-glow)}
.stat-card:hover::before{opacity:1}
.stat-card .val{font-size:27px;font-weight:800;color:var(--acc);letter-spacing:-.5px;line-height:1.1}
.stat-card .lbl{font-size:10px;color:var(--fg2);text-transform:uppercase;letter-spacing:.9px;margin-top:7px;font-weight:700}
.stat-card .sub{font-size:11.5px;color:var(--fg2);margin-top:5px}
.stat-card .stat-icon{position:absolute;right:20px;top:50%;transform:translateY(-50%);font-size:32px;opacity:.08}
.stat-card.green .val{color:var(--green)} .stat-card.green::before{background:linear-gradient(90deg,var(--green),rgba(52,211,153,.3))} .stat-card.green:hover{border-color:rgba(52,211,153,.2)}
.stat-card.red .val{color:var(--red)}     .stat-card.red::before{background:linear-gradient(90deg,var(--red),rgba(248,113,113,.3))} .stat-card.red:hover{border-color:rgba(248,113,113,.2)}
.stat-card.orange .val{color:var(--ora)}  .stat-card.orange::before{background:linear-gradient(90deg,var(--ora),rgba(251,191,36,.3))} .stat-card.orange:hover{border-color:rgba(251,191,36,.2)}
.stat-card.purple .val{color:var(--pur)}  .stat-card.purple::before{background:linear-gradient(90deg,var(--pur),rgba(167,139,250,.3))} .stat-card.purple:hover{border-color:rgba(167,139,250,.2)}
.stat-card.sky .val{color:var(--sky)}     .stat-card.sky::before{background:linear-gradient(90deg,var(--sky),rgba(56,189,248,.3))}

/* ━━━ SUMMARY STRIP ━━━ */
.summary-strip{display:flex;gap:6px;margin-bottom:20px;flex-wrap:wrap;align-items:center;background:var(--glass);backdrop-filter:var(--glass-b);border:1px solid rgba(255,255,255,.10);border-radius:var(--r);padding:8px 10px}
.summary-strip a,.summary-item{background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.13);border-radius:var(--rs);padding:7px 16px;font-size:12.5px;font-weight:600;color:var(--fg2);text-decoration:none;transition:all var(--tr);display:inline-flex;align-items:center;gap:7px;white-space:nowrap;cursor:pointer}
.summary-strip a:hover{background:rgba(255,255,255,.09);color:var(--fg);border-color:rgba(255,255,255,.22)}
.summary-strip a.active,.summary-item.active{background:var(--acc-g);color:var(--acc);border-color:var(--bor-acc);box-shadow:0 0 14px rgba(108,140,255,.10)}
.summary-strip .sep{width:1px;height:20px;background:var(--glass-bor);margin:0 4px}
.summary-item .s-lbl{font-size:10px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px}
.summary-item .s-val{font-size:18px;font-weight:700}

/* ━━━ GLASS CARDS ━━━ */
.card{background:var(--glass);backdrop-filter:var(--glass-b);-webkit-backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);border-radius:var(--r);padding:24px;margin-bottom:20px;position:relative;overflow:clip}
.card::after{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,255,255,.07),transparent);pointer-events:none;border-radius:var(--r) var(--r) 0 0}
.card-header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:20px}
.card-header h2{font-size:14.5px;font-weight:700;display:flex;align-items:center;gap:9px;letter-spacing:-.1px}
.card-header h2 i{color:var(--acc);font-size:14px;filter:drop-shadow(0 0 6px rgba(108,140,255,.28))}
.card-header-actions{display:flex;gap:8px;align-items:center}

/* ━━━ TABLES ━━━ */
.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;border-radius:var(--rs)}
table{width:100%;border-collapse:collapse;font-size:13px}
thead tr{background:rgba(255,255,255,.03)}
th{color:var(--fg2);font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.9px;padding:11px 16px;text-align:left;border-bottom:1px solid var(--glass-bor);white-space:nowrap}
th:first-child{border-radius:var(--rxs) 0 0 0}
th:last-child{border-radius:0 var(--rxs) 0 0}
td{padding:12px 16px;font-size:13px;border-bottom:1px solid var(--bor2);vertical-align:top;color:var(--fg)}
tbody tr{transition:background var(--tr)}
tbody tr:hover td{background:rgba(108,140,255,.04)}
tbody tr:last-child td{border-bottom:none}
.data-table th{background:rgba(255,255,255,.03)}
.tbl-center{text-align:center}
.tbl-right{text-align:right}
.tbl-mono{font-family:'JetBrains Mono','Fira Code',monospace;font-size:12px}

/* ━━━ BADGES ━━━ */
.badge{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:20px;font-size:10.5px;font-weight:700;white-space:nowrap;letter-spacing:.2px}
.badge::before{content:'';width:5px;height:5px;border-radius:50%;flex-shrink:0}
.badge-green   {background:var(--green-g);color:var(--green);border:1px solid rgba(52,211,153,.18)} .badge-green::before{background:var(--green)}
.badge-red     {background:var(--red-g);  color:var(--red);  border:1px solid rgba(248,113,113,.18)} .badge-red::before{background:var(--red)}
.badge-orange  {background:var(--ora-g);  color:var(--ora);  border:1px solid rgba(251,191,36,.18)} .badge-orange::before{background:var(--ora)}
.badge-info    {background:var(--acc-g);  color:var(--acc);  border:1px solid rgba(108,140,255,.18)} .badge-info::before{background:var(--acc)}
.badge-purple  {background:var(--pur-g);  color:var(--pur);  border:1px solid rgba(167,139,250,.18)} .badge-purple::before{background:var(--pur)}
.badge-sky     {background:var(--sky-g);  color:var(--sky);  border:1px solid rgba(56,189,248,.18)} .badge-sky::before{background:var(--sky)}
.badge-secondary{background:rgba(107,115,148,.1);color:var(--fg2);border:1px solid rgba(107,115,148,.14)} .badge-secondary::before{background:var(--fg2)}
/* No-dot variants */
.badge-nd::before{display:none}

/* ━━━ BUTTONS ━━━ */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:9px 18px;border-radius:var(--rs);font-size:13px;font-weight:600;font-family:inherit;border:1px solid transparent;cursor:pointer;text-decoration:none;transition:all var(--tr);white-space:nowrap;line-height:1.3;color:var(--fg)}
.btn:active{transform:scale(.96)}
.btn-primary{background:linear-gradient(135deg,var(--acc),var(--acc2));color:#fff;border-color:rgba(108,140,255,.35);box-shadow:0 2px 14px rgba(108,140,255,.22)}
.btn-primary:hover{box-shadow:0 4px 22px rgba(108,140,255,.38);border-color:rgba(108,140,255,.55);filter:brightness(1.06)}
.btn-success{background:linear-gradient(135deg,#34d399,#22c55e);color:#fff;border-color:rgba(52,211,153,.35);box-shadow:0 2px 14px rgba(52,211,153,.22)}
.btn-success:hover{box-shadow:0 4px 22px rgba(52,211,153,.38);filter:brightness(1.06)}
.btn-danger{background:linear-gradient(135deg,#f87171,#ef4444);color:#fff;border-color:rgba(248,113,113,.35);box-shadow:0 2px 14px rgba(248,113,113,.22)}
.btn-danger:hover{box-shadow:0 4px 22px rgba(248,113,113,.38);filter:brightness(1.06)}
.btn-warning{background:linear-gradient(135deg,#fbbf24,#f59e0b);color:#000;border-color:rgba(251,191,36,.35);box-shadow:0 2px 14px rgba(251,191,36,.22)}
.btn-warning:hover{box-shadow:0 4px 22px rgba(251,191,36,.38);filter:brightness(1.06)}
.btn-purple{background:linear-gradient(135deg,#a78bfa,#8b5cf6);color:#fff;border-color:rgba(167,139,250,.35);box-shadow:0 2px 14px rgba(167,139,250,.22)}
.btn-purple:hover{box-shadow:0 4px 22px rgba(167,139,250,.38);filter:brightness(1.06)}
.btn-sky{background:linear-gradient(135deg,#38bdf8,#0ea5e9);color:#fff;border-color:rgba(56,189,248,.35);box-shadow:0 2px 14px rgba(56,189,248,.22)}
.btn-sky:hover{box-shadow:0 4px 22px rgba(56,189,248,.38);filter:brightness(1.06)}
.btn-outline{background:rgba(255,255,255,.04);border:1px solid var(--glass-bor);color:var(--fg2)}
.btn-outline:hover{border-color:var(--bor-acc);color:var(--acc);background:rgba(108,140,255,.07)}
.btn-ghost{background:transparent;border:1px solid transparent;color:var(--fg2)}
.btn-ghost:hover{background:rgba(255,255,255,.05);color:var(--fg)}
.btn-sm{padding:6px 13px;font-size:12px;border-radius:8px}
.btn-xs{padding:4px 10px;font-size:11.5px;border-radius:6px;gap:4px}
.btn-lg{padding:12px 24px;font-size:14px;border-radius:12px}
.btn-block{width:100%;display:flex}
.btn-icon{width:36px;height:36px;padding:0;border-radius:var(--rs)}
.btn-icon-sm{width:30px;height:30px;padding:0;border-radius:8px;font-size:12px}

/* ━━━ FORMS ━━━ */
.form-group{margin-bottom:16px}
label,.form-label{display:block;font-size:11px;font-weight:700;color:var(--fg2);margin-bottom:6px;text-transform:uppercase;letter-spacing:.55px}
.form-hint{font-size:11px;color:var(--fg2);margin-top:5px;font-weight:400;text-transform:none;letter-spacing:0}
.form-control{width:100%;padding:10px 14px;background:var(--inp);border:1px solid var(--glass-bor);border-radius:var(--rs);color:var(--fg);font-size:13px;font-family:inherit;outline:none;transition:all var(--tr);color-scheme:dark;backdrop-filter:blur(6px)}
.form-control:focus{border-color:var(--bor-acc);box-shadow:0 0 0 3px rgba(108,140,255,.1);background:var(--inp-focus)}
.form-control::placeholder{color:rgba(255,255,255,.16)}
.form-control[readonly]{opacity:.6;cursor:default}
.form-control[disabled]{opacity:.4;cursor:not-allowed}
textarea.form-control{resize:vertical;min-height:80px;line-height:1.5}
select.form-control{appearance:none;-webkit-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%236b7394' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center;padding-right:34px;cursor:pointer}
select.form-control option{background:#0c1022 !important;color:#edf0f7 !important}
select.form-control optgroup{background:#0c1022 !important;color:#6b7394 !important}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.form-row.cols3{grid-template-columns:1fr 1fr 1fr}
.form-row.cols4{grid-template-columns:1fr 1fr 1fr 1fr}
.input-icon{position:relative}
.input-icon i{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:var(--fg2);font-size:13px;pointer-events:none}
.input-icon .form-control{padding-left:40px}
.input-group{display:flex;gap:0}
.input-group .form-control{border-radius:var(--rs) 0 0 var(--rs);flex:1}
.input-group .btn{border-radius:0 var(--rs) var(--rs) 0;flex-shrink:0}
/* Toggle Checkbox */
.toggle-wrap{display:flex;align-items:center;gap:10px;cursor:pointer;margin-bottom:12px}
.toggle-wrap input[type=checkbox]{appearance:none;-webkit-appearance:none;width:40px;height:22px;border-radius:11px;background:rgba(255,255,255,.1);border:1px solid var(--glass-bor);position:relative;cursor:pointer;transition:all var(--tr);flex-shrink:0}
.toggle-wrap input[type=checkbox]:checked{background:linear-gradient(135deg,var(--acc),var(--acc2));border-color:rgba(108,140,255,.4)}
.toggle-wrap input[type=checkbox]::before{content:'';position:absolute;width:16px;height:16px;border-radius:50%;background:#fff;top:2px;left:2px;transition:transform .25s;box-shadow:0 1px 4px rgba(0,0,0,.4)}
.toggle-wrap input[type=checkbox]:checked::before{transform:translateX(18px)}
.toggle-wrap .toggle-lbl{font-size:13px;color:var(--fg);font-weight:500}
.toggle-wrap .toggle-hint{display:block;font-size:11px;color:var(--fg2);font-weight:400;margin-top:1px}

/* ━━━ ALERTS ━━━ */
.alert{padding:14px 18px;border-radius:12px;margin-bottom:16px;font-size:13px;font-weight:500;display:flex;align-items:center;gap:10px;line-height:1.5}
.alert i{font-size:15px;flex-shrink:0}
.alert-success{background:rgba(52,211,153,.09);color:var(--green);border:1px solid rgba(52,211,153,.2)}
.alert-danger {background:rgba(248,113,113,.09);color:var(--red);border:1px solid rgba(248,113,113,.2)}
.alert-warning{background:rgba(251,191,36,.09);color:var(--ora);border:1px solid rgba(251,191,36,.2)}
.alert-info   {background:rgba(108,140,255,.09);color:var(--acc);border:1px solid rgba(108,140,255,.2)}
.alert a{color:inherit;text-decoration:underline;font-weight:600}

/* ━━━ MODALS ━━━ */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);z-index:1000;align-items:center;justify-content:center;padding:16px}
.modal-overlay.open{display:flex;animation:fadeIn .2s ease}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
.modal{background:var(--glass2);backdrop-filter:blur(28px);-webkit-backdrop-filter:blur(28px);border:1px solid var(--glass-bor);border-radius:var(--rr);padding:30px;width:100%;max-width:520px;max-height:88vh;overflow-y:auto;box-shadow:var(--sh-lg);position:relative;animation:slideUp .25s ease}
@keyframes slideUp{from{transform:translateY(20px) scale(.98);opacity:0}to{transform:translateY(0) scale(1);opacity:1}}
.modal::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,255,255,.1),transparent);border-radius:var(--rr) var(--rr) 0 0;pointer-events:none}
.modal-sm{max-width:380px}
.modal-lg{max-width:720px}
.modal-xl{max-width:920px}
.modal-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;gap:12px}
.modal-header h3{font-size:16px;font-weight:700;display:flex;align-items:center;gap:9px;letter-spacing:-.1px}
.modal-header h3 i{color:var(--acc);filter:drop-shadow(0 0 6px rgba(108,140,255,.3));font-size:15px}
.modal-close{background:rgba(255,255,255,.06);border:1px solid var(--glass-bor);color:var(--fg2);cursor:pointer;font-size:14px;line-height:1;width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;transition:all var(--tr);flex-shrink:0}
.modal-close:hover{background:rgba(248,113,113,.12);color:var(--red);border-color:rgba(248,113,113,.25)}
.modal-footer{display:flex;gap:10px;justify-content:flex-end;margin-top:24px;padding-top:18px;border-top:1px solid var(--glass-bor)}
.modal-scrollable{max-height:60vh;overflow-y:auto;margin:-4px;padding:4px}

/* ━━━ TOAST ━━━ */
.toast-wrap{position:fixed;bottom:24px;right:24px;z-index:9999;display:flex;flex-direction:column;gap:10px;pointer-events:none}
.toast{padding:13px 18px;border-radius:14px;font-size:13px;font-weight:600;color:#fff;display:flex;align-items:center;gap:9px;box-shadow:var(--sh-lg);animation:tIn .32s ease,tOut .3s ease 3.8s forwards;max-width:380px;pointer-events:all;border:1px solid rgba(255,255,255,.1)}
.toast-success{background:rgba(22,163,74,.88);backdrop-filter:blur(16px)}
.toast-error  {background:rgba(220,38,38,.88);backdrop-filter:blur(16px)}
.toast-warning{background:rgba(202,110,6,.88);backdrop-filter:blur(16px)}
.toast-info   {background:rgba(59,95,255,.88);backdrop-filter:blur(16px)}
@keyframes tIn {from{transform:translateX(110%) scale(.9);opacity:0}to{transform:translateX(0) scale(1);opacity:1}}
@keyframes tOut{from{opacity:1;transform:translateX(0)}to{opacity:0;transform:translateX(30px) scale(.95)}}

/* ━━━ EMPTY STATE ━━━ */
.empty{text-align:center;padding:52px 20px;color:var(--fg2)}
.empty i{font-size:44px;opacity:.16;display:block;margin-bottom:14px;filter:drop-shadow(0 0 16px rgba(108,140,255,.2))}
.empty p{font-size:14px;color:var(--fg2)}
.empty h3{font-size:15px;color:var(--fg);margin-bottom:6px}

/* ━━━ FILTERS ━━━ */
.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;align-items:flex-end}
.filters label{font-size:11px;color:var(--fg2);display:block;margin-bottom:5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px}
.filter-g{display:flex;flex-direction:column}
.filter-bar{background:var(--glass);backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);border-radius:var(--r);padding:18px 20px;margin-bottom:16px}
.filter-bar form{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
.filter-bar .form-control{background:rgba(255,255,255,.05);border-color:rgba(255,255,255,.09)}

/* ━━━ AUTH / LOGIN ━━━ */
.auth-page{display:block;background:var(--bg);background-image:var(--bg-mesh)}
.auth-wrap{flex:1;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px;position:relative;z-index:1}
.auth-box{background:var(--glass);backdrop-filter:blur(28px);-webkit-backdrop-filter:blur(28px);border:1px solid var(--glass-bor);border-radius:var(--rr);padding:42px;width:100%;max-width:420px;box-shadow:var(--sh-lg);position:relative;overflow:hidden}
.auth-box::before{content:'';position:absolute;top:0;left:0;right:0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,255,255,.12),transparent);pointer-events:none}
.auth-box .logo{text-align:center;margin-bottom:32px}
.auth-box .logo i{font-size:44px;color:var(--acc);display:block;margin-bottom:10px;filter:drop-shadow(0 0 18px rgba(108,140,255,.45))}
.auth-box .logo h1{font-size:22px;font-weight:800;letter-spacing:-.3px}
.auth-box .logo p{font-size:13px;color:var(--fg2);margin-top:6px}
.auth-brand{display:flex;align-items:center;justify-content:center;gap:10px;font-size:18px;font-weight:800;color:var(--acc);margin-bottom:8px;padding:14px;border-radius:14px;background:linear-gradient(135deg,rgba(108,140,255,.14),rgba(108,140,255,.04))}
.auth-brand i{font-size:22px;filter:drop-shadow(0 0 12px rgba(108,140,255,.5))}
.auth-title{text-align:center;font-size:14px;color:var(--fg2);margin-bottom:26px;font-weight:500}
.auth-links,.auth-footer{text-align:center;margin-top:18px;font-size:13px;color:var(--fg2)}
.auth-links a,.auth-footer a{color:var(--acc);text-decoration:none;font-weight:600}
.auth-footer a:hover,.auth-links a:hover{text-decoration:underline}

/* ━━━ KYC UPLOAD ━━━ */
.upload-box{border:2px dashed var(--glass-bor);border-radius:var(--r);padding:36px 20px;text-align:center;cursor:pointer;transition:all var(--tr);background:rgba(255,255,255,.02)}
.upload-box:hover{border-color:var(--bor-acc);background:rgba(108,140,255,.05)}
.upload-box i{font-size:32px;color:var(--fg2);display:block;margin-bottom:10px;transition:color var(--tr)}
.upload-box:hover i{color:var(--acc)}
.upload-box p{font-size:13px;color:var(--fg2)}
.upload-box strong{color:var(--acc)}

/* ━━━ KYC DOCUMENT CARDS ━━━ */
.doc-card{background:var(--glass);backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);border-radius:var(--r);overflow:hidden;transition:all var(--tr)}
.doc-card:hover{border-color:rgba(108,140,255,.2);transform:translateY(-2px);box-shadow:var(--sh-glow)}
.doc-card-preview{width:100%;height:155px;object-fit:cover;border-bottom:1px solid var(--glass-bor);display:block}
.doc-card-file{height:155px;background:var(--bg2);display:flex;align-items:center;justify-content:center;flex-direction:column;gap:8px;border-bottom:1px solid var(--glass-bor);text-decoration:none}
.doc-card-file i{font-size:42px;color:var(--red)}
.doc-card-file span{font-size:12px;color:var(--fg2)}
.doc-card-body{padding:14px}
.doc-card-type{font-weight:600;margin-bottom:4px;font-size:14px}
.doc-card-name{font-size:12px;color:var(--fg2);margin-bottom:2px}
.doc-card-email{font-size:11px;color:var(--muted);margin-bottom:10px}
.doc-card-meta{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px}
.doc-card-reason{font-size:11px;color:var(--red);margin-bottom:10px;padding:6px 10px;background:var(--red-g);border-radius:8px;border:1px solid rgba(248,113,113,.15)}
.doc-card-actions{display:flex;gap:8px}

/* ━━━ MESSAGES / TICKET THREAD ━━━ */
.msg-wrap{display:flex;flex-direction:column;gap:16px;max-height:440px;overflow-y:auto;padding:4px}
.msg-item{display:flex;gap:12px;animation:msgIn .3s ease}
@keyframes msgIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}
.msg-item.admin{flex-direction:row-reverse}
.msg-avatar{width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;flex-shrink:0;background:var(--acc-g);color:var(--acc);border:1px solid var(--bor-acc)}
.msg-item.admin .msg-avatar{background:var(--green-g);color:var(--green);border-color:var(--bor-green)}
.msg-body{background:rgba(255,255,255,.04);border:1px solid var(--glass-bor);border-radius:14px;padding:14px 18px;font-size:13px;max-width:72%;line-height:1.55}
.msg-item.admin .msg-body{background:rgba(52,211,153,.07);border-color:rgba(52,211,153,.14);text-align:right}
.msg-time{font-size:11px;color:var(--fg2);margin-top:5px}

/* ━━━ INFO TABLE / KEY-VALUE ━━━ */
table.info-table{width:100%;border-collapse:collapse}
table.info-table tr{border-bottom:1px solid var(--bor2)}
table.info-table td:first-child{font-size:10.5px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;padding:10px 0;width:140px;vertical-align:middle}
table.info-table td:last-child{font-size:13px;padding:10px 0;text-align:right;color:var(--fg)}
/* Div-based info row variant */
.info-table{width:100%}
.info-row{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid var(--bor2)}
.info-row:last-child{border-bottom:none}
.info-key{font-size:10.5px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px}
.info-val{font-size:13px;color:var(--fg);text-align:right;display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end}

/* ━━━ STEPS ━━━ */
.step-bar{display:flex;gap:0;margin-bottom:24px;background:rgba(255,255,255,.02);border-radius:var(--rs);overflow:hidden;border:1px solid var(--glass-bor)}
.step{flex:1;text-align:center;padding:13px 10px;font-size:12px;font-weight:600;color:var(--fg2);border-right:1px solid var(--glass-bor);transition:all var(--tr);display:flex;align-items:center;justify-content:center;gap:6px}
.step:last-child{border-right:none}
.step.active{color:var(--acc);background:rgba(108,140,255,.08)}
.step.done{color:var(--green);background:rgba(52,211,153,.06)}

/* ━━━ TABS ━━━ */
.tabs{display:flex;gap:4px;margin-bottom:22px;border-bottom:1px solid var(--glass-bor);padding-bottom:0}
.tab{padding:10px 20px;font-size:13px;font-weight:600;color:var(--fg2);cursor:pointer;border-bottom:2px solid transparent;transition:all var(--tr);text-decoration:none;display:inline-flex;align-items:center;gap:6px;white-space:nowrap}
.tab:hover{color:var(--fg)}
.tab.active{color:var(--acc);border-bottom-color:var(--acc)}
/* Tab button (settings page) */
.tab-btn{display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:var(--rs);font-size:13px;font-weight:600;color:var(--fg2);text-decoration:none;transition:all var(--tr);border:1px solid transparent;background:transparent;cursor:pointer;font-family:inherit}
.tab-btn:hover{background:rgba(255,255,255,.05);color:var(--fg);border-color:var(--glass-bor)}
.tab-btn.active{background:var(--acc-g);color:var(--acc);border-color:var(--bor-acc)}
.tab-bar{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:22px;background:var(--glass);backdrop-filter:var(--glass-b);border:1px solid var(--glass-bor);padding:6px 8px;border-radius:var(--r)}

/* ━━━ COLOR UTILITIES ━━━ */
.text-green{color:var(--green)!important} .text-red{color:var(--red)!important} .text-orange{color:var(--ora)!important}
.text-purple{color:var(--pur)!important} .text-acc{color:var(--acc)!important} .text-muted{color:var(--fg2)!important}
.text-sky{color:var(--sky)!important} .text-bold{font-weight:700} .text-sm{font-size:12px} .text-xs{font-size:11px}
.fw-600{font-weight:600} .fw-700{font-weight:700} .fw-800{font-weight:800}
.mono{font-family:'JetBrains Mono','Fira Code',monospace;font-size:12px}

/* ━━━ PAGINATION ━━━ */
.pg{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:14px 0 4px;font-size:12.5px;color:var(--fg2);border-top:1px solid var(--bor2)}
.pg-info{color:var(--fg2)}
.pg-btns{display:flex;gap:4px}
.pg-btn{min-width:33px;height:33px;border:1px solid var(--glass-bor);border-radius:var(--rs);background:rgba(255,255,255,.03);color:var(--fg2);font-size:12px;cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0 9px;transition:all var(--tr);font-family:inherit;text-decoration:none}
.pg-btn:hover:not(.active):not([disabled]){border-color:var(--bor-acc);color:var(--fg);background:rgba(108,140,255,.07)}
.pg-btn.active{background:rgba(108,140,255,.18);border-color:var(--bor-acc);color:var(--acc);font-weight:700;box-shadow:var(--sh-glow)}
.pg-btn[disabled],.pg-btn:disabled{opacity:.28;cursor:default;pointer-events:none}

/* ━━━ QUICK ACTION LINKS/BUTTONS ━━━ */
.quick-action-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:12px}
.quick-action{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:20px 10px;background:rgba(255,255,255,.04);border:1px solid var(--glass-bor);border-radius:var(--r);text-decoration:none;color:var(--fg2);font-size:13px;font-weight:600;transition:all var(--tr);text-align:center;cursor:pointer;font-family:inherit}
.quick-action i{font-size:22px;transition:transform var(--tr)}
.quick-action:hover{background:rgba(108,140,255,.09);color:var(--acc);border-color:var(--bor-acc);transform:translateY(-2px)}
.quick-action:hover i{transform:scale(1.12)}
.quick-action.primary{background:rgba(108,140,255,.12);border-color:var(--bor-acc);color:var(--acc)}
.quick-action.warning{background:rgba(245,158,11,.1);border-color:rgba(245,158,11,.3);color:var(--ora)}
.quick-action.warning:hover{background:rgba(245,158,11,.16);border-color:rgba(245,158,11,.5);color:var(--ora)}

/* ━━━ NOTIFICATION ITEM ━━━ */
.notif-item{display:flex;gap:10px;padding:12px 16px;border-bottom:1px solid var(--bor);align-items:flex-start}
.notif-item:last-child{border-bottom:none}
.notif-item.notif-unread{background:rgba(79,140,255,.05)}
.notif-item .notif-dot{color:var(--acc);font-size:8px;margin-top:5px;flex-shrink:0}
.notif-body{min-width:0;flex:1}
.notif-icon{width:36px;height:36px;border-radius:50%;background:var(--bor);display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:14px;color:var(--fg2)}
.notif-icon.notif-icon-active{background:var(--acc);color:#fff}

/* ━━━ PROGRESS BAR ━━━ */
.progress{height:6px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden}
.progress-bar{height:100%;border-radius:10px;background:linear-gradient(90deg,var(--acc),var(--acc2));transition:width .6s ease}
.progress-bar.green{background:linear-gradient(90deg,var(--green2),var(--green))}
.progress-bar.red{background:linear-gradient(90deg,var(--red2),var(--red))}
.progress-bar.orange{background:linear-gradient(90deg,var(--ora2),var(--ora))}

/* ━━━ AVATAR ━━━ */
.avatar{width:36px;height:36px;border-radius:50%;background:var(--acc-g);border:1px solid var(--bor-acc);display:inline-flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;color:var(--acc);flex-shrink:0}
.avatar-lg{width:52px;height:52px;font-size:18px}
.avatar-sm{width:28px;height:28px;font-size:11px}

/* ━━━ IMPERSONATION BANNER ━━━ */
.impersonation-bar{position:fixed;top:0;left:0;right:0;z-index:9999;background:rgba(124,58,237,.88);backdrop-filter:blur(14px);color:#fff;padding:8px 20px;font-size:13px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 4px 20px rgba(124,58,237,.3)}
.impersonation-bar a{background:rgba(255,255,255,.2);color:#fff;padding:4px 14px;border-radius:8px;font-weight:600;text-decoration:none;border:1px solid rgba(255,255,255,.25);transition:all var(--tr)}
.impersonation-bar a:hover{background:rgba(255,255,255,.32)}
body.impersonating{--imp-h:38px;padding-top:var(--imp-h)}
body.impersonating .sidebar{top:var(--imp-h);height:calc(100vh - var(--imp-h));height:calc(100dvh - var(--imp-h))}
body.impersonating .topbar,body.impersonating .top-bar{top:var(--imp-h)}

/* ━━━ COPY CODE BOX ━━━ */
.copy-box{background:var(--bg2);border:1px solid var(--glass-bor);border-radius:var(--rs);padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:10px;font-family:'JetBrains Mono','Fira Code',monospace;font-size:13px;color:var(--fg)}
.copy-box .copy-btn{background:rgba(255,255,255,.06);border:1px solid var(--glass-bor);color:var(--fg2);padding:5px 10px;border-radius:7px;font-size:11px;cursor:pointer;transition:all var(--tr);font-family:inherit;white-space:nowrap}
.copy-box .copy-btn:hover{border-color:var(--bor-acc);color:var(--acc);background:rgba(108,140,255,.08)}

/* ━━━ LOADING SPINNER ━━━ */
.spinner{display:inline-block;width:18px;height:18px;border:2px solid rgba(255,255,255,.12);border-top-color:var(--acc);border-radius:50%;animation:spin .7s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}

/* ━━━ DIVIDER ━━━ */
.divider{height:1px;background:var(--glass-bor);margin:20px 0}
.divider-text{display:flex;align-items:center;gap:12px;color:var(--fg2);font-size:12px;margin:20px 0}
.divider-text::before,.divider-text::after{content:'';flex:1;height:1px;background:var(--glass-bor)}

/* ━━━ LAYOUT UTILITIES ━━━ */
.grid-2{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start}
.grid-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:18px;align-items:start}
.grid-4{display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:18px;align-items:start}
.doc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px}
.flex-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.flex-row-end{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end}
.tbl-actions{display:flex;gap:4px;flex-wrap:nowrap;align-items:center}
.tbl-client a{color:var(--acc);font-weight:600;text-decoration:none}
.tbl-client a:hover{text-decoration:underline}
.tbl-sub{font-size:11px;color:var(--fg2);margin-top:2px}
.card-padded{padding:20px}
.bank-detail{font-size:11px;color:var(--fg2)}
.bank-detail b{color:var(--fg3);display:block}
.section-header{font-size:11px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.8px;padding:0 0 10px;border-bottom:1px solid var(--bor2);margin-bottom:16px;display:flex;align-items:center;gap:8px}

/* ━━━ GLOBAL THEME MENU (fixed position, never clipped) ━━━ */
#theme-global-menu{position:fixed;background:var(--glass2);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);border:1px solid var(--glass-bor);border-radius:var(--r);padding:10px;min-width:180px;z-index:999999;box-shadow:var(--sh-lg);display:none}
#theme-global-menu .t-title{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--fg2);padding:2px 4px 10px;display:block}
.theme-fab{position:fixed;bottom:28px;right:28px;z-index:99999;display:flex;flex-direction:column;align-items:flex-end;gap:8px}
.theme-fab-btn{width:48px;height:48px;border-radius:50%;background:linear-gradient(135deg,var(--acc),var(--acc2));border:none;color:#fff;font-size:18px;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 20px rgba(108,140,255,.45),0 2px 8px rgba(0,0,0,.4);transition:all var(--tr)}
.theme-fab-btn:hover{transform:scale(1.1);box-shadow:0 6px 28px rgba(108,140,255,.65)}
.theme-fab-menu{background:var(--glass2);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);border:1px solid var(--glass-bor);border-radius:var(--r);padding:10px;min-width:160px;box-shadow:var(--sh-lg);display:none}
.theme-fab-menu.open{display:block;animation:slideUp .2s ease}
.theme-option{display:flex;align-items:center;gap:11px;padding:10px 12px;border-radius:var(--rs);cursor:pointer;transition:background var(--tr);font-size:13px;font-weight:500;color:var(--fg2);border:1px solid transparent}
.theme-option:hover{background:rgba(255,255,255,.06);color:var(--fg)}
.theme-option.active{background:var(--acc-g);color:var(--acc);border-color:var(--bor-acc)}
.theme-option .t-dot{width:16px;height:16px;border-radius:50%;flex-shrink:0}
.theme-option .t-name{flex:1}
.theme-option .t-check{font-size:11px}

/* ━━━ RESPONSIVE UTILITY CLASSES ━━━ */

/* Generic two-column sidebar layout (e.g. 320px 1fr) — stacks on mobile */
.grid-sidebar{display:grid;gap:18px;align-items:start}

/* Generic 2-col equal grid — stacks on mobile */
.grid-2col{display:grid;grid-template-columns:1fr 1fr;gap:18px}

/* Generic 2fr 1fr chart grid — stacks on mobile */
.grid-2-1{display:grid;grid-template-columns:2fr 1fr;gap:18px}

/* Generic form 2-col grid inside modals/cards */
.grid-form-2{display:grid;grid-template-columns:1fr 1fr;gap:12px}

/* Filter form flex layout */
.flex-filter{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}

/* ━━━ RESPONSIVE ━━━ */

/* ── Tablet (≤ 900px) ── */
@media(max-width:900px){
    .stats-grid{grid-template-columns:repeat(2,1fr)}
    .form-row.cols3,.form-row.cols4{grid-template-columns:1fr 1fr}
    .grid-2,.grid-3,.grid-4{grid-template-columns:1fr 1fr}
    .grid-sidebar{grid-template-columns:1fr}
    .grid-2-1{grid-template-columns:1fr}
    .theme-switcher-btn{padding:7px 12px;font-size:12px}
}

/* ── Mobile (≤ 768px) ── */
@media(max-width:768px){
    /* Off-canvas sidebar */
    .sidebar{transform:translateX(-100%);width:var(--sw)!important;transition:transform .28s var(--tr);height:100vh;height:100dvh}
    .sidebar.mobile-open{transform:translateX(0);box-shadow:0 0 60px rgba(0,0,0,.7)}
    .sidebar-footer{padding:12px 12px calc(12px + env(safe-area-inset-bottom, 0px))}
    .main-wrapper{margin-left:0!important}
    /* Sidebar backdrop overlay */
    .mob-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px);z-index:99}
    .mob-overlay.open{display:block;animation:fadeIn .2s ease}
    /* Container */
    .container{padding:14px 12px}
    /* Topbar */
    .mobile-menu-btn,.menu-toggle{display:flex!important}
    .top-bar,.topbar{padding:0 14px;height:54px}
    .top-bar-title,.topbar .top-bar-title{font-size:14px;max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .user-chip span{display:none}
    .user-chip{padding:6px 10px}
    .theme-switcher-btn{padding:8px;min-width:36px;font-size:0;border-radius:50%;margin-right:4px}
    .theme-switcher-btn i{font-size:14px}
    /* Page header — stack */
    .page-hdr{flex-direction:column;align-items:flex-start;gap:10px;margin-bottom:18px}
    .page-hdr h1{font-size:17px}
    .page-hdr > div:last-child > .btn,
    .page-hdr > .btn,
    .page-hdr > a.btn{align-self:flex-start}
    .page-hdr-right{width:100%}
    /* Stat cards */
    .stats-grid{grid-template-columns:repeat(2,1fr);gap:10px}
    .stat-card{padding:15px 14px}
    .stat-card .val{font-size:21px}
    /* Forms */
    .form-row,.form-row.cols3,.form-row.cols4{grid-template-columns:1fr}
    /* Grids */
    .grid-2,.grid-3,.grid-4{grid-template-columns:1fr}
    .doc-grid{grid-template-columns:1fr 1fr}
    /* Cards */
    .card{padding:16px}
    .card-header{margin-bottom:14px;flex-wrap:wrap}
    /* Tables — horizontal scroll */
    .data-table{min-width:580px}
    /* Modals — bottom sheet */
    .modal-overlay{align-items:flex-end;padding:0}
    .modal{border-radius:24px 24px 0 0;border-bottom:none;max-width:100vw;width:100%;max-height:93vh;padding:22px 18px 28px;animation:mobSlideUp .28s ease}
    .modal::before{border-radius:24px 24px 0 0}
    .modal::after{content:'';position:absolute;top:12px;left:50%;transform:translateX(-50%);width:40px;height:4px;border-radius:4px;background:rgba(255,255,255,.18);pointer-events:none;z-index:1}
    .modal-sm,.modal-lg,.modal-xl{max-width:100vw}
    .modal-footer{flex-direction:column-reverse;gap:8px}
    .modal-footer .btn{width:100%;justify-content:center}
    /* Tabs wrap → horizontal scroll */
    .tabs{overflow-x:auto;-webkit-overflow-scrolling:touch;flex-wrap:nowrap;padding-bottom:1px;scrollbar-width:none}
    .tabs::-webkit-scrollbar{display:none}
    .tab{white-space:nowrap}
    /* Summary strip */
    .summary-strip{overflow-x:auto;-webkit-overflow-scrolling:touch;flex-wrap:nowrap;scrollbar-width:none}
    .summary-strip::-webkit-scrollbar{display:none}
    .summary-strip a{white-space:nowrap}
    /* Quick actions */
    .quick-action-grid{grid-template-columns:repeat(2,1fr);gap:10px}
    .quick-action{padding:16px 8px;font-size:12px}
    /* Auth box */
    .auth-box{padding:28px 20px}
    /* Info rows — vertical stack */
    .info-row{flex-direction:column;align-items:flex-start;gap:3px}
    .info-val{text-align:left;justify-content:flex-start}
    /* Messages */
    .msg-body{max-width:88%}
    /* Filters */
    .filter-bar form{flex-direction:column}
    .filter-bar form .form-control{width:100%;min-width:0;flex:none}
    .flex-filter{flex-direction:column;align-items:stretch}
    .flex-filter .form-control{width:100%}
    .filters{flex-direction:column;align-items:stretch}
    .filters .form-control,.filter-g{width:100%}
    /* Grids — utility stacking */
    .grid-sidebar{grid-template-columns:1fr!important;gap:12px}
    .grid-2col{grid-template-columns:1fr;gap:12px}
    .grid-2-1{grid-template-columns:1fr;gap:12px}
    .grid-form-2{grid-template-columns:1fr;gap:8px}
    /* Pagination */
    .pg{flex-direction:column;align-items:flex-start;gap:8px}
    /* Alerts */
    .alert{font-size:12.5px}
    /* FAB — move up on mobile */
    .theme-fab{bottom:16px;right:16px}
    /* Impersonation bar */
    .impersonation-bar{font-size:12px;padding:6px 12px;flex-wrap:wrap;gap:6px}
    body.impersonating{--imp-h:36px}
    body.impersonating .sidebar{top:var(--imp-h);height:calc(100vh - var(--imp-h));height:calc(100dvh - var(--imp-h))}
    /* Toast */
    .toast-wrap{bottom:12px;right:12px;left:12px}
    .toast{max-width:100%}
    /* Hide on mobile */
    [data-hide-mobile]{display:none!important}
    .toggle-btn{display:none!important}
    /* Hide MT5 sub-label in topbar user-chip */
    .user-chip small{display:none}
    /* Topbar right — compact gap */
    .top-bar-right,.topbar-right{gap:6px}
    /* Notification dropdown — fixed panel below top-bar on mobile */
    #notif-dropdown{position:fixed!important;top:54px!important;left:8px!important;right:8px!important;width:auto!important;max-height:72vh;overflow-y:auto;border-radius:10px!important;padding-bottom:env(safe-area-inset-bottom,0px)}
    /* Stop main-wrapper from clipping scrollable card content */
    .main-wrapper{overflow-x:hidden}
    /* No page-level horizontal scroll */
    body{overflow-x:hidden}
}

/* ── Small phones (≤ 420px) ── */
@media(max-width:420px){
    .stats-grid{grid-template-columns:repeat(2,1fr);gap:8px}
    .stat-card .val{font-size:18px}
    .stat-card{padding:12px 10px}
    .page-hdr h1{font-size:15px}
    .container{padding:10px 10px}
    .card{padding:12px}
    .tab{padding:8px 11px;font-size:11.5px}
    .badge{font-size:9.5px;padding:2px 7px}
    .btn-xs{padding:4px 8px;font-size:10.5px}
    .tbl-actions{gap:2px}
    .data-table{min-width:500px}
    .auth-box{padding:22px 14px}
    .modal{padding:18px 14px 24px}
    .doc-grid{grid-template-columns:1fr}
}

@keyframes mobSlideUp{from{transform:translateY(100%)}to{transform:translateY(0)}}

.mobile-menu-btn{display:none;background:rgba(255,255,255,.04);border:1px solid var(--glass-bor);color:var(--fg2);width:38px;height:38px;border-radius:var(--rs);cursor:pointer;align-items:center;justify-content:center;transition:all var(--tr)}
.mobile-menu-btn:hover{border-color:var(--bor-acc);color:var(--acc)}



</style>

<script>
function toast(msg,t){
  t=t||'info';
  var c=document.querySelector('.toast-wrap');
  if(!c){c=document.createElement('div');c.className='toast-wrap';document.body.appendChild(c);}
  var e=document.createElement('div');
  var ic={success:'fa-circle-check',error:'fa-circle-xmark',warning:'fa-triangle-exclamation',info:'fa-circle-info'};
  e.className='toast toast-'+t;
  e.innerHTML='<i class="fa-solid '+(ic[t]||ic.info)+'"></i>'+msg;
  c.appendChild(e);
  setTimeout(function(){if(e.parentNode)e.remove();},4200);
}
function sidebar(){
  if(window.innerWidth<=768){mobileSidebar();return;}
  var s=document.getElementById('sidebar'),m=document.querySelector('.main-wrapper');
  s.classList.toggle('collapsed');m.classList.toggle('collapsed');
}
function mobileSidebar(force){
  var s=document.getElementById('sidebar');
  var ov=document.getElementById('mob-overlay');
  var open=(force!==undefined)?force:!s.classList.contains('mobile-open');
  s.classList.toggle('mobile-open',open);
  if(ov)ov.classList.toggle('open',open);
  document.body.style.overflow=open?'hidden':'';
}
function openModal(id){var el=document.getElementById(id);if(el)el.classList.add('open');}
function closeModal(id){var el=document.getElementById(id);if(el)el.classList.remove('open');}
function copyText(text,btn){
  navigator.clipboard.writeText(text).then(function(){
    var orig=btn.textContent;btn.textContent='Copied!';
    setTimeout(function(){btn.textContent=orig;},1800);
  });
}
document.addEventListener('keydown',function(e){
  if(e.key==='Escape'){
    document.querySelectorAll('.modal-overlay.open').forEach(function(m){m.classList.remove('open');});
  }
});
var _themeKey=(function(){var p=window.location.pathname;return /\/admin\//.test(p)?'crm_theme_admin':/\/ib\//.test(p)?'crm_theme_ib':'crm_theme_client';}());
function setTheme(t){
  if(!t||t==='default'){document.documentElement.removeAttribute('data-theme');localStorage.removeItem(_themeKey);}
  else{document.documentElement.setAttribute('data-theme',t);localStorage.setItem(_themeKey,t);}
  var active=t||'default';
  document.querySelectorAll('.theme-option').forEach(function(o){
    var isAct=(o.dataset.theme||'default')===active;
    o.classList.toggle('active',isAct);
    var chk=o.querySelector('.t-check');
    if(chk)chk.style.opacity=isAct?'1':'0';
  });
  var menu=document.getElementById('theme-global-menu');
  if(menu)menu.style.display='none';
}
function toggleThemeMenu(btn){
  var menu=document.getElementById('theme-global-menu');
  if(!menu)return;
  if(menu.style.display==='block'){menu.style.display='none';return;}
  var r=btn.getBoundingClientRect();
  menu.style.top=(r.bottom+8)+'px';
  menu.style.left='auto';
  menu.style.right=(window.innerWidth-r.right)+'px';
  menu.style.display='block';
}
document.addEventListener('click',function(e){
  var menu=document.getElementById('theme-global-menu');
  if(menu && menu.style.display==='block' && !menu.contains(e.target) && !e.target.closest('[onclick*="toggleThemeMenu"]')){
    menu.style.display='none';
  }
});
/* Build theme menu and append to <body> once DOM is ready — avoids invalid HTML in <head> */
document.addEventListener('DOMContentLoaded',function(){
  // Modal close buttons
  document.querySelectorAll('.modal-close').forEach(function(b){
    b.addEventListener('click',function(){this.closest('.modal-overlay').classList.remove('open');});
  });
  // Click outside modal to close
  document.querySelectorAll('.modal-overlay').forEach(function(o){
    o.addEventListener('click',function(e){if(e.target===o)o.classList.remove('open');});
  });
  // Inject animated BG orbs
  var f=document.createDocumentFragment();
  for(var i=1;i<=3;i++){var d=document.createElement('div');d.className='bg-orb bg-orb-'+i;f.appendChild(d);}
  document.body.appendChild(f);
  // Inject mobile sidebar overlay
  if(!document.getElementById('mob-overlay')){
    var ov=document.createElement('div');
    ov.id='mob-overlay';
    ov.className='mob-overlay';
    ov.addEventListener('click',function(){mobileSidebar(false);});
    document.body.appendChild(ov);
  }
  // Active nav highlight
  var cur=window.location.pathname.split('/').pop();
  document.querySelectorAll('.sidebar-nav a').forEach(function(a){
    if(a.getAttribute('href')===cur)a.classList.add('active');
  });
  // Build #theme-global-menu and append to body
  if(!document.getElementById('theme-global-menu')){
    var _m=document.createElement('div');
    _m.id='theme-global-menu';
    _m.innerHTML=
      '<span class="t-title"><i class="fa-solid fa-palette"></i> Color Theme</span>'+
      '<div class="theme-option" data-theme="default" onclick="setTheme(\'default\')">'+
        '<span class="t-dot" style="background:#6c8cff"></span>'+
        '<span class="t-name">Blue (Default)</span>'+
        '<i class="fa-solid fa-check t-check"></i>'+
      '</div>'+
      '<div class="theme-option" data-theme="emerald" onclick="setTheme(\'emerald\')">'+
        '<span class="t-dot" style="background:#10b981"></span>'+
        '<span class="t-name">Midnight Emerald</span>'+
        '<i class="fa-solid fa-check t-check"></i>'+
      '</div>'+
      '<div class="theme-option" data-theme="rose" onclick="setTheme(\'rose\')">'+
        '<span class="t-dot" style="background:#f472b6"></span>'+
        '<span class="t-name">Neon Rose</span>'+
        '<i class="fa-solid fa-check t-check"></i>'+
      '</div>'+
      '<div class="theme-option" data-theme="light" onclick="setTheme(\'light\')">'+
        '<span class="t-dot" style="background:#4f8cff"></span>'+
        '<span class="t-name">Light Mode</span>'+
        '<i class="fa-solid fa-check t-check"></i>'+      '</div>'+
      '<div class="theme-option" data-theme="marigold" onclick="setTheme(\'marigold\')">'+ 
        '<span class="t-dot" style="background:#f5a623"></span>'+
        '<span class="t-name">Marigold Yellow</span>'+
        '<i class="fa-solid fa-check t-check"></i>'+      '</div>';
    document.body.appendChild(_m);
  }
  // Mark active theme in menu
  var _ct=localStorage.getItem(_themeKey)||'default';
  document.querySelectorAll('.theme-option').forEach(function(o){
    var isAct=(o.dataset.theme||'default')===_ct;
    o.classList.toggle('active',isAct);
    var chk=o.querySelector('.t-check');
    if(chk)chk.style.opacity=isAct?'1':'0';
  });
});
</script>
