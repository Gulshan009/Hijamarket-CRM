<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST actions ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    // ── Create / update campaign ──────────────────────────────────────────────
    if ($act === 'save_campaign') {
        $cname  = trim($_POST['cname'] ?? '');
        $ctype  = $_POST['ctype']  ?? 'deposit_match';
        $cstatus= $_POST['cstatus'] ?? 'draft';
        $audlbl = trim($_POST['audience_label'] ?? '');
        $maxb   = trim($_POST['max_bonus'] ?? '');
        $expiry = trim($_POST['expiry_date'] ?? '') ?: null;
        $budget = strlen($_POST['budget'] ?? '') ? (float)$_POST['budget'] : null;
        $terms  = trim($_POST['terms'] ?? '');
        $auto   = isset($_POST['auto_credit_mt5']) ? 1 : 0;
        $cid_edit = (int)($_POST['campaign_id'] ?? 0);

        $allowedTypes   = ['deposit_match','cashback','no_deposit','tournament','refer_a_friend','loyalty'];
        $allowedStatus  = ['draft','live','paused','ended'];
        if (!$cname) { $msg='Campaign name is required.'; $msgType='danger'; }
        elseif (!in_array($ctype, $allowedTypes))  { $msg='Invalid type.'; $msgType='danger'; }
        elseif (!in_array($cstatus, $allowedStatus)) { $msg='Invalid status.'; $msgType='danger'; }
        else {
            if ($cid_edit) {
                dbExec("UPDATE bonus_campaigns SET name=?,type=?,status=?,audience_label=?,max_bonus=?,expiry_date=?,budget=?,terms=?,auto_credit_mt5=?,updated_at=NOW() WHERE id=?",
                    [$cname,$ctype,$cstatus,$audlbl,$maxb,$expiry,$budget,$terms,$auto,$cid_edit]);
                audit($admin->id,$admin->name,'bonus_campaign_updated','bonus_campaign',$cid_edit,$cname);
                $msg='Campaign updated.'; $msgType='success';
            } else {
                $newCid = dbExec("INSERT INTO bonus_campaigns (name,type,status,audience_label,max_bonus,expiry_date,budget,terms,auto_credit_mt5,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)",
                    [$cname,$ctype,$cstatus,$audlbl,$maxb,$expiry,$budget,$terms,$auto,$admin->id]);
                audit($admin->id,$admin->name,'bonus_campaign_created','bonus_campaign',$newCid,$cname);
                $msg='Campaign created.'; $msgType='success';
            }
        }
    }

    // ── Toggle campaign status ────────────────────────────────────────────────
    elseif ($act === 'toggle_campaign') {
        $cid  = (int)$_POST['campaign_id'];
        $from = $_POST['from_status'] ?? '';
        $to   = $from === 'live' ? 'paused' : 'live';
        $allowed = ['draft','live','paused'];
        if (in_array($from, $allowed)) {
            dbExec("UPDATE bonus_campaigns SET status=? WHERE id=?", [$to, $cid]);
            audit($admin->id,$admin->name,'bonus_campaign_toggled','bonus_campaign',$cid,"$from → $to");
            $msg = 'Campaign '.($to==='live'?'activated':'paused').'.'; $msgType='success';
        }
    }

    // ── Grant individual bonus (legacy + campaign-linked) ─────────────────────
    elseif ($act === 'grant') {
        $cid    = (int)$_POST['client_id'];
        $amt    = (float)$_POST['amount'];
        $type   = $_POST['bonus_type'] ?? 'credit';
        $desc   = trim($_POST['description'] ?? '');
        $campId = (int)($_POST['campaign_id_link'] ?? 0) ?: null;
        $client = dbRow("SELECT * FROM crm_clients WHERE id=?", [$cid]);
        if (!$client) { $msg='Client not found.'; $msgType='danger'; }
        elseif ($amt <= 0) { $msg='Amount must be positive.'; $msgType='danger'; }
        else {
            $dealId = 0;
            if ($client->mt5_login && in_array($type, ['credit','cash'])) {
                $op  = $type === 'credit' ? 'credit' : 'deposit';
                $res = apiPost('/api/balance/'.$op, ['login'=>(int)$client->mt5_login,'amount'=>$amt,'comment'=>'Bonus: '.substr($desc,0,50)]);
                $dealId = $res['dealId'] ?? 0;
            }
            $bonusId = dbExec(
                "INSERT INTO crm_bonuses (campaign_id,client_id,mt5_login,amount,bonus_type,description,admin_id) VALUES (?,?,?,?,?,?,?)",
                [$campId, $cid, $client->mt5_login, $amt, $type, $desc, $admin->id]
            );
            notify('client',$cid,'Bonus Granted',"You received a $".number_format($amt,2)." ".ucfirst($type)." bonus!".($desc?" — $desc":''));
            audit($admin->id,$admin->name,'bonus_granted','client',$cid,"$amt $type to client #$cid".($dealId?" deal:$dealId":''));
            $msg="Bonus of $".number_format($amt,2)." granted."; $msgType='success';
        }
    }

    // ── Cancel individual bonus ───────────────────────────────────────────────
    elseif ($act === 'cancel') {
        $bid   = (int)$_POST['bonus_id'];
        $bonus = dbRow("SELECT * FROM crm_bonuses WHERE id=? AND status='active'", [$bid]);
        $apiOk = false;
        if ($bonus && $bonus->mt5_login) {
            if ($bonus->bonus_type === 'credit') {
                $res   = apiPost('/api/balance/credit/remove', ['login'=>(int)$bonus->mt5_login,'amount'=>(float)$bonus->amount,'comment'=>'Bonus #'.$bid.' cancelled']);
                $apiOk = !empty($res['success']);
            } elseif (in_array($bonus->bonus_type, ['cash','deposit_match','no_deposit','loyalty'])) {
                $res   = apiPost('/api/balance/withdraw', ['login'=>(int)$bonus->mt5_login,'amount'=>(float)$bonus->amount,'comment'=>'Bonus #'.$bid.' cancelled']);
                $apiOk = !empty($res['success']);
            } else { $apiOk = true; }
            if (!$apiOk) { $msg='Failed to reverse MT5 balance: '.e($res['error']??'Unknown'); $msgType='danger'; }
            else {
                dbExec("UPDATE crm_bonuses SET status='cancelled' WHERE id=?", [$bid]);
                audit($admin->id,$admin->name,'bonus_cancelled','bonus',$bid,"Reversed {$bonus->bonus_type} of \${$bonus->amount}");
                $msg='Bonus cancelled and MT5 balance reversed.'; $msgType='warning';
            }
        } elseif ($bonus) {
            dbExec("UPDATE crm_bonuses SET status='cancelled' WHERE id=?", [$bid]);
            audit($admin->id,$admin->name,'bonus_cancelled','bonus',$bid,'No MT5 reversal needed');
            $msg='Bonus cancelled.'; $msgType='warning';
        }
    }
}

