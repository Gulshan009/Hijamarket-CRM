<?php
include('../../db.php');
include('../../setresult.php');
include('../logaudit.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$mobile  = $Postdata['Mobile'] ?? '';
$comp    = $Postdata['CompanyID'] ?? '';
$userId  = $Postdata['LogedUsersId'] ?? '';

if (empty($mobile) || empty($comp)) {
    setresult(false, 'Mobile and CompanyID are required', null);
    exit;
}

$mobile = mysqli_real_escape_string($conn, $mobile);
$comp   = mysqli_real_escape_string($conn, $comp);
$userId = mysqli_real_escape_string($conn, $userId);

$deleteSql = "DELETE FROM DNCList WHERE CompanyID='$comp' AND Mobile='$mobile'";
$conn->query($deleteSql);

if ($conn->affected_rows >= 1) {
    logaudit($conn, $comp, $userId, '', 'REMOVE_DNC', 'DNCList', $mobile, "Removed from DNC list");
    setresult(true, 'Number removed from DNC list successfully', null);
} else {
    setresult(false, 'Number not found in DNC list', null);
}
?>
