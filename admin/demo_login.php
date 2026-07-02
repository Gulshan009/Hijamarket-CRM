<?php
require_once __DIR__.'/../config.php';

$hmacKey = $_ENV['DEMO_HMAC_KEY'] ?? '';

// Demo mode requires a configured HMAC key; without one, refuse to run
// rather than fall back to a guessable shared secret.
if ($hmacKey === '' || setting('demo_mode_enabled', '1') !== '1') {
    header('Location: '.ADMIN_URL.'/demo/'); exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: '.ADMIN_URL.'/demo/'); exit;
}

$portal = $_POST['portal'] ?? '';
if (!in_array($portal, ['admin','client','ib'], true)) {
    header('Location: '.ADMIN_URL.'/demo/?err=invalid'); exit;
}

// Validate HMAC token (prevents CSRF from third-party sites)
$token   = $_POST['_demo_token'] ?? '';
$parts   = explode('|', $token);
if (count($parts) !== 2) { header('Location: '.ADMIN_URL.'/demo/?err=token'); exit; }
[$ts, $sig] = $parts;
if ((time() - (int)$ts) > 30) { header('Location: '.ADMIN_URL.'/demo/?err=expired'); exit; }
$expected = hash_hmac('sha256', $portal.'|'.$ts, $hmacKey);
if (!hash_equals($expected, $sig)) { header('Location: '.ADMIN_URL.'/demo/?err=token'); exit; }

// Fetch the demo account for the requested portal
$row = match($portal) {
    'admin'  => dbRow("SELECT id, name, role FROM crm_admins WHERE is_demo=1 LIMIT 1"),
    'client' => dbRow("SELECT id, CONCAT(first_name,' ',last_name) AS name FROM crm_clients WHERE is_demo=1 LIMIT 1"),
    'ib'     => dbRow("SELECT id, name FROM crm_ibs WHERE is_demo=1 LIMIT 1"),
};

if (!$row) {
    header('Location: '.ADMIN_URL.'/demo/?err=nodata'); exit;
}

session_regenerate_id(true);

$_SESSION['crm_demo_mode']       = true;
$_SESSION['crm_demo_started_at'] = time();

switch ($portal) {
    case 'admin':
        $_SESSION['crm_admin_id']   = (int)$row->id;
        $_SESSION['crm_admin_name'] = $row->name;
        $_SESSION['crm_admin_role'] = $row->role ?? 'superadmin';
        header('Location: '.ADMIN_URL.'/index.php'); break;
    case 'client':
        $_SESSION['crm_client_id']   = (int)$row->id;
        $_SESSION['crm_client_name'] = $row->name;
        header('Location: '.USER_URL.'/index.php'); break;
    case 'ib':
        $_SESSION['crm_ib_id']   = (int)$row->id;
        $_SESSION['crm_ib_name'] = $row->name;
        header('Location: '.IB_URL.'/index.php'); break;
}
exit;
