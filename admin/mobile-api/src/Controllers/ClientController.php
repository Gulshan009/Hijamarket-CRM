<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Client (trader) portal endpoints. All scoped to the authenticated client id.
 * Live balances/equity come from the MT5WebAPI bridge (apiGet); CRM records
 * (deposits/withdrawals/transfers/tickets) come from MySQL.
 */
final class ClientController
{
    /** Fetch live MT5 figures for one login (best-effort; never fatal). */
    private static function liveAccount(int $login): array
    {
        if ($login <= 0) return [];
        $m = \apiGet("/api/account/{$login}");
        if (empty($m) || !empty($m['error'])) return [];
        return [
            'balance'    => (float)($m['balance'] ?? 0),
            'equity'     => (float)($m['equity'] ?? ($m['balance'] ?? 0)),
            'margin'     => (float)($m['margin'] ?? 0),
            'marginFree' => (float)($m['marginFree'] ?? 0),
            'credit'     => (float)($m['credit'] ?? 0),
            'leverage'   => $m['leverage'] ?? $m['Leverage'] ?? null,
            'currency'   => $m['currency'] ?? 'USD',
            'group'      => $m['group'] ?? $m['Group'] ?? '',
        ];
    }

    /** GET /v1/client/accounts */
    public static function accounts(Request $req): void
    {
        $cid  = $req->userId();
        $rows = \dbRows(
            "SELECT id, mt5_login, label, mt5_group, is_primary, status, created_at
             FROM crm_client_accounts WHERE client_id=? ORDER BY is_primary DESC, id ASC",
            [$cid]
        );
        $paths = [];
        foreach ($rows as $a) $paths[(int)$a->mt5_login] = '/api/account/' . (int)$a->mt5_login;
        $mt5 = \Api\Mt5::multiGet($paths);

        $out = [];
        foreach ($rows as $a) {
            $m = $mt5[(int)$a->mt5_login] ?? [];
            $live = (empty($m) || !empty($m['error'])) ? [] : [
                'balance'    => (float)($m['balance'] ?? 0),
                'equity'     => (float)($m['equity'] ?? ($m['balance'] ?? 0)),
                'margin'     => (float)($m['margin'] ?? 0),
                'marginFree' => (float)($m['marginFree'] ?? 0),
                'credit'     => (float)($m['credit'] ?? 0),
                'leverage'   => $m['leverage'] ?? $m['Leverage'] ?? null,
                'currency'   => $m['currency'] ?? 'USD',
            ];
            $out[] = [
                'id'         => (int)$a->id,
                'login'      => (int)$a->mt5_login,
                'label'      => $a->label ?: ('Account ' . $a->mt5_login),
                'group'      => $a->mt5_group,
                'is_primary' => (int)$a->is_primary === 1,
                'status'     => $a->status,
                'created_at' => $a->created_at,
                'balance'    => $live['balance']    ?? 0,
                'equity'     => $live['equity']     ?? 0,
                'margin'     => $live['margin']     ?? 0,
                'marginFree' => $live['marginFree'] ?? 0,
                'credit'     => $live['credit']     ?? 0,
                'leverage'   => $live['leverage']   ?? null,
                'currency'   => $live['currency']   ?? 'USD',
                'live'       => !empty($live),
            ];
        }
        Response::ok($out);
    }

