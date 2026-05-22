<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Auto-provision table (safe if admin already ran it)
try { dbExec("CREATE TABLE IF NOT EXISTS crm_help_articles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, category VARCHAR(80) NOT NULL, title VARCHAR(300) NOT NULL, slug VARCHAR(300) NOT NULL, body TEXT NOT NULL, audience ENUM('all','clients','ibs') NOT NULL DEFAULT 'all', is_featured TINYINT(1) NOT NULL DEFAULT 0, is_published TINYINT(1) NOT NULL DEFAULT 1, views INT UNSIGNED NOT NULL DEFAULT 0, sort_order SMALLINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_category(category)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch(\Throwable $e) {}

$search     = trim($_GET['q'] ?? '');
$category   = trim($_GET['cat'] ?? '');
$articleId  = (int)($_GET['id'] ?? 0);

// Track view
if ($articleId) {
    dbAffect("UPDATE crm_help_articles SET views=views+1 WHERE id=? AND is_published=1", [$articleId]);
}

// Fetch categories
$categories = dbRows("SELECT category, COUNT(*) AS cnt FROM crm_help_articles WHERE is_published=1 AND audience IN ('all','clients') GROUP BY category ORDER BY MIN(sort_order),category");

// Featured/popular
$featured = dbRows("SELECT * FROM crm_help_articles WHERE is_published=1 AND audience IN('all','clients') AND is_featured=1 ORDER BY sort_order,id LIMIT 6");
$popular  = dbRows("SELECT * FROM crm_help_articles WHERE is_published=1 AND audience IN('all','clients') ORDER BY views DESC LIMIT 5");

// Search results
$searchResults = [];
if ($search) {
    $s = "%$search%";
    $searchResults = dbRows("SELECT * FROM crm_help_articles WHERE is_published=1 AND audience IN('all','clients') AND (title LIKE ? OR body LIKE ? OR category LIKE ?) ORDER BY is_featured DESC, sort_order LIMIT 20",[$s,$s,$s]);
}

// Category articles
$catArticles = [];
if ($category && !$search) {
    $catArticles = dbRows("SELECT * FROM crm_help_articles WHERE is_published=1 AND audience IN('all','clients') AND category=? ORDER BY sort_order,id", [$category]);
}

// Single article
$article = $articleId ? dbRow("SELECT * FROM crm_help_articles WHERE id=? AND is_published=1 AND audience IN('all','clients')", [$articleId]) : null;

$pageTitle = 'Help Center'; $pageSection = 'help';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-circle-question"></i>Help Center</h1>
    <div style="font-size:13px;color:var(--fg2)">Find answers to your questions about trading, deposits, KYC, and more</div>
  </div>
</div>

<!-- Search Bar -->
<div class="card" style="margin-bottom:18px;padding:20px 24px;background:linear-gradient(135deg,var(--acc),var(--acc2));border:none">
  <form method="get" style="display:flex;gap:10px;max-width:600px;margin:0 auto">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:14px;top:50%;transform:translateY(-50%);color:rgba(255,255,255,.7);font-size:15px"></i>
      <input type="text" name="q" class="form-control" value="<?= e($search) ?>"
             placeholder="Search for help articles…"
             style="padding-left:40px;background:rgba(255,255,255,.15);border-color:rgba(255,255,255,.3);color:#fff;placeholder-color:rgba(255,255,255,.6);height:44px;font-size:14px"
             autofocus>
    </div>
    <button type="submit" class="btn" style="background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.3);color:#fff;height:44px;padding:0 18px;font-weight:600">Search</button>
    <?php if($search): ?><a href="help.php" class="btn" style="background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.2);color:#fff;height:44px;padding:0 14px">&times;</a><?php endif; ?>
  </form>
</div>

<?php if($article): ?>
<!-- ── Single Article View ──────────────────────────────────────────────── -->
<div style="margin-bottom:10px">
  <a href="help.php<?= $category?"?cat=".urlencode($category):'' ?>" style="color:var(--fg2);font-size:13px"><i class="fa-solid fa-arrow-left"></i> Back to Help Center</a>
</div>
<div class="card">
  <div style="padding:24px">
    <div style="font-size:12px;color:var(--acc);font-weight:700;text-transform:uppercase;letter-spacing:.6px;margin-bottom:8px"><?= e($article->category) ?></div>
    <h2 style="font-size:20px;font-weight:800;margin-bottom:16px"><?= e($article->title) ?></h2>
    <div style="font-size:14px;line-height:1.8;color:var(--fg)">
      <?= nl2br(e($article->body)) ?>
    </div>
    <div style="margin-top:24px;padding-top:16px;border-top:1px solid var(--bor);display:flex;align-items:center;gap:16px">
      <span style="font-size:12px;color:var(--fg2)"><i class="fa-solid fa-eye"></i> <?= number_format($article->views) ?> views</span>
      <div style="margin-left:auto;display:flex;gap:10px">
        <span style="font-size:12px;color:var(--fg2)">Was this helpful?</span>
        <button class="btn btn-sm btn-outline" title="Yes"><i class="fa-solid fa-thumbs-up"></i></button>
        <button class="btn btn-sm btn-outline" title="No"><i class="fa-solid fa-thumbs-down"></i></button>
      </div>
    </div>
  </div>
</div>

<?php elseif($search): ?>
<!-- ── Search Results ───────────────────────────────────────────────────── -->
<div style="font-size:13px;color:var(--fg2);margin-bottom:12px">
  <?= count($searchResults) ?> result<?= count($searchResults)!=1?'s':'' ?> for "<strong><?= e($search) ?></strong>"
</div>
<?php if(!$searchResults): ?>
<div class="card"><div style="padding:30px;text-align:center;color:var(--fg2)">
  <i class="fa-solid fa-face-frown" style="font-size:40px;margin-bottom:14px"></i>
  <div style="font-size:15px;font-weight:600;margin-bottom:8px">No results found</div>
  <div style="font-size:13px">Try different keywords, or <a href="support.php" style="color:var(--acc)">contact support</a> for personalized help.</div>
</div></div>
<?php else: ?>
<div class="card">
<?php foreach($searchResults as $a): ?>
<a href="help.php?id=<?= $a->id ?>" style="display:block;padding:14px 18px;border-bottom:1px solid var(--bor);text-decoration:none;transition:.15s" onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='transparent'">
  <div style="font-size:11px;color:var(--acc);font-weight:700;text-transform:uppercase;margin-bottom:3px"><?= e($a->category) ?></div>
  <div style="font-weight:700;font-size:14px;color:var(--fg)"><?= e($a->title) ?></div>
  <div style="font-size:12px;color:var(--fg2);margin-top:4px"><?= e(mb_strimwidth(strip_tags($a->body),0,120,'…')) ?></div>
</a>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php elseif($category): ?>
<!-- ── Category View ────────────────────────────────────────────────────── -->
<div style="margin-bottom:10px">
  <a href="help.php" style="color:var(--fg2);font-size:13px"><i class="fa-solid fa-arrow-left"></i> All Categories</a>
</div>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-folder-open" style="color:var(--acc)"></i> <?= e($category) ?></h2></div>
  <?php foreach($catArticles as $a): ?>
  <a href="help.php?id=<?= $a->id ?>&cat=<?= urlencode($category) ?>" style="display:flex;align-items:center;gap:12px;padding:14px 18px;border-bottom:1px solid var(--bor);text-decoration:none;transition:.15s" onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='transparent'">
    <i class="fa-solid fa-<?= $a->is_featured?'star':'circle-right' ?>" style="color:<?= $a->is_featured?'#f59e0b':'var(--fg2)' ?>;font-size:14px;flex-shrink:0"></i>
    <div style="flex:1">
      <div style="font-weight:600;font-size:13.5px;color:var(--fg)"><?= e($a->title) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= e(mb_strimwidth(strip_tags($a->body),0,90,'…')) ?></div>
    </div>
    <i class="fa-solid fa-chevron-right" style="color:var(--fg2);font-size:11px;flex-shrink:0"></i>
  </a>
  <?php endforeach; ?>
</div>

<?php else: ?>
<!-- ── Home View ─────────────────────────────────────────────────────────── -->

<!-- Featured Articles -->
<?php if($featured): ?>
<div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--fg2);margin-bottom:10px"><i class="fa-solid fa-star" style="color:#f59e0b"></i> Popular Questions</div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;margin-bottom:22px">
  <?php foreach($featured as $a): ?>
  <a href="help.php?id=<?= $a->id ?>" class="card" style="padding:16px;text-decoration:none;transition:.15s;margin-bottom:0" onmouseover="this.style.borderColor='var(--acc)'" onmouseout="this.style.borderColor='var(--bor)'">
    <div style="font-size:11px;color:var(--acc);font-weight:700;text-transform:uppercase;margin-bottom:6px"><?= e($a->category) ?></div>
    <div style="font-weight:700;font-size:13.5px;color:var(--fg);margin-bottom:4px"><?= e($a->title) ?></div>
    <div style="font-size:12px;color:var(--fg2)"><?= e(mb_strimwidth(strip_tags($a->body),0,80,'…')) ?></div>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Categories -->
<div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--fg2);margin-bottom:10px"><i class="fa-solid fa-folder"></i> Browse by Category</div>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin-bottom:22px">
  <?php foreach($categories as $cat):
    $icons = ['Getting Started'=>'fa-play-circle','KYC & Verification'=>'fa-id-card','Trading'=>'fa-chart-candlestick','Copy Trading'=>'fa-code-fork','Deposits'=>'fa-download','Withdrawals'=>'fa-upload','IB / Affiliates'=>'fa-handshake','Security'=>'fa-shield-halved'];
    $ico = $icons[$cat->category] ?? 'fa-circle-question';
  ?>
  <a href="help.php?cat=<?= urlencode($cat->category) ?>" class="card" style="padding:16px;text-decoration:none;text-align:center;transition:.15s;margin-bottom:0" onmouseover="this.style.borderColor='var(--acc)'" onmouseout="this.style.borderColor='var(--bor)'">
    <i class="fa-solid <?= $ico ?>" style="font-size:24px;color:var(--acc);margin-bottom:8px;display:block"></i>
    <div style="font-weight:700;font-size:13px;margin-bottom:3px"><?= e($cat->category) ?></div>
    <div style="font-size:11px;color:var(--fg2)"><?= $cat->cnt ?> article<?= $cat->cnt!=1?'s':'' ?></div>
  </a>
  <?php endforeach; ?>
