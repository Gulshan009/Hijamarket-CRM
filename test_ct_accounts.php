<?php
require_once 'mlm/bootstrap.php';

$ct = mlmRows('SELECT m.id, m.user_id, m.mt5_login, m.service_type, m.status, m.master_id FROM mlm_mt5_accounts m WHERE m.service_type = "copy_trading" LIMIT 10');
echo "Copy Trading Accounts (" . count($ct) . "):\n";
foreach($ct as $row) {
  echo "  id={$row->id} user={$row->user_id} login={$row->mt5_login} status={$row->status} master={$row->master_id}\n";
}
echo "\n";

$total = mlmVal('SELECT COUNT(*) FROM mlm_mt5_accounts WHERE service_type = "copy_trading"');
echo "Total copy_trading accounts: $total\n";

$all = mlmVal('SELECT COUNT(*) FROM mlm_mt5_accounts');
echo "Total accounts: $all\n";

// Check breakdown 
$breakdown = mlmRows('SELECT service_type, status, COUNT(*) as cnt FROM mlm_mt5_accounts GROUP BY service_type, status');
echo "\nBreakdown:\n";
foreach($breakdown as $row) {
  echo "  {$row->service_type} / {$row->status}: {$row->cnt}\n";
}
?>
