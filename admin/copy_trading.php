<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

if (isDemoMode()) { header('Location: index.php'); exit; }

/**
 * Parse MT5 Manager API group-accounts response into a flat array of integer logins.
 * Handles all known response shapes:
 *   {"logins":[123,456]}  {"accounts":[{login:123},...]}  {"users":[...]}  {"data":[...]}
 *   [{Login:123,...},...]  (plain JSON array — _apiReq adds synthetic 'success' key)
 */
function parseMt5GroupLogins(array $res): array {
    $candidates = null;
    if (!empty($res['logins']) && is_array($res['logins'])) {
        $candidates = $res['logins'];
    } elseif (!empty($res['accounts']) && is_array($res['accounts'])) {
        $candidates = $res['accounts'];
    } elseif (!empty($res['users']) && is_array($res['users'])) {
        $candidates = $res['users'];
    } elseif (!empty($res['data']) && is_array($res['data'])) {
        $candidates = $res['data'];
    } else {
        // Plain JSON array — _apiReq injects 'success' as string key; collect only int-keyed entries
        $plain = array_filter($res, fn($k) => is_int($k), ARRAY_FILTER_USE_KEY);
        if (!empty($plain)) $candidates = array_values($plain);
    }
    if (!$candidates) return [];
    $logins = [];
    foreach ($candidates as $item) {
        if (is_int($item) || (is_string($item) && ctype_digit($item))) {
            $l = (int)$item;
        } elseif (is_array($item)) {
            $l = (int)($item['login'] ?? $item['Login'] ?? $item['id'] ?? $item['Id'] ?? 0);
        } else { continue; }
        if ($l > 0) $logins[] = $l;
    }
    return array_values(array_unique($logins));
}

