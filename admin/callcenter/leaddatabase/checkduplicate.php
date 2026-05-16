<?php
include('../../db.php');
include('../../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$mobile = $Postdata['Mobile'] ?? '';
$comp   = $Postdata['CompanyID'] ?? '';

if (empty($mobile)) {
    setresult(false, 'Mobile number is required', null);
    exit;
}

$mobile = mysqli_real_escape_string($conn, $mobile);
$comp   = mysqli_real_escape_string($conn, $comp);

// Global duplicate check across all companies
$sql = "SELECT Table_id, FullName, Mobile, AltMobile, CompanyID, CompanyName, AddedBy, RespCount, LastResponse, LastPriority, GRepeateCount, AddStamp
        FROM LeadsDataBase
        WHERE Mobile='$mobile' OR AltMobile='$mobile'";

$result = mysqli_query($conn, $sql);
$leads = [];
$globalCount = 0;
$companyCount = 0;

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $leads[] = $row;
        $globalCount++;
        if (!empty($comp) && $row['CompanyID'] == $comp) {
            $companyCount++;
        }
    }
}

$isDuplicate = $globalCount > 0;

$data = [
    'isDuplicate'  => $isDuplicate,
    'globalCount'  => $globalCount,
    'companyCount' => $companyCount,
    'leads'        => $leads
];

setresult(true, 'Duplicate check completed', $data);
?>
