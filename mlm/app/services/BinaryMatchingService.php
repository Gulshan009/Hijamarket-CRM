<?php
/**
 * BinaryMatchingService — Big-leg / Small-leg binary matching income
 *
 * Algorithm (mirrors the old CRM's tbl_matching_income):
 *
 *  For each eligible user (level >= 1, active, has direct referrals):
 *    1. Identify the BIGGEST direct-child branch (by cumulative ALL-TIME investment volume).
 *    2. Big Leg   = that branch's total volume.
 *    3. Combined  = total downline volume − big leg.
 *    4. Matched   = min(big leg, combined).
 *    5. New match = Matched − prev_matched (from mlm_matching_carry — cumulative already paid).
 *    6. Carry fwd = |big leg − combined| (the unbalanced excess, informational).
 *    7. Bonus     = new_match × matching_pct (default 3%).
 *
 *  If bonus > 0:
 *    - Credit user's wallet_balance.
 *    - Insert mlm_commissions record (type='matching').
 *    - Update mlm_matching_carry.matched_paid += new_match.
 *    - Notify user.
 */
class BinaryMatchingService
{
    // ── Main batch runner ─────────────────────────────────────────────────────

    /**
     * Run a binary matching income batch.
     *
     * @param string $periodFrom  e.g. '2026-03-01'
     * @param string $periodTo    e.g. '2026-03-22'
     * @param int    $adminId     Who triggered this run
     * @param float  $matchingPct e.g. 0.03 for 3%
     * @param string $label       Display label for this run
     * @return array  Summary of results
     */
    public static function runBatch(
        string $periodFrom,
        string $periodTo,
        int    $adminId,
        float  $matchingPct = 0.03,
        string $label       = ''
    ): array {
        if (!$label) {
            $label = 'Matching Run ' . date('d M Y', strtotime($periodTo));
        }

        // Create run header
        $runId = (int)mlmExec(
            "INSERT INTO mlm_matching_runs (label, period_from, period_to, matching_pct, status, run_by)
             VALUES (?, ?, ?, ?, 'processing', ?)",
            [$label, $periodFrom, $periodTo, $matchingPct, $adminId]
        );

        $paidCount    = 0;
        $skippedCount = 0;
        $totalPaid    = 0.0;

        try {
            // All active users with at least one direct referral
            $users = mlmRows(
                "SELECT DISTINCT u.id, u.current_level, u.email, u.first_name
                 FROM mlm_users u
                 WHERE u.status = 'active'
                   AND u.current_level >= 1
                   AND EXISTS (
                     SELECT 1 FROM mlm_referrals r WHERE r.referrer_id = u.id
                   )
                 ORDER BY u.id",
                []
            );

            foreach ($users as $user) {
                $result = self::processUser(
                    $runId, (int)$user->id, $matchingPct, $periodFrom, $periodTo
                );
                if ($result['paid']) {
                    $paidCount++;
                    $totalPaid += $result['bonus'];
                } else {
                    $skippedCount++;
                }
            }

            // Mark run complete
            mlmAffect(
                "UPDATE mlm_matching_runs
                 SET status='completed', total_users=?, paid_count=?, skipped_count=?, total_paid=?, completed_at=NOW()
                 WHERE id=?",
                [count($users), $paidCount, $skippedCount, $totalPaid, $runId]
            );

            AuditLogger::log('matching_income_run', 'mlm_matching_runs', $runId, null, [
                'label'       => $label,
                'period_from' => $periodFrom,
                'period_to'   => $periodTo,
                'pct'         => $matchingPct,
                'paid_count'  => $paidCount,
                'total_paid'  => $totalPaid,
            ]);

        } catch (Exception $e) {
            mlmAffect("UPDATE mlm_matching_runs SET status='processing', notes=? WHERE id=?",
                ['Run failed: ' . $e->getMessage(), $runId]);
            throw $e;
        }

        return [
            'run_id'        => $runId,
            'label'         => $label,
            'paid_count'    => $paidCount,
            'skipped_count' => $skippedCount,
            'total_paid'    => $totalPaid,
            'matching_pct'  => $matchingPct,
        ];
    }

    // ── Process a single user ─────────────────────────────────────────────────

