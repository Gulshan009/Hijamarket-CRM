<?php
/**
 * AuditLogger — log all admin changes
 */
class AuditLogger
{
    public static function log(
        string $action,
        string $entity = '',
        ?int $entityId = null,
        $oldValue = null,
        $newValue = null,
        ?int $adminId = null,
        ?string $adminName = null
    ): void {
        if (!$adminId && !empty($_SESSION['mlm_admin_id'])) {
            $adminId   = (int)$_SESSION['mlm_admin_id'];
            $adminName = $_SESSION['mlm_admin_name'] ?? null;
        }
        mlmExec(
            "INSERT INTO mlm_audit_log
             (admin_id, admin_name, action, entity, entity_id, old_value, new_value, ip)
             VALUES (?,?,?,?,?,?,?,?)",
            [
                $adminId,
                $adminName,
                $action,
                $entity,
                $entityId,
                $oldValue !== null ? json_encode($oldValue) : null,
                $newValue !== null ? json_encode($newValue) : null,
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]
        );
    }
}
