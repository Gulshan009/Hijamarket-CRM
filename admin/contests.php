<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Trading Contests';
$pageSection = 'contests';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_contest') {
        $name     = trim($_POST['name'] ?? '');
        $desc     = trim($_POST['description'] ?? '');
        $type     = in_array($_POST['type']??'',['profit_percent','profit_absolute','lots_traded','win_rate'])?$_POST['type']:'profit_percent';
        $acctType = in_array($_POST['account_type']??'',['demo','live','both'])?$_POST['account_type']:'live';
        $start    = trim($_POST['start_date'] ?? '');
        $end      = trim($_POST['end_date'] ?? '');
        $regEnds  = trim($_POST['registration_ends'] ?? '') ?: null;
        $prize    = max(0,(float)($_POST['prize_pool'] ?? 0));
        $maxP     = max(0,(int)($_POST['max_participants'] ?? 0));
        $minDep   = max(0,(float)($_POST['min_deposit'] ?? 0));
        $entryFee = max(0,(float)($_POST['entry_fee'] ?? 0));
        // Parse prizes JSON from textarea
        $prizesRaw = trim($_POST['prizes_json'] ?? '');
        $prizes = $prizesRaw ? json_decode($prizesRaw, true) : null;

        if ($name && $start && $end) {
            $id = dbExec("INSERT INTO crm_contests (name,description,type,account_type,start_date,end_date,registration_ends,prize_pool,prizes_json,max_participants,min_deposit,entry_fee,status,created_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'draft',?)",
                [$name,$desc,$type,$acctType,$start,$end,$regEnds,$prize,$prizes?json_encode($prizes):null,$maxP,$minDep,$entryFee,$admin->id]);
            audit($admin->id,$admin->name,'CONTEST_CREATED','contest',$id,$name);
            $_SESSION['flash'] = ['msg'=>"Contest '$name' created.",'type'=>'success'];
        } else {
            $_SESSION['flash'] = ['msg'=>'Name, start date and end date are required.','type'=>'danger'];
        }
        header('Location: contests'); exit;

    } elseif ($act === 'update_status') {
        $cid    = (int)($_POST['contest_id'] ?? 0);
        $status = in_array($_POST['status']??'',['draft','open','active','ended','cancelled'])?$_POST['status']:'draft';
        dbAffect("UPDATE crm_contests SET status=? WHERE id=?", [$status, $cid]);
        $_SESSION['flash'] = ['msg'=>'Contest status updated.','type'=>'success'];
        header('Location: contests'); exit;

    } elseif ($act === 'sync_rankings') {
        // Sync participant rankings from MT5 API
        $cid     = (int)($_POST['contest_id'] ?? 0);
        $contest = dbRow("SELECT * FROM crm_contests WHERE id=?", [$cid]);
        $parts   = dbRows("SELECT * FROM crm_contest_participants WHERE contest_id=?", [$cid]);
        $synced  = 0;
        foreach ($parts as $p) {
            $mt5 = apiGet("/api/user/account?login={$p->mt5_login}");
            if ($mt5['success'] ?? false) {
                $balance = (float)($mt5['balance'] ?? $p->initial_balance);
                $profit  = $p->initial_balance > 0 ? ($balance - $p->initial_balance) / $p->initial_balance * 100 : 0;
                dbAffect("UPDATE crm_contest_participants SET current_balance=?,profit_pct=?,last_synced_at=NOW() WHERE id=?",
                    [$balance, round($profit,4), $p->id]);
                $synced++;
            }
        }
        // Recompute rankings
        dbAffect("SET @rank=0");
        $col = $contest->type === 'lots_traded' ? 'lots_traded' : 'profit_pct';
        $rankParts = dbRows("SELECT id FROM crm_contest_participants WHERE contest_id=? ORDER BY $col DESC", [$cid]);
        foreach ($rankParts as $i => $rp) {
            dbAffect("UPDATE crm_contest_participants SET rank=? WHERE id=?", [$i+1, $rp->id]);
        }
        $_SESSION['flash'] = ['msg'=>"Synced $synced participants and updated rankings.",'type'=>'success'];
        header('Location: contests?id='.$cid); exit;
    }
}

