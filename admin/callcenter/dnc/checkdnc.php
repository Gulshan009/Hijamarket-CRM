<?php
include('../../db.php');
include('../../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$mobile = $Postdata['Mobile'] ?? '';
$comp   = $Postdata['CompanyID'] ?? '';

if (empty($mobile) || empty($comp)) {
    setresult(false, 'Mobile and CompanyID are required', null);
    exit;
}

$mobile = mysqli_real_escape_string($conn, $mobile);
$comp   = mysqli_real_escape_string($conn, $comp);

$sql = "SELECT Table_id, Mobile, Reason, AddedByName, AddStamp
        FROM DNCList
        WHERE CompanyID='$comp' AND Mobile='$mobile'
        LIMIT 1";

$result = mysqli_query($conn, $sql);

if ($result && mysqli_num_rows($result) >= 1) {
    $row = mysqli_fetch_assoc($result);
    $data = [
        'isDNC'    => true,
        'reason'   => $row['Reason'],
        'addedBy'  => $row['AddedByName'],
        'addedOn'  => $row['AddStamp']
    ];
    setresult(true, 'Number is on the DNC list', $data);
} else {
    $data = [
        'isDNC'   => false,
        'reason'  => '',
        'addedBy' => '',
        'addedOn' => ''
    ];
    setresult(true, 'Number is not on the DNC list', $data);
}
?>
