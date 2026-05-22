<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// Reuse client calendar logic — include shared render
$pageTitle = 'Economic Calendar'; $pageSection = 'economic_calendar';

// ── Fetch & cache ─────────────────────────────────────────────────────────
$cacheFile = sys_get_temp_dir().'/crm_ecocal_'.date('Y-m-d_H').'.json';
$events = [];
$apiOk  = false;

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
    $events = json_decode(file_get_contents($cacheFile), true) ?: [];
    $apiOk = true;
} else {
    $ctx = stream_context_create(['http'=>['timeout'=>5,'user_agent'=>'Mozilla/5.0']]);
    $raw = @file_get_contents('https://nfs.faireconomy.media/ff_calendar_thisweek.json', false, $ctx);
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && count($decoded) > 0) {
            $events = $decoded;
            @file_put_contents($cacheFile, $raw);
            $apiOk = true;
        }
    }
}

$impactColors = ['High'=>'#ef4444','Medium'=>'#f59e0b','Low'=>'#6b7280'];
$impactIcons  = ['High'=>'fa-circle-exclamation','Medium'=>'fa-circle','Low'=>'fa-circle-minus'];
$countryFlags = [
    'USD'=>'🇺🇸','EUR'=>'🇪🇺','GBP'=>'🇬🇧','JPY'=>'🇯🇵','CHF'=>'🇨🇭','AUD'=>'🇦🇺','NZD'=>'🇳🇿',
    'CAD'=>'🇨🇦','CNY'=>'🇨🇳','HKD'=>'🇭🇰','SGD'=>'🇸🇬','INR'=>'🇮🇳','ZAR'=>'🇿🇦','BRL'=>'🇧🇷',
    'MXN'=>'🇲🇽','TRY'=>'🇹🇷','ALL'=>'🌍',
];

$normalized = [];
foreach($events as $ev) {
    $currency = strtoupper($ev['country'] ?? $ev['currency'] ?? 'ALL');
    $impact   = ucfirst(strtolower($ev['impact'] ?? 'Low'));
    if (!isset($impactColors[$impact])) $impact = 'Low';
    $normalized[] = [
        'title'    => $ev['title'] ?? $ev['name'] ?? 'Event',
        'currency' => $currency,
        'flag'     => $countryFlags[$currency] ?? '🌍',
        'impact'   => $impact,
        'date'     => $ev['date'] ?? '',
        'time'     => $ev['time'] ?? '',
        'actual'   => $ev['actual'] ?? '',
        'forecast' => $ev['forecast'] ?? '',
        'previous' => $ev['previous'] ?? '',
    ];
}
usort($normalized, fn($a,$b) => strcmp($a['date'].$a['time'], $b['date'].$b['time']));
$byDate = [];
foreach($normalized as $ev) {
    if(!$ev['date']) continue;
    $byDate[$ev['date']][] = $ev;
}

$filterImpact   = $_GET['impact']   ?? '';
$filterCurrency = $_GET['currency'] ?? '';

ob_start();
// Output same UI as client version
include __DIR__.'/../client/economic_calendar.php';
// Actually just call the page directly — but since it requires client auth, let's inline the render

// Reset ob and render directly
ob_end_clean();
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-calendar-days"></i>Economic Calendar</h1>
    <div style="font-size:13px;color:var(--fg2)">This week's key economic events — impact on Forex, Indices & Commodities</div>
  </div>
  <div><?php if($apiOk): ?><span style="background:rgba(16,185,129,.1);color:#10b981;padding:4px 12px;border-radius:8px;font-size:12px;font-weight:600"><i class="fa-solid fa-check"></i> Live data</span><?php else: ?><span style="background:rgba(239,68,68,.1);color:#ef4444;padding:4px 12px;border-radius:8px;font-size:12px;font-weight:600"><i class="fa-solid fa-triangle-exclamation"></i> Unavailable</span><?php endif; ?></div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:14px;padding:14px 16px">
  <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <span style="font-size:12px;font-weight:700;color:var(--fg2)">IMPACT:</span>
    <?php foreach($impactColors as $lvl=>$col): ?>
    <a href="?impact=<?= $lvl ?>&currency=<?= urlencode($filterCurrency) ?>" style="display:flex;align-items:center;gap:5px;text-decoration:none;padding:4px 12px;border-radius:20px;border:1.5px solid <?= $filterImpact===$lvl?$col:'var(--bor)' ?>;background:<?= $filterImpact===$lvl?$col.'22':'transparent' ?>;color:<?= $filterImpact===$lvl?$col:'var(--fg)' ?>;font-size:12.5px;font-weight:600">
      <i class="fa-solid <?= $impactIcons[$lvl] ?>" style="color:<?= $col ?>"></i> <?= $lvl ?>
    </a>
    <?php endforeach; ?>
    <span style="color:var(--bor)">|</span>
    <?php foreach(['USD','EUR','GBP','JPY','CHF','AUD','CAD','NZD'] as $cur): ?>
    <a href="?impact=<?= urlencode($filterImpact) ?>&currency=<?= $cur ?>" style="text-decoration:none;padding:4px 10px;border-radius:20px;border:1.5px solid <?= $filterCurrency===$cur?'var(--acc)':'var(--bor)' ?>;background:<?= $filterCurrency===$cur?'var(--acc-g)':'transparent' ?>;color:<?= $filterCurrency===$cur?'var(--acc)':'var(--fg)' ?>;font-size:12px;font-weight:700">
      <?= $countryFlags[$cur]??'' ?> <?= $cur ?>
    </a>
    <?php endforeach; ?>
    <?php if($filterImpact||$filterCurrency): ?>
    <a href="economic_calendar.php" class="btn btn-sm btn-outline" style="margin-left:auto"><i class="fa-solid fa-xmark"></i> Clear</a>
    <?php endif; ?>
  </div>
