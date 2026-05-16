<?php
/**
 * PrimeX — User-Facing API
 * Endpoint: /primex/api/user.php
 *
 * Requires: CRM client session ($_SESSION['crm_client_id'])
 * Returns:  JSON
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once dirname(__DIR__).'/user/_auth.php';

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

$user   = require_px_user();
$userId = (int)$user->id;

// Refresh rank every API call
RankService::computeAndSave($userId);
$user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$userId]);

$action = trim($_GET['action'] ?? $_POST['action'] ?? '');

switch ($action) {

    // ── Dashboard ────────────────────────────────────────────────────────
    case 'get_dashboard':
        $dashboard = DistributionService::getUserDashboard($userId);
        $rankDefs  = pxRows("SELECT * FROM rank_definitions ORDER BY rank_level ASC");
        jsonOut(['success'=>true, 'profile'=>$dashboard, 'rank_definitions'=>$rankDefs]);

    // ── My referrals ─────────────────────────────────────────────────────
    case 'get_referrals':
        $refs = RankService::getDirectReferrals($userId);
        jsonOut(['success'=>true, 'referrals'=>$refs]);

    // ── Income history ────────────────────────────────────────────────────
    case 'get_income_history':
        $page    = max(1,(int)($_GET['page']??1));
        $perPage = 20;
        $offset  = ($page-1)*$perPage;
        $total   = (int)pxVal("SELECT COUNT(*) FROM rank_income_payouts WHERE recipient_id=?", [$userId]);
        $history = pxRows("SELECT p.*, u.first_name, u.last_name, u.email
                           FROM rank_income_payouts p
                           JOIN rank_user_profiles u ON u.id=p.trader_id
                           WHERE p.recipient_id=? ORDER BY p.created_at DESC LIMIT $perPage OFFSET $offset", [$userId]);
        jsonOut(['success'=>true, 'history'=>$history, 'total'=>$total, 'page'=>$page]);

    // ── Direct commissions ────────────────────────────────────────────────
    case 'get_direct_commissions':
        $comms = pxRows("SELECT dc.*, u.first_name, u.last_name, u.email
                          FROM rank_direct_commissions dc
                          JOIN rank_user_profiles u ON u.id=dc.referee_id
                          WHERE dc.referrer_id=? ORDER BY dc.paid_at DESC", [$userId]);
        jsonOut(['success'=>true, 'commissions'=>$comms]);

    // ── Upline chain / rank tree ──────────────────────────────────────────
    case 'get_rank_tree':
        $chain = RankService::getUplineChain($userId, PX_MAX_RANK);
        jsonOut(['success'=>true, 'upline_chain'=>$chain]);

    // ── MT5 rank account ─────────────────────────────────────────────────
    case 'get_rank_account':
        $acc = pxRow("SELECT * FROM rank_mt5_accounts WHERE user_id=?", [$userId]);
        if (!$acc) jsonOut(['success'=>true, 'account'=>null]);
        $mt5 = mt5Get('/api/accounts/'.$acc->mt5_login);
        jsonOut(['success'=>true, 'account'=>array_merge((array)$acc, $mt5)]);

    // ── Open MT5 rank account ─────────────────────────────────────────────
    case 'open_rank_account':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $existing = pxRow("SELECT id FROM rank_mt5_accounts WHERE user_id=?", [$userId]);
        if ($existing) jsonErr('You already have a rank account.');
        if (!$user->is_active) jsonErr('Account is inactive.');

        $accountTypeId = (int)pxSetting('mt5_account_type_id','0');
        $crmClient = $user->crm_client_id
            ? crmRow("SELECT * FROM crm_clients WHERE id=?", [$user->crm_client_id])
            : null;
        if (!$crmClient) jsonErr('CRM profile not found.', 404);

        $res = mt5Post('/api/accounts/create', [
            'client_id'       => $crmClient->id,
            'account_type_id' => $accountTypeId ?: null,
            'leverage'        => 100,
            'currency'        => 'USD',
            'comment'         => 'PrimeX Rank Account',
        ]);
        if (empty($res['success']) || empty($res['login'])) {
            jsonErr('MT5 account creation failed: '.($res['error']??'Unknown'));
        }
        pxExec("INSERT INTO rank_mt5_accounts (user_id,mt5_login,account_type_id) VALUES (?,?,?)",
            [$userId, (string)$res['login'], $accountTypeId?:null]);
        jsonOut(['success'=>true, 'account'=>['mt5_login'=>$res['login'],'password'=>$res['password']??null,'platform'=>'MT5']]);

    // ── Request withdrawal ────────────────────────────────────────────────
    case 'request_withdrawal':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('POST required.');
        $input  = json_decode(file_get_contents('php://input'), true) ?? [];
        $amount = (float)($input['amount'] ?? $_POST['amount'] ?? 0);
        $result = DistributionService::processWithdrawal($userId, $amount);
        jsonOut(array_merge(['success'=>$result['success']], $result));

    // ── Notifications ─────────────────────────────────────────────────────
    case 'get_notifications':
        $notifs = pxRows("SELECT * FROM px_notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 30", [$userId]);
        pxAffect("UPDATE px_notifications SET is_read=1 WHERE user_id=?", [$userId]);
        jsonOut(['success'=>true, 'notifications'=>$notifs]);

    default:
        jsonErr('Unknown action: '.$action, 400);
}
