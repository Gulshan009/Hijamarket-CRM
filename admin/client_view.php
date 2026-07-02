<?php
register_shutdown_function(function() {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR])) {
        error_log('client_view FATAL: '.$e['message'].' in '.$e['file'].':'.$e['line']);
    }
});
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$_cvMlmEnabled = (dbVal("SELECT `value` FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1") !== '0');
$_cvPxEnabled  = false;
try {
    $_cvPx = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '');
    $_cvPxEnabled = ($_cvPx->query("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1")->fetchColumn() !== '0');
} catch (\Throwable $_e) {}

$id = (int)($_GET['id']??0);
// New client form
$isNew   = isset($_GET['new']);
$fromLead = (int)($_GET['from_lead'] ?? 0);
$msg = $msgType = '';

// Pre-fill from lead conversion or from_lead query params
$prefill = [];
if ($isNew && !$_POST) {
    $prefill = [
        'first_name' => trim($_GET['first_name'] ?? ''),
        'last_name'  => trim($_GET['last_name']  ?? ''),
        'email'      => trim($_GET['email']       ?? ''),
        'phone'      => trim($_GET['phone']       ?? ''),
        'country'    => trim($_GET['country']     ?? ''),
    ];
}

// Display lead source banner if converting
$sourceLead = $fromLead ? dbRow("SELECT * FROM crm_leads WHERE id=?",[$fromLead]) : null;

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_client') {
        $f = [
            'first_name' => trim($_POST['first_name']??''),
            'last_name'  => trim($_POST['last_name']??''),
            'email'      => strtolower(trim($_POST['email']??'')),
            'phone'      => trim($_POST['phone']??''),
            'country'    => trim($_POST['country']??''),
            'city'       => trim($_POST['city']??''),
            'mt5_login'  => (int)($_POST['mt5_login']??0),
            'ib_id'      => (int)($_POST['ib_id']??0),
            'status'     => $_POST['status']??'pending',
        ];
        if ($id > 0) {
            dbAffect("UPDATE crm_clients SET first_name=?,last_name=?,email=?,phone=?,country=?,city=?,mt5_login=?,ib_id=?,status=? WHERE id=?",
                array_merge(array_values($f),[$id]));
            $msg='Client updated.'; $msgType='success';
        } else {
            $pw = $_POST['password']??'';
            if (!$f['first_name'] || !$f['last_name']) { $msg='First and last name are required.'; $msgType='danger'; }
            elseif (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) { $msg='Invalid email address.'; $msgType='danger'; }
            elseif (dbVal("SELECT COUNT(*) FROM crm_clients WHERE email=?",[$f['email']])) { $msg='A client with this email already exists.'; $msgType='danger'; }
            elseif (strlen($pw) < 8) { $msg='Password must be at least 8 characters.'; $msgType='danger'; }
            else {
                $id = dbExec("INSERT INTO crm_clients (first_name,last_name,email,phone,country,city,mt5_login,ib_id,status,password,email_verified) VALUES (?,?,?,?,?,?,?,?,?,?,1)",
                    array_merge(array_values($f),[password_hash($pw,PASSWORD_BCRYPT)]));
                audit($admin->id,$admin->name,'create_client','client',$id,"Created: {$f['first_name']} {$f['last_name']} <{$f['email']}>");
                // Mark lead as converted if created from a lead
                $fromLeadPost = (int)($_POST['from_lead']??0);
                if ($fromLeadPost > 0) {
                    dbExec("UPDATE crm_leads SET status='converted', converted_client_id=?, converted_at=NOW() WHERE id=? AND status!='converted'",
                        [$id, $fromLeadPost]);
                }
                // Send welcome email if requested
                if (!empty($_POST['send_welcome']) && $f['email']) {
                    $brand = defined('CRM_BRAND') ? CRM_BRAND : 'CRM';
                    $body  = "<p>Hi {$f['first_name']},</p>"
                           . "<p>Your trading account has been created on <strong>{$brand}</strong>.</p>"
                           . "<table style='border-collapse:collapse;margin:16px 0'>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>Email:</td><td style='padding:6px 0;font-weight:600'>{$f['email']}</td></tr>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>Password:</td><td style='padding:6px 0;font-weight:600;font-family:monospace'>{$pw}</td></tr>"
                           . "</table>"
                           . "<p>Please log in and change your password after your first login.</p>";
                    sendEmail($f['email'], "Welcome to {$brand} — Your Account Details", emailTemplate("Welcome to {$brand}", $body, $brand), $f['first_name'].' '.$f['last_name']);
                }
                header("Location: client_view.php?id=$id&created=1"); exit;
            }
        }
    } elseif ($act==='add_note') {
        dbAffect("UPDATE crm_clients SET notes=? WHERE id=?",[$_POST['notes']??'',$id]);
        logClientEvent($id, 'NOTE_UPDATED', "Admin {$admin->name} updated notes", $admin->id);
        $msg='Note saved.'; $msgType='success';
    } elseif ($act==='balance_op') {
        $opType = $_POST['op_type']??'';
        $amount = floatval($_POST['amount']??0);
        $comment= trim($_POST['comment']??'');
        $opLogin = (int)($_POST['mt5_login']??0);
        // Validate login belongs to this client
        $clientAccts = getClientAccounts($id);
        $validLogin = false;
        foreach ($clientAccts as $_ca) { if ((int)$_ca->mt5_login === $opLogin) { $validLogin = true; break; } }
        if (!$validLogin && $opLogin) {
            // Fallback: also check the legacy field
            $cl = dbRow("SELECT mt5_login FROM crm_clients WHERE id=?",[$id]);
            if ($cl && (int)$cl->mt5_login === $opLogin) $validLogin = true;
        }
        if ($validLogin && $opLogin && $amount>0) {
            $ep = match($opType) {
                'deposit'       => '/api/balance/deposit',
                'withdraw'      => '/api/balance/withdraw',
                'credit'        => '/api/balance/credit',
                'credit_remove' => '/api/balance/credit/remove',
                'bonus'         => '/api/balance/bonus',
                'correction'    => '/api/balance/correction',
                default => null
            };
            if ($ep) {
                $res = apiPost($ep,['login'=>$opLogin,'amount'=>$amount,'comment'=>$comment]);
                if ($res['success']??false) {
                    dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,deal_id,comment,performed_by,status) VALUES (?,?,?,?,?,?,?,'ok')",
                        [$id,$opLogin,$opType,$amount,$res['dealId']??0,$comment,$admin->id]);
                    notify('client',$id,'Balance Updated','A '.ucfirst(str_replace('_',' ',$opType)).' of $'.$amount.' was applied to your MT5 #'.$opLogin.'.');
                    logClientEvent($id, 'BALANCE_OP', "Admin {$admin->name} performed $opType \$$amount on MT5 #$opLogin", $admin->id);
                    $msg="Operation successful on MT5 #$opLogin. Deal ID: ".($res['dealId']??'N/A'); $msgType='success';
                } else {
                    $msg='MT5 Error: '.($res['error']??'Unknown'); $msgType='danger';
                }
            }
        } else { $msg='Invalid MT5 login or amount.'; $msgType='danger'; }
    } elseif ($act==='kyc_doc') {
        $docId    = (int)($_POST['doc_id']??0);
        $docStat  = $_POST['doc_status']??'';
        if ($docId && in_array($docStat,['approved','rejected'])) {
            dbAffect("UPDATE crm_documents SET status=? WHERE id=? AND client_id=?", [$docStat,$docId,$id]);
            logClientEvent($id,'KYC_DOC_'.strtoupper($docStat),"Admin {$admin->name} {$docStat} document #$docId",$admin->id);
            if ($docStat === 'approved') {
                notify('client',$id,'KYC Document Approved','? One of your KYC documents has been approved. Please log in to check your verification status.');
            } else {
                notify('client',$id,'KYC Document Rejected','?? One of your KYC documents was rejected. Please re-upload a clearer copy from the Documents section.');
            }
            $msg="Document {$docStat}."; $msgType=$docStat==='approved'?'success':'warning';
        }
    } elseif ($act==='reassign_ib') {
        $newIbId = (int)($_POST['new_ib_id']??0);
        $oldIbId = (int)($client->ib_id ?? 0);
        $oldIbName = $oldIbId ? (dbVal("SELECT name FROM crm_ibs WHERE id=?",[$oldIbId]) ?: "IB #$oldIbId") : 'None';
        $newIbName = $newIbId ? (dbVal("SELECT name FROM crm_ibs WHERE id=?",[$newIbId]) ?: "IB #$newIbId") : 'None (Direct)';
        dbAffect("UPDATE crm_clients SET ib_id=? WHERE id=?", [$newIbId ?: null, $id]);
        audit($admin->id,$admin->name,'reassign_ib','client',$id,"Re-assigned IB: $oldIbName → $newIbName");
        logClientEvent($id,'IB_REASSIGNED',"Admin {$admin->name} changed IB from $oldIbName to $newIbName",$admin->id);
        $msg="IB re-assigned to $newIbName."; $msgType='success';
        $client = dbRow("SELECT c.*,ib.name AS ib_name FROM crm_clients c LEFT JOIN crm_ibs ib ON ib.id=c.ib_id WHERE c.id=?",[$id]);
    }
}

if (!$isNew && !$id) { header('Location: clients.php'); exit; }
$client = $id ? dbRow("SELECT c.*,ib.name AS ib_name FROM crm_clients c LEFT JOIN crm_ibs ib ON ib.id=c.ib_id WHERE c.id=?"  ,[$id]) : null;
if (!$isNew && !$client) { header('Location: clients.php'); exit; }
// Demo: block access to real client profiles
if (isDemoMode() && $client && !($client->is_demo ?? 0)) {
    $demoClient = dbRow("SELECT id FROM crm_clients WHERE is_demo=1 LIMIT 1");
    header('Location: client_view.php?id='.($demoClient->id ?? '').'&demo_blocked=1'); exit;
}

// Companion data — multi-account
$clientAccounts = $client ? getClientAccounts($client->id) : [];
$mt5All = []; $positions = []; $mt5 = [];
foreach ($clientAccounts as $_acc) {
    $_login = (int)$_acc->mt5_login;
    $_data = apiGet("/api/account/$_login") ?: [];
    $mt5All[$_login] = $_data;
    if ($_acc->is_primary) $mt5 = $_data;
    $_posR = apiGet("/api/position/$_login");
    foreach (($_posR['positions']??[]) as $_p) {
        $_p['_mt5_login'] = $_login;
        $positions[] = $_p;
    }
}
// Fallback if legacy single account
if (!$mt5 && $client && $client->mt5_login) {
    $mt5 = apiGet("/api/account/{$client->mt5_login}") ?: [];
    $posR = apiGet("/api/position/{$client->mt5_login}");
    $positions = $posR['positions']??[];
}
$deposits    = $id ? dbRows("SELECT * FROM crm_deposits WHERE client_id=? ORDER BY created_at DESC LIMIT 20",[$id]) : [];
$withdrawals = $id ? dbRows("SELECT * FROM crm_withdrawals WHERE client_id=? ORDER BY created_at DESC LIMIT 20",[$id]) : [];
$docs        = $id ? dbRows("SELECT * FROM crm_documents WHERE client_id=? ORDER BY created_at DESC",[$id]) : [];
$balanceOps  = [];
try { $balanceOps = $id ? dbRows("SELECT * FROM crm_balance_ops WHERE client_id=? ORDER BY created_at DESC LIMIT 30",[$id]) : []; } catch(\Throwable $_e){}
$ibs         = dbRows("SELECT id,name,email FROM crm_ibs WHERE status='active' ORDER BY name");
$clientTags  = [];
try { $clientTags = $id ? getClientTags($id) : []; } catch(\Throwable $_e){}
$activityLog = [];
try { $activityLog = $id ? dbRows("SELECT e.*,a.name AS admin_name FROM crm_client_events e LEFT JOIN crm_admins a ON a.id=e.admin_id WHERE e.client_id=? ORDER BY e.created_at DESC LIMIT 40",[$id]) : []; } catch(\Throwable $_e){}
$mt5Groups   = fetchMT5Groups();
// New tabs data — all wrapped in try/catch: tables may not exist until install_features.php runs
$clientDevices = [];
try { $clientDevices = $id ? dbRows("SELECT * FROM crm_client_devices WHERE client_id=? ORDER BY created_at DESC LIMIT 50",[$id]) : []; } catch(\Throwable $_e){}
$clientComments = [];
try { $clientComments = $id ? dbRows("SELECT cc.*,a.name AS admin_name FROM crm_client_comments cc LEFT JOIN crm_admins a ON a.id=cc.created_by WHERE cc.client_id=? ORDER BY cc.created_at DESC",[$id]) : []; } catch(\Throwable $_e){}
$clientPerms = null;
try { $clientPerms = $id ? dbRow("SELECT * FROM crm_client_permissions WHERE client_id=?",[$id]) : null; } catch(\Throwable $_e){}
$mailingLog = [];
try { $mailingLog = $id ? dbRows("SELECT * FROM crm_mailing_log WHERE client_id=? ORDER BY created_at DESC LIMIT 50",[$id]) : []; } catch(\Throwable $_e){}
$loginHistory = [];
try { $loginHistory = $id ? dbRows("SELECT * FROM login_history WHERE client_id=? ORDER BY created_at DESC LIMIT 50",[$id]) : []; } catch(\Throwable $_e){}
$kycLevels = [];
try { $kycLevels = dbRows("SELECT * FROM crm_kyc_levels ORDER BY level_index ASC"); } catch(\Throwable $_e){}
$clientTypes = [];
try { $clientTypes = dbRows("SELECT * FROM crm_client_types WHERE is_enabled=1 ORDER BY sort_order"); } catch(\Throwable $_e){}
$jurisdictions = [];
try { $jurisdictions = dbRows("SELECT * FROM crm_jurisdictions WHERE is_active=1 ORDER BY caption"); } catch(\Throwable $_e){}
$exchanges = [];
try { $exchanges = $id ? dbRows("SELECT * FROM crm_exchanges WHERE client_id=? ORDER BY created_at DESC LIMIT 20",[$id]) : []; } catch(\Throwable $_e){}
$savingsPlans = [];
try { $savingsPlans = $id ? dbRows("SELECT sp.*,pr.name AS preset_name FROM crm_savings_plans sp LEFT JOIN crm_savings_presets pr ON pr.id=sp.preset_id WHERE sp.client_id=? ORDER BY sp.started_at DESC",[$id]) : []; } catch(\Throwable $_e){}
// Handle new tab POST actions
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check() && $id) {
    $act2 = $_POST['action2']??'';
    if ($act2==='add_comment') {
        $comment = trim($_POST['comment']??'');
        if ($comment) {
            dbExec("INSERT INTO crm_client_comments (client_id,comment,created_by) VALUES (?,?,?)",[$id,$comment,$admin->id]);
            $msg='Comment added.'; $msgType='success';
            header("Location: client_view.php?id=$id&tab=compliances"); exit;
        }
    } elseif ($act2==='delete_comment') {
        dbAffect("DELETE FROM crm_client_comments WHERE id=? AND client_id=?",[(int)($_POST['comment_id']??0),$id]);
        header("Location: client_view.php?id=$id&tab=compliances"); exit;
    } elseif ($act2==='save_permissions') {
        $perms = [
            'can_deposit'         => isset($_POST['can_deposit'])?1:0,
            'can_withdraw'        => isset($_POST['can_withdraw'])?1:0,
            'can_exchange'        => isset($_POST['can_exchange'])?1:0,
            'can_transfer'        => isset($_POST['can_transfer'])?1:0,
            'can_verify'          => isset($_POST['can_verify'])?1:0,
            'demo_accounts_limit' => max(0,(int)($_POST['demo_accounts_limit']??5)),
            'live_accounts_limit' => max(0,(int)($_POST['live_accounts_limit']??5)),
            'updated_by'          => $admin->id,
        ];
        dbExec("INSERT INTO crm_client_permissions (client_id,can_deposit,can_withdraw,can_exchange,can_transfer,can_verify,demo_accounts_limit,live_accounts_limit,updated_by)
                VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE can_deposit=VALUES(can_deposit),can_withdraw=VALUES(can_withdraw),can_exchange=VALUES(can_exchange),can_transfer=VALUES(can_transfer),can_verify=VALUES(can_verify),demo_accounts_limit=VALUES(demo_accounts_limit),live_accounts_limit=VALUES(live_accounts_limit),updated_by=VALUES(updated_by)",
            [$id,$perms['can_deposit'],$perms['can_withdraw'],$perms['can_exchange'],$perms['can_transfer'],$perms['can_verify'],$perms['demo_accounts_limit'],$perms['live_accounts_limit'],$perms['updated_by']]);
        audit($admin->id,$admin->name,'PERMISSION_CHANGE','client',$id,'Updated client permissions');
        $msg='Permissions saved.'; $msgType='success';
        header("Location: client_view.php?id=$id&tab=settings"); exit;
    } elseif ($act2==='save_profile_ext') {
        $upd = [
            'type_id'      => (int)($_POST['type_id']??0) ?: null,
            'jurisdiction_id' => (int)($_POST['jurisdiction_id']??0) ?: null,
            'risk_level'   => in_array($_POST['risk_level']??'',['low','medium','high']) ? $_POST['risk_level'] : 'low',
            'language'     => preg_replace('/[^a-z]/','',$_POST['language']??'en'),
            'birthday'     => $_POST['birthday']??null ?: null,
            'manager_id'   => (int)($_POST['manager_id']??0) ?: null,
        ];
        dbAffect("UPDATE crm_clients SET type_id=?,jurisdiction_id=?,risk_level=?,language=?,birthday=?,manager_id=? WHERE id=?",
            [$upd['type_id'],$upd['jurisdiction_id'],$upd['risk_level'],$upd['language'],$upd['birthday'],$upd['manager_id'],$id]);
        $msg='Profile updated.'; $msgType='success';
        header("Location: client_view.php?id=$id"); exit;
    }
}
$activeTab = $_GET['tab'] ?? 'positions';
// Trades history from MT5
$tradeHistory = [];
if ($id && $client) {
    foreach ($clientAccounts as $_acc) {
        $_login = (int)$_acc->mt5_login;
        $_hist = apiGet("/api/deal/$_login?days=90") ?: [];
        foreach (($_hist['deals'] ?? []) as $_deal) {
            $_deal['_mt5_login'] = $_login;
            $tradeHistory[] = $_deal;
        }
    }
    // Also check legacy login
    if (!$tradeHistory && $client->mt5_login) {
        $_hist = apiGet("/api/deal/{$client->mt5_login}?days=90") ?: [];
        foreach (($_hist['deals'] ?? []) as $_deal) {
            $_deal['_mt5_login'] = $client->mt5_login;
            $tradeHistory[] = $_deal;
        }
    }
    if (count($tradeHistory) > 50) $tradeHistory = array_slice($tradeHistory, 0, 50);
}

