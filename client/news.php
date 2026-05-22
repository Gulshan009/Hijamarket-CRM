<?php
/**
 * Client Portal — News Feed
 * Aggregates Forex news from RSS sources with 30-min caching.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// ── RSS Feed Sources ──────────────────────────────────────────────────────────
$feeds = [
    ['name' => 'ForexFactory',   'url' => 'https://www.forexfactory.com/news?folder=today&type=rss'],
    ['name' => 'Investing.com',  'url' => 'https://www.investing.com/rss/news.rss'],
    ['name' => 'FXStreet',       'url' => 'https://www.fxstreet.com/rss/news'],
    ['name' => 'DailyFX',        'url' => 'https://www.dailyfx.com/feeds/all'],
    ['name' => 'MarketWatch FX', 'url' => 'https://feeds.content.dowjones.io/public/rss/mw_marketpulse'],
];

$cacheKey  = 'crm_news_feed_'.date('Y-m-d_H').floor((int)date('i')/30);
$cacheFile = sys_get_temp_dir().'/'.$cacheKey.'.json';
$articles  = [];

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 1800) {
    $articles = json_decode(file_get_contents($cacheFile), true) ?: [];
} else {
    $ctx = stream_context_create(['http' => [
        'timeout'     => 5,
        'user_agent'  => 'Mozilla/5.0 (compatible; ForexCRM/1.0)',
        'ignore_errors' => true,
    ]]);
    foreach($feeds as $feed) {
        $raw = @file_get_contents($feed['url'], false, $ctx);
        if (!$raw) continue;
        try {
            $xml = @simplexml_load_string($raw);
            if (!$xml) continue;
            $items = $xml->channel->item ?? $xml->item ?? [];
            foreach($items as $item) {
                $title = html_entity_decode(strip_tags((string)$item->title), ENT_QUOTES);
                $link  = (string)$item->link;
                $desc  = html_entity_decode(strip_tags((string)($item->description ?? $item->summary ?? '')), ENT_QUOTES);
                $date  = (string)($item->pubDate ?? $item->published ?? '');
                $ts    = $date ? strtotime($date) : time();
                if (!$title || !$link) continue;
                $articles[] = [
                    'title'   => mb_strimwidth($title, 0, 200),
                    'link'    => $link,
                    'desc'    => mb_strimwidth($desc, 0, 300),
                    'date'    => $ts,
                    'source'  => $feed['name'],
                ];
            }
        } catch(\Throwable $e) { continue; }
    }
    // Sort by date desc, deduplicate by title
    usort($articles, fn($a,$b) => $b['date'] - $a['date']);
    $seen = []; $unique = [];
    foreach($articles as $a) {
        $key = md5(strtolower($a['title']));
        if (!isset($seen[$key])) { $seen[$key]=1; $unique[] = $a; }
    }
    $articles = array_slice($unique, 0, 100);
    @file_put_contents($cacheFile, json_encode($articles));
}

$search  = trim($_GET['q'] ?? '');
$source  = trim($_GET['src'] ?? '');
$page    = max(1, (int)($_GET['pg'] ?? 1));
$pp      = 20;

// Filter
$filtered = array_filter($articles, function($a) use($search, $source) {
    if ($search && stripos($a['title'].$a['desc'], $search) === false) return false;
    if ($source && $a['source'] !== $source) return false;
    return true;
});
$filtered  = array_values($filtered);
$total     = count($filtered);
$paged     = array_slice($filtered, ($page-1)*$pp, $pp);
$pages     = max(1, ceil($total/$pp));
$sources   = array_unique(array_column($articles, 'source'));

$pageTitle = 'Forex News'; $pageSection = 'news';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-newspaper"></i>Forex News</h1>
    <div style="font-size:13px;color:var(--fg2)">Live market news from <?= count($sources) ?> sources · Updated every 30 minutes</div>
  </div>
  <a href="economic_calendar.php" class="btn btn-outline"><i class="fa-solid fa-calendar-days"></i> Economic Calendar</a>
</div>

<!-- Source + Search filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:8px">
<form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
  <input type="text" name="q" class="form-control" placeholder="Search news…" value="<?= e($search) ?>" style="min-width:200px">
  <select name="src" class="form-control" style="width:160px">
    <option value="">All Sources</option>
    <?php foreach($sources as $s): ?>
    <option value="<?= e($s) ?>" <?= $source===$s?'selected':'' ?>><?= e($s) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
  <?php if($search||$source): ?><a href="news.php" class="btn btn-outline">Clear</a><?php endif; ?>
</form>
</div>

<?php if(!$paged): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-newspaper"></i>
  <p><?= $articles ? 'No news matches your filter.' : 'News feed unavailable — check back shortly.' ?></p>
</div></div>
<?php else: ?>

<div class="card">
<?php foreach($paged as $i=>$art):
  $isOld = (time() - $art['date']) > 86400 * 2;
  $ageLabel = time()-$art['date'] < 3600 ? round((time()-$art['date'])/60).'m ago' :
              (time()-$art['date'] < 86400 ? round((time()-$art['date'])/3600).'h ago' :
              date('d M', $art['date']));
  $srcColors = ['ForexFactory'=>'#3b82f6','FXStreet'=>'#10b981','DailyFX'=>'#f59e0b','Investing.com'=>'#ef4444','MarketWatch FX'=>'#8b5cf6'];
  $srcCol = $srcColors[$art['source']] ?? '#6b7280';
?>
<a href="<?= e($art['link']) ?>" target="_blank" rel="noopener noreferrer"
   style="display:flex;gap:14px;padding:14px 18px;border-bottom:<?= $i<count($paged)-1?'1px solid var(--bor)':'none' ?>;text-decoration:none;transition:.15s"
   onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='transparent'">
  <div style="width:4px;border-radius:4px;flex-shrink:0;background:<?= $srcCol ?>"></div>
  <div style="flex:1;min-width:0">
    <div style="font-weight:700;font-size:13.5px;color:var(--fg);margin-bottom:4px;line-height:1.4"><?= e($art['title']) ?></div>
    <?php if($art['desc']): ?><div style="font-size:12px;color:var(--fg2);line-height:1.5;margin-bottom:6px"><?= e(mb_strimwidth($art['desc'],0,180,'…')) ?></div><?php endif; ?>
    <div style="display:flex;align-items:center;gap:10px;font-size:11px">
      <span style="background:<?= $srcCol ?>22;color:<?= $srcCol ?>;padding:2px 8px;border-radius:8px;font-weight:700"><?= e($art['source']) ?></span>
      <span style="color:var(--fg2)"><?= $ageLabel ?></span>
      <?php if($isOld): ?><span style="color:var(--fg2);opacity:.6"><?= date('d M Y', $art['date']) ?></span><?php endif; ?>
    </div>
  </div>
  <i class="fa-solid fa-external-link-alt" style="color:var(--fg2);font-size:11px;flex-shrink:0;margin-top:4px"></i>
</a>
<?php endforeach; ?>
</div>

<?php if($pages>1): ?>
<div class="pg" style="margin-top:12px">
  <div class="pg-info"><?= $total ?> articles · Page <?= $page ?>/<?= $pages ?></div>
  <div class="pg-btns">
    <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['pg'=>$i])) ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?=$i?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
