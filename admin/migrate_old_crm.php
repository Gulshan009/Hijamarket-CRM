<?php
/**
 * =====================================================================
 *  ForexCRM — Old-CRM Data Migration Tool
 *  Maps:  trikundtrad_ffxliquidity  →  forex_crm
 *
 *  STEP 1: Import the SQL dump into a local MySQL database first:
 *          CREATE DATABASE old_crm CHARACTER SET utf8mb4;
 *          mysql -u root old_crm < "trikundtrad_ffxliquidity (6).sql"
 *
 *  STEP 2: Open this page in a browser (as admin) and run.
 *
 *  Features:
 *   • DRY RUN mode (default) — shows what will happen, touches nothing
 *   • LIVE RUN  — actually inserts data, skips existing emails
 *   • Migrates: account_types, admins (tbl_admin), IBs (partner_reg),
 *               clients (tbl_user), trading accounts (tbl_liveaccounts),
 *               deposits+withdrawals (tbl_transaction), payment methods
 *               (tbl_payment), tickets (tbl_tickets), commission logs
 *               (tbl_downline_commission_log)
 *   • Maps old email-based IB chain → integer parent_ib_id
 *   • Bcrypt-hashes plain-text passwords, keeps plain_password
 *   • Full results table with skipped/inserted/error per row
 * =====================================================================
 */

require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

// ── Config ────────────────────────────────────────────────────────────
const OLD_DB_HOST = 'localhost';
const OLD_DB_USER = 'root';
const OLD_DB_PASS = '';
const OLD_DB_NAME = 'old_crm';           // change if you imported under a different name

$isDryRun = !isset($_POST['live_run']);
$runNow   = isset($_POST['dry_run']) || isset($_POST['live_run']);

// ── Connect to old DB ─────────────────────────────────────────────────
$old_db = null;
$oldConnErr = '';
if ($runNow) {
    try {
        $old_db = new PDO(
            'mysql:host='.OLD_DB_HOST.';dbname='.OLD_DB_NAME.';charset=utf8mb4',
            OLD_DB_USER, OLD_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]
        );
    } catch (PDOException $e) {
        $oldConnErr = $e->getMessage();
    }
}

// ── Helpers ───────────────────────────────────────────────────────────
$log = [];
function logRow(string $section, string $status, string $detail): void {
    global $log;
    $log[] = compact('section','status','detail');
}

function splitName(string $full): array {
    $parts = explode(' ', trim($full), 2);
    return [$parts[0] ?? '', $parts[1] ?? ''];
}

function mapStatus(int $old): string {
    return $old === 1 ? 'active' : 'pending';
}

function mapKyc(int $old): string {
    // 0=none, 1=pending, 2=approved in old; 'none','pending','approved' in new
    return match($old) { 2 => 'approved', 1 => 'pending', default => 'none' };
}

function hashPass(string $plain): string {
    return password_hash($plain ?: 'ChangeMePlease1!', PASSWORD_BCRYPT);
}

function newRow(string $q, array $p): int {
    global $crm_db;
    $s = $crm_db->prepare($q);
    $s->execute($p);
    return (int)$crm_db->lastInsertId();
}

function newExists(string $q, array $p): bool {
    global $crm_db;
    $s = $crm_db->prepare($q);
    $s->execute($p);
    return (bool)$s->fetchColumn();
}

// ── Run migration ─────────────────────────────────────────────────────
$summary = ['sections' => []];

