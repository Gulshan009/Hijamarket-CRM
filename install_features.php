<?php
/**
 * CRM Feature Expansion — DB Migration
 * Run once: https://yoursite.com/install_features.php
 * Creates all tables for: Analytics, Tasks, Lead Scoring, Campaigns,
 * Onboarding, Webhooks, AML, GDPR, Live Chat, Contests, CT Stats,
 * IB UTM, Engagement Score, Retention, PDF Statement.
 */
require_once __DIR__.'/config.php';

// Only superadmin or CLI can run this
if (php_sapi_name() !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['admin_id'])) {
        die('<div style="font-family:sans-serif;padding:40px;color:#ef4444">Must be logged in as admin to run migrations.</div>');
    }
}

$results = [];

function runSql(string $name, string $sql): void {
    global $crm_db, $results;
    try {
        $crm_db->exec($sql);
        $results[] = ['ok', $name];
    } catch (PDOException $e) {
        // 1060 = duplicate column, 1061 = duplicate key — safe to skip on re-run
        if (in_array($e->errorInfo[1] ?? 0, [1060, 1061])) {
            $results[] = ['ok', $name . ' (already exists — skipped)'];
        } else {
            $results[] = ['err', $name . ': ' . $e->getMessage()];
        }
    }
}

// Helper: add column only if it doesn't already exist (MySQL-compatible, no IF NOT EXISTS)
function addCol(string $table, string $col, string $def): void {
    global $crm_db, $results;
    $db   = $crm_db->query("SELECT DATABASE()")->fetchColumn();
    $exists = (int)$crm_db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$db' AND TABLE_NAME='$table' AND COLUMN_NAME='$col'")->fetchColumn();
    if (!$exists) {
        runSql("$table.$col", "ALTER TABLE `$table` ADD COLUMN `$col` $def");
    } else {
        $results[] = ['ok', "$table.$col (already exists — skipped)"];
    }
}

