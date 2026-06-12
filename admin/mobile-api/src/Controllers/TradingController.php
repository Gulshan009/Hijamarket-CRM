<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\RateLimit;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Per-account trading features (history, performance, MT5 password, leverage,
 * Islamic request). Thin wrappers over the MT5WebAPI bridge + CRM tables,
 * mirroring the web client portal. Every endpoint verifies the account belongs
 * to the authenticated client.
 */
final class TradingController
{
    private static function ownLogin(Request $req): int
    {
        $login = (int)$req->param('login');
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$req->userId(), $login])) {
            Response::forbidden('That account is not yours');
        }
        return $login;
    }

    /** GET /v1/client/accounts/{login}/history?days=30 */
    public static function history(Request $req): void
    {
        $login = self::ownLogin($req);
        $days  = min(365, max(1, $req->int('days', 30)));
        $to    = date('Y-m-d');
        $from  = date('Y-m-d', strtotime("-{$days} days"));

        $range   = \apiGet("/api/deal/{$login}/range?from={$from}&to={$to}");
        $summary = \apiGet("/api/deal/{$login}/summary?days={$days}");
        Response::ok([
            'from'    => $from,
            'to'      => $to,
            'deals'   => $range['deals'] ?? [],
            'summary' => empty($summary['error']) ? $summary : null,
        ]);
    }

    /** GET /v1/client/accounts/{login}/performance?days=90 */
    public static function performance(Request $req): void
    {
        $login = self::ownLogin($req);
        $days  = min(365, max(7, $req->int('days', 90)));
        $stats = \apiGet("/api/account/{$login}/stats?days={$days}");
        $curve = \apiGet("/api/account/{$login}/equity-curve?days={$days}");
        $pnl   = \apiGet("/api/account/{$login}/pnl");
        Response::ok([
            'stats'        => empty($stats['error']) ? $stats : null,
            'equity_curve' => $curve['points'] ?? $curve['curve'] ?? (is_array($curve) && !isset($curve['error']) ? $curve : []),
            'open'         => empty($pnl['error']) ? $pnl : null,
        ]);
    }

    /** GET /v1/client/accounts/{login}/statement?days=30 — account statement data for a period. */
    public static function statement(Request $req): void
    {
        $login = self::ownLogin($req);
        $days  = min(365, max(1, $req->int('days', 30)));
        $from  = date('Y-m-d', strtotime("-{$days} days"));
        $to    = date('Y-m-d');

        $account = \apiGet("/api/account/{$login}");
        $range   = \apiGet("/api/deal/{$login}/range?from={$from}&to={$to}");
        $summary = \apiGet("/api/deal/{$login}/summary?days={$days}");

        Response::ok([
            'login'     => $login,
            'from'      => $from,
            'to'        => $to,
            'generated' => date('c'),
            'account'   => empty($account['error']) ? $account : null,
            'deals'     => $range['deals'] ?? [],
            'summary'   => empty($summary['error']) ? $summary : null,
        ]);
    }

    /** POST /v1/client/accounts/{login}/password  { type, new_password, confirm_password } */
    public static function changePassword(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'mt5pw', 10, 300);
        $login = self::ownLogin($req);
        $type  = $req->str('type') === 'investor' ? 'investor' : 'master';
        $new   = (string)$req->input('new_password', '');
        $confirm = (string)$req->input('confirm_password', '');

        if (!password_verify($confirm, $req->auth['row']->password)) Response::error('Account password confirmation is incorrect', 401);
        if (strlen($new) < 8) Response::error('New trading password must be at least 8 characters', 422);

        $res = \apiPost("/api/account/{$login}/password", ['type' => $type, 'password' => $new]);
        if (empty($res['success'])) Response::error($res['error'] ?? $res['message'] ?? 'MT5 rejected the password change', 502);

        $col = $type === 'investor' ? 'investor_password' : 'master_password';
        \dbAffect("UPDATE crm_client_accounts SET {$col}=? WHERE client_id=? AND mt5_login=?",
            [\crmEncrypt($new), $req->userId(), $login]);
        Response::ok(null, null, ucfirst($type) . ' password updated');
    }

    /** POST /v1/client/accounts/{login}/leverage  { requested_leverage, reason? } — admin-reviewed request */
    public static function leverage(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'lev', 10, 300);
        $login = self::ownLogin($req);
        $lev   = $req->int('requested_leverage');
        if ($lev < 1 || $lev > 3000) Response::error('Choose a leverage between 1 and 3000', 422);

        $live = \apiGet("/api/account/{$login}");
        $cur  = (int)($live['leverage'] ?? $live['Leverage'] ?? 0);
        \dbAffect(
            "INSERT INTO crm_leverage_requests (client_id,mt5_login,current_leverage,requested_leverage,reason,status,created_at)
             VALUES (?,?,?,?,?, 'pending', NOW())",
            [$req->userId(), $login, $cur, $lev, $req->str('reason')]
        );
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Leverage Change Request',?, '/admin/leverage_requests',NOW())",
            ["A client requested leverage 1:{$lev} on #{$login}."]);
        Response::created(['status' => 'pending'], 'Leverage change requested');
    }

    /** POST /v1/client/accounts/{login}/islamic  { reason? } — swap-free request */
    public static function islamic(Request $req): void
    {
        $login = self::ownLogin($req);
        if (\dbRow("SELECT id FROM crm_islamic_requests WHERE client_id=? AND mt5_login=? AND status='pending'", [$req->userId(), $login])) {
            Response::error('You already have a pending request for this account', 409);
        }
        \dbAffect("INSERT INTO crm_islamic_requests (client_id,mt5_login,reason,status,created_at,updated_at)
                   VALUES (?,?,?, 'pending', NOW(), NOW())", [$req->userId(), $login, $req->str('reason')]);
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Islamic Account Request',?, '/admin/client_requests',NOW())",
            ["A client requested a swap-free (Islamic) account on #{$login}."]);
        Response::created(['status' => 'pending'], 'Swap-free account requested');
    }
}
