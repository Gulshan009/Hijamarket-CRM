<?php
// Test session_regenerate_id behavior under IIS
error_reporting(E_ALL);
ini_set('display_errors', 1);
require_once __DIR__ . '/../config.php';

echo "<pre style='font-family:monospace;background:#111;color:#0f0;padding:20px;font-size:14px'>\n";

$action = $_GET['action'] ?? 'start';

if ($action === 'start') {
    // Step 1: Set session data
    $_SESSION['test_value'] = 'hello_' . time();
    $_SESSION['test_admin_id'] = 42;
    echo "STEP 1: Session data set\n";
    echo "session_id: " . session_id() . "\n";
    echo "test_value: {$_SESSION['test_value']}\n";
    echo "test_admin_id: {$_SESSION['test_admin_id']}\n\n";
    echo "<a href='?action=regenerate'>Step 2: Regenerate session ID (simulates login)</a>\n";
    echo "<a href='?action=check'>Step 3: Check session (simulates dashboard load)</a>\n";
} elseif ($action === 'regenerate') {
    // Step 2: Regenerate (like login does)
    $oldId = session_id();
    echo "STEP 2: Before regenerate\n";
    echo "old session_id: $oldId\n";
    echo "test_value before: " . ($_SESSION['test_value'] ?? '(MISSING)') . "\n";
    echo "test_admin_id before: " . ($_SESSION['test_admin_id'] ?? '(MISSING)') . "\n\n";

    // This is what login.php does:
    session_regenerate_id(true);

    echo "After session_regenerate_id(true):\n";
    echo "new session_id: " . session_id() . "\n";
    echo "test_value after: " . ($_SESSION['test_value'] ?? '(MISSING)') . "\n";
    echo "test_admin_id after: " . ($_SESSION['test_admin_id'] ?? '(MISSING)') . "\n";
    echo "headers_sent: " . (headers_sent($file, $line) ? "YES at $file:$line" : 'NO') . "\n\n";

    // Check if new session file was written
    $sp = session_save_path() ?: sys_get_temp_dir();
    $newFile = $sp . DIRECTORY_SEPARATOR . 'sess_' . session_id();
    $oldFile = $sp . DIRECTORY_SEPARATOR . 'sess_' . $oldId;
    echo "new session file: " . (file_exists($newFile) ? "EXISTS ($newFile)" : "MISSING ($newFile)") . "\n";
    echo "old session file: " . (file_exists($oldFile) ? "STILL EXISTS (should be deleted)" : "DELETED (correct)") . "\n";

    // Check Set-Cookie header in response
    $sent = headers_list();
    echo "\nAll response headers:\n";
    foreach ($sent as $h) echo "  $h\n";

    echo "\n<a href='?action=check'>Step 3: Check session (follow this like browser follows redirect)</a>\n";
} elseif ($action === 'check') {
    // Step 3: Simulate what index.php / require_admin() does
    echo "STEP 3: Session check (like require_admin())\n";
    echo "session_id: " . session_id() . "\n";
    echo "test_value: " . ($_SESSION['test_value'] ?? '(MISSING - SESSION LOST!)') . "\n";
    echo "test_admin_id: " . ($_SESSION['test_admin_id'] ?? '(MISSING - SESSION LOST!)') . "\n";
    echo "crm_admin_id: " . ($_SESSION['crm_admin_id'] ?? '(not set)') . "\n\n";

    if (empty($_SESSION['test_admin_id'])) {
        echo "*** SESSION DATA LOST AFTER REGENERATE! ***\n";
        echo "This explains why login redirects back.\n";
    } else {
        echo "Session is working correctly.\n";
    }
    echo "\nAll session data:\n";
    echo json_encode($_SESSION, JSON_PRETTY_PRINT) . "\n";
}

echo "\n<a href='?action=start'>Restart test</a>\n";
echo "</pre>";
