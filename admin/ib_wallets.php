<?php
/**
 * Admin — IB Commission Wallets
 * Manage commission account balances vs withdrawal wallet balances for all IBs.
 * Supports: manual split, manual credit/debit, settlement log.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── Auto-provision wallet tables ─────────────────────────────────────────────
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_ib_wallets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ib_id INT UNSIGNED NOT NULL UNIQUE,
        comm_balance DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        wallet_balance DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        total_earned DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        total_split DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_ib(ib_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    dbExec("CREATE TABLE IF NOT EXISTS crm_ib_wallet_txns (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ib_id INT UNSIGNED NOT NULL,
        txn_type ENUM('commission_credit','split_to_wallet','wallet_debit','manual_credit','manual_debit','commission_reversal') NOT NULL,
        amount DECIMAL(18,2) NOT NULL,
        balance_after_comm DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        balance_after_wallet DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        reference_id INT UNSIGNED NULL,
        note VARCHAR(500) NOT NULL DEFAULT '',
        performed_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ib(ib_id), INDEX idx_date(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

// ── Helper: ensure wallet row exists ─────────────────────────────────────────
function ensureWallet(int $ibId): object {
    $w = dbRow("SELECT * FROM crm_ib_wallets WHERE ib_id=?", [$ibId]);
    if (!$w) {
        dbExec("INSERT IGNORE INTO crm_ib_wallets (ib_id) VALUES (?)", [$ibId]);
        $w = dbRow("SELECT * FROM crm_ib_wallets WHERE ib_id=?", [$ibId]);
    }
    return $w;
}

// ── Helper: record transaction + update balances ──────────────────────────────
function walletTxn(int $ibId, string $type, float $amount, int $by, string $note='', ?int $refId=null): bool {
    $w = ensureWallet($ibId);
    $comm   = (float)$w->comm_balance;
    $wallet = (float)$w->wallet_balance;

    switch($type) {
        case 'commission_credit':
            $comm   += $amount;
            $total  = (float)$w->total_earned + $amount;
            dbAffect("UPDATE crm_ib_wallets SET comm_balance=?, total_earned=? WHERE ib_id=?", [$comm, $total, $ibId]);
            break;
        case 'split_to_wallet':
            if ($amount > $comm) return false;
            $comm   -= $amount;
            $wallet += $amount;
            $split   = (float)$w->total_split + $amount;
            dbAffect("UPDATE crm_ib_wallets SET comm_balance=?, wallet_balance=?, total_split=? WHERE ib_id=?", [$comm, $wallet, $split, $ibId]);
            break;
        case 'wallet_debit':
            if ($amount > $wallet) return false;
            $wallet -= $amount;
            dbAffect("UPDATE crm_ib_wallets SET wallet_balance=? WHERE ib_id=?", [$wallet, $ibId]);
            break;
        case 'manual_credit':
            $wallet += $amount;
            dbAffect("UPDATE crm_ib_wallets SET wallet_balance=? WHERE ib_id=?", [$wallet, $ibId]);
            break;
        case 'manual_debit':
            $wallet -= $amount;
            dbAffect("UPDATE crm_ib_wallets SET wallet_balance=? WHERE ib_id=?", [$wallet, $ibId]);
            break;
        default:
            return false;
    }
    dbExec("INSERT INTO crm_ib_wallet_txns (ib_id,txn_type,amount,balance_after_comm,balance_after_wallet,reference_id,note,performed_by)
            VALUES (?,?,?,?,?,?,?,?)",
        [$ibId, $type, $amount, $comm, $wallet, $refId, $note, $by]);
    return true;
}

$msg = $msgType = '';

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act   = $_POST['action'] ?? '';
    $ibId  = (int)($_POST['ib_id'] ?? 0);
    $amt   = max(0, (float)($_POST['amount'] ?? 0));
    $note  = trim($_POST['note'] ?? '');

    if (!$ibId || !$amt) {
        $msg = 'IB and amount are required.'; $msgType = 'danger';
    } elseif ($act === 'split_to_wallet') {
        $ok = walletTxn($ibId, 'split_to_wallet', $amt, $admin->id, $note ?: 'Admin split');
        $msg = $ok ? money($amt).' moved from commission account to wallet.' : 'Insufficient commission balance.';
        $msgType = $ok ? 'success' : 'danger';
    } elseif ($act === 'manual_credit') {
        walletTxn($ibId, 'manual_credit', $amt, $admin->id, $note ?: 'Manual credit');
        audit($admin->id, $admin->name, 'wallet_manual_credit', 'ib', $ibId, "$".$amt);
        $msg = money($amt).' credited to IB wallet.'; $msgType = 'success';
    } elseif ($act === 'manual_debit') {
        walletTxn($ibId, 'manual_debit', $amt, $admin->id, $note ?: 'Manual debit');
        audit($admin->id, $admin->name, 'wallet_manual_debit', 'ib', $ibId, "$".$amt);
        $msg = money($amt).' debited from IB wallet.'; $msgType = 'success';
    } elseif ($act === 'sync_from_commissions') {
        // Sync: set comm_balance = sum of pending commissions not yet credited to wallet
        $total = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ibId]);
        dbExec("INSERT INTO crm_ib_wallets (ib_id, comm_balance, total_earned) VALUES (?,?,?) ON DUPLICATE KEY UPDATE comm_balance=?, total_earned=total_earned+?",
            [$ibId, $total, $total, $total, $total]);
        $msg = 'Commission balance synced: '.money($total).'.'; $msgType = 'success';
    }
}

// ── Filters ───────────────────────────────────────────────────────────────────
$search = trim($_GET['q'] ?? '');
$ibId   = (int)($_GET['ib_id'] ?? 0);
$page   = max(1, (int)($_GET['pg'] ?? 1));
$pp     = 30;

// Aggregated wallet stats
$totals = dbRow("SELECT COALESCE(SUM(comm_balance),0) AS total_comm, COALESCE(SUM(wallet_balance),0) AS total_wallet, COALESCE(SUM(total_earned),0) AS total_earned FROM crm_ib_wallets");

// IB wallet list
$where = ['1=1']; $params = [];
if ($search) { $where[] = "(i.name LIKE ? OR i.email LIKE ?)"; $s="%$search%"; $params=[$s,$s]; }
$total = (int)dbVal("SELECT COUNT(*) FROM crm_ibs i LEFT JOIN crm_ib_wallets w ON w.ib_id=i.id WHERE ".implode(' AND ',$where), $params);
$ibs = dbRows("SELECT i.id,i.name,i.email,i.status,i.referral_code,
    COALESCE(w.comm_balance,0) AS comm_balance,
    COALESCE(w.wallet_balance,0) AS wallet_balance,
    COALESCE(w.total_earned,0) AS total_earned,
    COALESCE(w.total_split,0) AS total_split,
    (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=i.id AND status='pending') AS pending_comm
    FROM crm_ibs i LEFT JOIN crm_ib_wallets w ON w.ib_id=i.id
    WHERE ".implode(' AND ',$where)."
    ORDER BY COALESCE(w.comm_balance,0) DESC
    LIMIT $pp OFFSET ".(($page-1)*$pp), $params);
$pages = max(1, ceil($total / $pp));

// Transaction log for selected IB
$txns = [];
if ($ibId) {
    $txns = dbRows("SELECT t.*, a.name AS admin_name FROM crm_ib_wallet_txns t LEFT JOIN crm_admins a ON a.id=t.performed_by WHERE t.ib_id=? ORDER BY t.created_at DESC LIMIT 100", [$ibId]);
}

$pageTitle = 'IB Wallets'; $pageSection = 'ib_wallets';
ob_start();
?>
<div class="page-hdr">
  <div><h1><i class="fa-solid fa-wallet"></i>IB Commission Wallets</h1>
    <div style="font-size:13px;color:var(--fg2)">Commission Account (earned, not yet split) vs Withdrawal Wallet (available to withdraw)</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- Totals -->
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:18px">
  <div class="stat-card purple"><div class="val"><?= money((float)($totals->total_comm??0)) ?></div><div class="lbl">Total in Commission Accounts</div></div>
  <div class="stat-card green"><div class="val"><?= money((float)($totals->total_wallet??0)) ?></div><div class="lbl">Total in Withdrawal Wallets</div></div>
  <div class="stat-card"><div class="val"><?= money((float)($totals->total_earned??0)) ?></div><div class="lbl">All-time Total Earned</div></div>
</div>

<!-- Filter -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap">
    <input type="text" name="q" class="form-control" placeholder="Search IB name or email…" value="<?= e($search) ?>" style="min-width:220px">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <?php if($search): ?><a href="ib_wallets.php" class="btn btn-outline">Clear</a><?php endif; ?>
  </form>
</div>

<div class="grid-2" style="gap:16px">

<!-- IB wallet table -->
<div>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>IB Wallets (<?= $total ?>)</h2></div>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>IB Partner</th>
    <th>Comm. Account</th>
    <th>Wallet</th>
    <th>Pending</th>
    <th>Total Earned</th>
    <th>Actions</th>
  </tr></thead>
  <tbody>
  <?php foreach($ibs as $ib): ?>
  <tr class="<?= $ibId===$ib->id?'row-selected':'' ?>">
    <td>
      <a href="ib_view.php?id=<?= $ib->id ?>" style="font-weight:600"><?= e($ib->name) ?></a>
      <div style="font-size:11px;color:var(--fg2)"><?= e($ib->email) ?></div>
    </td>
    <td style="font-weight:700;color:#a78bfa"><?= money($ib->comm_balance) ?></td>
    <td style="font-weight:700;color:#10b981"><?= money($ib->wallet_balance) ?></td>
    <td style="color:#f59e0b"><?= money($ib->pending_comm) ?></td>
    <td style="color:var(--fg2)"><?= money($ib->total_earned) ?></td>
    <td>
      <a href="?ib_id=<?= $ib->id ?>&q=<?= urlencode($search) ?>" class="btn btn-xs btn-primary"><i class="fa-solid fa-gear"></i> Manage</a>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php if($pages>1): ?>
  <div class="pg"><div class="pg-btns">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?pg=<?=$i?>&q=<?=urlencode($search)?>" class="pg-btn<?=$i==$page?' active':''?>"><?=$i?></a>
    <?php endfor; ?>
  </div></div>
  <?php endif; ?>
</div>
</div>

<!-- Management panel for selected IB -->
<div>
<?php if($ibId):
  $selIb  = dbRow("SELECT * FROM crm_ibs WHERE id=?", [$ibId]);
  $selWal = ensureWallet($ibId);
?>
<div class="card" style="margin-bottom:14px">
  <div class="card-header"><h2><i class="fa-solid fa-wallet"></i><?= e($selIb->name??'IB') ?> — Wallet Management</h2></div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:16px;border-bottom:1px solid var(--bor)">
    <div style="background:rgba(167,139,250,.1);border-radius:10px;padding:14px;text-align:center">
      <div style="font-size:11px;font-weight:700;color:#a78bfa;text-transform:uppercase;letter-spacing:.5px">Commission Account</div>
      <div style="font-size:24px;font-weight:800;color:#a78bfa;margin-top:6px"><?= money($selWal->comm_balance) ?></div>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">Earned, not yet transferred to wallet</div>
    </div>
    <div style="background:rgba(16,185,129,.1);border-radius:10px;padding:14px;text-align:center">
      <div style="font-size:11px;font-weight:700;color:#10b981;text-transform:uppercase;letter-spacing:.5px">Withdrawal Wallet</div>
      <div style="font-size:24px;font-weight:800;color:#10b981;margin-top:6px"><?= money($selWal->wallet_balance) ?></div>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">Available to withdraw</div>
    </div>
  </div>
  <div style="padding:16px">
    <!-- Split form -->
    <form method="post" style="margin-bottom:14px;padding:14px;background:var(--inp);border-radius:10px">
      <?= csrf_field() ?><input type="hidden" name="action" value="split_to_wallet">
      <input type="hidden" name="ib_id" value="<?= $ibId ?>">
      <div style="font-size:12px;font-weight:700;color:var(--fg2);margin-bottom:10px;text-transform:uppercase;letter-spacing:.5px">
        <i class="fa-solid fa-right-left"></i> Split Commission → Wallet
      </div>
      <div class="form-row" style="gap:10px">
        <div class="form-group" style="flex:1;margin:0">
          <input type="number" name="amount" step="0.01" min="0.01" max="<?= $selWal->comm_balance ?>" class="form-control" placeholder="Amount to split" required>
        </div>
        <div class="form-group" style="flex:2;margin:0">
          <input type="text" name="note" class="form-control" placeholder="Note (optional)">
        </div>
        <button type="submit" class="btn btn-primary" style="height:38px;align-self:flex-end;white-space:nowrap">
          <i class="fa-solid fa-right-left"></i> Split
        </button>
      </div>
      <div style="font-size:11px;color:var(--fg2);margin-top:6px">Available to split: <strong><?= money($selWal->comm_balance) ?></strong></div>
    </form>
    <!-- Manual credit/debit -->
    <form method="post" style="padding:14px;background:var(--inp);border-radius:10px">
      <?= csrf_field() ?>
      <input type="hidden" name="ib_id" value="<?= $ibId ?>">
      <div style="font-size:12px;font-weight:700;color:var(--fg2);margin-bottom:10px;text-transform:uppercase;letter-spacing:.5px">
        <i class="fa-solid fa-pen"></i> Manual Wallet Adjustment
      </div>
      <div class="form-row" style="gap:10px">
        <div class="form-group" style="width:130px;margin:0">
          <select name="action" class="form-control">
            <option value="manual_credit">+ Credit</option>
            <option value="manual_debit">− Debit</option>
          </select>
        </div>
        <div class="form-group" style="flex:1;margin:0">
          <input type="number" name="amount" step="0.01" min="0.01" class="form-control" placeholder="Amount" required>
        </div>
        <div class="form-group" style="flex:2;margin:0">
          <input type="text" name="note" class="form-control" placeholder="Reason (required)">
        </div>
        <button type="submit" class="btn btn-outline" style="height:38px;align-self:flex-end">Apply</button>
      </div>
    </form>
  </div>
</div>

<!-- Transaction log -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Transaction Log</h2></div>
  <?php if(!$txns): ?>
  <div class="empty"><i class="fa-solid fa-clock-rotate-left"></i><p>No transactions yet</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table" style="font-size:12px">
  <thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Comm. After</th><th>Wallet After</th><th>Note</th><th>By</th></tr></thead>
  <tbody>
  <?php
  $typeColors = [
    'commission_credit' => '#a78bfa','split_to_wallet' => '#10b981',
    'wallet_debit' => '#ef4444','manual_credit' => '#3b82f6',
    'manual_debit' => '#f59e0b','commission_reversal' => '#6b7280',
  ];
  foreach($txns as $t):
    $col = $typeColors[$t->txn_type] ?? 'var(--fg2)';
  ?>
  <tr>
    <td style="color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($t->created_at)) ?></td>
    <td><span style="color:<?= $col ?>;font-weight:700;font-size:11px"><?= str_replace('_',' ',strtoupper($t->txn_type)) ?></span></td>
    <td style="font-weight:700;color:<?= $col ?>"><?= in_array($t->txn_type,['commission_credit','split_to_wallet','manual_credit'])?'+':'-' ?><?= money($t->amount) ?></td>
    <td style="color:#a78bfa"><?= money($t->balance_after_comm) ?></td>
    <td style="color:#10b981"><?= money($t->balance_after_wallet) ?></td>
    <td style="color:var(--fg2);max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($t->note) ?></td>
    <td style="font-size:11px;color:var(--fg2)"><?= e($t->admin_name??'System') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>
<?php else: ?>
<div class="card"><div style="padding:30px;text-align:center;color:var(--fg2)">
  <i class="fa-solid fa-wallet" style="font-size:40px;margin-bottom:12px"></i>
  <div style="font-size:14px;font-weight:600">Select an IB to manage their wallet</div>
</div></div>
<?php endif; ?>
</div><!-- /right col -->

</div><!-- /grid -->

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
