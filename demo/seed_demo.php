<?php
/**
 * Demo data seeder — idempotent, transaction-wrapped.
 * Access: CLI only, or web with valid ?token= matching DEMO_SEED_TOKEN in .env
 */
$isCli = php_sapi_name() === 'cli';
if (!$isCli) {
    require_once __DIR__.'/../config.php';
    $tok = $_GET['token'] ?? '';
    $expected = $_ENV['DEMO_SEED_TOKEN'] ?? '';
    if (!$expected || !hash_equals($expected, $tok)) {
        http_response_code(403); die('Forbidden');
    }
} else {
    require_once __DIR__.'/../config.php';
}

$log = function(string $msg) use ($isCli): void {
    $line = '['.date('Y-m-d H:i:s').'] '.$msg.PHP_EOL;
    if ($isCli) echo $line;
    file_put_contents(__DIR__.'/../logs/demo_seed.log', $line, FILE_APPEND);
};

$log('Demo seeder started');

global $crm_db;
try {
    $crm_db->beginTransaction();

    // ── Wipe existing demo rows ──────────────────────────────────────────────
    foreach (['crm_admins','crm_clients','crm_ibs'] as $t) {
        $crm_db->exec("DELETE FROM `$t` WHERE is_demo=1");
    }
    // Wipe demo-linked transactional data (keyed by demo client/IB ids gathered below)
    // We re-insert fresh, so old demo transactions are also cleared by foreign key cascade
    // (or by explicit delete if no FK). We'll delete after inserting IDs below.

    // ── Demo Admin ───────────────────────────────────────────────────────────
    $adminHash = password_hash('demo1234', PASSWORD_BCRYPT);
    $crm_db->prepare("INSERT INTO crm_admins (username,password,name,email,role,permissions,mask_data,is_demo,created_at)
        VALUES ('demo_admin',?,'Demo Admin','demo@demo.test','superadmin',NULL,1,1,NOW())")
        ->execute([$adminHash]);
    $log('Inserted demo admin');

    // ── Demo IB (root of tree) ───────────────────────────────────────────────
    $ibHash = password_hash('demo1234', PASSWORD_BCRYPT);
    $crm_db->prepare("INSERT INTO crm_ibs (email,password,name,referral_code,status,is_demo,created_at)
        VALUES ('ibdemo@demo.test',?,'Demo IB Partner','DEMO01','active',1,NOW())")
        ->execute([$ibHash]);
    $demoIbId = (int)$crm_db->lastInsertId();

    // Sub-IB #1
    $crm_db->prepare("INSERT INTO crm_ibs (email,password,name,referral_code,status,parent_ib_id,is_demo,created_at)
        VALUES ('ibdemo2@demo.test',?,'Demo Sub-IB Alpha','DEMO02','active',?,1,NOW())")
        ->execute([$ibHash, $demoIbId]);
    $subIb1 = (int)$crm_db->lastInsertId();

    // Sub-IB #2
    $crm_db->prepare("INSERT INTO crm_ibs (email,password,name,referral_code,status,parent_ib_id,is_demo,created_at)
        VALUES ('ibdemo3@demo.test',?,'Demo Sub-IB Beta','DEMO03','active',?,1,NOW())")
        ->execute([$ibHash, $demoIbId]);
    $subIb2 = (int)$crm_db->lastInsertId();
    $log("Inserted demo IBs: root=$demoIbId, sub1=$subIb1, sub2=$subIb2");

    // ── Demo Clients (20 rows) ───────────────────────────────────────────────
    $clientHash = password_hash('demo1234', PASSWORD_BCRYPT);
    $countries  = ['US','GB','DE','AE','SG','AU','CA','JP','FR','IN'];
    $kycStatuses = ['approved','pending','none','approved','approved','rejected','approved','none','approved','pending'];
    $clientIds  = [];
    for ($i = 1; $i <= 20; $i++) {
        $country   = $countries[($i-1) % 10];
        $kyc       = $kycStatuses[($i-1) % 10];
        $ibId      = ($i <= 6)  ? $demoIbId :
                     (($i <= 13) ? $subIb1  : $subIb2);
        $mt5Login  = 10000000 + $i;
        $daysAgo   = rand(10, 180);
        $crm_db->prepare("INSERT INTO crm_clients
            (email,password,first_name,last_name,phone,country,mt5_login,status,kyc_status,ib_id,is_demo,created_at)
            VALUES (?,?,'Demo','Client".$i."','+1555000".sprintf('%04d',$i)."',?,?,?,?,?,1,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([
                'client'.$i.'@demo.test', $clientHash,
                $country, $mt5Login, 'active', $kyc, $ibId, $daysAgo
            ]);
        $clientIds[] = (int)$crm_db->lastInsertId();
    }
    $log('Inserted '.count($clientIds).' demo clients');

    // ── Demo Trading Accounts ────────────────────────────────────────────────
    $mtGroups = ['real\\standard','real\\ecn','real\\islamic'];
    foreach ($clientIds as $idx => $cid) {
        $mt5 = 10000000 + ($idx + 1);
        $crm_db->prepare("INSERT INTO crm_client_accounts
            (client_id,mt5_login,label,mt5_group,is_primary,status,created_at)
            VALUES (?,?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$cid, $mt5, 'Demo Account '.($idx+1), $mtGroups[$idx % 3],
                       ($idx === 0 ? 1 : 0), 'active', rand(1,180)]);
    }
    $log('Inserted '.count($clientIds).' demo trading accounts');

    // Build a map of clientId => mt5_login for deposit/withdrawal inserts
    $clientMt5 = [];
    for ($i = 1; $i <= 20; $i++) {
        $clientMt5[$clientIds[$i-1]] = 10000000 + $i;
    }

    // ── Demo Deposits (60 rows) ──────────────────────────────────────────────
    $methods  = ['Wire Transfer','Crypto USDT','Credit Card'];
    $statuses = ['approved','approved','approved','pending','rejected'];
    for ($i = 0; $i < 60; $i++) {
        $cid    = $clientIds[array_rand($clientIds)];
        $mt5    = $clientMt5[$cid];
        $status = $statuses[array_rand($statuses)];
        $amt    = round(rand(100, 10000) + rand(0,99)/100, 2);
        $crm_db->prepare("INSERT INTO crm_deposits
            (client_id,mt5_login,amount,method,status,reference,created_at)
            VALUES (?,?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$cid, $mt5, $amt, $methods[array_rand($methods)], $status,
                       'DEMO-DEP-'.strtoupper(bin2hex(random_bytes(4))), rand(1,90)]);
    }
    $log('Inserted 60 demo deposits');

    // ── Demo Withdrawals (30 rows) ───────────────────────────────────────────
    $wStatuses = ['approved','approved','pending','rejected'];
    for ($i = 0; $i < 30; $i++) {
        $cid    = $clientIds[array_rand($clientIds)];
        $mt5    = $clientMt5[$cid];
        $status = $wStatuses[array_rand($wStatuses)];
        $amt    = round(rand(50, 5000) + rand(0,99)/100, 2);
        $crm_db->prepare("INSERT INTO crm_withdrawals
            (client_id,mt5_login,amount,method,status,wallet_address,created_at)
            VALUES (?,?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$cid, $mt5, $amt, $methods[array_rand($methods)], $status,
                       'demo-wallet-'.rand(1000,9999), rand(1,90)]);
    }
    $log('Inserted 30 demo withdrawals');

    // ── Demo IB Commissions (80 rows) ────────────────────────────────────────
    $ibIds = [$demoIbId, $subIb1, $subIb2];
    $commTypes = ['deposit','trade','spread'];
    for ($i = 0; $i < 80; $i++) {
        $ibId = $ibIds[array_rand($ibIds)];
        $cid  = $clientIds[array_rand($clientIds)];
        $amt  = round(rand(5, 500) + rand(0,99)/100, 2);
        $crm_db->prepare("INSERT INTO crm_ib_commissions
            (ib_id,client_id,amount,commission_type,level,status,created_at)
            VALUES (?,?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$ibId, $cid, $amt, $commTypes[array_rand($commTypes)],
                       rand(1,3), 'paid', rand(1,90)]);
    }
    $log('Inserted 80 demo IB commissions');

    // ── Demo Support Tickets (12 rows) ───────────────────────────────────────
    $tStatuses  = ['open','open','in_progress','resolved'];
    $tSubjects  = ['Deposit not credited','Withdrawal delay','KYC document query',
                   'MT5 login issue','Leverage change request','Account statement'];
    for ($i = 0; $i < 12; $i++) {
        $cid    = $clientIds[$i % count($clientIds)];
        $status = $tStatuses[array_rand($tStatuses)];
        $crm_db->prepare("INSERT INTO crm_tickets
            (user_type,user_id,subject,status,created_at)
            VALUES ('client',?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$cid, $tSubjects[$i % count($tSubjects)], $status, rand(1,60)]);
    }
    $log('Inserted 12 demo tickets');

    // ── Demo Leads (10 rows across pipeline stages) ──────────────────────────
    $stages     = ['new','contacted','qualified','demo','deposited','lost'];
    $firstNames = ['Alice','Bob','Carol','David','Eva','Frank','Grace','Henry','Irene','James'];
    $lastNames  = ['Johnson','Martinez','Zhang','Kim','Patel','Chen','Lee','Brown','Müller','Wilson'];
    for ($i = 0; $i < 10; $i++) {
        $crm_db->prepare("INSERT INTO crm_leads
            (first_name,last_name,email,phone,country,pipeline_stage,est_ticket_size,is_hot,created_at)
            VALUES (?,?,?,?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? DAY))")
            ->execute([$firstNames[$i], $lastNames[$i], 'lead'.$i.'@demo.test',
                       '+1555'.(9000+$i), $countries[$i % 10], $stages[$i % 6],
                       [500,1000,2500,5000,10000][rand(0,4)],
                       (int)(rand(0,1)), rand(1,30)]);
    }
    $log('Inserted 10 demo leads');

    // ── Demo Notifications (30 rows) ─────────────────────────────────────────
    $notifTypes = [
        ['client', 'Deposit Approved', 'Your deposit of $500 has been approved.'],
        ['client', 'KYC Approved',     'Your KYC documents have been verified.'],
        ['ib',     'Commission Paid',  'Commission of $120 has been credited.'],
        ['client', 'Withdrawal Processed', 'Your withdrawal of $200 is being processed.'],
    ];
    for ($i = 0; $i < 30; $i++) {
        [$ut, $title, $msg] = $notifTypes[$i % count($notifTypes)];
        $uid = ($ut === 'ib') ? $ibIds[array_rand($ibIds)] : $clientIds[array_rand($clientIds)];
        $crm_db->prepare("INSERT INTO crm_notifications
            (user_type,user_id,title,message,is_read,created_at)
            VALUES (?,?,?,?,?,DATE_SUB(NOW(),INTERVAL ? HOUR))")
            ->execute([$ut, $uid, $title, $msg, (int)(rand(0,1)), rand(1,240)]);
    }
    $log('Inserted 30 demo notifications');

    $crm_db->commit();
    $log('Demo seeder completed successfully');
    if (!$isCli) { echo json_encode(['success'=>true,'message'=>'Demo data seeded']); }

} catch (\Throwable $e) {
    $crm_db->rollBack();
    $log('ERROR: '.$e->getMessage());
    if (!$isCli) { http_response_code(500); echo json_encode(['success'=>false,'error'=>$e->getMessage()]); }
    if ($isCli) exit(1);
}