// --- Handle AJAX actions ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    ini_set('display_errors', '0'); // Never output HTML errors into JSON responses
    csrf_check();
    $act = $_POST['action'] ?? '';

    if ($act === 'engine_start') {
        $r = apiPost('/api/copytrading/start', []);
        $ok = !isset($r['error']);
        if ($ok) {
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.engine_start','entity_type'=>'copytrading_engine','entity_id'=>'0',
                'after_state'=>['running'=>true],
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $r['message'] ?? $r['error'] ?? 'done']);
        exit;
    }
    if ($act === 'engine_stop') {
        $r = apiPost('/api/copytrading/stop', []);
        $ok = !isset($r['error']);
        if ($ok) {
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.engine_stop','entity_type'=>'copytrading_engine','entity_id'=>'0',
                'after_state'=>['running'=>false],
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $r['message'] ?? $r['error'] ?? 'done']);
        exit;
    }
    if ($act === 'pause_sub') {
        $id = (int)($_POST['id'] ?? 0);
        $r = apiPost("/api/copytrading/subscriptions/$id/pause", []);
        $ok = !isset($r['error']);
        if ($ok) {
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.pause','entity_type'=>'copytrading_subscription','entity_id'=>$id,
                'after_state'=>['isActive'=>false],
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $r['message'] ?? $r['error'] ?? 'paused']);
        exit;
    }
    if ($act === 'resume_sub') {
        $id = (int)($_POST['id'] ?? 0);
        $r = apiPost("/api/copytrading/subscriptions/$id/resume", []);
        $ok = !isset($r['error']);
        if ($ok) {
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.resume','entity_type'=>'copytrading_subscription','entity_id'=>$id,
                'after_state'=>['isActive'=>true],
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $r['message'] ?? $r['error'] ?? 'resumed']);
        exit;
    }
    if ($act === 'delete_sub') {
        $id = (int)($_POST['id'] ?? 0);
        // Capture subscription details before deleting so the deletion can be undone (best-effort recreate)
        $beforeState = null;
        try {
            $all = apiGet('/api/copytrading/subscriptions');
            foreach (($all['subscriptions'] ?? []) as $sub) {
                if ((int)($sub['id'] ?? 0) === $id) { $beforeState = $sub; break; }
            }
        } catch(\Throwable $e) { /* best-effort */ }
        // DELETE method — use apiReq custom call
        $ch = curl_init(API_URL . "/api/copytrading/subscriptions/$id");
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Api-Key: ' . API_KEY, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($ch); curl_close($ch);
        $r = json_decode($body, true) ?? [];
        $ok = !isset($r['error']);
        if ($ok) {
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.delete','entity_type'=>'copytrading_subscription','entity_id'=>$id,
                'mt5_login'=>$beforeState['followerLogin'] ?? null,
                'before_state'=>$beforeState,
                'after_state'=>['deleted'=>true],
                'reversible'=>$beforeState !== null,
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $r['message'] ?? $r['error'] ?? 'deleted']);
        exit;
    }
    if ($act === 'subscribe') {
        $minLotsRaw = (float)($_POST['minLots'] ?? 0);
        $maxLotsRaw = (float)($_POST['maxLots'] ?? 0);
        $fixedLotsRaw = (float)($_POST['fixedLots'] ?? 0);
        $payload = [
            'masterLogin'      => (int)($_POST['masterLogin'] ?? 0),
            'followerLogin'    => (int)($_POST['followerLogin'] ?? 0),
            'lotMultiplier'    => (float)($_POST['lotMultiplier'] ?? 1.0),
            'reverse'          => isset($_POST['reverse']) && $_POST['reverse'] === '1',
            'copySLTP'         => !isset($_POST['copySLTP']) || $_POST['copySLTP'] === '1',
            'copyMode'         => in_array($_POST['copyMode']??'',['ratio','fixed','equity']) ? $_POST['copyMode'] : 'ratio',
            'adminFeePercent'  => (float)($_POST['adminFeePercent'] ?? 0),
            'instantFeePercent'=> (float)($_POST['instantFeePercent'] ?? 0),
        ];
        // Only include optional fields when they carry a real value (API rejects 0 / empty strings)
        $fn = trim($_POST['followerName'] ?? '');
        if ($fn !== '') $payload['followerName'] = $fn;
        if ($fixedLotsRaw > 0)  $payload['fixedLots']    = $fixedLotsRaw;
        if ($minLotsRaw  > 0)   $payload['minLots']      = min(100, max(0.01, $minLotsRaw));
        if ($maxLotsRaw  > 0)   $payload['maxLots']      = $maxLotsRaw;
        $sym = trim($_POST['symbolFilter'] ?? '');
        if ($sym !== '') $payload['symbolFilter'] = $sym;
        if (!$payload['masterLogin'] || !$payload['followerLogin']) {
            echo json_encode(['ok' => false, 'msg' => 'Master and Follower logins required']);
            exit;
        }
        $r = apiPost('/api/copytrading/subscribe', $payload);
        $ok = isset($r['subscription']) || ($r['success'] ?? false);
        // Extract human-readable error from API validation response
        $errMsg = $r['message'] ?? $r['error'] ?? null;
        if (!$ok && !$errMsg && isset($r['errors']) && is_array($r['errors'])) {
            $parts = [];
            foreach ($r['errors'] as $field => $msgs) {
                $parts[] = is_array($msgs) ? implode(', ', $msgs) : (string)$msgs;
            }
            $errMsg = implode('; ', $parts);
        }
        if (!$ok && !$errMsg && isset($r['title'])) $errMsg = $r['title'];
        $errMsg = $errMsg ?: ($ok ? 'Subscribed successfully' : 'Subscription failed — check Manager API logs');
        if ($ok) {
            $sub = $r['subscription'] ?? [];
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'copytrading.subscribe','entity_type'=>'copytrading_subscription','entity_id'=>$sub['id'] ?? '',
                'mt5_login'=>$payload['followerLogin'],
                'after_state'=>$sub,
                'reversible'=>isset($sub['id']),
            ]);
        }
        echo json_encode(['ok' => $ok, 'msg' => $errMsg, 'sub' => $r['subscription'] ?? null]);
        exit;
    }
    if ($act === 'register_master') {
        $clientId   = (int)($_POST['client_id'] ?? 0);
        $mt5Direct  = (int)($_POST['mt5_login_direct'] ?? 0);
        $masterName = trim(strip_tags($_POST['master_name'] ?? ''));
        $feePct     = max(0, min(100, (float)($_POST['performance_fee_pct'] ?? 20)));
        $mgmtFee    = max(0, (float)($_POST['management_fee_monthly'] ?? 0));
        $bio        = trim(strip_tags($_POST['bio'] ?? ''));
        // Try to resolve CRM client by direct MT5 login (check both primary + secondary)
        if (!$clientId && $mt5Direct) {
            $byMt5 = dbRow("SELECT id FROM crm_clients WHERE mt5_login=?", [$mt5Direct]);
            if (!$byMt5) { $byMt5 = dbRow("SELECT client_id AS id FROM crm_client_accounts WHERE mt5_login=?", [$mt5Direct]); }
            if ($byMt5) $clientId = (int)$byMt5->id;
        }
        // Determine final MT5 login — can be a CRM client OR any external MT5 account
        $mt5Login = 0;
        if ($clientId) {
            // If mt5Direct was given and belongs to this client, use it; otherwise use primary
            if ($mt5Direct && dbVal("SELECT 1 FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$clientId, $mt5Direct])) {
                $mt5Login = $mt5Direct;
            } else {
                $mt5Login = (int)dbVal("SELECT mt5_login FROM crm_clients WHERE id=? AND mt5_login>0", [$clientId]);
            }
            $c = dbRow("SELECT id,first_name,last_name FROM crm_clients WHERE id=?",[$clientId]);
            if (!$c || !$mt5Login) { echo json_encode(['ok'=>false,'msg'=>'Client not found or has no MT5 account']); exit; }
            if (!$masterName) $masterName = trim($c->first_name.' '.$c->last_name);
        } elseif ($mt5Direct) {
            $mt5Login = $mt5Direct;
            if (!$masterName) $masterName = 'MT5 #'.$mt5Login;
        } else {
            echo json_encode(['ok'=>false,'msg'=>'Select a client or enter a direct MT5 login number']); exit;
        }
        if (dbVal("SELECT id FROM crm_master_accounts WHERE mt5_login=?",[$mt5Login])) {
            echo json_encode(['ok'=>false,'msg'=>'MT5 #'.$mt5Login.' is already registered as a master']); exit;
        }
        try {
            $id = dbExec("INSERT INTO crm_master_accounts (client_id,mt5_login,display_name,performance_fee_pct,management_fee_monthly,bio) VALUES (?,?,?,?,?,?)",
                [$clientId,$mt5Login,$masterName,$feePct,$mgmtFee,$bio]);
        } catch (\Throwable $e) {
            $hint = str_contains($e->getMessage(),"doesn't exist") ? ' — Please run migrate.php to create the required table.' : '';
            echo json_encode(['ok'=>false,'msg'=>'Database error: '.$e->getMessage().$hint]); exit;
        }
        audit($admin->id,$admin->name,'register_master','client',$clientId,"Registered MT5 #{$mt5Login} as copy master (fee:{$feePct}%, name:{$masterName})");
        if ($clientId) notify('client',$clientId,'Copy Trading Master Account',
            'You have been registered as a copy trading master. Followers can now copy your trades.','copy_status.php');
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'copytrading.register_master','entity_type'=>'master_account','entity_id'=>$id,
            'mt5_login'=>$mt5Login,
            'after_state'=>['client_id'=>$clientId,'mt5_login'=>$mt5Login,'display_name'=>$masterName,'performance_fee_pct'=>$feePct,'management_fee_monthly'=>$mgmtFee,'bio'=>$bio],
            'reversible'=>true,
        ]);
        echo json_encode(['ok'=>true,'msg'=>'Master registered successfully','id'=>$id]);
        exit;
    }
    if ($act === 'update_master') {
        $id         = (int)($_POST['id'] ?? 0);
        $masterName = trim(strip_tags($_POST['master_name'] ?? ''));
        $feePct     = max(0, min(100, (float)($_POST['performance_fee_pct'] ?? 20)));
        $mgmtFee    = max(0, (float)($_POST['management_fee_monthly'] ?? 0));
        $status     = in_array($_POST['status']??'',['active','paused','suspended']) ? $_POST['status'] : 'active';
        $bio        = trim(strip_tags($_POST['bio'] ?? ''));
        dbAffect("UPDATE crm_master_accounts SET display_name=?,performance_fee_pct=?,management_fee_monthly=?,status=?,bio=? WHERE id=?",
            [$masterName,$feePct,$mgmtFee,$status,$bio,$id]);
        audit($admin->id,$admin->name,'update_master','master',$id,"Updated fee:{$feePct}% status:{$status}");
        echo json_encode(['ok'=>true,'msg'=>'Master settings updated']);
        exit;
    }
    if ($act === 'remove_master') {
        $id = (int)($_POST['id'] ?? 0);
        $m  = dbRow("SELECT * FROM crm_master_accounts WHERE id=?",[$id]);
        if (!$m) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        dbAffect("DELETE FROM crm_master_accounts WHERE id=?",[$id]);
        audit($admin->id,$admin->name,'remove_master','client',(int)$m->client_id,"Removed MT5 #{$m->mt5_login} as copy master");
        echo json_encode(['ok'=>true,'msg'=>'Master removed']);
        exit;
    }
    if ($act === 'approve_payout') {
        $wdId  = (int)($_POST['payout_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');
        $wd    = dbRow(
            "SELECT mw.*, ma.mt5_login as master_mt5, ma.id as ma_id, ma.client_id
             FROM crm_master_withdrawals mw
             JOIN crm_master_accounts ma ON ma.id=mw.master_id
             WHERE mw.id=?",[$wdId]);
        if (!$wd || $wd->status !== 'pending') {
            echo json_encode(['ok'=>false,'msg'=>'Payout not found or already processed']); exit;
        }
        // Credit master's MT5 account via balance deposit
        $res = apiPost('/api/balance/deposit',[
            'login'   => (int)$wd->master_mt5,
            'amount'  => (float)$wd->amount,
            'comment' => 'Master performance fee payout #'.$wdId,
        ]);
        if (!($res['success']??false) && !isset($res['dealId'])) {
            echo json_encode(['ok'=>false,'msg'=>'MT5 deposit failed: '.($res['message']??$res['error']??'API error')]); exit;
        }
        dbAffect("UPDATE crm_master_withdrawals SET status='approved',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?",
            [$admin->id,$notes,$wdId]);
        dbAffect("UPDATE crm_master_earnings SET status='paid' WHERE master_id=? AND status='pending'",[(int)$wd->ma_id]);
        dbAffect("UPDATE crm_master_accounts SET withdrawn=withdrawn+? WHERE id=?",[(float)$wd->amount,(int)$wd->ma_id]);
        notify('client',(int)$wd->client_id,'Payout Approved',
            'Your performance fee payout of $'.number_format((float)$wd->amount,2).' has been approved and credited to your MT5 account.',
            'copy_status.php');
        audit($admin->id,$admin->name,'approve_master_payout','master',(int)$wd->ma_id,
            "Approved payout #{$wdId} \${$wd->amount} to MT5 #{$wd->master_mt5}");
        echo json_encode(['ok'=>true,'msg'=>'Payout approved and $'.number_format((float)$wd->amount,2).' credited to MT5 #'.$wd->master_mt5]);
        exit;
    }
    if ($act === 'reject_payout') {
        $wdId  = (int)($_POST['payout_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');
        $wd    = dbRow(
            "SELECT mw.*, ma.client_id FROM crm_master_withdrawals mw
             JOIN crm_master_accounts ma ON ma.id=mw.master_id WHERE mw.id=?",[$wdId]);
        if (!$wd || $wd->status !== 'pending') {
            echo json_encode(['ok'=>false,'msg'=>'Not found or already processed']); exit;
        }
        dbAffect("UPDATE crm_master_withdrawals SET status='rejected',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?",
            [$admin->id,$notes,$wdId]);
        notify('client',(int)$wd->client_id,'Payout Request Rejected',
            'Your performance fee payout request has been rejected.'.($notes?" Reason: $notes":''),'copy_status.php');
        audit($admin->id,$admin->name,'reject_master_payout','master',(int)$wd->master_id,"Rejected payout #{$wdId}");
        echo json_encode(['ok'=>true,'msg'=>'Payout rejected']);
        exit;
    }
    if ($act === 'get_master_subs') {
        $masterLogin = (int)($_POST['master_login'] ?? 0);
        if (!$masterLogin) { echo json_encode(['ok'=>false,'msg'=>'No master login provided']); exit; }
        $sr = apiGet('/api/copytrading/subscriptions');
        $allSubs = $sr['subscriptions'] ?? [];
        $filtered = array_values(array_filter($allSubs, fn($s) => (int)($s['masterLogin']??$s['master_login']??0) === $masterLogin));
        echo json_encode(['ok'=>true, 'subscriptions'=>$filtered]);
        exit;
    }
    if ($act === 'get_slave_deals') {
        $followerLogin = (int)($_POST['follower_login'] ?? 0);
        $dateFrom = preg_replace('/[^0-9\-]/','',$_POST['date_from'] ?? date('Y-m-01'));
        $dateTo   = preg_replace('/[^0-9\-]/','',$_POST['date_to']   ?? date('Y-m-d'));
        if (!$followerLogin) { echo json_encode(['ok'=>false,'msg'=>'No follower login provided']); exit; }
        $deals = apiGet("/api/deal/$followerLogin/range?from=$dateFrom&to=$dateTo");
        echo json_encode(['ok'=>true, 'deals'=>$deals['deals']??[], 'login'=>$followerLogin]);
        exit;
    }
    if ($act === 'get_master_slaves_paged') {
        $masterLogin = (int)($_POST['master_login'] ?? 0);
        $page        = max(1, (int)($_POST['page'] ?? 1));
        $perPage     = min(50, max(5, (int)($_POST['per_page'] ?? 10)));
        $inclPos     = !empty($_POST['include_positions']);
        if (!$masterLogin) { echo json_encode(['ok'=>false,'msg'=>'No master login provided']); exit; }
        // Build CRM lookup locally (page-level $loginToClient not yet populated in AJAX context)
        $_crmRows = dbRows("SELECT id, first_name, last_name, email, mt5_login FROM crm_clients WHERE mt5_login > 0");
        $_crmMap  = [];
        foreach ($_crmRows as $_c) $_crmMap[(int)$_c->mt5_login] = $_c;
        // Include secondary accounts
        foreach (dbRows("SELECT ca.mt5_login, c.id, c.first_name, c.last_name, c.email FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id") as $_sa)
            if (!isset($_crmMap[(int)$_sa->mt5_login])) $_crmMap[(int)$_sa->mt5_login] = $_sa;
        // Fetch all subscriptions for this master from the API
        $sr      = apiGet('/api/copytrading/subscriptions');
        $allSubs = $sr['subscriptions'] ?? [];
        $subs    = array_values(array_filter($allSubs, fn($s) => (int)($s['masterLogin'] ?? $s['master_login'] ?? 0) === $masterLogin));
        $total      = count($subs);
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page       = min($page, $totalPages);
        $pageSubs   = array_slice($subs, ($page - 1) * $perPage, $perPage);
        // Fetch master's currently open positions
        $mPosR     = apiGet("/api/position/{$masterLogin}");
        $masterPos = $mPosR['positions'] ?? [];
        // Enrich each slave entry with CRM client info, financial stats, and optionally open positions + equity
        $slaveData = [];
        foreach ($pageSubs as $sub) {
            $fLogin  = (int)($sub['followerLogin'] ?? $sub['follower_login'] ?? 0);
            $crmCli  = $_crmMap[$fLogin] ?? null;
            $row     = $sub;
            $row['_crmName']  = $crmCli ? trim($crmCli->first_name . ' ' . $crmCli->last_name) : '';
            $row['_crmEmail'] = $crmCli ? ($crmCli->email ?? '') : '';
            $row['_crmId']    = $crmCli ? (int)$crmCli->id : 0;
            // CRM registration date & cumulative financial stats per slave
            $crmClientId = $crmCli ? (int)$crmCli->id : 0;
            if ($crmClientId) {
                $row['_regDate']        = dbVal("SELECT DATE(created_at) FROM crm_clients WHERE id=?", [$crmClientId]);
                $row['_totalDeposit']   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=? AND status='approved'", [$crmClientId]);
                $row['_totalWithdrawal']= (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE client_id=? AND status='approved'", [$crmClientId]);
            } else {
                $row['_regDate'] = null; $row['_totalDeposit'] = null; $row['_totalWithdrawal'] = null;
            }
            if ($inclPos && $fLogin) {
                $sPosR = apiGet("/api/position/{$fLogin}");
                $sPos  = $sPosR['positions'] ?? [];
                $masterSymbols = array_unique(array_filter(array_map(fn($p) => $p['symbol'] ?? '', $masterPos)));
                $slaveSymbols  = array_unique(array_filter(array_map(fn($p) => $p['symbol'] ?? '', $sPos)));
                $missing       = array_values(array_diff($masterSymbols, $slaveSymbols));
                $row['_positions']    = $sPos;
                $row['_posCount']     = count($sPos);
                $row['_missingCount'] = count($missing);
                $row['_missingSyms']  = $missing;
                // Live account equity & balance from MT5
                $acctR = apiGet("/api/account/{$fLogin}");
                $row['_equity']  = isset($acctR['equity'])  ? (float)$acctR['equity']  : (isset($acctR['Equity'])  ? (float)$acctR['Equity']  : null);
                $row['_balance'] = isset($acctR['balance']) ? (float)$acctR['balance'] : (isset($acctR['Balance']) ? (float)$acctR['Balance'] : null);
            } else {
                $row['_positions']    = null;
                $row['_posCount']     = null;
                $row['_missingCount'] = null;
                $row['_missingSyms']  = [];
                $row['_equity']  = null;
                $row['_balance'] = null;
            }
            $slaveData[] = $row;
        }
        echo json_encode([
            'ok'              => true,
            'subs'            => $slaveData,
            'masterPositions' => $masterPos,
            'total'           => $total,
            'page'            => $page,
            'totalPages'      => $totalPages,
            'perPage'         => $perPage,
        ]);
        exit;
    }
    if ($act === 'debug_group_api') {
        $mt5Group = trim($_POST['mt5_group'] ?? '');
        if (!$mt5Group) { echo json_encode(['ok'=>false,'msg'=>'Group required']); exit; }
        $probes = [];
        // Try every plausible endpoint for "get accounts in group"
        $endpoints = [
            '/api/User/group/' . rawurlencode($mt5Group),
            '/api/User?group=' . rawurlencode($mt5Group),
            '/api/Users?group=' . rawurlencode($mt5Group),
            '/api/account/group/' . rawurlencode($mt5Group),
            '/api/Account?group=' . rawurlencode($mt5Group),
        ];
        foreach ($endpoints as $ep) {
            $ch = curl_init(API_URL . $ep);
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>6,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-Api-Key: '.API_KEY]]);
            $raw = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);
            $decoded = json_decode($raw, true);
            $logins = $decoded ? parseMt5GroupLogins($decoded + ['success'=>($httpCode>=200&&$httpCode<300)]) : [];
            $probes[] = [
                'url'       => API_URL . $ep,
                'http_code' => $httpCode,
                'curl_err'  => $curlErr ?: null,
                'raw_preview' => mb_substr((string)$raw, 0, 300),
                'parsed_logins_count' => count($logins),
                'parsed_logins_sample'=> array_slice($logins, 0, 5),
                'resp_keys' => $decoded && is_array($decoded) ? array_keys($decoded) : null,
            ];
        }
        // CRM fallback stats
        $crmAll    = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE mt5_group=?" , [$mt5Group]);
        $crmWithMt5= (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE mt5_group=? AND mt5_login>0", [$mt5Group]);
        echo json_encode(['ok'=>true, 'group'=>$mt5Group, 'probes'=>$probes,
            'crm_clients_in_group'=>$crmAll, 'crm_with_mt5_login'=>$crmWithMt5]);
        exit;
    }
    if ($act === 'preview_group_accounts') {
        $mt5Group    = trim($_POST['mt5_group'] ?? '');
        $masterLogin = (int)($_POST['masterLogin'] ?? 0);
        $type        = ($_POST['type'] ?? 'subscribe') === 'remove' ? 'remove' : 'subscribe';
        if (!$mt5Group) { echo json_encode(['ok'=>false,'msg'=>'MT5 group required']); exit; }

        // ── Build a CRM lookup map (login → client) ──────────────────────────
        $crmRows   = dbRows("SELECT id, first_name, last_name, email, mt5_login FROM crm_clients WHERE mt5_login>0");
        $crmByLogin = [];
        foreach ($crmRows as $cl) $crmByLogin[(int)$cl->mt5_login] = $cl;

        // ── Get ALL MT5 accounts in this group from the Manager API ───────────
        $mt5AccountsRes = apiGet('/api/group/' . rawurlencode($mt5Group) . '/accounts?limit=0');
        $mt5Logins = parseMt5GroupLogins($mt5AccountsRes);
        // Fallback: if the API call didn't return any logins, seed from CRM (primary + secondary)
        if (empty($mt5Logins)) {
            $crmGroup = dbRows("SELECT mt5_login FROM crm_clients WHERE mt5_group=? AND mt5_login>0", [$mt5Group]);
            $mt5Logins = array_map(fn($r) => (int)$r->mt5_login, $crmGroup);
            // Also add secondary accounts in this group
            $secGroup = dbRows("SELECT mt5_login FROM crm_client_accounts WHERE mt5_group=?", [$mt5Group]);
            foreach ($secGroup as $_sg) $mt5Logins[] = (int)$_sg->mt5_login;
        }
        $mt5Logins = array_unique($mt5Logins);

        $accounts = [];
        if ($type === 'remove' && $masterLogin) {
            // For remove: show only accounts that are currently subscribed to this master
            $sr      = apiGet('/api/copytrading/subscriptions');
            $allSubs = $sr['subscriptions'] ?? [];
            $subMap  = [];
            foreach ($allSubs as $s) {
                if ((int)($s['masterLogin'] ?? 0) === $masterLogin) {
                    $subMap[(int)($s['followerLogin'] ?? 0)] = $s['id'];
                }
            }
            foreach ($mt5Logins as $login) {
                if ($login === $masterLogin) continue;
                if (!isset($subMap[$login])) continue;
                $cli = $crmByLogin[$login] ?? null;
                $accounts[] = [
                    'id'      => $cli ? (int)$cli->id : 0,
                    'login'   => $login,
                    'name'    => $cli ? trim($cli->first_name.' '.$cli->last_name) : '',
                    'email'   => $cli ? ($cli->email ?? '') : '',
                    'isCrm'   => (bool)$cli,
                    'subId'   => $subMap[$login],
                ];
            }
            // Also include subscribed accounts not in the MT5 group list (subscribed manually)
            foreach ($allSubs as $s) {
                if ((int)($s['masterLogin'] ?? 0) !== $masterLogin) continue;
                $fLogin = (int)($s['followerLogin'] ?? 0);
                if (!$fLogin || $fLogin === $masterLogin) continue;
                if (in_array($fLogin, $mt5Logins)) continue; // already handled above
                // Only include if this follower belongs to the group via CRM
                $cli = $crmByLogin[$fLogin] ?? null;
                if (!$cli) continue;
                if (($cli->mt5_group ?? '') !== $mt5Group) continue;
                $accounts[] = [
                    'id'    => (int)$cli->id, 'login' => $fLogin,
                    'name'  => trim($cli->first_name.' '.$cli->last_name),
                    'email' => $cli->email ?? '', 'isCrm' => true,
                    'subId' => $s['id'],
                ];
            }
            usort($accounts, fn($a,$b) => ($a['name'] ?: 'MT5 #'.$a['login']) <=> ($b['name'] ?: 'MT5 #'.$b['login']));
        } else {
            foreach ($mt5Logins as $login) {
                if ($login === $masterLogin) continue;
                $cli = $crmByLogin[$login] ?? null;
                $accounts[] = [
                    'id'    => $cli ? (int)$cli->id : 0,
                    'login' => $login,
                    'name'  => $cli ? trim($cli->first_name.' '.$cli->last_name) : '',
                    'email' => $cli ? ($cli->email ?? '') : '',
                    'isCrm' => (bool)$cli,
                ];
            }
            usort($accounts, fn($a,$b) => ($a['name'] ?: 'MT5 #'.$a['login']) <=> ($b['name'] ?: 'MT5 #'.$b['login']));
        }
        echo json_encode(['ok'=>true, 'accounts'=>$accounts, 'group'=>$mt5Group, 'type'=>$type,
            '_debug'=>[
                'api_url_tried'  => API_URL . '/api/group/' . rawurlencode($mt5Group) . '/accounts?limit=0',
                'api_resp_keys'  => array_keys($mt5AccountsRes),
                'api_logins_cnt' => count(parseMt5GroupLogins($mt5AccountsRes)),
                'crm_clients_in_group'   => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE mt5_group=?",[$mt5Group]),
                'crm_with_mt5login'      => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE mt5_group=? AND mt5_login>0",[$mt5Group]),
                'total_logins_used'      => count(array_unique($mt5Logins)),
                'accounts_built'         => count($accounts),
            ],
        ]);
        exit;
    }
    if ($act === 'bulk_subscribe_group') {
        $masterLogin = (int)($_POST['masterLogin'] ?? 0);
        $mt5Group    = trim($_POST['mt5_group'] ?? '');
        $lotMult     = (float)($_POST['lotMultiplier'] ?? 1.0);
        $copyMode    = in_array($_POST['copyMode']??'',['ratio','fixed','equity']) ? $_POST['copyMode'] : 'ratio';
        if (!$masterLogin || !$mt5Group) { echo json_encode(['ok'=>false,'msg'=>'Master login and MT5 group required']); exit; }
        // Logins admin confirmed in the preview modal
        $selectedRaw    = $_POST['selected_logins'] ?? [];
        $selectedLogins = array_map('intval', is_array($selectedRaw) ? $selectedRaw : []);
        // CRM lookup for display names (primary + secondary accounts)
        $crmRows    = dbRows("SELECT mt5_login, first_name, last_name FROM crm_clients WHERE mt5_login>0");
        $crmByLogin = [];
        foreach ($crmRows as $cl) $crmByLogin[(int)$cl->mt5_login] = $cl;
        foreach (dbRows("SELECT ca.mt5_login, c.first_name, c.last_name FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id") as $_sa)
            if (!isset($crmByLogin[(int)$_sa->mt5_login])) $crmByLogin[(int)$_sa->mt5_login] = $_sa;
        // When admin confirmed specific logins use them directly — no extra API call needed.
        // If no selection was passed, fetch the full group from MT5 API (fallback to CRM).
        if (!empty($selectedLogins)) {
            $mt5Logins = $selectedLogins;
        } else {
            $mt5AccountsRes = apiGet('/api/User/group/' . rawurlencode($mt5Group));
            $mt5Logins = parseMt5GroupLogins($mt5AccountsRes);
            if (empty($mt5Logins)) {
                $crmGroup  = dbRows("SELECT mt5_login FROM crm_clients WHERE mt5_group=? AND mt5_login>0", [$mt5Group]);
                $mt5Logins = array_map(fn($r) => (int)$r->mt5_login, $crmGroup);
            }
        }
        $success = 0; $failed = 0; $skipped = 0;
        foreach (array_unique($mt5Logins) as $login) {
            if ($login === $masterLogin) { $skipped++; continue; }
            $cli  = $crmByLogin[$login] ?? null;
            $name = $cli ? trim($cli->first_name.' '.$cli->last_name) : '';
            $r = apiPost('/api/copytrading/subscribe', [
                'masterLogin'   => $masterLogin,
                'followerLogin' => $login,
                'followerName'  => $name ?: 'MT5 #'.$login,
                'lotMultiplier' => $lotMult,
                'copyMode'      => $copyMode,
                'copySLTP'      => true,
            ]);
            if (isset($r['subscription']) || ($r['success'] ?? false)) $success++; else $failed++;
        }
        audit($admin->id,$admin->name,'bulk_subscribe_group','master',$masterLogin,"Group $mt5Group: $success subscribed, $failed failed, $skipped skipped");
        echo json_encode(['ok'=>true,'msg'=>"Subscribed $success account(s) from group \"$mt5Group\"".($failed?" ($failed failed)":'').($skipped?" ($skipped skipped)":'') ]);
        exit;
    }
    if ($act === 'bulk_remove_group') {
        $masterLogin = (int)($_POST['masterLogin'] ?? 0);
        $mt5Group    = trim($_POST['mt5_group'] ?? '');
        if (!$masterLogin || !$mt5Group) { echo json_encode(['ok'=>false,'msg'=>'Master login and MT5 group required']); exit; }
        $selectedRaw    = $_POST['selected_logins'] ?? [];
        $selectedLogins = array_map('intval', is_array($selectedRaw) ? $selectedRaw : []);
        // Build group login list from MT5 API first, fall back to CRM
        $mt5AccountsRes = apiGet('/api/group/' . rawurlencode($mt5Group) . '/accounts?limit=0');
        $groupLogins = parseMt5GroupLogins($mt5AccountsRes);
        // Fallback: CRM clients in this group
        if (empty($groupLogins)) {
            $crmGroup    = dbRows("SELECT mt5_login FROM crm_clients WHERE mt5_group=? AND mt5_login>0", [$mt5Group]);
            $groupLogins = array_map(fn($r)=>(int)$r->mt5_login, $crmGroup);
        }
        $groupLogins = array_unique($groupLogins);
        $sr      = apiGet('/api/copytrading/subscriptions');
        $allSubs = $sr['subscriptions'] ?? [];
        $removed = 0; $failed = 0;
        foreach ($allSubs as $sub) {
            if ((int)$sub['masterLogin'] !== $masterLogin) continue;
            $fLogin = (int)$sub['followerLogin'];
            if (!in_array($fLogin, $groupLogins)) continue;
            if (!empty($selectedLogins) && !in_array($fLogin, $selectedLogins)) continue;
            $ch = curl_init(API_URL.'/api/copytrading/subscriptions/'.$sub['id']);
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Api-Key: '.API_KEY,'Content-Type: application/json'],CURLOPT_TIMEOUT=>10]);
            $body = curl_exec($ch); curl_close($ch);
            $r = json_decode($body, true) ?? [];
            if (!isset($r['error'])) $removed++; else $failed++;
        }
        audit($admin->id,$admin->name,'bulk_remove_group','master',$masterLogin,"Group $mt5Group: removed $removed, failed $failed");
        echo json_encode(['ok'=>true,'msg'=>"Removed $removed subscription(s) from group \"$mt5Group\"".($failed?" ($failed failed)":'') ]);
        exit;
    }
    if ($act === 'calc_slave_profits') {
        $masterLogin = (int)($_POST['masterLogin'] ?? 0);
        $dateFrom    = $_POST['date_from'] ?? '';
        $dateTo      = $_POST['date_to']   ?? date('Y-m-d');
        if (!$masterLogin || !$dateFrom) { echo json_encode(['ok'=>false,'msg'=>'Master login and start date required']); exit; }
        $sr = apiGet('/api/copytrading/subscriptions');
        $allSubs = $sr['subscriptions'] ?? [];
        $results = [];
        foreach ($allSubs as $sub) {
            if ((int)$sub['masterLogin'] !== $masterLogin) continue;
            $fLogin = (int)$sub['followerLogin'];
            $deals  = apiGet("/api/deal/$fLogin/range?from=$dateFrom&to=$dateTo");
            $profit = 0.0;
            foreach ($deals['deals'] ?? [] as $d) $profit += (float)($d['profit'] ?? 0);
            $cClient = dbRow("SELECT first_name, last_name, email FROM crm_clients WHERE mt5_login=?", [$fLogin]);
            $results[] = ['followerLogin'=>$fLogin,'name'=>$cClient?$cClient->first_name.' '.$cClient->last_name:'','email'=>$cClient?$cClient->email:'','profit'=>round($profit,2)];
        }
        echo json_encode(['ok'=>true,'results'=>$results]);
        exit;
    }
    if ($act === 'apply_slave_deductions') {
        $masterLogin = (int)($_POST['masterLogin'] ?? 0);
        $dateFrom    = $_POST['date_from'] ?? '';
        $notes       = trim(strip_tags($_POST['notes'] ?? ''));
        $logins      = $_POST['logins']  ?? [];
        $amounts     = $_POST['amounts'] ?? [];
        if (!$masterLogin || empty($logins)) { echo json_encode(['ok'=>false,'msg'=>'No accounts provided']); exit; }
        $masterId  = (int)(dbVal("SELECT id FROM crm_master_accounts WHERE mt5_login=?",[$masterLogin]) ?? 0);
        $success   = 0; $failed = 0; $totalAmt = 0.0;
        $batchTime = date('Y-m-d H:i:s');
        foreach ($logins as $i => $loginRaw) {
            $fLogin = (int)$loginRaw;
            $amount = round((float)($amounts[$i] ?? 0), 2);
            if ($fLogin <= 0 || $amount <= 0) continue;
            $comment = "Profit deduction by admin ({$admin->name}) — period from $dateFrom";
            $res = apiPost('/api/balance/withdraw',['login'=>$fLogin,'amount'=>$amount,'comment'=>$comment]);
            $ok  = ($res['success']??false) || isset($res['dealId']);
            dbExec("INSERT INTO crm_slave_deductions (master_id,master_login,follower_mt5_login,amount,date_from,notes,deal_id,status,applied_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)",
                [$masterId,$masterLogin,$fLogin,$amount,$dateFrom?:'0000-00-00',$notes,(int)($res['dealId']??0),$ok?'applied':'failed',$admin->id,$batchTime]);
            if ($ok) { $success++; $totalAmt += $amount; } else $failed++;
        }
        audit($admin->id,$admin->name,'slave_profit_deduction','master',$masterId,"Deducted $".round($totalAmt,2)." from $success slaves for master #$masterLogin (from $dateFrom)");
        echo json_encode(['ok'=>true,'msg'=>"Deducted $".number_format($totalAmt,2)." from $success account(s)".($failed?" ($failed failed)":'') ]);
        exit;
    }
    if ($act === 'revert_deduction') {
        $deductionId = (int)($_POST['deduction_id'] ?? 0);
        $d = dbRow("SELECT * FROM crm_slave_deductions WHERE id=?", [$deductionId]);
        if (!$d || $d->status !== 'applied') { echo json_encode(['ok'=>false,'msg'=>'Deduction not found or already reverted']); exit; }
        $comment = "Reverting profit deduction #{$deductionId} by admin ({$admin->name})";
        $res = apiPost('/api/balance/deposit',['login'=>(int)$d->follower_mt5_login,'amount'=>(float)$d->amount,'comment'=>$comment]);
        $ok  = ($res['success']??false) || isset($res['dealId']);
        if ($ok) {
            dbAffect("UPDATE crm_slave_deductions SET status='reverted',reverted_by=?,reverted_at=NOW() WHERE id=?",[$admin->id,$deductionId]);
            audit($admin->id,$admin->name,'slave_deduction_reverted','deduction',$deductionId,"Reverted \${$d->amount} deduction from MT5 #{$d->follower_mt5_login}");
            echo json_encode(['ok'=>true,'msg'=>"Reverted \${$d->amount} to MT5 #{$d->follower_mt5_login}"]);
        } else {
            echo json_encode(['ok'=>false,'msg'=>'MT5 deposit failed: '.($res['message']??$res['error']??'API error')]);
        }
        exit;
    }
    if ($act === 'get_master_stats') {
        $masterLogin = (int)($_POST['master_login'] ?? 0);
        $masterId    = (int)($_POST['master_id']    ?? 0);
        $dateFrom    = preg_replace('/[^0-9\-]/', '', $_POST['date_from'] ?? date('Y-m-01'));
        $dateTo      = preg_replace('/[^0-9\-]/', '', $_POST['date_to']   ?? date('Y-m-d'));
        if (!$masterLogin) { echo json_encode(['ok'=>false,'msg'=>'No master login']); exit; }
        // Collect all slave logins for this master from CT subscriptions
        $sr          = apiGet('/api/copytrading/subscriptions');
        $allSubs     = $sr['subscriptions'] ?? [];
        $allSlaveSubs= array_filter($allSubs, fn($s) => (int)($s['masterLogin'] ?? 0) === $masterLogin);
        $activeSubs  = array_filter($allSlaveSubs, fn($s) => $s['isActive'] ?? false);
        $slaveLogins = array_unique(array_map(fn($s) => (int)($s['followerLogin'] ?? 0), $allSlaveSubs));
        $totalSlaves  = count($slaveLogins);
        $activeSlaves = count($activeSubs);
        // Map slave logins → CRM client IDs
        $slaveClientIds = [];
        foreach ($slaveLogins as $sl) {
            $cid = dbVal("SELECT id FROM crm_clients WHERE mt5_login=?", [$sl]);
            if (!$cid) $cid = dbVal("SELECT client_id FROM crm_client_accounts WHERE mt5_login=?", [$sl]);
            if ($cid) $slaveClientIds[] = (int)$cid;
        }
        $totalDeposits = 0; $totalWithdrawals = 0; $aum = 0;
        if ($slaveClientIds) {
            $ids = implode(',', array_map('intval', $slaveClientIds));
            $totalDeposits    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits   WHERE client_id IN ($ids) AND status='approved' AND created_at BETWEEN ? AND ?",   [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
            $totalWithdrawals = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE client_id IN ($ids) AND status='approved' AND created_at BETWEEN ? AND ?", [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
            // AUM = all-time net deposits across all slaves
            $aumDep = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits   WHERE client_id IN ($ids) AND status='approved'");
            $aumWit = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE client_id IN ($ids) AND status='approved'");
            $aum = max(0, $aumDep - $aumWit);
        }
        // Performance fees earned in date range
        $feesEarned = $masterId ? (float)dbVal("SELECT COALESCE(SUM(fee_amount),0) FROM crm_master_earnings WHERE master_id=? AND created_at BETWEEN ? AND ?", [$masterId, $dateFrom.' 00:00:00', $dateTo.' 23:59:59']) : 0;
        // Master's live equity & balance from MT5
        $masterAcct    = apiGet("/api/account/{$masterLogin}");
        $masterEquity  = isset($masterAcct['equity'])  ? (float)$masterAcct['equity']  : (isset($masterAcct['Equity'])  ? (float)$masterAcct['Equity']  : null);
        $masterBalance = isset($masterAcct['balance']) ? (float)$masterAcct['balance'] : (isset($masterAcct['Balance']) ? (float)$masterAcct['Balance'] : null);
        echo json_encode([
            'ok'               => true,
            'total_slaves'     => $totalSlaves,
            'active_slaves'    => $activeSlaves,
            'total_deposits'   => $totalDeposits,
            'total_withdrawals'=> $totalWithdrawals,
            'aum'              => $aum,
            'fees_earned'      => $feesEarned,
            'master_equity'    => $masterEquity,
            'master_balance'   => $masterBalance,
            'date_from'        => $dateFrom,
            'date_to'          => $dateTo,
        ]);
        exit;
    }
    echo json_encode(['ok' => false, 'msg' => 'Unknown action']);
    exit;
}

// --- Load engine status & subscriptions ---
$engineStatus = ['isRunning'=>false,'isPaused'=>true,'activeSubscriptions'=>0,'totalCopiedTrades'=>0,'totalFailedTrades'=>0,'totalClosedTrades'=>0,'lastError'=>null,'mt5Connected'=>false,'lastPollTime'=>null];
$subscriptions = [];
$ctMt5Offline = false;
try {
    $cs = apiGet('/api/copytrading/status');
    if (!$cs || !empty($cs['error'])) { $ctMt5Offline = true; throw new Exception($cs['error'] ?? 'MT5 WebAPI unreachable'); }
    if ($cs && !isset($cs['error'])) {
        $engineStatus = array_merge($engineStatus, $cs);
        $engineStatus['isRunning'] = !($cs['isPaused'] ?? true);
    }
    $sr = apiGet('/api/copytrading/subscriptions');
    if ($sr && isset($sr['subscriptions'])) {
        $subscriptions = $sr['subscriptions'];
    }
} catch (Exception $e) { $ctMt5Offline = true; }

// Map follower logins to CRM clients for display
$loginToClient = [];
$crmClients = dbRows("SELECT id, first_name, last_name, email, mt5_login FROM crm_clients WHERE mt5_login > 0 ORDER BY first_name");
foreach ($crmClients as $c) {
    $loginToClient[(int)$c->mt5_login] = $c;
}

// Group subscriptions by master login
$byMaster = [];
foreach ($subscriptions as $sub) {
    $byMaster[(int)$sub['masterLogin']][] = $sub;
}

// Masters + payouts data for tabs
$masters = dbRows(
    "SELECT m.*,
            CASE WHEN m.display_name!='' THEN m.display_name
                 WHEN c.id IS NOT NULL THEN TRIM(CONCAT(c.first_name,' ',c.last_name))
                 ELSE CONCAT('MT5 #',m.mt5_login) END AS master_label,
            c.first_name, c.last_name, c.email
     FROM crm_master_accounts m
     LEFT JOIN crm_clients c ON c.id=m.client_id AND m.client_id>0
     ORDER BY m.status DESC, m.total_earned DESC");
$pendingPayouts = dbRows(
    "SELECT mw.*, ma.id as ma_id, ma.mt5_login as master_mt5, ma.performance_fee_pct,
            CASE WHEN ma.display_name!='' THEN ma.display_name
                 WHEN c.id IS NOT NULL THEN TRIM(CONCAT(c.first_name,' ',c.last_name))
                 ELSE CONCAT('MT5 #',ma.mt5_login) END AS master_label,
            c.first_name, c.last_name, c.email
     FROM crm_master_withdrawals mw
     JOIN crm_master_accounts ma ON ma.id=mw.master_id
     LEFT JOIN crm_clients c ON c.id=ma.client_id AND ma.client_id>0
     ORDER BY FIELD(mw.status,'pending','approved','rejected'), mw.created_at DESC LIMIT 60");
$pendingPayoutsCount = (int)dbVal("SELECT COUNT(*) FROM crm_master_withdrawals WHERE status='pending'");
$crmClientsForSelect = dbRows("SELECT id,first_name,last_name,email,mt5_login FROM crm_clients WHERE mt5_login>0 ORDER BY first_name");

// Build JS-friendly login→client lookup for slave management tab
$_loginToClientJs = [];
foreach ($crmClients as $c) {
    $_loginToClientJs[(int)$c->mt5_login] = ['name'=>trim($c->first_name.' '.$c->last_name),'email'=>$c->email??''];
}

$totalActive  = count(array_filter($subscriptions, fn($s) => $s['isActive'] ?? false));
$totalPaused  = count($subscriptions) - $totalActive;

$_mt5ApiGroups = fetchMT5Groups();
$_crmGroups = dbRows("SELECT DISTINCT mt5_group AS groupname FROM crm_clients WHERE mt5_group!='' ORDER BY groupname");
$_crmGroupNames = array_column((array)$_crmGroups, 'groupname');
$_allGroupNames = array_unique(array_merge($_mt5ApiGroups, $_crmGroupNames));
sort($_allGroupNames);
$mt5GroupList = array_map(fn($g) => (object)['groupname' => $g], $_allGroupNames);
$deductions = [];
try {
    $deductions = dbRows("SELECT d.*, c.first_name, c.last_name FROM crm_slave_deductions d LEFT JOIN crm_clients c ON c.mt5_login=d.follower_mt5_login ORDER BY d.created_at DESC LIMIT 100");
} catch (\Throwable $ex) {}

$pageTitle = 'Copy Trading'; $pageSection = 'copy_trading';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-copy"></i>Copy Trading</h1>
    <div class="breadcrumb">Manage subscriptions, master performance fees &amp; payouts</div>
  </div>
  <a href="copy_trading_advanced.php" class="btn btn-primary"><i class="fa-solid fa-layer-group"></i> Advanced CT</a>
</div>
<?php if($ctMt5Offline): ?>
<div class="alert alert-danger" style="display:flex;align-items:center;gap:14px;padding:14px 18px;margin-bottom:16px">
  <i class="fa-solid fa-plug-circle-xmark" style="font-size:20px;flex-shrink:0"></i>
  <div style="flex:1">
    <strong>MT5 WebAPI is offline.</strong>
    Copy trading live data, subscriptions and engine controls are unavailable until the service is started.
  </div>
  <a href="settings.php?tab=mt5" class="btn btn-sm btn-danger" style="flex-shrink:0"><i class="fa-solid fa-gear"></i> Manage MT5 API</a>
</div>
<?php endif; ?>

<!-- Tab Navigation -->
<div style="display:flex;gap:2px;border-bottom:2px solid var(--bor);margin-bottom:20px">
  <button id="tb-subs"    onclick="showTab('subs')"    style="background:none;border:none;border-bottom:2px solid var(--acc);margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg);font-family:inherit;font-weight:600;transition:all 0.15s">
    <i class="fa-solid fa-copy"></i> Subscriptions&nbsp;<span class="nav-badge" style="background:rgba(108,140,255,0.18)"><?= count($subscriptions) ?></span>
  </button>
  <button id="tb-masters" onclick="showTab('masters')" style="background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg2);font-family:inherit;transition:all 0.15s">
    <i class="fa-solid fa-crown"></i> Masters&nbsp;<span class="nav-badge" style="background:rgba(245,158,11,0.18);color:#f59e0b"><?= count($masters) ?></span>
  </button>
  <button id="tb-payouts" onclick="showTab('payouts')" style="background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg2);font-family:inherit;transition:all 0.15s">
    <i class="fa-solid fa-money-bill-transfer"></i> Payouts<?php if($pendingPayoutsCount): ?>&nbsp;<span class="nav-badge badge-orange"><?= $pendingPayoutsCount ?></span><?php endif; ?>
  </button>
  <button id="tb-group_ops" onclick="showTab('group_ops')" style="background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg2);font-family:inherit;transition:all 0.15s">
    <i class="fa-solid fa-layer-group"></i> Group Ops
  </button>
  <button id="tb-profit_tools" onclick="showTab('profit_tools')" style="background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg2);font-family:inherit;transition:all 0.15s">
    <i class="fa-solid fa-chart-pie"></i> Profit &amp; Deductions
  </button>
  <button id="tb-slaves" onclick="showTab('slaves')" style="background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;padding:10px 18px;font-size:13px;cursor:pointer;color:var(--fg2);font-family:inherit;transition:all 0.15s">
    <i class="fa-solid fa-users"></i> Slave Accounts
  </button>
</div>

<!-- ════ TAB: SUBSCRIPTIONS ══════════════════════════════════════════════════ -->
<div id="tab-subs">
<div style="display:flex;justify-content:flex-end;margin-bottom:12px">
  <button class="btn btn-primary" onclick="document.getElementById('modal-subscribe').classList.add('open')">
    <i class="fa-solid fa-plus"></i> New Subscription
  </button>
</div>
<!-- Engine Status Strip -->
<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;padding:14px 18px;background:var(--glass);border:1px solid var(--bor);border-radius:12px;margin-bottom:18px">
  <div style="display:flex;align-items:center;gap:8px">
    <span style="font-size:13px;font-weight:600;color:var(--fg)">Copy Engine:</span>
    <span id="engine-badge" class="badge badge-<?= $engineStatus['isRunning'] ? 'active' : 'warning' ?>" style="font-size:12px;padding:4px 12px">
      <i class="fa-solid fa-<?= $engineStatus['isRunning'] ? 'play' : 'pause' ?>"></i>
      <?= $engineStatus['isRunning'] ? 'Running' : 'Paused' ?>
    </span>
  </div>
  <span style="font-size:12px;color:var(--muted)">
    <i class="fa-solid fa-circle <?= $engineStatus['mt5Connected'] ? 'text-green' : 'text-red' ?>"></i>
    MT5 <?= $engineStatus['mt5Connected'] ? 'Connected' : 'Disconnected' ?>
  </span>
  <?php if($engineStatus['lastPollTime']): ?>
  <span style="font-size:12px;color:var(--muted)"><i class="fa-solid fa-clock"></i> Last poll: <?= date('H:i:s', strtotime($engineStatus['lastPollTime'])) ?></span>
  <?php endif; ?>
  <span style="font-size:12px;color:var(--muted)"><i class="fa-solid fa-copy"></i> <?= number_format($engineStatus['totalCopiedTrades']) ?> copied · <?= number_format($engineStatus['totalClosedTrades']) ?> closed</span>
  <?php if($engineStatus['totalFailedTrades'] > 0): ?>
  <span style="font-size:12px;color:var(--red)"><i class="fa-solid fa-triangle-exclamation"></i> <?= $engineStatus['totalFailedTrades'] ?> failed</span>
  <?php endif; ?>
  <div style="margin-left:auto;display:flex;gap:8px">
    <?php if($engineStatus['isRunning']): ?>
    <button class="btn btn-sm btn-warning" onclick="engineAction('engine_stop')" id="btn-stop"><i class="fa-solid fa-pause"></i> Pause Engine</button>
    <?php else: ?>
    <button class="btn btn-sm btn-primary" onclick="engineAction('engine_start')" id="btn-start"><i class="fa-solid fa-play"></i> Start Engine</button>
    <?php endif; ?>
    <button class="btn btn-sm btn-outline" onclick="location.reload()"><i class="fa-solid fa-rotate"></i></button>
  </div>
</div>
<?php if($engineStatus['lastError']): ?>
<div class="alert alert-danger" style="margin-bottom:14px"><i class="fa-solid fa-bug"></i> Last error: <?= e($engineStatus['lastError']) ?></div>
<?php endif; ?>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-card"><div class="val"><?= count($subscriptions) ?></div><div class="lbl">Total Subscriptions</div></div>
  <div class="stat-card green"><div class="val"><?= $totalActive ?></div><div class="lbl">Active</div></div>
  <div class="stat-card orange"><div class="val"><?= $totalPaused ?></div><div class="lbl">Paused</div></div>
  <div class="stat-card"><div class="val"><?= count($byMaster) ?></div><div class="lbl">Masters</div></div>
</div>

<!-- Filter / Search -->
<div style="display:flex;gap:10px;margin-bottom:14px;flex-wrap:wrap">
  <input type="text" id="search-subs" placeholder="Search login, name…" class="form-control" style="flex:1;min-width:200px" oninput="filterSubs()">
  <select id="filter-master" class="form-control" style="min-width:180px" onchange="filterSubs()">
    <option value="">All Masters</option>
    <?php foreach (array_keys($byMaster) as $ml): ?>
    <option value="<?= $ml ?>">#<?= $ml ?></option>
    <?php endforeach; ?>
  </select>
  <select id="filter-status" class="form-control" style="min-width:140px" onchange="filterSubs()">
    <option value="">All Status</option>
    <option value="active">Active</option>
    <option value="paused">Paused</option>
  </select>
</div>

<!-- Subscriptions Table -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-link"></i>Subscriptions (<?= count($subscriptions) ?>)</h2></div>
  <?php if (empty($subscriptions)): ?>
  <div class="empty"><i class="fa-solid fa-copy"></i><p>No subscriptions yet. Click "New Subscription" to get started.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table" id="subs-table">
    <thead>
      <tr>
        <th>ID</th><th>Master</th><th>Follower</th><th>Mode</th><th>Lots/Mult</th>
        <th>Fee %</th><th>Status</th><th>Created</th><th>Actions</th>
      </tr>
    </thead>
    <tbody id="subs-tbody">
    <?php foreach ($subscriptions as $sub):
      $isActive   = $sub['isActive'] ?? false;
      $mClient    = $loginToClient[(int)$sub['masterLogin']] ?? null;
      $fClient    = $loginToClient[(int)$sub['followerLogin']] ?? null;
      $statusVal  = $isActive ? 'active' : 'paused';
      $mLabel = $mClient ? e($mClient->first_name.' '.$mClient->last_name) : '#'.$sub['masterLogin'];
      $fLabel = $fClient ? e($fClient->first_name.' '.$fClient->last_name) : (isset($sub['followerName']) && $sub['followerName'] ? e($sub['followerName']) : '#'.$sub['followerLogin']);
    ?>
    <tr data-master="<?= (int)$sub['masterLogin'] ?>" data-status="<?= $statusVal ?>">
      <td style="font-family:monospace;font-size:12px"><?= $sub['id'] ?></td>
      <td>
        <div style="font-weight:600"><?= $mLabel ?></div>
        <div style="font-size:11px;font-family:monospace;color:var(--muted)">#<?= (int)$sub['masterLogin'] ?></div>
        <?php if($mClient): ?><a href="client_view.php?id=<?= $mClient->id ?>" style="font-size:10px;color:var(--acc)">view client →</a><?php endif; ?>
      </td>
      <td>
        <div style="font-weight:600"><?= $fLabel ?></div>
        <div style="font-size:11px;font-family:monospace;color:var(--muted)">#<?= (int)$sub['followerLogin'] ?></div>
        <?php if($fClient): ?><a href="client_view.php?id=<?= $fClient->id ?>" style="font-size:10px;color:var(--acc)">view client →</a><?php endif; ?>
      </td>
      <td>
        <div style="font-size:12px"><?= e(ucfirst($sub['copyMode'] ?? 'proportional')) ?></div>
        <?php if($sub['reverse'] ?? false): ?><span class="badge badge-warning" style="font-size:10px">Reverse</span><?php endif; ?>
        <?php if(!($sub['copySLTP'] ?? true)): ?><span class="badge" style="font-size:10px;background:var(--bor)">No SL/TP</span><?php endif; ?>
        <?php if(!empty($sub['symbolFilter'])): ?><div style="font-size:10px;color:var(--muted)">Filter: <?= e($sub['symbolFilter']) ?></div><?php endif; ?>
      </td>
      <td style="font-size:12px">
        <?php if($sub['fixedLots'] ?? 0 > 0): ?>
        Fixed: <strong><?= $sub['fixedLots'] ?></strong>
        <?php else: ?>
        Mult: <strong><?= $sub['lotMultiplier'] ?? 1 ?>x</strong>
        <?php endif; ?>
        <?php if(($sub['minLots'] ?? 0) > 0 || ($sub['maxLots'] ?? 0) > 0): ?>
        <div style="font-size:10px;color:var(--muted)">Min: <?= $sub['minLots'] ?? 0 ?> / Max: <?= $sub['maxLots'] ?? '∞' ?></div>
        <?php endif; ?>
      </td>
      <td style="font-size:12px">
        <?php if(($sub['adminFeePercent'] ?? 0) > 0): ?>
        <div style="color:var(--acc)">Admin: <?= $sub['adminFeePercent'] ?>%</div>
        <?php endif; ?>
        <?php if(($sub['instantFeePercent'] ?? 0) > 0): ?>
        <div style="color:#e5c100">Instant: <?= $sub['instantFeePercent'] ?>%</div>
        <?php endif; ?>
        <?php if(!($sub['adminFeePercent'] ?? 0) && !($sub['instantFeePercent'] ?? 0)): ?>
        <span style="color:var(--muted)">—</span>
        <?php endif; ?>
      </td>
      <td>
        <span class="badge badge-<?= $isActive ? 'active' : 'warning' ?>"><?= $isActive ? 'Active' : 'Paused' ?></span>
      </td>
      <td style="font-size:11px;color:var(--muted);white-space:nowrap">
        <?= isset($sub['createdAt']) ? date('Y-m-d', strtotime($sub['createdAt'])) : '—' ?>
      </td>
      <td>
        <div style="display:flex;gap:4px">
          <?php if($isActive): ?>
          <button class="btn btn-xs btn-warning" onclick="subAction('pause_sub',<?= $sub['id'] ?>,this)"><i class="fa-solid fa-pause"></i></button>
          <?php else: ?>
          <button class="btn btn-xs btn-primary" onclick="subAction('resume_sub',<?= $sub['id'] ?>,this)"><i class="fa-solid fa-play"></i></button>
          <?php endif; ?>
          <button class="btn btn-xs btn-danger" onclick="deleteSub(<?= $sub['id'] ?>,this)"><i class="fa-solid fa-trash"></i></button>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
</div><!-- /tab-subs -->

<!-- ════ TAB: MASTERS ════════════════════════════════════════════════════════ -->
<div id="tab-masters" style="display:none">
  <!-- Global date range for master stats panels -->
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:14px;background:var(--glass);border:1px solid var(--bor);border-radius:10px;padding:10px 16px">
    <i class="fa-solid fa-calendar-days" style="color:var(--acc)"></i>
    <span style="font-size:13px;font-weight:600">Stats Date Range:</span>
    <input type="date" id="master-stats-from" class="form-control" style="width:145px" value="<?= date('Y-m-01') ?>">
    <span style="color:var(--muted)">→</span>
    <input type="date" id="master-stats-to" class="form-control" style="width:145px" value="<?= date('Y-m-d') ?>">
    <span style="font-size:11px;color:var(--muted);margin-left:4px">Used for deposits / withdrawals / fees inside each master's expanded panel</span>
  </div>
  <div class="card" style="margin-bottom:18px">
    <div class="card-header">
      <h2><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Registered Masters (<?= count($masters) ?>)</h2>
      <button class="btn btn-primary" onclick="document.getElementById('modal-register-master').classList.add('open')">
        <i class="fa-solid fa-plus"></i> Register Master
      </button>
    </div>
    <?php if (empty($masters)): ?>
    <div class="empty"><i class="fa-solid fa-crown"></i>
      <p>No masters registered yet.</p>
      <p style="font-size:13px;color:var(--muted)">Register a client as a master to enable performance fee tracking.</p>
    </div>
    <?php else: ?>
    <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>Client</th><th>MT5</th><th>Perf Fee</th><th>Total Earned</th><th>Available</th><th>Status</th><th>Last Sync</th><th>Actions</th><th style="width:100px;text-align:center">Slaves</th></tr></thead>
      <tbody>
      <?php foreach ($masters as $m):
        $avail = max(0, (float)$m->total_earned - (float)$m->withdrawn);
        $mSlaveCount = count($byMaster[(int)$m->mt5_login] ?? []);
      ?>
      <tr id="mrow-<?= $m->id ?>">
        <td>
          <div style="font-weight:600"><?= e($m->master_label ?? trim(($m->first_name??'').' '.($m->last_name??''))) ?></div>
          <?php if($m->email??''): ?><div style="font-size:11px;color:var(--muted)"><?= e($m->email) ?></div><?php endif; ?>
          <?php if(!$m->client_id): ?><div style="font-size:10px;color:var(--muted);margin-top:2px"><i class="fa-solid fa-server"></i> External MT5</div><?php endif; ?>
        </td>
        <td><code><?= $m->mt5_login ?></code></td>
        <td style="font-weight:700;color:var(--acc)"><?= $m->performance_fee_pct ?>%</td>
        <td class="text-green" style="font-weight:600">$<?= number_format((float)$m->total_earned,2) ?></td>
        <td style="font-weight:600;color:#22c55e">$<?= number_format($avail,2) ?></td>
        <td><?= badge($m->status) ?></td>
        <td style="font-size:11px;color:var(--muted)"><?= $m->last_sync ? date('d M Y H:i',strtotime($m->last_sync)) : '—' ?></td>
        <td>
          <button class="btn btn-xs btn-primary" onclick="syncEarnings(<?= $m->id ?>,<?= e(json_encode($m->first_name.' '.$m->last_name)) ?>,this)" title="Sync from MT5">
            <i class="fa-solid fa-rotate"></i> Sync
          </button>
          <button class="btn btn-xs btn-outline" onclick="editMaster(<?= e(json_encode(['id'=>(int)$m->id,'name'=>$m->master_label??trim(($m->first_name??'').' '.($m->last_name??'')),'fee'=>(float)$m->performance_fee_pct,'mgmt'=>(float)$m->management_fee_monthly,'status'=>$m->status,'bio'=>$m->bio??''])) ?>)">
            <i class="fa-solid fa-pen"></i>
          </button>
          <button class="btn btn-xs btn-danger" onclick="removeMaster(<?= $m->id ?>,<?= e(json_encode($m->master_label??trim(($m->first_name??'').' '.($m->last_name??'')))) ?>,this)">
            <i class="fa-solid fa-trash"></i>
          </button>
        </td>
        <td style="text-align:center">
          <button class="btn btn-xs btn-outline" id="exp-btn-<?= $m->id ?>"
            onclick="toggleMasterExpand(<?= $m->id ?>, <?= (int)$m->mt5_login ?>)"
            style="white-space:nowrap;gap:4px">
            <span class="nav-badge" style="background:rgba(245,158,11,0.18);color:#f59e0b;font-size:10px"><?= $mSlaveCount ?></span>
            <i class="fa-solid fa-chevron-down" id="exp-icon-<?= $m->id ?>"></i>
          </button>
        </td>
      </tr>
      <tr id="mexp-<?= $m->id ?>" style="display:none">
        <td colspan="9" style="padding:0;border-top:2px solid rgba(245,158,11,0.18)">
          <div id="mepanel-<?= $m->id ?>" style="background:rgba(245,158,11,0.03);padding:16px 20px 20px"></div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>
</div><!-- /tab-masters -->

<!-- ════ TAB: PAYOUTS ════════════════════════════════════════════════════════ -->
<div id="tab-payouts" style="display:none">
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-money-bill-transfer"></i> Master Payout Requests</h2>
    </div>
    <?php if (empty($pendingPayouts)): ?>
    <div class="empty"><i class="fa-solid fa-money-bill-transfer"></i><p>No payout requests yet.</p></div>
    <?php else: ?>
    <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>#</th><th>Master</th><th>Amount</th><th>Method</th><th>Account Details</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($pendingPayouts as $pw): ?>
      <tr id="prow-<?= $pw->id ?>">
        <td style="color:var(--muted);font-size:12px">#<?= $pw->id ?></td>
        <td>
          <div style="font-weight:600"><?= e($pw->master_label ?? trim(($pw->first_name??'').' '.($pw->last_name??''))) ?></div>
          <div style="font-size:11px;font-family:monospace;color:var(--muted)">MT5: <?= $pw->master_mt5 ?></div>
        </td>
        <td style="font-weight:700;font-size:15px">$<?= number_format((float)$pw->amount,2) ?></td>
        <td style="font-size:12px"><?= e($pw->method ?: '—') ?></td>
        <td style="font-size:11px;color:var(--muted);max-width:180px;word-break:break-all"><?= e($pw->account_details ?: '—') ?></td>
        <td><?= badge($pw->status) ?></td>
        <td style="font-size:11px;color:var(--muted);white-space:nowrap"><?= date('d M Y',strtotime($pw->created_at)) ?></td>
        <td>
          <?php if ($pw->status === 'pending'): ?>
          <button class="btn btn-xs btn-primary" onclick="openApprove(<?= $pw->id ?>,<?= (float)$pw->amount ?>,<?= (int)$pw->master_mt5 ?>)">
            <i class="fa-solid fa-check"></i> Approve
          </button>
          <button class="btn btn-xs btn-danger" onclick="openReject(<?= $pw->id ?>)">
            <i class="fa-solid fa-times"></i> Reject
          </button>
          <?php else: ?>
          <span style="font-size:11px;color:var(--muted)"><?= e($pw->admin_notes ?: '—') ?></span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>
</div><!-- /tab-payouts -->

<!-- ════ TAB: GROUP OPS ════════════════════════════════════════════════════ -->
<div id="tab-group_ops" style="display:none">
  <div class="grid-2col">
    <!-- Subscribe from group -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-user-plus"></i> Subscribe Group as Slaves</h2></div>
      <div style="padding:16px">
        <p style="font-size:13px;color:var(--muted);margin-bottom:14px">Add all MT5 accounts in a group as followers to a master.</p>
        <div class="form-group">
          <label class="form-label">Master</label>
          <select id="go-master-add" class="form-control">
            <option value="">— Select Master —</option>
            <?php foreach($masters as $m): ?>
            <option value="<?= $m->mt5_login ?>"><?= e($m->first_name.' '.$m->last_name) ?> (MT5 #<?= $m->mt5_login ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">MT5 Group</label>
          <select id="go-group-add" class="form-control">
            <option value="">— Select Group —</option>
            <?php foreach($mt5GroupList as $g): ?><option value="<?= e($g->groupname) ?>"><?= e($g->groupname) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Copy Mode</label>
            <select id="go-mode" class="form-control">
              <option value="ratio">Proportional (Balance Ratio)</option>
              <option value="fixed">Fixed Lots</option>
              <option value="equity">Equity Proportional</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Lot Multiplier</label>
            <input type="number" id="go-mult" class="form-control" value="1" step="0.01" min="0.01">
          </div>
        </div>
        <div id="go-add-msg" style="display:none;margin-bottom:10px"></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button class="btn btn-primary" onclick="bulkGroupAction('subscribe')">
          <i class="fa-solid fa-plus"></i> Subscribe All from Group
        </button>
        <button class="btn btn-outline" onclick="testGroupApi('add')" title="Test what the MT5 API returns for this group">
          <i class="fa-solid fa-bug"></i> Test API
        </button>
        </div>
        <div id="go-add-debug" style="display:none;margin-top:10px;font-size:11px;background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:10px;white-space:pre-wrap;font-family:monospace;max-height:260px;overflow:auto"></div>
      </div>
    </div>
    <!-- Remove from group -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-user-minus" style="color:#ef4444"></i> Remove Group from Master</h2></div>
      <div style="padding:16px">
        <p style="font-size:13px;color:var(--muted);margin-bottom:14px">Remove all followers from this group from a master's subscription list.</p>
        <div class="form-group">
          <label class="form-label">Master</label>
          <select id="go-master-remove" class="form-control">
            <option value="">— Select Master —</option>
            <?php foreach($masters as $m): ?>
            <option value="<?= $m->mt5_login ?>"><?= e($m->first_name.' '.$m->last_name) ?> (MT5 #<?= $m->mt5_login ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">MT5 Group to Remove</label>
          <select id="go-group-remove" class="form-control">
            <option value="">— Select Group —</option>
            <?php foreach($mt5GroupList as $g): ?><option value="<?= e($g->groupname) ?>"><?= e($g->groupname) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div id="go-rm-msg" style="display:none;margin-bottom:10px"></div>
        <button class="btn btn-danger" onclick="bulkGroupAction('remove')">
          <i class="fa-solid fa-trash"></i> Remove All from Group
        </button>
      </div>
    </div>
  </div>
</div><!-- /tab-group_ops -->

<!-- Group Ops Confirmation Modal -->
<div id="modal-group-confirm" class="modal-overlay">
  <div class="modal" style="max-width:680px">
    <div class="modal-header">
      <h3 id="goc-title"><i class="fa-solid fa-list-check"></i> Confirm Group Operation</h3>
      <button class="modal-close" onclick="document.getElementById('modal-group-confirm').classList.remove('open')">×</button>
    </div>
    <div class="modal-body" style="padding:0">
      <div id="goc-summary" style="padding:14px 18px;background:var(--glass);border-bottom:1px solid var(--bor);font-size:13px"></div>
      <div style="max-height:340px;overflow-y:auto">
        <table class="data-table" style="font-size:12px" id="goc-table">
          <thead><tr>
            <th style="width:36px"><input type="checkbox" id="goc-select-all" checked onchange="document.querySelectorAll('.goc-cb').forEach(c=>c.checked=this.checked);gocUpdateCount()"></th>
            <th>MT5 Login</th><th>Name</th><th>Email</th><th>Source</th>
          </tr></thead>
          <tbody id="goc-tbody"></tbody>
        </table>
      </div>
      <div id="goc-empty" style="display:none;padding:28px;text-align:center;color:var(--muted)">
        <i class="fa-solid fa-circle-info" style="font-size:22px;display:block;margin-bottom:8px"></i>
        <span id="goc-empty-msg">No accounts found.</span>
      </div>
    </div>
    <div class="modal-footer" style="flex-wrap:wrap;gap:10px">
      <span id="goc-count-label" style="font-size:13px;color:var(--muted);flex:1"></span>
      <div id="goc-proceed-msg" style="display:none;flex:1 0 100%"></div>
      <button type="button" class="btn btn-outline" onclick="document.getElementById('modal-group-confirm').classList.remove('open')">Cancel</button>
      <button type="button" class="btn" id="goc-confirm-btn" onclick="gocExecute()">
        <i class="fa-solid fa-check"></i> <span id="goc-btn-label">Confirm</span>
      </button>
    </div>
  </div>
</div>

<!-- ════ TAB: PROFIT TOOLS ════════════════════════════════════════════════ -->
<div id="tab-profit_tools" style="display:none">
  <!-- Controls -->
  <div class="card" style="margin-bottom:18px">
    <div class="card-header"><h2><i class="fa-solid fa-calculator"></i> Slave Profit Calculator &amp; Deduction Tool</h2></div>
    <div style="padding:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;align-items:end">
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:12px">Master</label>
        <select id="pt-master" class="form-control">
          <option value="">— Select Master —</option>
          <?php foreach($masters as $m): ?>
          <option value="<?= $m->mt5_login ?>"><?= e($m->first_name.' '.$m->last_name) ?> (MT5 #<?= $m->mt5_login ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:12px">From Date</label>
        <input type="date" id="pt-from" class="form-control" value="<?= date('Y-m-01') ?>">
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:12px">To Date</label>
        <input type="date" id="pt-to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div><button class="btn btn-primary" id="pt-calc-btn" onclick="calcProfits()">
        <i class="fa-solid fa-calculator"></i> Calculate
      </button></div>
    </div>
  </div>
  <!-- Results (shown after calc) -->
  <div id="pt-results" style="display:none;margin-bottom:18px">
    <div class="card">
      <div class="card-header" style="justify-content:space-between">
        <h2><i class="fa-solid fa-table"></i> Slave Profit Results</h2>
        <div style="display:flex;align-items:center;gap:10px">
          <span id="pt-total-label" style="font-size:13px;color:var(--muted)"></span>
          <label style="display:flex;align-items:center;gap:5px;font-size:12px;cursor:pointer;font-weight:500">
            <input type="checkbox" id="pt-hdr-cb" onchange="toggleSelectAll_pt(this.checked)"> Select All
          </label>
        </div>
      </div>
      <div style="overflow-x:auto">
      <table class="data-table">
        <thead><tr>
          <th style="width:36px"></th>
          <th>Follower</th><th>MT5 Login</th><th>Total Profit</th><th>Deduct Amount</th>
        </tr></thead>
        <tbody id="pt-tbody"></tbody>
      </table>
      </div>
      <div style="padding:14px 16px;border-top:1px solid var(--bor);display:flex;gap:12px;align-items:center;flex-wrap:wrap">
        <div class="form-group" style="flex:1;min-width:200px;margin-bottom:0">
          <label class="form-label" style="font-size:12px">Notes / Reason</label>
          <input type="text" id="pt-notes" class="form-control" placeholder="e.g. Monthly profit share deduction">
        </div>
        <div id="pt-apply-msg" style="display:none;flex:1;min-width:200px"></div>
        <button class="btn btn-danger" id="pt-apply-btn" onclick="applyDeductions()">
          <i class="fa-solid fa-scissors"></i> Apply Deductions
        </button>
      </div>
    </div>
  </div>
  <!-- Deduction History -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i> Deduction History</h2></div>
    <?php if(empty($deductions)): ?>
    <div class="empty"><i class="fa-solid fa-scissors"></i><p>No deductions recorded yet.</p></div>
    <?php else: ?>
    <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr>
        <th>#</th><th>Master MT5</th><th>Follower MT5</th><th>Name</th>
        <th>Amount</th><th>Period From</th><th>Notes</th><th>Status</th><th>Applied</th><th>Action</th>
      </tr></thead>
      <tbody>
      <?php foreach($deductions as $d): ?>
      <tr id="ded-row-<?= $d->id ?>">
        <td style="font-size:11px;color:var(--muted)">#<?= $d->id ?></td>
        <td><code style="font-size:11px">#<?= $d->master_login ?></code></td>
        <td><code style="font-size:11px">#<?= $d->follower_mt5_login ?></code></td>
        <td style="font-size:12px"><?= e(trim($d->first_name.' '.$d->last_name)) ?: '—' ?></td>
        <td style="font-weight:700;color:var(--red)">-$<?= number_format((float)$d->amount,2) ?></td>
        <td style="font-size:11px;color:var(--muted)"><?= e($d->date_from) ?></td>
        <td style="font-size:11px;color:var(--muted);max-width:140px"><?= e($d->notes ?: '—') ?></td>
        <td><?= badge($d->status) ?></td>
        <td style="font-size:11px;color:var(--muted)"><?= date('d M Y H:i',strtotime($d->created_at)) ?></td>
        <td>
          <?php if($d->status === 'applied'): ?>
          <button class="btn btn-xs btn-outline" onclick="revertDeduction(<?= $d->id ?>,this)">
            <i class="fa-solid fa-rotate-left"></i> Revert
          </button>
          <?php else: ?>
          <span style="font-size:11px;color:var(--muted)">—</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
  </div>
</div><!-- /tab-profit_tools -->

<!-- ╠════ TAB: SLAVES ════════════════════════════════════════════════ -->
<div id="tab-slaves" style="display:none">
  <div class="card">
    <div class="card-header" style="flex-wrap:wrap;gap:10px">
      <h2><i class="fa-solid fa-users"></i> Slave Accounts per Master</h2>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <select id="slave-master-sel" class="form-control" style="min-width:260px" onchange="renderSlaves()">
          <option value="">— Select Master —</option>
          <?php foreach($masters as $m): ?>
          <option value="<?= (int)$m->mt5_login ?>"><?= e($m->master_label??trim(($m->first_name??'').' '.($m->last_name??''))) ?> (MT5: <?= $m->mt5_login ?>)</option>
          <?php endforeach; ?>
        </select>
        <button id="btn-add-slave" class="btn btn-primary" onclick="openAddSlaveModal()" style="display:none"><i class="fa-solid fa-user-plus"></i> Add Slave</button>
      </div>
    </div>
    <div id="slaves-empty" style="padding:36px;text-align:center;color:var(--fg2)"><i class="fa-solid fa-circle-info" style="font-size:28px;display:block;margin-bottom:8px;color:var(--muted)"></i>Select a master above to view their slave accounts</div>
    <div id="slaves-table-wrap" style="display:none;overflow-x:auto">
      <table class="data-table">
        <thead><tr><th>Follower MT5</th><th>Name / Email</th><th>Copy Mode</th><th>Lots / Mult</th><th>Fees</th><th>Copied / Failed</th><th>Status</th><th>Subscribed</th><th>Actions</th></tr></thead>
        <tbody id="slaves-tbody"></tbody>
      </table>
    </div>
  </div>
</div><!-- /tab-slaves -->

<!-- Add Slave Modal -->
<div id="modal-add-slave" class="modal-overlay">
  <div class="modal" style="max-width:500px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-user-plus"></i> Add Slave Account</h3>
      <button class="modal-close" onclick="document.getElementById('modal-add-slave').classList.remove('open')">×</button>
    </div>
    <form id="form-add-slave">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="subscribe">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Master MT5 Login</label>
          <input type="number" name="masterLogin" id="add-slave-master-login" class="form-control" readonly style="opacity:.7">
        </div>
        <div class="form-group">
          <label class="form-label">Follower MT5 Login <span style="color:var(--red)">*</span></label>
          <input type="number" name="followerLogin" id="add-slave-follower" class="form-control" required placeholder="Enter any MT5 login (CRM client or external MT5 account)">
        </div>
        <div class="form-group">
          <label class="form-label">Display Name <span style="font-size:11px;color:var(--muted)">(optional)</span></label>
          <input type="text" name="followerName" id="add-slave-name" class="form-control" placeholder="Name to identify this account">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Copy Mode</label>
            <select name="copyMode" class="form-control">
              <option value="ratio">Proportional (Balance Ratio)</option>
              <option value="fixed">Fixed Lots</option>
              <option value="equity">Equity Proportional</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Lot Multiplier</label>
            <input type="number" name="lotMultiplier" class="form-control" value="1.0" step="0.01" min="0.01">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Admin Fee %</label>
            <input type="number" name="adminFeePercent" class="form-control" value="0" step="0.1" min="0" max="100">
          </div>
          <div class="form-group">
            <label class="form-label">Instant Fee %</label>
            <input type="number" name="instantFeePercent" class="form-control" value="0" step="0.1" min="0" max="100">
          </div>
        </div>
        <div id="add-slave-msg" style="display:none;margin-top:8px"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-link"></i> Add Slave</button>
      </div>
    </form>
  </div>
</div>

<!-- Subscribe Modal -->
<div id="modal-subscribe" class="modal-overlay">
  <div class="modal" style="max-width:600px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-plus"></i> New Copy Trading Subscription</h3>
      <button class="modal-close" onclick="document.getElementById('modal-subscribe').classList.remove('open')">×</button>
    </div>
    <form id="form-subscribe">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="subscribe">
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Master Login <span style="color:var(--red)">*</span></label>
          <input type="number" name="masterLogin" class="form-control" placeholder="MT5 login" required>
        </div>
        <div class="form-group">
          <label class="form-label">Follower Login <span style="color:var(--red)">*</span></label>
          <input type="number" name="followerLogin" class="form-control" placeholder="MT5 login" required>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Follower Name (optional)</label>
        <input type="text" name="followerName" class="form-control" placeholder="Display name">
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Copy Mode</label>
          <select name="copyMode" class="form-control">
            <option value="ratio">Proportional (Balance Ratio)</option>
            <option value="fixed">Fixed Lots</option>
            <option value="equity">Equity Proportional</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Lot Multiplier</label>
          <input type="number" name="lotMultiplier" class="form-control" value="1" step="0.01" min="0.01">
        </div>
        <div class="form-group">
          <label class="form-label">Fixed Lots (0=auto)</label>
          <input type="number" name="fixedLots" class="form-control" value="0" step="0.01" min="0">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Min Lots (0=no limit, 0.01–100)</label>
          <input type="number" name="minLots" class="form-control" value="0" step="0.01" min="0" max="100">
        </div>
        <div class="form-group">
          <label class="form-label">Max Lots (0=no limit)</label>
          <input type="number" name="maxLots" class="form-control" value="0" step="0.01" min="0">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Admin Fee %</label>
          <input type="number" name="adminFeePercent" class="form-control" value="0" step="0.1" min="0" max="100">
        </div>
        <div class="form-group">
          <label class="form-label">Instant Fee %</label>
          <input type="number" name="instantFeePercent" class="form-control" value="0" step="0.1" min="0" max="100">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Symbol Filter (comma-separated, empty = all)</label>
        <input type="text" name="symbolFilter" class="form-control" placeholder="e.g. EURUSD,GBPUSD">
      </div>
      <div style="display:flex;gap:20px;margin-bottom:14px">
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
          <input type="checkbox" name="copySLTP" value="1" checked> Copy SL/TP
        </label>
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
          <input type="checkbox" name="reverse" value="1"> Reverse Copy
        </label>
      </div>
      <div id="subscribe-msg" style="display:none;margin-bottom:10px"></div>
      <div style="display:flex;gap:10px;justify-content:flex-end">
        <button type="button" class="btn btn-outline" onclick="document.getElementById('modal-subscribe').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-link"></i> Create Subscription</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const csrf = <?= json_encode(csrf_token()) ?>;

function ajax(data, cb) {
  const fd = new FormData();
  for (const [k,v] of Object.entries(data)) fd.append(k, v);
  fd.append('_csrf', csrf);
  fetch('copy_trading', { method: 'POST', body: fd })
    .then(r => r.json()).then(cb).catch(e => cb({ok:false, msg:e.message}));
}

function engineAction(act) {
  const btn = document.getElementById('btn-start') || document.getElementById('btn-stop');
  if (btn) btn.disabled = true;
  ajax({ _ajax:1, action:act, _csrf:csrf }, r => {
    alert(r.msg || (r.ok ? 'Done' : 'Failed'));
    location.reload();
  });
}

function subAction(act, id, btn) {
  btn.disabled = true;
  ajax({ _ajax:1, action:act, id:id, _csrf:csrf }, r => {
    if (r.ok) location.reload();
    else { alert(r.msg || 'Failed'); btn.disabled = false; }
  });
}

function deleteSub(id, btn) {
  if (!confirm('Remove this subscription? The follower will stop copying immediately.')) return;
  btn.disabled = true;
  ajax({ _ajax:1, action:'delete_sub', id:id, _csrf:csrf }, r => {
    if (r.ok) btn.closest('tr').remove();
    else { alert(r.msg || 'Failed'); btn.disabled = false; }
  });
}

// Subscribe form submit
document.getElementById('form-subscribe').addEventListener('submit', function(e) {
  e.preventDefault();
  const fd = new FormData(this);
  // Handle checkboxes (unchecked = 0)
  if (!this.querySelector('[name=copySLTP]').checked) fd.set('copySLTP', '0');
  if (!this.querySelector('[name=reverse]').checked) fd.set('reverse', '0');
  const btn = this.querySelector('[type=submit]');
  btn.disabled = true;
  const msgBox = document.getElementById('subscribe-msg');
  fetch('copy_trading', { method:'POST', body:fd })
    .then(r=>r.json()).then(r => {
      msgBox.style.display = 'block';
      msgBox.className = r.ok ? 'alert alert-success' : 'alert alert-danger';
      msgBox.innerHTML = (r.ok ? '✔ ' : '✘ ') + (r.msg || (r.ok ? 'Subscription created!' : 'Failed'));
      btn.disabled = false;
      if (r.ok) setTimeout(() => location.reload(), 1200);
    }).catch(e => { btn.disabled = false; msgBox.style.display='block'; msgBox.className='alert alert-danger'; msgBox.textContent='Error: '+e.message; });
});

// Filter
function filterSubs() {
  const q      = document.getElementById('search-subs').value.toLowerCase();
  const master = document.getElementById('filter-master').value;
  const status = document.getElementById('filter-status').value;
  document.querySelectorAll('#subs-tbody tr').forEach(tr => {
    const txt  = tr.textContent.toLowerCase();
    const mval = tr.dataset.master;
    const sval = tr.dataset.status;
    const ok = (!q || txt.includes(q)) && (!master || mval === master) && (!status || sval === status);
    tr.style.display = ok ? '' : 'none';
  });
}

// ── Tab switcher ──────────────────────────────────────────────────────────────
function showTab(t) {
  ['subs','masters','payouts','group_ops','profit_tools','slaves'].forEach(id => {
    const panel = document.getElementById('tab-'+id);
    if (panel) panel.style.display = id===t ? '' : 'none';
    const b = document.getElementById('tb-'+id);
    if (b) {
      b.style.borderBottomColor = id===t ? 'var(--acc)' : 'transparent';
      b.style.color = id===t ? 'var(--fg)' : 'var(--fg2)';
      b.style.fontWeight = id===t ? '600' : '400';
    }
  });
}

// ── Master management ─────────────────────────────────────────────────────────
function syncEarnings(id, name, btn) {
  if (!confirm('Sync earnings from MT5 for ' + name + '?')) return;
  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Syncing…';
  const fd = new FormData();
  fd.append('master_id', id);
  fd.append('_csrf', csrf);
  fetch('ajax_sync_master_earnings', {method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      alert(d.msg || (d.ok ? 'Synced' : 'Failed'));
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Sync';
      if (d.ok) location.reload();
    })
    .catch(e => { alert(e.message); btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-rotate"></i> Sync'; });
}

function editMaster(data) {
  document.getElementById('em-id').value     = data.id;
  document.getElementById('em-name').value   = data.name || '';
  document.getElementById('em-fee').value    = data.fee;
  document.getElementById('em-mgmt').value   = data.mgmt;
  document.getElementById('em-status').value = data.status;
  document.getElementById('em-bio').value    = data.bio || '';
  document.getElementById('modal-edit-master').classList.add('open');
}

function removeMaster(id, name, btn) {
  if (!confirm('Remove ' + name + ' as a copy trading master? Earnings history will be kept.')) return;
  btn.disabled = true;
  ajax({_ajax:1, action:'remove_master', id:id}, r => {
    if (r.ok) btn.closest('tr').remove();
    else { alert(r.msg||'Failed'); btn.disabled=false; }
  });
}

function openApprove(id, amount, mt5) {
  document.getElementById('ap-id').value = id;
  document.getElementById('ap-amount').textContent = '$' + amount.toFixed(2);
  document.getElementById('ap-mt5').textContent    = 'MT5 #' + mt5;
  document.getElementById('approve-notes').value   = '';
  document.getElementById('approve-msg').style.display = 'none';
  document.getElementById('modal-approve-payout').classList.add('open');
}

function openReject(id) {
  document.getElementById('rp-id').value = id;
  document.getElementById('reject-msg').style.display = 'none';
  document.getElementById('modal-reject-payout').classList.add('open');
}

function bindModalForm(formId, msgId, successCb) {
  document.getElementById(formId).addEventListener('submit', function(e) {
    e.preventDefault();
    const fd  = new FormData(this);
    const btn = this.querySelector('[type=submit]');
    const msg = document.getElementById(msgId);
    btn.disabled = true;
    fetch('copy_trading',{method:'POST',body:fd})
      .then(r=>r.json())
      .then(r=>{
        msg.style.display='block';
        msg.className = r.ok ? 'alert alert-success' : 'alert alert-danger';
        msg.textContent = r.msg || (r.ok ? 'Done' : 'Failed');
        btn.disabled = false;
        if (r.ok && successCb) successCb(r);
      })
      .catch(err=>{ msg.style.display='block'; msg.className='alert alert-danger'; msg.textContent=err.message; btn.disabled=false; });
  });
}

// ── Group Operations ────────────────────────────────────────────────────────
// Holds pending operation state for the confirmation modal
window._gocState = {};

function bulkGroupAction(type) {
  const isAdd  = type === 'subscribe';
  const master = document.getElementById(isAdd ? 'go-master-add' : 'go-master-remove').value;
  const group  = document.getElementById(isAdd ? 'go-group-add'  : 'go-group-remove').value;
  const msgEl  = document.getElementById(isAdd ? 'go-add-msg'    : 'go-rm-msg');
  if (!master || !group) {
    msgEl.style.display='block'; msgEl.className='alert alert-warning';
    msgEl.textContent = 'Please select both a master and a group.'; return;
  }
  // Show loading in the card while fetching preview
  msgEl.style.display='block'; msgEl.className='alert alert-info';
  msgEl.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Loading accounts in group…';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','preview_group_accounts');
  fd.append('masterLogin', master);
  fd.append('mt5_group', group);
  fd.append('type', type);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(data => {
      msgEl.style.display='none';
      if (!data.ok) {
        msgEl.style.display='block'; msgEl.className='alert alert-danger';
        msgEl.textContent = data.msg || 'Failed to load accounts'; return;
      }
      // Debug: log what came back
      if (data._debug) console.log('[Group Ops debug]', data._debug);
      // Store state for later execution
      window._gocState = {
        type, master, group,
        accounts: data.accounts || [],
        _debug:        data._debug || null,
        copyMode:      isAdd ? document.getElementById('go-mode').value  : null,
        lotMultiplier: isAdd ? document.getElementById('go-mult').value  : null,
        msgEl,
      };
      gocOpenModal(data.accounts || [], type, group, master);
    })
    .catch(e => {
      msgEl.style.display='block'; msgEl.className='alert alert-danger';
      msgEl.textContent='Error: '+e.message;
    });
}

function gocOpenModal(accounts, type, group, master) {
  const isAdd    = type === 'subscribe';
  const titleEl  = document.getElementById('goc-title');
  const summEl   = document.getElementById('goc-summary');
  const tbody    = document.getElementById('goc-tbody');
  const emptyDiv = document.getElementById('goc-empty');
  const emptyMsg = document.getElementById('goc-empty-msg');
  const table    = document.getElementById('goc-table');
  const confirmBtn = document.getElementById('goc-confirm-btn');
  const btnLabel = document.getElementById('goc-btn-label');
  const procMsg  = document.getElementById('goc-proceed-msg');
  procMsg.style.display = 'none';

  // Title
  titleEl.innerHTML = isAdd
    ? '<i class="fa-solid fa-user-plus" style="color:#22c55e"></i> Confirm: Subscribe Group "' + escHtml(group) + '" to Master #' + escHtml(master)
    : '<i class="fa-solid fa-user-minus" style="color:#ef4444"></i> Confirm: Remove Group "' + escHtml(group) + '" from Master #' + escHtml(master);

  // Summary bar
  summEl.innerHTML = isAdd
    ? `<i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> &nbsp;The accounts listed below will be <strong>subscribed as followers</strong> to master <strong>#${escHtml(master)}</strong>. Deselect any accounts you want to skip.`
    : `<i class="fa-solid fa-triangle-exclamation" style="color:#ef4444"></i> &nbsp;The accounts listed below are <strong>currently subscribed</strong> to master <strong>#${escHtml(master)}</strong> and will be <strong>removed</strong>. Deselect any accounts to keep.`;

  // Button style
  confirmBtn.className = 'btn ' + (isAdd ? 'btn-primary' : 'btn-danger');
  btnLabel.textContent = isAdd ? 'Subscribe All Selected' : 'Remove All Selected';

  // Select-all reset
  document.getElementById('goc-select-all').checked = true;

  if (!accounts.length) {
    table.style.display     = 'none';
    emptyDiv.style.display  = '';
    emptyMsg.textContent    = isAdd
      ? 'No MT5 accounts found in group "' + group + '". Ensure the Manager API is reachable and the group name is correct.'
      : 'No accounts from group "' + group + '" are currently subscribed to this master.';
    if (isAdd && window._gocState && window._gocState._debug) {
      const d = window._gocState._debug;
      const hint = document.createElement('pre');
      hint.style.cssText = 'font-size:10px;margin-top:8px;text-align:left;background:var(--glass);border:1px solid var(--bor);border-radius:6px;padding:8px;color:var(--muted);overflow:auto;max-height:150px';
      hint.textContent = JSON.stringify(d, null, 2);
      emptyDiv.appendChild(hint);
    }
    confirmBtn.disabled = true;
  } else {
    table.style.display     = '';
    emptyDiv.style.display  = 'none';
    confirmBtn.disabled     = false;
    tbody.innerHTML = accounts.map((a, i) => `
      <tr>
        <td><input type="checkbox" class="goc-cb" data-idx="${i}" checked onchange="gocUpdateCount()"></td>
        <td><code style="font-size:12px">#${escHtml(String(a.login))}</code></td>
        <td style="font-weight:600">${escHtml(a.name || '—')}</td>
        <td style="font-size:11px;color:var(--muted)">${escHtml(a.email || '—')}</td>
        <td>${a.isCrm
          ? '<span style="font-size:10px;font-weight:600;color:#22c55e;background:rgba(34,197,94,0.1);border:1px solid rgba(34,197,94,0.25);padding:2px 7px;border-radius:5px"><i class=\"fa-solid fa-user-check\"></i> CRM</span>'
          : '<span style="font-size:10px;font-weight:600;color:#f59e0b;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.25);padding:2px 7px;border-radius:5px"><i class=\"fa-solid fa-server\"></i> MT5 Only</span>'
        }</td>
      </tr>`).join('');
  }

  gocUpdateCount();
  document.getElementById('modal-group-confirm').classList.add('open');
}

function testGroupApi(side) {
  const group = document.getElementById(side === 'add' ? 'go-group-add' : 'go-group-remove').value;
  const dbgEl = document.getElementById('go-' + side + '-debug');
  if (!group) { alert('Select a group first.'); return; }
  dbgEl.style.display = '';
  dbgEl.textContent = '⏳ Probing API endpoints…';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','debug_group_api');
  fd.append('mt5_group', group);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      dbgEl.textContent = JSON.stringify(d, null, 2);
    })
    .catch(e => { dbgEl.textContent = 'Error: ' + e.message; });
}

function gocUpdateCount() {
  const checked = document.querySelectorAll('.goc-cb:checked').length;
  const total   = document.querySelectorAll('.goc-cb').length;
  const lbl     = document.getElementById('goc-count-label');
  const btn     = document.getElementById('goc-confirm-btn');
  lbl.textContent = checked + ' of ' + total + ' account(s) selected';
  btn.disabled = (checked === 0);
  document.getElementById('goc-select-all').checked = (checked === total && total > 0);
}

function gocExecute() {
  const st      = window._gocState;
  if (!st || !st.type) return;
  const isAdd   = st.type === 'subscribe';
  // Collect only selected logins
  const selLogins = [];
  document.querySelectorAll('.goc-cb:checked').forEach(cb => {
    const idx = parseInt(cb.dataset.idx);
    if (st.accounts[idx]) selLogins.push(st.accounts[idx].login);
  });
  if (!selLogins.length) return;
  const btn    = document.getElementById('goc-confirm-btn');
  const procMsg= document.getElementById('goc-proceed-msg');
  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Processing…';
  procMsg.style.display = 'none';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action', isAdd ? 'bulk_subscribe_group' : 'bulk_remove_group');
  fd.append('masterLogin', st.master);
  fd.append('mt5_group', st.group);
  // Pass the selected logins as an explicit override
  selLogins.forEach(l => fd.append('selected_logins[]', l));
  if (isAdd) {
    fd.append('copyMode', st.copyMode || 'ratio');
    fd.append('lotMultiplier', st.lotMultiplier || '1');
  }
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-check"></i> <span id="goc-btn-label">' + (isAdd ? 'Subscribe All Selected' : 'Remove All Selected') + '</span>';
      procMsg.style.display = 'block';
      procMsg.className = d.ok ? 'alert alert-success' : 'alert alert-danger';
      procMsg.textContent = d.msg || (d.ok ? 'Done' : 'Failed');
      if (d.ok) {
        // Also update the source card message and close modal after short delay
        if (st.msgEl) {
          st.msgEl.style.display='block';
          st.msgEl.className='alert alert-success';
          st.msgEl.textContent = d.msg || 'Done';
        }
        setTimeout(() => document.getElementById('modal-group-confirm').classList.remove('open'), 1800);
      }
    })
    .catch(e => {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-check"></i> Confirm';
      procMsg.style.display='block'; procMsg.className='alert alert-danger';
      procMsg.textContent='Error: '+e.message;
    });
}

// ── Profit Tools ─────────────────────────────────────────────────────────────
let ptData = [];
function calcProfits() {
  const master = document.getElementById('pt-master').value;
  const from   = document.getElementById('pt-from').value;
  const to     = document.getElementById('pt-to').value;
  if (!master || !from) { alert('Please select a master and a start date.'); return; }
  const btn = document.getElementById('pt-calc-btn');
  btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Calculating…';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','calc_slave_profits');
  fd.append('masterLogin',master); fd.append('date_from',from); fd.append('date_to',to);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{
      btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-calculator"></i> Calculate';
      if (!d.ok) { alert(d.msg||'Failed'); return; }
      ptData = d.results||[];
      renderProfitTable(ptData);
      document.getElementById('pt-results').style.display='';
    })
    .catch(e=>{ btn.disabled=false; alert('Error: '+e.message); });
}
function renderProfitTable(rows) {
  const total = rows.reduce((s,r)=>s+r.profit,0);
  document.getElementById('pt-total-label').textContent =
    'Total Profit: $'+total.toFixed(2)+' across '+rows.length+' slave(s)';
  document.getElementById('pt-tbody').innerHTML = rows.map((r,i)=>`
    <tr>
      <td><input type="checkbox" class="pt-cb" data-idx="${i}" checked></td>
      <td>
        ${r.name?escHtml(r.name):'<span style="color:var(--muted)">Unknown</span>'}
        ${r.email?'<div style="font-size:11px;color:var(--muted)">'+escHtml(r.email)+'</div>':''}
      </td>
      <td><code style="font-size:11px">#${r.followerLogin}</code></td>
      <td style="font-weight:600;color:${r.profit>=0?'var(--green)':'var(--red)'}">$${r.profit.toFixed(2)}</td>
      <td><input type="number" class="form-control pt-amount" id="pt-amt-${i}" style="width:110px"
        value="${Math.max(0,r.profit).toFixed(2)}" min="0" step="0.01"></td>
    </tr>
  `).join('');
}
function escHtml(s) {
  return (s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function toggleSelectAll_pt(v) {
  document.querySelectorAll('.pt-cb').forEach(c=>c.checked=v);
  document.getElementById('pt-hdr-cb').checked=v;
}
function applyDeductions() {
  const master = document.getElementById('pt-master').value;
  const from   = document.getElementById('pt-from').value;
  const notes  = document.getElementById('pt-notes').value;
  const sel    = [];
  document.querySelectorAll('.pt-cb:checked').forEach(cb=>{
    const idx = parseInt(cb.dataset.idx);
    const amt = parseFloat(document.getElementById('pt-amt-'+idx)?.value||0);
    if (ptData[idx] && amt>0) sel.push({login:ptData[idx].followerLogin,amount:amt});
  });
  if (!sel.length) { alert('No accounts selected or all deduct amounts are 0.'); return; }
  const total = sel.reduce((s,r)=>s+r.amount,0);
  if (!confirm('Apply deductions totaling $'+total.toFixed(2)+' from '+sel.length+' account(s)?\n\nThis will immediately withdraw funds from MT5 accounts.')) return;
  const btn=document.getElementById('pt-apply-btn'), msgEl=document.getElementById('pt-apply-msg');
  btn.disabled=true;
  const fd=new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','apply_slave_deductions');
  fd.append('masterLogin',master); fd.append('date_from',from); fd.append('notes',notes);
  sel.forEach(s=>{ fd.append('logins[]',s.login); fd.append('amounts[]',s.amount); });
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{
      btn.disabled=false;
      msgEl.style.display='block';
      msgEl.className=d.ok?'alert alert-success':'alert alert-danger';
      msgEl.textContent=d.msg||(d.ok?'Deductions applied!':'Failed');
      if (d.ok) setTimeout(()=>location.reload(),1800);
    })
    .catch(e=>{ btn.disabled=false; alert('Error: '+e.message); });
}
function revertDeduction(id, btn) {
  if (!confirm('Revert this deduction? Funds will be refunded to the MT5 account.')) return;
  btn.disabled=true;
  const fd=new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','revert_deduction'); fd.append('deduction_id',id);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{
      if (d.ok) {
        const row=document.getElementById('ded-row-'+id);
        if (row) row.style.opacity='0.5';
        btn.innerHTML='Reverted'; btn.disabled=true;
      } else { alert(d.msg||'Failed'); btn.disabled=false; }
    })
    .catch(e=>{ alert(e.message); btn.disabled=false; });
}

// ── Slave management ─────────────────────────────────────────────────────────
window._allSubs       = <?= json_encode(array_values($subscriptions), JSON_HEX_TAG|JSON_HEX_AMP) ?>;
window._loginToClient = <?= json_encode($_loginToClientJs, JSON_HEX_TAG|JSON_HEX_AMP) ?>;

function renderSlaves() {
  const sel   = document.getElementById('slave-master-sel');
  const ml    = parseInt(sel.value) || 0;
  const btn   = document.getElementById('btn-add-slave');
  const emp   = document.getElementById('slaves-empty');
  const wrap  = document.getElementById('slaves-table-wrap');
  const tbody = document.getElementById('slaves-tbody');
  if (!ml) {
    btn.style.display  = 'none';
    emp.innerHTML = '<i class="fa-solid fa-circle-info" style="font-size:28px;display:block;margin-bottom:8px;color:var(--muted)"></i>Select a master above to view their slave accounts';
    emp.style.display  = '';
    wrap.style.display = 'none';
    return;
  }
  btn.style.display = '';
  emp.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="font-size:22px;display:block;margin-bottom:8px"></i> Loading subscriptions…';
  emp.style.display  = '';
  wrap.style.display = 'none';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','get_master_subs'); fd.append('master_login', ml);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(data => {
      if (!data.ok) {
        emp.innerHTML = '<i class="fa-solid fa-triangle-exclamation" style="font-size:22px;display:block;margin-bottom:8px;color:var(--red)"></i>' + escHtml(data.msg||'Failed to load subscriptions');
        emp.style.display  = '';
        wrap.style.display = 'none';
        return;
      }
      const subs = data.subscriptions || [];
      // Keep _allSubs in sync for removeSlave's local state update
      window._allSubs = (window._allSubs||[]).filter(s=>parseInt(s.masterLogin||s.master_login)!==ml).concat(subs);
      if (!subs.length) {
        emp.innerHTML = '<i class="fa-solid fa-circle-info" style="font-size:28px;display:block;margin-bottom:8px;color:var(--muted)"></i>No slaves found for this master. Click <strong>Add Slave</strong> to subscribe an account.';
        emp.style.display  = '';
        wrap.style.display = 'none';
        return;
      }
      emp.style.display  = 'none';
      wrap.style.display = '';
      tbody.innerHTML = subs.map(s => {
        const fl      = parseInt(s.followerLogin || s.follower_login) || 0;
        const cli     = window._loginToClient[fl] || {};
        const nm      = s.followerName || s.follower_name || cli.name || '';
        const em      = cli.email || '';
        const mode    = s.copyMode || s.copy_mode || '-';
        const mult    = s.lotMultiplier != null ? parseFloat(s.lotMultiplier||s.lot_multiplier||1).toFixed(2) : '-';
        const aFee    = s.adminFeePercent != null ? parseFloat(s.adminFeePercent||s.admin_fee_percent||0).toFixed(1)+'%' : '-';
        const iFee    = s.instantFeePercent != null ? parseFloat(s.instantFeePercent||s.instant_fee_percent||0).toFixed(1)+'%' : '-';
        const active  = s.isActive ?? s.is_active ?? false;
        const created = s.createdAt || s.created_at || '';
        const id      = s.id || '';
        const copied  = s.copiedTrades ?? s.copied_trades ?? s.totalCopied ?? null;
        const failed  = parseInt(s.failedTrades ?? s.failed_trades ?? s.totalFailed ?? 0);
        const copiedCell = copied !== null
          ? `<span style="color:#22c55e;font-weight:600">${copied}</span>${failed>0?` <span style="color:#ef4444;margin-left:4px"><i class="fa-solid fa-triangle-exclamation" style="font-size:10px"></i> ${failed}</span>`:''}`
          : `<span style="color:var(--muted);font-size:11px">—</span>`;
        return `<tr id="srow-${escHtml(String(id))}">
          <td><code style="font-size:12px">#${escHtml(String(fl))}</code></td>
          <td>
            ${nm?('<div style="font-weight:600">'+escHtml(nm)+'</div>'):'<span style="color:var(--muted)">Unknown</span>'}
            ${em?'<div style="font-size:11px;color:var(--muted)">'+escHtml(em)+'</div>':''}
          </td>
          <td><span style="text-transform:capitalize;font-size:12px">${escHtml(mode)}</span></td>
          <td style="font-size:12px">×${escHtml(mult)}</td>
          <td style="font-size:12px">Admin: ${escHtml(aFee)}<br>Instant: ${escHtml(iFee)}</td>
          <td style="font-size:12px">${copiedCell}</td>
          <td><span class="badge badge-${active?'active':'warning'}">${active?'Active':'Paused'}</span></td>
          <td style="font-size:11px;white-space:nowrap">${created?new Date(created).toLocaleDateString():'-'}</td>
          <td style="white-space:nowrap;display:flex;gap:4px">
            <button class="btn btn-xs ${active?'btn-warning':'btn-primary'}" onclick="slaveSubAction('${active?'pause_sub':'resume_sub'}',${escHtml(JSON.stringify(id))},this)" title="${active?'Pause':'Resume'}">
              <i class="fa-solid fa-${active?'pause':'play'}"></i>
            </button>
            <button class="btn btn-xs btn-outline" onclick="viewSlaveHistory(${fl},${escHtml(JSON.stringify(nm))})" title="View copy trade history">
              <i class="fa-solid fa-chart-line"></i>
            </button>
            <button class="btn btn-xs btn-danger" onclick="removeSlave(${escHtml(JSON.stringify(id))},this)" title="Remove">
              <i class="fa-solid fa-user-minus"></i>
            </button>
          </td>
        </tr>`;
      }).join('');
    })
    .catch(e => {
      emp.innerHTML = '<i class="fa-solid fa-triangle-exclamation" style="font-size:22px;display:block;margin-bottom:8px;color:var(--red)"></i>Error: ' + escHtml(e.message);
      emp.style.display = ''; wrap.style.display = 'none';
    });
}

function removeSlave(id, btn) {
  if (!confirm('Remove this slave subscription? The follower will stop copying the master.')) return;
  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','delete_sub'); fd.append('id',id);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      if (d.ok) {
        window._allSubs = (window._allSubs||[]).filter(s=>String(s.id)!==String(id));
        const row = document.getElementById('srow-'+id);
        if (row) row.remove();
        // If no rows left, refresh the full slave view
        if (!document.querySelector('#slaves-tbody tr')) renderSlaves();
      } else { alert(d.msg||'Failed'); btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-user-minus"></i> Remove'; }
    })
    .catch(e=>{ alert(e.message); btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-user-minus"></i> Remove'; });
}

function openAddSlaveModal(masterLoginOverride, panelMasterId, panelMt5Login) {
  const ml = masterLoginOverride || document.getElementById('slave-master-sel').value;
  document.getElementById('add-slave-master-login').value = ml;
  document.getElementById('add-slave-follower').value = '';
  document.getElementById('add-slave-name').value = '';
  document.getElementById('add-slave-msg').style.display = 'none';
  window._addSlavePanelCtx = (panelMasterId && panelMt5Login)
    ? { masterId: panelMasterId, mt5Login: panelMt5Login } : null;
  document.getElementById('modal-add-slave').classList.add('open');
}

// Pause/resume a slave subscription without reloading the page
function slaveSubAction(act, id, btn) {
  btn.disabled = true;
  const origHtml = btn.innerHTML;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action', act); fd.append('id', id);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      if (d.ok) renderSlaves();
      else { alert(d.msg||'Failed'); btn.disabled=false; btn.innerHTML=origHtml; }
    })
    .catch(e => { alert(e.message); btn.disabled=false; btn.innerHTML=origHtml; });
}

