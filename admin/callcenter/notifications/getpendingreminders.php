<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $compId = $Postdata['CompanyID'] ?? '';
    $userId = $Postdata['UserID']    ?? '';
} else {
    $compId = '';
    $userId = '';
}

if ($compId == '' || $userId == '') {
    $message = 'CompanyID and UserID are required.';
    goto NoData;
}

// Get leads with follow-up today or overdue
$remindersQue = "SELECT ld.Table_id, ld.FullName, ld.Mobile, ld.LastIntDate,
                        ld.LastResponse, ld.IssuedUser,
                        DATEDIFF(CURDATE(), ld.LastIntDate) as DaysOverdue
                 FROM LeadsDataBase ld
                 WHERE ld.CompanyID='$compId'
                   AND ld.IssuedUser='$userId'
                   AND ld.LastIntDate IS NOT NULL
                   AND ld.LastIntDate <= CURDATE()
                   AND ld.LastLeadResult NOT IN ('Sucessfull','Cancelled')
                 ORDER BY ld.LastIntDate ASC;";
$result = mysqli_query($conn, $remindersQue);

$reminders    = array();
$overdueCount = 0;
$today        = date('Y-m-d');

if (mysqli_num_rows($result) >= 1) {
    while ($row = $result->fetch_assoc()) {
        $daysOverdue = (int)$row['DaysOverdue'];
        if ($daysOverdue > 0) {
            $overdueCount++;
        }
        array_push($reminders, array(
            'Table_id'    => $row['Table_id'],
            'FullName'    => $row['FullName'],
            'Mobile'      => $row['Mobile'],
            'LastIntDate' => $row['LastIntDate'],
            'LastResponse'=> $row['LastResponse'],
            'IssuedUser'  => $row['IssuedUser'],
            'DaysOverdue' => $daysOverdue,
        ));
    }
}

$Resultdata['reminders'] = $reminders;
$Resultdata['count']     = count($reminders);
$Resultdata['overdue']   = $overdueCount;
$message = 'Reminders fetched successfully.';
goto GotData;

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
