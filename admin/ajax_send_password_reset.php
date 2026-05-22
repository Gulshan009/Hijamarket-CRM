<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $clientId = (int)($_POST['client_id'] ?? 0);
    $_pwrdc = isDemoMode() ? ' AND is_demo=1' : '';
    $client   = $clientId ? dbRow("SELECT id,first_name,last_name,email FROM crm_clients WHERE id=?$_pwrdc", [$clientId]) : null;
    if ($client && filter_var($client->email, FILTER_VALIDATE_EMAIL)) {
        $token    = generatePasswordResetToken($client->email);
        $resetUrl = USER_URL.'/reset_password.php?token='.urlencode($token);
        $sent     = sendPasswordResetEmail($client->email, $client->first_name, $resetUrl);
        audit($admin->id, $admin->name, 'password_reset_sent', 'client', $clientId, "Reset email to {$client->email}");
        $status = $sent ? 'success' : 'warning';
        $msg    = $sent ? "Password reset email sent to {$client->email}." : "Could not send email. Reset link: $resetUrl";
    } else {
        $status = 'danger'; $msg = 'Client not found or invalid email.';
    }
} else {
    $status = 'danger'; $msg = 'Invalid request.';
}

// Redirect back to client view with message
$back = isset($clientId) ? "client_view.php?id=$clientId" : 'clients.php';
$_SESSION['flash'] = ['type' => $status, 'msg' => $msg];
header("Location: $back"); exit;
