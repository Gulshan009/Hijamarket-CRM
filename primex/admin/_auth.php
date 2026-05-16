<?php
/**
 * PrimeX Admin Authentication
 * Accepts: standalone px_admin session OR CRM admin passthrough (shared CRMSID)
 */
function require_px_admin(): object
{
    // 1. Standalone PrimeX admin login
    if (!empty($_SESSION['px_admin_id'])) {
        $admin = pxRow(
            "SELECT id, email, name, role FROM px_admins WHERE id=? AND is_active=1",
            [(int)$_SESSION['px_admin_id']]
        );
        if ($admin) return $admin;
    }

    // 2. CRM admin passthrough (shared CRMSID session)
    if (!empty($_SESSION['crm_admin_id'])) {
        return (object)[
            'id'               => (int)$_SESSION['crm_admin_id'],
            'email'            => '',
            'name'             => $_SESSION['crm_admin_name'] ?? 'CRM Admin',
            'role'             => ($_SESSION['crm_admin_role'] ?? '') === 'superadmin' ? 'superadmin' : 'admin',
            'crm_passthrough'  => true,
        ];
    }

    header('Location: '.PX_ADMIN_URL.'/login.php'); exit;
}
