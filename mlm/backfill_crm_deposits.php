<?php
/**
 * One-time backfill: propagate all approved CRM deposits into mlm_transactions
 * for users who are registered in the MLM system.
 *
 * Run once from browser while logged in as CRM admin, or via CLI:
 *   php mlm/backfill_crm_deposits.php
 *
 * DELETE OR RESTRICT THIS FILE after running.
 */
define('RUNNING_CRON', true);
require_once __DIR__.'/bootstrap.php';

$isCli = php_sapi_name() === 'cli';

// Web auth: require CRM admin session
if (!$isCli) {
    if (empty($_SESSION['crm_admin_id'])) {
        http_response_code(403);
        echo 'Access denied. Log in as CRM admin first.';
        exit;
    }
}

if (!$crm_db) {
    die('[ERROR] CRM database connection unavailable.');
}

// Fetch all approved CRM deposits for clients who are in MLM, not yet processed
$sql = "
    SELECT d.id AS deposit_id, d.client_id, d.amount, d.processed_at
    FROM crm_deposits d
    INNER JOIN mlm_users mu ON mu.crm_client_id = d.client_id
    LEFT JOIN mlm_transactions mt ON mt.crm_deposit_id = d.id
    WHERE d.status = 'approved'
      AND mt.id IS NULL
    ORDER BY d.processed_at ASC
";
$stmt = $crm_db->prepare($sql);
$stmt->execute();
$pending = $stmt->fetchAll(PDO::FETCH_OBJ);

$total     = count($pending);
$processed = 0;
$skipped   = 0;
$errors    = [];

if (!$isCli) {
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
    echo '<title>MLM Deposit Backfill</title>';
    include __DIR__.'/_style.php';
    echo '</head><body style="padding:32px;max-width:800px;margin:0 auto">';
    echo '<h1 style="font-size:20px;font-weight:700;margin-bottom:6px">MLM Deposit Backfill</h1>';
    echo '<p style="color:var(--fg2);margin-bottom:24px">Found <b>'.$total.'</b> approved CRM deposits not yet in MLM. Processing...</p>';
    if (isset($_GET['dry_run'])) {
        echo '<div style="padding:12px 16px;background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.25);border-radius:8px;color:#f59e0b;margin-bottom:20px">DRY RUN — no data will be written.</div>';
    }
    ob_flush(); flush();
} else {
    echo '['.date('Y-m-d H:i:s').'] Found '.$total.' deposits to backfill.'.PHP_EOL;
}

$dryRun = isset($_GET['dry_run']) || in_array('--dry-run', $argv ?? []);

foreach ($pending as $row) {
    try {
        if (!$dryRun) {
            $result = CrmBridgeService::processCrmDeposit(
                (int)$row->client_id,
                (float)$row->amount,
                (int)$row->deposit_id,
                'copy_trading'
            );
            if (isset($result['skipped'])) {
                $skipped++;
                $msg = 'Skipped deposit #'.$row->deposit_id.' (client '.$row->client_id.'): '.($result['reason'] ?? 'unknown');
            } else {
                $processed++;
                $msg = 'OK deposit #'.$row->deposit_id.' → txn #'.$result['transaction_id'].' | mlm_user #'.$result['mlm_user_id'].' | $'.number_format($row->amount, 2);
            }
        } else {
            $processed++;
            $msg = 'DRY deposit #'.$row->deposit_id.' client #'.$row->client_id.' $'.number_format($row->amount, 2);
        }

        if (!$isCli) {
            $color = str_starts_with($msg, 'OK') || str_starts_with($msg, 'DRY') ? 'rgba(16,185,129,.1)' : 'rgba(255,255,255,.04)';
            echo '<div style="padding:7px 12px;border-radius:6px;margin-bottom:5px;background:'.$color.';font-size:12px;font-family:monospace">'.htmlspecialchars($msg).'</div>';
            ob_flush(); flush();
        } else {
            echo '  '.$msg.PHP_EOL;
        }
    } catch (Throwable $e) {
        $skipped++;
        $err = 'ERROR deposit #'.$row->deposit_id.': '.$e->getMessage();
        $errors[] = $err;
        if (!$isCli) {
            echo '<div style="padding:7px 12px;border-radius:6px;margin-bottom:5px;background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.2);font-size:12px;font-family:monospace;color:#f87171">'.htmlspecialchars($err).'</div>';
            ob_flush(); flush();
        } else {
            echo '  '.$err.PHP_EOL;
        }
    }
}

// Run level advancement pass after backfill
if (!$dryRun && $processed > 0) {
    ReferralChainService::clearCache();
    $promoted = LevelAdvancementService::runBatchCheck();
    if ($promoted > 0) LevelAdvancementService::runBatchCheck(); // second pass for cascading
} else {
    $promoted = 0;
}

$summary = '=== DONE === Processed: '.$processed.' | Skipped: '.$skipped.' | Users promoted: '.$promoted;

if (!$isCli) {
    echo '<div style="margin-top:24px;padding:14px 18px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.25);border-radius:8px;font-weight:600;color:#34d399">'
        .htmlspecialchars($summary).'</div>';

    // Commission summary
    $commSummary = mlmRows("SELECT type, COUNT(*) AS cnt, SUM(amount) AS total FROM mlm_commissions GROUP BY type ORDER BY total DESC");
    if ($commSummary) {
        echo '<h3 style="font-size:14px;font-weight:600;margin:20px 0 10px">Commission Summary</h3>';
        echo '<table style="width:100%;border-collapse:collapse;font-size:13px">';
        echo '<thead><tr><th style="text-align:left;padding:6px;border-bottom:1px solid rgba(255,255,255,.07)">Type</th><th style="text-align:right;padding:6px;border-bottom:1px solid rgba(255,255,255,.07)">Count</th><th style="text-align:right;padding:6px;border-bottom:1px solid rgba(255,255,255,.07)">Total</th></tr></thead><tbody>';
        foreach ($commSummary as $cs) {
            echo '<tr><td style="padding:6px">'.htmlspecialchars($cs->type).'</td><td style="padding:6px;text-align:right">'.number_format($cs->cnt).'</td><td style="padding:6px;text-align:right;color:#34d399">$'.number_format((float)$cs->total, 2).'</td></tr>';
        }
        echo '</tbody></table>';
    }

    echo '<div style="margin-top:20px;display:flex;gap:10px">';
    echo '<a href="admin/" class="btn btn-primary"><i class="fa fa-arrow-left"></i> MLM Admin Dashboard</a>';
    echo '<a href="admin/income_rates.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)"><i class="fa fa-cog"></i> Configure Income Rates</a>';
    echo '<a href="admin/level_requirements.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)"><i class="fa fa-layer-group"></i> Configure Level Requirements</a>';
    echo '</div>';
    echo '</body></html>';
} else {
    echo PHP_EOL.$summary.PHP_EOL;
    if ($errors) {
        echo PHP_EOL.'Errors:'.PHP_EOL;
        foreach ($errors as $e) echo '  '.$e.PHP_EOL;
    }
}
