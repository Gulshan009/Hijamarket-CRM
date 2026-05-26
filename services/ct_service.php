<?php
/**
 * Copy Trading Enterprise Service
 * Shared functions for master profiles, service plans, and user subscriptions.
 * All DB operations use the forex_crm database via global $crm_db helpers.
 */

// ── DB Bootstrap ────────────────────────────────────────────────────────────
function ct_ensureTables(): void {
    $ddl = [
    "CREATE TABLE IF NOT EXISTS ct_master_profiles (
        id              INT UNSIGNED    PRIMARY KEY AUTO_INCREMENT,
        client_id       INT UNSIGNED    NULL COMMENT 'Set when client self-applies via become_master',
        mt5_login       BIGINT UNSIGNED NOT NULL DEFAULT 0,
        display_name    VARCHAR(100)    NOT NULL,
        bio             TEXT,
        strategy        VARCHAR(200)    NOT NULL DEFAULT '',
        strategy_type   VARCHAR(50)     DEFAULT 'mixed',
        risk_level      ENUM('low','medium','high') DEFAULT 'medium',
        currency        VARCHAR(10)     DEFAULT 'USD',
        master_password VARCHAR(255)    DEFAULT 'manager_auth',
        is_public       TINYINT(1)      NOT NULL DEFAULT 0,
        is_verified     TINYINT(1)      NOT NULL DEFAULT 0,
        min_balance     DECIMAL(12,2)   DEFAULT 0.00,
        min_copy_amount DECIMAL(18,2)   NOT NULL DEFAULT 100.00,
        perf_fee_pct    DECIMAL(5,2)    DEFAULT 20.00,
        followers       INT UNSIGNED    NOT NULL DEFAULT 0,
        avatar_url      VARCHAR(255),
        status          ENUM('pending','active','suspended','rejected') NOT NULL DEFAULT 'active',
        sort_order      INT             NOT NULL DEFAULT 0,
        created_at      DATETIME        DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_mt5 (mt5_login),
        INDEX idx_client (client_id)
    )",
    "CREATE TABLE IF NOT EXISTS ct_service_plans (
        id              INT UNSIGNED    PRIMARY KEY AUTO_INCREMENT,
        plan_name       VARCHAR(100)    NOT NULL,
        description     TEXT,
        monthly_fee     DECIMAL(10,2)   DEFAULT 0.00,
        perf_fee_pct    DECIMAL(5,2)    DEFAULT 20.00,
        copy_mode       VARCHAR(20)     DEFAULT 'ratio',
        lot_multiplier  DECIMAL(5,2)    DEFAULT 1.00,
        min_lots        DECIMAL(8,2)    DEFAULT 0.01,
        max_lots        DECIMAL(8,2)    DEFAULT 0.00,
        copy_sltp       TINYINT(1)      DEFAULT 1,
        copy_pending    TINYINT(1)      DEFAULT 0,
        equity_stop_pct DECIMAL(5,2)   DEFAULT 0.00,
        features        TEXT            COMMENT 'JSON array of feature strings',
        is_active       TINYINT(1)      DEFAULT 1,
        sort_order      INT             DEFAULT 0,
        created_at      DATETIME        DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS ct_user_subscriptions (
        id                  INT UNSIGNED    PRIMARY KEY AUTO_INCREMENT,
        client_id           INT UNSIGNED    NOT NULL,
        master_profile_id   INT UNSIGNED    NOT NULL,
        plan_id             INT UNSIGNED,
        follower_mt5_login  BIGINT UNSIGNED NOT NULL,
        follower_mt5_pwd    VARCHAR(255)    NOT NULL,
        copy_mode           VARCHAR(20)     DEFAULT 'ratio',
        lot_multiplier      DECIMAL(5,2)    DEFAULT 1.00,
        min_lots            DECIMAL(8,2)    DEFAULT 0.01,
        max_lots            DECIMAL(8,2)    DEFAULT 0.00,
        copy_sltp           TINYINT(1)      DEFAULT 1,
        reverse_trading     TINYINT(1)      DEFAULT 0,
        copy_pending        TINYINT(1)      DEFAULT 0,
        symbol_filter       VARCHAR(500),
        equity_stop_pct     DECIMAL(5,2)    DEFAULT 0.00,
        alert_email         VARCHAR(255),
        api_subscription_id INT UNSIGNED    COMMENT 'ID in .NET MultiBrokerSubscriptions',
        status              ENUM('pending','active','paused','cancelled','rejected') DEFAULT 'pending',
        status_reason       VARCHAR(500),
        requested_at        DATETIME        DEFAULT CURRENT_TIMESTAMP,
        activated_at        DATETIME,
        paused_at           DATETIME,
        cancelled_at        DATETIME,
        admin_notes         TEXT,
        approved_by         INT UNSIGNED,
        created_at          DATETIME        DEFAULT CURRENT_TIMESTAMP,
        updated_at          DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_fl_ma (follower_mt5_login, master_profile_id)
    )",
    "CREATE TABLE IF NOT EXISTS ct_subscription_logs (
        id              BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
        subscription_id INT UNSIGNED    NOT NULL,
        action          VARCHAR(50)     NOT NULL,
        old_status      VARCHAR(20),
        new_status      VARCHAR(20),
        performed_by    VARCHAR(100),
        notes           TEXT,
        created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_sub (subscription_id)
    )",
    ];
    foreach ($ddl as $sql) { try { dbExec($sql); } catch (\Throwable $e) { /* already exists */ } }

    // Migrate: add columns missing on existing deployments
    // MySQL does not support ADD COLUMN IF NOT EXISTS — catch error 1060 (duplicate column) instead
    static $migrated = false;
    if (!$migrated) {
        $migs = [
            "ALTER TABLE ct_master_profiles ADD COLUMN client_id INT UNSIGNED NULL AFTER id",
            "ALTER TABLE ct_master_profiles ADD COLUMN status ENUM('pending','active','suspended','rejected') NOT NULL DEFAULT 'active'",
        ];
        foreach ($migs as $sql) { try { dbExec($sql); } catch (\Throwable $e) { /* 1060 = already exists, safe to ignore */ } }
        $migrated = true;
    }
}

