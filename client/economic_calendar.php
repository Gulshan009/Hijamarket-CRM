<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// ── Fetch economic events from public API (cached 1 hour) ─────────────────
$cacheFile = sys_get_temp_dir().'/crm_ecocal_'.date('Y-m-d_H').'.json';
$events = [];
$apiOk = false;

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
    $events = json_decode(file_get_contents($cacheFile), true) ?: [];
    $apiOk = true;
} else {
    // Use Investing.com / TradingEconomics public endpoint or build from our own seed
    // Primary: use the free Forex Factory JSON calendar
    $urls = [
        'https://nfs.faireconomy.media/ff_calendar_thisweek.json',
    ];
    foreach($urls as $url) {
        $ctx = stream_context_create(['http'=>['timeout'=>5,'user_agent'=>'Mozilla/5.0']]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && count($decoded) > 0) {
                $events = $decoded;
                @file_put_contents($cacheFile, $raw);
                $apiOk = true;
                break;
            }
        }
    }
}

// Normalize events
$normalized = [];
$impactColors = ['High'=>'#ef4444','Medium'=>'#f59e0b','Low'=>'#6b7280'];
$impactIcons  = ['High'=>'fa-circle-exclamation','Medium'=>'fa-circle','Low'=>'fa-circle-minus'];
$countryFlags = [
    'USD'=>'🇺🇸','EUR'=>'🇪🇺','GBP'=>'🇬🇧','JPY'=>'🇯🇵','CHF'=>'🇨🇭','AUD'=>'🇦🇺','NZD'=>'🇳🇿',
    'CAD'=>'🇨🇦','CNY'=>'🇨🇳','CNH'=>'🇨🇳','HKD'=>'🇭🇰','SGD'=>'🇸🇬','INR'=>'🇮🇳','ZAR'=>'🇿🇦',
    'BRL'=>'🇧🇷','MXN'=>'🇲🇽','TRY'=>'🇹🇷','RUB'=>'🇷🇺','NOK'=>'🇳🇴','SEK'=>'🇸🇪','DKK'=>'🇩🇰',
    'ALL'=>'🌍',
];

foreach($events as $ev) {
    $currency = strtoupper($ev['country'] ?? $ev['currency'] ?? 'ALL');
    $impact   = ucfirst(strtolower($ev['impact'] ?? 'Low'));
    if (!isset($impactColors[$impact])) $impact = 'Low';
    $dateStr  = $ev['date'] ?? '';
    $timeStr  = $ev['time'] ?? '';
    $normalized[] = [
        'title'    => $ev['title'] ?? $ev['name'] ?? 'Event',
        'currency' => $currency,
        'flag'     => $countryFlags[$currency] ?? '🌍',
        'impact'   => $impact,
        'date'     => $dateStr,
        'time'     => $timeStr,
        'actual'   => $ev['actual'] ?? '',
        'forecast' => $ev['forecast'] ?? '',
        'previous' => $ev['previous'] ?? '',
    ];
}

// Sort by date/time
usort($normalized, fn($a,$b) => strcmp($a['date'].$a['time'], $b['date'].$b['time']));

// Group by date
$byDate = [];
foreach($normalized as $ev) {
    $date = $ev['date'];
    if (!$date) continue;
    $byDate[$date][] = $ev;
}

// Filter options
$filterImpact   = $_GET['impact']  ?? '';
$filterCurrency = $_GET['currency'] ?? '';

$pageTitle = 'Economic Calendar'; $pageSection = 'economic_calendar';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-calendar-days"></i>Economic Calendar</h1>
    <div style="font-size:13px;color:var(--fg2)">This week's key economic events — impact on Forex, Indices & Commodities</div>
  </div>
  <div style="display:flex;gap:10px;align-items:center">
    <?php if(!$apiOk): ?>
    <span style="background:rgba(239,68,68,.1);color:#ef4444;padding:4px 12px;border-radius:8px;font-size:12px;font-weight:600">
      <i class="fa-solid fa-triangle-exclamation"></i> Data unavailable
    </span>
    <?php else: ?>
    <span style="background:rgba(16,185,129,.1);color:#10b981;padding:4px 12px;border-radius:8px;font-size:12px;font-weight:600">
      <i class="fa-solid fa-check"></i> Live data
    </span>
    <?php endif; ?>
  </div>
</div>

<!-- Impact legend + filters -->
<div class="card" style="margin-bottom:14px;padding:14px 16px">
  <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
    <span style="font-size:12px;font-weight:700;color:var(--fg2)">IMPACT:</span>
    <?php foreach($impactColors as $lvl=>$col): ?>
    <a href="?impact=<?= $lvl ?>&currency=<?= urlencode($filterCurrency) ?>" style="display:flex;align-items:center;gap:5px;text-decoration:none;padding:4px 12px;border-radius:20px;border:1.5px solid <?= $filterImpact===$lvl?$col:'var(--bor)' ?>;background:<?= $filterImpact===$lvl?$col.'22':'transparent' ?>;color:<?= $filterImpact===$lvl?$col:'var(--fg)' ?>;font-size:12.5px;font-weight:600">
      <i class="fa-solid <?= $impactIcons[$lvl] ?>" style="color:<?= $col ?>"></i> <?= $lvl ?>
    </a>
    <?php endforeach; ?>
    <span style="color:var(--bor)">|</span>
    <span style="font-size:12px;font-weight:700;color:var(--fg2)">CURRENCY:</span>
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