    /** GET /v1/client/dashboard */
    public static function dashboard(Request $req): void
    {
        $cid    = $req->userId();
        $client = $req->auth['row'];

        $accounts = \dbRows(
            "SELECT mt5_login, label, is_primary FROM crm_client_accounts WHERE client_id=? AND status='active'",
            [$cid]
        );

        // Fetch every account's balance + PnL concurrently (was N sequential 8s calls).
        $paths = [];
        foreach ($accounts as $a) {
            $lg = (int)$a->mt5_login;
            $paths["acc_$lg"] = "/api/account/$lg";
            $paths["pnl_$lg"] = "/api/account/$lg/pnl";
        }
        $mt5 = \Api\Mt5::multiGet($paths);

        $totalBalance = 0.0; $totalEquity = 0.0; $openPositions = 0;
        foreach ($accounts as $a) {
            $lg  = (int)$a->mt5_login;
            $acc = $mt5["acc_$lg"] ?? [];
            $pnl = $mt5["pnl_$lg"] ?? [];
            if (empty($acc['error'])) {
                $totalBalance += (float)($acc['balance'] ?? 0);
                $totalEquity  += (float)($acc['equity'] ?? ($acc['balance'] ?? 0));
            }
            if (empty($pnl['error'])) $openPositions += (int)($pnl['openPositions'] ?? 0);
        }

        $depTotal  = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_deposits   WHERE client_id=? AND status='approved'", [$cid])->s ?? 0);
        $wdrTotal  = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_withdrawals WHERE client_id=? AND status='approved'", [$cid])->s ?? 0);
        $pendingWd = (int)(\dbRow("SELECT COUNT(*) c FROM crm_withdrawals WHERE client_id=? AND status='pending'", [$cid])->c ?? 0);
        $unread    = (int)(\dbRow("SELECT COUNT(*) c FROM crm_notifications WHERE user_type='client' AND user_id=? AND is_read=0", [$cid])->c ?? 0);
        $openTk    = (int)(\dbRow("SELECT COUNT(*) c FROM crm_tickets WHERE user_type='client' AND user_id=? AND status IN ('open','in_progress')", [$cid])->c ?? 0);

        Response::ok([
            'greeting'       => trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? '')) ?: 'Trader',
            'kyc_status'     => $client->kyc_status,
            'account_status' => $client->status,
            'totals' => [
                'balance'         => round($totalBalance, 2),
                'equity'          => round($totalEquity, 2),
                'open_positions'  => $openPositions,
                'lifetime_deposits'    => round($depTotal, 2),
                'lifetime_withdrawals' => round($wdrTotal, 2),
                'accounts'        => count($accounts),
            ],
            'badges' => [
                'pending_withdrawals' => $pendingWd,
                'unread_notifications'=> $unread,
                'open_tickets'        => $openTk,
            ],
        ]);
    }

    /** GET /v1/client/accounts/{login}/deals */
    public static function deals(Request $req): void
    {
        $login = (int)$req->param('login');
        $own = \dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$req->userId(), $login]);
        if (!$own) Response::forbidden('That account is not yours');

        $res = \apiGet("/api/deal/{$login}/today");
        if (!empty($res['error'])) $res = \apiGet("/api/deal/{$login}");
        Response::ok($res['deals'] ?? $res['data'] ?? $res ?? []);
    }

    /** GET /v1/client/transactions?before=<ISO date>&limit=  — keyset paginated by date. */
    public static function transactions(Request $req): void
    {
        $cid    = $req->userId();
        $limit  = min(80, max(10, $req->int('limit', 40)));
        $before = $req->str('before');                 // cursor: only rows older than this timestamp
        $cond   = $before !== '' ? " AND created_at < ?" : "";
        $pull   = $limit + 1;                            // over-fetch per source so the merge is complete

        $args = $before !== '' ? [$cid, $before] : [$cid];
        $dep  = \dbRows("SELECT id,amount,currency,method,status,created_at FROM crm_deposits   WHERE client_id=?{$cond} ORDER BY created_at DESC LIMIT {$pull}", $args);
        $wdr  = \dbRows("SELECT id,amount,currency,method,status,created_at FROM crm_withdrawals WHERE client_id=?{$cond} ORDER BY created_at DESC LIMIT {$pull}", $args);
        $trf  = \dbRows("SELECT id,amount,from_login,to_login,status,created_at FROM crm_internal_transfers WHERE client_id=?{$cond} ORDER BY created_at DESC LIMIT {$pull}", $args);

        $items = [];
        foreach ($dep as $d) $items[] = ['type'=>'deposit','id'=>(int)$d->id,'amount'=>(float)$d->amount,'currency'=>$d->currency,'method'=>$d->method,'status'=>$d->status,'date'=>$d->created_at];
        foreach ($wdr as $w) $items[] = ['type'=>'withdrawal','id'=>(int)$w->id,'amount'=>(float)$w->amount,'currency'=>$w->currency,'method'=>$w->method,'status'=>$w->status,'date'=>$w->created_at];
        foreach ($trf as $t) $items[] = ['type'=>'transfer','id'=>(int)$t->id,'amount'=>(float)$t->amount,'currency'=>'USD','method'=>$t->from_login.' → '.$t->to_login,'status'=>$t->status,'date'=>$t->created_at];

        usort($items, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
        $page = array_slice($items, 0, $limit);
        $next = count($items) > $limit && $page ? end($page)['date'] : null;
        Response::ok($page, ['next' => $next]);
    }

    /** GET /v1/client/deposits */
    public static function deposits(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,mt5_login,amount,currency,method,reference,status,admin_notes,created_at,processed_at
             FROM crm_deposits WHERE client_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/client/deposits  { mt5_login, amount, method, reference } */
    public static function createDeposit(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'deposit');
        $cid    = $req->userId();
        $login  = $req->int('mt5_login');
        $amount = (float)$req->input('amount', 0);
        $method = $req->str('method', 'bank');
        $ref    = $req->str('reference');

        if ($amount <= 0) Response::error('Amount must be greater than zero', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select a valid trading account', 422);
        }
        $idem = \Api\Idempotency::begin($req, 'deposit');
        \dbAffect(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,currency,method,reference,status,created_at)
             VALUES (?,?,?,?,?,?,'pending',NOW())",
            [$cid, $login, $amount, 'USD', $method, $ref]
        );
        $payload = ['success' => true, 'data' => ['id' => self::lastId()], 'message' => 'Deposit request submitted for review'];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** GET /v1/client/withdrawals */
    public static function withdrawals(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,mt5_login,amount,currency,method,bank_name,account_number,wallet_address,status,reject_reason,created_at,processed_at
             FROM crm_withdrawals WHERE client_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/client/withdrawals  { mt5_login, amount, method, bank_name?, account_number?, wallet_address? } */
    public static function createWithdrawal(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'withdrawal');
        $cid    = $req->userId();
        $login  = $req->int('mt5_login');
        $amount = (float)$req->input('amount', 0);
        $method = $req->str('method', 'bank');

        // Step-up auth: re-verify the account password before moving money out.
        $confirm = (string)$req->input('confirm_password', '');
        if ($confirm === '' || !password_verify($confirm, $req->auth['row']->password)) {
            Response::error('Password confirmation is incorrect', 401);
        }

        if ($amount <= 0) Response::error('Amount must be greater than zero', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select a valid trading account', 422);
        }

        $live = self::liveAccount($login);
        if (!empty($live) && $amount > ($live['balance'] ?? 0)) {
            Response::error('Amount exceeds available balance', 422);
        }

        $idem = \Api\Idempotency::begin($req, 'withdrawal');
        \dbAffect(
            "INSERT INTO crm_withdrawals
              (client_id,mt5_login,amount,currency,method,bank_name,account_number,account_name,wallet_address,status,created_at)
             VALUES (?,?,?,?,?,?,?,?,?,'pending',NOW())",
            [$cid, $login, $amount, 'USD', $method,
             $req->str('bank_name'), $req->str('account_number'), $req->str('account_name'), $req->str('wallet_address')]
        );
        $payload = ['success' => true, 'data' => ['id' => self::lastId()], 'message' => 'Withdrawal request submitted for review'];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** POST /v1/client/transfers  { from_login, to_login, amount, comment? } */
    public static function transfer(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'transfer', 10, 60);
        $cid  = $req->userId();
        $from = $req->int('from_login');
        $to   = $req->int('to_login');
        $amt  = (float)$req->input('amount', 0);
        if ($amt <= 0 || $from === $to) Response::error('Enter a valid amount and two different accounts', 422);

        foreach ([$from, $to] as $lg) {
            if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $lg])) {
                Response::error('Both accounts must belong to you', 422);
            }
        }

        // Reserve idempotency BEFORE moving money so a double-tap can't transfer twice.
        $idem = \Api\Idempotency::begin($req, 'transfer');

        $res = \apiPost('/api/balance/transfer', [
            'fromLogin' => $from, 'toLogin' => $to, 'amount' => $amt,
            'comment'   => $req->str('comment', 'Mobile internal transfer'),
        ]);
        $status = !empty($res['success']) ? 'ok' : 'failed';
        \dbAffect(
            "INSERT INTO crm_internal_transfers (client_id,from_login,to_login,amount,comment,status,created_at)
             VALUES (?,?,?,?,?,?,NOW())",
            [$cid, $from, $to, $amt, $req->str('comment'), $status]
        );
        if ($status !== 'ok') {
            $payload = ['success' => false, 'message' => $res['message'] ?? 'Transfer failed on the trading server'];
            \Api\Idempotency::finish($idem, 502, $payload);
            Response::json($payload, 502);
        }
        $transferId = self::lastId();
        $client = $req->auth['row'];
        \record_action([
            'actor_type'=>'client','actor_id'=>$cid,
            'actor_name'=>trim(($client->first_name ?? '').' '.($client->last_name ?? '')),
            'action_type'=>'client.transfer','entity_type'=>'internal_transfer','entity_id'=>$transferId,
            'mt5_login'=>$from,
            'after_state'=>['fromLogin'=>$from,'toLogin'=>$to,'amount'=>$amt],
        ]);
        $payload = ['success' => true, 'data' => ['id' => $transferId], 'message' => 'Transfer completed'];
        \Api\Idempotency::finish($idem, 200, $payload);
        Response::json($payload, 200);
    }

    /** GET /v1/client/notifications */
    public static function notifications(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,title,message,link,is_read,created_at FROM crm_notifications
             WHERE user_type='client' AND user_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/client/notifications/{id}/read */
    public static function markNotification(Request $req): void
    {
        \dbAffect("UPDATE crm_notifications SET is_read=1 WHERE id=? AND user_type='client' AND user_id=?",
            [(int)$req->param('id'), $req->userId()]);
        Response::ok(null, null, 'Marked as read');
    }

    /** GET /v1/client/tickets */
    public static function tickets(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id,subject,department,priority,status,created_at,updated_at FROM crm_tickets
             WHERE user_type='client' AND user_id=? ORDER BY updated_at DESC, id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** GET /v1/client/tickets/{id} */
    public static function ticket(Request $req): void
    {
        $tid = (int)$req->param('id');
        $tk  = \dbRow("SELECT * FROM crm_tickets WHERE id=? AND user_type='client' AND user_id=?", [$tid, $req->userId()]);
        if (!$tk) Response::notFound('Ticket not found');
        $msgs = \dbRows("SELECT id,sender_type,sender_id,message,created_at FROM crm_ticket_messages WHERE ticket_id=? ORDER BY id ASC", [$tid]);
        Response::ok(['ticket' => $tk, 'messages' => $msgs]);
    }

    /** POST /v1/client/tickets  { subject, department, priority, message } */
    public static function createTicket(Request $req): void
    {
        $subject = $req->str('subject');
        $message = $req->str('message');
        if ($subject === '' || $message === '') Response::error('Subject and message are required', 422);
        $dept = in_array($req->str('department'), ['general','financial','technical','kyc'], true) ? $req->str('department') : 'general';
        $prio = in_array($req->str('priority'), ['low','medium','high'], true) ? $req->str('priority') : 'medium';

        \dbAffect("INSERT INTO crm_tickets (user_type,user_id,subject,department,priority,status,created_at,updated_at)
                   VALUES ('client',?,?,?,?,'open',NOW(),NOW())", [$req->userId(), $subject, $dept, $prio]);
        $tid = self::lastId();
        \dbAffect("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message,created_at)
                   VALUES (?,'client',?,?,NOW())", [$tid, $req->userId(), $message]);
        Response::created(['id' => $tid], 'Ticket created');
    }

    /** POST /v1/client/tickets/{id}/reply  { message } */
    public static function replyTicket(Request $req): void
    {
        $tid = (int)$req->param('id');
        $msg = $req->str('message');
        if ($msg === '') Response::error('Message is required', 422);
        if (!\dbRow("SELECT id FROM crm_tickets WHERE id=? AND user_type='client' AND user_id=?", [$tid, $req->userId()])) {
            Response::notFound('Ticket not found');
        }
        \dbAffect("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message,created_at)
                   VALUES (?,'client',?,?,NOW())", [$tid, $req->userId(), $msg]);
        \dbAffect("UPDATE crm_tickets SET status='open', updated_at=NOW() WHERE id=?", [$tid]);
        Response::ok(null, null, 'Reply sent');
    }

    // ── IB (Introducing Broker) — folded into the client app ────────────────────

    /** Resolve the IB record attached to this client, if any. */
    private static function ibFor(int $clientId): ?object
    {
        return \dbRow("SELECT * FROM crm_ibs WHERE client_id=?", [$clientId]);
    }

    /** GET /v1/client/ib — IB status + dashboard totals for the logged-in client. */
    public static function ib(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) { Response::ok(['is_ib' => false]); }

        $ib = (int)$ibRow->id;
        $wallet  = \dbRow("SELECT comm_balance,wallet_balance,total_earned FROM crm_ib_wallets WHERE ib_id=?", [$ib]);
        $clients = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE ib_id=?", [$ib])->c ?? 0);
        $subs    = (int)(\dbRow("SELECT COUNT(*) c FROM crm_ibs WHERE parent_ib_id=?", [$ib])->c ?? 0);
        $pend    = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ib])->s ?? 0);
        $lots    = (float)(\dbRow("SELECT COALESCE(SUM(lots),0) s FROM crm_ib_commissions WHERE ib_id=?", [$ib])->s ?? 0);
        $base    = defined('USER_URL') ? USER_URL : '';

        Response::ok([
            'is_ib'         => true,
            'name'          => $ibRow->name,
            'status'        => $ibRow->status,
            'referral_code' => $ibRow->referral_code,
            'referral_url'  => $base . '/register?ref=' . $ibRow->referral_code,
            'totals' => [
                'comm_balance'         => (float)($wallet->comm_balance ?? 0),
                'total_commission'     => (float)$ibRow->total_commission,
                'withdrawn_commission' => (float)$ibRow->withdrawn_commission,
                'pending_commission'   => round($pend, 2),
                'clients'              => $clients,
                'sub_ibs'              => $subs,
                'total_lots'           => round($lots, 4),
            ],
        ]);
    }

    /** GET /v1/client/ib/network — referred clients + sub-IBs. */
    public static function ibNetwork(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::ok(['clients' => [], 'sub_ibs' => []]);
        $ib = (int)$ibRow->id;
        Response::ok([
            'clients' => \dbRows(
                "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name, email, country,
                        status, kyc_status, total_deposits_amount, created_at
                 FROM crm_clients WHERE ib_id=? ORDER BY id DESC LIMIT 200", [$ib]
            ),
            'sub_ibs' => \dbRows(
                "SELECT id, name, email, referral_code, status, total_commission FROM crm_ibs WHERE parent_ib_id=? ORDER BY id DESC LIMIT 100", [$ib]
            ),
        ]);
    }

    /** GET /v1/client/ib/commissions */
    public static function ibCommissions(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT c.id, CONCAT(COALESCE(cl.first_name,''),' ',COALESCE(cl.last_name,'')) AS client_name,
                    c.amount, c.status, c.level, c.lots, c.symbol, c.created_at
             FROM crm_ib_commissions c LEFT JOIN crm_clients cl ON cl.id=c.client_id
             WHERE c.ib_id=? ORDER BY c.id DESC LIMIT 200", [(int)$ibRow->id]
        ));
    }

    /** GET /v1/client/ib/links — the IB's referral links (+ default). */
    public static function ibLinks(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok(['default_code' => null, 'links' => []]);
        $base  = defined('USER_URL') ? USER_URL : '';
        $links = \dbRows(
            "SELECT id, code, label, utm_source, utm_medium, utm_campaign, clicks, registrations, is_active, created_at
             FROM crm_ib_referral_links WHERE ib_id=? ORDER BY id DESC", [(int)$ib->id]
        );
        foreach ($links as $l) $l->url = $base . '/register?ref=' . $l->code;
        Response::ok([
            'default_code' => $ib->referral_code,
            'default_url'  => $base . '/register?ref=' . $ib->referral_code,
            'links'        => $links,
        ]);
    }

    /** POST /v1/client/ib/links  { label, utm_source?, utm_medium?, utm_campaign? } */
    public static function ibCreateLink(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::forbidden('You are not an IB');
        $code = strtoupper($ib->referral_code . '-' . substr(bin2hex(random_bytes(2)), 0, 4));
        \dbAffect(
            "INSERT INTO crm_ib_referral_links (ib_id,code,label,utm_source,utm_medium,utm_campaign,clicks,registrations,is_active,created_at)
             VALUES (?,?,?,?,?,?,0,0,1,NOW())",
            [(int)$ib->id, $code, $req->str('label') ?: 'Link', $req->str('utm_source'), $req->str('utm_medium'), $req->str('utm_campaign')]
        );
        Response::created(['id' => self::lastId(), 'code' => $code], 'Referral link created');
    }

    /** POST /v1/client/ib/links/{id}/toggle */
    public static function ibToggleLink(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::forbidden('You are not an IB');
        \dbAffect("UPDATE crm_ib_referral_links SET is_active = 1 - is_active WHERE id=? AND ib_id=?",
            [(int)$req->param('id'), (int)$ib->id]);
        Response::ok(null, null, 'Link updated');
    }

    /** GET /v1/client/ib/rates — commission rate table for the calculator. */
    public static function ibRates(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok(['type' => null, 'rates' => []]);
        $tiers = \dbRows("SELECT level, asset_class, rate_per_lot FROM crm_ib_tier_rates WHERE is_active=1 ORDER BY level, asset_class");
        Response::ok([
            'type'            => $ib->commission_type,
            'global_lot_rate' => (float)($ib->global_lot_rate ?? 0),
            'commission_rate' => (float)($ib->commission_rate ?? 0),
            'tiers'           => $tiers,
        ]);
    }

    /** GET /v1/client/ib/activity — referred clients with deposit/trade activity. */
    public static function ibActivity(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name, email, status,
                    total_deposits_amount, total_deposits_count, last_login_at, last_trade_at, last_deposit_at, created_at
             FROM crm_clients WHERE ib_id=? ORDER BY last_trade_at DESC, id DESC LIMIT 200", [(int)$ib->id]
        ));
    }

    /** GET /v1/client/ib/materials — marketing materials to share. */
    public static function ibMaterials(Request $req): void
    {
        if (!self::ibFor($req->userId())) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT id, type, title, description, file_url, thumbnail_url, language, downloads
             FROM crm_marketing_materials WHERE is_active=1 ORDER BY id DESC LIMIT 100"
        ));
    }

    /** GET /v1/client/ib/reports — commission totals by month + by type. */
    public static function ibReports(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok(['by_month' => [], 'by_type' => []]);
        $id = (int)$ib->id;
        Response::ok([
            'by_month' => \dbRows(
                "SELECT DATE_FORMAT(created_at,'%Y-%m') AS month, COUNT(*) AS deals,
                        COALESCE(SUM(lots),0) AS lots, COALESCE(SUM(amount),0) AS amount
                 FROM crm_ib_commissions WHERE ib_id=? GROUP BY month ORDER BY month DESC LIMIT 12", [$id]
            ),
            'by_type' => \dbRows(
                "SELECT commission_type AS type, COUNT(*) AS deals, COALESCE(SUM(amount),0) AS amount
                 FROM crm_ib_commissions WHERE ib_id=? GROUP BY commission_type ORDER BY amount DESC", [$id]
            ),
        ]);
    }

    /** GET /v1/client/ib/tree — recursive sub-IB network tree, rooted at the caller's IB profile. */
    public static function ibTree(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok(['is_ib' => false, 'tree' => null]);
        Response::ok(['is_ib' => true, 'tree' => self::ibTreeNode($ib, 0)]);
    }

    private static function ibTreeNode(object $ib, int $depth, int $maxDepth = 5): array
    {
        $node = [
            'id'              => (int)$ib->id,
            'name'            => $ib->name,
            'referral_code'   => $ib->referral_code,
            'status'          => $ib->status,
            'level'           => $depth,
            'clients'         => (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE ib_id=?", [(int)$ib->id])->c ?? 0),
            'total_commission'=> (float)$ib->total_commission,
            'children'        => [],
        ];
        if ($depth < $maxDepth) {
            $subs = \dbRows(
                "SELECT id, name, referral_code, status, total_commission FROM crm_ibs WHERE parent_ib_id=? ORDER BY id DESC LIMIT 50",
                [(int)$ib->id]
            );
            foreach ($subs as $sub) {
                $node['children'][] = self::ibTreeNode($sub, $depth + 1, $maxDepth);
            }
        }
        return $node;
    }

    // ── Copy Trading ────────────────────────────────────────────────────────────

    /** GET /v1/client/copytrading — my subscriptions + public master leaderboard. */
    public static function copyTrading(Request $req): void
    {
        $cid = $req->userId();
        $subs = \dbRows(
            "SELECT s.id, s.follower_mt5_login, s.copy_mode, s.lot_multiplier, s.status, s.created_at,
                    m.display_name AS master_name, m.return_30d_pct, m.risk_level
             FROM ct_user_subscriptions s
             LEFT JOIN ct_master_profiles m ON m.id=s.master_profile_id
             WHERE s.client_id=? ORDER BY s.id DESC LIMIT 100", [$cid]
        );
        $masters = \dbRows(
            "SELECT id, display_name, nickname, strategy_type, risk_level, return_30d_pct, return_total_pct,
                    win_rate_pct, followers_count, aum_usd, score
             FROM ct_master_profiles
             WHERE account_type='copy_trading' AND is_public=1 AND status='active'
             ORDER BY is_on_leaderboard DESC, score DESC, return_30d_pct DESC LIMIT 30"
        );
        Response::ok(['subscriptions' => $subs, 'masters' => $masters]);
    }

    // ── PAMM ────────────────────────────────────────────────────────────────────

    /** GET /v1/client/pamm — my PAMM requests + public PAMM funds. */
    public static function pamm(Request $req): void
    {
        $cid = $req->userId();
        $requests = \dbRows(
            "SELECT r.id, r.request_type, r.amount, r.currency, r.status, r.created_at, m.display_name AS fund_name
             FROM ct_pamm_requests r LEFT JOIN ct_master_profiles m ON m.id=r.master_profile_id
             WHERE r.client_id=? ORDER BY r.id DESC LIMIT 100", [$cid]
        );
        $funds = \dbRows(
            "SELECT id, display_name, nickname, risk_level, return_30d_pct, return_total_pct, perf_fee_pct,
                    min_balance, aum_usd, followers_count
             FROM ct_master_profiles
             WHERE account_type='pamm' AND is_public=1 AND status='active'
             ORDER BY score DESC, return_30d_pct DESC LIMIT 30"
        );
        Response::ok(['requests' => $requests, 'funds' => $funds]);
    }

    /** GET /v1/client/transfers — internal transfer history. */
    public static function transferHistory(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, from_login, to_login, amount, comment, status, created_at
             FROM crm_internal_transfers WHERE client_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** POST /v1/client/copytrading/subscribe  { master_profile_id, follower_mt5_login, copy_mode?, lot_multiplier? } */
    public static function copySubscribe(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'copysub', 10, 60);
        $cid      = $req->userId();
        $masterId = $req->int('master_profile_id');
        $follower = $req->int('follower_mt5_login');
        $mode     = $req->str('copy_mode', 'ratio');
        $mult     = (float)$req->input('lot_multiplier', 1);

        $master = \dbRow("SELECT mt5_login FROM ct_master_profiles WHERE id=? AND account_type='copy_trading' AND is_public=1 AND status='active'", [$masterId]);
        if (!$master) Response::error('Strategy not available', 404);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $follower])) {
            Response::error('Select one of your trading accounts as the follower', 422);
        }
        if ((int)$follower === (int)$master->mt5_login) Response::error('Follower account cannot be the master account', 422);
        if (\dbRow("SELECT id FROM ct_user_subscriptions WHERE client_id=? AND master_profile_id=? AND status NOT IN ('cancelled','rejected')", [$cid, $masterId])) {
            Response::error('You already have a subscription to this strategy', 409);
        }

        $idem = \Api\Idempotency::begin($req, 'copysub');
        require_once __DIR__ . '/../../../../services/ct_service.php';
        $newId = \ct_createSubscription($cid, [
            'master_profile_id' => $masterId,
            'follower_mt5_login'=> $follower,
            'copy_mode'         => $mode,
            'lot_multiplier'    => $mult,
            'alert_email'       => $req->auth['row']->email ?? null,
        ]);
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New Copy Trading Request',?, '/admin/ct_subscriptions?status=pending',NOW())",
            ['A client submitted a copy trading subscription request via the mobile app.']);
        $client = $req->auth['row'];
        \record_action([
            'actor_type'=>'client','actor_id'=>$cid,
            'actor_name'=>trim(($client->first_name ?? '').' '.($client->last_name ?? '')),
            'action_type'=>'client.copy_subscribe','entity_type'=>'ct_subscription','entity_id'=>$newId,
            'mt5_login'=>$follower,
            'after_state'=>['status'=>'pending','master_profile_id'=>$masterId,'follower_mt5_login'=>$follower],
        ]);
        $payload = ['success' => true, 'data' => ['id' => $newId], 'message' => 'Subscription request submitted for review'];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** POST /v1/client/copytrading/{id}/cancel */
    public static function copyCancel(Request $req): void
    {
        $cid = $req->userId();
        $id  = (int)$req->param('id');
        $sub = \dbRow("SELECT status, follower_mt5_login FROM ct_user_subscriptions WHERE id=? AND client_id=?", [$id, $cid]);
        if (!$sub) Response::notFound('Subscription not found');
        if (in_array($sub->status, ['cancelled', 'rejected'], true)) Response::error('Subscription is already closed', 409);

        \dbAffect("UPDATE ct_user_subscriptions SET status='cancelled', cancelled_at=NOW(), updated_at=NOW() WHERE id=? AND client_id=?", [$id, $cid]);
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Copy Trading Cancelled',?, '/admin/ct_subscriptions',NOW())",
            ['A client cancelled a copy trading subscription via the mobile app.']);
        $client = $req->auth['row'];
        \record_action([
            'actor_type'=>'client','actor_id'=>$cid,
            'actor_name'=>trim(($client->first_name ?? '').' '.($client->last_name ?? '')),
            'action_type'=>'client.copy_cancel','entity_type'=>'ct_subscription','entity_id'=>$id,
            'mt5_login'=>(int)$sub->follower_mt5_login,
            'before_state'=>['status'=>$sub->status],
            'after_state'=>['status'=>'cancelled'],
        ]);
        Response::ok(null, null, 'Subscription cancelled');
    }

    /** POST /v1/client/pamm/request  { master_profile_id, request_type: deposit|withdrawal, amount } */
    public static function pammRequest(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'pamm', 10, 60);
        $cid    = $req->userId();
        $fundId = $req->int('master_profile_id');
        $type   = in_array($req->str('request_type', 'deposit'), ['deposit', 'withdrawal'], true) ? $req->str('request_type', 'deposit') : 'deposit';
        $amount = (float)$req->input('amount', 0);
        if ($amount <= 0) Response::error('Enter a valid amount', 422);
        if (!\dbRow("SELECT id FROM ct_master_profiles WHERE id=? AND account_type='pamm' AND is_public=1 AND status='active'", [$fundId])) {
            Response::error('PAMM fund not available', 404);
        }

        $idem = \Api\Idempotency::begin($req, 'pamm');
        \dbAffect("INSERT INTO ct_pamm_requests (master_profile_id,client_id,request_type,amount,currency,status,created_at)
                   VALUES (?,?,?,?,?, 'pending', NOW())", [$fundId, $cid, $type, $amount, 'USD']);
        $id = self::lastId();
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New PAMM Request',?, '/admin/ct_pamm',NOW())",
            ['A client submitted a PAMM ' . $type . ' request via the mobile app.']);
        $payload = ['success' => true, 'data' => ['id' => $id], 'message' => 'PAMM ' . $type . ' request submitted for review'];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** GET /v1/client/documents — uploaded KYC/docs + status. */
    public static function documents(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, doc_type, original_name, status, reject_reason, created_at, reviewed_at
             FROM crm_documents WHERE client_id=? ORDER BY id DESC LIMIT 100", [$req->userId()]
        ));
    }

    /** GET /v1/client/referral — refer-a-friend code, link and referred clients. */
    public static function referral(Request $req): void
    {
        $cid  = $req->userId();
        $code = $req->auth['row']->ref_code ?? null;
        if (!$code) {
            $code = 'C' . $cid . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            \dbAffect("UPDATE crm_clients SET ref_code=? WHERE id=? AND (ref_code IS NULL OR ref_code='')", [$code, $cid]);
        }
        $base = defined('USER_URL') ? USER_URL : '';
        $refs = \dbRows(
            "SELECT r.created_at, r.rewarded,
                    CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) AS name, c.status
             FROM crm_client_referrals r LEFT JOIN crm_clients c ON c.id=r.referred_id
             WHERE r.referrer_id=? ORDER BY r.id DESC LIMIT 100", [$cid]
        );
        Response::ok([
            'code'      => $code,
            'url'       => $base . '/register?ref=' . $code,
            'count'     => count($refs),
            'referrals' => $refs,
        ]);
    }

    /** GET /v1/client/announcements — active announcements targeted at clients. */
    public static function announcements(Request $req): void
    {
        Response::ok(\dbRows(
            "SELECT id, title, body, type, button_label, button_url, created_at
             FROM crm_announcements
             WHERE is_active=1 AND (target_portal IN ('client','all') OR target_portal IS NULL)
               AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY id DESC LIMIT 30"
        ));
    }

    /** GET /v1/client/ib/withdrawals */
    public static function ibWithdrawals(Request $req): void
    {
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT id, amount, method, bank_name, account_number, status, admin_notes, created_at, processed_at
             FROM crm_ib_withdrawals WHERE ib_id=? ORDER BY id DESC LIMIT 100", [(int)$ib->id]
        ));
    }

    /** POST /v1/client/ib/withdraw  { amount, method, bank_name?, account_number?, account_name? } */
    public static function ibWithdraw(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'ibwd', 10, 60);
        $ib = self::ibFor($req->userId());
        if (!$ib) Response::error('You are not an Introducing Broker', 403);

        $amount = (float)$req->input('amount', 0);
        if ($amount <= 0) Response::error('Enter a valid amount', 422);
        $avail = (float)(\dbRow("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [(int)$ib->id])->comm_balance ?? 0);
        if ($amount > $avail) Response::error('Amount exceeds your commission balance', 422);

        $idem = \Api\Idempotency::begin($req, 'ibwd');
        \dbAffect(
            "INSERT INTO crm_ib_withdrawals (ib_id,amount,method,bank_name,account_number,account_name,status,created_at)
             VALUES (?,?,?,?,?,?, 'pending', NOW())",
            [(int)$ib->id, $amount, $req->str('method', 'bank'), $req->str('bank_name'), $req->str('account_number'), $req->str('account_name')]
        );
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'IB Withdrawal Request',?, '/admin/ib_withdrawals',NOW())",
            ['An IB requested a commission withdrawal via the mobile app.']);
        $payload = ['success' => true, 'data' => ['id' => self::lastId()], 'message' => 'Withdrawal request submitted'];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** POST /v1/client/ib/apply  { company?, phone? } — apply to become an IB. */
    public static function ibApply(Request $req): void
    {
        $cid = $req->userId();
        if (self::ibFor($cid)) Response::error('You already have an IB account', 409);
        $r    = $req->auth['row'];
        $code = 'IB' . $cid . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        \dbAffect(
            "INSERT INTO crm_ibs (email,password,name,phone,country,company,referral_code,status,commission_type,client_id,created_at)
             VALUES (?,?,?,?,?,?,?, 'pending', 'lot', ?, NOW())",
            [$r->email, $r->password, trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
             $req->str('phone') ?: ($r->phone ?? ''), $r->country ?? '', $req->str('company'), $code, $cid]
        );
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New IB Application',?, '/admin/ibs',NOW())", ['A client applied to become an IB via the mobile app.']);
        Response::created(['status' => 'pending', 'referral_code' => $code], 'IB application submitted for review');
    }

    /** GET /v1/client/ib/dashboard */
    public static function ibDashboard(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::error('You are not an Introducing Broker', 403);
        $ib = (int)$ibRow->id;

        $wallet   = \dbRow("SELECT comm_balance,wallet_balance,total_earned,total_split,updated_at FROM crm_ib_wallets WHERE ib_id=?", [$ib]);
        $clients  = (int)(\dbRow("SELECT COUNT(*) c FROM crm_clients WHERE ib_id=?", [$ib])->c ?? 0);
        $subIbs   = (int)(\dbRow("SELECT COUNT(*) c FROM crm_ibs WHERE parent_ib_id=?", [$ib])->c ?? 0);
        $pendComm = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ib])->s ?? 0);
        $paidComm = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_ib_commissions WHERE ib_id=? AND status='paid'", [$ib])->s ?? 0);
        $lots     = (float)(\dbRow("SELECT COALESCE(SUM(lots),0) s FROM crm_ib_commissions WHERE ib_id=?", [$ib])->s ?? 0);
        $clicks   = (int)(\dbRow("SELECT COALESCE(SUM(clicks),0) s FROM crm_ib_referral_links WHERE ib_id=?", [$ib])->s ?? 0);

        Response::ok([
            'name'             => $ibRow->name,
            'referral_code'    => $ibRow->referral_code,
            'status'           => $ibRow->status,
            'totals' => [
                'total_commission'     => (float)$ibRow->total_commission,
                'withdrawn_commission' => (float)$ibRow->withdrawn_commission,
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

    /** GET /v1/client/ib/ib-clients */
    public static function ibClients(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT id, CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) AS name,
                    email, country, status, kyc_status, mt5_login,
                    total_deposits_amount, last_login, created_at
             FROM crm_clients WHERE ib_id=? ORDER BY id DESC LIMIT 200", [(int)$ibRow->id]
        ));
    }

    /** GET /v1/client/ib/wallet */
    public static function ibWallet(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::ok(['wallet' => ['comm_balance'=>0,'wallet_balance'=>0,'total_earned'=>0,'total_split'=>0], 'transactions' => []]);
        $ib     = (int)$ibRow->id;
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

    /** GET /v1/client/ib/ib-profile */
    public static function ibProfile(Request $req): void
    {
        $r = self::ibFor($req->userId());
        if (!$r) Response::error('You are not an Introducing Broker', 403);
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

    /** PUT /v1/client/ib/ib-profile  { name?, phone?, country?, company? } */
    public static function ibUpdateProfile(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::error('You are not an Introducing Broker', 403);
        \dbAffect(
            "UPDATE crm_ibs SET name=?, phone=?, country=?, company=? WHERE id=?",
            [$req->str('name'), $req->str('phone'), $req->str('country'), $req->str('company'), (int)$ibRow->id]
        );
        Response::ok(null, null, 'Profile updated');
    }

    /** GET /v1/client/ib/ib-notifications */
    public static function ibNotifications(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::ok([]);
        Response::ok(\dbRows(
            "SELECT id,title,message,link,is_read,created_at FROM crm_notifications
             WHERE user_type='ib' AND user_id=? ORDER BY id DESC LIMIT 100", [(int)$ibRow->id]
        ));
    }

    /** POST /v1/client/ib/ib-notifications/{id}/read */
    public static function ibMarkNotification(Request $req): void
    {
        $ibRow = self::ibFor($req->userId());
        if (!$ibRow) Response::error('You are not an Introducing Broker', 403);
        \dbAffect("UPDATE crm_notifications SET is_read=1 WHERE id=? AND user_type='ib' AND user_id=?", [(int)$req->param('id'), (int)$ibRow->id]);
        Response::ok(null, null, 'Marked as read');
    }

    /** GET /v1/client/profile */
    public static function profile(Request $req): void
    {
        $r = $req->auth['row'];
        Response::ok([
            'id'         => (int)$r->id,
            'email'      => $r->email,
            'first_name' => $r->first_name,
            'last_name'  => $r->last_name,
            'phone'      => $r->phone,
            'country'    => $r->country,
            'city'       => $r->city,
            'address'    => $r->address,
            'kyc_status' => $r->kyc_status,
            'kyc_level'  => (int)($r->kyc_level ?? 0),
            'status'     => $r->status,
            'created_at' => $r->created_at,
        ]);
    }

    /** PUT /v1/client/profile  { phone, city, address, country } */
    public static function updateProfile(Request $req): void
    {
        \dbAffect(
            "UPDATE crm_clients SET phone=?, city=?, address=?, country=?, updated_at=NOW() WHERE id=?",
            [$req->str('phone'), $req->str('city'), $req->str('address'), $req->str('country'), $req->userId()]
        );
        Response::ok(null, null, 'Profile updated');
    }

    /** GET /v1/client/account-groups — active account types the client can open. */
    public static function accountGroups(Request $req): void
    {
        $rows = \dbRows(
            "SELECT name, label, mt5_group, account_type, leverage_max, min_deposit, currency, description, is_default
             FROM crm_account_groups WHERE is_active=1 ORDER BY account_type, sort_order, id"
        );
        Response::ok(array_map(fn($r) => [
            'name'         => $r->name,
            'label'        => $r->label,
            'mt5_group'    => $r->mt5_group,
            'account_type' => $r->account_type,
            'leverage_max' => (int)$r->leverage_max,
            'min_deposit'  => (float)$r->min_deposit,
            'currency'     => $r->currency,
            'description'  => $r->description,
            'is_default'   => (int)$r->is_default,
        ], $rows));
    }

    /**
     * POST /v1/client/accounts
     * { mt5_group, leverage, label?, master_password, investor_password? }
     * Opens a real MT5 account on the bridge and links it. Live groups require an
     * active CRM account; demo groups are allowed for any verified client.
     */
    public static function createAccount(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'open_account', 5, 300);
        $client = $req->auth['row'];

        $group = trim($req->str('mt5_group'));
        $grp   = \dbRow("SELECT * FROM crm_account_groups WHERE mt5_group=? AND is_active=1", [$group]);
        if (!$grp) Response::error('Choose a valid account type', 422);

        $isDemo = $grp->account_type === 'demo';
        if (!$isDemo && ($client->status ?? '') !== 'active') {
            Response::error('Your account must be approved before opening a live trading account.', 403);
        }

        $lev = max(1, min((int)$grp->leverage_max ?: 3000, $req->int('leverage', 100)));
        $master   = trim((string)$req->input('master_password', ''));
        $investor = trim((string)$req->input('investor_password', ''));

        // MT5 password rules: >=8 chars with upper, lower and a digit.
        $rule = fn($p) => strlen($p) >= 8 && preg_match('/[A-Z]/', $p) && preg_match('/[a-z]/', $p) && preg_match('/[0-9]/', $p);
        if (!$rule($master)) Response::error('Master password needs 8+ chars with an uppercase, lowercase and a number.', 422);
        if ($investor === '') $investor = 'Inv' . random_int(1000, 9999) . 'x!';
        elseif (!$rule($investor)) Response::error('Investor password needs 8+ chars with an uppercase, lowercase and a number.', 422);
        elseif ($investor === $master) Response::error('Investor password must differ from the master password.', 422);

        $idem = \Api\Idempotency::begin($req, 'open_account');
        $res  = \apiPost('/api/User/create', [
            'login'            => 0,
            'name'             => trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? '')),
            'email'            => $client->email,
            'group'            => $group,
            'leverage'         => $lev,
            'masterPassword'   => $master,
            'investorPassword' => $investor,
        ]);

        if (empty($res['success'])) {
            $payload = ['success' => false, 'message' => $res['message'] ?? $res['error'] ?? 'The trading server could not open the account'];
            \Api\Idempotency::finish($idem, 502, $payload);
            Response::json($payload, 502);
        }

        $login = (int)($res['user']['login'] ?? $res['login'] ?? $res['Login'] ?? 0);
        if (!$login) {
            $payload = ['success' => false, 'message' => 'Account opened but no login was returned — contact support.'];
            \Api\Idempotency::finish($idem, 502, $payload);
            Response::json($payload, 502);
        }

        $existing  = \getClientAccounts($req->userId());
        $isPrimary = empty($existing);
        \addClientAccount($req->userId(), $login, $group, trim($req->str('label')) ?: ($grp->label ?? ''), $isPrimary);
        \dbAffect("UPDATE crm_client_accounts SET master_password=?, investor_password=? WHERE client_id=? AND mt5_login=?",
            [\crmEncrypt($master), \crmEncrypt($investor), $req->userId(), $login]);

        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New MT5 Account Opened',?, '/admin/trading_accounts', NOW())",
            ["A client opened a new {$grp->account_type} account #{$login} from the mobile app."]);

        $payload = ['success' => true, 'data' => ['login' => $login, 'account_type' => $grp->account_type, 'is_primary' => $isPrimary],
                    'message' => ucfirst($grp->account_type) . " account #{$login} created"];
        \Api\Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** GET /v1/client/promotions — active promo banners targeted to this client. */
    public static function promotions(Request $req): void
    {
        $country = (string)($req->auth['row']->country ?? '');
        $rows = \dbRows(
            "SELECT title, image_url, dark_image_url, link_url, target, target_countries
             FROM crm_banners
             WHERE is_active=1
               AND (starts_at IS NULL OR starts_at <= NOW())
               AND (expires_at IS NULL OR expires_at >= NOW())
             ORDER BY priority DESC, id DESC LIMIT 30"
        );
        $out = [];
        foreach ($rows as $r) {
            // Honour simple country targeting when present (JSON or CSV list).
            if (!empty($r->target_countries)) {
                $list = json_decode($r->target_countries, true);
                if (!is_array($list)) $list = array_filter(array_map('trim', explode(',', $r->target_countries)));
                if ($list && $country !== '' && !in_array($country, $list, true)) continue;
            }
            $out[] = [
                'title'      => $r->title,
                'image_url'  => $r->image_url,
                'dark_image' => $r->dark_image_url,
                'link_url'   => $r->link_url,
                'target'     => $r->target,
            ];
        }
        Response::ok($out);
    }

    /** GET /v1/client/copytrading/provider — this client's strategy-provider application status. */
    public static function providerStatus(Request $req): void
    {
        $app = \dbRow("SELECT id, mt5_login, display_name, status, created_at FROM crm_master_applications WHERE client_id=? ORDER BY id DESC LIMIT 1", [$req->userId()]);
        Response::ok(['application' => $app ?: null]);
    }

    /**
     * POST /v1/client/copytrading/become-provider
     * { mt5_login, display_name, description?, fee_percent? } — apply to be a strategy provider.
     */
    public static function becomeProvider(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'provider_apply', 5, 300);
        $cid   = $req->userId();
        $login = $req->int('mt5_login');
        $name  = trim($req->str('display_name'));
        $fee   = (float)$req->input('fee_percent', 0);

        if ($name === '') Response::error('Choose a public display name', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select one of your trading accounts', 422);
        }
        if (\dbRow("SELECT id FROM crm_master_applications WHERE client_id=? AND status='pending'", [$cid])) {
            Response::error('You already have a pending application', 409);
        }
        if ($fee < 0 || $fee > 50) Response::error('Performance fee must be between 0 and 50%', 422);

        \dbAffect(
            "INSERT INTO crm_master_applications (client_id,mt5_login,display_name,description,fee_percent,status,created_at)
             VALUES (?,?,?,?,?, 'pending', NOW())",
            [$cid, $login, $name, $req->str('description'), $fee]
        );
        $appId = self::lastId();
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Strategy Provider Application',?, '/admin/copy_trading.php', NOW())",
            ["A client applied to become a strategy provider ('{$name}', account #{$login})."]);
        $client = $req->auth['row'];
        \record_action([
            'actor_type'=>'client','actor_id'=>$cid,
            'actor_name'=>trim(($client->first_name ?? '').' '.($client->last_name ?? '')),
            'action_type'=>'client.become_provider','entity_type'=>'master_application','entity_id'=>$appId,
            'mt5_login'=>$login,
            'after_state'=>['status'=>'pending','display_name'=>$name,'fee_percent'=>$fee],
        ]);
        Response::created(['status' => 'pending'], 'Application submitted — we will review your trading account.');
    }

    /** GET /v1/client/copytrading/followers — clients currently copying this client's strategy (if they are a master). */
    public static function copyFollowers(Request $req): void
    {
        $master = \dbRow(
            "SELECT id, display_name, mt5_login, status, is_public, followers_count, return_30d_pct
             FROM ct_master_profiles WHERE client_id=? ORDER BY id DESC LIMIT 1",
            [$req->userId()]
        );
        if (!$master) Response::ok(['is_provider' => false, 'master' => null, 'followers' => []]);

        $followers = \dbRows(
            "SELECT s.id, s.follower_mt5_login, s.copy_mode, s.lot_multiplier, s.status, s.created_at, s.activated_at,
                    c.first_name, c.last_name, c.email
             FROM ct_user_subscriptions s
             JOIN crm_clients c ON c.id = s.client_id
             WHERE s.master_profile_id=?
             ORDER BY s.created_at DESC LIMIT 100",
            [(int)$master->id]
        );

        Response::ok(['is_provider' => true, 'master' => $master, 'followers' => $followers]);
    }

    private static function lastId(): int
    {
        global $crm_db;
        return (int)$crm_db->lastInsertId();
    }
}
