<?php
/**
 * PrimeX — Admin-Facing API
 * Endpoint: /primex/api/admin.php
 *
 * Requires: valid PrimeX admin session (px_admin_id or crm_admin_id)
 * Returns:  JSON
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once dirname(__DIR__).'/admin/_auth.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function jsonErr(string $msg, int $code = 400): void {
    jsonOut(['success'=>false,'error'=>$msg], $code);
}

$admin  = require_px_admin();
$action = trim($_GET['action'] ?? $_POST['action'] ?? '');
$input  = json_decode(file_get_contents('php://input'), true) ?? [];

// Helper to merge POST + JSON body
function param(string $key, mixed $default = null): mixed {
    global $input;
    return $input[$key] ?? $_POST[$key] ?? $_GET[$key] ?? $default;
}

switch ($action) {

    // ── Dashboard stats ───────────────────────────────────────────────────
    case 'get_dashboard_stats':
        $stats = [
            'total_users'           => (int)pxVal("SELECT COUNT(*) FROM rank_user_profiles"),
            'active_users'          => (int)pxVal("SELECT COUNT(*) FROM rank_user_profiles WHERE is_active=1"),
            'total_distributed'     => (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM rank_profit_distributions WHERE status='distributed'"),
            'pending_distributions' => (int)pxVal("SELECT COUNT(*) FROM rank_profit_distributions WHERE status='pending'"),
            'pending_withdrawals'   => (int)pxVal("SELECT COUNT(*) FROM rank_withdrawals WHERE status='pending'"),
            'total_wallet_balance'  => (float)pxVal("SELECT COALESCE(SUM(withdrawal_wallet),0) FROM rank_user_profiles"),
            'rank_distribution'     => pxRows("SELECT rank_level, COUNT(*) as cnt FROM rank_user_profiles GROUP BY rank_level ORDER BY rank_level"),
        ];
        jsonOut(['success'=>true, 'stats'=>$stats]);

    // ── Users ─────────────────────────────────────────────────────────────
    case 'list_users':
        $page    = max(1,(int)param('page',1));
        $perPage = (int)param('per_page',20);
        $perPage = min(100,$perPage);
        $offset  = ($page-1)*$perPage;
        $search  = trim(param('search',''));
        $rank    = param('rank');

        $where = '1=1';
        $params = [];
        if ($search !== '') {
            $where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
            $like   = "%$search%";
            $params = array_merge($params, [$like,$like,$like]);
        }
        if ($rank !== null && $rank !== '') {
            $where .= " AND u.rank_level=?";
            $params[] = (int)$rank;
        }

        $total = (int)pxVal("SELECT COUNT(*) FROM rank_user_profiles u WHERE $where", $params);
        $users = pxRows("SELECT u.*, (SELECT COUNT(*) FROM rank_referral_links r WHERE r.referrer_id=u.id) as direct_refs
                          FROM rank_user_profiles u WHERE $where ORDER BY u.created_at DESC LIMIT $perPage OFFSET $offset", $params);
        jsonOut(['success'=>true,'users'=>$users,'total'=>$total,'page'=>$page,'per_page'=>$perPage]);

    // ── Single user ───────────────────────────────────────────────────────
    case 'get_user_detail':
        $userId = (int)param('user_id',0);
        if (!$userId) jsonErr('user_id required.');
        $user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$userId]);
        if (!$user) jsonErr('User not found.', 404);

        $upline  = RankService::getUplineChain($userId, PX_MAX_RANK);
        $refs    = RankService::getDirectReferrals($userId);
        $mt5acc  = pxRow("SELECT * FROM rank_mt5_accounts WHERE user_id=?", [$userId]);
        $dists   = pxRows("SELECT * FROM rank_profit_distributions WHERE user_id=? ORDER BY created_at DESC LIMIT 20", [$userId]);
        $payouts = pxRows("SELECT p.*, u2.first_name, u2.last_name FROM rank_income_payouts p
                           JOIN rank_user_profiles u2 ON u2.id=p.trader_id
                           WHERE p.recipient_id=? ORDER BY p.created_at DESC LIMIT 20", [$userId]);
        jsonOut(['success'=>true,'user'=>$user,'upline'=>$upline,'referrals'=>$refs,
                 'mt5_account'=>$mt5acc,'distributions'=>$dists,'income_payouts'=>$payouts]);

    // ── Distributions ─────────────────────────────────────────────────────
    case 'list_distributions':
        $page   = max(1,(int)param('page',1));
        $pPg    = 20;
        $offset = ($page-1)*$pPg;
        $status = param('status','');
        $where  = $status ? "WHERE status=?" : "WHERE 1=1";
        $params = $status ? [$status] : [];
        $total  = (int)pxVal("SELECT COUNT(*) FROM rank_profit_distributions $where", $params);
        $dists  = pxRows("SELECT d.*, u.first_name, u.last_name, u.email
                           FROM rank_profit_distributions d
                           JOIN rank_user_profiles u ON u.id=d.user_id
                           $where ORDER BY d.created_at DESC LIMIT $pPg OFFSET $offset", $params);
        jsonOut(['success'=>true,'distributions'=>$dists,'total'=>$total,'page'=>$page]);

    case 'create_distribution':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $userId = (int)param('user_id',0);
        $amount = (float)param('amount',0);
        $notes  = trim(param('notes',''));
        if (!$userId || $amount <= 0) jsonErr('user_id and positive amount required.');
        $user = pxRow("SELECT id,is_active FROM rank_user_profiles WHERE id=?", [$userId]);
        if (!$user) jsonErr('User not found.',404);
        if (!$user->is_active) jsonErr('User is inactive.');

        $id = pxExec("INSERT INTO rank_profit_distributions (user_id,profit_amount,status,notes,created_by) VALUES (?,?,'pending',?,?)",
               [$userId,$amount,$notes,$admin->id]);
        AuditLogger::log('create_distribution', ['distribution_id'=>$id,'user_id'=>$userId,'amount'=>$amount], $admin->id);
        jsonOut(['success'=>true,'distribution_id'=>$id]);

    case 'approve_distribution':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $distId = (int)param('distribution_id',0);
        if (!$distId) jsonErr('distribution_id required.');
        $dist = pxRow("SELECT * FROM rank_profit_distributions WHERE id=?", [$distId]);
        if (!$dist) jsonErr('Distribution not found.',404);
        if ($dist->status !== 'pending') jsonErr("Distribution is already {$dist->status}.");

        // Must set to 'approved' before distribute() will process it
        pxAffect("UPDATE rank_profit_distributions SET status='approved',approved_by=?,updated_at=NOW() WHERE id=?",
            [$admin->id, $distId]);
        try {
            $payouts = DistributionService::distribute($distId);
        } catch (\Throwable $e) {
            pxAffect("UPDATE rank_profit_distributions SET status='pending',approved_by=NULL WHERE id=?", [$distId]);
            jsonErr('Distribution cascade failed: '.$e->getMessage(), 500);
        }
        AuditLogger::log('approve_distribution', ['distribution_id'=>$distId,'payouts'=>count($payouts)], $admin->id);
        jsonOut(['success'=>true,'payouts'=>$payouts]);

    case 'reject_distribution':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $distId = (int)param('distribution_id',0);
        $reason = trim(param('reason',''));
        if (!$distId) jsonErr('distribution_id required.');
        $dist = pxRow("SELECT status FROM rank_profit_distributions WHERE id=?", [$distId]);
        if (!$dist) jsonErr('Not found.',404);
        if ($dist->status !== 'pending') jsonErr("Already {$dist->status}.");
        pxAffect("UPDATE rank_profit_distributions SET status='rejected',approved_by=?,rejection_reason=?,updated_at=NOW() WHERE id=?",
            [$admin->id, $reason, $distId]);
        AuditLogger::log('reject_distribution', ['distribution_id'=>$distId,'reason'=>$reason], $admin->id);
        jsonOut(['success'=>true]);

    // ── Income / Rank levels ──────────────────────────────────────────────
    case 'get_income_levels':
        $levels = pxRows("SELECT * FROM rank_definitions ORDER BY rank_level ASC");
        jsonOut(['success'=>true,'levels'=>$levels]);

    case 'update_income_levels':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $levels = param('levels', []);
        if (empty($levels) || !is_array($levels)) jsonErr('levels array required.');
        foreach ($levels as $lvl) {
            $rankLevel  = (int)($lvl['rank_level']??0);
            $pct        = (float)($lvl['commission_pct']??0);
            $minRefs    = (int)($lvl['direct_refs_required']??$lvl['min_direct_refs']??0);
            $minDeposit = (float)($lvl['min_deposit']??0);
            if (!$rankLevel) continue;
            pxAffect("UPDATE rank_definitions SET commission_pct=?,direct_refs_required=?,min_deposit=? WHERE rank_level=?",
                   [$pct,$minRefs,$minDeposit,$rankLevel]);
        }
        pxAudit($admin->id,'update_income_levels','');
        jsonOut(['success'=>true]);

    // ── User actions ──────────────────────────────────────────────────────
    case 'deactivate_user':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $userId = (int)param('user_id',0);
        $reason = trim(param('reason',''));
        if (!$userId) jsonErr('user_id required.');
        pxAffect("UPDATE rank_user_profiles SET is_active=0,deactivated_at=NOW(),deactivation_reason=? WHERE id=?", [$reason,$userId]);
        AuditLogger::log('deactivate_user', ['user_id'=>$userId,'reason'=>$reason], $admin->id);
        jsonOut(['success'=>true]);

    case 'reactivate_user':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $userId = (int)param('user_id',0);
        if (!$userId) jsonErr('user_id required.');
        pxAffect("UPDATE rank_user_profiles SET is_active=1,deactivated_at=NULL,deactivation_reason=NULL WHERE id=?", [$userId]);
        AuditLogger::log('reactivate_user', ['user_id'=>$userId], $admin->id);
        jsonOut(['success'=>true]);

    case 'set_initial_deposit':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $userId  = (int)param('user_id',0);
        $deposit = (float)param('amount',0);
        if (!$userId || $deposit <= 0) jsonErr('user_id and positive amount required.');
        pxAffect("UPDATE rank_user_profiles SET initial_deposit=? WHERE id=?", [$deposit,$userId]);
        RankService::computeAndSave($userId);
        AuditLogger::log('set_initial_deposit', ['user_id'=>$userId,'amount'=>$deposit], $admin->id);
        jsonOut(['success'=>true]);

    // ── Rank refresh ──────────────────────────────────────────────────────
    case 'run_rank_refresh':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $result = RankService::refreshAll(8);
        AuditLogger::log('run_rank_refresh', ['passes'=>$result['passes'],'updated'=>$result['users_updated']], $admin->id);
        jsonOut(['success'=>true,'result'=>$result]);

    // ── Withdrawals ───────────────────────────────────────────────────────
    case 'list_withdrawals':
        $page   = max(1,(int)param('page',1));
        $pPg    = 20;
        $offset = ($page-1)*$pPg;
        $status = param('status','');
        $where  = $status !== '' ? "WHERE w.status=?" : "WHERE 1=1";
        $params = $status !== '' ? [$status] : [];
        $total  = (int)pxVal("SELECT COUNT(*) FROM rank_withdrawals w $where", $params);
        $rows   = pxRows("SELECT w.*, u.first_name, u.last_name, u.email
                           FROM rank_withdrawals w
                           JOIN rank_user_profiles u ON u.id=w.user_id
                           $where ORDER BY w.created_at DESC LIMIT $pPg OFFSET $offset", $params);
        jsonOut(['success'=>true,'withdrawals'=>$rows,'total'=>$total,'page'=>$page]);

    case 'approve_withdrawal':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $wdId = (int)param('withdrawal_id',0);
        if (!$wdId) jsonErr('withdrawal_id required.');
        $wd = pxRow("SELECT * FROM rank_withdrawals WHERE id=?", [$wdId]);
        if (!$wd) jsonErr('Not found.',404);
        if ($wd->status !== 'pending') jsonErr("Already {$wd->status}.");
        pxExec("UPDATE rank_withdrawals SET status='approved',processed_at=NOW() WHERE id=?", [$wdId]);
        AuditLogger::log('approve_withdrawal', ['withdrawal_id'=>$wdId,'amount'=>$wd->amount], $admin->id);
        jsonOut(['success'=>true]);

    case 'reject_withdrawal':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $wdId   = (int)param('withdrawal_id',0);
        $reason = trim(param('reason',''));
        if (!$wdId) jsonErr('withdrawal_id required.');
        $wd = pxRow("SELECT * FROM rank_withdrawals WHERE id=?", [$wdId]);
        if (!$wd) jsonErr('Not found.',404);
        if ($wd->status !== 'pending') jsonErr("Already {$wd->status}.");
        // Refund wallet
        pxAffect("UPDATE rank_user_profiles SET withdrawal_wallet=withdrawal_wallet+?,total_withdrawn=total_withdrawn-? WHERE id=?", [$wd->amount,$wd->amount,$wd->user_id]);
        pxAffect("UPDATE rank_withdrawals SET status='rejected',processed_at=NOW(),notes=? WHERE id=?", [$reason,$wdId]);
        AuditLogger::log('reject_withdrawal', ['withdrawal_id'=>$wdId,'refunded'=>$wd->amount], $admin->id);
        jsonOut(['success'=>true]);

    // ── Settings ──────────────────────────────────────────────────────────
    case 'get_settings':
        $settings = pxRows("SELECT * FROM px_settings ORDER BY setting_key ASC");
        jsonOut(['success'=>true,'settings'=>$settings]);

    case 'update_settings':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $settings = param('settings',[]);
        if (!is_array($settings)) jsonErr('settings object required.');
        foreach ($settings as $key => $value) {
            pxSettingSet(trim($key), (string)$value);
        }
        AuditLogger::log('update_settings', ['keys'=>array_keys($settings)], $admin->id);
        jsonOut(['success'=>true]);

    // ── Audit log ─────────────────────────────────────────────────────────
    case 'get_audit_log':
        $page   = max(1,(int)param('page',1));
        $pPg    = 50;
        $offset = ($page-1)*$pPg;
        $filter = trim(param('action_filter',''));
        $where  = $filter ? "WHERE a.action=?" : "WHERE 1=1";
        $params = $filter ? [$filter] : [];
        $total  = (int)pxVal("SELECT COUNT(*) FROM px_audit_log a $where", $params);
        $rows   = pxRows("SELECT a.*, adm.name as admin_username
                           FROM px_audit_log a
                           LEFT JOIN px_admins adm ON adm.id=a.admin_id
                           $where ORDER BY a.created_at DESC LIMIT $pPg OFFSET $offset", $params);
        jsonOut(['success'=>true,'rows'=>$rows,'total'=>$total,'page'=>$page]);

    default:
        jsonErr('Unknown action: '.$action, 400);
}