// View trade copy history for a slave account
function viewSlaveHistory(followerLogin, followerName) {
  document.getElementById('sh-login-display').textContent = '#' + followerLogin;
  document.getElementById('sh-name-display').textContent  = followerName ? ' — ' + followerName : '';
  document.getElementById('sh-follower-login-val').value  = followerLogin;
  document.getElementById('sh-tbody').innerHTML =
    '<tr><td colspan="7" style="text-align:center"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</td></tr>';
  document.getElementById('modal-slave-history').classList.add('open');
  fetchSlaveDeals(followerLogin);
}

function fetchSlaveDeals(loginOverride) {
  const login = loginOverride || document.getElementById('sh-follower-login-val').value;
  const from  = document.getElementById('sh-from').value;
  const to    = document.getElementById('sh-to').value;
  const tbody = document.getElementById('sh-tbody');
  const summEl = document.getElementById('sh-summary');
  tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:20px"><i class="fa-solid fa-spinner fa-spin"></i> Fetching deals from MT5…</td></tr>';
  summEl.style.display = 'none';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','get_slave_deals');
  fd.append('follower_login', login); fd.append('date_from', from); fd.append('date_to', to);
  fetch('copy_trading',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d => {
      if (!d.ok) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--red);padding:20px">'+escHtml(d.msg||'Failed')+'</td></tr>';
        return;
      }
      const deals = d.deals || [];
      if (!deals.length) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px"><i class="fa-solid fa-circle-info" style="display:block;font-size:24px;margin-bottom:8px"></i>No deals found in this period</td></tr>';
        return;
      }
      // Summary stats
      const totalProfit = deals.reduce((s,d)=>s+parseFloat(d.profit||0),0);
      const winners = deals.filter(d=>parseFloat(d.profit||0)>0).length;
      const losers  = deals.filter(d=>parseFloat(d.profit||0)<0).length;
      summEl.innerHTML = `
        <div style="display:flex;gap:16px;flex-wrap:wrap;font-size:13px">
          <span><strong>${deals.length}</strong> deals</span>
          <span style="color:#22c55e"><i class="fa-solid fa-arrow-trend-up"></i> <strong>${winners}</strong> profitable</span>
          <span style="color:#ef4444"><i class="fa-solid fa-arrow-trend-down"></i> <strong>${losers}</strong> losing</span>
          <span>Net P&amp;L: <strong style="color:${totalProfit>=0?'#22c55e':'#ef4444'}">${totalProfit>=0?'+':''}$${totalProfit.toFixed(2)}</strong></span>
        </div>`;
      summEl.style.display = '';
      tbody.innerHTML = deals.map(deal => {
        const profit  = parseFloat(deal.profit || 0);
        const vol     = parseFloat(deal.volume || deal.lots || 0);
        const timeRaw = deal.time || deal.closeTime || deal.openTime || deal.datetime || '';
        const timeStr = timeRaw ? (typeof timeRaw==='number' ? new Date(timeRaw*1000) : new Date(timeRaw)).toLocaleString() : '—';
        const type    = (deal.type || deal.action || deal.direction || '').toString();
        const typeColor = /buy|long/i.test(type)?'#22c55e':/sell|short/i.test(type)?'#ef4444':'var(--fg)';
        // Comment often contains 'copy' for copy-traded deals
        const comment = deal.comment || deal.Comment || '';
        const isCopy  = /copy|slave|follow/i.test(comment);
        return `<tr>
          <td style="font-size:11px;font-family:monospace;color:var(--muted)">${escHtml(String(deal.ticket||deal.id||deal.dealId||'—'))}</td>
          <td><strong>${escHtml(deal.symbol||'—')}</strong></td>
          <td style="color:${typeColor};font-size:12px;font-weight:600">${escHtml(type||'—')}</td>
          <td style="font-size:12px">${vol>0?vol.toFixed(2):'—'}</td>
          <td style="font-weight:600;color:${profit>=0?'#22c55e':'#ef4444'}">${profit>=0?'+':''}$${profit.toFixed(2)}</td>
          <td style="font-size:11px;color:var(--muted)">${isCopy?'<span title="'+escHtml(comment)+'" style="color:#22c55e"><i class="fa-solid fa-check"></i> Copied</span>':'<span style="color:var(--muted);font-size:10px">'+escHtml(comment.substring(0,30))+'</span>'}</td>
          <td style="font-size:11px;color:var(--muted);white-space:nowrap">${escHtml(timeStr)}</td>
        </tr>`;
      }).join('');
    })
    .catch(e => {
      tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--red);padding:16px">Error: '+escHtml(e.message)+'</td></tr>';
    });
}

