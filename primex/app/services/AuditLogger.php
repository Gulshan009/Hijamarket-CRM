<?php
/**
 * PrimeX — AuditLogger
 *
 * Thin wrapper around the px_audit_log table.
 */
class AuditLogger
{
    public static function log(
        string  $action,
        array   $data    = [],
        ?int    $adminId = null,
        ?int    $userId  = null
    ): void {
        $adminId = $adminId ?? ($_SESSION['px_admin_id'] ?? ($_SESSION['crm_admin_id'] ?? null));
        pxExec(
            "INSERT INTO px_audit_log (admin_id, user_id, action, data_json, ip)
             VALUES (?,?,?,?,?)",
            [
                $adminId,
                $userId,
                $action,
                json_encode($data),
                $_SERVER['REMOTE_ADDR'] ?? 'cli',
            ]
        );
    }
}