// ── Data ──────────────────────────────────────────────────────────────────────
// Campaigns
$campaigns = dbRows("SELECT c.*,
    (SELECT COUNT(*) FROM crm_bonuses b WHERE b.campaign_id=c.id) AS issued,
    (SELECT COUNT(*) FROM crm_bonuses b WHERE b.campaign_id=c.id AND b.status='active') AS active_grants,
    (SELECT COALESCE(SUM(b.amount),0) FROM crm_bonuses b WHERE b.campaign_id=c.id) AS cost
    FROM bonus_campaigns c ORDER BY FIELD(c.status,'live','paused','draft','ended'), c.created_at DESC");

// Aggregate stats
$liveCampaigns  = array_filter($campaigns, fn($c) => $c->status === 'live');
$pausedCount    = count(array_filter($campaigns, fn($c) => $c->status === 'paused'));
$totalOutstanding = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_bonuses WHERE status='active'");
$totalGranted   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_bonuses");
$totalActive    = (int)dbVal("SELECT COUNT(*) FROM crm_bonuses WHERE status='active'");
$campaignCost   = (float)array_sum(array_column($campaigns, 'cost'));

// Tournament (featured)
$tournament = null;
foreach ($campaigns as $c) {
    if ($c->type === 'tournament' && $c->status === 'live') { $tournament = $c; break; }
}

// Individual bonus history filters
$search  = trim($_GET['q'] ?? '');
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$_bdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$bWhere  = 'WHERE 1=1'; $bParams = [];
if (isDemoMode()) { $bWhere .= ' AND c.is_demo=1'; }
if ($search) { $bWhere .= ' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)'; $s="%$search%"; $bParams=[$s,$s,$s]; }
$sort  = $_GET['sort'] ?? 'date';
$dir   = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$sorts = ['client'=>'c.first_name','amount'=>'b.amount','type'=>'b.bonus_type','status'=>'b.status','date'=>'b.created_at'];
$bSort = $sorts[$sort] ?? 'b.created_at';
$bTotal  = (int)dbVal("SELECT COUNT(*) FROM crm_bonuses b LEFT JOIN crm_clients c ON c.id=b.client_id $bWhere", $bParams);
$bonuses = dbRows("SELECT b.*,c.first_name,c.last_name,c.email,a.name AS admin_name,camp.name AS camp_name
    FROM crm_bonuses b
    LEFT JOIN crm_clients c ON c.id=b.client_id
    LEFT JOIN crm_admins a ON a.id=b.admin_id
    LEFT JOIN bonus_campaigns camp ON camp.id=b.campaign_id
    $bWhere ORDER BY $bSort $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage), $bParams);
