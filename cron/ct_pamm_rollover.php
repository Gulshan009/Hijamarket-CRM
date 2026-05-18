<?php
/**
 * PAMM Rollover Cron
 * Runs every hour (or every 5 minutes for accuracy).
 * Executes scheduled rollovers for PAMM masters where rollover_type IN ('scheduled','both')
 * and the current UTC hour matches rollover_hour.
 *
 * Crontab example (every 5 min):
 *   *\/5 * * * * php /path/to/crm/cron/ct_pamm_rollover.php >> /var/log/ct_pamm_rollover.log 2>&1
 */
require_once dirname(__DIR__).'/config.php';

$currentHour = (int)gmdate('G'); // 0-23 UTC

// Find PAMM masters due for rollover this hour that have pending requests
$masters = dbRows(
    "SELECT m.id, m.display_name, m.mt5_login, m.rollover_hour, m.rollover_freeze_min, m.rollover_type
     FROM ct_master_profiles m
     WHERE m.account_type = 'pamm'
       AND m.rollover_type IN ('scheduled','both')
       AND m.rollover_hour = ?
       AND m.is_verified = 1",
    [$currentHour]
);

if (!$masters) {
    echo "[".date('Y-m-d H:i:s')."] No PAMM masters scheduled for hour $currentHour.\n";
    exit;
}

$totalExecuted = 0;
foreach ($masters as $master) {
    // Respect freeze window — skip if we're within rollover_freeze_min of rollover time
    $currentMin = (int)gmdate('i');
    if ($master->rollover_freeze_min > 0 && $currentMin < $master->rollover_freeze_min) {
        // Still in freeze window, skip
        continue;
    }

    // Check if already executed this hour (within the last 60 min)
    $alreadyRan = dbVal(
        "SELECT COUNT(*) FROM crm_audit_log
         WHERE action = 'ct_pamm_rollover_auto'
           AND entity_type = 'ct_master'
           AND entity_id = ?
           AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-%d ".gmdate('H').":00:00')",
        [$master->id]
    );
    if ($alreadyRan > 0) {
        echo "[".date('Y-m-d H:i:s')."] Master #{$master->id} ({$master->display_name}) rollover already ran this hour. Skipping.\n";
        continue;
    }

    // Find pending requests
    $pendingRequests = dbRows(
        "SELECT * FROM ct_pamm_requests WHERE master_profile_id = ? AND status = 'pending' ORDER BY created_at ASC",
        [$master->id]
    );

    if (!$pendingRequests) {
        echo "[".date('Y-m-d H:i:s')."] Master #{$master->id} ({$master->display_name}) — no pending requests.\n";
        continue;
    }

    $count = count($pendingRequests);
    $depositTotal = 0;
    $withdrawalTotal = 0;

    foreach ($pendingRequests as $req) {
        if ($req->request_type === 'deposit')    $depositTotal    += (float)$req->amount;
        if ($req->request_type === 'withdrawal') $withdrawalTotal += (float)$req->amount;
    }

    // Mark all pending as executed
    dbAffect(
        "UPDATE ct_pamm_requests SET status = 'executed', executed_at = NOW(), executed_by = 0
         WHERE master_profile_id = ? AND status = 'pending'",
        [$master->id]
    );

    // Log to audit
    dbExec(
        "INSERT INTO crm_audit_log (admin_id, admin_name, action, entity_type, entity_id, details, created_at)
         VALUES (0, 'cron', 'ct_pamm_rollover_auto', 'ct_master', ?, ?, NOW())",
        [$master->id, "Auto rollover at hour $currentHour: $count requests (deposits: $depositTotal, withdrawals: $withdrawalTotal)"]
    );

    // Notify investors with pending requests
    foreach ($pendingRequests as $req) {
        if ($req->client_id) {
            notify('client', $req->client_id, 'PAMM Rollover Executed',
                "Your {$req->request_type} request of {$req->amount} {$req->currency} for PAMM account '{$master->display_name}' has been executed in the rollover.");
            fireEventNotification('pamm_rollover_executed', [
                'client_id'  => $req->client_id,
                'master_id'  => $master->id,
                'master_name'=> $master->display_name,
                'type'       => $req->request_type,
                'amount'     => $req->amount,
                'currency'   => $req->currency,
            ]);
        }
    }

    echo "[".date('Y-m-d H:i:s')."] Master #{$master->id} ({$master->display_name}) — rollover executed: $count request(s), deposits=$depositTotal, withdrawals=$withdrawalTotal\n";
    $totalExecuted += $count;
}

echo "[".date('Y-m-d H:i:s')."] PAMM rollover cron complete. Total requests executed: $totalExecuted\n";
