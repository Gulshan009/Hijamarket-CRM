Add-Type -AssemblyName System.Web
$jar = New-Object System.Net.CookieContainer

function Crm-Get($url) {
    $req = [System.Net.HttpWebRequest]::Create($url)
    $req.CookieContainer = $jar
    $req.AllowAutoRedirect = $true
    try {
        $resp = $req.GetResponse()
        $html = (New-Object System.IO.StreamReader($resp.GetResponseStream())).ReadToEnd()
        $resp.Close()
        return @{ url=$resp.ResponseUri.ToString(); html=$html; ok=$true }
    } catch { return @{ url="ERROR"; html=""; ok=$false } }
}

# ── Login ──────────────────────────────────────────────────────────────────────
$pg1  = Crm-Get "http://localhost/login.php"
$csrf = [regex]::Match($pg1.html, 'name="_csrf" value="([^"]+)"').Groups[1].Value

$req2 = [System.Net.HttpWebRequest]::Create("http://localhost/login.php")
$req2.Method = "POST"; $req2.ContentType = "application/x-www-form-urlencoded"
$req2.CookieContainer = $jar; $req2.AllowAutoRedirect = $true
$body  = "username=xacusd&password=Admin%401234&_csrf=$([uri]::EscapeDataString($csrf))"
$bytes = [System.Text.Encoding]::UTF8.GetBytes($body)
$req2.ContentLength = $bytes.Length
$req2.GetRequestStream().Write($bytes,0,$bytes.Length)
$resp2 = $req2.GetResponse()
$null  = (New-Object System.IO.StreamReader($resp2.GetResponseStream())).ReadToEnd()
$resp2.Close()
Write-Host "Logged in as xacusd → $($resp2.ResponseUri.PathAndQuery)" -ForegroundColor Cyan
Write-Host ""

# ── Pages to verify ────────────────────────────────────────────────────────────
$pages = @(
    @{u="ct_masters.php";            n="CT Masters (profiles)";         needle="Alice CT|Carol MAM|Eva PAMM|display_name"},
    @{u="ct_subscriptions.php";      n="CT Subscriptions";              needle="900909494911|Bob|follower|ratio"},
    @{u="copy_trading.php";          n="Copy Trading (admin)";          needle="900909494910|Alice|master|BTCUSD|sub"},
    @{u="ib_wallets.php";            n="IB Wallets";                    needle="IB One|IB Two|IB Three|comm_balance|14\.25"},
    @{u="ib_trade_commissions.php";  n="IB Trade Commissions";          needle="BTCUSD|900909494|commission|lots"},
    @{u="ib_group_commissions.php";  n="IB Lot Commission Rates";       needle="SUC-STANDARD|3\.00|lot_rate|level"},
    @{u="trading_accounts.php";      n="Trading Accounts (admin)";      needle="900909494|Alice|Carol|STANDARD"},
    @{u="ct_master_stats.php";       n="CT Master Stats";               needle="Alice|Carol|Eva|followers|profit|aum"},
    @{u="ib_analytics.php";          n="IB Analytics";                  needle="IB One|IB Two|commission|analytics"},
    @{u="ib_withdrawals.php";        n="IB Withdrawals";                needle="IB Two|approved|11\.4|bank"},
    @{u="commission_rates.php";      n="Commission Rate Matrix";        needle="STANDARD|ECN|VIP|asset_class"}
)

$pass = 0; $fail = 0; $warn = 0
foreach ($pg in $pages) {
    $res = Crm-Get "http://localhost/$($pg.u)"
    if ($res.url -match "login") {
        Write-Host "  [SESSION LOST] $($pg.n)" -ForegroundColor Red
        $fail++; continue
    }
    $phpErr = $res.html -match "Fatal error|Uncaught Exception|Parse error"
    $found  = $res.html -match $pg.needle
    if ($phpErr) {
        Write-Host "  [PHP ERROR   ] $($pg.n)" -ForegroundColor Red; $fail++
    } elseif ($found) {
        Write-Host "  [PASS        ] $($pg.n)" -ForegroundColor Green; $pass++
    } else {
        Write-Host "  [LOADS-NODATA] $($pg.n)  (page loads but expected data not matched)" -ForegroundColor Yellow; $warn++
    }
}

Write-Host ""
Write-Host "Results: $pass passed  $warn loaded-no-match  $fail failed" -ForegroundColor Cyan

# ── Sample data check: IB commissions from DB ─────────────────────────────────
Write-Host ""
Write-Host "── IB Commission Summary (from DB via PHP) ──" -ForegroundColor Cyan
$phpScript = @'
define("RUNNING_CRON",true);
require_once "c:/crm/config.php";
$rows = dbRows("SELECT i.name, SUM(c.amount) as total, COUNT(*) as cnt
                FROM crm_ib_commissions c JOIN crm_ibs i ON i.id=c.ib_id
                WHERE i.email LIKE '%e2e@test.local' AND c.symbol LIKE '%BTC%'
                GROUP BY i.id, i.name ORDER BY i.id");
foreach($rows as $r) printf("  %-30s %d BTCUSD.m commissions  total=$%.2f\n", $r->name, $r->cnt, $r->total);

$wallets = dbRows("SELECT i.name, w.comm_balance, w.wallet_balance, w.total_earned
                   FROM crm_ib_wallets w JOIN crm_ibs i ON i.id=w.ib_id
                   WHERE i.email LIKE '%e2e@test.local'");
echo PHP_EOL."IB Wallet Balances:".PHP_EOL;
foreach($wallets as $w) printf("  %-30s comm=\$%-8.2f wallet=\$%-8.2f earned=\$%.2f\n",
    $w->name, $w->comm_balance, $w->wallet_balance, $w->total_earned);
'@
php -r $phpScript

# ── CT history from API ────────────────────────────────────────────────────────
Write-Host ""
Write-Host "── Copy Trading History (via MT5 API) ──" -ForegroundColor Cyan
$h = @{"X-Api-Key"="K-Z8OuJa"}
$logs = (Invoke-RestMethod "http://localhost:5199/api/CopyTrading/logs/master/900909494910" -Headers $h)
Write-Host "  Alice CT master logs: $($logs.count) entries (BTCUSD.m copies)"
$logs.logs | Select-Object -First 3 | ForEach-Object {
    Write-Host "    master=$($_.masterLogin) follower=$($_.followerLogin) sym=$($_.symbol) vol=$($_.followerVolume)"
}

$mam = (Invoke-RestMethod "http://localhost:5199/api/CopyTrading/logs/master/900909494912" -Headers $h)
Write-Host "  Carol MAM master logs: $($mam.count) entries"

$pamm = (Invoke-RestMethod "http://localhost:5199/api/CopyTrading/logs/master/900909494914" -Headers $h)
Write-Host "  Eva PAMM master logs: $($pamm.count) entries"

Write-Host ""
Write-Host "── Final MT5 Balances ──" -ForegroundColor Cyan
foreach ($pair in @("900909494910:Alice(CT)","900909494911:Bob(CT-follower)","900909494912:Carol(MAM)","900909494913:David(MAM-follower)","900909494914:Eva(PAMM)")) {
    $login,$name = $pair -split ":"
    $acc = Invoke-RestMethod "http://localhost:5199/api/Account/$login" -Headers $h
    Write-Host "  $name  #$login  bal=`$$($acc.balance)  eq=`$$($acc.equity)"
}
