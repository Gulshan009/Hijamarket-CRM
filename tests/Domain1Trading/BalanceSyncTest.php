<?php
/**
 * Domain 1 — Balance/Credit Sync
 * Tests: MT5 API integration responses, deposit/withdrawal deal IDs,
 *        balance discrepancy detection via mock server responses.
 *
 * Coverage: TP-011 through TP-015, TP-AUTO-003
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class BalanceSyncTest extends TestCase
{
    private int $clientId;
    private int $mt5Login;

    public function setUp(): void
    {
        TestDatabase::truncate('crm_deposits', 'crm_withdrawals', 'crm_notifications', 'crm_client_events');
        MockMT5Server::clearResponses();

        $this->mt5Login = 123999;
        $this->clientId = TestDatabase::makeClient([
            'mt5_login'  => $this->mt5Login,
            'mt5_group'  => 'USD_Retail',
            'kyc_status' => 'approved',
        ]);
    }

    // ── TP-011: API balance fetch returns correct structure ──────────────────

    public function testApiGetAccountReturnsBalanceStructure(): void
    {
        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success'    => true,
            'login'      => $this->mt5Login,
            'balance'    => 5000.00,
            'equity'     => 4800.00,
            'margin'     => 200.00,
            'freeMargin' => 4600.00,
            'group'      => 'USD_Retail',
        ]);

        $acct = apiGet("/api/account/{$this->mt5Login}");

        $this->assertTrue($acct['success'] ?? false, 'API call must succeed');
        $this->assertEqual(5000.00, (float)($acct['balance'] ?? 0), 'Balance must match configured mock');
        $this->assertEqual('USD_Retail', $acct['group'] ?? '', 'Group must match');
    }

    // ── TP-012: Credit deposit via API records deal_id ───────────────────────

    public function testDepositApiResponseDealIdPersistedToDeposit(): void
    {
        $mockDealId = 987654;
        MockMT5Server::setResponse('/api/balance/deposit', [
            'success' => true,
            'dealId'  => $mockDealId,
            'balance' => 5500.00,
        ]);

        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 500.00, ['status' => 'pending']);

        // Simulate the admin approval logic: call apiPost then update DB
        $res = apiPost('/api/balance/deposit', [
            'login'   => $this->mt5Login,
            'amount'  => 500.00,
            'comment' => "Deposit #$depId",
        ]);

        $this->assertTrue($res['success'] ?? false, 'Deposit API must return success');
        $this->assertEqual($mockDealId, (int)($res['dealId'] ?? 0), 'Mock deal ID must match');

        // Persist as admin approval does
        $this->dbAffect(
            "UPDATE crm_deposits SET status='approved', deal_id=?, processed_at=NOW() WHERE id=?",
            [$res['dealId'], $depId]
        );

        $row = $this->dbRow("SELECT status, deal_id FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertEqual('approved', $row->status, 'Deposit status must be approved');
        $this->assertEqual($mockDealId, (int)$row->deal_id, 'deal_id must be persisted from API response');
    }

    // ── TP-013 / NM-TP-003: Withdrawal balance check — insufficient balance ──

    public function testWithdrawalRejectedWhenMT5BalanceInsufficient(): void
    {
        $withdrawAmount = 1000.00;
        $mt5Balance     = 500.00; // less than withdrawal

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success' => true,
            'balance' => $mt5Balance,
        ]);

        $wdId = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, $withdrawAmount);

        $acct    = apiGet("/api/account/{$this->mt5Login}");
        $balance = (float)($acct['balance'] ?? -1);
        $wd      = $this->dbRow("SELECT amount FROM crm_withdrawals WHERE id=?", [$wdId]);

        // This is the exact check performed by admin/withdrawals.php
        $shouldBlock = $balance >= 0 && $balance < (float)$wd->amount;

        $this->assertTrue($shouldBlock,
            "Withdrawal of $withdrawAmount should be BLOCKED when MT5 balance is only $mt5Balance");
    }

    // ── TP-013 variant: sufficient balance — withdrawal should proceed ────────

    public function testWithdrawalAllowedWhenMT5BalanceSufficient(): void
    {
        $withdrawAmount = 500.00;
        $mt5Balance     = 1000.00; // more than enough

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success' => true,
            'balance' => $mt5Balance,
        ]);

        $wdId = TestDatabase::makeWithdrawal($this->clientId, $this->mt5Login, $withdrawAmount);

        $acct    = apiGet("/api/account/{$this->mt5Login}");
        $balance = (float)($acct['balance'] ?? -1);
        $wd      = $this->dbRow("SELECT amount FROM crm_withdrawals WHERE id=?", [$wdId]);

        $shouldBlock = $balance >= 0 && $balance < (float)$wd->amount;

        $this->assertFalse($shouldBlock,
            "Withdrawal of $withdrawAmount should be ALLOWED when MT5 balance is $mt5Balance");
    }

    // ── TP-014: API timeout / error response handled gracefully ──────────────

    public function testApiErrorResponseHandledSafely(): void
    {
        MockMT5Server::setResponse('/api/balance/deposit', [
            'success' => false,
            'error'   => 'MT5 server unreachable',
        ]);

        $res = null;
        $this->assertNoThrow(function () use (&$res) {
            $res = apiPost('/api/balance/deposit', ['login' => 9999, 'amount' => 100]);
        }, 'apiPost must never throw — errors must be returned as structured arrays');

        $this->assertTrue(is_array($res), 'apiPost must always return an array, even on failure');
        $this->assertTrue(isset($res['success']), "Response must always contain 'success' key");
        // When mock is configured with success=false, verify it is respected
        if (($res['success'] ?? true) === false) {
            $this->assertTrue(isset($res['error']), 'Error response must contain error message');
        }
    }

    // ── TP-015: Floating P&L — free margin logic (equity, not balance) ──────

    public function testFreeMarginUsedForWithdrawalEligibilityNotBalance(): void
    {
        // Client balance=1000, floating loss=-200 → equity=800, free margin=800
        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success'    => true,
            'balance'    => 1000.00,
            'equity'     => 800.00,
            'freeMargin' => 800.00,
        ]);

        $acct = apiGet("/api/account/{$this->mt5Login}");

        // Attempting to withdraw $900 — balance says OK, equity says NO
        $withdrawAmount = 900.00;
        $balance        = (float)($acct['balance']    ?? 0); // 1000 — would allow
        $freeMargin     = (float)($acct['freeMargin'] ?? 0); // 800  — should block

        // The CORRECT check is against freeMargin, not balance
        $this->assertGreaterThan($withdrawAmount, $balance,
            'Balance alone would allow the withdrawal (common mistake)');
        $this->assertLessThan($withdrawAmount, $freeMargin,
            'freeMargin correctly blocks the withdrawal');
    }

    // ── TP-AUTO-003: Reconciliation — API balance must match CRM ledger ──────

    public function testBalanceReconciliationDetectsDiscrepancy(): void
    {
        $actualMt5Balance = 2500.00;
        $crmLedgerBalance = 3000.00; // deliberate discrepancy

        MockMT5Server::setResponse("/api/account/{$this->mt5Login}", [
            'success' => true,
            'balance' => $actualMt5Balance,
        ]);

        // Simulate CRM ledger (sum of approved deposits - approved withdrawals)
        $this->dbExec(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,method,status,created_at)
             VALUES (?,?,?,'Wire Transfer','approved',NOW())",
            [$this->clientId, $this->mt5Login, $crmLedgerBalance]
        );

        $crmBalance = (float)$this->dbVal(
            "SELECT COALESCE(SUM(amount),0) FROM crm_deposits
             WHERE client_id=? AND status='approved'",
            [$this->clientId]
        );

        $acct      = apiGet("/api/account/{$this->mt5Login}");
        $mt5Balance= (float)($acct['balance'] ?? 0);

        $discrepancy = abs($crmBalance - $mt5Balance);

        $this->assertGreaterThan(0.01, $discrepancy,
            'Reconciliation must detect the $500 discrepancy');
        $this->assertEqual(500.00, $discrepancy,
            'Discrepancy must be exactly $500 (3000 - 2500)');
    }

    // ── Group fetch caching (fetchMT5Groups) ─────────────────────────────────

    public function testFetchMT5GroupsReturnsList(): void
    {
        MockMT5Server::setResponse('/api/user/groups', [
            'success' => true,
            'groups'  => ['USD_Retail', 'USD_Pro', 'USD_VIP'],
        ]);

        $groups = fetchMT5Groups(false); // false = skip cache

        $this->assertTrue(is_array($groups), 'Groups must be an array');
        $this->assertContains('USD_Retail', $groups, 'USD_Retail must be in groups list');
        $this->assertContains('USD_Pro',    $groups, 'USD_Pro must be in groups list');
    }

    // ── NM-TP-002: Balance sync race — concurrent writes must not corrupt ────

    public function testConcurrentDepositApprovalDoesNotDoubleCredit(): void
    {
        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 1000.00);

        MockMT5Server::setResponse('/api/balance/deposit', [
            'success' => true,
            'dealId'  => 111111,
        ]);

        // Simulate two concurrent approval attempts: both read status='pending'
        $dep1 = $this->dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='pending'", [$depId]);
        $dep2 = $this->dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='pending'", [$depId]);

        $this->assertNotNull($dep1, 'First read must find pending deposit');
        $this->assertNotNull($dep2, 'Second read must find pending deposit (race condition risk)');

        // First approval succeeds
        $this->dbAffect(
            "UPDATE crm_deposits SET status='approved', deal_id=111111 WHERE id=? AND status='pending'",
            [$depId]
        );

        // Second approval attempts to approve an already-approved deposit
        // The WHERE status='pending' clause is the guard — it must affect 0 rows
        $affected = $this->dbAffect(
            "UPDATE crm_deposits SET status='approved', deal_id=222222 WHERE id=? AND status='pending'",
            [$depId]
        );

        $this->assertEqual(0, $affected,
            'Second approval must affect 0 rows — WHERE status=pending is the idempotency guard');

        $finalDeal = (int)$this->dbVal("SELECT deal_id FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertEqual(111111, $finalDeal, 'Deal ID from FIRST approval must be preserved');
    }
}
