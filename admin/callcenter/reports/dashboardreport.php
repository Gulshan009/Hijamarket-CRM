<?php
include '../db.php';
include ('../setresult.php');
include 'dashcharthelper.php';

$message = '';
$Resultdata = array();
$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata != null){
    $CompID = $Postdata['LogedUserCompId'] ?? '';
    $LogedUser = $Postdata['UserID'] ?? '';
    $FrDate = $Postdata['FrDate'] ?? '';
    $ToDate = $Postdata['ToDate'] ?? '';
    $LogedUsersPost = $Postdata['LogedUsersPost'] ?? '';
}else{
    $CompID = '';
    $LogedUser = '';
    $FrDate = '';
    $ToDate = '';
    $LogedUsersPost = '';
}

function getcardcont($Que){
    include '../db.php';
    $Count = 0;
    $result = mysqli_query($conn, $Que);
    if($conn->affected_rows >= 1){
        $row = $result->fetch_assoc();
        $Count = $row['Count'];
    }
    return $Count ?? '0';
}

$Stamp = date("Y-m-d G:i:s");
$Todaydate = date("Y-m-d");
$CompFilter = '';
if($LogedUsersPost != 'Super Admin'){
    $CompFilter = " and CompanyID = '$CompID' ";
}

function querygenerate($day, $que){
    $date = date('Y-m-d', strtotime("-$day day", strtotime(date('Y-m-d'))));
    $que = str_replace("<Date>", $date, $que);
    return $que;
}

// ── KPI Cards ─────────────────────────────────────────────────────────────────
$Que = "SELECT COUNT(*) as 'Count' FROM AppUsers WHERE 1=1 $CompFilter";
$TotalUsers = getcardcont($Que);

$Que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE FullName <> '' $CompFilter";
$TotalLeads = getcardcont($Que);

$Que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE LastLeadResult = 'Successfull' $CompFilter";
$ProductsSold = getcardcont($Que);

$Resultdata['TotalUsers'] = "$TotalUsers";
$Resultdata['TotalLeads'] = "$TotalLeads";
$Resultdata['ProductsSold'] = "$ProductsSold";

// ── DailyCallLine (calls per day, last 7 days) ────────────────────────────────
$valuedata = array();
$DailyCallLinechart = array(
    "maxXcount" => "6",
    "maxYcount" => "10",
    "flspots" => array(),
    "xaxislable" => $weekdays_lable,
    "yaxislable" => getYlablearray(0),
);

$que = "SELECT COUNT(LeadID) as 'Count' FROM LeadResponse WHERE AddStamp >= '<Date> 00:00:00' AND AddStamp <= '<Date> 23:59:59' $CompFilter;";
for($day = 0; $day <= 6; $day++){
    array_push($valuedata, getcardcont(querygenerate($day, $que)));
}
$maxvalue = max($valuedata);
$maxvalue = ceil($maxvalue / 10) * 10;
$flspots = array();
foreach($valuedata as $i => $value){
    if($value < 0) $value = 0;
    array_push($flspots, array("x" => "$i", "y" => "$value"));
}
$DailyCallLinechart['maxYcount'] = $maxvalue;
$DailyCallLinechart['flspots'] = $flspots;
$DailyCallLinechart['yaxislable'] = getYlablearray($maxvalue);

// ── ConvertLeadsLine (converted leads per day, last 7 days) ───────────────────
$valuedata = array();
$ConvertLeadsLinechart = array(
    "maxXcount" => "6",
    "maxYcount" => "10",
    "flspots" => array(),
    "xaxislable" => $weekdays_lable,
    "yaxislable" => getYlablearray(0),
);

$que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE LastResponse <> 'NA' AND LastPriority LIKE('%Lead') AND RespStamp >= '<Date> 00:00:00' AND RespStamp <= '<Date> 23:59:59' $CompFilter;";
for($day = 0; $day <= 6; $day++){
    array_push($valuedata, getcardcont(querygenerate($day, $que)));
}
$maxvalue = max($valuedata);
$maxvalue = ceil($maxvalue / 10) * 10;
$flspots = array();
foreach($valuedata as $i => $value){
    if($value < 0) $value = 0;
    array_push($flspots, array("x" => "$i", "y" => "$value"));
}
$ConvertLeadsLinechart['maxYcount'] = $maxvalue;
$ConvertLeadsLinechart['flspots'] = $flspots;
$ConvertLeadsLinechart['yaxislable'] = getYlablearray($maxvalue);

// ── SuccessLeadsLine (successful leads per day, last 7 days) ──────────────────
$valuedata = array();
$SuccessLeadsLinechart = array(
    "maxXcount" => "6",
    "maxYcount" => "10",
    "flspots" => array(),
    "xaxislable" => $weekdays_lable,
    "yaxislable" => getYlablearray(0),
);

