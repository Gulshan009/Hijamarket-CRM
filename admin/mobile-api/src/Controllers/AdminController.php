<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Admin/staff endpoints. Mirrors the approval logic of the web admin portal:
 * approving a deposit/withdrawal posts the real balance op to MT5WebAPI, then
 * stamps the CRM record.
 */
final class AdminController
{
    /** GET /v1/admin/overview */
    public static function overview(Request $req): void
    {
        $clients   = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE is_demo=0")->c ?? 0);
        $activeCl  = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE status='active' AND is_demo=0")->c ?? 0);
        $ibs       = (int)(\dbRow("SELECT COUNT(*) c FROM crm_ibs WHERE is_demo=0")->c ?? 0);
        $leads     = (int)(\dbRow("SELECT COUNT(*) c FROM crm_leads")->c ?? 0);

        $pendDep   = \dbRow("SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM crm_deposits   WHERE status='pending'");
        $pendWd    = \dbRow("SELECT COUNT(*) c, COALESCE(SUM(amount),0) s FROM crm_withdrawals WHERE status='pending'");
        $pendKyc   = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE kyc_status='pending'")->c ?? 0);
        $openTk    = (int)(\dbRow("SELECT COUNT(*) c FROM crm_tickets WHERE status IN ('open','in_progress')")->c ?? 0);

        $depToday  = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_deposits   WHERE status='approved' AND DATE(processed_at)=CURDATE()")->s ?? 0);
        $wdToday   = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_withdrawals WHERE status='approved' AND DATE(processed_at)=CURDATE()")->s ?? 0);

        Response::ok([
            'counts' => [
                'clients'        => $clients,
                'active_clients' => $activeCl,
                'ibs'            => $ibs,
                'leads'          => $leads,
            ],
            'pending' => [
                'deposits'       => ['count' => (int)$pendDep->c, 'amount' => (float)$pendDep->s],
                'withdrawals'    => ['count' => (int)$pendWd->c,  'amount' => (float)$pendWd->s],
                'kyc'            => $pendKyc,
                'open_tickets'   => $openTk,
            ],
            'today' => [
                'deposits'    => round($depToday, 2),
                'withdrawals' => round($wdToday, 2),
                'net'         => round($depToday - $wdToday, 2),
            ],
        ]);
    }

    /** GET /v1/admin/clients?q=&limit= */
    public static function clients(Request $req): void
    {
        $q     = $req->str('q');
        $limit = min(200, max(10, $req->int('limit', 50)));
        $where = "is_demo=0";
        $args  = [];
        if ($q !== '') {
            $where .= " AND (email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR phone LIKE ? OR mt5_login LIKE ?)";
            $like  = "%$q%";
            $args  = [$like, $like, $like, $like, $like];
        }
        $rows = \dbRows(
            "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name, email, phone,
                    country, status, kyc_status, mt5_login, total_deposits_amount, last_login, created_at
             FROM crm_clients WHERE $where ORDER BY id DESC LIMIT $limit", $args
        );
        Response::ok($rows);
    }

    /** GET /v1/admin/deposits?status=pending */
    public static function deposits(Request $req): void
    {
        $status = in_array($req->str('status','pending'), ['pending','approved','rejected'], true) ? $req->str('status','pending') : 'pending';
        Response::ok(\dbRows(
            "SELECT d.id, d.client_id, CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) AS client_name,
                    c.email, d.mt5_login, d.amount, d.currency, d.method, d.reference, d.status, d.created_at
             FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id
             WHERE d.status=? ORDER BY d.id DESC LIMIT 200", [$status]
        ));
    }

    /** POST /v1/admin/deposits/{id}/approve */
    public static function approveDeposit(Request $req): void
    {
        $id  = (int)$req->param('id');
        $dep = \dbRow("SELECT * FROM crm_deposits WHERE id=?", [$id]);
        if (!$dep) Response::notFound('Deposit not found');

        // Atomically claim the row: only one approver can flip pending→approved.
        $claimed = \dbAffect(
            "UPDATE crm_deposits SET status='approved', processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'",
            [$req->userId(), $id]
        );
        if ($claimed === 0) Response::error('This deposit has already been processed', 409);

        $res = \apiPost('/api/balance/deposit', [
            'login'   => (int)$dep->mt5_login,
            'amount'  => (float)$dep->amount,
            'comment' => 'CRM deposit #' . $dep->id,
        ]);
        if (empty($res['success'])) {
            // MT5 failed — release the claim so it can be retried.
            \dbAffect("UPDATE crm_deposits SET status='pending', processed_by=NULL, processed_at=NULL WHERE id=?", [$id]);
            Response::error($res['error'] ?? $res['message'] ?? 'MT5 deposit failed', 502);
        }

        \dbAffect("UPDATE crm_deposits SET deal_id=? WHERE id=?", [(int)($res['dealId'] ?? 0), $id]);
        self::notifyClient((int)$dep->client_id, 'Deposit approved',
            'Your deposit of $' . number_format((float)$dep->amount, 2) . ' has been credited.');
        Response::ok(['deal_id' => (int)($res['dealId'] ?? 0)], null, 'Deposit approved');
    }

