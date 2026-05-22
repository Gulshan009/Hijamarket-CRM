<?php
/**
 * Cron: Send Scheduled Reports via Email
 * Run hourly: php admin/cron_send_reports.php
 * Checks crm_scheduled_reports for due reports and emails them.
 */
if (php_sapi_name() !== 'cli' && !isset($_GET['cron_key'])) {
    http_response_code(403); exit('Forbidden');
}
if (isset($_GET['cron_key']) && $_GET['cron_key'] !== (getenv('CRON_KEY') ?: 'changeme')) {
    http_response_code(403); exit('Bad key');
}

require_once __DIR__.'/../config.php';

$now   = new DateTimeImmutable('now');
$hour  = (int)$now->format('G');
$dow   = (int)$now->format('w'); // 0=Sun
$dom   = (int)$now->format('j');

$reports = dbRows("SELECT * FROM crm_scheduled_reports WHERE is_active=1");
$sent = 0; $skipped = 0;

foreach($reports as $report) {
    $emails = json_decode($report->recipient_emails, true) ?? [];
    if (!$emails) { $skipped++; continue; }

    // Check if it's due
    if ((int)$report->send_hour !== $hour) { $skipped++; continue; }

    $due = false;
    switch($report->schedule) {
        case 'daily':   $due = true; break;
        case 'weekly':  $due = ($dow === 1); break; // Monday
        case 'monthly': $due = ($dom === 1); break; // 1st of month
    }
    if (!$due) { $skipped++; continue; }

    // Check if already sent today
    $lastRun = $report->last_run_at ? new DateTimeImmutable($report->last_run_at) : null;
    if ($lastRun && $lastRun->format('Y-m-d') === $now->format('Y-m-d')) { $skipped++; continue; }

    // Build date range
    [$startDate, $endDate] = match($report->date_range) {
        'day'      => [$now->modify('-1 day')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
        'week'     => [$now->modify('-7 days')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
        'month'    => [$now->modify('-30 days')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
        'curweek'  => [$now->modify('monday this week')->format('Y-m-d'), $now->format('Y-m-d')],
        'curmonth' => [$now->format('Y-m-01'), $now->format('Y-m-d')],
        'overall'  => ['2000-01-01', $now->format('Y-m-d')],
        default    => [$now->modify('-1 day')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
    };

    // Generate report data
    $csvContent = generateReportCSV($report->report_type, $startDate, $endDate);

    // Email it
    $subject = "[{$report->name}] Report for {$startDate}" . ($startDate !== $endDate ? " to {$endDate}" : '');
    $brand   = defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM';
    $body    = "<p>Dear Admin,</p><p>Please find your scheduled <strong>{$report->name}</strong> report attached.</p>"
             . "<table style='border-collapse:collapse;margin:16px 0'>"
             . "<tr><td style='padding:4px 12px 4px 0;color:#666'>Report Type:</td><td><strong>{$report->report_type}</strong></td></tr>"
             . "<tr><td style='padding:4px 12px 4px 0;color:#666'>Period:</td><td><strong>{$startDate} to {$endDate}</strong></td></tr>"
             . "<tr><td style='padding:4px 12px 4px 0;color:#666'>Schedule:</td><td><strong>{$report->schedule}</strong></td></tr>"
             . "</table>"
             . "<p>This report was generated automatically by {$brand} CRM.</p>";

    $allSent = true;
    foreach($emails as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
        $ok = sendEmailWithAttachment($email, $subject, emailTemplate($report->name, $body, $brand), $csvContent, "{$report->report_type}_{$startDate}.csv");
        if (!$ok) $allSent = false;
    }

    if ($allSent) {
        dbAffect("UPDATE crm_scheduled_reports SET last_run_at=NOW() WHERE id=?", [$report->id]);
        $sent++;
        echo "[OK] Sent: {$report->name} to ".implode(', ',$emails)."\n";
    } else {
        echo "[FAIL] Could not send: {$report->name}\n";
    }
}
echo "Done. Sent: $sent, Skipped: $skipped\n";

// ── Report generators ─────────────────────────────────────────────────────────
function generateReportCSV(string $type, string $from, string $to): string {
    $fDt = $from.' 00:00:00';
    $tDt = $to.' 23:59:59';
    $out = fopen('php://temp', 'r+');

    switch($type) {
        case 'client_finance':
            fputcsv($out, ['Client ID','Name','Email','Deposits','Withdrawals','Net','KYC','Status']);
            $rows = dbRows("SELECT c.id,c.first_name,c.last_name,c.email,c.kyc_status,c.status,
                COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved' AND d.created_at BETWEEN ? AND ?),0) AS dep,
                COALESCE((SELECT SUM(w.amount) FROM crm_withdrawals w WHERE w.client_id=c.id AND w.status='approved' AND w.created_at BETWEEN ? AND ?),0) AS wd
                FROM crm_clients c WHERE c.status='active' ORDER BY dep DESC LIMIT 2000", [$fDt,$tDt,$fDt,$tDt]);
            foreach($rows as $r) fputcsv($out, [$r->id,"$r->first_name $r->last_name",$r->email,$r->dep,$r->wd,round($r->dep-$r->wd,2),$r->kyc_status,$r->status]);
            break;

        case 'transaction':
            fputcsv($out, ['Date','Type','Client','Amount','Status','Method']);
            $deps = dbRows("SELECT 'deposit' AS t, d.created_at, d.amount, d.status, d.payment_method, c.first_name, c.last_name FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE d.created_at BETWEEN ? AND ? ORDER BY d.created_at DESC LIMIT 1000", [$fDt,$tDt]);
            $wds  = dbRows("SELECT 'withdrawal' AS t, w.created_at, w.amount, w.status, w.payment_method, c.first_name, c.last_name FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE w.created_at BETWEEN ? AND ? ORDER BY w.created_at DESC LIMIT 1000", [$fDt,$tDt]);
            foreach(array_merge((array)$deps,(array)$wds) as $r) fputcsv($out, [date('Y-m-d H:i',strtotime($r->created_at)),$r->t,"$r->first_name $r->last_name",$r->amount,$r->status,$r->payment_method]);
            break;

        case 'ib_balances':
            fputcsv($out, ['IB ID','Name','Email','Total Earned','Pending Commission','Paid','Lots']);
            $ibs = dbRows("SELECT i.id,i.name,i.email,
                COALESCE((SELECT SUM(ic.amount) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.created_at BETWEEN ? AND ?),0) AS earned,
                COALESCE((SELECT SUM(ic.amount) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.status='pending' AND ic.created_at BETWEEN ? AND ?),0) AS pend,
                COALESCE((SELECT SUM(ic.amount) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.status='paid' AND ic.created_at BETWEEN ? AND ?),0) AS paid,
                COALESCE((SELECT SUM(ic.lots) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade' AND ic.created_at BETWEEN ? AND ?),0) AS lots
                FROM crm_ibs i WHERE i.status='active' ORDER BY earned DESC LIMIT 1000",
                [$fDt,$tDt,$fDt,$tDt,$fDt,$tDt,$fDt,$tDt]);
            foreach($ibs as $r) fputcsv($out, [$r->id,$r->name,$r->email,$r->earned,$r->pend,$r->paid,$r->lots]);
            break;

        default:
            fputcsv($out, ['Report Type','Period','Note']);
            fputcsv($out, [$type,"$from to $to",'Data for this report type requires custom query']);
    }

    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);
    return $csv;
}

// ── Email with CSV attachment ─────────────────────────────────────────────────
function sendEmailWithAttachment(string $to, string $subject, string $htmlBody, string $attachment, string $filename): bool {
    // Use PHPMailer if available, otherwise fall back to mail() with MIME
    if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        return sendEmail($to, $subject, $htmlBody); // Extend sendEmail to support attachments in future
    }

    // Fallback: inline CSV in body
    $brand = defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM';
    $body  = $htmlBody . "<hr><pre style='font-size:11px;font-family:monospace'>" . htmlspecialchars(substr($attachment,0,10000)) . (strlen($attachment)>10000?'…[truncated]':'') . "</pre>";
    return sendEmail($to, $subject, $body);
}
