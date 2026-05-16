<?php
/**
 * AJAX: Fetch MT5 groups from Manager API + optional sync to crm_account_types
 *
 * GET /admin/ajax_fetch_groups.php              → returns {groups:[...], count:N}
 * GET /admin/ajax_fetch_groups.php?action=sync  → syncs new groups into crm_account_types
 * GET /admin/ajax_fetch_groups.php?force=1      → bypass 5-min cache
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('Content-Type: application/json');

$action = $_GET['action'] ?? 'fetch';
$force  = (bool)($_GET['force'] ?? false);

if (!in_array($action, ['fetch', 'sync'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid action']);
    exit;
}

// Fetch live groups from Manager API
$groups = fetchMT5Groups(!$force);

if (empty($groups)) {
    // Try fallback: get groups already in account_types table
    $rows   = dbRows("SELECT mt5_group FROM crm_account_types WHERE enabled=1 ORDER BY sort_order, id");
    $groups = array_map(fn($r) => $r->mt5_group, $rows);
    echo json_encode([
        'success' => false,
        'groups'  => $groups,
        'count'   => count($groups),
        'source'  => 'db_fallback',
        'warning' => 'Manager API unreachable — showing groups from local database.',
    ]);
    exit;
}

if ($action === 'sync') {
    // Sync groups to crm_account_types (add new ones, never delete existing)
    $added  = 0;
    $skipped = 0;
    foreach ($groups as $grp) {
        if (!is_string($grp) || trim($grp) === '') continue;
        $grp = trim($grp);
        $exists = dbVal("SELECT COUNT(*) FROM crm_account_types WHERE mt5_group=?", [$grp]);
        if (!$exists) {
            // Auto-generate a readable name from the group string
            $name = ucwords(str_replace(['_', '-', '.'], ' ', $grp));
            dbExec(
                "INSERT INTO crm_account_types (name, mt5_group, enabled, sort_order) VALUES (?, ?, 1, 99)",
                [$name, $grp]
            );
            $added++;
        } else {
            $skipped++;
        }
    }
    audit($admin->id, $admin->name, 'sync_mt5_groups', 'system', 0,
        "Synced " . count($groups) . " MT5 groups — added $added new, skipped $skipped existing");

    echo json_encode([
        'success' => true,
        'groups'  => $groups,
        'count'   => count($groups),
        'added'   => $added,
        'skipped' => $skipped,
        'message' => "Synced " . count($groups) . " groups. Added $added new account types.",
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'groups'  => $groups,
    'count'   => count($groups),
    'source'  => 'manager_api',
]);
