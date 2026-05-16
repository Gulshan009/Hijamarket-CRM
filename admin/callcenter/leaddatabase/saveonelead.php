<?php
include('../db.php');
include('../setresult.php');
include('../setupdateStamp.php');
include('../logaudit.php');

$message    = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) { die("No Data"); }

$CompanyID   = $Postdata['CompID']      ?? '';
$CompanyName = $Postdata['CompName']    ?? '';
$LogedID     = $Postdata['LogedID']     ?? '';
$LogedName   = $Postdata['LogedName']   ?? '';
$FullName    = $Postdata['FullName']    ?? '';
$Mobile      = $Postdata['Mobile']      ?? '';
$AltMobile   = $Postdata['AltMobile']   ?? '';
$Email       = $Postdata['EmailID']     ?? '';
$Profile     = $Postdata['Profile']     ?? '';
$Experience  = $Postdata['Expirence']   ?? '';
$Country     = $Postdata['Country']     ?? '';
$State       = $Postdata['State']       ?? '';
$City        = $Postdata['City']        ?? '';
$Departments = $Postdata['Department']  ?? '';
$DataCode    = $Postdata['DataCode']    ?? '';

$GRepeateCount = '1';
$CRepeateCount = '1';

$timezone    = new DateTimeZone('Asia/Kolkata');
$current_time = new DateTime('now', $timezone);
$AddStamp    = $current_time->format('Y-m-d H:i:s');

// ── Global duplicate count ────────────────────────────────────────────────────
$conditions = array();
if ($Email   != '') $conditions[] = "Email='$Email'";
if ($Mobile  != '') $conditions[] = "(Mobile='$Mobile' OR AltMobile='$Mobile')";
if ($AltMobile != '') $conditions[] = "(Mobile='$AltMobile' OR AltMobile='$AltMobile')";
$whereGlobal = count($conditions) ? implode(' OR ', $conditions) : '1';

$gResult = mysqli_query($conn, "SELECT COUNT(*) AS cnt FROM LeadsDataBase WHERE $whereGlobal");
if ($gResult) {
    $gRow = $gResult->fetch_assoc();
    $GRepeateCount = (int)($gRow['cnt'] ?? 0) + 1;
}

// ── Company duplicate count ───────────────────────────────────────────────────
$cResult = mysqli_query($conn,
    "SELECT COUNT(*) AS cnt FROM LeadsDataBase
     WHERE CompanyID='$CompanyID' AND ($whereGlobal)");
if ($cResult) {
    $cRow = $cResult->fetch_assoc();
    $CRepeateCount = (int)($cRow['cnt'] ?? 0) + 1;
}

// ── Insert ────────────────────────────────────────────────────────────────────
$insert_sql = "INSERT INTO LeadsDataBase
    (AddStamp, CompanyID, AddedBy, CompanyName, FullName, Mobile, AltMobile,
     Email, Profile, Experience, Country, State, City, Departments, DataCode,
     GRepeateCount, CRepeateCount)
    VALUES
    ('$AddStamp','$CompanyID','$LogedID','$CompanyName','$FullName','$Mobile',
     '$AltMobile','$Email','$Profile','$Experience','$Country','$State','$City',
     '$Departments','$DataCode','$GRepeateCount','$CRepeateCount')";

$result = mysqli_query($conn, $insert_sql);

if ($conn->affected_rows >= 1) {
    $newLeadId = $conn->insert_id;
    settableupdate($CompanyID, 'LeadsDataBase');
    logaudit($conn, $CompanyID, $LogedID, $LogedName,
             'LeadCreated', 'LeadsDataBase', (string)$newLeadId,
             "Lead: $FullName | Mobile: $Mobile | Dept: $Departments | Source: $DataCode");
    $Resultdata['LeadID'] = $newLeadId;
    $Resultdata['GRepeateCount'] = $GRepeateCount;
    $Resultdata['CRepeateCount'] = $CRepeateCount;
    $message = 'Lead saved successfully';
    setresult(true, $message, $Resultdata);
} else {
    $message = 'Failed to save lead';
    setresult(false, $message, $Resultdata);
}
?>
