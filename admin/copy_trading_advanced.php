<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

// ── XLSX Download Proxy ───────────────────────────────────────────────────────
if (isset($_GET['dl_xlsx'])) {
    csrf_check();
    $from       = preg_replace('/[^0-9\-]/', '', $_GET['from'] ?? date('Y-m-01'));
    $to         = preg_replace('/[^0-9\-]/', '', $_GET['to']   ?? date('Y-m-d'));
    $validSh    = ['perf','instant','profit','admin','copy','balance'];
    $rawSh      = isset($_GET['sheets']) && is_array($_GET['sheets']) ? $_GET['sheets'] : $validSh;
    $safeSh     = implode(',', array_values(array_intersect(array_map('trim',$rawSh), $validSh)));
    if (!$safeSh) $safeSh = implode(',', $validSh);
    $url = API_URL.'/api/report/export/xlsx?'.http_build_query(['from'=>$from,'to'=>$to,'sheets'=>$safeSh]);
    $ch  = curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,
        CURLOPT_HTTPHEADER=>['Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','X-Api-Key: '.API_KEY]]);
    $data = curl_exec($ch); $code = curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code===200){
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="CopierReport_'.$from.'_'.$to.'.xlsx"');
        header('Content-Length: '.strlen($data)); header('Cache-Control: no-cache'); echo $data;
    } else {
        header('Location: copy_trading_advanced.php?tab=reports&err='.urlencode("Export failed HTTP $code"));
    }
    exit;
}

