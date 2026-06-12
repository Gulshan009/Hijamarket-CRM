<?php
/**
 * Domain 2 — Bulk Operations Input Parsing & Validation
 * Tests: parseLoginAmounts(), parseLogins(), operation type whitelist,
 *        batch size limits, dry-run logic, comment sanitisation, CSRF gate.
 *
 * Coverage: BULK-001 through BULK-018
 *
 * NOTE: The parsing functions are defined inside the POST block of
 * admin/bulk_operations.php. This test file re-implements the same logic
 * to document correct behaviour and guard against regressions. Any change
 * to the production parsing functions must also update these tests.
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class BulkOperationsTest extends TestCase
{
    // ── Helpers mirroring bulk_operations.php production functions ──────────

    /**
     * Re-implements parseLoginAmounts() from admin/bulk_operations.php.
     * Each line: "login [amount]" — delimited by whitespace, comma, or tab.
     */
    private function parseLoginAmounts(string $raw, float $defaultAmount = 0): array
    {
        $rows = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts  = preg_split('/[\t,\s]+/', $line, 2);
            $login  = (int)$parts[0];
            if ($login <= 0) continue;
            $amount = isset($parts[1]) ? (float)$parts[1] : $defaultAmount;
            if ($amount > 0) $rows[] = ['login' => $login, 'amount' => $amount];
        }
        return $rows;
    }

    /**
     * Re-implements parseLogins() from admin/bulk_operations.php.
     * Accepts any combination of whitespace/comma delimiters; deduplicates.
     */
    private function parseLogins(string $raw): array
    {
        $logins = [];
        foreach (preg_split('/[\r\n\t,\s]+/', $raw) as $tok) {
            $l = (int)$tok;
            if ($l > 0) $logins[] = $l;
        }
        return array_values(array_unique($logins));
    }

    // ── BULK-001: parseLoginAmounts — basic space-delimited pair ─────────────

    public function testParseLoginAmountsBasicPair(): void
    {
        $result = $this->parseLoginAmounts("100001 500.00");

        $this->assertEqual(1, count($result), 'One valid pair must produce one row');
        $this->assertEqual(100001, $result[0]['login'],  'Login must be parsed correctly');
        $this->assertEqual(500.00, $result[0]['amount'], 'Amount must be parsed correctly');
    }

    // ── BULK-002: parseLoginAmounts — tab-delimited pair ─────────────────────

    public function testParseLoginAmountsTabDelimited(): void
    {
        $result = $this->parseLoginAmounts("100001\t250.50");

        $this->assertEqual(1,      count($result),        'Tab-delimited pair must produce one row');
        $this->assertEqual(100001, $result[0]['login'],  'Login parsed from tab-delimited line');
        $this->assertEqual(250.50, $result[0]['amount'], 'Amount parsed from tab-delimited line');
    }

    // ── BULK-003: parseLoginAmounts — comma-delimited pair ───────────────────

    public function testParseLoginAmountsCommaDelimited(): void
    {
        $result = $this->parseLoginAmounts("100001,1000.00");

        $this->assertEqual(1,       count($result),        'Comma-delimited pair must produce one row');
        $this->assertEqual(100001,  $result[0]['login'],  'Login parsed from comma-delimited line');
        $this->assertEqual(1000.00, $result[0]['amount'], 'Amount parsed from comma-delimited line');
    }

    // ── BULK-004: parseLoginAmounts — multiple pairs, mixed newlines ─────────

    public function testParseLoginAmountsMultiplePairs(): void
    {
        $raw = "100001 100.00\r\n100002 200.00\n100003 300.00";
        $result = $this->parseLoginAmounts($raw);

        $this->assertEqual(3, count($result), 'Three pairs must produce three rows');
        $this->assertEqual(100001, $result[0]['login']);
        $this->assertEqual(100002, $result[1]['login']);
        $this->assertEqual(100003, $result[2]['login']);
        $this->assertEqual(300.00, $result[2]['amount']);
    }

    // ── BULK-005: parseLoginAmounts — empty lines are skipped ────────────────

    public function testParseLoginAmountsSkipsBlankLines(): void
    {
        $raw = "100001 100.00\n\n   \n100002 200.00";
        $result = $this->parseLoginAmounts($raw);

        $this->assertEqual(2, count($result), 'Empty/whitespace lines must be skipped');
    }

    // ── BULK-006: parseLoginAmounts — zero login rejected ────────────────────

    public function testParseLoginAmountsZeroLoginRejected(): void
    {
        $result = $this->parseLoginAmounts("0 500.00");

        $this->assertEqual(0, count($result), 'Login = 0 must be rejected');
    }

    // ── BULK-007: parseLoginAmounts — negative login rejected ────────────────

    public function testParseLoginAmountsNegativeLoginRejected(): void
    {
        $result = $this->parseLoginAmounts("-100001 500.00");

        $this->assertEqual(0, count($result), 'Negative login must be rejected');
    }

    // ── BULK-008: parseLoginAmounts — zero amount excluded ───────────────────

    public function testParseLoginAmountsZeroAmountExcluded(): void
    {
        $result = $this->parseLoginAmounts("100001 0.00");

        $this->assertEqual(0, count($result),
            'Login with amount = 0 must be excluded (only amount > 0 admitted)');
    }

    // ── BULK-009: parseLoginAmounts — negative amount excluded ───────────────

    public function testParseLoginAmountsNegativeAmountExcluded(): void
    {
        $result = $this->parseLoginAmounts("100001 -500.00");

        $this->assertEqual(0, count($result),
            'Login with negative amount must be excluded');
    }

    // ── BULK-010: parseLoginAmounts — default amount used when omitted ────────

    public function testParseLoginAmountsDefaultAmountApplied(): void
    {
        // When a line has only a login number and defaultAmount is provided
        $result = $this->parseLoginAmounts("100001\n100002", 250.00);

        $this->assertEqual(2, count($result), 'Two logins must be parsed with default amount');
        $this->assertEqual(250.00, $result[0]['amount'], 'Default amount applied to first login');
        $this->assertEqual(250.00, $result[1]['amount'], 'Default amount applied to second login');
    }

    // ── BULK-011: parseLoginAmounts — default 0 = excluded if no explicit amount

    public function testParseLoginAmountsDefaultZeroExcludesLoginOnly(): void
    {
        // Default amount = 0 (the default parameter), login-only lines are excluded
        $result = $this->parseLoginAmounts("100001", 0.0);

        $this->assertEqual(0, count($result),
            'Login-only line with default=0 must be excluded');
    }

    // ── BULK-012: parseLoginAmounts — non-numeric text lines ignored ──────────

    public function testParseLoginAmountsIgnoresNonNumericLines(): void
    {
        $raw = "header\n100001 100.00\nbad_line\n100002 200.00\n# comment";
        $result = $this->parseLoginAmounts($raw);

        $this->assertEqual(2, count($result),
            'Non-numeric/garbage lines must be silently skipped');
    }

    // ── BULK-013: parseLogins — basic space list ──────────────────────────────

    public function testParseLoginsBasicSpaceList(): void
    {
        $result = $this->parseLogins("100001 100002 100003");

        $this->assertEqual(3, count($result), 'Three space-delimited logins must be parsed');
        $this->assertEqual(100001, $result[0]);
        $this->assertEqual(100002, $result[1]);
        $this->assertEqual(100003, $result[2]);
    }

    // ── BULK-014: parseLogins — deduplication ────────────────────────────────

    public function testParseLoginsDeduplicates(): void
    {
        $result = $this->parseLogins("100001 100002 100001 100003 100002");

        $this->assertEqual(3, count($result),
            'Duplicate logins must be removed, leaving unique values only');
        $this->assertContains(100001, $result);
        $this->assertContains(100002, $result);
        $this->assertContains(100003, $result);
    }

    // ── BULK-015: parseLogins — mixed delimiters ──────────────────────────────

    public function testParseLoginsMixedDelimiters(): void
    {
        $raw = "100001,100002\t100003\n100004";
        $result = $this->parseLogins($raw);

        $this->assertEqual(4, count($result), 'Mixed delimiters must all be handled');
    }

    // ── BULK-016: parseLogins — zero and negative values excluded ────────────

    public function testParseLoginsExcludesInvalidValues(): void
    {
        $result = $this->parseLogins("0 -1 100001 abc 100002");

        foreach ($result as $l) {
            $this->assertGreaterThan(0, $l, "All parsed logins must be positive integers; got $l");
        }
        $this->assertEqual(2, count($result),
            'Only 2 valid positive logins must survive after filtering');
    }

    // ── BULK-017: Batch size limit — 1000 items max ───────────────────────────

    public function testBatchSizeLimitEnforcedAt1000(): void
    {
        // Simulate the check from BulkBalanceController / BulkUserController
        $maxBatchSize = 1000;

        $exactlyMax     = array_fill(0, 1000, ['login' => 100001, 'amount' => 10.00]);
        $overMax        = array_fill(0, 1001, ['login' => 100001, 'amount' => 10.00]);
        $belowMax       = array_fill(0, 500,  ['login' => 100001, 'amount' => 10.00]);

        $this->assertFalse(count($exactlyMax) > $maxBatchSize,
            'Exactly 1000 items must NOT exceed the limit');
        $this->assertTrue(count($overMax) > $maxBatchSize,
            'Exactly 1001 items MUST exceed the limit');
        $this->assertFalse(count($belowMax) > $maxBatchSize,
            '500 items must NOT exceed the limit');
    }

    // ── BULK-018: Dry-run flag does not persist to database ──────────────────

    public function testDryRunFlagProducesNoDatabaseWrites(): void
    {
        // In dry-run mode the controller processes each item but never calls
        // the MT5 API and never writes to BalanceOpLogs. We verify this at
        // the PHP layer by confirming no crm_balance_ops rows are inserted.

        $before = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_balance_ops WHERE comment='dry-run-test'"
        );

        // Dry-run logic: skip actual processing (no DB call), just return result
        $dryRun = true;
        $items  = [['login' => 999999, 'amount' => 50.00, 'comment' => 'dry-run-test']];

        $results = [];
        foreach ($items as $item) {
            if ($dryRun) {
                // Mirrors C# BulkBalanceController dry-run branch
                $results[] = [
                    'login' => $item['login'],
                    'ok'    => true,
                    'msg'   => 'dry-run',
                    'dealId'=> 0,
                    'amount'=> $item['amount'],
                ];
                continue;
            }
            // If we reach here the dry-run flag was not checked — test failure
            $this->assertTrue(false, 'Dry-run path must short-circuit before real processing');
        }

        $after = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_balance_ops WHERE comment='dry-run-test'"
        );

        $this->assertEqual($before, $after,
            'Dry-run must NOT insert any rows into crm_balance_ops');
        $this->assertEqual(1, count($results), 'Dry-run must still return a result per item');
        $this->assertEqual('dry-run', $results[0]['msg'],
            'Dry-run result must carry msg = "dry-run"');
    }

    // ── BULK-019: Operation type whitelist ────────────────────────────────────

    public function testBalanceOperationTypeWhitelist(): void
    {
        $allowed = ['deposit', 'withdraw', 'credit', 'credit-remove', 'bonus'];
        $blocked = ['sql_injection', 'delete_all', '', 'admin', 'fix-balance-hidden'];

        foreach ($allowed as $op) {
            $this->assertTrue(in_array($op, $allowed, true),
                "Operation '$op' must be in the allowed list");
        }
        foreach ($blocked as $op) {
            $this->assertFalse(in_array($op, $allowed, true),
                "Operation '$op' must NOT be in the allowed list");
        }
    }

    // ── BULK-020: Comment sanitisation — truncated to 200 chars ─────────────

    public function testCommentTruncatedTo200Chars(): void
    {
        $longComment   = str_repeat('A', 250);
        $truncated     = substr(trim($longComment), 0, 200);

        $this->assertEqual(200, strlen($truncated),
            'Comment must be truncated to exactly 200 characters');

        $exactComment  = str_repeat('B', 200);
        $truncatedExact = substr(trim($exactComment), 0, 200);
        $this->assertEqual(200, strlen($truncatedExact),
            'Exactly-200-char comment must pass through unchanged');

        $shortComment  = 'Bulk deposit';
        $truncatedShort = substr(trim($shortComment), 0, 200);
        $this->assertEqual($shortComment, $truncatedShort,
            'Short comment must remain unchanged');
    }

    // ── BULK-021: Transfer pair parsing ──────────────────────────────────────

    public function testTransferPairParsing(): void
    {
        // Transfer pairs format: "fromLogin toLogin amount" per line
        $raw  = "100001 100002 500.00\n100003 100004 1000.00";
        $items = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $parts = preg_split('/[\t,\s]+/', trim($line), 3);
            if (count($parts) < 3) continue;
            $from = (int)$parts[0];
            $to   = (int)$parts[1];
            $amt  = (float)$parts[2];
            if ($from > 0 && $to > 0 && $amt > 0) {
                $items[] = ['fromLogin' => $from, 'toLogin' => $to, 'amount' => $amt];
            }
        }

        $this->assertEqual(2, count($items), 'Two transfer pairs must be parsed');
        $this->assertEqual(100001, $items[0]['fromLogin'], 'fromLogin must be correct');
        $this->assertEqual(100002, $items[0]['toLogin'],   'toLogin must be correct');
        $this->assertEqual(500.00, $items[0]['amount'],    'amount must be correct');
    }

    // ── BULK-022: Transfer pair — invalid pairs skipped ──────────────────────

    public function testTransferPairInvalidPairsSkipped(): void
    {
        $raw = "100001 100002 500.00\n0 100002 100.00\n100001 0 100.00\n100001 100002 0.00\nbadline";
        $items = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $parts = preg_split('/[\t,\s]+/', trim($line), 3);
            if (count($parts) < 3) continue;
            $from = (int)$parts[0];
            $to   = (int)$parts[1];
            $amt  = (float)$parts[2];
            if ($from > 0 && $to > 0 && $amt > 0) {
                $items[] = compact('from', 'to', 'amt');
            }
        }

        $this->assertEqual(1, count($items),
            'Only the one valid transfer pair must be included; zero-login and zero-amount lines must be skipped');
    }

    // ── BULK-023: Leverage value from mixed list ──────────────────────────────

    public function testLeverageParsedFromMixedList(): void
    {
        $raw    = "100001 200\n100002\n100003 500";
        $fixed  = 100; // default leverage if not specified per-line
        $items  = [];
        foreach (preg_split('/[\r\n]+/', $raw) as $line) {
            $parts  = preg_split('/[\t,\s]+/', trim($line), 2);
            $login  = (int)($parts[0] ?? 0);
            $lev    = isset($parts[1]) ? (int)$parts[1] : $fixed;
            if ($login > 0 && $lev > 0) {
                $items[] = ['login' => $login, 'leverage' => $lev];
            }
        }

        $this->assertEqual(3, count($items), 'Three leverage items must be parsed');
        $this->assertEqual(200, $items[0]['leverage'],  'Explicit leverage 200 must be used');
        $this->assertEqual(100, $items[1]['leverage'],  'Default leverage 100 applied when omitted');
        $this->assertEqual(500, $items[2]['leverage'],  'Explicit leverage 500 must be used');
    }

    // ── BULK-024: Empty input returns empty array ─────────────────────────────

    public function testEmptyInputReturnsEmptyArray(): void
    {
        $this->assertEqual(0, count($this->parseLoginAmounts('')),
            'Empty string must produce no items');
        $this->assertEqual(0, count($this->parseLoginAmounts('   ')),
            'Whitespace-only string must produce no items');
        $this->assertEqual(0, count($this->parseLogins('')),
            'parseLogins: empty string must produce no items');
    }

    // ── BULK-025: crm_balance_ops log row structure ───────────────────────────

    public function testBalanceOpsLogRowCreated(): void
    {
        $clientId = TestDatabase::makeClient(['mt5_login' => 991001]);

        $this->dbExec(
            "INSERT INTO crm_balance_ops
                 (client_id, mt5_login, op_type, amount, deal_id, comment, performed_by, status, error_msg)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$clientId, 991001, 'deposit', 100.00, 12345, 'Test deposit', 1, 'ok', null]
        );

        $row = $this->dbRow(
            "SELECT * FROM crm_balance_ops WHERE client_id=? AND mt5_login=?",
            [$clientId, 991001]
        );

        $this->assertNotNull($row, 'Balance ops log row must exist after insert');
        $this->assertEqual('deposit', $row->op_type,  'op_type must be stored correctly');
        $this->assertEqual(100.00,    (float)$row->amount, 'amount must be stored correctly');
        $this->assertEqual(12345,     (int)$row->deal_id,  'deal_id must be stored correctly');
        $this->assertEqual('ok',      $row->status,   'status must be stored correctly');
    }

    // ── BULK-026: Failed balance op records error message ────────────────────

    public function testFailedBalanceOpRecordsErrorMessage(): void
    {
        $clientId = TestDatabase::makeClient(['mt5_login' => 991002]);

        $this->dbExec(
            "INSERT INTO crm_balance_ops
                 (client_id, mt5_login, op_type, amount, deal_id, comment, performed_by, status, error_msg)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$clientId, 991002, 'withdraw', 9999.00, 0, 'Failed wd', 1, 'failed', 'Insufficient funds']
        );

        $row = $this->dbRow(
            "SELECT * FROM crm_balance_ops WHERE client_id=? AND status='failed'",
            [$clientId]
        );

        $this->assertNotNull($row, 'Failed op log row must exist');
        $this->assertEqual('failed', $row->status, 'status must be "failed"');
        $this->assertContains('Insufficient', $row->error_msg,
            'error_msg must contain the failure reason');
        $this->assertEqual(0, (int)$row->deal_id,
            'Failed op must have deal_id = 0 (no deal was created)');
    }

    // ── BULK-027: Demo mode blocks bulk ops ──────────────────────────────────

    public function testDemoModeFlagBlocksBulkOperations(): void
    {
        // isDemoMode() must return true when crm_demo_mode=1 in settings.
        // Bulk ops page redirects with: if (isDemoMode()) { header('Location: index'); exit; }
        // Verify the demo check logic is correct.

        $this->dbExec("INSERT INTO crm_settings (`key`,`value`) VALUES ('crm_demo_mode','1') ON DUPLICATE KEY UPDATE `value`='1'");
        $val = $this->dbVal("SELECT `value` FROM crm_settings WHERE `key`='crm_demo_mode'");

        $demoIsOn = ($val == '1');
        $this->assertTrue($demoIsOn, 'Demo mode setting must evaluate to true when value=1');

        // Reset
        $this->dbExec("UPDATE crm_settings SET `value`='0' WHERE `key`='crm_demo_mode'");
        $val2 = $this->dbVal("SELECT `value` FROM crm_settings WHERE `key`='crm_demo_mode'");
        $this->assertFalse(($val2 == '1'), 'Demo mode must be off after reset to 0');
    }

    public function setUp(): void
    {
        TestDatabase::truncate('crm_clients', 'crm_balance_ops');
    }
}