$viewId   = (int)($_GET['id'] ?? 0);
$contests = dbRows("SELECT c.*, COUNT(p.id) AS participant_count FROM crm_contests c
    LEFT JOIN crm_contest_participants p ON p.contest_id=c.id GROUP BY c.id ORDER BY c.created_at DESC");

$statusColors = ['draft'=>'badge-secondary','open'=>'badge-info','active'=>'badge-green','ended'=>'badge-secondary','cancelled'=>'badge-red'];

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-trophy"></i> Trading Contests</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Contests</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-new-contest')">
    <i class="fa-solid fa-plus"></i> New Contest
  </button>
</div>

<?php if (!$contests): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-trophy"></i><h3>No contests yet</h3>
<p>Create your first trading contest to engage clients.</p></div></div>
<?php endif; ?>

<div class="grid-2" style="align-items:start">
<?php foreach ($contests as $c):
  $now = time();
  $startTs = strtotime($c->start_date);
  $endTs   = strtotime($c->end_date);
  $isActive = $now >= $startTs && $now <= $endTs;
  $isEnded  = $now > $endTs;
?>
<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px">
    <div>
      <div style="font-size:16px;font-weight:800;margin-bottom:3px"><?= e($c->name) ?></div>
      <div style="font-size:12px;color:var(--fg2)"><?= ucwords(str_replace('_',' ',$c->type)) ?> · <?= ucfirst($c->account_type) ?> accounts</div>
    </div>
    <span class="badge <?= $statusColors[$c->status] ?? 'badge-secondary' ?>"><?= ucfirst($c->status) ?></span>
  </div>

  <?php if ($c->description): ?>
  <div style="font-size:13px;color:var(--fg2);margin-bottom:12px"><?= e($c->description) ?></div>
  <?php endif; ?>

  <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px">
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--ora)"><?= money((float)$c->prize_pool, 0) ?></div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase">Prize Pool</div>
    </div>
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--acc)"><?= number_format((int)$c->participant_count) ?></div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase">Participants</div>
    </div>
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--pur)"><?= (int)$c->max_participants > 0 ? number_format((int)$c->max_participants) : '∞' ?></div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase">Max</div>
    </div>
  </div>

  <div style="font-size:12px;color:var(--fg2);margin-bottom:12px">
    <i class="fa-solid fa-calendar"></i>
    <?= date('d M Y', $startTs) ?> — <?= date('d M Y', $endTs) ?>
    <?php if ($c->min_deposit > 0): ?> · Min deposit: <?= money((float)$c->min_deposit, 0) ?><?php endif; ?>
  </div>

  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <a href="contests?id=<?= $c->id ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-list"></i> Leaderboard</a>
    <?php if ($c->status === 'active' || $c->status === 'open'): ?>
    <form method="POST" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="sync_rankings">
      <input type="hidden" name="contest_id" value="<?= $c->id ?>">
      <button class="btn btn-sky btn-sm"><i class="fa-solid fa-arrows-rotate"></i> Sync Rankings</button>
    </form>
    <?php endif; ?>
    <form method="POST" style="display:inline;margin-left:auto">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_status">
      <input type="hidden" name="contest_id" value="<?= $c->id ?>">
      <select name="status" class="form-control" style="width:120px;padding:5px 8px;font-size:12px" onchange="this.form.submit()">
        <?php foreach(['draft','open','active','ended','cancelled'] as $s): ?>
        <option value="<?= $s ?>" <?= $c->status===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
</div>
<?php endforeach; ?>
</div>

