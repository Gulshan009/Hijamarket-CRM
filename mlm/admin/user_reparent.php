<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Re-parent User';
$pageSection = 'user_reparent';

$msg     = null;
$msgType = 'success';

/* ── Step 1: search for user to move ── */
$userSearch     = trim($_GET['user_q'] ?? '');
$referrerSearch = trim($_GET['ref_q']  ?? '');
$foundUsers     = [];
$foundRefs      = [];

if ($userSearch !== '') {
    $like = '%'.str_replace(['%','_'],['\\%','\\_'],$userSearch).'%';
    $foundUsers = mlmRows(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.referral_code, u.current_level, u.referrer_id,
                p.first_name AS parent_first, p.last_name AS parent_last, p.email AS parent_email
         FROM mlm_users u
         LEFT JOIN mlm_users p ON p.id=u.referrer_id
         WHERE u.email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR u.referral_code LIKE ? OR u.id=?
         ORDER BY u.id DESC LIMIT 20",
        [$like,$like,$like,$like,(int)$userSearch]
    );
}

if ($referrerSearch !== '') {
    $like2 = '%'.str_replace(['%','_'],['\\%','\\_'],$referrerSearch).'%';
    $foundRefs = mlmRows(
        "SELECT id, first_name, last_name, email, referral_code, current_level FROM mlm_users
         WHERE email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR referral_code LIKE ? OR id=?
         ORDER BY id DESC LIMIT 20",
        [$like2,$like2,$like2,$like2,(int)$referrerSearch]
    );
}

/* ── Step 2: confirmation page ── */
$confirmUserId   = (int)($_GET['uid']  ?? 0);
$confirmRefId    = (int)($_GET['rid']  ?? 0);
$confirmUser     = $confirmUserId  ? mlmRow("SELECT u.id,u.first_name,u.last_name,u.email,u.referrer_id,u.current_level,p.first_name AS pf,p.last_name AS pl,p.email AS pe FROM mlm_users u LEFT JOIN mlm_users p ON p.id=u.referrer_id WHERE u.id=?",[$confirmUserId]) : null;
$confirmNewRef   = $confirmRefId   ? mlmRow("SELECT id,first_name,last_name,email,current_level FROM mlm_users WHERE id=?",[$confirmRefId])  : null;

if ($confirmUser && $confirmNewRef) {
    // Count downline
    $downlineCount = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE referrer_id=?",[$confirmUserId]);
}

