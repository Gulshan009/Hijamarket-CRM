<?php
function require_mlm_admin(): object {
    // Accept standalone MLM admin login
    if (!empty($_SESSION['mlm_admin_id'])) {
        $admin = mlmRow(
            "SELECT id, email, name, role FROM mlm_admins WHERE id=? AND is_active=1",
            [(int)$_SESSION['mlm_admin_id']]
        );
        if ($admin) return $admin;
    }
    // Accept CRM admin session (shared CRMSID session)
    if (!empty($_SESSION['crm_admin_id'])) {
        return (object)[
            'id'   => (int)$_SESSION['crm_admin_id'],
            'email'=> '',
            'name' => $_SESSION['crm_admin_name']  ?? 'CRM Admin',
            'role' => $_SESSION['crm_admin_role']  === 'superadmin' ? 'superadmin' : 'admin',
            'crm_passthrough' => true,
        ];
    }
    header('Location: '.MLM_ADMIN_URL.'/login.php'); exit;
}