    /** POST /v1/admin/deposits/{id}/reject  { reason? } */
    public static function rejectDeposit(Request $req): void
    {
        $id  = (int)$req->param('id');
        $dep = \dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='pending'", [$id]);
        if (!$dep) Response::notFound('Pending deposit not found');
        \dbAffect("UPDATE crm_deposits SET status='rejected', admin_notes=?, processed_by=?, processed_at=NOW() WHERE id=?",
            [$req->str('reason'), $req->userId(), $id]);
        self::notifyClient((int)$dep->client_id, 'Deposit rejected', 'Your deposit request was not approved.');
        Response::ok(null, null, 'Deposit rejected');
    }

    /** GET /v1/admin/withdrawals?status=pending */
    public static function withdrawals(Request $req): void
    {
        $status = in_array($req->str('status','pending'), ['pending','approved','rejected'], true) ? $req->str('status','pending') : 'pending';
        Response::ok(\dbRows(
            "SELECT w.id, w.client_id, CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) AS client_name,
                    c.email, w.mt5_login, w.amount, w.currency, w.method, w.bank_name, w.account_number,
                    w.wallet_address, w.status, w.created_at
             FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id
             WHERE w.status=? ORDER BY w.id DESC LIMIT 200", [$status]
        ));
    }

    /** POST /v1/admin/withdrawals/{id}/approve */
    public static function approveWithdrawal(Request $req): void
    {
        $id = (int)$req->param('id');
        $wd = \dbRow("SELECT * FROM crm_withdrawals WHERE id=?", [$id]);
        if (!$wd) Response::notFound('Withdrawal not found');

        // Atomically claim the row so concurrent approvals can't double-withdraw.
        $claimed = \dbAffect(
            "UPDATE crm_withdrawals SET status='approved', processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'",
            [$req->userId(), $id]
        );
        if ($claimed === 0) Response::error('This withdrawal has already been processed', 409);

        $res = \apiPost('/api/balance/withdraw', [
            'login'   => (int)$wd->mt5_login,
            'amount'  => (float)$wd->amount,
            'comment' => 'CRM withdrawal #' . $wd->id,
        ]);
        if (empty($res['success'])) {
            \dbAffect("UPDATE crm_withdrawals SET status='pending', processed_by=NULL, processed_at=NULL WHERE id=?", [$id]);
            Response::error($res['error'] ?? $res['message'] ?? 'MT5 withdrawal failed', 502);
        }

        \dbAffect("UPDATE crm_withdrawals SET deal_id=? WHERE id=?", [(int)($res['dealId'] ?? 0), $id]);
        self::notifyClient((int)$wd->client_id, 'Withdrawal approved',
            'Your withdrawal of $' . number_format((float)$wd->amount, 2) . ' has been processed.');
        Response::ok(['deal_id' => (int)($res['dealId'] ?? 0)], null, 'Withdrawal approved');
    }

    /** POST /v1/admin/withdrawals/{id}/reject  { reason? } */
    public static function rejectWithdrawal(Request $req): void
    {
        $id = (int)$req->param('id');
        $wd = \dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'", [$id]);
        if (!$wd) Response::notFound('Pending withdrawal not found');
        \dbAffect("UPDATE crm_withdrawals SET status='rejected', reject_reason=?, processed_by=?, processed_at=NOW() WHERE id=?",
            [$req->str('reason'), $req->userId(), $id]);
        self::notifyClient((int)$wd->client_id, 'Withdrawal rejected',
            'Your withdrawal request was not approved.' . ($req->str('reason') ? ' Reason: ' . $req->str('reason') : ''));
        Response::ok(null, null, 'Withdrawal rejected');
    }

    /** GET /v1/admin/ibs */
    public static function ibs(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, name, email, country, status, referral_code, commission_type,
                    total_commission, withdrawn_commission, created_at
             FROM crm_ibs WHERE is_demo=0 ORDER BY id DESC LIMIT 200"
        ));
    }

    private static function notifyClient(int $clientId, string $title, string $message): void
    {
        if ($clientId <= 0) return;
        try {
            \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,is_read,created_at)
                       VALUES ('client',?,?,?,0,NOW())", [$clientId, $title, $message]);
            \Api\Push::send('client', $clientId, $title, $message);
        } catch (\Throwable $e) { /* non-fatal */ }
    }
}