if ($runNow && !$oldConnErr && $old_db) {

    /* ═══════════════════════════════════════════════════════════
       § 1 — ACCOUNT TYPES  (account_types → crm_account_types)
       ═══════════════════════════════════════════════════════════ */
    $sec = 'Account Types'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM account_types") as $r) {
        try {
            if (newExists("SELECT COUNT(*) FROM crm_account_types WHERE mt5_group=?",[$r->account_group])) {
                logRow($sec,'skip',"#{$r->id} {$r->account_name} — group already exists");
                $skip++;
            } elseif (!$isDryRun) {
                newRow("INSERT INTO crm_account_types (name,mt5_group,min_deposit,spread_type,commission_per_lot,enabled)
                        VALUES (?,?,?,?,?,1)",
                    [$r->account_name, $r->account_group, (float)($r->account_min??0),
                     'floating', 0]);
                logRow($sec,'ok',"#{$r->id} {$r->account_name} → inserted");
                $ins++;
            } else {
                logRow($sec,'dry',"#{$r->id} {$r->account_name} → would insert");
                $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════
       § 2 — ADMINS  (tbl_admin → crm_admins)
       ═══════════════════════════════════════════════════════ */
    $sec = 'Admins'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_admin") as $r) {
        try {
            if (newExists("SELECT COUNT(*) FROM crm_admins WHERE email=?",[$r->email])) {
                logRow($sec,'skip',"{$r->email} — already exists");
                $skip++;
            } elseif (!$isDryRun) {
                $role = ($r->category == '1') ? 'admin' : 'support';
                // username = email handle before '@'
                $uname = explode('@', $r->email)[0] ?? $r->email;
                // Ensure unique username
                $uTmp = $uname; $idx = 2;
                while (newExists("SELECT COUNT(*) FROM crm_admins WHERE username=?",[$uTmp])) $uTmp = $uname.$idx++;
                newRow("INSERT INTO crm_admins (username,name,email,password,role) VALUES (?,?,?,?,?)",
                    [$uTmp, $r->email, $r->email, hashPass($r->password), $role]);
                logRow($sec,'ok',"{$r->email} → inserted as $role (username={$uTmp})");
                $ins++;
            } else {
                logRow($sec,'dry',"{$r->email} → would insert");
                $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 3 — IB PARTNERS  (partner_reg → crm_ibs)
       partner_reg users are IBs (brokers/partners)
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'IB Partners (partner_reg)'; $ins = $skip = $err = 0;
    // Build a UID→new_id map for cross-referencing with tbl_user IB chain
    $ibEmailToId = []; // old email → new crm_ibs.id

    $defaultRate = (float)($crm_db->query("SELECT `value` FROM crm_settings WHERE `key`='default_ib_commission'")->fetchColumn() ?: 10);

    foreach ($old_db->query("SELECT * FROM partner_reg") as $r) {
        try {
            $existing = $crm_db->prepare("SELECT id FROM crm_ibs WHERE email=? LIMIT 1");
            $existing->execute([$r->email]);
            $existId = $existing->fetchColumn();
            if ($existId) {
                $ibEmailToId[$r->email] = (int)$existId;
                logRow($sec,'skip',"{$r->email} — already exists (id={$existId})");
                $skip++;
            } elseif (!$isDryRun) {
                [$fn,$ln] = splitName($r->fullname ?? '');
                $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/','',strtoupper($r->fullname??'')),0,4)).mt_rand(1000,9999);
                while (newExists("SELECT COUNT(*) FROM crm_ibs WHERE referral_code=?",[$code]))
                    $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/','',strtoupper($r->fullname??'')),0,4)).mt_rand(1000,9999);

                $newId = newRow(
                    "INSERT INTO crm_ibs (name,email,password,phone,country,referral_code,commission_rate,commission_type,status)
                     VALUES (?,?,?,?,?,?,?,'lot',?)",
                    [$r->fullname??$r->email, $r->email, hashPass($r->password??''),
                     $r->mobile??'', $r->country??'', $code,
                     $defaultRate, mapStatus((int)($r->status??0))]
                );
                $ibEmailToId[$r->email] = $newId;
                logRow($sec,'ok',"{$r->email} → inserted id={$newId}");
                $ins++;
            } else {
                logRow($sec,'dry',"{$r->email} → would insert");
                $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 4 — CLIENTS  (tbl_user → crm_clients)
       ib1 column = email of the referring IB (first upline)
       ib_status=2 means the user is ALSO an IB → create crm_ibs record too
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Clients (tbl_user)'; $ins = $skip = $err = 0;
    // tbl_user uid → new crm_clients.id (for linking tbl_liveaccounts)
    $userEmailToClientId = [];

    foreach ($old_db->query("SELECT * FROM tbl_user") as $r) {
        try {
            $existing = $crm_db->prepare("SELECT id FROM crm_clients WHERE email=? LIMIT 1");
            $existing->execute([$r->email]);
            $existId = $existing->fetchColumn();
            if ($existId) {
                $userEmailToClientId[$r->email] = (int)$existId;
                logRow($sec,'skip',"{$r->email} — already exists (id={$existId})");
                $skip++;
                continue;
            }

            // Resolve IB: ib1 is the direct referrer email from partner_reg or tbl_user
            $ibId = 0;
            $ib1Email = $r->ib1 ?? '';
            if ($ib1Email) {
                // Check if that email is in our ibEmailToId map already
                if (isset($ibEmailToId[$ib1Email])) {
                    $ibId = $ibEmailToId[$ib1Email];
                } else {
                    // Try to find in crm_ibs
                    $found = $crm_db->prepare("SELECT id FROM crm_ibs WHERE email=? LIMIT 1");
                    $found->execute([$ib1Email]);
                    $ibId = (int)($found->fetchColumn() ?: 0);
                }
            }

            [$fn,$ln] = splitName($r->fullname ?? '');
            if (!$fn) $fn = $r->email;

            if (!$isDryRun) {
                $newId = newRow(
                    "INSERT INTO crm_clients
                     (first_name,last_name,email,password,plain_password,phone,country,
                      ib_id,status,kyc_status)
                     VALUES (?,?,?,?,?,?,?,?,?,?)",
                    [$fn, $ln, $r->email, hashPass($r->password??''),
                     $r->password??'', $r->mobile??'', $r->country??'',
                     $ibId, mapStatus((int)($r->status??0)),
                     mapKyc((int)($r->kyc_status??0))]
                );
                $userEmailToClientId[$r->email] = $newId;

                // If this user is also an IB (ib_status=2), create crm_ibs entry too
                if ((int)($r->ib_status??0) === 2 && !isset($ibEmailToId[$r->email]) &&
                    !newExists("SELECT COUNT(*) FROM crm_ibs WHERE email=?",[$r->email])) {
                    $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/','',strtoupper($r->fullname??'')),0,4)).mt_rand(1000,9999);
                    while (newExists("SELECT COUNT(*) FROM crm_ibs WHERE referral_code=?",[$code]))
                        $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/','',strtoupper($r->fullname??'')),0,4)).mt_rand(1000,9999);
                    $newIbId = newRow(
                        "INSERT INTO crm_ibs (name,email,password,phone,country,
                          referral_code,commission_rate,commission_type,client_id,parent_ib_id,status)
                         VALUES (?,?,?,?,?,?,?,'lot',?,?,?)",
                        [$r->fullname??$r->email, $r->email, hashPass($r->password??''),
                         $r->mobile??'', $r->country??'',
                         $code, $defaultRate, $newId, $ibId,
                         mapStatus((int)($r->status??0))]
                    );
                    $ibEmailToId[$r->email] = $newIbId;
                    logRow($sec,'ok',"{$r->email} → client id={$newId} + IB id={$newIbId} (ib_status=2)");
                } else {
                    logRow($sec,'ok',"{$r->email} → client id={$newId}, ib_id={$ibId}");
                }
                $ins++;
            } else {
                $userEmailToClientId[$r->email] = 0; // placeholder for dry run
                logRow($sec,'dry',"{$r->email} → would insert (ib_id={$ibId})".((int)($r->ib_status??0)===2?' + IB record':''));
                $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 5 — IB HIERARCHY: set parent_ib_id
       tbl_user.ib2 is the parent of ib1 (grandparent IB).
       We already set direct parent via ib1. This pass sets parent_ib_id
       on newly created crm_ibs records for tbl_user dual-role users.
       ═══════════════════════════════════════════════════════════════════ */
    if (!$isDryRun) {
        $sec2 = 'IB Hierarchy'; $upd = 0;
        foreach ($old_db->query("SELECT email,ib1,ib2 FROM tbl_user WHERE ib_status=2") as $r) {
            // ib1 is their direct upline IB
            $parentEmail = $r->ib1 ?? '';
            if ($parentEmail && isset($ibEmailToId[$r->email]) && isset($ibEmailToId[$parentEmail])) {
                try {
                    $crm_db->prepare("UPDATE crm_ibs SET parent_ib_id=? WHERE id=? AND parent_ib_id=0")
                           ->execute([$ibEmailToId[$parentEmail], $ibEmailToId[$r->email]]);
                    $upd++;
                } catch (Throwable $e) {}
            }
        }
        logRow('IB Hierarchy','ok',"Updated {$upd} parent_ib_id links");
    }

    /* ═══════════════════════════════════════════════════════════════════
       § 6 — TRADING ACCOUNTS  (tbl_liveaccounts → crm_client_accounts)
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Trading Accounts (tbl_liveaccounts)'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_liveaccounts") as $r) {
        try {
            $mt5Login = (int)($r->tradeid ?? 0);
            if (!$mt5Login) { logRow($sec,'skip',"Row #{$r->id} — no tradeid"); $skip++; continue; }

            if (newExists("SELECT COUNT(*) FROM crm_client_accounts WHERE mt5_login=?",[$mt5Login])) {
                logRow($sec,'skip',"MT5 #{$mt5Login} — already in crm_client_accounts");
                $skip++;
                continue;
            }

            // Resolve client_id via email
            $clientId = 0;
            $email = $r->email ?? '';
            if ($email) {
                if (isset($userEmailToClientId[$email])) {
                    $clientId = $userEmailToClientId[$email];
                } else {
                    $stmt = $crm_db->prepare("SELECT id FROM crm_clients WHERE email=? LIMIT 1");
                    $stmt->execute([$email]);
                    $clientId = (int)($stmt->fetchColumn() ?: 0);
                }
            }
            if (!$clientId) { logRow($sec,'skip',"MT5 #{$mt5Login} — no matching client for email '{$email}'"); $skip++; continue; }

            // Resolve mt5_group from account_type name
            $mt5Group = '';
            if ($r->account_type) {
                $grp = $old_db->prepare("SELECT account_group FROM account_types WHERE account_name=? LIMIT 1");
                $grp->execute([$r->account_type]);
                $mt5Group = $grp->fetchColumn() ?: '';
            }

            if (!$isDryRun) {
                newRow("INSERT INTO crm_client_accounts (client_id,mt5_login,label,mt5_group,master_password,investor_password,is_primary,status,created_at)
                        VALUES (?,?,?,?,?,?,1,'active',?)",
                    [$clientId, $mt5Login, $r->account_name??'', $mt5Group,
                     $r->master_pwd??'', $r->invester_pwd??'',
                     $r->reg_date ?? date('Y-m-d H:i:s')]);

                // Also update primary mt5_login on crm_clients if not set
                $crm_db->prepare("UPDATE crm_clients SET mt5_login=?, mt5_group=? WHERE id=? AND (mt5_login IS NULL OR mt5_login=0)")
                       ->execute([$mt5Login, $mt5Group, $clientId]);

                logRow($sec,'ok',"MT5 #{$mt5Login} → client_id={$clientId} group={$mt5Group}");
                $ins++;
            } else {
                logRow($sec,'dry',"MT5 #{$mt5Login} → would link to client_id={$clientId}");
                $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 7 — TRANSACTIONS  (tbl_transaction → crm_deposits / crm_withdrawals)
       transaction_type: 'Deposit' | 'Withdrawal'
       status: 0=pending, 1=approved, 2=rejected
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Transactions (tbl_transaction)'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_transaction") as $r) {
        try {
            $email  = $r->email ?? '';
            $amount = (float)($r->amount ?? 0);
            $txId   = $r->transaction_id ?? '';
            $type   = strtolower($r->transaction_type ?? '');
            $status = match((int)($r->status??0)) { 1 => 'approved', 2 => 'rejected', default => 'pending' };
            $method = $r->method ?? 'Bank';

            // Resolve client_id
            $clientId = 0;
            if ($email && isset($userEmailToClientId[$email])) $clientId = $userEmailToClientId[$email];
            if (!$clientId && $email) {
                $s = $crm_db->prepare("SELECT id FROM crm_clients WHERE email=? LIMIT 1");
                $s->execute([$email]);
                $clientId = (int)($s->fetchColumn() ?: 0);
            }
            if (!$clientId) {
                // Try IB
                $s = $crm_db->prepare("SELECT id FROM crm_ibs WHERE email=? LIMIT 1");
                $s->execute([$email]);
                $clientId = (int)($s->fetchColumn() ?: 0);
                if ($clientId) {
                    logRow($sec,'skip',"TXN {$txId} belongs to IB {$email} — IB withdrawals not auto-migrated");
                    $skip++;
                    continue;
                }
                logRow($sec,'skip',"TXN {$txId} — no matching client for {$email}");
                $skip++;
                continue;
            }

            if ($type === 'deposit') {
                if (newExists("SELECT COUNT(*) FROM crm_deposits WHERE reference=?",[$txId])) {
                    logRow($sec,'skip',"Deposit {$txId} — already exists"); $skip++; continue;
                }
                if (!$isDryRun) {
                    newRow("INSERT INTO crm_deposits (client_id,mt5_login,amount,method,reference,notes,status,created_at) VALUES (?,0,?,?,?,?,?,?)",
                        [$clientId,$amount,$method,$txId,"Migrated from old CRM",$status,$r->Date??date('Y-m-d H:i:s')]);
                    logRow($sec,'ok',"Deposit {$txId} \${$amount} → client_id={$clientId} [{$status}]");
                    $ins++;
                } else {
                    logRow($sec,'dry',"Deposit {$txId} \${$amount} → would insert [{$status}]");
                    $ins++;
                }
            } elseif ($type === 'withdrawal') {
                if (newExists("SELECT COUNT(*) FROM crm_withdrawals WHERE notes LIKE ?",["%{$txId}%"])) {
                    logRow($sec,'skip',"Withdrawal {$txId} — already exists"); $skip++; continue;
                }
                $bankName  = $r->deposit_bank_name ?? $r->bank_name ?? '';
                $accName   = $r->deposit_acc_holder_name ?? $r->acc_holder_name ?? '';
                $accNo     = $r->deposit_acc_no ?? $r->acc_no ?? '';
                if (!$isDryRun) {
                    newRow("INSERT INTO crm_withdrawals (client_id,mt5_login,amount,method,bank_name,account_number,account_name,notes,status,created_at) VALUES (?,0,?,?,?,?,?,?,?,?)",
                        [$clientId,$amount,$method,$bankName,$accNo,$accName,"TXN:{$txId}",$status,$r->Date??date('Y-m-d H:i:s')]);
                    logRow($sec,'ok',"Withdrawal {$txId} \${$amount} → client_id={$clientId} [{$status}]");
                    $ins++;
                } else {
                    logRow($sec,'dry',"Withdrawal {$txId} \${$amount} → would insert [{$status}]");
                    $ins++;
                }
            } else {
                logRow($sec,'skip',"TXN {$txId} unknown type '{$r->transaction_type}'"); $skip++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 8 — PAYMENT METHODS  (tbl_payment → crm_payment_methods)
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Payment Methods (tbl_payment)'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_payment") as $r) {
        try {
            if (newExists("SELECT COUNT(*) FROM crm_payment_methods WHERE name=?",[$r->payment_name])) {
                logRow($sec,'skip',"{$r->payment_name} — already exists"); $skip++; continue;
            }
            $bankDetails = json_encode([
                'bank_name'   => $r->bank_name ?? '',
                'account_holder' => $r->acc_holder_name ?? '',
                'account_no'  => $r->accno ?? '',
                'ifsc'        => $r->ifsc ?? '',
                'address'     => $r->payement_address ?? '',
            ]);
            if (!$isDryRun) {
                newRow("INSERT INTO crm_payment_methods (name,type,bank_details,logo,enabled,created_at) VALUES (?,?,?,?,1,NOW())",
                    [$r->payment_name, 'both', $bankDetails, $r->payment_image??'']);
                logRow($sec,'ok',"{$r->payment_name} → inserted"); $ins++;
            } else {
                logRow($sec,'dry',"{$r->payment_name} → would insert"); $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 9 — TICKETS  (tbl_tickets → crm_tickets)
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Support Tickets (tbl_tickets)'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_tickets") as $r) {
        try {
            $email = $r->email ?? '';
            $clientId = 0; $ibId = 0;
            if ($email) {
                $s = $crm_db->prepare("SELECT id FROM crm_clients WHERE email=? LIMIT 1");
                $s->execute([$email]); $clientId = (int)($s->fetchColumn() ?: 0);
                if (!$clientId) {
                    $s = $crm_db->prepare("SELECT id FROM crm_ibs WHERE email=? LIMIT 1");
                    $s->execute([$email]); $ibId = (int)($s->fetchColumn() ?: 0);
                }
            }
            $userId   = $ibId ?: $clientId;
            // Dedup: skip if same user already has a ticket with same subject
            if ($userId && newExists("SELECT COUNT(*) FROM crm_tickets WHERE user_id=? AND subject=?",
                    [$userId, $r->title??'Support Request'])) {
                logRow($sec,'skip',"{$r->ticketid} — similar ticket already exists for user {$email}"); $skip++; continue;
            }
            $status = match((int)($r->status??0)) { 1 => 'resolved', 2 => 'in_progress', default => 'open' };
            $priority = in_array(strtolower($r->priority??''),['high','medium','low']) ? strtolower($r->priority) : 'medium';
            $userType = $ibId ? 'ib' : 'client';
            $userId   = $ibId ?: $clientId;
            if (!$isDryRun && $userId) {
                $newTid = newRow("INSERT INTO crm_tickets (user_type,user_id,subject,priority,status) VALUES (?,?,?,?,?)",
                    [$userType, $userId,
                     $r->title??'Support Request',
                     $priority, $status]);
                if ($r->description) {
                    newRow("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message) VALUES (?,?,?,?)",
                        [$newTid, $userType, $userId, $r->description]);
                }
                logRow($sec,'ok',"{$r->ticketid} → inserted ticket_id={$newTid}"); $ins++;
            } else {
                logRow($sec,'dry',"{$r->ticketid} → would insert"); $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

    /* ═══════════════════════════════════════════════════════════════════
       § 10 — COMMISSION LOG  (tbl_downline_commission_log → crm_ib_commissions)
       ═══════════════════════════════════════════════════════════════════ */
    $sec = 'Commission Log (tbl_downline_commission_log)'; $ins = $skip = $err = 0;
    foreach ($old_db->query("SELECT * FROM tbl_downline_commission_log") as $r) {
        try {
            $parentEmail = $r->parent_email ?? '';
            $amount = (float)($r->value ?? 0);
            if (!$parentEmail || $amount <= 0) { $skip++; continue; }

            // Resolve IB id
            $ibId = $ibEmailToId[$parentEmail] ?? 0;
            if (!$ibId) {
                $s = $crm_db->prepare("SELECT id FROM crm_ibs WHERE email=? LIMIT 1");
                $s->execute([$parentEmail]); $ibId = (int)($s->fetchColumn() ?: 0);
            }
            if (!$ibId) {
                logRow($sec,'skip',"Commission #{$r->id} — no matching IB for {$parentEmail}"); $skip++; continue;
            }

            // Resolve downline client_id
            $downlineEmail = $r->downline_email ?? '';
            $clientId = 0;
            if ($downlineEmail) {
                $clientId = $userEmailToClientId[$downlineEmail] ?? 0;
                if (!$clientId) {
                    $s = $crm_db->prepare("SELECT id FROM crm_clients WHERE email=? LIMIT 1");
                    $s->execute([$downlineEmail]); $clientId = (int)($s->fetchColumn() ?: 0);
                }
            }

            if (!$isDryRun) {
                newRow("INSERT INTO crm_ib_commissions (ib_id,client_id,commission_type,amount,reference_id,level,mt5_group,status,created_at)
                        VALUES (?,?,'trade',?,?,?,'','paid',?)",
                    [$ibId, $clientId, $amount, "MIGRATED_{$r->id}",
                     (int)($r->level??1),
                     $r->created_at??date('Y-m-d H:i:s')]);
                logRow($sec,'ok',"Commission #{$r->id} \${$amount} → ib_id={$ibId}"); $ins++;
            } else {
                logRow($sec,'dry',"Commission #{$r->id} \${$amount} → would insert for ib_id={$ibId}"); $ins++;
            }
        } catch (Throwable $e) { logRow($sec,'err',$e->getMessage()); $err++; }
    }
    $summary['sections'][$sec] = compact('ins','skip','err');

} // end if ($runNow)

?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Old CRM Migration — ForexCRM</title>
<?php include __DIR__.'/../_style.php'; ?>
<style>
.mig-card{background:#161b2a;border:1px solid #1f2641;border-radius:14px;padding:28px;margin-bottom:22px}
.mig-title{font-size:20px;font-weight:700;color:#4f8cff;margin-bottom:4px}
.mig-sub{color:#7a8299;font-size:13px;margin-bottom:22px}
.mig-steps li{color:#c8cadc;font-size:13px;margin-bottom:5px;line-height:1.6}
.mig-steps code{background:#0d1020;padding:2px 7px;border-radius:5px;font-family:monospace;color:#a8d8ff}
table.mig-log{width:100%;border-collapse:collapse;font-size:12.5px}
table.mig-log th{background:#1a2035;color:#7a8299;padding:7px 10px;text-align:left;border-bottom:1px solid #1f2641}
table.mig-log td{padding:6px 10px;border-bottom:1px solid #161b2a;vertical-align:top}
table.mig-log tr:hover td{background:#1a2035}
.s-ok{color:#22c55e;font-weight:700}.s-skip{color:#f59e0b;font-weight:700}
.s-err{color:#ef4444;font-weight:700}.s-dry{color:#4f8cff;font-weight:700}
.badge-sec{display:inline-block;background:#1a2035;color:#c8cadc;padding:2px 9px;border-radius:99px;font-size:11px;margin-right:3px}
.sum-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin-bottom:22px}
.sum-box{background:#1a2035;border-radius:10px;padding:14px;border-left:3px solid #4f8cff}
.sum-box h4{font-size:12px;color:#7a8299;margin:0 0 4px}
.sum-box .nums{font-size:13px;color:#e8eaed}
.sum-box .nums span{margin-right:8px}
.su-ins{color:#22c55e}.su-sk{color:#f59e0b}.su-er{color:#ef4444}
.alert-warn{background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.3);border-radius:8px;padding:12px 16px;color:#fca5a5;font-size:13px;margin-bottom:20px}
.alert-info{background:rgba(79,140,255,.1);border:1px solid rgba(79,140,255,.25);border-radius:8px;padding:12px 16px;color:#a8d8ff;font-size:13px;margin-bottom:20px}
</style>
</head>
<body>
<div style="max-width:1100px;margin:30px auto;padding:0 20px">

  <div class="mig-card">
    <div class="mig-title">🔄 Old CRM Migration Tool</div>
    <div class="mig-sub">Migrate data from <code>trikundtrad_ffxliquidity</code> → <code>forex_crm</code></div>

    <!-- Prerequisites -->
    <div style="background:#0d1020;border-radius:10px;padding:18px;margin-bottom:22px">
      <div style="font-weight:600;color:#c8cadc;margin-bottom:10px">📋 Prerequisites — Import the old SQL first</div>
      <ol class="mig-steps">
        <li>Open phpMyAdmin or HeidiSQL on this server</li>
        <li>Create a new database: <code>CREATE DATABASE old_crm CHARACTER SET utf8mb4;</code></li>
        <li>Import the SQL dump: <code>mysql -u root old_crm &lt; "trikundtrad_ffxliquidity (6).sql"</code></li>
        <li>Then return here and run Dry Run first to preview, then Live Run to apply</li>
      </ol>
    </div>

    <!-- Schema mapping summary -->
    <div style="background:#0d1020;border-radius:10px;padding:18px;margin-bottom:22px">
      <div style="font-weight:600;color:#c8cadc;margin-bottom:10px">🗺️ What Gets Migrated</div>
      <table style="font-size:12.5px;width:100%;border-collapse:collapse;color:#c8cadc">
        <tr style="color:#7a8299"><th style="padding:5px 8px;text-align:left">Old Table</th><th style="padding:5px 8px;text-align:left">→ New Table</th><th style="padding:5px 8px;text-align:left">Notes</th></tr>
        <tr><td style="padding:5px 8px"><code>account_types</code></td><td style="padding:5px 8px"><code>crm_account_types</code></td><td style="padding:5px 8px">MT5 groups + spread types</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_admin</code></td><td style="padding:5px 8px"><code>crm_admins</code></td><td style="padding:5px 8px">category 1=admin, 2=support</td></tr>
        <tr><td style="padding:5px 8px"><code>partner_reg</code></td><td style="padding:5px 8px"><code>crm_ibs</code></td><td style="padding:5px 8px">IB/partner accounts</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_user</code></td><td style="padding:5px 8px"><code>crm_clients</code> (+<code>crm_ibs</code> if ib_status=2)</td><td style="padding:5px 8px">ib1 email → ib_id FK; plaintext pw → bcrypt</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_liveaccounts</code></td><td style="padding:5px 8px"><code>crm_client_accounts</code></td><td style="padding:5px 8px">tradeid=MT5 login; master/investor passwords</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_transaction</code> (Deposit)</td><td style="padding:5px 8px"><code>crm_deposits</code></td><td style="padding:5px 8px">Dedup via transaction_id</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_transaction</code> (Withdrawal)</td><td style="padding:5px 8px"><code>crm_withdrawals</code></td><td style="padding:5px 8px">Dedup via transaction_id</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_payment</code></td><td style="padding:5px 8px"><code>crm_payment_methods</code></td><td style="padding:5px 8px">Bank + UPI payment channels</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_tickets</code></td><td style="padding:5px 8px"><code>crm_tickets</code></td><td style="padding:5px 8px">Support tickets by client/IB email</td></tr>
        <tr><td style="padding:5px 8px"><code>tbl_downline_commission_log</code></td><td style="padding:5px 8px"><code>crm_ib_commissions</code></td><td style="padding:5px 8px">Per-level IB payout history</td></tr>
      </table>
    </div>

    <?php if ($oldConnErr): ?>
    <div class="alert-warn">
      ⚠️ <strong>Cannot connect to old database</strong> (<code><?= OLD_DB_NAME ?></code>): <?= htmlspecialchars($oldConnErr) ?><br>
      Please import the SQL dump and create the <code><?= OLD_DB_NAME ?></code> database first.
    </div>
    <?php elseif (!$runNow): ?>
    <div class="alert-info">ℹ️ Choose <strong>Dry Run</strong> to preview results without making any changes, or <strong>Live Run</strong> to actually migrate data.</div>
    <?php endif; ?>

    <!-- Action buttons -->
    <form method="post" style="display:flex;gap:12px;flex-wrap:wrap">
      <?= csrf_field() ?>
      <button type="submit" name="dry_run" class="btn btn-outline" style="min-width:150px">
        🔍 Dry Run (preview)
      </button>
      <button type="submit" name="live_run" class="btn btn-primary" style="min-width:150px;background:#22c55e;border-color:#22c55e"
        onclick="return confirm('This will INSERT data into forex_crm. Are you sure?')">
        ✅ Live Run (apply changes)
      </button>
    </form>
  </div>

  <?php if ($runNow && !$oldConnErr): ?>

  <!-- Mode banner -->
  <?php if ($isDryRun): ?>
  <div class="alert-info" style="font-size:14px;font-weight:600">🔍 DRY RUN — nothing was written to the database</div>
  <?php else: ?>
  <div style="background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.25);border-radius:8px;padding:12px 16px;color:#86efac;font-size:14px;font-weight:600;margin-bottom:16px">✅ LIVE RUN — data was inserted into forex_crm</div>
  <?php endif; ?>

  <!-- Summary grid -->
  <?php if (!empty($summary['sections'])): ?>
  <div class="mig-card">
    <div style="font-weight:600;color:#c8cadc;margin-bottom:14px">Summary</div>
    <div class="sum-grid">
      <?php foreach ($summary['sections'] as $name => $s): ?>
      <div class="sum-box">
        <h4><?= htmlspecialchars($name) ?></h4>
        <div class="nums">
          <span class="su-ins">✓ <?= $s['ins'] ?></span>
          <span class="su-sk">⚬ <?= $s['skip'] ?></span>
          <span class="su-er">✗ <?= $s['err'] ?></span>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Detailed log -->
  <div class="mig-card">
    <div style="font-weight:600;color:#c8cadc;margin-bottom:14px">Detailed Log (<?= count($log) ?> entries)</div>
    <table class="mig-log">
      <thead><tr><th>#</th><th>Section</th><th>Status</th><th>Detail</th></tr></thead>
      <tbody>
        <?php foreach ($log as $i => $entry): ?>
        <tr>
          <td style="color:#7a8299;width:40px"><?= $i+1 ?></td>
          <td><span class="badge-sec"><?= htmlspecialchars($entry['section']) ?></span></td>
          <td class="s-<?= $entry['status'] ?>"><?= strtoupper($entry['status']) ?></td>
          <td><?= htmlspecialchars($entry['detail']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$log): ?>
        <tr><td colspan="4" style="color:#7a8299;text-align:center;padding:20px">No entries — old database may be empty or connection failed.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php endif; ?>

</div>
</body></html>
