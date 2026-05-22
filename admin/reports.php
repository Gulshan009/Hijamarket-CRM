<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode() && (isset($_GET['download_xlsx']) || isset($_GET['download_pdf']) || isset($_GET['download_csv']))) {
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Data exports are disabled in demo mode.']); exit;
}

// --- XLSX Export (generated server-side from CRM database) ---
if (isset($_GET['download_xlsx'])) {
    // Auth via require_admin() is sufficient for GET downloads.
    $from   = preg_replace('/[^0-9\-]/', '', $_GET['from'] ?? date('Y-m-01'));
    $to     = preg_replace('/[^0-9\-]/', '', $_GET['to']   ?? date('Y-m-d'));
    $sheets = trim($_GET['sheets'] ?? 'copy,balance');
    $allowedSheets = ['perf','instant','profit','admin','copy','balance','leads','tickets','leverage','tasks','campaigns','aml','contests'];
    $sheetArr = array_filter(array_map('trim', explode(',', $sheets)), fn($s) => in_array($s, $allowedSheets));
    if (empty($sheetArr)) $sheetArr = ['copy','balance'];

    $sheetsData = [];
    foreach ($sheetArr as $sheet) {
        switch ($sheet) {
            case 'copy':
                try {
                    $rows = dbRows(
                        "SELECT me.created_at AS date, ma.mt5_login AS master_login,
                         CONCAT(c.first_name,' ',c.last_name) AS master_name,
                         me.follower_mt5_login, me.symbol, me.lots,
                         me.follower_profit, me.fee_pct, me.fee_amount, me.status
                         FROM crm_master_earnings me
                         JOIN crm_master_accounts ma ON ma.id=me.master_id
                         JOIN crm_clients c ON c.id=ma.client_id
                         WHERE DATE(me.created_at) BETWEEN ? AND ?
                         ORDER BY me.created_at DESC LIMIT 10000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'Copy Trades',
                    'headers' => ['Date','Master Login','Master Name','Follower Login','Symbol','Lots','Follower Profit','Fee %','Fee Amount','Status'],
                    'rows'    => $rows,
                    'keys'    => ['date','master_login','master_name','follower_mt5_login','symbol','lots','follower_profit','fee_pct','fee_amount','status'],
                ];
                break;
            case 'balance':
                $deps = dbRows(
                    "SELECT d.created_at AS date,'Deposit' AS type,c.first_name,c.last_name,c.email,COALESCE(d.mt5_login,c.mt5_login) AS mt5_login,d.amount,d.method,d.status
                     FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id
                     WHERE DATE(d.created_at) BETWEEN ? AND ? ORDER BY d.created_at DESC LIMIT 10000",
                    [$from,$to]);
                $wits = dbRows(
                    "SELECT w.created_at AS date,'Withdrawal' AS type,c.first_name,c.last_name,c.email,COALESCE(w.mt5_login,c.mt5_login) AS mt5_login,w.amount,w.method,w.status
                     FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id
                     WHERE DATE(w.created_at) BETWEEN ? AND ? ORDER BY w.created_at DESC LIMIT 10000",
                    [$from,$to]);
                $merged = array_merge(
                    array_map(fn($r)=>(array)$r, $deps),
                    array_map(fn($r)=>(array)$r, $wits)
                );
                usort($merged, fn($a,$b) => strcmp($b['date'], $a['date']));
                $sheetsData[] = [
                    'title'   => 'Balance Ops',
                    'headers' => ['Date','Type','First Name','Last Name','Email','MT5 Login','Amount','Method','Status'],
                    'rows'    => $merged,
                    'keys'    => ['date','type','first_name','last_name','email','mt5_login','amount','method','status'],
                ];
                break;
            case 'perf':
                try {
                    $rows = dbRows(
                        "SELECT mw.created_at AS date,c.first_name,c.last_name,c.email,ma.mt5_login,
                         mw.amount,mw.method,mw.status,mw.admin_notes
                         FROM crm_master_withdrawals mw
                         JOIN crm_master_accounts ma ON ma.id=mw.master_id
                         JOIN crm_clients c ON c.id=ma.client_id
                         WHERE DATE(mw.created_at) BETWEEN ? AND ?
                         ORDER BY mw.created_at DESC LIMIT 5000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'Performance Payouts',
                    'headers' => ['Date','First Name','Last Name','Email','MT5 Login','Amount','Method','Status','Notes'],
                    'rows'    => $rows,
                    'keys'    => ['date','first_name','last_name','email','mt5_login','amount','method','status','admin_notes'],
                ];
                break;
            case 'admin':
                try {
                    $rows = dbRows(
                        "SELECT ic.created_at AS date,i.name AS ib_name,i.email AS ib_email,
                         CONCAT(c.first_name,' ',c.last_name) AS client_name,
                         ic.amount,ic.level,ic.mt5_group,ic.symbol,ic.lots
                         FROM crm_ib_commissions ic
                         JOIN crm_ibs i ON i.id=ic.ib_id
                         JOIN crm_clients c ON c.id=ic.client_id
                         WHERE DATE(ic.created_at) BETWEEN ? AND ?
                         ORDER BY ic.created_at DESC LIMIT 10000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'IB Commissions',
                    'headers' => ['Date','IB Name','IB Email','Client','Amount','Level','MT5 Group','Symbol','Lots'],
                    'rows'    => $rows,
                    'keys'    => ['date','ib_name','ib_email','client_name','amount','level','mt5_group','symbol','lots'],
                ];
                break;
            case 'leads':
                $rows = dbRows(
                    "SELECT l.id,l.first_name,l.last_name,l.email,l.phone,l.country,l.source,l.status,
                     COALESCE(a.name,'—') AS assigned_to,l.last_contact,l.created_at,l.notes
                     FROM crm_leads l LEFT JOIN crm_admins a ON a.id=l.assigned_to
                     WHERE DATE(l.created_at) BETWEEN ? AND ? ORDER BY l.created_at DESC LIMIT 10000",
                    [$from,$to]);
                $sheetsData[] = [
                    'title'   => 'Leads',
                    'headers' => ['ID','First Name','Last Name','Email','Phone','Country','Source','Status','Assigned To','Last Contact','Created','Notes'],
                    'rows'    => $rows,
                    'keys'    => ['id','first_name','last_name','email','phone','country','source','status','assigned_to','last_contact','created_at','notes'],
                ];
                break;
            case 'tickets':
                $rows = dbRows(
                    "SELECT t.id,t.user_type,t.subject,t.department,t.priority,t.status,
                     CASE WHEN t.user_type='client' THEN CONCAT(c.first_name,' ',c.last_name) ELSE i.name END AS user_name,
                     CASE WHEN t.user_type='client' THEN c.email ELSE i.email END AS user_email,
                     t.created_at,t.updated_at
                     FROM crm_tickets t
                     LEFT JOIN crm_clients c ON c.id=t.user_id AND t.user_type='client'
                     LEFT JOIN crm_ibs i ON i.id=t.user_id AND t.user_type='ib'
                     WHERE DATE(t.created_at) BETWEEN ? AND ? ORDER BY t.created_at DESC LIMIT 10000",
                    [$from,$to]);
                $sheetsData[] = [
                    'title'   => 'Support Tickets',
                    'headers' => ['ID','User Type','Subject','Department','Priority','Status','User Name','Email','Created','Updated'],
                    'rows'    => $rows,
                    'keys'    => ['id','user_type','subject','department','priority','status','user_name','user_email','created_at','updated_at'],
                ];
                break;
            case 'leverage':
                $rows = dbRows(
                    "SELECT lr.id,CONCAT(c.first_name,' ',c.last_name) AS client_name,c.email,lr.mt5_login,
                     lr.current_leverage,lr.requested_leverage,lr.status,lr.reason,lr.admin_note,lr.created_at,lr.processed_at
                     FROM crm_leverage_requests lr JOIN crm_clients c ON c.id=lr.client_id
                     WHERE DATE(lr.created_at) BETWEEN ? AND ? ORDER BY lr.created_at DESC LIMIT 10000",
                    [$from,$to]);
                $sheetsData[] = [
                    'title'   => 'Leverage Requests',
                    'headers' => ['ID','Client Name','Email','MT5 Login','Current Leverage','Requested Leverage','Status','Reason','Admin Note','Created','Processed'],
                    'rows'    => $rows,
                    'keys'    => ['id','client_name','email','mt5_login','current_leverage','requested_leverage','status','reason','admin_note','created_at','processed_at'],
                ];
                break;
            case 'tasks':
                try {
                    $rows = dbRows(
                        "SELECT t.id,t.title,t.description,t.priority,t.status,
                         CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) AS related_client,
                         COALESCE(a.name,'—') AS assigned_to,t.due_date,t.created_at,t.completed_at
                         FROM crm_tasks t
                         LEFT JOIN crm_clients c ON c.id=t.related_client_id
                         LEFT JOIN crm_admins a ON a.id=t.assigned_to
                         WHERE DATE(t.created_at) BETWEEN ? AND ? ORDER BY t.created_at DESC LIMIT 10000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'Tasks',
                    'headers' => ['ID','Title','Description','Priority','Status','Related Client','Assigned To','Due Date','Created','Completed'],
                    'rows'    => $rows,
                    'keys'    => ['id','title','description','priority','status','related_client','assigned_to','due_date','created_at','completed_at'],
                ];
                break;
            case 'campaigns':
                try {
                    $rows = dbRows(
                        "SELECT c.id,c.name,c.subject,c.status,c.total_sent,c.total_opened,c.total_clicked,
                         COALESCE(a.name,'—') AS created_by,c.scheduled_at,c.sent_at,c.created_at
                         FROM crm_campaigns c
                         LEFT JOIN crm_admins a ON a.id=c.created_by
                         WHERE DATE(c.created_at) BETWEEN ? AND ? ORDER BY c.created_at DESC LIMIT 5000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'Email Campaigns',
                    'headers' => ['ID','Name','Subject','Status','Sent','Opened','Clicked','Created By','Scheduled','Sent At','Created'],
                    'rows'    => $rows,
                    'keys'    => ['id','name','subject','status','total_sent','total_opened','total_clicked','created_by','scheduled_at','sent_at','created_at'],
                ];
                break;
            case 'aml':
                try {
                    $rows = dbRows(
                        "SELECT a.id,CONCAT(c.first_name,' ',c.last_name) AS client_name,c.email,
                         a.check_type,a.result,a.risk_level,a.details,a.reviewed_by,a.created_at
                         FROM crm_aml_checks a
                         JOIN crm_clients c ON c.id=a.client_id
                         WHERE DATE(a.created_at) BETWEEN ? AND ? ORDER BY a.created_at DESC LIMIT 10000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'AML Checks',
                    'headers' => ['ID','Client Name','Email','Check Type','Result','Risk Level','Details','Reviewed By','Created'],
                    'rows'    => $rows,
                    'keys'    => ['id','client_name','email','check_type','result','risk_level','details','reviewed_by','created_at'],
                ];
                break;
            case 'contests':
                try {
                    $rows = dbRows(
                        "SELECT co.name AS contest,co.type,co.status,
                         CONCAT(c.first_name,' ',c.last_name) AS trader,c.email,
                         p.mt5_login,p.initial_balance,p.current_balance,p.profit_pct,p.rank,p.prize_won
                         FROM crm_contest_participants p
                         JOIN crm_contests co ON co.id=p.contest_id
                         JOIN crm_clients c ON c.id=p.client_id
                         ORDER BY co.id DESC, p.rank ASC LIMIT 10000",
                        []);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => 'Contest Results',
                    'headers' => ['Contest','Type','Status','Trader','Email','MT5 Login','Start Balance','Current Balance','Profit %','Rank','Prize Won'],
                    'rows'    => $rows,
                    'keys'    => ['contest','type','status','trader','email','mt5_login','initial_balance','current_balance','profit_pct','rank','prize_won'],
                ];
                break;
            case 'instant':
            case 'profit':
                try {
                    $rows = dbRows(
                        "SELECT d.created_at AS date,d.master_login,d.follower_mt5_login,
                         CONCAT(COALESCE(c.first_name,c2.first_name,''),' ',COALESCE(c.last_name,c2.last_name,'')) AS follower_name,
                         d.amount,d.date_from AS period_from,d.notes,d.status
                         FROM crm_slave_deductions d
                         LEFT JOIN crm_clients c ON c.mt5_login=d.follower_mt5_login
                         LEFT JOIN crm_client_accounts ca ON ca.mt5_login=d.follower_mt5_login
                         LEFT JOIN crm_clients c2 ON c2.id=ca.client_id AND c.id IS NULL
                         WHERE DATE(d.created_at) BETWEEN ? AND ?
                         ORDER BY d.created_at DESC LIMIT 5000",
                        [$from,$to]);
                } catch (\Throwable $e) { $rows = []; }
                $sheetsData[] = [
                    'title'   => $sheet === 'instant' ? 'Instant Fees' : 'Profit Deductions',
                    'headers' => ['Date','Master Login','Follower Login','Follower Name','Amount','Period From','Notes','Status'],
                    'rows'    => $rows,
                    'keys'    => ['date','master_login','follower_mt5_login','follower_name','amount','period_from','notes','status'],
                ];
                break;
        }
    }

    // Build XLSX using ZipArchive
    function _xlsColLetter(int $n): string {
        $s = '';
        for (; $n >= 0; $n = intdiv($n, 26) - 1) $s = chr(65 + $n % 26) . $s;
        return $s;
    }
    function buildXlsxFromSheets(array $sheetsData, string $from, string $to): string {
        $tmp = tempnam(sys_get_temp_dir(), 'crm_');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $n = count($sheetsData);

        // [Content_Types].xml
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i=1;$i<=$n;$i++) $ct.="<Override PartName=\"/xl/worksheets/sheet{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $zip->addFromString('[Content_Types].xml', $ct.'</Types>');

        // _rels/.rels
        $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');

        // xl/styles.xml
        $zip->addFromString('xl/styles.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2B4C8C"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>');

        // xl/workbook.xml + xl/_rels/workbook.xml.rels
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $wr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId0" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        for ($i=0;$i<$n;$i++) {
            $rId='rId'.($i+1);
            $nm=htmlspecialchars($sheetsData[$i]['title'],ENT_XML1,'UTF-8');
            $wb.="<Sheet name=\"{$nm}\" sheetId=\"".($i+1)."\" r:id=\"{$rId}\"/>";
            $wr.="<Relationship Id=\"{$rId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet".($i+1).".xml\"/>";
        }
        $zip->addFromString('xl/workbook.xml', $wb.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $wr.'</Relationships>');

        // Worksheets
        for ($si=0;$si<$n;$si++) {
            $sd = $sheetsData[$si];
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            // Header row (style 1)
            $xml .= '<row r="1">';
            foreach ($sd['headers'] as $ci=>$h) {
                $col=_xlsColLetter($ci);
                $xml.="<c r=\"{$col}1\" t=\"inlineStr\" s=\"1\"><is><t>".htmlspecialchars((string)$h,ENT_XML1,'UTF-8')."</t></is></c>";
            }
            $xml .= '</row>';
            // Data rows
            $rowNum=2;
            foreach ($sd['rows'] as $row) {
                $rowArr = is_array($row) ? $row : (array)$row;
                $xml.="<row r=\"{$rowNum}\">";
                foreach ($sd['keys'] as $ci=>$key) {
                    $col=_xlsColLetter($ci);
                    $val=(string)($rowArr[$key]??'');
                    if (is_numeric($val) && $val!=='') {
                        $xml.="<c r=\"{$col}{$rowNum}\"><v>".htmlspecialchars($val,ENT_XML1,'UTF-8')."</v></c>";
                    } else {
                        $xml.="<c r=\"{$col}{$rowNum}\" t=\"inlineStr\"><is><t>".htmlspecialchars($val,ENT_XML1,'UTF-8')."</t></is></c>";
                    }
                }
                $xml.='</row>';
                $rowNum++;
            }
            $zip->addFromString("xl/worksheets/sheet".($si+1).".xml", $xml.'</sheetData></worksheet>');
        }
        $zip->close();
        $out = file_get_contents($tmp);
        unlink($tmp);
        return $out;
    }

    $xlsx = buildXlsxFromSheets($sheetsData, $from, $to);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="crm_report_'.$from.'_to_'.$to.'.xlsx"');
    header('Content-Length: ' . strlen($xlsx));
    header('Cache-Control: max-age=0');
    echo $xlsx;
    exit;
}

$_rdc  = isDemoMode() ? ' AND is_demo=1' : '';
$_rdcd = isDemoMode() ? " AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)" : '';
$_rdib = isDemoMode() ? ' AND is_demo=1' : '';

// --- Summary stats ---
$totalDep = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved'$_rdcd");
$totalWit = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'$_rdcd");
$totalIbWit = isDemoMode() ? 0 : (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_withdrawals WHERE status='approved'");
$netInvestment = $totalDep - $totalWit - $totalIbWit;
$totalClients = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE 1=1$_rdc");
$totalIBs     = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE status='active'$_rdib");
$monthDep     = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND MONTH(processed_at)=MONTH(NOW()) AND YEAR(processed_at)=YEAR(NOW())$_rdcd");
$monthWit     = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND MONTH(processed_at)=MONTH(NOW()) AND YEAR(processed_at)=YEAR(NOW())$_rdcd");

// --- Monthly data (last 12 months) ---
$monthLabels=$depArr=$witArr=$regArr=[];
for ($i=11;$i>=0;$i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $monthLabels[] = date('M y', strtotime("-$i months"));
    $depArr[] = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE_FORMAT(processed_at,'%Y-%m')=?$_rdcd",[$m]);
    $witArr[] = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE_FORMAT(processed_at,'%Y-%m')=?$_rdcd",[$m]);
    $regArr[] = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE DATE_FORMAT(created_at,'%Y-%m')=?$_rdc",[$m]);
}

// --- Top clients ---
$topClients = dbRows("SELECT c.id,c.first_name,c.last_name,c.email,c.country,IFNULL(SUM(d.amount),0) AS total_dep FROM crm_clients c LEFT JOIN crm_deposits d ON d.client_id=c.id AND d.status='approved' WHERE 1=1$_rdc GROUP BY c.id ORDER BY total_dep DESC LIMIT 10");

// --- IB performance ---
$topIBs = dbRows("SELECT i.id,i.name,i.email,i.referral_code,i.total_commission,
    (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS clients
    FROM crm_ibs i WHERE i.status='active'$_rdib ORDER BY i.total_commission DESC LIMIT 10");

// --- KYC stats ---
$kycNone     = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='none'$_rdc");
$kycPending  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='pending'$_rdc");
$kycApproved = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='approved'$_rdc");
$kycRejected = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='rejected'$_rdc");

// --- Country distribution ---
$countries = dbRows("SELECT country, COUNT(*) AS cnt FROM crm_clients WHERE country!=''$_rdc GROUP BY country ORDER BY cnt DESC LIMIT 8");

// --- Deposit methods breakdown ---
$methods = dbRows("SELECT method, COUNT(*) AS cnt, SUM(amount) AS total FROM crm_deposits WHERE status='approved' AND method!=''$_rdcd GROUP BY method ORDER BY total DESC LIMIT 6");

// --- Lead Pipeline ---
$leadsByStatus = isDemoMode() ? [] : dbRows("SELECT status, COUNT(*) AS cnt FROM crm_leads GROUP BY status ORDER BY FIELD(status,'new','contacted','qualified','converted','lost')");
$leadsBySource  = dbRows("SELECT source, COUNT(*) AS cnt FROM crm_leads GROUP BY source ORDER BY cnt DESC");
$totalLeads     = (int)dbVal("SELECT COUNT(*) FROM crm_leads");
$convertedLeads = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status='converted'");

// --- Support Tickets ---
$ticketsByStatus = dbRows("SELECT status, COUNT(*) AS cnt FROM crm_tickets GROUP BY status");
$ticketsByDept   = dbRows("SELECT department, COUNT(*) AS cnt FROM crm_tickets GROUP BY department ORDER BY cnt DESC");
$openTickets     = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status IN ('open','in_progress')");
$resolvedToday   = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status IN ('resolved','closed') AND DATE(updated_at)=CURDATE()");
$totalTickets    = (int)dbVal("SELECT COUNT(*) FROM crm_tickets");

// --- Pending Withdrawal Aging ---
$pendingWds = dbRows("SELECT w.id,CONCAT(c.first_name,' ',c.last_name) AS name,c.email,w.amount,w.method,w.created_at,
    TIMESTAMPDIFF(HOUR,w.created_at,NOW()) AS age_hours
    FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id
    WHERE w.status='pending' ORDER BY w.created_at ASC LIMIT 100");
$wdAgingBuckets = ['Under 24h'=>0,'1–3 Days'=>0,'3–7 Days'=>0,'Over 7 Days'=>0];
foreach ($pendingWds as $w) {
    $h = (int)$w->age_hours;
    if ($h < 24)  $wdAgingBuckets['Under 24h']++;
    elseif ($h < 72)  $wdAgingBuckets['1–3 Days']++;
    elseif ($h < 168) $wdAgingBuckets['3–7 Days']++;
    else $wdAgingBuckets['Over 7 Days']++;
}

// --- Bonuses Summary ---
$bonusByType      = dbRows("SELECT bonus_type, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM crm_bonuses GROUP BY bonus_type, status ORDER BY bonus_type, status");
$totalBonusActive = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_bonuses WHERE status='active'");
$totalBonusCount  = (int)dbVal("SELECT COUNT(*) FROM crm_bonuses");

// --- Leverage Requests ---
$levReqCounts    = dbRows("SELECT status, COUNT(*) AS cnt FROM crm_leverage_requests GROUP BY status");
$popularLeverage = dbRows("SELECT requested_leverage, COUNT(*) AS cnt FROM crm_leverage_requests GROUP BY requested_leverage ORDER BY cnt DESC LIMIT 8");
$pendingLev      = (int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE status='pending'");

// --- Trading Accounts ---
$acctByGroup    = dbRows("SELECT COALESCE(NULLIF(mt5_group,''),'(no group)') AS grp, COUNT(*) AS cnt FROM crm_client_accounts GROUP BY grp ORDER BY cnt DESC LIMIT 10");
$acctByStatus   = dbRows("SELECT status, COUNT(*) AS cnt FROM crm_client_accounts GROUP BY status");
$totalAccounts  = (int)dbVal("SELECT COUNT(*) FROM crm_client_accounts");
$multiAcctCount = (int)dbVal("SELECT COUNT(*) FROM (SELECT client_id FROM crm_client_accounts GROUP BY client_id HAVING COUNT(*)>1) _t");

// --- Login Activity (last 30 days) — table may not exist on all installs ---
$loginByCountry = []; $loginOk30 = 0; $loginFail30 = 0;
try {
    $loginByCountry = dbRows("SELECT country, COUNT(*) AS cnt FROM login_history WHERE country!='' AND country IS NOT NULL AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY country ORDER BY cnt DESC LIMIT 8");
    $loginOk30      = (int)dbVal("SELECT COUNT(*) FROM login_history WHERE status=1 AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)");
    $loginFail30    = (int)dbVal("SELECT COUNT(*) FROM login_history WHERE status=0 AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY)");
} catch (\Throwable $e) { /* login_history table not available */ }
$totalLogins30 = $loginOk30 + $loginFail30;

// --- New Feature Stats (graceful degradation) ---
$tasksPending = $tasksOverdue = $tasksCompletedToday = 0;
try {
    $tasksPending       = (int)dbVal("SELECT COUNT(*) FROM crm_tasks WHERE status NOT IN ('completed','cancelled')");
    $tasksOverdue       = (int)dbVal("SELECT COUNT(*) FROM crm_tasks WHERE status NOT IN ('completed','cancelled') AND due_date < NOW()");
    $tasksCompletedToday= (int)dbVal("SELECT COUNT(*) FROM crm_tasks WHERE status='completed' AND DATE(completed_at)=CURDATE()");
} catch (\Throwable $_e) {}

$campaignsSent = $campaignsTotalSent = $campaignsAvgOpenRate = 0;
try {
    $campaignsSent      = (int)dbVal("SELECT COUNT(*) FROM crm_campaigns WHERE status='sent'");
    $campaignsTotalSent = (int)dbVal("SELECT COALESCE(SUM(total_sent),0) FROM crm_campaigns WHERE status='sent'");
    $totalOpened        = (int)dbVal("SELECT COALESCE(SUM(total_opened),0) FROM crm_campaigns WHERE status='sent'");
    $campaignsAvgOpenRate = $campaignsTotalSent > 0 ? round($totalOpened / $campaignsTotalSent * 100, 1) : 0;
} catch (\Throwable $_e) {}

$amlPending = $amlFlagged = $amlCleared = 0;
try {
    $amlPending = (int)dbVal("SELECT COUNT(*) FROM crm_aml_checks WHERE result='pending'");
    $amlFlagged = (int)dbVal("SELECT COUNT(*) FROM crm_aml_checks WHERE result='flagged'");
    $amlCleared = (int)dbVal("SELECT COUNT(*) FROM crm_aml_checks WHERE result='cleared'");
} catch (\Throwable $_e) {}

$dormant30 = $dormant60 = 0;
try {
    $dormant30 = (int)dbVal("SELECT COUNT(DISTINCT c.id) FROM crm_clients c WHERE c.status='active' AND NOT EXISTS (SELECT 1 FROM login_history lh WHERE lh.user_id=c.id AND lh.user_type='client' AND lh.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))");
    $dormant60 = (int)dbVal("SELECT COUNT(DISTINCT c.id) FROM crm_clients c WHERE c.status='active' AND NOT EXISTS (SELECT 1 FROM login_history lh WHERE lh.user_id=c.id AND lh.user_type='client' AND lh.created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY))");
} catch (\Throwable $_e) {}

$contestsActive = 0;
try { $contestsActive = (int)dbVal("SELECT COUNT(*) FROM crm_contests WHERE status IN ('open','active')"); } catch (\Throwable $_e) {}

$pageTitle='Reports & Analytics'; $pageSection='reports';
ob_start(); ?>

<style>
/* Reports — desktop */
.rpt-grid-2-1{display:grid;grid-template-columns:2fr 1fr;gap:18px;margin-bottom:18px}
.rpt-grid-1-1{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-bottom:18px}
.rpt-export-form{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end}
.rpt-export-actions{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap}
.rpt-sheet-checks{display:flex;gap:12px;flex-wrap:wrap;align-items:center;padding:8px 0}

/* Tablet (≤ 900px) */
@media(max-width:900px){
  .rpt-grid-2-1{grid-template-columns:1fr}
  .rpt-grid-1-1{grid-template-columns:1fr}
}

/* Mobile (≤ 768px) */
@media(max-width:768px){
  .rpt-grid-2-1,
  .rpt-grid-1-1{grid-template-columns:1fr;gap:12px;margin-bottom:12px}
  .rpt-export-form{flex-direction:column;align-items:stretch;gap:10px}
  .rpt-export-form .form-group{width:100%}
  .rpt-export-actions{flex-direction:column;align-items:stretch;gap:6px}
  .rpt-export-actions .btn{width:100%;justify-content:center}
  .rpt-sheet-checks{gap:8px}
  .rpt-sheet-checks label{font-size:12px!important}
}
</style>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-line"></i>Reports & Analytics</h1>
    <div class="breadcrumb">Live financial and operational insights</div></div>
</div>

<!-- Summary Cards -->
<div class="stats-grid" style="margin-bottom:20px">
  <div class="stat-card green"><div class="val"><?= money($totalDep) ?></div><div class="lbl">Total Deposits</div><div class="sub">Month: <?= money($monthDep) ?></div></div>
  <div class="stat-card red"><div class="val"><?= money($totalWit) ?></div><div class="lbl">Total Withdrawals</div><div class="sub">Month: <?= money($monthWit) ?></div></div>
  <div class="stat-card orange"><div class="val"><?= money($totalIbWit) ?></div><div class="lbl">IB Withdrawals</div><div class="sub">Commission payouts</div></div>
  <div class="stat-card"><div class="val"><?= money($netInvestment) ?></div><div class="lbl">Net Investment</div><div class="sub">Deposits − Withdrawals − IB payouts</div></div>
  <div class="stat-card purple"><div class="val"><?= $totalClients ?></div><div class="lbl">Total Clients</div><div class="sub"><?= $totalIBs ?> active IBs</div></div>
</div>

<!-- Charts row 1 -->
<div class="rpt-grid-2-1">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-chart-area"></i>Deposits vs Withdrawals (12 months)</h2></div>
    <div class="card-body"><canvas id="depWitChart" height="100"></canvas></div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>KYC Distribution</h2></div>
    <div class="card-body" style="display:flex;align-items:center;justify-content:center"><canvas id="kycChart" height="180"></canvas></div>
  </div>
</div>

<!-- Charts row 2 -->
<div class="rpt-grid-1-1">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-users"></i>New Client Registrations</h2></div>
    <div class="card-body"><canvas id="regChart" height="110"></canvas></div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-earth-americas"></i>Top Countries</h2></div>
    <div class="card-body">
      <?php foreach($countries as $c): ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
        <span style="font-size:13px;min-width:120px"><?= e($c->country) ?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:8px">
          <div style="height:8px;border-radius:4px;background:var(--acc);width:<?= min(100,round($c->cnt/$totalClients*100)) ?>%"></div>
        </div>
        <span style="font-size:12px;color:var(--muted)"><?= $c->cnt ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Top Clients & IB Performance -->
<div class="rpt-grid-1-1">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-trophy"></i>Top 10 Clients by Deposits</h2></div>
    <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>#</th><th>Client</th><th>Country</th><th>Total Deposits</th></tr></thead>
      <tbody>
      <?php foreach($topClients as $i=>$c): ?>
      <tr>
        <td style="font-size:12px;color:var(--muted)"><?= $i+1 ?></td>
        <td><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc)"><?= e($c->first_name.' '.$c->last_name) ?></a>
          <div style="font-size:11px;color:var(--muted)"><?= e($c->email) ?></div></td>
        <td style="font-size:12px"><?= e($c->country?:'-') ?></td>
        <td class="text-green" style="font-weight:600"><?= money($c->total_dep) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-handshake"></i>Top IB Partners</h2></div>
    <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>IB</th><th>Clients</th><th>Earned</th></tr></thead>
      <tbody>
      <?php foreach($topIBs as $ib): ?>
      <tr>
        <td><a href="ib_view.php?id=<?= $ib->id ?>" style="color:var(--acc)"><?= e($ib->name) ?></a>
          <div style="font-size:11px;color:var(--muted)"><?= e($ib->referral_code) ?></div></td>
        <td><?= $ib->clients ?></td>
        <td class="text-green"><?= money($ib->total_commission) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</div>

<!-- Deposit Methods -->
<?php if($methods): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-wallet"></i>Deposit Methods Breakdown</h2></div>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr><th>Method</th><th>Count</th><th>Total Volume</th></tr></thead>
    <tbody>
    <?php foreach($methods as $m): ?>
    <tr>
      <td><strong><?= e($m->method) ?></strong></td>
      <td><?= $m->cnt ?></td>
      <td class="text-green"><?= money($m->total) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
document.addEventListener('DOMContentLoaded',function(){
Chart.defaults.color = '#7a8299';
Chart.defaults.borderColor = '#1f2641';

// Deposits vs Withdrawals
new Chart(document.getElementById('depWitChart'), {
  type: 'line',
  data: {
    labels: <?= json_encode($monthLabels) ?>,
    datasets: [
      { label: 'Deposits', data: <?= json_encode($depArr) ?>, borderColor:'#22c55e', backgroundColor:'rgba(34,197,94,.1)', tension:.4, fill:true },
      { label: 'Withdrawals', data: <?= json_encode($witArr) ?>, borderColor:'#ef4444', backgroundColor:'rgba(239,68,68,.1)', tension:.4, fill:true }
    ]
  },
  options: { responsive:true, plugins:{ legend:{position:'top'} }, scales:{ y:{ beginAtZero:true, ticks:{callback:v=>'$'+v.toLocaleString()} } } }
});

// KYC Pie
new Chart(document.getElementById('kycChart'), {
  type: 'doughnut',
  data: {
    labels: ['None','Pending','Approved','Rejected'],
    datasets:[{ data:[<?= $kycNone ?>,<?= $kycPending ?>,<?= $kycApproved ?>,<?= $kycRejected ?>], backgroundColor:['#374151','#f59e0b','#22c55e','#ef4444'], borderWidth:2, borderColor:'#161b2a' }]
  },
  options:{ responsive:true, cutout:'70%', plugins:{ legend:{position:'bottom'} } }
});

// Registrations Bar
new Chart(document.getElementById('regChart'), {
  type: 'bar',
  data: {
    labels: <?= json_encode($monthLabels) ?>,
    datasets:[{ label:'New Clients', data:<?= json_encode($regArr) ?>, backgroundColor:'rgba(79,140,255,.7)', borderRadius:4 }]
  },
  options:{ responsive:true, plugins:{legend:{display:false}}, scales:{y:{beginAtZero:true,ticks:{stepSize:1}}} }
});
// Lead Sources Doughnut
<?php
$lsLabels = array_map(fn($r)=>ucfirst($r->source), $leadsBySource);
$lsCounts  = array_map(fn($r)=>(int)$r->cnt, $leadsBySource);
?>
new Chart(document.getElementById('leadSourceChart'), {
  type: 'doughnut',
  data: {
    labels: <?= json_encode($lsLabels) ?>,
    datasets:[{ data: <?= json_encode($lsCounts) ?>, backgroundColor:['#6c8cff','#34d399','#f59e0b','#f472b6','#a78bfa','#06b6d4'], borderWidth:2, borderColor:'#161b2a' }]
  },
  options:{ responsive:true, cutout:'65%', plugins:{ legend:{position:'bottom'} } }
});
}); // end DOMContentLoaded
function buildSheets() {
  const vals = Array.from(document.querySelectorAll('.xlsx-sheet:checked')).map(c=>c.value);
  document.getElementById('sheets-hidden').value = vals.join(',') || 'copy';
}
function setQuick(r) {
  const now = new Date();
  let from, to = now.toISOString().slice(0,10);
  if (r==='today') { from = to; }
  else if (r==='7d') { const d=new Date(now); d.setDate(d.getDate()-6); from=d.toISOString().slice(0,10); }
  else if (r==='30d') { const d=new Date(now); d.setDate(d.getDate()-29); from=d.toISOString().slice(0,10); }
  else { from = now.getFullYear()+'-'+String(now.getMonth()+1).padStart(2,'0')+'-01'; }
  document.querySelector('[name=from]').value = from;
  document.querySelector('[name=to]').value   = to;
}
</script>

<!-- ── LEAD PIPELINE ──────────────────────────────────────────────────── -->
<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-filter"></i>Lead Pipeline</h2></div>
    <div class="card-body">
      <?php
      $leadStatusColors=['new'=>'#6c8cff','contacted'=>'#f59e0b','qualified'=>'#34d399','converted'=>'#22c55e','lost'=>'#ef4444'];
      $leadTotal = max(1,$totalLeads);
      foreach($leadsByStatus as $ls):
        $col=$leadStatusColors[$ls->status]??'#888';
        $pct=round($ls->cnt/$leadTotal*100);
      ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
        <span style="min-width:90px;font-size:12px;text-transform:capitalize;color:var(--fg2)"><?= e($ls->status) ?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:10px">
          <div style="height:10px;border-radius:4px;background:<?=$col?>;width:<?=$pct?>%"></div>
        </div>
        <span style="min-width:28px;text-align:right;font-size:12px;font-weight:700;color:<?=$col?>"><?=$ls->cnt?></span>
        <span style="font-size:11px;color:var(--muted);min-width:36px"><?=$pct?>%</span>
      </div>
      <?php endforeach; ?>
      <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--bor);display:flex;gap:18px">
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:var(--acc)"><?=$totalLeads?></div><div style="font-size:11px;color:var(--fg3)">Total Leads</div></div>
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:#22c55e"><?=$convertedLeads?></div><div style="font-size:11px;color:var(--fg3)">Converted</div></div>
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:#f59e0b"><?=$totalLeads>0?round($convertedLeads/$totalLeads*100,1):0?>%</div><div style="font-size:11px;color:var(--fg3)">Conv. Rate</div></div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-chart-pie"></i>Lead Sources</h2></div>
    <div class="card-body" style="display:flex;align-items:center;justify-content:center">
      <canvas id="leadSourceChart" height="190"></canvas>
    </div>
  </div>
</div>

<!-- ── SUPPORT TICKETS ────────────────────────────────────────────────── -->
<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-ticket"></i>Support Tickets</h2></div>
    <div class="card-body">
      <?php
      $tStatColors=['open'=>'#ef4444','in_progress'=>'#f59e0b','resolved'=>'#22c55e','closed'=>'#6b7280'];
      $tTotal = max(1,$totalTickets);
      foreach($ticketsByStatus as $ts):
        $col=$tStatColors[$ts->status]??'#888';
        $pct=round($ts->cnt/$tTotal*100);
      ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:9px">
        <span style="min-width:90px;font-size:12px;text-transform:capitalize;color:var(--fg2)"><?=str_replace('_',' ',e($ts->status))?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:10px">
          <div style="height:10px;border-radius:4px;background:<?=$col?>;width:<?=$pct?>%"></div>
        </div>
        <span style="min-width:28px;text-align:right;font-size:12px;font-weight:700;color:<?=$col?>"><?=$ts->cnt?></span>
      </div>
      <?php endforeach; ?>
      <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--bor);display:flex;gap:18px">
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:#ef4444"><?=$openTickets?></div><div style="font-size:11px;color:var(--fg3)">Open / In Progress</div></div>
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:#22c55e"><?=$resolvedToday?></div><div style="font-size:11px;color:var(--fg3)">Resolved Today</div></div>
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:var(--acc)"><?=$totalTickets?></div><div style="font-size:11px;color:var(--fg3)">Total</div></div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-building"></i>Tickets by Department</h2></div>
    <div class="card-body">
      <?php
      $deptColors=['general'=>'#6c8cff','financial'=>'#22c55e','technical'=>'#f59e0b','kyc'=>'#a78bfa'];
      $deptTotal = max(1,$totalTickets);
      foreach($ticketsByDept as $td):
        $col=$deptColors[$td->department]??'#888';
        $pct=round($td->cnt/$deptTotal*100);
      ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:9px">
        <span style="min-width:90px;font-size:12px;text-transform:capitalize;color:var(--fg2)"><?=e($td->department)?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:10px">
          <div style="height:10px;border-radius:4px;background:<?=$col?>;width:<?=$pct?>%"></div>
        </div>
        <span style="min-width:28px;text-align:right;font-size:12px;font-weight:700;color:<?=$col?>"><?=$td->cnt?></span>
        <span style="font-size:11px;color:var(--muted)"><?=$pct?>%</span>
      </div>
      <?php endforeach; ?>
      <?php if(!$totalTickets): ?><p style="color:var(--muted);text-align:center;padding:20px">No tickets yet</p><?php endif; ?>
    </div>
  </div>
</div>

<!-- ── PENDING WITHDRAWAL AGING ───────────────────────────────────────── -->
<div class="card" style="margin-top:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-clock"></i>Pending Withdrawal Aging</h2>
    <a href="withdrawals.php?status=pending" class="btn btn-sm btn-outline">View All</a>
  </div>
  <div class="card-body">
    <?php $agingTotal = max(1, count($pendingWds)); ?>
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:18px">
      <?php $agBucketColors=['Under 24h'=>'#22c55e','1–3 Days'=>'#f59e0b','3–7 Days'=>'#f97316','Over 7 Days'=>'#ef4444']; ?>
      <?php foreach($wdAgingBuckets as $lbl=>$cnt): $col=$agBucketColors[$lbl]??'#888'; ?>
      <div style="flex:1;min-width:120px;background:var(--card2);border:1px solid <?=$col?>33;border-radius:10px;padding:14px 16px;text-align:center">
        <div style="font-size:22px;font-weight:800;color:<?=$col?>"><?=$cnt?></div>
        <div style="font-size:11px;color:var(--fg3);margin-top:3px"><?=e($lbl)?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php if($pendingWds): ?>
    <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>#</th><th>Client</th><th>Amount</th><th>Method</th><th>Waiting</th><th>Requested</th></tr></thead>
      <tbody>
      <?php foreach(array_slice((array)$pendingWds,0,10) as $w): $h=(int)$w->age_hours; ?>
      <tr>
        <td style="color:var(--muted);font-size:12px"><?=(int)$w->id?></td>
        <td><div style="font-weight:600"><?=e($w->name)?></div><div style="font-size:11px;color:var(--muted)"><?=e($w->email)?></div></td>
        <td class="text-red" style="font-weight:700">$<?=number_format((float)$w->amount,2)?></td>
        <td style="font-size:12px"><?=e($w->method)?></td>
        <td style="font-size:12px;color:<?=$h>168?'#ef4444':($h>72?'#f97316':($h>24?'#f59e0b':'#22c55e'))?>">
          <?=$h<24?$h.'h':round($h/24).'d'?>
        </td>
        <td style="font-size:11px;color:var(--muted)"><?=date('d M y H:i',strtotime($w->created_at))?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php if(count($pendingWds)>10): ?><p style="font-size:12px;color:var(--muted);text-align:center;margin-top:8px">Showing 10 of <?=count($pendingWds)?> pending withdrawals</p><?php endif; ?>
    <?php else: ?><p style="color:var(--muted);text-align:center;padding:20px">No pending withdrawals</p><?php endif; ?>
  </div>
</div>

<!-- ── TRADING ACCOUNTS + LEVERAGE REQUESTS ──────────────────────────── -->
<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-layer-group"></i>MT5 Accounts by Group</h2></div>
    <div class="card-body">
      <?php $acctColorPalette=['#6c8cff','#34d399','#f59e0b','#f472b6','#a78bfa','#22c55e','#ef4444','#06b6d4','#f97316','#84cc16']; ?>
      <?php foreach($acctByGroup as $ix=>$ag): $col=$acctColorPalette[$ix%10]; $pct=round($ag->cnt/max(1,$totalAccounts)*100); ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
        <span style="min-width:120px;font-size:12px;color:var(--fg2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?=e($ag->grp)?>"><?=e($ag->grp)?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:10px">
          <div style="height:10px;border-radius:4px;background:<?=$col?>;width:<?=$pct?>%"></div>
        </div>
        <span style="font-size:12px;font-weight:700;color:<?=$col?>;min-width:24px;text-align:right"><?=$ag->cnt?></span>
      </div>
      <?php endforeach; ?>
      <div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--bor);display:flex;gap:18px">
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:var(--acc)"><?=$totalAccounts?></div><div style="font-size:11px;color:var(--fg3)">Total Accounts</div></div>
        <div style="text-align:center"><div style="font-size:20px;font-weight:800;color:#22c55e"><?=$multiAcctCount?></div><div style="font-size:11px;color:var(--fg3)">Multi-Account Clients</div></div>
        <?php foreach($acctByStatus as $as): ?><div style="text-align:center"><div style="font-size:20px;font-weight:800;color:var(--fg2)"><?=$as->cnt?></div><div style="font-size:11px;color:var(--fg3)"><?=ucfirst($as->status)?></div></div><?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>Leverage Requests</h2></div>
    <div class="card-body">
      <div style="display:flex;gap:14px;margin-bottom:14px;flex-wrap:wrap">
        <?php $levColors=['pending'=>'#f59e0b','approved'=>'#22c55e','rejected'=>'#ef4444']; ?>
        <?php foreach($levReqCounts as $lr): $col=$levColors[$lr->status]??'#888'; ?>
        <div style="flex:1;min-width:80px;background:var(--card2);border:1px solid <?=$col?>33;border-radius:8px;padding:12px;text-align:center">
          <div style="font-size:20px;font-weight:800;color:<?=$col?>"><?=$lr->cnt?></div>
          <div style="font-size:11px;color:var(--fg3)"><?=ucfirst($lr->status)?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <div style="font-size:12px;color:var(--fg3);margin-bottom:8px">Most Requested Leverages</div>
      <?php foreach($popularLeverage as $pl): ?>
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
        <span style="font-size:13px;font-weight:700;color:var(--acc);min-width:70px">1:<?=(int)$pl->requested_leverage?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:8px">
          <div style="height:8px;border-radius:4px;background:var(--acc);opacity:.7;width:<?=round($pl->cnt/max(1,$popularLeverage[0]->cnt)*100)?>%"></div>
        </div>
        <span style="font-size:11px;color:var(--muted)"><?=$pl->cnt?></span>
      </div>
      <?php endforeach; ?>
      <?php if(!$levReqCounts): ?><p style="color:var(--muted);text-align:center;padding:20px">No leverage requests</p><?php endif; ?>
    </div>
  </div>
</div>

<!-- ── BONUS EXPOSURE + LOGIN ACTIVITY ──────────────────────────────── -->
<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-gift"></i>Bonus Exposure</h2></div>
    <div class="card-body">
      <div style="display:flex;gap:18px;margin-bottom:14px">
        <div style="text-align:center"><div style="font-size:22px;font-weight:800;color:#a78bfa">$<?=number_format($totalBonusActive,2)?></div><div style="font-size:11px;color:var(--fg3)">Active Bonus Liability</div></div>
        <div style="text-align:center"><div style="font-size:22px;font-weight:800;color:var(--acc)"><?=$totalBonusCount?></div><div style="font-size:11px;color:var(--fg3)">Total Issued</div></div>
      </div>
      <div style="overflow-x:auto">
      <table class="data-table">
        <thead><tr><th>Type</th><th>Status</th><th>Count</th><th>Total</th></tr></thead>
        <tbody>
        <?php
        $bonusTypeColors=['credit'=>'#6c8cff','cash'=>'#22c55e','deposit_match'=>'#f59e0b','no_deposit'=>'#f472b6','loyalty'=>'#a78bfa'];
        foreach($bonusByType as $b): ?>
        <tr>
          <td><span style="color:<?=$bonusTypeColors[$b->bonus_type]??'#888'?>;font-weight:600"><?=ucwords(str_replace('_',' ',$b->bonus_type))?></span></td>
          <td style="font-size:12px"><?=ucfirst($b->status)?></td>
          <td><?=$b->cnt?></td>
          <td style="font-weight:600">$<?=number_format((float)$b->total,2)?></td>
        </tr>
        <?php endforeach; ?>
        <?php if(!$bonusByType): ?><tr><td colspan="4" style="text-align:center;color:var(--muted);padding:16px">No bonuses issued</td></tr><?php endif; ?>
        </tbody>
      </table>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-right-to-bracket"></i>Login Activity (30 days)</h2></div>
    <div class="card-body">
      <div style="display:flex;gap:18px;margin-bottom:14px;flex-wrap:wrap">
        <div style="text-align:center"><div style="font-size:22px;font-weight:800;color:#22c55e"><?=$loginOk30?></div><div style="font-size:11px;color:var(--fg3)">Successful Logins</div></div>
        <div style="text-align:center"><div style="font-size:22px;font-weight:800;color:#ef4444"><?=$loginFail30?></div><div style="font-size:11px;color:var(--fg3)">Failed Logins</div></div>
        <div style="text-align:center"><div style="font-size:22px;font-weight:800;color:var(--acc)"><?=$totalLogins30>0?round($loginOk30/$totalLogins30*100).'%':'—'?></div><div style="font-size:11px;color:var(--fg3)">Success Rate</div></div>
      </div>
      <?php if($loginByCountry): ?>
      <div style="font-size:12px;color:var(--fg3);margin-bottom:8px">Top Countries (logins)</div>
      <?php $maxLc = max(1,(int)$loginByCountry[0]->cnt); ?>
      <?php foreach($loginByCountry as $lc): ?>
      <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
        <span style="min-width:100px;font-size:12px;color:var(--fg2)"><?=e($lc->country)?></span>
        <div style="flex:1;background:var(--bor);border-radius:4px;height:8px">
          <div style="height:8px;border-radius:4px;background:var(--acc);opacity:.7;width:<?=round($lc->cnt/$maxLc*100)?>%"></div>
        </div>
        <span style="font-size:11px;color:var(--muted)"><?=$lc->cnt?></span>
      </div>
      <?php endforeach; ?>
      <?php else: ?><p style="color:var(--muted);text-align:center;padding:20px">No login data</p><?php endif; ?>
    </div>
  </div>
</div>

<!-- ── NEW FEATURES OVERVIEW ──────────────────────────────────────────── -->
<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-circle-check"></i> Tasks & Follow-Ups</h2><a href="tasks" class="btn btn-sm btn-outline">Manage</a></div>
    <div class="card-body">
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid var(--bor);border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#f59e0b"><?= $tasksPending ?></div>
          <div style="font-size:11px;color:var(--fg3)">Pending Tasks</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #ef444433;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#ef4444"><?= $tasksOverdue ?></div>
          <div style="font-size:11px;color:var(--fg3)">Overdue</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #22c55e33;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#22c55e"><?= $tasksCompletedToday ?></div>
          <div style="font-size:11px;color:var(--fg3)">Completed Today</div>
        </div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-envelope-open-text"></i> Email Campaigns</h2><a href="email_campaigns" class="btn btn-sm btn-outline">Manage</a></div>
    <div class="card-body">
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid var(--bor);border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:var(--acc)"><?= $campaignsSent ?></div>
          <div style="font-size:11px;color:var(--fg3)">Campaigns Sent</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid var(--bor);border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#6c8cff"><?= number_format($campaignsTotalSent) ?></div>
          <div style="font-size:11px;color:var(--fg3)">Total Recipients</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #22c55e33;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#22c55e"><?= $campaignsAvgOpenRate ?>%</div>
          <div style="font-size:11px;color:var(--fg3)">Avg Open Rate</div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="rpt-grid-1-1" style="margin-top:18px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-shield-halved"></i> AML Compliance</h2><a href="aml_checks" class="btn btn-sm btn-outline">Review</a></div>
    <div class="card-body">
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #f59e0b33;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#f59e0b"><?= $amlPending ?></div>
          <div style="font-size:11px;color:var(--fg3)">Pending Review</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #ef444433;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#ef4444"><?= $amlFlagged ?></div>
          <div style="font-size:11px;color:var(--fg3)">Flagged</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #22c55e33;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#22c55e"><?= $amlCleared ?></div>
          <div style="font-size:11px;color:var(--fg3)">Cleared</div>
        </div>
      </div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-person-sleeping"></i> Client Dormancy</h2><a href="clients?status=active" class="btn btn-sm btn-outline">View Clients</a></div>
    <div class="card-body">
      <div style="display:flex;gap:16px;flex-wrap:wrap">
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #f59e0b33;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#f59e0b"><?= $dormant30 ?></div>
          <div style="font-size:11px;color:var(--fg3)">No Login 30+ days</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid #ef444433;border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:#ef4444"><?= $dormant60 ?></div>
          <div style="font-size:11px;color:var(--fg3)">No Login 60+ days</div>
        </div>
        <div style="flex:1;min-width:90px;background:var(--card2);border:1px solid var(--bor);border-radius:8px;padding:14px;text-align:center">
          <div style="font-size:22px;font-weight:800;color:var(--acc)"><?= $contestsActive ?></div>
          <div style="font-size:11px;color:var(--fg3)">Active Contests</div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- XLSX Export Section -->
<div class="card" style="margin-top:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-file-excel"></i>Export MT5 Report (XLSX)</h2>
  </div>
  <div class="card-body">
    <form id="xlsx-form" method="GET" action="reports.php" target="_blank" class="rpt-export-form">
      <?= csrf_field() ?>
      <input type="hidden" name="download_xlsx" value="1">
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:11px">From Date</label>
        <input type="date" name="from" class="form-control" value="<?= date('Y-m-01') ?>">
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:11px">To Date</label>
        <input type="date" name="to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:11px">Sheets</label>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;padding:8px 0" class="rpt-sheet-checks">
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="copy" checked> Copy Trades</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="balance" checked> Balance Ops</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="perf"> Performance Fee</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="instant"> Instant Fee</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="profit"> Profit Fee</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="admin"> Admin Fee</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="leads"> Leads</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="tickets"> Support Tickets</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="leverage"> Leverage Requests</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="tasks"> Tasks</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="campaigns"> Campaigns</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="aml"> AML Checks</label>
          <label style="display:flex;align-items:center;gap:5px;cursor:pointer;font-size:13px"><input type="checkbox" class="xlsx-sheet" value="contests"> Contest Results</label>
        </div>
        <input type="hidden" name="sheets" id="sheets-hidden" value="copy,balance">
      </div>
      <div class="rpt-export-actions">
        <button type="button" class="btn btn-outline btn-sm" onclick="setQuick('today')">Today</button>
        <button type="button" class="btn btn-outline btn-sm" onclick="setQuick('7d')">Last 7d</button>
        <button type="button" class="btn btn-outline btn-sm" onclick="setQuick('30d')">Last 30d</button>
        <button type="button" class="btn btn-outline btn-sm" onclick="setQuick('month')">This Month</button>
        <button type="submit" class="btn btn-primary" onclick="buildSheets()"><i class="fa-solid fa-download"></i> Download XLSX</button>
      </div>
    </form>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