$bPages = max(1, ceil($bTotal/$perPage));

// Clients for grant dropdown
$_bdc2 = isDemoMode() ? ' AND is_demo=1' : '';
$clients = dbRows("SELECT id,first_name,last_name,email,mt5_login FROM crm_clients WHERE status='active'$_bdc2 ORDER BY first_name LIMIT 300");

$pageTitle='Bonuses & Campaigns'; $pageSection='bonuses';

// ── Helpers ───────────────────────────────────────────────────────────────────
function campaignTypeBadge(string $t): string {
    $map = [
        'deposit_match'  => ['Deposit Match',   'badge-info'],
        'cashback'       => ['Cashback',         'badge-green'],
        'no_deposit'     => ['No-Deposit',       'badge-orange'],
        'tournament'     => ['Tournament',       'badge-purple'],
        'refer_a_friend' => ['Refer-a-Friend',   'badge-sky'],
        'loyalty'        => ['Loyalty',          'badge-secondary'],
    ];
    [$lbl,$cls] = $map[$t] ?? [ucfirst(str_replace('_',' ',$t)),'badge-secondary'];
    return "<span class=\"badge $cls badge-nd\">$lbl</span>";
}
function campaignStatusBadge(string $s): string {
    $map = ['live'=>'badge-green','paused'=>'badge-orange','draft'=>'badge-secondary','ended'=>'badge-red'];
    return '<span class="badge '.($map[$s]??'badge-secondary').'">'.ucfirst($s).'</span>';
}

ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-gift"></i>Bonuses &amp; Campaigns</h1>
    <div class="breadcrumb">Growth · Bonus engine &amp; promotions</div>
  </div>
  <div class="page-hdr-right">
    <span class="badge badge-green" style="font-size:11px"><?= count($liveCampaigns) ?> live</span>
    <?php if($pausedCount): ?><span class="badge badge-orange" style="font-size:11px"><?= $pausedCount ?> paused</span><?php endif; ?>
    <button class="btn btn-primary" onclick="openCampaignModal()"><i class="fa-solid fa-plus"></i> New Campaign</button>
    <button class="btn btn-outline" onclick="document.getElementById('grantModal').classList.add('open')"><i class="fa-solid fa-hand-holding-dollar"></i> Quick Grant</button>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<!-- Hero Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(5,1fr)">
  <div class="stat-card">
    <div class="val"><?= count($liveCampaigns) ?></div>
    <div class="lbl">Active Campaigns</div>
    <i class="fa-solid fa-rocket stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($totalOutstanding) ?></div>
    <div class="lbl">Bonuses Outstanding</div>
    <i class="fa-solid fa-coins stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($campaignCost) ?></div>
    <div class="lbl">Total Cost Issued</div>
    <div class="sub" style="font-size:11px;color:var(--fg2)">all time</div>
    <i class="fa-solid fa-chart-area stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= $totalActive ?></div>
    <div class="lbl">Active Grants</div>
    <i class="fa-solid fa-check-circle stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($totalGranted) ?></div>
    <div class="lbl">Total Granted</div>
    <div class="sub" style="font-size:11px;color:var(--fg2)">all time</div>
    <i class="fa-solid fa-gift stat-icon"></i>
  </div>