// ══ Master Profiles ══════════════════════════════════════════════════════════

function ct_getMasters(bool $publicOnly = false): array {
    $where = $publicOnly ? 'WHERE is_public=1 AND is_verified=1' : '';
    return dbRows("SELECT * FROM ct_master_profiles $where ORDER BY sort_order DESC, created_at DESC");
}

function ct_getMaster(int $id): ?object {
    return dbRow("SELECT * FROM ct_master_profiles WHERE id=?", [$id]);
}

function ct_createMaster(array $d): int {
    return dbExec(
        "INSERT INTO ct_master_profiles
            (mt5_login,display_name,bio,strategy_type,risk_level,currency,master_password,
             is_public,is_verified,min_balance,perf_fee_pct,avatar_url)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
        [$d['mt5_login'],$d['display_name'],$d['bio']??'',$d['strategy_type']??'mixed',
         $d['risk_level']??'medium',$d['currency']??'USD',$d['master_password']??'manager_auth',
         $d['is_public']??0,$d['is_verified']??0,$d['min_balance']??0,
         $d['perf_fee_pct']??20,$d['avatar_url']??null]
    );
}

function ct_updateMaster(int $id, array $d): bool {
    return dbAffect(
        "UPDATE ct_master_profiles SET
            display_name=?,bio=?,strategy_type=?,risk_level=?,currency=?,
            master_password=?,is_public=?,is_verified=?,min_balance=?,perf_fee_pct=?,
            avatar_url=?,updated_at=NOW()
         WHERE id=?",
        [$d['display_name'],$d['bio']??'',$d['strategy_type']??'mixed',$d['risk_level']??'medium',
         $d['currency']??'USD',$d['master_password']??'manager_auth',
         $d['is_public']??0,$d['is_verified']??0,$d['min_balance']??0,
         $d['perf_fee_pct']??20,$d['avatar_url']??null,$id]
    ) >= 0;
}

function ct_deleteMaster(int $id): bool {
    $subs = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE master_profile_id=? AND status IN ('pending','active','paused')", [$id]);
    if ($subs > 0) return false;
    dbAffect("DELETE FROM ct_master_profiles WHERE id=?", [$id]);
    return true;
}