$pageTitle = $isNew ? 'Add Client' : 'Client: '.($client->first_name??'').' '.($client->last_name??'');
$pageSection = 'clients';

// ── Dedicated full-page Add Client form (replaces cramped sidebar for new clients) ──
if ($isNew):
ob_start();
$_countries = ['Afghanistan','Albania','Algeria','Andorra','Angola','Antigua and Barbuda','Argentina','Armenia','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Barbados','Belarus','Belgium','Belize','Benin','Bhutan','Bolivia','Bosnia and Herzegovina','Botswana','Brazil','Brunei','Bulgaria','Burkina Faso','Burundi','Cabo Verde','Cambodia','Cameroon','Canada','Central African Republic','Chad','Chile','China','Colombia','Comoros','Congo','Costa Rica','Croatia','Cuba','Cyprus','Czech Republic','Denmark','Djibouti','Dominica','Dominican Republic','Ecuador','Egypt','El Salvador','Equatorial Guinea','Eritrea','Estonia','Eswatini','Ethiopia','Fiji','Finland','France','Gabon','Gambia','Georgia','Germany','Ghana','Greece','Grenada','Guatemala','Guinea','Guinea-Bissau','Guyana','Haiti','Honduras','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Israel','Italy','Jamaica','Japan','Jordan','Kazakhstan','Kenya','Kiribati','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Lesotho','Liberia','Libya','Liechtenstein','Lithuania','Luxembourg','Madagascar','Malawi','Malaysia','Maldives','Mali','Malta','Marshall Islands','Mauritania','Mauritius','Mexico','Micronesia','Moldova','Monaco','Mongolia','Montenegro','Morocco','Mozambique','Myanmar','Namibia','Nauru','Nepal','Netherlands','New Zealand','Nicaragua','Niger','Nigeria','North Korea','North Macedonia','Norway','Oman','Pakistan','Palau','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Philippines','Poland','Portugal','Qatar','Romania','Russia','Rwanda','Saint Kitts and Nevis','Saint Lucia','Saint Vincent and the Grenadines','Samoa','San Marino','Sao Tome and Principe','Saudi Arabia','Senegal','Serbia','Seychelles','Sierra Leone','Singapore','Slovakia','Slovenia','Solomon Islands','Somalia','South Africa','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Suriname','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Timor-Leste','Togo','Tonga','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Tuvalu','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','Uruguay','Uzbekistan','Vanuatu','Vatican City','Venezuela','Vietnam','Yemen','Zambia','Zimbabwe'];
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-plus"></i> Add New Client</h1>
    <div class="breadcrumb"><a href="clients">Clients</a><span class="breadcrumb-sep">›</span>New Client</div>
  </div>
  <a href="clients" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> Back to Clients</a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<?php if($sourceLead): ?>
<div style="background:rgba(37,99,235,.08);border:1px solid rgba(37,99,235,.25);border-radius:10px;padding:14px 18px;margin-bottom:18px;display:flex;gap:14px;align-items:center">
  <i class="fa-solid fa-filter-circle-dollar" style="color:var(--acc);font-size:22px;flex-shrink:0"></i>
  <div>
    <div style="font-weight:700;font-size:13px;margin-bottom:4px">Converting Lead #<?= $sourceLead->id ?></div>
    <div style="font-size:12px;color:var(--fg2)">
      <?= e($sourceLead->first_name) ?> <?= e($sourceLead->last_name) ?> &bull;
      <?= e($sourceLead->email) ?>
      <?php if($sourceLead->phone): ?> &bull; <?= e($sourceLead->phone) ?><?php endif; ?>
      <?php if($sourceLead->source): ?> &bull; Source: <strong><?= e($sourceLead->source) ?></strong><?php endif; ?>
    </div>
  </div>
  <input type="hidden" name="from_lead" value="<?= $sourceLead->id ?>">
</div>
<?php endif; ?>

<form method="post" id="add-client-form" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save_client">

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">

    <!-- Left: Personal Details -->
    <div class="card">
      <div class="card-header"><h2><i class="fa-solid fa-id-card"></i> Personal Details</h2></div>

      <div class="form-row">
        <div class="form-group">
          <label class="form-label">First Name <span style="color:var(--red)">*</span></label>
          <input type="text" name="first_name" class="form-control" required autocomplete="off"
                 value="<?= e($_POST['first_name']??$prefill['first_name']??'') ?>" placeholder="John">
        </div>
        <div class="form-group">
          <label class="form-label">Last Name <span style="color:var(--red)">*</span></label>
          <input type="text" name="last_name" class="form-control" required autocomplete="off"
                 value="<?= e($_POST['last_name']??$prefill['last_name']??'') ?>" placeholder="Smith">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Email Address <span style="color:var(--red)">*</span></label>
        <div style="position:relative">
          <input type="email" name="email" id="f_email" class="form-control" required autocomplete="off"
                 value="<?= e($_POST['email']??$prefill['email']??'') ?>" placeholder="client@example.com"
                 style="padding-right:36px">
          <span id="email-status" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);font-size:14px"></span>
        </div>
        <div id="email-msg" style="font-size:12px;margin-top:4px"></div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Phone</label>
          <input type="tel" name="phone" class="form-control" autocomplete="off"
                 value="<?= e($_POST['phone']??$prefill['phone']??'') ?>" placeholder="+1 555 000 0000">
          <div style="font-size:11px;color:var(--fg2);margin-top:3px">Include country code (e.g. +971)</div>
        </div>
        <div class="form-group">
          <label class="form-label">Country</label>
          <select name="country" class="form-control">
            <option value="">— Select country —</option>
            <?php foreach ($_countries as $c): ?>
            <option value="<?= e($c) ?>" <?= (($_POST['country']??$prefill['country']??'')===$c)?'selected':'' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">City</label>
        <input type="text" name="city" class="form-control" autocomplete="off"
               value="<?= e($_POST['city']??'') ?>" placeholder="Dubai">
      </div>
    </div>

    <!-- Right: Account Setup -->
    <div style="display:flex;flex-direction:column;gap:20px">
      <div class="card">
        <div class="card-header"><h2><i class="fa-solid fa-lock"></i> Account Credentials</h2></div>

        <div class="form-group">
          <label class="form-label">Password <span style="color:var(--red)">*</span></label>
          <div style="position:relative">
            <input type="password" name="password" id="f_password" class="form-control" required
                   autocomplete="new-password" placeholder="Min. 8 characters"
                   style="padding-right:80px" oninput="checkPwStrength(this.value)">
            <div style="position:absolute;right:8px;top:50%;transform:translateY(-50%);display:flex;gap:4px;align-items:center">
              <button type="button" onclick="togglePw('f_password','eye1')" title="Show/hide" style="background:none;border:none;cursor:pointer;color:var(--fg2);padding:4px;font-size:13px"><i id="eye1" class="fa-solid fa-eye"></i></button>
              <button type="button" onclick="genPassword()" title="Generate password" style="background:none;border:none;cursor:pointer;color:var(--acc);padding:4px;font-size:13px"><i class="fa-solid fa-dice"></i></button>
            </div>
          </div>
          <!-- Strength bar -->
          <div style="margin-top:6px;height:4px;background:var(--inp);border-radius:2px;overflow:hidden">
            <div id="pw-bar" style="height:100%;width:0;border-radius:2px;transition:width .3s,background .3s"></div>
          </div>
          <div id="pw-label" style="font-size:11px;color:var(--fg2);margin-top:3px"></div>
        </div>

        <div class="form-group">
          <label class="form-label">Confirm Password <span style="color:var(--red)">*</span></label>
          <div style="position:relative">
            <input type="password" id="f_confirm" class="form-control" required
                   autocomplete="new-password" placeholder="Re-enter password"
                   style="padding-right:44px" oninput="checkConfirm()">
            <button type="button" onclick="togglePw('f_confirm','eye2')" title="Show/hide" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--fg2);padding:4px;font-size:13px"><i id="eye2" class="fa-solid fa-eye"></i></button>
          </div>
          <div id="confirm-msg" style="font-size:12px;margin-top:4px"></div>
        </div>

        <div style="background:var(--acc-g);border:1px solid var(--bor-acc);border-radius:var(--rs);padding:12px 14px">
          <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer">
            <input type="checkbox" name="send_welcome" value="1" style="accent-color:var(--acc);margin-top:2px;flex-shrink:0">
            <div>
              <div style="font-size:13px;font-weight:600">Send Welcome Email</div>
              <div style="font-size:12px;color:var(--fg2);margin-top:2px">Email login credentials to the client after account creation</div>
            </div>
          </label>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> Account Settings</h2></div>

        <div class="form-group">
          <label class="form-label">Status</label>
          <select name="status" class="form-control">
            <option value="active" selected>Active</option>
            <option value="pending">Pending</option>
            <option value="suspended">Suspended</option>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">MT5 Login <span style="font-size:11px;color:var(--fg2);font-weight:400">(optional — link existing account)</span></label>
          <input type="number" name="mt5_login" class="form-control" autocomplete="off"
                 value="<?= e($_POST['mt5_login']??'') ?>" placeholder="e.g. 100001">
        </div>

        <div class="form-group">
          <label class="form-label">IB Partner <span style="font-size:11px;color:var(--fg2);font-weight:400">(optional)</span></label>
          <?php
            $ibListJson = json_encode(array_map(fn($i)=>['id'=>$i->id,'name'=>$i->name,'email'=>$i->email], $ibs), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT);
          ?>
          <input type="hidden" id="ib_id_val" name="ib_id" value="0">
          <div style="position:relative">
            <input type="text" id="ib_search_input" class="form-control" autocomplete="off"
                   placeholder="Type to search IB by name or email…">
            <span id="ib_clear_btn" onclick="ibClear()" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%);cursor:pointer;color:#f87171;font-size:14px;padding:4px"><i class="fa-solid fa-xmark"></i></span>
          </div>
          <div id="ib_current_badge" style="display:none;margin-top:6px;font-size:12px;color:var(--fg2)"></div>
        </div>

        <button type="submit" id="submit-btn" class="btn btn-primary" style="width:100%;padding:14px;font-size:15px;margin-top:4px">
          <i class="fa-solid fa-user-plus"></i> Create Client
        </button>
      </div>
    </div>

  </div><!-- /grid -->
</form>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
// ── Password show/hide ───────────────────────────────────────────
function togglePw(inputId, iconId) {
  var inp = document.getElementById(inputId);
  var ico = document.getElementById(iconId);
  if (inp.type === 'password') { inp.type = 'text'; ico.className = 'fa-solid fa-eye-slash'; }
  else { inp.type = 'password'; ico.className = 'fa-solid fa-eye'; }
}

// ── Password strength ────────────────────────────────────────────
function checkPwStrength(v) {
  var bar = document.getElementById('pw-bar');
  var lbl = document.getElementById('pw-label');
  var score = 0;
  if (v.length >= 8)  score++;
  if (v.length >= 12) score++;
  if (/[A-Z]/.test(v)) score++;
  if (/[0-9]/.test(v)) score++;
  if (/[^A-Za-z0-9]/.test(v)) score++;
  var colours = ['#ef4444','#f97316','#eab308','#22c55e','#16a34a'];
  var labels  = ['Very weak','Weak','Fair','Strong','Very strong'];
  bar.style.width   = (score * 20) + '%';
  bar.style.background = colours[score-1] || '#ef4444';
  lbl.textContent   = v.length ? labels[score-1] || 'Very weak' : '';
  lbl.style.color   = colours[score-1] || 'var(--fg2)';
  checkConfirm();
}

// ── Confirm password ─────────────────────────────────────────────
function checkConfirm() {
  var pw  = document.getElementById('f_password').value;
  var cpw = document.getElementById('f_confirm').value;
  var msg = document.getElementById('confirm-msg');
  if (!cpw) { msg.textContent = ''; return; }
  if (pw === cpw) { msg.textContent = '✓ Passwords match'; msg.style.color = 'var(--green)'; }
  else            { msg.textContent = '✗ Passwords do not match'; msg.style.color = 'var(--red)'; }
}

// ── Generate password ────────────────────────────────────────────
function genPassword() {
  var chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%';
  var pw = '';
  for (var i=0; i<14; i++) pw += chars[Math.floor(Math.random()*chars.length)];
  var inp = document.getElementById('f_password');
  inp.type = 'text';
  document.getElementById('eye1').className = 'fa-solid fa-eye-slash';
  inp.value = pw;
  checkPwStrength(pw);
  document.getElementById('f_confirm').value = pw;
  checkConfirm();
}

// ── Email uniqueness check ───────────────────────────────────────
var _emailTimer;
document.getElementById('f_email').addEventListener('input', function(){
  var s = document.getElementById('email-status');
  var m = document.getElementById('email-msg');
  s.textContent = ''; m.textContent = '';
  clearTimeout(_emailTimer);
  var v = this.value.trim();
  if (!v || !v.includes('@')) return;
  s.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="color:var(--fg2)"></i>';
  _emailTimer = setTimeout(function(){
    fetch('ajax_check_email.php?email='+encodeURIComponent(v)+'&_csrf='+encodeURIComponent(<?= json_encode(csrf_token()) ?>))
      .then(r=>r.json()).then(d=>{
        if (d.exists) {
          s.innerHTML = '<i class="fa-solid fa-circle-xmark" style="color:var(--red)"></i>';
          m.innerHTML = '<span style="color:var(--red)">A client with this email already exists. <a href="client_view.php?id='+d.id+'" style="color:var(--red);text-decoration:underline">View client #'+d.id+'</a></span>';
        } else {
          s.innerHTML = '<i class="fa-solid fa-circle-check" style="color:var(--green)"></i>';
          m.innerHTML = '<span style="color:var(--green)">Email is available</span>';
        }
      }).catch(function(){ s.textContent = ''; m.textContent = ''; });
  }, 500);
});

// ── Form submit validation ───────────────────────────────────────
document.getElementById('add-client-form').addEventListener('submit', function(e){
  var pw  = document.getElementById('f_password').value;
  var cpw = document.getElementById('f_confirm').value;
  if (pw !== cpw) { e.preventDefault(); alert('Passwords do not match.'); return; }
  if (pw.length < 8) { e.preventDefault(); alert('Password must be at least 8 characters.'); return; }
  document.getElementById('submit-btn').disabled = true;
  document.getElementById('submit-btn').innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Creating…';
});