</div>

<?php if($tournament): ?>
<!-- Featured Tournament -->
<div class="card" style="margin-bottom:16px;padding:20px;display:flex;align-items:center;gap:24px;background:linear-gradient(135deg,var(--glass) 0%,var(--glass2) 100%);border-color:rgba(167,139,250,.25)">
  <div style="width:56px;height:56px;border-radius:50%;background:var(--pur-g);display:flex;align-items:center;justify-content:center;flex-shrink:0;border:1px solid rgba(167,139,250,.25)">
    <i class="fa-solid fa-trophy" style="color:var(--pur);font-size:22px"></i>
  </div>
  <div style="flex:1;min-width:0">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
      <?= campaignStatusBadge($tournament->status) ?>
      <span style="font-size:10.5px;color:var(--fg2);text-transform:uppercase;letter-spacing:.6px">Tournament</span>
      <?php if($tournament->expiry_date): ?>
      <span style="font-size:11px;color:var(--fg2)">· ends <?= date('d M Y', strtotime($tournament->expiry_date)) ?></span>
      <?php endif; ?>
    </div>
    <div style="font-size:18px;font-weight:700;color:var(--fg);letter-spacing:-.3px"><?= e($tournament->name) ?></div>
    <?php if($tournament->audience_label): ?><div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= e($tournament->audience_label) ?></div><?php endif; ?>
  </div>
  <div style="display:flex;gap:24px;flex-shrink:0">
    <div style="text-align:center">
      <div style="font-size:10.5px;color:var(--fg2);text-transform:uppercase">Issued</div>
      <div style="font-size:18px;font-weight:700;color:var(--pur);margin-top:2px"><?= number_format($tournament->issued) ?></div>
    </div>
    <div style="text-align:center">
      <div style="font-size:10.5px;color:var(--fg2);text-transform:uppercase">Prize Pool</div>
      <div style="font-size:18px;font-weight:700;color:var(--pur);margin-top:2px"><?= $tournament->max_bonus ? e($tournament->max_bonus) : '—' ?></div>
    </div>
    <?php if($tournament->budget): ?>
    <div style="text-align:center">
      <div style="font-size:10.5px;color:var(--fg2);text-transform:uppercase">Budget</div>
      <div style="font-size:18px;font-weight:700;color:var(--pur);margin-top:2px"><?= money($tournament->budget) ?></div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<!-- Campaigns Table -->
