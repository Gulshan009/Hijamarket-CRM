<?php
/**
 * Cron — KYC Reminder Emails
 * Sends reminders to clients who have not completed KYC.
 * Can be triggered via cron (CLI) or manually from admin UI.
 *
 * Schedule: daily at 10:00
 * CLI: php admin/cron_kyc_reminders.php
 * Manual: POST to this file with action=run from admin/kyc_reminders.php
 */
$isCli = php_sapi_name() === 'cli';
if (!$isCli) {
    require_once __DIR__.'/../config.php';
    require_once __DIR__.'/_auth.php';
    require_admin();
}

if (!$isCli) require_once __DIR__.'/../config.php';

// ── Config ────────────────────────────────────────────────────────────────────
define('KYC_REM_MIN_DAYS',  3);  // Only remind clients registered at least 3 days ago
define('KYC_REM_INTERVAL', 7);  // Re-remind every 7 days max
define('KYC_REM_MAX',       4);  // Stop after 4 reminders

// ── Ensure tracking table exists ─────────────────────────────────────────────
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_kyc_reminders (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_id   INT UNSIGNED NOT NULL,
        sent_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        email       VARCHAR(255) NOT NULL DEFAULT '',
        reminder_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
        INDEX idx_client(client_id),
        INDEX idx_sent(sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

// ── Find eligible clients ─────────────────────────────────────────────────────
$brand   = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: (defined('CRM_BRAND') ? CRM_BRAND : 'Platform');
$kycUrl  = (defined('USER_URL') ? USER_URL : '') . '/client/documents.php';
$helpUrl = (defined('USER_URL') ? USER_URL : '') . '/client/help.php?cat=KYC+Verification';

$eligible = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.created_at,
            COALESCE(r.reminder_count, 0) AS reminder_count,
            r.last_reminded
     FROM crm_clients c
     LEFT JOIN (
         SELECT client_id,
                COUNT(*) AS reminder_count,
                MAX(sent_at) AS last_reminded
         FROM crm_kyc_reminders
         GROUP BY client_id
     ) r ON r.client_id = c.id
     WHERE c.kyc_status IN ('none','pending')
       AND c.status = 'active'
       AND c.email != ''
       AND c.created_at <= DATE_SUB(NOW(), INTERVAL ".KYC_REM_MIN_DAYS." DAY)
       AND (r.last_reminded IS NULL OR r.last_reminded <= DATE_SUB(NOW(), INTERVAL ".KYC_REM_INTERVAL." DAY))
       AND COALESCE(r.reminder_count, 0) < ".KYC_REM_MAX."
     ORDER BY c.created_at ASC
     LIMIT 200"
);

$sent = $failed = 0;
$log  = [];

foreach ($eligible as $c) {
    $remNo    = (int)$c->reminder_count + 1;
    $daysSince = max(0, (int)floor((time() - strtotime($c->created_at)) / 86400));

    // Personalise message based on reminder number
    $subject = match($remNo) {
        1 => "Action Required: Complete Your KYC Verification — {$brand}",
        2 => "Reminder: Your account verification is still pending — {$brand}",
        3 => "Final Reminder: Verify your account to unlock all features — {$brand}",
        default => "Account Verification Required — {$brand}",
    };

    $urgency = match($remNo) {
        1 => 'To get full access to our trading platform, please complete your identity verification.',
        2 => 'You still have a pending verification step. This only takes a few minutes.',
        3 => 'This is your final reminder. Unverified accounts may have limited access.',
        default => 'Please verify your account at your earliest convenience.',
    };

    $body = "
        <p>Hi <strong>{$c->first_name}</strong>,</p>
        <p>{$urgency}</p>
        <p>Your account has been registered for <strong>{$daysSince} days</strong> but your identity verification (KYC) is not yet complete.</p>
        <p>Completing KYC allows you to:</p>
        <ul>
            <li>Make deposits and withdrawals</li>
            <li>Access full platform features</li>
            <li>Comply with regulatory requirements</li>
        </ul>
        <p style='text-align:center;margin:24px 0'>
            <a href='{$kycUrl}' style='background:#6c8cff;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:700;font-size:15px;display:inline-block'>
                Complete Verification Now →
            </a>
        </p>
        <p>The process takes less than 5 minutes. You'll need:</p>
        <ul>
            <li>A government-issued photo ID (passport or national ID)</li>
            <li>Proof of address (utility bill or bank statement, dated within 3 months)</li>
        </ul>
        <p>Need help? <a href='{$helpUrl}'>View our KYC guide</a> or contact support.</p>
    ";

    $html = emailTemplate($subject, $body, $brand);
    $ok   = sendEmail($c->email, $subject, $html, $c->first_name.' '.$c->last_name);

    if ($ok) {
        dbExec("INSERT INTO crm_kyc_reminders (client_id, email, reminder_no) VALUES (?,?,?)",
            [$c->id, $c->email, $remNo]);
        $sent++;
        $log[] = ['id'=>$c->id,'name'=>$c->first_name.' '.$c->last_name,'email'=>$c->email,'no'=>$remNo,'ok'=>true];
    } else {
        $failed++;
        $log[] = ['id'=>$c->id,'name'=>$c->first_name.' '.$c->last_name,'email'=>$c->email,'no'=>$remNo,'ok'=>false];
    }
}

// Log summary to audit
if ($sent + $failed > 0) {
    try {
        dbExec("INSERT INTO crm_audit_log (admin_id, action, entity, description, created_at) VALUES (0,'kyc_reminder_cron','system','Sent $sent KYC reminders ($failed failed) at ".date('Y-m-d H:i:s')."',NOW())");
    } catch(\Throwable $e){}
}

if ($isCli) {
    echo "[KYC Reminders] Sent: $sent | Failed: $failed | Total candidates: ".count($eligible)."\n";
    foreach ($log as $l) {
        echo "  [{$l['no']}] {$l['name']} <{$l['email']}> ".($l['ok']?'✓':'✗')."\n";
    }
} else {
    // Return result for admin UI
    header('Content-Type: application/json');
    echo json_encode(['ok'=>true,'sent'=>$sent,'failed'=>$failed,'total'=>count($eligible),'log'=>$log]);
}