// ── IB autocomplete (reuse same pattern) ────────────────────────
(function(){
  const ibList  = <?= $ibListJson ?>;
  const inp     = document.getElementById('ib_search_input');
  const hid     = document.getElementById('ib_id_val');
  const clearBtn= document.getElementById('ib_clear_btn');
  const badge   = document.getElementById('ib_current_badge');
  let ddOpen    = false;

  const dd = document.createElement('div');
  dd.style.cssText = 'display:none;position:fixed;z-index:9999;background:var(--card);border:1px solid var(--bor);border-radius:10px;max-height:260px;overflow-y:auto;box-shadow:var(--sh-lg);min-width:300px';
  dd.innerHTML = '<div style="padding:8px 12px;font-size:11px;color:var(--fg2);border-bottom:1px solid var(--bor);text-transform:uppercase;letter-spacing:.5px">Select IB Partner</div>'
    + '<div onmousedown="event.preventDefault();ibSelect(0)" style="padding:9px 14px;cursor:pointer;font-size:13px;color:#f87171;border-bottom:1px solid var(--bor);display:flex;gap:8px"><i class="fa-solid fa-xmark"></i> No IB — Direct Client</div>'
    + '<div id="ib_dd_list2"></div>';
  document.body.appendChild(dd);
  var list2 = document.getElementById('ib_dd_list2');

  function pos(){ var r=inp.getBoundingClientRect(); dd.style.top=(r.bottom+4)+'px'; dd.style.left=r.left+'px'; dd.style.width=Math.max(r.width,300)+'px'; }
  function render(q){
    var lq=(q||'').toLowerCase(); list2.innerHTML='';
    (lq?ibList.filter(i=>i.name.toLowerCase().includes(lq)||i.email.toLowerCase().includes(lq)):ibList).slice(0,40).forEach(function(i){
      var d=document.createElement('div');
      d.style.cssText='padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid rgba(0,0,0,.05);display:flex;align-items:center;gap:8px';
      d.onmouseenter=function(){d.style.background='var(--acc-g)';}; d.onmouseleave=function(){d.style.background='';};
      d.innerHTML='<div style="flex:1"><strong>'+i.name+'</strong> <span style="color:var(--fg2);font-size:11px">'+i.email+'</span></div><span style="color:var(--acc);font-size:11px">#'+i.id+'</span>';
      d.addEventListener('mousedown',function(e){e.preventDefault();ibSelect(i.id,i.name,i.email);});
      list2.appendChild(d);
    });
  }
  inp.addEventListener('focus',function(){render(inp.value);dd.style.display='block';pos();ddOpen=true;});
  inp.addEventListener('input',function(){render(inp.value);pos();});
  inp.addEventListener('blur',function(){setTimeout(function(){dd.style.display='none';ddOpen=false;},200);});
  window.addEventListener('scroll',function(){if(ddOpen)pos();},true);
  window.ibSelect=function(id,name,email){
    hid.value=id; inp.value=id?(name+' ('+email+')'):''; clearBtn.style.display=id?'':'none';
    badge.innerHTML=id?'<i class="fa-solid fa-link" style="color:var(--acc)"></i> Assigned: <strong>'+name+'</strong> <span style="color:var(--fg2)">('+email+')</span>':'';
    badge.style.display=id?'':'none'; dd.style.display='none';
  };
  window.ibClear=function(){ibSelect(0);inp.focus();};
})();
</script>

<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
exit;
endif;
// ── End dedicated new-client form ─────────────────────────────────────────

ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user"></i> <?= $isNew ? 'Add New Client' : e($client->first_name.' '.$client->last_name) ?></h1>
    <div class="breadcrumb"><a href="clients">Clients</a><span class="breadcrumb-sep">›</span><?= $isNew ? 'New' : '#'.$id ?></div>
  </div>
  <?php if(!$isNew && $client): ?>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if($client->is_flagged??0): ?>
    <span class="badge badge-red"><i class="fa-solid fa-flag"></i> Flagged: <?= e($client->flag_reason??'') ?></span>
    <button onclick="doUnflag()" class="btn btn-sm btn-outline" style="border-color:var(--red);color:var(--red)"><i class="fa-solid fa-flag-checkered"></i> Remove Flag</button>
    <?php else: ?>
    <button onclick="document.getElementById('flag-modal').classList.add('open')" class="btn btn-sm btn-outline" style="border-color:var(--ora);color:var(--ora)"><i class="fa-solid fa-flag"></i> Flag Client</button>
    <?php endif; ?>
    <button onclick="document.getElementById('mt5pw-modal').classList.add('open')" class="btn btn-sm btn-outline"><i class="fa-solid fa-key"></i> Reset Password</button>
    <button onclick="document.getElementById('leverage-modal').classList.add('open')" class="btn btn-sm btn-outline"><i class="fa-solid fa-sliders"></i> Change Leverage</button>
    <button onclick="document.getElementById('group-modal').classList.add('open')" class="btn btn-sm btn-outline"><i class="fa-solid fa-layer-group"></i> Change Group</button>
    <button onclick="document.getElementById('bal-modal').classList.add('open')" class="btn btn-primary"><i class="fa-solid fa-coins"></i> Balance Op</button>
    <?php if ($_cvMlmEnabled): ?>
    <a href="<?= ADMIN_URL ?>/mlm/admin/user_view.php?crm_client=<?= (int)$client->id ?>" class="btn btn-sm btn-outline" style="border-color:#a78bfa;color:#a78bfa" title="View MLM profile for this client"><i class="fa-solid fa-diagram-project"></i> MLM Profile</a>
    <?php endif; ?>
    <form method="post" action="login_as.php" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="impersonate">
      <input type="hidden" name="user_type" value="client">
      <input type="hidden" name="user_id" value="<?= (int)$client->id ?>">
      <button type="submit" class="btn btn-sm btn-outline" style="border-color:#22d3ee;color:#22d3ee" title="Login as this client (impersonate)">
        <i class="fa-solid fa-right-to-bracket"></i> Login as Client
      </button>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php if(isset($_GET['created'])): ?><div class="alert alert-success"><i class="fa-solid fa-check-circle"></i>Client created successfully!</div><?php endif; ?>
<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<?php if(!$isNew && $client): ?>
<!-- Tags row -->
<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px">
  <?php foreach($clientTags as $t): ?>
  <span class="badge" style="background:<?= e($t->color) ?>20;color:<?= e($t->color) ?>;border:1px solid <?= e($t->color) ?>40;cursor:pointer" onclick="removeTag(<?= $t->id ?>)">
    <?= e($t->tag) ?> ✕
  </span>
  <?php endforeach; ?>
  <button onclick="document.getElementById('tag-input').style.display='inline-flex';document.getElementById('tag-input').querySelector('input').focus()" class="btn btn-xs btn-outline" style="font-size:11px">+ Tag</button>
  <span id="tag-input" style="display:none;align-items:center;gap:4px">
    <input type="text" id="new-tag-val" class="form-control" style="width:120px;height:28px;font-size:12px" placeholder="tag name" maxlength="40">
    <input type="color" id="new-tag-color" value="#6c8cff" style="height:28px;width:36px;border:none;background:transparent;cursor:pointer">
    <button onclick="addTag()" class="btn btn-xs btn-primary">Add</button>
    <button onclick="this.closest('#tag-input').style.display='none'" class="btn btn-xs btn-outline">✕</button>
  </span>
</div>

<!-- Stats row -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr))">
  <div class="stat-card green"><div class="val"><?= money($mt5['balance']??0) ?></div><div class="lbl">Balance</div></div>
  <div class="stat-card <?= ($mt5['equity']??0)>=($mt5['balance']??0)?'green':'red' ?>"><div class="val"><?= money($mt5['equity']??0) ?></div><div class="lbl">Equity</div></div>
  <div class="stat-card"><div class="val"><?php $ml=!empty($mt5['margin'])&&(float)$mt5['margin']>0?round(((float)($mt5['equity']??0)/(float)$mt5['margin'])*100,0):0; echo $ml.'%'; ?></div><div class="lbl">Margin Level</div></div>
  <div class="stat-card"><div class="val"><?= isset($mt5['leverage'])&&$mt5['leverage']?'1:'.(int)$mt5['leverage']:'&mdash;' ?></div><div class="lbl">Leverage</div></div>
  <div class="stat-card"><div class="val"><?= count($positions) ?></div><div class="lbl">Open Positions</div></div>
  <div class="stat-card"><div class="val"><?= count($deposits) ?></div><div class="lbl">Deposits</div>
    <?php $cvRestoredDep = 0; foreach($deposits as $_d) if(str_starts_with($_d->notes??'','Restored from MT5')) $cvRestoredDep++;
    if($cvRestoredDep): ?><div class="sub" style="color:var(--ora)"><?= $cvRestoredDep ?> from MT5</div><?php endif; ?>
  </div>
  <div class="stat-card orange"><div class="val"><?= count($withdrawals) ?></div><div class="lbl">Withdrawals</div>
    <?php $cvRestoredWd = 0; foreach($withdrawals as $_w) if(str_starts_with($_w->notes??'','Restored from MT5')) $cvRestoredWd++;
    if($cvRestoredWd): ?><div class="sub" style="color:var(--ora)"><?= $cvRestoredWd ?> from MT5</div><?php endif; ?>
  </div>
  <div class="stat-card purple"><div class="val"><?= count($docs) ?></div><div class="lbl">KYC Docs</div></div>
</div>
<?php endif; ?>

<?php
// ── PrimeX Rank Info widget ──────────────────────────────────────────────────
$_pxRankProfile = null;
if ($_cvPxEnabled && $id > 0) {
    try {
        require_once dirname(__DIR__).'/primex/config.php';
        $_pxRankProfile = pxRow(
            "SELECT rp.*, rd.label AS rank_label, rd.rank_level
             FROM rank_user_profiles rp
             LEFT JOIN rank_definitions rd ON rd.id = rp.current_rank_id
             WHERE rp.crm_client_id = ?", [$id]
        );
    } catch (\Throwable $_pxErr) { /* PrimeX not installed or unreachable */ }
}
if ($_pxRankProfile): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid #f59e0b">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h3 style="margin:0;font-size:14px"><i class="fa-solid fa-crown" style="color:#f59e0b"></i> PrimeX Rank System</h3>
    <a href="/primex/admin/user_view.php?id=<?= (int)$_pxRankProfile->id ?>" class="btn btn-xs btn-outline" style="font-size:11px">View Full Profile</a>
  </div>
  <div style="padding:12px 16px;display:flex;flex-wrap:wrap;gap:16px;align-items:center">
    <div style="text-align:center;min-width:90px">
      <div style="font-size:22px;font-weight:800;color:#f59e0b"><?= e($_pxRankProfile->rank_label ?? 'Unranked') ?></div>
      <div style="font-size:11px;color:var(--fg2)">Current Rank</div>
    </div>
    <div style="text-align:center;min-width:100px">
      <div style="font-size:18px;font-weight:700;color:var(--green)">$<?= number_format((float)$_pxRankProfile->withdrawal_wallet, 2) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Wallet</div>
    </div>
    <div style="text-align:center;min-width:100px">
      <div style="font-size:18px;font-weight:700">$<?= number_format((float)$_pxRankProfile->total_earned, 2) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Total Earned</div>
    </div>
    <div style="text-align:center;min-width:90px">
      <div style="font-size:18px;font-weight:700;color:var(--ora)">$<?= number_format((float)$_pxRankProfile->total_withdrawn, 2) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Withdrawn</div>
    </div>
    <div style="text-align:center;min-width:80px">
      <div style="font-size:18px;font-weight:700"><?= (int)$_pxRankProfile->direct_referrals_count ?></div>
      <div style="font-size:11px;color:var(--fg2)">Direct Refs</div>
    </div>
    <?php if($_pxRankProfile->referral_code): ?>
    <div style="text-align:center;min-width:100px">
      <div style="font-size:13px;font-weight:600;font-family:monospace;background:var(--bg2);padding:3px 8px;border-radius:5px"><?= e($_pxRankProfile->referral_code) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Referral Code</div>
    </div>
    <?php endif; ?>
    <div style="text-align:center;min-width:80px">
      <div style="font-size:13px;font-weight:600">
        <?php if($_pxRankProfile->is_active): ?>
          <span style="color:var(--green)"><i class="fa-solid fa-circle-check"></i> Active</span>
        <?php else: ?>
          <span style="color:var(--muted)"><i class="fa-solid fa-circle-xmark"></i> Inactive</span>
        <?php endif; ?>
      </div>
      <div style="font-size:11px;color:var(--fg2)">Status</div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:340px 1fr">

