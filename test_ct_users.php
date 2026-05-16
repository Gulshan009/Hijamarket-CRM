<?php
require_once 'mlm/bootstrap.php';

// Check users with copy trading accounts
$usersWithCT = mlmRows('
  SELECT DISTINCT m.user_id, COUNT(*) as count
  FROM mlm_mt5_accounts m 
  WHERE m.service_type = "copy_trading"
  GROUP BY m.user_id 
  ORDER BY count DESC 
  LIMIT 5
');

echo "Users with most Copy Trading accounts:\n";
foreach($usersWithCT as $row) {
  $user = mlmRow('SELECT id, first_name, last_name, email FROM mlm_users WHERE id = ?', [$row->user_id]);
  echo "  User {$row->user_id}: ";
  if ($user) echo "{$user->first_name} {$user->last_name} ({$user->email})";
  echo " — {$row->count} CT accounts\n";
}

echo "\n";

// Sample: check a specific user's CT accounts (user 5 from the earlier list)
$sampleUser = mlmRow('SELECT id, first_name, last_name FROM mlm_users WHERE id = 5');
if ($sampleUser) {
  echo "\nSample: {$sampleUser->first_name} {$sampleUser->last_name} (ID=5)\n";
  $ctAccts = mlmRows('
    SELECT m.id, m.mt5_login, m.status, m.initial_deposit, m.current_equity, m.master_id
    FROM mlm_mt5_accounts m
    WHERE m.user_id = 5 AND m.service_type = "copy_trading"
    LIMIT 5
  ');
  echo "CT Accounts: " . count($ctAccts) . "\n";
  foreach($ctAccts as $acct) {
    echo "  Login {$acct->mt5_login}: {$acct->status} | deposit={$acct->initial_deposit} | equity={$acct->current_equity}\n";
  }
}
?>
