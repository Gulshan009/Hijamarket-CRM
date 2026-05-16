<?php
/**
 * PrimeX — RankService
 *
 * Handles all rank-related logic:
 *  - Computing a user's current rank from their referral network
 *  - Bulk rank refresh across all users
 *  - Referral chain walking
 */
class RankService
{
    // ── Compute and persist rank for a single user ─────────────────────────
    /**
     * Recomputes and stores the user's current rank.
     * Returns the new rank level (0 = no rank yet).
     */
    public static function computeAndSave(int $userId): int
    {
        $rank = self::computeRank($userId);

        $old = (int) pxVal("SELECT current_rank FROM rank_user_profiles WHERE id=?", [$userId]);
        pxAffect("UPDATE rank_user_profiles SET current_rank=?, updated_at=NOW() WHERE id=?", [$rank, $userId]);

        if ($rank !== $old) {
            pxExec(
                "INSERT INTO rank_history (user_id, from_rank, to_rank, notes) VALUES (?,?,?,?)",
                [$userId, $old, $rank, 'Auto-computed']
            );
            if ($rank > $old) {
                $def = pxRow("SELECT label FROM rank_definitions WHERE rank_level=?", [$rank]);
                pxNotify($userId, 'Rank Up! 🎉',
                    "Congratulations! You have reached Rank {$rank}" . ($def ? " ({$def->label})" : '') . '.',
                    'success');
            }
        }

        return $rank;
    }

    // ── Core rank computation (no DB write) ────────────────────────────────
    /**
     * Returns the highest rank level the user qualifies for (0 if none).
     * Sequential: stops at the first unmet requirement.
     */
    public static function computeRank(int $userId): int
    {
        $definitions = pxRows(
            "SELECT * FROM rank_definitions ORDER BY rank_level ASC"
        );

        $achievedRank = 0;

        foreach ($definitions as $def) {
            if ($def->required_ref_rank === null) {
                // Base rank: count active direct referrals with min deposit
                $count = (int) pxVal(
                    "SELECT COUNT(*) FROM rank_referral_links rl
                     JOIN rank_user_profiles u ON u.id = rl.referee_id
                     WHERE rl.referrer_id = ?
                       AND u.is_active = 1
                       AND u.initial_deposit >= ?",
                    [$userId, $def->min_deposit]
                );
            } else {
                // Higher rank: count direct referrals who have AT LEAST the required rank
                $count = (int) pxVal(
                    "SELECT COUNT(*) FROM rank_referral_links rl
                     JOIN rank_user_profiles u ON u.id = rl.referee_id
                     WHERE rl.referrer_id = ?
                       AND u.is_active = 1
                       AND u.current_rank >= ?",
                    [$userId, (int) $def->required_ref_rank]
                );
            }

            if ($count >= $def->direct_refs_required) {
                $achievedRank = (int) $def->rank_level;
            } else {
                // Sequential — stop at first failure
                break;
            }
        }

        return $achievedRank;
    }

    // ── Refresh all users iteratively (multiple passes) ────────────────────
    /**
     * Recomputes ranks for ALL active users.
     * Multiple passes ensure dependent ranks stabilise (Rank N depends on Rank N-1).
     * Returns [ 'users_updated' => int, 'passes' => int ]
     */
    public static function refreshAll(int $maxPasses = 8): array
    {
        $users = pxRows("SELECT id FROM rank_user_profiles ORDER BY id ASC");
        $passes = 0;
        $totalUpdates = 0;
        $rankChanges  = [];

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $changes = 0;
            foreach ($users as $u) {
                $newRank = self::computeRank((int) $u->id);
                $old     = (int) pxVal("SELECT current_rank FROM rank_user_profiles WHERE id=?", [$u->id]);
                if ($newRank !== $old) {
                    pxAffect(
                        "UPDATE rank_user_profiles SET current_rank=?, updated_at=NOW() WHERE id=?",
                        [$newRank, $u->id]
                    );
                    if ($newRank > $old) {
                        pxExec(
                            "INSERT INTO rank_history (user_id, from_rank, to_rank, notes) VALUES (?,?,?,?)",
                            [$u->id, $old, $newRank, 'Bulk refresh pass '.$pass]
                        );
                    }
                    $rankChanges[] = [
                        'user_id'  => (int) $u->id,
                        'old_rank' => $old,
                        'new_rank' => $newRank,
                    ];
                    $changes++;
                    $totalUpdates++;
                }
            }
            $passes++;
            if ($changes === 0) break; // stable — no more changes
        }

        return [
            'users_updated' => $totalUpdates,
            'passes'        => $passes,
            'total_updated' => $totalUpdates,  // alias for backwards compat
            'rank_changes'  => $rankChanges,
        ];
    }

    // ── Walk upline chain (max 7 levels) ───────────────────────────────────
    /**
     * Returns an ordered array of upline profiles, starting from direct referrer.
     * Each element: { level, user_id, name, rank, is_active }
     */
    public static function getUplineChain(int $userId, int $maxLevels = 7): array
    {
        $chain = [];
        $currentId = $userId;

        for ($level = 1; $level <= $maxLevels; $level++) {
            $link = pxRow(
                "SELECT referrer_id FROM rank_referral_links WHERE referee_id=?",
                [$currentId]
            );
            if (!$link) break;

            $referrer = pxRow(
                "SELECT id, first_name, last_name, current_rank, is_active
                 FROM rank_user_profiles WHERE id=?",
                [(int) $link->referrer_id]
            );
            if (!$referrer) break;

            $chain[] = (object)[
                'level'     => $level,
                'user_id'   => (int) $referrer->id,
                'name'      => trim($referrer->first_name.' '.$referrer->last_name),
                'rank'      => (int) $referrer->current_rank,
                'is_active' => (bool) $referrer->is_active,
            ];

            $currentId = (int) $referrer->id;
        }

        return $chain;
    }

    // ── Get direct referrals for a user ────────────────────────────────────
    public static function getDirectReferrals(int $userId): array
    {
        return pxRows(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.current_rank,
                    u.initial_deposit, u.is_active, u.joined_at
             FROM rank_referral_links rl
             JOIN rank_user_profiles u ON u.id = rl.referee_id
             WHERE rl.referrer_id = ?
             ORDER BY u.joined_at DESC",
            [$userId]
        );
    }

    // ── Rank label helper ──────────────────────────────────────────────────
    public static function rankLabel(int $rank): string
    {
        if ($rank === 0) return 'Unranked';
        $def = pxRow("SELECT label FROM rank_definitions WHERE rank_level=?", [$rank]);
        return $def ? "Rank {$rank} ({$def->label})" : "Rank {$rank}";
    }

    // ── Commission % for a rank level ─────────────────────────────────────
    public static function commissionPct(int $rank): float
    {
        $def = pxRow("SELECT commission_pct FROM rank_definitions WHERE rank_level=?", [$rank]);
        return $def ? (float) $def->commission_pct : 0.0;
    }
}
