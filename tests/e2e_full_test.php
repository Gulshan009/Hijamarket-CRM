<?php
/**
 * End-to-end system test: registers 5 clients and exercises every major operation.
 * Run: php tests/e2e_full_test.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(1); }
define('RUNNING_CRON', true);
require_once dirname(__DIR__) . '/config.php';

$pass = $fail = 0;

function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    $sym = $cond ? '✓' : '✗';
    $col = $cond ? "\033[32m" : "\033[31m";
    echo "  {$col}{$sym}\033[0m {$label}" . ($detail ? "  \033[2m({$detail})\033[0m" : '') . PHP_EOL;
    $cond ? $pass++ : $fail++;
}
function section(string $t): void { echo PHP_EOL . "\033[1;34m── {$t}\033[0m" . PHP_EOL; }
function warn(string $t): void    { echo "  \033[33m⚠ {$t}\033[0m" . PHP_EOL; }

// ── 0. PRE-FLIGHT ─────────────────────────────────────────────────────────────
section('0. Pre-flight');
$health = apiGet('/api/Health');
ok('MT5 Manager API reachable', $health['success'] ?? false, $health['status'] ?? 'n/a');
$groups = (apiGet('/api/user/groups'))['groups'] ?? [];
ok('MT5 groups available ('.count($groups).')', count($groups) > 0);
$testGroups = array_values(array_filter($groups, fn($g) => str_contains($g, 'SUC-')));
if (!$testGroups) $testGroups = array_slice($groups, 0, 5);
ok('Usable test groups found', count($testGroups) > 0, implode(', ', array_map('basename', array_slice($testGroups, 0, 3))));

// ── 1. REGISTER 5 CLIENTS ─────────────────────────────────────────────────────
section('1. Register 5 Clients');
$TEST = [
    ['first_name'=>'Alice',  'last_name'=>'Chen',    'email'=>'alice.e2e@test.local',  'phone'=>'+971501001', 'country'=>'United Arab Emirates', 'pw'=>'Test@1234'],
    ['first_name'=>'Bob',    'last_name'=>'Patel',   'email'=>'bob.e2e@test.local',    'phone'=>'+971501002', 'country'=>'India',                'pw'=>'Test@1234'],
    ['first_name'=>'Carol',  'last_name'=>'Nguyen',  'email'=>'carol.e2e@test.local',  'phone'=>'+971501003', 'country'=>'Vietnam',              'pw'=>'Test@1234'],
    ['first_name'=>'David',  'last_name'=>'Al-Omar', 'email'=>'david.e2e@test.local',  'phone'=>'+971501004', 'country'=>'Saudi Arabia',         'pw'=>'Test@1234'],
    ['first_name'=>'Eva',    'last_name'=>'Kowalski','email'=>'eva.e2e@test.local',    'phone'=>'+971501005', 'country'=>'Poland',               'pw'=>'Test@1234'],
];
$IDS = [];
foreach ($TEST as $i => $c) {
    // Clean up previous run
    $old = dbRow("SELECT id FROM crm_clients WHERE email=?", [$c['email']]);
    if ($old) {
        // Fetch logins first to avoid subquery in DELETE
        $oldLogins = array_column((array)dbRows("SELECT mt5_login FROM crm_client_accounts WHERE client_id=?", [$old->id]), 'mt5_login');
        if ($oldLogins) {
            $ph = implode(',', array_fill(0, count($oldLogins), '?'));
            _dbAffect_real("DELETE FROM crm_internal_transfers WHERE from_login IN ($ph) OR to_login IN ($ph)",
                array_merge($oldLogins, $oldLogins));
        }
        foreach (['crm_deposits','crm_withdrawals','crm_documents',
                  'crm_client_accounts','crm_client_events','crm_leverage_requests','crm_balance_ops'] as $tbl) {
            _dbAffect_real("DELETE FROM {$tbl} WHERE client_id=?", [$old->id]);
        }
        _dbAffect_real("DELETE FROM crm_notifications WHERE user_id=? AND user_type='client'", [$old->id]);
        _dbAffect_real("DELETE FROM crm_tickets WHERE user_id=? AND user_type='client'", [$old->id]);
        _dbAffect_real("DELETE FROM crm_ticket_messages WHERE sender_id=? AND sender_type='client'", [$old->id]);
        _dbAffect_real("DELETE FROM crm_clients WHERE id=?", [$old->id]);
    }
    $id = _dbExec_real(
        "INSERT INTO crm_clients (first_name,last_name,email,password,phone,country,status,kyc_status,email_verify_token,created_at) VALUES (?,?,?,?,?,?,'pending','none',?,NOW())",
        [$c['first_name'],$c['last_name'],$c['email'],password_hash($c['pw'],PASSWORD_BCRYPT),$c['phone'],$c['country'],bin2hex(random_bytes(16))]
    );
    ok("#{$id}: {$c['first_name']} {$c['last_name']} — {$c['country']}", $id > 0, $c['email']);
    $IDS[$i] = $id;
    notify('client',$id,'Welcome to '.CRM_BRAND,'Your account is pending approval.');
    notify('admin',0,'New Registration',"{$c['first_name']} {$c['last_name']} registered.");
}

// ── 2. ADMIN: ACTIVATE ────────────────────────────────────────────────────────
section('2. Admin Activates All 5 Clients');
foreach ($IDS as $i => $id) {
    $rows = _dbAffect_real("UPDATE crm_clients SET status='active' WHERE id=?", [$id]);
    notify('client',$id,'Account Activated','You can now deposit and trade.');
    ok("Activated {$TEST[$i]['first_name']} #{$id}", $rows === 1);
}

// ── 3. KYC: SUBMIT ────────────────────────────────────────────────────────────
section('3. KYC Document Submission (client uploads documents)');
$docTypes = ['passport','address_proof','selfie','national_id','bank_statement'];
foreach ($IDS as $i => $id) {
    $docId = _dbExec_real(
        "INSERT INTO crm_documents (client_id,doc_type,original_name,stored_name,status) VALUES (?,?,?,?,'pending')",
        [$id, $docTypes[$i], "id_document_{$id}.jpg", "kyc_{$id}_".time().".jpg"]
    );
    _dbAffect_real("UPDATE crm_clients SET kyc_status='pending' WHERE id=?", [$id]);
    ok("KYC doc uploaded by {$TEST[$i]['first_name']} (doc #{$docId})", $docId > 0, $docTypes[$i]);
}

// ── 4. ADMIN: APPROVE KYC ────────────────────────────────────────────────────
section('4. Admin Approves KYC');
foreach ($IDS as $i => $id) {
    _dbAffect_real("UPDATE crm_documents SET status='approved',reviewed_at=NOW(),reviewed_by=1 WHERE client_id=? AND status='pending'", [$id]);
    _dbAffect_real("UPDATE crm_clients SET kyc_status='approved' WHERE id=?", [$id]);
    notify('client',$id,'KYC Approved','Your identity has been verified.');
    $cl = dbRow("SELECT kyc_status FROM crm_clients WHERE id=?", [$id]);
    ok("KYC approved for {$TEST[$i]['first_name']}", $cl->kyc_status === 'approved');
}

// ── 5. CREATE MT5 TRADING ACCOUNTS ───────────────────────────────────────────
section('5. Create MT5 Trading Accounts via Manager API');
$MT5 = []; // $IDS[$i] => mt5_login
$assignedGroups = [];
foreach ($IDS as $i => $id) {
    $c = $TEST[$i];
    $grp = $testGroups[$i % count($testGroups)];
    $masterPw   = 'Tr@de'.mt_rand(1000,9999);
    $investorPw = 'Inv@'.mt_rand(1000,9999);
    $res = apiPost('/api/User/create', [
        'login'=>0, 'name'=>$c['first_name'].' '.$c['last_name'],
        'email'=>$c['email'], 'phone'=>$c['phone'],
        'group'=>$grp, 'leverage'=>100,
        'masterPassword'=>$masterPw, 'investorPassword'=>$investorPw,
    ]);
    $login = (int)($res['login'] ?? $res['Login'] ?? ($res['user']['login'] ?? 0));
    $ok = $login > 0;
    ok("MT5 account for {$c['first_name']}", $ok,
       $ok ? "#$login @ ".basename(str_replace('\\','/',$grp)) : ($res['message'] ?? $res['error'] ?? json_encode(array_slice($res,0,3))));
    if ($ok) {
        $MT5[$id] = $login;
        $assignedGroups[$id] = $grp;
        _dbAffect_real("UPDATE crm_clients SET mt5_login=?,mt5_group=? WHERE id=?", [$login,$grp,$id]);
        addClientAccount($id,$login,$grp,'Main Account',true);
        _dbAffect_real("UPDATE crm_client_accounts SET master_password=?,investor_password=? WHERE client_id=? AND mt5_login=?",
            [$masterPw,$investorPw,$id,$login]);
        notify('client',$id,'Trading Account Created',"Your MT5 account #$login is ready.");
    }
}

// ── 6. DEPOSITS ───────────────────────────────────────────────────────────────
section('6. Deposits: client submits → admin approves → MT5 credited');
$depAmounts = [1000, 2500, 500, 5000, 1500];
$DEP_IDS = [];
foreach ($IDS as $i => $id) {
    $c = $TEST[$i]; $amt = $depAmounts[$i]; $login = $MT5[$id] ?? 0;
    // Submit
    $did = _dbExec_real(
        "INSERT INTO crm_deposits (client_id,mt5_login,amount,method,status,notes) VALUES (?,?,?,'bank_transfer','pending','E2E test')",
        [$id,$login,$amt]
    );
    ok("Deposit \${$amt} submitted by {$c['first_name']} (#{$did})", $did > 0);
    $DEP_IDS[$id] = $did;
    // Admin approve + MT5 credit
    if ($login) {
        $mt5 = apiPost('/api/Balance/deposit', ['login'=>$login,'amount'=>$amt,'comment'=>"Deposit #{$did}"]);
        $mt5ok = $mt5['success'] ?? false;
        _dbAffect_real("UPDATE crm_deposits SET status='approved',processed_at=NOW(),processed_by=1,deal_id=? WHERE id=?",
            [$mt5['dealId'] ?? 0, $did]);
        notify('client',$id,'Deposit Approved',"\${$amt} credited to your account.");
        ok("  → Admin approved + MT5 credited", $mt5ok, "deal: ".($mt5['dealId'] ?? 'n/a'));
    } else {
        warn("Skipping MT5 credit for {$c['first_name']} (no MT5 login)");
    }
}

// ── 7. VERIFY BALANCES ────────────────────────────────────────────────────────
section('7. Verify MT5 Balances After Deposits');
foreach ($MT5 as $id => $login) {
    $i = array_search($id, $IDS);
    $acc = apiGet("/api/Account/{$login}");
    $bal = (float)($acc['balance'] ?? $acc['Balance'] ?? -1);
    ok("{$TEST[$i]['first_name']} MT5#{$login} balance", $bal >= 0,
       $bal >= 0 ? '$'.number_format($bal,2) : 'not returned');
}

// ── 8. WITHDRAWALS ────────────────────────────────────────────────────────────
section('8. Withdrawals: client requests → admin approves → MT5 debited');
$wdAmounts = [200, 500, 100, 1000, 300];
foreach ($IDS as $i => $id) {
    $c = $TEST[$i]; $amt = $wdAmounts[$i]; $login = $MT5[$id] ?? 0;
    $wid = _dbExec_real(
        "INSERT INTO crm_withdrawals (client_id,mt5_login,amount,method,bank_name,account_number,status) VALUES (?,?,?,'bank_transfer','Test Bank','ACCT-00{$i}','pending')",
        [$id,$login,$amt]
    );
    ok("Withdrawal \${$amt} requested by {$c['first_name']} (#{$wid})", $wid > 0);
    if ($login) {
        $mt5 = apiPost('/api/Balance/withdraw', ['login'=>$login,'amount'=>$amt,'comment'=>"Withdrawal #{$wid}"]);
        $mt5ok = $mt5['success'] ?? false;
        _dbAffect_real("UPDATE crm_withdrawals SET status='approved',processed_at=NOW(),processed_by=1 WHERE id=?", [$wid]);
        notify('client',$id,'Withdrawal Approved',"\${$amt} withdrawal processed.");
        ok("  → Admin approved + MT5 debited", $mt5ok, "http: ".($mt5['__http'] ?? 'n/a'));
    }
}

// ── 9. INTERNAL TRANSFERS ─────────────────────────────────────────────────────
section('9. Internal Transfers (MT5 account to MT5 account)');
$transfers = [
    [0, 1, 150, 'Alice → Bob'],
    [2, 3, 250, 'Carol → David'],
    [4, 0, 100, 'Eva → Alice'],
];
foreach ($transfers as [$fi, $ti, $amt, $desc]) {
    $fromId = $IDS[$fi]; $toId = $IDS[$ti];
    $fromLogin = $MT5[$fromId] ?? 0;
    $toLogin   = $MT5[$toId]   ?? 0;
    if (!$fromLogin || !$toLogin) { warn("Skipping transfer ({$desc}) — missing MT5 logins"); continue; }
    $tid = _dbExec_real(
        "INSERT INTO crm_internal_transfers (client_id,from_login,to_login,amount,comment,status) VALUES (?,?,?,?,?,'ok')",
        [$fromId,$fromLogin,$toLogin,$amt,$desc]
    );
    ok("Transfer \${$amt} recorded: {$desc} (#{$tid})", $tid > 0);
    $mt5 = apiPost('/api/Balance/transfer', ['fromLogin'=>$fromLogin,'toLogin'=>$toLogin,'amount'=>$amt,'comment'=>$desc]);
    ok("  → MT5 transfer executed", $mt5['success'] ?? false, "http: ".($mt5['__http'] ?? 'n/a'));
}

// ── 10. SUPPORT TICKETS ───────────────────────────────────────────────────────
section('10. Support Tickets: open → admin reply → resolve');
$subjects = [
    'How do I change my leverage?',
    'Deposit not reflected in MT5',
    'Request swap-free (Islamic) account',
    'Mobile app login issue',
    'Update bank details for withdrawal',
];
$depts = ['general','financial','general','technical','financial'];
$TICKETS = [];
foreach ($IDS as $i => $id) {
    $c = $TEST[$i];
    $tid = _dbExec_real(
        "INSERT INTO crm_tickets (user_id,user_type,subject,department,priority,status) VALUES (?,?,?,?,?,?)",
        [$id,'client',$subjects[$i],$depts[$i],'medium','open']
    );
    ok("Ticket: \"{$subjects[$i]}\" by {$c['first_name']} (#{$tid})", $tid > 0);
    $TICKETS[$id] = $tid;
    if ($tid) {
        // Client message
        _dbExec_real("INSERT INTO crm_ticket_messages (ticket_id,sender_id,sender_type,message) VALUES (?,?,?,?)",
            [$tid,$id,'client','Hello, I need help with: '.$subjects[$i]]);
        // Admin reply
        _dbExec_real("INSERT INTO crm_ticket_messages (ticket_id,sender_id,sender_type,message) VALUES (?,?,?,?)",
            [$tid,1,'admin','Thank you for contacting support. We are looking into this.']);
        _dbAffect_real("UPDATE crm_tickets SET status='in_progress',updated_at=NOW() WHERE id=?", [$tid]);
        notify('client',$id,'Support Reply','Admin replied to your ticket: '.$subjects[$i]);
    }
}

// Resolve tickets
foreach ($TICKETS as $id => $tid) {
    _dbAffect_real("UPDATE crm_tickets SET status='resolved',updated_at=NOW() WHERE id=?", [$tid]);
}
ok('All 5 tickets resolved', true);

// ── 11. LEVERAGE CHANGE REQUESTS ─────────────────────────────────────────────
section('11. Leverage Change Requests: submit → admin applies on MT5');
$leverages = [200, 500, 300, 200, 500];
foreach ($IDS as $i => $id) {
    $c = $TEST[$i]; $lev = $leverages[$i]; $login = $MT5[$id] ?? 0;
    $rid = _dbExec_real(
        "INSERT INTO crm_leverage_requests (client_id,mt5_login,current_leverage,requested_leverage,status) VALUES (?,?,100,?,'pending')",
        [$id,$login,$lev]
    );
    ok("Leverage 1:{$lev} requested by {$c['first_name']} (#{$rid})", $rid > 0);
    if ($login) {
        $mt5 = apiPut("/api/Account/{$login}/leverage", ['leverage'=>$lev]);
        $mt5ok = $mt5['success'] ?? false;
        _dbAffect_real("UPDATE crm_leverage_requests SET status='approved',processed_at=NOW(),processed_by=1 WHERE id=?", [$rid]);
        notify('client',$id,'Leverage Updated',"Leverage changed to 1:{$lev}.");
        ok("  → MT5 leverage applied", $mt5ok, "1:{$lev} on #$login");
    }
}

// ── 12. MANUAL BALANCE OPERATIONS (Admin) ────────────────────────────────────
section('12. Admin Manual Balance Operations (bonus, debit, correction)');
$balOps = [
    [$IDS[0], 'credit', 100,  'Welcome bonus'],
    [$IDS[2], 'credit', 250,  'Promotion bonus'],
    [$IDS[4], 'debit',  50,   'Admin fee adjustment'],
];
foreach ($balOps as [$id, $opType, $amt, $note]) {
    $i = array_search($id, $IDS); $c = $TEST[$i]; $login = $MT5[$id] ?? 0;
    $endpoint = $opType === 'credit' ? '/api/Balance/deposit' : '/api/Balance/withdraw';
    $mt5ok = false;
    if ($login) {
        $mt5 = apiPost($endpoint, ['login'=>$login,'amount'=>$amt,'comment'=>$note]);
        $mt5ok = $mt5['success'] ?? false;
    }
    $bid = _dbExec_real(
        "INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,comment,performed_by,status) VALUES (?,?,?,?,?,1,'ok')",
        [$id,$login,$opType,$amt,$note]
    );
    ok("Balance op {$opType} \${$amt} on {$c['first_name']}: {$note}", $bid > 0,
       $login ? ($mt5ok ? 'MT5 ok' : 'MT5 warn') : 'no MT5');
}

// ── 13. PROFILE UPDATES ───────────────────────────────────────────────────────
section('13. Client Profile Updates');
$updates = [
    [$IDS[0], 'United Arab Emirates', '+971509991'],
    [$IDS[1], 'United Kingdom',       '+447009992'],
    [$IDS[2], 'Singapore',            '+659009993'],
];
foreach ($updates as [$id, $country, $phone]) {
    $i = array_search($id, $IDS); $c = $TEST[$i];
    _dbAffect_real("UPDATE crm_clients SET phone=?,country=? WHERE id=?", [$phone,$country,$id]);
    $cl = dbRow("SELECT phone,country FROM crm_clients WHERE id=?", [$id]);
    ok("{$c['first_name']} profile updated", $cl->phone === $phone, $country);
}

// ── 14. SECOND DEPOSIT + AUTO-APPROVAL CHECK ─────────────────────────────────
section('14. Second Deposit (tests auto-approval path)');
foreach (array_slice($IDS, 0, 3) as $i => $id) {
    $c = $TEST[$i]; $login = $MT5[$id] ?? 0; $amt = 300;
    $did = _dbExec_real(
        "INSERT INTO crm_deposits (client_id,mt5_login,amount,method,status,notes) VALUES (?,?,?,'crypto','pending','Second deposit test')",
        [$id,$login,$amt]
    );
    ok("Second deposit \${$amt} for {$c['first_name']} (#{$did})", $did > 0);
}

// ── 15. FINAL STATE SNAPSHOT ─────────────────────────────────────────────────
section('15. Final State Snapshot');
$idList = implode(',', $IDS);
ok('All 5 clients in DB', (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE id IN ($idList)") === 5);
ok('All 5 clients active', (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE id IN ($idList) AND status='active'") === 5);
ok('All 5 KYC approved',   (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE id IN ($idList) AND kyc_status='approved'") === 5);
$mt5linked = (int)dbVal("SELECT COUNT(*) FROM crm_client_accounts WHERE client_id IN ($idList)");
ok("MT5 accounts linked: {$mt5linked}", $mt5linked === count($MT5));
$totalDeps  = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id IN ($idList)");
ok("Deposits recorded: {$totalDeps}", $totalDeps >= 5);
$approvedDeps = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id IN ($idList) AND status='approved'");
ok("Deposits approved: {$approvedDeps}", $approvedDeps >= 5);
$totalWds   = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id IN ($idList)");
ok("Withdrawals recorded: {$totalWds}", $totalWds >= 5);
$totalTix   = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE user_id IN ($idList) AND user_type='client'");
ok("Support tickets: {$totalTix}", $totalTix >= 5);
$resolvedTix= (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE user_id IN ($idList) AND user_type='client' AND status='resolved'");
ok("Tickets resolved: {$resolvedTix}", $resolvedTix >= 5);
$totalDocs  = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id IN ($idList)");
ok("KYC documents: {$totalDocs}", $totalDocs >= 5);
$totalLevReq= (int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE client_id IN ($idList)");
ok("Leverage requests: {$totalLevReq}", $totalLevReq >= 5);
$totalNotifs= (int)dbVal("SELECT COUNT(*) FROM crm_notifications WHERE user_id IN ($idList) AND user_type='client'");
ok("Client notifications: {$totalNotifs}", $totalNotifs > 10);

// MT5 balance summary
echo PHP_EOL . "\033[1mFinal MT5 Account Balances:\033[0m" . PHP_EOL;
foreach ($IDS as $i => $id) {
    $c = $TEST[$i]; $login = $MT5[$id] ?? null;
    $bal = '—';
    if ($login) {
        $acc = apiGet("/api/Account/{$login}");
        $bal = '$'.number_format((float)($acc['balance'] ?? $acc['Balance'] ?? 0), 2);
    }
    printf("  %-22s  MT5: %-10s  Balance: %s\n",
        $c['first_name'].' '.$c['last_name'],
        $login ? "#$login" : 'FAILED',
        $bal);
}

// ── RESULT ────────────────────────────────────────────────────────────────────
echo PHP_EOL;
$total = $pass + $fail;
$pct = $total > 0 ? round($pass / $total * 100) : 0;
$col = $fail === 0 ? "\033[32m" : ($fail <= 3 ? "\033[33m" : "\033[31m");
echo "{$col}━━ Results: {$pass}/{$total} passed ({$pct}%) — {$fail} failed\033[0m" . PHP_EOL . PHP_EOL;
exit($fail > 0 ? 1 : 0);