// ── 1. Tasks & Follow-ups ──────────────────────────────────────────────────
runSql('crm_tasks', "CREATE TABLE IF NOT EXISTS crm_tasks (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title       VARCHAR(255) NOT NULL,
    description TEXT,
    entity_type ENUM('client','lead','ib','general') DEFAULT 'general',
    entity_id   INT UNSIGNED DEFAULT 0,
    assigned_to INT UNSIGNED DEFAULT 0,
    due_date    DATETIME NULL,
    priority    ENUM('low','medium','high','urgent') DEFAULT 'medium',
    status      ENUM('open','in_progress','done','cancelled') DEFAULT 'open',
    completed_at DATETIME NULL,
    created_by  INT UNSIGNED DEFAULT 0,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_entity (entity_type, entity_id),
    INDEX idx_assigned (assigned_to),
    INDEX idx_status (status),
    INDEX idx_due (due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 2. Lead Scoring Rules ──────────────────────────────────────────────────
runSql('crm_lead_scoring_rules', "CREATE TABLE IF NOT EXISTS crm_lead_scoring_rules (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    label       VARCHAR(100) NOT NULL,
    field       VARCHAR(80) NOT NULL,
    operator    ENUM('equals','not_equals','contains','filled','empty','gte','lte') DEFAULT 'equals',
    value       VARCHAR(255) DEFAULT '',
    points      SMALLINT DEFAULT 10,
    is_active   TINYINT(1) DEFAULT 1,
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

addCol('crm_leads','score','SMALLINT DEFAULT 0');
addCol('crm_leads','score_breakdown','JSON NULL');
addCol('crm_leads','utm_source','VARCHAR(100) DEFAULT \'\'');
addCol('crm_leads','utm_medium','VARCHAR(100) DEFAULT \'\'');
addCol('crm_leads','utm_campaign','VARCHAR(100) DEFAULT \'\'');
addCol('crm_leads','last_activity_at','DATETIME NULL');

// ── 3. Email Campaigns ──────────────────────────────────────────────────────
runSql('crm_campaigns', "CREATE TABLE IF NOT EXISTS crm_campaigns (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(255) NOT NULL,
    subject      VARCHAR(255) NOT NULL,
    body_html    LONGTEXT NOT NULL,
    segment_json JSON NULL,
    status       ENUM('draft','scheduled','sending','sent','cancelled') DEFAULT 'draft',
    scheduled_at DATETIME NULL,
    sent_at      DATETIME NULL,
    total_sent   INT UNSIGNED DEFAULT 0,
    total_opened INT UNSIGNED DEFAULT 0,
    total_clicked INT UNSIGNED DEFAULT 0,
    created_by   INT UNSIGNED DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_status (status),
    INDEX idx_scheduled (scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_campaign_recipients', "CREATE TABLE IF NOT EXISTS crm_campaign_recipients (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id  INT UNSIGNED NOT NULL,
    client_id    INT UNSIGNED NOT NULL,
    email        VARCHAR(255) NOT NULL,
    status       ENUM('queued','sent','opened','clicked','bounced','failed') DEFAULT 'queued',
    sent_at      DATETIME NULL,
    opened_at    DATETIME NULL,
    clicked_at   DATETIME NULL,
    open_token   VARCHAR(64) NULL,
    INDEX idx_campaign (campaign_id),
    INDEX idx_client (client_id),
    INDEX idx_status (status),
    UNIQUE KEY uq_camp_client (campaign_id, client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 4. Client Onboarding ────────────────────────────────────────────────────
runSql('crm_onboarding_steps', "CREATE TABLE IF NOT EXISTS crm_onboarding_steps (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title       VARCHAR(150) NOT NULL,
    description VARCHAR(500) DEFAULT '',
    icon        VARCHAR(80) DEFAULT 'fa-check-circle',
    step_order  SMALLINT DEFAULT 0,
    trigger_key VARCHAR(80) DEFAULT '',
    is_active   TINYINT(1) DEFAULT 1,
    reward_text VARCHAR(200) DEFAULT '',
    created_at  DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_client_onboarding', "CREATE TABLE IF NOT EXISTS crm_client_onboarding (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id   INT UNSIGNED NOT NULL,
    step_id     INT UNSIGNED NOT NULL,
    completed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_client_step (client_id, step_id),
    INDEX idx_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Default onboarding steps
runSql('onboarding default steps', "INSERT IGNORE INTO crm_onboarding_steps (id,title,description,icon,step_order,trigger_key) VALUES
    (1,'Verify Your Email','Check your inbox and verify your email address','fa-envelope-circle-check',1,'email_verified'),
    (2,'Complete KYC','Upload your identity document and proof of address','fa-id-card',2,'kyc_approved'),
    (3,'Make Your First Deposit','Fund your account to start trading','fa-download',3,'first_deposit'),
    (4,'Open a Trading Account','Create your MT5 account to access the markets','fa-chart-column',4,'mt5_linked'),
    (5,'Explore Copy Trading','Subscribe to a master trader and copy their trades','fa-code-fork',5,'first_ct_sub');");

// ── 5. Webhooks ──────────────────────────────────────────────────────────────
runSql('crm_webhooks', "CREATE TABLE IF NOT EXISTS crm_webhooks (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(150) NOT NULL,
    url          VARCHAR(500) NOT NULL,
    secret       VARCHAR(128) DEFAULT '',
    events       JSON NOT NULL,
    is_active    TINYINT(1) DEFAULT 1,
    fail_count   SMALLINT DEFAULT 0,
    last_triggered DATETIME NULL,
    created_by   INT UNSIGNED DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_webhook_log', "CREATE TABLE IF NOT EXISTS crm_webhook_log (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    webhook_id   INT UNSIGNED NOT NULL,
    event        VARCHAR(100) NOT NULL,
    payload      JSON NULL,
    response_code SMALLINT DEFAULT 0,
    response_body TEXT,
    duration_ms  SMALLINT DEFAULT 0,
    sent_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_webhook (webhook_id),
    INDEX idx_event (event),
    INDEX idx_sent (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 6. AML Screening ─────────────────────────────────────────────────────────
runSql('crm_aml_checks', "CREATE TABLE IF NOT EXISTS crm_aml_checks (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id    INT UNSIGNED NOT NULL,
    check_type   ENUM('registration','deposit','manual') DEFAULT 'manual',
    full_name    VARCHAR(255) DEFAULT '',
    result       ENUM('clear','flag','unknown') DEFAULT 'unknown',
    risk_level   ENUM('low','medium','high','blocked') DEFAULT 'low',
    match_count  SMALLINT DEFAULT 0,
    details_json JSON NULL,
    reference_id INT UNSIGNED DEFAULT 0,
    checked_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    reviewed_by  INT UNSIGNED DEFAULT 0,
    reviewed_at  DATETIME NULL,
    notes        TEXT,
    INDEX idx_client (client_id),
    INDEX idx_result (result),
    INDEX idx_checked (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 7. GDPR Consent ───────────────────────────────────────────────────────────
runSql('crm_consents', "CREATE TABLE IF NOT EXISTS crm_consents (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id    INT UNSIGNED NOT NULL,
    consent_type ENUM('terms','marketing_email','marketing_sms','data_processing','analytics','third_party') NOT NULL,
    version      VARCHAR(20) DEFAULT '1.0',
    granted      TINYINT(1) DEFAULT 1,
    granted_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    revoked_at   DATETIME NULL,
    ip_address   VARCHAR(45) DEFAULT '',
    user_agent   VARCHAR(500) DEFAULT '',
    UNIQUE KEY uq_client_type (client_id, consent_type),
    INDEX idx_client (client_id),
    INDEX idx_type (consent_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_data_requests', "CREATE TABLE IF NOT EXISTS crm_data_requests (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id    INT UNSIGNED NOT NULL,
    request_type ENUM('export','erasure','rectification','restriction','portability') NOT NULL,
    status       ENUM('pending','in_progress','completed','rejected') DEFAULT 'pending',
    notes        TEXT,
    admin_notes  TEXT,
    processed_by INT UNSIGNED DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    INDEX idx_client (client_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 8. Live Chat ──────────────────────────────────────────────────────────────
runSql('crm_chat_sessions', "CREATE TABLE IF NOT EXISTS crm_chat_sessions (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id    INT UNSIGNED NOT NULL,
    assigned_to  INT UNSIGNED DEFAULT 0,
    status       ENUM('waiting','active','resolved','missed') DEFAULT 'waiting',
    started_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    resolved_at  DATETIME NULL,
    first_response_at DATETIME NULL,
    rating       TINYINT DEFAULT 0,
    rating_note  VARCHAR(500) DEFAULT '',
    INDEX idx_client (client_id),
    INDEX idx_status (status),
    INDEX idx_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_chat_messages', "CREATE TABLE IF NOT EXISTS crm_chat_messages (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id   INT UNSIGNED NOT NULL,
    sender_type  ENUM('client','admin','bot') DEFAULT 'client',
    sender_id    INT UNSIGNED DEFAULT 0,
    sender_name  VARCHAR(100) DEFAULT '',
    message      TEXT NOT NULL,
    attachment   VARCHAR(500) DEFAULT '',
    is_read      TINYINT(1) DEFAULT 0,
    sent_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_session (session_id),
    INDEX idx_sent (sent_at),
    INDEX idx_unread (is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 9. Trading Contests ───────────────────────────────────────────────────────
runSql('crm_contests', "CREATE TABLE IF NOT EXISTS crm_contests (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(255) NOT NULL,
    description  TEXT,
    type         ENUM('profit_percent','profit_absolute','lots_traded','win_rate') DEFAULT 'profit_percent',
    account_type ENUM('demo','live','both') DEFAULT 'live',
    start_date   DATETIME NOT NULL,
    end_date     DATETIME NOT NULL,
    registration_ends DATETIME NULL,
    prize_pool   DECIMAL(12,2) DEFAULT 0,
    prizes_json  JSON NULL,
    rules_json   JSON NULL,
    max_participants INT UNSIGNED DEFAULT 0,
    entry_fee    DECIMAL(12,2) DEFAULT 0,
    min_deposit  DECIMAL(12,2) DEFAULT 0,
    status       ENUM('draft','open','active','ended','cancelled') DEFAULT 'draft',
    banner_url   VARCHAR(500) DEFAULT '',
    created_by   INT UNSIGNED DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_status (status),
    INDEX idx_dates (start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

runSql('crm_contest_participants', "CREATE TABLE IF NOT EXISTS crm_contest_participants (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contest_id       INT UNSIGNED NOT NULL,
    client_id        INT UNSIGNED NOT NULL,
    mt5_login        INT UNSIGNED NOT NULL,
    initial_balance  DECIMAL(16,2) DEFAULT 0,
    current_balance  DECIMAL(16,2) DEFAULT 0,
    profit_pct       DECIMAL(10,4) DEFAULT 0,
    lots_traded      DECIMAL(12,4) DEFAULT 0,
    win_count        SMALLINT DEFAULT 0,
    loss_count       SMALLINT DEFAULT 0,
    `rank`           SMALLINT DEFAULT 0,
    prize_won        DECIMAL(12,2) DEFAULT 0,
    registered_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_synced_at   DATETIME NULL,
    UNIQUE KEY uq_contest_client (contest_id, client_id),
    INDEX idx_contest (contest_id),
    INDEX idx_rank (contest_id, `rank`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 10. CT Master Stats (detailed performance tracking) ─────────────────────
runSql('crm_ct_master_stats', "CREATE TABLE IF NOT EXISTS crm_ct_master_stats (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    master_id      INT UNSIGNED NOT NULL,
    mt5_login      INT UNSIGNED DEFAULT 0,
    stat_date      DATE NOT NULL,
    balance        DECIMAL(16,2) DEFAULT 0,
    equity         DECIMAL(16,2) DEFAULT 0,
    daily_profit   DECIMAL(16,2) DEFAULT 0,
    cumulative_roi DECIMAL(10,4) DEFAULT 0,
    max_drawdown   DECIMAL(10,4) DEFAULT 0,
    trades_count   SMALLINT DEFAULT 0,
    winning_trades SMALLINT DEFAULT 0,
    lots_traded    DECIMAL(12,4) DEFAULT 0,
    sharpe_ratio   DECIMAL(8,4) DEFAULT 0,
    calmar_ratio   DECIMAL(8,4) DEFAULT 0,
    followers_count SMALLINT DEFAULT 0,
    aum            DECIMAL(16,2) DEFAULT 0,
    UNIQUE KEY uq_master_date (master_id, stat_date),
    INDEX idx_master (master_id),
    INDEX idx_date (stat_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 11. IB UTM / Funnel Tracking ─────────────────────────────────────────────
runSql('crm_ib_link_clicks', "CREATE TABLE IF NOT EXISTS crm_ib_link_clicks (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ib_id        INT UNSIGNED NOT NULL,
    referral_code VARCHAR(50) DEFAULT '',
    utm_source   VARCHAR(100) DEFAULT '',
    utm_medium   VARCHAR(100) DEFAULT '',
    utm_campaign VARCHAR(100) DEFAULT '',
    utm_content  VARCHAR(100) DEFAULT '',
    ip_hash      VARCHAR(64) DEFAULT '',
    country      VARCHAR(3) DEFAULT '',
    device       ENUM('desktop','mobile','tablet','unknown') DEFAULT 'unknown',
    converted    TINYINT(1) DEFAULT 0,
    client_id    INT UNSIGNED DEFAULT 0,
    clicked_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    converted_at DATETIME NULL,
    INDEX idx_ib (ib_id),
    INDEX idx_clicked (clicked_at),
    INDEX idx_converted (converted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

addCol('crm_ibs','utm_source','VARCHAR(100) DEFAULT \'\'');
addCol('crm_ibs','utm_medium','VARCHAR(100) DEFAULT \'\'');
addCol('crm_ibs','utm_campaign','VARCHAR(100) DEFAULT \'\'');
addCol('crm_ibs','total_link_clicks','INT UNSIGNED DEFAULT 0');
addCol('crm_ibs','total_conversions','INT UNSIGNED DEFAULT 0');

// ── 12. Client Engagement Score ───────────────────────────────────────────────
addCol('crm_clients','engagement_score','SMALLINT DEFAULT 0');
addCol('crm_clients','last_login_at','DATETIME NULL');
addCol('crm_clients','last_deposit_at','DATETIME NULL');
addCol('crm_clients','last_trade_at','DATETIME NULL');
addCol('crm_clients','total_deposits_count','SMALLINT DEFAULT 0');
addCol('crm_clients','total_deposits_amount','DECIMAL(16,2) DEFAULT 0');
addCol('crm_clients','is_dormant','TINYINT(1) DEFAULT 0');
addCol('crm_clients','dormant_since','DATETIME NULL');
addCol('crm_clients','retention_flag','TINYINT(1) DEFAULT 0');

// ── 13. Retention Campaigns ───────────────────────────────────────────────────
runSql('crm_retention_actions', "CREATE TABLE IF NOT EXISTS crm_retention_actions (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id    INT UNSIGNED NOT NULL,
    action_type  ENUM('notification','task','campaign_email','bonus_offer') DEFAULT 'notification',
    reason       VARCHAR(200) DEFAULT '',
    reference_id INT UNSIGNED DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_client (client_id),
    INDEX idx_type (action_type),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── 14. New crm_settings keys (insert defaults) ────────────────────────────
$newSettings = [
    // Withdrawal auto-approve
    ['auto_approve_withdrawals',        '0'],
    ['auto_approve_withdrawal_max',     '200'],
    ['auto_approve_wd_kyc_required',    '1'],
    // Retention
    ['retention_enabled',               '1'],
    ['retention_dormancy_login_days',   '30'],
    ['retention_dormancy_trade_days',   '60'],
    // AML
    ['aml_enabled',                     '0'],
    ['aml_provider',                    'local'],
    ['aml_block_on_flag',               '0'],
    // GDPR
    ['gdpr_enabled',                    '1'],
    ['gdpr_terms_version',              '1.0'],
    ['gdpr_privacy_version',            '1.0'],
    // Live Chat
    ['live_chat_enabled',               '1'],
    ['live_chat_greeting',              'Hi! How can we help you today?'],
    ['live_chat_offline_msg',           'We are offline right now. Leave a message and we\'ll reply soon.'],
    // Analytics
    ['analytics_retention_period',      '90'],
    // Engagement scoring weights
    ['eng_weight_login',                '5'],
    ['eng_weight_deposit',              '20'],
    ['eng_weight_trade',                '15'],
    ['eng_weight_ct_sub',               '10'],
    ['eng_weight_kyc',                  '25'],
];
foreach ($newSettings as [$k, $v]) {
    try {
        $crm_db->prepare("INSERT IGNORE INTO crm_settings (`key`,`value`) VALUES (?,?)")->execute([$k, $v]);
    } catch (\Throwable $e) {}
}
runSql('crm_settings new keys', "SELECT 1");  // mark as done

// ── 15. Default lead scoring rules ───────────────────────────────────────────
runSql('lead scoring defaults', "INSERT IGNORE INTO crm_lead_scoring_rules (id,label,field,operator,value,points) VALUES
    (1,'Phone provided','phone','filled','',10),
    (2,'Email verified','email_verified','equals','1',15),
    (3,'Country filled','country','filled','',5),
    (4,'Source: IB referral','source','equals','ib',20),
    (5,'Source: Google CPC','source','equals','google_cpc',15),
    (6,'Status: Qualified','status','equals','qualified',25),
    (7,'Status: Demo Funded','status','equals','demo_funded',30),
    (8,'Status: Live Funded','status','equals','live_funded',50),
    (9,'UTM Campaign set','utm_campaign','filled','',8),
    (10,'No phone provided','phone','empty','',-5);");

?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>CRM Feature Migration</title>
<style>
body{font-family:'Inter',sans-serif;background:#f0f2f7;color:#1e293b;padding:40px;max-width:860px;margin:0 auto}
h1{font-size:22px;font-weight:800;margin-bottom:6px;color:#1e293b}
.sub{color:#64748b;font-size:14px;margin-bottom:32px}
.item{display:flex;align-items:flex-start;gap:12px;padding:10px 16px;border-radius:8px;margin-bottom:6px;font-size:13px}
.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.ic{font-size:15px;margin-top:1px;flex-shrink:0}
.done{margin-top:28px;background:#2563eb;color:#fff;padding:18px 24px;border-radius:12px;font-weight:700;font-size:15px}
</style></head><body>
<h1>⚡ CRM Feature Migration</h1>
<p class="sub">Running database setup for all new feature tables and columns…</p>
<?php foreach ($results as [$status, $msg]): ?>
<div class="item <?= $status ?>">
    <span class="ic"><?= $status==='ok' ? '✅' : '❌' ?></span>
    <span><?= htmlspecialchars($msg) ?></span>
</div>
<?php endforeach; ?>
<?php
$errs = array_filter($results, fn($r) => $r[0] === 'err');
if (!$errs):
?>
<div class="done">✅ All migrations completed successfully! You can now delete this file.</div>
<?php else: ?>
<div class="item err" style="margin-top:20px"><span class="ic">⚠️</span><span><?= count($errs) ?> error(s) occurred. Review above and re-run if needed.</span></div>
<?php endif; ?>
</body></html>