<?php
// View specific contest leaderboard
if ($viewId) {
    $contest   = dbRow("SELECT * FROM crm_contests WHERE id=?", [$viewId]);
    $_cntdc = isDemoMode() ? ' AND c.is_demo=1' : '';
    $leaders   = dbRows("SELECT p.*, c.first_name, c.last_name FROM crm_contest_participants p
        JOIN crm_clients c ON c.id=p.client_id WHERE p.contest_id=?$_cntdc ORDER BY p.rank ASC LIMIT 100", [$viewId]);
    if ($contest && $leaders):
?>
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-medal"></i> <?= e($contest->name) ?> — Leaderboard</h2>
    <span class="badge <?= $statusColors[$contest->status]??'badge-secondary' ?>"><?= ucfirst($contest->status) ?></span>
  </div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Rank</th><th>Trader</th><th>MT5 Login</th><th>Start Balance</th><th>Current</th><th>Profit %</th><th>Prize</th></tr></thead>
      <tbody>
        <?php foreach ($leaders as $l): ?>
        <tr style="<?= $l->rank<=3?'font-weight:700':'' ?>">
          <td>
            <?php if ($l->rank==1): ?><span style="font-size:18px">🥇</span>
            <?php elseif($l->rank==2): ?><span style="font-size:18px">🥈</span>
            <?php elseif($l->rank==3): ?><span style="font-size:18px">🥉</span>
            <?php else: ?><span style="color:var(--fg2)">#<?= $l->rank ?></span><?php endif; ?>
          </td>
          <td><?= e($l->first_name.' '.$l->last_name) ?></td>
          <td class="mono"><?= $l->mt5_login ?></td>
          <td><?= money((float)$l->initial_balance) ?></td>
          <td><?= money((float)$l->current_balance) ?></td>
          <td class="<?= $l->profit_pct>=0?'text-green':'text-red' ?>">
            <?= ($l->profit_pct>=0?'+':'').round($l->profit_pct,2) ?>%
          </td>
          <td><?= $l->prize_won > 0 ? '<span class="text-orange">'.money((float)$l->prize_won).'</span>' : '—' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; }?>

<!-- New Contest Modal -->
<div class="modal-overlay" id="modal-new-contest">
  <div class="modal modal-xl">
    <div class="modal-header"><h3><i class="fa-solid fa-trophy"></i> New Trading Contest</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_contest">
      <div class="form-row">
        <div class="form-group" style="grid-column:1/-1">
          <label>Contest Name *</label>
          <input type="text" name="name" class="form-control" placeholder="e.g. Summer Trading Championship 2025" required>
        </div>
      </div>
      <div class="form-group">
        <label>Description</label>
        <textarea name="description" class="form-control" rows="3" placeholder="Contest rules and description shown to clients…"></textarea>
      </div>
      <div class="form-row cols4">
        <div class="form-group">
          <label>Contest Type</label>
          <select name="type" class="form-control">
            <option value="profit_percent">Highest % Return</option>
            <option value="profit_absolute">Highest Profit ($)</option>
            <option value="lots_traded">Most Lots Traded</option>
            <option value="win_rate">Best Win Rate</option>
          </select>
        </div>
        <div class="form-group">
          <label>Account Type</label>
          <select name="account_type" class="form-control">
            <option value="live">Live Only</option>
            <option value="demo">Demo Only</option>
            <option value="both">Both</option>
          </select>
        </div>
        <div class="form-group">
          <label>Prize Pool ($)</label>
          <input type="number" name="prize_pool" class="form-control" placeholder="1000" min="0" step="0.01">
        </div>
        <div class="form-group">
          <label>Max Participants</label>
          <input type="number" name="max_participants" class="form-control" placeholder="0 = unlimited" min="0">
        </div>
      </div>
      <div class="form-row cols4">
        <div class="form-group">
          <label>Start Date *</label>
          <input type="datetime-local" name="start_date" class="form-control" required>
        </div>
        <div class="form-group">
          <label>End Date *</label>
          <input type="datetime-local" name="end_date" class="form-control" required>
        </div>
        <div class="form-group">
          <label>Registration Closes</label>
          <input type="datetime-local" name="registration_ends" class="form-control">
        </div>
        <div class="form-group">
          <label>Min Deposit ($)</label>
          <input type="number" name="min_deposit" class="form-control" placeholder="0" min="0" step="0.01">
        </div>
      </div>
      <div class="form-group">
        <label>Prizes JSON (optional)</label>
        <textarea name="prizes_json" class="form-control" rows="4" placeholder='[{"rank":1,"prize":500},{"rank":2,"prize":300},{"rank":3,"prize":200}]'></textarea>
        <div class="form-hint">JSON array of rank/prize objects for automatic award.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-contest')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Create Contest</button>
      </div>
    </form>
  </div>
</div>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
