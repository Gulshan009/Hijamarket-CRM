<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin  = require_admin();
$isDemo = isDemoMode();
session_destroy();
if ($isDemo) {
    header('Location: ' . (defined('ADMIN_URL') ? ADMIN_URL : '') . '/demo/');
} else {
    header('Location: login.php');
}
exit;