/* ── Step 3: execute reparent ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $moveId  = (int)($_POST['move_user_id']  ?? 0);
    $newRefId= (int)($_POST['new_referrer_id'] ?? 0);

    if (!$moveId || !$newRefId) {
        $msg = 'Invalid user or referrer.'; $msgType='danger';
    } elseif ($moveId === $newRefId) {
        $msg = 'A user cannot be their own referrer.'; $msgType='danger';
    } else {
        // Check new referrer is not in user's own downline (prevent circular tree)
        // BFS check: walk upline of $newRefId until we find $moveId or root
        $cur = $newRefId;
        $circular = false;
        $visited  = [];
        while ($cur && !isset($visited[$cur])) {
            if ($cur === $moveId) { $circular = true; break; }
            $visited[$cur] = true;
            $cur = (int)(mlmVal("SELECT referrer_id FROM mlm_users WHERE id=?",[$cur]) ?: 0);
        }

        if ($circular) {
            $msg = 'Cannot reparent: the new referrer is in the downline of the user being moved (circular reference).'; $msgType='danger';
        } else {
            $oldRefId = (int)(mlmVal("SELECT referrer_id FROM mlm_users WHERE id=?",[$moveId]) ?: 0);
            // Update mlm_users
            mlmAffect("UPDATE mlm_users SET referrer_id=? WHERE id=?",[$newRefId,$moveId]);
            // Upsert mlm_referrals
            mlmExec("INSERT INTO mlm_referrals (referrer_id,user_id) VALUES (?,?)
                     ON DUPLICATE KEY UPDATE referrer_id=?",[$newRefId,$moveId,$newRefId]);
            // Audit log
            AuditLogger::log('user_reparent','mlm_users',$moveId,
                ['referrer_id'=>$oldRefId],
                ['referrer_id'=>$newRefId,'admin_id'=>$admin->id,'admin_name'=>$admin->name]
            );
            $movedUser = mlmRow("SELECT first_name,last_name FROM mlm_users WHERE id=?",[$moveId]);
            $newRef    = mlmRow("SELECT first_name,last_name FROM mlm_users WHERE id=?",[$newRefId]);
            $msg = e(trim($movedUser->first_name.' '.$movedUser->last_name)).' has been successfully moved under '.e(trim($newRef->first_name.' '.$newRef->last_name)).'. Their entire downline moved with them.';
            $msgType='success';
        }
    }
}

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-code-branch" style="color:var(--acc)"></i> Re-parent User</h1>
    <p>Move a user (and their entire downline) under a different referrer in the Auro Network.</p>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?=$msgType?>" style="margin-bottom:20px"><i class="fa fa-<?=$msgType==='success'?'check-circle':'triangle-exclamation'?>"></i> <?=$msg?></div>
<?php endif; ?>

<!-- Info banner -->
<div class="alert alert-warning" style="margin-bottom:20px">
  <i class="fa fa-triangle-exclamation"></i>
  <div>
    <strong>Important:</strong> When you reparent a user, their <em>entire downline tree</em> moves with them automatically — only the user's own parent pointer changes. This action is logged in the Audit Log and cannot be auto-reversed. Proceed carefully.
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:24px">

  <!-- Card 1: Find user to move -->
  <div class="card" style="padding:0;overflow:hidden">
    <div style="padding:14px 18px;border-bottom:1px solid var(--bor);background:rgba(108,140,255,.05)">
      <h3 style="font-size:15px;font-weight:700"><i class="fa fa-user-xmark" style="color:#f87171"></i> Step 1 — Find User to Move</h3>
      <p style="font-size:12px;color:var(--fg3);margin-top:4px">Search by name, email, ID, or referral code</p>
    </div>
    <div style="padding:16px">
      <form method="GET" style="display:flex;gap:8px">
        <input type="hidden" name="ref_q" value="<?=e($referrerSearch)?>">
        <input type="hidden" name="uid"   value="<?=$confirmUserId?>">
        <input type="hidden" name="rid"   value="<?=$confirmRefId?>">
        <input type="text" name="user_q" class="form-control" placeholder="Name / email / ID / code…" value="<?=e($userSearch)?>" style="flex:1">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i></button>
      </form>
    </div>
    <?php if ($userSearch !== '' || $foundUsers): ?>
    <div style="border-top:1px solid var(--bor);max-height:340px;overflow-y:auto">
    <?php if ($foundUsers): foreach ($foundUsers as $u):
      $isSelected = ($confirmUserId === (int)$u->id);
      $selectUrl  = '?'.http_build_query(['user_q'=>$userSearch,'ref_q'=>$referrerSearch,'uid'=>$u->id,'rid'=>$confirmRefId]);
    ?>
      <div style="display:flex;align-items:center;gap:10px;padding:10px 16px;border-bottom:1px solid var(--bor);<?=$isSelected?'background:rgba(108,140,255,.08);':'hover:background:var(--glass-hover)'?>">
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;font-size:13px;color:<?=$isSelected?'var(--acc)':'var(--fg)'?>"><?=e($u->first_name.' '.$u->last_name)?> <span style="font-size:11px;color:var(--fg3)">#<?=$u->id?></span></div>
          <div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?> · L<?=(int)$u->current_level?></div>
          <div style="font-size:11px;color:var(--fg3)">
            Current parent: <?=$u->parent_email?e($u->parent_first.' '.$u->parent_last):'<em style="color:var(--muted)">none (root)</em>'?>
          </div>
        </div>
        <a href="<?=$selectUrl?>" class="btn btn-sm <?=$isSelected?'btn-primary':'btn-secondary'?>">
          <?=$isSelected?'<i class="fa fa-check"></i> Selected':'Select'?>
        </a>
      </div>
    <?php endforeach; else: ?>
      <div style="padding:20px;text-align:center;color:var(--fg3);font-size:13px">No users found for "<?=e($userSearch)?>"</div>
    <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Card 2: Find new referrer -->
  <div class="card" style="padding:0;overflow:hidden">
    <div style="padding:14px 18px;border-bottom:1px solid var(--bor);background:rgba(52,211,153,.05)">
      <h3 style="font-size:15px;font-weight:700"><i class="fa fa-user-plus" style="color:#34d399"></i> Step 2 — Find New Referrer</h3>
      <p style="font-size:12px;color:var(--fg3);margin-top:4px">Who should become this user's new parent?</p>
    </div>
    <div style="padding:16px">
      <form method="GET" style="display:flex;gap:8px">
        <input type="hidden" name="user_q" value="<?=e($userSearch)?>">
        <input type="hidden" name="uid"    value="<?=$confirmUserId?>">
        <input type="hidden" name="rid"    value="<?=$confirmRefId?>">
        <input type="text" name="ref_q" class="form-control" placeholder="Name / email / ID / code…" value="<?=e($referrerSearch)?>" style="flex:1">
        <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i></button>
      </form>
    </div>
    <?php if ($referrerSearch !== '' || $foundRefs): ?>
    <div style="border-top:1px solid var(--bor);max-height:340px;overflow-y:auto">
    <?php if ($foundRefs): foreach ($foundRefs as $r):
      $isSelected2 = ($confirmRefId === (int)$r->id);
      $selectUrl2  = '?'.http_build_query(['user_q'=>$userSearch,'ref_q'=>$referrerSearch,'uid'=>$confirmUserId,'rid'=>$r->id]);
    ?>
      <div style="display:flex;align-items:center;gap:10px;padding:10px 16px;border-bottom:1px solid var(--bor);<?=$isSelected2?'background:rgba(52,211,153,.08)':''?>">
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;font-size:13px;color:<?=$isSelected2?'#34d399':'var(--fg)'?>"><?=e($r->first_name.' '.$r->last_name)?> <span style="font-size:11px;color:var(--fg3)">#<?=$r->id?></span></div>
          <div style="font-size:11px;color:var(--fg3)"><?=e($r->email)?> · L<?=(int)$r->current_level?></div>
          <div style="font-size:11px;color:var(--fg3)">Code: <?=e($r->referral_code)?></div>
        </div>
        <a href="<?=$selectUrl2?>" class="btn btn-sm <?=$isSelected2?'btn-success':'btn-secondary'?>">
          <?=$isSelected2?'<i class="fa fa-check"></i> Selected':'Select'?>
        </a>
      </div>
    <?php endforeach; else: ?>
      <div style="padding:20px;text-align:center;color:var(--fg3);font-size:13px">No users found for "<?=e($referrerSearch)?>"</div>
    <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

</div>

<!-- Step 3: Confirmation form -->
<?php if ($confirmUser && $confirmNewRef): ?>
<div class="card" style="border-color:rgba(245,158,11,.35);background:rgba(245,158,11,.04)">
  <h3 style="font-size:16px;font-weight:700;margin-bottom:18px"><i class="fa fa-triangle-exclamation" style="color:#f59e0b"></i> Step 3 — Confirm Re-parent</h3>

  <div style="display:grid;grid-template-columns:1fr auto 1fr;gap:20px;align-items:center;margin-bottom:24px">
    <!-- User being moved -->
    <div style="background:rgba(248,113,113,.07);border:1px solid rgba(248,113,113,.2);border-radius:10px;padding:16px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#f87171;margin-bottom:8px">User Being Moved</div>
      <div style="font-weight:700;font-size:15px"><?=e($confirmUser->first_name.' '.$confirmUser->last_name)?></div>
      <div style="font-size:12px;color:var(--fg3)"><?=e($confirmUser->email)?> · #<?=$confirmUser->id?> · L<?=(int)$confirmUser->current_level?></div>
      <div style="margin-top:10px;padding-top:10px;border-top:1px solid rgba(248,113,113,.15)">
        <div style="font-size:11px;color:var(--fg3);margin-bottom:4px">Current referrer:</div>
        <?php if ($confirmUser->pe): ?>
        <div style="font-size:13px;font-weight:600;color:#f59e0b"><?=e($confirmUser->pf.' '.$confirmUser->pl)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($confirmUser->pe)?></div>
        <?php else: ?><div style="font-size:13px;color:var(--fg3);font-style:italic">No referrer (root)</div><?php endif; ?>
      </div>
      <?php if (($downlineCount??0) > 0): ?>
      <div style="margin-top:10px;padding:8px 12px;background:rgba(248,113,113,.1);border-radius:8px;font-size:12px;color:#f87171">
        <i class="fa fa-sitemap"></i> <?=number_format($downlineCount)?> direct downline will also move
      </div>
      <?php endif; ?>
    </div>

    <!-- Arrow -->
    <div style="font-size:28px;color:var(--fg3);text-align:center"><i class="fa fa-arrow-right"></i></div>

    <!-- New referrer -->
    <div style="background:rgba(52,211,153,.07);border:1px solid rgba(52,211,153,.2);border-radius:10px;padding:16px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:#34d399;margin-bottom:8px">New Referrer</div>
      <div style="font-weight:700;font-size:15px"><?=e($confirmNewRef->first_name.' '.$confirmNewRef->last_name)?></div>
      <div style="font-size:12px;color:var(--fg3)"><?=e($confirmNewRef->email)?> · #<?=$confirmNewRef->id?> · L<?=(int)$confirmNewRef->current_level?></div>
    </div>
  </div>

  <form method="POST" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
    <?=csrf_field()?>
    <input type="hidden" name="move_user_id"    value="<?=$confirmUser->id?>">
    <input type="hidden" name="new_referrer_id" value="<?=$confirmNewRef->id?>">
    <button type="submit" class="btn btn-danger" onclick="return confirm('Are you sure? This will re-parent user #<?=$confirmUser->id?> under #<?=$confirmNewRef->id?>. The action is logged.')">
      <i class="fa fa-code-branch"></i> Confirm Re-parent
    </button>
    <a href="user_reparent.php" class="btn btn-secondary"><i class="fa fa-xmark"></i> Cancel</a>
    <span style="font-size:12px;color:var(--fg3);margin-left:auto"><i class="fa fa-shield-halved"></i> This action is recorded in the Audit Log</span>
  </form>
</div>
<?php elseif ($confirmUserId || $confirmRefId): ?>
<div class="alert alert-info"><i class="fa fa-info-circle"></i> Select both a user to move and a new referrer to proceed to the confirmation step.</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