<?php if(!$byDate && $apiOk): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-calendar-xmark"></i><p>No events match the current filters.</p></div></div>
<?php elseif(!$apiOk): ?>
<div class="card">
  <div style="padding:30px;text-align:center;color:var(--fg2)">
    <i class="fa-solid fa-globe" style="font-size:48px;margin-bottom:16px;color:var(--fg2)"></i>
    <div style="font-size:16px;font-weight:600;margin-bottom:8px">Economic Calendar Unavailable</div>
    <div style="font-size:13px">Unable to fetch live data from the calendar service. Please check back shortly.</div>
    <div style="margin-top:16px">
      <a href="economic_calendar.php" class="btn btn-outline"><i class="fa-solid fa-rotate-right"></i> Retry</a>
    </div>
  </div>
</div>
<?php else: ?>

<?php foreach($byDate as $date => $dayEvents):
  // Apply filters
  $filtered = array_filter($dayEvents, function($ev) use($filterImpact, $filterCurrency) {
    if ($filterImpact && $ev['impact'] !== $filterImpact) return false;
    if ($filterCurrency && $ev['currency'] !== $filterCurrency) return false;
    return true;
  });
  if (!$filtered) continue;
  $dateLabel = date('l, F j, Y', strtotime($date));
  $isToday = $date === date('Y-m-d');
?>
<div style="margin-bottom:16px">
  <div style="font-size:13px;font-weight:700;color:var(--fg2);margin-bottom:8px;display:flex;align-items:center;gap:10px">
    <span style="text-transform:uppercase;letter-spacing:.8px"><?= $dateLabel ?></span>
    <?php if($isToday): ?><span style="background:var(--acc);color:#fff;font-size:11px;padding:2px 10px;border-radius:10px">TODAY</span><?php endif; ?>
  </div>
  <div class="card" style="overflow:hidden">
    <div class="table-wrap" style="margin:0">
    <table class="data-table" style="margin:0">
    <thead><tr>
      <th style="width:90px">Time</th>
      <th style="width:80px">Currency</th>
      <th style="width:80px">Impact</th>
      <th>Event</th>
      <th style="width:90px;text-align:center">Actual</th>
      <th style="width:90px;text-align:center">Forecast</th>
      <th style="width:90px;text-align:center">Previous</th>
    </tr></thead>
    <tbody>
    <?php foreach($filtered as $ev):
      $col = $impactColors[$ev['impact']];
      $ico = $impactIcons[$ev['impact']];
      $actual = $ev['actual'];
      $forecast = $ev['forecast'];
      $previous = $ev['previous'];
      // Color actual vs forecast
      $actualStyle = '';
      if ($actual !== '' && $forecast !== '') {
          $actN = (float)preg_replace('/[^0-9.\-]/','',$actual);
          $frcN = (float)preg_replace('/[^0-9.\-]/','',$forecast);
          if ($actN > $frcN) $actualStyle = 'color:#10b981;font-weight:700';
          elseif ($actN < $frcN) $actualStyle = 'color:#ef4444;font-weight:700';
      }
    ?>
    <tr style="border-left:3px solid <?= $col ?>">
      <td style="font-size:12px;font-weight:600;color:var(--fg2);font-family:monospace">
        <?= $ev['time'] ? e($ev['time']) : '<span style="opacity:.4">All Day</span>' ?>
      </td>
      <td>
        <span style="font-size:16px;line-height:1"><?= $ev['flag'] ?></span>
        <span style="font-size:12px;font-weight:700;margin-left:4px"><?= e($ev['currency']) ?></span>
      </td>
      <td>
        <span style="color:<?= $col ?>;font-size:11px;font-weight:700;display:flex;align-items:center;gap:4px">
          <i class="fa-solid <?= $ico ?>"></i> <?= $ev['impact'] ?>
        </span>
      </td>
      <td style="font-weight:600;font-size:13px"><?= e($ev['title']) ?></td>
      <td style="text-align:center;font-size:12px <?= $actualStyle ? ';'.$actualStyle : '' ?>">
        <?= $actual !== '' ? e($actual) : '<span style="opacity:.3">—</span>' ?>
      </td>
      <td style="text-align:center;font-size:12px;color:var(--fg2)">
        <?= $forecast !== '' ? e($forecast) : '<span style="opacity:.3">—</span>' ?>
      </td>
      <td style="text-align:center;font-size:12px;color:var(--fg2)">
        <?= $previous !== '' ? e($previous) : '<span style="opacity:.3">—</span>' ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    </table>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
