<?php
/**
 * AJAX: Fetch MT5 groups from Manager API
 * GET /admin/ajax_fetch_groups.php          → returns {groups:[...], count:N}
 * GET /admin/ajax_fetch_groups.php?force=1  → bypass 5-min cache
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('Content-Type: application/json');

$force  = (bool)($_GET['force'] ?? false);
$groups = fetchMT5Groups(!$force);

if (empty($groups)) {
    echo json_encode([
        'success' => false,
        'groups'  => [],
        'count'   => 0,
        'warning' => 'Manager API unreachable — no groups returned.',
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'groups'  => $groups,
    'count'   => count($groups),
    'source'  => 'manager_api',
]);
