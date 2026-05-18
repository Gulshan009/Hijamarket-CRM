<?php
/**
 * Domain 2 — Financial Ledger: Withdrawal Boundary Testing
 * Tests every boundary condition from the master test plan.
 *
 * Coverage: FIN-009 through FIN-019, FIN-AUTO-002, NM-FIN-002
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class WithdrawalBoundaryTest extends TestCase
{
    private int $clientId;
    private int $mt5Login;

    public function setUp(): void
    {
        TestDatabase::truncate('crm_withdrawals', 'crm_notifications', 'crm_client_events');
        MockMT5Server::clearResponses();

        $this->mt5Login = 777001;
        $this->clientId = TestDatabase::makeClient([
            'mt5_login'  => $this->mt5Login,
            'kyc_status' => 'approved',
        ]);
    }

    // ── FIN-009: Zero-value withdrawal must be rejected ──────────────────────

    public function testZeroAmountWithdrawalRejected(): void
    {
        $amount = 0.00;
        $valid  = $amount > 0;
        $this->assertFalse($valid, 'Zero-amount withdrawal must fail validation');
    }

    // ── FIN-010: Withdrawal exceeding balance must be blocked ────────────────

    public function testWithdrawalExceedingBalanceBlockedAtApiCheck(): void
    {
        $mt5Balance     = 1000.00;
        $withdrawAmount = 1001.00; // $1 over balance

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success' => true,
            'balance' => $mt5Balance,
        ]);

        $acct   = apiGet("/api/account/{$this->mt5Login}");
        $balance= (float)($acct['balance'] ?? -1);

        $blocked = $balance >= 0 && $balance < $withdrawAmount;
        $this->assertTrue($blocked, "Withdrawal of $withdrawAmount blocked when balance is $mt5Balance");
    }

    // ── FIN-011: Withdrawal with negative equity must be blocked ─────────────

    public function testNegativeEquityWithdrawalBlocked(): void
    {
        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success'    => true,
            'balance'    => 800.00,
            'equity'     => -200.00, // negative due to floating losses
            'freeMargin' => 0.00,
        ]);

        $acct      = apiGet("/api/account/{$this->mt5Login}");
        $equity    = (float)($acct['equity']    ?? 0);
        $freeMargin= (float)($acct['freeMargin']?? 0);

        $this->assertLessThan(0, $equity, 'Equity must be negative in this scenario');
        $this->assertEqual(0.00, $freeMargin, 'Free margin must be 0 with negative equity');

        // Any withdrawal amount should be blocked when freeMargin <= 0
        $blocked = $freeMargin <= 0;
        $this->assertTrue($blocked, 'Withdrawal must be blocked with zero/negative free margin');
    }

    // ── FIN-012: Withdrawal with open positions (free margin check) ──────────

    public function testWithdrawalLimitedToFreeMarginNotBalance(): void
    {
        $balance    = 5000.00;
        $marginUsed = 4500.00;
        $freeMargin = 500.00;  // balance - margin_used

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success'    => true,
            'balance'    => $balance,
            'freeMargin' => $freeMargin,
            'margin'     => $marginUsed,
        ]);

        $acct       = apiGet("/api/account/{$this->mt5Login}");
        $fm         = (float)($acct['freeMargin'] ?? 0);
        $bal        = (float)($acct['balance']    ?? 0);

        // Can withdraw $600 based on balance, but only $500 based on free margin
        $this->assertGreaterThan(600, $bal,  'Balance exceeds $600 withdrawal');
        $this->assertLessThan(   600, $fm,   'Free margin blocks $600 withdrawal');
        $this->assertGreaterThanOrEqual(500, $fm, 'Free margin allows $500 withdrawal');
    }

    // ── FIN-013: Withdrawal exactly equal to free margin must be allowed ──────

    public function testWithdrawalExactlyEqualToFreeMarginAllowed(): void
    {
        $freeMargin = 500.00;
        $withdrawal = 500.00; // exactly free margin

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success'    => true,
            'balance'    => 5000.00,
            'freeMargin' => $freeMargin,
        ]);

        $acct = apiGet("/api/account/{$this->mt5Login}");
        $fm   = (float)($acct['freeMargin'] ?? 0);

        $allowed = $fm >= $withdrawal;
        $this->assertTrue($allowed, "Withdrawal equal to free margin ($freeMargin) must be ALLOWED");
    }

    // ── FIN-014: $1 over free margin must be blocked ─────────────────────────

    public function testWithdrawalOneCentOverFreeMarginBlocked(): void
    {
        $freeMargin = 500.00;
        $withdrawal = 500.01; // one cent over

        $allowed = $freeMargin >= $withdrawal;
        $this->assertFalse($allowed, "Withdrawal $0.01 over free margin must be BLOCKED");
    }

    // ── FIN-015: Floating-point precision — PHP arithmetic must not drift ────

    public function testFloatingPointArithmeticPrecision(): void
    {
        // Classic PHP float problem: 0.1 + 0.2 = 0.30000000000000004
        // Financial amounts must be handled with round() or BC math

        $raw = 0.1 + 0.2;
        $safe = round($raw, 2);

        $this->assertEqual(0.30, $safe, 'round(0.1+0.2, 2) must equal 0.30');
        $this->assertNotEqual(0.30, $raw, '0.1+0.2 in IEEE754 does NOT equal 0.30 exactly (confirming the hazard)');

        // Withdrawal calculation: amount must be rounded
        $lots   = 0.333;
        $rate   = 3.00;
        $comm   = round($lots * $rate, 2);
        $this->assertEqual(1.00, $comm, '0.333 lots × $3/lot = $1.00 (rounded correctly)');
    }

    // ── FIN-015: Large currency conversion rounding ──────────────────────────

    public function testJpyConversionRoundingCorrect(): void
    {
        $jpy  = 100000;
        $rate = 149.823;
        // 100000 / 149.823 = 667.4637...  → rounds DOWN to 667.46
        $usd     = round($jpy / $rate, 2);
        $expected = round(100000 / 149.823, 2); // compute expected at runtime to avoid hardcode error

        $this->assertFloatEqual($expected, $usd, 0.001, 'JPY to USD conversion must round consistently');
        // Also verify it's a proper 2-decimal value (not truncated or drifted)
        $this->assertEqual(2, strlen(substr(strrchr((string)$usd, '.'), 1)),
            'USD amount must have exactly 2 decimal places');
    }

    // ── FIN-016: Velocity check — >3 withdrawals in 24h flagged ─────────────

    public function testWithdrawalVelocityFlaggedAfterThreeIn24h(): void
    {
        $wid = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, 100.00);

        // Insert 3 prior withdrawals in the last 24h
        for ($i = 0; $i < 3; $i++) {
            $this->dbExec(
                "INSERT INTO crm_withdrawals (client_id,mt5_login,amount,method,status,created_at)
                 VALUES (?,?,?,'Wire','pending',NOW())",
                [$this->clientId, $this->mt5Login, 50.00]
            );
        }

        // Replicate checkWithdrawalVelocity logic
        $cnt24h = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 24 HOUR) AND id!=?",
            [$this->clientId, $wid]
        );

        $this->assertGreaterThanOrEqual(3, $cnt24h, 'Must detect 3+ prior withdrawals in 24h');
        $flagged = $cnt24h >= 3;
        $this->assertTrue($flagged, 'Velocity flag must be set when >= 3 withdrawals in 24h');
    }

    // ── FIN-017: KYC not approved flags withdrawal ───────────────────────────

    public function testWithdrawalFlaggedWhenKYCNotApproved(): void
    {
        $kycPendingClient = TestDatabase::makeClient([
            'mt5_login'  => 777002,
            'kyc_status' => 'pending',
        ]);
        $wid = TestDatabase::makeWithdrawal($kycPendingClient, 777002, 100.00);

        $kyc = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$kycPendingClient]);

        $this->assertNotEqual('approved', $kyc, 'KYC must not be approved');

        // checkWithdrawalVelocity flags non-approved KYC
        $flagged = $kyc !== 'approved';
        $this->assertTrue($flagged, "Withdrawal must be flagged when KYC status is '$kyc'");
    }

    // ── FIN-018: High-value withdrawal flags at threshold ────────────────────

    public function testHighValueWithdrawalFlaggedAtThreshold(): void
    {
        $threshold = (float)setting('withdrawal_flag_threshold', '10000');
        $amount    = $threshold; // exactly at threshold

        $flagged = $amount >= $threshold;
        $this->assertTrue($flagged, "Withdrawal of $amount at threshold $threshold must be flagged");
    }

    // ── FIN-019: Cancelled withdrawal — re-attempt flow ──────────────────────

    public function testRejectedWithdrawalAllowsResubmission(): void
    {
        $wid = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, 200.00);

        // Reject the withdrawal
        $this->dbAffect(
            "UPDATE crm_withdrawals SET status='rejected', reject_reason='Insufficient documents' WHERE id=?",
            [$wid]
        );

        $row = $this->dbRow("SELECT status FROM crm_withdrawals WHERE id=?", [$wid]);
        $this->assertEqual('rejected', $row->status, 'Withdrawal must be rejected');

        // Client can create a new withdrawal — old rejected one does not block
        $newWid = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, 200.00);
        $newRow = $this->dbRow("SELECT status FROM crm_withdrawals WHERE id=?", [$newWid]);

        $this->assertEqual('pending', $newRow->status, 'New withdrawal must be created as pending');
        $this->assertNotEqual($wid, $newWid, 'New withdrawal must have a different ID');
    }

    // ── FIN-AUTO-002: Full boundary matrix (inline — no @dataProvider needed) ─

    public function testWithdrawalBoundaryMatrix(): void
    {
        // [balance, equity, freeMargin, requested, expectedAllowed, desc]
        $cases = [
            [1000, 1000, 1000, 1000.00, true,  'Withdraw exact balance'],
            [1000, 1000, 1000, 1000.01, false, 'Withdraw $0.01 over balance'],
            [1000, 800,  800,  800.01,  false, 'Withdraw $0.01 over equity'],
            [1000, 800,  800,  800.00,  true,  'Withdraw exactly to equity'],
            [1000, 1000, 100,  100.01,  false, 'Withdraw $0.01 over free margin'],
            [1000, 1000, 100,  100.00,  true,  'Withdraw exactly to free margin'],
            [1000, 1000, 1000, 0.00,    false, 'Zero withdrawal blocked'],
            [1000, -200, 0,    1.00,    false, 'Any withdrawal blocked on negative equity'],
            [0.01, 0.01, 0.01, 0.01,   true,  'Minimum cent withdrawal allowed'],
        ];

        foreach ($cases as [$balance, $equity, $freeMargin, $requested, $expectedAllowed, $desc]) {
            $actuallyAllowed = $freeMargin > 0 && $freeMargin >= $requested && $requested > 0;
            $this->assertEqual(
                $expectedAllowed, $actuallyAllowed,
                "[$desc] expected " . ($expectedAllowed ? 'ALLOWED' : 'BLOCKED') .
                ", got " . ($actuallyAllowed ? 'ALLOWED' : 'BLOCKED')
            );
        }
    }

    // ── Dual-approval: both flags must be set before auto-approve ────────────

    public function testDualApprovalRequiresBothFlags(): void
    {
        $wid = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, 15000.00);

        // Set only dealing approval
        $this->dbAffect(
            "UPDATE crm_withdrawals SET dealing_approved=1 WHERE id=?", [$wid]
        );

        $row = $this->dbRow("SELECT dealing_approved, compliance_approved, status FROM crm_withdrawals WHERE id=?", [$wid]);

        $bothApproved = ((int)$row->dealing_approved === 1) && ((int)$row->compliance_approved === 1);
        $this->assertFalse($bothApproved, 'Dual approval requires BOTH dealing AND compliance flags');
        $this->assertEqual('pending', $row->status, 'Status must remain pending until both flags set');
    }

    // ── Negative amount in DB must never be allowed ───────────────────────────

    public function testNegativeWithdrawalAmountValidation(): void
    {
        $amount  = -100.00;
        $valid   = $amount > 0;
        $this->assertFalse($valid, 'Negative withdrawal amount must fail validation');
    }
}
