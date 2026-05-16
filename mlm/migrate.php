<?php
/**
 * MLM Database Migrations — Safe to re-run.
 * Visit /mlm/migrate.php while logged in as MLM admin.
 */
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/admin/_auth.php';
require_mlm_admin();

$results = [];

function mlmMigrate(string $label, string $sql): void {
    global $results, $mlm_db;
    try {
        $mlm_db->exec($sql);
        $results[] = ['ok', $label];
    } catch (PDOException $e) {
        // Code 1060 = Duplicate column, 1061 = duplicate index — safe to ignore
        $code = (int)$e->errorInfo[1];
        if (in_array($code, [1060, 1061, 1091])) {
            $results[] = ['skip', $label.' (already applied)'];
        } else {
            $results[] = ['err', $label.': '.$e->getMessage()];
        }
    }
}

// ── Migration 001 — Add fixed_deposit to mlm_withdrawals.type ENUM ───────────
mlmMigrate(
    'Add fixed_deposit type to mlm_withdrawals',
    "ALTER TABLE mlm_withdrawals
     MODIFY COLUMN type ENUM('commission','mt5_profit','fixed_deposit') NOT NULL DEFAULT 'commission'"
);

// ── Migration 002 — Add transaction_id to mlm_withdrawals ────────────────────
mlmMigrate(
    'Add transaction_id column to mlm_withdrawals',
    "ALTER TABLE mlm_withdrawals
     ADD COLUMN transaction_id INT UNSIGNED DEFAULT NULL AFTER mt5_account_id"
);

// ── Migration 003 — Index on transaction_id ───────────────────────────────────
mlmMigrate(
    'Add index idx_wd_txn to mlm_withdrawals',
    "ALTER TABLE mlm_withdrawals ADD INDEX idx_wd_txn (transaction_id)"
);

// ── Migration 004 — Add payment_proof column to mlm_transactions ──────────────
mlmMigrate(
    'Add payment_proof to mlm_transactions',
    "ALTER TABLE mlm_transactions ADD COLUMN payment_proof VARCHAR(255) DEFAULT NULL AFTER notes"
);

// ── Migration 005 — Add payment_ref column to mlm_transactions ────────────────
mlmMigrate(
    'Add payment_ref to mlm_transactions',
    "ALTER TABLE mlm_transactions ADD COLUMN payment_ref VARCHAR(100) DEFAULT NULL AFTER payment_proof"
);

// ── Migration 006 — Add reject_reason column to mlm_transactions ──────────────
mlmMigrate(
    'Add reject_reason to mlm_transactions',
    "ALTER TABLE mlm_transactions ADD COLUMN reject_reason VARCHAR(255) DEFAULT NULL AFTER payment_ref"
);

// ── Migration 007 — Fix FD ROI rates (12m=200%, 24m=400%, 48m=800%) ──────────
mlmMigrate(
    'Fix FD 12-month ROI to 200%',
    "UPDATE mlm_fixed_periods SET roi_pct=200.00 WHERE months=12"
);
mlmMigrate(
    'Fix FD 24-month ROI to 400%',
    "UPDATE mlm_fixed_periods SET roi_pct=400.00 WHERE months=24"
);
mlmMigrate(
    'Fix FD 48-month ROI to 800%',
    "UPDATE mlm_fixed_periods SET roi_pct=800.00 WHERE months=48"
);
mlmMigrate(
    'Remove 36-month FD period (not in plan)',
    "DELETE FROM mlm_fixed_periods WHERE months=36"
);

// ── Migration 008 — Ensure uploads/proofs directory (via PHP) ─────────────────
// ── Migration 009 — Create mlm_ct_masters table ──────────────────────────────
mlmMigrate(
    'Create mlm_ct_masters table',
    "CREATE TABLE IF NOT EXISTS mlm_ct_masters (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mt5_login       BIGINT UNSIGNED NOT NULL,
        label           VARCHAR(100) NOT NULL DEFAULT 'Master Account',
        max_slots       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = unlimited',
        status          ENUM('active','inactive') NOT NULL DEFAULT 'active',
        notes           TEXT DEFAULT NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_status (status),
        INDEX idx_mt5 (mt5_login)
    ) ENGINE=InnoDB"
);

