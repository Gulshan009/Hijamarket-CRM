<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Trading contests — integrates with the existing CRM contest feature
 * (crm_contests + crm_contest_participants). Lists open/active contests, lets a
 * client register one of their accounts, and serves the leaderboard. Scores
 * (profit_pct / lots_traded) are maintained by the CRM's contest sync.
 */
final class ContestsController
{
    private const SCORE_COL = [
        'profit_percent'  => 'profit_pct',
        'profit_absolute' => 'profit_pct',
        'lots_traded'     => 'lots_traded',
        'win_rate'        => 'win_count',
    ];

    /** GET /v1/client/contests — open/active contests with the client's join state. */
    public static function contests(Request $req): void
    {
        $cid  = $req->userId();
        $rows = \dbRows(
            "SELECT id, name, description, type, account_type, start_date, end_date, registration_ends,
                    prize_pool, prizes_json, max_participants, entry_fee, min_deposit, status, banner_url
             FROM crm_contests WHERE status IN ('open','active') ORDER BY start_date DESC, id DESC LIMIT 40"
        );
        $out = [];
        foreach ($rows as $r) {
            $joined  = (bool)\dbRow("SELECT id FROM crm_contest_participants WHERE contest_id=? AND client_id=?", [$r->id, $cid]);
            $players = (int)(\dbRow("SELECT COUNT(*) n FROM crm_contest_participants WHERE contest_id=?", [$r->id])->n ?? 0);
            $regOpen = empty($r->registration_ends) || strtotime($r->registration_ends) >= time();
            $out[] = [
                'id' => (int)$r->id, 'name' => $r->name, 'description' => $r->description,
                'type' => $r->type, 'account_type' => $r->account_type,
                'start_date' => $r->start_date, 'end_date' => $r->end_date,
                'prize_pool' => (float)$r->prize_pool, 'prizes' => $r->prizes_json ? json_decode($r->prizes_json, true) : null,
                'entry_fee' => (float)$r->entry_fee, 'min_deposit' => (float)$r->min_deposit,
                'players' => $players, 'max_participants' => (int)$r->max_participants,
                'status' => $r->status, 'banner_url' => $r->banner_url,
                'joined' => $joined, 'registration_open' => $regOpen,
            ];
        }
        Response::ok($out);
    }

    /** POST /v1/client/contests/{id}/join  { mt5_login } */
    public static function join(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'contest_join', 10, 60);
        $cid = $req->userId();
        $id  = (int)$req->param('id');
        $login = $req->int('mt5_login');

        $c = \dbRow("SELECT id, account_type, registration_ends, max_participants, status FROM crm_contests WHERE id=?", [$id]);
        if (!$c || !in_array($c->status, ['open', 'active'], true)) Response::error('Contest not available', 404);
        if (!empty($c->registration_ends) && strtotime($c->registration_ends) < time()) Response::error('Registration has closed', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select one of your trading accounts', 422);
        }
        if (\dbRow("SELECT id FROM crm_contest_participants WHERE contest_id=? AND client_id=?", [$id, $cid])) {
            Response::error('You have already joined this contest', 409);
        }
        if ((int)$c->max_participants > 0) {
            $n = (int)(\dbRow("SELECT COUNT(*) n FROM crm_contest_participants WHERE contest_id=?", [$id])->n ?? 0);
            if ($n >= (int)$c->max_participants) Response::error('This contest is full', 422);
        }

        $live = \apiGet("/api/account/{$login}");
        $bal  = (float)($live['balance'] ?? $live['Balance'] ?? 0);
        \dbAffect(
            "INSERT INTO crm_contest_participants (contest_id,client_id,mt5_login,initial_balance,current_balance,registered_at)
             VALUES (?,?,?,?,?,NOW())",
            [$id, $cid, $login, $bal, $bal]
        );
        Response::created(['contest_id' => $id], 'You have joined the contest. Good luck!');
    }

    /** GET /v1/client/contests/{id}/leaderboard */
    public static function leaderboard(Request $req): void
    {
        $cid = $req->userId();
        $id  = (int)$req->param('id');
        $type = (string)(\dbRow("SELECT type FROM crm_contests WHERE id=?", [$id])->type ?? 'profit_percent');
        $col  = self::SCORE_COL[$type] ?? 'profit_pct';

        $rows = \dbRows(
            "SELECT p.client_id, p.{$col} AS score, p.rank_pos, c.first_name, c.last_name
             FROM crm_contest_participants p JOIN crm_clients c ON c.id=p.client_id
             WHERE p.contest_id=? ORDER BY p.{$col} DESC, p.registered_at ASC LIMIT 100", [$id]
        );
        $board = []; $rank = 0;
        foreach ($rows as $r) {
            $rank++;
            $name = trim(($r->first_name ?? '') . ' ' . substr((string)($r->last_name ?? ''), 0, 1) . '.');
            $board[] = [
                'rank'   => $rank,
                'name'   => ((int)$r->client_id === $cid) ? 'You' : ($name ?: 'Trader'),
                'score'  => (float)$r->score,
                'metric' => $col,
                'is_you' => ((int)$r->client_id === $cid),
            ];
        }
        Response::ok($board);
    }
}