// Bind modal forms after DOM is fully parsed (modal HTML appears after this script block)
document.addEventListener('DOMContentLoaded', function() {
  bindModalForm('form-register-master','reg-master-msg', () => setTimeout(()=>location.reload(),1200));
  bindModalForm('form-edit-master',    'edit-master-msg', () => setTimeout(()=>location.reload(),1200));
  bindModalForm('form-approve-payout', 'approve-msg', () => setTimeout(()=>{ document.getElementById('modal-approve-payout').classList.remove('open'); location.reload(); },1200));
  bindModalForm('form-reject-payout',  'reject-msg',  () => setTimeout(()=>{ document.getElementById('modal-reject-payout').classList.remove('open');  location.reload(); },1200));
  bindModalForm('form-add-slave', 'add-slave-msg', r => {
    setTimeout(() => {
      document.getElementById('modal-add-slave').classList.remove('open');
      renderSlaves();
      if (window._addSlavePanelCtx) {
        const ctx = window._addSlavePanelCtx;
        window._addSlavePanelCtx = null;
        loadMasterSlaves(ctx.masterId, ctx.mt5Login, 1, false);
      }
    }, 1000);
  });
});

// ── Master expand panel (Slaves inline below each master row) ─────────────────
window._msPanelState = {};

function toggleMasterExpand(masterId, mt5Login) {
  const row  = document.getElementById('mexp-' + masterId);
  const icon = document.getElementById('exp-icon-' + masterId);
  if (!row) return;
  const isOpen = row.style.display !== 'none';
  if (isOpen) {
    row.style.display = 'none';
    if (icon) { icon.className = 'fa-solid fa-chevron-down'; }
    return;
  }
  row.style.display = '';
  if (icon) { icon.className = 'fa-solid fa-chevron-up'; }
  // Load on first open or if not yet loaded
  const state = window._msPanelState[masterId];
  if (!state || !state.loaded) {
    loadMasterSlaves(masterId, mt5Login, 1, false);
  }
}

