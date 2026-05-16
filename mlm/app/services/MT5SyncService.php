<?php
/**
 * MT5SyncService — sync equity, deposits & withdrawals from MT5WebAPI
 */
class MT5SyncService
{
    /**
     * Sync a single MT5 account's equity AND balance operations from the API.
     * Updates: current_equity, initial_deposit (from MT5 deposits), total_withdrawn (from MT5 withdrawals),
     *          mt5_total_deposits, mt5_total_withdrawals, first_deposit_at, last_synced_at, last_synced_deals_at.
     */
    public static function syncAccount(int $mt5AccountId): array
    {
        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AccountId]);
        if (!$acct) return ['error' => 'Account not found'];

        // 1) Fetch current equity (non-fatal — continue with balance ops even if equity fails)
        $equityError = null;
        $res = mt5Get("/api/accounts/{$acct->mt5_login}");
        if ($res['success'] ?? false) {
            $equity = (float)($res['equity'] ?? $res['balance'] ?? $acct->current_equity);
        } else {
            // Fallback: try profile endpoint which works for accounts the /accounts/ endpoint misses
            $profileRes = mt5Get("/api/account/{$acct->mt5_login}/profile");
            if ($profileRes['success'] ?? false) {
                $info    = $profileRes['account'] ?? $profileRes;
                $equity  = (float)($info['equity'] ?? $info['Equity'] ?? $info['balance'] ?? $info['Balance'] ?? $acct->current_equity);
            } else {
                $equityError = $res['error'] ?? 'MT5 equity API error';
                $equity = (float)$acct->current_equity; // keep existing
            }
        }

        // 2) Fetch ALL balance operations from deal history (use epoch start — accounts may predate MLM records)
        $balOps = self::fetchBalanceOps((int)$acct->mt5_login, '2020-01-01');

        // 3) Use MT5 deposits as the authoritative investment amount
        $mt5Deposits    = $balOps['total_deposits']    ?? (float)$acct->initial_deposit;
        $mt5Withdrawals = $balOps['total_withdrawals'] ?? (float)$acct->total_withdrawn;
        $firstDeposit   = $balOps['first_deposit_at']  ?? $acct->first_deposit_at;

        // Update initial_deposit from MT5 deposits (drives the 2x cap computed column)
        // Update total_withdrawn from MT5 withdrawals (drives withdrawal limit checks)
        mlmAffect(
            "UPDATE mlm_mt5_accounts
             SET current_equity=?, initial_deposit=?, total_withdrawn=?,
                 mt5_total_deposits=?, mt5_total_withdrawals=?,
                 first_deposit_at=?, last_synced_at=NOW(), last_synced_deals_at=NOW()
             WHERE id=?",
            [$equity, $mt5Deposits, $mt5Withdrawals,
             $mt5Deposits, $mt5Withdrawals,
             $firstDeposit, $mt5AccountId]
        );

        // Recalc withdrawal limits with fresh data
        $isRoboFund = ($acct->service_type ?? 'copy_trading') === 'robofund';
        $profit = $equity - $mt5Deposits;
        if ($isRoboFund) {
            $maxWithdrawable = null;
            $available = max(0, $equity - $mt5Withdrawals);
        } else {
            $maxWithdrawable = $mt5Deposits * 2;
            $available = max(0, min($equity, $maxWithdrawable - $mt5Withdrawals));
        }

        return [
            'success'             => true,
            'equity'              => $equity,
            'equity_warning'      => $equityError,
            'profit'              => $profit,
            'max_withdrawable'    => $maxWithdrawable,
            'available'           => $available,
            'mt5_total_deposits'  => $mt5Deposits,
            'mt5_total_withdrawals' => $mt5Withdrawals,
            'first_deposit_at'    => $firstDeposit,
        ];
    }

    /**
     * Fetch balance operations (deposits & withdrawals) from MT5 deal history.
     * Uses /api/deal/{login}/range endpoint — Action=2 (Balance) with profit>0 = deposit, <0 = withdrawal.
     *
     * @return array{total_deposits: float, total_withdrawals: float, first_deposit_at: ?string, deposits: array, withdrawals: array}
     */
    public static function fetchBalanceOps(int $mt5Login, string $sinceDate = '2020-01-01'): array
    {
        $from = date('Y-m-d', strtotime($sinceDate));
        $to   = date('Y-m-d', strtotime('+1 day')); // include today

        $res = mt5GetLong("/api/deal/{$mt5Login}/range?from={$from}&to={$to}");
        if (!($res['success'] ?? false)) {
            return ['total_deposits' => null, 'total_withdrawals' => null, 'first_deposit_at' => null,
                    'deposits' => [], 'withdrawals' => [], 'error' => $res['error'] ?? 'API error'];
        }

        $deals       = $res['deals'] ?? [];
        $deposits    = [];
        $withdrawals = [];
        $totalDep    = 0.0;
        $totalWd     = 0.0;
        $firstDepAt  = null;

        foreach ($deals as $deal) {
            $action = $deal['action'] ?? $deal['Action'] ?? '';
            $pnl    = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
            $time   = $deal['time'] ?? $deal['Time'] ?? $deal['timeMsc'] ?? null;
            $comment= (string)($deal['comment'] ?? $deal['Comment'] ?? '');

            // Action 2 = Balance operation (includes deposits in, withdrawals out)
            $isBalance = false;
            if (is_numeric($action)) {
                $isBalance = (int)$action === 2;
            } else {
                $isBalance = in_array(strtoupper((string)$action), ['BALANCE', 'DEAL_BALANCE'], true);
            }

            if (!$isBalance) continue;

            // Parse timestamp
            $dt = null;
            if ($time) {
                if (is_numeric($time) && strlen((string)$time) > 12) {
                    $dt = date('Y-m-d H:i:s', (int)($time / 1000)); // milliseconds
                } elseif (is_numeric($time)) {
                    $dt = date('Y-m-d H:i:s', (int)$time); // unix seconds
                } else {
                    $dt = date('Y-m-d H:i:s', strtotime((string)$time));
                }
            }

            $entry = [
                'amount'  => abs($pnl),
                'date'    => $dt,
                'comment' => $comment,
                'deal'    => $deal['deal'] ?? $deal['Deal'] ?? null,
            ];

            if ($pnl > 0) {
                $totalDep += $pnl;
                $deposits[] = $entry;
                if (!$firstDepAt || ($dt && $dt < $firstDepAt)) {
                    $firstDepAt = $dt;
                }
            } elseif ($pnl < 0) {
                $totalWd += abs($pnl);
                $withdrawals[] = $entry;
            }
        }

        return [
            'total_deposits'    => round($totalDep, 2),
            'total_withdrawals' => round($totalWd, 2),
            'first_deposit_at'  => $firstDepAt,
            'deposit_count'     => count($deposits),
            'withdrawal_count'  => count($withdrawals),
            'deposits'          => $deposits,
            'withdrawals'       => $withdrawals,
        ];
    }

    /**
     * Sync all active MT5 accounts (for cron).
     */
    public static function syncAll(): int
    {
        $accounts = mlmRows("SELECT id FROM mlm_mt5_accounts WHERE status='active'");
        $count = 0;
        foreach ($accounts as $a) {
            $r = self::syncAccount((int)$a->id);
            if ($r['success'] ?? false) $count++;
        }
        return $count;
    }

    /**
     * Create an MT5 account for a user via the API.
     */
    public static function createAccount(int $userId, string $investorPassword, float $deposit, string $serviceType = 'copy_trading'): array
    {
        $user = mlmRow("SELECT email, first_name, last_name FROM mlm_users WHERE id=?", [$userId]);
        if (!$user) return ['error' => 'User not found'];

        $res = mt5Post('/api/accounts', [
            'email'     => $user->email,
            'name'      => $user->first_name.' '.$user->last_name,
            'password'  => $investorPassword,
            'leverage'  => 100,
        ]);

        if (!($res['success'] ?? false)) {
            return ['error' => $res['error'] ?? 'Failed to create MT5 account'];
        }

        $login = (int)($res['login'] ?? 0);
        if (!$login) return ['error' => 'Invalid MT5 login returned'];

        $acctId = mlmExec(
            "INSERT INTO mlm_mt5_accounts (user_id, service_type, mt5_login, initial_deposit, current_equity, status)
             VALUES (?,?,?,?,?,'active')",
            [$userId, $serviceType, $login, $deposit, $deposit]
        );

        return ['success' => true, 'mt5_login' => $login, 'account_id' => $acctId];
    }

    /**
     * Calculate available withdrawal for a copy trading account.
     * Uses initial_deposit (synced from MT5 deposits) for the 2x cap.
     * Uses total_withdrawn (synced from MT5 withdrawals) for what's already taken.
     */
    public static function getWithdrawalInfo(int $mt5AccountId): array
    {
        $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=?", [$mt5AccountId]);
        if (!$acct) return [];

        $initialDeposit   = (float)$acct->initial_deposit;
        $alreadyWithdrawn = (float)$acct->total_withdrawn;
        $currentEquity    = (float)$acct->current_equity;
        $profit           = $currentEquity - $initialDeposit;
        $isRoboFund       = ($acct->service_type ?? 'copy_trading') === 'robofund';

        if ($isRoboFund) {
            $maxAllowed = null; // No cap for RoboTrade
            $available  = max(0, $currentEquity - $alreadyWithdrawn);
        } else {
            $maxAllowed = $initialDeposit * 2;
            $available  = max(0, min($currentEquity, $maxAllowed - $alreadyWithdrawn));
        }

        return [
            'initial_deposit'     => $initialDeposit,
            'mt5_total_deposits'  => (float)($acct->mt5_total_deposits ?? $initialDeposit),
            'mt5_total_withdrawals' => (float)($acct->mt5_total_withdrawals ?? $alreadyWithdrawn),
            'current_equity'      => $currentEquity,
            'profit'              => $profit,
            'max_allowed'         => $maxAllowed,
            'already_withdrawn'   => $alreadyWithdrawn,
            'available'           => $available,
            'is_robofund'         => $isRoboFund,
            'first_deposit_at'    => $acct->first_deposit_at ?? null,
            'last_synced_at'      => $acct->last_synced_at ?? null,
        ];
    }
}