<!-- Client Info Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i><?= $isNew?'Client Info':'Edit Info' ?></h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_client">
    <div class="form-row">
      <div class="form-group"><label class="form-label">First Name</label><input type="text" name="first_name" class="form-control" required value="<?= e($client->first_name??'') ?>"></div>
      <div class="form-group"><label class="form-label">Last Name</label><input type="text" name="last_name" class="form-control" required value="<?= e($client->last_name??'') ?>"></div>
    </div>
    <div class="form-group"><label class="form-label">Email</label><input type="email" name="email" class="form-control" required value="<?= e($client->email??'') ?>"></div>
    <?php if($isNew): ?><div class="form-group"><label class="form-label">Password</label><input type="password" name="password" class="form-control" required></div><?php endif; ?>
    <?php if(!$isNew): ?>
    <div class="form-group"><label class="form-label">Password Reset</label>
      <button type="button" class="btn btn-xs btn-outline" onclick="sendPasswordReset(<?= (int)$client->id ?>)">
        <i class="fa-solid fa-envelope"></i> Send Password Reset Email
      </button>
    </div>
    <?php endif; ?>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Phone</label><input type="text" name="phone" class="form-control" value="<?= e($client->phone??'') ?>"></div>
      <div class="form-group"><label class="form-label">Country</label><input type="text" name="country" class="form-control" value="<?= e($client->country??'') ?>"></div>
    </div>
    <div class="form-group"><label class="form-label">MT5 Login</label><input type="number" name="mt5_login" class="form-control" value="<?= $client->mt5_login??'' ?>"></div>
    <div class="form-group"><label class="form-label">IB Partner</label>
      <?php
        $currentIbName = ''; $currentIbEmail = '';
        foreach($ibs as $_i) { if($_i->id==($client->ib_id??0)){$currentIbName=$_i->name;$currentIbEmail=$_i->email;break;} }
        $ibListJson = json_encode(array_map(fn($i)=>['id'=>$i->id,'name'=>$i->name,'email'=>$i->email], $ibs), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT);
        $initIbId   = (int)($client->ib_id??0);
        $initLabel  = $initIbId ? e($currentIbName.' ('.$currentIbEmail.')') : '';
      ?>
      <input type="hidden" id="ib_id_val" name="ib_id" value="<?= $initIbId ?>">
      <div style="position:relative">
        <input type="text" id="ib_search_input" class="form-control" autocomplete="off"
               placeholder="Type to search IB by name, email or ID…"
               value="<?= $initLabel ?>">
        <?php if($initIbId): ?>
        <span id="ib_clear_btn" onclick="ibClear()" title="Remove IB"
              style="position:absolute;right:10px;top:50%;transform:translateY(-50%);cursor:pointer;color:#f87171;font-size:14px;line-height:1;padding:4px">
          <i class="fa-solid fa-xmark"></i>
        </span>
        <?php else: ?>
        <span id="ib_clear_btn" onclick="ibClear()" title="Remove IB"
              style="position:absolute;right:10px;top:50%;transform:translateY(-50%);cursor:pointer;color:#f87171;font-size:14px;line-height:1;padding:4px;display:none">
          <i class="fa-solid fa-xmark"></i>
        </span>
        <?php endif; ?>
      </div>
      <!-- IB dropdown is appended to <body> via JS for proper visibility -->
      <?php if($initIbId): ?>
      <div id="ib_current_badge" style="margin-top:6px;font-size:12px;color:var(--fg2)">
        <i class="fa-solid fa-link" style="color:var(--acc)"></i>
        Currently assigned: <strong style="color:var(--fg)"><?= e($currentIbName) ?></strong>
        <span style="color:var(--fg2)">(<?= e($currentIbEmail) ?>)</span>
      </div>
      <?php else: ?>
      <div id="ib_current_badge" style="margin-top:6px;font-size:12px;color:var(--fg2);display:none"></div>
      <?php endif; ?>
      <script>
      (function(){
        const ibList  = <?= $ibListJson ?>;
        const inp     = document.getElementById('ib_search_input');
        const hid     = document.getElementById('ib_id_val');
        const clearBtn= document.getElementById('ib_clear_btn');
        const badge   = document.getElementById('ib_current_badge');
        let ddOpen    = false;

        // Create dropdown on <body> so no parent overflow can clip it
        const dd = document.createElement('div');
        dd.id = 'ib_search_dd';
        dd.style.cssText = 'display:none;position:fixed;z-index:9999;background:var(--glass,#0d1120);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);border:1px solid var(--glass-bor,#333);border-radius:10px;max-height:280px;overflow-y:auto;box-shadow:0 12px 40px rgba(0,0,0,.6);min-width:320px';
        dd.innerHTML = '<div style="padding:10px 12px;font-size:11px;color:var(--fg2);border-bottom:1px solid var(--bor);text-transform:uppercase;letter-spacing:.5px;position:sticky;top:0;background:var(--glass,#0d1120);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);z-index:1">Select IB Partner</div>'
          + '<div onmousedown="event.preventDefault();ibSelect(0,\'\',\'\')" style="padding:9px 14px;cursor:pointer;font-size:13px;color:#f87171;border-bottom:1px solid var(--bor);display:flex;align-items:center;gap:8px;position:sticky;top:35px;background:var(--glass,#0d1120);backdrop-filter:blur(24px);-webkit-backdrop-filter:blur(24px);z-index:1">'
          + '<i class="fa-solid fa-xmark"></i> No IB (Direct Client)</div>'
          + '<div id="ib_dd_list"></div>';
        document.body.appendChild(dd);
        const list = document.getElementById('ib_dd_list');

        function positionDd() {
          const r = inp.getBoundingClientRect();
          dd.style.top  = (r.bottom + 4) + 'px';
          dd.style.left = r.left + 'px';
          dd.style.width = Math.max(r.width, 320) + 'px';
          // If dropdown would go off-screen bottom, show above
          const ddH = dd.offsetHeight || 280;
          if (r.bottom + 4 + ddH > window.innerHeight) {
            dd.style.top = Math.max(4, r.top - ddH - 4) + 'px';
          }
        }

        function openDd(q) {
          renderList(q);
          dd.style.display = 'block';
          positionDd();
          ddOpen = true;
        }
        function closeDd() {
          dd.style.display = 'none';
          ddOpen = false;
          const curId = parseInt(hid.value) || 0;
          if (curId) {
            const match = ibList.find(i => i.id === curId);
            if (match) inp.value = match.name + ' (' + match.email + ')';
          } else {
            inp.value = '';
          }
        }
        function renderList(q) {
          list.innerHTML = '';
          const lq = q.toLowerCase().trim();
          const matches = lq
            ? ibList.filter(i =>
                i.name.toLowerCase().includes(lq) ||
                i.email.toLowerCase().includes(lq) ||
                String(i.id).includes(lq))
            : ibList;
          if (!matches.length) {
            list.innerHTML = '<div style="padding:12px 14px;color:var(--fg2);font-size:13px">No IBs found</div>';
            return;
          }
          matches.slice(0, 40).forEach(i => {
            const d = document.createElement('div');
            d.style.cssText = 'padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;align-items:center;gap:8px';
            d.onmouseenter = function(){ d.style.background='rgba(108,140,255,.1)'; };
            d.onmouseleave = function(){ d.style.background=''; };
            d.innerHTML =
              '<div style="flex:1"><span style="font-weight:600;color:var(--fg)">' + i.name + '</span>'
              + ' <span style="color:var(--fg2);font-size:11px">' + i.email + '</span></div>'
              + '<span style="color:var(--acc);font-size:11px;flex-shrink:0">#' + i.id + '</span>';
            d.addEventListener('mousedown', function(e) {
              e.preventDefault();
              ibSelect(i.id, i.name, i.email);
            });
            list.appendChild(d);
          });
        }

        inp.addEventListener('focus', function() { openDd(inp.value); });
        inp.addEventListener('input', function() { renderList(inp.value); if (!ddOpen) openDd(inp.value); else positionDd(); });
        inp.addEventListener('blur',  function() { setTimeout(closeDd, 200); });
        window.addEventListener('scroll', function() { if (ddOpen) positionDd(); }, true);
        window.addEventListener('resize', function() { if (ddOpen) positionDd(); });

        window.ibSelect = function(id, name, email) {
          hid.value         = id;
          inp.value         = id ? name + ' (' + email + ')' : '';
          clearBtn.style.display = id ? '' : 'none';
          if (id) {
            badge.innerHTML   = '<i class="fa-solid fa-link" style="color:var(--acc)"></i> Currently assigned: <strong style="color:var(--fg)">' + name + '</strong> <span style="color:var(--fg2)">(' + email + ')</span>';
            badge.style.display = '';
          } else {
            badge.style.display = 'none';
          }
          closeDd();
        };
        window.ibClear = function() {
          ibSelect(0, '', '');
          inp.focus();
        };
      })();
      </script>
    </div>
    <div class="form-group"><label class="form-label">Status</label>
      <select name="status" class="form-control">
        <option value="pending"   <?= ($client->status??'')=='pending'   ?'selected':'' ?>>Pending</option>
        <option value="active"    <?= ($client->status??'')=='active'    ?'selected':'' ?>>Active</option>
        <option value="suspended" <?= ($client->status??'')=='suspended' ?'selected':'' ?>>Suspended</option>
      </select>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-save"></i> Save</button>
  </form>
  <?php if($client): ?>
  <!-- MT5 Accounts Info -->
  <?php if(!empty($clientAccounts)): ?>
  <div style="margin-top:14px;padding:12px;background:rgba(108,140,255,.08);border-radius:10px;border:1px solid rgba(108,140,255,.2)">
    <div style="font-size:12px;color:var(--fg2);margin-bottom:6px;font-weight:600;text-transform:uppercase;letter-spacing:.5px">MT5 Accounts (<?= count($clientAccounts) ?>)</div>
    <?php foreach($clientAccounts as $_acc):
      $_d = $mt5All[(int)$_acc->mt5_login] ?? [];
    ?>
    <div style="<?= !$_acc->is_primary?'margin-top:8px;padding-top:8px;border-top:1px solid rgba(108,140,255,.15)':'' ?>">
      <div class="grid-form-2" style="gap:4px;font-size:13px">
        <span style="color:var(--fg2)">Login:</span><code style="color:var(--acc)"><?= $_acc->mt5_login ?><?= $_acc->is_primary?' ⭐':'' ?></code>
        <span style="color:var(--fg2)">Group:</span><span><?= e($_d['group']??$_acc->mt5_group??'—') ?></span>
        <span style="color:var(--fg2)">Balance:</span><span><?= money((float)($_d['balance']??0)) ?></span>
        <span style="color:var(--fg2)">Leverage:</span><span><?= isset($_d['leverage'])&&$_d['leverage']?'1:'.(int)$_d['leverage']:'—' ?></span>
        <?php
          $_mpw = crmDecrypt($_acc->master_password ?? '');
          $_ipw = crmDecrypt($_acc->investor_password ?? '');
        ?>
        <span style="color:var(--fg2)">Master PW:</span>
        <?php if($_mpw): ?>
        <span style="display:flex;align-items:center;gap:4px">
          <code style="user-select:all;font-size:12px;color:var(--fg)"><?= e($_mpw) ?></code>
          <button type="button" class="btn btn-xs btn-outline" style="padding:0 4px;font-size:10px" onclick="navigator.clipboard.writeText('<?= e($_mpw) ?>');this.innerHTML='<i class=\'fa-solid fa-check\'></i>';setTimeout(()=>this.innerHTML='<i class=\'fa-solid fa-copy\'></i>',1500)" title="Copy"><i class="fa-solid fa-copy"></i></button>
        </span>
        <?php else: ?>
        <span style="color:var(--muted);font-size:11px">Not set</span>
        <?php endif; ?>
        <span style="color:var(--fg2)">Investor PW:</span>
        <?php if($_ipw): ?>
        <span style="display:flex;align-items:center;gap:4px">
          <code style="user-select:all;font-size:12px;color:var(--fg)"><?= e($_ipw) ?></code>
          <button type="button" class="btn btn-xs btn-outline" style="padding:0 4px;font-size:10px" onclick="navigator.clipboard.writeText('<?= e($_ipw) ?>');this.innerHTML='<i class=\'fa-solid fa-check\'></i>';setTimeout(()=>this.innerHTML='<i class=\'fa-solid fa-copy\'></i>',1500)" title="Copy"><i class="fa-solid fa-copy"></i></button>
        </span>
        <?php else: ?>
        <span style="color:var(--muted);font-size:11px">Not set</span>
        <?php endif; ?>
        <?php if($_acc->label): ?><span style="color:var(--fg2)">Label:</span><span><?= e($_acc->label) ?></span><?php endif; ?>
      </div>
      <div style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap">
      <button class="btn btn-xs btn-outline" style="font-size:11px;border-color:var(--ora);color:var(--ora)"
        onclick="cvRestoreHistory(<?= $client->id ?>,<?= (int)$_acc->mt5_login ?>)"><i class="fa-solid fa-clock-rotate-left"></i> Restore History</button>
      <button class="btn btn-xs btn-outline" style="font-size:11px;border-color:var(--acc);color:var(--acc)"
        onclick="cvViewMt5Live(<?= (int)$_acc->mt5_login ?>)"><i class="fa-solid fa-satellite-dish"></i> Live Data</button>
      </div>
      <div id="cv-restore-<?= (int)$_acc->mt5_login ?>" style="display:none;margin-top:6px;font-size:12px"></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <form method="post" style="margin-top:14px">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_note">
    <div class="form-group"><label class="form-label">Admin Notes</label>
      <textarea name="notes" class="form-control" rows="3"><?= e($client->notes??'') ?></textarea>
    </div>
    <button type="submit" class="btn btn-sm btn-outline" style="width:100%">Save Note</button>
  </form>

  <!-- Onboarding Checklist -->
  <?php
  $_ob = [];
  // Profile complete: first name, last name, email, phone, country
  $_profileOk = !empty($client->first_name) && !empty($client->last_name) && !empty($client->email) && !empty($client->phone) && !empty($client->country);
  $_ob[] = ['Profile Complete', $_profileOk, 'Name + email + phone + country filled'];
  // KYC approved
  $_kycOk = ($client->kyc_status??'') === 'approved';
  $_ob[] = ['KYC Approved', $_kycOk, 'Identity documents verified'];
  // First deposit
  $_depOk = count($deposits) > 0;
  $_ob[] = ['First Deposit', $_depOk, count($deposits).' deposit(s) on record'];
  // MT5 account linked
  $_mt5Ok = !empty($client->mt5_login) || !empty($clientAccounts);
  $_ob[] = ['MT5 Account Linked', $_mt5Ok, $_mt5Ok ? 'MT5 #'.($client->mt5_login ?: ($clientAccounts[0]->mt5_login??'')) : 'No MT5 account'];
  // First trade placed
  $_tradeOk = count($tradeHistory) > 0;
  $_ob[] = ['First Trade Placed', $_tradeOk, count($tradeHistory).' trade(s) in history'];
  // 2FA enabled (check column if exists, graceful fallback)
  $_2faOk = !empty($client->two_factor_secret ?? null);
  $_ob[] = ['2FA Enabled', $_2faOk, $_2faOk ? 'Two-factor auth active' : 'Not yet enabled'];

  $_obDone = count(array_filter($_ob, fn($s)=>$s[1]));
  $_obTotal = count($_ob);
  $_obPct = round($_obDone / $_obTotal * 100);
  $_obColor = $_obPct >= 100 ? '#10b981' : ($_obPct >= 60 ? '#f59e0b' : '#ef4444');
  ?>
  <div style="margin-top:16px;background:var(--inp);border-radius:10px;padding:14px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
      <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2)">Onboarding</div>
      <div style="font-size:12px;font-weight:700;color:<?= $_obColor ?>"><?= $_obDone ?>/<?= $_obTotal ?></div>
    </div>
    <div style="height:4px;background:rgba(255,255,255,.1);border-radius:2px;margin-bottom:12px;overflow:hidden">
      <div style="height:100%;width:<?= $_obPct ?>%;background:<?= $_obColor ?>;border-radius:2px;transition:width .4s"></div>
    </div>
    <?php foreach($_ob as $_step): ?>
    <div style="display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid rgba(255,255,255,.05)">
      <i class="fa-solid <?= $_step[1] ? 'fa-circle-check' : 'fa-circle' ?>" style="font-size:14px;color:<?= $_step[1] ? '#10b981' : 'rgba(255,255,255,.2)' ?>;flex-shrink:0"></i>
      <div style="flex:1;min-width:0">
        <div style="font-size:12px;font-weight:<?= $_step[1] ? '600' : '400' ?>;color:<?= $_step[1] ? 'var(--fg)' : 'var(--fg2)' ?>"><?= $_step[0] ?></div>
        <div style="font-size:10px;color:var(--fg2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= $_step[2] ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Right column: tabs -->
<?php if(!$isNew): ?>
<div>
<!-- Tab nav -->
<div class="tab-bar" style="gap:4px;margin-bottom:12px">
  <button onclick="showTab('tab-positions')" class="tab-btn <?= $activeTab==='positions'?'active':'' ?>" id="btn-tab-positions">Positions</button>
  <button onclick="showTab('tab-deposits')" class="tab-btn <?= $activeTab==='deposits'?'active':'' ?>" id="btn-tab-deposits">Deposits</button>
  <button onclick="showTab('tab-withdrawals')" class="tab-btn <?= $activeTab==='withdrawals'?'active':'' ?>" id="btn-tab-withdrawals">Withdrawals</button>
  <button onclick="showTab('tab-kyc')" class="tab-btn <?= $activeTab==='kyc'?'active':'' ?>" id="btn-tab-kyc">KYC (<?= count($docs) ?>)</button>
  <button onclick="showTab('tab-exchanges')" class="tab-btn <?= $activeTab==='exchanges'?'active':'' ?>" id="btn-tab-exchanges">Exchanges</button>
  <button onclick="showTab('tab-savings')" class="tab-btn <?= $activeTab==='savings'?'active':'' ?>" id="btn-tab-savings">Savings</button>
  <button onclick="showTab('tab-balance-ops')" class="tab-btn <?= $activeTab==='balance-ops'?'active':'' ?>" id="btn-tab-balance-ops">Bal. Ops</button>
  <button onclick="showTab('tab-compliances')" class="tab-btn <?= $activeTab==='compliances'?'active':'' ?>" id="btn-tab-compliances">Notes <span style="background:rgba(255,150,50,.2);color:#f97316;border-radius:10px;padding:1px 6px;font-size:11px"><?= count($clientComments) ?></span></button>
  <button onclick="showTab('tab-devices')" class="tab-btn <?= $activeTab==='devices'?'active':'' ?>" id="btn-tab-devices">Devices</button>
  <button onclick="showTab('tab-mailing')" class="tab-btn <?= $activeTab==='mailing'?'active':'' ?>" id="btn-tab-mailing">Emails</button>
  <button onclick="showTab('tab-history')" class="tab-btn <?= $activeTab==='history'?'active':'' ?>" id="btn-tab-history">History</button>
  <button onclick="showTab('tab-trades')" class="tab-btn <?= $activeTab==='trades'?'active':'' ?>" id="btn-tab-trades">Trades</button>
  <button onclick="showTab('tab-accounts')" class="tab-btn <?= $activeTab==='accounts'?'active':'' ?>" id="btn-tab-accounts"><i class="fa-solid fa-chart-column" style="font-size:10px"></i> Accounts</button>
  <button onclick="showTab('tab-fund-flow')" class="tab-btn <?= $activeTab==='fund-flow'?'active':'' ?>" id="btn-tab-fund-flow"><i class="fa-solid fa-arrows-left-right" style="font-size:10px"></i> Fund Flow</button>
  <button onclick="showTab('tab-ib-info')" class="tab-btn <?= $activeTab==='ib-info'?'active':'' ?>" id="btn-tab-ib-info"><i class="fa-solid fa-handshake" style="font-size:10px"></i> IB/Agent</button>
  <button onclick="showTab('tab-comms')" class="tab-btn <?= $activeTab==='comms'?'active':'' ?>" id="btn-tab-comms"><i class="fa-solid fa-comments" style="font-size:10px"></i> Comms</button>
  <button onclick="showTab('tab-settings-client')" class="tab-btn <?= $activeTab==='settings'?'active':'' ?>" id="btn-tab-settings-client">Settings</button>
  <button onclick="showTab('tab-activity')" class="tab-btn <?= $activeTab==='activity'?'active':'' ?>" id="btn-tab-activity">Activity</button>
</div>

<!-- Open Positions -->
<div id="tab-positions" class="card tab-panel" <?= $activeTab!=='positions'?'style="display:none"':'' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Open Positions (<?= count($positions) ?>)</h2></div>
  <?php if(!$positions): ?><div class="empty"><i class="fa-solid fa-chart-line"></i><p>No open positions</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><?= count($clientAccounts)>1?'<th>MT5</th>':'' ?><th>Symbol</th><th>Type</th><th>Volume</th><th>Open Price</th><th>Current P&L</th></tr></thead><tbody>
  <?php foreach($positions as $p): $pl=$p['profit']??0; ?>
  <tr>
    <?= count($clientAccounts)>1?'<td style="font-family:monospace;font-size:12px">#'.($p['_mt5_login']??'').'</td>':'' ?>
    <td><strong><?= e($p['symbol']??'') ?></strong></td>
    <td><?= ($p['type']??0)==0?'<span class="badge badge-green">Buy</span>':'<span class="badge badge-red">Sell</span>' ?></td>
    <td><?= $p['volume']??0 ?></td>
    <td><?= number_format($p['priceOpen']??0,5) ?></td>
    <td class="<?= $pl>=0?'text-green':'text-red' ?>" style="font-weight:600"><?= $pl>=0?'+':'' ?><?= money($pl) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- Deposits -->
<div id="tab-deposits" class="card tab-panel" <?= $activeTab!=='deposits'?'style="display:none"':'' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-download"></i>Deposits</h2><a href="deposits.php?client=<?= $id ?>" class="btn btn-sm btn-outline">All</a></div>
  <?php if(!$deposits): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposits</p></div><?php else: ?>
  <table><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Status</th></tr></thead><tbody>
  <?php foreach($deposits as $d): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($d->created_at)) ?></td>
    <td class="text-green"><?= money($d->amount) ?></td>
    <td style="font-size:12px"><?= e($d->method??'—') ?><?php if(str_starts_with($d->notes ?? '', 'Restored from MT5')): ?> <span class="badge badge-orange" style="font-size:9px" title="<?= e($d->notes) ?>"><i class="fa-solid fa-clock-rotate-left"></i> Restored</span><?php endif; ?></td>
    <td><?= badge($d->status) ?></td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Withdrawals -->
<div id="tab-withdrawals" class="card tab-panel" <?= $activeTab!=='withdrawals'?'style="display:none"':'' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-upload"></i>Withdrawals</h2><a href="withdrawals.php?client=<?= $id ?>" class="btn btn-sm btn-outline">All</a></div>
  <?php if(!$withdrawals): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawals</p></div><?php else: ?>
  <table><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Status</th></tr></thead><tbody>
  <?php foreach($withdrawals as $w): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($w->created_at)) ?></td>
    <td class="text-red"><?= money($w->amount) ?></td>
    <td style="font-size:12px"><?= e($w->method??'—') ?><?php if(str_starts_with($w->notes ?? '', 'Restored from MT5')): ?> <span class="badge badge-orange" style="font-size:9px" title="<?= e($w->notes) ?>"><i class="fa-solid fa-clock-rotate-left"></i> Restored</span><?php endif; ?></td>
    <td><?= badge($w->status) ?></td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- KYC Docs -->