// ── Migration 010 — Add master_id to mlm_mt5_accounts ────────────────────────
mlmMigrate(
    'Add master_id column to mlm_mt5_accounts',
    "ALTER TABLE mlm_mt5_accounts ADD COLUMN master_id INT UNSIGNED DEFAULT NULL AFTER user_id"
);

// ── Migration 011 — Add investor_password to mlm_mt5_accounts ────────────────
mlmMigrate(
    'Add investor_password column to mlm_mt5_accounts',
    "ALTER TABLE mlm_mt5_accounts ADD COLUMN investor_password VARCHAR(100) DEFAULT NULL AFTER mt5_login"
);

// ── Migration 012 — Add withdrawal_wallet to mlm_users ───────────────────────
mlmMigrate(
    'Add withdrawal_wallet column to mlm_users',
    "ALTER TABLE mlm_users ADD COLUMN withdrawal_wallet DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER wallet_balance"
);

// ── Migration 013 — Create mlm_ct_profits table ──────────────────────────────
mlmMigrate(
    'Create mlm_ct_profits table',
    "CREATE TABLE IF NOT EXISTS mlm_ct_profits (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        mt5_account_id  INT UNSIGNED NOT NULL,
        user_id         INT UNSIGNED NOT NULL,
        master_id       INT UNSIGNED DEFAULT NULL,
        profit_amount   DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        profit_year     YEAR NOT NULL,
        profit_month    TINYINT UNSIGNED NOT NULL,
        status          ENUM('recorded','credited','reverted') NOT NULL DEFAULT 'recorded',
        credited_at     DATETIME DEFAULT NULL,
        credited_by     INT UNSIGNED DEFAULT NULL,
        notes           VARCHAR(255) DEFAULT NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_mt5 (mt5_account_id),
        INDEX idx_user (user_id),
        INDEX idx_master (master_id),
        INDEX idx_period (profit_year, profit_month),
        INDEX idx_status (status)
    ) ENGINE=InnoDB"
);

// ── Migration 014 — Add ct_profit type to mlm_withdrawals ────────────────────
mlmMigrate(
    'Add ct_profit type to mlm_withdrawals',
    "ALTER TABLE mlm_withdrawals
     MODIFY COLUMN type ENUM('commission','mt5_profit','fixed_deposit','ct_profit') NOT NULL DEFAULT 'commission'"
);

// ── Migration 015 — Index master_id on mlm_mt5_accounts ──────────────────────
mlmMigrate(
    'Add index idx_master to mlm_mt5_accounts',
    "ALTER TABLE mlm_mt5_accounts ADD INDEX idx_master (master_id)"
);

// ── Migration 016 — Add robofund to mlm_services.service_type ENUM ───────────
mlmMigrate(
    'Add robofund to mlm_services.service_type',
    "ALTER TABLE mlm_services MODIFY COLUMN service_type ENUM('solar','fixed_deposit','property','copy_trading','robofund') NOT NULL"
);

// ── Migration 017 — Add robofund to mlm_transactions.service_type ENUM ───────
mlmMigrate(
    'Add robofund to mlm_transactions.service_type',
    "ALTER TABLE mlm_transactions MODIFY COLUMN service_type ENUM('solar','fixed_deposit','property','copy_trading','robofund') NOT NULL"
);

// ── Migration 018 — Add service_type column to mlm_mt5_accounts ─────────────
mlmMigrate(
    'Add service_type to mlm_mt5_accounts',
    "ALTER TABLE mlm_mt5_accounts ADD COLUMN service_type ENUM('copy_trading','robofund') NOT NULL DEFAULT 'copy_trading' AFTER user_id"
);

