<?php
function require_admin(?string $requiredSection = null): object {
    demoExpireCheck();
    if (empty($_SESSION['crm_admin_id'])) {
        header('Location: login.php'); exit;
    }
    global $crm_db;
    $s = $crm_db->prepare("SELECT role, permissions, mask_data, geo_mode, geo_countries, telegram_chat_id, slack_user_id, notif_events FROM crm_admins WHERE id=?");
    $s->execute([$_SESSION['crm_admin_id']]);
    $row = $s->fetch();
    $perms = null;
    if ($row && $row->role !== 'superadmin' && $row->permissions !== null) {
        $perms = json_decode($row->permissions, true);
        if (!is_array($perms)) $perms = null;
    }
    $admin = (object)[
        'id'             => $_SESSION['crm_admin_id'],
        'name'           => $_SESSION['crm_admin_name'],
        'role'           => $_SESSION['crm_admin_role'],
        'permissions'    => $perms,
        'mask_data'      => isDemoMode() ? 1 : (int)($row->mask_data ?? 0),
        'geo_mode'       => $row->geo_mode ?? 'allow',
        'geo_countries'  => $row->geo_countries ?? null,
        'telegram_chat_id' => $row->telegram_chat_id ?? null,
        'slack_user_id'  => $row->slack_user_id ?? null,
        'notif_events'   => $row->notif_events ?? null,
    ];

    // Auto-detect required section from calling filename when not explicitly provided
    if ($requiredSection === null && $perms !== null) {
        $bt     = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $caller = basename($bt[1]['file'] ?? $bt[0]['file'] ?? '', '.php');
        // Map "view" pages and aliases to their parent nav key
        $fileToSection = [
            'client_view'          => 'clients',
            'lead_view'            => 'leads',
            'ticket_view'          => 'tickets',
            'ib_view'              => 'ibs',
            'ib_assign_unlinked'   => 'ib_assign_unlinked',
            'ib_commission_regen'  => 'ib_commission_regen',
            'ib_group_commissions' => 'ib_group_commissions',
            'ib_referral_import'   => 'ib_referral_import',
            'ib_trade_commissions' => 'ib_trade_commissions',
        ];
        // All known nav-section keys (pages that should be permission-gated)
        $navSections = [
            'dashboard','clients','leads','sales_pipeline','lead_scoring','deposits','withdrawals','exchanges','transfers',
            'bonuses','balance_ops','scheduled_reports','savings','cashback','announcements','onboarding',
            'kyc','kyc_levels','accreditation_tests','client_requests',
            'risk_dashboard','risk_analysis','leverage_requests',
            'copy_trading','copy_trading_advanced','trade_monitor',
            'ct_leaderboard','ct_masters','ct_subscriptions','ct_fee_plans','ct_promo_codes',
            'ct_pamm','ct_robots','ct_symbol_mapping','ct_business_partners','ct_settings_admin',
            'portal_access','ibs','ib_tree','ib_group_commissions','ib_trade_commissions',
            'ib_commission_regen','ib_assign_unlinked','ib_referral_import','data_import',
            'trading_accounts','mt5_accounts_info','account_types','payment_methods',
            'create_mt5_account','positions','account_orders','account_groups',
            'account_rights','account_cleanup','group_management','instruments','bulk_operations',
            'tickets','broadcast','banners','reports',
            'client_types','jurisdictions','event_notifications','email_templates','sms_providers',
            'login_as','managers','notifications','audit_log','action_journal','two_factor','demo_toggle','settings',
            'mlm_dashboard','mlm_overview','mlm_users','mlm_transactions','mlm_commissions',
            'mlm_withdrawals','mlm_ct_masters','mlm_ct_profit','mlm_investments',
            'mlm_svc_config','mlm_levels','mlm_rates','mlm_cashback','mlm_matching',
            'mlm_reparent','mlm_reports','mlm_audit','mlm_income_guide',
            'px_dashboard','px_users','px_dist','px_withdrawals','px_deposits',
            'px_pay_methods','px_links','px_masters','px_ct_profit','px_reports',
            'px_settings','px_audit',
        ];
        $detected = $fileToSection[$caller] ?? (in_array($caller, $navSections, true) ? $caller : null);
        if ($detected !== null) {
            $requiredSection = $detected;
        }
    }

    // Enforce permission if a section was resolved and admin has restricted perms
    if ($requiredSection !== null && $admin->permissions !== null) {
        if (!in_array($requiredSection, $admin->permissions, true)) {
            http_response_code(403);
            die('<div style="padding:40px;color:#ef4444;font-family:sans-serif"><h2>Access Denied</h2><p>You do not have permission to access this section.</p><a href="javascript:history.back()" style="color:#6c8cff;margin-right:16px">Go Back</a><a href="logout.php" style="color:#6c8cff">Logout</a></div>');
        }
    }
    return $admin;
}