<div id="tab-kyc" class="card tab-panel" <?= $activeTab!=='kyc'?'style="display:none"':'' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>KYC Documents</h2></div>
  <?php if(!$docs): ?><div class="empty"><i class="fa-solid fa-folder-open"></i><p>No documents uploaded</p></div><?php else: ?>
  <table><thead><tr><th>Type</th><th>File</th><th>Status</th><th>Date</th><th>Action</th></tr></thead><tbody>
  <?php foreach($docs as $d): ?><tr>
    <td><?= e(ucwords(str_replace('_',' ',$d->doc_type??''))) ?></td>
    <td><a href="ajax_kyc_doc.php?f=<?= rawurlencode($d->stored_name??'') ?>" target="_blank" style="color:var(--acc)">View →</a></td>
    <td><?= badge($d->status) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y',strtotime($d->created_at)) ?></td>
    <td>
      <form method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="kyc_doc">
        <input type="hidden" name="doc_id" value="<?= $d->id ?>">
        <input type="hidden" name="client_id" value="<?= $id ?>">
        <button name="doc_status" value="approved" class="btn btn-xs btn-success">✓</button>
        <button name="doc_status" value="rejected" class="btn btn-xs btn-danger">✗</button>
      </form>
    </td>
  </tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Balance Ops History -->
<div id="tab-balance-ops" class="card tab-panel" <?= $activeTab!=='balance-ops'?'style="display:none"':'' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Balance Op History</h2></div>
  <?php if(!$balanceOps): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No operations</p></div><?php else: ?>
  <table><thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Comment</th><th>Status</th></tr></thead><tbody>
  <?php foreach($balanceOps as $o):
    $isPos = in_array($o->op_type,['deposit','credit','bonus','correction','deposit_restore']); ?>
  <tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($o->created_at)) ?></td>
    <td><?= badge($o->op_type) ?></td>
    <td class="<?= $isPos?'text-green':'text-red' ?>"><?= $isPos?'+':'-' ?><?= money($o->amount) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($o->comment??'') ?></td>
    <td><?= badge($o->status) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<!-- Activity Log -->
<div id="tab-activity" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-timeline"></i>Activity Log</h2></div>
  <?php if(!$activityLog): ?>
  <div class="empty"><i class="fa-solid fa-clock"></i><p>No activity recorded yet.</p></div>
  <?php else: ?>
  <div style="padding:8px 0">
  <?php foreach($activityLog as $ev): ?>
  <div style="display:flex;gap:12px;padding:10px 16px;border-bottom:1px solid var(--bor)">
    <div style="width:36px;height:36px;border-radius:50%;background:rgba(108,140,255,.15);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <?php
      $icons=['DEPOSIT'=>'fa-arrow-down','WITHDRAWAL'=>'fa-arrow-up','MT5_PASSWORD_RESET'=>'fa-key','LEVERAGE_CHANGED'=>'fa-sliders',
              'FLAGGED'=>'fa-flag','UNFLAGGED'=>'fa-flag-checkered','KYC'=>'fa-id-card','NOTE_UPDATED'=>'fa-note-sticky',
              'BALANCE_OP'=>'fa-coins','GROUP_CHANGED'=>'fa-layer-group'];
      $icon = 'fa-circle-dot';
      foreach($icons as $k=>$v) if(str_starts_with($ev->event_type,$k)){$icon=$v;break;}
      ?><i class="fa-solid <?= $icon ?>" style="color:var(--acc);font-size:14px"></i>
    </div>
    <div style="flex:1">
      <div style="font-size:13px;font-weight:500"><?= e(str_replace('_',' ', ucwords(strtolower($ev->event_type),'_'))) ?></div>
      <div style="font-size:12px;color:var(--fg2)"><?= e($ev->details) ?></div>
    </div>
    <div style="font-size:11px;color:var(--fg2);white-space:nowrap"><?= ago($ev->created_at) ?></div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- ── EXCHANGES TAB ─────────────────────────────────────────────── -->
<div id="tab-exchanges" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-arrow-right-arrow-left"></i>Currency Exchanges</h2>
    <a href="exchanges.php?client=<?= $id ?>" class="btn btn-sm btn-outline">All Exchanges</a>
  </div>
  <?php if(!$exchanges): ?><div class="empty"><i class="fa-solid fa-arrows-rotate"></i><p>No exchanges yet.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Date</th><th>From</th><th>To</th><th>Rate</th><th>Status</th></tr></thead><tbody>
  <?php foreach($exchanges as $ex): ?>
  <tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($ex->created_at)) ?></td>
    <td><?= money($ex->from_amount) ?> <span style="color:var(--fg2)"><?= e($ex->from_currency) ?></span></td>
    <td><?= money($ex->to_amount) ?> <span style="color:var(--fg2)"><?= e($ex->to_currency) ?></span></td>
    <td style="font-size:12px"><?= number_format($ex->rate,6) ?><?php if($ex->markup_pct>0): ?> <small style="color:var(--ora)">+<?= $ex->markup_pct ?>%</small><?php endif; ?></td>
    <td><?= badge($ex->status) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── SAVINGS TAB ────────────────────────────────────────────────── -->
<div id="tab-savings" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-piggy-bank"></i>Savings Plans</h2>
    <a href="savings.php?action=new&client_id=<?= $id ?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> Enroll</a>
  </div>
  <?php if(!$savingsPlans): ?><div class="empty"><i class="fa-solid fa-piggy-bank"></i><p>No savings plans.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Plan</th><th>Amount</th><th>Rate</th><th>Status</th><th>Started</th><th>Matures</th><th>Interest Paid</th></tr></thead><tbody>
  <?php foreach($savingsPlans as $sp): ?>
  <tr>
    <td><?= e($sp->preset_name??'—') ?></td>
    <td><?= money($sp->amount) ?> <span style="color:var(--fg2)"><?= e($sp->currency) ?></span></td>
    <td><?= number_format($sp->interest_rate,2) ?>% p.a.</td>
    <td><?= badge($sp->status) ?></td>
    <td style="font-size:12px"><?= date('d M Y',strtotime($sp->started_at)) ?></td>
    <td style="font-size:12px"><?= $sp->matures_at ? date('d M Y',strtotime($sp->matures_at)) : '—' ?></td>
    <td class="text-green"><?= money($sp->total_interest_paid) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── COMPLIANCES TAB (internal notes) ──────────────────────────── -->
<div id="tab-compliances" class="card tab-panel" <?= $activeTab==='compliances'?'':'style="display:none"' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-shield-halved"></i>Internal Notes</h2></div>
  <div style="padding:16px 18px 0">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action2" value="add_comment">
      <div style="display:flex;gap:8px;align-items:flex-end">
        <textarea name="comment" class="form-control" rows="2" placeholder="Add internal compliance note (not visible to client)…" style="flex:1;resize:vertical" required></textarea>
        <button class="btn btn-primary" style="height:40px"><i class="fa-solid fa-plus"></i> Add</button>
      </div>
    </form>
  </div>
  <?php if(!$clientComments): ?>
  <div class="empty" style="padding:30px"><i class="fa-solid fa-note-sticky"></i><p>No internal notes yet.</p></div>
  <?php else: ?>
  <div style="padding:12px 0">
  <?php foreach($clientComments as $c): ?>
  <div style="padding:12px 18px;border-bottom:1px solid var(--bor);display:flex;gap:12px;align-items:flex-start">
    <div style="flex:1">
      <div style="font-size:13px;line-height:1.5"><?= nl2br(e($c->comment)) ?></div>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">
        <i class="fa-solid fa-user" style="margin-right:3px"></i><?= e($c->admin_name??'Admin') ?>
        &nbsp;·&nbsp;<?= date('d M Y H:i',strtotime($c->created_at)) ?>
      </div>
    </div>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action2" value="delete_comment">
      <input type="hidden" name="comment_id" value="<?= $c->id ?>">
      <button class="btn btn-xs btn-outline" style="color:var(--red);border-color:var(--red)" title="Delete note" onclick="return confirm('Delete this note?')"><i class="fa-solid fa-trash"></i></button>
    </form>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- ── DEVICES TAB ────────────────────────────────────────────────── -->
<div id="tab-devices" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-laptop"></i>Devices &amp; Login Sessions</h2></div>
  <?php if(!$clientDevices): ?>
  <div class="empty"><i class="fa-solid fa-laptop"></i><p>No device sessions recorded.<br><small style="color:var(--fg2)">Sessions are tracked from the next login.</small></p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>IP Address</th><th>OS / Browser</th><th>Location</th><th>Status</th><th>Date</th></tr></thead><tbody>
  <?php foreach($clientDevices as $dv): ?>
  <tr>
    <td style="font-family:monospace;font-size:12px"><?= e($dv->ip_address??'—') ?></td>
    <td style="font-size:12px"><?= e($dv->os??'') ?><?= $dv->browser ? ' / '.e($dv->browser) : '' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($dv->city??'') ?><?= $dv->country ? ', '.e($dv->country) : '' ?></td>
    <td><?= $dv->login_status==='failed'?'<span class="badge badge-red">Failed</span>':'<span class="badge badge-green">Success</span>' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($dv->created_at)) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── MAILING LOG TAB ────────────────────────────────────────────── -->
<div id="tab-mailing" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-envelope"></i>Email Log</h2></div>
  <?php if(!$mailingLog): ?>
  <div class="empty"><i class="fa-solid fa-envelope"></i><p>No emails sent to this client yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Subject</th><th>Template</th><th>Status</th><th>Date</th></tr></thead><tbody>
  <?php foreach($mailingLog as $ml): ?>
  <tr>
    <td style="font-size:13px"><?= e($ml->subject) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($ml->template_key??'—') ?></td>
    <td>
      <?php if($ml->status==='sent'): ?><span class="badge badge-green">Sent</span>
      <?php elseif($ml->status==='failed'): ?><span class="badge badge-red" title="<?= e($ml->error_message??'') ?>">Failed</span>
      <?php else: ?><span class="badge badge-orange">Queued</span><?php endif; ?>
    </td>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($ml->created_at)) ?></td>
  </tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── HISTORY TAB ────────────────────────────────────────────────── -->
<div id="tab-history" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Account History</h2></div>
  <?php
  // Login history
  $loginHist = [];
  try { $loginHist = dbRows("SELECT * FROM login_history WHERE client_id=? ORDER BY created_at DESC LIMIT 30",[$id]); } catch(\Throwable $e){}
  ?>
  <div style="padding:0 18px 8px">
    <div style="font-size:12px;font-weight:600;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin:16px 0 8px">Login Sessions</div>
    <?php if(!$loginHist): ?><p style="font-size:13px;color:var(--fg2)">No login history.</p>
    <?php else: ?>
    <table class="data-table" style="margin-bottom:16px"><thead><tr><th>Date</th><th>IP</th><th>Status</th></tr></thead><tbody>
    <?php foreach($loginHist as $lh): ?>
    <tr>
      <td style="font-size:12px"><?= date('d M Y H:i',strtotime($lh->created_at)) ?></td>
      <td style="font-family:monospace;font-size:12px"><?= e($lh->ip_address??'—') ?></td>
      <td><?= ($lh->success??1)?'<span class="badge badge-green">Success</span>':'<span class="badge badge-red">Failed</span>' ?></td>
    </tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>

    <div style="font-size:12px;font-weight:600;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin:16px 0 8px">Verification Level History</div>
    <?php
    $kycHistory = [];
    try { $kycHistory = dbRows("SELECT k.*,COALESCE(a.name,b.name,'System') AS admin_name FROM crm_kyc_overrides k LEFT JOIN crm_admins a ON a.id=k.approved_by LEFT JOIN crm_admins b ON b.id=k.requested_by WHERE k.client_id=? ORDER BY k.created_at DESC",[$id]); } catch(\Throwable $_e){}
    ?>
    <?php if(!$kycHistory): ?><p style="font-size:13px;color:var(--fg2)">No KYC level changes.</p>
    <?php else: ?>
    <table class="data-table" style="margin-bottom:16px"><thead><tr><th>Date</th><th>Status</th><th>Reason</th><th>By</th></tr></thead><tbody>
    <?php foreach($kycHistory as $kh): ?>
    <tr>
      <td style="font-size:12px"><?= date('d M Y H:i',strtotime($kh->created_at)) ?></td>
      <td><?= badge($kh->status??'pending') ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($kh->reason??'—') ?></td>
      <td style="font-size:12px"><?= e($kh->admin_name??'System') ?></td>
    </tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>
  </div>
</div>

<!-- ── TRADES TAB ─────────────────────────────────────────────────── -->
<div id="tab-trades" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Trade History</h2>
    <?php if($clientAccounts): ?><span style="font-size:12px;color:var(--fg2)">Last 50 deals per account</span><?php endif; ?>
  </div>
  <?php if(!$tradeHistory): ?>
  <div class="empty"><i class="fa-solid fa-chart-line"></i><p>No trade history available.<br><small style="color:var(--fg2)">MT5 history API may not be enabled, or no trades recorded.</small></p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr>
    <?= count($clientAccounts)>1?'<th>MT5</th>':'' ?>
    <th>Deal #</th><th>Symbol</th><th>Type</th><th>Volume</th><th>Price</th><th>Profit</th><th>Commission</th><th>Date</th>
  </tr></thead><tbody>
  <?php foreach(array_slice($tradeHistory,0,100) as $tr):
    $profit = (float)($tr['profit'] ?? $tr['Profit'] ?? 0);
    $vol    = $tr['volume'] ?? $tr['Volume'] ?? $tr['lots'] ?? '—';
    $symbol = $tr['symbol'] ?? $tr['Symbol'] ?? '—';
    $price  = $tr['price'] ?? $tr['Price'] ?? 0;
    $comm   = (float)($tr['commission'] ?? $tr['Commission'] ?? 0);
    $type   = $tr['action'] ?? $tr['type'] ?? $tr['Action'] ?? '';
    $date   = $tr['time'] ?? $tr['Time'] ?? $tr['created_at'] ?? '';
  ?>
  <tr>
    <?= count($clientAccounts)>1?'<td style="font-family:monospace;font-size:11px">#'.($tr['_mt5_login']??'').'</td>':'' ?>
    <td style="font-family:monospace;font-size:12px"><?= $tr['dealId'] ?? $tr['deal'] ?? $tr['Deal'] ?? $tr['id'] ?? '—' ?></td>
    <td><strong><?= e($symbol) ?></strong></td>
    <td>
      <?php
        $typeUp = strtoupper((string)$type);
        if (str_contains($typeUp,'BUY')): ?><span class="badge badge-green"><?= e($type) ?></span>
      <?php elseif (str_contains($typeUp,'SELL')): ?><span class="badge badge-red"><?= e($type) ?></span>
      <?php else: ?><span class="badge"><?= e($type) ?></span><?php endif; ?>
    </td>
    <td><?= is_numeric($vol)?number_format((float)$vol,2):e($vol) ?></td>
    <td><?= is_numeric($price)?number_format((float)$price,5):e($price) ?></td>
    <td class="<?= $profit>=0?'text-green':'text-red' ?>" style="font-weight:600"><?= $profit>=0?'+':'' ?><?= money($profit) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= $comm?money($comm):'—' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= $date?date('d M Y H:i',is_numeric($date)?(int)$date:strtotime($date)):'—' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── SETTINGS TAB (per-client permissions) ─────────────────────── -->
<div id="tab-settings-client" class="card tab-panel" <?= $activeTab==='settings'?'':'style="display:none"' ?>>
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>Client Settings &amp; Permissions</h2></div>
  <div style="padding:18px">
  <div class="grid-2">
    <!-- Permissions -->
    <div>
      <div style="font-size:12px;font-weight:700;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin-bottom:14px">Feature Permissions</div>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action2" value="save_permissions">
        <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px">
          <?php foreach(['can_deposit'=>'Allow Deposits','can_withdraw'=>'Allow Withdrawals','can_exchange'=>'Allow Currency Exchange','can_transfer'=>'Allow Internal Transfers','can_verify'=>'Allow KYC Verification'] as $field=>$label): ?>
          <label style="display:flex;align-items:center;gap:10px;cursor:pointer">
            <input type="checkbox" name="<?= $field ?>" <?= ($clientPerms?($clientPerms->$field??1):1)?'checked':'' ?>>
            <span style="font-size:13px"><?= $label ?></span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">Max Demo Accounts</label><input type="number" name="demo_accounts_limit" class="form-control" min="0" max="50" value="<?= $clientPerms?($clientPerms->demo_accounts_limit??5):5 ?>"></div>
          <div class="form-group"><label class="form-label">Max Live Accounts</label><input type="number" name="live_accounts_limit" class="form-control" min="0" max="50" value="<?= $clientPerms?($clientPerms->live_accounts_limit??5):5 ?>"></div>
        </div>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Permissions</button>
      </form>
    </div>
    <!-- Profile extension -->
    <div>
      <div style="font-size:12px;font-weight:700;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin-bottom:14px">Profile Classification</div>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action2" value="save_profile_ext">
        <div class="form-group"><label class="form-label">Client Type</label>
          <select name="type_id" class="form-control">
            <option value="">— None —</option>
            <?php foreach($clientTypes as $ct): ?><option value="<?= $ct->id ?>" <?= $client&&$client->type_id==$ct->id?'selected':'' ?>><?= e($ct->name) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Jurisdiction</label>
          <select name="jurisdiction_id" class="form-control">
            <option value="">— None —</option>
            <?php foreach($jurisdictions as $jur): ?><option value="<?= $jur->id ?>" <?= $client&&$client->jurisdiction_id==$jur->id?'selected':'' ?>><?= e($jur->caption) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Risk Level</label>
          <select name="risk_level" class="form-control">
            <?php foreach(['low'=>'Low','medium'=>'Medium','high'=>'High'] as $k=>$v): ?><option value="<?= $k ?>" <?= ($client->risk_level??'low')===$k?'selected':'' ?>><?= $v ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Language</label>
          <select name="language" class="form-control">
            <?php foreach(['en'=>'English','ar'=>'Arabic','zh'=>'Chinese','ru'=>'Russian','es'=>'Spanish','fr'=>'French','hi'=>'Hindi'] as $k=>$v): ?><option value="<?= $k ?>" <?= ($client->language??'en')===$k?'selected':'' ?>><?= $v ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Birthday</label><input type="date" name="birthday" class="form-control" value="<?= e($client->birthday??'') ?>"></div>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Profile</button>
      </form>
    </div>
  </div>
  </div>
