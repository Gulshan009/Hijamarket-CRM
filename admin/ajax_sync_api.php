<?php
/**
 * Admin AJAX — IB Commission API Sync
 * 
 * When admin saves commission rates (group rates, global rate),
 * this file is called to sync the changes to the MT5 Manager API.
 * 
 * Expected POST parameters:
 *   - action: 'sync_commission' | 'sync_account'
 *   - ib_id: (int) IB ID
 *   - [optional] global_rate, groups_json
 */

header('Content-Type: application/json');
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';

$admin = require_admin();
$response = ['success' => false, 'error' => ''];

try {
    $action = $_POST['action'] ?? '';
    $ibId   = (int)($_POST['ib_id'] ?? 0);
    
    if (!$ibId) {
        throw new Exception('IB ID required');
    }

    // Get IB details
    $ib = dbRow("SELECT * FROM crm_ibs WHERE id=?", [$ibId]);
    if (!$ib) {
        throw new Exception('IB not found');
    }

    if ($action === 'sync_commission') {
        // ═════════════════════════════════════════════════════════════
        // Sync multi-level commission rates to Manager API
        // ═════════════════════════════════════════════════════════════
        
        // Collect group-wise rates for each MT5 group
        $groupRates = [];
        $groupRows = dbRows(
            "SELECT DISTINCT mt5_group FROM crm_ib_group_rates WHERE ib_id=?",
            [$ibId]
        );
        foreach ($groupRows as $gr) {
            $grp = $gr->mt5_group;
            $groupRates[$grp] = [];
            for ($lvl = 1; $lvl <= IB_MAX_LEVELS; $lvl++) {
                $grRow = dbRow(
                    "SELECT rate FROM crm_ib_group_rates WHERE ib_id=? AND mt5_group=? AND level=?",
                    [$ibId, $grp, $lvl]
                );
                if ($grRow) {
                    $groupRates[$grp][$lvl] = (float)$grRow->rate;
                }
            }
        }
        
        // Build API payload
        $payload = [
            'ibId'       => $ibId,
            'ibName'     => $ib->name,
            'ibEmail'    => $ib->email,
            'groups'     => !empty($groupRates) ? $groupRates : null,
            'parentIbId' => $ib->parent_ib_id,
            'timestamp'  => date('c')
        ];
        
        // Call Manager API
        $apiResponse = callManagerApi(
            '/api/admin/ib-commission-sync',
            'POST',
            $payload
        );
        
        if ($apiResponse['success']) {
            audit($admin->id, $admin->name, 'sync_ib_commission', 'ib', $ibId,
                  "Synced multi-level commission to Manager API: IB #{$ibId}");
            $response['success'] = true;
            $response['message'] = 'Commission rates synced to Manager API';
            $response['apiResponse'] = $apiResponse['data'];
        } else {
            throw new Exception('API sync failed: ' . $apiResponse['error']);
        }

    } elseif ($action === 'sync_account') {
        // ═════════════════════════════════════════════════════════════
        // Sync IB account creation/update to Manager API
        // ═════════════════════════════════════════════════════════════
        
        $syncAction = $_POST['sync_action'] ?? 'update'; // 'create' or 'update'
        
        $payload = [
            'action'        => $syncAction,
            'ibId'          => $ibId,
            'ibName'        => $ib->name,
            'ibEmail'       => $ib->email,
            'referralCode'  => $ib->referral_code,
            'parentIbId'    => $ib->parent_ib_id,
            'status'        => $ib->status,
            'timestamp'     => date('c')
        ];
        
        $apiResponse = callManagerApi(
            '/api/admin/ib-account-sync',
            'POST',
            $payload
        );
        
        if ($apiResponse['success']) {
            audit($admin->id, $admin->name, 'sync_ib_account', 'ib', $ibId,
                  "Synced IB account ($syncAction) to Manager API: IB #{$ibId}");
            $response['success'] = true;
            $response['message'] = "IB account ($syncAction) synced to Manager API";
            $response['apiResponse'] = $apiResponse['data'];
        } else {
            throw new Exception('API sync failed: ' . $apiResponse['error']);
        }

    } else {
        throw new Exception('Invalid action');
    }

} catch (Exception $e) {
    $response['error'] = $e->getMessage();
    if (isset($admin)) {
        audit($admin->id, $admin->name, 'api_sync_error', 'ib', $ibId ?? 0,
              "API sync error: " . $e->getMessage());
    }
}

echo json_encode($response);
exit;

// ═════════════════════════════════════════════════════════════════════
// HELPER: Call Manager API with auth
// ═════════════════════════════════════════════════════════════════════
function callManagerApi($endpoint, $method = 'GET', $payload = null) {
    $url = API_URL . $endpoint;
    
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . API_KEY,
            'Content-Type: application/json',
            'User-Agent: ForexCRM/1.0'
        ],
        CURLOPT_SSL_VERIFYPEER => false, // ⚠️ Only for dev; use true in production
        CURLOPT_SSL_VERIFYHOST => 0       // ⚠️ Only for dev; use 2 in production
    ]);
    
    if ($payload && in_array($method, ['POST', 'PUT', 'PATCH'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($response === false) {
        return [
            'success' => false,
            'error' => 'Network error: ' . curl_error($ch),
            'code' => 0
        ];
    }
    
    $decoded = json_decode($response, true);
    
    return [
        'success' => ($httpCode >= 200 && $httpCode < 300),
        'code' => $httpCode,
        'data' => $decoded,
        'error' => ($httpCode >= 400) ? ($decoded['error'] ?? "HTTP $httpCode") : null
    ];
}
?>
