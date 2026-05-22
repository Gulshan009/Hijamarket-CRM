<?php
/**
 * IB Portal — Marketing Materials Library
 * Browse, preview, download, and attach referral links to materials.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$TYPES = ['banner'=>'Banners','logo'=>'Logos','gif'=>'GIFs','video'=>'Videos','landing_page'=>'Landing Pages','other'=>'Other'];
$LANGS = ['en'=>'English','ar'=>'Arabic','zh'=>'Chinese','es'=>'Spanish','fr'=>'French','ru'=>'Russian','pt'=>'Portuguese','tr'=>'Turkish'];

$filterType = $_GET['type'] ?? '';
$filterLang = $_GET['lang'] ?? '';
$search     = trim($_GET['q'] ?? '');
$page       = max(1, (int)($_GET['pg'] ?? 1));
$pp         = 18;

$where = ['is_active=1']; $params = [];
if ($filterType) { $where[] = 'type=?'; $params[] = $filterType; }
if ($filterLang) { $where[] = 'language=?'; $params[] = $filterLang; }
if ($search) { $where[] = '(title LIKE ? OR tags LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s]); }

$total = (int)dbVal("SELECT COUNT(*) FROM crm_marketing_materials WHERE ".implode(' AND ',$where), $params);
$items = dbRows("SELECT * FROM crm_marketing_materials WHERE ".implode(' AND ',$where)." ORDER BY created_at DESC LIMIT $pp OFFSET ".(($page-1)*$pp), $params);
$pages = max(1, ceil($total/$pp));

// Track view
if (isset($_GET['view_id'])) {
    dbAffect("UPDATE crm_marketing_materials SET views=views+1 WHERE id=?", [(int)$_GET['view_id']]);
}

// Default referral link with UTM
$refUrl = USER_URL.'/register?ref='.urlencode($ib->referral_code).'&utm_source=ib&utm_medium=marketing&utm_campaign='.urlencode($ib->referral_code);

$typeStats = dbRows("SELECT type, COUNT(*) AS cnt FROM crm_marketing_materials WHERE is_active=1 GROUP BY type");
$typeMap = []; foreach($typeStats as $ts) $typeMap[$ts->type] = $ts->cnt;

$pageTitle = 'Marketing Materials'; $pageSection = 'materials';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-photo-film"></i>Marketing Materials Library</h1>
    <div style="font-size:13px;color:var(--fg2)"><?= $total ?> ready-to-use assets — click any to preview and add your referral link</div>
  </div>
</div>

<!-- Your referral link bar -->
<div class="card" style="margin-bottom:14px;padding:14px 16px">
  <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <span style="font-size:12px;font-weight:700;color:var(--fg2)"><i class="fa-solid fa-link"></i> YOUR LINK:</span>
    <input type="text" id="my-ref-url" value="<?= e($refUrl) ?>" readonly class="form-control" style="flex:1;min-width:200px;font-size:12px;font-family:monospace;height:32px">
    <button onclick="copyText('my-ref-url',this)" class="btn btn-primary" style="height:32px;font-size:12px;padding:0 14px"><i class="fa-solid fa-copy"></i> Copy</button>
    <a href="referral_links.php" class="btn btn-outline" style="height:32px;font-size:12px;padding:0 14px"><i class="fa-solid fa-diagram-project"></i> Custom Links</a>
  </div>
</div>

<!-- Type filter tabs -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
  <a href="?q=<?= urlencode($search) ?>&lang=<?= urlencode($filterLang) ?>" style="padding:6px 14px;border-radius:20px;border:1.5px solid <?= !$filterType?'var(--acc)':'var(--bor)' ?>;background:<?= !$filterType?'var(--acc-g)':'transparent' ?>;color:<?= !$filterType?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600">All (<?= $total ?>)</a>
  <?php foreach($TYPES as $tv=>$tl): $cnt=$typeMap[$tv]??0; if(!$cnt) continue; ?>
  <a href="?type=<?= $tv ?>&q=<?= urlencode($search) ?>&lang=<?= urlencode($filterLang) ?>" style="padding:6px 14px;border-radius:20px;border:1.5px solid <?= $filterType===$tv?'var(--acc)':'var(--bor)' ?>;background:<?= $filterType===$tv?'var(--acc-g)':'transparent' ?>;color:<?= $filterType===$tv?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600"><?= $tl ?> (<?= $cnt ?>)</a>
  <?php endforeach; ?>
</div>

<!-- Search + Language -->
<div class="filter-bar" style="margin-bottom:14px">
<form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="hidden" name="type" value="<?= e($filterType) ?>">
  <input type="text" name="q" class="form-control" placeholder="Search materials…" value="<?= e($search) ?>" style="min-width:200px">
  <select name="lang" class="form-control" style="width:130px">
    <option value="">All Languages</option>
    <?php foreach($LANGS as $lk=>$lv): ?>
    <option value="<?= $lk ?>" <?= $filterLang===$lk?'selected':'' ?>><?= $lv ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
  <?php if($search||$filterLang): ?><a href="materials.php" class="btn btn-outline">Clear</a><?php endif; ?>
</form>
</div>

<?php if(!$items): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-photo-film"></i><p>No materials available yet. Check back soon.</p></div></div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px">
<?php foreach($items as $it):
  $typeColors = ['banner'=>'#3b82f6','logo'=>'#10b981','gif'=>'#f59e0b','video'=>'#ef4444','landing_page'=>'#8b5cf6','other'=>'#6b7280'];
  $col = $typeColors[$it->type] ?? 'var(--acc)';
  $thumb = $it->thumbnail_url ?: (in_array($it->type,['banner','logo','gif'])?$it->file_url:'');
  $refWithMat = $refUrl.'&utm_content=material_'.$it->id;
?>
<div class="card" style="margin-bottom:0;overflow:hidden">
  <!-- Preview area -->
  <div style="background:var(--inp);height:140px;display:flex;align-items:center;justify-content:center;overflow:hidden;cursor:pointer;position:relative" onclick="previewMaterial(<?= $it->id ?>,<?= json_encode($it->file_url) ?>,<?= json_encode($it->type) ?>)">
    <?php if($thumb): ?>
    <img src="<?= e($thumb) ?>" alt="<?= e($it->title) ?>" loading="lazy" style="max-width:100%;max-height:140px;object-fit:contain">
    <?php else: ?>
    <i class="fa-solid <?= $it->type==='video'?'fa-video fa-2x':($it->type==='landing_page'?'fa-globe fa-2x':'fa-image fa-2x') ?>" style="color:var(--fg2);opacity:.4"></i>
    <?php endif; ?>
    <div style="position:absolute;inset:0;background:rgba(0,0,0,0);transition:.2s;display:flex;align-items:center;justify-content:center" class="preview-overlay">
      <span style="background:rgba(0,0,0,.7);color:#fff;padding:6px 14px;border-radius:20px;font-size:12px;font-weight:600;opacity:0;transition:.2s" class="preview-label"><i class="fa-solid fa-eye"></i> Preview</span>
    </div>
    <div style="position:absolute;bottom:6px;left:6px">
      <span style="background:<?= $col ?>;color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:8px"><?= strtoupper($it->type) ?></span>
      <?php if($it->language !== 'en'): ?><span style="background:rgba(0,0,0,.5);color:#fff;font-size:10px;padding:2px 6px;border-radius:8px;margin-left:3px"><?= strtoupper($it->language) ?></span><?php endif; ?>
    </div>
  </div>
  <div style="padding:10px 12px">
    <div style="font-weight:700;font-size:13px;margin-bottom:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($it->title) ?></div>
    <?php if($it->width&&$it->height): ?><div style="font-size:11px;color:var(--fg2)"><?= $it->width ?>×<?= $it->height ?>px</div><?php endif; ?>
    <!-- Referral link + download -->
    <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
      <button onclick="copyWithRef(<?= json_encode($refWithMat) ?>,this)" class="btn btn-xs btn-primary" title="Copy with your referral link"><i class="fa-solid fa-copy"></i> Link+Ref</button>
      <a href="<?= e($it->file_url) ?>" download target="_blank" class="btn btn-xs btn-outline" onclick="trackDownload(<?= $it->id ?>)" title="Download"><i class="fa-solid fa-download"></i></a>
      <a href="<?= e($it->file_url) ?>" target="_blank" class="btn btn-xs btn-outline" onclick="trackView(<?= $it->id ?>)" title="Open"><i class="fa-solid fa-external-link-alt"></i></a>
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

<!-- Preview Modal -->
<div id="mat-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:10000;align-items:center;justify-content:center;padding:16px">
  <div style="background:var(--card);border-radius:14px;max-width:800px;width:100%;max-height:90vh;overflow:auto;padding:20px;position:relative">
    <button onclick="document.getElementById('mat-modal').style.display='none'" style="position:absolute;top:12px;right:12px;background:none;border:none;font-size:22px;color:var(--fg2);cursor:pointer">&times;</button>
    <div id="mat-modal-content" style="text-align:center"></div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function copyText(id, btn) {
  var val = document.getElementById(id).value;
  navigator.clipboard.writeText(val).then(function(){
    var o=btn.innerHTML; btn.innerHTML='<i class="fa-solid fa-check"></i> Copied!';
    setTimeout(function(){btn.innerHTML=o;},2000);
  });
}
function copyWithRef(url, btn) {
  navigator.clipboard.writeText(url).then(function(){
    var o=btn.innerHTML; btn.innerHTML='<i class="fa-solid fa-check"></i> Copied!';
    setTimeout(function(){btn.innerHTML=o;},2000);
  });
}
function trackDownload(id) {
  fetch('?view_id='+id);
}
function trackView(id) {
  fetch('?view_id='+id);
}
function previewMaterial(id, url, type) {
  var modal = document.getElementById('mat-modal');
  var cont  = document.getElementById('mat-modal-content');
  if (type === 'video') {
    cont.innerHTML = '<video src="'+url+'" controls style="max-width:100%;max-height:60vh;border-radius:8px"></video>';
  } else if (type === 'landing_page') {
    cont.innerHTML = '<a href="'+url+'" target="_blank" class="btn btn-primary"><i class="fa-solid fa-external-link-alt"></i> Open Landing Page</a>';
  } else {
    cont.innerHTML = '<img src="'+url+'" style="max-width:100%;max-height:65vh;border-radius:8px;box-shadow:0 4px 24px rgba(0,0,0,.2)">';
  }
  modal.style.display = 'flex';
  trackView(id);
}
document.getElementById('mat-modal').addEventListener('click', function(e){
  if(e.target===this) this.style.display='none';
});

// Hover effect on preview overlays
document.querySelectorAll('.preview-overlay').forEach(function(el){
  el.parentElement.addEventListener('mouseenter', function(){
    el.style.background = 'rgba(0,0,0,.3)';
    el.querySelector('.preview-label').style.opacity = '1';
  });
  el.parentElement.addEventListener('mouseleave', function(){
    el.style.background = 'rgba(0,0,0,0)';
    el.querySelector('.preview-label').style.opacity = '0';
  });
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
