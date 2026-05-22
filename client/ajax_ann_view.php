<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();
csrf_check_ajax();

$annId  = (int)($_POST['id'] ?? 0);
$action = in_array($_POST['action'] ?? '', ['viewed','clicked','dismissed']) ? $_POST['action'] : 'viewed';

if ($annId) {
    // Only insert if not already recorded for this client+announcement+action
    $exists = dbVal(
        "SELECT COUNT(*) FROM crm_announcement_views WHERE announcement_id=? AND client_id=? AND action=?",
        [$annId, $client->id, $action]
    );
    if (!$exists) {
        _dbExec_real(
            "INSERT INTO crm_announcement_views (announcement_id, client_id, action) VALUES (?,?,?)",
            [$annId, $client->id, $action]
        );
    }
}
jsonResp(['success' => true]);
