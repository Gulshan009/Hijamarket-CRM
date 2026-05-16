<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Reports';
$pageSection = 'reports';

// ── Date range ────────────────────────────────────────────────────────────────
$from    = preg_replace('/[^0-9\-]/', '', $_GET['from'] ?? date('Y-m-01'));
$to      = preg_replace('/[^0-9\-]/', '', $_GET['to']   ?? date('Y-m-d'));
$section = $_GET['section'] ?? 'overview';
$allowed = ['overview','users','investments','commissions','withdrawals','cashback','levels','network','ct','top'];
if (!in_array($section, $allowed)) $section = 'overview';

// ── CSV Export ────────────────────────────────────────────────────────────────
if (isset($_GET['export_csv']) && in_array($_GET['export_csv'], $allowed)) {
    $exportSection = $_GET['export_csv'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mlm_report_'.$exportSection.'_'.$from.'_to_'.$to.'.csv"');
    $out = fopen('php://output', 'w');
    switch ($exportSection) {
        case 'users':
            fputcsv($out, ['ID','First Name','Last Name','Email','Country','Phone','Level','KYC','Status','Referrer Email','Total Invested','Wallet Balance','CT Wallet','Joined']);
            $rows = mlmRows("SELECT u.id,u.first_name,u.last_name,u.email,u.country,u.phone,u.current_level,u.kyc_status,u.status,
                (SELECT r.email FROM mlm_users r WHERE r.id=u.referrer_id) AS referrer_email,
                u.total_invested,u.wallet_balance,COALESCE(u.withdrawal_wallet,0) AS ct_wallet,u.created_at
                FROM mlm_users u WHERE DATE(u.created_at) BETWEEN ? AND ? ORDER BY u.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->first_name,$r->last_name,$r->email,$r->country,$r->phone,(int)$r->current_level,$r->kyc_status,$r->status,$r->referrer_email,(float)$r->total_invested,(float)$r->wallet_balance,(float)$r->ct_wallet,$r->created_at]);
            break;
        case 'investments':
            fputcsv($out, ['ID','User Name','Email','Service','Package','Amount','Status','Period Months','ROI %','Cashback Paid','Maturity Date','Created']);
            $rows = mlmRows("SELECT t.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,t.service_type,
                COALESCE(p.name,'—') AS pkg_name,t.amount,t.status,t.period_months,t.roi_pct,t.total_cashback_paid,t.maturity_date,t.created_at
                FROM mlm_transactions t JOIN mlm_users u ON u.id=t.user_id
                LEFT JOIN mlm_service_packages p ON p.id=t.package_id
                WHERE DATE(t.created_at) BETWEEN ? AND ? ORDER BY t.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,$r->service_type,$r->pkg_name,(float)$r->amount,$r->status,(int)$r->period_months,(float)$r->roi_pct,(float)$r->total_cashback_paid,$r->maturity_date,$r->created_at]);
            break;
        case 'commissions':
            fputcsv($out, ['ID','User Name','Email','Type','Amount','Status','Source User','Notes','Created','Paid At']);
            $rows = mlmRows("SELECT c.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,c.type,c.amount,c.status,
                CONCAT(COALESCE(s.first_name,''),' ',COALESCE(s.last_name,'')) AS source_name,c.notes,c.created_at,c.paid_at
                FROM mlm_commissions c JOIN mlm_users u ON u.id=c.user_id
                LEFT JOIN mlm_users s ON s.id=c.source_user_id
                WHERE DATE(c.created_at) BETWEEN ? AND ? ORDER BY c.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,$r->type,(float)$r->amount,$r->status,trim($r->source_name),$r->notes,$r->created_at,$r->paid_at]);
            break;
        case 'withdrawals':
            fputcsv($out, ['ID','User Name','Email','Type','Amount','Status','Payment Details','Admin Notes','Requested','Processed']);
            $rows = mlmRows("SELECT w.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,w.type,w.amount,w.status,
                w.payment_details,w.admin_notes,w.created_at,w.processed_at
                FROM mlm_withdrawals w JOIN mlm_users u ON u.id=w.user_id
                WHERE DATE(w.created_at) BETWEEN ? AND ? ORDER BY w.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,$r->type,(float)$r->amount,$r->status,$r->payment_details,$r->admin_notes,$r->created_at,$r->processed_at]);
            break;
        case 'cashback':
            fputcsv($out, ['ID','User Name','Email','Transaction ID','Service Type','Amount','Level Income Total','Month','Year','Released By','Created']);
            $rows = mlmRows("SELECT cb.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,
                cb.transaction_id,t.service_type,cb.amount,cb.level_income_total,
                cb.release_month,cb.release_year,COALESCE(a.name,'Auto') AS admin_name,cb.created_at
                FROM mlm_cashback_releases cb JOIN mlm_users u ON u.id=cb.user_id
                JOIN mlm_transactions t ON t.id=cb.transaction_id
                LEFT JOIN mlm_admins a ON a.id=cb.released_by
                WHERE DATE(cb.created_at) BETWEEN ? AND ? AND cb.is_reverted=0 ORDER BY cb.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,(int)$r->transaction_id,$r->service_type,(float)$r->amount,(float)$r->level_income_total,(int)$r->release_month,(int)$r->release_year,$r->admin_name,$r->created_at]);
            break;
        case 'ct':
            fputcsv($out, ['Account ID','User Name','Email','MT5 Login','Initial Deposit','Current Equity','Profit','Max Withdrawable','Total Withdrawn','Status','Last Synced','Created']);
            $rows = mlmRows("SELECT a.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,a.mt5_login,
                a.initial_deposit,a.current_equity,a.profit,a.max_withdrawable,a.total_withdrawn,a.status,a.last_synced_at,a.created_at
                FROM mlm_mt5_accounts a JOIN mlm_users u ON u.id=a.user_id
                WHERE DATE(a.created_at) BETWEEN ? AND ? ORDER BY a.created_at DESC",[$from,$to]);
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,(int)$r->mt5_login,(float)$r->initial_deposit,(float)$r->current_equity,(float)$r->profit,(float)$r->max_withdrawable,(float)$r->total_withdrawn,$r->status,$r->last_synced_at,$r->created_at]);
            break;
        case 'top':
            fputcsv($out, ['User ID','Name','Email','Level','Total Invested','Wallet Balance','CT Wallet','Direct Refs','Total Commissions Earned','Withdrawals Approved']);
            $rows = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
                u.total_invested,u.wallet_balance,COALESCE(u.withdrawal_wallet,0) AS ct_wallet,
                (SELECT COUNT(*) FROM mlm_referrals ref WHERE ref.referrer_id=u.id) AS direct_refs,
                (SELECT COALESCE(SUM(c.amount),0) FROM mlm_commissions c WHERE c.user_id=u.id AND c.status='paid') AS total_earned,
                (SELECT COALESCE(SUM(w.amount),0) FROM mlm_withdrawals w WHERE w.user_id=u.id AND w.status='approved') AS total_withdrawn
                FROM mlm_users u WHERE u.total_invested > 0 ORDER BY u.total_invested DESC LIMIT 500");
            foreach ($rows as $r) fputcsv($out, [(int)$r->id,$r->name,$r->email,(int)$r->current_level,(float)$r->total_invested,(float)$r->wallet_balance,(float)$r->ct_wallet,(int)$r->direct_refs,(float)$r->total_earned,(float)$r->total_withdrawn]);
            break;
        default:
            fputcsv($out, ['Section not exportable']);
    }
    fclose($out);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// ── DATA FETCHING (by section) ────────────────────────────────────────────────
// ─────────────────────────────────────────────────────────────────────────────

