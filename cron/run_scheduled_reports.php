<?php
/**
 * Scheduled Reports Cron Runner
 * Run via: php C:\crm\cron\run_scheduled_reports.php
 * Windows Task Scheduler: run hourly
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

chdir(dirname(__DIR__));
require_once 'config.php';

$hour = (int)date('G');
$dow  = (int)date('N'); // 1=Monday
$dom  = (int)date('j');

$reports = dbRows("SELECT * FROM crm_scheduled_reports WHERE is_active=1");
$ran = 0;

foreach ($reports as $r) {
    // Check if this report should run now
    $shouldRun = false;
    if ($r->send_hour != $hour) continue;
    if ($r->schedule === 'daily') $shouldRun = true;
    elseif ($r->schedule === 'weekly' && $dow === 1) $shouldRun = true; // Mondays
    elseif ($r->schedule === 'monthly' && $dom === 1) $shouldRun = true; // 1st of month

    if (!$shouldRun) continue;

    // Generate report data
    $data = generateReportData($r->report_type, $r->date_range);
    if (empty($data)) {
        echo "Report #{$r->id} ({$r->name}): no data, skipping\n";
        continue;
    }

    // Format output
    $output = '';
    $mimeType = 'text/csv';
    $ext = 'csv';
    if ($r->format === 'csv' || $r->format === 'xlsx') {
        $output = generateCsv($data);
        $ext = 'csv';
    } elseif ($r->format === 'html') {
        $output = generateHtmlReport($r->name, $data);
        $mimeType = 'text/html';
        $ext = 'html';
    }

    $recipients = json_decode($r->recipient_emails ?? '[]', true) ?: [];
    $brand = setting('brand_name', CRM_BRAND);
    $subject = "[{$brand}] Scheduled Report: {$r->name} — ".date('Y-m-d');

    foreach ($recipients as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
        $body = "<h2>{$r->name}</h2><p>Please find attached the scheduled report for ".date('Y-m-d').".</p>"
              . "<p>Report type: ".ucwords(str_replace('_',' ',$r->report_type))."</p>"
              . ($r->format === 'html' ? $output : '<pre style="font-size:12px">'.htmlspecialchars(mb_substr($output,0,5000)).'</pre>');
        sendEmail($email, $subject, $body);
        echo "Sent report '{$r->name}' to $email\n";
    }

    dbAffect("UPDATE crm_scheduled_reports SET last_run_at=NOW() WHERE id=?", [$r->id]);
    $ran++;
}

echo "Done. $ran report(s) dispatched.\n";

// ── Helpers ──────────────────────────────────────────────────────────────
function getDateRange(string $range): array {
    switch ($range) {
        case 'day':     return [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))];
        case 'week':    return [date('Y-m-d', strtotime('last Monday', strtotime('-1 week'))), date('Y-m-d', strtotime('last Sunday'))];
        case 'month':   return [date('Y-m-01', strtotime('-1 month')), date('Y-m-t', strtotime('-1 month'))];
        case 'curweek': return [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')];
        case 'curmonth':return [date('Y-m-01'), date('Y-m-d', strtotime('-1 day'))];
        case 'overall': return ['2000-01-01', date('Y-m-d', strtotime('-1 day'))];
        default:        return [date('Y-m-01'), date('Y-m-d')];
    }
}

function generateReportData(string $type, string $dateRange): array {
    [$from, $to] = getDateRange($dateRange);
    switch ($type) {
        case 'client_finance':
            return dbRows("SELECT c.id,CONCAT(c.first_name,' ',c.last_name) AS client,c.email,
                           COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount END),0) AS deposits,
                           COALESCE(SUM(CASE WHEN w.status='approved' THEN w.amount END),0) AS withdrawals
                           FROM crm_clients c
                           LEFT JOIN crm_deposits d ON d.client_id=c.id AND DATE(d.created_at) BETWEEN ? AND ?
                           LEFT JOIN crm_withdrawals w ON w.client_id=c.id AND DATE(w.created_at) BETWEEN ? AND ?
                           GROUP BY c.id HAVING deposits>0 OR withdrawals>0 ORDER BY deposits DESC LIMIT 1000",[$from,$to,$from,$to]);
        case 'transaction':
            return dbRows("SELECT 'deposit' AS type,d.id,c.email,d.amount,d.currency,d.method,d.status,d.created_at
                           FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE DATE(d.created_at) BETWEEN ? AND ?
                           UNION ALL
                           SELECT 'withdrawal',w.id,c.email,w.amount,w.currency,w.method,w.status,w.created_at
                           FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE DATE(w.created_at) BETWEEN ? AND ?
                           ORDER BY created_at DESC LIMIT 2000",[$from,$to,$from,$to]);
        case 'balances':
            return dbRows("SELECT c.id,CONCAT(c.first_name,' ',c.last_name) AS client,c.email,c.country,
                           COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount END),0) AS total_deposited,
                           COALESCE(SUM(CASE WHEN w.status='approved' THEN w.amount END),0) AS total_withdrawn
                           FROM crm_clients c
                           LEFT JOIN crm_deposits d ON d.client_id=c.id
                           LEFT JOIN crm_withdrawals w ON w.client_id=c.id
                           GROUP BY c.id ORDER BY total_deposited DESC LIMIT 1000",[]);
        case 'ib_balances':
            return dbRows("SELECT ib.id,ib.name,ib.email,ib.total_commission,ib.withdrawn_commission,
                           (ib.total_commission - ib.withdrawn_commission) AS balance
                           FROM crm_ibs ib ORDER BY balance DESC LIMIT 500",[]);
        default:
            return dbRows("SELECT c.id,CONCAT(c.first_name,' ',c.last_name) AS client,c.email,c.country,c.status,c.created_at
                           FROM crm_clients c ORDER BY c.created_at DESC LIMIT 1000",[]);
    }
}

function generateCsv(array $data): string {
    if (empty($data)) return '';
    $lines = [implode(',', array_keys((array)$data[0]))];
    foreach ($data as $row) {
        $lines[] = implode(',', array_map(fn($v)=>'"'.str_replace('"','""',(string)$v).'"', (array)$row));
    }
    return implode("\n", $lines);
}

function generateHtmlReport(string $title, array $data): string {
    if (empty($data)) return '<p>No data.</p>';
    $cols = array_keys((array)$data[0]);
    $rows = array_map(fn($r)=>'<tr>'.implode('',array_map(fn($v)=>'<td style="padding:6px;border:1px solid #ddd">'.htmlspecialchars((string)$v,ENT_QUOTES).'</td>',(array)$r)).'</tr>',$data);
    return "<table style='border-collapse:collapse;font-size:12px;width:100%'>"
         . "<thead><tr>".implode('',array_map(fn($c)=>'<th style="padding:8px;background:#4f46e5;color:#fff;text-align:left">'.htmlspecialchars($c,ENT_QUOTES).'</th>',$cols))."</tr></thead>"
         . "<tbody>".implode('',$rows)."</tbody></table>";
}
