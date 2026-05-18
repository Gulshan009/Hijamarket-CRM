<?php
/**
 * Campaign Email Sender Cron
 * Run every 5 minutes: php /path/to/crm/cron/send_campaigns.php
 * Processes scheduled/sending campaigns in batches.
 */
define('RUNNING_CRON', true);
require_once __DIR__.'/../config.php';

$log = fn(string $msg) => error_log('[CRM Cron/Campaigns] '.date('Y-m-d H:i:s').' '.$msg);

// ── Find campaigns ready to send ─────────────────────────────────────────
$campaigns = dbRows("SELECT * FROM crm_campaigns WHERE status IN ('scheduled','sending')
    AND (scheduled_at IS NULL OR scheduled_at <= NOW())
    ORDER BY scheduled_at ASC LIMIT 5");

foreach ($campaigns as $c) {
    $log("Processing campaign #{$c->id}: {$c->name}");
    dbAffect("UPDATE crm_campaigns SET status='sending' WHERE id=?", [$c->id]);

    // ── Build recipient list (if not already queued) ─────────────────────
    $existing = (int)dbVal("SELECT COUNT(*) FROM crm_campaign_recipients WHERE campaign_id=?", [$c->id]);
    if (!$existing) {
        $seg = $c->segment_json ? json_decode($c->segment_json, true) : [];
        $w = ["c.status='active'"]; $p = [];
        if (!empty($seg['country']))     { $w[] = "c.country=?"; $p[] = $seg['country']; }
        if (!empty($seg['kyc_status']))  { $w[] = "c.kyc_status=?"; $p[] = $seg['kyc_status']; }
        if (!empty($seg['status']))      { $w[] = "c.status=?"; $p[] = $seg['status']; }
        if (!empty($seg['min_deposit'])) {
            $w[] = "(SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=c.id AND status='approved') >= ?";
            $p[] = $seg['min_deposit'];
        }
        if (!empty($seg['max_deposit'])) {
            $w[] = "(SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=c.id AND status='approved') <= ?";
            $p[] = $seg['max_deposit'];
        }
        $sql = "SELECT id, email FROM crm_clients c WHERE ".implode(' AND ', $w);
        $recipients = dbRows($sql, $p);
        foreach ($recipients as $r) {
            try {
                dbExec("INSERT IGNORE INTO crm_campaign_recipients (campaign_id,client_id,email,open_token)
                    VALUES (?,?,?,?)",
                    [$c->id, $r->id, $r->email, bin2hex(random_bytes(16))]);
            } catch (\Throwable $e) {}
        }
        $log("Queued ".count($recipients)." recipients for campaign #{$c->id}");
    }

    // ── Send batch of 50 emails ──────────────────────────────────────────
    $pending = dbRows("SELECT r.*, cl.first_name, cl.last_name FROM crm_campaign_recipients r
        JOIN crm_clients cl ON cl.id=r.client_id
        WHERE r.campaign_id=? AND r.status='queued' LIMIT 50", [$c->id]);

    $brand = setting('brand_name', CRM_BRAND);
    $sent = 0; $failed = 0;

    foreach ($pending as $recip) {
        $body = $c->body_html;
        $subj = $c->subject;
        foreach ([
            '{{first_name}}'  => $recip->first_name,
            '{{last_name}}'   => $recip->last_name,
            '{{email}}'       => $recip->email,
            '{{brand_name}}'  => $brand,
            '{{unsubscribe_link}}' => defined('USER_URL') ? USER_URL.'/profile#notifications' : '#',
        ] as $ph => $val) {
            $body = str_replace($ph, $val, $body);
            $subj = str_replace($ph, $val, $subj);
        }

        $ok = sendEmail($recip->email, $subj, $body, $recip->first_name, (int)$recip->client_id);
        $status = $ok ? 'sent' : 'failed';
        dbAffect("UPDATE crm_campaign_recipients SET status=?,sent_at=NOW() WHERE id=?",
            [$status, $recip->id]);
        $ok ? $sent++ : $failed++;
    }

    dbAffect("UPDATE crm_campaigns SET total_sent=total_sent+? WHERE id=?", [$sent, $c->id]);
    $log("Campaign #{$c->id}: sent=$sent, failed=$failed");

    // ── Check if all sent ────────────────────────────────────────────────
    $remaining = (int)dbVal("SELECT COUNT(*) FROM crm_campaign_recipients WHERE campaign_id=? AND status='queued'", [$c->id]);
    if ($remaining === 0) {
        dbAffect("UPDATE crm_campaigns SET status='sent', sent_at=NOW() WHERE id=?", [$c->id]);
        $log("Campaign #{$c->id} completed.");
    }
}

echo "Done.\n";