$que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE LastResponse <> 'NA' AND LastLeadResult = 'Successfull' AND RespStamp >= '<Date> 00:00:00' AND RespStamp <= '<Date> 23:59:59' $CompFilter;";
for($day = 0; $day <= 6; $day++){
    array_push($valuedata, getcardcont(querygenerate($day, $que)));
}
$maxvalue = max($valuedata);
$maxvalue = ceil($maxvalue / 10) * 10;
$flspots = array();
foreach($valuedata as $i => $value){
    if($value < 0) $value = 0;
    array_push($flspots, array("x" => "$i", "y" => "$value"));
}
$SuccessLeadsLinechart['maxYcount'] = $maxvalue;
$SuccessLeadsLinechart['flspots'] = $flspots;
$SuccessLeadsLinechart['yaxislable'] = getYlablearray($maxvalue);

// ── LeadVsConvertLeadBar (leads added vs calls made, last 7 days) ─────────────
$y1data = array();
$y2data = array();
$queLeads = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE AddStamp >= '<Date> 00:00:00' AND AddStamp <= '<Date> 23:59:59' $CompFilter;";
$queCalls = "SELECT COUNT(LeadID) as 'Count' FROM LeadResponse WHERE AddStamp >= '<Date> 00:00:00' AND AddStamp <= '<Date> 23:59:59' $CompFilter;";

for($day = 0; $day <= 6; $day++){
    array_push($y1data, getcardcont(querygenerate($day, $queLeads)));
    array_push($y2data, getcardcont(querygenerate($day, $queCalls)));
}

$allvals = array_merge($y1data, $y2data);
$barMaxY = max($allvals);
$barMaxY = ceil($barMaxY / 10) * 10;
if($barMaxY == 0) $barMaxY = 10;

$barchartdataList = array();
for($i = 0; $i <= 6; $i++){
    array_push($barchartdataList, array(
        "x"  => "$i",
        "y1" => "{$y1data[$i]}",
        "y2" => "{$y2data[$i]}",
    ));
}

$BarChartArray = array(
    "xaxislable"       => $weekdays_lable,
    "yaxislable"       => getYlablearray($barMaxY),
    "maxY"             => "$barMaxY",
    "barchartdataList" => $barchartdataList,
);

// ── UsedRemainPie ─────────────────────────────────────────────────────────────
$UsedRemainPie_array = array();
$Que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE LastResponse = 'NA' $CompFilter";
$AvailableLead = getcardcont($Que);

$Que = "SELECT COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE FullName <> '' $CompFilter";
$totalLead = getcardcont($Que);

if($totalLead > 0) {
    $usedLead = $totalLead - $AvailableLead;
    $usedLead_per = round($usedLead * 100 / $totalLead, 2) . "%";
    $AvailableLead_per = round($AvailableLead * 100 / $totalLead, 2) . "%";
    $UsedRemainPie_array = array(
        array("titel" => $usedLead_per,      "value" => "$usedLead",      "indicator" => "Used Lead"),
        array("titel" => $AvailableLead_per, "value" => "$AvailableLead", "indicator" => "Remain Lead"),
    );
}

// ── AllResponsePie ────────────────────────────────────────────────────────────
$AllResponsePiec_array = array();
$totalValue = 0;
$Que = "SELECT DISTINCT LastResponse, COUNT(FullName) as 'Count' FROM LeadsDataBase WHERE LastResponse <> 'NA' $CompFilter GROUP BY LastResponse";
$result = mysqli_query($conn, $Que);
$totalrows = $conn->affected_rows;
if($totalrows >= 1){
    while($row = $result->fetch_assoc()){
        $value = $row['Count'];
        $totalValue += $value;
        array_push($AllResponsePiec_array, array(
            "titel"     => "",
            "value"     => $value,
            "indicator" => $row['LastResponse'],
        ));
    }
}
for($i = 0; $i < count($AllResponsePiec_array); $i++){
    $value = $AllResponsePiec_array[$i]['value'];
    $AllResponsePiec_array[$i]['titel'] = round($value * 100 / max($totalValue, 1), 2) . " %";
}

// ── HourlyHeatmap (calls by hour, last 30 days) ───────────────────────────────
$HourlyHeatmap_array = array();
$heatCompFilter = '';
if($LogedUsersPost != 'Super Admin'){
    $heatCompFilter = " AND CompanyID = '$CompID'";
}
$Que = "SELECT HOUR(AddStamp) as 'Hour', COUNT(LeadID) as 'Count' FROM LeadResponse WHERE AddStamp >= DATE_SUB(NOW(), INTERVAL 30 DAY) $heatCompFilter GROUP BY HOUR(AddStamp) ORDER BY Hour";
$result = mysqli_query($conn, $Que);
if($conn->affected_rows >= 1){
    while($row = $result->fetch_assoc()){
        array_push($HourlyHeatmap_array, array(
            "Hour"  => "{$row['Hour']}",
            "Count" => "{$row['Count']}",
        ));
    }
}

// ── Build result ──────────────────────────────────────────────────────────────
$Resultdata['DailyCallLine']      = $DailyCallLinechart;
$Resultdata['ConvertLeadsLine']   = $ConvertLeadsLinechart;
$Resultdata['SuccessLeadsLine']   = $SuccessLeadsLinechart;
$Resultdata['LeadVsConvertLeadBar'] = $BarChartArray;
$Resultdata['UsedRemainPie']      = $UsedRemainPie_array;
$Resultdata['AllResponsePiec']    = $AllResponsePiec_array;
$Resultdata['HourlyHeatmap']      = $HourlyHeatmap_array;

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);

?>