<div class="card" style="padding:0;margin-bottom:20px">
  <div style="padding:12px 18px;border-bottom:1px solid var(--glass-bor);display:flex;align-items:center;gap:10px">
    <span style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.7px;color:var(--fg2);flex:1">All Campaigns · <?= count($campaigns) ?></span>
    <button class="btn btn-sm btn-outline" onclick="openCampaignModal()"><i class="fa-solid fa-plus"></i> New Campaign</button>
  </div>
  <?php if(!$campaigns): ?>
  <div class="empty" style="padding:40px"><i class="fa-solid fa-rocket"></i><p>No campaigns yet. Create your first bonus campaign!</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>Campaign</th>
      <th>Type</th>
      <th>Audience</th>
      <th style="text-align:right">Issued</th>
      <th style="text-align:right">Active</th>
      <th style="min-width:120px">Redeem Rate</th>
      <th>Max Bonus</th>
      <th>Expiry</th>
      <th style="text-align:right">Cost</th>
      <th>Status</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($campaigns as $c):
        $rate = $c->issued > 0 ? round($c->active_grants / $c->issued * 100) : 0;
    ?>
    <tr>
      <td>
        <div style="font-weight:600;color:var(--fg)"><?= e($c->name) ?></div>
        <?php if($c->terms): ?><div style="font-size:11px;color:var(--fg2);margin-top:2px"><?= e(mb_substr($c->terms,0,60)).($c->terms>60?'…':'') ?></div><?php endif; ?>
      </td>
      <td><?= campaignTypeBadge($c->type) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($c->audience_label ?: '—') ?></td>
      <td style="text-align:right;font-weight:600"><?= number_format($c->issued) ?></td>
      <td style="text-align:right"><span style="color:var(--green);font-weight:600"><?= number_format($c->active_grants) ?></span></td>
      <td>
        <div style="display:flex;align-items:center;gap:8px">
          <div style="flex:1;height:5px;background:rgba(255,255,255,.06);border-radius:3px;overflow:hidden">
            <div style="height:100%;width:<?= $rate ?>%;background:var(--acc);border-radius:3px"></div>
          </div>
          <span style="font-size:11px;color:var(--fg2);width:30px;text-align:right"><?= $rate ?>%</span>
        </div>
      </td>
      <td style="font-size:12.5px"><?= e($c->max_bonus ?: '—') ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= $c->expiry_date ? date('d M Y', strtotime($c->expiry_date)) : 'Ongoing' ?></td>
      <td style="text-align:right;font-weight:600"><?= $c->cost > 0 ? money($c->cost) : '—' ?></td>
      <td><?= campaignStatusBadge($c->status) ?></td>
      <td>
        <div style="display:flex;gap:4px">
          <?php if(in_array($c->status,['live','paused','draft'])): ?>
          <form method="POST" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_campaign">
            <input type="hidden" name="campaign_id" value="<?= $c->id ?>">
            <input type="hidden" name="from_status" value="<?= $c->status ?>">
            <button class="btn btn-xs <?= $c->status==='live'?'btn-warning':'btn-success' ?>" title="<?= $c->status==='live'?'Pause':'Activate' ?>">
              <i class="fa-solid <?= $c->status==='live'?'fa-pause':'fa-play' ?>"></i>
            </button>
          </form>
          <?php endif; ?>
          <button class="btn btn-xs btn-outline" onclick="editCampaign(<?= htmlspecialchars(json_encode($c), ENT_QUOTES) ?>)" title="Edit"><i class="fa-solid fa-pen"></i></button>
          <button class="btn btn-xs btn-primary" onclick="openGrantModal(<?= $c->id ?>,<?= htmlspecialchars(json_encode($c->name), ENT_QUOTES) ?>)" title="Grant to client"><i class="fa-solid fa-hand-holding-dollar"></i></button>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- Individual Bonus History -->
