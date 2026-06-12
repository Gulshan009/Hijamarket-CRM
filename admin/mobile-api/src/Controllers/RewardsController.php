<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/**
 * Loyalty / cashback / rewards. Points are earned from approved deposits
 * (1 pt per unit deposited) plus any manual ledger adjustments, and spent on
 * catalog rewards. Tiers are derived from lifetime earned points.
 */
final class RewardsController
{
    private const TIERS = [
        ['name' => 'Bronze',   'min' => 0],
        ['name' => 'Silver',   'min' => 1000],
        ['name' => 'Gold',     'min' => 5000],
        ['name' => 'Platinum', 'min' => 20000],
    ];

    private static function points(int $cid): array
    {
        $deposited = (float)(\dbRow("SELECT COALESCE(SUM(amount),0) s FROM crm_deposits WHERE client_id=? AND status='approved'", [$cid])->s ?? 0);
        $ledgerPos = (int)(\dbRow("SELECT COALESCE(SUM(points),0) s FROM crm_loyalty_ledger WHERE client_id=? AND points>0", [$cid])->s ?? 0);
        $earned    = (int)floor($deposited) + $ledgerPos;
        $spent     = (int)(\dbRow("SELECT COALESCE(SUM(cost_points),0) s FROM crm_reward_redemptions WHERE client_id=? AND status<>'rejected'", [$cid])->s ?? 0);
        $balance   = max(0, $earned - $spent);

        $tier = self::TIERS[0]['name']; $next = null; $toNext = null;
        foreach (self::TIERS as $i => $t) {
            if ($earned >= $t['min']) {
                $tier = $t['name'];
                $next = self::TIERS[$i + 1] ?? null;
            }
        }
        if ($next) $toNext = $next['min'] - $earned;
        return ['balance' => $balance, 'earned' => $earned, 'spent' => $spent, 'tier' => $tier,
                'next_tier' => $next['name'] ?? null, 'points_to_next' => $toNext];
    }

    /** GET /v1/client/loyalty — points, tier, and recent point activity. */
    public static function loyalty(Request $req): void
    {
        $cid = $req->userId();
        $p   = self::points($cid);
        $ledger = \dbRows("SELECT points, reason, created_at FROM crm_loyalty_ledger WHERE client_id=? ORDER BY id DESC LIMIT 20", [$cid]);
        $redemptions = \dbRows(
            "SELECT r.id, w.title, r.cost_points, r.status, r.created_at
             FROM crm_reward_redemptions r JOIN crm_rewards w ON w.id=r.reward_id
             WHERE r.client_id=? ORDER BY r.id DESC LIMIT 20", [$cid]
        );
        Response::ok($p + ['ledger' => $ledger, 'redemptions' => $redemptions]);
    }

    /** GET /v1/client/rewards — redeemable catalog. */
    public static function rewards(Request $req): void
    {
        $rows = \dbRows("SELECT id, title, description, cost_points, image_url FROM crm_rewards WHERE is_active=1 ORDER BY sort_order, cost_points");
        Response::ok(array_map(fn($r) => [
            'id' => (int)$r->id, 'title' => $r->title, 'description' => $r->description,
            'cost_points' => (int)$r->cost_points, 'image_url' => $r->image_url,
        ], $rows));
    }

    /** POST /v1/client/rewards/{id}/redeem — spend points on a reward (admin fulfils). */
    public static function redeem(Request $req): void
    {
        \Api\RateLimit::write('client', $req->userId(), 'redeem', 10, 60);
        $cid = $req->userId();
        $rid = (int)$req->param('id');
        $reward = \dbRow("SELECT id, title, cost_points FROM crm_rewards WHERE id=? AND is_active=1", [$rid]);
        if (!$reward) Response::error('Reward not found', 404);

        $p = self::points($cid);
        if ($p['balance'] < (int)$reward->cost_points) Response::error('Not enough points for this reward', 422);

        \dbAffect("INSERT INTO crm_reward_redemptions (client_id,reward_id,cost_points,status,created_at) VALUES (?,?,?,'pending',NOW())",
            [$cid, $rid, (int)$reward->cost_points]);
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Reward Redemption',?, '/admin/clients.php', NOW())",
            ["A client redeemed '{$reward->title}' ({$reward->cost_points} pts) — please fulfil."]);
        Response::created(['reward' => $reward->title], 'Reward redeemed — our team will process it shortly.');
    }
}