// ── Migration 019 — Index on mlm_mt5_accounts.service_type ──────────────────
mlmMigrate(
    'Add index idx_svc_type to mlm_mt5_accounts',
    "ALTER TABLE mlm_mt5_accounts ADD INDEX idx_svc_type (service_type)"
);

// ── Migration 020 — Add robofund_profit to mlm_withdrawals.type ENUM ─────────
mlmMigrate(
    'Add robofund_profit to mlm_withdrawals.type',
    "ALTER TABLE mlm_withdrawals MODIFY COLUMN type ENUM('commission','mt5_profit','fixed_deposit','ct_profit','robofund_profit') NOT NULL DEFAULT 'commission'"
);

// ── Migration 021 — Insert RoboTrade service row ─────────────────────────────
mlmMigrate(
    'Insert RoboTrade service into mlm_services',
    "INSERT IGNORE INTO mlm_services (service_type, name, description, cashback_rate, max_cashback_pct, withdrawal_multiplier, is_active)
     VALUES ('robofund', 'RoboTrade', 'MT5-powered algorithmic trading — no withdrawal cap. Withdraw your full available profit anytime.', 0.0000, NULL, NULL, 1)"
);

// ── Migration 022 — Add fd_referral to mlm_commissions.type ENUM ─────────────
mlmMigrate(
    'Add fd_referral type to mlm_commissions',
    "ALTER TABLE mlm_commissions
     MODIFY COLUMN type ENUM('direct','level','booster','matching','cashback','fd_referral') NOT NULL"
);

// ── Migration 023 — Add period_from / period_to to mlm_cashback_releases ─────
mlmMigrate(
    'Add period_from to mlm_cashback_releases',
    "ALTER TABLE mlm_cashback_releases ADD COLUMN period_from DATE DEFAULT NULL AFTER release_month"
);
mlmMigrate(
    'Add period_to to mlm_cashback_releases',
    "ALTER TABLE mlm_cashback_releases ADD COLUMN period_to DATE DEFAULT NULL AFTER period_from"
);

// ── Migration 024 — Add activated_at to mlm_transactions ─────────────────────
mlmMigrate(
    'Add activated_at column to mlm_transactions',
    "ALTER TABLE mlm_transactions ADD COLUMN activated_at DATETIME DEFAULT NULL AFTER status"
);

// ── Migration 025 — Backfill activated_at for already-approved transactions ───
mlmMigrate(
    'Backfill activated_at from updated_at for completed transactions',
    "UPDATE mlm_transactions SET activated_at=updated_at WHERE status IN ('completed','locked','matured') AND activated_at IS NULL"
);

// ── Migration 026 — Index for activated_at ────────────────────────────────────
mlmMigrate(
    'Add index idx_activated on mlm_transactions.activated_at',
    "ALTER TABLE mlm_transactions ADD INDEX idx_activated (activated_at)"
);

// ── Migration 027 — Create mlm_matching_runs table ───────────────────────────
mlmMigrate(
    'Create mlm_matching_runs table',
    "CREATE TABLE IF NOT EXISTS mlm_matching_runs (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        label           VARCHAR(120) NOT NULL,
        period_from     DATE NOT NULL,
        period_to       DATE NOT NULL,
        matching_pct    DECIMAL(8,4) NOT NULL DEFAULT 0.0300,
        total_users     INT UNSIGNED NOT NULL DEFAULT 0,
        paid_count      INT UNSIGNED NOT NULL DEFAULT 0,
        skipped_count   INT UNSIGNED NOT NULL DEFAULT 0,
        total_paid      DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        status          ENUM('processing','completed','reverted') NOT NULL DEFAULT 'processing',
        run_by          INT UNSIGNED DEFAULT NULL,
        notes           TEXT DEFAULT NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        completed_at    DATETIME DEFAULT NULL,
        INDEX idx_period (period_from, period_to),
        INDEX idx_status (status)
    ) ENGINE=InnoDB"
);

