<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $leadId   = $Postdata['LeadId']    ?? '';
    $compId   = $Postdata['CompanyID'] ?? '';
} else {
    $leadId = '';
    $compId = '';
}

if ($leadId == '' || $compId == '') {
    $message = 'LeadId and CompanyID are required.';
    goto NoData;
}

// Fetch lead fields needed for scoring
$fetchQue = "SELECT LastPriority, RespCount, LastIntDate, LastLeadResult, RespStamp
             FROM LeadsDataBase
             WHERE Table_id='$leadId' AND CompanyID='$compId'
             LIMIT 1;";
$result = mysqli_query($conn, $fetchQue);
if (mysqli_num_rows($result) < 1) {
    $message = 'Lead not found.';
    goto NoData;
}
$lead = $result->fetch_assoc();

$lastPriority   = $lead['LastPriority']   ?? '';
$respCount      = (int)($lead['RespCount']      ?? 0);
$lastIntDate    = $lead['LastIntDate']    ?? null;
$lastLeadResult = $lead['LastLeadResult'] ?? '';
$respStamp      = $lead['RespStamp']      ?? null;

$today = date('Y-m-d');

// --- Priority score ---
if ($lastPriority == 'Hot Lead')    { $priorityScore = 30; }
elseif ($lastPriority == 'Medium Lead') { $priorityScore = 15; }
elseif ($lastPriority == 'Cold Lead')   { $priorityScore = 5;  }
else                                    { $priorityScore = 0;  }

// --- Recency score (days since RespStamp) ---
if ($respStamp != null && $respStamp != '' && $respStamp != '0000-00-00 00:00:00') {
    $respDate    = date('Y-m-d', strtotime($respStamp));
    $daysSinceResp = (int)((strtotime($today) - strtotime($respDate)) / 86400);
    if ($daysSinceResp <= 1)      { $recencyScore = 20; }
    elseif ($daysSinceResp <= 3)  { $recencyScore = 15; }
    elseif ($daysSinceResp <= 7)  { $recencyScore = 10; }
    else                          { $recencyScore = 5;  }
} else {
    $recencyScore = 5;
}

// --- Follow-up score (LastIntDate vs today) ---
if ($lastIntDate != null && $lastIntDate != '' && $lastIntDate != '0000-00-00') {
    $intDateTs   = strtotime($lastIntDate);
    $todayTs     = strtotime($today);
    $endWeekTs   = strtotime('+6 days', $todayTs);

    if ($intDateTs < $todayTs) {
        // overdue
        $followupScore = 25;
    } elseif ($intDateTs == $todayTs) {
        $followupScore = 20;
    } elseif ($intDateTs <= $endWeekTs) {
        $followupScore = 10;
    } else {
        $followupScore = 5;
    }
} else {
    $followupScore = 0;
}

// --- Engagement score (response count) ---
$engagementScore = min($respCount * 3, 20);

// --- Result score ---
if ($lastLeadResult == 'Pending')        { $resultScore = 10;  }
elseif ($lastLeadResult == 'NA')         { $resultScore = 5;   }
elseif ($lastLeadResult == 'Sucessfull') { $resultScore = 0;   }
elseif ($lastLeadResult == 'Cancelled')  { $resultScore = -5;  }
else                                     { $resultScore = 0;   }

// --- Total score (minimum 0) ---
$totalScore = $priorityScore + $recencyScore + $followupScore + $engagementScore + $resultScore;
if ($totalScore < 0) { $totalScore = 0; }

// Update LeadsDataBase
$updateQue = "UPDATE LeadsDataBase SET LeadScore='$totalScore'
              WHERE Table_id='$leadId' AND CompanyID='$compId';";
$updateResult = mysqli_query($conn, $updateQue);

if ($conn->affected_rows >= 0) {
    $Resultdata['score'] = $totalScore;
    $Resultdata['breakdown'] = array(
        'priority'   => $priorityScore,
        'recency'    => $recencyScore,
        'followup'   => $followupScore,
        'engagement' => $engagementScore,
        'result'     => $resultScore,
    );
    $message = 'Score updated successfully.';
    goto GotData;
} else {
    $message = 'Failed to update score.';
    goto NoData;
}

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
