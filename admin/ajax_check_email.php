<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

$email = strtolower(trim($_GET['email'] ?? ''));
if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResp(['exists' => false]);
}

$row = dbRow("SELECT id FROM crm_clients WHERE email=? LIMIT 1", [$email]);
if ($row) {
    jsonResp(['exists' => true, 'id' => (int)$row->id]);
}
jsonResp(['exists' => false]);