// ── Migration 028 — Create mlm_matching_income table ─────────────────────────
mlmMigrate(
    'Create mlm_matching_income table',
    "CREATE TABLE IF NOT EXISTS mlm_matching_income (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        run_id          INT UNSIGNED NOT NULL,
        user_id         INT UNSIGNED NOT NULL,
        big_leg_user_id INT UNSIGNED DEFAULT NULL,
        total_business  DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        big_leg_amount  DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        combined_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        prev_matched    DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        matched_amount  DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        new_matched     DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        carry_forward   DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        bonus_pct       DECIMAL(8,4) NOT NULL DEFAULT 0.0300,
        bonus_amount    DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        status          ENUM('paid','skipped','reverted') NOT NULL DEFAULT 'skipped',
        commission_id   INT UNSIGNED DEFAULT NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_run (run_id),
        INDEX idx_user (user_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB"
);

// ── Migration 029 — Create mlm_matching_carry table ──────────────────────────
mlmMigrate(
    'Create mlm_matching_carry table',
    "CREATE TABLE IF NOT EXISTS mlm_matching_carry (
        user_id         INT UNSIGNED NOT NULL PRIMARY KEY,
        matched_paid    DECIMAL(18,2) NOT NULL DEFAULT 0.00 COMMENT 'Cumulative matched amount already paid across all runs',
        last_run_id     INT UNSIGNED DEFAULT NULL,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB"
);

// ── Migration 030 — Add matching_income withdrawal type ───────────────────────
mlmMigrate(
    'Add matching_income to mlm_withdrawals.type enum',
    "ALTER TABLE mlm_withdrawals
     MODIFY COLUMN type ENUM('commission','mt5_profit','fixed_deposit','ct_profit','robofund_profit','matching_income') NOT NULL DEFAULT 'commission'"
);

// ── Migration 031 — Seed matching_pct in mlm_settings ────────────────────────
mlmMigrate(
    'Seed matching_pct setting (3%)',
    "INSERT IGNORE INTO mlm_settings (setting_key, setting_value) VALUES ('matching_pct', '0.03')"
);

// ── Migration 032 — Add service_type to mlm_ct_masters ───────────────────────
mlmMigrate(
    'Add service_type column to mlm_ct_masters',
    "ALTER TABLE mlm_ct_masters ADD COLUMN service_type ENUM('copy_trading','robofund') NOT NULL DEFAULT 'copy_trading' AFTER label"
);
mlmMigrate(
    'Add index on mlm_ct_masters.service_type',
    "ALTER TABLE mlm_ct_masters ADD INDEX idx_service_type (service_type)"
);

// ── Migration 033 — Insert Robot Trading masters ─────────────────────────────
mlmMigrate(
    'Insert RoboTrade master accounts (7700012, 7700163, 7700164)',
    "INSERT IGNORE INTO mlm_ct_masters (mt5_login, label, service_type, max_slots, status, notes)
     VALUES (7700012, 'RoboTrade Master 1', 'robofund', 500, 'active', 'Migrated from Robot Trading'),
            (7700163, 'RoboTrade Master 2', 'robofund', 500, 'active', 'Migrated from Robot Trading'),
            (7700164, 'RoboTrade Master 3', 'robofund', 500, 'active', 'Migrated from Robot Trading')"
);

// ── Migration 034 — Add MT5 balance tracking columns ─────────────────────────
mlmMigrate(
    'Add mt5_total_deposits, mt5_total_withdrawals, first_deposit_at, last_synced_deals_at columns',
    "ALTER TABLE mlm_mt5_accounts
     ADD COLUMN mt5_total_deposits DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER total_withdrawn,
     ADD COLUMN mt5_total_withdrawals DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER mt5_total_deposits,
     ADD COLUMN first_deposit_at DATETIME DEFAULT NULL AFTER mt5_total_withdrawals,
     ADD COLUMN last_synced_deals_at DATETIME DEFAULT NULL AFTER first_deposit_at"
);

// ── Migration 035 — Assign unlinked robofund accounts to master 7700012 ──────
// Robofund accounts were imported before robofund masters existed, leaving master_id NULL.
// Also fix 2 accounts wrongly assigned to copy_trading masters.
$rfMaster = $mlm_db->query("SELECT id FROM mlm_ct_masters WHERE mt5_login=7700012 AND service_type='robofund' LIMIT 1")->fetch(PDO::FETCH_OBJ);
if ($rfMaster) {
    $rfMid = (int)$rfMaster->id;
    $stmt = $mlm_db->prepare("UPDATE mlm_mt5_accounts SET master_id=? WHERE service_type='robofund' AND (master_id IS NULL OR master_id NOT IN (SELECT id FROM mlm_ct_masters WHERE service_type='robofund'))");
    $stmt->execute([$rfMid]);
    $fixed = $stmt->rowCount();
    $results[] = $fixed > 0
        ? ['ok', "Assigned {$fixed} robofund accounts to master 7700012 (ID {$rfMid})"]
        : ['skip', 'All robofund accounts already have correct master (already applied)'];
} else {
    $results[] = ['skip', 'Robofund master 7700012 not found — skipping assignment'];
}

// Migration 036: Fix profit computed column — NULL when equity not synced
mlmMigrate('036 — Fix profit column (NULL when equity=0)',
    "ALTER TABLE mlm_mt5_accounts DROP COLUMN profit, "
  . "ADD COLUMN profit DECIMAL(18,2) GENERATED ALWAYS AS "
  . "(CASE WHEN current_equity > 0 THEN current_equity - initial_deposit ELSE NULL END) STORED AFTER total_withdrawn"
);

$proofsDir = MLM_ROOT.'/uploads/proofs';
if (!is_dir($proofsDir)) {
    mkdir($proofsDir, 0775, true);
    file_put_contents($proofsDir.'/.htaccess', "Options -Indexes\n");
    $results[] = ['ok', 'Created uploads/proofs directory'];
} else {
    $results[] = ['skip', 'uploads/proofs directory already exists'];
}

?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<title>MLM Migrations</title>
<?php include __DIR__.'/_style.php'; ?>
</head><body style="padding:32px;max-width:700px;margin:0 auto">
<h1 style="font-size:22px;font-weight:700;margin-bottom:6px">MLM Database Migrations</h1>
<p style="color:var(--fg2);margin-bottom:24px;font-size:13px">Safe to re-run at any time. Already-applied changes are skipped.</p>
<?php foreach($results as [$status, $msg]): ?>
  <?php if($status==='ok'): ?>
  <div style="padding:10px 14px;border-radius:8px;margin-bottom:8px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.2);color:#10b981;font-size:13px">
    <i class="fa fa-check-circle"></i> <?=htmlspecialchars($msg)?>
  </div>
  <?php elseif($status==='skip'): ?>
  <div style="padding:10px 14px;border-radius:8px;margin-bottom:8px;background:rgba(255,255,255,.04);border:1px solid var(--bor);color:var(--fg2);font-size:13px">
    <i class="fa fa-minus-circle"></i> <?=htmlspecialchars($msg)?>
  </div>
  <?php else: ?>
  <div style="padding:10px 14px;border-radius:8px;margin-bottom:8px;background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.2);color:#ef4444;font-size:13px">
    <i class="fa fa-circle-xmark"></i> <?=htmlspecialchars($msg)?>
  </div>
  <?php endif; ?>
<?php endforeach; ?>
<div style="margin-top:24px;display:flex;gap:12px">
  <a href="admin/" class="btn btn-primary"><i class="fa fa-arrow-left"></i> Back to Admin</a>
  <a href="migrate.php" class="btn btn-sm" style="background:rgba(255,255,255,.06);color:var(--fg)"><i class="fa fa-rotate"></i> Re-run</a>
</div>
</body></html>
