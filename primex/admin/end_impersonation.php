<?php
/**
 * PrimeX Admin — End User Impersonation
 * Clears impersonation session and returns to admin user view.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();

$userId = $_SESSION['px_user_id'] ?? null;

// Clear impersonation
unset($_SESSION['px_user_id']);
unset($_SESSION['px_impersonating_admin_id']);

if ($userId) {
    header('Location: '.PX_ADMIN_URL.'/user_view.php?id='.(int)$userId);
} else {
    header('Location: '.PX_ADMIN_URL.'/users.php');
}
exit;
