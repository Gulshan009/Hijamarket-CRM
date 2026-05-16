<?php
/**
 * ReferralChainService — tree traversal helpers
 * Cached in-request to avoid repeated SQL for large trees
 */
class ReferralChainService
{
    private static array $uplineCache = [];
    private static array $downlineCache = [];

    /**
     * Get ordered upline chain for a user (their referrer, referrer's referrer, etc.)
     * Returns array of user objects, closest first.
     */
    public static function getUplineChain(int $userId, int $maxDepth = 20): array
    {
        $cacheKey = $userId.'_'.$maxDepth;
        if (isset(self::$uplineCache[$cacheKey])) return self::$uplineCache[$cacheKey];

        // Use recursive CTE for efficiency (1 query instead of 2*N queries)
        global $mlm_db;
        $stmt = $mlm_db->prepare("
            WITH RECURSIVE upline AS (
                SELECT u.id, u.referrer_id, u.current_level, u.first_name, u.last_name, u.email, u.status, 1 AS depth
                FROM mlm_users u
                WHERE u.id = (SELECT referrer_id FROM mlm_users WHERE id = ?)
                UNION ALL
                SELECT p.id, p.referrer_id, p.current_level, p.first_name, p.last_name, p.email, p.status, ul.depth + 1
                FROM mlm_users p
                INNER JOIN upline ul ON p.id = ul.referrer_id
                WHERE ul.depth < ?
            )
            SELECT id, referrer_id, current_level, first_name, last_name, email, status FROM upline ORDER BY depth ASC
        ");
        $stmt->execute([$userId, $maxDepth]);
        $chain = [];
        while ($row = $stmt->fetch()) {
            $chain[] = $row;
        }

        self::$uplineCache[$cacheKey] = $chain;
        return $chain;
    }

    /**
     * Get all downline user IDs (flat list, all depths).
     * Uses recursive CTE for performance on MySQL 8+.
     */
    public static function getDownlineIds(int $userId, int $maxDepth = 50): array
    {
        if (isset(self::$downlineCache[$userId])) return self::$downlineCache[$userId];

        global $mlm_db;
        // Raise session recursion limit to handle large networks, then restore
        $mlm_db->exec("SET SESSION cte_max_recursion_depth = 10000");
        $stmt = $mlm_db->prepare("
            WITH RECURSIVE tree AS (
                SELECT id, 1 AS depth FROM mlm_users WHERE referrer_id = ?
                UNION ALL
                SELECT u.id, t.depth + 1 FROM mlm_users u
                INNER JOIN tree t ON u.referrer_id = t.id
                WHERE t.depth < ?
            )
            SELECT id FROM tree
        ");
        $stmt->execute([$userId, $maxDepth]);
        $ids = array_column($stmt->fetchAll(PDO::FETCH_NUM), 0);

        self::$downlineCache[$userId] = $ids;
        return $ids;
    }

    /**
     * Get all direct referral IDs for a user.
     */
    public static function getDirectReferralIds(int $userId): array
    {
        $rows = mlmRows("SELECT id FROM mlm_users WHERE referrer_id=?", [$userId]);
        return array_column($rows, 'id');
    }

    /**
     * Get direct referral count for a user.
     */
    public static function countDirectReferrals(int $userId): int
    {
        return (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE referrer_id=?", [$userId]);
    }

    /**
     * Get business volume = sum of direct referrals' completed transaction amounts.
     */
    public static function getBusinessVolume(int $userId): float
    {
        $directIds = self::getDirectReferralIds($userId);
        if (empty($directIds)) return 0.0;
        $placeholders = implode(',', array_fill(0, count($directIds), '?'));
        $vol = mlmVal(
            "SELECT COALESCE(SUM(amount),0) FROM mlm_transactions
             WHERE user_id IN ($placeholders) AND status IN ('completed','locked','matured')",
            $directIds
        );
        return (float)$vol;
    }

    /**
     * Get monthly team volume for a user's entire downline.
     */
    public static function getTeamVolumeForMonth(int $userId, int $year, int $month): float
    {
        $downlineIds = self::getDownlineIds($userId);
        if (empty($downlineIds)) return 0.0;
        $placeholders = implode(',', array_fill(0, count($downlineIds), '?'));
        $params = array_merge($downlineIds, [$year, $month]);
        $vol = mlmVal(
            "SELECT COALESCE(SUM(amount),0) FROM mlm_transactions
             WHERE user_id IN ($placeholders)
               AND status IN ('completed','locked','matured')
               AND YEAR(created_at)=? AND MONTH(created_at)=?",
            $params
        );
        return (float)$vol;
    }

    /** Clear in-request caches (call after DB modifications). */
    public static function clearCache(): void
    {
        self::$uplineCache = [];
        self::$downlineCache = [];
    }
}
