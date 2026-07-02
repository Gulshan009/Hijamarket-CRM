<?php
/**
 * CRM Admin — Daily Profit Snapshot (AJAX + CSV / XLSX / PDF export)
 *
 * POST/GET params:
 *   logins    — comma/space/newline-separated MT5 account numbers
 *   date_from — YYYY-MM-DD
 *   date_to   — YYYY-MM-DD (same as date_from for a single day)
 *   format    — 'csv' | 'xlsx' | 'pdf'  (omit = JSON)
 *   theme     — 'light' | 'dark'
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('X-Content-Type-Options: nosniff');

if (isDemoMode()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Profit report is not available in demo mode.']);
    exit;
}

// ── Input ─────────────────────────────────────────────────────────────────────
$rawLogins = $_REQUEST['logins']    ?? '';
$dateFrom  = $_REQUEST['date_from'] ?? date('Y-m-d');
$dateTo    = $_REQUEST['date_to']   ?? $dateFrom;
$theme     = strtolower(trim($_REQUEST['theme'] ?? 'dark'));
if (!in_array($theme, ['light', 'dark'], true)) $theme = 'dark';

$format   = strtolower(trim($_REQUEST['format'] ?? ''));
$isExport = in_array($format, ['csv', 'xlsx', 'pdf'], true);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = $dateFrom;
if ($dateFrom > $dateTo) [$dateFrom, $dateTo] = [$dateTo, $dateFrom];

$loginList = [];
foreach (preg_split('/[\s,;]+/', (string)$rawLogins) as $tok) {
    $tok = trim($tok);
    if ($tok !== '' && ctype_digit($tok) && (int)$tok > 0) $loginList[] = (int)$tok;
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

set_time_limit(max(300, count($loginList) * 3));
ini_set('memory_limit', '512M');
if (!$isExport) ini_set('output_buffering', 'Off');

// ── Helper: normalize deal action to int ──────────────────────────────────────
function pr_dealAction(mixed $raw): int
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
    ];
    return $map[strtoupper(trim((string)$raw))] ?? -1;
}

// ── Fetch profit per account for the selected date range ───────────────────────
$toNext  = date('Y-m-d', strtotime($dateTo . ' +1 day'));
$results = [];

foreach ($loginList as $login) {
    $row = ['login' => $login, 'name' => '', 'group' => '', 'balance' => null,
            'equity' => null, 'profit' => 0.0, 'profit_pct' => null, 'trade_count' => 0,
            'error' => null, 'account_ok' => false, 'deals_ok' => false];

    $acct = apiGet("/api/account/{$login}/profile");
    if (!($acct['success'] ?? false)) $acct = apiGet("/api/accounts/{$login}");
    if ($acct['success'] ?? false) {
        $a = $acct['account'] ?? $acct;
        $row['balance']    = round((float)($a['Balance'] ?? $a['balance'] ?? 0), 2);
        $row['equity']     = round((float)($a['Equity']  ?? $a['equity']  ?? 0), 2);
        $row['name']       = (string)($a['Name']  ?? $a['name']  ?? '');
        $row['group']      = (string)($a['Group'] ?? $a['group'] ?? '');
        $row['account_ok'] = true;
    } else {
        $row['error'] = 'Account not found';
    }

    $dealRes = apiGetLong("/api/deal/{$login}/range?from={$dateFrom}&to={$toNext}");
    if ($dealRes['success'] ?? false) {
        $row['deals_ok'] = true;
        foreach ($dealRes['deals'] ?? [] as $deal) {
            $ai  = pr_dealAction($deal['action'] ?? $deal['Action'] ?? -1);
            $pnl = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
            if ($ai === 0 || $ai === 1) {        // BUY / SELL trade
                $row['profit']      += $pnl;
                $row['trade_count'] += 1;
            }
        }
        $row['profit'] = round($row['profit'], 2);
    } else {
        $row['error'] = ($row['error'] ? $row['error'] . '; ' : '') . 'Deals API error';
    }

    $row['profit_pct'] = ($row['balance'] !== null && $row['balance'] > 0)
        ? round($row['profit'] / $row['balance'] * 100, 2) : null;

    $results[] = $row;
}

// ── Totals ────────────────────────────────────────────────────────────────────
$totBal = $totProfit = 0.0;
$totTrades = $errCount = 0;
foreach ($results as $r) {
    $totBal    += (float)($r['balance'] ?? 0);
    $totProfit += $r['profit'];
    $totTrades += $r['trade_count'];
    if (!$r['account_ok'] || !$r['deals_ok']) $errCount++;
}
$totPct = $totBal > 0 ? round($totProfit / $totBal * 100, 2) : 0.0;

$brand      = defined('CRM_BRAND') ? CRM_BRAND : 'CRM';
$genDate    = date('Y-m-d H:i:s');
$periodSlug = $dateFrom === $dateTo ? $dateFrom : ($dateFrom . '_to_' . $dateTo);
$period     = $dateFrom === $dateTo ? $dateFrom : ($dateFrom . ' → ' . $dateTo);
$filename   = 'profit_report_' . $periodSlug;
$xe         = fn(mixed $v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8');

// ── Color themes (shared by CSV/XLSX SpreadsheetML output) ─────────────────────
$themes = [
    'dark' => [
        'bg' => '#0d1117', 'bg2' => '#161b22', 'bg3' => '#21262d', 'bg4' => '#1c2333',
        'fg' => '#c9d1d9', 'fg2' => '#8b949e', 'bor' => '#21262d',
        'blue' => '#6c8cff', 'green' => '#34d399', 'red' => '#f87171', 'white' => '#ffffff',
    ],
    'light' => [
        'bg' => '#ffffff', 'bg2' => '#f6f8fa', 'bg3' => '#eaecef', 'bg4' => '#e2e5ea',
        'fg' => '#111111', 'fg2' => '#55606a', 'bor' => '#d0d7de',
        'blue' => '#3b5bdb', 'green' => '#0ca678', 'red' => '#e03131', 'white' => '#111111',
    ],
];
$c = $themes[$theme];

// ═══════════════════════════════════════════════════════════════════
// CSV / XLSX — SpreadsheetML 2003 (single XML, no ZipArchive needed)
// ═══════════════════════════════════════════════════════════════════
if ($format === 'csv' || $format === 'xlsx') {
    $ext = $format === 'csv' ? 'csv.xls' : 'xls';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.' . $ext . '"');
    header('Cache-Control: no-store');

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

    $tileValueStyles = ['s_tv_bal' => $c['blue'], 's_tv_profit' => $c['green'], 's_tv_pct' => $c['green']];
    $dataStyles = [
        's_td'        => ['Left',  $c['fg'], false, ''],
        's_td_r'      => ['Right', $c['fg'], true,  '#,##0.00'],
        's_profit_pos'=> ['Right', $c['green'], true, '+#,##0.00;-#,##0.00'],
        's_profit_neg'=> ['Right', $c['red'],   true, '+#,##0.00;-#,##0.00'],
        's_ok'        => ['Center', $c['green'], false, ''],
        's_err'       => ['Center', $c['red'],   false, ''],
        's_cnt'       => ['Center', $c['fg2'],   false, ''],
    ];

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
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
   <NumberFormat ss:Format="+#,##0.00;-#,##0.00"/>
   <Borders>
    <Border ss:Position="Top"    ss:LineStyle="Continuous" ss:Weight="2" ss:Color="<?= $c['blue'] ?>"/>
    <Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Left"   ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
    <Border ss:Position="Right"  ss:LineStyle="Continuous" ss:Weight="1" ss:Color="<?= $c['bor'] ?>"/>
   </Borders>
  </Style>
 </Styles>
 <Worksheet ss:Name="Profit Report">
  <Table ss:DefaultRowHeight="16" ss:DefaultColumnWidth="90">
   <Column ss:Width="70"/>
   <Column ss:Width="140"/>
   <Column ss:Width="140"/>
   <Column ss:Width="90"/>
   <Column ss:Width="90"/>
   <Column ss:Width="70"/>
   <Column ss:Width="60"/>
   <Column ss:Width="70"/>
   <Row ss:Height="28">
    <Cell ss:MergeAcross="7" ss:StyleID="s_title"><Data ss:Type="String"><?= $xe($brand . ' — Daily Profit Snapshot') ?></Data></Cell>
   </Row>
   <Row ss:Height="18">
    <Cell ss:MergeAcross="7" ss:StyleID="s_sub"><Data ss:Type="String">Period: <?= $xe($period) ?>     Generated: <?= $xe($genDate) ?>     Accounts: <?= count($results) ?></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="7" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="7" ss:StyleID="s_sec"><Data ss:Type="String">  SUMMARY</Data></Cell>
   </Row>
   <Row ss:Height="16">
    <?php foreach (['Total Balance', 'Total Profit', 'Profit %'] as $tl): ?>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tile_lbl"><Data ss:Type="String"><?= $xe($tl) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <?php endforeach; ?>
    <Cell ss:MergeAcross="1" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="24">
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_bal"><Data ss:Type="Number"><?= round($totBal, 2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_profit"><Data ss:Type="Number"><?= round($totProfit, 2) ?></Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_tv_pct"><Data ss:Type="String"><?= ($totPct >= 0 ? '+' : '') . number_format($totPct, 2) ?>%</Data></Cell>
    <Cell ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
    <Cell ss:MergeAcross="1" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell>
   </Row>
   <Row ss:Height="8"><Cell ss:MergeAcross="7" ss:StyleID="s_blank"><Data ss:Type="String"></Data></Cell></Row>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="7" ss:StyleID="s_sec"><Data ss:Type="String">  ACCOUNT DETAILS</Data></Cell>
   </Row>
   <Row ss:Height="18">
    <?php foreach (['MT5 Login', 'Name', 'Group', 'Balance', 'Profit', 'Profit %', 'Trades', 'Status'] as $th): ?>
    <Cell ss:StyleID="s_th"><Data ss:Type="String"><?= $xe($th) ?></Data></Cell>
    <?php endforeach; ?>
   </Row>
   <?php foreach ($results as $r):
       $hasErr   = !$r['account_ok'] || !$r['deals_ok'];
       $profSty  = $r['profit'] >= 0 ? 's_profit_pos' : 's_profit_neg';
   ?>
   <Row ss:Height="16">
    <Cell ss:StyleID="s_td"><Data ss:Type="Number"><?= $r['login'] ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['name']) ?></Data></Cell>
    <Cell ss:StyleID="s_td"><Data ss:Type="String"><?= $xe($r['group']) ?></Data></Cell>
    <Cell ss:StyleID="s_td_r"><Data ss:Type="Number"><?= $r['balance'] ?? 0 ?></Data></Cell>
    <Cell ss:StyleID="<?= $profSty ?>"><Data ss:Type="Number"><?= $r['profit'] ?></Data></Cell>
    <Cell ss:StyleID="<?= $profSty ?>"><Data ss:Type="String"><?= $r['profit_pct'] !== null ? ($r['profit_pct'] >= 0 ? '+' : '') . number_format($r['profit_pct'], 2) . '%' : '—' ?></Data></Cell>
    <Cell ss:StyleID="s_cnt"><Data ss:Type="Number"><?= $r['trade_count'] ?></Data></Cell>
    <Cell ss:StyleID="<?= $hasErr ? 's_err' : 's_ok' ?>"><Data ss:Type="String"><?= $hasErr ? 'Error' : 'OK' ?></Data></Cell>
   </Row>
   <?php endforeach; ?>
   <Row ss:Height="20">
    <Cell ss:MergeAcross="2" ss:StyleID="s_tot_lbl"><Data ss:Type="String">TOTAL — <?= count($results) ?> accounts</Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totBal, 2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= round($totProfit, 2) ?></Data></Cell>
    <Cell ss:StyleID="s_tot_lbl"><Data ss:Type="String"><?= ($totPct >= 0 ? '+' : '') . number_format($totPct, 2) ?>%</Data></Cell>
    <Cell ss:StyleID="s_tot_num"><Data ss:Type="Number"><?= $totTrades ?></Data></Cell>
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
<title>Profit Report — <?= $xe($period) ?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box;}
:root{
<?php if ($theme === 'light'): ?>
  --bg:#ffffff;--bg2:#f6f8fa;--bg3:#eaecef;--bg4:#e2e5ea;
  --fg:#111111;--fg2:#55606a;--bor:#d0d7de;
  --blue:#3b5bdb;--green:#0ca678;--red:#e03131;
<?php else: ?>
  --bg:#0d1117;--bg2:#161b22;--bg3:#21262d;--bg4:#1c2333;
  --fg:#c9d1d9;--fg2:#8b949e;--bor:#30363d;
  --blue:#6c8cff;--green:#34d399;--red:#f87171;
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
.cover::after{content:'P&L';position:absolute;right:24px;top:50%;transform:translateY(-50%);
  font-size:80px;font-weight:900;color:rgba(108,140,255,.06);letter-spacing:-4px;pointer-events:none;}
.cover h1{font-size:24px;font-weight:800;color:var(--fg);margin-bottom:6px;}
.cover .meta{font-size:12px;color:var(--fg2);display:flex;gap:20px;flex-wrap:wrap;margin-top:10px;}
.tiles{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px;}
.tile{background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:14px 16px;text-align:center;}
.tile .lbl{font-size:10px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:6px;}
.tile .val{font-size:20px;font-weight:800;letter-spacing:-.5px;}
.t-bal .val{color:var(--blue);}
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
.c-red{color:var(--red);font-weight:700;}.c-muted{color:var(--fg2);}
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
    --blue:#3b5bdb;--green:#0ca678;--red:#e03131;}
  .cover,.tile,.tbl-wrap,thead th,tbody tr:nth-child(even) td,.tot td
    {-webkit-print-color-adjust:exact;print-color-adjust:exact;}
}
</style>
</head>
<body>
<div class="print-bar">
  <span>Daily Profit Snapshot &nbsp;·&nbsp; <strong><?= $xe($period) ?></strong> &nbsp;·&nbsp; <?= count($results) ?> account<?= count($results) !== 1 ? 's' : '' ?></span>
  <button class="btn btn-primary" onclick="window.print()">🖨&nbsp; Print / Save as PDF</button>
  <button class="btn btn-secondary" onclick="window.close()">✕ Close</button>
</div>
<div class="cover">
  <h1><?= $xe($brand) ?> — Daily Profit Snapshot</h1>
  <div class="meta">
    <span>📅 Period: <strong><?= $xe($period) ?></strong></span>
    <span>📊 Accounts: <strong><?= count($results) ?></strong></span>
    <?php if ($errCount > 0): ?><span style="color:var(--red)">⚠ <?= $errCount ?> error<?= $errCount !== 1 ? 's' : '' ?></span><?php endif; ?>
    <span style="margin-left:auto">Generated: <?= $xe($genDate) ?></span>
  </div>
</div>
<div class="sec-hdr">Summary</div>
<div class="tiles">
  <div class="tile t-bal">
    <div class="lbl">Total Balance</div>
    <div class="val">$<?= number_format($totBal, 2) ?></div>
  </div>
  <div class="tile">
    <div class="lbl">Total Profit</div>
    <div class="val" style="color:<?= $totProfit >= 0 ? 'var(--green)' : 'var(--red)' ?>"><?= $totProfit >= 0 ? '+' : '' ?>$<?= number_format($totProfit, 2) ?></div>
  </div>
  <div class="tile">
    <div class="lbl">Profit %</div>
    <div class="val" style="color:<?= $totPct >= 0 ? 'var(--green)' : 'var(--red)' ?>"><?= $totPct >= 0 ? '+' : '' ?><?= number_format($totPct, 2) ?>%</div>
  </div>
</div>
<div class="sec-hdr">Account Details</div>
<div class="tbl-wrap">
<table>
  <thead>
    <tr>
      <th>MT5 Login</th><th>Name</th><th>Group</th>
      <th class="r">Balance</th><th class="r">Profit</th><th class="r">Profit %</th>
      <th class="r">Trades</th><th>Status</th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($results as $r):
    $hasErr  = !$r['account_ok'] || !$r['deals_ok'];
    $profCls = $r['profit'] >= 0 ? 'c-green' : 'c-red';
?>
  <tr>
    <td><span class="login"><?= $xe($r['login']) ?></span></td>
    <td style="max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600" title="<?= $xe($r['name']) ?>"><?= $xe($r['name']) ?: '<span class="c-muted">—</span>' ?></td>
    <td class="c-muted" style="font-size:10px;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= $xe($r['group']) ?: '—' ?></td>
    <td class="r c-blue"><?= $r['balance'] !== null ? '$' . number_format($r['balance'], 2) : '—' ?></td>
    <td class="r <?= $profCls ?>"><?= $r['profit'] >= 0 ? '+' : '' ?>$<?= number_format($r['profit'], 2) ?></td>
    <td class="r <?= $profCls ?>"><?= $r['profit_pct'] !== null ? ($r['profit_pct'] >= 0 ? '+' : '') . number_format($r['profit_pct'], 2) . '%' : '—' ?></td>
    <td class="r c-muted"><?= number_format($r['trade_count']) ?></td>
    <td><?php if ($hasErr): ?><span class="badge b-err" title="<?= $xe($r['error'] ?? '') ?>">⚠ Error</span><?php else: ?><span class="badge b-ok">✓ OK</span><?php endif; ?></td>
  </tr>
<?php endforeach; ?>
  <tr class="tot">
    <td colspan="3" class="c-muted" style="font-size:11px">TOTAL — <?= count($results) ?> account<?= count($results) !== 1 ? 's' : '' ?></td>
    <td class="r c-blue">$<?= number_format($totBal, 2) ?></td>
    <td class="r <?= $totProfit >= 0 ? 'c-green' : 'c-red' ?>"><?= $totProfit >= 0 ? '+' : '' ?>$<?= number_format($totProfit, 2) ?></td>
    <td class="r <?= $totPct >= 0 ? 'c-green' : 'c-red' ?>"><?= $totPct >= 0 ? '+' : '' ?><?= number_format($totPct, 2) ?>%</td>
    <td class="r"><?= number_format($totTrades) ?></td>
    <td></td>
  </tr>
  </tbody>
</table>
</div>
<div class="footer"><?= $xe($brand) ?> Admin &nbsp;·&nbsp; Daily Profit Snapshot &nbsp;·&nbsp; <?= $xe($genDate) ?></div>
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
    'success'    => true,
    'date_from'  => $dateFrom,
    'date_to'    => $dateTo,
    'count'      => count($results),
    'results'    => $results,
    'totals'     => ['balance' => round($totBal, 2), 'profit' => round($totProfit, 2), 'profit_pct' => $totPct, 'trades' => $totTrades],
]);
exit;