</div>

<!-- ── ACCOUNTS TAB (structured MT5 account list) ─────────────────── -->
<div id="tab-accounts" class="card tab-panel" style="display:none">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-chart-column"></i>Trading Accounts</h2>
    <div style="font-size:12px;color:var(--fg2)"><?= count($clientAccounts) ?> account<?= count($clientAccounts)!=1?'s':'' ?></div>
  </div>
  <?php if(!$clientAccounts): ?>
  <div class="empty"><i class="fa-solid fa-chart-column"></i><p>No trading accounts linked yet</p></div>
  <?php else: ?>
  <?php
  // Summary row
  $totalBal = 0; $totalEq = 0; $totalFm = 0;
  foreach($clientAccounts as $_a) { $d=$mt5All[(int)$_a->mt5_login]??[]; $totalBal+=(float)($d['balance']??0); $totalEq+=(float)($d['equity']??0); $totalFm+=(float)($d['freeMargin']??0); }
  ?>
  <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;padding:16px;border-bottom:1px solid var(--bor)">
    <div style="text-align:center"><div style="font-size:11px;color:var(--fg2);font-weight:600;text-transform:uppercase;letter-spacing:.5px">Total Balance</div><div style="font-size:20px;font-weight:700;color:var(--fg)"><?= money($totalBal) ?></div></div>
    <div style="text-align:center"><div style="font-size:11px;color:var(--fg2);font-weight:600;text-transform:uppercase;letter-spacing:.5px">Total Equity</div><div style="font-size:20px;font-weight:700;color:<?= $totalEq>=$totalBal?'var(--green)':'var(--red)' ?>"><?= money($totalEq) ?></div></div>
    <div style="text-align:center"><div style="font-size:11px;color:var(--fg2);font-weight:600;text-transform:uppercase;letter-spacing:.5px">Free Margin</div><div style="font-size:20px;font-weight:700;color:var(--fg)"><?= money($totalFm) ?></div></div>
  </div>
  <div class="table-wrap">
  <table class="data-table"><thead><tr>
    <th>Account #</th>
    <th>Platform</th>
    <th>Server</th>
    <th>Group</th>
    <th>Balance</th>
    <th>Equity</th>
    <th>Free Margin</th>
    <th>Leverage</th>
    <th>Status</th>
    <th>Created</th>
    <th>Primary</th>
  </tr></thead><tbody>
  <?php foreach($clientAccounts as $_a):
    $d  = $mt5All[(int)$_a->mt5_login] ?? [];
    $bal = (float)($d['balance']??0);
    $eq  = (float)($d['equity']??0);
    $fm  = (float)($d['freeMargin']??0);
    $lev = $d['leverage']??($d['Leverage']??'—');
    $grp = $d['group']??($d['Group']??$_a->account_group??'—');
    $srv = $d['server']??'—';
    $plat = stripos($grp,'mt4')!==false ? 'MT4' : 'MT5';
  ?>
  <tr>
    <td><code style="font-size:12px">#<?= (int)$_a->mt5_login ?></code></td>
    <td><span style="background:<?= $plat==='MT4'?'rgba(245,158,11,.15)':'rgba(59,130,246,.12)' ?>;color:<?= $plat==='MT4'?'#d97706':'#3b82f6' ?>;padding:2px 8px;border-radius:5px;font-size:11px;font-weight:700"><?= $plat ?></span></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($srv) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($grp) ?></td>
    <td style="font-weight:600;color:var(--fg)"><?= $bal?money($bal):'—' ?></td>
    <td style="font-weight:600;color:<?= $eq>=$bal?'var(--green)':'var(--red)' ?>"><?= $bal||$eq?money($eq):'—' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= $fm?money($fm):'—' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= $lev?'1:'.$lev:'' ?></td>
    <td><?= badge($_a->status??'active') ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= !empty($_a->created_at)?date('d M Y',strtotime($_a->created_at)):'—' ?></td>
    <td style="text-align:center"><?= $_a->is_primary?'<i class="fa-solid fa-star" style="color:#f59e0b" title="Primary account"></i>':'—' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>

<!-- ── FUND FLOW TAB (unified deposits + withdrawals + transfers) ─── -->
<div id="tab-fund-flow" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-arrows-left-right"></i>Fund Flow — Transaction History</h2></div>
  <?php
  // Merge deposits, withdrawals, and balance ops
  $fundRows = [];
  $deps2 = []; $wds2 = []; $bops2 = [];
  try { $deps2 = dbRows("SELECT 'deposit' AS type, amount, status, method AS channel, created_at, notes AS note FROM crm_deposits WHERE client_id=?",[$id]); } catch(\Throwable $_e){}
  try { $wds2  = dbRows("SELECT 'withdrawal' AS type, amount, status, method AS channel, created_at, notes AS note FROM crm_withdrawals WHERE client_id=?",[$id]); } catch(\Throwable $_e){}
  try { $bops2 = dbRows("SELECT op_type AS type, amount, status, 'Internal' AS channel, created_at, comment AS note FROM crm_balance_ops WHERE client_id=?",[$id]); } catch(\Throwable $_e){}
  foreach($deps2 as $r) { $r->dir='in';  $fundRows[] = $r; }
  foreach($wds2 as $r)  { $r->dir='out'; $fundRows[] = $r; }
  foreach($bops2 as $r) { $r->dir=in_array($r->type,['deposit','bonus','credit'])?'in':'out'; $fundRows[] = $r; }
  usort($fundRows, fn($a,$b) => strcmp($b->created_at, $a->created_at));
  ?>
  <?php if(!$fundRows): ?>
  <div class="empty"><i class="fa-solid fa-arrows-left-right"></i><p>No transactions yet</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr>
    <th>Date/Time</th>
    <th>Type</th>
    <th>Direction</th>
    <th>Channel</th>
    <th>Amount</th>
    <th>Status</th>
    <th>Note</th>
  </tr></thead><tbody>
  <?php foreach($fundRows as $fr): ?>
  <tr>
    <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($fr->created_at)) ?></td>
    <td style="font-size:12px;font-weight:600;text-transform:capitalize"><?= e(str_replace('_',' ',$fr->type)) ?></td>
    <td>
      <?php if($fr->dir==='in'): ?>
      <span style="color:#10b981;font-size:11px;font-weight:700"><i class="fa-solid fa-arrow-down"></i> IN</span>
      <?php else: ?>
      <span style="color:#ef4444;font-size:11px;font-weight:700"><i class="fa-solid fa-arrow-up"></i> OUT</span>
      <?php endif; ?>
    </td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($fr->channel??'—') ?></td>
    <td style="font-weight:700;color:<?= $fr->dir==='in'?'#10b981':'#ef4444' ?>"><?= $fr->dir==='in'?'+':'-' ?><?= money($fr->amount) ?></td>
    <td><?= badge($fr->status) ?></td>
    <td style="font-size:12px;color:var(--fg2);max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($fr->note??'') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<!-- ── IB/AGENT INFO TAB ─────────────────────────────────────────── -->
<div id="tab-ib-info" class="card tab-panel" style="display:none">
  <div class="card-header"><h2><i class="fa-solid fa-handshake"></i>IB / Agent Information</h2></div>
  <?php
  $ibRecord = $client->ib_id ? dbRow("SELECT * FROM crm_ibs WHERE id=?",[$client->ib_id]) : null;
  $commFromClient = $client->ib_id ? (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND ib_id=?",[$id,$client->ib_id]) : 0;
  $allLevComm = [];
  // Walk the IB chain up to 5 levels and find all IBs earning from this client
  try {
    $chain = dbRows("SELECT ic.ib_id, ib.name, ib.email, ib.referral_code, COALESCE(SUM(ic.amount),0) AS total_comm, COUNT(ic.id) AS num_trades
      FROM crm_ib_commissions ic JOIN crm_ibs ib ON ib.id=ic.ib_id WHERE ic.client_id=? GROUP BY ic.ib_id ORDER BY total_comm DESC",[$id]);
    $allLevComm = $chain;
  } catch(\Throwable $_e) {}
  ?>
  <div style="padding:16px">
  <div style="display:flex;justify-content:flex-end;margin-bottom:14px">
    <button onclick="document.getElementById('reassign-ib-modal').classList.add('open')" class="btn btn-sm btn-outline" style="border-color:#a78bfa;color:#a78bfa">
      <i class="fa-solid fa-arrows-rotate"></i> Re-assign IB
    </button>
  </div>
  <?php if(!$ibRecord): ?>
  <div style="text-align:center;padding:30px;color:var(--fg2)">
    <i class="fa-solid fa-user-check" style="font-size:36px;margin-bottom:10px;color:var(--acc)"></i>
    <div style="font-size:15px;font-weight:600">Direct Client — No IB Assigned</div>
    <div style="font-size:13px;margin-top:8px">This client registered without a referral code and is not linked to any IB partner.</div>
  </div>
  <?php else: ?>
  <div class="grid-2" style="gap:16px;margin-bottom:18px">
    <div style="background:var(--inp);border-radius:10px;padding:16px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:10px">Referring IB / Agent</div>
      <div style="font-weight:700;font-size:15px;margin-bottom:4px"><a href="ib_view.php?id=<?= $ibRecord->id ?>" style="color:var(--acc)"><?= e($ibRecord->name) ?></a></div>
      <div style="font-size:12px;color:var(--fg2);margin-bottom:4px"><i class="fa-solid fa-envelope" style="width:14px"></i> <?= e($ibRecord->email) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-bottom:4px"><i class="fa-solid fa-tag" style="width:14px"></i> Code: <code><?= e($ibRecord->referral_code) ?></code></div>
      <div style="font-size:12px;color:var(--fg2)"><i class="fa-solid fa-circle" style="width:14px;color:<?= $ibRecord->status==='active'?'#10b981':'#ef4444' ?>"></i> <?= ucfirst($ibRecord->status) ?></div>
      <div style="margin-top:12px">
        <a href="ib_view.php?id=<?= $ibRecord->id ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-external-link-alt"></i> View IB Profile</a>
      </div>
    </div>
    <div style="background:var(--inp);border-radius:10px;padding:16px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:10px">Commission Earned From This Client</div>
      <div style="font-size:28px;font-weight:800;color:var(--acc);margin-bottom:8px"><?= money($commFromClient) ?></div>
      <div style="font-size:12px;color:var(--fg2)">Total commission across all levels generated by this client's trading activity.</div>
      <div style="margin-top:12px">
        <a href="ib_trade_commissions.php?client_id=<?= $id ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-calculator"></i> View Commission Detail</a>
      </div>
    </div>
  </div>
  <?php if($allLevComm): ?>
  <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:10px">Commission Chain — All IBs Earning From This Client</div>
  <div class="table-wrap"><table class="data-table"><thead><tr>
    <th>IB / Agent</th><th>Email</th><th>Code</th><th>Trades Processed</th><th>Total Commission</th>
  </tr></thead><tbody>
  <?php foreach($allLevComm as $cc): ?>
  <tr>
    <td><a href="ib_view.php?id=<?= $cc->ib_id ?>"><?= e($cc->name) ?></a><?= $cc->ib_id===$client->ib_id?' <span style="background:rgba(59,130,246,.12);color:#3b82f6;font-size:10px;padding:1px 6px;border-radius:8px;font-weight:700">Direct</span>':'' ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($cc->email) ?></td>
    <td><code style="font-size:11px"><?= e($cc->referral_code) ?></code></td>
    <td style="text-align:center"><?= number_format($cc->num_trades) ?></td>
    <td style="font-weight:700;color:var(--green)"><?= money($cc->total_comm) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <?php endif; ?>
  </div>
</div>

<!-- ── COMMUNICATIONS TAB ─────────────────────────────────────── -->
<div id="tab-comms" class="card tab-panel" style="display:none">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-comments"></i>Communications History</h2>
    <a href="client_comms.php?client_id=<?= $id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-external-link"></i> Full Log</a>
  </div>
  <?php
  $recentComms = [];
  try {
      $recentComms = dbRows(
          "SELECT cc.*, a.name AS admin_name FROM crm_client_comms cc
           LEFT JOIN crm_admins a ON a.id=cc.admin_id
           WHERE cc.client_id=? ORDER BY cc.created_at DESC LIMIT 10",
          [$id]
      );
  } catch(\Throwable $e){}
  $commChannelCfg = ['email'=>['fa-envelope','#6c8cff'],'sms'=>['fa-comment-sms','#10b981'],'phone'=>['fa-phone','#f59e0b'],'whatsapp'=>['fa-brands fa-whatsapp','#25d366'],'meeting'=>['fa-users','#8b5cf6'],'note'=>['fa-sticky-note','#94a3b8'],'ticket'=>['fa-headset','#06b6d4'],'system'=>['fa-robot','#64748b']];
  if(!$recentComms): ?>
  <div class="empty"><i class="fa-solid fa-comments"></i><p>No communications logged yet.
    <a href="client_comms.php?client_id=<?= $id ?>">Log one now →</a></p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column">
  <?php foreach($recentComms as $rc):
    [$ico,$col] = $commChannelCfg[$rc->channel] ?? ['fa-circle','#94a3b8'];
  ?>
  <div style="display:flex;gap:12px;padding:11px 16px;border-bottom:1px solid var(--bor)">
    <div style="width:34px;height:34px;border-radius:50%;background:<?= $col ?>18;border:2px solid <?= $col ?>30;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px">
      <i class="<?= $ico ?>" style="font-size:12px;color:<?= $col ?>"></i>
    </div>
    <div style="flex:1">
      <div style="font-size:12.5px;font-weight:600"><?= e($rc->subject ?: '(no subject)') ?></div>
      <?php if($rc->body): ?><div style="font-size:11.5px;color:var(--fg2)"><?= e(substr(strip_tags($rc->body),0,100)) ?></div><?php endif; ?>
      <div style="font-size:11px;color:var(--fg2);margin-top:3px">
        <?= ucfirst($rc->channel) ?> · <?= $rc->direction==='outbound'?'↑ Out':'↓ In' ?>
        <?php if($rc->admin_name): ?> · <?= e($rc->admin_name) ?><?php endif; ?>
        · <?= date('d M Y H:i', strtotime($rc->created_at)) ?>
      </div>
    </div>
    <?= badge($rc->status) ?>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div><!-- /right col -->
<?php endif; ?>

</div><!-- /grid -->

<!-- ----------------------------------------------------------
     MODALS
---------------------------------------------------------- -->

<!-- Balance Operation Modal -->
<div class="modal-overlay" id="bal-modal">
<div class="modal cv-modal" style="max-width:500px">
  <div class="modal-header cv-modal-hdr cv-hdr-blue">
    <div class="cv-modal-title">
      <span class="cv-modal-icon"><i class="fa-solid fa-coins"></i></span>
      <div>
        <div style="font-size:16px;font-weight:700">Balance Operation</div>
        <div style="font-size:11px;font-weight:400;opacity:.65;margin-top:1px"><?= count($clientAccounts) ?> linked account<?= count($clientAccounts)!=1?'s':'' ?></div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
  </div>
  <form method="post" style="padding:0 2px">
    <?= csrf_field() ?><input type="hidden" name="action" value="balance_op">

    <!-- Account selector -->
    <div style="padding:18px 22px 0">
    <?php if(count($clientAccounts)>1): ?>
    <div class="form-group">
      <label class="form-label">MT5 Account</label>
      <select name="mt5_login" class="form-control">
        <?php foreach($clientAccounts as $_a): $_d=$mt5All[(int)$_a->mt5_login]??[]; ?>
        <option value="<?= $_a->mt5_login ?>"<?= $_a->is_primary?' selected':'' ?>>
          #<?= $_a->mt5_login ?> — <?= money((float)($_d['balance']??0)) ?><?= $_a->label?' ('.e($_a->label).')':'' ?><?= $_a->is_primary?' ⭐':'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php else: ?>
    <input type="hidden" name="mt5_login" value="<?= $client->mt5_login??0 ?>">
    <?php endif; ?>

    <!-- Op type cards -->
    <div class="cv-op-grid">
      <?php $ops=[['deposit','arrow-down','#22c55e','Deposit'],['withdraw','arrow-up','#ef4444','Withdraw'],['credit','chart-line','#6c8cff','Add Credit'],['credit_remove','circle-minus','#f97316','Remove Credit'],['bonus','gift','#a78bfa','Bonus'],['correction','wrench','#94a3b8','Correction']]; ?>
      <?php foreach($ops as $i=>[$val,$ico,$clr,$lbl]): ?>
      <label class="cv-op-card<?= $i===0?' selected':'' ?>">
        <input type="radio" name="op_type" value="<?= $val ?>" <?= $i===0?'checked':'' ?> style="display:none" onchange="document.querySelectorAll('.cv-op-card').forEach(c=>c.classList.remove('selected'));this.closest('.cv-op-card').classList.add('selected')">
        <i class="fa-solid fa-<?= $ico ?>" style="color:<?= $clr ?>;font-size:18px;margin-bottom:4px"></i>
        <span><?= $lbl ?></span>
      </label>
      <?php endforeach; ?>
    </div>

    <div class="form-group" style="margin-top:16px">
      <label class="form-label">Amount <span style="color:var(--fg2);font-weight:400">(USD)</span></label>
      <div style="position:relative">
        <span style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--fg2);font-size:15px;font-weight:600">$</span>
        <input type="number" name="amount" id="bal-amount" class="form-control" min="0.01" step="0.01" required style="padding-left:28px;font-size:15px;font-weight:600">
      </div>
      <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
        <?php foreach([100,250,500,1000,2500,5000] as $qa): ?>
        <button type="button" class="cv-quick-amt" onclick="document.getElementById('bal-amount').value=<?= $qa ?>"><?= $qa>=1000?($qa/1000).'k':$qa ?></button>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="form-group" style="margin-bottom:6px">
      <label class="form-label">Comment <span style="color:var(--fg2);font-weight:400">(optional)</span></label>
      <input type="text" name="comment" class="form-control" placeholder="Admin note for this transaction&#8230;">
    </div>
    </div>

    <div class="modal-footer" style="margin-top:20px">
      <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
      <button type="submit" class="btn btn-primary" style="min-width:120px"><i class="fa-solid fa-bolt"></i> Execute</button>
    </div>
  </form>
</div></div>

<!-- MT5 Password Reset Modal -->
<div class="modal-overlay" id="mt5pw-modal">
<div class="modal cv-modal" style="max-width:430px">
  <div class="modal-header cv-modal-hdr cv-hdr-amber">
    <div class="cv-modal-title">
      <span class="cv-modal-icon"><i class="fa-solid fa-key"></i></span>
      <div>
        <div style="font-size:16px;font-weight:700">Reset MT5 Password</div>
        <div style="font-size:11px;font-weight:400;opacity:.65;margin-top:1px"><?= count($clientAccounts) ?> linked account<?= count($clientAccounts)!=1?'s':'' ?></div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
  </div>
  <div style="padding:18px 22px 0">
  <?php if(count($clientAccounts)>1): ?>
  <div class="form-group">
    <label class="form-label">MT5 Account</label>
    <select id="pw-mt5-login" class="form-control">
      <?php foreach($clientAccounts as $_a): ?>
      <option value="<?= $_a->mt5_login ?>"<?= $_a->is_primary?' selected':'' ?>>
        #<?= $_a->mt5_login ?><?= $_a->label?' ('.e($_a->label).')':'' ?><?= $_a->is_primary?' ⭐':'' ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php else: ?>
  <input type="hidden" id="pw-mt5-login" value="<?= $client->mt5_login??0 ?>">
  <?php endif; ?>
  <div class="cv-toggle-row">
    <button type="button" class="cv-toggle-btn active" id="pwtype-main"    onclick="setPwType('main')"><i class="fa-solid fa-key"></i> Main (Trading)</button>
    <button type="button" class="cv-toggle-btn"        id="pwtype-investor" onclick="setPwType('investor')"><i class="fa-solid fa-eye"></i> Investor (Read-only)</button>
  </div>
  <input type="hidden" id="pw-type" value="main">
  <div class="form-group" style="margin-top:16px">
    <label class="form-label">New Password
      <small style="color:var(--fg2);font-weight:400;margin-left:4px">min 8 chars &middot; uppercase &middot; digit</small>
    </label>
    <div style="position:relative">
      <input type="password" id="pw-new" class="form-control" placeholder="Enter new password&#8230;" autocomplete="new-password" oninput="checkPwStrength(this.value)" style="padding-right:44px">
      <button type="button" onclick="togglePwVis('pw-new',this)" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--fg2);cursor:pointer;font-size:15px"><i class="fa-solid fa-eye"></i></button>
    </div>
    <div style="display:flex;gap:4px;margin-top:8px" id="pw-strength-bars">
      <div class="cv-str-bar" id="sb1"></div>
      <div class="cv-str-bar" id="sb2"></div>
      <div class="cv-str-bar" id="sb3"></div>
      <div class="cv-str-bar" id="sb4"></div>
    </div>
    <div id="pw-strength-label" style="font-size:11px;color:var(--fg2);margin-top:4px"></div>
  </div>
  <div id="pw-msg" class="cv-ajax-msg" style="display:none"></div>
  </div>
  <div class="modal-footer">
    <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button onclick="doResetPassword()" class="btn btn-warning" style="min-width:130px"><i class="fa-solid fa-key"></i> Reset Password</button>
  </div>