</div>

<!-- Popular Articles -->
<?php if($popular): ?>
<div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--fg2);margin-bottom:10px"><i class="fa-solid fa-fire-flame-curved" style="color:#ef4444"></i> Most Viewed</div>
<div class="card">
  <?php foreach($popular as $i=>$a): ?>
  <a href="help.php?id=<?= $a->id ?>" style="display:flex;align-items:center;gap:12px;padding:12px 18px;border-bottom:<?= $i<count($popular)-1?'1px solid var(--bor)':'none' ?>;text-decoration:none;transition:.15s" onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='transparent'">
    <span style="width:24px;height:24px;border-radius:50%;background:var(--acc-g);color:var(--acc);font-size:11px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0"><?= $i+1 ?></span>
    <div style="flex:1;font-weight:600;font-size:13px;color:var(--fg)"><?= e($a->title) ?></div>
    <span style="font-size:11px;color:var(--fg2);flex-shrink:0"><?= number_format($a->views) ?> views</span>
    <i class="fa-solid fa-chevron-right" style="color:var(--fg2);font-size:11px"></i>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Still need help? -->
<div class="card" style="margin-top:16px;background:linear-gradient(135deg,var(--acc-g),transparent);border-color:rgba(37,99,235,.2)">
  <div style="padding:20px 24px;display:flex;align-items:center;gap:16px;flex-wrap:wrap">
    <i class="fa-solid fa-headset" style="font-size:32px;color:var(--acc);flex-shrink:0"></i>
    <div style="flex:1">
      <div style="font-weight:700;font-size:15px;margin-bottom:4px">Still need help?</div>
      <div style="font-size:13px;color:var(--fg2)">Our support team is available 24/7 via live chat or ticket.</div>
    </div>
    <a href="support.php" class="btn btn-primary"><i class="fa-solid fa-headset"></i> Contact Support</a>
  </div>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