function loadMasterSlaves(masterId, mt5Login, page, inclPos) {
  const panel = document.getElementById('mepanel-' + masterId);
  if (!panel) return;
  window._msPanelState[masterId] = { loaded: false, page, inclPos, mt5Login };
  panel.innerHTML = '<div style="padding:22px;text-align:center;color:var(--muted)"><i class="fa-solid fa-spinner fa-spin" style="font-size:20px;display:block;margin-bottom:8px"></i>' +
    (inclPos ? 'Loading slaves &amp; checking live trades…' : 'Loading slaves…') + '</div>';
  const fd = new FormData();
  fd.append('_ajax', '1');
  fd.append('_csrf', csrf);
  fd.append('action', 'get_master_slaves_paged');
  fd.append('master_login', mt5Login);
  fd.append('page', page);
  fd.append('per_page', '10');
  if (inclPos) fd.append('include_positions', '1');
  fetch('copy_trading', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
      window._msPanelState[masterId] = { loaded: true, page: data.page, totalPages: data.totalPages, inclPos, mt5Login, data };
      renderMasterSlavesPanel(masterId, mt5Login, data, inclPos);
    })
    .catch(e => {
      panel.innerHTML = '<div style="padding:16px;color:var(--red)"><i class="fa-solid fa-triangle-exclamation"></i> Error: ' + escHtml(e.message) + '</div>';
    });
}

