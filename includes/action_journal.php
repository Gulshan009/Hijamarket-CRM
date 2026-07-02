<?php
/**
 * Unified Action Journal — audit trail + automated undo for state-changing
 * admin/client/IB actions. Additive to the existing audit()/crm_audit_log
 * trail; this layer is what powers "Undo" in admin/action_journal.php.
 */

// ── Recording ──────────────────────────────────────────────────────────────

/**
 * Record a journal entry. Returns the new journal id (0 if not recorded,
 * e.g. demo mode or DB error).
 *
 * $opts keys:
 *   actor_type   admin|client|ib|system (default admin)
 *   actor_id     int
 *   actor_name   string
 *   action_type  string, e.g. 'deposit.approve'
 *   entity_type  string, e.g. 'deposit'
 *   entity_id    string|int
 *   mt5_login    int|null
 *   before_state array|null
 *   after_state  array|null
 *   reversible   bool — if true, reverse_action is set to action_type and
 *                status='active'; if false, status='irreversible' (default true)
 *   reverse_params array|null — extra data the undo handler needs
 */
function record_action(array $opts): int {
    if (isDemoMode()) return 0;
    $reversible = $opts['reversible'] ?? true;
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        return _dbExec_real(
            "INSERT INTO crm_action_journal
                (actor_type, actor_id, actor_name, action_type, entity_type, entity_id, mt5_login,
                 before_state, after_state, reverse_action, reverse_params, status, ip_address)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $opts['actor_type'] ?? 'admin',
                $opts['actor_id'] ?? 0,
                $opts['actor_name'] ?? '',
                $opts['action_type'],
                $opts['entity_type'] ?? '',
                (string)($opts['entity_id'] ?? ''),
                $opts['mt5_login'] ?? null,
                array_key_exists('before_state', $opts) ? json_encode($opts['before_state']) : null,
                array_key_exists('after_state', $opts) ? json_encode($opts['after_state']) : null,
                $reversible ? $opts['action_type'] : null,
                array_key_exists('reverse_params', $opts) ? json_encode($opts['reverse_params']) : null,
                $reversible ? 'active' : 'irreversible',
                $ip,
            ]
        );
    } catch (\Throwable $e) {
        error_log('[ActionJournal] Failed to record '.($opts['action_type'] ?? '?').': '.$e->getMessage());
        return 0;
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────

/** Read a value from an API response trying multiple key casings. */
function jaf_val(array $arr, array $keys, $default = null) {
    foreach ($keys as $k) {
        if (array_key_exists($k, $arr)) return $arr[$k];
    }
    return $default;
}

function jaf_decode(?string $json): array {
    if (!$json) return [];
    $d = json_decode($json, true);
    return is_array($d) ? $d : [];
}

// ── Undo handlers ────────────────────────────────────────────────────────
// Each handler: function(object $row, object $admin): array{ok:bool, msg:string, after_state?:array}
// $row is the crm_action_journal row (before_state/after_state/reverse_params already decoded to arrays via ->_before / ->_after / ->_params)

function jaf_undo_deposit_approve(object $row, object $admin): array {
    $depId = (int)$row->entity_id;
    $login = (int)($row->mt5_login ?? 0);
    $amount = (float)jaf_val($row->_after, ['amount'], 0);
    $dep = dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='approved'", [$depId]);
    if (!$dep) return ['ok'=>false, 'msg'=>"Deposit #$depId is no longer in 'approved' status"];
    if ($amount <= 0) return ['ok'=>false, 'msg'=>'Original amount unknown — cannot undo safely'];

    $res = apiPost('/api/balance/withdraw', [
        'login'   => $login,
        'amount'  => $amount,
        'comment' => "Undo deposit approval #$depId (journal #{$row->id})",
    ]);
    if (!($res['success'] ?? false)) {
        return ['ok'=>false, 'msg'=>'MT5 debit failed: '.($res['error'] ?? 'unknown error')];
    }
    dbAffect("UPDATE crm_deposits SET status='pending', processed_by=NULL, processed_at=NULL, deal_id=0,
              admin_notes=CONCAT(COALESCE(admin_notes,''), '\n[UNDO] Approval reverted by ', ?, ' — debit deal: ', ?) WHERE id=?",
        [$admin->name, $res['dealId'] ?? 'N/A', $depId]);
    notify('client', (int)$dep->client_id, 'Deposit Approval Reverted',
        'Your deposit of $'.number_format($amount,2).' approval was reverted by an administrator and the funds were removed from your MT5 account.');
    logClientEvent((int)$dep->client_id, 'DEPOSIT_APPROVAL_UNDONE',
        "Admin {$admin->name} undid approval of deposit #$depId \$$amount", $admin->id);
    audit($admin->id, $admin->name, 'DEPOSIT_APPROVAL_UNDONE', 'deposit', $depId, "Via Action Journal #{$row->id}, debit deal: ".($res['dealId'] ?? 'N/A'));

    return ['ok'=>true, 'msg'=>"Deposit #$depId reverted to pending; MT5 #$login debited \$".number_format($amount,2),
            'after_state'=>['status'=>'pending', 'debit_deal_id'=>$res['dealId'] ?? null]];
}

function jaf_undo_withdrawal_approve(object $row, object $admin): array {
    $wid = (int)$row->entity_id;
    $login = (int)($row->mt5_login ?? 0);
    $amount = (float)jaf_val($row->_after, ['amount'], 0);
    $wd = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='approved'", [$wid]);
    if (!$wd) return ['ok'=>false, 'msg'=>"Withdrawal #$wid is no longer in 'approved' status"];
    if ($amount <= 0) return ['ok'=>false, 'msg'=>'Original amount unknown — cannot undo safely'];

    $res = apiPost('/api/balance/deposit', [
        'login'   => $login,
        'amount'  => $amount,
        'comment' => "Undo withdrawal approval #$wid (journal #{$row->id})",
    ]);
    if (!($res['success'] ?? false)) {
        return ['ok'=>false, 'msg'=>'MT5 re-credit failed: '.($res['error'] ?? 'unknown error')];
    }
    dbAffect("UPDATE crm_withdrawals SET status='pending', processed_by=NULL, processed_at=NULL, deal_id=0,
              admin_notes=CONCAT(COALESCE(admin_notes,''), '\n[UNDO] Approval reverted by ', ?, ' — re-credit deal: ', ?) WHERE id=?",
        [$admin->name, $res['dealId'] ?? 'N/A', $wid]);
    notify('client', (int)$wd->client_id, 'Withdrawal Approval Reverted',
        'Your withdrawal of $'.number_format($amount,2).' approval was reverted by an administrator and the funds were returned to your MT5 account.');
    logClientEvent((int)$wd->client_id, 'WITHDRAWAL_APPROVAL_UNDONE',
        "Admin {$admin->name} undid approval of withdrawal #$wid \$$amount", $admin->id);
    audit($admin->id, $admin->name, 'WITHDRAWAL_APPROVAL_UNDONE', 'withdrawal', $wid, "Via Action Journal #{$row->id}, re-credit deal: ".($res['dealId'] ?? 'N/A'));

    return ['ok'=>true, 'msg'=>"Withdrawal #$wid reverted to pending; MT5 #$login re-credited \$".number_format($amount,2),
            'after_state'=>['status'=>'pending', 'credit_deal_id'=>$res['dealId'] ?? null]];
}

function jaf_undo_islamic_decision(object $row, object $admin): array {
    $rid = (int)$row->entity_id;
    $login = (int)($row->mt5_login ?? 0);
    $r = dbRow("SELECT * FROM crm_islamic_requests WHERE id=?", [$rid]);
    if (!$r || $r->status === 'pending') return ['ok'=>false, 'msg'=>"Islamic request #$rid is not in a decided state"];

    $prevStatus = $r->status;
    if ($prevStatus === 'approved') {
        $oldGroup = jaf_val($row->_before, ['group'], null);
        if ($oldGroup) {
            $gr = apiPut("/api/account/{$login}/group", ['group'=>$oldGroup]);
            if (!($gr['success'] ?? false)) {
                return ['ok'=>false, 'msg'=>'Failed to revert MT5 #'.$login.' to previous group "'.$oldGroup.'": '.($gr['error'] ?? 'unknown error')];
            }
        }
    }
    dbAffect("UPDATE crm_islamic_requests SET status='pending', admin_note=CONCAT(COALESCE(admin_note,''), '\n[UNDO] Decision reverted by ', ?), updated_at=NOW() WHERE id=?",
        [$admin->name, $rid]);
    notify('client', (int)$r->client_id, 'Islamic Account Request', 'Your swap-free account request decision was reverted and is pending review again.');
    audit($admin->id, $admin->name, 'ISLAMIC_DECISION_UNDONE', 'islamic_request', $rid, "Via Action Journal #{$row->id}, was: $prevStatus");

    return ['ok'=>true, 'msg'=>"Islamic request #$rid reverted to pending".(($prevStatus==='approved' && $oldGroup) ? "; MT5 #$login moved back to group '$oldGroup'" : ''),
            'after_state'=>['status'=>'pending']];
}

function jaf_undo_change_leverage(object $row, object $admin): array {
    $login = (int)($row->mt5_login ?? 0);
    $oldLeverage = jaf_val($row->_before, ['leverage'], null);
    if ($oldLeverage === null) return ['ok'=>false, 'msg'=>'Previous leverage was not captured — cannot undo'];

    $res = apiPut("/api/User/{$login}", ['leverage'=>(int)$oldLeverage]);
    if (!($res['success'] ?? false) && !isset($res['message'])) {
        return ['ok'=>false, 'msg'=>'MT5 leverage revert failed: '.($res['error'] ?? 'unknown error')];
    }
    $clientId = (int)$row->entity_id;
    audit($admin->id, $admin->name, 'LEVERAGE_CHANGE_UNDONE', 'client', $clientId, "MT5 #$login leverage reverted to 1:$oldLeverage via Action Journal #{$row->id}");
    logClientEvent($clientId, 'LEVERAGE_CHANGED', "Admin {$admin->name} reverted MT5 #$login leverage to 1:$oldLeverage", $admin->id);

    return ['ok'=>true, 'msg'=>"MT5 #$login leverage reverted to 1:$oldLeverage", 'after_state'=>['leverage'=>$oldLeverage]];
}

function jaf_undo_change_group(object $row, object $admin): array {
    $login = (int)($row->mt5_login ?? 0);
    $oldGroup = jaf_val($row->_before, ['group'], null);
    if (!$oldGroup) return ['ok'=>false, 'msg'=>'Previous group was not captured — cannot undo'];

    $res = apiPut("/api/User/{$login}", ['group'=>$oldGroup]);
    if (!($res['success'] ?? false) && !isset($res['message'])) {
        return ['ok'=>false, 'msg'=>'MT5 group revert failed: '.($res['error'] ?? 'unknown error')];
    }
    $clientId = (int)$row->entity_id;
    dbAffect("UPDATE crm_client_accounts SET mt5_group=? WHERE client_id=? AND mt5_login=?", [$oldGroup, $clientId, $login]);
    dbAffect("UPDATE crm_clients SET mt5_group=? WHERE id=? AND mt5_login=?", [$oldGroup, $clientId, $login]);
    audit($admin->id, $admin->name, 'GROUP_CHANGE_UNDONE', 'client', $clientId, "MT5 #$login group reverted to '$oldGroup' via Action Journal #{$row->id}");
    logClientEvent($clientId, 'GROUP_CHANGED', "Admin {$admin->name} reverted MT5 #$login group to '$oldGroup'", $admin->id);

    return ['ok'=>true, 'msg'=>"MT5 #$login group reverted to '$oldGroup'", 'after_state'=>['group'=>$oldGroup]];
}

function jaf_undo_copytrading_subscribe(object $row, object $admin): array {
    $subId = jaf_val($row->_after, ['id'], null);
    if (!$subId) return ['ok'=>false, 'msg'=>'Subscription id was not captured — cannot undo'];
    $r = apiDelete("/api/copytrading/subscriptions/$subId");
    if (isset($r['error'])) return ['ok'=>false, 'msg'=>'Failed to remove subscription: '.$r['error']];
    audit($admin->id, $admin->name, 'COPYTRADING_SUBSCRIBE_UNDONE', 'copytrading_subscription', $subId, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Copy trading subscription #$subId removed", 'after_state'=>['deleted'=>true]];
}

function jaf_undo_copytrading_pause(object $row, object $admin): array {
    $subId = (int)$row->entity_id;
    $r = apiPost("/api/copytrading/subscriptions/$subId/resume", []);
    if (isset($r['error'])) return ['ok'=>false, 'msg'=>'Failed to resume subscription: '.$r['error']];
    audit($admin->id, $admin->name, 'COPYTRADING_PAUSE_UNDONE', 'copytrading_subscription', $subId, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Copy trading subscription #$subId resumed", 'after_state'=>['isActive'=>true]];
}

function jaf_undo_copytrading_resume(object $row, object $admin): array {
    $subId = (int)$row->entity_id;
    $r = apiPost("/api/copytrading/subscriptions/$subId/pause", []);
    if (isset($r['error'])) return ['ok'=>false, 'msg'=>'Failed to pause subscription: '.$r['error']];
    audit($admin->id, $admin->name, 'COPYTRADING_RESUME_UNDONE', 'copytrading_subscription', $subId, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Copy trading subscription #$subId paused", 'after_state'=>['isActive'=>false]];
}

function jaf_undo_copytrading_delete(object $row, object $admin): array {
    $payload = $row->_before;
    if (!$payload) return ['ok'=>false, 'msg'=>'Original subscription details were not captured — cannot recreate'];
    unset($payload['id'], $payload['createdAt'], $payload['updatedAt']);
    $r = apiPost('/api/copytrading/subscribe', $payload);
    $newId = jaf_val($r, ['subscription'], []);
    $newId = is_array($newId) ? jaf_val($newId, ['id'], null) : null;
    if (!isset($r['subscription']) && !($r['success'] ?? false)) {
        return ['ok'=>false, 'msg'=>'Failed to recreate subscription: '.($r['message'] ?? $r['error'] ?? 'unknown error')];
    }
    audit($admin->id, $admin->name, 'COPYTRADING_DELETE_UNDONE', 'copytrading_subscription', $newId ?? '?', "Recreated from Action Journal #{$row->id} (approximate reversal, new id: ".($newId ?? '?').")");
    return ['ok'=>true, 'msg'=>"Subscription recreated as #".($newId ?? '?')." (approximate reversal — new subscription id)", 'after_state'=>['recreated_id'=>$newId]];
}

function jaf_undo_copytrading_engine_start(object $row, object $admin): array {
    $r = apiPost('/api/copytrading/stop', []);
    if (isset($r['error'])) return ['ok'=>false, 'msg'=>'Failed to stop copy trading engine: '.$r['error']];
    audit($admin->id, $admin->name, 'COPYTRADING_ENGINE_START_UNDONE', 'copytrading_engine', '0', "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>'Copy trading engine stopped', 'after_state'=>['running'=>false]];
}

function jaf_undo_copytrading_engine_stop(object $row, object $admin): array {
    $r = apiPost('/api/copytrading/start', []);
    if (isset($r['error'])) return ['ok'=>false, 'msg'=>'Failed to start copy trading engine: '.$r['error']];
    audit($admin->id, $admin->name, 'COPYTRADING_ENGINE_STOP_UNDONE', 'copytrading_engine', '0', "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>'Copy trading engine started', 'after_state'=>['running'=>true]];
}

function jaf_undo_client_transfer(object $row, object $admin): array {
    $from = jaf_val($row->_after, ['fromLogin','from_login'], null);
    $to   = jaf_val($row->_after, ['toLogin','to_login'], null);
    $amount = (float)jaf_val($row->_after, ['amount'], 0);
    if (!$from || !$to || $amount <= 0) return ['ok'=>false, 'msg'=>'Transfer details were not fully captured — cannot undo'];

    $res = apiPost('/api/balance/transfer', [
        'fromLogin' => (int)$to,
        'toLogin'   => (int)$from,
        'amount'    => $amount,
        'comment'   => "Undo transfer (journal #{$row->id})",
    ]);
    if (!($res['success'] ?? false)) return ['ok'=>false, 'msg'=>'Reverse transfer failed: '.($res['error'] ?? 'unknown error')];
    audit($admin->id, $admin->name, 'CLIENT_TRANSFER_UNDONE', 'client_transfer', $row->entity_id, "Via Action Journal #{$row->id}: $to -> $from \$$amount");
    return ['ok'=>true, 'msg'=>"Transfer reversed: \$".number_format($amount,2)." moved back from #$to to #$from", 'after_state'=>['reversed'=>true]];
}

function jaf_undo_ib_withdrawal_approve(object $row, object $admin): array {
    $wid = (int)$row->entity_id;
    $amount = (float)jaf_val($row->_after, ['amount'], 0);
    $w = dbRow("SELECT * FROM crm_ib_withdrawals WHERE id=? AND status='approved'", [$wid]);
    if (!$w) return ['ok'=>false, 'msg'=>"IB withdrawal #$wid is no longer in 'approved' status"];
    if ($amount <= 0) return ['ok'=>false, 'msg'=>'Original amount unknown — cannot undo safely'];

    dbAffect("UPDATE crm_ib_wallets SET wallet_balance = wallet_balance + ? WHERE ib_id=?", [$amount, $w->ib_id]);
    dbAffect("UPDATE crm_ib_withdrawals SET status='pending', processed_by=NULL, processed_at=NULL,
              admin_notes=CONCAT(COALESCE(admin_notes,''), '\n[UNDO] Approval reverted by ', ?) WHERE id=?",
        [$admin->name, $wid]);
    audit($admin->id, $admin->name, 'IB_WITHDRAWAL_APPROVAL_UNDONE', 'ib_withdrawal', $wid, "Via Action Journal #{$row->id}, \$$amount returned to IB wallet #{$w->ib_id}");

    return ['ok'=>true, 'msg'=>"IB withdrawal #$wid reverted to pending; \$".number_format($amount,2)." returned to IB wallet", 'after_state'=>['status'=>'pending']];
}

function jaf_undo_copytrading_register_master(object $row, object $admin): array {
    $id = (int)$row->entity_id;
    $m = dbRow("SELECT * FROM crm_master_accounts WHERE id=?", [$id]);
    if (!$m) return ['ok'=>false, 'msg'=>"Master account #$id not found"];
    dbAffect("DELETE FROM crm_master_accounts WHERE id=?", [$id]);
    audit($admin->id, $admin->name, 'COPYTRADING_REGISTER_MASTER_UNDONE', 'master_account', $id, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Master account #$id (MT5 #{$m->mt5_login}) removed", 'after_state'=>['deleted'=>true]];
}

function jaf_undo_client_copy_subscribe(object $row, object $admin): array {
    $subId = (int)$row->entity_id;
    $sub = dbRow("SELECT * FROM ct_user_subscriptions WHERE id=? AND status='pending'", [$subId]);
    if (!$sub) return ['ok'=>false, 'msg'=>"Subscription request #$subId is no longer pending — cannot undo"];
    dbAffect("DELETE FROM ct_user_subscriptions WHERE id=?", [$subId]);
    audit($admin->id, $admin->name, 'CLIENT_COPY_SUBSCRIBE_UNDONE', 'ct_subscription', $subId, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Copy trading subscription request #$subId removed", 'after_state'=>['deleted'=>true]];
}

function jaf_undo_client_copy_cancel(object $row, object $admin): array {
    $subId = (int)$row->entity_id;
    $oldStatus = jaf_val($row->_before, ['status'], null);
    if (!$oldStatus) return ['ok'=>false, 'msg'=>'Previous status was not captured — cannot undo'];
    $sub = dbRow("SELECT * FROM ct_user_subscriptions WHERE id=? AND status='cancelled'", [$subId]);
    if (!$sub) return ['ok'=>false, 'msg'=>"Subscription #$subId is not in 'cancelled' status"];
    dbAffect("UPDATE ct_user_subscriptions SET status=?, cancelled_at=NULL, updated_at=NOW() WHERE id=?", [$oldStatus, $subId]);
    audit($admin->id, $admin->name, 'CLIENT_COPY_CANCEL_UNDONE', 'ct_subscription', $subId, "Via Action Journal #{$row->id}, restored status: $oldStatus");
    return ['ok'=>true, 'msg'=>"Copy trading subscription #$subId restored to '$oldStatus'", 'after_state'=>['status'=>$oldStatus]];
}

function jaf_undo_client_become_provider(object $row, object $admin): array {
    $appId = (int)$row->entity_id;
    $app = dbRow("SELECT * FROM crm_master_applications WHERE id=? AND status='pending'", [$appId]);
    if (!$app) return ['ok'=>false, 'msg'=>"Application #$appId is no longer pending — cannot undo"];
    dbAffect("DELETE FROM crm_master_applications WHERE id=?", [$appId]);
    audit($admin->id, $admin->name, 'CLIENT_BECOME_PROVIDER_UNDONE', 'master_application', $appId, "Via Action Journal #{$row->id}");
    return ['ok'=>true, 'msg'=>"Strategy provider application #$appId removed", 'after_state'=>['deleted'=>true]];
}

// ── Registry: action_type => handler function name ─────────────────────────
function jaf_handlers(): array {
    return [
        'deposit.approve'          => 'jaf_undo_deposit_approve',
        'withdrawal.approve'       => 'jaf_undo_withdrawal_approve',
        'islamic.approve'          => 'jaf_undo_islamic_decision',
        'islamic.reject'           => 'jaf_undo_islamic_decision',
        'account.change_leverage'  => 'jaf_undo_change_leverage',
        'account.change_group'     => 'jaf_undo_change_group',
        'copytrading.subscribe'    => 'jaf_undo_copytrading_subscribe',
        'copytrading.pause'        => 'jaf_undo_copytrading_pause',
        'copytrading.resume'       => 'jaf_undo_copytrading_resume',
        'copytrading.delete'       => 'jaf_undo_copytrading_delete',
        'copytrading.engine_start' => 'jaf_undo_copytrading_engine_start',
        'copytrading.engine_stop'  => 'jaf_undo_copytrading_engine_stop',
        'copytrading.register_master' => 'jaf_undo_copytrading_register_master',
        'client.transfer'          => 'jaf_undo_client_transfer',
        'client.copy_subscribe'    => 'jaf_undo_client_copy_subscribe',
        'client.copy_cancel'       => 'jaf_undo_client_copy_cancel',
        'client.become_provider'   => 'jaf_undo_client_become_provider',
        'ib_withdrawal.approve'    => 'jaf_undo_ib_withdrawal_approve',
    ];
}

/**
 * Execute the undo for a journal entry. Returns ['ok'=>bool,'msg'=>string].
 */
function undo_action(int $journalId, object $admin): array {
    if (($admin->role ?? '') !== 'superadmin') {
        return ['ok'=>false, 'msg'=>'Only superadmins can undo actions.'];
    }
    if (isDemoMode()) {
        return ['ok'=>false, 'msg'=>'Undo is not available in demo mode.'];
    }

    $row = dbRow("SELECT * FROM crm_action_journal WHERE id=?", [$journalId]);
    if (!$row) return ['ok'=>false, 'msg'=>'Journal entry not found.'];
    if ($row->status !== 'active') return ['ok'=>false, 'msg'=>"This action is already '{$row->status}' and cannot be undone."];
    if (!$row->reverse_action) return ['ok'=>false, 'msg'=>'This action is not reversible.'];

    $handlers = jaf_handlers();
    $fn = $handlers[$row->reverse_action] ?? null;
    if (!$fn || !function_exists($fn)) return ['ok'=>false, 'msg'=>'No undo handler registered for this action.'];

    $row->_before = jaf_decode($row->before_state);
    $row->_after  = jaf_decode($row->after_state);
    $row->_params = jaf_decode($row->reverse_params);

    try {
        $result = $fn($row, $admin);
    } catch (\Throwable $e) {
        error_log('[ActionJournal] Undo handler '.$fn.' threw: '.$e->getMessage());
        $result = ['ok'=>false, 'msg'=>'Undo failed: '.$e->getMessage()];
    }

    if ($result['ok']) {
        $reversalId = record_action([
            'actor_type'  => 'admin',
            'actor_id'    => $admin->id,
            'actor_name'  => $admin->name,
            'action_type' => $row->action_type.'.undo',
            'entity_type' => $row->entity_type,
            'entity_id'   => $row->entity_id,
            'mt5_login'   => $row->mt5_login,
            'before_state'=> $row->_after,
            'after_state' => $result['after_state'] ?? null,
            'reversible'  => false,
        ]);
        dbAffect("UPDATE crm_action_journal SET status='reversed', reversed_by=?, reversed_by_name=?, reversed_at=NOW(), reversal_journal_id=? WHERE id=?",
            [$admin->id, $admin->name, $reversalId ?: null, $journalId]);
    } else {
        dbAffect("UPDATE crm_action_journal SET status='failed', reversed_by=?, reversed_by_name=?, reversed_at=NOW() WHERE id=? AND status='active'",
            [$admin->id, $admin->name, $journalId]);
        // Allow retry: a failed undo attempt shouldn't permanently lock the entry.
        dbAffect("UPDATE crm_action_journal SET status='active' WHERE id=?", [$journalId]);
    }

    return $result;
}