// ── AJAX handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    ini_set('display_errors','0');
    csrf_check();
    $act = $_POST['action'] ?? '';

    // ― Register / Update / Delete master
    if ($act==='register_master'){
        $clientId  =(int)($_POST['client_id']??0);
        $mt5Direct =(int)($_POST['mt5_login_direct']??0);
        $masterName=trim(strip_tags($_POST['master_name']??''));
        $feePct    =max(0,min(100,(float)($_POST['performance_fee_pct']??20)));
        $mgmtFee   =max(0,(float)($_POST['management_fee_monthly']??0));
        $bio       =trim(strip_tags($_POST['bio']??''));
        if(!$clientId&&$mt5Direct){ $byMt5=dbRow("SELECT id FROM crm_clients WHERE mt5_login=?",[$mt5Direct]); if(!$byMt5){$byMt5=dbRow("SELECT client_id AS id FROM crm_client_accounts WHERE mt5_login=?",[$mt5Direct]);} if($byMt5)$clientId=(int)$byMt5->id; }
        $mt5Login=0;
        if($clientId){
            // If mt5Direct was given and belongs to this client, use it; otherwise use primary
            if($mt5Direct && dbVal("SELECT 1 FROM crm_client_accounts WHERE client_id=? AND mt5_login=?",[$clientId,$mt5Direct])){
                $mt5Login=$mt5Direct;
            } else {
                $mt5Login=(int)dbVal("SELECT mt5_login FROM crm_clients WHERE id=? AND mt5_login>0",[$clientId]);
            }
            $c=dbRow("SELECT id,first_name,last_name FROM crm_clients WHERE id=?",[$clientId]);
            if(!$c||!$mt5Login){echo json_encode(['ok'=>false,'msg'=>'Client not found or has no MT5 account']);exit;}
            if(!$masterName)$masterName=trim($c->first_name.' '.$c->last_name);
        }elseif($mt5Direct){
            $mt5Login=$mt5Direct;
            if(!$masterName)$masterName='MT5 #'.$mt5Login;
        }else{echo json_encode(['ok'=>false,'msg'=>'Select a client or enter a direct MT5 login']);exit;}
        if(dbVal("SELECT id FROM crm_master_accounts WHERE mt5_login=?",[$mt5Login])){echo json_encode(['ok'=>false,'msg'=>'MT5 #'.$mt5Login.' is already registered as a master']);exit;}
        try{
            $newId=dbExec("INSERT INTO crm_master_accounts (client_id,mt5_login,display_name,performance_fee_pct,management_fee_monthly,bio) VALUES (?,?,?,?,?,?)",[$clientId,$mt5Login,$masterName,$feePct,$mgmtFee,$bio]);
        }catch(\Throwable $e){
            $hint=str_contains($e->getMessage(),"doesn't exist")?' — Please run migrate.php to create the required table.':'';
            echo json_encode(['ok'=>false,'msg'=>'Database error: '.$e->getMessage().$hint]);exit;
        }
        audit($admin->id,$admin->name,'register_master','client',$clientId,"Registered MT5 #{$mt5Login} as copy master (fee:{$feePct}%, name:{$masterName})");
        if($clientId)notify('client',$clientId,'Copy Trading Master Account','You have been registered as a copy trading master. Followers can now copy your trades.','copy_status.php');
        echo json_encode(['ok'=>true,'msg'=>'Master registered successfully','id'=>$newId]); exit;
    }
    if ($act==='update_master'){
        $id        =(int)($_POST['id']??0);
        $masterName=trim(strip_tags($_POST['master_name']??''));
        $feePct    =max(0,min(100,(float)($_POST['performance_fee_pct']??20)));
        $mgmtFee   =max(0,(float)($_POST['management_fee_monthly']??0));
        $status    =in_array($_POST['status']??'',['active','paused','suspended'])?$_POST['status']:'active';
        $bio       =trim(strip_tags($_POST['bio']??''));
        dbAffect("UPDATE crm_master_accounts SET display_name=?,performance_fee_pct=?,management_fee_monthly=?,status=?,bio=? WHERE id=?",[$masterName,$feePct,$mgmtFee,$status,$bio,$id]);
        audit($admin->id,$admin->name,'update_master','master',$id,"Updated fee:{$feePct}% status:{$status}");
        echo json_encode(['ok'=>true,'msg'=>'Master settings updated']); exit;
    }

    // ― Masters
    if ($act==='toggle_master_status'){
        $id=$_POST['id']??0; $cur=$_POST['status']??'active';
        $st=$cur==='active'?'paused':'active';
        dbAffect("UPDATE crm_master_accounts SET status=? WHERE id=?",[$st,(int)$id]);
        echo json_encode(['ok'=>true,'status'=>$st]); exit;
    }
    if ($act==='delete_master'){
        $id=(int)($_POST['id']??0);
        $ma=dbRow("SELECT mt5_login FROM crm_master_accounts WHERE id=?",[($id)]);
        if ($ma){
            $subs=apiGet('/api/copytrading/subscriptions');
            $cnt=0; foreach(($subs['subscriptions']??[]) as $s){ if((int)($s['masterLogin']??0)===(int)$ma->mt5_login)$cnt++; }
            if($cnt>0){echo json_encode(['ok'=>false,'msg'=>"Remove {$cnt} follower(s) first"]);exit;}
        }
        dbAffect("DELETE FROM crm_master_accounts WHERE id=?",[($id)]);
        echo json_encode(['ok'=>true]); exit;
    }
    if ($act==='remove_all_followers'){
        $ml=(int)($_POST['master_login']??0);
        if(!$ml){echo json_encode(['ok'=>false,'msg'=>'Invalid master']);exit;}
        $subs=apiGet('/api/copytrading/subscriptions'); $removed=0; $errors=0;
        foreach(($subs['subscriptions']??[]) as $s){
            if((int)($s['masterLogin']??0)!==$ml) continue;
            $id=(int)($s['id']??0); if(!$id) continue;
            $ch=curl_init(API_URL."/api/copytrading/subscriptions/{$id}");
            curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Api-Key: '.API_KEY],CURLOPT_TIMEOUT=>8]);
            $rb=curl_exec($ch); curl_close($ch);
            $rd=json_decode($rb,true)??[]; isset($rd['error'])?$errors++:$removed++;
        }
        echo json_encode(['ok'=>$errors===0,'removed'=>$removed,'errors'=>$errors,'msg'=>"Removed {$removed} follower(s)".($errors?" ({$errors} failed)":'')] ); exit;
    }
    if ($act==='set_instant_fee_master'){
        $login=(int)($_POST['login']??0); $fee=max(0.0,min(100.0,(float)($_POST['fee']??0)));
        $r=apiPut("/api/instantfee/master/{$login}/setpercent?fee={$fee}",[]);
        echo json_encode(['ok'=>($r['success']??false),'fee'=>$fee,'msg'=>$r['message']??$r['error']??'done']); exit;
    }

    // ― Subscriptions
    if ($act==='pause_sub'){
        $id=(int)($_POST['id']??0);
        $r=apiPost("/api/copytrading/subscriptions/{$id}/pause",[]);
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'paused']); exit;
    }
    if ($act==='resume_sub'){
        $id=(int)($_POST['id']??0);
        $r=apiPost("/api/copytrading/subscriptions/{$id}/resume",[]);
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'resumed']); exit;
    }
    if ($act==='delete_sub'){
        $id=(int)($_POST['id']??0);
        $ch=curl_init(API_URL."/api/copytrading/subscriptions/{$id}");
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Api-Key: '.API_KEY,'Content-Type: application/json'],CURLOPT_TIMEOUT=>10]);
        $rb=curl_exec($ch); curl_close($ch); $r=json_decode($rb,true)??[];
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'deleted']); exit;
    }
    if ($act==='set_instant_fee_sub'){
        // update instantFeePercent per subscription (no field in UpdateRequest — use master-level endpoint)
        $login=(int)($_POST['master_login']??0); $fee=max(0.0,min(100.0,(float)($_POST['fee']??0)));
        $r=apiPut("/api/instantfee/master/{$login}/setpercent?fee={$fee}",[]);
        echo json_encode(['ok'=>($r['success']??false),'fee'=>$fee,'msg'=>$r['message']??$r['error']??'done']); exit;
    }

    // ― Performance Fee configs
    if ($act==='save_pf_config'){
        $ml=(int)($_POST['master_login']??0); $fl=(int)($_POST['follower_login']??0);
        $fp=(float)($_POST['fee_percent']??0); $sch=in_array($_POST['schedule']??'',['daily','weekly','monthly'])?$_POST['schedule']:'monthly';
        $sd=(int)($_POST['schedule_day']??1); $sh=(int)($_POST['schedule_hour']??0);
        if($fp<=0||$fp>100){echo json_encode(['ok'=>false,'msg'=>'Fee must be 0.01–100%']);exit;}
        $r=apiPost('/api/performancefee/config',['masterLogin'=>$ml,'followerLogin'=>$fl,'feePercent'=>$fp,'schedule'=>$sch,'scheduleDay'=>$sd,'scheduleHour'=>$sh,'isActive'=>true]);
        echo json_encode(['ok'=>($r['success']??false),'msg'=>$r['message']??$r['error']??'saved']); exit;
    }
    if ($act==='delete_pf_config'){
        $id=(int)($_POST['config_id']??0);
        $ch=curl_init(API_URL."/api/performancefee/config/{$id}");
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Api-Key: '.API_KEY],CURLOPT_TIMEOUT=>10]);
        $rb=curl_exec($ch); curl_close($ch); $r=json_decode($rb,true)??[];
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'deleted']); exit;
    }
    if ($act==='force_settle'){
        $id=(int)($_POST['config_id']??0);
        $r=apiPost("/api/performancefee/process/{$id}",[]);
        $st=$r['status']??''; $fee=number_format((float)($r['feeAmount']??0),2); $profit=number_format((float)($r['followerProfit']??0),2);
        if($st==='ok') echo json_encode(['ok'=>true,'msg'=>"Done. Profit: \${$profit} → Fee: \${$fee}"]);
        elseif($st==='skipped') echo json_encode(['ok'=>true,'msg'=>"Skipped — profit: \${$profit} (no positive profit)"]);
        else echo json_encode(['ok'=>false,'msg'=>'Failed: '.($r['error']??$st?:'unknown')]);
        exit;
    }

    // ― Group fee configs
    if ($act==='save_group_config'){
        $ml=(int)($_POST['master_login']??0); $grp=trim($_POST['mt5_group']??''); $fp=(float)($_POST['fee_percent']??0);
        if(!$grp||$fp<=0||$fp>100){echo json_encode(['ok'=>false,'msg'=>'Group name and fee% (0.01–100) required']);exit;}
        $r=apiPost('/api/performancefee/group-config',['masterLogin'=>$ml,'mt5Group'=>$grp,'feePercent'=>$fp,'isActive'=>true]);
        echo json_encode(['ok'=>($r['success']??false),'msg'=>$r['message']??$r['error']??'saved']); exit;
    }
    if ($act==='delete_group_config'){
        $id=(int)($_POST['config_id']??0);
        $ch=curl_init(API_URL."/api/performancefee/group-config/{$id}");
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['X-Api-Key: '.API_KEY],CURLOPT_TIMEOUT=>10]);
        $rb=curl_exec($ch); curl_close($ch); $r=json_decode($rb,true)??[];
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'deleted']); exit;
    }

    // ― Admin bulk settle
    if ($act==='admin_settle'){
        $body=[
            'masterLogin'       =>(int)($_POST['master_login']??0),
            'followerLogin'     =>(int)($_POST['follower_login']??0),
            'feePercent'        =>(float)($_POST['fee_percent']??0),
            'deductFromFollower'=>($_POST['deduct']??'0')==='1',
            'creditToMaster'    =>($_POST['credit']??'0')==='1',
            'useGroupConfig'    =>($_POST['use_group']??'0')==='1',
            'useIndividualConfig'=>($_POST['use_individual']??'0')==='1',
            'dryRun'            =>($_POST['dry_run']??'0')==='1',
            'sinceDate'         =>$_POST['since_date']??null,
            'comment'           =>substr(trim($_POST['comment']??''),0,200),
        ];
        if(!$body['deductFromFollower']&&!$body['creditToMaster']){echo json_encode(['ok'=>false,'msg'=>'Choose at least one: Deduct from follower or Credit to master']);exit;}
        $r=apiPost('/api/performancefee/admin-settle',$body);
        if(isset($r['results'])){
            $cnt=count($r['results']); $total=array_sum(array_column(array_filter($r['results'],fn($x)=>($x['status']??'')==='ok'),'feeAmount'));
            echo json_encode(['ok'=>true,'msg'=>"Processed {$cnt} follower(s). Total fee: \$".number_format($total,2),'dry_run'=>(bool)$body['dryRun'],'results'=>$r['results']]);
        } else {
            echo json_encode(['ok'=>false,'msg'=>$r['error']??$r['message']??'Unknown error']);
        }
        exit;
    }

    // ― Fee log reversal
    if ($act==='reverse_fee_log'){
        $id=(int)($_POST['log_id']??0);
        $r=apiPost("/api/performancefee/logs/{$id}/reverse",[]);
        echo json_encode(['ok'=>($r['success']??false),'msg'=>$r['message']??$r['error']??'done']); exit;
    }

    // ― Balance Ops
    if ($act==='do_balance_op'){
        $login=(int)($_POST['login']??0); $opType=$_POST['op_type']??''; $amount=(float)($_POST['amount']??0); $comment=substr(trim($_POST['comment']??''),0,200);
        $allowed=['deposit','withdraw','credit','credit_remove','bonus','correction'];
        if(!$login||!in_array($opType,$allowed,true)||$amount<=0){echo json_encode(['ok'=>false,'msg'=>'Invalid parameters']);exit;}
        $ep=match($opType){'deposit'=>'/api/balance/deposit','withdraw'=>'/api/balance/withdraw','credit'=>'/api/balance/credit','credit_remove'=>'/api/balance/credit/remove','bonus'=>'/api/balance/bonus','correction'=>'/api/balance/correction'};
        $res=apiPost($ep,['login'=>$login,'amount'=>$amount,'comment'=>$comment]);
        $ok=($res['success']??false)||isset($res['dealId']);
        $cid=(int)dbVal("SELECT id FROM crm_clients WHERE mt5_login=?",[$login]);
        if(!$cid) $cid=(int)dbVal("SELECT client_id FROM crm_client_accounts WHERE mt5_login=?",[$login]);
        dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,deal_id,comment,performed_by,status,error_msg) VALUES(?,?,?,?,?,?,?,?,?)",
            [$cid,$login,$opType,$amount,$res['dealId']??0,$comment,$admin->id,$ok?'ok':'failed',$ok?null:($res['error']??'error')]);
        echo json_encode(['ok'=>$ok,'msg'=>$ok?"Done. Deal ID: ".($res['dealId']??'N/A'):($res['error']??'MT5 error')]); exit;
    }

    // ― Account lookup
    if ($act==='lookup_account'){
        $login=(int)($_POST['login']??0);
        if(!$login){echo json_encode(['ok'=>false,'msg'=>'No login']);exit;}
        $acc=apiGet('/api/account/'.$login);
        if(!empty($acc['login']))
            echo json_encode(['ok'=>true,'name'=>$acc['name']??'','balance'=>$acc['balance']??0,'equity'=>$acc['equity']??0,'group'=>$acc['group']??'']);
        else
            echo json_encode(['ok'=>false,'msg'=>$acc['error']??'Not found']);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Page data ─────────────────────────────────────────────────────────────────
$activeTab = preg_replace('/[^a-z_]/','', $_GET['tab'] ?? 'masters');
$csrf = csrf_token();

// Clients with MT5 login for register modal
$crmClientsForSelect = dbRows("SELECT id,first_name,last_name,email,mt5_login FROM crm_clients WHERE mt5_login>0 ORDER BY first_name,last_name");

// Masters from DB
$masters = dbRows("SELECT ma.*,
    CASE WHEN ma.display_name IS NOT NULL AND ma.display_name!='' THEN ma.display_name
         WHEN c.first_name IS NOT NULL THEN CONCAT_WS(' ',c.first_name,c.last_name)
         ELSE CONCAT('MT5 #',ma.mt5_login) END AS master_display,
    c.email AS client_email
    FROM crm_master_accounts ma LEFT JOIN crm_clients c ON c.id=ma.client_id ORDER BY ma.created_at DESC");

// API subscriptions
$subsResp = apiGet('/api/copytrading/subscriptions');
$allSubs  = array_values(array_filter($subsResp['subscriptions']??[], 'is_array'));

// Follower counts per master login
$followerCnt = [];
foreach ($allSubs as $s){ $ml=(int)($s['masterLogin']??0); $followerCnt[$ml]=($followerCnt[$ml]??0)+1; }

// Live MT5 balances per master
$masterLive = [];
foreach ($masters as $m){
    $acc=apiGet('/api/account/'.(int)$m->mt5_login);
    if(!empty($acc['balance'])) $masterLive[(int)$m->mt5_login]=$acc;
}

// Client maps (primary + secondary accounts)
$clientByLogin = [];
foreach (dbRows("SELECT id,first_name,last_name,email,mt5_login FROM crm_clients WHERE mt5_login>0") as $c)
    $clientByLogin[(int)$c->mt5_login]=$c;
foreach (dbRows("SELECT ca.mt5_login, c.id, c.first_name, c.last_name, c.email FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id") as $_sa)
    if (!isset($clientByLogin[(int)$_sa->mt5_login])) $clientByLogin[(int)$_sa->mt5_login]=$_sa;

$masterByLogin = [];
foreach ($masters as $m) $masterByLogin[(int)$m->mt5_login]=$m;

// Performance fee configs
$pfCfgRes  = apiGet('/api/performancefee/configs');
$pfCfgRaw  = $pfCfgRes['value']??(isset($pfCfgRes[0])?$pfCfgRes:[]);
$pfConfigs = array_values(array_filter(is_array($pfCfgRaw)?$pfCfgRaw:[], 'is_array'));

// Group fee configs
$grpCfgRes  = apiGet('/api/performancefee/group-configs');
$grpCfgRaw  = $grpCfgRes['value']??(isset($grpCfgRes[0])?$grpCfgRes:[]);
$grpConfigs = array_values(array_filter(is_array($grpCfgRaw)?$grpCfgRaw:[], 'is_array'));

// Performance fee logs
$pfLogsRes = apiGet('/api/performancefee/logs?limit=300');
$pfLogsRaw = $pfLogsRes['value']??(isset($pfLogsRes[0])?$pfLogsRes:[]);
$pfLogs    = array_values(array_filter(is_array($pfLogsRaw)?$pfLogsRaw:[], 'is_array'));

// Instant fee data
$ifLogsRes  = apiGet('/api/instantfee/logs?limit=300');
$ifLogsRaw  = $ifLogsRes['logs']??$ifLogsRes['value']??[];
$ifLogs     = array_values(array_filter(is_array($ifLogsRaw)?$ifLogsRaw:[], 'is_array'));
$ifSumRes   = apiGet('/api/instantfee/summary');
$ifSumRaw   = $ifSumRes['summary']??(isset($ifSumRes[0])?$ifSumRes:[]);
$ifSummary  = array_values(array_filter(is_array($ifSumRaw)?$ifSumRaw:[], 'is_array'));

// Balance op history
$bopHistory = dbRows("SELECT * FROM crm_balance_ops ORDER BY created_at DESC LIMIT 200");

// Stats
$activeMasterCnt = count(array_filter($masters, fn($m)=>$m->status==='active'));
$totalFollowers  = count($allSubs);
$activeFollowers = count(array_filter($allSubs, fn($s)=>$s['isActive']??false));
$totalPfFees     = array_sum(array_column(array_filter($pfLogs, fn($l)=>in_array($l['status']??'',['ok','manual'])), 'feeAmount'));
$totalIfFees     = array_sum(array_map(fn($r)=>(float)($r['totalFee']??0), $ifSummary));
$totalIfTrades   = array_sum(array_map(fn($r)=>(int)($r['tradeCount']??0), $ifSummary));
$activeIfSubs    = count(array_filter($allSubs, fn($s)=>((float)($s['instantFeePercent']??0))>0));

$pageTitle='Copy Trading Advanced'; $pageSection='copy_trading_advanced';
ob_start(); ?>
<style>
/* ── Tabs ─────────────────────────────────────────────────────────────────── */
.cta-tabs{display:flex;gap:4px;border-bottom:2px solid var(--bor);margin-bottom:22px;flex-wrap:wrap}
.cta-tab{padding:9px 18px;border-radius:8px 8px 0 0;font-size:13px;font-weight:600;cursor:pointer;border:1px solid transparent;border-bottom:none;color:var(--fg2);background:transparent;transition:.15s;white-space:nowrap}
.cta-tab:hover{background:var(--bg2);color:var(--fg)}
.cta-tab.active{background:var(--bg2);color:var(--acc);border-color:var(--bor);border-bottom-color:var(--bg2);margin-bottom:-2px}
.cta-panel{display:none}.cta-panel.active{display:block}
/* ── Stats strip ─────────────────────────────────────────────────────────── */
.cta-stats{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px}
.cta-stat{flex:1;min-width:120px;background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:14px 16px}
.cta-stat-lbl{font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.05em}
.cta-stat-val{font-size:21px;font-weight:700;margin-top:3px}
/* ── Cards ───────────────────────────────────────────────────────────────── */
.cta-card{background:var(--bg2);border:1px solid var(--bor);border-radius:12px;padding:20px 24px;margin-bottom:18px}
.cta-card-hdr{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:8px}
.cta-card-ttl{font-size:15px;font-weight:700;display:flex;align-items:center;gap:7px}
/* ── Tables ──────────────────────────────────────────────────────────────── */
.ctat-wrap{overflow-x:auto}
.ctat{width:100%;border-collapse:collapse;font-size:13px}
.ctat th{padding:9px 11px;background:var(--bg2);color:var(--fg2);text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;white-space:nowrap}
.ctat td{padding:9px 11px;border-bottom:1px solid var(--bor);vertical-align:middle}
.ctat tr:last-child td{border-bottom:none}
.ctat tr:hover td{background:rgba(255,255,255,.02)}
/* ── Badges ──────────────────────────────────────────────────────────────── */
.bdg{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600}
.bdg-g{background:rgba(34,197,94,.15);color:#22c55e}
.bdg-y{background:rgba(234,179,8,.15);color:#eab308}
.bdg-r{background:rgba(239,68,68,.15);color:#ef4444}
.bdg-b{background:rgba(99,102,241,.15);color:#818cf8}
.bdg-s{background:rgba(100,116,139,.15);color:#94a3b8}
.bdg-p{background:rgba(168,85,247,.15);color:#c084fc}
/* ── Toolbar / filters ───────────────────────────────────────────────────── */
.cta-tb{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:14px}
.cta-tb .form-control{max-width:200px;font-size:13px}
/* ── Sub-tabs (for fee history) ──────────────────────────────────────────── */
.cta-stabs{display:flex;gap:6px;margin-bottom:16px}
.cta-stab{padding:6px 16px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;border:1px solid var(--bor);background:var(--bg2);color:var(--fg2)}
.cta-stab.active{background:var(--acc);color:#fff;border-color:var(--acc)}
/* ── Modals ──────────────────────────────────────────────────────────────── */
.cta-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:2000;align-items:center;justify-content:center}
.cta-modal.open{display:flex}
.cta-mbox{background:var(--bg2);border:1px solid var(--bor);border-radius:14px;padding:26px 30px;width:460px;max-width:95vw;box-shadow:0 8px 40px rgba(0,0,0,.5)}
/* ── Toast ───────────────────────────────────────────────────────────────── */
#cta-toast{position:fixed;bottom:20px;right:20px;padding:12px 22px;border-radius:8px;color:#fff;font-size:13px;font-weight:600;z-index:9999;display:none;box-shadow:0 4px 14px rgba(0,0,0,.4);transition:opacity .4s}
/* ── Form helpers ────────────────────────────────────────────────────────── */
.cta-row{display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px}
.cta-fg{display:flex;flex-direction:column;gap:4px}
.cta-fg label{font-size:12px;font-weight:600;color:var(--fg2);text-transform:uppercase}
/* ── Sheet cards (report) ────────────────────────────────────────────────── */
.sh-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;margin-bottom:16px}
.sh-card{display:flex;align-items:center;gap:10px;padding:10px 14px;background:var(--bg);border:1.5px solid var(--bor);border-radius:9px;cursor:pointer;transition:.15s}
.sh-card:hover,.sh-card.sel{border-color:var(--acc)}
.sh-card.sel{background:rgba(37,99,235,.08)}
.sh-card input{display:none}
.sh-icon{width:30px;height:30px;border-radius:7px;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:13px}
.sh-lbl strong{display:block;font-size:12px;font-weight:600}
.sh-lbl span{font-size:11px;color:var(--fg2)}
.sh-tick{width:16px;height:16px;border-radius:50%;border:2px solid var(--bor);display:flex;align-items:center;justify-content:center;font-size:8px;color:transparent;transition:.15s;flex-shrink:0;margin-left:auto}
.sh-card.sel .sh-tick{border-color:var(--acc);background:var(--acc);color:#fff}
@media(max-width:720px){.cta-bop-grid,.cta-rep-grid{grid-template-columns:1fr!important}}
</style>

<!-- ── Page header ────────────────────────────────────────────────────────── -->
<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:16px">
    <div>
        <h1 style="font-size:22px;font-weight:700;margin:0"><i class="fa-solid fa-copy" style="color:var(--acc)"></i> Copy Trading Advanced</h1>
        <div style="font-size:12px;color:var(--fg2);margin-top:2px">Full control — Masters · Followers · Performance Fee · Instant Fee · Balance · Reports</div>
    </div>
</div>

<!-- ── Stats ─────────────────────────────────────────────────────────────── -->
<div class="cta-stats">
    <div class="cta-stat"><div class="cta-stat-lbl">Active Masters</div><div class="cta-stat-val" style="color:var(--acc)"><?= $activeMasterCnt ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Total Followers</div><div class="cta-stat-val"><?= $totalFollowers ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Copying</div><div class="cta-stat-val" style="color:#22c55e"><?= $activeFollowers ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Paused</div><div class="cta-stat-val" style="color:#eab308"><?= $totalFollowers-$activeFollowers ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Perf Fee Collected</div><div class="cta-stat-val" style="color:#22c55e">$<?= number_format($totalPfFees,2) ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Instant Fee Collected</div><div class="cta-stat-val" style="color:#22c55e">$<?= number_format($totalIfFees,2) ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Instant Fee Trades</div><div class="cta-stat-val"><?= number_format($totalIfTrades) ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Instant Fee Configs</div><div class="cta-stat-val"><?= $activeIfSubs ?> active</div></div>
</div>

<!-- ── Tabs ───────────────────────────────────────────────────────────────── -->
<div class="cta-tabs">
    <?php $tabs=[['masters','fa-crown','Masters'],['followers','fa-users','All Followers'],['perf_fee','fa-percent','Performance Fee'],['instant_fee','fa-bolt-lightning','Instant Fee'],['fee_history','fa-receipt','Fee History'],['balance_ops','fa-coins','Balance Ops'],['reports','fa-file-excel','Reports']];
    foreach($tabs as [$tk,$ti,$tl]): ?>
    <div class="cta-tab <?= $activeTab===$tk?'active':'' ?>" onclick="ctaTab('<?= $tk ?>')"><i class="fa-solid <?= $ti ?>"></i> <?= $tl ?></div>
    <?php endforeach; ?>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 1 — MASTERS
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='masters'?'active':'' ?>" id="tab-masters">
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Master Accounts</div>
        <div style="display:flex;gap:8px;align-items:center">
            <input type="text" id="m-srch" class="form-control" placeholder="Search…" style="max-width:220px;font-size:13px" oninput="filterMasters()">
            <button class="btn btn-sm btn-primary" onclick="openModal('modal-reg-master')"><i class="fa-solid fa-plus"></i> Register Master</button>
        </div>
    </div>
    <?php if(empty($masters)): ?><div class="alert alert-info"><i class="fa-solid fa-info-circle"></i> No master accounts yet. <button class="btn btn-sm btn-primary" onclick="openModal('modal-reg-master')"><i class="fa-solid fa-plus"></i> Register First Master</button></div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat" id="mstr-tbl">
        <thead><tr><th>#</th><th>MT5 Login</th><th>Name</th><th>Email</th><th>Balance</th><th>Equity</th><th>Group</th><th>Followers</th><th>Instant Fee %</th><th>Perf Fee %</th><th>Status</th><th>Earned</th><th>Actions</th></tr></thead>
        <tbody>
        <?php $n=1; foreach($masters as $m):
            $ml=(int)$m->mt5_login; $live=$masterLive[$ml]??null; $fc=$followerCnt[$ml]??0;
            $sc=match($m->status){'active'=>'bdg-g','paused'=>'bdg-y',default=>'bdg-r'};
            $grp=$live['group']??'—';
        ?>
        <tr id="mrow-<?= $m->id ?>">
            <td><?= $n++ ?></td>
            <td><code style="font-size:12px">#<?= e($m->mt5_login) ?></code></td>
            <td style="font-weight:600"><?= e($m->master_display) ?></td>
            <td style="font-size:12px;color:var(--fg2)"><?= e($m->client_email??'') ?></td>
            <td style="color:#22c55e;font-weight:600">$<?= $live?number_format($live['balance'],2):'—' ?></td>
            <td>$<?= $live?number_format($live['equity']??0,2):'—' ?></td>
            <td><span class="bdg bdg-s" style="font-size:10px"><?= e($grp) ?></span></td>
            <td><span class="bdg <?= $fc>0?'bdg-b':'bdg-s' ?>"><?= $fc ?></span></td>
            <td>
                <span id="ifd-<?= $ml ?>" style="font-weight:600;color:var(--acc)">—</span>
                <button class="btn btn-xs btn-outline" style="margin-left:5px" onclick="openIFModal(<?= $ml ?>)">✎</button>
            </td>
            <td><?= number_format((float)$m->performance_fee_pct,2) ?>%</td>
            <td><span class="bdg <?= $sc ?>" id="mst-<?= $m->id ?>"><?= ucfirst(e($m->status)) ?></span></td>
            <td style="color:#22c55e">$<?= number_format((float)$m->total_earned,2) ?></td>
            <td style="white-space:nowrap;display:flex;gap:4px;flex-wrap:wrap">
                <button class="btn btn-xs <?= $m->status==='active'?'btn-warning':'btn-primary' ?>" id="mtogbtn-<?= $m->id ?>"
                    onclick="toggleMaster(<?= $m->id ?>,'<?= e($m->status) ?>',this)" title="<?= $m->status==='active'?'Pause':'Activate' ?>">
                    <i class="fa-solid fa-<?= $m->status==='active'?'pause':'play' ?>"></i>
                </button>
                <button class="btn btn-xs btn-outline" title="Edit Settings" onclick="openEditMaster(<?= $m->id ?>,<?= json_encode(e($m->master_display)) ?>,<?= (float)$m->performance_fee_pct ?>,<?= (float)($m->management_fee_monthly??0) ?>,'<?= e($m->status) ?>',<?= json_encode(e($m->bio??'')) ?>)"><i class="fa-solid fa-gear"></i></button>
                <?php if($fc>0): ?>
                <button class="btn btn-xs btn-warning" title="Remove All Followers" onclick="removeAllFollowers(<?= $ml ?>,<?= $fc ?>,this)"><i class="fa-solid fa-users-slash"></i></button>
                <button class="btn btn-xs btn-danger" title="Has followers — remove first" onclick="ctaToast('Remove all followers first','#ef4444')"><i class="fa-solid fa-trash"></i></button>
                <?php else: ?>
                <button class="btn btn-xs btn-danger" title="Delete" onclick="deleteMaster(<?= $m->id ?>,'<?= e(addslashes($m->master_display)) ?>',this)"><i class="fa-solid fa-trash"></i></button>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 2 — ALL FOLLOWERS
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='followers'?'active':'' ?>" id="tab-followers">
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-users" style="color:#818cf8"></i> All Followers (<?= count($allSubs) ?>)</div>
    </div>
    <div class="cta-tb">
        <select id="f-mstr" class="form-control" onchange="filterFollowers()">
            <option value="">All Masters</option>
            <?php foreach($masters as $m): ?><option value="<?= (int)$m->mt5_login ?>"><?= e($m->master_display) ?> (#<?= $m->mt5_login ?>)</option><?php endforeach; ?>
        </select>
        <select id="f-stat" class="form-control" onchange="filterFollowers()">
            <option value="">All Statuses</option>
            <option value="copying">Copying</option>
            <option value="paused">Paused</option>
            <option value="none">No Engine</option>
        </select>
        <input type="text" id="f-srch" class="form-control" placeholder="Search login / name…" oninput="filterFollowers()">
        <span id="f-cnt" style="font-size:12px;color:var(--fg2);white-space:nowrap"></span>
    </div>
    <?php if(empty($allSubs)): ?><div class="alert alert-info"><i class="fa-solid fa-info-circle"></i> No subscriptions found.</div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat" id="fol-tbl">
        <thead><tr><th>#</th><th>Login</th><th>Name / Email</th><th>Master</th><th>Balance</th><th>Equity</th><th>Group</th><th>Mode</th><th>×Lots</th><th>Inst.Fee%</th><th>Copies</th><th>Status</th><th>Since</th><th>Actions</th></tr></thead>
        <tbody id="ftbody">
        <?php $n=1; foreach($allSubs as $s):
            $fl=(int)($s['followerLogin']??0); $ml=(int)($s['masterLogin']??0);
            $cli=$clientByLogin[$fl]??null;
            $nm=$s['followerName']??($cli?trim(($cli->first_name??'').' '.($cli->last_name??'')):'');
            $em=$cli->email??'';
            $mname=$masterByLogin[$ml]->master_display??('Master #'.$ml);
            $isAct=(bool)($s['isActive']??false);
            $mode=strtoupper($s['copyMode']??'RATIO');
            $mult=number_format((float)($s['lotMultiplier']??1),2);
            $iFee=number_format((float)($s['instantFeePercent']??0),2);
            $copied=$s['copiedTrades']??$s['totalCopied']??null;
            $failed=(int)($s['failedTrades']??$s['totalFailed']??0);
            $subId=(int)($s['id']??0);
            $created=$s['createdAt']??'';
            $liveF=$clientByLogin[$fl]??null;
            $statVal=$isAct?'copying':'paused';
        ?>
        <tr id="frow-<?= $subId ?>" data-master="<?= $ml ?>" data-status="<?= $statVal ?>" data-search="<?= strtolower(e($fl.' '.$nm.' '.$em.' '.$mname)) ?>">
            <td><?= $n++ ?></td>
            <td><code style="font-size:12px">#<?= e($fl) ?></code></td>
            <td><?= $nm?'<div style="font-weight:600">'.e($nm).'</div>':'' ?><?= $em?'<div style="font-size:11px;color:var(--fg2)">'.e($em).'</div>':'' ?><?= (!$nm&&!$em)?'<span style="color:var(--fg2)">—</span>':'' ?></td>
            <td style="font-size:12px"><?= e($mname) ?></td>
            <td style="font-size:12px;color:#22c55e">—</td>
            <td style="font-size:12px">—</td>
            <td style="font-size:11px;color:var(--fg2)">—</td>
            <td style="font-size:11px"><?= $mode ?></td>
            <td style="font-size:12px">×<?= $mult ?></td>
            <td style="font-size:12px"><?= $iFee?>0?'<span style="color:#f59e0b;font-weight:600">'.$iFee.'%</span>':'<span style="color:var(--fg2)">0%</span>' ?></td>
            <td style="font-size:12px"><?= $copied!==null?'<span style="color:#22c55e;font-weight:600">'.(int)$copied.'</span>'.($failed>0?' <span style="color:#ef4444">⚠'.$failed.'</span>':''):'—' ?></td>
            <td><span class="bdg <?= $isAct?'bdg-g':'bdg-y' ?>"><?= $isAct?'Copying':'Paused' ?></span></td>
            <td style="font-size:11px"><?= $created?date('d M Y',strtotime($created)):'—' ?></td>
            <td style="white-space:nowrap;display:flex;gap:4px">
                <button class="btn btn-xs <?= $isAct?'btn-warning':'btn-primary' ?>" onclick="subAct('<?= $isAct?'pause_sub':'resume_sub' ?>',<?= $subId ?>,this)" title="<?= $isAct?'Pause':'Resume' ?>"><i class="fa-solid fa-<?= $isAct?'pause':'play' ?>"></i></button>
                <button class="btn btn-xs btn-danger" onclick="removeSub(<?= $subId ?>,this)" title="Remove"><i class="fa-solid fa-user-minus"></i></button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 3 — PERFORMANCE FEE
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='perf_fee'?'active':'' ?>" id="tab-perf_fee">

<?php
// per-master followers for the fee form (first master or selected)
$pfMasterLogin = (int)($_GET['pf_master']??($masters[0]->mt5_login??0));
$pfFollowers   = $pfMasterLogin ? array_filter($allSubs, fn($s)=>(int)($s['masterLogin']??0)===$pfMasterLogin) : [];
$pfCfgsByMstr  = array_filter($pfConfigs, fn($c)=>(int)($c['masterLogin']??0)===$pfMasterLogin);
$grpCfgsByMstr = array_filter($grpConfigs, fn($c)=>(int)($c['masterLogin']??0)===$pfMasterLogin);
?>

<!-- Master selector -->
<div class="cta-card" style="margin-bottom:14px;padding:14px 20px">
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
        <label style="font-size:12px;font-weight:600;color:var(--fg2);white-space:nowrap">Select Master:</label>
        <select id="pf-mstr-sel" class="form-control" style="max-width:280px" onchange="window.location='?tab=perf_fee&pf_master='+this.value">
            <option value="0">— select master —</option>
            <?php foreach($masters as $m): ?><option value="<?= (int)$m->mt5_login ?>" <?= (int)$m->mt5_login===$pfMasterLogin?'selected':'' ?>><?= e($m->master_display) ?> (#<?= $m->mt5_login ?>)</option><?php endforeach; ?>
        </select>
        <?php if($pfMasterLogin): ?><span style="font-size:12px;color:var(--fg2)"><?= count($pfFollowers) ?> followers · <?= count($pfCfgsByMstr) ?> fee configs</span><?php endif; ?>
    </div>
</div>

<?php if($pfMasterLogin): ?>
<!-- ── Add / Edit Performance Fee Config ──────────────────────────────────── -->
<div class="cta-card">
    <div class="cta-card-hdr"><div class="cta-card-ttl"><i class="fa-solid fa-plus-circle" style="color:#22c55e"></i> Set Performance Fee</div></div>
    <p style="font-size:13px;color:var(--fg2);margin:0 0 14px">Master earns X% of follower's net closed-trade profit at the scheduled time.</p>
    <div id="pf-msg" class="alert" style="display:none;margin-bottom:12px"></div>
    <div class="cta-row">
        <div class="cta-fg" style="min-width:200px">
            <label>Follower Account</label>
            <select id="pf-fl" class="form-control">
                <option value="0" style="font-weight:700;color:#22c55e">★ All Followers</option>
                <?php foreach($pfFollowers as $s): $fl=(int)($s['followerLogin']??0); $fn=$s['followerName']??('#'.$fl); $hasC=count(array_filter($pfCfgsByMstr,fn($c)=>(int)($c['followerLogin']??0)===$fl))>0; ?>
                <option value="<?= $fl ?>" <?= $hasC?'style="color:#a78bfa"':'' ?>><?= e($fn) ?> (#<?= $fl ?>) <?= $hasC?'✓':'' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="cta-fg" style="min-width:110px">
            <label>Fee % of Profit</label>
            <input type="number" id="pf-fee" class="form-control" step="0.01" min="0.01" max="100" style="width:110px" placeholder="e.g. 20">
        </div>
        <div class="cta-fg">
            <label>Schedule</label>
            <select id="pf-sch" class="form-control" onchange="togglePfDay()" style="min-width:130px">
                <option value="monthly">Monthly</option>
                <option value="weekly">Weekly</option>
                <option value="daily">Daily</option>
            </select>
        </div>
        <div class="cta-fg" id="pf-dayf">
            <label id="pf-lbl-day">Day of Month (1–28)</label>
            <input type="number" id="pf-day" class="form-control" min="1" max="28" value="1" style="width:120px">
        </div>
        <div class="cta-fg">
            <label>Hour UTC (0–23)</label>
            <input type="number" id="pf-hour" class="form-control" min="0" max="23" value="0" style="width:100px">
        </div>
        <div class="cta-fg" style="justify-content:flex-end">
            <button class="btn btn-primary" onclick="savePfConfig()"><i class="fa-solid fa-save"></i> Save</button>
        </div>
    </div>
</div>

<!-- ── Group-based Fee Rules ──────────────────────────────────────────────── -->
<div class="cta-card" style="border-color:rgba(168,85,247,.4);background:rgba(168,85,247,.04)">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-layer-group" style="color:#c084fc"></i> Group-based Fee Rules</div>
    </div>
    <p style="font-size:13px;color:var(--fg2);margin:0 0 14px">Set a different fee % per MT5 group. Used during Admin Settle with "Use Group Config".</p>
    <div id="grp-msg" class="alert" style="display:none;margin-bottom:12px"></div>
    <div class="cta-row">
        <div class="cta-fg" style="min-width:220px;flex:2">
            <label>MT5 Group (exact name)</label>
            <input type="text" id="grp-name" class="form-control" placeholder="e.g. real\retail">
        </div>
        <div class="cta-fg" style="min-width:120px">
            <label>Fee % of Profit</label>
            <input type="number" id="grp-fee" class="form-control" step="0.01" min="0.01" max="100" placeholder="20" style="width:120px">
        </div>
        <div class="cta-fg" style="justify-content:flex-end">
            <button class="btn btn-primary" style="background:var(--purple);border-color:var(--purple)" onclick="saveGroupConfig()"><i class="fa-solid fa-save"></i> Save Group Rule</button>
        </div>
    </div>
    <?php if(!empty($grpCfgsByMstr)): ?>
    <div class="ctat-wrap" style="margin-top:12px">
    <table class="ctat"><thead><tr><th>MT5 Group</th><th>Fee %</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach($grpCfgsByMstr as $gc): ?>
    <tr><td><code><?= e($gc['mt5Group']??'') ?></code></td>
    <td style="font-weight:600;color:#c084fc"><?= number_format((float)($gc['feePercent']??0),2) ?>%</td>
    <td><span class="bdg <?= ($gc['isActive']??true)?'bdg-g':'bdg-r' ?>"><?= ($gc['isActive']??true)?'Active':'Paused' ?></span></td>
    <td><button class="btn btn-xs btn-danger" onclick="deleteGroupCfg(<?= (int)($gc['id']??0) ?>,this)"><i class="fa-solid fa-trash"></i></button></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</div>

<!-- ── Per-Follower Fee Configs ───────────────────────────────────────────── -->
<?php if(!empty($pfCfgsByMstr)): ?>
<div class="cta-card">
    <div class="cta-card-ttl" style="margin-bottom:14px"><i class="fa-solid fa-list" style="color:var(--acc)"></i> Per-Follower Fee Configs</div>
    <div class="ctat-wrap"><table class="ctat"><thead><tr><th>Follower</th><th>Fee %</th><th>Schedule</th><th>Last Run</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach($pfCfgsByMstr as $cfg):
        $fl=(int)($cfg['followerLogin']??0); $fname='#'.$fl;
        foreach($pfFollowers as $s){ if((int)($s['followerLogin']??0)===$fl){ $fname=e($s['followerName']??$fname)." (#{$fl})"; break; } }
        $sch=ucfirst($cfg['schedule']??'monthly');
        if(($cfg['schedule']??'')==='monthly') $sch.=' day '.($cfg['scheduleDay']??1);
        elseif(($cfg['schedule']??'')==='weekly') $sch.=' '.(['','Mon','Tue','Wed','Thu','Fri','Sat','Sun'][$cfg['scheduleDay']??1]??'day '.($cfg['scheduleDay']??1));
        $sch.=' '.str_pad($cfg['scheduleHour']??0,2,'0',STR_PAD_LEFT).':00 UTC';
        $lr=$cfg['lastProcessedAt']?date('d M Y H:i',strtotime($cfg['lastProcessedAt'])).' UTC':'Never';
    ?>
    <tr><td><?= $fname ?></td>
    <td style="font-weight:600;color:var(--acc)"><?= number_format((float)($cfg['feePercent']??0),2) ?>%</td>
    <td style="font-size:12px"><?= $sch ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= $lr ?></td>
    <td><span class="bdg <?= ($cfg['isActive']??true)?'bdg-g':'bdg-r' ?>"><?= ($cfg['isActive']??true)?'Active':'Paused' ?></span></td>
    <td style="white-space:nowrap;display:flex;gap:4px">
        <button class="btn btn-xs btn-success" title="Force Run Now" onclick="forceSettle(<?= (int)($cfg['id']??0) ?>,this)"><i class="fa-solid fa-bolt"></i> Run Now</button>
        <button class="btn btn-xs btn-danger" title="Delete" onclick="deletePfConfig(<?= (int)($cfg['id']??0) ?>,this)"><i class="fa-solid fa-trash"></i></button>
    </td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>
<?php endif; ?>

<!-- ── Admin Bulk Settle ───────────────────────────────────────────────────── -->
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-coins" style="color:#f59e0b"></i> Admin Bulk Settle</div>
        <span style="font-size:12px;color:var(--fg2)">Settle fees for this master immediately</span>
    </div>
    <div id="settle-res" class="alert" style="display:none;margin-bottom:14px"></div>
    <div id="settle-results" style="display:none;margin-bottom:14px"></div>
    <div class="cta-row">
        <div class="cta-fg" style="min-width:180px">
            <label>Follower</label>
            <select id="as-fl" class="form-control">
                <option value="0">★ All Active Followers</option>
                <?php foreach($pfFollowers as $s): $fl=(int)($s['followerLogin']??0); $fn=$s['followerName']??'#'.$fl; ?>
                <option value="<?= $fl ?>"><?= e($fn) ?> (#<?= $fl ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="cta-fg" style="min-width:110px">
            <label>Fee % (or 0=auto)</label>
            <input type="number" id="as-fee" class="form-control" min="0" max="100" step="0.01" value="0" style="width:110px" placeholder="0 = auto">
        </div>
        <div class="cta-fg" style="min-width:160px">
            <label>Since Date (optional)</label>
            <input type="date" id="as-since" class="form-control">
        </div>
        <div class="cta-fg" style="min-width:180px">
            <label>Comment</label>
            <input type="text" id="as-comment" class="form-control" value="Admin fee settlement" style="max-width:200px">
        </div>
    </div>
    <div class="cta-row" style="margin-bottom:14px">
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer"><input type="checkbox" id="as-deduct" checked style="accent-color:var(--acc)"> Deduct from Follower</label>
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer"><input type="checkbox" id="as-credit" checked style="accent-color:var(--acc)"> Credit to Master</label>
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer"><input type="checkbox" id="as-grp" style="accent-color:var(--acc)"> Use Group Config</label>
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer"><input type="checkbox" id="as-indiv" style="accent-color:var(--acc)"> Use Individual Config</label>
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer"><input type="checkbox" id="as-dry" style="accent-color:orange"> 🔍 Dry Run (preview only)</label>
    </div>
    <div style="display:flex;gap:8px">
        <button class="btn btn-primary" onclick="adminSettle(false)"><i class="fa-solid fa-play"></i> Run Settlement</button>
        <button class="btn btn-outline" onclick="adminSettle(true)"><i class="fa-solid fa-eye"></i> Preview (Dry Run)</button>
    </div>
</div>

<?php else: ?>
<div class="alert alert-info"><i class="fa-solid fa-info-circle"></i> Select a master above to manage its performance fee settings.</div>
<?php endif; ?>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 4 — INSTANT FEE
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='instant_fee'?'active':'' ?>" id="tab-instant_fee">

<!-- Stats -->
<div class="cta-stats" style="margin-bottom:18px">
    <div class="cta-stat"><div class="cta-stat-lbl">Total Collected</div><div class="cta-stat-val" style="color:#22c55e">$<?= number_format($totalIfFees,2) ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Trades Charged</div><div class="cta-stat-val"><?= number_format($totalIfTrades) ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Active Configs</div><div class="cta-stat-val"><?= $activeIfSubs ?></div></div>
    <div class="cta-stat"><div class="cta-stat-lbl">Log Records</div><div class="cta-stat-val"><?= count($ifLogs) ?></div></div>
</div>

<!-- Configure per subscription -->
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-sliders" style="color:#f59e0b"></i> Configure Instant Fee per Master</div>
        <span style="font-size:12px;color:var(--fg2)"><?= count($allSubs) ?> subscriptions</span>
    </div>
    <p style="font-size:13px;color:var(--fg2);margin:0 0 14px">Set instant fee % per master. Fee is deducted from follower's account and deposited to master immediately when a copied trade closes in profit. Set to 0 to disable.</p>
    <?php if(empty($allSubs)): ?><div class="alert alert-info">No subscriptions found.</div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat">
        <thead><tr><th>ID</th><th>Master</th><th>Followers (Count)</th><th>Current Instant Fee</th><th>Set Fee %</th></tr></thead>
        <tbody>
        <?php
        // Group by master for this view
        $subsByMstr=[];
        foreach($allSubs as $s){ $ml=(int)($s['masterLogin']??0); $subsByMstr[$ml][]=$s; }
        foreach($masters as $m):
            $ml=(int)$m->mt5_login; if(!isset($subsByMstr[$ml])) continue;
            $subs=$subsByMstr[$ml]; $cnt=count($subs);
            $ifPct=(float)($subs[0]['instantFeePercent']??0);
        ?>
        <tr>
            <td style="color:var(--fg2);font-size:12px">Master</td>
            <td><strong><?= e($m->master_display) ?></strong> <code style="font-size:11px">#<?= $ml ?></code></td>
            <td><span class="bdg bdg-b"><?= $cnt ?> follower<?= $cnt!==1?'s':'' ?></span></td>
            <td id="iff-disp-<?= $ml ?>"><?= $ifPct>0?'<span class="bdg bdg-y">'.$ifPct.'%</span>':'<span class="bdg bdg-s">Disabled</span>' ?></td>
            <td>
                <div style="display:flex;align-items:center;gap:8px">
                    <input type="number" id="iff-<?= $ml ?>" value="<?= $ifPct ?>" min="0" max="100" step="0.1" style="width:80px;padding:5px 8px;border-radius:6px;border:1px solid var(--bor);background:var(--bg);color:inherit;font-size:13px">
                    <button class="btn btn-xs btn-primary" onclick="saveIFSub(<?= $ml ?>,this)"><i class="fa-solid fa-floppy-disk"></i> Save</button>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<!-- Summary by master/pair -->
<?php if(!empty($ifSummary)): ?>
<div class="cta-card">
    <div class="cta-card-hdr"><div class="cta-card-ttl"><i class="fa-solid fa-chart-bar" style="color:#818cf8"></i> Summary by Master</div></div>
    <div class="ctat-wrap"><table class="ctat">
        <thead><tr><th>Master Login</th><th>Follower Login</th><th>Symbol</th><th>Trade Count</th><th>Total Fee</th></tr></thead>
        <tbody>
        <?php foreach($ifSummary as $sr):
            $sml=(int)($sr['masterLogin']??0); $sfl=(int)($sr['followerLogin']??0);
            $mName=$masterByLogin[$sml]->master_display??('#'.$sml);
            $fCli=$clientByLogin[$sfl]??null; $fName=$fCli?trim(($fCli->first_name??'').' '.($fCli->last_name??'')):'#'.$sfl;
        ?>
        <tr>
            <td><?= e($mName) ?></td>
            <td><?= e($fName) ?> <span style="color:var(--fg2);font-size:11px">#<?= $sfl ?></span></td>
            <td style="font-size:12px"><?= e($sr['symbol']??'—') ?></td>
            <td style="font-weight:600"><?= number_format((int)($sr['tradeCount']??0)) ?></td>
            <td style="font-weight:700;color:#22c55e">$<?= number_format((float)($sr['totalFee']??0),2) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<!-- Instant fee log -->
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-clock-rotate-left" style="color:#f59e0b"></i> Instant Fee Log (<?= count($ifLogs) ?> records)</div>
        <div style="display:flex;gap:8px">
            <select id="ifl-mstr" class="form-control" onchange="filterIfLog()" style="max-width:180px"><option value="">All Masters</option><?php foreach($masters as $m): ?><option value="<?= (int)$m->mt5_login ?>"><?= e($m->master_display) ?></option><?php endforeach; ?></select>
            <input type="date" id="ifl-from" class="form-control" onchange="filterIfLog()">
            <input type="date" id="ifl-to" class="form-control" onchange="filterIfLog()">
        </div>
    </div>
    <?php if(empty($ifLogs)): ?><div class="alert alert-info">No instant fee logs.</div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat"><thead><tr><th>ID</th><th>Date</th><th>Master</th><th>Follower</th><th>Symbol</th><th>Lots</th><th>Fee Amount</th><th>Deal ID</th></tr></thead>
    <tbody id="ifl-tbody">
    <?php foreach($ifLogs as $l):
        $lml=(int)($l['masterLogin']??0); $lfl=(int)($l['followerLogin']??0);
        $mname=$masterByLogin[$lml]->master_display??('#'.$lml);
        $flci=$clientByLogin[$lfl]??null; $fname=$flci?trim(($flci->first_name??'').' '.($flci->last_name??'')):'#'.$lfl;
        $dt=$l['createdAt']??$l['closedAt']??'';
    ?>
    <tr data-master="<?= $lml ?>" data-date="<?= $dt?date('Y-m-d',strtotime($dt)):'' ?>">
        <td style="font-size:11px"><?= (int)($l['id']??0) ?></td>
        <td style="font-size:12px;white-space:nowrap"><?= $dt?date('d M Y H:i',strtotime($dt)):'—' ?></td>
        <td style="font-size:12px"><?= e($mname) ?></td>
        <td style="font-size:12px"><?= e($fname) ?><div style="font-size:10px;color:var(--fg2)">#<?= $lfl ?></div></td>
        <td style="font-size:12px"><?= e($l['symbol']??'—') ?></td>
        <td style="font-size:12px"><?= number_format((float)($l['lots']??0),2) ?></td>
        <td style="font-weight:600;color:#22c55e">$<?= number_format((float)($l['feeAmount']??0),2) ?></td>
        <td style="font-size:11px;color:var(--fg2)"><?= (int)($l['dealId']??0)?:'—' ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 5 — FEE HISTORY (Performance Fee Logs)
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='fee_history'?'active':'' ?>" id="tab-fee_history">
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-clock-rotate-left" style="color:#a78bfa"></i> Performance Fee History (<?= count($pfLogs) ?> records)</div>
    </div>
    <div class="cta-tb">
        <select id="ph-mstr" class="form-control" onchange="filterPH()"><option value="">All Masters</option><?php foreach($masters as $m): ?><option value="<?= (int)$m->mt5_login ?>"><?= e($m->master_display) ?></option><?php endforeach; ?></select>
        <select id="ph-stat" class="form-control" onchange="filterPH()"><option value="">All Statuses</option><option value="ok">Paid (ok)</option><option value="manual">Manual</option><option value="skipped">Skipped</option><option value="reversed">Reversed</option></select>
        <input type="date" id="ph-from" class="form-control" onchange="filterPH()">
        <input type="date" id="ph-to" class="form-control" onchange="filterPH()">
        <span id="ph-cnt" style="font-size:12px;color:var(--fg2);white-space:nowrap"></span>
    </div>
    <?php if(empty($pfLogs)): ?><div class="alert alert-info">No performance fee logs.</div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat"><thead><tr><th>ID</th><th>Date</th><th>Master</th><th>Follower</th><th>Symbol</th><th>Lots</th><th>Follower Profit</th><th>Fee %</th><th>Fee Amount</th><th>Period</th><th>Status</th><th>Action</th></tr></thead>
    <tbody id="ph-tbody">
    <?php foreach($pfLogs as $l):
        $lml=(int)($l['masterLogin']??0); $lfl=(int)($l['followerLogin']??0);
        $mname=$masterByLogin[$lml]->master_display??('#'.$lml);
        $flci=$clientByLogin[$lfl]??null; $fname=$flci?trim(($flci->first_name??'').' '.($flci->last_name??'')):'';
        $st=$l['status']??''; $sc=match($st){'ok'=>'bdg-g','manual'=>'bdg-b','skipped'=>'bdg-s','reversed'=>'bdg-r',default=>'bdg-s'};
        $dt=$l['processedAt']??$l['settledAt']??$l['createdAt']??'';
        $ps=$l['periodStart']??''; $pe=$l['periodEnd']??'';
        $profit=(float)($l['followerProfit']??0);
    ?>
    <tr id="phrow-<?= (int)($l['id']??0) ?>" data-master="<?= $lml ?>" data-status="<?= e($st) ?>" data-date="<?= $dt?date('Y-m-d',strtotime($dt)):'' ?>">
        <td style="font-size:11px"><?= (int)($l['id']??0) ?></td>
        <td style="font-size:12px;white-space:nowrap"><?= $dt?date('d M Y H:i',strtotime($dt)):'—' ?></td>
        <td style="font-size:12px"><?= e($mname) ?></td>
        <td style="font-size:12px"><?= $fname?e($fname):'<span style="color:var(--fg2)">#'.$lfl.'</span>' ?><?= $fname?'<div style="font-size:10px;color:var(--fg2)">#'.$lfl.'</div>':'' ?></td>
        <td style="font-size:12px"><?= e($l['symbol']??'—') ?></td>
        <td style="font-size:12px"><?= number_format((float)($l['lots']??0),2) ?></td>
        <td style="font-size:12px;<?= $profit>=0?'color:#22c55e':'color:#ef4444' ?>">$<?= number_format($profit,2) ?></td>
        <td style="font-size:12px"><?= number_format((float)($l['feePercent']??0),2) ?>%</td>
        <td style="font-weight:600;color:#22c55e">$<?= number_format((float)($l['feeAmount']??0),2) ?></td>
        <td style="font-size:11px;color:var(--fg2)"><?= ($ps&&$pe)?date('M d',strtotime($ps)).' → '.date('M d',strtotime($pe)):'—' ?></td>
        <td><span class="bdg <?= $sc ?>"><?= ucfirst($st) ?></span></td>
        <td>
            <?php if(in_array($st,['ok','manual'])): ?>
            <button class="btn btn-xs btn-outline" onclick="reverseFeeLog(<?= (int)($l['id']??0) ?>,this)" title="Reverse this fee"><i class="fa-solid fa-rotate-left"></i> Reverse</button>
            <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 6 — BALANCE OPS
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='balance_ops'?'active':'' ?>" id="tab-balance_ops">
<div style="display:grid;grid-template-columns:380px 1fr;gap:18px;align-items:start" class="cta-bop-grid">
<div class="cta-card">
    <div class="cta-card-ttl" style="margin-bottom:16px"><i class="fa-solid fa-coins" style="color:#f59e0b"></i> Perform Balance Operation</div>
    <div id="bop-msg" class="alert" style="display:none;margin-bottom:14px"></div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">MT5 Login</label>
    <div style="display:flex;gap:8px;margin-bottom:4px">
        <input type="number" id="bop-login" class="form-control" placeholder="e.g. 10001" oninput="lookupBop(this.value)" style="flex:1">
        <button class="btn btn-sm btn-outline" onclick="lookupBop(document.getElementById('bop-login').value)"><i class="fa-solid fa-search"></i></button>
    </div>
    <div id="bop-acct" style="font-size:12px;color:var(--fg2);min-height:16px;margin-bottom:14px"></div>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Operation Type</label>
    <select id="bop-type" class="form-control" style="margin-bottom:14px">
        <option value="deposit">Deposit</option>
        <option value="withdraw">Withdraw</option>
        <option value="credit">Credit</option>
        <option value="credit_remove">Credit Remove</option>
        <option value="bonus">Bonus</option>
        <option value="correction">Correction</option>
    </select>
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Amount</label>
    <input type="number" id="bop-amount" class="form-control" placeholder="0.00" step="0.01" min="0.01" style="margin-bottom:14px">
    <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Comment</label>
    <input type="text" id="bop-comment" class="form-control" placeholder="Optional" maxlength="200" style="margin-bottom:18px">
    <button class="btn btn-primary" style="width:100%" onclick="doBalanceOp()"><i class="fa-solid fa-check"></i> Execute</button>
</div>
<div class="cta-card">
    <div class="cta-card-hdr">
        <div class="cta-card-ttl"><i class="fa-solid fa-history" style="color:#818cf8"></i> History (last 200)</div>
        <input type="text" id="bop-srch" class="form-control" placeholder="Filter by login…" oninput="filterBop()" style="max-width:150px;font-size:13px">
    </div>
    <?php if(empty($bopHistory)): ?><div style="padding:20px;text-align:center;color:var(--fg2);font-size:13px">No operations yet.</div>
    <?php else: ?>
    <div class="ctat-wrap"><table class="ctat" id="bop-tbl">
        <thead><tr><th>Date</th><th>MT5 Login</th><th>Type</th><th>Amount</th><th>Deal ID</th><th>Comment</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach($bopHistory as $b): ?>
        <tr data-login="<?= (int)$b->mt5_login ?>">
            <td style="font-size:11px;white-space:nowrap"><?= date('d M Y H:i',strtotime($b->created_at)) ?></td>
            <td><code style="font-size:12px">#<?= e($b->mt5_login) ?></code></td>
            <td style="text-transform:capitalize;font-size:12px"><?= e(str_replace('_',' ',$b->op_type)) ?></td>
            <td style="font-weight:600;color:#22c55e">$<?= number_format((float)$b->amount,2) ?></td>
            <td style="font-size:11px;color:var(--fg2)"><?= $b->deal_id?e($b->deal_id):'—' ?></td>
            <td style="font-size:12px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($b->comment??'') ?>"><?= e($b->comment??'—') ?></td>
            <td><span class="bdg <?= $b->status==='ok'?'bdg-g':'bdg-r' ?>"><?= ucfirst($b->status) ?></span></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════════════════════
     TAB 7 — REPORTS
════════════════════════════════════════════════════════════════════════════════ -->
<div class="cta-panel <?= $activeTab==='reports'?'active':'' ?>" id="tab-reports">
<?php if(isset($_GET['err'])): ?><div class="alert alert-danger" style="margin-bottom:16px"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($_GET['err']) ?></div><?php endif; ?>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px" class="cta-rep-grid">
<div class="cta-card">
    <div class="cta-card-ttl" style="margin-bottom:16px"><i class="fa-solid fa-file-excel" style="color:#22c55e"></i> Export XLSX Report</div>
    <p style="font-size:13px;color:var(--fg2);margin:0 0 14px">Choose sheets, set a date range, and download the Excel workbook.</p>
    <form id="rep-form" method="GET" target="_blank">
        <input type="hidden" name="dl_xlsx" value="1">
        <?php echo csrf_field(); ?>
        <div style="margin-bottom:14px">
            <div style="font-size:12px;font-weight:600;color:var(--fg2);text-transform:uppercase;margin-bottom:10px">Sheets to include</div>
            <div style="display:flex;gap:8px;margin-bottom:8px">
                <button type="button" class="btn btn-xs btn-outline" onclick="setAllSheets(true)">Select All</button>
                <button type="button" class="btn btn-xs btn-outline" onclick="setAllSheets(false)">Deselect All</button>
                <span id="sh-cnt" style="font-size:12px;color:var(--fg2);align-self:center"></span>
            </div>
            <div class="sh-grid">
                <?php foreach([
                    ['perf','Performance Fees','Scheduled settlements','fa-calendar-check','rgba(37,99,235,.15)','#2563eb'],
                    ['instant','Instant Fees','Per-trade deductions','fa-bolt-lightning','rgba(234,179,8,.15)','#ca8a04'],
                    ['profit','Profit Fee','Admin profit-fee','fa-sack-dollar','rgba(239,68,68,.15)','#dc2626'],
                    ['admin','Admin Fee','Layer-2 settlements','fa-building-columns','rgba(168,85,247,.15)','#9333ea'],
                    ['copy','Copy Trade Logs','Every trade copied','fa-arrow-right-arrow-left','rgba(34,197,94,.15)','#16a34a'],
                    ['balance','Balance Operations','Deposits, withdrawals','fa-money-bill-transfer','rgba(20,184,166,.15)','#0d9488'],
                ] as [$k,$lbl,$desc,$ic,$bg,$fg]): ?>
                <label class="sh-card sel" id="shcard-<?= $k ?>" onclick="toggleSheet(this)">
                    <input type="checkbox" name="sheets[]" value="<?= $k ?>" checked>
                    <div class="sh-icon" style="background:<?= $bg ?>;color:<?= $fg ?>"><i class="fa-solid <?= $ic ?>"></i></div>
                    <div class="sh-lbl"><strong><?= $lbl ?></strong><span><?= $desc ?></span></div>
                    <div class="sh-tick"><i class="fa-solid fa-check"></i></div>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="grid-form-2" style="margin-bottom:16px">
            <div><label style="font-size:12px;font-weight:600;color:var(--fg2);display:block;margin-bottom:5px">From</label><input type="date" name="from" id="rep-from" class="form-control" value="<?= date('Y-m-01') ?>"></div>
            <div><label style="font-size:12px;font-weight:600;color:var(--fg2);display:block;margin-bottom:5px">To</label><input type="date" name="to" id="rep-to" class="form-control" value="<?= date('Y-m-d') ?>"></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
            <span style="font-size:12px;color:var(--fg2);align-self:center">Quick:</span>
            <button type="button" class="btn btn-xs btn-outline" onclick="repRange(7)">7 days</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repRange(30)">30 days</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repRange(90)">90 days</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repThisMonth()">This Month</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repLastMonth()">Last Month</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repThisYear()">This Year</button>
            <button type="button" class="btn btn-xs btn-outline" onclick="repAllTime()">All Time</button>
        </div>
        <button type="submit" id="rep-dl" class="btn btn-success" style="width:100%;padding:11px"><i class="fa-solid fa-file-arrow-down"></i> Download XLSX</button>
    </form>
</div>
<div class="cta-card">
    <div class="cta-card-ttl" style="margin-bottom:16px"><i class="fa-solid fa-chart-bar" style="color:#818cf8"></i> Quick Stats (All Time)</div>
    <?php
    $pfPaid=count(array_filter($pfLogs,fn($l)=>in_array($l['status']??'',['ok','manual'])));
    $pfSkipped=count(array_filter($pfLogs,fn($l)=>($l['status']??'')==='skipped'));
    $pfReversed=count(array_filter($pfLogs,fn($l)=>($l['status']??'')==='reversed'));
    $bopDep=array_sum(array_column(array_filter($bopHistory,fn($b)=>$b->op_type==='deposit'&&$b->status==='ok'),'amount'));
    $bopWit=array_sum(array_column(array_filter($bopHistory,fn($b)=>$b->op_type==='withdraw'&&$b->status==='ok'),'amount'));
    ?>
    <?php foreach([
        ['Performance Fees Paid','$'.number_format($totalPfFees,2).' ('.$pfPaid.' records)','#22c55e'],
        ['Instant Fees Collected','$'.number_format($totalIfFees,2).' ('.count($ifLogs).' logs)','#22c55e'],
        ['Settlements Skipped',$pfSkipped.' records','#eab308'],
        ['Fee Reversals',$pfReversed.' records','#ef4444'],
        ['Balance Deposits (CT)','$'.number_format($bopDep,2),'#22c55e'],
        ['Balance Withdrawals (CT)','$'.number_format($bopWit,2),'#ef4444'],
    ] as [$lbl,$val,$col]): ?>
    <div style="display:flex;justify-content:space-between;padding:10px 12px;background:var(--bg);border-radius:8px;margin-bottom:8px">
        <span style="font-size:13px"><?= $lbl ?></span>
        <span style="font-weight:700;color:<?= $col ?>"><?= $val ?></span>
    </div>
    <?php endforeach; ?>
</div>
</div>
</div>

<!-- ── Register Master Modal ────────────────────────────────────────────────── -->
<div class="cta-modal" id="modal-reg-master">
    <div class="cta-mbox" style="width:540px">
        <h3 style="margin:0 0 6px"><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Register Copy Trading Master</h3>
        <p style="font-size:13px;color:var(--fg2);margin:0 0 16px">Register a CRM client or any MT5 login as a copy trading master.</p>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Client (must have MT5 account)</label>
        <select id="rm-client" class="form-control" style="margin-bottom:10px" onchange="document.getElementById('rm-mt5d').value=''">
            <option value="">— select CRM client —</option>
            <?php foreach($crmClientsForSelect as $cc): ?>
            <option value="<?= $cc->id ?>"><?= e(trim($cc->first_name.' '.$cc->last_name)) ?> — MT5: <?= $cc->mt5_login ?> (<?= e($cc->email) ?>)</option>
            <?php endforeach; ?>
        </select>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">— OR — Direct MT5 Login <span style="font-size:11px;color:var(--fg2)">(any MT5 account, even without CRM record)</span></label>
        <input type="number" id="rm-mt5d" class="form-control" placeholder="Enter MT5 login number" style="margin-bottom:10px" oninput="if(this.value)document.getElementById('rm-client').value=''">
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Display Name <span style="font-size:11px;color:var(--fg2)">(leave blank to auto-fill)</span></label>
        <input type="text" id="rm-name" class="form-control" placeholder="e.g. John's Fund" style="margin-bottom:10px">
        <div class="grid-form-2" style="margin-bottom:10px">
            <div><label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Performance Fee %</label><input type="number" id="rm-fee" class="form-control" value="20" step="0.5" min="0" max="100"></div>
            <div><label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Monthly Mgmt Fee ($)</label><input type="number" id="rm-mgmt" class="form-control" value="0" step="1" min="0"></div>
        </div>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Bio / Description</label>
        <textarea id="rm-bio" class="form-control" rows="2" placeholder="Shown to followers…" style="margin-bottom:14px"></textarea>
        <div id="rm-msg" class="alert" style="display:none;margin-bottom:12px"></div>
        <div style="display:flex;gap:10px">
            <button class="btn btn-primary" style="flex:1" onclick="submitRegMaster()"><i class="fa-solid fa-crown"></i> Register as Master</button>
            <button class="btn btn-outline" onclick="closeModal('modal-reg-master')">Cancel</button>
        </div>
    </div>
</div>

<!-- ── Edit Master Modal ──────────────────────────────────────────────────── -->
<div class="cta-modal" id="modal-edit-master">
    <div class="cta-mbox">
        <h3 style="margin:0 0 16px"><i class="fa-solid fa-pen"></i> Edit Master Settings</h3>
        <input type="hidden" id="em-id">
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Display Name</label>
        <input type="text" id="em-name" class="form-control" placeholder="Display name" style="margin-bottom:10px">
        <div class="grid-form-2" style="margin-bottom:10px">
            <div><label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Performance Fee %</label><input type="number" id="em-fee" class="form-control" step="0.5" min="0" max="100"></div>
            <div><label style="font-size:12px;font-weight:600;display:block;margin-bottom:4px">Monthly Mgmt Fee ($)</label><input type="number" id="em-mgmt" class="form-control" step="1" min="0"></div>
        </div>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Status</label>
        <select id="em-status" class="form-control" style="margin-bottom:10px">
            <option value="active">Active</option>
            <option value="paused">Paused</option>
            <option value="suspended">Suspended</option>
        </select>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:5px">Bio</label>
        <textarea id="em-bio" class="form-control" rows="2" style="margin-bottom:14px"></textarea>
        <div id="em-msg" class="alert" style="display:none;margin-bottom:12px"></div>
        <div style="display:flex;gap:10px">
            <button class="btn btn-primary" style="flex:1" onclick="submitEditMaster()"><i class="fa-solid fa-save"></i> Save Changes</button>
            <button class="btn btn-outline" onclick="closeModal('modal-edit-master')">Cancel</button>
        </div>
    </div>
</div>

<!-- ── Instant Fee Modal ──────────────────────────────────────────────────── -->
<div class="cta-modal" id="modal-if">
    <div class="cta-mbox">
        <h3 style="margin:0 0 6px"><i class="fa-solid fa-bolt-lightning" style="color:#f59e0b"></i> Set Instant Fee</h3>
        <p style="font-size:13px;color:var(--fg2);margin:0 0 16px">Set instant fee % for master <strong id="if-login-lbl"></strong>. Deducted from follower per profitable copied trade close.</p>
        <label style="font-size:12px;font-weight:600;display:block;margin-bottom:6px">Instant Fee %</label>
        <div style="position:relative;margin-bottom:14px">
            <input type="number" id="if-inp" class="form-control" step="0.1" min="0" max="100" style="padding-right:32px">
            <span style="position:absolute;right:10px;top:50%;transform:translateY(-50%);color:var(--fg2);font-size:13px">%</span>
        </div>
        <div id="if-err" class="alert alert-danger" style="display:none;margin-bottom:12px"></div>
        <div style="display:flex;gap:10px">
            <button class="btn btn-success" style="flex:1" onclick="saveIFMaster()"><i class="fa-solid fa-check"></i> Save</button>
            <button class="btn btn-outline" onclick="closeModal('modal-if')">Cancel</button>
        </div>
    </div>
</div>

<div id="cta-toast"></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const _csrf = <?= json_encode($csrf) ?>;
const _pfML = <?= (int)$pfMasterLogin ?>;

// ── Tab switching ────────────────────────────────────────────────────────────
const _tabs=['masters','followers','perf_fee','instant_fee','fee_history','balance_ops','reports'];
function ctaTab(n){
    _tabs.forEach(t=>{
        document.getElementById('tab-'+t)?.classList.toggle('active',t===n);
    });
    document.querySelectorAll('.cta-tab').forEach((el,i)=>el.classList.toggle('active',_tabs[i]===n));
    history.replaceState(null,'','?tab='+n+(n==='perf_fee'&&_pfML?'&pf_master='+_pfML:''));
}

// ── Generic helpers ──────────────────────────────────────────────────────────
function ctaToast(msg,bg){
    const t=document.getElementById('cta-toast');
    t.textContent=msg; t.style.background=bg||'#334155';
    t.style.display='block'; t.style.opacity='1';
    setTimeout(()=>{t.style.opacity='0';setTimeout(()=>t.style.display='none',400);},3200);
}
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}
function ctaPost(data){
    data['_ajax']='1'; data['_csrf']=_csrf;
    const fd=new FormData();
    Object.entries(data).forEach(([k,v])=>fd.append(k,v));
    return fetch('copy_trading_advanced',{method:'POST',body:fd}).then(r=>r.json());
}

// ── Masters ──────────────────────────────────────────────────────────────────
function filterMasters(){
    const q=document.getElementById('m-srch').value.toLowerCase();
    document.querySelectorAll('#mstr-tbl tbody tr').forEach(r=>r.style.display=r.textContent.toLowerCase().includes(q)?'':'none');
}
function toggleMaster(id,status,btn){
    btn.disabled=true;
    ctaPost({action:'toggle_master_status',id,status}).then(d=>{
        btn.disabled=false;
        if(d.ok){
            const a=d.status==='active';
            btn.className='btn btn-xs '+(a?'btn-warning':'btn-primary');
            btn.innerHTML='<i class="fa-solid fa-'+(a?'pause':'play')+'"></i>';
            const b=document.getElementById('mst-'+id);
            if(b){b.className='bdg '+(a?'bdg-g':'bdg-y');b.textContent=a?'Active':'Paused';}
            ctaToast(a?'Master activated':'Master paused','#16a34a');
        } else ctaToast(d.msg||'Error','#ef4444');
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function deleteMaster(id,name,btn){
    if(!confirm('Delete master "'+name+'"? Cannot be undone.'))return;
    btn.disabled=true;
    ctaPost({action:'delete_master',id}).then(d=>{
        if(d.ok){document.getElementById('mrow-'+id)?.remove();ctaToast('Master deleted','#16a34a');}
        else{btn.disabled=false;ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function removeAllFollowers(ml,cnt,btn){
    if(!confirm('Remove ALL '+cnt+' follower(s) from master #'+ml+'? They will stop copying.'))return;
    btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    ctaPost({action:'remove_all_followers',master_login:ml}).then(d=>{
        btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-users-slash"></i>';
        if(d.ok||d.removed>0){
            ctaToast(d.msg||'Done','#16a34a');
            const b=btn.closest('tr')?.querySelectorAll('td')[7];
            if(b)b.innerHTML='<span class="bdg bdg-s">0</span>';
        } else ctaToast(d.msg||'Error','#ef4444');
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}

// Instant fee modal (per master)
let _ifML=0;
function openIFModal(login){
    _ifML=login;
    document.getElementById('if-login-lbl').textContent='#'+login;
    document.getElementById('if-inp').value='';
    document.getElementById('if-err').style.display='none';
    openModal('modal-if');
}
function saveIFMaster(){
    const fee=parseFloat(document.getElementById('if-inp').value);
    const err=document.getElementById('if-err');
    if(isNaN(fee)||fee<0||fee>100){err.textContent='Enter 0–100';err.style.display='block';return;}
    err.style.display='none';
    ctaPost({action:'set_instant_fee_master',login:_ifML,fee}).then(d=>{
        if(d.ok){
            const sp=document.getElementById('ifd-'+_ifML);
            if(sp)sp.textContent=parseFloat(d.fee).toFixed(2)+'%';
            closeModal('modal-if');
            ctaToast('Instant fee updated to '+parseFloat(d.fee).toFixed(2)+'%','#16a34a');
        } else{err.textContent=d.msg||'Failed';err.style.display='block';}
    });
}
document.getElementById('modal-if').addEventListener('click',e=>{if(e.target===e.currentTarget)closeModal('modal-if');});
document.getElementById('modal-reg-master').addEventListener('click',e=>{if(e.target===e.currentTarget)closeModal('modal-reg-master');});
document.getElementById('modal-edit-master').addEventListener('click',e=>{if(e.target===e.currentTarget)closeModal('modal-edit-master');});

// ── Register Master ──────────────────────────────────────────────────────────
function submitRegMaster(){
    const cid=document.getElementById('rm-client').value;
    const mt5=document.getElementById('rm-mt5d').value.trim();
    const name=document.getElementById('rm-name').value.trim();
    const fee=document.getElementById('rm-fee').value;
    const mgmt=document.getElementById('rm-mgmt').value;
    const bio=document.getElementById('rm-bio').value.trim();
    const msg=document.getElementById('rm-msg');
    if(!cid&&!mt5){msg.className='alert alert-danger';msg.textContent='Select a client or enter a direct MT5 login';msg.style.display='block';return;}
    msg.style.display='none';
    ctaPost({action:'register_master',client_id:cid,mt5_login_direct:mt5,master_name:name,performance_fee_pct:fee,management_fee_monthly:mgmt,bio}).then(d=>{
        if(d.ok){closeModal('modal-reg-master');ctaToast('Master registered successfully','#16a34a');setTimeout(()=>location.reload(),1000);}
        else{msg.className='alert alert-danger';msg.textContent=d.msg||'Failed';msg.style.display='block';}
    }).catch(e=>{msg.className='alert alert-danger';msg.textContent=e.message;msg.style.display='block';});
}

// ── Edit Master ──────────────────────────────────────────────────────────────
function openEditMaster(id,name,fee,mgmt,status,bio){
    document.getElementById('em-id').value=id;
    document.getElementById('em-name').value=name;
    document.getElementById('em-fee').value=fee;
    document.getElementById('em-mgmt').value=mgmt;
    document.getElementById('em-status').value=status;
    document.getElementById('em-bio').value=bio;
    document.getElementById('em-msg').style.display='none';
    openModal('modal-edit-master');
}
function submitEditMaster(){
    const id=document.getElementById('em-id').value;
    const name=document.getElementById('em-name').value.trim();
    const fee=document.getElementById('em-fee').value;
    const mgmt=document.getElementById('em-mgmt').value;
    const status=document.getElementById('em-status').value;
    const bio=document.getElementById('em-bio').value.trim();
    const msg=document.getElementById('em-msg');
    msg.style.display='none';
    ctaPost({action:'update_master',id,master_name:name,performance_fee_pct:fee,management_fee_monthly:mgmt,status,bio}).then(d=>{
        if(d.ok){closeModal('modal-edit-master');ctaToast('Master updated','#16a34a');setTimeout(()=>location.reload(),1000);}
        else{msg.className='alert alert-danger';msg.textContent=d.msg||'Failed';msg.style.display='block';}
    }).catch(e=>{msg.className='alert alert-danger';msg.textContent=e.message;msg.style.display='block';});
}

// ── Followers ────────────────────────────────────────────────────────────────
function filterFollowers(){
    const mf=document.getElementById('f-mstr').value;
    const sf=document.getElementById('f-stat').value;
    const q=document.getElementById('f-srch').value.toLowerCase().trim();
    let cnt=0;
    document.querySelectorAll('#ftbody tr').forEach(r=>{
        const sv=r.dataset.status;
        // map status filter values
        const sm=!sf||(sf==='copying'&&sv==='copying')||(sf==='paused'&&sv==='paused')||(sf==='none'&&sv==='none');
        const show=(!mf||r.dataset.master===mf)&&sm&&(!q||r.dataset.search.includes(q));
        r.style.display=show?'':'none';
        if(show){cnt++;r.cells[0].textContent=cnt;}
    });
    const el=document.getElementById('f-cnt');
    if(el)el.textContent='Showing '+cnt+' of <?= count($allSubs) ?>';
}
function subAct(act,id,btn){
    btn.disabled=true; const orig=btn.innerHTML;
    btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    ctaPost({action:act,id}).then(d=>{
        btn.disabled=false;
        if(d.ok){
            const a=act==='resume_sub';
            btn.className='btn btn-xs '+(a?'btn-warning':'btn-primary');
            btn.onclick=()=>subAct(a?'pause_sub':'resume_sub',id,btn);
            btn.innerHTML='<i class="fa-solid fa-'+(a?'pause':'play')+'"></i>';
            const row=btn.closest('tr');
            if(row){row.dataset.status=a?'copying':'paused';const b=row.querySelector('.bdg');if(b){b.className='bdg '+(a?'bdg-g':'bdg-y');b.textContent=a?'Copying':'Paused';}}
            ctaToast(a?'Resumed':'Paused','#16a34a');
        } else{btn.innerHTML=orig;ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;btn.innerHTML=orig;ctaToast(e.message,'#ef4444');});
}
function removeSub(id,btn){
    if(!confirm('Remove this follower from the copy engine?'))return;
    btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    ctaPost({action:'delete_sub',id}).then(d=>{
        if(d.ok){document.getElementById('frow-'+id)?.remove();ctaToast('Follower removed','#16a34a');}
        else{btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-user-minus"></i>';ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}

// ── Performance Fee ──────────────────────────────────────────────────────────
function togglePfDay(){
    const s=document.getElementById('pf-sch').value;
    const f=document.getElementById('pf-dayf'); const l=document.getElementById('pf-lbl-day'); const d=document.getElementById('pf-day');
    if(s==='daily'){f.style.display='none';}
    else if(s==='weekly'){f.style.display='';l.textContent='Day (1=Mon…7=Sun)';d.min=1;d.max=7;d.value=5;}
    else{f.style.display='';l.textContent='Day of Month (1–28)';d.min=1;d.max=28;d.value=1;}
}
function savePfConfig(){
    const fl=parseInt(document.getElementById('pf-fl').value||0);
    const fee=parseFloat(document.getElementById('pf-fee').value||0);
    const sch=document.getElementById('pf-sch').value;
    const day=parseInt(document.getElementById('pf-day')?.value||1);
    const hour=parseInt(document.getElementById('pf-hour').value||0);
    const msg=document.getElementById('pf-msg');
    if(fee<=0||fee>100){msg.className='alert alert-danger';msg.textContent='Fee must be 0.01–100%';msg.style.display='block';return;}
    msg.style.display='none';
    ctaPost({action:'save_pf_config',master_login:_pfML,follower_login:fl,fee_percent:fee,schedule:sch,schedule_day:day,schedule_hour:hour}).then(d=>{
        msg.className='alert alert-'+(d.ok?'success':'danger');
        msg.textContent=d.msg||(d.ok?'Saved':'Failed'); msg.style.display='block';
        if(d.ok)setTimeout(()=>location.reload(),1200);
    }).catch(e=>{msg.className='alert alert-danger';msg.textContent=e.message;msg.style.display='block';});
}
function deletePfConfig(id,btn){
    if(!confirm('Delete this fee rule?'))return;
    btn.disabled=true;
    ctaPost({action:'delete_pf_config',config_id:id}).then(d=>{
        if(d.ok){btn.closest('tr')?.remove();ctaToast('Config deleted','#16a34a');}
        else{btn.disabled=false;ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function forceSettle(id,btn){
    if(!confirm('Force-run fee settlement for config #'+id+'?'))return;
    btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Processing…';
    const msg=document.getElementById('pf-msg');
    ctaPost({action:'force_settle',config_id:id}).then(d=>{
        btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-bolt"></i> Run Now';
        msg.className='alert alert-'+(d.ok?'success':'danger');
        msg.textContent=d.msg||(d.ok?'Done':'Failed'); msg.style.display='block';
        msg.scrollIntoView({behavior:'smooth',block:'nearest'});
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function saveGroupConfig(){
    const grp=document.getElementById('grp-name').value.trim();
    const fee=parseFloat(document.getElementById('grp-fee').value||0);
    const msg=document.getElementById('grp-msg');
    if(!grp||fee<=0||fee>100){msg.className='alert alert-danger';msg.textContent='Group name and fee% (0.01–100) required';msg.style.display='block';return;}
    msg.style.display='none';
    ctaPost({action:'save_group_config',master_login:_pfML,mt5_group:grp,fee_percent:fee}).then(d=>{
        msg.className='alert alert-'+(d.ok?'success':'danger');
        msg.textContent=d.msg||(d.ok?'Saved':'Failed'); msg.style.display='block';
        if(d.ok)setTimeout(()=>location.reload(),1200);
    }).catch(e=>{msg.className='alert alert-danger';msg.textContent=e.message;msg.style.display='block';});
}
function deleteGroupCfg(id,btn){
    if(!confirm('Delete this group fee rule?'))return;
    btn.disabled=true;
    ctaPost({action:'delete_group_config',config_id:id}).then(d=>{
        if(d.ok){btn.closest('tr')?.remove();ctaToast('Config deleted','#16a34a');}
        else{btn.disabled=false;ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function adminSettle(forcePreview){
    const fl=parseInt(document.getElementById('as-fl').value||0);
    const fee=parseFloat(document.getElementById('as-fee').value||0);
    const since=document.getElementById('as-since').value;
    const comment=document.getElementById('as-comment').value;
    const deduct=document.getElementById('as-deduct').checked?'1':'0';
    const credit=document.getElementById('as-credit').checked?'1':'0';
    const useGrp=document.getElementById('as-grp').checked?'1':'0';
    const useInd=document.getElementById('as-indiv').checked?'1':'0';
    const dry=(forcePreview||document.getElementById('as-dry').checked)?'1':'0';
    const res=document.getElementById('settle-res');
    const resD=document.getElementById('settle-results');
    if(deduct==='0'&&credit==='0'){res.className='alert alert-danger';res.textContent='Choose at least one: Deduct or Credit';res.style.display='block';return;}
    res.className='alert alert-info';res.textContent='Processing…';res.style.display='block';resD.style.display='none';
    ctaPost({action:'admin_settle',master_login:_pfML,follower_login:fl,fee_percent:fee,deduct,credit,use_group:useGrp,use_individual:useInd,dry_run:dry,since_date:since,comment}).then(d=>{
        res.className='alert alert-'+(d.ok?'success':'danger');
        res.textContent=(d.dry_run?'[DRY RUN] ':'')+( d.msg||(d.ok?'Done':'Failed') );
        res.style.display='block';
        if(d.ok&&d.results&&d.results.length){
            resD.style.display='block';
            resD.innerHTML='<div class="ctat-wrap"><table class="ctat"><thead><tr><th>Follower</th><th>Status</th><th>Profit</th><th>Fee</th><th>Notes</th></tr></thead><tbody>'+
            d.results.map(r=>'<tr><td>#'+r.followerLogin+'</td><td><span class="bdg '+(r.status==='ok'?'bdg-g':'bdg-y')+'">'+r.status+'</span></td><td>$'+parseFloat(r.followerProfit||0).toFixed(2)+'</td><td style="font-weight:700;color:#22c55e">$'+parseFloat(r.feeAmount||0).toFixed(2)+'</td><td style="font-size:11px">'+( r.error||r.notes||'' )+'</td></tr>').join('')+
            '</tbody></table></div>';
        }
    }).catch(e=>{res.className='alert alert-danger';res.textContent=e.message;res.style.display='block';});
}

// ── Instant Fee ──────────────────────────────────────────────────────────────
function saveIFSub(ml,btn){
    const fee=parseFloat(document.getElementById('iff-'+ml).value||0);
    if(isNaN(fee)||fee<0||fee>100){ctaToast('Enter 0–100','#ef4444');return;}
    btn.disabled=true;
    ctaPost({action:'set_instant_fee_sub',master_login:ml,fee}).then(d=>{
        btn.disabled=false;
        if(d.ok){
            const el=document.getElementById('iff-disp-'+ml);
            if(el)el.innerHTML=fee>0?'<span class="bdg bdg-y">'+fee.toFixed(2)+'%</span>':'<span class="bdg bdg-s">Disabled</span>';
            ctaToast('Instant fee updated to '+fee.toFixed(2)+'%','#16a34a');
        } else ctaToast(d.msg||'Error','#ef4444');
    }).catch(e=>{btn.disabled=false;ctaToast(e.message,'#ef4444');});
}
function filterIfLog(){
    const mf=document.getElementById('ifl-mstr').value;
    const dfr=document.getElementById('ifl-from').value;
    const dto=document.getElementById('ifl-to').value;
    document.querySelectorAll('#ifl-tbody tr').forEach(r=>{
        const show=(!mf||r.dataset.master===mf)&&(!dfr||r.dataset.date>=dfr)&&(!dto||r.dataset.date<=dto);
        r.style.display=show?'':'none';
    });
}

// ── Fee History ──────────────────────────────────────────────────────────────
function filterPH(){
    const mf=document.getElementById('ph-mstr').value;
    const sf=document.getElementById('ph-stat').value;
    const dfr=document.getElementById('ph-from').value;
    const dto=document.getElementById('ph-to').value;
    let cnt=0;
    document.querySelectorAll('#ph-tbody tr').forEach(r=>{
        const show=(!mf||r.dataset.master===mf)&&(!sf||r.dataset.status===sf)&&(!dfr||r.dataset.date>=dfr)&&(!dto||r.dataset.date<=dto);
        r.style.display=show?'':'none';
        if(show)cnt++;
    });
    const el=document.getElementById('ph-cnt');
    if(el)el.textContent=cnt+' records';
}
function reverseFeeLog(id,btn){
    if(!confirm('Reverse fee log #'+id+'? The follower is refunded and master is debited.'))return;
    btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i>';
    ctaPost({action:'reverse_fee_log',log_id:id}).then(d=>{
        if(d.ok){
            const row=document.getElementById('phrow-'+id);
            if(row){const b=row.querySelector('.bdg');if(b){b.className='bdg bdg-r';b.textContent='Reversed';}row.dataset.status='reversed';btn.remove();}
            ctaToast('Fee reversed','#16a34a');
        } else{btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-rotate-left"></i> Reverse';ctaToast(d.msg||'Error','#ef4444');}
    }).catch(e=>{btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-rotate-left"></i> Reverse';ctaToast(e.message,'#ef4444');});
}

// ── Balance Ops ──────────────────────────────────────────────────────────────
let _bopTimer=null;
function lookupBop(v){
    const info=document.getElementById('bop-acct');
    clearTimeout(_bopTimer);
    if(!v||parseInt(v)<=0){info.textContent='';return;}
    info.textContent='⏳ Looking up…';
    _bopTimer=setTimeout(()=>{
        ctaPost({action:'lookup_account',login:parseInt(v)}).then(d=>{
            if(d.ok)info.innerHTML='<strong style="color:var(--acc)">'+d.name+'</strong> · $'+parseFloat(d.balance||0).toFixed(2)+' bal · $'+parseFloat(d.equity||0).toFixed(2)+' eq · <em>'+d.group+'</em>';
            else info.textContent=d.msg||'Not found';
        }).catch(()=>info.textContent='');
    },400);
}
function doBalanceOp(){
    const login=parseInt(document.getElementById('bop-login').value||0);
    const opType=document.getElementById('bop-type').value;
    const amount=parseFloat(document.getElementById('bop-amount').value||0);
    const comment=document.getElementById('bop-comment').value;
    const msg=document.getElementById('bop-msg');
    if(!login||amount<=0){msg.className='alert alert-danger';msg.textContent='Enter a valid login and amount > 0';msg.style.display='block';return;}
    if(!confirm('Execute '+opType.replace('_',' ')+' $'+amount.toFixed(2)+' on #'+login+'?'))return;
    ctaPost({action:'do_balance_op',login,op_type:opType,amount:amount.toFixed(2),comment}).then(d=>{
        msg.className='alert alert-'+(d.ok?'success':'danger');
        msg.textContent=d.msg||(d.ok?'Done':'Failed'); msg.style.display='block';
        if(d.ok)setTimeout(()=>location.reload(),1600);
    }).catch(e=>{msg.className='alert alert-danger';msg.textContent='Error: '+e.message;msg.style.display='block';});
}
function filterBop(){
    const q=document.getElementById('bop-srch').value.toLowerCase();
    document.querySelectorAll('#bop-tbl tbody tr').forEach(r=>r.style.display=!q||r.dataset.login.includes(q)?'':'none');
}

// ── Reports ──────────────────────────────────────────────────────────────────
function toggleSheet(lbl){
    const cb=lbl.querySelector('input[type=checkbox]');
    cb.checked=!cb.checked; lbl.classList.toggle('sel',cb.checked); updShCount();
}
function setAllSheets(c){
    document.querySelectorAll('.sh-card').forEach(l=>{l.querySelector('input').checked=c;l.classList.toggle('sel',c);}); updShCount();
}
function updShCount(){
    const t=document.querySelectorAll('.sh-card input').length;
    const s=document.querySelectorAll('.sh-card input:checked').length;
    const el=document.getElementById('sh-cnt'); if(el)el.textContent=s+' of '+t+' selected';
    const btn=document.getElementById('rep-dl'); if(btn)btn.disabled=s===0;
}
document.querySelectorAll('.sh-card').forEach(c=>c.addEventListener('click',e=>e.preventDefault()));
updShCount();
document.getElementById('rep-form').addEventListener('submit',function(e){
    const c=document.querySelectorAll('.sh-card input:checked').length;
    if(c===0){e.preventDefault();return;}
    const btn=document.getElementById('rep-dl');
    btn.disabled=true; btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Generating…';
    setTimeout(()=>{btn.disabled=false;btn.innerHTML='<i class="fa-solid fa-file-arrow-down"></i> Download XLSX';},20000);
});
function fmtD(d){return d.toISOString().split('T')[0];}
function repRange(days){const t=new Date(),f=new Date();f.setDate(f.getDate()-days);document.getElementById('rep-from').value=fmtD(f);document.getElementById('rep-to').value=fmtD(t);}
function repThisMonth(){const n=new Date();document.getElementById('rep-from').value=fmtD(new Date(n.getFullYear(),n.getMonth(),1));document.getElementById('rep-to').value=fmtD(n);}
function repLastMonth(){const n=new Date();const y=n.getMonth()===0?n.getFullYear()-1:n.getFullYear();const m=n.getMonth()===0?11:n.getMonth()-1;document.getElementById('rep-from').value=fmtD(new Date(y,m,1));document.getElementById('rep-to').value=fmtD(new Date(y,m+1,0));}
function repThisYear(){const n=new Date();document.getElementById('rep-from').value=fmtD(new Date(n.getFullYear(),0,1));document.getElementById('rep-to').value=fmtD(n);}
function repAllTime(){document.getElementById('rep-from').value='2020-01-01';document.getElementById('rep-to').value=fmtD(new Date());}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