function renderMasterSlavesPanel(masterId, mt5Login, data, inclPos) {
  const panel = document.getElementById('mepanel-' + masterId);
  if (!panel) return;

  const subs       = data.subs || [];
  const mPos       = data.masterPositions || [];
  const total      = data.total || 0;
  const page       = data.page || 1;
  const totalPages = data.totalPages || 1;

  // ── Master open positions bar ───────────────────────────────────────────
  let mPosHtml;
  if (mPos.length) {
    mPosHtml = mPos.map(p => {
      const sym   = escHtml(p.symbol || '—');
      const dir   = (p.type || p.direction || p.action || '').toString().toLowerCase();
      const isBuy = /buy|long|^0$/.test(dir);
      const lots  = (() => {
        const v = parseFloat(p.volume || p.lots || 0);
        return v > 1000 ? (v / 10000).toFixed(2) : v.toFixed(2);
      })();
      const pnl   = parseFloat(p.profit || p.Profit || 0);
      const col   = isBuy ? '#22c55e' : '#ef4444';
      const bg    = isBuy ? 'rgba(34,197,94,0.1)' : 'rgba(239,68,68,0.1)';
      const bdr   = isBuy ? 'rgba(34,197,94,0.3)' : 'rgba(239,68,68,0.3)';
      return `<span style="display:inline-flex;align-items:center;gap:4px;background:${bg};border:1px solid ${bdr};border-radius:6px;padding:3px 9px;font-size:11px;font-weight:600;color:${col};margin:2px">
        ${sym}&nbsp;<span>${isBuy ? '↑ BUY' : '↓ SELL'}</span>
        <span style="color:var(--muted);font-weight:400">${lots}L</span>
        ${!isNaN(pnl) ? `<span style="color:${pnl >= 0 ? '#22c55e' : '#ef4444'}">${pnl >= 0 ? '+' : ''}$${pnl.toFixed(2)}</span>` : ''}
      </span>`;
    }).join('');
  } else {
    mPosHtml = '<span style="color:var(--muted);font-size:12px;font-style:italic">No open trades right now</span>';
  }

  // ── Pagination controls ─────────────────────────────────────────────────
  let pagHtml = '';
  if (totalPages > 1) {
    pagHtml = `
      <button class="btn btn-xs btn-outline" onclick="masterSlavePaginate(${masterId},${mt5Login},${page - 1},${inclPos})" ${page <= 1 ? 'disabled' : ''}>← Prev</button>
      <span style="font-size:12px;color:var(--muted);padding:0 6px">Page ${page} / ${totalPages}</span>
      <button class="btn btn-xs btn-outline" onclick="masterSlavePaginate(${masterId},${mt5Login},${page + 1},${inclPos})" ${page >= totalPages ? 'disabled' : ''}>Next →</button>`;
  }

  const hasMissedData  = inclPos && mPos.length > 0;
  const anyMissed      = hasMissedData && subs.some(s => (s._missingCount || 0) > 0);

  // ── Table rows ──────────────────────────────────────────────────────────
  const rowsHtml = subs.map(sub => {
    const fl      = parseInt(sub.followerLogin || sub.follower_login) || 0;
    const nm      = sub._crmName || sub.followerName || sub.follower_name || '';
    const em      = sub._crmEmail || '';
    const crmId   = sub._crmId || 0;
    const regDate = sub._regDate || '';
    const totDep  = sub._totalDeposit  != null ? parseFloat(sub._totalDeposit)  : null;
    const totWit  = sub._totalWithdrawal != null ? parseFloat(sub._totalWithdrawal) : null;
    const liveEq  = sub._equity  != null ? parseFloat(sub._equity)  : null;
    const liveBal = sub._balance != null ? parseFloat(sub._balance) : null;
    const mode    = escHtml(sub.copyMode || sub.copy_mode || '—');
    const mult    = sub.lotMultiplier != null ? parseFloat(sub.lotMultiplier || 1).toFixed(2) : '1.00';
    const fLots   = parseFloat(sub.fixedLots || sub.fixed_lots || 0);
    const active  = sub.isActive ?? sub.is_active ?? false;
    const created = sub.createdAt || sub.created_at || '';
    const id      = sub.id || '';
    const missing = sub._missingSyms || [];
    const isMissed = inclPos && missing.length > 0;

    const aFee = parseFloat(sub.adminFeePercent || sub.admin_fee_percent || 0);
    const iFee = parseFloat(sub.instantFeePercent || sub.instant_fee_percent || 0);
    const feeTxt = (aFee > 0 || iFee > 0)
      ? [(aFee > 0 ? 'A:' + aFee + '%' : ''), (iFee > 0 ? 'I:' + iFee + '%' : '')].filter(Boolean).join(' ')
      : '<span style="color:var(--muted)">—</span>';

    let posCell = '', missedCell = '';
    if (inclPos) {
      if (sub._positions === null) {
        posCell = '<td style="color:var(--muted);font-size:11px">—</td>';
      } else {
        const posItems = (sub._positions || []).map(p => {
          const ps  = escHtml(p.symbol || '');
          const pd  = (p.type || p.direction || p.action || '').toString().toLowerCase();
          const isB = /buy|long|^0$/.test(pd);
          return `<span style="font-size:10px;font-weight:600;color:${isB ? '#22c55e' : '#ef4444'};white-space:nowrap">${ps}${isB ? '↑' : '↓'}</span>`;
        });
        posCell = `<td style="font-size:12px">${posItems.join(' ') || '<span style="color:var(--muted);font-size:11px">none</span>'}</td>`;
      }
      if (mPos.length > 0) {
        if (missing.length === 0) {
          missedCell = `<td><span class="badge badge-active" style="font-size:10px"><i class="fa-solid fa-check"></i> All copied</span></td>`;
        } else {
          missedCell = `<td><span class="badge" style="font-size:10px;background:rgba(239,68,68,0.15);color:#ef4444;border:1px solid rgba(239,68,68,0.3)" title="Missing: ${escHtml(missing.join(', '))}"><i class="fa-solid fa-triangle-exclamation"></i> Missed: ${escHtml(missing.join(', '))}</span></td>`;
        }
      } else {
        missedCell = '<td style="color:var(--muted);font-size:11px">—</td>';
      }
    }

    const rowBg = isMissed ? 'background:rgba(239,68,68,0.04)' : '';
    const lotsTxt = fLots > 0 ? `Fix: ${fLots}` : `×${mult}`;

    const eqCell = inclPos
      ? (liveEq != null
          ? `<td style="font-size:12px;font-weight:600;color:${liveEq >= 0 ? '#22c55e' : '#ef4444'}">$${liveEq.toFixed(2)}<div style="font-size:10px;color:var(--muted);font-weight:400">${liveBal != null ? 'Bal: $'+liveBal.toFixed(2) : ''}</div></td>`
          : '<td style="color:var(--muted);font-size:11px">—</td>')
      : '';

    return `<tr style="${rowBg}" data-missed="${isMissed ? '1' : '0'}">
      <td><code style="font-size:12px">#${fl}</code></td>
      <td>
        ${nm ? `<div style="font-weight:600;font-size:12px">${escHtml(nm)}</div>` : '<span style="color:var(--muted);font-size:11px">Unknown</span>'}
        ${em ? `<div style="font-size:10px;color:var(--muted)">${escHtml(em)}</div>` : ''}
        ${crmId ? `<a href="client_view.php?id=${crmId}" style="font-size:10px;color:var(--acc)">view →</a>` : ''}
      </td>
      <td style="font-size:11px;color:var(--muted);white-space:nowrap">${regDate || '—'}</td>
      <td style="font-size:12px;color:#22c55e;font-weight:600">${totDep != null ? '$'+totDep.toFixed(2) : '<span style="color:var(--muted)">—</span>'}</td>
      <td style="font-size:12px;color:#ef4444;font-weight:600">${totWit != null ? '$'+totWit.toFixed(2) : '<span style="color:var(--muted)">—</span>'}</td>
      <td style="font-size:12px;text-transform:capitalize">${mode}</td>
      <td style="font-size:12px">${escHtml(lotsTxt)}</td>
      <td style="font-size:11px">${feeTxt}</td>
      <td><span class="badge badge-${active ? 'active' : 'warning'}" style="font-size:10px">${active ? 'Active' : 'Paused'}</span></td>
      ${posCell}
      ${missedCell}
      ${eqCell}
      <td style="white-space:nowrap">
        <div style="display:flex;gap:3px">
          <button class="btn btn-xs ${active ? 'btn-warning' : 'btn-primary'}" onclick="slaveSubAction('${active ? 'pause_sub' : 'resume_sub'}',${JSON.stringify(id)},this)" title="${active ? 'Pause' : 'Resume'}">
            <i class="fa-solid fa-${active ? 'pause' : 'play'}"></i>
          </button>
          <button class="btn btn-xs btn-outline" onclick="viewSlaveHistory(${fl},${JSON.stringify(nm)})" title="View deal history">
            <i class="fa-solid fa-chart-line"></i>
          </button>
          <button class="btn btn-xs btn-danger" onclick="removeSlave(${JSON.stringify(id)},this)" title="Remove subscription">
            <i class="fa-solid fa-user-minus"></i>
          </button>
        </div>
      </td>
    </tr>`;
  }).join('');

  const thPos    = inclPos ? '<th>Open Positions</th>' : '';
  const thMissed = inclPos && mPos.length > 0 ? '<th>Missed Trades</th>' : (inclPos ? '' : '');
  const thEq     = inclPos ? '<th>Live Equity</th>' : '';

  // Auto-load master stats for the global date range (masterId IS the DB row id)
  loadMasterStats(masterId, mt5Login, masterId);

  panel.innerHTML = `
    <div id="mstats-bar-${masterId}" style="display:flex;gap:5px;flex-wrap:wrap;margin-bottom:12px">
      <div style="font-size:12px;color:var(--muted);padding:8px 0"><i class="fa-solid fa-spinner fa-spin"></i> Loading master stats…</div>
    </div>
    <div style="background:rgba(245,158,11,0.06);border:1px solid rgba(245,158,11,0.15);border-radius:10px;padding:10px 14px;margin-bottom:12px;display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap">
      <span style="font-size:12px;font-weight:600;color:#f59e0b;white-space:nowrap;margin-top:2px"><i class="fa-solid fa-chart-line"></i> Master Open Trades (${mPos.length}):</span>
      <div style="display:flex;flex-wrap:wrap;gap:4px">${mPosHtml}</div>
    </div>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px">
      <span style="font-size:12px;color:var(--muted)"><strong>${total}</strong> slave${total !== 1 ? 's' : ''}</span>
      ${pagHtml}
      <div style="margin-left:auto;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        ${hasMissedData ? `<label style="display:flex;align-items:center;gap:5px;font-size:12px;cursor:pointer;white-space:nowrap;padding:4px 8px;background:rgba(239,68,68,0.08);border:1px solid rgba(239,68,68,0.2);border-radius:6px">
          <input type="checkbox" id="missed-only-${masterId}" onchange="filterMissedOnly(${masterId},this.checked)">
          <i class="fa-solid fa-triangle-exclamation" style="color:#ef4444"></i> Show Missed Only ${anyMissed ? '<span class="nav-badge" style="background:rgba(239,68,68,0.2);color:#ef4444;font-size:10px">!</span>' : ''}
        </label>` : ''}
        <label style="display:flex;align-items:center;gap:5px;font-size:12px;cursor:pointer;white-space:nowrap;padding:4px 8px;background:var(--glass);border:1px solid var(--bor);border-radius:6px">
          <input type="checkbox" id="live-check-${masterId}" ${inclPos ? 'checked' : ''} onchange="loadMasterSlaves(${masterId},${mt5Login},${page},this.checked)">
          <i class="fa-solid fa-satellite-dish" style="color:var(--acc)"></i> Live Trade Check
        </label>
        <button class="btn btn-xs btn-outline" onclick="loadMasterSlaves(${masterId},${mt5Login},${page},${inclPos})" title="Refresh">
          <i class="fa-solid fa-rotate"></i>
        </button>
        <button class="btn btn-xs btn-primary" onclick="openAddSlaveModal(${mt5Login},${masterId},${mt5Login})" style="white-space:nowrap">
          <i class="fa-solid fa-user-plus"></i> Add Slave
        </button>
      </div>
    </div>
    ${subs.length === 0
      ? '<div style="text-align:center;padding:24px;color:var(--muted)"><i class="fa-solid fa-circle-info" style="font-size:22px;display:block;margin-bottom:8px"></i>No slaves subscribed to this master yet. Click <strong>Add Slave</strong> to subscribe an account.</div>'
      : `<div style="overflow-x:auto"><table class="data-table" id="mst-table-${masterId}" style="font-size:12px">
          <thead><tr>
            <th>Follower MT5</th><th>Name / Email</th><th>Registered</th><th>Total Deposit</th><th>Total Withdrawal</th><th>Mode</th><th>Lots/Mult</th><th>Fees</th><th>Status</th>
            ${thPos}${thMissed}${thEq}
            <th>Actions</th>
          </tr></thead>
          <tbody id="mst-tbody-${masterId}">${rowsHtml}</tbody>
        </table></div>`
    }`;
}

