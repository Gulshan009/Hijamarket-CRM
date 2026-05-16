<?php
include('../db.php');

$timezone = new DateTimeZone('Asia/Kolkata');
$current_time = new DateTime('now', $timezone);
$AddStamp = $current_time->format('Y-m-d H:i:s');

$method = $_SERVER['REQUEST_METHOD'];

// -------------------------------------------------------
// POST: Save lead to database
// -------------------------------------------------------
if ($method === 'POST') {
    // Support both JSON body and form POST
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (strpos($contentType, 'application/json') !== false) {
        $Postdata = json_decode(file_get_contents('php://input'), true);
    } else {
        $Postdata = $_POST;
    }

    header('Content-Type: application/json; charset=UTF-8');

    $FullName = trim($Postdata['FullName'] ?? '');
    $Mobile   = trim($Postdata['Mobile'] ?? '');
    $Email    = trim($Postdata['Email'] ?? '');
    $Profile  = trim($Postdata['Profile'] ?? '');
    $Country  = trim($Postdata['Country'] ?? '');
    $State    = trim($Postdata['State'] ?? '');
    $City     = trim($Postdata['City'] ?? '');
    $CompanyID = trim($Postdata['CompanyID'] ?? '');

    // Validation
    if (strlen($FullName) < 2) {
        echo json_encode(['Status' => false, 'Msj' => 'Full name is required (minimum 2 characters).']);
        exit;
    }
    $mobileDigits = preg_replace('/\D/', '', $Mobile);
    if (strlen($mobileDigits) < 10) {
        echo json_encode(['Status' => false, 'Msj' => 'A valid mobile number (minimum 10 digits) is required.']);
        exit;
    }

    // Fetch CompanyName from CompanyDetails for the record
    $CompanyName = '';
    if ($CompanyID !== '') {
        $compQue = "SELECT CompanyName FROM CompanyDetails WHERE CompanyID = '$CompanyID' LIMIT 1";
        $compResult = mysqli_query($conn, $compQue);
        if ($compResult && mysqli_num_rows($compResult) > 0) {
            $compRow = mysqli_fetch_assoc($compResult);
            $CompanyName = $compRow['CompanyName'];
        }
    }

    $FullName    = mysqli_real_escape_string($conn, $FullName);
    $Mobile      = mysqli_real_escape_string($conn, $Mobile);
    $Email       = mysqli_real_escape_string($conn, $Email);
    $Profile     = mysqli_real_escape_string($conn, $Profile);
    $Country     = mysqli_real_escape_string($conn, $Country);
    $State       = mysqli_real_escape_string($conn, $State);
    $City        = mysqli_real_escape_string($conn, $City);
    $CompanyName = mysqli_real_escape_string($conn, $CompanyName);

    $insert_data = "INSERT INTO LeadsDataBase
        (AddStamp, CompanyID, CompanyName, AddedBy, FullName, Mobile, AltMobile, Email, Profile, Experience, Country, State, City, Departments, DataCode, GRepeateCount, CRepeateCount)
        VALUES
        ('$AddStamp', '$CompanyID', '$CompanyName', 'web_form', '$FullName', '$Mobile', '', '$Email', '$Profile', '', '$Country', '$State', '$City', '', 'web', 1, 1)";

    $result = mysqli_query($conn, $insert_data);
    if ($conn->affected_rows >= 1) {
        echo json_encode(['Status' => true, 'Msj' => 'Thank you! We will contact you soon.']);
    } else {
        echo json_encode(['Status' => false, 'Msj' => 'Could not save your details. Please try again.']);
    }
    exit;
}

// -------------------------------------------------------
// GET: Render HTML form
// -------------------------------------------------------
$comp = mysqli_real_escape_string($conn, trim($_GET['company'] ?? ''));

// Defaults
$FormTitle  = 'Contact Us';
$ThemeColor = '#1a73e8';
$CompanyDisplayName = 'AG Caller';

if ($comp !== '') {
    // Fetch web form config
    $configQue = "SELECT FormTitle, ThemeColor, RedirectURL FROM WebFormConfig WHERE CompanyID = '$comp' AND IsActive = 1 LIMIT 1";
    $configResult = mysqli_query($conn, $configQue);
    if ($configResult && mysqli_num_rows($configResult) > 0) {
        $configRow = mysqli_fetch_assoc($configResult);
        $FormTitle  = htmlspecialchars($configRow['FormTitle'] ?: $FormTitle);
        $ThemeColor = htmlspecialchars($configRow['ThemeColor'] ?: $ThemeColor);
    }

    // Fetch company display name
    $compQue = "SELECT CompanyName FROM CompanyDetails WHERE CompanyID = '$comp' LIMIT 1";
    $compResult = mysqli_query($conn, $compQue);
    if ($compResult && mysqli_num_rows($compResult) > 0) {
        $compRow = mysqli_fetch_assoc($compResult);
        $CompanyDisplayName = htmlspecialchars($compRow['CompanyName']);
    }
}

