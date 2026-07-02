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

    /** GET /v1/ib/network — direct clients + sub-IBs. */
    public static function network(Request $req): void
    {
        $ib = $req->userId();
        Response::ok([
            'clients' => \dbRows(
                "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name,
                        email, country, status, kyc_status, total_deposits_amount, created_at
                 FROM crm_clients WHERE ib_id=? ORDER BY id DESC LIMIT 200", [$ib]
            ),
            'sub_ibs' => \dbRows(
                "SELECT id, name, email, referral_code, status, total_commission
                 FROM crm_ibs WHERE parent_ib_id=? ORDER BY id DESC LIMIT 100", [$ib]
            ),
        ]);
    }

    /** GET /v1/ib/tree — recursive sub-IB network tree, rooted at the caller. */
    public static function tree(Request $req): void
    {
        Response::ok(['tree' => self::treeNode($req->auth['row'], 0)]);
    }

    private static function treeNode(object $ib, int $depth, int $maxDepth = 5): array
    {
        $node = [
            'id'               => (int)$ib->id,
            'name'             => $ib->name,
            'referral_code'    => $ib->referral_code,
            'status'           => $ib->status,
            'level'            => $depth,
            'clients'          => (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE ib_id=?", [(int)$ib->id])->c ?? 0),
            'total_commission' => (float)$ib->total_commission,
            'children'         => [],
        ];
        if ($depth < $maxDepth) {
            $subs = \dbRows("SELECT id, name, referral_code, status, total_commission FROM crm_ibs WHERE parent_ib_id=? ORDER BY id DESC LIMIT 50", [(int)$ib->id]);
            foreach ($subs as $sub) {
                $node['children'][] = self::treeNode($sub, $depth + 1, $maxDepth);
            }
        }
        return $node;
    }

    /** POST /v1/ib/links  { label, utm_source?, utm_medium?, utm_campaign? } */
    public static function createLink(Request $req): void
    {
        $row  = $req->auth['row'];
        $code = strtoupper($row->referral_code . '-' . substr(bin2hex(random_bytes(2)), 0, 4));
        \dbAffect(
            "INSERT INTO crm_ib_referral_links (ib_id,code,label,utm_source,utm_medium,utm_campaign,clicks,registrations,is_active,created_at)
             VALUES (?,?,?,?,?,?,0,0,1,NOW())",
            [$req->userId(), $code, $req->str('label') ?: 'Link', $req->str('utm_source'), $req->str('utm_medium'), $req->str('utm_campaign')]
        );
        global $crm_db;
        Response::created(['id' => (int)$crm_db->lastInsertId(), 'code' => $code], 'Referral link created');
    }

    /** POST /v1/ib/links/{id}/toggle */
    public static function toggleLink(Request $req): void
    {
        \dbAffect("UPDATE crm_ib_referral_links SET is_active = 1 - is_active WHERE id=? AND ib_id=?", [(int)$req->param('id'), $req->userId()]);
        Response::ok(null, null, 'Link updated');
    }

    /** GET /v1/ib/rates — commission rate table for the calculator. */
    public static function rates(Request $req): void
    {
        $row   = $req->auth['row'];
        $tiers = \dbRows("SELECT level, asset_class, rate_per_lot FROM crm_ib_tier_rates WHERE is_active=1 ORDER BY level, asset_class");
        Response::ok([
            'type'            => $row->commission_type,
            'global_lot_rate' => (float)($row->global_lot_rate ?? 0),
            'commission_rate' => (float)($row->commission_rate ?? 0),
            'tiers'           => $tiers,
        ]);
    }

    /** GET /v1/ib/activity — referred clients with deposit/trade activity. */
    public static function activity(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name,
                    email, status, total_deposits_amount, total_deposits_count,
                    last_login_at, last_trade_at, last_deposit_at, created_at
             FROM crm_clients WHERE ib_id=? ORDER BY last_trade_at DESC, id DESC LIMIT 200", [$req->userId()]
        ));
    }

    /** GET /v1/ib/materials — marketing materials to share. */
    public static function materials(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, type, title, description, file_url, thumbnail_url, language, downloads
             FROM crm_marketing_materials WHERE is_active=1 ORDER BY id DESC LIMIT 100"
        ));
    }

    /** GET /v1/ib/reports — commission totals by month + by type. */
    public static function reports(Request $req): void
    {
        $ib = $req->userId();
        Response::ok([
            'by_month' => \dbRows(
                "SELECT DATE_FORMAT(created_at,'%Y-%m') AS month, COUNT(*) AS deals,
                        COALESCE(SUM(lots),0) AS lots, COALESCE(SUM(amount),0) AS amount
                 FROM crm_ib_commissions WHERE ib_id=? GROUP BY month ORDER BY month DESC LIMIT 12", [$ib]
            ),
            'by_type' => \dbRows(
                "SELECT commission_type AS type, COUNT(*) AS deals, COALESCE(SUM(amount),0) AS amount
                 FROM crm_ib_commissions WHERE ib_id=? GROUP BY commission_type ORDER BY amount DESC", [$ib]
            ),
        ]);
    }

    /** GET /v1/ib/profile */
    public static function profile(Request $req): void
    {
        $r = $req->auth['row'];
        Response::ok([
            'id'                   => (int)$r->id,
            'name'                 => $r->name,
            'email'                => $r->email,
            'phone'                => $r->phone,
            'country'              => $r->country,
            'company'              => $r->company,
            'referral_code'        => $r->referral_code,
            'status'               => $r->status,
            'commission_type'      => $r->commission_type,
            'commission_rate'      => (float)($r->commission_rate ?? 0),
            'global_lot_rate'      => (float)($r->global_lot_rate ?? 0),
            'total_commission'     => (float)$r->total_commission,
            'withdrawn_commission' => (float)$r->withdrawn_commission,
            'parent_ib_id'         => $r->parent_ib_id,
            'created_at'           => $r->created_at,
        ]);
    }

    /** PUT /v1/ib/profile  { name?, phone?, country?, company? } */
    public static function updateProfile(Request $req): void
    {
        \dbAffect(
            "UPDATE crm_ibs SET name=?, phone=?, country=?, company=? WHERE id=?",
            [$req->str('name'), $req->str('phone'), $req->str('country'), $req->str('company'), $req->userId()]
        );
        Response::ok(null, null, 'Profile updated');
    }

    /** GET /v1/ib/notifications */
    public static function notifications(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,title,message,link,is_read,created_at FROM crm_notifications
             WHERE user_type='ib' AND user_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/ib/notifications/{id}/read */
    public static function markNotification(Request $req): void
    {
        \dbAffect("UPDATE crm_notifications SET is_read=1 WHERE id=? AND user_type='ib' AND user_id=?", [(int)$req->param('id'), $req->userId()]);
        Response::ok(null, null, 'Marked as read');
    }
}
