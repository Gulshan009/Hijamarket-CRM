<?php
include('../db.php');
include ('../setresult.php');
include ('../setupdateStamp.php');
include ('../logaudit.php');

$ResultMsj = "No Data Found...";
$timezone = new DateTimeZone('Asia/Kolkata');
$current_time = new DateTime('now' , $timezone );
$Date_Only = $current_time -> format('Y-m-d') ;
$AddStamp = $current_time -> format('Y-m-d G:i:s') ;
$sql = "";

function proper($value){
    return ucwords(strtolower($value));
}

function namake($value){
    if($value =='' or $value == null){
        return 'NA';
    }else{
        return $value;
    }
    
}


$PostdataList = json_decode(file_get_contents('php://input'), true);
if($PostdataList == null){ die("No Data"); }



foreach($PostdataList as$Onedata ){
$TableID = ($Onedata['TableId']);
$CompanyID = ($Onedata['CompID']);
$CompanyName = ($Onedata['CompName']);
$LogedID = ($Onedata['LogedID']);
$LogedName = ($Onedata['LogedName']);
$FullName = proper($Onedata['FullName']);
$Mobile = proper($Onedata['Mobile']);
$AltMobile = proper($Onedata['AltMobile']);
$Email = strtolower($Onedata['EmailID']);
$Profile = proper($Onedata['Profile']);
$Experience = proper($Onedata['Expirence']);
$Country = proper($Onedata['Country']);
$State = proper($Onedata['State']);
$City = proper($Onedata['City']);
$Departments = proper($Onedata['Department']);
$DataCode = ($Onedata['DataCode']);
$GRepeateCount = "1";
$CRepeateCount = "1";

$gconds = [];
if($Email != '')    $gconds[] = "Email = '$Email'";
if($Mobile != '')   $gconds[] = "(Mobile = '$Mobile' OR AltMobile = '$Mobile')";
if($AltMobile != '') $gconds[] = "(Mobile = '$AltMobile' OR AltMobile = '$AltMobile')";
$gWhere = !empty($gconds) ? implode(' OR ', $gconds) : '1=0';

$GRepeateQue = "SELECT COUNT(FullName) as 'GRepeateCount' FROM LeadsDataBase WHERE $gWhere;";
try {
    $result = mysqli_query($conn, $GRepeateQue);
    if($result && $result->num_rows >= 1){
        $row = $result->fetch_assoc();
        $GRepeateCount = $row['GRepeateCount'];
        $GRepeateCount++;
        $result->free();
    }
} catch (\Throwable $e) { file_put_contents($logFile, date('Y-m-d H:i:s')." GREPEATE_ERR=".$e->getMessage()."\n", FILE_APPEND); }

// Company duplicate count: mobile-only (email is often a shared/dummy value in imports)
$cconds = [];
if($Mobile   != '') $cconds[] = "(Mobile = '$Mobile' OR AltMobile = '$Mobile')";
if($AltMobile != '') $cconds[] = "(Mobile = '$AltMobile' OR AltMobile = '$AltMobile')";
$cWhere = !empty($cconds)
    ? '(' . implode(' OR ', $cconds) . ') AND CompanyID = \''.mysqli_real_escape_string($conn,$CompanyID).'\''
    : '1=0';

$CRepeateQue = "SELECT COUNT(FullName) as 'CRepeateCount' FROM LeadsDataBase WHERE $cWhere;";
try {
    $result = mysqli_query($conn, $CRepeateQue);
    if($result && $result->num_rows >= 1){
        $row = $result->fetch_assoc();
        $CRepeateCount = $row['CRepeateCount'];
        $CRepeateCount++;
        $result->free();
    }
} catch (\Throwable $e) { file_put_contents($logFile, date('Y-m-d H:i:s')." CREPEATE_ERR=".$e->getMessage()."\n", FILE_APPEND); }

$FullName = mysqli_real_escape_string($conn, namake($FullName));
$Mobile = mysqli_real_escape_string($conn, namake($Mobile));
$AltMobile = mysqli_real_escape_string($conn, namake($AltMobile));
$Email = mysqli_real_escape_string($conn, namake($Email));
$Profile = mysqli_real_escape_string($conn, namake($Profile));
$Experience = mysqli_real_escape_string($conn, namake($Experience));
$Country = mysqli_real_escape_string($conn, namake($Country));
$State = mysqli_real_escape_string($conn, namake($State));
$City = mysqli_real_escape_string($conn, namake($City));
$Departments = mysqli_real_escape_string($conn, namake($Departments));
$DataCode = mysqli_real_escape_string($conn, namake($DataCode));
$CompanyNameE = mysqli_real_escape_string($conn, $CompanyName);

if($TableID > 1){
    $Newsql = "UPDATE LeadsDataBase SET FullName='$FullName', Mobile='$Mobile', AltMobile='$AltMobile', Email='$Email', Profile='$Profile', Country='$Country', State='$State', City='$City', Departments='$Departments', DataCode='$DataCode', LastUpdateBy='$LogedID', LastUpdateStamp='$AddStamp' WHERE Table_id='$TableID'; ";
}else{
    $Newsql = "INSERT INTO LeadsDataBase (AddStamp, CompanyID, AddedBy, CompanyName, FullName, Mobile, AltMobile, Email, Profile, Experience, Country, State, City, Departments, DataCode, GRepeateCount, CRepeateCount, IssuedID, LastResponse, LastPriority, LastLeadResult) VALUE ('$AddStamp', '$CompanyID', '$LogedID', '$CompanyNameE', '$FullName', '$Mobile', '$AltMobile', '$Email', '$Profile', '$Experience', '$Country', '$State', '$City', '$Departments', '$DataCode', '$GRepeateCount', '$CRepeateCount', 'NA', 'NA', 'NA', 'NA');";
}



$sql = $sql.$Newsql;
}





try {
    if ($conn->multi_query($sql) === TRUE) {
        while ($conn->more_results()) {
            try { $conn->next_result(); } catch (\Throwable $e) {}
        }
        settableupdate($CompanyID,'LeadsDataBase');
        $batchCount = count($PostdataList);
        logaudit($conn, $CompanyID, $LogedID, $LogedName,
                 'LeadCreated', 'LeadsDataBase', 'batch',
                 "Batch upload: $batchCount leads | Source: $DataCode");
        echo "New records created successfully $AddStamp";
    } else {
        echo "Error: " . $conn->error;
    }
} catch (\Throwable $e) {
    echo "Error: " . $e->getMessage();
}




?>