<?php
include('../../db.php');
include('../../setresult.php');
include('../logaudit.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$mobile    = $Postdata['Mobile'] ?? '';
$comp      = $Postdata['CompanyID'] ?? '';
$reason    = $Postdata['Reason'] ?? '';
$userId    = $Postdata['LogedUsersId'] ?? '';
$userName  = $Postdata['LogedUsersName'] ?? '';

if (empty($mobile) || empty($comp)) {
    setresult(false, 'Mobile and CompanyID are required', null);
    exit;
}

$mobile   = mysqli_real_escape_string($conn, $mobile);
$comp     = mysqli_real_escape_string($conn, $comp);
$reason   = mysqli_real_escape_string($conn, $reason);
$userId   = mysqli_real_escape_string($conn, $userId);
$userName = mysqli_real_escape_string($conn, $userName);

// Check if already in DNC list
$checkSql = "SELECT Table_id FROM DNCList WHERE CompanyID='$comp' AND Mobile='$mobile' LIMIT 1";
$checkResult = mysqli_query($conn, $checkSql);

if ($checkResult && mysqli_num_rows($checkResult) >= 1) {
    setresult(false, 'This number is already in the DNC list', null);
    exit;
}

// Insert into DNC list
$stamp = date("Y-m-d G:i:s");
$insertSql = "INSERT INTO DNCList (Mobile, CompanyID, Reason, AddedBy, AddedByName, AddStamp)
              VALUES ('$mobile', '$comp', '$reason', '$userId', '$userName', '$stamp')";

$conn->query($insertSql);

if ($conn->affected_rows >= 1) {
    logaudit($conn, $comp, $userId, $userName, 'ADD_DNC', 'DNCList', $mobile, "Added to DNC. Reason: $reason");
    setresult(true, 'Number added to DNC list successfully', null);
} else {
    setresult(false, 'Failed to add number to DNC list', null);
}
?>