function ct_masterFollowerCount(int $masterId): int {
    return (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE master_profile_id=? AND status='active'", [$masterId]);
}

// ══ Service Plans ════════════════════════════════════════════════════════════

function ct_getPlans(bool $activeOnly = true): array {
    $where = $activeOnly ? 'WHERE is_active=1' : '';
    return dbRows("SELECT * FROM ct_service_plans $where ORDER BY sort_order ASC, monthly_fee ASC");
}

function ct_getPlan(int $id): ?object {
    return dbRow("SELECT * FROM ct_service_plans WHERE id=?", [$id]);
}

function ct_createPlan(array $d): int {
    return dbExec(
        "INSERT INTO ct_service_plans
            (plan_name,description,monthly_fee,perf_fee_pct,copy_mode,lot_multiplier,
             min_lots,max_lots,copy_sltp,copy_pending,equity_stop_pct,features,is_active,sort_order)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
        [$d['plan_name'],$d['description']??'',$d['monthly_fee']??0,$d['perf_fee_pct']??20,
         $d['copy_mode']??'ratio',$d['lot_multiplier']??1,$d['min_lots']??0.01,$d['max_lots']??0,
         $d['copy_sltp']??1,$d['copy_pending']??0,$d['equity_stop_pct']??0,
         $d['features']??null,$d['is_active']??1,$d['sort_order']??0]
    );
}

function ct_updatePlan(int $id, array $d): bool {
    return dbAffect(
        "UPDATE ct_service_plans SET
            plan_name=?,description=?,monthly_fee=?,perf_fee_pct=?,copy_mode=?,lot_multiplier=?,
            min_lots=?,max_lots=?,copy_sltp=?,copy_pending=?,equity_stop_pct=?,features=?,
            is_active=?,sort_order=?
         WHERE id=?",
        [$d['plan_name'],$d['description']??'',$d['monthly_fee']??0,$d['perf_fee_pct']??20,
         $d['copy_mode']??'ratio',$d['lot_multiplier']??1,$d['min_lots']??0.01,$d['max_lots']??0,
         $d['copy_sltp']??1,$d['copy_pending']??0,$d['equity_stop_pct']??0,
         $d['features']??null,$d['is_active']??1,$d['sort_order']??0,$id]
    ) >= 0;
}

// ══ User Subscriptions ═══════════════════════════════════════════════════════

function ct_getSubscriptions(string $status = ''): array {
    $conds = []; $params = [];
    if ($status) { $conds[] = 's.status=?'; $params[] = $status; }
    if (isDemoMode()) { $conds[] = 'c.is_demo=1'; }
    $where = $conds ? 'WHERE '.implode(' AND ', $conds) : '';
    return dbRows(
        "SELECT s.*,
                c.first_name, c.last_name, c.email AS client_email,
                m.display_name AS master_name, m.mt5_login AS master_mt5, m.risk_level,
                p.plan_name
         FROM ct_user_subscriptions s
         JOIN crm_clients c ON c.id = s.client_id
         JOIN ct_master_profiles m ON m.id = s.master_profile_id
         LEFT JOIN ct_service_plans p ON p.id = s.plan_id
         $where
         ORDER BY s.created_at DESC",
        $params
    );
}

function ct_getSubscription(int $id): ?object {
    return dbRow(
        "SELECT s.*,
                c.first_name, c.last_name, c.email AS client_email,
                m.display_name AS master_name, m.mt5_login AS master_mt5,
                m.risk_level, m.master_password, m.perf_fee_pct,
                p.plan_name
         FROM ct_user_subscriptions s
         JOIN crm_clients c ON c.id = s.client_id
         JOIN ct_master_profiles m ON m.id = s.master_profile_id
         LEFT JOIN ct_service_plans p ON p.id = s.plan_id
         WHERE s.id=?",
        [$id]
    );
}

function ct_getClientSubscriptions(int $clientId): array {
    return dbRows(
        "SELECT s.*,
                m.display_name AS master_name, m.mt5_login AS master_mt5,
                m.risk_level, m.perf_fee_pct, m.bio AS master_bio,
                m.strategy_type, m.avatar_url,
                p.plan_name, p.monthly_fee
         FROM ct_user_subscriptions s
         JOIN ct_master_profiles m ON m.id = s.master_profile_id
         LEFT JOIN ct_service_plans p ON p.id = s.plan_id
         WHERE s.client_id=?
         ORDER BY s.created_at DESC",
        [$clientId]
    );
}

function ct_createSubscription(int $clientId, array $d): int {
    return dbExec(
        "INSERT INTO ct_user_subscriptions
            (client_id,master_profile_id,plan_id,follower_mt5_login,follower_mt5_pwd,
             copy_mode,lot_multiplier,min_lots,max_lots,copy_sltp,reverse_trading,
             copy_pending,symbol_filter,equity_stop_pct,alert_email,status,requested_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending',NOW())",
        [$clientId,$d['master_profile_id'],$d['plan_id']??null,$d['follower_mt5_login'],
         crmEncrypt($d['follower_mt5_pwd']??''),$d['copy_mode']??'ratio',$d['lot_multiplier']??1,
         $d['min_lots']??0.01,$d['max_lots']??0,$d['copy_sltp']??1,
         $d['reverse_trading']??0,$d['copy_pending']??0,$d['symbol_filter']??null,
         $d['equity_stop_pct']??0,$d['alert_email']??null]
    );
}

/**
 * Approve and activate a subscription: calls .NET MultiBrokerCopy API.
 * Returns [bool success, string errorMsg].
 */
function ct_activateSubscription(int $subId, int $adminId = 0, string $adminName = 'system'): array {
    $sub = ct_getSubscription($subId);
    if (!$sub) return [false, 'Subscription not found'];
    if (!in_array($sub->status, ['pending','paused'])) return [false, 'Cannot activate from status: '.$sub->status];

    // Call .NET API
    $payload = [
        'masterBrokerId'   => 'MT5',
        'masterLogin'      => (string)$sub->master_mt5,
        'masterPassword'   => $sub->master_password ?: 'manager_auth',
        'followerBrokerId' => 'MT5',
        'followerLogin'    => (string)$sub->follower_mt5_login,
        'followerPassword' => crmDecrypt($sub->follower_mt5_pwd ?? ''),
        'subscriptionName' => "Client #{$sub->client_id} — {$sub->master_name}",
        'parameters'       => [
            'copyMode'          => $sub->copy_mode,
            'lotMultiplier'     => (float)$sub->lot_multiplier,
            'minLots'           => (float)$sub->min_lots,
            'maxLots'           => (float)$sub->max_lots,
            'copySLTP'          => (bool)$sub->copy_sltp,
            'reverse'           => (bool)$sub->reverse_trading,
            'copyPendingOrders' => (bool)$sub->copy_pending,
            'equityStopPercent' => (float)$sub->equity_stop_pct,
            'alertEmail'        => $sub->alert_email ?: null,
            'adminFeePercent'   => (int)round((float)$sub->perf_fee_pct),
        ],
    ];

    // If already has an API sub ID (was paused), resume instead of re-creating
    if ($sub->api_subscription_id && $sub->status === 'paused') {
        $r = apiPost("/api/MultiBrokerCopy/subscriptions/{$sub->api_subscription_id}/resume");
        if (!($r['success'] ?? false)) return [false, $r['message'] ?? 'API resume failed'];
        $apiId = $sub->api_subscription_id;
    } else {
        $r = apiPost('/api/MultiBrokerCopy/setup', $payload);
        if (!($r['success'] ?? false)) return [false, $r['message'] ?? 'API setup failed'];
        $apiId = (int)($r['subscriptionId'] ?? 0);
    }

    dbAffect(
        "UPDATE ct_user_subscriptions SET
            status='active', api_subscription_id=?, activated_at=NOW(),
            approved_by=?, admin_notes=CONCAT(IFNULL(admin_notes,''),?),
            updated_at=NOW()
         WHERE id=?",
        [$apiId, $adminId ?: null, ' | Activated by ' . $adminName, $subId]
    );
    ct_log($subId, 'activate', (string)$sub->status, 'active', $adminName);
    notify('client', (int)$sub->client_id, 'Copy Trading Activated',
        "Your copy trading subscription for {$sub->master_name} is now active. Trades will be copied automatically.",
        USER_BASE.'/copy_trading');
    return [true, ''];
}

function ct_pauseSubscription(int $subId, string $by = 'admin'): array {
    $sub = ct_getSubscription($subId);
    if (!$sub) return [false, 'Not found'];
    if ($sub->status !== 'active') return [false, 'Not active'];

    if ($sub->api_subscription_id) {
        $r = apiPost("/api/MultiBrokerCopy/subscriptions/{$sub->api_subscription_id}/pause");
        if (!($r['success'] ?? false)) return [false, $r['message'] ?? 'API pause failed'];
    }
    dbAffect("UPDATE ct_user_subscriptions SET status='paused',paused_at=NOW(),updated_at=NOW() WHERE id=?", [$subId]);
    ct_log($subId, 'pause', 'active', 'paused', $by);
    notify('client', (int)$sub->client_id, 'Copy Trading Paused',
        "Your copy trading for {$sub->master_name} has been paused.", USER_BASE.'/copy_trading');
    return [true, ''];
}

function ct_resumeSubscription(int $subId, string $by = 'admin'): array {
    $sub = ct_getSubscription($subId);
    if (!$sub) return [false, 'Not found'];
    if ($sub->status !== 'paused') return [false, 'Not paused'];

    if ($sub->api_subscription_id) {
        $r = apiPost("/api/MultiBrokerCopy/subscriptions/{$sub->api_subscription_id}/resume");
        if (!($r['success'] ?? false)) return [false, $r['message'] ?? 'API resume failed'];
    }
    dbAffect("UPDATE ct_user_subscriptions SET status='active',paused_at=NULL,updated_at=NOW() WHERE id=?", [$subId]);
    ct_log($subId, 'resume', 'paused', 'active', $by);
    notify('client', (int)$sub->client_id, 'Copy Trading Resumed',
        "Your copy trading for {$sub->master_name} has been resumed.", USER_BASE.'/copy_trading');
    return [true, ''];
}

function ct_cancelSubscription(int $subId, string $reason = '', string $by = 'admin'): array {
    $sub = ct_getSubscription($subId);
    if (!$sub) return [false, 'Not found'];
    if ($sub->status === 'cancelled') return [false, 'Already cancelled'];

    if ($sub->api_subscription_id) {
        apiDelete("/api/MultiBrokerCopy/subscriptions/{$sub->api_subscription_id}");
    }
    dbAffect(
        "UPDATE ct_user_subscriptions SET status='cancelled',status_reason=?,cancelled_at=NOW(),updated_at=NOW() WHERE id=?",
        [$reason, $subId]
    );
    ct_log($subId, 'cancel', (string)$sub->status, 'cancelled', $by, $reason);
    if ($sub->client_id) notify('client', (int)$sub->client_id, 'Copy Trading Cancelled',
        "Your copy trading for {$sub->master_name} has been cancelled.".($reason ? " Reason: $reason" : ''),
        USER_BASE.'/copy_trading');
    return [true, ''];
}

function ct_rejectSubscription(int $subId, string $reason, int $adminId = 0, string $adminName = 'admin'): array {
    $sub = ct_getSubscription($subId);
    if (!$sub) return [false, 'Not found'];
    if ($sub->status !== 'pending') return [false, 'Can only reject pending subscriptions'];

    dbAffect(
        "UPDATE ct_user_subscriptions SET status='rejected',status_reason=?,approved_by=?,updated_at=NOW() WHERE id=?",
        [$reason, $adminId ?: null, $subId]
    );
    ct_log($subId, 'reject', 'pending', 'rejected', $adminName, $reason);
    notify('client', (int)$sub->client_id, 'Copy Trading Request Rejected',
        "Your copy trading request for {$sub->master_name} was not approved.".($reason ? " Reason: $reason" : ''),
        USER_BASE.'/copy_trading');
    return [true, ''];
}

function ct_log(int $subId, string $action, string $old, string $new, string $by, string $notes = ''): void {
    dbExec("INSERT INTO ct_subscription_logs (subscription_id,action,old_status,new_status,performed_by,notes) VALUES (?,?,?,?,?,?)",
        [$subId, $action, $old, $new, $by, $notes]);
}

function ct_getSubLogs(int $subId): array {
    return dbRows("SELECT * FROM ct_subscription_logs WHERE subscription_id=? ORDER BY created_at DESC", [$subId]);
}

// ══ Stats helpers ════════════════════════════════════════════════════════════

function ct_subscriptionCounts(): array {
    $rows = dbRows("SELECT status, COUNT(*) AS cnt FROM ct_user_subscriptions GROUP BY status");
    $out = ['pending'=>0,'active'=>0,'paused'=>0,'cancelled'=>0,'rejected'=>0,'total'=>0];
    foreach ($rows as $r) { $out[$r->status] = (int)$r->cnt; $out['total'] += (int)$r->cnt; }
    return $out;
}

function ct_masterLiveStats(int $mt5Login): array {
    // Pull live performance from .NET API
    try {
        $perf = apiGet("/api/copytrading/performance/{$mt5Login}");
        return [
            'trades'   => (int)($perf['totalTrades'] ?? 0),
            'win_rate' => round((float)($perf['winRate'] ?? 0), 1),
            'pnl'      => (float)($perf['totalProfit'] ?? 0),
            'open'     => (int)($perf['openPositions'] ?? 0),
        ];
    } catch (\Throwable $e) { return ['trades'=>0,'win_rate'=>0,'pnl'=>0,'open'=>0]; }
}

// ── Risk colour helper ────────────────────────────────────────────────────────
function ct_riskBadge(string $risk): string {
    $map = ['low'=>'badge-green','medium'=>'badge-orange','high'=>'badge-red'];
    $cls = $map[$risk] ?? 'badge-secondary';
    return '<span class="badge '.$cls.'">'.ucfirst($risk).' Risk</span>';
}
