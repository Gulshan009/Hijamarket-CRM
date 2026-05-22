<?php
/**
 * Robot & Scalping Scan
 * Calls /api/riskanalysis/{login}/summary and /api/riskanalysis/bulk
 * to detect EA/robot traders and scalpers.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

$pageTitle   = 'Robot & Scalping Scan';
$pageSection = 'risk_analysis';

// â"€â"€ Handle single-account AJAX fetch (returns JSON) â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    while (ob_get_level()) ob_end_clean(); // discard any session/layout buffers
    header('Content-Type: application/json; charset=utf-8');
    $login = (int)($_GET['login'] ?? 0);
    $days  = max(1, min(365, (int)($_GET['days'] ?? 30)));
    $maxDurationSec = max(10, min(3600, (int)($_GET['maxDurationSec'] ?? 120)));
    if ($login <= 0) { echo json_encode(['error'=>'Invalid login']); exit; }

    try {
        $data = apiGet("/api/riskanalysis/{$login}/summary?days={$days}&maxDurationSec={$maxDurationSec}");
        // Attach CRM client info if available (check primary + secondary accounts)
        $client = dbRow("SELECT id,first_name,last_name,email,phone,country,city,status,ib_id,created_at FROM crm_clients WHERE mt5_login=?", [$login]);
        if (!$client) {
            $secAcct = dbRow("SELECT client_id FROM crm_client_accounts WHERE mt5_login=?", [$login]);
            if ($secAcct) $client = dbRow("SELECT id,first_name,last_name,email,phone,country,city,status,ib_id,created_at FROM crm_clients WHERE id=?", [$secAcct->client_id]);
        }
        if ($client) {
            // Convert to UTF-8 to prevent json_encode returning false on non-ASCII names
            $data['clientName']   = mb_convert_encoding($client->first_name.' '.$client->last_name, 'UTF-8', 'UTF-8, ISO-8859-1');
            $data['clientEmail']  = mb_convert_encoding((string)$client->email, 'UTF-8', 'UTF-8, ISO-8859-1');
            $data['clientId']     = (int)$client->id;
            $data['clientPhone']  = mb_convert_encoding((string)$client->phone, 'UTF-8', 'UTF-8, ISO-8859-1');
            $data['clientCountry']= mb_convert_encoding((string)$client->country, 'UTF-8', 'UTF-8, ISO-8859-1');
            $data['clientCity']   = mb_convert_encoding((string)$client->city, 'UTF-8', 'UTF-8, ISO-8859-1');
            $data['clientStatus'] = (string)$client->status;
            $data['clientSince']  = $client->created_at ? substr((string)$client->created_at, 0, 10) : null;
        } else {
            // Not in CRM — fall back to MT5 account API
            try {
                $acct = apiGet("/api/account/{$login}");
                if (!empty($acct['name'])) {
                    $data['clientName']    = mb_convert_encoding((string)$acct['name'],             'UTF-8', 'UTF-8, ISO-8859-1');
                    $data['clientEmail']   = mb_convert_encoding((string)($acct['email']   ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
                    $data['clientPhone']   = mb_convert_encoding((string)($acct['phone']   ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
                    $data['clientCountry'] = mb_convert_encoding((string)($acct['country'] ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
                    $data['clientGroup']   = mb_convert_encoding((string)($acct['group']   ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
                    $data['clientStatus']  = 'mt5_only';
                }
            } catch (\Throwable $ignored) {}
        }
        $out = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        echo $out !== false ? $out : json_encode(['error' => 'JSON encoding error: '.json_last_error_msg()]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// â"€â"€ Handle bulk scan AJAX â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
if (isset($_GET['ajax']) && $_GET['ajax'] === 'bulk') {
    @set_time_limit(0); // scanning all MT5 accounts can take >120s
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    $days  = max(1, min(90, (int)($_GET['days'] ?? 14)));
    $maxDurationSec = max(10, min(3600, (int)($_GET['maxDurationSec'] ?? 120)));

    try {
        // Fetch accounts directly from the MT5 manager (not the CRM DB)
        // Use '#' delimiter to avoid escaping issues with ']' inside character classes
        $group = preg_replace('#[^A-Za-z0-9_.*/\\\\\-]#', '', $_GET['group'] ?? '*') ?: '*';
        $bulk  = _apiReq('GET', "/api/riskanalysis/bulk-mt5?group=".urlencode($group)."&days={$days}&maxDurationSec={$maxDurationSec}", null, 600);

        if (!empty($bulk['error'])) {
            http_response_code(500);
            echo json_encode(['error' => $bulk['error']]);
            exit;
        }

        $results = $bulk['accounts'] ?? [];

        // Enrich flagged accounts with CRM client names where available
        $logins = array_filter(array_map(fn($r) => (int)($r['login'] ?? 0), $results));
        $nameMap = [];
        if (!empty($logins)) {
            $in = implode(',', $logins);
            foreach (dbRows("SELECT mt5_login, first_name, last_name, email FROM crm_clients WHERE mt5_login IN ({$in})") as $c) {
                $nameMap[(int)$c->mt5_login] = [
                    'name'  => mb_convert_encoding($c->first_name.' '.$c->last_name, 'UTF-8', 'UTF-8, ISO-8859-1'),
                    'email' => mb_convert_encoding((string)$c->email, 'UTF-8', 'UTF-8, ISO-8859-1'),
                ];
            }
            foreach (dbRows("SELECT ca.mt5_login, c.first_name, c.last_name, c.email FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id WHERE ca.mt5_login IN ({$in})") as $c) {
                $nameMap[(int)$c->mt5_login] ??= [
                    'name'  => mb_convert_encoding($c->first_name.' '.$c->last_name, 'UTF-8', 'UTF-8, ISO-8859-1'),
                    'email' => mb_convert_encoding((string)$c->email, 'UTF-8', 'UTF-8, ISO-8859-1'),
                ];
            }
        }

        foreach ($results as &$r) {
            $l = (int)($r['login'] ?? 0);
            if (isset($nameMap[$l])) {
                $r['clientName']  = $nameMap[$l]['name'];
                $r['clientEmail'] = $nameMap[$l]['email'];
            } else {
                // Not in CRM — use MT5 name/email directly
                $r['clientName']  = mb_convert_encoding((string)($r['mt5Name']  ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
                $r['clientEmail'] = mb_convert_encoding((string)($r['mt5Email'] ?? ''), 'UTF-8', 'UTF-8, ISO-8859-1');
            }
        }
        unset($r);

        $out = json_encode([
            'results' => $results,
            'count'   => $bulk['count']        ?? count($results),
            'scanned' => $bulk['scannedTotal'] ?? 0,
            'days'    => $days,
        ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        echo $out !== false ? $out : json_encode(['error' => 'JSON encoding error: '.json_last_error_msg()]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

ob_start(); ?>
<div class="page-hdr">
  <div><h1><i class="fa-solid fa-magnifying-glass-chart"></i> Robot &amp; Scalping Scan</h1>
  <div style="font-size:13px;color:var(--fg2)">Detect automated EA/robot traders and scalpers using MT5 deal history</div></div>
</div>

<!-- â"€â"€ Tabs â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<div class="tabs" id="raTabs">
  <button class="tab-btn active" data-tab="single" type="button"><i class="fa-solid fa-user"></i> Single Account</button>
  <button class="tab-btn" data-tab="bulk" type="button"><i class="fa-solid fa-list-check"></i> Bulk Scan</button>
</div>

<!-- â•â• SINGLE ACCOUNT TAB â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<div id="tab-single">
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-magnifying-glass"></i> Analyse Account</h2></div>
    <form id="singleForm">
      <div class="form-row ra-form-grid">
        <div class="form-group">
          <label class="form-label">MT5 Login</label>
          <input type="number" id="loginInput" class="form-control" placeholder="e.g. 1000001" min="1" required>
        </div>
        <div class="form-group">
          <label class="form-label">Analysis Period</label>
          <select id="daysInput" class="form-control">
            <option value="1">Last 24 hours</option>
            <option value="3">Last 3 days</option>
            <option value="7">Last 7 days</option>
            <option value="14">Last 14 days</option>
            <option value="30" selected>Last 30 days</option>
            <option value="60">Last 60 days</option>
            <option value="90">Last 90 days</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Scalp Threshold (seconds)</label>
          <select id="maxDurationInput" class="form-control">
            <option value="30">30 seconds</option>
            <option value="60">1 minute</option>
            <option value="120" selected>2 minutes</option>
            <option value="180">3 minutes</option>
            <option value="300">5 minutes</option>
            <option value="600">10 minutes</option>
          </select>
        </div>
        <div class="form-group" style="display:flex;align-items:flex-end">
          <button type="submit" class="btn btn-primary" id="analyseBtn" style="width:100%">
            <i class="fa-solid fa-magnifying-glass"></i> Analyse
          </button>
        </div>
      </div>
    </form>
  </div>

  <div id="singleLoading" style="display:none;text-align:center;padding:40px 0">
    <i class="fa-solid fa-spinner fa-spin" style="font-size:2rem;color:var(--acc)"></i>
    <p style="margin-top:10px;color:var(--fg2)">Fetching deal history&hellip;</p>
  </div>

  <div id="singleError" class="alert alert-danger" style="display:none"></div>

  <div id="singleResult" style="display:none">
    <div style="display:flex;justify-content:flex-end;margin-bottom:12px">
      <button type="button" class="btn btn-outline" onclick="downloadReport()">
        <i class="fa-solid fa-file-arrow-down"></i> Download Report
      </button>
    </div>
    <div class="grid-2" style="margin-bottom:18px">
      <!-- Robot card -->
      <div class="card" id="robotCard">
        <div class="card-header">
          <h2><i class="fa-solid fa-robot"></i> Robot / EA Detection</h2>
          <span id="robotBadge" class="badge"></span>
        </div>
        <div class="ra-stats-row">
          <div>
            <div class="ra-stat-val" id="robotScore">&mdash;</div>
            <div class="ra-stat-label">Risk Score</div>
          </div>
          <div>
            <div class="ra-stat-val" id="robotTradeCount">&mdash;</div>
            <div class="ra-stat-label">Trades analysed</div>
          </div>
          <div>
            <div class="ra-stat-val" id="robotTradesDay">&mdash;</div>
            <div class="ra-stat-label">Trades/Day</div>
          </div>
        </div>
        <table>
          <tbody>
            <tr><td style="color:var(--fg2);padding:5px 8px">Expert Reason %</td><td id="robotExpertPct" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Numeric Comment %</td><td id="robotNumCommentPct" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Night Trading %</td><td id="robotNightPct" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Interval Regularity (CV)</td><td id="robotIntervalCV" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
          </tbody>
        </table>
      </div>

      <!-- Scalping card -->
      <div class="card" id="scalpCard">
        <div class="card-header">
          <h2><i class="fa-solid fa-bolt"></i> Scalping Detection</h2>
          <span id="scalpBadge" class="badge"></span>
        </div>
        <div class="ra-stats-row">
          <div>
            <div class="ra-stat-val" id="scalpRatio">&mdash;</div>
            <div class="ra-stat-label">Scalp Ratio</div>
          </div>
          <div>
            <div class="ra-stat-val" id="scalpCount">&mdash;</div>
            <div class="ra-stat-label">Scalp Trades</div>
          </div>
          <div>
            <div class="ra-stat-val" id="scalpUltra">&mdash;</div>
            <div class="ra-stat-label">Ultra (&lt;60s)</div>
          </div>
        </div>
        <table>
          <tbody>
            <tr><td style="color:var(--fg2);padding:5px 8px">Avg Duration</td><td id="scalpAvgDur" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Median Duration</td><td id="scalpMedDur" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Scalp Win Rate</td><td id="scalpWinRate" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Avg Scalp Profit</td><td id="scalpAvgProfit" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Avg Non-Scalp Profit</td><td id="scalpAvgNonProfit" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Closed Trades</td><td id="scalpTotal" style="padding:5px 8px;font-weight:600">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Profitable Scalp Trades</td><td id="scalpProfitCount" style="padding:5px 8px;font-weight:600;color:var(--green)">&mdash;</td></tr>
            <tr><td style="color:var(--fg2);padding:5px 8px">Total Profit (Profitable)</td><td id="scalpTotalProfitAmt" style="padding:5px 8px;font-weight:600;color:var(--green)">&mdash;</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Client info bar -->
    <div class="alert alert-info" id="clientInfoBar" style="display:flex;gap:20px;flex-wrap:wrap;align-items:center">
      <span><strong>Login:</strong> <span id="infoLogin">&mdash;</span></span>
      <span><strong>Name:</strong> <span id="infoName">&mdash;</span></span>
      <span><strong>Email:</strong> <span id="infoEmail">&mdash;</span></span>
      <span><strong>Phone:</strong> <span id="infoPhone">&mdash;</span></span>
      <span><strong>Country:</strong> <span id="infoCountry">&mdash;</span></span>
      <span><strong>Status:</strong> <span id="infoStatus">&mdash;</span></span>
      <span><strong>Client Since:</strong> <span id="infoSince">&mdash;</span></span>
      <span><strong>Period:</strong> <span id="infoDays">&mdash;</span> days analysed</span>
      <span id="infoViewLink"></span>
    </div>

    <div class="grid-2" style="margin-top:12px">
      <div class="card">
        <div class="card-header"><h2><i class="fa-solid fa-lightbulb"></i> Robot Evidence</h2></div>
        <div style="font-size:12px;color:var(--fg2);margin-bottom:8px"><strong>Status:</strong> <span id="robotReason">&mdash;</span></div>
        <div style="font-size:12px;color:var(--fg2);margin-bottom:6px"><strong>Matched Signals</strong></div>
        <ul id="robotSignals" style="margin:0;padding-left:18px"></ul>
        <div style="font-size:12px;color:var(--fg2);margin:10px 0 6px"><strong>Sample Comments</strong></div>
        <div id="robotComments" style="display:flex;gap:6px;flex-wrap:wrap"></div>
      </div>

      <div class="card">
        <div class="card-header"><h2><i class="fa-solid fa-gauge-high"></i> Scalping Details</h2></div>
        <div style="font-size:12px;color:var(--fg2);margin-bottom:8px"><strong>Status:</strong> <span id="scalpReason">&mdash;</span></div>
        <div style="font-size:12px;color:var(--fg2)"><strong>Threshold:</strong> <span id="scalpThreshold">&mdash;</span></div>
      </div>
    </div>

    <div class="card" style="margin-top:12px">
      <div class="card-header"><h2><i class="fa-solid fa-stopwatch"></i> Trades Closed Within <span id="scalpThresholdLabel">2 Minutes</span></h2></div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Close Time (UTC)</th>
              <th>Symbol</th>
              <th>Position ID</th>
              <th>Close Deal ID</th>
              <th>Duration</th>
              <th>Profit</th>
            </tr>
          </thead>
          <tbody id="scalpTradesBody">
            <tr><td colspan="6" style="text-align:center;color:var(--fg2);padding:16px">Run analysis to load trades.</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div><!-- /tab-single -->

<!-- â•â• BULK SCAN TAB â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<div id="tab-bulk" style="display:none">
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-list-check"></i> Bulk Scan</h2></div>
    <form id="bulkForm">
      <div class="form-row ra-form-grid">
        <div class="form-group">
          <label class="form-label">Analysis Period</label>
          <select id="bulkDaysInput" class="form-control">
            <option value="1">Last 24 hours</option>
            <option value="3">Last 3 days</option>
            <option value="7">Last 7 days</option>
            <option value="14" selected>Last 14 days</option>
            <option value="30">Last 30 days</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">MT5 Group</label>
          <input type="text" id="bulkGroupInput" class="form-control" value="*" placeholder="* = all groups, e.g. real\usd">
        </div>
        <div class="form-group">
          <label class="form-label">Scalp Threshold (seconds)</label>
          <select id="bulkMaxDurationInput" class="form-control">
            <option value="30">30 seconds</option>
            <option value="60">1 minute</option>
            <option value="120" selected>2 minutes</option>
            <option value="180">3 minutes</option>
            <option value="300">5 minutes</option>
            <option value="600">10 minutes</option>
          </select>
        </div>
        <div class="form-group" style="display:flex;align-items:flex-end;gap:10px">
          <button type="submit" class="btn btn-warning" id="bulkBtn" style="flex:1">
            <i class="fa-solid fa-list-check"></i> Run Bulk Scan
          </button>
        </div>
      </div>
      <p style="font-size:12px;color:var(--fg2);margin:0"><i class="fa-solid fa-circle-info"></i> Fetches all accounts from the MT5 manager for the selected group. Use <code>*</code> for all groups. Large groups may take 1&ndash;2 min.</p>
    </form>
  </div>

  <div id="bulkLoading" style="display:none;text-align:center;padding:40px 0">
    <i class="fa-solid fa-spinner fa-spin" style="font-size:2rem;color:var(--ora)"></i>
    <p style="margin-top:10px;color:var(--fg2)">Scanning accounts&hellip;</p>
  </div>
  <div id="bulkError" class="alert alert-danger" style="display:none"></div>

  <div id="bulkResult" style="display:none">
    <div class="ra-bulk-filters">
      <span id="bulkSummaryText" style="font-size:13px;color:var(--fg2);width:100%"></span>
      <input type="text" id="bulkFilter" class="form-control" placeholder="Filter by name / login&hellip;">
      <select id="bulkTypeFilter" class="form-control">
        <option value="all" selected>All Flagged</option>
        <option value="robot">Robots Only</option>
        <option value="scalper">Scalpers Only</option>
        <option value="both">Robot + Scalper</option>
      </select>
      <select id="bulkConfidenceFilter" class="form-control">
        <option value="all" selected>Any Confidence</option>
        <option value="high">High Confidence</option>
        <option value="medium_high">Medium + High</option>
      </select>
      <select id="bulkSortBy" class="form-control">
        <option value="score_desc" selected>Sort: Risk Score (High to Low)</option>
        <option value="score_asc">Sort: Risk Score (Low to High)</option>
        <option value="scalp_desc">Sort: Scalp % (High to Low)</option>
        <option value="scalp_asc">Sort: Scalp % (Low to High)</option>
        <option value="trades_desc">Sort: Trades (High to Low)</option>
        <option value="trades_asc">Sort: Trades (Low to High)</option>
      </select>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Login</th>
            <th>Name</th>
            <th>Robot?</th>
            <th>Score</th>
            <th>Confidence</th>
            <th>Top Signal</th>
            <th>Scalper?</th>
            <th>Scalp %</th>
            <th>Avg Duration</th>
            <th>Closed Trades</th>
            <th>Trades</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody id="bulkTbody"></tbody>
      </table>
    </div>
  </div>
</div><!-- /tab-bulk -->

<style>
/* ── Risk Analysis page styles ── */
#robotCard { border-color: var(--glass-bor); transition: border-color .3s; }
#scalpCard { border-color: var(--glass-bor); transition: border-color .3s; }
.ra-card-robot  { border-color: var(--bor-red)   !important; }
.ra-card-warn   { border-color: var(--bor-ora)   !important; }
.ra-card-clean  { border-color: var(--bor-green) !important; }
.badge-scalp-yes { background:var(--red-g);   color:var(--red);   border:1px solid rgba(248,113,113,.18) }
.badge-scalp-no  { background:var(--green-g); color:var(--green); border:1px solid rgba(52,211,153,.18)  }

/* Form grid — 4 cols desktop */
.ra-form-grid { display:grid; grid-template-columns:1fr 1fr 1fr 1fr; gap:14px; }

/* Stat row inside cards — 3 cols */
.ra-stats-row { display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px; text-align:center; margin-bottom:16px; }
.ra-stat-val  { font-size:1.6rem; font-weight:700; }
.ra-stat-label{ font-size:11px; color:var(--fg2); }

/* Bulk filter bar */
.ra-bulk-filters { display:flex; align-items:center; gap:12px; margin-bottom:12px; flex-wrap:wrap; }
.ra-bulk-filters .form-control { max-width:240px; flex:1 1 auto; min-width:140px; }

/* Client info bar tweaks */
#clientInfoBar { font-size:13px; }

/* ── Tablet ≤ 900px ── */
@media(max-width:900px){
  .ra-form-grid { grid-template-columns:1fr 1fr; }
}

/* ── Mobile ≤ 768px ── */
@media(max-width:768px){
  /* Form: single column */
  .ra-form-grid { grid-template-columns:1fr; gap:10px; }

  /* Tabs: smaller font, full width */
  #raTabs { flex-wrap:wrap; gap:6px; }
  #raTabs .tab-btn { flex:1 1 auto; font-size:13px; padding:8px 12px; text-align:center; }

  /* Stat rows: keep 3-col but reduce size */
  .ra-stats-row { gap:8px; }
  .ra-stat-val  { font-size:1.2rem; }
  .ra-stat-label{ font-size:10px; }

  /* Client info bar: stack vertically */
  #clientInfoBar { flex-direction:column; gap:6px; align-items:flex-start; font-size:12px; padding:12px 14px; }

  /* Bulk filters: stack */
  .ra-bulk-filters { flex-direction:column; align-items:stretch; gap:8px; }
  .ra-bulk-filters .form-control { max-width:100%; }

  /* Download report button */
  #singleResult > div:first-child { justify-content:flex-start; }
}

/* ── Small mobile ≤ 480px ── */
@media(max-width:480px){
  .ra-stats-row { grid-template-columns:1fr 1fr 1fr; gap:6px; }
  .ra-stat-val  { font-size:1rem; }

  /* Evidence tables inside cards */
  .card table td, .card table th { padding:4px 6px; font-size:11px; }
}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// â"€â"€ Tab switching â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
document.querySelectorAll('#raTabs .tab-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('#raTabs .tab-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    const which = btn.dataset.tab;
    document.getElementById('tab-single').style.display = which === 'single' ? 'block' : 'none';
    document.getElementById('tab-bulk').style.display   = which === 'bulk'   ? 'block' : 'none';
  });
});

// â"€â"€ Helpers â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
function fmtDuration(sec) {
  if (!sec && sec !== 0) return '\u2014';
  if (sec < 60)   return Math.round(sec) + 's';
  if (sec < 3600) return Math.floor(sec/60) + 'm ' + Math.round(sec%60) + 's';
  return (sec/3600).toFixed(1) + 'h';
}
function fmtPct(v) { return (v !== null && v !== undefined) ? (v*100).toFixed(1)+'%' : '\u2014'; }
function fmtMoney(v) {
  if (v === null || v === undefined || Number.isNaN(Number(v))) return '\u2014';
  return (Number(v) >= 0 ? '+' : '') + Number(v).toFixed(2);
}
function fmtDateUTC(v) {
  if (!v) return '\u2014';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return String(v);
  return d.toISOString().replace('T', ' ').replace('Z', '');
}

function robotBadgeClass(isRobot, confidence) {
  if (!isRobot) return 'badge badge-green';
  if (confidence === 'high')   return 'badge badge-red';
  if (confidence === 'medium') return 'badge badge-orange';
  return 'badge badge-orange';
}
function robotBadgeText(isRobot, confidence) {
  if (!isRobot) return 'Clean';
  return 'Robot \u2014 ' + (confidence ? confidence.charAt(0).toUpperCase() + confidence.slice(1) : '?');
}
function show(id, disp) { document.getElementById(id).style.display = disp || 'block'; }
function hide(id)       { document.getElementById(id).style.display = 'none'; }

// â"€â"€ Single account form â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
document.getElementById('singleForm').addEventListener('submit', async e => {
  e.preventDefault();
  const login = parseInt(document.getElementById('loginInput').value);
  const days  = parseInt(document.getElementById('daysInput').value);
  const maxDur = parseInt(document.getElementById('maxDurationInput').value);
  if (!login) return;

  hide('singleResult'); hide('singleError'); show('singleLoading');
  document.getElementById('analyseBtn').disabled = true;

  try {
    const resp = await fetch('?ajax=1&login=' + login + '&days=' + days + '&maxDurationSec=' + maxDur);
    const text = await resp.text();
    hide('singleLoading');
    document.getElementById('analyseBtn').disabled = false;
    if (!text.trim()) throw new Error('Empty response \u2014 check PHP/Apache error logs.');
    const data = JSON.parse(text);

    if (data.error) {
      document.getElementById('singleError').textContent = 'API error: ' + data.error;
      show('singleError'); return;
    }

    const r = data.robot    || {};
    const s = data.scalping || {};

    // Robot card colouring
    const robotCard = document.getElementById('robotCard');
    robotCard.className = 'card ' + (r.isRobot ? (r.confidence==='high' ? 'ra-card-robot' : 'ra-card-warn') : 'ra-card-clean');

    const rb = document.getElementById('robotBadge');
    rb.className = robotBadgeClass(r.isRobot, r.confidence);
    rb.textContent = robotBadgeText(r.isRobot, r.confidence);

    document.getElementById('robotScore').textContent         = r.riskScore ?? '\u2014';
    document.getElementById('robotTradeCount').textContent    = r.tradeCount ?? '\u2014';
    document.getElementById('robotTradesDay').textContent     = (r.tradesPerDay != null) ? r.tradesPerDay.toFixed(1) : '\u2014';
    document.getElementById('robotExpertPct').textContent     = fmtPct(r.expertReasonRatio);
    document.getElementById('robotNumCommentPct').textContent = fmtPct(r.numericCommentRatio);
    document.getElementById('robotNightPct').textContent      = fmtPct(r.nightTradeRatio);
    document.getElementById('robotIntervalCV').textContent    = (r.intervalCV != null) ? r.intervalCV.toFixed(3) : '\u2014';

    // Scalping card colouring
    const scalpCard = document.getElementById('scalpCard');
    scalpCard.className = 'card ' + (s.isScalper ? 'ra-card-robot' : 'ra-card-clean');

    const sb = document.getElementById('scalpBadge');
    sb.className = 'badge ' + (s.isScalper ? 'badge-scalp-yes' : 'badge-scalp-no');
    sb.textContent = s.isScalper ? 'Scalper' : 'Not Scalper';

    document.getElementById('scalpRatio').textContent  = fmtPct(s.scalpRatio);
    document.getElementById('scalpCount').textContent  = s.scalpTradeCount ?? '\u2014';
    document.getElementById('scalpUltra').textContent  = s.ultraScalpCount ?? '\u2014';
    document.getElementById('scalpAvgDur').textContent = fmtDuration(s.avgDurationSec);
    document.getElementById('scalpMedDur').textContent = fmtDuration(s.medianDurationSec);
    document.getElementById('scalpWinRate').textContent= fmtPct(s.scalpWinRate);
    document.getElementById('scalpAvgProfit').textContent = fmtMoney(s.avgScalpProfit);
    document.getElementById('scalpAvgNonProfit').textContent = fmtMoney(s.avgNonScalpProfit);
    document.getElementById('scalpTotal').textContent  = s.totalClosedTrades ?? '\u2014';

    // Explanations and evidence panels
    document.getElementById('robotReason').textContent = r.reason || (r.isRobot ? 'Flagged by score and behavior signals' : 'No strong robot indicators');
    const robotSignals = document.getElementById('robotSignals');
    robotSignals.innerHTML = '';
    const sig = Array.isArray(r.signals) ? r.signals : [];
    if (sig.length) {
      sig.forEach(x => {
        const li = document.createElement('li');
        li.style.marginBottom = '4px';
        li.textContent = x;
        robotSignals.appendChild(li);
      });
    } else {
      robotSignals.innerHTML = '<li style="color:var(--fg2)">No matched robot signals for this period.</li>';
    }

    const commentsWrap = document.getElementById('robotComments');
    commentsWrap.innerHTML = '';
    const sampleComments = Array.isArray(r.sampleComments) ? r.sampleComments.filter(Boolean).slice(0, 6) : [];
    if (sampleComments.length) {
      sampleComments.forEach(c => {
        const chip = document.createElement('span');
        chip.className = 'badge badge-info';
        chip.textContent = c;
        commentsWrap.appendChild(chip);
      });
    } else {
      commentsWrap.innerHTML = '<span style="color:var(--fg2);font-size:12px">No trade comments available.</span>';
    }

    document.getElementById('scalpReason').textContent = s.reason || (s.isScalper ? 'Scalp ratio is above threshold' : 'Scalp ratio is below threshold');
    const respMaxDur = s.thresholds && s.thresholds.maxDurationSec != null ? s.thresholds.maxDurationSec : 120;
    const minRatio = s.thresholds && s.thresholds.minRatio != null ? s.thresholds.minRatio : 0.4;
    document.getElementById('scalpThreshold').textContent =
      'Scalp <= ' + respMaxDur + 's and scalper flag at >= ' + (minRatio * 100).toFixed(0) + '% of closed trades';

    // Update the threshold label in the trades table header
    const threshLabel = document.getElementById('scalpThresholdLabel');
    if (respMaxDur < 60) {
      threshLabel.textContent = respMaxDur + ' Seconds';
    } else if (respMaxDur === 60) {
      threshLabel.textContent = '1 Minute';
    } else {
      threshLabel.textContent = (respMaxDur / 60) + ' Minutes';
    }

    const scalpTradesBody = document.getElementById('scalpTradesBody');
    const scalpTrades = Array.isArray(s.scalpTrades) ? s.scalpTrades : [];
    const profitableScalpCount = scalpTrades.filter(t => (t.profit ?? 0) > 0).length;
    document.getElementById('scalpProfitCount').textContent = scalpTrades.length ? profitableScalpCount : '\u2014';
    const profitableScalpTotal = scalpTrades.filter(t => (t.profit ?? 0) > 0).reduce((sum, t) => sum + (t.profit ?? 0), 0);
    document.getElementById('scalpTotalProfitAmt').textContent = scalpTrades.length ? fmtMoney(profitableScalpTotal) : '\u2014';
    if (!scalpTrades.length) {
      scalpTradesBody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--fg2);padding:16px">No trades closed within the selected threshold in this period.</td></tr>';
    } else {
      scalpTradesBody.innerHTML = '';
      scalpTrades.forEach(t => {
        const tr = document.createElement('tr');
        tr.innerHTML =
          '<td>' + escHtml(fmtDateUTC(t.closeTime)) + '</td>' +
          '<td>' + escHtml(t.symbol || '\u2014') + '</td>' +
          '<td>' + escHtml(String(t.positionId ?? '\u2014')) + '</td>' +
          '<td>' + escHtml(String(t.closeDealId ?? '\u2014')) + '</td>' +
          '<td>' + escHtml(fmtDuration(t.durationSec)) + '</td>' +
          '<td>' + escHtml(fmtMoney(t.profit)) + '</td>';
        scalpTradesBody.appendChild(tr);
      });
    }

    document.getElementById('infoLogin').textContent   = login;
    document.getElementById('infoName').textContent    = data.clientName    || '\u2014';
    document.getElementById('infoEmail').textContent   = data.clientEmail   || '\u2014';
    document.getElementById('infoPhone').textContent   = data.clientPhone   || '\u2014';
    document.getElementById('infoCountry').textContent = (data.clientCity && data.clientCountry)
      ? data.clientCity + ', ' + data.clientCountry
      : (data.clientCountry || data.clientCity || '\u2014');
    const statusEl = document.getElementById('infoStatus');
    statusEl.textContent = '';
    const statusBadgeMap  = { active:'badge-green', pending:'badge-orange', suspended:'badge-red', closed:'badge-secondary', rejected:'badge-red', mt5_only:'badge-info' };
    const statusLabelMap  = { active:'Active', pending:'Pending', suspended:'Suspended', closed:'Closed', rejected:'Rejected', mt5_only:'MT5 Only (not in CRM)' };
    const sb2 = document.createElement('span');
    sb2.className = 'badge ' + (statusBadgeMap[data.clientStatus] || 'badge-info');
    sb2.textContent = statusLabelMap[data.clientStatus] || data.clientStatus || '\u2014';
    statusEl.appendChild(sb2);
    document.getElementById('infoSince').textContent   = data.clientSince   || '\u2014';
    document.getElementById('infoDays').textContent    = days;
    const viewLink = document.getElementById('infoViewLink');
    if (data.clientId) {
      viewLink.innerHTML = '<a href="client_view.php?id=' + escHtml(String(data.clientId)) + '" class="btn btn-xs btn-outline" target="_blank"><i class="fa-solid fa-arrow-up-right-from-square"></i> View Client</a>';
    } else {
      viewLink.innerHTML = '';
    }
    // Store for download report
    window._lastAnalysis = { login, days, data, r: data.robot, s: data.scalping };
    show('singleResult');

  } catch (err) {
    hide('singleLoading');
    document.getElementById('analyseBtn').disabled = false;
    document.getElementById('singleError').textContent = 'Request failed: ' + err.message;
    show('singleError');
  }
});

// â"€â"€ Bulk scan â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
// ── Download Report ──────────────────────────────────────────────────────────
function downloadReport() {
  const a = window._lastAnalysis;
  if (!a) return;
  const { login, days, data, r, s } = a;
  const now = new Date().toISOString().replace('T', ' ').replace('Z', ' UTC');

  const h = v => String(v ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  const pct = v => v != null ? (v * 100).toFixed(1) + '%' : '\u2014';
  const dur = v => { if (v == null) return '\u2014'; if (v < 60) return v.toFixed(1) + 's'; const m = Math.floor(v/60); return m + 'm ' + (v%60).toFixed(0) + 's'; };
  const mon = v => v != null ? (v >= 0 ? '+' : '') + v.toFixed(2) : '\u2014';

  const statusLabelMap = { active:'Active', pending:'Pending', suspended:'Suspended', closed:'Closed', rejected:'Rejected', mt5_only:'MT5 Only (not in CRM)' };
  const clientName    = data.clientName    || '\u2014';
  const clientEmail   = data.clientEmail   || '\u2014';
  const clientPhone   = data.clientPhone   || '\u2014';
  const clientCountry = (data.clientCity && data.clientCountry) ? data.clientCity + ', ' + data.clientCountry : (data.clientCountry || data.clientCity || '\u2014');
  const clientStatus  = statusLabelMap[data.clientStatus] || data.clientStatus || '\u2014';
  const clientSince   = data.clientSince   || '\u2014';
  const clientGroup   = data.clientGroup   || '';

  const robotStatus = r ? (r.isRobot   ? 'FLAGGED (' + (r.confidence||'').toUpperCase() + ')' : 'Clean') : '\u2014';
  const scalpStatus = s ? (s.isScalper ? 'FLAGGED' : 'Clean') : '\u2014';

  const signalsHtml = (Array.isArray(r?.signals) && r.signals.length)
    ? r.signals.map(x => '<li>' + h(x) + '</li>').join('')
    : '<li style="color:#888">No matched signals</li>';

  const commentsHtml = (Array.isArray(r?.sampleComments) && r.sampleComments.filter(Boolean).length)
    ? r.sampleComments.filter(Boolean).slice(0,6).map(c => '<code style="background:#eef;padding:2px 6px;border-radius:3px;font-size:12px">' + h(c) + '</code> ').join('')
    : '<span style="color:#888">No comments</span>';

  const scalpTrades = Array.isArray(s?.scalpTrades) ? s.scalpTrades : [];
  const scalpRowsHtml = scalpTrades.length
    ? scalpTrades.map(t => '<tr><td>' + h(fmtDateUTC(t.closeTime)) + '</td><td>' + h(t.symbol||'\u2014') + '</td><td>' + h(t.positionId??'\u2014') + '</td><td>' + h(t.closeDealId??'\u2014') + '</td><td>' + h(dur(t.durationSec)) + '</td><td style="color:' + (t.profit>=0?'#27ae60':'#e74c3c') + '">' + mon(t.profit) + '</td></tr>').join('')
    : '<tr><td colspan="6" style="color:#888;text-align:center">No trades closed within the selected threshold in this period.</td></tr>';

  const maxDur   = s?.thresholds?.maxDurationSec ?? 120;
  const minRatio = s?.thresholds?.minRatio ?? 0.4;

  const thresholdText = maxDur < 60 ? maxDur + ' Seconds' : (maxDur === 60 ? '1 Minute' : (maxDur/60) + ' Minutes');

  const htmlDoc = `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<title>Risk Report \u2014 Login ${login}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 13px; color: #222; margin: 0; padding: 20px; }
  h1 { font-size: 20px; margin: 0 0 4px; } h2 { font-size: 15px; border-bottom: 2px solid #dde; padding-bottom: 4px; margin: 18px 0 10px; }
  .meta { color: #888; font-size: 11px; margin-bottom: 20px; }
  .section { margin-bottom: 24px; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
  .card { border: 1px solid #dde; border-radius: 6px; padding: 14px; }
  table { border-collapse: collapse; width: 100%; font-size: 12px; }
  th { background: #f4f4f8; font-weight: 600; padding: 6px 10px; text-align: left; }
  td { padding: 5px 10px; border-bottom: 1px solid #eee; }
  code { font-size: 11px; }
  .flag  { color: #c0392b; font-weight: 700; }
  .clean { color: #27ae60; font-weight: 700; }
  ul { margin: 6px 0; padding-left: 18px; }
  li { margin-bottom: 3px; }
  @media print { body { padding: 0; } }
</style></head><body>
<h1>Risk Analysis Report \u2014 Login ${login}</h1>
<div class="meta">Generated: ${now} &nbsp;|&nbsp; Period: ${days} days analysed</div>

<div class="section">
  <h2>Client Information</h2>
  <table><tbody>
    <tr><td style="width:150px;color:#888">Name</td><td><strong>${h(clientName)}</strong></td>
        <td style="width:150px;color:#888">Email</td><td>${h(clientEmail)}</td></tr>
    <tr><td style="color:#888">Phone</td><td>${h(clientPhone)}</td>
        <td style="color:#888">Country</td><td>${h(clientCountry)}</td></tr>
    <tr><td style="color:#888">Status</td><td>${h(clientStatus)}</td>
        <td style="color:#888">Member Since</td><td>${h(clientSince)}</td></tr>
    ${clientGroup ? '<tr><td style="color:#888">MT5 Group</td><td colspan="3">' + h(clientGroup) + '</td></tr>' : ''}
  </tbody></table>
</div>

<div class="section grid2">
  <div class="card">
    <h2 style="margin-top:0">Robot / EA Detection</h2>
    <p><strong>Result:</strong> <span class="${r?.isRobot ? 'flag' : 'clean'}">${h(robotStatus)}</span></p>
    <table><tbody>
      <tr><td>Risk Score</td><td><strong>${r?.riskScore ?? '\u2014'}</strong></td></tr>
      <tr><td>Trades Analysed</td><td>${r?.tradeCount ?? '\u2014'}</td></tr>
      <tr><td>Trades / Day</td><td>${r?.tradesPerDay != null ? r.tradesPerDay.toFixed(2) : '\u2014'}</td></tr>
      <tr><td>Expert Reason %</td><td>${pct(r?.expertReasonRatio)}</td></tr>
      <tr><td>Numeric Comment %</td><td>${pct(r?.numericCommentRatio)}</td></tr>
      <tr><td>Night Trading %</td><td>${pct(r?.nightTradeRatio)}</td></tr>
      <tr><td>Interval CV</td><td>${r?.intervalCV != null ? r.intervalCV.toFixed(3) : '\u2014'}</td></tr>
    </tbody></table>
  </div>
  <div class="card">
    <h2 style="margin-top:0">Scalping Detection</h2>
    <p><strong>Result:</strong> <span class="${s?.isScalper ? 'flag' : 'clean'}">${h(scalpStatus)}</span></p>
    <table><tbody>
      <tr><td>Scalp Ratio</td><td><strong>${pct(s?.scalpRatio)}</strong></td></tr>
      <tr><td>Scalp Trades</td><td>${s?.scalpTradeCount ?? '\u2014'}</td></tr>
      <tr><td>Ultra (&lt;60 s)</td><td>${s?.ultraScalpCount ?? '\u2014'}</td></tr>
      <tr><td>Avg Duration</td><td>${dur(s?.avgDurationSec)}</td></tr>
      <tr><td>Median Duration</td><td>${dur(s?.medianDurationSec)}</td></tr>
      <tr><td>Scalp Win Rate</td><td>${pct(s?.scalpWinRate)}</td></tr>
      <tr><td>Avg Scalp Profit</td><td>${mon(s?.avgScalpProfit)}</td></tr>
      <tr><td>Avg Non-Scalp Profit</td><td>${mon(s?.avgNonScalpProfit)}</td></tr>
      <tr><td>Closed Trades</td><td>${s?.totalClosedTrades ?? '\u2014'}</td></tr>
      <tr><td>Profitable Scalp Trades</td><td>${scalpTrades.filter(t => (t.profit ?? 0) > 0).length || '\u2014'}</td></tr>
      <tr><td>Total Profit (Profitable)</td><td>${mon(scalpTrades.filter(t => (t.profit ?? 0) > 0).reduce((sum, t) => sum + (t.profit ?? 0), 0))}</td></tr>
      <tr><td>Threshold</td><td>Scalp &le; ${maxDur}s / flag at &ge; ${(minRatio*100).toFixed(0)}%</td></tr>
    </tbody></table>
  </div>
</div>

<div class="section">
  <h2>Robot Evidence</h2>
  <p><strong>Status:</strong> ${h(r?.reason || (r?.isRobot ? 'Flagged' : 'No strong robot indicators'))}</p>
  <p><strong>Matched Signals:</strong></p>
  <ul>${signalsHtml}</ul>
  <p><strong>Sample Trade Comments:</strong></p>
  <p>${commentsHtml}</p>
</div>

<div class="section">
  <h2>Trades Closed Within ${h(thresholdText)} (${scalpTrades.length})</h2>
  <table>
    <thead><tr><th>Close Time (UTC)</th><th>Symbol</th><th>Position ID</th><th>Close Deal ID</th><th>Duration</th><th>Profit</th></tr></thead>
    <tbody>${scalpRowsHtml}</tbody>
  </table>
</div>
</body></html>`;

  const blob = new Blob([htmlDoc], { type: 'text/html;charset=utf-8' });
  const url  = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = 'risk_report_' + login + '_' + new Date().toISOString().slice(0,10) + '.html';
  document.body.appendChild(anchor);
  anchor.click();
  setTimeout(() => { URL.revokeObjectURL(url); anchor.remove(); }, 500);
}

let bulkData = [];

function toNum(v, fallback = -1) {
  const n = Number(v);
  return Number.isFinite(n) ? n : fallback;
}

function confidenceRank(c) {
  if (c === 'high') return 3;
  if (c === 'medium') return 2;
  if (c === 'low') return 1;
  return 0;
}

function applyBulkView() {
  const q = (document.getElementById('bulkFilter').value || '').toLowerCase().trim();
  const typeFilter = document.getElementById('bulkTypeFilter').value;
  const confFilter = document.getElementById('bulkConfidenceFilter').value;
  const sortBy = document.getElementById('bulkSortBy').value;

  let rows = bulkData.slice();

  if (q) {
    rows = rows.filter(r => String(r.login || '').includes(q) || String(r.clientName || '').toLowerCase().includes(q));
  }

  if (typeFilter === 'robot') {
    rows = rows.filter(r => !!(r.robot && r.robot.isRobot));
  } else if (typeFilter === 'scalper') {
    rows = rows.filter(r => !!(r.scalping && r.scalping.isScalper));
  } else if (typeFilter === 'both') {
    rows = rows.filter(r => !!(r.robot && r.robot.isRobot) && !!(r.scalping && r.scalping.isScalper));
  }

  if (confFilter !== 'all') {
    rows = rows.filter(r => {
      const rank = confidenceRank((r.robot && r.robot.confidence) || 'none');
      return confFilter === 'high' ? rank >= 3 : rank >= 2;
    });
  }

  rows.sort((a, b) => {
    const ar = a.robot || {};
    const br = b.robot || {};
    const as = a.scalping || {};
    const bs = b.scalping || {};

    switch (sortBy) {
      case 'score_asc':
        return toNum(ar.riskScore, -1) - toNum(br.riskScore, -1);
      case 'scalp_desc':
        return toNum(bs.scalpRatio, -1) - toNum(as.scalpRatio, -1);
      case 'scalp_asc':
        return toNum(as.scalpRatio, -1) - toNum(bs.scalpRatio, -1);
      case 'trades_desc':
        return toNum(br.tradeCount, -1) - toNum(ar.tradeCount, -1);
      case 'trades_asc':
        return toNum(ar.tradeCount, -1) - toNum(br.tradeCount, -1);
      case 'score_desc':
      default:
        return toNum(br.riskScore, -1) - toNum(ar.riskScore, -1);
    }
  });

  renderBulkTable(rows);
}

document.getElementById('bulkForm').addEventListener('submit', async e => {
  e.preventDefault();
  const days  = document.getElementById('bulkDaysInput').value;

  hide('bulkResult'); hide('bulkError'); show('bulkLoading');
  document.getElementById('bulkBtn').disabled = true;

  try {
    const group = encodeURIComponent(document.getElementById('bulkGroupInput').value.trim() || '*');
    const resp = await fetch('?ajax=bulk&days=' + days + '&group=' + group + '&maxDurationSec=' + document.getElementById('bulkMaxDurationInput').value);
    const text = await resp.text();
    hide('bulkLoading');
    document.getElementById('bulkBtn').disabled = false;
    if (!text.trim()) throw new Error('Empty response \u2014 check PHP/Apache error logs.');
    const data = JSON.parse(text);

    if (data.error) {
      document.getElementById('bulkError').textContent = 'Error: ' + data.error;
      show('bulkError'); return;
    }

    bulkData = data.results || [];
    applyBulkView();

    const robots   = bulkData.filter(r => r.robot   && r.robot.isRobot).length;
    const scalpers = bulkData.filter(r => r.scalping && r.scalping.isScalper).length;
    const scanned = data.scanned || bulkData.length;
    document.getElementById('bulkSummaryText').textContent =
      bulkData.length + ' flagged out of ' + scanned + ' accounts scanned over ' + data.days + ' days \u2014 ' + robots + ' robot(s), ' + scalpers + ' scalper(s) found.';
    show('bulkResult');

  } catch (err) {
    hide('bulkLoading');
    document.getElementById('bulkBtn').disabled = false;
    document.getElementById('bulkError').textContent = 'Request failed: ' + err.message;
    show('bulkError');
  }
});

function renderBulkTable(rows) {
  const tbody = document.getElementById('bulkTbody');
  tbody.innerHTML = '';
  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="12" style="text-align:center;color:var(--fg2);padding:24px">No accounts found for this selection.</td></tr>';
    return;
  }
  rows.forEach(row => {
    const r = row.robot    || {};
    const s = row.scalping || {};
    const topSignal = Array.isArray(r.signals) && r.signals.length ? r.signals[0] : (r.reason || '\u2014');
    const tr = document.createElement('tr');
    tr.innerHTML =
      '<td><strong>' + (row.login ?? '&mdash;') + '</strong></td>' +
      '<td>' + escHtml(row.clientName || '&mdash;') + '</td>' +
      '<td><span class="' + robotBadgeClass(r.isRobot, r.confidence) + '">' + (r.isRobot ? 'Yes' : 'No') + '</span></td>' +
      '<td>' + (r.riskScore ?? '&mdash;') + '</td>' +
      '<td>' + (r.confidence ? r.confidence.charAt(0).toUpperCase()+r.confidence.slice(1) : '&mdash;') + '</td>' +
      '<td style="max-width:320px;white-space:normal">' + escHtml(topSignal) + '</td>' +
      '<td><span class="badge ' + (s.isScalper ? 'badge-scalp-yes' : 'badge-scalp-no') + '">' + (s.isScalper ? 'Yes' : 'No') + '</span></td>' +
      '<td>' + fmtPct(s.scalpRatio) + '</td>' +
      '<td>' + fmtDuration(s.avgDurationSec) + '</td>' +
      '<td>' + (s.totalClosedTrades ?? '&mdash;') + '</td>' +
      '<td>' + (r.tradeCount ?? '&mdash;') + '</td>' +
      '<td><button class="btn btn-xs btn-outline" onclick="drillDown(' + row.login + ')"><i class="fa-solid fa-arrow-up-right-from-square"></i> Detail</button></td>';
    tbody.appendChild(tr);
  });
}

function escHtml(s) {
  return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function drillDown(login) {
  document.querySelector('#raTabs [data-tab="single"]').click();
  document.getElementById('loginInput').value = login;
  document.getElementById('singleForm').dispatchEvent(new Event('submit', {cancelable:true,bubbles:true}));
}

document.getElementById('bulkFilter').addEventListener('input', applyBulkView);
document.getElementById('bulkTypeFilter').addEventListener('change', applyBulkView);
document.getElementById('bulkConfidenceFilter').addEventListener('change', applyBulkView);
document.getElementById('bulkSortBy').addEventListener('change', applyBulkView);
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
