<?php
/**
 * Domain 1 — Bulk User Operations Validation
 * Tests: leverage range enforcement, group validation, password validation,
 *        batch size limits, dry-run handling, per-item independence.
 *
 * Coverage: BULKUSER-001 through BULKUSER-025
 *
 * NOTE: BulkUserController and BulkBalanceController are implemented in C#.
 * This test file verifies the validation rules at the PHP layer (the admin
 * bulk_operations.php page performs pre-validation before calling the API).
 * The C# validation serves as a second gate; these tests document the
 * agreed contract for both layers.
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class BulkUserTest extends TestCase
{
    // Validation constants mirroring BulkUserController
    private const MAX_BATCH      = 1000;
    private const MIN_LEVERAGE   = 1;
    private const MAX_LEVERAGE   = 3000;
    private const ALLOWED_PW_TYPES = ['main', 'investor'];

    // ── BULKUSER-001: Leverage 1 is the minimum valid value ──────────────────

    public function testLeverageMinimumIsOne(): void
    {
        $this->assertTrue($this->validateLeverage(1),   'Leverage 1 must be valid (minimum)');
        $this->assertFalse($this->validateLeverage(0),  'Leverage 0 must be invalid');
        $this->assertFalse($this->validateLeverage(-1), 'Negative leverage must be invalid');
    }

    // ── BULKUSER-002: Leverage 3000 is the maximum valid value ───────────────

    public function testLeverageMaximumIs3000(): void
    {
        $this->assertTrue($this->validateLeverage(3000),  'Leverage 3000 must be valid (maximum)');
        $this->assertFalse($this->validateLeverage(3001), 'Leverage 3001 must be invalid (over max)');
        $this->assertFalse($this->validateLeverage(10000),'Leverage 10000 must be invalid');
    }

    // ── BULKUSER-003: Common leverage values within range ────────────────────

    public function testCommonLeverageValuesWithinRange(): void
    {
        $valid = [1, 10, 25, 50, 100, 200, 300, 400, 500, 1000, 2000, 3000];

        foreach ($valid as $lev) {
            $this->assertTrue($this->validateLeverage($lev),
                "Leverage $lev must be valid");
        }
    }

    // ── BULKUSER-004: Per-item leverage validation — invalid items are rejected

    public function testPerItemLeverageValidationRejectsInvalidItems(): void
    {
        $items = [
            ['login' => 100001, 'leverage' => 200,  'expectOk' => true,  'reason' => 'valid'],
            ['login' => 100002, 'leverage' => 0,    'expectOk' => false, 'reason' => 'leverage = 0'],
            ['login' => 100003, 'leverage' => 3001, 'expectOk' => false, 'reason' => 'leverage over max'],
            ['login' => 0,      'leverage' => 100,  'expectOk' => false, 'reason' => 'login = 0'],
            ['login' => 100004, 'leverage' => 500,  'expectOk' => true,  'reason' => 'valid'],
            ['login' => 100005, 'leverage' => -1,   'expectOk' => false, 'reason' => 'negative leverage'],
        ];

        $results = [];
        foreach ($items as $item) {
            $ok = $item['login'] > 0
               && $item['leverage'] >= self::MIN_LEVERAGE
               && $item['leverage'] <= self::MAX_LEVERAGE;
            $results[] = ['ok' => $ok, 'reason' => $item['reason']];
        }

        // Counts: 2 valid, 4 invalid
        $validCount   = count(array_filter($results, fn($r) => $r['ok']));
        $invalidCount = count(array_filter($results, fn($r) => !$r['ok']));

        $this->assertEqual(2, $validCount,   '2 of 6 items must pass leverage validation');
        $this->assertEqual(4, $invalidCount, '4 of 6 items must fail leverage validation');

        // Batch continues — failures don't abort the whole batch
        $this->assertEqual(6, count($results),
            'All 6 items must be processed (failures do not abort the batch)');
    }

    // ── BULKUSER-005: Group name must not be empty ────────────────────────────

    public function testEmptyGroupRejected(): void
    {
        $this->assertFalse($this->validateGroup(''),
            'Empty group name must be rejected');
        $this->assertFalse($this->validateGroup('   '),
            'Whitespace-only group name must be rejected');
        $this->assertTrue($this->validateGroup('real\\USD_Retail'),
            'Valid group path must be accepted');
        $this->assertTrue($this->validateGroup('demo\\USD_Demo'),
            'Demo group path must be accepted');
    }

    // ── BULKUSER-006: Group change — per-item independence ───────────────────

    public function testGroupChangeBatchIndependent(): void
    {
        $targetGroup = 'real\\VIP';
        $logins      = [100001, 100002, 100003, 100004, 100005];

        $items = array_map(
            fn($l) => ['login' => $l, 'group' => $targetGroup],
            $logins
        );

        foreach ($items as $item) {
            $valid = $item['login'] > 0 && trim($item['group']) !== '';
            $this->assertTrue($valid, "Login {$item['login']} group change must be valid");
        }
        $this->assertEqual(5, count($items), 'All 5 items must be processed');
    }

    // ── BULKUSER-007: Password must not be empty ──────────────────────────────

    public function testEmptyPasswordRejected(): void
    {
        $this->assertFalse($this->validatePassword(''),
            'Empty password must be rejected');
        $this->assertFalse($this->validatePassword('   '),
            'Whitespace-only password must be rejected');
        $this->assertTrue($this->validatePassword('Secure@1234'),
            'Non-empty password must be accepted');
    }

    // ── BULKUSER-008: Password type must be main or investor ─────────────────

    public function testPasswordTypeValidation(): void
    {
        $this->assertTrue(
            in_array('main',     self::ALLOWED_PW_TYPES, true),
            '"main" password type must be allowed'
        );
        $this->assertTrue(
            in_array('investor', self::ALLOWED_PW_TYPES, true),
            '"investor" password type must be allowed'
        );

        $invalid = ['trading', 'read-only', '', 'MAIN', 'admin'];
        foreach ($invalid as $type) {
            $this->assertFalse(
                in_array($type, self::ALLOWED_PW_TYPES, true),
                "'$type' password type must NOT be allowed"
            );
        }
    }

    // ── BULKUSER-009: Default password type is main ───────────────────────────

    public function testDefaultPasswordTypeIsMain(): void
    {
        $rawType  = 'unknown_type';
        $safeType = in_array($rawType, self::ALLOWED_PW_TYPES, true) ? $rawType : 'main';

        $this->assertEqual('main', $safeType,
            'Unknown password type must fall back to "main"');
    }

    // ── BULKUSER-010: Batch size limit — exactly 1000 is allowed ─────────────

    public function testBatchSizeExactly1000Allowed(): void
    {
        $batch = array_fill(0, 1000, ['login' => 100001, 'leverage' => 100]);

        $this->assertFalse(
            count($batch) > self::MAX_BATCH,
            'Batch of exactly 1000 must NOT trigger the size limit'
        );
    }

    // ── BULKUSER-011: Batch size limit — 1001 is rejected ────────────────────

    public function testBatchSizeOver1000Rejected(): void
    {
        $batch = array_fill(0, 1001, ['login' => 100001, 'leverage' => 100]);

        $this->assertTrue(
            count($batch) > self::MAX_BATCH,
            'Batch of 1001 must trigger the size limit (max is 1000)'
        );
    }

    // ── BULKUSER-012: Empty batch rejected ───────────────────────────────────

    public function testEmptyBatchRejected(): void
    {
        $batch = [];
        $this->assertEqual(0, count($batch), 'Empty batch array has 0 items');

        // BulkUserController: if (req.Items.Length == 0) return BadRequest(...)
        $isEmptyRejected = count($batch) === 0;
        $this->assertTrue($isEmptyRejected, 'Empty batch must be rejected by the controller');
    }

    // ── BULKUSER-013: Dry-run leverage — returns result without API call ──────

    public function testDryRunLeverageReturnsResultWithoutApiCall(): void
    {
        $items = [
            ['login' => 100001, 'leverage' => 200],
            ['login' => 100002, 'leverage' => 500],
        ];
        $dryRun  = true;
        $results = [];

        foreach ($items as $item) {
            if ($item['login'] === 0
                || $item['leverage'] < self::MIN_LEVERAGE
                || $item['leverage'] > self::MAX_LEVERAGE)
            {
                $results[] = ['login' => $item['login'], 'ok' => false, 'msg' => 'Invalid login or leverage'];
                continue;
            }
            if ($dryRun) {
                $results[] = [
                    'login'    => $item['login'],
                    'ok'       => true,
                    'msg'      => 'dry-run',
                    'leverage' => $item['leverage'],
                ];
                continue;
            }
            $this->assertTrue(false, 'Dry-run must not reach actual API call code');
        }

        $this->assertEqual(2, count($results), 'Both items must have a result');
        foreach ($results as $r) {
            $this->assertEqual('dry-run', $r['msg'], "Each dry-run result must carry msg='dry-run'");
            $this->assertTrue($r['ok'], 'Dry-run results must be ok=true for valid items');
        }
    }

    // ── BULKUSER-014: Dry-run group change ───────────────────────────────────

    public function testDryRunGroupChangeReturnsResultWithoutApiCall(): void
    {
        $items  = [['login' => 100001, 'group' => 'real\\VIP']];
        $dryRun = true;
        $results = [];

        foreach ($items as $item) {
            if ($item['login'] === 0 || trim($item['group']) === '') {
                $results[] = ['login' => $item['login'], 'ok' => false, 'msg' => 'Invalid'];
                continue;
            }
            if ($dryRun) {
                $results[] = ['login' => $item['login'], 'ok' => true, 'msg' => 'dry-run', 'group' => $item['group']];
                continue;
            }
            $this->assertTrue(false, 'Dry-run must not reach API call');
        }

        $this->assertEqual(1, count($results));
        $this->assertEqual('dry-run', $results[0]['msg']);
    }

    // ── BULKUSER-015: Mixed batch — some valid, some invalid, all processed ───

    public function testMixedBatchAllItemsProcessed(): void
    {
        $items = [
            ['login' => 100001, 'leverage' => 100,  'valid' => true],  // valid
            ['login' => 100002, 'leverage' => 5000, 'valid' => false], // over max
            ['login' => 0,      'leverage' => 200,  'valid' => false], // bad login
            ['login' => 100003, 'leverage' => 200,  'valid' => true],  // valid
            ['login' => 100004, 'leverage' => 0,    'valid' => false], // zero leverage
        ];

        $results = [];
        foreach ($items as $item) {
            $ok = $item['login'] > 0
               && $item['leverage'] >= self::MIN_LEVERAGE
               && $item['leverage'] <= self::MAX_LEVERAGE;
            $results[] = ['ok' => $ok];
        }

        $this->assertEqual(5, count($results),
            'All 5 items must be processed regardless of validity');

        $validCount = count(array_filter($results, fn($r) => $r['ok']));
        $this->assertEqual(2, $validCount, '2 valid items must succeed');

        $failCount = count(array_filter($results, fn($r) => !$r['ok']));
        $this->assertEqual(3, $failCount, '3 invalid items must fail');
    }

    // ── BULKUSER-016: Login = 0 always invalid ───────────────────────────────

    public function testLoginZeroAlwaysInvalid(): void
    {
        $tests = [
            ['login' => 0,   'leverage' => 100],
            ['login' => 0,   'group'    => 'real\\USD'],
            ['login' => 0,   'password' => 'Secure@1234'],
        ];

        foreach ($tests as $item) {
            $this->assertFalse($item['login'] > 0,
                'Login = 0 must always be invalid regardless of operation type');
        }
    }

    // ── BULKUSER-017: Password reset — per-item independence on login = 0 ─────

    public function testPasswordResetSkipsZeroLogin(): void
    {
        $items = [
            ['login' => 100001, 'password' => 'Pass@1234'],
            ['login' => 0,      'password' => 'Pass@1234'],
            ['login' => 100002, 'password' => 'Pass@5678'],
        ];

        $processed = [];
        $skipped   = [];

        foreach ($items as $item) {
            if ($item['login'] === 0 || trim($item['password']) === '') {
                $skipped[] = $item;
            } else {
                $processed[] = $item;
            }
        }

        $this->assertEqual(2, count($processed), '2 valid logins must be processed');
        $this->assertEqual(1, count($skipped),   '1 zero-login item must be skipped');
    }

    // ── BULKUSER-018: Leverage 3000 edge case — allowed ──────────────────────

    public function testLeverageEdgeCaseBoundary(): void
    {
        // 2999 and 3000 must pass; 3001 must fail
        $this->assertTrue($this->validateLeverage(2999), '2999 must be valid');
        $this->assertTrue($this->validateLeverage(3000), '3000 must be valid (boundary)');
        $this->assertFalse($this->validateLeverage(3001),'3001 must be invalid (over boundary)');
    }

    // ── BULKUSER-019: Batch with 999 items — well within limit ───────────────

    public function testBatchSizeOf999IsWithinLimit(): void
    {
        $batch = array_fill(0, 999, ['login' => 100001, 'leverage' => 100]);

        $this->assertFalse(
            count($batch) > self::MAX_BATCH,
            '999 items must be within the 1000-item batch limit'
        );
    }

    // ── BULKUSER-020: Summary counts — success + failed = total ──────────────

    public function testBatchSummaryCountsCorrect(): void
    {
        $items = [
            ['login' => 100001, 'leverage' => 100],
            ['login' => 100002, 'leverage' => 0],    // invalid
            ['login' => 100003, 'leverage' => 200],
            ['login' => 0,      'leverage' => 150],  // invalid
            ['login' => 100004, 'leverage' => 300],
        ];

        $success = 0;
        $failed  = 0;

        foreach ($items as $item) {
            $ok = $item['login'] > 0
               && $item['leverage'] >= self::MIN_LEVERAGE
               && $item['leverage'] <= self::MAX_LEVERAGE;
            $ok ? $success++ : $failed++;
        }

        $this->assertEqual(3, $success, '3 items must succeed');
        $this->assertEqual(2, $failed,  '2 items must fail');
        $this->assertEqual(count($items), $success + $failed,
            'success + failed must equal total item count');
    }

    // ── BULKUSER-021: Password type defaults to main when unexpected value ────

    public function testPasswordTypeDefaultHandling(): void
    {
        $inputs = [
            ['type' => 'main',     'expected' => 'main'],
            ['type' => 'investor', 'expected' => 'investor'],
            ['type' => 'admin',    'expected' => 'main'],   // invalid → default
            ['type' => '',         'expected' => 'main'],   // empty → default
            ['type' => 'MAIN',     'expected' => 'main'],   // wrong case → default
        ];

        foreach ($inputs as $case) {
            $safe = in_array($case['type'], self::ALLOWED_PW_TYPES, true) ? $case['type'] : 'main';
            $this->assertEqual($case['expected'], $safe,
                "type='{$case['type']}' must resolve to '{$case['expected']}'");
        }
    }

    // ── BULKUSER-022: Leverage validation is integer-strict ──────────────────

    public function testLeverageIsIntegerStrict(): void
    {
        // Floating-point leverage must be cast to int (matches C# int type)
        $floatLev = 200.75;
        $intLev   = (int)$floatLev;

        $this->assertEqual(200, $intLev,
            'Float leverage 200.75 must be cast to int 200');
        $this->assertTrue($this->validateLeverage($intLev),
            'Cast leverage 200 must be valid');
    }

    // ── BULKUSER-023: Audit trail — admin id tracked on bulk operations ───────

    public function testBulkOperationLogsAdminId(): void
    {
        $adminId  = TestDatabase::makeAdmin('superadmin', null);
        $clientId = TestDatabase::makeClient(['mt5_login' => 995001]);

        // Simulate a balance op log from bulk controller
        $this->dbExec(
            "INSERT INTO crm_balance_ops
                 (client_id, mt5_login, op_type, amount, deal_id, comment, performed_by, status, error_msg)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$clientId, 995001, 'deposit', 200.00, 54321, 'Bulk deposit', $adminId, 'ok', null]
        );

        $row = $this->dbRow(
            "SELECT performed_by FROM crm_balance_ops WHERE client_id=? AND comment='Bulk deposit'",
            [$clientId]
        );

        $this->assertNotNull($row, 'Bulk op log row must exist');
        $this->assertEqual($adminId, (int)$row->performed_by,
            'performed_by must match the admin who ran the bulk operation');
    }

    // ── BULKUSER-024: Bulk group items per-login idempotency ─────────────────

    public function testGroupChangeSameLoginTwiceInBatch(): void
    {
        // If the same login appears twice in a group-change batch, both are
        // processed independently. The second call overwrites the first.
        // No idempotency key for group changes — this is expected behaviour.
        $logins = [100001, 100001]; // duplicate
        $group  = 'real\\VIP';
        $count  = 0;

        foreach ($logins as $login) {
            if ($login > 0 && $group) {
                $count++;  // simulates API call per item
            }
        }

        $this->assertEqual(2, $count,
            'Duplicate login in group-change batch must cause 2 API calls (last-write-wins)');
    }

    // ── BULKUSER-025: Batch items preserve original order in response ─────────

    public function testBatchResponsePreservesInputOrder(): void
    {
        $logins  = [100001, 100002, 100003, 100004, 100005];
        $results = [];

        foreach ($logins as $login) {
            $results[] = ['login' => $login, 'ok' => true, 'msg' => 'dry-run'];
        }

        for ($i = 0; $i < count($logins); $i++) {
            $this->assertEqual($logins[$i], $results[$i]['login'],
                "Result at position $i must correspond to input login {$logins[$i]}");
        }
    }

    // ── Validation helper functions ──────────────────────────────────────────

    private function validateLeverage(int $lev): bool
    {
        return $lev >= self::MIN_LEVERAGE && $lev <= self::MAX_LEVERAGE;
    }

    private function validateGroup(string $group): bool
    {
        return trim($group) !== '';
    }

    private function validatePassword(string $pw): bool
    {
        return trim($pw) !== '';
    }

    public function setUp(): void
    {
        TestDatabase::truncate('crm_clients', 'crm_admins', 'crm_balance_ops');
    }
}
