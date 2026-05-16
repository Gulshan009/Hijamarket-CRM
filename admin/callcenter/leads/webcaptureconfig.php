<?php
include('../db.php');
include('../setresult.php');

$method = $_SERVER['REQUEST_METHOD'];

// -------------------------------------------------------
// GET: Fetch WebFormConfig for a company
// -------------------------------------------------------
if ($method === 'GET') {
    $comp = mysqli_real_escape_string($conn, trim($_GET['company'] ?? ''));

    if ($comp === '') {
        setresult(false, "company parameter is required", array());
    }

    $que = "SELECT CompanyID, FormTitle, ThemeColor, RedirectURL, IsActive FROM WebFormConfig WHERE CompanyID = '$comp' LIMIT 1";
    $result = mysqli_query($conn, $que);

    if ($result && mysqli_num_rows($result) > 0) {
        $row = mysqli_fetch_assoc($result);
        setresult(true, "Config found", $row);
    } else {
        setresult(false, "No config found for company: $comp", array());
    }
}

// -------------------------------------------------------
// POST: Upsert WebFormConfig
// -------------------------------------------------------
if ($method === 'POST') {
    $Postdata = json_decode(file_get_contents('php://input'), true);

    if ($Postdata == null) {
        setresult(false, "No data received", array());
    }

    $CompanyID   = mysqli_real_escape_string($conn, trim($Postdata['CompanyID'] ?? ''));
    $FormTitle   = mysqli_real_escape_string($conn, trim($Postdata['FormTitle'] ?? 'Contact Us'));
    $ThemeColor  = mysqli_real_escape_string($conn, trim($Postdata['ThemeColor'] ?? '#1a73e8'));
    $RedirectURL = mysqli_real_escape_string($conn, trim($Postdata['RedirectURL'] ?? ''));
    $IsActive    = isset($Postdata['IsActive']) ? (int)$Postdata['IsActive'] : 1;

    if ($CompanyID === '') {
        setresult(false, "CompanyID is required", array());
    }

    // Validate ThemeColor: must be a valid hex color if provided
    if ($ThemeColor !== '' && !preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $ThemeColor)) {
        setresult(false, "ThemeColor must be a valid hex color (e.g. #1a73e8)", array());
    }

    // Check if config already exists for this company
    $checkQue = "SELECT CompanyID FROM WebFormConfig WHERE CompanyID = '$CompanyID' LIMIT 1";
    $checkResult = mysqli_query($conn, $checkQue);
    $exists = ($checkResult && mysqli_num_rows($checkResult) > 0);

    if ($exists) {
        $que = "UPDATE WebFormConfig SET
                    FormTitle   = '$FormTitle',
                    ThemeColor  = '$ThemeColor',
                    RedirectURL = '$RedirectURL',
                    IsActive    = $IsActive
                WHERE CompanyID = '$CompanyID'";
    } else {
        $que = "INSERT INTO WebFormConfig (CompanyID, FormTitle, ThemeColor, RedirectURL, IsActive)
                VALUES ('$CompanyID', '$FormTitle', '$ThemeColor', '$RedirectURL', $IsActive)";
    }

    $result = mysqli_query($conn, $que);

    if ($conn->affected_rows >= 1) {
        // Return the saved config
        $fetchQue = "SELECT CompanyID, FormTitle, ThemeColor, RedirectURL, IsActive FROM WebFormConfig WHERE CompanyID = '$CompanyID' LIMIT 1";
        $fetchResult = mysqli_query($conn, $fetchQue);
        $savedRow = mysqli_fetch_assoc($fetchResult);
        $action = $exists ? "updated" : "created";
        setresult(true, "Config $action successfully", $savedRow);
    } else {
        setresult(false, "Failed to save config", array());
    }
}
?>