</div></div>

<!-- Leverage Change Modal -->
<div class="modal-overlay" id="leverage-modal">
<div class="modal cv-modal" style="max-width:390px">
  <div class="modal-header cv-modal-hdr cv-hdr-green">
    <div class="cv-modal-title">
      <span class="cv-modal-icon"><i class="fa-solid fa-sliders"></i></span>
      <div>
        <div style="font-size:16px;font-weight:700">Change Leverage</div>
        <div style="font-size:11px;font-weight:400;opacity:.65;margin-top:1px"><?= count($clientAccounts) ?> linked account<?= count($clientAccounts)!=1?'s':'' ?></div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
  </div>
  <div style="padding:18px 22px 0">
  <?php if(count($clientAccounts)>1): ?>
  <div class="form-group">
    <label class="form-label">MT5 Account</label>
    <select id="lev-mt5-login" class="form-control">
      <?php foreach($clientAccounts as $_a): $_d=$mt5All[(int)$_a->mt5_login]??[]; ?>
      <option value="<?= $_a->mt5_login ?>"<?= $_a->is_primary?' selected':'' ?> data-lev="<?= (int)($_d['leverage']??0) ?>">
        #<?= $_a->mt5_login ?> — 1:<?= (int)($_d['leverage']??0) ?><?= $_a->is_primary?' ⭐':'' ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php else: ?>
  <input type="hidden" id="lev-mt5-login" value="<?= $client->mt5_login??0 ?>">
  <?php endif; ?>
  <div class="cv-compare-row">
    <div class="cv-compare-box">
      <div class="cv-compare-label">Current</div>
      <div class="cv-compare-val">1:<?= $mt5['leverage']??'&mdash;' ?></div>
    </div>
    <i class="fa-solid fa-arrow-right" style="color:var(--fg2);font-size:18px"></i>
    <div class="cv-compare-box cv-compare-new">
      <div class="cv-compare-label">New</div>
      <div class="cv-compare-val" id="lev-preview">1:<?= (int)($mt5['leverage']??100) ?></div>
    </div>
  </div>
  <div class="form-group" style="margin-top:16px">
    <label class="form-label">Select New Leverage</label>
    <div class="cv-lev-grid">
      <?php foreach([100,200,500,1000,2000] as $lv): ?>
      <button type="button" class="cv-lev-btn <?= ($mt5['leverage']??0)==$lv?'active':'' ?>" data-val="<?= $lv ?>" onclick="selectLev(this)"><?= $lv>=1000?($lv==2000?'2k':'1k'):$lv ?></button>
      <?php endforeach; ?>
    </div>
    <input type="hidden" id="lev-val" value="<?= (int)($mt5['leverage']??100) ?>">
  </div>
  <div id="lev-msg" class="cv-ajax-msg" style="display:none"></div>
  </div>
  <div class="modal-footer">
    <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button onclick="doChangeLeverage()" class="btn btn-primary" style="min-width:120px"><i class="fa-solid fa-sliders"></i> Apply</button>
  </div>
</div></div>

<!-- Group Change Modal -->
<div class="modal-overlay" id="group-modal">
<div class="modal cv-modal" style="max-width:390px">
  <div class="modal-header cv-modal-hdr cv-hdr-purple">
    <div class="cv-modal-title">
      <span class="cv-modal-icon"><i class="fa-solid fa-layer-group"></i></span>
      <div>
        <div style="font-size:16px;font-weight:700">Change MT5 Group</div>
        <div style="font-size:11px;font-weight:400;opacity:.65;margin-top:1px">Move account to a different trading group</div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
  </div>
  <div style="padding:18px 22px 0">
  <?php if(count($clientAccounts)>1): ?>
  <div class="form-group">
    <label class="form-label">MT5 Account</label>
    <select id="grp-mt5-login" class="form-control">
      <?php foreach($clientAccounts as $_a): $_d=$mt5All[(int)$_a->mt5_login]??[]; ?>
      <option value="<?= $_a->mt5_login ?>"<?= $_a->is_primary?' selected':'' ?> data-grp="<?= e($_d['group']??$_a->mt5_group??'') ?>">
        #<?= $_a->mt5_login ?> — <?= e($_d['group']??$_a->mt5_group??'—') ?><?= $_a->is_primary?' ⭐':'' ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
  <?php else: ?>
  <input type="hidden" id="grp-mt5-login" value="<?= $client->mt5_login??0 ?>">
  <?php endif; ?>
  <div class="cv-info-chip" style="margin-bottom:16px">
    <i class="fa-solid fa-circle-info"></i> Current group: <strong><?= e($mt5['group']??$client->mt5_group??'&mdash;') ?></strong>
  </div>
  <div class="form-group">
    <label class="form-label">New Group</label>
    <select id="group-val" class="form-control">
      <?php foreach($mt5Groups as $g): ?>
      <option value="<?= e($g) ?>" <?= ($mt5['group']??$client->mt5_group??'')===$g?'selected':'' ?>><?= e($g) ?></option>
      <?php endforeach; ?>
      <?php if(!$mt5Groups): ?><option value="">No groups loaded &mdash; check MT5 API</option><?php endif; ?>
    </select>
  </div>
  <div id="grp-msg" class="cv-ajax-msg" style="display:none"></div>
  </div>
  <div class="modal-footer">
    <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button onclick="doChangeGroup()" class="btn btn-primary" style="min-width:130px"><i class="fa-solid fa-layer-group"></i> Move Client</button>
  </div>
</div></div>

<!-- MT5 Live Data Modal -->
<div class="modal-overlay" id="cv-mt5-modal">
  <div class="modal" style="max-width:660px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-satellite-dish"></i> Live MT5 Data — <span id="cv-mt5-modal-login"></span></h3>
      <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
    </div>
    <div class="modal-body" id="cv-mt5-modal-body">
      <div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin"></i></div>
    </div>
  </div>
</div>

<!-- Flag Modal -->
<div class="modal-overlay" id="flag-modal">
<div class="modal cv-modal" style="max-width:420px">
  <div class="modal-header cv-modal-hdr cv-hdr-red">
    <div class="cv-modal-title">
      <span class="cv-modal-icon"><i class="fa-solid fa-flag"></i></span>
      <div>
        <div style="font-size:16px;font-weight:700">Flag Client</div>
        <div style="font-size:11px;font-weight:400;opacity:.65;margin-top:1px">Mark for compliance review or monitoring</div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">&#x2715;</button>
  </div>
  <div style="padding:18px 22px 0">
  <div class="cv-warn-banner"><i class="fa-solid fa-triangle-exclamation"></i> This client will be visually marked and listed in the Risk Dashboard.</div>
  <div class="form-group" style="margin-top:14px">
    <label class="form-label">Reason / Notes</label>
    <textarea id="flag-reason" class="form-control" rows="3" placeholder="e.g. Suspected fraud, AML review, unusual activity&#8230;" style="resize:vertical"></textarea>
  </div>
  </div>
  <div class="modal-footer">
    <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button onclick="doFlag()" class="btn btn-danger" style="min-width:130px"><i class="fa-solid fa-flag"></i> Flag Client</button>
  </div>
</div></div>