</div>

<?php if(!$byDate): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-calendar-xmark"></i><p><?= $apiOk?'No events match filters.':'Calendar data unavailable.' ?></p></div></div>
<?php else: ?>
<?php foreach($byDate as $date => $dayEvents):
  $filtered = array_filter($dayEvents, function($ev) use($filterImpact,$filterCurrency){
    if($filterImpact && $ev['impact'] !== $filterImpact) return false;
    if($filterCurrency && $ev['currency'] !== $filterCurrency) return false;
    return true;
  });
  if(!$filtered) continue;
  $isToday = $date === date('Y-m-d');
?>
<div style="margin-bottom:14px">
  <div style="font-size:13px;font-weight:700;color:var(--fg2);margin-bottom:8px;display:flex;align-items:center;gap:10px">
    <?= date('l, F j, Y', strtotime($date)) ?>
    <?php if($isToday): ?><span style="background:var(--acc);color:#fff;font-size:11px;padding:2px 10px;border-radius:10px">TODAY</span><?php endif; ?>
  </div>
  <div class="card" style="overflow:hidden"><div class="table-wrap" style="margin:0">
  <table class="data-table" style="margin:0"><thead><tr>
    <th style="width:90px">Time</th><th style="width:80px">Currency</th><th style="width:80px">Impact</th>
    <th>Event</th><th style="width:90px;text-align:center">Actual</th>
    <th style="width:90px;text-align:center">Forecast</th><th style="width:90px;text-align:center">Previous</th>
  </tr></thead><tbody>
  <?php foreach($filtered as $ev):
    $col = $impactColors[$ev['impact']]; $ico = $impactIcons[$ev['impact']];
    $actualStyle='';
    if($ev['actual']!==''&&$ev['forecast']!==''){
      $a=(float)preg_replace('/[^0-9.\-]/','',  $ev['actual']);
      $f=(float)preg_replace('/[^0-9.\-]//','',$ev['forecast']);
      $actualStyle=$a>$f?'color:#10b981;font-weight:700':($a<$f?'color:#ef4444;font-weight:700':'');
    }
  ?>
  <tr style="border-left:3px solid <?= $col ?>">
    <td style="font-size:12px;font-weight:600;font-family:monospace;color:var(--fg2)"><?= $ev['time']?e($ev['time']):'<span style="opacity:.4">All Day</span>' ?></td>
    <td><span style="font-size:15px"><?= $ev['flag'] ?></span><span style="font-size:12px;font-weight:700;margin-left:4px"><?= e($ev['currency']) ?></span></td>
    <td><span style="color:<?= $col ?>;font-size:11px;font-weight:700"><i class="fa-solid <?= $ico ?>"></i> <?= $ev['impact'] ?></span></td>
    <td style="font-weight:600;font-size:13px"><?= e($ev['title']) ?></td>
    <td style="text-align:center;font-size:12px<?= $actualStyle?';'.$actualStyle:'' ?>"><?= $ev['actual']!==''?e($ev['actual']):'<span style="opacity:.3">—</span>' ?></td>
    <td style="text-align:center;font-size:12px;color:var(--fg2)"><?= $ev['forecast']!==''?e($ev['forecast']):'<span style="opacity:.3">—</span>' ?></td>
    <td style="text-align:center;font-size:12px;color:var(--fg2)"><?= $ev['previous']!==''?e($ev['previous']):'<span style="opacity:.3">—</span>' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div></div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