function masterSlavePaginate(masterId, mt5Login, page, inclPos) {
  loadMasterSlaves(masterId, mt5Login, page, inclPos);
}

function loadMasterStats(masterId, mt5Login, masterDbId) {
  const bar = document.getElementById('mstats-bar-' + masterId);
  if (!bar) return;
  const dateFrom = document.getElementById('master-stats-from')?.value || '';
  const dateTo   = document.getElementById('master-stats-to')?.value   || '';
  const fd = new FormData();
  fd.append('_ajax','1'); fd.append('_csrf',csrf);
  fd.append('action','get_master_stats');
  fd.append('master_login', mt5Login);
  fd.append('master_id', masterDbId || 0);
  if (dateFrom) fd.append('date_from', dateFrom);
  if (dateTo)   fd.append('date_to',   dateTo);
  fetch('copy_trading', { method:'POST', body:fd })
    .then(r => r.json())
    .then(d => {
      if (!d.ok) { bar.innerHTML = ''; return; }
      const fmt  = v => v != null ? '$' + parseFloat(v).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}) : '—';
      const stat = (label, val, col) => `<div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:8px 14px;min-width:130px;flex:1">
        <div style="font-size:10px;color:var(--muted);margin-bottom:2px">${label}</div>
        <div style="font-size:14px;font-weight:700;color:${col || 'var(--fg)'}">${val}</div>
      </div>`;
      bar.innerHTML = [
        stat('Active Slaves', `${d.active_slaves} / ${d.total_slaves}`, 'var(--acc)'),
        stat('Master Equity', fmt(d.master_equity), d.master_equity >= 0 ? '#22c55e' : '#ef4444'),
        stat('Master Balance', fmt(d.master_balance), 'var(--fg)'),
        stat('Net AUM (slaves)', fmt(d.aum), '#22c55e'),
        stat(`Deposits (${d.date_from}→${d.date_to})`, fmt(d.total_deposits), '#22c55e'),
        stat(`Withdrawals (range)`, fmt(d.total_withdrawals), '#ef4444'),
        stat('Perf Fees (range)', fmt(d.fees_earned), '#f59e0b'),
      ].join('');
      bar.style.cssText = 'display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px';
    })
    .catch(() => { if (bar) bar.innerHTML = ''; });
}

