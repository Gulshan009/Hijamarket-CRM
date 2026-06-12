<?php
/**
 * Money-flow + security integration tests for the mobile API.
 *
 *   php tests/money_flow_test.php [base_url] [email] [password]
 *   (defaults: live API + the seeded test.client account)
 *
 * Asserts the invariants we hardened in Sprints 1–3: auth gates, idempotency,
 * withdrawal step-up auth, token revocation, rate limiting, pagination.
 * Creates only throwaway pending deposits and deletes them in teardown.
 * Exit code 0 = all pass (CI gate), non-zero = failure.
 */
require_once __DIR__ . '/../../../config.php'; // for $crm_db cleanup

$BASE = $argv[1] ?? 'https://admin.hijamarket.com/mobile-api/v1';
$EMAIL = $argv[2] ?? 'test.client@hijamarket.app';
$PASS  = $argv[3] ?? 'Client@12345';

$pass = 0; $fail = 0; $createdDeposits = [];
function ok($cond, $name) { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name\n"; } }

function req(string $method, string $url, array $opts = []): array {
    $ch = curl_init($url);
    $h = ['Content-Type: application/json'];
    if (!empty($opts['token'])) $h[] = 'Authorization: Bearer ' . $opts['token'];
    if (!empty($opts['idem']))  $h[] = 'Idempotency-Key: ' . $opts['idem'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 15,
    ]);
    // This PHP build ships no CA bundle; pin the vendored one for HTTPS to verify.
    $ca = dirname(__DIR__, 3) . '/cacert.pem';
    if (is_file($ca)) curl_setopt($ch, CURLOPT_CAINFO, $ca);
    // Always send a body on writes (even {}) so IIS sets Content-Length and never 411s.
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['body'] ?? new \stdClass()));
    }
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'json' => json_decode((string)$r, true) ?: []];
}

echo "Money-flow tests against {$BASE}\n";

// login
$login = req('POST', "$BASE/auth/login", ['body' => ['role' => 'client', 'email' => $EMAIL, 'password' => $PASS]]);
ok($login['code'] === 200 && !empty($login['json']['data']['access_token']), 'login succeeds');
$TOKEN = $login['json']['data']['access_token'] ?? '';
$account = (int)(dbVal("SELECT mt5_login FROM crm_client_accounts WHERE client_id=(SELECT id FROM crm_clients WHERE email=?) LIMIT 1", [$EMAIL]) ?: 0);

// 1) auth gate
$g = req('GET', "$BASE/client/dashboard");
ok($g['code'] === 401, 'unauthenticated request is rejected (401)');

// 2) idempotency: same key twice -> same id, one row
$key = 'mft-' . bin2hex(random_bytes(6));
$d1 = req('POST', "$BASE/client/deposits", ['token' => $TOKEN, 'idem' => $key, 'body' => ['mt5_login' => $account, 'amount' => 12.34, 'method' => 'test']]);
$d2 = req('POST', "$BASE/client/deposits", ['token' => $TOKEN, 'idem' => $key, 'body' => ['mt5_login' => $account, 'amount' => 12.34, 'method' => 'test']]);
$id1 = $d1['json']['data']['id'] ?? -1; $id2 = $d2['json']['data']['id'] ?? -2;
if ($id1 > 0) $createdDeposits[] = $id1;
ok($id1 > 0 && $id1 === $id2, 'idempotent deposit replays the same id');

// 3) withdrawal step-up auth
$w1 = req('POST', "$BASE/client/withdrawals", ['token' => $TOKEN, 'body' => ['mt5_login' => $account, 'amount' => 5, 'method' => 'bank']]);
ok($w1['code'] === 401, 'withdrawal without password confirmation is blocked');
$w2 = req('POST', "$BASE/client/withdrawals", ['token' => $TOKEN, 'body' => ['mt5_login' => $account, 'amount' => 5, 'method' => 'bank', 'confirm_password' => 'definitely-wrong']]);
ok($w2['code'] === 401, 'withdrawal with wrong password is blocked');

// 4) pagination meta present
$tx = req('GET', "$BASE/client/transactions?limit=10", ['token' => $TOKEN]);
ok($tx['code'] === 200 && array_key_exists('meta', $tx['json']), 'transactions response carries pagination meta');

// 5) rate limiting eventually 429 on rapid deposits
$got429 = false;
for ($i = 0; $i < 20; $i++) {
    $r = req('POST', "$BASE/client/deposits", ['token' => $TOKEN, 'body' => ['mt5_login' => $account, 'amount' => 1, 'method' => 'rl']]);
    if (!empty($r['json']['data']['id'])) $createdDeposits[] = $r['json']['data']['id'];
    if ($r['code'] === 429) { $got429 = true; break; }
}
ok($got429, 'write rate limiting trips (429) under rapid requests');

// 6) token revocation on logout
req('POST', "$BASE/auth/logout", ['token' => $TOKEN]);
$me = req('GET', "$BASE/auth/me", ['token' => $TOKEN]);
ok($me['code'] === 401, 'token is revoked after logout');

// teardown: delete throwaway deposits
if ($createdDeposits) {
    $in = implode(',', array_map('intval', array_unique($createdDeposits)));
    dbExec("DELETE FROM crm_deposits WHERE id IN ($in)");
    echo "  (cleaned " . count(array_unique($createdDeposits)) . " test deposits)\n";
}

echo "\nRESULT: {$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
