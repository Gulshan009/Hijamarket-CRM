<?php
/**
 * CrmBridgeService — Integration bridge between MLM and CRM
 *
 * The MLM system stays fully independent but can:
 * - Look up CRM clients by email/ID
 * - Receive webhooks from CRM about deposits/withdrawals
 * - Push notifications back to CRM
 */
class CrmBridgeService
{
    /**
     * Find MLM user linked to a CRM client (by email fallback).
     */
    public static function findMlmUserByCrmClient(int $crmClientId): ?object
    {
        // Primary: by crm_client_id
        $u = mlmRow("SELECT * FROM mlm_users WHERE crm_client_id=?", [$crmClientId]);
        if ($u) return $u;

        // Fallback: by email (CRM cross-reference)
        $crmClient = crmRow("SELECT email FROM crm_clients WHERE id=?", [$crmClientId]);
        if (!$crmClient) return null;

        return mlmRow("SELECT * FROM mlm_users WHERE email=?", [$crmClient->email]);
    }

    /**
     * Get CRM client data for an MLM user (for display enrichment).
     */
    public static function getCrmClient(int $mlmUserId): ?object
    {
        $mlmUser = mlmRow("SELECT crm_client_id, email FROM mlm_users WHERE id=?", [$mlmUserId]);
        if (!$mlmUser) return null;

        if ($mlmUser->crm_client_id) {
            return crmRow("SELECT id, email, first_name, last_name, mt5_login, status, kyc_status
                           FROM crm_clients WHERE id=?", [(int)$mlmUser->crm_client_id]);
        }

        return crmRow("SELECT id, email, first_name, last_name, mt5_login, status, kyc_status
                       FROM crm_clients WHERE email=?", [$mlmUser->email]);
    }

    /**
     * Link an existing CRM client to an MLM user (after login or registration).
     * Called when user logs in with same email on both systems.
     */
    public static function linkCrmClient(int $mlmUserId, int $crmClientId): bool
    {
        $affected = mlmAffect(
            "UPDATE mlm_users SET crm_client_id=? WHERE id=? AND crm_client_id IS NULL",
            [$crmClientId, $mlmUserId]
        );
        return $affected > 0;
    }

    /**
     * Process a CRM deposit event — record as MLM transaction if user is in MLM.
     * Triggered by CRM webhook or manual call.
     */
    public static function processCrmDeposit(
        int $crmClientId,
        float $amount,
        int $crmDepositId,
        string $serviceType = 'copy_trading'
    ): array {
        $mlmUser = self::findMlmUserByCrmClient($crmClientId);
        if (!$mlmUser) {
            return ['skipped' => true, 'reason' => 'User not in MLM system'];
        }

        // Avoid duplicate processing
        $exists = mlmVal("SELECT id FROM mlm_transactions WHERE crm_deposit_id=?", [$crmDepositId]);
        if ($exists) {
            return ['skipped' => true, 'reason' => 'Already processed'];
        }

        $txnId = mlmExec(
            "INSERT INTO mlm_transactions
             (user_id, service_type, amount, status, crm_deposit_id)
             VALUES (?,?,?,'completed',?)",
            [(int)$mlmUser->id, $serviceType, $amount, $crmDepositId]
        );

        // Only count genuine investment service types toward total_invested
        $investmentTypes = ['solar','fixed_deposit','property','copy_trading','robofund'];
        if (in_array($serviceType, $investmentTypes)) {
            mlmAffect("UPDATE mlm_users SET total_invested=total_invested+? WHERE id=?", [$amount, (int)$mlmUser->id]);
        }

        // Fire commission engine
        CommissionProcessor::process($txnId, $amount);

        return ['success' => true, 'transaction_id' => $txnId, 'mlm_user_id' => (int)$mlmUser->id];
    }

    /**
     * Get CRM MT5 accounts for an MLM user (for copy trading enrichment).
     */
    public static function getCrmMt5Accounts(int $mlmUserId): array
    {
        $crmClient = self::getCrmClient($mlmUserId);
        if (!$crmClient || !$crmClient->mt5_login) return [];

        return crmRows(
            "SELECT login, balance, equity, group_name, leverage
             FROM crm_mt5_accounts WHERE login=? LIMIT 5",
            [(int)$crmClient->mt5_login]
        );
    }

    /**
     * Verify a user's KYC status from CRM.
     */
    public static function getCrmKycStatus(int $mlmUserId): string
    {
        $crmClient = self::getCrmClient($mlmUserId);
        return $crmClient->kyc_status ?? 'none';
    }

    /**
     * Send a notification to CRM for a user.
     */
    public static function notifyCrm(int $crmClientId, string $title, string $message): void
    {
        global $crm_db;
        if (!$crm_db) return;
        try {
            $s = $crm_db->prepare(
                "INSERT INTO crm_notifications (user_type,user_id,title,message,link)
                 VALUES ('client',?,?,?,'#mlm')"
            );
            $s->execute([$crmClientId, $title, $message]);
        } catch (Exception $e) {
            error_log('[MLM-Bridge] Failed to notify CRM: '.$e->getMessage());
        }
    }
}
