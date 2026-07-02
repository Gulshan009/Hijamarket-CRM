<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title><?= e($pageTitle??'') ?> � <?= CRM_BRAND ?> Admin</title>
<?php include __DIR__.'/../_style.php'; ?>
</head>
<body>
<?php
// sidebar badge counts (cached in session for 60s to avoid 7 queries per page)
$_badgeTTL = 60;
$_badgeKey = '_badge_cache';
$_badgeTS  = '_badge_cache_ts';
if (empty($_SESSION[$_badgeKey]) || (time() - ($_SESSION[$_badgeTS] ?? 0)) > $_badgeTTL) {
    // Count pending CT subscriptions (safe — returns 0 if table doesn't exist yet)
    $_ctPending = 0;
    try { $_ctPending = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE status='pending'"); } catch(\Throwable $e) {}
    $_SESSION[$_badgeKey] = [
        'dep'  => (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'"),
        'wit'  => (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending'"),
        'kyc'  => (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending'"),
        'tix'  => (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status='open'"),
        'lead' => (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status='new'"),
        'lev'  => (int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE status='pending'"),
        'ct'   => $_ctPending,
    ];
    $_SESSION[$_badgeTS] = time();
}
$pendingDep   = $_SESSION[$_badgeKey]['dep'];
$pendingWit   = $_SESSION[$_badgeKey]['wit'];
$pendingKyc   = $_SESSION[$_badgeKey]['kyc'];
$openTix      = $_SESSION[$_badgeKey]['tix'];
$pendingLeads = $_SESSION[$_badgeKey]['lead'];
$pendingLevAdm= $_SESSION[$_badgeKey]['lev'];
$pendingCtSubs= $_SESSION[$_badgeKey]['ct'];
// admin notifications (always fresh)
$adminUnread  = (int)dbVal("SELECT COUNT(*) FROM crm_notifications WHERE user_type='admin' AND is_read=0");
$adminNotifs  = dbRows("SELECT * FROM crm_notifications WHERE user_type='admin' ORDER BY is_read ASC, created_at DESC LIMIT 20");
$navSections  = [
  'OPERATIONS' => [
    ['index',        'fa-gauge-high',        'Dashboard',     'dashboard',   0],
    ['clients',      'fa-address-book',      'Clients',       'clients',     0],
    ['leads',        'fa-user-plus',         'Leads',         'leads',       $pendingLeads],
  ],
  'SALES' => [
    ['sales_pipeline','fa-table-columns',    'Sales Pipeline','sales_pipeline',    0],
    ['leads',         'fa-inbox',            'Lead Inbox',    'leads',       $pendingLeads],
    ['lead_scoring',  'fa-star-half-stroke', 'Lead Scoring',  'lead_scoring',0],
  ],
  'FINANCE' => [
    ['deposits',          'fa-download',           'Deposits',          'deposits',          $pendingDep],
    ['auto_approval_rules','fa-circle-check',      'Auto-Approval Rules','auto_approval_rules',0],
    ['withdrawals',       'fa-upload',             'Withdrawals',       'withdrawals',       $pendingWit],
    ['exchanges',         'fa-arrows-rotate',      'Exchanges',         'exchanges',         0],
    ['transfers',         'fa-arrows-left-right-to-line','Transfers',   'transfers',         0],
    ['balance_ops',       'fa-coins',              'Balance Ops',       'balance_ops',       0],
    ['bulk_operations',   'fa-layer-group',        'Bulk Operations',   'bulk_operations',   0],
    ['scheduled_reports', 'fa-calendar-check',      'Scheduled Reports', 'scheduled_reports', 0],
    ['webhook_log',       'fa-plug-circle-bolt',   'Webhook Log',       'webhook_log',       (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM crm_payment_webhook_log WHERE status='failed'"); } catch(\Throwable $e){ return 0; } })()],
  ],
  'GROWTH' => [
    ['bonuses',           'fa-gift',               'Bonuses & Campaigns','bonuses',          0],
    ['savings',           'fa-piggy-bank',         'Savings Programs',  'savings',           0],
    ['cashback',          'fa-circle-dollar-to-slot','Cashback',        'cashback',          0],
    ['announcements',     'fa-bullhorn',           'Announcements',     'announcements',     0],
    ['onboarding',        'fa-list-check',         'Onboarding Steps',  'onboarding',        0],
    ['dormant_clients',   'fa-user-clock',         'Dormant Clients',   'dormant_clients',   0],
  ],
  'COMPLIANCE' => [
    ['kyc',               'fa-id-card',            'KYC Review',        'kyc',               $pendingKyc],
    ['kyc_levels',        'fa-layer-group',        'KYC Levels',        'kyc_levels',        0],
    ['kyc_reminders',     'fa-bell',               'KYC Reminders',     'kyc_reminders',     0],
    ['accreditation_tests','fa-clipboard-question','Accred. Tests',     'accreditation_tests',0],
    ['client_requests',   'fa-inbox',              'Client Requests',   'client_requests',   (int)dbVal("SELECT COUNT(*) FROM crm_client_requests WHERE status='pending'")],
    ['islamic_requests',  'fa-moon',               'Islamic Accounts',  'islamic_requests',  (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM crm_islamic_requests WHERE status='pending'"); } catch(\Throwable $e){ return 0; } })()],
    ['aml_checks',        'fa-shield-halved',      'AML Screening',     'aml_checks',        (function() { try { return (int)dbVal("SELECT COUNT(*) FROM crm_aml_checks WHERE result='flag' AND reviewed_by=0"); } catch(\Throwable $e){ return 0; } })()],
    ['gdpr',              'fa-user-shield',        'GDPR & Privacy',    'gdpr',              (function() { try { return (int)dbVal("SELECT COUNT(*) FROM crm_data_requests WHERE status='pending'"); } catch(\Throwable $e){ return 0; } })()],
  ],
  'RISK' => [
    ['risk_dashboard',    'fa-shield',        'Risk Dashboard',     'risk_dashboard',     0],
    ['risk_alerts',       'fa-triangle-exclamation',   'Risk Alerts',        'risk_alerts',   (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM crm_risk_alert_config WHERE is_active=1"); } catch(\Throwable $e){ return 0; } })()],
    ['risk_analysis',     'fa-magnifying-glass-chart', 'Robot & Scalp Scan', 'risk_analysis', 0],
    ['leverage_requests', 'fa-sliders',       'Leverage Requests',  'leverage_requests',  $pendingLevAdm],
  ],
  'COPY TRADING' => [
    ['ct_leaderboard',        'fa-trophy',              'Leaderboard',       'ct_leaderboard',        0],
    ['ct_masters',            'fa-crown',               'Master Profiles',   'ct_masters',            (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM ct_master_profiles WHERE status='pending'"); } catch(\Throwable $e){ return 0; } })()],
    ['ct_master_stats',       'fa-chart-line',          'Master Stats',      'ct_master_stats',       0],
    ['ct_subscriptions',      'fa-users',               'Subscriptions',     'ct_subscriptions',      $pendingCtSubs],
    ['ct_fee_plans',          'fa-percent',             'Fee Plans',         'ct_fee_plans',          0],
    ['ct_promo_codes',        'fa-tag',                 'Promo Codes',       'ct_promo_codes',        0],
    ['ct_pamm',               'fa-building-columns',    'PAMM',              'ct_pamm',               (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM ct_pamm_requests WHERE status='pending'"); } catch(\Throwable $e){ return 0; } })()],
    ['ct_robots',             'fa-robot',               'Trading Robots',    'ct_robots',             0],
    ['ct_symbol_mapping',     'fa-shuffle',             'Symbol Mapping',    'ct_symbol_mapping',     0],
    ['ct_business_partners',  'fa-people-arrows',       'Business Partners', 'ct_business_partners',  0],
    ['ct_settings',           'fa-gear',                'CT Settings',       'ct_settings_admin',     0],
    ['copy_trading',          'fa-copy',                'Legacy CT',         'copy_trading',          0],
    ['trade_monitor',         'fa-chart-area',          'Trade Monitor',     'trade_monitor',         0],
    ['copy_trading_advanced', 'fa-layer-group',         'Advanced CT',       'copy_trading_advanced', 0],
  ],
  'PARTNERS' => [
    ['portal_access',         'fa-key',               'Portal Access',           'portal_access',          0],
    ['ibs',                   'fa-handshake',         'IB Partners',             'ibs',                    0],
    ['ib_analytics',          'fa-chart-pie',         'IB Analytics',            'ib_analytics',           0],
    ['ib_tree',               'fa-sitemap',           'IB Network Tree',         'ib_tree',                0],
    ['commission_rates',      'fa-table',             'Rate Matrix',             'commission_rates',       0],
    ['ib_group_commissions',  'fa-table-cells',       'Lot Commission Rates',    'ib_group_commissions',   0],
    ['ib_trade_commissions',  'fa-chart-line',        'Trade Commission',        'ib_trade_commissions',   0],
    ['ib_wallets',            'fa-wallet',            'IB Wallets',              'ib_wallets',             0],
    ['ib_withdrawals',        'fa-money-bill-transfer','IB Withdrawals',          'ib_withdrawals',         (function(){ try { return (int)dbVal("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE status='pending'"); } catch(\Throwable $e){ return 0; } })()],
    ['settlement_log',        'fa-receipt',           'Settlement Log',          'settlement_log',         0],
    ['ib_commission_regen',   'fa-arrows-rotate',     'Regen Commissions',       'ib_commission_regen',    0],
    ['ib_assign_unlinked',    'fa-user-plus',         'Unlinked Clients',        'ib_assign_unlinked',     0],
  ],
  'ACCOUNTS' => [
    ['trading_accounts',      'fa-chart-column',      'Trading Accounts',        'trading_accounts',       0],
    ['create_mt5_account',    'fa-circle-plus',       'Create MT5 Account',      'create_mt5_account',     0],
    ['positions',             'fa-chart-candlestick', 'All Positions',           'positions',              0],
    ['account_orders',        'fa-list-check',        'Orders & Positions',      'account_orders',         0],
    ['mt5_accounts_info',     'fa-satellite-dish',    'MT5 Accounts Info',       'mt5_accounts_info',      0],
    ['account_types',         'fa-server',            'MT5 Groups',              'account_types',          0],
    ['instruments',           'fa-coins',             'Instruments',             'instruments',            0],
    ['account_groups',        'fa-layer-group',       'Account Groups',          'account_groups',         0],
    ['account_rights',        'fa-user-shield',       'Account Rights',          'account_rights',         0],
    ['account_cleanup',       'fa-broom',             'Account Cleanup',         'account_cleanup',        0],
    ['group_management',      'fa-server',            'Group Management',        'group_management',       0],
    ['payment_methods',       'fa-credit-card',       'Payment Methods',         'payment_methods',        0],
  ],
  'SUPPORT' => [
    ['tickets',           'fa-headset',      'Support',            'tickets',          $openTix],
    ['client_comms',      'fa-comments',     'Communications Log', 'client_comms',     0],
    ['live_chat',         'fa-comments',     'Live Chat',          'live_chat',        (function() { try { return (int)dbVal("SELECT COUNT(*) FROM crm_chat_sessions WHERE status='waiting'"); } catch(\Throwable $e){ return 0; } })()],
    ['help_center',       'fa-circle-question','Help Center',       'help_center',      0],
    ['bulk_email',        'fa-envelope-open-text','Bulk Email',       'bulk_email',       0],
    ['broadcast',         'fa-bullhorn',     'Broadcast',          'broadcast',        0],
    ['mt5_communication', 'fa-tower-broadcast','MT5 Mail/News',     'mt5_communication',0],
    ['banners',           'fa-rectangle-ad', 'Banners',            'banners',          0],
    ['marketing_library', 'fa-photo-film',   'Marketing Library',  'marketing_library',0],
  ],
  'ANALYTICS' => [
    ['analytics',          'fa-chart-pie',     'Analytics',          'analytics',         0],
    ['manager_performance','fa-user-tie',       'Manager Performance','manager_performance',0],
    ['revenue',           'fa-coins',             'Revenue & P&L',      'revenue',           0],
    ['retention_scores',  'fa-star-half-stroke',  'Retention Scores',   'retention_scores',  0],
    ['asset_volume', 'fa-chart-column',      'Asset Volume',  'asset_volume',0],
    ['reports',      'fa-chart-line',        'Reports',       'reports',     0],
  ],
  'AuroMarket' => [
    ['/mlm/admin/',                  'fa-diagram-project',   'MLM Dashboard',     'mlm_dashboard',   0],
    ['/mlm/admin/business_overview.php','fa-chart-pie',      'Business Overview',  'mlm_overview',    0],
    ['/mlm/admin/users.php',         'fa-users-between-lines','MLM Users',        'mlm_users',       0],
    ['/mlm/admin/transactions.php',  'fa-money-bill-transfer','MLM Transactions', 'mlm_transactions',0],
    ['/mlm/admin/commissions.php',   'fa-hand-holding-dollar','Commissions',      'mlm_commissions', 0],
    ['/mlm/admin/withdrawals.php',   'fa-upload',            'MLM Withdrawals',   'mlm_withdrawals', 0],
    ['/mlm/admin/ct_masters.php',    'fa-chart-line',        'CT Masters',        'mlm_ct_masters',  0],
    ['/mlm/admin/ct_profit_deduction.php','fa-money-bill-transfer','Profit Deduction','mlm_ct_profit',0],
    ['/mlm/admin/service_investments.php','fa-briefcase',    'Service Investments','mlm_investments', 0],
    ['/mlm/admin/service_config.php','fa-boxes-stacked',     'Services & Packages','mlm_svc_config', 0],
    ['/mlm/admin/level_requirements.php','fa-layer-group',   'Level Config',      'mlm_levels',      0],
    ['/mlm/admin/income_rates.php',  'fa-percent',           'Income Rates',      'mlm_rates',       0],
    ['/mlm/admin/cashback_release.php','fa-circle-dollar-to-slot','Cashback Release','mlm_cashback',  0],
    ['/mlm/admin/matching_income.php','fa-arrows-split-up-and-left','Matching Income','mlm_matching', 0],
    ['/mlm/admin/user_reparent.php', 'fa-code-branch',       'Re-parent User',   'mlm_reparent',    0],
    ['/mlm/admin/reports.php',       'fa-chart-pie',          'MLM Reports',      'mlm_reports',     0],
    ['/mlm/admin/audit_log.php',     'fa-clipboard-check',   'MLM Audit Log',    'mlm_audit',       0],
    ['/mlm/admin/income_guide.php',  'fa-book-open',         'Income Guide',     'mlm_income_guide', 0],
  ],
  'PrimeX' => [
    ['/primex/admin/',                    'fa-crown',               'PrimeX Dashboard',   'px_dashboard',   0],
    ['/primex/admin/users.php',           'fa-users',               'PrimeX Users',       'px_users',       0],
    ['/primex/admin/distributions.php',   'fa-money-bill-wave',     'Distributions',      'px_dist',        0],
    ['/primex/admin/withdrawals.php',     'fa-upload',              'PX Withdrawals',     'px_withdrawals', 0],
    ['/primex/admin/deposits.php',        'fa-download',            'PX Deposits',        'px_deposits',    0],
    ['/primex/admin/payment_methods.php', 'fa-credit-card',         'PX Pay Methods',     'px_pay_methods', 0],
    ['/primex/admin/link_referral.php',   'fa-link',                'Referral Links',     'px_links',       0],
    ['/primex/admin/masters.php',         'fa-user-tie',            'PX Masters',         'px_masters',     0],
    ['/primex/admin/ct_profit_deduction.php','fa-money-bill-transfer','PX Profit Deduct', 'px_ct_profit',   0],
    ['/primex/admin/reports.php',         'fa-chart-pie',           'PrimeX Reports',     'px_reports',     0],
    ['/primex/admin/settings.php',        'fa-sliders',             'PrimeX Settings',    'px_settings',    0],
    ['/primex/admin/audit_log.php',       'fa-clipboard-check',     'PX Audit Log',       'px_audit',       0],
  ],
  'CLIENT CONFIG' => [
    ['client_types',       'fa-tags',               'Client Types',       'client_types',        0],
    ['jurisdictions',      'fa-globe',              'Jurisdictions',      'jurisdictions',        0],
    ['event_notifications','fa-bell-concierge',     'Event Notifications','event_notifications',  0],
    ['email_templates',    'fa-envelope-open-text', 'Email Templates',    'email_templates',      0],
    ['sms_providers',      'fa-mobile-screen-button','SMS Providers',     'sms_providers',        0],
  ],
  'GROWTH TOOLS' => [
    ['email_campaigns','fa-envelope-open-text', 'Email Campaigns','email_campaigns',0],
    ['contests',       'fa-trophy',             'Trading Contests','contests',     0],
    ['tasks',          'fa-circle-check',       'Tasks',           'tasks',        (function() { try { return (int)dbVal("SELECT COUNT(*) FROM crm_tasks WHERE status='open' AND (assigned_to=0 OR assigned_to=?)",[(int)($_SESSION['crm_admin_id']??0)]); } catch(\Throwable $e){ return 0; } })()],
  ],
  'ADMIN' => [
    ['login_as',       'fa-user-lock',         'Login As User',  'login_as',      0],
    ['managers',       'fa-user-shield',        'Managers',       'managers',      0],
    ['webhooks',       'fa-code-branch',        'Webhooks',       'webhooks',      0],
    ['notifications',  'fa-bell',               'Notifications',  'notifications', $adminUnread],
    ['audit_log',      'fa-clipboard-check',    'Audit Log',      'audit_log',     0],
    ['action_journal', 'fa-rotate-left',        'Action Journal', 'action_journal', 0],
    ['two_factor',     'fa-shield-halved',      '2FA Security',   'two_factor',    0],
    ['migrations',     'fa-database',           'DB Migrations',  'migrations',    (function(){ try { $p=glob(__DIR__.'/migration_files/*.sql'); $a=dbRows("SELECT filename FROM crm_migrations WHERE status='ok'"); $done=array_column((array)$a,'filename'); return count(array_filter($p,fn($f)=>!in_array(basename($f),$done))); } catch(\Throwable $e){ return 0; } })()],
    ['demo_toggle',    'fa-flask',              'Demo Mode',      'demo_toggle',   0],
    ['settings',       'fa-gear',               'Settings',       'settings',      0],
  ],
];
$pg = $pageSection??'';

// Restrict nav for non-superadmin roles with explicit permissions set
if ($admin->role !== 'superadmin' && is_array($admin->permissions)) {
    $allowedKeys = $admin->permissions;
    foreach ($navSections as $secTitle => $secItems) {
        $navSections[$secTitle] = array_values(array_filter($secItems, fn($item) => in_array($item[3], $allowedKeys)));
        if (empty($navSections[$secTitle])) unset($navSections[$secTitle]);
    }
}

// Hide MLM nav section for ALL admin roles when MLM is disabled
if (dbVal("SELECT `value` FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1") === '0') {
    unset($navSections['AuroMarket']);
}

// Hide PrimeX nav section when PrimeX is disabled
try {
    $_pxNavDb = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '');
    $_pxEnabled = $_pxNavDb->query("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1")->fetchColumn();
    if ($_pxEnabled === '0') {
        unset($navSections['PrimeX']);
    }
} catch (\Exception $_pxNavEx) { /* if DB unavailable, keep PrimeX visible */ }

// ── Demo mode: replace full nav with a curated prospect-facing set ────────
if (isDemoMode()) {
    // Scope badge counts to demo data only
    $pendingDep    = (int)dbVal("SELECT COUNT(*) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE d.status='pending' AND c.is_demo=1");
    $pendingWit    = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE w.status='pending' AND c.is_demo=1");
    $pendingKyc    = (int)dbVal("SELECT COUNT(*) FROM crm_documents d JOIN crm_clients c ON c.id=d.client_id WHERE d.status='pending' AND c.is_demo=1");
    $openTix       = (int)dbVal("SELECT COUNT(*) FROM crm_tickets t WHERE t.status='open' AND (t.user_type!='client' OR t.user_id IN (SELECT id FROM crm_clients WHERE is_demo=1))");
    $pendingCtSubs = 0;
    $adminUnread   = 0;
    $navSections = [
        'OVERVIEW' => [
            ['index',        'fa-gauge-high',   'Dashboard',       'dashboard',        0],
        ],
        'CLIENTS' => [
            ['clients',      'fa-address-book', 'Clients',         'clients',          0],
            ['kyc',          'fa-id-card',      'KYC Review',      'kyc',              $pendingKyc],
            ['deposits',     'fa-download',     'Deposits',        'deposits',         $pendingDep],
            ['withdrawals',  'fa-upload',       'Withdrawals',     'withdrawals',      $pendingWit],
            ['trading_accounts','fa-chart-column','Trading Accounts','trading_accounts',0],
        ],
        'PARTNERS' => [
            ['ibs',          'fa-handshake',    'IB Partners',     'ibs',              0],
            ['ib_analytics', 'fa-chart-pie',    'IB Analytics',    'ib_analytics',     0],
            ['ib_tree',      'fa-sitemap',      'IB Network Tree', 'ib_tree',          0],
        ],
        'COPY TRADING' => [
            ['ct_leaderboard',  'fa-trophy',  'Leaderboard',   'ct_leaderboard',   0],
            ['ct_masters',      'fa-crown',   'Master Profiles','ct_masters',       0],
            ['ct_subscriptions','fa-users',   'Subscriptions', 'ct_subscriptions', $pendingCtSubs],
        ],
        'SUPPORT' => [
            ['tickets',      'fa-headset',      'Support Tickets', 'tickets',          $openTix],
        ],
        'ANALYTICS' => [
            ['analytics',    'fa-chart-pie',    'Analytics',       'analytics',        0],
            ['reports',      'fa-chart-line',   'Reports',         'reports',          0],
        ],
        'ADMIN' => [
            ['login_as',     'fa-user-lock',    'Login As User',   'login_as',         0],
            ['demo_toggle',  'fa-flask',        'Demo Mode',       'demo_toggle',      0],
        ],
    ];
}
?>
<aside class="sidebar" id="sidebar">
  <div class="sidebar-header">
    <a href="index" class="brand">
      <i class="fa-solid fa-bolt"></i>
      <span class="brand-text"><?= CRM_BRAND ?></span>
    </a>
    <button class="toggle-btn" onclick="sidebar()" title="Toggle sidebar">
      <i class="fa-solid fa-angles-left"></i>
    </button>
  </div>
  <nav class="sidebar-nav">
    <?php foreach($navSections as $sectionTitle=>$sectionItems): ?>
    <div class="section-title"><?= $sectionTitle ?></div>
    <?php foreach($sectionItems as [$href,$icon,$label,$sec,$cnt]): ?>
    <a href="<?= $href ?>" class="nav-item <?= $pg===$sec?'active':'' ?>" title="<?= $label ?>">
      <i class="fa-solid <?= $icon ?>"></i>
      <span class="nav-label"><?= $label ?></span>
      <?php if($cnt>0): ?><span class="nav-badge"><?= $cnt ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php endforeach; ?>
  </nav>
  <div class="sidebar-footer">
    <a href="logout" class="logout-btn" title="Logout">
      <i class="fa-solid fa-right-from-bracket"></i>
      <span class="sidebar-footer-text">Sign Out</span>
    </a>
  </div>
</aside>
<div class="main-wrapper" id="main-wrapper">
  <div class="top-bar">
    <div class="top-bar-left">
      <button class="mobile-menu-btn" onclick="mobileSidebar()"><i class="fa-solid fa-bars"></i></button>
      <span class="top-bar-title"><?= e($pageTitle??'Admin') ?></span>
    </div>
    <div class="top-bar-right">
      <a href="<?= USER_URL ?>/" class="notif-btn" title="View as Client" style="display:none"><i class="fa-solid fa-eye"></i></a>
      <!-- Admin Notifications Bell -->
      <div style="position:relative" id="notif-bell-wrap">
        <button class="notif-btn" id="notif-bell-btn" onclick="toggleAdminNotifs(event)" title="Notifications" style="position:relative">
          <i class="fa-solid fa-bell"></i>
          <?php if($adminUnread>0): ?><span class="notif-dot" id="notif-dot"></span><?php endif; ?>
        </button>
        <div id="notif-dropdown" style="display:none;position:absolute;right:0;top:calc(100% + 8px);width:340px;background:var(--bg2);border:1px solid var(--bor);border-radius:10px;box-shadow:0 8px 32px rgba(0,0,0,.35);z-index:9999;overflow:hidden">
          <div style="padding:12px 16px;border-bottom:1px solid var(--bor);display:flex;justify-content:space-between;align-items:center">
            <span style="font-weight:700;font-size:14px"><i class="fa-solid fa-bell"></i> Notifications</span>
            <div style="display:flex;align-items:center;gap:8px">
              <?php if($adminUnread>0): ?>
              <span style="background:var(--acc);color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:20px"><?= $adminUnread ?> new</span>
              <?php endif; ?>
              <button type="button" onclick="toggleAdminNotifs(event)" style="background:none;border:none;color:var(--fg2);cursor:pointer;font-size:18px;line-height:1;padding:0 2px" title="Close">&times;</button>
            </div>
          </div>
          <div style="max-height:360px;overflow-y:auto">
            <?php if(!$adminNotifs): ?>
            <div style="padding:24px;text-align:center;color:var(--fg2);font-size:13px"><i class="fa-solid fa-bell-slash"></i><br>No notifications yet</div>
            <?php else: ?>
            <?php foreach($adminNotifs as $n): ?>
            <div data-unread="<?= $n->is_read?0:1 ?>" style="padding:10px 16px;border-bottom:1px solid var(--bor);<?= !$n->is_read?'background:rgba(108,140,255,0.07)':'' ?>">
              <div data-title style="font-weight:<?= !$n->is_read?'600':'400' ?>;font-size:13px;margin-bottom:2px"><?= e($n->title) ?></div>
              <div style="font-size:12px;color:var(--fg2)"><?= e($n->message) ?></div>
              <div style="font-size:11px;color:var(--muted);margin-top:3px"><?= date('d M Y H:i', strtotime($n->created_at)) ?></div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <div style="padding:10px 16px;text-align:center;border-top:1px solid var(--bor);display:flex;justify-content:space-between;align-items:center">
            <a href="notifications" style="font-size:12px;color:var(--acc);text-decoration:none"><i class="fa-solid fa-list"></i> View All</a>
            <button onclick="markAdminNotifsRead()" style="background:none;border:none;color:var(--acc);cursor:pointer;font-size:12px"><i class="fa-solid fa-check-double"></i> Mark all read</button>
          </div>
        </div>
      </div>
      <button type="button" class="theme-switcher-btn" onclick="toggleThemeMenu(this)" title="Switch color theme">
        <i class="fa-solid fa-palette"></i> Theme
      </button>
      <div class="user-chip">
        <i class="fa-solid fa-user-shield"></i>
        <span><?= e($admin->name) ?> <small style="color:var(--fg2);font-weight:400;font-size:11px"><?= ucfirst(e($admin->role)) ?></small></span>
      </div>
    </div>
  </div>
  <?php include __DIR__.'/../demo/_banner.php'; ?>
  <main class="page-content"><div class="container">
<?php if (!empty($_SESSION['flash'])): $__f=$_SESSION['flash']; unset($_SESSION['flash']); ?>
<div class="alert alert-<?= e($__f['type']??'info') ?>" style="margin-bottom:14px"><i class="fa-solid fa-circle-info"></i> <?= e($__f['msg']??'') ?></div>
<?php endif; ?>
<?= $content ?? '' ?>
  </div></main>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
(function(){
  var open = false;
  window.toggleAdminNotifs = function(e) {
    if (e) e.stopPropagation();
    var dd = document.getElementById('notif-dropdown');
    open = !open;
    dd.style.display = open ? 'block' : 'none';
    if (open) markAdminNotifsRead();
  };
  window.markAdminNotifsRead = function() {
    var dot = document.getElementById('notif-dot');
    if (dot) dot.style.display = 'none';
    fetch('ajax_mark_notifs', {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','X-CSRF-Token':'<?= csrf_token() ?>'}});
    document.querySelectorAll('#notif-dropdown [data-unread="1"]').forEach(function(el) {
      el.style.background = '';
      el.setAttribute('data-unread', '0');
      var title = el.querySelector('[data-title]');
      if (title) title.style.fontWeight = '400';
    });
  };
  // Close dropdown when clicking/tapping outside
  function closeNotif() {
    if (!open) return;
    document.getElementById('notif-dropdown').style.display = 'none';
    open = false;
  }
  document.addEventListener('click', function(e) {
    var wrap = document.getElementById('notif-bell-wrap');
    var dd   = document.getElementById('notif-dropdown');
    if (open && wrap && !wrap.contains(e.target) && dd && !dd.contains(e.target)) closeNotif();
  });
  // Handle touchstart for faster response on mobile
  document.addEventListener('touchstart', function(e) {
    var wrap = document.getElementById('notif-bell-wrap');
    var dd   = document.getElementById('notif-dropdown');
    if (open && wrap && !wrap.contains(e.target) && dd && !dd.contains(e.target)) closeNotif();
  }, {passive: true});
})();
</script>
</body></html>
