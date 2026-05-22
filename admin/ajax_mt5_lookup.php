<?php
/**
 * CRM Admin — MT5 Data Lookup (AJAX + CSV / XLSX / PDF export)
 *
 * POST params:
 *   logins    — comma/space/newline-separated MT5 account numbers
 *   date_from — YYYY-MM-DD
 *   date_to   — YYYY-MM-DD
 *   format    — 'csv' | 'xlsx' | 'pdf'  (omit = JSON)
 *   download  — '1' alias for format=csv (backward-compat)
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('X-Content-Type-Options: nosniff');

if (isDemoMode()) {
    header('Content-Type: application/json');
    echo json_encode(['success'=>false,'error'=>'MT5 data lookup is not available in demo mode.']);
    exit;
}

// ── Input ─────────────────────────────────────────────────────────────────────
$rawLogins = $_REQUEST['logins']    ?? '';
$dateFrom  = $_REQUEST['date_from'] ?? date('Y-m-01');
$dateTo    = $_REQUEST['date_to']   ?? date('Y-m-d');
$theme     = strtolower(trim($_REQUEST['theme'] ?? 'dark'));
if (!in_array($theme, ['light', 'dark'], true)) $theme = 'dark';

$format   = strtolower(trim($_REQUEST['format'] ?? ''));
if ($format === '' && !empty($_REQUEST['download'])) $format = 'csv';
$isExport = in_array($format, ['csv', 'xlsx', 'pdf'], true);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = date('Y-m-d');
if ($dateFrom > $dateTo) [$dateFrom, $dateTo] = [$dateTo, $dateFrom];

// Parse logins – accept comma, semicolon, space, newline as separators
$loginList = [];
foreach (preg_split('/[\s,;]+/', (string)$rawLogins) as $tok) {
    $tok = trim($tok);
    if ($tok !== '' && ctype_digit($tok) && (int)$tok > 0) {
        $loginList[] = (int)$tok;
    }
}
$loginList = array_values(array_unique($loginList));

if (empty($loginList)) {
    if (!$isExport) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'No valid MT5 account numbers provided.']); }
    exit;
}
if (count($loginList) > 1000) {
    if (!$isExport) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'Maximum 1000 accounts per request.']); }
    exit;
}

// Allow enough time and memory for large batches
set_time_limit(max(300, count($loginList) * 2));          // ~2s per account
ini_set('memory_limit', '512M');
if (!$isExport) { ini_set('output_buffering', 'Off'); }   // don't buffer JSON

// ── Helper: fetch MT5 deal range ──────────────────────────────────────────────
function mt5lu_fetchDeals(int $login, string $from, string $to): array
{
    $toNext = date('Y-m-d', strtotime($to . ' +1 day'));
    return apiGetLong("/api/deal/{$login}/range?from={$from}&to={$toNext}");
}

// ── Helper: fetch account snapshot ────────────────────────────────────────────
function mt5lu_fetchAccount(int $login): array
{
    $res = apiGet("/api/account/{$login}/profile");
    if ($res['success'] ?? false) {
        $acct = $res['account'] ?? $res;
        return [
            'success'  => true,
            'balance'  => (float)($acct['Balance'] ?? $acct['balance'] ?? 0),
            'equity'   => (float)($acct['Equity']  ?? $acct['equity']  ?? 0),
            'name'     => (string)($acct['Name']    ?? $acct['name']   ?? ''),
            'group'    => (string)($acct['Group']   ?? $acct['group']  ?? ''),
            'leverage' => (int)  ($acct['Leverage'] ?? $acct['leverage']?? 0),
            'currency' => (string)($acct['Currency']?? $acct['currency']??'USD'),
        ];
    }
    $res2 = apiGet("/api/accounts/{$login}");
    if ($res2['success'] ?? false) {
        return [
            'success'  => true,
            'balance'  => (float)($res2['Balance'] ?? $res2['balance'] ?? 0),
            'equity'   => (float)($res2['Equity']  ?? $res2['equity']  ?? 0),
            'name'     => (string)($res2['Name']   ?? $res2['name']    ?? ''),
            'group'    => (string)($res2['Group']  ?? $res2['group']   ?? ''),
            'leverage' => (int)  ($res2['Leverage']?? $res2['leverage']?? 0),
            'currency' => (string)($res2['Currency']??$res2['currency']??'USD'),
        ];
    }
    return ['success' => false, 'error' => $res['error'] ?? 'MT5 API unreachable'];
}

// ── Helper: normalize deal action to int ──────────────────────────────────────
function mt5lu_dealAction(mixed $raw): int
{
    if (is_numeric($raw)) return (int)$raw;
    $map = [
        'DEAL_TYPE_BUY' => 0, 'BUY' => 0,
        'DEAL_TYPE_SELL' => 1, 'SELL' => 1,
        'DEAL_TYPE_BALANCE' => 2, 'BALANCE' => 2, 'DEAL_BALANCE' => 2,
        'DEAL_TYPE_CREDIT' => 3, 'CREDIT' => 3,
        'DEAL_TYPE_CHARGE' => 4, 'CHARGE' => 4,
        'DEAL_TYPE_CORRECTION' => 5, 'CORRECTION' => 5,
        'DEAL_TYPE_BONUS' => 6, 'BONUS' => 6,
        'DEAL_TYPE_COMMISSION' => 7, 'COMMISSION' => 7,
    ];
    return $map[strtoupper(trim((string)$raw))] ?? -1;
}

// ── Process each login ────────────────────────────────────────────────────────
$results = [];

foreach ($loginList as $login) {
    $row = [
        'login'       => $login,
        'name'        => '',
        'group'       => '',
        'currency'    => 'USD',
        'balance'     => null,
        'equity'      => null,
        'deposits'    => 0.0,
        'withdrawals' => 0.0,
        'bonus'       => 0.0,
        'lots'        => 0.0,
        'dep_count'   => 0,
        'wd_count'    => 0,
        'bonus_count' => 0,
        'trade_count' => 0,
        'error'       => null,
        'account_ok'  => false,
        'deals_ok'    => false,
    ];

    // 1) Live account snapshot
    $acct = mt5lu_fetchAccount($login);
    if ($acct['success'] ?? false) {
        $row['balance']    = round($acct['balance'], 2);
        $row['equity']     = round($acct['equity'],  2);
        $row['name']       = $acct['name'];
        $row['group']      = $acct['group'];
        $row['currency']   = $acct['currency'] ?: 'USD';
        $row['account_ok'] = true;
    } else {
        $row['error'] = 'Account: ' . ($acct['error'] ?? 'not found');
    }

    // 2) Deal history in date range
    $dealRes = mt5lu_fetchDeals($login, $dateFrom, $dateTo);
    if ($dealRes['success'] ?? false) {
        $row['deals_ok'] = true;
        foreach ($dealRes['deals'] ?? [] as $deal) {
            $action = mt5lu_dealAction($deal['action'] ?? $deal['Action'] ?? -1);
            $profit = (float)($deal['profit']  ?? $deal['Profit']  ?? 0);
            $volume = (float)($deal['volume']  ?? $deal['Volume']  ?? 0);

            switch ($action) {
                case 2: // Balance operation
                    if ($profit > 0)      { $row['deposits']    += $profit;       $row['dep_count']++;   }
                    elseif ($profit < 0)  { $row['withdrawals'] += abs($profit);  $row['wd_count']++;    }
                    break;
                case 3: // Credit
                case 6: // Bonus
                    if ($profit != 0)     { $row['bonus']        += abs($profit); $row['bonus_count']++; }
                    break;
                case 0: // Buy
                case 1: // Sell
                    if ($volume > 0)      { $row['lots']         += $volume;      $row['trade_count']++; }
                    break;
            }
        }
        $row['deposits']    = round($row['deposits'],    2);
        $row['withdrawals'] = round($row['withdrawals'], 2);
        $row['bonus']       = round($row['bonus'],       2);
        $row['lots']        = round($row['lots'],        2);
    } else {
        $row['error'] = ($row['error'] ? $row['error'] . '; ' : '') . 'Deals: ' . ($dealRes['error'] ?? 'API error');
    }

    $results[] = $row;
}

// ── Totals ────────────────────────────────────────────────────────────────────
$totBal = $totEq = $totDep = $totWd = $totBon = $totLots = 0.0;
$totTrades = $totDepCount = $totWdCount = $totBonCount = 0;
$errCount = 0;
foreach ($results as $r) {
    $totBal      += (float)($r['balance']    ?? 0);
    $totEq       += (float)($r['equity']     ?? 0);
    $totDep      += $r['deposits'];
    $totWd       += $r['withdrawals'];
    $totBon      += $r['bonus'];
    $totLots     += $r['lots'];
    $totTrades   += $r['trade_count'];
    $totDepCount += $r['dep_count'];
    $totWdCount  += $r['wd_count'];
    $totBonCount += $r['bonus_count'];
    if (!$r['account_ok'] || !$r['deals_ok']) $errCount++;
}

$brand    = defined('CRM_BRAND') ? CRM_BRAND : 'CRM';
$genDate  = date('Y-m-d H:i:s');
$filename = 'mt5_report_' . $dateFrom . '_to_' . $dateTo;
$xe       = fn(mixed $v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8');
$mc       = fn(float $v) => '$' . number_format($v, 2);
$ml       = fn(float $v) => number_format($v, 2);

if ($format === 'csv') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv.xls"');
    header('Cache-Control: no-store');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?mso-application progid="Excel.Sheet"?>' . "\n";

    // ── Color themes ──
    $themes = [
        'dark' => [
            'bg'       => '#0d1117',
            'bg2'      => '#161b22',
            'bg3'      => '#21262d',
            'bg4'      => '#1c2333',
            'fg'       => '#c9d1d9',
            'fg2'      => '#8b949e',
            'bor'      => '#21262d',
            'blue'     => '#6c8cff',
            'green'    => '#34d399',
            'red'      => '#f87171',
            'yellow'   => '#fbbf24',
            'purple'   => '#a78bfa',
            'white'    => '#ffffff',
            'bor_top'  => '#30363d',
        ],
        'light' => [
            'bg'       => '#ffffff',
            'bg2'      => '#f6f8fa',
            'bg3'      => '#eaecef',
            'bg4'      => '#e2e5ea',
            'fg'       => '#111111',
            'fg2'      => '#55606a',
            'bor'      => '#d0d7de',
            'blue'     => '#3b5bdb',
            'green'    => '#0ca678',
            'red'      => '#e03131',
            'yellow'   => '#b07d00',
            'purple'   => '#6741d9',
            'white'    => '#111111',
            'bor_top'  => '#d0d7de',
        ],
    ];
    $c = $themes[$theme];

    $border4 = '<Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
   </Borders>';
    $dataBorder = '<Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
   </Borders>';

    $tileValueStyles = [
        's_tv_bal'  => $c['blue'],
        's_tv_eq'   => $c['green'],
        's_tv_dep'  => $c['green'],
        's_tv_wd'   => $c['red'],
        's_tv_bon'  => $c['yellow'],
        's_tv_lots' => $c['purple'],
    ];
    $dataStyles = [
        's_td'    => ['Left',  $c['fg'], false, ''],
        's_td_r'  => ['Right', $c['fg'], true,  '#,##0.00'],
        's_dep'   => ['Right', $c['green'], true,  '#,##0.00'],
        's_wd'    => ['Right', $c['red'], true,  '#,##0.00'],
        's_bon'   => ['Right', $c['yellow'], true,  '#,##0.00'],
        's_lots'  => ['Right', $c['purple'], true,  '#,##0.00'],
        's_eq_up' => ['Right', $c['green'], true,  '#,##0.00'],
        's_eq_dn' => ['Right', $c['red'], true,  '#,##0.00'],
        's_ok'    => ['Center', $c['green'], false, ''],
        's_err'   => ['Center', $c['red'], false, ''],
        's_cnt'   => ['Center', $c['fg2'], false, ''],
    ];

    ob_start();
?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:o="urn:schemas-microsoft-com:office:office"
 xmlns:x="urn:schemas-microsoft-com:office:excel"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Styles>
  <Style ss:ID="s_title">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Font ss:Bold="1" ss:Size="16" ss:Color="<?= $theme === 'light' ? '#111111' : '#FFFFFF' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_sub">
   <Font ss:Size="11" ss:Color="<?= $c['fg2'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_blank">
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_sec">
   <Font ss:Bold="1" ss:Size="11" ss:Color="<?= $c['fg'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/></Borders>
  </Style>
<?php foreach ($tileValueStyles as $sid => $col): ?>
  <Style ss:ID="<?= $sid ?>">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Font ss:Bold="1" ss:Size="14" ss:Color="<?= $col ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <?= $border4 ?>
  </Style>
<?php endforeach; ?>
  <Style ss:ID="s_tile_lbl">
   <Alignment ss:Horizontal="Center"/>
   <Font ss:Size="9" ss:Color="<?= $c['fg2'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <?= $border4 ?>
  </Style>
  <Style ss:ID="s_th">
   <Alignment ss:Horizontal="Center"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $c['fg'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg3'] ?>" ss:Pattern="Solid"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
<?php foreach ($dataStyles as $sid => [$align, $color, $bold, $numfmt]): ?>
  <Style ss:ID="<?= $sid ?>">
   <Alignment ss:Horizontal="<?= $align ?>"/>
   <Font ss:Size="10" <?= $bold ? 'ss:Bold="1"' : '' ?> ss:Color="<?= $color ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
   <?= $numfmt ? '<NumberFormat ss:Format="' . $numfmt . '"/>' : '' ?>
   <?= $dataBorder ?>
  </Style>
<?php endforeach; ?>
  <Style ss:ID="s_tot_lbl">
   <Alignment ss:Horizontal="Left"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $theme === 'light' ? '#111111' : '#ffffff' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg4'] ?>" ss:Pattern="Solid"/>
   <Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
  <Style ss:ID="s_tot_num">
   <Alignment ss:Horizontal="Right"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $theme === 'light' ? '#111111' : '#ffffff' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg4'] ?>" ss:Pattern="Solid"/>
   <NumberFormat ss:Format="#,##0.00"/>
   <Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
 </Styles>
 <Worksheet ss:Name="MT5 Report">
  <Table ss:DefaultRowHeight="16" ss:DefaultColumnWidth="90">
   <Column ss:Width="70"/>
   <Column ss:Width="130"/>
   <Column ss:Width="140"/>
   <Column ss:Width="50"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="80"/>
   <Column ss:Width="50"/>
   <Column ss:Width="50"/>
   <Column ss:Width="50"/>
   <Column ss:Width="55"/>
   <Column ss:Width="80"/>
   <Column ss:Width="80"/>
   <Column ss:Width="60"/>
   <Row ss:Height="28">
    <Cell ss:MergeAcross="16" ss:StyleID="s_title"><Data ss:Type="String"><?= $xe($brand . ' — MT5 Account Report') ?></Data></Cell>
   </Row>
   <Row ss:Height="18">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sub"><Data ss:Type="String">Period: <?= $xe($dateFrom . '  →  ' . $dateTo) ?>     Generated: <?= $xe($genDate) ?>     Accounts: <?= count($results) ?></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="16" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sec"><Data ss:Type="String">  SUMMARY</Data></Cell>
   </Row>
   <Row ss:Height="16">
    <?php foreach (['Total Balance','Total Equity','Total Deposits','Total Withdrawals','Total Bonus','Total Lots'] as $tl): ?>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tile_lbl"><Data ss:Type="String"><?= $xe($tl) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <?php endforeach; ?>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="24">
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_bal"><Data ss:Type="Number"><?= round($totBal,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_eq"><Data ss:Type="Number"><?= round($totEq,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_dep"><Data ss:Type="Number"><?= round($totDep,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_wd"><Data ss:Type="Number"><?= round($totWd,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_bon"><Data ss:Type="Number"><?= round($totBon,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_lots"><Data ss:Type="Number"><?= round($totLots,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="16" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sec"><Data ss:Type="String">  ACCOUNT DETAILS</Data></Cell>
   </Row>
   <Row ss:Height="18">
    <?php foreach (['MT5 Login','Name','Group','Cur.','Balance','Equity','Deposits','Withdrawals','Bonus','Lots','Dep #','WD #','Bonus #','Trades','Date From','Date To','Status'] as $th): ?>
    <Cell ss:StyleID="s_th"><Data ss:Type="String"><?= $xe($th) ?></Data></Cell>
    <?php endforeach; ?>
   </Row>
   <?php foreach ($results as $r):
       $hasErr = !$r['account_ok'] || !$r['deals_ok'];
       $eqSty  = ($r['equity'] !== null && $r['balance'] !== null && $r['equity'] >= $r['balance']) ? 's_eq_up' : 's_eq_dn';
   ?>
   <Row ss:Height="16">
    <Cell ss:StyleID="s_td"><Data ss:Type="Number"><?= $r['login'] ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['name']) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['group']) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['currency']) ?></Data></Cell>
    <Cell ss:StyleID="s_td_r"><Data ss:Type="Number"><?= $r['balance'] ?? 0 ?></Data></Cell>
    <Cell ss:StyleID="<?= $eqSty ?>"><Data ss:Type="Number"><?= $r['equity'] ?? 0 ?></Data></Cell>
    <Cell ss:StyleID="s_dep"><Data ss:Type="Number"><?= $r['deposits'] ?></Data></Cell>
    <Cell ss:StyleID="s_wd"><Data ss:Type="Number"><?= $r['withdrawals'] ?></Data></Cell>
    <Cell ss:StyleID="s_bon"><Data ss:Type="Number"><?= $r['bonus'] ?></Data></Cell>
    <Cell ss:StyleID="s_lots"><Data ss:Type="Number"><?= $r['lots'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['dep_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['wd_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['bonus_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['trade_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($dateFrom) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($dateTo) ?></Data></Cell>
    <Cell ss:StyleID="<?= $hasErr ? 's_err' : 's_ok' ?>"><Data ss:Type="String"><?= $hasErr ? 'Error' : 'OK' ?></Data></Cell>
   </Row>
   <?php endforeach; ?>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="3" ss:StyleID="s_tot_lbl"><Data ss:Type="String">TOTAL — <?= count($results) ?> accounts</Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totBal,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totEq,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totDep,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totWd,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totBon,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totLots,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totDepCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totWdCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totBonCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totTrades ?></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
   </Row>
  </Table>
  <WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel">
   <FreezePanes/>
   <FrozenNoSplit/>
   <SplitHorizontal>9</SplitHorizontal>
   <TopRowBottomPane>9</TopRowBottomPane>
  </WorksheetOptions>
 </Worksheet>
</Workbook>
<?php
    echo ob_get_clean();
    exit;
}

// ═══════════════════════════════════════════════════════════════════
// XLSX — SpreadsheetML 2003 (single XML, no ZipArchive needed)
// ═══════════════════════════════════════════════════════════════════
if ($format === 'xlsx') {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.xls"');
    header('Cache-Control: no-store');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?mso-application progid="Excel.Sheet"?>' . "\n";

    // ── Color themes ──
    $themes = [
        'dark' => [
            'bg'       => '#0d1117',
            'bg2'      => '#161b22',
            'bg3'      => '#21262d',
            'bg4'      => '#1c2333',
            'fg'       => '#c9d1d9',
            'fg2'      => '#8b949e',
            'bor'      => '#21262d',
            'blue'     => '#6c8cff',
            'green'    => '#34d399',
            'red'      => '#f87171',
            'yellow'   => '#fbbf24',
            'purple'   => '#a78bfa',
            'white'    => '#ffffff',
            'bor_top'  => '#30363d',
        ],
        'light' => [
            'bg'       => '#ffffff',
            'bg2'      => '#f6f8fa',
            'bg3'      => '#eaecef',
            'bg4'      => '#e2e5ea',
            'fg'       => '#111111',
            'fg2'      => '#55606a',
            'bor'      => '#d0d7de',
            'blue'     => '#3b5bdb',
            'green'    => '#0ca678',
            'red'      => '#e03131',
            'yellow'   => '#b07d00',
            'purple'   => '#6741d9',
            'white'    => '#111111',
            'bor_top'  => '#d0d7de',
        ],
    ];
    $c = $themes[$theme];

    $border4 = '<Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
   </Borders>';
    $dataBorder = '<Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="' . $c['bor'] . '"/>
   </Borders>';

    $tileValueStyles = [
        's_tv_bal'  => $c['blue'],
        's_tv_eq'   => $c['green'],
        's_tv_dep'  => $c['green'],
        's_tv_wd'   => $c['red'],
        's_tv_bon'  => $c['yellow'],
        's_tv_lots' => $c['purple'],
    ];
    $dataStyles = [
        's_td'    => ['Left',  $c['fg'], false, ''],
        's_td_r'  => ['Right', $c['fg'], true,  '#,##0.00'],
        's_dep'   => ['Right', $c['green'], true,  '#,##0.00'],
        's_wd'    => ['Right', $c['red'], true,  '#,##0.00'],
        's_bon'   => ['Right', $c['yellow'], true,  '#,##0.00'],
        's_lots'  => ['Right', $c['purple'], true,  '#,##0.00'],
        's_eq_up' => ['Right', $c['green'], true,  '#,##0.00'],
        's_eq_dn' => ['Right', $c['red'], true,  '#,##0.00'],
        's_ok'    => ['Center', $c['green'], false, ''],
        's_err'   => ['Center', $c['red'], false, ''],
        's_cnt'   => ['Center', $c['fg2'], false, ''],
    ];

    ob_start();
?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:o="urn:schemas-microsoft-com:office:office"
 xmlns:x="urn:schemas-microsoft-com:office:excel"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Styles>
  <Style ss:ID="s_title">
   <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
   <Font ss:Bold="1" ss:Size="16" ss:Color="<?= $theme === 'light' ? '#111111' : '#FFFFFF' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_sub">
   <Font ss:Size="11" ss:Color="<?= $c['fg2'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_blank">
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
  </Style>
  <Style ss:ID="s_sec">
   <Font ss:Bold="1" ss:Size="11" ss:Color="<?= $c['fg'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/></Borders>
  </Style>
<?php foreach ($tileValueStyles as $sid => $col): ?>
  <Style ss:ID="<?= $sid ?>">
   <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
   <Font ss:Bold="1" ss:Size="14" ss:Color="<?= $col ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <?= $border4 ?>
  </Style>
<?php endforeach; ?>
  <Style ss:ID="s_tile_lbl">
   <Alignment ss:Horizontal="Center"/>
   <Font ss:Size="9" ss:Color="<?= $c['fg2'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg2'] ?>" ss:Pattern="Solid"/>
   <?= $border4 ?>
  </Style>
  <Style ss:ID="s_th">
   <Alignment ss:Horizontal="Center"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $c['fg'] ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg3'] ?>" ss:Pattern="Solid"/>
   <Borders>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
<?php foreach ($dataStyles as $sid => [$align, $color, $bold, $numfmt]): ?>
  <Style ss:ID="<?= $sid ?>">
   <Alignment ss:Horizontal="<?= $align ?>"/>
   <Font ss:Size="10" <?= $bold ? 'ss:Bold="1"' : '' ?> ss:Color="<?= $color ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg'] ?>" ss:Pattern="Solid"/>
   <?= $numfmt ? '<NumberFormat ss:Format="' . $numfmt . '"/>' : '' ?>
   <?= $dataBorder ?>
  </Style>
<?php endforeach; ?>
  <Style ss:ID="s_tot_lbl">
   <Alignment ss:Horizontal="Left"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $theme === 'light' ? '#111111' : '#ffffff' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg4'] ?>" ss:Pattern="Solid"/>
   <Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
  <Style ss:ID="s_tot_num">
   <Alignment ss:Horizontal="Right"/>
   <Font ss:Bold="1" ss:Size="10" ss:Color="<?= $theme === 'light' ? '#111111' : '#ffffff' ?>" ss:FontName="Calibri"/>
   <Interior ss:Color="<?= $c['bg4'] ?>" ss:Pattern="Solid"/>
   <NumberFormat ss:Format="#,##0.00"/>
   <Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
 </Styles>
 <Worksheet ss:Name="MT5 Report">
  <Table ss:DefaultRowHeight="16" ss:DefaultColumnWidth="90">
   <Column ss:Width="70"/>
   <Column ss:Width="130"/>
   <Column ss:Width="140"/>
   <Column ss:Width="50"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="80"/>
   <Column ss:Width="50"/>
   <Column ss:Width="50"/>
   <Column ss:Width="50"/>
   <Column ss:Width="55"/>
   <Column ss:Width="80"/>
   <Column ss:Width="80"/>
   <Column ss:Width="60"/>
   <Row ss:Height="28">
    <Cell ss:MergeAcross="16" ss:StyleID="s_title"><Data ss:Type="String"><?= $xe($brand . ' — MT5 Account Report') ?></Data></Cell>
   </Row>
   <Row ss:Height="18">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sub"><Data ss:Type="String">Period: <?= $xe($dateFrom . '  →  ' . $dateTo) ?>     Generated: <?= $xe($genDate) ?>     Accounts: <?= count($results) ?></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="16" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sec"><Data ss:Type="String">  SUMMARY</Data></Cell>
   </Row>
   <Row ss:Height="16">
    <?php foreach (['Total Balance','Total Equity','Total Deposits','Total Withdrawals','Total Bonus','Total Lots'] as $tl): ?>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tile_lbl"><Data ss:Type="String"><?= $xe($tl) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <?php endforeach; ?>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="24">
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_bal"><Data ss:Type="Number"><?= round($totBal,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_eq"><Data ss:Type="Number"><?= round($totEq,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_dep"><Data ss:Type="Number"><?= round($totDep,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_wd"><Data ss:Type="Number"><?= round($totWd,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_bon"><Data ss:Type="Number"><?= round($totBon,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_lots"><Data ss:Type="Number"><?= round($totLots,2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="16" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="16" ss:StyleID="s_sec"><Data ss:Type="String">  ACCOUNT DETAILS</Data></Cell>
   </Row>
   <Row ss:Height="18">
    <?php foreach (['MT5 Login','Name','Group','Cur.','Balance','Equity','Deposits','Withdrawals','Bonus','Lots','Dep #','WD #','Bonus #','Trades','Date From','Date To','Status'] as $th): ?>
    <Cell ss:StyleID="s_th"><Data ss:Type="String"><?= $xe($th) ?></Data></Cell>
    <?php endforeach; ?>
   </Row>
   <?php foreach ($results as $r):
       $hasErr = !$r['account_ok'] || !$r['deals_ok'];
       $eqSty  = ($r['equity'] !== null && $r['balance'] !== null && $r['equity'] >= $r['balance']) ? 's_eq_up' : 's_eq_dn';
   ?>
   <Row ss:Height="16">
    <Cell ss:StyleID="s_td"><Data ss:Type="Number"><?= $r['login'] ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['name']) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['group']) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['currency']) ?></Data></Cell>
    <Cell ss:StyleID="s_td_r"><Data ss:Type="Number"><?= $r['balance'] ?? 0 ?></Data></Cell>
    <Cell ss:StyleID="<?= $eqSty ?>"><Data ss:Type="Number"><?= $r['equity'] ?? 0 ?></Data></Cell>
    <Cell ss:StyleID="s_dep"><Data ss:Type="Number"><?= $r['deposits'] ?></Data></Cell>
    <Cell ss:StyleID="s_wd"><Data ss:Type="Number"><?= $r['withdrawals'] ?></Data></Cell>
    <Cell ss:StyleID="s_bon"><Data ss:Type="Number"><?= $r['bonus'] ?></Data></Cell>
    <Cell ss:StyleID="s_lots"><Data ss:Type="Number"><?= $r['lots'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['dep_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['wd_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['bonus_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['trade_count'] ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($dateFrom) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($dateTo) ?></Data></Cell>
    <Cell ss:StyleID="<?= $hasErr ? 's_err' : 's_ok' ?>"><Data ss:Type="String"><?= $hasErr ? 'Error' : 'OK' ?></Data></Cell>
   </Row>
   <?php endforeach; ?>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="3" ss:StyleID="s_tot_lbl"><Data ss:Type="String">TOTAL — <?= count($results) ?> accounts</Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totBal,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totEq,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totDep,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totWd,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totBon,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totLots,2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totDepCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totWdCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totBonCount ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totTrades ?></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"></Data></Cell>
   </Row>
  </Table>
  <WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel">
   <FreezePanes/>
   <FrozenNoSplit/>
   <SplitHorizontal>9</SplitHorizontal>
   <TopRowBottomPane>9</TopRowBottomPane>
  </WorksheetOptions>
 </Worksheet>
</Workbook>
<?php
    echo ob_get_clean();
    exit;
}

// ═══════════════════════════════════════════════════════════════════
// PDF — styled HTML; user prints / Save as PDF via browser
// ═══════════════════════════════════════════════════════════════════
if ($format === 'pdf') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>MT5 Report — <?= $xe($dateFrom) ?> to <?= $xe($dateTo) ?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box;}
:root{
<?php if ($theme === 'light'): ?>
  --bg:#ffffff;--bg2:#f6f8fa;--bg3:#eaecef;--bg4:#e2e5ea;
  --fg:#111111;--fg2:#55606a;--bor:#d0d7de;
  --blue:#3b5bdb;--green:#0ca678;--red:#e03131;--yellow:#b07d00;--purple:#6741d9;
<?php else: ?>
  --bg:#0d1117;--bg2:#161b22;--bg3:#21262d;--bg4:#1c2333;
  --fg:#c9d1d9;--fg2:#8b949e;--bor:#30363d;
  --blue:#6c8cff;--green:#34d399;--red:#f87171;--yellow:#fbbf24;--purple:#a78bfa;
<?php endif; ?>
}
body{background:var(--bg);color:var(--fg);font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;font-size:12px;padding:24px;}
.print-bar{display:flex;gap:10px;align-items:center;margin-bottom:20px;padding:12px 16px;
  background:var(--bg2);border:1px solid var(--bor);border-radius:10px;}
.print-bar span{flex:1;font-size:13px;color:var(--fg2);}
.btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:8px;
  font-size:13px;font-weight:600;cursor:pointer;border:none;text-decoration:none;font-family:inherit;}
.btn-primary{background:var(--blue);color:#fff;}
.btn-secondary{background:var(--bg3);color:var(--fg);border:1px solid var(--bor);}
.cover{background:linear-gradient(135deg,var(--bg2),var(--bg4));border:1px solid var(--bor);
  border-radius:12px;padding:28px 32px;margin-bottom:20px;position:relative;overflow:hidden;}
.cover::after{content:'MT5';position:absolute;right:24px;top:50%;transform:translateY(-50%);
  font-size:80px;font-weight:900;color:rgba(108,140,255,.06);letter-spacing:-4px;pointer-events:none;}
.cover h1{font-size:24px;font-weight:800;color:var(--fg);margin-bottom:6px;}
.cover .meta{font-size:12px;color:var(--fg2);display:flex;gap:20px;flex-wrap:wrap;margin-top:10px;}
.tiles{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:20px;}
.tile{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:14px 16px;text-align:center;}
.tile .lbl{font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:6px;}
.tile .val{font-size:20px;font-weight:800;letter-spacing:-.5px;}
.tile .sub{font-size:10px;color:var(--fg2);margin-top:4px;}
.t-bal .val{color:var(--blue);}.t-eq .val{color:var(--green);}
.t-dep .val{color:var(--green);}.t-wd .val{color:var(--red);}
.t-bon .val{color:var(--yellow);}.t-lots .val{color:var(--purple);}
.sec-hdr{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:1px;
  color:var(--fg2);padding:10px 0 8px;border-bottom:1px solid var(--bor);margin-bottom:12px;}
.tbl-wrap{overflow-x:auto;border:1px solid var(--bor);border-radius:10px;}
table{width:100%;border-collapse:collapse;}
thead th{background:var(--bg3);color:var(--fg2);font-size:10px;font-weight:700;
  text-transform:uppercase;letter-spacing:.3px;padding:9px 10px;text-align:left;
  white-space:nowrap;border-bottom:2px solid var(--blue);}
th.r,td.r{text-align:right;}
tbody tr:nth-child(odd) td{background:var(--bg);}
tbody tr:nth-child(even) td{background:#0a0e14;}
tbody td{padding:8px 10px;border-bottom:1px solid var(--bg3);vertical-align:middle;}
.login{background:rgba(108,140,255,.12);color:var(--blue);border:1px solid rgba(108,140,255,.2);
  border-radius:5px;padding:2px 7px;font-family:monospace;font-size:11px;font-weight:700;}
.c-blue{color:var(--blue);font-weight:700;}.c-green{color:var(--green);font-weight:700;}
.c-red{color:var(--red);font-weight:700;}.c-yellow{color:var(--yellow);font-weight:700;}
.c-purple{color:var(--purple);font-weight:700;}.c-muted{color:var(--fg2);}
.badge{display:inline-block;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:700;}
.b-ok{background:rgba(52,211,153,.12);color:var(--green);border:1px solid rgba(52,211,153,.2);}
.b-err{background:rgba(248,113,113,.12);color:var(--red);border:1px solid rgba(248,113,113,.2);}
.tot td{background:var(--bg4) !important;font-weight:800;border-top:2px solid var(--blue);}
.footer{margin-top:20px;text-align:center;font-size:11px;color:var(--fg2);
  border-top:1px solid var(--bor);padding-top:14px;}
@media print{
  .print-bar{display:none !important;}
  @page{margin:12mm;}
  body{background:#fff !important;color:#111 !important;padding:8px;}
  :root{--bg:#fff;--bg2:#f6f8fa;--bg3:#eaecef;--bg4:#e2e5ea;
    --fg:#111;--fg2:#55606a;--bor:#d0d7de;
    --blue:#3b5bdb;--green:#0ca678;--red:#e03131;--yellow:#b07d00;--purple:#6741d9;}
  .cover,.tile,.tbl-wrap,thead th,tbody tr:nth-child(even) td,.tot td
    {-webkit-print-color-adjust:exact;print-color-adjust:exact;}
}
</style>
</head>
<body>
<div class="print-bar">
  <span>MT5 Account Report &nbsp;·&nbsp; <strong><?= $xe($dateFrom) ?> → <?= $xe($dateTo) ?></strong> &nbsp;·&nbsp; <?= count($results) ?> account<?= count($results)!==1?'s':'' ?></span>
  <button class="btn btn-primary" onclick="window.print()">🖨&nbsp; Print / Save as PDF</button>
  <button class="btn btn-secondary" onclick="window.close()">✕ Close</button>
</div>
<div class="cover">
  <h1><?= $xe($brand) ?> — MT5 Account Report</h1>
  <div class="meta">
    <span>📅 Period: <strong><?= $xe($dateFrom) ?> → <?= $xe($dateTo) ?></strong></span>
    <span>📊 Accounts: <strong><?= count($results) ?></strong></span>
    <?php if ($errCount > 0): ?><span style="color:var(--red)">⚠ <?= $errCount ?> error<?= $errCount!==1?'s':'' ?></span><?php endif; ?>
    <span style="margin-left:auto">Generated: <?= $xe($genDate) ?></span>
  </div>
</div>
<div class="sec-hdr">Summary</div>
<div class="tiles">
<?php
$tiles = [
  ['t-bal',  'Total Balance',     '$'.number_format($totBal,2),  ''],
  ['t-eq',   'Total Equity',      '$'.number_format($totEq,2),   ''],
  ['t-dep',  'Total Deposits',    '$'.number_format($totDep,2),  number_format($totDepCount).' tx'],
  ['t-wd',   'Total Withdrawals', '$'.number_format($totWd,2),   number_format($totWdCount).' tx'],
  ['t-bon',  'Total Bonus',       '$'.number_format($totBon,2),  number_format($totBonCount).' credits'],
  ['t-lots', 'Total Lots',        number_format($totLots,2),     number_format($totTrades).' trades'],
];
foreach ($tiles as [$cls, $lbl, $val, $sub]): ?>
  <div class="tile <?= $cls ?>">
    <div class="lbl"><?= $xe($lbl) ?></div>
    <div class="val"><?= $xe($val) ?></div>
    <?php if ($sub): ?><div class="sub"><?= $xe($sub) ?></div><?php endif; ?>
  </div>
<?php endforeach; ?>
</div>
<div class="sec-hdr">Account Details</div>
<div class="tbl-wrap">
<table>
  <thead>
    <tr>
      <th>MT5 Login</th><th>Name</th><th>Group</th><th>Cur.</th>
      <th class="r">Balance</th><th class="r">Equity</th>
      <th class="r">Deposits</th><th class="r">Withdrawals</th>
      <th class="r">Bonus</th><th class="r">Lots</th>
      <th class="r">Dep#</th><th class="r">WD#</th><th class="r">Trades</th>
      <th>Status</th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($results as $r):
    $hasErr = !$r['account_ok'] || !$r['deals_ok'];
    $eqCls  = ($r['equity'] !== null && $r['balance'] !== null && $r['equity'] >= $r['balance']) ? 'c-green' : 'c-red';
?>
  <tr>
    <td><span class="login"><?= $xe($r['login']) ?></span></td>
    <td style="max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600" title="<?= $xe($r['name']) ?>"><?= $xe($r['name']) ?: '<span class="c-muted">—</span>' ?></td>
    <td class="c-muted" style="font-size:10px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= $xe($r['group']) ?: '—' ?></td>
    <td class="c-muted"><?= $xe($r['currency']) ?></td>
    <td class="r c-blue"><?= $r['balance'] !== null ? '$'.number_format($r['balance'],2) : '—' ?></td>
    <td class="r <?= $eqCls ?>"><?= $r['equity'] !== null ? '$'.number_format($r['equity'],2) : '—' ?></td>
    <td class="r c-green">$<?= number_format($r['deposits'],2) ?></td>
    <td class="r c-red">$<?= number_format($r['withdrawals'],2) ?></td>
    <td class="r c-yellow">$<?= number_format($r['bonus'],2) ?></td>
    <td class="r c-purple"><?= number_format($r['lots'],2) ?></td>
    <td class="r c-muted"><?= number_format($r['dep_count']) ?></td>
    <td class="r c-muted"><?= number_format($r['wd_count']) ?></td>
    <td class="r c-muted"><?= number_format($r['trade_count']) ?></td>
    <td><?php if ($hasErr): ?><span class="badge b-err" title="<?= $xe($r['error']??'') ?>">⚠ Error</span><?php else: ?><span class="badge b-ok">✓ OK</span><?php endif; ?></td>
  </tr>
<?php endforeach; ?>
  <tr class="tot">
    <td colspan="4" class="c-muted" style="font-size:11px">TOTAL — <?= count($results) ?> account<?= count($results)!==1?'s':'' ?></td>
    <td class="r c-blue">$<?= number_format($totBal,2) ?></td>
    <td class="r c-green">$<?= number_format($totEq,2) ?></td>
    <td class="r c-green">$<?= number_format($totDep,2) ?></td>
    <td class="r c-red">$<?= number_format($totWd,2) ?></td>
    <td class="r c-yellow">$<?= number_format($totBon,2) ?></td>
    <td class="r c-purple"><?= number_format($totLots,2) ?></td>
    <td class="r"><?= number_format($totDepCount) ?></td>
    <td class="r"><?= number_format($totWdCount) ?></td>
    <td class="r"><?= number_format($totTrades) ?></td>
    <td></td>
  </tr>
  </tbody>
</table>
</div>
<div class="footer"><?= $xe($brand) ?> Admin &nbsp;·&nbsp; MT5 Account Report &nbsp;·&nbsp; <?= $xe($genDate) ?></div>
</body>
</html>
<?php
    exit;
}

// ═══════════════════════════════════════════════════════════════════
// JSON response
// ═══════════════════════════════════════════════════════════════════
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success'   => true,
    'date_from' => $dateFrom,
    'date_to'   => $dateTo,
    'count'     => count($results),
    'results'   => $results,
]);
exit;
