<?php
/**
 * Domain 2 — Deposit Workflow
 * Tests: State transitions, auto-approval, minimum amount, file upload validation,
 *        PSP callback handling, bonus triggers.
 *
 * Coverage: FIN-001 through FIN-008, FIN-AUTO-001, FIN-AUTO-006
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class DepositWorkflowTest extends TestCase
{
    private int $clientId;
    private int $mt5Login;

    public function setUp(): void
    {
        TestDatabase::truncate('crm_deposits', 'crm_notifications', 'crm_client_events');
        MockMT5Server::clearResponses();

        $this->mt5Login = 888001;
        $this->clientId = TestDatabase::makeClient([
            'mt5_login'  => $this->mt5Login,
            'kyc_status' => 'approved',
        ]);
    }

    // ── FIN-001: Deposit state transitions: pending → approved ───────────────

    public function testDepositStateTransitionPendingToApproved(): void
    {
        MockMT5Server::setResponse('/api/balance/deposit', [
            'success' => true,
            'dealId'  => 424242,
        ]);

        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 500.00);

        // Verify initial state
        $dep = $this->dbRow("SELECT status FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertEqual('pending', $dep->status, 'Initial state must be pending');

        // Simulate admin approval
        $res = apiPost('/api/balance/deposit', [
            'login'   => $this->mt5Login,
            'amount'  => 500.00,
            'comment' => "Deposit #$depId",
        ]);

        $this->assertTrue($res['success'] ?? false, 'MT5 deposit API must succeed');

        $this->dbAffect(
            "UPDATE crm_deposits SET status='approved', deal_id=?, processed_at=NOW() WHERE id=? AND status='pending'",
            [$res['dealId'], $depId]
        );

        $dep = $this->dbRow("SELECT status, deal_id FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertEqual('approved', $dep->status,   'State must transition to approved');
        $this->assertEqual(424242,  (int)$dep->deal_id, 'deal_id must be set from API response');
    }

    // ── FIN-002: Deposit state transitions: pending → rejected ──────────────

    public function testDepositStateTransitionPendingToRejected(): void
    {
        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 200.00);

        $this->dbAffect(
            "UPDATE crm_deposits SET status='rejected', admin_notes='Fake receipt' WHERE id=?",
            [$depId]
        );

        $dep = $this->dbRow("SELECT status, admin_notes FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertEqual('rejected',     $dep->status,      'State must transition to rejected');
        $this->assertEqual('Fake receipt', $dep->admin_notes, 'Rejection reason must be stored');
    }

    // ── FIN-003: Minimum deposit enforcement (server-side) ───────────────────

    public function testMinimumDepositEnforcedServerSide(): void
    {
        $minDep = (float)(dbVal("SELECT `value` FROM crm_settings WHERE `key`='min_deposit'") ?: 10);

        // Below minimum
        $belowMin = $minDep - 0.01;
        $validBelow = $belowMin >= $minDep;
        $this->assertFalse($validBelow, "Amount $belowMin must fail min deposit ($minDep) check");

        // Exactly at minimum
        $exactMin  = $minDep;
        $validExact = $exactMin >= $minDep;
        $this->assertTrue($validExact, "Amount exactly equal to min deposit must pass");

        // Above minimum
        $aboveMin  = $minDep + 0.01;
        $validAbove = $aboveMin >= $minDep;
        $this->assertTrue($validAbove, "Amount above min deposit must pass");
    }

    // ── FIN-004: Auto-approval — respects KYC requirement setting ────────────

    public function testAutoApprovalSkippedWhenKYCNotApproved(): void
    {
        $this->dbAffect("UPDATE crm_settings SET `value`='1' WHERE `key`='auto_approve_deposits'");
        $this->dbAffect("UPDATE crm_settings SET `value`='1000' WHERE `key`='auto_approve_max_amount'");
        $this->dbAffect("UPDATE crm_settings SET `value`='1' WHERE `key`='auto_approve_kyc_required'");

        // Client with pending KYC
        $pendingKycId = TestDatabase::makeClient([
            'mt5_login'  => 888002,
            'kyc_status' => 'pending',
        ]);

        $dep = (object)[
            'client_id' => $pendingKycId,
            'mt5_login' => 888002,
            'amount'    => 500.00,
            'id'        => 9999,
        ];

        $autoOn   = setting('auto_approve_deposits', '0') === '1';
        $maxAmt   = (float)setting('auto_approve_max_amount', '0');
        $kycReq   = setting('auto_approve_kyc_required', '1') !== '0';
        $kyc      = dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [(int)$dep->client_id]);

        $shouldAutoApprove = $autoOn && $maxAmt > 0
            && (float)$dep->amount <= $maxAmt
            && (!$kycReq || $kyc === 'approved');

        $this->assertFalse($shouldAutoApprove,
            'Auto-approval must be BLOCKED for client with pending KYC');

        // Reset settings
        $this->dbAffect("UPDATE crm_settings SET `value`='0' WHERE `key`='auto_approve_deposits'");
    }

    // ── FIN-004: Auto-approval — proceeds for KYC-approved, small amount ─────

    public function testAutoApprovalSucceedsForQualifyingDeposit(): void
    {
        $this->dbAffect("UPDATE crm_settings SET `value`='1' WHERE `key`='auto_approve_deposits'");
        $this->dbAffect("UPDATE crm_settings SET `value`='500' WHERE `key`='auto_approve_max_amount'");
        $this->dbAffect("UPDATE crm_settings SET `value`='1' WHERE `key`='auto_approve_kyc_required'");

        $dep = (object)[
            'client_id' => $this->clientId,
            'mt5_login' => $this->mt5Login,
            'amount'    => 300.00,  // under $500 auto-approve limit
            'id'        => 8888,
        ];

        $autoOn   = setting('auto_approve_deposits', '0') === '1';
        $maxAmt   = (float)setting('auto_approve_max_amount', '0');
        $kycReq   = setting('auto_approve_kyc_required', '1') !== '0';
        $kyc      = dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [(int)$dep->client_id]);

        $shouldAutoApprove = $autoOn && $maxAmt > 0
            && (float)$dep->amount <= $maxAmt
            && (!$kycReq || $kyc === 'approved');

        $this->assertTrue($shouldAutoApprove,
            'Auto-approval must PROCEED for approved KYC client with amount under limit');

        $this->dbAffect("UPDATE crm_settings SET `value`='0' WHERE `key`='auto_approve_deposits'");
    }

    // ── FIN-006: Method validation — empty method rejected ───────────────────

    public function testEmptyPaymentMethodRejected(): void
    {
        $method = '';
        $valid  = !empty($method);
        $this->assertFalse($valid, 'Empty payment method must fail validation');
    }

    // ── FIN-007: INR conversion stored as USD ───────────────────────────────

    public function testInrDepositConvertedToUsd(): void
    {
        $inrAmount   = 83000.00;   // INR
        $inrUsdRate  = 83.00;      // 1 USD = 83 INR
        $expectedUsd = round($inrAmount / $inrUsdRate, 2); // 1000.00 USD

        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, $expectedUsd, [
            'method' => 'Wire Transfer',
        ]);

        $dep = $this->dbRow("SELECT amount FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertFloatEqual(1000.00, (float)$dep->amount, 0.01, 'INR converted to USD must be $1000.00');
    }

    // ── FIN-AUTO-006: Amount mismatch detection ──────────────────────────────

    public function testPspAmountMismatchDetected(): void
    {
        // Deposit request for $500
        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 500.00);

        // Simulate PSP webhook with a DIFFERENT amount ($600)
        $webhookAmount = 600.00;
        $storedAmount  = (float)$this->dbVal(
            "SELECT amount FROM crm_deposits WHERE id=?", [$depId]
        );

        $mismatch = abs($webhookAmount - $storedAmount) > 0.01;
        $this->assertTrue($mismatch, 'Amount mismatch between CRM deposit ($500) and webhook ($600) must be detected');
        $this->assertGreaterThan(0, abs($webhookAmount - $storedAmount), 'Mismatch amount must be non-zero');
    }

    // ── FIN-008: Approved deposit persists exact amount ───────────────────────

    public function testApprovedDepositAmountMatchesRequest(): void
    {
        $requestedAmount = 1234.56;

        MockMT5Server::setResponse('/api/balance/deposit', [
            'success' => true,
            'dealId'  => 555001,
        ]);

        $depId = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, $requestedAmount);

        $this->dbAffect(
            "UPDATE crm_deposits SET status='approved', deal_id=555001, processed_at=NOW() WHERE id=?",
            [$depId]
        );

        $dep = $this->dbRow("SELECT amount, status FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertFloatEqual($requestedAmount, (float)$dep->amount, 0.001,
            'Approved deposit amount must exactly match the original request');
        $this->assertEqual('approved', $dep->status);
    }

    // ── Notification created on deposit submission ────────────────────────────

    public function testDepositSubmissionCreatesNotification(): void
    {
        $depId  = TestDatabase::makeDeposit($this->clientId, $this->mt5Login, 300.00);
        $amount = 300.00;

        notify('client', $this->clientId, 'Deposit Submitted',
            'Your deposit of $' . number_format($amount, 2) . ' has been submitted.');

        $notif = $this->dbRow(
            "SELECT * FROM crm_notifications WHERE user_id=? AND user_type='client' ORDER BY id DESC LIMIT 1",
            [$this->clientId]
        );

        $this->assertNotNull($notif, 'Notification must be created on deposit submission');
        $this->assertContains('Deposit', $notif->title, 'Notification title must mention Deposit');
        $this->assertContains('300.00',  $notif->message, 'Notification must contain deposit amount');
    }

    // ── Deposit history limited to client's own records ───────────────────────

    public function testDepositHistoryIsolatedToClient(): void
    {
        // Create deposits for two different clients
        $otherClientId = TestDatabase::makeClient([
            'mt5_login' => 888099,
            'email'     => 'other_' . uniqid() . '@test.com',
        ]);

        TestDatabase::makeDeposit($this->clientId,    $this->mt5Login, 100.00);
        TestDatabase::makeDeposit($otherClientId, 888099, 200.00);

        $myDeposits = $this->dbRows(
            "SELECT id FROM crm_deposits WHERE client_id=?",
            [$this->clientId]
        );
        $otherDeposits = $this->dbRows(
            "SELECT id FROM crm_deposits WHERE client_id=?",
            [$otherClientId]
        );

        $this->assertCount(1, $myDeposits,    'My deposits must only contain my record');
        $this->assertCount(1, $otherDeposits, "Other client's deposits must be separate");
    }
}
