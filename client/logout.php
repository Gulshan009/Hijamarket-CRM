<?php
require_once __DIR__.'/../config.php';
$isDemo = isDemoMode();
session_destroy();
if ($isDemo) {
    header('Location: ' . (defined('ADMIN_URL') ? ADMIN_URL : '') . '/demo/');
} else {
    header('Location: '.USER_BASE.'/login.php');
}
exit;