<style>
/* -- Tab buttons -- */
.tab-btn{padding:7px 14px;border-radius:8px;border:1px solid transparent;background:transparent;color:var(--fg2);cursor:pointer;font-size:12.5px;font-weight:600;transition:.15s;white-space:nowrap}
.tab-btn.active{background:var(--acc);color:#fff;border-color:var(--acc);box-shadow:0 2px 8px rgba(37,99,235,.28)}
.tab-btn:hover:not(.active){background:var(--inp);color:var(--fg);border-color:var(--bor)}

/* -- Modal shared -- */
.cv-modal{padding:0;overflow:hidden}
.cv-modal-hdr{border-radius:var(--rr) var(--rr) 0 0;padding:20px 22px;margin-bottom:0;border-bottom:1px solid rgba(255,255,255,.07)}
.cv-modal-title{display:flex;align-items:center;gap:14px}
.cv-modal-icon{width:42px;height:42px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0}
.cv-modal .modal-footer{margin:0;padding:16px 22px;border-top:1px solid rgba(255,255,255,.07)}

/* -- Header colour themes -- */
.cv-hdr-blue  {background:linear-gradient(135deg,rgba(108,140,255,.14),rgba(108,140,255,.05))}
.cv-hdr-blue  .cv-modal-icon{background:rgba(108,140,255,.18);color:#6c8cff;box-shadow:0 0 14px rgba(108,140,255,.25)}
.cv-hdr-amber {background:linear-gradient(135deg,rgba(245,158,11,.12),rgba(245,158,11,.04))}
.cv-hdr-amber .cv-modal-icon{background:rgba(245,158,11,.18);color:#f59e0b;box-shadow:0 0 14px rgba(245,158,11,.25)}
.cv-hdr-green {background:linear-gradient(135deg,rgba(34,197,94,.12),rgba(34,197,94,.04))}
.cv-hdr-green .cv-modal-icon{background:rgba(34,197,94,.18);color:#22c55e;box-shadow:0 0 14px rgba(34,197,94,.25)}
.cv-hdr-purple{background:linear-gradient(135deg,rgba(167,139,250,.12),rgba(167,139,250,.04))}
.cv-hdr-purple .cv-modal-icon{background:rgba(167,139,250,.18);color:#a78bfa;box-shadow:0 0 14px rgba(167,139,250,.25)}
.cv-hdr-red   {background:linear-gradient(135deg,rgba(239,68,68,.12),rgba(239,68,68,.04))}
.cv-hdr-red   .cv-modal-icon{background:rgba(239,68,68,.18);color:#ef4444;box-shadow:0 0 14px rgba(239,68,68,.25)}

/* -- Balance Op cards -- */
.cv-op-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.cv-op-card{display:flex;flex-direction:column;align-items:center;gap:4px;padding:12px 8px;border-radius:10px;border:1px solid var(--bor);cursor:pointer;font-size:12px;font-weight:500;color:var(--fg2);transition:all .15s;background:rgba(255,255,255,.02);text-align:center}
.cv-op-card:hover{border-color:var(--acc);color:var(--fg);background:rgba(108,140,255,.06)}
.cv-op-card.selected{border-color:var(--acc);background:rgba(108,140,255,.1);color:var(--fg)}
.cv-quick-amt{padding:4px 10px;border-radius:6px;border:1px solid var(--bor);background:rgba(255,255,255,.03);color:var(--fg2);font-size:12px;cursor:pointer;transition:.12s}
.cv-quick-amt:hover{border-color:var(--acc);color:var(--acc);background:rgba(108,140,255,.06)}

/* -- Password toggle & strength -- */
.cv-toggle-row{display:flex;border:1px solid var(--bor);border-radius:10px;overflow:hidden}
.cv-toggle-btn{flex:1;padding:9px;font-size:13px;font-weight:500;background:transparent;border:none;color:var(--fg2);cursor:pointer;transition:.15s;display:flex;align-items:center;justify-content:center;gap:7px}
.cv-toggle-btn.active{background:var(--acc);color:#fff}
.cv-toggle-btn:hover:not(.active){background:rgba(255,255,255,.04);color:var(--fg)}
.cv-str-bar{flex:1;height:4px;border-radius:4px;background:rgba(255,255,255,.07);transition:background .25s}

/* -- Leverage grid -- */
.cv-compare-row{display:flex;align-items:center;justify-content:center;gap:16px;padding:6px 0}
.cv-compare-box{text-align:center;padding:12px 22px;border-radius:10px;border:1px solid var(--bor);background:rgba(255,255,255,.03);min-width:84px}
.cv-compare-new{border-color:rgba(34,197,94,.3);background:rgba(34,197,94,.06)}
.cv-compare-label{font-size:10px;text-transform:uppercase;letter-spacing:.8px;color:var(--fg2);margin-bottom:4px}
.cv-compare-val{font-size:20px;font-weight:800;color:var(--fg)}
.cv-lev-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:7px;margin-top:4px}
.cv-lev-btn{padding:10px 4px;border-radius:8px;border:1px solid var(--bor);background:rgba(255,255,255,.02);color:var(--fg2);font-size:13px;font-weight:600;cursor:pointer;transition:.15s}
.cv-lev-btn:hover{border-color:var(--acc);color:var(--acc);background:rgba(108,140,255,.06)}
.cv-lev-btn.active{border-color:#22c55e;background:rgba(34,197,94,.1);color:#22c55e}

/* -- Info / warn chips -- */
.cv-info-chip{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border-radius:8px;background:rgba(108,140,255,.07);border:1px solid rgba(108,140,255,.2);font-size:13px;color:var(--fg2)}
.cv-warn-banner{display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:8px;background:rgba(239,68,68,.07);border:1px solid rgba(239,68,68,.2);font-size:13px;color:#fca5a5}

/* -- AJAX feedback -- */
.cv-ajax-msg{padding:10px 14px;border-radius:8px;font-size:13px;margin-top:12px;background:rgba(255,255,255,.04);border:1px solid var(--bor)}
.cv-ajax-msg.ok {background:rgba(34,197,94,.07);border-color:rgba(34,197,94,.25);color:#22c55e}
.cv-ajax-msg.err{background:rgba(239,68,68,.07) ;border-color:rgba(239,68,68,.25);color:#ef4444}
</style>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const clientId = <?= $id ?>;
const csrf = '<?= csrf_token() ?>';

// -- Tab switcher --------------------------------------------------------------
function showTab(id){
  document.querySelectorAll('.tab-panel').forEach(p=>p.style.display='none');
  document.querySelectorAll('.tab-btn').forEach(b=>b.classList.remove('active'));
  document.getElementById(id).style.display='';
  document.getElementById('btn-'+id).classList.add('active');
}

// -- AJAX helper ---------------------------------------------------------------
async function mt5Op(body, msgEl) {
  body.append('_csrf', csrf);
  body.append('client_id', clientId);
  const r = await fetch('ajax_mt5_ops', {method:'POST', body});
  const j = await r.json();
  if (msgEl) {
    msgEl.style.display = 'block';
    msgEl.className = 'cv-ajax-msg ' + (j.ok ? 'ok' : 'err');
    msgEl.textContent = j.msg || (j.ok ? 'Done!' : 'Error occurred.');
    if (j.ok) setTimeout(() => location.reload(), 1400);
  }
  return j;
}

// -- Balance modal � op card select -------------------------------------------
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.cv-op-card input[type=radio]').forEach(radio => {
    radio.addEventListener('change', () => {
      document.querySelectorAll('.cv-op-card').forEach(c => c.classList.remove('selected'));
      radio.closest('.cv-op-card').classList.add('selected');
    });
  });
});

// -- Password modal: type toggle -----------------------------------------------
function setPwType(t) {
  document.getElementById('pw-type').value = t;
  document.getElementById('pwtype-main').classList.toggle('active', t==='main');
  document.getElementById('pwtype-investor').classList.toggle('active', t==='investor');
}

// -- Password modal: show/hide toggle -----------------------------------------
function togglePwVis(inputId, btn) {
  const inp = document.getElementById(inputId);
  const isText = inp.type === 'text';
  inp.type = isText ? 'password' : 'text';
  btn.querySelector('i').className = isText ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
}

// -- Password modal: strength meter -------------------------------------------
function checkPwStrength(val) {
  const bars   = ['sb1','sb2','sb3','sb4'].map(id => document.getElementById(id));
  const label  = document.getElementById('pw-strength-label');
  let score = 0;
  if (val.length >= 8)            score++;
  if (/[A-Z]/.test(val))          score++;
  if (/[0-9]/.test(val))          score++;
  if (/[^A-Za-z0-9]/.test(val))  score++;
  const colors = ['#ef4444','#f97316','#eab308','#22c55e'];
  const labels = ['Too short','Weak','Moderate','Strong','Very strong'];
  bars.forEach((b, i) => b.style.background = i < score ? colors[Math.max(0,score-1)] : 'rgba(255,255,255,.07)');
  label.textContent = val.length ? labels[score] : '';
  label.style.color = score > 0 ? colors[Math.max(0,score-1)] : 'var(--fg2)';
}

// -- Leverage modal: grid select -----------------------------------------------
function selectLev(btn) {
  document.querySelectorAll('.cv-lev-btn').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  const val = btn.dataset.val;
  document.getElementById('lev-val').value = val;
  document.getElementById('lev-preview').textContent = '1:' + val;
}

// -- MT5 actions ---------------------------------------------------------------
function doResetPassword(){
  const pass = document.getElementById('pw-new').value;
  const type = document.getElementById('pw-type').value;
  const mt5El = document.getElementById('pw-mt5-login');
  const mt5Login = mt5El.tagName==='SELECT' ? mt5El.value : mt5El.value;
  if (!pass || pass.length < 8) {
    const m = document.getElementById('pw-msg');
    m.style.display='block'; m.className='cv-ajax-msg err';
    m.textContent='Password must be at least 8 characters.'; return;
  }
  const fd = new FormData();
  fd.append('action', 'reset_mt5_password_direct');
  fd.append('mt5_login', mt5Login);
  fd.append('pw_type', type === 'investor' ? 'investor' : 'master');
  fd.append('password', pass);
  mt5Op(fd, document.getElementById('pw-msg'));
}

function doChangeLeverage(){
  const mt5El = document.getElementById('lev-mt5-login');
  const mt5Login = mt5El.tagName==='SELECT' ? mt5El.value : mt5El.value;
  const fd = new FormData();
  fd.append('action','change_leverage');
  fd.append('mt5_login', mt5Login);
  fd.append('leverage', document.getElementById('lev-val').value);
  mt5Op(fd, document.getElementById('lev-msg'));
}

function doChangeGroup(){
  const mt5El = document.getElementById('grp-mt5-login');
  const mt5Login = mt5El.tagName==='SELECT' ? mt5El.value : mt5El.value;
  const fd = new FormData();
  fd.append('action','change_group');
  fd.append('mt5_login', mt5Login);
  fd.append('group', document.getElementById('group-val').value);
  mt5Op(fd, document.getElementById('grp-msg'));
}

function doFlag(){
  const fd = new FormData();
  fd.append('action','flag_client');
  fd.append('reason', document.getElementById('flag-reason').value);
  mt5Op(fd, null).then(j => { if(j.ok) location.reload(); });
}

function sendPasswordReset(cid) {
  if (!confirm('Send password reset email to this client?')) return;
  const fd = new FormData();
  fd.append('_csrf', csrf);
  fd.append('client_id', cid);
  fetch('ajax_send_password_reset', {method:'POST', body:fd})
    .then(() => location.reload())
    .catch(() => alert('Failed to send reset email.'));
}
function doUnflag(){
  if (!confirm('Remove flag from this client?')) return;
  const fd = new FormData();
  fd.append('action','unflag_client');
  mt5Op(fd, null).then(j => { if(j.ok) location.reload(); });
}

async function addTag(){
  const tag   = document.getElementById('new-tag-val').value.trim();
  const color = document.getElementById('new-tag-color').value;
  if (!tag) return;
  const fd = new FormData();
  fd.append('action','add_tag'); fd.append('tag',tag); fd.append('color',color);
  const j = await mt5Op(fd, null);
  if (j.ok) location.reload();
}

async function removeTag(tagId){
  const fd = new FormData();
  fd.append('action','remove_tag'); fd.append('tag_id', tagId);
  const j = await mt5Op(fd, null);
  if (j.ok) location.reload();
}

// Toggle password field visibility
function togglePwField(inputId, btn) {
  const inp = document.getElementById(inputId);
  if (inp.type === 'password') { inp.type = 'text'; btn.innerHTML = '<i class="fa-solid fa-eye-slash"></i>'; }
  else { inp.type = 'password'; btn.innerHTML = '<i class="fa-solid fa-eye"></i>'; }
}

// ─ MT5 Live Data modal ─────────────────────────────────────
function renderMt5Detail(data) {
  if (data.error) return '<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> '+data.error+'</div>';
  const a  = data.account || data;
  const ps = data.openPositions || [];
  const dc = data.recentDealsCount ?? '—';
  const fmt = v => '$'+parseFloat(v||0).toFixed(2);
  const ml  = parseFloat(a.margin||a.Margin||0) > 0
    ? Math.round(parseFloat(a.equity||a.Equity||0)/parseFloat(a.margin||a.Margin||0)*100)+'%' : '—';
  const regDate = a.registration ? new Date(a.registration).toLocaleDateString() : null;
  let html = `
    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;font-size:13px;margin-bottom:14px">
      <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Login</div>
        <strong style="font-size:15px">#${a.login||a.Login||'—'}</strong></div>
      <div style="background:rgba(34,197,94,.1);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Balance</div>
        <strong style="color:#22c55e;font-size:15px">${fmt(a.balance||a.Balance)}</strong></div>
      <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Equity</div>
        <strong style="font-size:15px">${fmt(a.equity||a.Equity)}</strong></div>
      <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin</div>
        <strong>${fmt(a.margin||a.Margin)}</strong></div>
      <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Free Margin</div>
        <strong>${fmt(a.marginFree||a.MarginFree)}</strong></div>
      <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin Level</div>
        <strong>${ml}</strong></div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:6px;font-size:12px;margin-bottom:14px">
      <div><span style="color:var(--fg2)">Group:</span> <strong>${a.group||a.Group||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Leverage:</span> <strong>1:${a.leverage||a.Leverage||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Currency:</span> <strong>${a.currency||a.Currency||'USD'}</strong></div>
      <div><span style="color:var(--fg2)">Credit:</span> <strong>${fmt(a.credit||a.Credit)}</strong></div>
      <div><span style="color:var(--fg2)">Country:</span> <strong>${a.country||a.Country||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Recent Deals (7d):</span> <strong>${dc}</strong></div>
      ${regDate?`<div><span style="color:var(--fg2)">Registered:</span> <strong>${regDate}</strong></div>`:''}
    </div>`;
  if (ps.length) {
    html += `<div style="font-size:11px;font-weight:600;margin-bottom:6px;color:var(--fg2)">OPEN POSITIONS (${ps.length})</div>
      <div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:11px">
      <thead><tr style="background:rgba(0,0,0,.15)">
        <th style="padding:5px 7px;text-align:left">Ticket</th>
        <th style="padding:5px 7px;text-align:left">Symbol</th>
        <th style="padding:5px 7px;text-align:right">Volume</th>
        <th style="padding:5px 7px;text-align:right">P&amp;L</th>
        <th style="padding:5px 7px;text-align:right">Swap</th>
      </tr></thead><tbody>`;
    ps.forEach(p => {
      const pnl = parseFloat(p.profit||p.Profit||0);
      html += `<tr style="border-bottom:1px solid rgba(255,255,255,.04)">
        <td style="padding:4px 7px;color:var(--fg2)">${p.ticket||p.Ticket}</td>
        <td style="padding:4px 7px;font-weight:600">${p.symbol||p.Symbol||'—'}</td>
        <td style="padding:4px 7px;text-align:right">${parseFloat(p.volume||p.Volume||0).toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:${pnl>=0?'#22c55e':'#ef4444'};font-weight:600">${pnl>=0?'+':''}${pnl.toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:var(--fg2)">${parseFloat(p.swap||p.Swap||0).toFixed(2)}</td>
      </tr>`;
    });
    html += '</tbody></table></div>';
  } else {
    html += `<div style="color:var(--fg2);font-size:12px"><i class="fa-solid fa-inbox"></i> No open positions.</div>`;
  }
  return html;
}
function cvViewMt5Live(login) {
  document.getElementById('cv-mt5-modal-login').textContent = '#' + login;
  document.getElementById('cv-mt5-modal-body').innerHTML = '<div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin"></i> Fetching live data from MT5 Manager…</div>';
  document.getElementById('cv-mt5-modal').classList.add('open');
  fetch('/ajax_mt5_account?login='+login)
    .then(r=>r.json())
    .then(data=>{ document.getElementById('cv-mt5-modal-body').innerHTML = renderMt5Detail(data); })
    .catch(()=>{ document.getElementById('cv-mt5-modal-body').innerHTML = '<div class="alert alert-danger">Failed to reach MT5 Manager.</div>'; });
}
function cvRestoreHistory(clientId, mt5Login) {
  const el = document.getElementById('cv-restore-' + mt5Login);
  el.style.display = 'block';
  el.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Restoring transaction history from MT5…';
  const fd = new FormData();
  fd.append('client_id', clientId);
  fd.append('mt5_login', mt5Login);
  fd.append('date_from', '2020-01-01');
  fd.append('date_to', new Date().toISOString().split('T')[0]);
  fd.append('_csrf', '<?= csrf_token() ?>');
  fetch('ajax_restore_mt5_history', {method:'POST', body:fd})
    .then(r=>r.json())
    .then(d=>{
      if(!d.success) {
        el.innerHTML = '<span style="color:var(--red)">✗ '+d.error+'</span>';
        return;
      }
      let total = d.imported_deposits + d.imported_withdrawals;
      if (total === 0 && d.skipped === 0) {
        el.innerHTML = '<span style="color:var(--fg2)">No balance transactions found in MT5.</span>';
      } else if (total === 0) {
        el.innerHTML = '<span style="color:var(--acc)">✓ All '+d.skipped+' transactions already in CRM.</span>';
      } else {
        el.innerHTML = '<span style="color:#22c55e">✓ Imported '+d.imported_deposits+' deposits, '+d.imported_withdrawals+' withdrawals. '+d.skipped+' skipped.</span>';
      }
    })
    .catch(e=>{
      el.innerHTML = '<span style="color:var(--red)">✗ Network error: '+e.message+'</span>';
    });
}
</script>

<?php
// ── Re-assign IB Modal ────────────────────────────────────────────────────
$_ribIbListJson = json_encode(array_map(fn($i)=>['id'=>$i->id,'name'=>$i->name,'email'=>$i->email], $ibs), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT);
$_ribCurrentId  = (int)($client->ib_id ?? 0);
$_ribCurrentName= $_ribCurrentId ? e($client->ib_name ?? "IB #$_ribCurrentId") : 'None (Direct Client)';
?>
<div class="modal-overlay" id="reassign-ib-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal" style="max-width:480px">
    <div class="modal-header">
      <h2><i class="fa-solid fa-arrows-rotate" style="color:#a78bfa"></i> Re-assign IB</h2>
      <button class="modal-close" onclick="document.getElementById('reassign-ib-modal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div style="padding:20px">
      <div style="background:var(--bg2);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;margin-bottom:18px;font-size:13px">
        <div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Current IB</div>
        <div style="font-weight:600"><?= $_ribCurrentName ?></div>
      </div>
      <form method="post" id="reassign-ib-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reassign_ib">
        <input type="hidden" name="new_ib_id" id="rib-new-ib-id" value="<?= $_ribCurrentId ?>">
        <div class="form-group">
          <label class="form-label">New IB / Referrer</label>
          <div style="position:relative">
            <input type="text" id="rib-search" class="form-control" autocomplete="off"
              placeholder="Search by name or email… (leave blank to remove IB)"
              value="<?= $_ribCurrentId ? $_ribCurrentName : '' ?>">
            <div id="rib-dropdown" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:999;background:var(--bg);border:1px solid var(--bor);border-radius:8px;max-height:220px;overflow-y:auto;margin-top:2px;box-shadow:0 8px 24px rgba(0,0,0,.25)"></div>
          </div>
          <div style="font-size:11px;color:var(--muted);margin-top:5px"><i class="fa-solid fa-info-circle"></i> Clear the field and save to remove the IB (make client direct).</div>
        </div>
        <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:6px">
          <button type="button" class="btn btn-outline" onclick="document.getElementById('reassign-ib-modal').classList.remove('open')">Cancel</button>
          <button type="submit" class="btn btn-primary" onclick="return confirm('Re-assign this client\'s IB?')">
            <i class="fa-solid fa-arrows-rotate"></i> Confirm Re-assign
          </button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
(function(){
  const ibList = <?= $_ribIbListJson ?>;
  const inp    = document.getElementById('rib-search');
  const hid    = document.getElementById('rib-new-ib-id');
  const drop   = document.getElementById('rib-dropdown');
  if (!inp) return;

  function renderDrop(items) {
    if (!items.length) { drop.style.display='none'; return; }
    drop.innerHTML = items.slice(0,10).map(i=>
      `<div data-id="${i.id}" data-label="${i.name} (${i.email})"
            style="padding:9px 14px;cursor:pointer;font-size:13px;border-bottom:1px solid var(--bor)"
            onmouseover="this.style.background='var(--bg2)'" onmouseout="this.style.background=''">
        <div style="font-weight:600">${i.name}</div>
        <div style="font-size:11px;color:var(--fg2)">${i.email}</div>
      </div>`
    ).join('');
    drop.style.display='block';
    drop.querySelectorAll('[data-id]').forEach(el=>{
      el.addEventListener('mousedown', e=>{
        e.preventDefault();
        hid.value = el.dataset.id;
        inp.value = el.dataset.label;
        drop.style.display='none';
      });
    });
  }

  inp.addEventListener('input', ()=>{
    const q = inp.value.toLowerCase().trim();
    if (!q) { hid.value=0; drop.style.display='none'; return; }
    renderDrop(ibList.filter(i=>i.name.toLowerCase().includes(q)||i.email.toLowerCase().includes(q)));
  });
  inp.addEventListener('blur', ()=>setTimeout(()=>drop.style.display='none', 150));
  inp.addEventListener('focus', ()=>{
    if (inp.value.trim()) inp.dispatchEvent(new Event('input'));
  });
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