<div class="card" style="padding:0">
  <div style="padding:12px 18px;border-bottom:1px solid var(--glass-bor);display:flex;align-items:center;gap:10px;flex-wrap:wrap">
    <span style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.7px;color:var(--fg2);flex:1">Bonus Grants · <?= number_format($bTotal) ?></span>
    <form method="GET" style="display:flex;gap:6px">
      <input name="q" value="<?= e($search) ?>" placeholder="Search client…" class="form-control" style="width:200px;height:32px;font-size:12px">
      <button class="btn btn-sm btn-primary" type="submit"><i class="fa-solid fa-search"></i></button>
      <?php if($search): ?><a href="bonuses.php" class="btn btn-sm btn-outline">Reset</a><?php endif; ?>
    </form>
  </div>
  <?php if(!$bonuses): ?>
  <div class="empty" style="padding:32px"><i class="fa-solid fa-gift"></i><p>No bonus grants <?= $search ? 'matching your search.' : 'yet.' ?></p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <?php
      function thB($l,$k,$s,$d,$g,$ex=''){
        $nd=($s===$k&&$d==='DESC')?'asc':'desc';
        $ico=$s===$k?($d==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($g,['sort'=>$k,'dir'=>$nd,'page'=>1]));
        echo '<th'.($ex?" $ex":'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$l.' <span style="opacity:.4;font-size:9px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thB('Client','client',$sort,$dir,$_GET) ?>
      <th>MT5</th>
      <?php thB('Amount','amount',$sort,$dir,$_GET) ?>
      <?php thB('Type','type',$sort,$dir,$_GET) ?>
      <th>Campaign</th>
      <th>Description</th>
      <?php thB('Status','status',$sort,$dir,$_GET) ?>
      <th>By</th>
      <?php thB('Date','date',$sort,$dir,$_GET) ?>
      <th></th>
    </tr></thead>
    <tbody>
    <?php foreach($bonuses as $b): ?>
    <tr>
      <td>
        <a href="client_view.php?id=<?= $b->client_id ?>" style="color:var(--acc);font-weight:500"><?= e($b->first_name.' '.$b->last_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($b->email) ?></div>
      </td>
      <td style="font-family:monospace;font-size:12px"><?= $b->mt5_login ?: '—' ?></td>
      <td style="font-weight:700;color:var(--green)"><?= money($b->amount) ?></td>
      <td><?= badge($b->bonus_type) ?></td>
      <td style="font-size:11.5px;color:var(--fg2)"><?= e($b->camp_name ?: '—') ?></td>
      <td style="font-size:12px;color:var(--fg2);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($b->description ?: '—') ?></td>
      <td><?= badge($b->status) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($b->admin_name ?? '—') ?></td>
      <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= ago($b->created_at) ?></td>
      <td>
        <?php if($b->status==='active'): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Cancel this bonus? MT5 balance will be reversed.')">
          <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="bonus_id" value="<?= $b->id ?>">
          <button class="btn btn-xs btn-danger">Cancel</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if($bPages > 1): ?>
  <div style="display:flex;justify-content:center;gap:5px;padding:14px">
    <?php for($p=1;$p<=$bPages;$p++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>" class="btn btn-sm <?= $page===$p?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- ── Campaign Modal ─────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="campaignModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3><i class="fa-solid fa-rocket"></i> <span id="campaignModalTitle">New Campaign</span></h3>
      <button class="modal-close" onclick="closeCampaignModal()">✕</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="campaignForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_campaign">
        <input type="hidden" name="campaign_id" id="campaignId" value="">

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
          <div class="form-group" style="grid-column:1/-1">
            <label>Campaign Name *</label>
            <input name="cname" id="c_name" class="form-control" placeholder="e.g. 100% Welcome Deposit Match" required>
          </div>
          <div class="form-group">
            <label>Type</label>
            <select name="ctype" id="c_type" class="form-control">
              <option value="deposit_match">Deposit Match</option>
              <option value="cashback">Cashback / Rebate</option>
              <option value="no_deposit">No-Deposit Bonus</option>
              <option value="tournament">Tournament</option>
              <option value="refer_a_friend">Refer-a-Friend</option>
              <option value="loyalty">Loyalty</option>
            </select>
          </div>
          <div class="form-group">
            <label>Status</label>
            <select name="cstatus" id="c_status" class="form-control">
              <option value="draft">Draft</option>
              <option value="live">Live</option>
              <option value="paused">Paused</option>
              <option value="ended">Ended</option>
            </select>
          </div>
          <div class="form-group">
            <label>Audience Label</label>
            <input name="audience_label" id="c_audience" class="form-control" placeholder="e.g. New clients · first deposit">
          </div>
          <div class="form-group">
            <label>Max Bonus</label>
            <input name="max_bonus" id="c_maxbonus" class="form-control" placeholder='e.g. "$2,000" or "30% spread"'>
          </div>
          <div class="form-group">
            <label>Expiry Date</label>
            <input type="date" name="expiry_date" id="c_expiry" class="form-control">
          </div>
          <div class="form-group">
            <label>Budget (USD)</label>
            <input type="number" step="0.01" min="0" name="budget" id="c_budget" class="form-control" placeholder="Leave blank for unlimited">
          </div>
          <div class="form-group" style="grid-column:1/-1">
            <label>Terms / Description</label>
            <textarea name="terms" id="c_terms" class="form-control" rows="3" placeholder="Enter campaign terms, wagering requirements, etc."></textarea>
          </div>
          <div class="form-group" style="grid-column:1/-1">
            <label style="display:flex;align-items:center;gap:10px;cursor:pointer">
              <input type="checkbox" name="auto_credit_mt5" id="c_auto" value="1" checked style="width:16px;height:16px;accent-color:var(--acc)">
              Auto-credit MT5 on grant
            </label>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-outline" onclick="closeCampaignModal()">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save Campaign</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── Quick Grant Modal ────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="grantModal">
  <div class="modal" style="max-width:480px">
    <div class="modal-header"><h3><i class="fa-solid fa-hand-holding-dollar"></i> Grant Bonus</h3>
      <button class="modal-close" onclick="document.getElementById('grantModal').classList.remove('open')">✕</button></div>
    <div class="modal-body">
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="grant">
        <input type="hidden" name="campaign_id_link" id="grantCampaignId" value="">

        <div id="grantCampaignBadge" style="display:none;margin-bottom:14px;padding:10px 14px;background:var(--acc-g);border:1px solid var(--bor-acc);border-radius:var(--rs);font-size:12.5px;color:var(--acc)">
          <i class="fa-solid fa-link"></i> Linked to campaign: <strong id="grantCampaignName"></strong>
        </div>

        <div class="form-group">
          <label>Client *</label>
          <select name="client_id" class="form-control" required>
            <option value="">— Select Active Client —</option>
            <?php foreach($clients as $c): ?>
            <option value="<?= $c->id ?>"><?= e($c->first_name.' '.$c->last_name) ?> (<?= e($c->email) ?>, MT5: <?= $c->mt5_login ?: '-' ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Bonus Type</label>
          <select name="bonus_type" class="form-control">
            <option value="credit">MT5 Credit</option>
            <option value="cash">Cash Deposit</option>
            <option value="deposit_match">Deposit Match (record)</option>
            <option value="no_deposit">No-Deposit (record)</option>
            <option value="loyalty">Loyalty (record)</option>
          </select>
        </div>
        <div class="form-group">
          <label>Amount (USD) *</label>
          <input type="number" step="0.01" min="1" name="amount" class="form-control" required>
        </div>
        <div class="form-group">
          <label>Description</label>
          <input name="description" class="form-control" placeholder="e.g. 50% deposit match — first deposit">
        </div>
        <div class="alert alert-info" style="font-size:12px"><i class="fa-solid fa-circle-info"></i> MT5 Credit and Cash types will credit the client's MT5 account immediately.</div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline" onclick="document.getElementById('grantModal').classList.remove('open')">Cancel</button>
          <button class="btn btn-primary" type="submit"><i class="fa-solid fa-gift"></i> Grant Bonus</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openCampaignModal() {
  document.getElementById('campaignModalTitle').textContent = 'New Campaign';
  document.getElementById('campaignId').value = '';
  document.getElementById('campaignForm').reset();
  document.getElementById('campaignModal').classList.add('open');
}
function closeCampaignModal() {
  document.getElementById('campaignModal').classList.remove('open');
}
function editCampaign(c) {
  document.getElementById('campaignModalTitle').textContent = 'Edit Campaign';
  document.getElementById('campaignId').value   = c.id;
  document.getElementById('c_name').value       = c.name || '';
  document.getElementById('c_type').value       = c.type || 'deposit_match';
  document.getElementById('c_status').value     = c.status || 'draft';
  document.getElementById('c_audience').value   = c.audience_label || '';
  document.getElementById('c_maxbonus').value   = c.max_bonus || '';
  document.getElementById('c_expiry').value     = c.expiry_date || '';
  document.getElementById('c_budget').value     = c.budget || '';
  document.getElementById('c_terms').value      = c.terms || '';
  document.getElementById('c_auto').checked     = c.auto_credit_mt5 == 1;
  document.getElementById('campaignModal').classList.add('open');
}
function openGrantModal(campId, campName) {
  var gm = document.getElementById('grantModal');
  document.getElementById('grantCampaignId').value = campId || '';
  var badge = document.getElementById('grantCampaignBadge');
  if (campId) {
    document.getElementById('grantCampaignName').textContent = campName;
    badge.style.display = 'block';
  } else {
    badge.style.display = 'none';
  }
  gm.classList.add('open');
}
// Close modals on overlay click
document.addEventListener('click', function(e) {
  ['campaignModal','grantModal'].forEach(function(id) {
    var el = document.getElementById(id);
    if (e.target === el) el.classList.remove('open');
  });
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