function filterMissedOnly(masterId, checked) {
  const tbody = document.getElementById('mst-tbody-' + masterId);
  if (!tbody) return;
  tbody.querySelectorAll('tr[data-missed]').forEach(tr => {
    tr.style.display = (checked && tr.dataset.missed !== '1') ? 'none' : '';
  });
}
</script>

<!-- Register Master Modal -->
<div id="modal-register-master" class="modal-overlay">
  <div class="modal" style="max-width:520px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Register Copy Trading Master</h3>
      <button class="modal-close" onclick="document.getElementById('modal-register-master').classList.remove('open')">×</button>
    </div>
    <form id="form-register-master">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="register_master">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Client (must have MT5 account)</label>
          <select name="client_id" id="reg-client-sel" class="form-control" onchange="document.getElementById('reg-mt5-direct').value=''">
            <option value="">— Select Client (or enter MT5 login below) —</option>
            <?php foreach ($crmClientsForSelect as $cc): ?>
            <option value="<?= $cc->id ?>"><?= e($cc->first_name.' '.$cc->last_name) ?> — MT5: <?= $cc->mt5_login ?> (<?= e($cc->email) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">— OR — Direct MT5 Login <span style="font-size:11px;color:var(--muted)">(any MT5 account from manager, even without a CRM account)</span></label>
          <input type="number" name="mt5_login_direct" id="reg-mt5-direct" class="form-control" placeholder="Enter MT5 login number" oninput="if(this.value) document.getElementById('reg-client-sel').value=''">
        </div>
        <div class="form-group">
          <label class="form-label">Master Display Name <span style="font-size:11px;color:var(--muted)">(auto-filled; override to customise)</span></label>
          <input type="text" name="master_name" class="form-control" placeholder="Leave blank to use client name or MT5 #login">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Performance Fee %</label>
            <input type="number" name="performance_fee_pct" class="form-control" value="20" step="0.5" min="0" max="100">
            <div style="font-size:11px;color:var(--muted);margin-top:3px">% of each follower's profitable trade</div>
          </div>
          <div class="form-group">
            <label class="form-label">Monthly Mgmt Fee ($)</label>
            <input type="number" name="management_fee_monthly" class="form-control" value="0" step="1" min="0">
            <div style="font-size:11px;color:var(--muted);margin-top:3px">0 = none</div>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Bio / Description <span style="font-size:11px;color:var(--muted)">(shown to followers)</span></label>
          <textarea name="bio" class="form-control" rows="2" placeholder="Experienced trader, 5+ years…"></textarea>
        </div>
        <div id="reg-master-msg" style="display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-crown"></i> Register as Master</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Master Modal -->
<div id="modal-edit-master" class="modal-overlay">
  <div class="modal" style="max-width:440px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-pen"></i> Edit Master Settings</h3>
      <button class="modal-close" onclick="document.getElementById('modal-edit-master').classList.remove('open')">×</button>
    </div>
    <form id="form-edit-master">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="update_master">
      <input type="hidden" name="id" id="em-id">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Master Display Name</label>
          <input type="text" name="master_name" id="em-name" class="form-control" placeholder="Display name">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Performance Fee %</label>
            <input type="number" name="performance_fee_pct" id="em-fee" class="form-control" step="0.5" min="0" max="100">
          </div>
          <div class="form-group">
            <label class="form-label">Monthly Fee ($)</label>
            <input type="number" name="management_fee_monthly" id="em-mgmt" class="form-control" step="1" min="0">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Status</label>
          <select name="status" id="em-status" class="form-control">
            <option value="active">Active</option>
            <option value="paused">Paused</option>
            <option value="suspended">Suspended</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Bio</label>
          <textarea name="bio" id="em-bio" class="form-control" rows="2"></textarea>
        </div>
        <div id="edit-master-msg" style="display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Approve Payout Modal -->
<div id="modal-approve-payout" class="modal-overlay">
  <div class="modal" style="max-width:440px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-check-circle" style="color:#22c55e"></i> Approve Payout</h3>
      <button class="modal-close" onclick="document.getElementById('modal-approve-payout').classList.remove('open')">×</button>
    </div>
    <form id="form-approve-payout">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="approve_payout">
      <input type="hidden" name="payout_id" id="ap-id">
      <div class="modal-body">
        <p style="font-size:14px;margin-bottom:14px">
          Approve payout of <strong id="ap-amount"></strong> to master account <strong id="ap-mt5"></strong>?<br>
          <span style="font-size:12px;color:var(--muted)">Amount will be deposited directly to the master's MT5 account via a balance operation.</span>
        </p>
        <div class="form-group">
          <label>Admin Notes (optional)</label>
          <input type="text" name="notes" id="approve-notes" class="form-control" placeholder="e.g. Wire transfer processed">
        </div>
        <div id="approve-msg" style="display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Approve &amp; Credit MT5</button>
      </div>
    </form>
  </div>
</div>

<!-- Reject Payout Modal -->
<div id="modal-reject-payout" class="modal-overlay">
  <div class="modal" style="max-width:420px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-times-circle" style="color:#ef4444"></i> Reject Payout</h3>
      <button class="modal-close" onclick="document.getElementById('modal-reject-payout').classList.remove('open')">×</button>
    </div>
    <form id="form-reject-payout">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <input type="hidden" name="action" value="reject_payout">
      <input type="hidden" name="payout_id" id="rp-id">
      <div class="modal-body">
        <div class="form-group">
          <label>Reason for rejection <span style="color:var(--red)">*</span></label>
          <textarea name="notes" class="form-control" rows="2" required placeholder="Please provide a reason…"></textarea>
        </div>
        <div id="reject-msg" style="display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-danger"><i class="fa-solid fa-times"></i> Reject</button>
      </div>
    </form>
  </div>
</div>

<!-- Slave Trade History Modal -->
<div id="modal-slave-history" class="modal-overlay">
  <div class="modal" style="max-width:820px;width:95vw">
    <div class="modal-header">
      <h3><i class="fa-solid fa-chart-line" style="color:#22c55e"></i>
        Trade History<span id="sh-name-display" style="color:var(--muted);font-weight:400"></span>
        <code id="sh-login-display" style="font-size:14px;color:var(--muted);font-weight:400"></code>
      </h3>
      <button class="modal-close" onclick="document.getElementById('modal-slave-history').classList.remove('open')">×</button>
    </div>
    <div style="padding:12px 18px;border-bottom:1px solid var(--bor);display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;background:var(--glass)">
      <input type="hidden" id="sh-follower-login-val">
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:11px">From</label>
        <input type="date" id="sh-from" class="form-control" style="width:150px" value="<?= date('Y-m-01') ?>">
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label" style="font-size:11px">To</label>
        <input type="date" id="sh-to" class="form-control" style="width:150px" value="<?= date('Y-m-d') ?>">
      </div>
      <button class="btn btn-primary btn-sm" onclick="fetchSlaveDeals()">
        <i class="fa-solid fa-rotate"></i> Reload
      </button>
      <div id="sh-summary" style="display:none;margin-left:auto;padding:6px 12px;background:rgba(108,140,255,0.07);border:1px solid rgba(108,140,255,0.2);border-radius:8px"></div>
    </div>
    <div style="overflow-x:auto;max-height:460px;overflow-y:auto">
      <table class="data-table">
        <thead style="position:sticky;top:0;z-index:2;background:var(--panel)">
          <tr>
            <th>Ticket</th>
            <th>Symbol</th>
            <th>Type</th>
            <th>Volume</th>
            <th>P&amp;L</th>
            <th>Copy Status</th>
            <th>Time</th>
          </tr>
        </thead>
        <tbody id="sh-tbody">
          <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted)">Select a slave and click the <i class="fa-solid fa-chart-line"></i> History button to view their trades.</td></tr>
        </tbody>
      </table>
    </div>
    <div class="modal-footer">
      <div style="font-size:11px;color:var(--muted)">
        <i class="fa-solid fa-circle-info"></i>
        Deals with a "Copied" tag in the comment were placed by the copy engine.
        Empty comments may also be copied depending on your MT5 engine configuration.
      </div>
      <button class="btn btn-outline" onclick="document.getElementById('modal-slave-history').classList.remove('open')">Close</button>
    </div>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
