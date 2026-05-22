<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();
csrf_check_ajax();

$annId  = (int)($_POST['id'] ?? 0);
$action = in_array($_POST['action'] ?? '', ['viewed','clicked','dismissed']) ? $_POST['action'] : 'viewed';

if ($annId) {
    $exists = dbVal(
        "SELECT COUNT(*) FROM crm_announcement_views WHERE announcement_id=? AND ib_id=? AND action=?",
        [$annId, $ib->id, $action]
    );
    if (!$exists) {
        _dbExec_real(
            "INSERT INTO crm_announcement_views (announcement_id, ib_id, action) VALUES (?,?,?)",
            [$annId, $ib->id, $action]
        );
    }
}
jsonResp(['success' => true]);