    private static function processUser(
        int    $runId,
        int    $userId,
        float  $matchingPct,
        string $periodFrom,
        string $periodTo
    ): array {
        // 1. Get all direct children
        $children = mlmRows(
            "SELECT user_id FROM mlm_referrals WHERE referrer_id=?",
            [$userId]
        );
        if (empty($children)) {
            return ['paid' => false, 'bonus' => 0];
        }

        // 2. For each child, calculate their branch volume (child + all descendants)
        $bigLegUserId = null;
        $bigLegAmt    = 0.0;
        $totalBiz     = 0.0;

        foreach ($children as $child) {
            $childId  = (int)$child->user_id;
            $branchVol = self::getBranchVolume($childId);
            $totalBiz += $branchVol;
            if ($branchVol > $bigLegAmt) {
                $bigLegAmt    = $branchVol;
                $bigLegUserId = $childId;
            }
        }

        if ($totalBiz <= 0) {
            self::insertSkipped($runId, $userId, $bigLegUserId, $totalBiz, $bigLegAmt, $matchingPct);
            return ['paid' => false, 'bonus' => 0];
        }

        $combinedAmt = $totalBiz - $bigLegAmt;             // everything except the big leg
        $matchedNow  = min($bigLegAmt, $combinedAmt);      // the balanced portion
        $carryFwd    = abs($bigLegAmt - $combinedAmt);     // unmatched excess (informational)

        // 3. Previous cumulative matched already paid
        $carry = mlmRow("SELECT matched_paid FROM mlm_matching_carry WHERE user_id=?", [$userId]);
        $prevMatched = $carry ? (float)$carry->matched_paid : 0.0;

        $newMatched = max(0.0, round($matchedNow - $prevMatched, 2));
        $bonus      = round($newMatched * $matchingPct, 2);

        if ($bonus <= 0 || $newMatched <= 0) {
            self::insertSkipped($runId, $userId, $bigLegUserId, $totalBiz, $bigLegAmt, $matchingPct,
                $prevMatched, $matchedNow, $newMatched, $carryFwd, $combinedAmt);
            return ['paid' => false, 'bonus' => 0];
        }

        // 4. Credit wallet
        mlmAffect(
            "UPDATE mlm_users SET wallet_balance=wallet_balance+? WHERE id=?",
            [$bonus, $userId]
        );

        // 5. Insert commission record
        $commId = (int)mlmExec(
            "INSERT INTO mlm_commissions
             (user_id, source_user_id, type, amount, status, notes)
             VALUES (?, NULL, 'matching', ?, 'paid',?)",
            [$userId, $bonus,
             sprintf('Binary matching: new_matched=%s carry_fwd=%s pct=%.1f%%',
                     number_format($newMatched,2), number_format($carryFwd,2), $matchingPct*100)]
        );

        // 6. Update carry (cumulative matched paid)
        mlmAffect(
            "INSERT INTO mlm_matching_carry (user_id, matched_paid, last_run_id)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE matched_paid=matched_paid+?, last_run_id=?",
            [$userId, $newMatched, $runId, $newMatched, $runId]
        );

        // 7. Log per-run detail
        mlmExec(
            "INSERT INTO mlm_matching_income
             (run_id, user_id, big_leg_user_id, total_business, big_leg_amount, combined_amount,
              prev_matched, matched_amount, new_matched, carry_forward, bonus_pct, bonus_amount, status, commission_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'paid',?)",
            [$runId, $userId, $bigLegUserId, $totalBiz, $bigLegAmt, $combinedAmt,
             $prevMatched, $matchedNow, $newMatched, $carryFwd, $matchingPct, $bonus, $commId]
        );

        // 8. Mark commission paid_at
        mlmAffect("UPDATE mlm_commissions SET paid_at=NOW() WHERE id=?", [$commId]);

        mlmNotify($userId, 'Matching Income Credited',
            money($bonus) . ' binary matching income credited to your wallet.',
            'success', MLM_USER_URL . '/commissions.php?type=matching');

        return ['paid' => true, 'bonus' => $bonus];
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Get total ALL-TIME investment volume for a user and their entire downline.
     * Uses stored `total_invested` on mlm_users for performance.
     */
    public static function getBranchVolume(int $rootUserId): float
    {
        $ids = ReferralChainService::getDownlineIds($rootUserId);
        $ids[] = $rootUserId; // include the root
        $ids = array_map('intval', $ids);

        if (empty($ids)) return 0.0;

        return (float)mlmVal(
            'SELECT COALESCE(SUM(total_invested),0) FROM mlm_users WHERE id IN (' .
            implode(',', $ids) . ')',
            []
        );
    }

    /**
     * Get the current matching breakdown for a single user (for display).
     */
    public static function getUserBreakdown(int $userId): array
    {
        $children = mlmRows("SELECT user_id FROM mlm_referrals WHERE referrer_id=?", [$userId]);
        if (empty($children)) {
            return ['eligible' => false, 'reason' => 'No direct referrals'];
        }

        $bigLegUserId = null; $bigLegAmt = 0.0; $totalBiz = 0.0;
        $branches = [];
        foreach ($children as $c) {
            $cId = (int)$c->user_id;
            $vol = self::getBranchVolume($cId);
            $u   = mlmRow("SELECT first_name, last_name, email FROM mlm_users WHERE id=?", [$cId]);
            $branches[] = ['user_id'=>$cId, 'vol'=>$vol, 'name'=>$u?trim($u->first_name.' '.$u->last_name):''];
            $totalBiz += $vol;
            if ($vol > $bigLegAmt) { $bigLegAmt = $vol; $bigLegUserId = $cId; }
        }

        usort($branches, fn($a,$b)=>$b['vol']<=>$a['vol']);

        $combinedAmt = $totalBiz - $bigLegAmt;
        $matchedNow  = min($bigLegAmt, $combinedAmt);
        $carryFwd    = abs($bigLegAmt - $combinedAmt);
        $carry       = mlmRow("SELECT matched_paid FROM mlm_matching_carry WHERE user_id=?", [$userId]);
        $prevMatched = $carry ? (float)$carry->matched_paid : 0.0;
        $newMatched  = max(0.0, round($matchedNow - $prevMatched, 2));
        $pct         = (float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='matching_pct'") ?? 0.03);
        $potentialBonus = round($newMatched * $pct, 2);

        return [
            'eligible'        => true,
            'total_business'  => $totalBiz,
            'big_leg_user_id' => $bigLegUserId,
            'big_leg_amount'  => $bigLegAmt,
            'combined_amount' => $combinedAmt,
            'matched_amount'  => $matchedNow,
            'carry_forward'   => $carryFwd,
            'prev_matched'    => $prevMatched,
            'new_matched'     => $newMatched,
            'potential_bonus' => $potentialBonus,
            'matching_pct'    => $pct,
            'branches'        => $branches,
        ];
    }

    // ── Revert a run ─────────────────────────────────────────────────────────

    public static function revertRun(int $runId, int $adminId): array
    {
        $run = mlmRow("SELECT * FROM mlm_matching_runs WHERE id=?", [$runId]);
        if (!$run) return ['ok' => false, 'msg' => 'Run not found.'];
        if ($run->status === 'reverted') return ['ok' => false, 'msg' => 'Run already reverted.'];

        global $mlm_db;
        $mlm_db->beginTransaction();
        try {
            // Get all paid entries for this run
            $entries = mlmRows(
                "SELECT mi.*, mc.amount AS comm_amount
                 FROM mlm_matching_income mi
                 LEFT JOIN mlm_commissions mc ON mc.id=mi.commission_id
                 WHERE mi.run_id=? AND mi.status='paid'",
                [$runId]
            );

            foreach ($entries as $e) {
                // Deduct wallet
                mlmAffect(
                    "UPDATE mlm_users SET wallet_balance=GREATEST(0,wallet_balance-?) WHERE id=?",
                    [(float)$e->bonus_amount, (int)$e->user_id]
                );
                // Cancel commission
                if ($e->commission_id) {
                    mlmAffect("UPDATE mlm_commissions SET status='cancelled' WHERE id=?", [$e->commission_id]);
                }
                // Reduce carry
                mlmAffect(
                    "UPDATE mlm_matching_carry SET matched_paid=GREATEST(0,matched_paid-?) WHERE user_id=?",
                    [(float)$e->new_matched, (int)$e->user_id]
                );
                // Mark entry reverted
                mlmAffect("UPDATE mlm_matching_income SET status='reverted' WHERE id=?", [(int)$e->id]);
            }

            mlmAffect("UPDATE mlm_matching_runs SET status='reverted' WHERE id=?", [$runId]);
            $mlm_db->commit();

            AuditLogger::log('matching_income_revert', 'mlm_matching_runs', $runId,
                ['status' => 'completed'], ['status' => 'reverted', 'reverted_by' => $adminId]);

            return ['ok' => true, 'msg' => 'Run reverted. ' . count($entries) . ' entries reversed.'];
        } catch (Exception $e) {
            $mlm_db->rollBack();
            return ['ok' => false, 'msg' => 'Revert failed: ' . $e->getMessage()];
        }
    }

    // ── Private: insert skipped row ───────────────────────────────────────────

    private static function insertSkipped(
        int   $runId, int $userId, ?int $bigLegUserId,
        float $totalBiz, float $bigLegAmt, float $matchingPct,
        float $prevMatched=0, float $matchedNow=0,
        float $newMatched=0, float $carryFwd=0, float $combinedAmt=0
    ): void {
        mlmExec(
            "INSERT INTO mlm_matching_income
             (run_id, user_id, big_leg_user_id, total_business, big_leg_amount, combined_amount,
              prev_matched, matched_amount, new_matched, carry_forward, bonus_pct, bonus_amount, status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,0,'skipped')",
            [$runId, $userId, $bigLegUserId, $totalBiz, $bigLegAmt, $combinedAmt,
             $prevMatched, $matchedNow, $newMatched, $carryFwd, $matchingPct]
        );
    }
}
