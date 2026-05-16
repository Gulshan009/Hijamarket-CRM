<?php
/**
 * LevelAdvancementService — dual-criteria promotion engine
 */
class LevelAdvancementService
{
    /**
     * Check and execute promotion for a single user.
     * Returns true if user was promoted, false otherwise.
     */
    public static function checkAndPromote(int $userId, bool $cascade = true): bool
    {
        $user = mlmRow("SELECT id, current_level, referrer_id FROM mlm_users WHERE id=? AND status='active'", [$userId]);
        if (!$user) return false;

        $promoted = false;
        $currentLevel = (int)$user->current_level;
        $nextLevel = $currentLevel + 1;

        if ($nextLevel > MLM_MAX_LEVELS) return false;

        $req = mlmRow("SELECT * FROM mlm_level_requirements WHERE level=?", [$nextLevel]);
        if (!$req) return false;

        $directRefs  = ReferralChainService::countDirectReferrals($userId);
        $bizVol      = ReferralChainService::getBusinessVolume($userId);

        if ($directRefs >= (int)$req->required_direct_refs && $bizVol >= (float)$req->required_business_volume) {
            mlmAffect("UPDATE mlm_users SET current_level=? WHERE id=?", [$nextLevel, $userId]);
            mlmExec(
                "INSERT INTO mlm_level_history (user_id, from_level, to_level, reason) VALUES (?,?,?,?)",
                [$userId, $currentLevel, $nextLevel, "Auto: {$directRefs} refs, \${$bizVol} volume"]
            );
            mlmNotify($userId, "Level Up! 🎉", "Congratulations! You have been promoted to Level {$nextLevel}.", 'success');
            $promoted = true;

            // Check if they can advance further (multiple levels in one pass)
            if ($cascade && $nextLevel < MLM_MAX_LEVELS) {
                self::checkAndPromote($userId, true);
            }
        }

        return $promoted;
    }

    /**
     * Batch check all active users (for cron job).
     * Returns count of users promoted.
     */
    public static function runBatchCheck(): int
    {
        $users = mlmRows("SELECT id FROM mlm_users WHERE status='active' ORDER BY current_level ASC");
        $count = 0;
        foreach ($users as $u) {
            if (self::checkAndPromote((int)$u->id, false)) {
                $count++;
                ReferralChainService::clearCache();
            }
        }
        return $count;
    }

    /**
     * Check advancement after a specific user makes a transaction
     * (check their referrer, not them).
     */
    public static function checkAfterTransaction(int $buyerUserId): void
    {
        $buyer = mlmRow("SELECT referrer_id FROM mlm_users WHERE id=?", [$buyerUserId]);
        if ($buyer && $buyer->referrer_id) {
            self::checkAndPromote((int)$buyer->referrer_id, true);
        }
    }

    /**
     * Get progress metrics for a user toward next level.
     */
    public static function getProgress(int $userId): array
    {
        $user = mlmRow("SELECT current_level FROM mlm_users WHERE id=?", [$userId]);
        if (!$user) return [];

        $currentLevel = (int)$user->current_level;
        $nextLevel    = $currentLevel + 1;

        if ($nextLevel > MLM_MAX_LEVELS) {
            return ['at_max' => true, 'current_level' => $currentLevel];
        }

        $req = mlmRow("SELECT * FROM mlm_level_requirements WHERE level=?", [$nextLevel]);
        if (!$req) return [];

        $directRefs = ReferralChainService::countDirectReferrals($userId);
        $bizVol     = ReferralChainService::getBusinessVolume($userId);

        $refsNeeded = (int)$req->required_direct_refs;
        $volNeeded  = (float)$req->required_business_volume;

        return [
            'at_max'         => false,
            'current_level'  => $currentLevel,
            'next_level'     => $nextLevel,
            'direct_refs'    => $directRefs,
            'refs_needed'    => $refsNeeded,
            'refs_pct'       => $refsNeeded > 0 ? min(100, round($directRefs / $refsNeeded * 100, 1)) : 100,
            'refs_done'      => $directRefs >= $refsNeeded,
            'biz_volume'     => $bizVol,
            'vol_needed'     => $volNeeded,
            'vol_pct'        => $volNeeded > 0 ? min(100, round($bizVol / $volNeeded * 100, 1)) : 100,
            'vol_done'       => $bizVol >= $volNeeded,
            'eligible'       => $directRefs >= $refsNeeded && $bizVol >= $volNeeded,
        ];
    }
}
