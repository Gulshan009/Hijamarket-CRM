<?php
include('../db.php');
include('../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) { setresult(false, 'No data', []); exit; }

$CompID    = $Postdata['CompanyID'] ?? '';
$UserID    = $Postdata['UserID']    ?? '';
$Operation = $Postdata['Operation'] ?? 'get'; // get | set
$Today     = date('Y-m-d');

// Ensure DailyTargets table exists
$createTable = "CREATE TABLE IF NOT EXISTS DailyTargets (
    Table_id      INT AUTO_INCREMENT PRIMARY KEY,
    CompanyID     VARCHAR(30)  NOT NULL,
    UserID        VARCHAR(60)  NOT NULL,
    CallTarget    INT          DEFAULT 50,
    ConvTarget    INT          DEFAULT 5,
    UpdateStamp   DATE,
    UNIQUE KEY uq_user_date (CompanyID, UserID)
)";
mysqli_query($conn, $createTable);

// ── SET target ────────────────────────────────────────────────────────────────
if ($Operation === 'set') {
    $CallTarget = (int)($Postdata['CallTarget'] ?? 50);
    $ConvTarget = (int)($Postdata['ConvTarget']  ?? 5);

    $q = "INSERT INTO DailyTargets (CompanyID, UserID, CallTarget, ConvTarget, UpdateStamp)
          VALUES ('$CompID','$UserID',$CallTarget,$ConvTarget,'$Today')
          ON DUPLICATE KEY UPDATE
              CallTarget  = $CallTarget,
              ConvTarget  = $ConvTarget,
              UpdateStamp = '$Today'";
    mysqli_query($conn, $q);
    setresult(true, 'Target saved', []);
    exit;
}

// ── GET target + today's actuals ──────────────────────────────────────────────
// Fetch target (or defaults if not set)
$callTarget = 50;
$convTarget  = 5;
$tRes = mysqli_query($conn, "SELECT CallTarget, ConvTarget FROM DailyTargets
    WHERE CompanyID='$CompID' AND UserID='$UserID'");
if ($tRes && $tRes->num_rows > 0) {
    $tRow       = $tRes->fetch_assoc();
    $callTarget = (int)$tRow['CallTarget'];
    $convTarget  = (int)$tRow['ConvTarget'];
}

// Today's calls made
$callRes = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM LeadResponse
    WHERE UserID='$UserID' AND CompanyID='$CompID'
      AND AddStamp >= '$Today 00:00:00' AND AddStamp <= '$Today 23:59:59'");
$callsMade = 0;
if ($callRes) {
    $callsMade = (int)$callRes->fetch_assoc()['cnt'];
}

// Today's conversions (Successfull result)
$convRes = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM LeadResponse
    WHERE UserID='$UserID' AND CompanyID='$CompID'
      AND LeadResult='Successfull'
      AND AddStamp >= '$Today 00:00:00' AND AddStamp <= '$Today 23:59:59'");
$convMade = 0;
if ($convRes) {
    $convMade = (int)$convRes->fetch_assoc()['cnt'];
}

$Result = [
    'CallTarget' => $callTarget,
    'ConvTarget'  => $convTarget,
    'CallsMade'  => $callsMade,
    'ConvMade'   => $convMade,
    'CallPct'    => $callTarget > 0 ? round($callsMade * 100 / $callTarget) : 0,
    'ConvPct'    => $convTarget  > 0 ? round($convMade  * 100 / $convTarget)  : 0,
];

setresult(true, 'OK', $Result);
?>
