<?php
/**
 * Admin AJAX — Live position data for polling
 * Returns open positions + floating P&L for all or per-client accounts.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin_ajax();

header('Content-Type: application/json');

$clientId = (int)($_GET['client_id'] ?? 0);
$format   = $_GET['format'] ?? 'summary'; // summary | positions

try {
    if ($clientId) {
        // Per-client
        $accounts = getClientAccounts($clientId);
        $result = ['client_id' => $clientId, 'accounts' => [], 'total_balance'=>0,'total_equity'=>0,'total_pl'=>0,'positions'=>[]];
        foreach($accounts as $acc) {
            $login = (int)$acc->mt5_login;
            if (!$login) continue;
            $data = apiGet("/api/account/$login") ?: [];
            $bal  = (float)($data['balance'] ?? 0);
            $eq   = (float)($data['equity']  ?? 0);
            $fm   = (float)($data['freeMargin'] ?? 0);
            $result['total_balance'] += $bal;
            $result['total_equity']  += $eq;
            $result['total_pl']      += $eq - $bal;
            $result['accounts'][$login] = ['balance'=>$bal,'equity'=>$eq,'free_margin'=>$fm,'leverage'=>$data['leverage']??0];
            if ($format === 'positions') {
                $pos = apiGet("/api/position/$login");
                foreach(($pos['positions']??[]) as $p) {
                    $p['_login'] = $login;
                    $result['positions'][] = $p;
                }
            }
        }
        echo json_encode(['ok'=>true,'data'=>$result]);
    } else {
        // Aggregate summary across all accounts
        $_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
        $logins = dbRows("SELECT ca.mt5_login, ca.client_id FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id WHERE ca.mt5_login>0 AND ca.status='active'$_dc LIMIT 500");
        // Try bulk endpoint first
        $allLogins = array_column((array)$logins, 'mt5_login');
        $summary = ['active_accounts'=>count($allLogins),'total_balance'=>0,'total_equity'=>0,'floating_pl'=>0,'open_positions'=>0];
        $bulk = apiGet('/api/accounts/summary');
        if ($bulk && isset($bulk['totalBalance'])) {
            $summary['total_balance']   = (float)($bulk['totalBalance']??0);
            $summary['total_equity']    = (float)($bulk['totalEquity']??0);
            $summary['floating_pl']     = $summary['total_equity'] - $summary['total_balance'];
            $summary['open_positions']  = (int)($bulk['totalPositions']??0);
        } else {
            // Fallback: sample top 50
            foreach(array_slice($allLogins, 0, 50) as $login) {
                $d = apiGet("/api/account/$login") ?: [];
                $summary['total_balance']  += (float)($d['balance']??0);
                $summary['total_equity']   += (float)($d['equity']??0);
            }
            $summary['floating_pl'] = $summary['total_equity'] - $summary['total_balance'];
        }
        echo json_encode(['ok'=>true,'data'=>$summary]);
    }
} catch(\Throwable $e) {
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
}