?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $FormTitle; ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', sans-serif; background: #f0f2f5; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .card { background: white; border-radius: 12px; padding: 32px; max-width: 480px; width: 100%; box-shadow: 0 4px 20px rgba(0,0,0,0.1); }
        .logo { text-align: center; margin-bottom: 24px; }
        .logo h1 { color: <?php echo $ThemeColor; ?>; font-size: 28px; font-weight: 700; }
        .logo p { color: #666; margin-top: 4px; }
        .form-group { margin-bottom: 16px; }
        label { display: block; font-weight: 600; color: #333; margin-bottom: 6px; font-size: 14px; }
        input, select, textarea { width: 100%; padding: 10px 14px; border: 1px solid #ddd; border-radius: 8px; font-size: 14px; transition: border-color 0.2s; }
        input:focus, select:focus, textarea:focus { outline: none; border-color: <?php echo $ThemeColor; ?>; }
        .required::after { content: " *"; color: red; }
        button[type=submit] { width: 100%; padding: 14px; background: <?php echo $ThemeColor; ?>; color: white; border: none; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; margin-top: 8px; }
        button[type=submit]:hover { opacity: 0.9; }
        .success-msg { text-align: center; padding: 32px; color: #1dbd55; display: none; }
        .success-msg h2 { font-size: 24px; margin-bottom: 8px; }
        .error-msg { color: #e53935; font-size: 13px; margin-top: 4px; display: none; }
        #formError { color: #e53935; font-size: 14px; margin-bottom: 12px; text-align: center; display: none; }
    </style>
</head>
<body>
    <div class="card">
        <div id="formWrapper">
            <div class="logo">
                <h1><?php echo $CompanyDisplayName; ?></h1>
                <p><?php echo $FormTitle; ?></p>
            </div>
            <div id="formError"></div>
            <form id="leadForm" novalidate>
                <input type="hidden" name="CompanyID" value="<?php echo htmlspecialchars($comp); ?>">
                <div class="form-group">
                    <label class="required">Full Name</label>
                    <input type="text" name="FullName" id="FullName" placeholder="Enter your full name" autocomplete="name">
                    <div class="error-msg" id="errFullName">Please enter your full name (min 2 characters).</div>
                </div>
                <div class="form-group">
                    <label class="required">Mobile Number</label>
                    <input type="tel" name="Mobile" id="Mobile" placeholder="Enter your mobile number" autocomplete="tel">
                    <div class="error-msg" id="errMobile">Please enter a valid mobile number (min 10 digits).</div>
                </div>
                <div class="form-group">
                    <label>Email Address</label>
                    <input type="email" name="Email" id="Email" placeholder="Enter your email (optional)" autocomplete="email">
                </div>
                <div class="form-group">
                    <label>Profile / Interest</label>
                    <input type="text" name="Profile" id="Profile" placeholder="e.g. Sales, Support, IT...">
                </div>
                <div class="form-group">
                    <label>Country</label>
                    <input type="text" name="Country" id="Country" placeholder="Country">
                </div>
                <div class="form-group">
                    <label>State</label>
                    <input type="text" name="State" id="State" placeholder="State / Province">
                </div>
                <div class="form-group">
                    <label>City</label>
                    <input type="text" name="City" id="City" placeholder="City">
                </div>
                <button type="submit">Submit</button>
            </form>
        </div>
        <div class="success-msg" id="successMsg">
            <h2>Thank You!</h2>
            <p>We will contact you soon.</p>
        </div>
    </div>

    <script>
        document.getElementById('leadForm').addEventListener('submit', function(e) {
            e.preventDefault();
            var valid = true;

            var fullName = document.getElementById('FullName').value.trim();
            var mobile   = document.getElementById('Mobile').value.trim();
            var mobileDigits = mobile.replace(/\D/g, '');

            document.getElementById('errFullName').style.display = 'none';
            document.getElementById('errMobile').style.display = 'none';
            document.getElementById('formError').style.display = 'none';

            if (fullName.length < 2) {
                document.getElementById('errFullName').style.display = 'block';
                valid = false;
            }
            if (mobileDigits.length < 10) {
                document.getElementById('errMobile').style.display = 'block';
                valid = false;
            }
            if (!valid) return;

            var btn = this.querySelector('button[type=submit]');
            btn.disabled = true;
            btn.textContent = 'Submitting...';

            var formData = {
                CompanyID : document.querySelector('[name=CompanyID]').value,
                FullName  : fullName,
                Mobile    : mobile,
                Email     : document.getElementById('Email').value.trim(),
                Profile   : document.getElementById('Profile').value.trim(),
                Country   : document.getElementById('Country').value.trim(),
                State     : document.getElementById('State').value.trim(),
                City      : document.getElementById('City').value.trim()
            };

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(formData)
            })
            .then(function(r){ return r.json(); })
            .then(function(res) {
                if (res.Status) {
                    document.getElementById('formWrapper').style.display = 'none';
                    document.getElementById('successMsg').style.display = 'block';
                } else {
                    var errDiv = document.getElementById('formError');
                    errDiv.textContent = res.Msj || 'Submission failed. Please try again.';
                    errDiv.style.display = 'block';
                    btn.disabled = false;
                    btn.textContent = 'Submit';
                }
            })
            .catch(function() {
                var errDiv = document.getElementById('formError');
                errDiv.textContent = 'Network error. Please try again.';
                errDiv.style.display = 'block';
                btn.disabled = false;
                btn.textContent = 'Submit';
            });
        });
    </script>
</body>
</html>
