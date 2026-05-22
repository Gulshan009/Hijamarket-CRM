<?php
/**
 * Admin — Help Center Management
 * CRUD for help articles, categories, FAQ.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Auto-provision
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_help_articles (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        category VARCHAR(80) NOT NULL,
        title VARCHAR(300) NOT NULL,
        slug VARCHAR(300) NOT NULL,
        body TEXT NOT NULL,
        audience ENUM('all','clients','ibs') NOT NULL DEFAULT 'all',
        is_featured TINYINT(1) NOT NULL DEFAULT 0,
        is_published TINYINT(1) NOT NULL DEFAULT 1,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        sort_order SMALLINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_category(category), INDEX idx_slug(slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Seed default FAQ articles if empty
    $cnt = dbVal("SELECT COUNT(*) FROM crm_help_articles");
    if (!$cnt) {
        $seeds = [
            ['Getting Started', 'How do I open a trading account?', 'To open a trading account, log in to your client portal and go to Trading Accounts → New Account. Select your preferred account type (Standard, ECN, etc.), choose your leverage, and submit. The account will be provisioned within minutes.', 'clients', 1],
            ['Getting Started', 'How do I make my first deposit?', 'Navigate to Deposit in your dashboard. Choose a payment method (Wire Transfer, Crypto, or Card), enter your amount, and follow the payment instructions. Deposits are usually credited within 1–24 hours depending on the method.', 'clients', 1],
            ['Getting Started', 'How do I withdraw funds?', 'Go to Withdraw in the menu. Enter the amount and your bank/crypto details. Withdrawals are processed within 1–3 business days. Ensure KYC verification is complete before withdrawing.', 'clients', 0],
            ['KYC & Verification', 'What documents do I need for KYC verification?', 'You need: (1) A government-issued photo ID (passport or national ID), (2) A proof of address document issued within the last 3 months (utility bill, bank statement). Upload both in KYC Documents.', 'clients', 1],
            ['KYC & Verification', 'How long does KYC verification take?', 'KYC reviews are typically completed within 24–48 business hours. You will receive a notification once your documents are reviewed. Ensure your uploads are clear, legible, and not expired.', 'clients', 0],
            ['Trading', 'How do I change my MT5 password?', 'Go to MT5 Password in the sidebar. Enter your new password (min 8 characters, must include uppercase and a number). The change takes effect immediately on the MT5 platform.', 'clients', 0],
            ['Trading', 'How do I request a leverage change?', 'Navigate to Change Leverage in the menu. Select the account and desired leverage level, then submit. Admin review is typically completed within a few hours during business days.', 'clients', 0],
            ['Copy Trading', 'How do I copy a master trader?', 'Go to Leaderboard to browse signal providers. Click on a master to view their stats (Return %, Max Drawdown, followers). Click Subscribe, choose a plan, and confirm. Your account will begin copying trades automatically.', 'clients', 0],
            ['Copy Trading', 'How do I stop copying a master?', 'Go to My Copy Trading → Your active subscriptions. Click Cancel on the subscription you want to stop. Open trades will remain open unless you close them manually.', 'clients', 0],
            ['IB / Affiliates', 'How does the IB commission work?', 'As an IB, you earn a commission for every lot traded by your referred clients. Commission rates are set per account group and per level. You can view your earnings in Commissions → History.', 'ibs', 1],
            ['IB / Affiliates', 'How do I get my referral link?', 'Your referral link is in Links page of the IB portal. Share it via WhatsApp, Telegram, or email. Clients who register via your link are permanently linked to your IB account.', 'ibs', 1],
            ['IB / Affiliates', 'When do I get paid my commissions?', 'Commissions are credited to your commission account in real-time as clients trade. You can split them to your withdrawal wallet at any time, then request a withdrawal.', 'ibs', 0],
            ['Security', 'How do I enable two-factor authentication?', 'Go to Profile → Security → Enable 2FA. Scan the QR code with Google Authenticator or Authy. Enter the 6-digit code to confirm. 2FA will be required at every login.', 'all', 0],
            ['Security', 'What should I do if I suspect unauthorized access?', 'Change your password immediately (Profile → Change Password). Contact support via the live chat. We recommend enabling 2FA and reviewing your login history in Profile → Activity.', 'all', 1],
        ];
        foreach($seeds as [$cat,$title,$body,$audience,$featured]) {
            $slug = strtolower(preg_replace('/[^a-z0-9]+/','-', $title));
            dbExec("INSERT INTO crm_help_articles (category,title,slug,body,audience,is_featured,is_published) VALUES (?,?,?,?,?,?,1)",
                [$cat,$title,$slug,$body,$audience,$featured]);
        }
    }
} catch(\Throwable $e) {}

$msg = $msgType = '';
$editId = (int)($_GET['edit'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $f  = [
            'category'    => trim($_POST['category'] ?? ''),
            'title'       => trim($_POST['title'] ?? ''),
            'slug'        => strtolower(preg_replace('/[^a-z0-9]+/','-', trim($_POST['title']??''))),
            'body'        => trim($_POST['body'] ?? ''),
            'audience'    => in_array($_POST['audience']??'', ['all','clients','ibs']) ? $_POST['audience'] : 'all',
            'is_featured' => isset($_POST['is_featured']) ? 1 : 0,
            'is_published'=> isset($_POST['is_published']) ? 1 : 0,
            'sort_order'  => (int)($_POST['sort_order'] ?? 0),
        ];
        if (!$f['title'] || !$f['category'] || !$f['body']) { $msg = 'All fields required.'; $msgType = 'danger'; }
        elseif ($id) {
            dbAffect("UPDATE crm_help_articles SET category=?,title=?,slug=?,body=?,audience=?,is_featured=?,is_published=?,sort_order=? WHERE id=?",
                array_merge(array_values($f), [$id]));
            $msg = 'Article updated.'; $msgType = 'success';
        } else {
            dbExec("INSERT INTO crm_help_articles (category,title,slug,body,audience,is_featured,is_published,sort_order) VALUES (?,?,?,?,?,?,?,?)", array_values($f));
            $msg = 'Article created.'; $msgType = 'success';
        }
    } elseif ($act === 'delete') {
        dbAffect("DELETE FROM crm_help_articles WHERE id=?", [(int)($_POST['id']??0)]);
        $msg = 'Deleted.'; $msgType = 'success';
    }
}

$search = trim($_GET['q'] ?? '');
$page   = max(1,(int)($_GET['pg']??1)); $pp = 25;
$where  = ['1=1']; $params = [];
if ($search) { $where[] = '(title LIKE ? OR category LIKE ?)'; $s="%$search%"; $params=[$s,$s]; }
$total = (int)dbVal("SELECT COUNT(*) FROM crm_help_articles WHERE ".implode(' AND ',$where), $params);
$articles = dbRows("SELECT * FROM crm_help_articles WHERE ".implode(' AND ',$where)." ORDER BY category,sort_order,id LIMIT $pp OFFSET ".(($page-1)*$pp), $params);
$pages = max(1,ceil($total/$pp));
$editItem = $editId ? dbRow("SELECT * FROM crm_help_articles WHERE id=?",[$editId]) : null;
$categories = array_column((array)dbRows("SELECT DISTINCT category FROM crm_help_articles ORDER BY category"), 'category');

$pageTitle = 'Help Center'; $pageSection = 'help_center';
ob_start();
?>
<div class="page-hdr">
  <div><h1><i class="fa-solid fa-circle-question"></i>Help Center</h1><div style="font-size:13px;color:var(--fg2)"><?= $total ?> articles</div></div>
  <a href="?edit=0" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Article</a>
</div>
<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="filter-bar" style="margin-bottom:14px">
<form method="get" style="display:flex;gap:8px">
  <input type="text" name="q" class="form-control" placeholder="Search articles…" value="<?= e($search) ?>" style="min-width:220px">
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
  <?php if($search): ?><a href="help_center.php" class="btn btn-outline">Clear</a><?php endif; ?>
</form>
</div>

<div class="card">
<div class="table-wrap"><table class="data-table" style="font-size:12.5px">
<thead><tr><th>Category</th><th>Title</th><th>Audience</th><th style="text-align:center">Featured</th><th style="text-align:center">Views</th><th style="text-align:center">Status</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach($articles as $a): ?>
<tr>
  <td style="font-weight:600;color:var(--acc);font-size:11.5px"><?= e($a->category) ?></td>
  <td style="font-weight:600"><?= e($a->title) ?></td>
  <td><?= badge($a->audience) ?></td>
  <td style="text-align:center"><?= $a->is_featured ? '<i class="fa-solid fa-star" style="color:#f59e0b"></i>' : '<span style="opacity:.3">—</span>' ?></td>
  <td style="text-align:center;color:var(--fg2)"><?= number_format($a->views) ?></td>
  <td style="text-align:center"><?= $a->is_published ? '<span style="color:#10b981;font-size:11px;font-weight:700">Published</span>' : '<span style="color:#ef4444;font-size:11px">Draft</span>' ?></td>
  <td>
    <div class="tbl-actions">
      <a href="?edit=<?= $a->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></a>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $a->id ?>">
        <button type="submit" class="btn btn-xs" style="background:rgba(239,68,68,.1);color:#ef4444;border-color:rgba(239,68,68,.2)"><i class="fa-solid fa-trash"></i></button>
      </form>
    </div>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
</div>

<?php if(isset($_GET['edit'])): ?>
<div style="position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px" onclick="if(event.target===this)history.back()">
<div style="background:var(--card);border-radius:14px;width:100%;max-width:640px;max-height:90vh;overflow-y:auto;padding:24px;box-shadow:0 16px 60px rgba(0,0,0,.4)">
  <div style="font-size:16px;font-weight:700;margin-bottom:18px"><?= $editItem?'Edit Article':'New Article' ?></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= $editItem?$editItem->id:0 ?>">
    <div class="form-row">
      <div class="form-group"><label class="form-label">Category *</label>
        <input type="text" name="category" class="form-control" required value="<?= e($editItem->category??'') ?>" list="cat-list" placeholder="e.g. Getting Started, KYC, Trading">
        <datalist id="cat-list"><?php foreach($categories as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
      </div>
      <div class="form-group"><label class="form-label">Audience</label>
        <select name="audience" class="form-control">
          <option value="all" <?= ($editItem->audience??'all')==='all'?'selected':'' ?>>All</option>
          <option value="clients" <?= ($editItem->audience??'')==='clients'?'selected':'' ?>>Clients only</option>
          <option value="ibs" <?= ($editItem->audience??'')==='ibs'?'selected':'' ?>>IBs only</option>
        </select>
      </div>
    </div>
    <div class="form-group"><label class="form-label">Title *</label><input type="text" name="title" class="form-control" required maxlength="300" value="<?= e($editItem->title??'') ?>"></div>
    <div class="form-group"><label class="form-label">Content *</label><textarea name="body" class="form-control" rows="8" required><?= e($editItem->body??'') ?></textarea><small style="color:var(--fg2)">Plain text. Use double line breaks for paragraphs.</small></div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Sort Order</label><input type="number" name="sort_order" class="form-control" value="<?= $editItem->sort_order??0 ?>" min="0"></div>
    </div>
    <div style="display:flex;gap:16px;margin-bottom:18px">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="is_featured" <?= (!$editItem||$editItem->is_featured)?'checked':'' ?> style="accent-color:#f59e0b"><span style="font-size:13px"><i class="fa-solid fa-star" style="color:#f59e0b"></i> Featured</span></label>
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="is_published" <?= (!$editItem||$editItem->is_published)?'checked':'' ?> style="accent-color:var(--acc)"><span style="font-size:13px">Published</span></label>
    </div>
    <div style="display:flex;gap:10px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save</button>
      <a href="help_center.php" class="btn btn-outline">Cancel</a>
    </div>
  </form>
</div></div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
