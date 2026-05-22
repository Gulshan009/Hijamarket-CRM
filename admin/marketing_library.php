<?php
/**
 * Admin — Marketing Materials Library
 * CRUD for banners, logos, GIFs, videos, landing pages.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Auto-provision
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_marketing_materials (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        type ENUM('banner','logo','gif','video','landing_page','other') NOT NULL,
        title VARCHAR(200) NOT NULL,
        description TEXT,
        file_url VARCHAR(500) NOT NULL,
        thumbnail_url VARCHAR(500) NOT NULL DEFAULT '',
        language VARCHAR(10) NOT NULL DEFAULT 'en',
        tags VARCHAR(300) NOT NULL DEFAULT '',
        width SMALLINT UNSIGNED NULL,
        height SMALLINT UNSIGNED NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        downloads INT UNSIGNED NOT NULL DEFAULT 0,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_type(type), INDEX idx_lang(language)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

$TYPES = ['banner'=>'Banner','logo'=>'Logo','gif'=>'GIF','video'=>'Video','landing_page'=>'Landing Page','other'=>'Other'];
$LANGS = ['en'=>'English','ar'=>'Arabic','zh'=>'Chinese','es'=>'Spanish','fr'=>'French','ru'=>'Russian','pt'=>'Portuguese','tr'=>'Turkish'];

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        $id    = (int)($_POST['id'] ?? 0);
        $f = [
            'type'          => in_array($_POST['type']??'', array_keys($TYPES)) ? $_POST['type'] : 'banner',
            'title'         => trim($_POST['title'] ?? ''),
            'description'   => trim($_POST['description'] ?? ''),
            'file_url'      => trim($_POST['file_url'] ?? ''),
            'thumbnail_url' => trim($_POST['thumbnail_url'] ?? ''),
            'language'      => preg_replace('/[^a-z]/', '', $_POST['language'] ?? 'en'),
            'tags'          => trim($_POST['tags'] ?? ''),
            'width'         => (int)($_POST['width'] ?? 0) ?: null,
            'height'        => (int)($_POST['height'] ?? 0) ?: null,
            'is_active'     => isset($_POST['is_active']) ? 1 : 0,
        ];
        if (!$f['title'] || !$f['file_url']) { $msg='Title and File URL are required.'; $msgType='danger'; }
        elseif ($id) {
            dbAffect("UPDATE crm_marketing_materials SET type=?,title=?,description=?,file_url=?,thumbnail_url=?,language=?,tags=?,width=?,height=?,is_active=? WHERE id=?",
                array_merge(array_values($f), [$id]));
            $msg = 'Material updated.'; $msgType = 'success';
        } else {
            $f['created_by'] = $admin->id;
            dbExec("INSERT INTO crm_marketing_materials (type,title,description,file_url,thumbnail_url,language,tags,width,height,is_active,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                array_values($f));
            $msg = 'Material added.'; $msgType = 'success';
        }
    } elseif ($act === 'delete') {
        dbAffect("DELETE FROM crm_marketing_materials WHERE id=?", [(int)($_POST['id']??0)]);
        $msg = 'Deleted.'; $msgType = 'success';
    } elseif ($act === 'toggle') {
        $id = (int)($_POST['id']??0);
        dbAffect("UPDATE crm_marketing_materials SET is_active=1-is_active WHERE id=?", [$id]);
        $msg = 'Status toggled.'; $msgType = 'success';
    }
}

$filterType = $_GET['type'] ?? '';
$filterLang = $_GET['lang'] ?? '';
$search     = trim($_GET['q'] ?? '');
$editId     = (int)($_GET['edit'] ?? 0);
$page       = max(1, (int)($_GET['pg'] ?? 1));
$pp         = 24;

$where = ['1=1']; $params = [];
if ($filterType) { $where[] = 'type=?'; $params[] = $filterType; }
if ($filterLang) { $where[] = 'language=?'; $params[] = $filterLang; }
if ($search)     { $where[] = '(title LIKE ? OR description LIKE ? OR tags LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s]); }

$total = (int)dbVal("SELECT COUNT(*) FROM crm_marketing_materials WHERE ".implode(' AND ',$where), $params);
$items = dbRows("SELECT * FROM crm_marketing_materials WHERE ".implode(' AND ',$where)." ORDER BY created_at DESC LIMIT $pp OFFSET ".(($page-1)*$pp), $params);
$pages = max(1, ceil($total/$pp));

$editItem = $editId ? dbRow("SELECT * FROM crm_marketing_materials WHERE id=?", [$editId]) : null;

$typeStats = dbRows("SELECT type, COUNT(*) AS cnt FROM crm_marketing_materials GROUP BY type");
$typeMap = []; foreach($typeStats as $ts) $typeMap[$ts->type] = $ts->cnt;

$pageTitle = 'Marketing Library'; $pageSection = 'marketing_library';
ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-photo-film"></i>Marketing Materials Library</h1>
    <div style="font-size:13px;color:var(--fg2)"><?= $total ?> materials · IBs browse and use these in their campaigns</div>
  </div>
  <a href="?edit=0" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Material</a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-2" style="gap:16px">

<!-- Left: Filter + Grid -->
<div style="grid-column:1/3">

<!-- Type Filters -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
  <a href="?q=<?= urlencode($search) ?>&lang=<?= urlencode($filterLang) ?>" style="padding:6px 14px;border-radius:20px;border:1.5px solid <?= !$filterType?'var(--acc)':'var(--bor)' ?>;background:<?= !$filterType?'var(--acc-g)':'transparent' ?>;color:<?= !$filterType?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600">All (<?= $total ?>)</a>
  <?php foreach($TYPES as $tv=>$tl): $cnt=$typeMap[$tv]??0; ?>
  <a href="?type=<?= $tv ?>&q=<?= urlencode($search) ?>&lang=<?= urlencode($filterLang) ?>" style="padding:6px 14px;border-radius:20px;border:1.5px solid <?= $filterType===$tv?'var(--acc)':'var(--bor)' ?>;background:<?= $filterType===$tv?'var(--acc-g)':'transparent' ?>;color:<?= $filterType===$tv?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600"><?= $tl ?> (<?= $cnt ?>)</a>
  <?php endforeach; ?>
</div>

<!-- Search + Language filter -->
<div class="filter-bar" style="margin-bottom:14px">
<form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="hidden" name="type" value="<?= e($filterType) ?>">
  <input type="text" name="q" class="form-control" placeholder="Search title, tags…" value="<?= e($search) ?>" style="min-width:200px">
  <select name="lang" class="form-control" style="width:130px">
    <option value="">All Languages</option>
    <?php foreach($LANGS as $lk=>$lv): ?>
    <option value="<?= $lk ?>" <?= $filterLang===$lk?'selected':'' ?>><?= $lv ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
  <?php if($search||$filterLang||$filterType): ?><a href="marketing_library.php" class="btn btn-outline">Clear</a><?php endif; ?>
</form>
</div>

<!-- Materials Grid -->
<?php if(!$items): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-photo-film"></i><p>No materials found.</p></div></div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px">
<?php foreach($items as $it):
  $typeColors = ['banner'=>'#3b82f6','logo'=>'#10b981','gif'=>'#f59e0b','video'=>'#ef4444','landing_page'=>'#8b5cf6','other'=>'#6b7280'];
  $col = $typeColors[$it->type] ?? 'var(--acc)';
  $isImg = in_array($it->type, ['banner','logo','gif']);
  $thumb = $it->thumbnail_url ?: ($isImg ? $it->file_url : '');
?>
<div class="card" style="margin-bottom:0;overflow:hidden;position:relative">
  <?php if(!$it->is_active): ?>
  <div style="position:absolute;top:8px;right:8px;background:rgba(239,68,68,.9);color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:10px;z-index:2">INACTIVE</div>
  <?php endif; ?>
  <!-- Thumbnail -->
  <div style="background:var(--inp);height:130px;display:flex;align-items:center;justify-content:center;overflow:hidden;position:relative">
    <?php if($thumb): ?>
    <img src="<?= e($thumb) ?>" alt="<?= e($it->title) ?>" loading="lazy" style="max-width:100%;max-height:130px;object-fit:contain">
    <?php else: ?>
    <i class="fa-solid <?= $it->type==='video'?'fa-video':($it->type==='landing_page'?'fa-globe':'fa-image') ?>" style="font-size:40px;color:var(--fg2);opacity:.3"></i>
    <?php endif; ?>
    <div style="position:absolute;bottom:6px;left:6px">
      <span style="background:<?= $col ?>;color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:8px"><?= strtoupper($it->type) ?></span>
      <?php if($it->language !== 'en'): ?>
      <span style="background:rgba(0,0,0,.5);color:#fff;font-size:10px;padding:2px 8px;border-radius:8px;margin-left:3px"><?= strtoupper($it->language) ?></span>
      <?php endif; ?>
    </div>
  </div>
  <div style="padding:10px 12px">
    <div style="font-weight:700;font-size:13px;margin-bottom:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" title="<?= e($it->title) ?>"><?= e($it->title) ?></div>
    <?php if($it->width&&$it->height): ?><div style="font-size:11px;color:var(--fg2)"><?= $it->width ?>×<?= $it->height ?>px</div><?php endif; ?>
    <div style="font-size:11px;color:var(--fg2);margin-top:2px"><i class="fa-solid fa-download" style="font-size:9px"></i> <?= $it->downloads ?> · <i class="fa-solid fa-eye" style="font-size:9px"></i> <?= $it->views ?></div>
    <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
      <a href="<?= e($it->file_url) ?>" target="_blank" class="btn btn-xs btn-primary"><i class="fa-solid fa-eye"></i></a>
      <a href="?edit=<?= $it->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></a>
      <form method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $it->id ?>">
        <button type="submit" class="btn btn-xs btn-outline" title="Toggle active"><i class="fa-solid fa-<?= $it->is_active?'pause':'play' ?>"></i></button>
      </form>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $it->id ?>">
        <button type="submit" class="btn btn-xs" style="background:rgba(239,68,68,.1);color:#ef4444;border-color:rgba(239,68,68,.2)"><i class="fa-solid fa-trash"></i></button>
      </form>
    </div>
  </div>
</div>
<?php endforeach; ?>
</div>
<?php if($pages>1): ?>
<div class="pg" style="margin-top:14px"><div class="pg-btns">
  <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
  <a href="?<?= http_build_query(array_merge($_GET,['pg'=>$i])) ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?=$i?></a>
  <?php endfor; ?>
</div></div>
<?php endif; ?>
<?php endif; ?>
</div><!-- /grid col -->
</div><!-- /grid -->

<!-- Add/Edit Modal -->
<?php if(isset($_GET['edit'])): ?>
<div style="position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:10000;display:flex;align-items:center;justify-content:center;padding:16px" onclick="if(event.target===this)window.location='marketing_library.php'">
<div style="background:var(--card);border-radius:14px;width:100%;max-width:560px;max-height:90vh;overflow-y:auto;box-shadow:0 16px 60px rgba(0,0,0,.4)">
  <div style="padding:18px 22px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between">
    <div style="font-size:16px;font-weight:700"><?= $editItem?'Edit Material':'Add New Material' ?></div>
    <a href="marketing_library.php" style="color:var(--fg2);font-size:20px;text-decoration:none">&times;</a>
  </div>
  <form method="post" style="padding:20px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $editItem?$editItem->id:0 ?>">
    <div class="form-group">
      <label class="form-label">Type *</label>
      <select name="type" class="form-control" required>
        <?php foreach($TYPES as $tv=>$tl): ?>
        <option value="<?= $tv ?>" <?= $editItem&&$editItem->type===$tv?'selected':'' ?>><?= $tl ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label class="form-label">Title *</label><input type="text" name="title" class="form-control" required maxlength="200" value="<?= e($editItem->title??'') ?>"></div>
    <div class="form-group"><label class="form-label">Description</label><textarea name="description" class="form-control" rows="2"><?= e($editItem->description??'') ?></textarea></div>
    <div class="form-group"><label class="form-label">File URL * <small style="color:var(--fg2)">(direct link to image/video/PDF)</small></label><input type="url" name="file_url" class="form-control" required value="<?= e($editItem->file_url??'') ?>" placeholder="https://cdn.yourdomain.com/banner.png"></div>
    <div class="form-group"><label class="form-label">Thumbnail URL <small style="color:var(--fg2)">(optional, for preview)</small></label><input type="url" name="thumbnail_url" class="form-control" value="<?= e($editItem->thumbnail_url??'') ?>"></div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Language</label>
        <select name="language" class="form-control">
          <?php foreach($LANGS as $lk=>$lv): ?>
          <option value="<?= $lk ?>" <?= ($editItem?$editItem->language:$lk)===$lk?'selected':'' ?>><?= $lv ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label class="form-label">Width px</label><input type="number" name="width" class="form-control" min="0" value="<?= $editItem->width??'' ?>"></div>
      <div class="form-group"><label class="form-label">Height px</label><input type="number" name="height" class="form-control" min="0" value="<?= $editItem->height??'' ?>"></div>
    </div>
    <div class="form-group"><label class="form-label">Tags <small style="color:var(--fg2)">(comma-separated)</small></label><input type="text" name="tags" class="form-control" value="<?= e($editItem->tags??'') ?>" placeholder="forex, promo, dark-bg"></div>
    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-bottom:18px">
      <input type="checkbox" name="is_active" <?= (!$editItem||$editItem->is_active)?'checked':'' ?> style="accent-color:var(--acc)">
      <span style="font-size:13px">Active (visible to IBs)</span>
    </label>
    <div style="display:flex;gap:10px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save</button>
      <a href="marketing_library.php" class="btn btn-outline">Cancel</a>
    </div>
  </form>
</div>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