// --- OVERVIEW KPIs (always loaded) ---
$kpi = [];
$kpi['new_users']          = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE DATE(created_at) BETWEEN ? AND ?",[$from,$to]);
$kpi['active_users']       = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE status='active'");
$kpi['total_users']        = (int)mlmVal("SELECT COUNT(*) FROM mlm_users");
$kpi['kyc_approved']       = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE kyc_status='approved'");
$kpi['kyc_pending']        = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE kyc_status='pending'");
$kpi['inv_total']          = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE DATE(created_at) BETWEEN ? AND ? AND status IN ('completed','locked','matured')",[$from,$to]);
$kpi['inv_pending']        = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE DATE(created_at) BETWEEN ? AND ? AND status='pending'",[$from,$to]);
$kpi['inv_count']          = (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE DATE(created_at) BETWEEN ? AND ? AND status IN ('completed','locked','matured')",[$from,$to]);
$kpi['comm_paid']          = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE DATE(created_at) BETWEEN ? AND ? AND status='paid'",[$from,$to]);
$kpi['comm_pending']       = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE DATE(created_at) BETWEEN ? AND ? AND status='pending'",[$from,$to]);
$kpi['wd_approved']        = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE DATE(created_at) BETWEEN ? AND ? AND status='approved'",[$from,$to]);
$kpi['wd_pending']         = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE DATE(created_at) BETWEEN ? AND ? AND status='pending'",[$from,$to]);
$kpi['cashback_released']  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_cashback_releases WHERE DATE(created_at) BETWEEN ? AND ? AND is_reverted=0",[$from,$to]);
$kpi['total_wallet']       = (float)mlmVal("SELECT COALESCE(SUM(wallet_balance),0) FROM mlm_users");
$kpi['total_ct_wallet']    = (float)mlmVal("SELECT COALESCE(SUM(withdrawal_wallet),0) FROM mlm_users WHERE withdrawal_wallet>0");

if ($section === 'users' || $section === 'overview') {
    $usersByStatus  = mlmRows("SELECT status, COUNT(*) AS cnt FROM mlm_users GROUP BY status");
    $usersByKyc     = mlmRows("SELECT kyc_status, COUNT(*) AS cnt FROM mlm_users GROUP BY kyc_status");
    $usersByCountry = mlmRows("SELECT country, COUNT(*) AS cnt FROM mlm_users WHERE country IS NOT NULL AND country!='' GROUP BY country ORDER BY cnt DESC LIMIT 10");
    $recentUsers    = mlmRows("SELECT u.*, CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) AS referrer_name
        FROM mlm_users u LEFT JOIN mlm_users r ON r.id=u.referrer_id
        WHERE DATE(u.created_at) BETWEEN ? AND ? ORDER BY u.created_at DESC LIMIT 50",[$from,$to]);
    $userGrowthRaw  = mlmRows("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, COUNT(*) AS cnt FROM mlm_users
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH) GROUP BY ym ORDER BY ym");
}

if ($section === 'investments' || $section === 'overview') {
    $invByService   = mlmRows("SELECT service_type, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total
        FROM mlm_transactions WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY service_type, status",[$from,$to]);
    $invMonthly     = mlmRows("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, service_type, SUM(amount) AS total
        FROM mlm_transactions WHERE status IN ('completed','locked','matured') AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY ym, service_type ORDER BY ym, service_type");
    $recentInvestments = mlmRows("SELECT t.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email,
        COALESCE(p.name,'—') AS pkg_name
        FROM mlm_transactions t JOIN mlm_users u ON u.id=t.user_id
        LEFT JOIN mlm_service_packages p ON p.id=t.package_id
        WHERE DATE(t.created_at) BETWEEN ? AND ? ORDER BY t.created_at DESC LIMIT 50",[$from,$to]);
}

if ($section === 'commissions' || $section === 'overview') {
    $commByType  = mlmRows("SELECT type, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total
        FROM mlm_commissions WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY type, status",[$from,$to]);
    $commMonthly = mlmRows("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, type, SUM(amount) AS total
        FROM mlm_commissions WHERE status='paid' AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY ym, type ORDER BY ym, type");
    $topEarners  = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
        SUM(c.amount) AS earned, COUNT(*) AS records
        FROM mlm_commissions c JOIN mlm_users u ON u.id=c.user_id
        WHERE c.status='paid' AND DATE(c.created_at) BETWEEN ? AND ?
        GROUP BY c.user_id ORDER BY earned DESC LIMIT 20",[$from,$to]);
    $recentComms = mlmRows("SELECT c.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email
        FROM mlm_commissions c JOIN mlm_users u ON u.id=c.user_id
        WHERE DATE(c.created_at) BETWEEN ? AND ? ORDER BY c.created_at DESC LIMIT 50",[$from,$to]);
}

if ($section === 'withdrawals' || $section === 'overview') {
    $wdByType   = mlmRows("SELECT type, status, COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total
        FROM mlm_withdrawals WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY type, status",[$from,$to]);
    $wdMonthly  = mlmRows("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, type, SUM(amount) AS total
        FROM mlm_withdrawals WHERE status='approved' AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY ym, type ORDER BY ym, type");
    $recentWds  = mlmRows("SELECT w.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email
        FROM mlm_withdrawals w JOIN mlm_users u ON u.id=w.user_id
        WHERE DATE(w.created_at) BETWEEN ? AND ? ORDER BY w.created_at DESC LIMIT 50",[$from,$to]);
}

if ($section === 'cashback') {
    $cbMonthly  = mlmRows("SELECT release_year, release_month, COUNT(*) AS cnt,
        SUM(amount) AS total, SUM(level_income_total) AS level_income
        FROM mlm_cashback_releases WHERE is_reverted=0 GROUP BY release_year, release_month ORDER BY release_year DESC, release_month DESC");
    $cbByService = mlmRows("SELECT t.service_type, COUNT(cb.id) AS cnt, SUM(cb.amount) AS total
        FROM mlm_cashback_releases cb JOIN mlm_transactions t ON t.id=cb.transaction_id
        WHERE cb.is_reverted=0 AND DATE(cb.created_at) BETWEEN ? AND ?
        GROUP BY t.service_type",[$from,$to]);
    $recentCb   = mlmRows("SELECT cb.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email,t.service_type,
        COALESCE(a.name,'Auto') AS released_by_name
        FROM mlm_cashback_releases cb JOIN mlm_users u ON u.id=cb.user_id
        JOIN mlm_transactions t ON t.id=cb.transaction_id
        LEFT JOIN mlm_admins a ON a.id=cb.released_by
        WHERE cb.is_reverted=0 AND DATE(cb.created_at) BETWEEN ? AND ?
        ORDER BY cb.created_at DESC LIMIT 50",[$from,$to]);
}

if ($section === 'levels') {
    $levelDist = mlmRows("SELECT current_level, COUNT(*) AS cnt, SUM(total_invested) AS invested,
        SUM(wallet_balance) AS wallet, COUNT(CASE WHEN status='active' THEN 1 END) AS active_cnt
        FROM mlm_users GROUP BY current_level ORDER BY current_level");
    $levelReqs = mlmRows("SELECT * FROM mlm_level_requirements ORDER BY level");
    $levelHistory = mlmRows("SELECT DATE_FORMAT(promoted_at,'%Y-%m') AS ym, to_level,COUNT(*) AS cnt
        FROM mlm_level_history WHERE promoted_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY ym, to_level ORDER BY ym, to_level");
    $recentPromotions = mlmRows("SELECT lh.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email
        FROM mlm_level_history lh JOIN mlm_users u ON u.id=lh.user_id
        WHERE DATE(lh.promoted_at) BETWEEN ? AND ? ORDER BY lh.promoted_at DESC LIMIT 40",[$from,$to]);

    // Tab: clients at a specific level
    $activeLvlTab = isset($_GET['lvl']) ? (int)$_GET['lvl'] : -1; // -1 = none selected yet
    // Default to first level that has users
    $lvlDistMap = [];
    foreach ($levelDist as $r) $lvlDistMap[(int)$r->current_level] = (int)$r->cnt;
    if ($activeLvlTab === -1) {
        $activeLvlTab = count($lvlDistMap) ? array_key_first($lvlDistMap) : 0;
    }
    $lvlTabSearch = trim($_GET['lq'] ?? '');
    $lvlTabStatus = $_GET['ls'] ?? 'all';
    $lvlPage      = max(1,(int)($_GET['lp'] ?? 1));
    $lvlLimit     = 40;
    $lvlOffset    = ($lvlPage-1)*$lvlLimit;
    $lvlConds     = ['u.current_level=?'];
    $lvlParams    = [$activeLvlTab];
    if ($lvlTabSearch) { $lvlConds[]="(u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)"; $lqs="%$lvlTabSearch%"; array_push($lvlParams,$lqs,$lqs,$lqs); }
    if ($lvlTabStatus !== 'all' && in_array($lvlTabStatus,['active','pending','suspended'])) { $lvlConds[]='u.status=?'; $lvlParams[]=$lvlTabStatus; }
    $lvlWhere = implode(' AND ',$lvlConds);
    $lvlTotal = (int)mlmVal("SELECT COUNT(*) FROM mlm_users u WHERE $lvlWhere", $lvlParams);
    $lvlPages = max(1,ceil($lvlTotal/$lvlLimit));
    $lvlUsers = mlmRows("
        SELECT u.*,
            CONCAT(u.first_name,' ',u.last_name) AS full_name,
            CONCAT(COALESCE(r.first_name,''),' ',COALESCE(r.last_name,'')) AS referrer_name,
            r.email AS referrer_email,
            (SELECT COUNT(*) FROM mlm_referrals rf WHERE rf.referrer_id=u.id) AS direct_refs,
            (SELECT COALESCE(SUM(c.amount),0) FROM mlm_commissions c WHERE c.user_id=u.id AND c.status='paid') AS total_earned,
            (SELECT COALESCE(SUM(t.amount),0) FROM mlm_transactions t WHERE t.user_id=u.id AND t.status IN ('completed','locked','matured')) AS active_invested
        FROM mlm_users u
        LEFT JOIN mlm_users r ON r.id=u.referrer_id
        WHERE $lvlWhere
        ORDER BY u.total_invested DESC, u.created_at DESC
        LIMIT $lvlLimit OFFSET $lvlOffset", $lvlParams);
}

if ($section === 'network') {
    $netGrowth   = mlmRows("SELECT DATE_FORMAT(created_at,'%Y-%m') AS ym, COUNT(*) AS cnt
        FROM mlm_referrals WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY ym ORDER BY ym");
    $topReferrers = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
        COUNT(r.id) AS direct_refs, SUM(r2.total_invested) AS team_volume
        FROM mlm_users u LEFT JOIN mlm_referrals r ON r.referrer_id=u.id
        LEFT JOIN mlm_users r2 ON r2.id=r.user_id
        GROUP BY u.id HAVING direct_refs > 0
        ORDER BY direct_refs DESC LIMIT 20");
    $orphanUsers = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE referrer_id IS NULL AND id > (SELECT MIN(id) FROM mlm_users)");
    $avgDepth    = mlmVal("SELECT AVG(depth) FROM (SELECT COUNT(*) AS depth FROM mlm_referrals GROUP BY referrer_id) AS d");
}

if ($section === 'ct') {
    $ctAccounts  = mlmRows("SELECT a.*,CONCAT(u.first_name,' ',u.last_name) AS user_name,u.email
        FROM mlm_mt5_accounts a JOIN mlm_users u ON u.id=a.user_id
        WHERE DATE(a.created_at) BETWEEN ? AND ? ORDER BY a.created_at DESC LIMIT 60",[$from,$to]);
    $ctStats     = [
        'total'        => (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts"),
        'active'       => (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts WHERE status='active'"),
        'closed'       => (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts WHERE status='closed'"),
        'avg_equity'   => (float)mlmVal("SELECT COALESCE(AVG(current_equity),0) FROM mlm_mt5_accounts WHERE status='active'"),
        'total_equity' => (float)mlmVal("SELECT COALESCE(SUM(current_equity),0) FROM mlm_mt5_accounts WHERE status='active'"),
        'total_profit' => (float)mlmVal("SELECT COALESCE(SUM(profit),0) FROM mlm_mt5_accounts WHERE status='active'"),
        'total_deposit'=> (float)mlmVal("SELECT COALESCE(SUM(initial_deposit),0) FROM mlm_mt5_accounts WHERE status='active'"),
        'total_withdrawn'=>(float)mlmVal("SELECT COALESCE(SUM(total_withdrawn),0) FROM mlm_mt5_accounts"),
    ];
}

if ($section === 'top') {
    $topInvestors = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
        u.total_invested,u.wallet_balance,COALESCE(u.withdrawal_wallet,0) AS ct_wallet,
        (SELECT COUNT(*) FROM mlm_referrals ref WHERE ref.referrer_id=u.id) AS direct_refs,
        (SELECT COALESCE(SUM(c.amount),0) FROM mlm_commissions c WHERE c.user_id=u.id AND c.status='paid') AS total_earned,
        (SELECT COALESCE(SUM(w.amount),0) FROM mlm_withdrawals w WHERE w.user_id=u.id AND w.status='approved') AS total_withdrawn
        FROM mlm_users u WHERE u.total_invested > 0
        ORDER BY u.total_invested DESC LIMIT 30");
    $topEarners2  = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
        SUM(c.amount) AS total_earned,
        SUM(CASE WHEN c.type='direct' THEN c.amount ELSE 0 END) AS direct_earned,
        SUM(CASE WHEN c.type='level' THEN c.amount ELSE 0 END) AS level_earned,
        SUM(CASE WHEN c.type='booster' THEN c.amount ELSE 0 END) AS booster_earned,
        SUM(CASE WHEN c.type='matching' THEN c.amount ELSE 0 END) AS matching_earned,
        SUM(CASE WHEN c.type='cashback' THEN c.amount ELSE 0 END) AS cashback_earned
        FROM mlm_commissions c JOIN mlm_users u ON u.id=c.user_id
        WHERE c.status='paid' GROUP BY c.user_id ORDER BY total_earned DESC LIMIT 30");
    $topWithdrawers = mlmRows("SELECT u.id,CONCAT(u.first_name,' ',u.last_name) AS name,u.email,u.current_level,
        SUM(w.amount) AS total,COUNT(*) AS count
        FROM mlm_withdrawals w JOIN mlm_users u ON u.id=w.user_id
        WHERE w.status='approved' GROUP BY w.user_id ORDER BY total DESC LIMIT 20");
}

// ─────────────────────────────────────────────────────────────────────────────
// ── HELPERS ───────────────────────────────────────────────────────────────────
// ─────────────────────────────────────────────────────────────────────────────
function reshapeByRow($rows, $keyCol, $valCols) {
    $out = [];
    foreach ($rows as $r) {
        $key = $r->$keyCol ?? '';
        $out[$key] = $out[$key] ?? [];
        foreach ($valCols as $vc) $out[$key][$vc] = (float)($r->$vc ?? 0);
    }
    return $out;
}
function sparkBar($val, $max, $color='#6c8cff') {
    $pct = $max > 0 ? min(100, round($val / $max * 100)) : 0;
    return '<div style="height:6px;background:rgba(255,255,255,.07);border-radius:3px;margin-top:6px">
        <div style="height:6px;background:'.$color.';border-radius:3px;width:'.$pct.'%"></div></div>';
}
function commTypeBadge($t) {
    $map=['direct'=>'badge-success','level'=>'badge-info','booster'=>'badge-warning','matching'=>'badge-primary','cashback'=>'badge-secondary'];
    return '<span class="badge '.($map[$t]??'badge-secondary').'">'.e($t).'</span>';
}
function statusBadge($s) {
    $map=['active'=>'badge-success','completed'=>'badge-success','approved'=>'badge-success',
          'paid'=>'badge-success','pending'=>'badge-warning','processing'=>'badge-warning',
          'locked'=>'badge-info','matured'=>'badge-info','rejected'=>'badge-danger',
          'cancelled'=>'badge-danger','suspended'=>'badge-danger','closed'=>'badge-secondary'];
    return '<span class="badge '.($map[$s]??'badge-secondary').'">'.e($s).'</span>';
}
$sectNav = [
    'overview'    => ['fa-gauge-high',  'Overview'],
    'users'       => ['fa-users',       'Users'],
    'investments' => ['fa-briefcase',   'Investments'],
    'commissions' => ['fa-chart-bar',   'Commissions'],
    'withdrawals' => ['fa-upload',      'Withdrawals'],
    'cashback'    => ['fa-circle-dollar-to-slot', 'Cashback'],
    'levels'      => ['fa-layer-group', 'Levels'],
    'network'     => ['fa-sitemap',     'Network'],
    'ct'          => ['fa-chart-line',  'Copy Trading'],
    'top'         => ['fa-trophy',      'Top Performers'],
];
$svcColors = ['solar'=>'#f59e0b','fixed_deposit'=>'#34d399','property'=>'#a78bfa','copy_trading'=>'#6c8cff','robofund'=>'#f472b6'];
$svcLabels = ['solar'=>'Solar','fixed_deposit'=>'Fixed Deposit','property'=>'Property','copy_trading'=>'Copy Trading','robofund'=>'Robofund'];

include __DIR__.'/_layout.php';
?>
<style>
.rpt-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:24px;background:var(--card);border:1px solid var(--bor);border-radius:12px;padding:8px}
.rpt-tab{display:inline-flex;align-items:center;gap:7px;padding:8px 14px;border-radius:9px;font-size:12px;font-weight:600;color:var(--fg2);text-decoration:none;transition:var(--tr);border:1px solid transparent;cursor:pointer;white-space:nowrap}
.rpt-tab:hover{background:var(--glass-hover);color:var(--fg)}
.rpt-tab.active{background:rgba(108,140,255,.15);color:#6c8cff;border-color:rgba(108,140,255,.3)}
.kpi-row{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px;margin-bottom:24px}
.kpi{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:16px 18px}
.kpi .kpi-label{font-size:10px;text-transform:uppercase;letter-spacing:.7px;color:var(--fg3);margin-bottom:4px}
.kpi .kpi-val{font-size:22px;font-weight:800;color:var(--fg);line-height:1.1}
.kpi .kpi-sub{font-size:11px;color:var(--fg3);margin-top:4px}
.kpi.green{border-color:rgba(52,211,153,.25)}.kpi.green .kpi-val{color:#34d399}
.kpi.blue{border-color:rgba(108,140,255,.25)}.kpi.blue .kpi-val{color:#6c8cff}
.kpi.orange{border-color:rgba(245,158,11,.25)}.kpi.orange .kpi-val{color:#f59e0b}
.kpi.red{border-color:rgba(248,113,113,.25)}.kpi.red .kpi-val{color:#f87171}
.kpi.purple{border-color:rgba(167,139,250,.25)}.kpi.purple .kpi-val{color:#a78bfa}
.sect-title{font-size:16px;font-weight:700;color:var(--fg);margin:22px 0 12px;display:flex;align-items:center;gap:8px}
.sect-title i{color:var(--acc)}
.tbl th{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);font-weight:600;padding:10px 12px;text-align:left;white-space:nowrap;border-bottom:1px solid var(--bor)}
.tbl td{padding:10px 12px;border-bottom:1px solid rgba(255,255,255,.04);font-size:13px;vertical-align:middle}
.tbl tr:last-child td{border-bottom:none}
.tbl tr:hover td{background:rgba(255,255,255,.02)}
.svc-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:5px;vertical-align:middle}
.bar-horiz{height:8px;background:rgba(255,255,255,.07);border-radius:4px;overflow:hidden;min-width:60px}
.bar-horiz-fill{height:8px;border-radius:4px;transition:width .5s}
.rep-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);overflow:hidden;margin-bottom:20px}
.rep-card-head{padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.rep-card-head h3{font-size:14px;font-weight:700;color:var(--fg)}
.donut-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px;margin-bottom:20px}
.donut-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:16px}
.donut-card .dc-val{font-size:28px;font-weight:800;margin:6px 0 2px}
.donut-card .dc-lbl{font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:var(--fg3)}
.donut-card .dc-sub{font-size:12px;color:var(--fg2);margin-top:4px}
@media(max-width:700px){.rpt-tabs{gap:4px}.rpt-tab{padding:6px 10px;font-size:11px}}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-chart-pie" style="color:var(--acc)"></i> MLM Reports</h1>
    <p>Comprehensive analytics and data exports for the Auro Network</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php
    $exportable = ['users','investments','commissions','withdrawals','cashback','ct','top'];
    if (in_array($section, $exportable)):?>
    <a href="?section=<?=e($section)?>&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=<?=e($section)?>"
       class="btn btn-sm" style="background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.25)">
      <i class="fa fa-file-csv"></i> Export CSV
    </a>
    <?php endif; ?>
    <a href="business_overview.php" class="btn btn-sm btn-secondary"><i class="fa fa-chart-pie"></i> Business Overview</a>
  </div>
</div>

<!-- Date Filter -->
<div class="card" style="margin-bottom:18px;padding:14px 18px">
  <form method="GET" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="section" value="<?=e($section)?>">
    <div>
      <label class="form-label" style="margin-bottom:4px">From</label>
      <input type="date" name="from" class="form-control" style="width:160px" value="<?=e($from)?>">
    </div>
    <div>
      <label class="form-label" style="margin-bottom:4px">To</label>
      <input type="date" name="to" class="form-control" style="width:160px" value="<?=e($to)?>">
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Apply</button>
    <!-- quick picks -->
    <?php
    $qp = [
        'This Month'  => [date('Y-m-01'), date('Y-m-d')],
        'Last Month'  => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
        'Last 7 Days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
        'Last 30 Days'=> [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
        'This Year'   => [date('Y-01-01'), date('Y-m-d')],
        'All Time'    => ['2000-01-01', date('Y-m-d')],
    ];
    foreach ($qp as $lbl => [$qf, $qt]):?>
    <a href="?section=<?=e($section)?>&from=<?=e($qf)?>&to=<?=e($qt)?>"
       class="btn btn-sm btn-secondary" style="font-size:11px"><?=e($lbl)?></a>
    <?php endforeach; ?>
  </form>
</div>

<!-- Section Tabs -->
<div class="rpt-tabs">
  <?php foreach ($sectNav as $key => [$icon, $label]): ?>
  <a href="?section=<?=e($key)?>&from=<?=e($from)?>&to=<?=e($to)?>" class="rpt-tab <?=$section===$key?'active':''?>">
    <i class="fa <?=e($icon)?>"></i> <?=e($label)?>
  </a>
  <?php endforeach; ?>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── OVERVIEW ──────────────────────────────────────────────────────────────────
if ($section === 'overview'): ?>

<div class="kpi-row">
  <div class="kpi blue"><div class="kpi-label">New Users</div><div class="kpi-val"><?=number_format($kpi['new_users'])?></div><div class="kpi-sub"><?=number_format($kpi['total_users'])?> total · <?=$kpi['active_users']?> active</div></div>
  <div class="kpi"><div class="kpi-label">KYC Approved</div><div class="kpi-val"><?=number_format($kpi['kyc_approved'])?></div><div class="kpi-sub"><?=$kpi['kyc_pending']?> pending</div></div>
  <div class="kpi green"><div class="kpi-label">Investments</div><div class="kpi-val"><?=money($kpi['inv_total'])?></div><div class="kpi-sub"><?=$kpi['inv_count']?> approved · <?=money($kpi['inv_pending'])?> pending</div></div>
  <div class="kpi orange"><div class="kpi-label">Commissions Paid</div><div class="kpi-val"><?=money($kpi['comm_paid'])?></div><div class="kpi-sub"><?=money($kpi['comm_pending'])?> pending</div></div>
  <div class="kpi red"><div class="kpi-label">Withdrawals</div><div class="kpi-val"><?=money($kpi['wd_approved'])?></div><div class="kpi-sub"><?=money($kpi['wd_pending'])?> pending</div></div>
  <div class="kpi purple"><div class="kpi-label">Cashback Released</div><div class="kpi-val"><?=money($kpi['cashback_released'])?></div><div class="kpi-sub">Period total</div></div>
  <div class="kpi"><div class="kpi-label">All Wallets</div><div class="kpi-val"><?=money($kpi['total_wallet'])?></div><div class="kpi-sub">CT Wallets: <?=money($kpi['total_ct_wallet'])?></div></div>
</div>

<!-- Investment by service (overview snippet) -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">
<div class="rep-card">
  <div class="rep-card-head"><h3><i class="fa fa-briefcase" style="color:var(--acc)"></i> Investment by Service (Period)</h3></div>
  <div style="padding:14px 18px;overflow-x:auto">
  <table class="tbl" style="width:100%">
    <tr><th>Service</th><th>Approved</th><th>Volume</th><th>Pending</th></tr>
    <?php
    $invSvcMap = [];
    foreach ($invByService as $r) {
        $invSvcMap[$r->service_type][$r->status] = ['cnt'=>(int)$r->cnt,'total'=>(float)$r->total];
    }
    $maxInv = max(1, max(array_map(fn($s)=>$s['completed']['total']??$s['locked']['total']??0, array_filter($invSvcMap))));
    foreach ($svcLabels as $st => $sl):
        $d = $invSvcMap[$st] ?? [];
        $completed = ($d['completed']['total']??0) + ($d['locked']['total']??0) + ($d['matured']['total']??0);
        $cnt = ($d['completed']['cnt']??0) + ($d['locked']['cnt']??0) + ($d['matured']['cnt']??0);
        $pend = $d['pending']['total'] ?? 0;
    ?>
    <tr>
      <td><span class="svc-dot" style="background:<?=$svcColors[$st]??'#888'?>"></span><?=e($sl)?></td>
      <td><?=$cnt?></td>
      <td><?=money($completed)?><?=sparkBar($completed,$maxInv,$svcColors[$st]??'#888')?></td>
      <td style="color:var(--fg2)"><?=money($pend)?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<!-- Commission by type (overview snippet) -->
<div class="rep-card">
  <div class="rep-card-head"><h3><i class="fa fa-chart-bar" style="color:var(--acc)"></i> Commissions by Type (Period)</h3></div>
  <div style="padding:14px 18px;overflow-x:auto">
  <table class="tbl" style="width:100%">
    <tr><th>Type</th><th>Paid</th><th>Pending</th><th>Records</th></tr>
    <?php
    $commMap = [];
    foreach ($commByType as $r) {
        $commMap[$r->type][$r->status] = ['cnt'=>(int)$r->cnt,'total'=>(float)$r->total];
    }
    $maxComm = max(1, max(array_map(fn($s)=>($s['paid']['total']??0), array_filter($commMap))));
    foreach (['direct','level','booster','matching','cashback'] as $ct):
        $d = $commMap[$ct] ?? [];
    ?>
    <tr>
      <td><?=commTypeBadge($ct)?></td>
      <td style="color:#34d399"><?=money($d['paid']['total']??0)?><?=sparkBar($d['paid']['total']??0,$maxComm)?></td>
      <td style="color:#fbbf24"><?=money($d['pending']['total']??0)?></td>
      <td style="color:var(--fg3)"><?=($d['paid']['cnt']??0)+($d['pending']['cnt']??0)?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
</div>

<!-- User growth (12 months) -->
<div class="rep-card">
  <div class="rep-card-head"><h3><i class="fa fa-users" style="color:#6c8cff"></i> User Registrations — Last 12 Months</h3></div>
  <div style="padding:18px;overflow-x:auto">
    <div style="display:flex;align-items:flex-end;gap:8px;height:120px;min-width:500px">
      <?php
      $maxGrowth = max(1, max(array_map(fn($r)=>(int)$r->cnt, $userGrowthRaw ?: [['cnt'=>1]])));
      foreach ($userGrowthRaw as $r):
        $pct = round($r->cnt / $maxGrowth * 100);
        $lbl = date('M y', strtotime($r->ym.'-01'));
      ?>
      <div style="display:flex;flex-direction:column;align-items:center;flex:1;min-width:32px" title="<?=e($lbl)?>: <?=$r->cnt?> users">
        <div style="font-size:10px;color:var(--fg3);margin-bottom:4px"><?=$r->cnt?></div>
        <div style="width:100%;background:#6c8cff;border-radius:4px 4px 0 0;height:<?=$pct?>%;min-height:4px;transition:.3s"></div>
        <div style="font-size:9px;color:var(--fg3);margin-top:5px;writing-mode:vertical-rl;transform:rotate(180deg)"><?=e($lbl)?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── USERS ─────────────────────────────────────────────────────────────────────
elseif ($section === 'users'): ?>

<div class="kpi-row">
  <div class="kpi blue"><div class="kpi-label">New (Period)</div><div class="kpi-val"><?=number_format($kpi['new_users'])?></div><div class="kpi-sub">All time: <?=$kpi['total_users']?></div></div>
  <div class="kpi green"><div class="kpi-label">Active</div><div class="kpi-val"><?=$kpi['active_users']?></div><div class="kpi-sub">&nbsp;</div></div>
  <div class="kpi"><div class="kpi-label">KYC Approved</div><div class="kpi-val"><?=$kpi['kyc_approved']?></div><div class="kpi-sub"><?=$kpi['kyc_pending']?> pending review</div></div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-bottom:20px">
  <!-- By status -->
  <div class="rep-card">
    <div class="rep-card-head"><h3>By Account Status</h3></div>
    <div style="padding:14px">
    <?php
    $statusColors = ['active'=>'#34d399','pending'=>'#fbbf24','suspended'=>'#f87171'];
    $statusTotal = max(1,array_sum(array_map(fn($r)=>(int)$r->cnt,$usersByStatus)));
    foreach ($usersByStatus as $r):
      $pct = round($r->cnt/$statusTotal*100);
      $col = $statusColors[$r->status]??'#888';
    ?>
    <div style="margin-bottom:12px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:<?=$col?>"><?=e($r->status)?></span>
        <strong><?=number_format((int)$r->cnt)?> <span style="color:var(--fg3);font-weight:400">(<?=$pct?>%)</span></strong>
      </div>
      <div class="bar-horiz"><div class="bar-horiz-fill" style="background:<?=$col?>;width:<?=$pct?>%"></div></div>
    </div>
    <?php endforeach; ?>
    </div>
  </div>

  <!-- By KYC -->
  <div class="rep-card">
    <div class="rep-card-head"><h3>By KYC Status</h3></div>
    <div style="padding:14px">
    <?php
    $kycColors = ['approved'=>'#34d399','pending'=>'#fbbf24','none'=>'#4f5672','rejected'=>'#f87171'];
    $kycTotal = max(1,array_sum(array_map(fn($r)=>(int)$r->cnt,$usersByKyc)));
    foreach ($usersByKyc as $r):
      $pct = round($r->cnt/$kycTotal*100);
      $col = $kycColors[$r->kyc_status]??'#888';
    ?>
    <div style="margin-bottom:12px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:<?=$col?>"><?=e($r->kyc_status)?></span>
        <strong><?=number_format((int)$r->cnt)?> <span style="color:var(--fg3);font-weight:400">(<?=$pct?>%)</span></strong>
      </div>
      <div class="bar-horiz"><div class="bar-horiz-fill" style="background:<?=$col?>;width:<?=$pct?>%"></div></div>
    </div>
    <?php endforeach; ?>
    </div>
  </div>

  <!-- Top countries -->
  <div class="rep-card">
    <div class="rep-card-head"><h3>Top Countries</h3></div>
    <div style="padding:14px">
    <?php
    $cMax = max(1,(int)($usersByCountry[0]->cnt??1));
    foreach ($usersByCountry as $r):
      $pct = round($r->cnt/$cMax*100);
    ?>
    <div style="margin-bottom:10px">
      <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px">
        <span><?=e($r->country)?></span><strong><?=(int)$r->cnt?></strong>
      </div>
      <div class="bar-horiz"><div class="bar-horiz-fill" style="background:#6c8cff;width:<?=$pct?>%"></div></div>
    </div>
    <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Recent Users Table -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-users"></i> New Registrations in Period (<?=count($recentUsers)?>)</h3>
    <a href="?section=users&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=users" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:900px">
    <tr><th>#</th><th>Name</th><th>Email</th><th>Country</th><th>Level</th><th>KYC</th><th>Status</th><th>Referrer</th><th>Invested</th><th>Wallet</th><th>Joined</th><th>Actions</th></tr>
    <?php foreach ($recentUsers as $i => $u): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$u->id?></td>
      <td style="font-weight:600"><?=e($u->first_name.' '.$u->last_name)?></td>
      <td style="color:var(--fg2)"><?=e($u->email)?></td>
      <td><?=e($u->country??'—')?></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td><?=statusBadge($u->kyc_status)?></td>
      <td><?=statusBadge($u->status)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=e(trim($u->referrer_name)?:'—')?></td>
      <td style="color:#34d399"><?=money((float)$u->total_invested)?></td>
      <td><?=money((float)$u->wallet_balance)?></td>
      <td style="color:var(--fg3);font-size:11px"><?=date('d M y', strtotime($u->created_at))?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$recentUsers): ?><tr><td colspan="12" style="text-align:center;padding:24px;color:var(--fg3)">No users in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── INVESTMENTS ───────────────────────────────────────────────────────────────
elseif ($section === 'investments'): ?>

<div class="kpi-row">
  <div class="kpi green"><div class="kpi-label">Volume (Approved)</div><div class="kpi-val"><?=money($kpi['inv_total'])?></div><div class="kpi-sub"><?=$kpi['inv_count']?> transactions</div></div>
  <div class="kpi orange"><div class="kpi-label">Pending Volume</div><div class="kpi-val"><?=money($kpi['inv_pending'])?></div><div class="kpi-sub">&nbsp;</div></div>
</div>

<!-- Per-service donut-style cards -->
<div class="donut-grid">
<?php
$invSvcAgg = [];
foreach ($invByService as $r) {
    $invSvcAgg[$r->service_type][$r->status] = ['cnt'=>(int)$r->cnt,'total'=>(float)$r->total];
}
foreach ($svcLabels as $st => $sl):
  $d = $invSvcAgg[$st] ?? [];
  $vol = ($d['completed']['total']??0)+($d['locked']['total']??0)+($d['matured']['total']??0);
  $cnt = ($d['completed']['cnt']??0)+($d['locked']['cnt']??0)+($d['matured']['cnt']??0);
  $pend = ($d['pending']['total']??0);
  $col = $svcColors[$st]??'#888';
?>
<div class="donut-card" style="border-color:<?=$col?>33">
  <div class="dc-lbl"><?=e($sl)?></div>
  <div class="dc-val" style="color:<?=$col?>"><?=money($vol)?></div>
  <div class="dc-sub"><?=$cnt?> active · <?=money($pend)?> pending</div>
  <?=sparkBar($vol, max(1,$kpi['inv_total']),$col)?>
</div>
<?php endforeach; ?>
</div>

<!-- Monthly chart -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-chart-column"></i> Monthly Investment Volume (12 months)</h3></div>
  <div style="padding:18px;overflow-x:auto">
    <?php
    $monthlyAgg = [];
    foreach ($invMonthly as $r) {
        $monthlyAgg[$r->ym][$r->service_type] = (float)$r->total;
    }
    $allMonths = array_unique(array_merge(array_keys($monthlyAgg)));
    sort($allMonths);
    $allSvc = ['solar','fixed_deposit','property','copy_trading','robofund'];
    $grandMax = 0;
    foreach ($monthlyAgg as $d) $grandMax = max($grandMax, array_sum($d));
    $grandMax = max(1,$grandMax);
    ?>
    <div style="display:flex;align-items:flex-end;gap:6px;height:150px;min-width:600px">
    <?php foreach ($allMonths as $ym): $yd=$monthlyAgg[$ym]??[]; $stackH=0;
      $total = array_sum($yd);
      $lbl = date('M y', strtotime($ym.'-01'));
    ?>
      <div title="<?=e($lbl)?>: <?=money($total)?>" style="flex:1;min-width:30px;display:flex;flex-direction:column;align-items:center;height:100%">
        <div style="font-size:9px;color:var(--fg3);margin-bottom:3px"><?=money($total,0)?></div>
        <div style="width:100%;display:flex;flex-direction:column;justify-content:flex-end;flex:1">
          <?php foreach (array_reverse($allSvc) as $st):
            $h = $yd[$st] ?? 0;
            $hpct = round($h/$grandMax*100);
            if ($hpct < 1 && $h > 0) $hpct=1;
          ?>
          <?php if ($hpct): ?><div style="background:<?=$svcColors[$st]?>;height:<?=$hpct?>%;min-height:<?=$hpct?>%;width:100%"></div><?php endif; ?>
          <?php endforeach; ?>
        </div>
        <div style="font-size:9px;color:var(--fg3);margin-top:4px;writing-mode:vertical-rl;transform:rotate(180deg)"><?=e($lbl)?></div>
      </div>
    <?php endforeach; ?>
    </div>
    <!-- Legend -->
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:10px">
      <?php foreach ($svcLabels as $st=>$sl): ?><span><span class="svc-dot" style="background:<?=$svcColors[$st]?>"></span><span style="font-size:12px;color:var(--fg2)"><?=e($sl)?></span></span><?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Investment table -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-list"></i> Investment Transactions — Period (<?=count($recentInvestments)?>)</h3>
    <a href="?section=investments&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=investments" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:900px">
    <tr><th>#</th><th>User</th><th>Service</th><th>Package</th><th>Amount</th><th>Status</th><th>Period</th><th>ROI%</th><th>Cashback Paid</th><th>Maturity</th><th>Date</th></tr>
    <?php foreach ($recentInvestments as $r): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$r->id?></td>
      <td><div style="font-weight:600;font-size:13px"><?=e($r->user_name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div></td>
      <td><span class="svc-dot" style="background:<?=$svcColors[$r->service_type]??'#888'?>"></span><?=e($svcLabels[$r->service_type]??$r->service_type)?></td>
      <td style="font-size:12px;color:var(--fg2)"><?=e($r->pkg_name)?></td>
      <td style="color:#34d399;font-weight:700"><?=money((float)$r->amount)?></td>
      <td><?=statusBadge($r->status)?></td>
      <td style="color:var(--fg2)"><?=$r->period_months?e($r->period_months.'mo'):'—'?></td>
      <td style="color:var(--fg2)"><?=$r->roi_pct?e($r->roi_pct.'%'):'—'?></td>
      <td style="color:#f59e0b"><?=money((float)$r->total_cashback_paid)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=$r->maturity_date?date('d M y',strtotime($r->maturity_date)):'—'?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y',strtotime($r->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$recentInvestments): ?><tr><td colspan="11" style="text-align:center;padding:24px;color:var(--fg3)">No investments in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── COMMISSIONS ───────────────────────────────────────────────────────────────
elseif ($section === 'commissions'): ?>

<div class="kpi-row">
  <div class="kpi green"><div class="kpi-label">Paid (Period)</div><div class="kpi-val"><?=money($kpi['comm_paid'])?></div></div>
  <div class="kpi orange"><div class="kpi-label">Pending</div><div class="kpi-val"><?=money($kpi['comm_pending'])?></div></div>
</div>

<div class="donut-grid">
<?php
$commAgg=[];
foreach($commByType as $r) $commAgg[$r->type][$r->status]=['cnt'=>(int)$r->cnt,'total'=>(float)$r->total];
$typeColors=['direct'=>'#34d399','level'=>'#6c8cff','booster'=>'#f59e0b','matching'=>'#a78bfa','cashback'=>'#94a3b8'];
foreach(['direct','level','booster','matching','cashback'] as $ct):
  $d=$commAgg[$ct]??[];
?>
<div class="donut-card" style="border-color:<?=$typeColors[$ct]?>33">
  <div class="dc-lbl"><?=ucfirst($ct)?> Commission</div>
  <div class="dc-val" style="color:<?=$typeColors[$ct]?>"><?=money($d['paid']['total']??0)?></div>
  <div class="dc-sub"><?=number_format($d['paid']['cnt']??0)?> paid · <?=money($d['pending']['total']??0)?> pending</div>
  <?=sparkBar($d['paid']['total']??0,max(1,$kpi['comm_paid']),$typeColors[$ct])?>
</div>
<?php endforeach; ?>
</div>

<!-- Monthly chart -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-chart-column"></i> Monthly Commissions Paid (12 months)</h3></div>
  <div style="padding:18px;overflow-x:auto">
    <?php
    $cMonthly=[];
    foreach($commMonthly as $r) $cMonthly[$r->ym][$r->type]=(float)$r->total;
    $cMonths=array_keys($cMonthly); sort($cMonths);
    $cMax=max(1,max(array_map(fn($d)=>array_sum($d),$cMonthly?:[['x'=>0]])));
    ?>
    <div style="display:flex;align-items:flex-end;gap:6px;height:130px;min-width:500px">
    <?php foreach($cMonths as $ym): $d=$cMonthly[$ym]??[]; $tot=array_sum($d); $lbl=date('M y',strtotime($ym.'-01')); ?>
      <div style="flex:1;min-width:28px;display:flex;flex-direction:column;align-items:center;height:100%" title="<?=e($lbl)?>: <?=money($tot)?>">
        <div style="font-size:9px;color:var(--fg3);margin-bottom:3px"><?=money($tot,0)?></div>
        <div style="width:100%;display:flex;flex-direction:column;justify-content:flex-end;flex:1">
          <?php foreach(array_reverse(['direct','level','booster','matching','cashback']) as $ct):
            $hp=round(($d[$ct]??0)/$cMax*100);
          ?>
          <?php if($hp||($d[$ct]??0)>0): ?><div style="background:<?=$typeColors[$ct]?>;height:<?=max(1,$hp)?>%;width:100%"></div><?php endif; ?>
          <?php endforeach; ?>
        </div>
        <div style="font-size:9px;color:var(--fg3);margin-top:4px;writing-mode:vertical-rl;transform:rotate(180deg)"><?=e($lbl)?></div>
      </div>
    <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:10px">
      <?php foreach(['direct','level','booster','matching','cashback'] as $ct): ?><span><span class="svc-dot" style="background:<?=$typeColors[$ct]?>"></span><span style="font-size:12px;color:var(--fg2)"><?=ucfirst($ct)?></span></span><?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Top earners -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-trophy" style="color:#f59e0b"></i> Top Earners — Period</h3></div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:600px">
    <tr><th>Rank</th><th>User</th><th>Level</th><th>Earned (Period)</th><th>Records</th><th>&nbsp;</th></tr>
    <?php foreach($topEarners as $i=>$u): ?>
    <tr>
      <td><strong style="color:<?=$i<3?'#f59e0b':'var(--fg2)'?>">#<?=($i+1)?></strong></td>
      <td><div style="font-weight:600"><?=e($u->name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="color:#34d399;font-weight:700"><?=money((float)$u->earned)?></td>
      <td style="color:var(--fg3)"><?=number_format((int)$u->records)?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<!-- Commission records table -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-list"></i> Commission Records — Period (<?=count($recentComms)?>)</h3>
    <a href="?section=commissions&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=commissions" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:800px">
    <tr><th>#</th><th>User</th><th>Type</th><th>Amount</th><th>Status</th><th>Notes</th><th>Date</th></tr>
    <?php foreach($recentComms as $r): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$r->id?></td>
      <td><div style="font-weight:600"><?=e($r->user_name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div></td>
      <td><?=commTypeBadge($r->type)?></td>
      <td style="color:#34d399;font-weight:700"><?=money((float)$r->amount)?></td>
      <td><?=statusBadge($r->status)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=e($r->notes??'—')?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y H:i',strtotime($r->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentComms): ?><tr><td colspan="7" style="text-align:center;padding:24px;color:var(--fg3)">No commissions in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── WITHDRAWALS ───────────────────────────────────────────────────────────────
elseif ($section === 'withdrawals'): ?>

<div class="kpi-row">
  <div class="kpi red"><div class="kpi-label">Approved</div><div class="kpi-val"><?=money($kpi['wd_approved'])?></div><div class="kpi-sub">Period</div></div>
  <div class="kpi orange"><div class="kpi-label">Pending</div><div class="kpi-val"><?=money($kpi['wd_pending'])?></div></div>
</div>

<div class="donut-grid">
<?php
$wdAgg=[];
foreach($wdByType as $r) $wdAgg[$r->type][$r->status]=['cnt'=>(int)$r->cnt,'total'=>(float)$r->total];
$wdTypeColors=['commission'=>'#34d399','mt5_profit'=>'#6c8cff','fixed_deposit'=>'#f59e0b','ct_profit'=>'#a78bfa'];
$wdTypeLabels=['commission'=>'Commission','mt5_profit'=>'MT5 Profit','fixed_deposit'=>'Fixed Deposit','ct_profit'=>'CT Profit'];
foreach($wdTypeLabels as $wt=>$wl):
  $d=$wdAgg[$wt]??[];
?>
<div class="donut-card" style="border-color:<?=$wdTypeColors[$wt]?>33">
  <div class="dc-lbl"><?=e($wl)?></div>
  <div class="dc-val" style="color:<?=$wdTypeColors[$wt]?>"><?=money($d['approved']['total']??0)?></div>
  <div class="dc-sub"><?=number_format($d['approved']['cnt']??0)?> approved · <?=money($d['pending']['total']??0)?> pending</div>
  <?=sparkBar($d['approved']['total']??0,max(1,$kpi['wd_approved']),$wdTypeColors[$wt])?>
</div>
<?php endforeach; ?>
</div>

<!-- Monthly chart -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-chart-column"></i> Monthly Withdrawals Approved (12 months)</h3></div>
  <div style="padding:18px;overflow-x:auto">
    <?php
    $wdMonthlyAgg=[];
    foreach($wdMonthly as $r) $wdMonthlyAgg[$r->ym][$r->type]=(float)$r->total;
    $wdMs=array_keys($wdMonthlyAgg); sort($wdMs);
    $wdMax=max(1,max(array_map(fn($d)=>array_sum($d),$wdMonthlyAgg?:[['x'=>0]])));
    ?>
    <div style="display:flex;align-items:flex-end;gap:6px;height:130px;min-width:500px">
    <?php foreach($wdMs as $ym): $d=$wdMonthlyAgg[$ym]??[]; $tot=array_sum($d); $lbl=date('M y',strtotime($ym.'-01')); ?>
      <div style="flex:1;min-width:28px;display:flex;flex-direction:column;align-items:center;height:100%" title="<?=e($lbl)?>: <?=money($tot)?>">
        <div style="font-size:9px;color:var(--fg3);margin-bottom:3px"><?=money($tot,0)?></div>
        <div style="width:100%;display:flex;flex-direction:column;justify-content:flex-end;flex:1">
          <?php foreach(array_reverse(array_keys($wdTypeLabels)) as $wt): $hp=round(($d[$wt]??0)/$wdMax*100); ?>
          <?php if($hp): ?><div style="background:<?=$wdTypeColors[$wt]?>;height:<?=$hp?>%;width:100%"></div><?php endif; ?>
          <?php endforeach; ?>
        </div>
        <div style="font-size:9px;color:var(--fg3);margin-top:4px;writing-mode:vertical-rl;transform:rotate(180deg)"><?=e($lbl)?></div>
      </div>
    <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:10px">
      <?php foreach($wdTypeLabels as $wt=>$wl): ?><span><span class="svc-dot" style="background:<?=$wdTypeColors[$wt]?>"></span><span style="font-size:12px;color:var(--fg2)"><?=e($wl)?></span></span><?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Withdrawals table -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-upload"></i> Withdrawal Records — Period (<?=count($recentWds)?>)</h3>
    <a href="?section=withdrawals&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=withdrawals" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:900px">
    <tr><th>#</th><th>User</th><th>Type</th><th>Amount</th><th>Status</th><th>Admin Notes</th><th>Requested</th><th>Processed</th></tr>
    <?php foreach($recentWds as $r): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$r->id?></td>
      <td><div style="font-weight:600"><?=e($r->user_name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div></td>
      <td><span class="badge" style="background:<?=$wdTypeColors[$r->type]??'#888'?>20;color:<?=$wdTypeColors[$r->type]??'#888'?>;border:1px solid <?=$wdTypeColors[$r->type]??'#888'?>33"><?=e($wdTypeLabels[$r->type]??$r->type)?></span></td>
      <td style="color:#f87171;font-weight:700"><?=money((float)$r->amount)?></td>
      <td><?=statusBadge($r->status)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=e($r->admin_notes??'—')?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y H:i',strtotime($r->created_at))?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=$r->processed_at?date('d M y',strtotime($r->processed_at)):'—'?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentWds): ?><tr><td colspan="8" style="text-align:center;padding:24px;color:var(--fg3)">No withdrawals in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── CASHBACK ──────────────────────────────────────────────────────────────────
elseif ($section === 'cashback'): ?>

<div class="kpi-row">
  <div class="kpi purple"><div class="kpi-label">Released (Period)</div><div class="kpi-val"><?=money($kpi['cashback_released'])?></div></div>
</div>

<!-- By service -->
<div class="donut-grid" style="margin-bottom:20px">
<?php foreach($cbByService as $r):
  $col=$svcColors[$r->service_type]??'#888';
?>
<div class="donut-card" style="border-color:<?=$col?>33">
  <div class="dc-lbl"><?=e($svcLabels[$r->service_type]??$r->service_type)?></div>
  <div class="dc-val" style="color:<?=$col?>"><?=money((float)$r->total)?></div>
  <div class="dc-sub"><?=number_format((int)$r->cnt)?> releases</div>
  <?=sparkBar((float)$r->total,max(1,$kpi['cashback_released']),$col)?>
</div>
<?php endforeach; ?>
</div>

<!-- Monthly cashback breakdown -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-calendar"></i> Monthly Cashback Summary (All Time)</h3></div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:600px">
    <tr><th>Period</th><th>Releases</th><th>Cashback Total</th><th>Level Income Generated</th><th>Avg per Release</th></tr>
    <?php foreach($cbMonthly as $r): ?>
    <tr>
      <td style="font-weight:600"><?=date('F Y',strtotime($r->release_year.'-'.$r->release_month.'-01'))?></td>
      <td style="color:var(--fg2)"><?=number_format((int)$r->cnt)?></td>
      <td style="color:#a78bfa;font-weight:700"><?=money((float)$r->total)?></td>
      <td style="color:#6c8cff"><?=money((float)$r->level_income)?></td>
      <td style="color:var(--fg3)"><?=money($r->cnt>0?(float)$r->total/(int)$r->cnt:0)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$cbMonthly): ?><tr><td colspan="5" style="text-align:center;padding:24px;color:var(--fg3)">No cashback data</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<!-- Recent releases -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-list"></i> Cashback Releases — Period (<?=count($recentCb)?>)</h3>
    <a href="?section=cashback&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=cashback" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:800px">
    <tr><th>#</th><th>User</th><th>Txn</th><th>Service</th><th>Amount</th><th>Level Income</th><th>Period</th><th>Released By</th><th>Date</th></tr>
    <?php foreach($recentCb as $r): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$r->id?></td>
      <td><div style="font-weight:600"><?=e($r->user_name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div></td>
      <td style="color:var(--fg3)">#<?=(int)$r->transaction_id?></td>
      <td><span class="svc-dot" style="background:<?=$svcColors[$r->service_type]??'#888'?>"></span><?=e($svcLabels[$r->service_type]??$r->service_type)?></td>
      <td style="color:#a78bfa;font-weight:700"><?=money((float)$r->amount)?></td>
      <td style="color:#6c8cff"><?=money((float)$r->level_income_total)?></td>
      <td style="color:var(--fg2)"><?=date('M Y',strtotime($r->release_year.'-'.$r->release_month.'-01'))?></td>
      <td style="font-size:12px;color:var(--fg3)"><?=e($r->released_by_name)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y',strtotime($r->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentCb): ?><tr><td colspan="9" style="text-align:center;padding:24px;color:var(--fg3)">No cashback releases in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── LEVELS ────────────────────────────────────────────────────────────────────
elseif ($section === 'levels'): ?>
<style>
.lvl-tab-bar{display:flex;gap:5px;flex-wrap:wrap;padding:10px;background:var(--card);border:1px solid var(--bor);border-radius:12px 12px 0 0;border-bottom:none}
.lvl-tab{display:inline-flex;flex-direction:column;align-items:center;justify-content:center;min-width:52px;padding:7px 10px;border-radius:8px;cursor:pointer;text-decoration:none;border:1px solid transparent;transition:var(--tr);gap:2px}
.lvl-tab .lt-num{font-size:14px;font-weight:800;line-height:1}
.lvl-tab .lt-cnt{font-size:10px;color:var(--fg3);line-height:1}
.lvl-tab:hover{background:var(--glass-hover)}
.lvl-tab.active{border-color:rgba(108,140,255,.35);background:rgba(108,140,255,.12)}
.lvl-tab.active .lt-num{color:#6c8cff}
.lvl-tab.active .lt-cnt{color:#6c8cff}
.lvl-tab-body{background:var(--card);border:1px solid var(--bor);border-radius:0 0 12px 12px;overflow:hidden}
.lvl-summary-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;margin-bottom:20px}
.lvl-req-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:16px 18px}
.lvl-req-card .lrc-head{display:flex;align-items:center;gap:10px;margin-bottom:12px}
.lvl-req-card .lrc-badge{width:36px;height:36px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-weight:800;font-size:15px;flex-shrink:0}
.lvl-req-card .lrc-row{display:flex;justify-content:space-between;font-size:12px;padding:5px 0;border-bottom:1px solid rgba(255,255,255,.04)}
.lvl-req-card .lrc-row:last-child{border-bottom:none}
.lvl-req-card .lrc-row span:first-child{color:var(--fg3)}
.lvl-req-card .lrc-row strong{color:var(--fg)}
</style>

<?php
$lvlMap=[];
foreach($levelDist as $r) $lvlMap[(int)$r->current_level]=$r;
$lvlReqMap=[];
foreach($levelReqs as $r) $lvlReqMap[(int)$r->level]=$r;
$maxLvlUsers=max(1,max(array_map(fn($r)=>(int)$r->cnt,$levelDist?:[['cnt'=>1]])));
// All levels that exist in either distribution or requirements (L0–L20)
$allLvlKeys = array_unique(array_merge(array_keys($lvlMap), array_keys($lvlReqMap)));
sort($allLvlKeys);
?>

<!-- ── KPI summary strip ── -->
<div class="kpi-row" style="margin-bottom:20px">
<?php foreach($levelDist as $r):
  $lv=(int)$r->current_level;
  $hue=$lv/max(1,max($allLvlKeys));
  $col='hsl('.round(240-$hue*200).',68%,62%)';
?>
  <div class="kpi" style="border-color:<?=$col?>40;padding:12px 14px;cursor:pointer" onclick="location.href='?section=levels&from=<?=e($from)?>&to=<?=e($to)?>&lvl=<?=$lv?>'">
    <div class="kpi-label">Level <?=$lv?></div>
    <div class="kpi-val" style="color:<?=$col?>;font-size:20px"><?=number_format((int)$r->cnt)?></div>
    <div class="kpi-sub"><?=(int)$r->active_cnt?> active · <?=money((float)$r->invested)?></div>
    <?=sparkBar((int)$r->cnt,$maxLvlUsers,$col)?>
  </div>
<?php endforeach; ?>
</div>

<!-- ── Distribution + Requirements table ── -->
<div class="rep-card" style="margin-bottom:24px">
  <div class="rep-card-head"><h3><i class="fa fa-table" style="color:var(--acc)"></i> Level Distribution &amp; Requirements</h3></div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:780px">
    <thead>
      <tr>
        <th>Level</th>
        <th>Users</th>
        <th>Active</th>
        <th>% of Network</th>
        <th>Distribution</th>
        <th>Total Invested</th>
        <th>Avg Invested</th>
        <th>Commission Wallet</th>
        <th>Min Direct Refs</th>
        <th>Min Volume</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($allLvlKeys as $lv):
      $r   = $lvlMap[$lv] ?? null;
      $req = $lvlReqMap[$lv] ?? null;
      $cnt = $r?(int)$r->cnt:0;
      $act = $r?(int)$r->active_cnt:0;
      $invested=(float)($r->invested??0);
      $wallet=(float)($r->wallet??0);
      $pct = $cnt?round($cnt/$maxLvlUsers*100):0;
      $netPct = $kpi['total_users']?round($cnt/$kpi['total_users']*100,1):0;
      $hue=$lv/max(1,max($allLvlKeys));
      $col='hsl('.round(240-$hue*200).',68%,62%)';
      $isActive = ($lv === $activeLvlTab);
    ?>
    <tr style="<?=$isActive?'background:rgba(108,140,255,.05);':''?>">
      <td>
        <a href="?section=levels&from=<?=e($from)?>&to=<?=e($to)?>&lvl=<?=$lv?>" style="display:inline-flex;align-items:center;gap:8px;text-decoration:none">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;background:<?=$col?>18;color:<?=$col?>;font-weight:800;font-size:13px;border:1.5px solid <?=$col?>40;flex-shrink:0"><?=$lv?></span>
          <span style="font-size:12px;color:var(--fg3)"><?=$req?e($req->description??''):'Unranked'?></span>
        </a>
      </td>
      <td><strong style="font-size:15px"><?=number_format($cnt)?></strong></td>
      <td style="color:#34d399"><?=number_format($act)?></td>
      <td style="color:var(--fg3)"><?=$netPct?>%</td>
      <td style="min-width:110px">
        <div class="bar-horiz"><div class="bar-horiz-fill" style="background:<?=$col?>;width:<?=$pct?>%"></div></div>
      </td>
      <td style="color:#34d399;font-weight:600"><?=money($invested)?></td>
      <td style="color:var(--fg2)"><?=money($cnt>0?$invested/$cnt:0)?></td>
      <td><?=money($wallet)?></td>
      <td style="color:var(--fg3)"><?=$req?number_format((int)$req->required_direct_refs):'—'?></td>
      <td style="color:var(--fg3)"><?=$req?money((float)$req->required_business_volume):'—'?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<!-- ── Level Tabs — clients per level ── -->
<div class="sect-title" style="margin-bottom:10px"><i class="fa fa-users" style="color:var(--acc)"></i> Clients by Level</div>

<!-- Tab bar -->
<div class="lvl-tab-bar">
<?php foreach($allLvlKeys as $lv):
  $cnt2 = $lvlDistMap[$lv] ?? 0;
  $hue2=$lv/max(1,max($allLvlKeys));
  $col2='hsl('.round(240-$hue2*200).',68%,62%)';
  $isAct2=($lv===$activeLvlTab);
?>
  <a href="?section=levels&from=<?=e($from)?>&to=<?=e($to)?>&lvl=<?=$lv?>" class="lvl-tab <?=$isAct2?'active':''?>" style="<?=$isAct2?'background:<?=$col2?>15;border-color:<?=$col2?>44':''?>">
    <span class="lt-num" style="color:<?=$isAct2?$col2:'var(--fg2)'?>"><?=$lv?></span>
    <span class="lt-cnt" style="color:<?=$isAct2?$col2:'var(--fg3)'?>"><?=number_format($cnt2)?></span>
  </a>
<?php endforeach; ?>
</div>

<!-- Tab body -->
<div class="lvl-tab-body">

  <!-- Tab header with filters -->
  <?php
  $hueAct=$activeLvlTab/max(1,max($allLvlKeys));
  $colAct='hsl('.round(240-$hueAct*200).',68%,62%)';
  $reqAct=$lvlReqMap[$activeLvlTab]??null;
  $distAct=$lvlDistMap[$activeLvlTab]??0;
  ?>
  <div class="rep-card-head" style="border-radius:0;flex-wrap:wrap;gap:10px;row-gap:10px">
    <div style="display:flex;align-items:center;gap:10px">
      <span style="display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:<?=$colAct?>18;color:<?=$colAct?>;font-weight:800;font-size:16px;border:2px solid <?=$colAct?>44"><?=$activeLvlTab?></span>
      <div>
        <h3 style="margin:0">Level <?=$activeLvlTab?> Clients<span style="font-weight:400;color:var(--fg3);font-size:13px;margin-left:8px"><?=number_format($lvlTotal)?> user<?=$lvlTotal!=1?'s':''?></span></h3>
        <?php if($reqAct): ?>
        <div style="font-size:11px;color:var(--fg3);margin-top:2px">
          Requires <?=number_format((int)$reqAct->required_direct_refs)?> direct refs · <?=money((float)$reqAct->required_business_volume)?> volume
          <?=$reqAct->description?' · <em>'.e($reqAct->description).'</em>':''?>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <!-- Filters -->
    <form method="GET" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="section" value="levels">
      <input type="hidden" name="from" value="<?=e($from)?>">
      <input type="hidden" name="to" value="<?=e($to)?>">
      <input type="hidden" name="lvl" value="<?=$activeLvlTab?>">
      <input type="text" name="lq" class="form-control" style="width:200px" placeholder="Search name / email…" value="<?=e($lvlTabSearch)?>">
      <select name="ls" class="form-control" style="width:130px">
        <option value="all" <?=$lvlTabStatus==='all'?'selected':''?>>All Status</option>
        <option value="active" <?=$lvlTabStatus==='active'?'selected':''?>>Active</option>
        <option value="pending" <?=$lvlTabStatus==='pending'?'selected':''?>>Pending</option>
        <option value="suspended" <?=$lvlTabStatus==='suspended'?'selected':''?>>Suspended</option>
      </select>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i></button>
      <?php if($lvlTabSearch||$lvlTabStatus!=='all'):?><a href="?section=levels&from=<?=e($from)?>&to=<?=e($to)?>&lvl=<?=$activeLvlTab?>" class="btn btn-sm btn-secondary">Clear</a><?php endif;?>
    </form>
  </div>

  <!-- Clients table -->
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:960px">
    <thead>
      <tr>
        <th>#</th>
        <th>Client</th>
        <th>Country</th>
        <th>KYC</th>
        <th>Status</th>
        <th>Referrer</th>
        <th>Direct Refs</th>
        <th>Active Invested</th>
        <th>Total Invested</th>
        <th>Total Earned</th>
        <th>Wallet</th>
        <th>CT Wallet</th>
        <th>Joined</th>
        <th>&nbsp;</th>
      </tr>
    </thead>
    <tbody>
    <?php if($lvlUsers): foreach($lvlUsers as $u): ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$u->id?></td>
      <td>
        <div style="font-weight:600"><?=e($u->full_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div>
        <?php if($u->phone): ?><div style="font-size:10px;color:var(--fg3)"><?=e($u->phone)?></div><?php endif; ?>
      </td>
      <td style="color:var(--fg2)"><?=e($u->country??'—')?></td>
      <td><?=statusBadge($u->kyc_status)?></td>
      <td><?=statusBadge($u->status)?></td>
      <td>
        <?php if($u->referrer_name && trim($u->referrer_name)): ?>
          <div style="font-size:12px;font-weight:500"><?=e(trim($u->referrer_name))?></div>
          <div style="font-size:10px;color:var(--fg3)"><?=e($u->referrer_email??'')?></div>
        <?php else: ?><span style="color:var(--fg3)">—</span><?php endif; ?>
      </td>
      <td style="color:#6c8cff;font-weight:700;text-align:center"><?=(int)$u->direct_refs?></td>
      <td style="color:#34d399;font-weight:600"><?=money((float)$u->active_invested)?></td>
      <td style="color:#34d399"><?=money((float)$u->total_invested)?></td>
      <td style="color:#f59e0b"><?=money((float)$u->total_earned)?></td>
      <td><?=money((float)$u->wallet_balance)?></td>
      <td style="color:#a78bfa"><?=money((float)($u->withdrawal_wallet??0))?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y',strtotime($u->created_at))?></td>
      <td>
        <a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px" title="View full profile"><i class="fa fa-eye"></i></a>
      </td>
    </tr>
    <?php endforeach; else: ?>
    <tr><td colspan="14" style="text-align:center;padding:32px;color:var(--fg3)"><i class="fa fa-users" style="font-size:24px;display:block;margin-bottom:8px;opacity:.3"></i>No clients at Level <?=$activeLvlTab?><?=$lvlTabSearch?' matching your search':''?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>

  <!-- Pagination -->
  <?php if($lvlPages > 1): ?>
  <div style="padding:12px 16px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;border-top:1px solid var(--bor)">
    <span style="font-size:12px;color:var(--fg3);margin-right:6px"><?=number_format($lvlTotal)?> total</span>
    <?php for($p=1;$p<=$lvlPages;$p++): ?>
    <a href="?section=levels&from=<?=e($from)?>&to=<?=e($to)?>&lvl=<?=$activeLvlTab?>&lq=<?=urlencode($lvlTabSearch)?>&ls=<?=e($lvlTabStatus)?>&lp=<?=$p?>"
       class="btn btn-sm <?=$p===$lvlPage?'btn-primary':'btn-secondary'?>" style="min-width:32px;justify-content:center"><?=$p?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>

</div><!-- end lvl-tab-body -->

<!-- Recent promotions accordion -->
<div class="rep-card" style="margin-top:20px">
  <div class="rep-card-head" style="cursor:pointer" onclick="var b=document.getElementById('promo-body');b.style.display=b.style.display==='none'?'block':'none'">
    <h3><i class="fa fa-arrow-trend-up"></i> Recent Level Promotions — Period (<?=count($recentPromotions)?>)</h3>
    <span style="color:var(--fg3);font-size:12px"><i class="fa fa-chevron-down"></i> toggle</span>
  </div>
  <div id="promo-body" style="display:none;overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:600px">
    <thead><tr><th>User</th><th>Email</th><th>From</th><th>To</th><th>Reason</th><th>Promoted At</th></tr></thead>
    <tbody>
    <?php foreach($recentPromotions as $r): ?>
    <tr>
      <td style="font-weight:600"><?=e($r->user_name)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></td>
      <td><span class="badge badge-secondary">L<?=(int)$r->from_level?></span></td>
      <td><span class="badge badge-success">L<?=(int)$r->to_level?></span></td>
      <td style="font-size:12px;color:var(--fg2)"><?=e($r->reason??'—')?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y H:i',strtotime($r->promoted_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentPromotions): ?><tr><td colspan="6" style="text-align:center;padding:20px;color:var(--fg3)">No promotions in this period</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── NETWORK ───────────────────────────────────────────────────────────────────
elseif ($section === 'network'): ?>

<div class="kpi-row">
  <div class="kpi blue"><div class="kpi-label">Total Users</div><div class="kpi-val"><?=$kpi['total_users']?></div><div class="kpi-sub"><?=$kpi['active_users']?> active</div></div>
  <div class="kpi orange"><div class="kpi-label">Without Referrer</div><div class="kpi-val"><?=number_format((int)$orphanUsers)?></div><div class="kpi-sub">No upline (except root)</div></div>
  <div class="kpi green"><div class="kpi-label">Avg Direct Refs</div><div class="kpi-val"><?=round((float)($avgDepth??0),1)?></div><div class="kpi-sub">Per referring user</div></div>
</div>

<!-- Network monthly growth -->
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head"><h3><i class="fa fa-chart-column"></i> New Referrals per Month (12 months)</h3></div>
  <div style="padding:18px;overflow-x:auto">
    <?php
    $ngMax=max(1,max(array_map(fn($r)=>(int)$r->cnt,$netGrowth?:[['cnt'=>1]])));
    ?>
    <div style="display:flex;align-items:flex-end;gap:8px;height:120px;min-width:450px">
    <?php foreach($netGrowth as $r):
      $pct=round($r->cnt/$ngMax*100);
      $lbl=date('M y',strtotime($r->ym.'-01'));
    ?>
      <div style="flex:1;min-width:28px;display:flex;flex-direction:column;align-items:center;height:100%" title="<?=e($lbl)?>: <?=$r->cnt?> referrals">
        <div style="font-size:9px;color:var(--fg3);margin-bottom:3px"><?=$r->cnt?></div>
        <div style="width:100%;background:#f59e0b;border-radius:4px 4px 0 0;height:<?=$pct?>%;min-height:4px"></div>
        <div style="font-size:9px;color:var(--fg3);margin-top:4px;writing-mode:vertical-rl;transform:rotate(180deg)"><?=e($lbl)?></div>
      </div>
    <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- Top Referrers -->
<div class="rep-card">
  <div class="rep-card-head"><h3><i class="fa fa-sitemap"></i> Top Network Builders</h3></div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:700px">
    <tr><th>Rank</th><th>User</th><th>Level</th><th>Direct Refs</th><th>Team Volume</th><th>Actions</th></tr>
    <?php foreach($topReferrers as $i=>$u): ?>
    <tr>
      <td><strong style="color:<?=$i<3?'#f59e0b':'var(--fg2)'?>">#<?=($i+1)?></strong></td>
      <td><div style="font-weight:600"><?=e($u->name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="font-weight:700;color:#6c8cff"><?=number_format((int)$u->direct_refs)?></td>
      <td style="color:#34d399"><?=money((float)$u->team_volume)?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$topReferrers): ?><tr><td colspan="6" style="text-align:center;padding:24px;color:var(--fg3)">No referral data</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── COPY TRADING ──────────────────────────────────────────────────────────────
elseif ($section === 'ct'): ?>

<div class="kpi-row">
  <div class="kpi blue"><div class="kpi-label">Total Accounts</div><div class="kpi-val"><?=number_format($ctStats['total'])?></div><div class="kpi-sub"><?=$ctStats['active']?> active · <?=$ctStats['closed']?> closed</div></div>
  <div class="kpi green"><div class="kpi-label">Total Equity</div><div class="kpi-val"><?=money($ctStats['total_equity'])?></div><div class="kpi-sub">Active accounts</div></div>
  <div class="kpi orange"><div class="kpi-label">Total Deposit</div><div class="kpi-val"><?=money($ctStats['total_deposit'])?></div><div class="kpi-sub">&nbsp;</div></div>
  <div class="kpi purple"><div class="kpi-label">Total Profit</div><div class="kpi-val"><?=money($ctStats['total_profit'])?></div><div class="kpi-sub">Equity − Initial</div></div>
  <div class="kpi red"><div class="kpi-label">Total Withdrawn</div><div class="kpi-val"><?=money($ctStats['total_withdrawn'])?></div><div class="kpi-sub">All accounts</div></div>
  <div class="kpi"><div class="kpi-label">Avg Equity</div><div class="kpi-val"><?=money($ctStats['avg_equity'])?></div><div class="kpi-sub">Per active account</div></div>
</div>

<!-- CT Accounts table -->
<div class="rep-card">
  <div class="rep-card-head">
    <h3><i class="fa fa-chart-line"></i> Copy Trading Accounts — Period (<?=count($ctAccounts)?>)</h3>
    <div style="display:flex;gap:8px">
      <a href="ct_masters.php" class="btn btn-sm btn-secondary"><i class="fa fa-users"></i> CT Masters</a>
      <a href="?section=ct&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=ct" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
    </div>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:950px">
    <tr><th>#</th><th>User</th><th>MT5 Login</th><th>Initial Deposit</th><th>Current Equity</th><th>Profit</th><th>Max Withdrawable</th><th>Withdrawn</th><th>Status</th><th>Last Synced</th><th>Created</th></tr>
    <?php foreach($ctAccounts as $r):
      $profit=(float)$r->profit;
      $profitColor=$profit>=0?'#34d399':'#f87171';
    ?>
    <tr>
      <td style="color:var(--fg3)"><?=(int)$r->id?></td>
      <td><div style="font-weight:600"><?=e($r->user_name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?></div></td>
      <td style="font-family:monospace;color:#6c8cff"><?=(int)$r->mt5_login?></td>
      <td><?=money((float)$r->initial_deposit)?></td>
      <td style="font-weight:700"><?=money((float)$r->current_equity)?></td>
      <td style="color:<?=$profitColor?>;font-weight:700"><?=$profit>=0?'+':''?><?=money($profit)?></td>
      <td style="color:#f59e0b"><?=money((float)$r->max_withdrawable)?></td>
      <td style="color:#f87171"><?=money((float)$r->total_withdrawn)?></td>
      <td><?=statusBadge($r->status)?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=$r->last_synced_at?date('d M y H:i',strtotime($r->last_synced_at)):'—'?></td>
      <td style="font-size:11px;color:var(--fg3)"><?=date('d M y',strtotime($r->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$ctAccounts): ?><tr><td colspan="11" style="text-align:center;padding:24px;color:var(--fg3)">No CT accounts in this period</td></tr><?php endif; ?>
  </table>
  </div>
</div>

<?php // ═══════════════════════════════════════════════════════════════════════
// ── TOP PERFORMERS ────────────────────────────────────────────────────────────
elseif ($section === 'top'): ?>

<div class="sect-title"><i class="fa fa-trophy" style="color:#f59e0b"></i> Top Investors (All Time)</div>
<div class="rep-card" style="margin-bottom:20px">
  <div class="rep-card-head">
    <h3>Ranked by Total Invested</h3>
    <a href="?section=top&from=<?=e($from)?>&to=<?=e($to)?>&export_csv=top" class="btn btn-sm" style="color:#34d399;background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2)"><i class="fa fa-file-csv"></i> CSV</a>
  </div>
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:900px">
    <tr><th>Rank</th><th>User</th><th>Level</th><th>Total Invested</th><th>Wallet</th><th>CT Wallet</th><th>Direct Refs</th><th>Total Earned</th><th>Total Withdrawn</th><th>&nbsp;</th></tr>
    <?php foreach($topInvestors as $i=>$u): ?>
    <tr>
      <td>
        <?php if($i===0): ?><span style="font-size:20px">🥇</span>
        <?php elseif($i===1): ?><span style="font-size:20px">🥈</span>
        <?php elseif($i===2): ?><span style="font-size:20px">🥉</span>
        <?php else: ?><strong style="color:var(--fg3)">#<?=($i+1)?></strong><?php endif; ?>
      </td>
      <td><div style="font-weight:600"><?=e($u->name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="color:#34d399;font-weight:800;font-size:15px"><?=money((float)$u->total_invested)?></td>
      <td><?=money((float)$u->wallet_balance)?></td>
      <td style="color:#a78bfa"><?=money((float)$u->ct_wallet)?></td>
      <td style="color:#6c8cff"><?=number_format((int)$u->direct_refs)?></td>
      <td style="color:#f59e0b"><?=money((float)$u->total_earned)?></td>
      <td style="color:#f87171"><?=money((float)$u->total_withdrawn)?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<div class="sect-title"><i class="fa fa-coins" style="color:#34d399"></i> Top Commission Earners (All Time)</div>
<div class="rep-card" style="margin-bottom:20px">
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:900px">
    <tr><th>Rank</th><th>User</th><th>Level</th><th>Total Earned</th><th>Direct</th><th>Level</th><th>Booster</th><th>Matching</th><th>Cashback</th><th>&nbsp;</th></tr>
    <?php foreach($topEarners2 as $i=>$u): ?>
    <tr>
      <td><strong style="color:<?=$i<3?'#f59e0b':'var(--fg2)'?>">#<?=($i+1)?></strong></td>
      <td><div style="font-weight:600"><?=e($u->name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="color:#34d399;font-weight:800"><?=money((float)$u->total_earned)?></td>
      <td style="color:#34d399"><?=money((float)$u->direct_earned)?></td>
      <td style="color:#6c8cff"><?=money((float)$u->level_earned)?></td>
      <td style="color:#f59e0b"><?=money((float)$u->booster_earned)?></td>
      <td style="color:#a78bfa"><?=money((float)$u->matching_earned)?></td>
      <td style="color:#94a3b8"><?=money((float)$u->cashback_earned)?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<div class="sect-title"><i class="fa fa-upload" style="color:#f87171"></i> Top Withdrawers (All Time)</div>
<div class="rep-card">
  <div style="overflow-x:auto">
  <table class="tbl" style="width:100%;min-width:600px">
    <tr><th>Rank</th><th>User</th><th>Level</th><th>Total Withdrawn</th><th>Count</th><th>Avg</th><th>&nbsp;</th></tr>
    <?php foreach($topWithdrawers as $i=>$u): ?>
    <tr>
      <td><strong style="color:<?=$i<3?'#f59e0b':'var(--fg2)'?>">#<?=($i+1)?></strong></td>
      <td><div style="font-weight:600"><?=e($u->name)?></div><div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="color:#f87171;font-weight:800"><?=money((float)$u->total)?></td>
      <td style="color:var(--fg2)"><?=number_format((int)$u->count)?></td>
      <td style="color:var(--fg3)"><?=money($u->count>0?(float)$u->total/(int)$u->count:0)?></td>
      <td><a href="user_view.php?id=<?=(int)$u->id?>" class="btn btn-sm btn-secondary" style="font-size:11px">View</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>

<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
