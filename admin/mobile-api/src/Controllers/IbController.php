<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/** Introducing-Broker portal endpoints, scoped to the authenticated IB id. */
final class IbController
{
    /** GET /v1/ib/dashboard */
    public static function dashboard(Request $req): void
    {
        $ib  = $req->userId();
        $row = $req->auth['row'];

        $wallet   = \dbRow("SELECT comm_balance,wallet_balance,total_earned,total_split,updated_at FROM crm_ib_wallets WHERE ib_id=?", [$ib]);
        $clients  = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE ib_id=?", [$ib])->c ?? 0);
        $subIbs   = (int)(\dbRow("SELECT COUNT(*) c FROM crm_ibs WHERE parent_ib_id=?", [$ib])->c ?? 0);
        $pendComm = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ib])->s ?? 0);
        $paidComm = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_ib_commissions WHERE ib_id=? AND status='paid'", [$ib])->s ?? 0);
        $lots     = (float)(\dbRow("SELECT COALESCE(SUM(lots),0) s FROM crm_ib_commissions WHERE ib_id=?", [$ib])->s ?? 0);
        $clicks   = (int)(\dbRow("SELECT COALESCE(SUM(clicks),0) s FROM crm_ib_referral_links WHERE ib_id=?", [$ib])->s ?? 0);

        Response::ok([
            'name'             => $row->name,
            'referral_code'    => $row->referral_code,
            'status'           => $row->status,
            'totals' => [
                'total_commission'     => (float)$row->total_commission,
                'withdrawn_commission' => (float)$row->withdrawn_commission,
                'comm_balance'         => (float)($wallet->comm_balance ?? 0),
                'wallet_balance'       => (float)($wallet->wallet_balance ?? 0),
                'pending_commission'   => round($pendComm, 2),
                'paid_commission'      => round($paidComm, 2),
                'total_lots'           => round($lots, 4),
                'clients'              => $clients,
                'sub_ibs'              => $subIbs,
                'link_clicks'          => $clicks,
            ],
        ]);
    }

    /** GET /v1/ib/clients */
    public static function clients(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name,
                    email, country, status, kyc_status, mt5_login,
                    total_deposits_amount, last_login, created_at
             FROM crm_clients WHERE ib_id=? ORDER BY id DESC LIMIT 200", [$req->userId()]
        ));
    }

    /** GET /v1/ib/commissions */
    public static function commissions(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT c.id, c.client_id,
                    CONCAT(COALESCE(cl.first_name,''),' ',COALESCE(cl.last_name,'')) AS client_name,
                    c.commission_type, c.amount, c.status, c.level, c.lots, c.symbol, c.created_at
             FROM crm_ib_commissions c
             LEFT JOIN crm_clients cl ON cl.id=c.client_id
             WHERE c.ib_id=? ORDER BY c.id DESC LIMIT 200", [$req->userId()]
        ));
    }

    /** GET /v1/ib/wallet */
    public static function wallet(Request $req): void
    {
        $ib     = $req->userId();
        $wallet = \dbRow("SELECT comm_balance,wallet_balance,total_earned,total_split,updated_at FROM crm_ib_wallets WHERE ib_id=?", [$ib]);
        $txns   = \dbRows(
            "SELECT id,txn_type,amount,balance_after_comm,balance_after_wallet,note,created_at
             FROM crm_ib_wallet_txns WHERE ib_id=? ORDER BY id DESC LIMIT 100", [$ib]
        );
        Response::ok([
            'wallet'       => $wallet ?: ['comm_balance'=>0,'wallet_balance'=>0,'total_earned'=>0,'total_split'=>0],
            'transactions' => $txns,
        ]);
    }

    /** GET /v1/ib/withdrawals */
    public static function withdrawals(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,amount,method,bank_name,account_number,status,admin_notes,created_at,processed_at
             FROM crm_ib_withdrawals WHERE ib_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/ib/withdrawals  { amount, method, bank_name?, account_number?, account_name? } */
    public static function createWithdrawal(Request $req): void
    {
        $ib     = $req->userId();
        $amount = (float)$req->input('amount', 0);
        if ($amount <= 0) Response::error('Amount must be greater than zero', 422);

        $avail = (float)(\dbRow("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib])->comm_balance ?? 0);
        if ($amount > $avail) Response::error('Amount exceeds your commission balance', 422);

        \dbAffect(
            "INSERT INTO crm_ib_withdrawals (ib_id,amount,method,bank_name,account_number,account_name,status,created_at)
             VALUES (?,?,?,?,?,?,'pending',NOW())",
            [$ib, $amount, $req->str('method','bank'), $req->str('bank_name'), $req->str('account_number'), $req->str('account_name')]
        );
        global $crm_db;
        Response::created(['id' => (int)$crm_db->lastInsertId()], 'Withdrawal request submitted');
    }

    /** GET /v1/ib/links */
    public static function links(Request $req): void
    {
        $row   = $req->auth['row'];
        $base  = defined('USER_URL') ? USER_URL : '';
        $links = \dbRows(
            "SELECT id,code,label,clicks,registrations,is_active,created_at
             FROM crm_ib_referral_links WHERE ib_id=? ORDER BY id DESC", [$req->userId()]
        );
        foreach ($links as $l) {
            $l->url = $base . '/register?ref=' . $l->code;
        }
        Response::ok([
            'default_code' => $row->referral_code,
            'default_url'  => $base . '/register?ref=' . $row->referral_code,
            'links'        => $links,
        ]);
    }
}
