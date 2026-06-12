/**
 * Demo Feature Tour
 * Interactive step-by-step walkthrough for prospects exploring the CRM.
 * Triggered by "Feature Tour" button in the demo banner.
 */
(function () {
  'use strict';

  // ── Tour steps ─────────────────────────────────────────────────────────────
  var STEPS = [
    {
      section: 'dashboard',      nav: 'dashboard',
      title: '📊 Dashboard',
      desc:  'Real-time command centre: active clients, pending deposits & withdrawals, KYC queue, margin calls, copy-trading P&L, and revenue KPIs — all live, all in one view.',
      link:  'index.php',
    },
    {
      section: 'clients',        nav: 'clients',
      title: '👥 Client Management',
      desc:  'Full client lifecycle: onboarding, multi-account MT5 linking, KYC status, deposit history, trading stats, notes, tags, and communications — all in one profile. Search by name, email, country, or balance range.',
      link:  'clients.php',
    },
    {
      section: 'deposits',       nav: 'deposits',
      title: '💰 Deposits',
      desc:  'Review, approve, reject, or reverse deposits from every payment method. Bulk approve with one click, auto-approval rules, first-deposit flagging, and MT5 deal ID tracking.',
      link:  'deposits.php',
    },
    {
      section: 'withdrawals',    nav: 'withdrawals',
      title: '💸 Withdrawals',
      desc:  'Two-tier approval (compliance + dealing). Payment details revealed on demand. Reverse approved withdrawals, track SLA, bulk-reject pending requests, and export to CSV.',
      link:  'withdrawals.php',
    },
    {
      section: 'kyc',            nav: 'kyc',
      title: '🔐 KYC & Compliance',
      desc:  'Document queue with inline image viewer. Configure KYC levels, automated reminders, AML screening, accreditation tests, Islamic account requests, GDPR handling — full audit trail throughout.',
      link:  'kyc.php',
    },
    {
      section: 'leads',          nav: 'leads',
      title: '🎯 Leads & Sales Pipeline',
      desc:  'Kanban pipeline for lead management: drag-and-drop stage moves, hot-lead flagging, funnel value tracking, conversion rate metrics, and one-click convert-to-client.',
      link:  'sales_pipeline.php',
    },
    {
      section: 'risk_dashboard', nav: 'risk_dashboard',
      title: '⚠️ Risk Management',
      desc:  'Live margin-call monitor, stop-out alerts, configurable risk rules, equity exposure heatmap, and robot/scalper detection via the MT5 Manager API.',
      link:  'risk_dashboard.php',
    },
    {
      section: 'risk_analysis',  nav: 'risk_analysis',
      title: '🤖 Robot & Scalp Detection',
      desc:  'Per-account and bulk scan to identify EA robots and scalpers. Score based on trade frequency, hold-time distribution, and win-rate patterns. Flag and restrict in seconds.',
      link:  'risk_analysis.php',
    },
    {
      section: 'trade_monitor',  nav: 'trade_monitor',
      title: '📈 Trade Monitor',
      desc:  'Real-time open positions across all clients. Place orders, modify SL/TP, partial close, cancel pending orders, or force-close all positions — all via the MT5 Manager API.',
      link:  'trade_monitor.php',
    },
    {
      section: 'ct_leaderboard', nav: 'ct_leaderboard',
      title: '🏆 Copy Trading',
      desc:  'Full copy-trading engine: public leaderboard, master profiles, subscriber management, performance fees, admin fees, instant per-trade fees, PAMM pools, and robot profiles. No third-party required.',
      link:  'ct_leaderboard.php',
    },
    {
      section: 'ct_performance_fees', nav: 'ct_performance_fees',
      title: '💹 Copy Trading Fees',
      desc:  'Three fee layers: performance fees (scheduled), admin fees (from master earnings), and instant per-trade fees. Full settlement logs, dry-run preview, and profit deduction by group.',
      link:  'ct_performance_fees.php',
    },
    {
      section: 'ibs',            nav: 'ibs',
      title: '🤝 IB Partner Network',
      desc:  'Multi-tier introducing broker system with visual tree, lot-based & trade-based commissions, tiered rates, IB wallet management, withdrawal requests, and automated settlement.',
      link:  'ibs.php',
    },
    {
      section: 'analytics',      nav: 'analytics',
      title: '📊 Analytics & Reports',
      desc:  'Revenue P&L dashboard, retention scores, asset-volume analytics, dormant-client campaigns, scheduled reports, and one-click XLSX export with 14 configurable sheets.',
      link:  'analytics.php',
    },
    {
      section: 'email_campaigns', nav: 'email_campaigns',
      title: '📧 Email Campaigns',
      desc:  'Segmented email campaigns with open/click tracking. Target by KYC status, country, deposit tier, or custom segment. Schedule campaigns, track performance, and automate re-engagement.',
      link:  'email_campaigns.php',
    },
    {
      section: 'mt5_accounts_info', nav: 'mt5_accounts_info',
      title: '⚙️ MT5 Accounts & API',
      desc:  'Direct MT5 server integration: live balance/equity/margin view, group management, bulk leverage/group changes, OHLCV charts, margin watch, and the full Manager REST API with tenant management.',
      link:  'mt5_accounts_info.php',
    },
    {
      section: 'bulk_operations', nav: 'bulk_operations',
      title: '⚡ Bulk Operations',
      desc:  'Batch deposit, withdraw, credit, bonus, or leverage-change across hundreds of accounts in one operation. Dry-run preview shows exactly what will change before committing.',
      link:  'bulk_operations.php',
    },
    {
      section: 'audit_log',      nav: 'audit_log',
      title: '🔍 Audit & Security',
      desc:  'Full immutable audit trail of every admin action with IP, timestamp, and entity reference. IP whitelisting, per-minute rate limits, two-factor authentication, and fine-grained role permissions.',
      link:  'audit_log.php',
    },
    {
      section: 'manager_api_tenants', nav: 'manager_api_tenants',
      title: '🔌 API Marketplace',
      desc:  'Rent access to the MT5 Manager API to brokers and partners. Tiered plans (Basic → Enterprise), endpoint allow-lists, monthly call limits, IP whitelisting, and live usage dashboards.',
      link:  'manager_api_tenants.php',
    },
  ];

  var currentStep = 0;
  var overlay, panel, backdrop;

  // ── Create DOM ─────────────────────────────────────────────────────────────
  function buildTour() {
    // Backdrop
    backdrop = document.createElement('div');
    backdrop.id = 'dt-backdrop';
    backdrop.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:10000;opacity:0;transition:opacity .3s;pointer-events:none';
    document.body.appendChild(backdrop);

    // Panel
    panel = document.createElement('div');
    panel.id = 'dt-panel';
    panel.innerHTML = [
      '<div id="dt-header" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px">',
        '<div style="display:flex;align-items:center;gap:10px">',
          '<div style="width:36px;height:36px;background:linear-gradient(135deg,#7c3aed,#6d28d9);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:16px">🗺️</div>',
          '<div>',
            '<div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--muted,#8892a4)">Feature Tour</div>',
            '<div id="dt-progress-text" style="font-size:12px;color:var(--fg2,#ccd)"></div>',
          '</div>',
        '</div>',
        '<button id="dt-close" style="background:none;border:none;color:var(--fg2,#ccd);font-size:18px;cursor:pointer;padding:4px;border-radius:6px;line-height:1" title="Close tour">✕</button>',
      '</div>',
      '<div id="dt-progress-bar" style="height:3px;background:var(--bor,#2e3147);border-radius:2px;margin-bottom:20px;overflow:hidden">',
        '<div id="dt-progress-fill" style="height:100%;background:linear-gradient(90deg,#7c3aed,#a78bfa);border-radius:2px;transition:width .4s ease"></div>',
      '</div>',
      '<div id="dt-step-icon" style="font-size:36px;margin-bottom:12px;text-align:center"></div>',
      '<div id="dt-step-title" style="font-size:18px;font-weight:800;margin-bottom:10px;color:var(--fg,#e2e8f0);line-height:1.3"></div>',
      '<div id="dt-step-desc" style="font-size:13px;color:var(--fg2,#a0aec0);line-height:1.7;margin-bottom:22px"></div>',
      '<div id="dt-step-link-wrap" style="margin-bottom:20px">',
        '<a id="dt-step-link" href="#" style="display:inline-flex;align-items:center;gap:6px;font-size:12px;color:#a78bfa;text-decoration:none;background:rgba(124,58,237,.12);padding:6px 14px;border-radius:20px;font-weight:600;border:1px solid rgba(124,58,237,.3)">',
          '<i class="fa-solid fa-arrow-right-to-bracket"></i> Open this page',
        '</a>',
      '</div>',
      '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px">',
        '<button id="dt-prev" style="flex:1;padding:10px;border:1px solid var(--bor,#2e3147);background:var(--surface,#1a1d27);color:var(--fg,#e2e8f0);border-radius:8px;cursor:pointer;font-size:13px;font-weight:600">← Prev</button>',
        '<div id="dt-dots" style="display:flex;gap:5px;align-items:center"></div>',
        '<button id="dt-next" style="flex:1;padding:10px;background:linear-gradient(135deg,#7c3aed,#6d28d9);color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:700">Next →</button>',
      '</div>',
    ].join('');

    panel.style.cssText = [
      'position:fixed',
      'bottom:28px',
      'right:28px',
      'width:360px',
      'max-width:calc(100vw - 40px)',
      'background:var(--surface,#1a1d27)',
      'border:1px solid var(--border,#2e3147)',
      'border-radius:16px',
      'padding:24px',
      'z-index:10001',
      'box-shadow:0 20px 60px rgba(0,0,0,.6)',
      'opacity:0',
      'transform:translateY(20px)',
      'transition:opacity .3s,transform .3s',
    ].join(';');

    document.body.appendChild(panel);

    // Build dots
    var dots = document.getElementById('dt-dots');
    STEPS.forEach(function(_, i) {
      var d = document.createElement('div');
      d.className = 'dt-dot';
      d.dataset.idx = i;
      d.style.cssText = 'width:6px;height:6px;border-radius:50%;background:var(--bor,#2e3147);cursor:pointer;transition:all .2s';
      d.addEventListener('click', function() { goTo(parseInt(this.dataset.idx)); });
      dots.appendChild(d);
    });

    // Events
    document.getElementById('dt-close').addEventListener('click', closeTour);
    document.getElementById('dt-prev').addEventListener('click', function() { goTo(currentStep - 1); });
    document.getElementById('dt-next').addEventListener('click', function() {
      if (currentStep >= STEPS.length - 1) { closeTour(); } else { goTo(currentStep + 1); }
    });
    backdrop.addEventListener('click', closeTour);
  }

  // ── Render step ────────────────────────────────────────────────────────────
  function renderStep(idx) {
    var step = STEPS[idx];
    var pct  = ((idx + 1) / STEPS.length * 100).toFixed(0);

    // Parse emoji from title
    var emojiMatch = step.title.match(/^(\S+)\s/);
    var emoji      = emojiMatch ? emojiMatch[1] : '⚙️';
    var titleText  = step.title.replace(/^\S+\s/, '');

    document.getElementById('dt-step-icon').textContent  = emoji;
    document.getElementById('dt-step-title').textContent = titleText;
    document.getElementById('dt-step-desc').textContent  = step.desc;
    document.getElementById('dt-step-link').href         = step.link;
    document.getElementById('dt-progress-text').textContent = (idx + 1) + ' of ' + STEPS.length;
    document.getElementById('dt-progress-fill').style.width = pct + '%';
    document.getElementById('dt-next').textContent = idx >= STEPS.length - 1 ? '✓ Finish' : 'Next →';
    document.getElementById('dt-prev').style.opacity = idx === 0 ? '.35' : '1';
    document.getElementById('dt-prev').disabled = idx === 0;

    // Dots
    document.querySelectorAll('.dt-dot').forEach(function(d, i) {
      d.style.background    = i === idx ? '#7c3aed' : 'var(--bor,#2e3147)';
      d.style.width         = i === idx ? '18px' : '6px';
      d.style.borderRadius  = i === idx ? '3px' : '50%';
    });

    // Highlight sidebar nav item
    highlightNav(step.nav);
  }

  function goTo(idx) {
    if (idx < 0 || idx >= STEPS.length) return;
    currentStep = idx;
    renderStep(idx);
  }

  // ── Sidebar nav highlight ──────────────────────────────────────────────────
  var _lastHighlight = null;
  function highlightNav(section) {
    if (_lastHighlight) {
      _lastHighlight.style.outline = '';
      _lastHighlight.style.boxShadow = '';
      _lastHighlight.style.borderRadius = '';
    }
    var el = document.querySelector('[data-nav="' + section + '"], a[href*="' + section + '"]');
    if (!el) {
      // Try partial sidebar link match
      var links = document.querySelectorAll('.nav-link, .sidebar-link, [class*="nav"]');
      for (var i = 0; i < links.length; i++) {
        if ((links[i].href || '').includes(section) || (links[i].dataset.section || '') === section) {
          el = links[i]; break;
        }
      }
    }
    if (el) {
      el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      el.style.outline     = '2px solid #7c3aed';
      el.style.boxShadow   = '0 0 0 4px rgba(124,58,237,.25)';
      el.style.borderRadius = '6px';
      _lastHighlight = el;
    }
  }

  // ── Open / close ───────────────────────────────────────────────────────────
  function openTour() {
    if (!panel) buildTour();
    currentStep = 0;
    renderStep(0);

    backdrop.style.pointerEvents = 'auto';
    requestAnimationFrame(function() {
      backdrop.style.opacity = '1';
      panel.style.opacity    = '1';
      panel.style.transform  = 'translateY(0)';
    });
  }

  function closeTour() {
    if (_lastHighlight) {
      _lastHighlight.style.outline = '';
      _lastHighlight.style.boxShadow = '';
      _lastHighlight.style.borderRadius = '';
      _lastHighlight = null;
    }
    backdrop.style.opacity = '0';
    backdrop.style.pointerEvents = 'none';
    panel.style.opacity    = '0';
    panel.style.transform  = 'translateY(20px)';
  }

  // ── Keyboard navigation ────────────────────────────────────────────────────
  document.addEventListener('keydown', function(e) {
    if (!panel || panel.style.opacity === '0') return;
    if (e.key === 'ArrowRight') goTo(currentStep + 1);
    if (e.key === 'ArrowLeft')  goTo(currentStep - 1);
    if (e.key === 'Escape')     closeTour();
  });

  // ── Auto-start logic ───────────────────────────────────────────────────────
  window.startDemoTour = openTour;

  // Auto-start on first demo visit (once per session)
  if (!sessionStorage.getItem('dt_seen')) {
    sessionStorage.setItem('dt_seen', '1');
    document.addEventListener('DOMContentLoaded', function() {
      setTimeout(openTour, 1200);
    });
  }

})();
