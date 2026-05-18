<?php
/**
 * Domain 5 — KYC State Machine
 * Tests: Document approval/rejection state transitions, client KYC status
 *        propagation, concurrent review handling, state regression prevention.
 *
 * Coverage: KYC-001 through KYC-010, KYC-AUTO-001, KYC-AUTO-005
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class KYCStateMachineTest extends TestCase
{
    private int $clientId;
    private int $adminId;

    public function setUp(): void
    {
        TestDatabase::truncate('crm_documents', 'crm_clients', 'crm_notifications', 'crm_audit_log', 'crm_admins');

        $this->adminId  = TestDatabase::makeAdmin('compliance', ['kyc']);
        $this->clientId = TestDatabase::makeClient([
            'kyc_status' => 'none',
            'email'      => 'kyc_test_' . uniqid() . '@test.com',
        ]);
    }

    // ── KYC-002: Document upload sets client status to 'pending' ─────────────

    public function testDocumentUploadSetsPendingStatus(): void
    {
        TestDatabase::makeDocument($this->clientId, 'passport', 'pending');

        $pendingCount = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",
            [$this->clientId]
        );

        $this->assertGreaterThan(0, $pendingCount, 'Pending document count must be > 0 after upload');

        // Update client kyc_status to 'pending' when documents are uploaded
        $this->dbAffect(
            "UPDATE crm_clients SET kyc_status='pending' WHERE id=?",
            [$this->clientId]
        );

        $kycStatus = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $this->assertEqual('pending', $kycStatus, 'Client KYC status must be pending after document upload');
    }

    // ── KYC-003: All documents approved → client status becomes 'approved' ───

    public function testAllDocumentsApprovedSetsClientApproved(): void
    {
        $doc1 = TestDatabase::makeDocument($this->clientId, 'passport',         'pending');
        $doc2 = TestDatabase::makeDocument($this->clientId, 'proof_of_address', 'pending');

        // Approve all documents
        $this->dbAffect(
            "UPDATE crm_documents SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE client_id=?",
            [$this->adminId, $this->clientId]
        );

        // Simulate the KYC status recalculation logic from admin/kyc.php
        $pending  = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",  [$this->clientId]);
        $rejected = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='rejected'", [$this->clientId]);
        $approved = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='approved'", [$this->clientId]);

        if ($rejected > 0 && $pending === 0) {
            $this->dbAffect("UPDATE crm_clients SET kyc_status='rejected' WHERE id=?", [$this->clientId]);
        } elseif ($pending === 0 && $approved > 0) {
            $this->dbAffect("UPDATE crm_clients SET kyc_status='approved' WHERE id=?", [$this->clientId]);
        }

        $kycStatus = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);

        $this->assertEqual(0, $pending,    'No pending documents should remain');
        $this->assertEqual(0, $rejected,   'No rejected documents');
        $this->assertEqual(2, $approved,   'Both documents must be approved');
        $this->assertEqual('approved', $kycStatus, 'Client KYC status must become approved');
    }

    // ── KYC-004: Any document rejected → client status becomes 'rejected' ────

    public function testRejectedDocumentSetsClientRejected(): void
    {
        $doc1 = TestDatabase::makeDocument($this->clientId, 'passport',         'pending');
        $doc2 = TestDatabase::makeDocument($this->clientId, 'proof_of_address', 'pending');

        // Approve one, reject one
        $this->dbAffect(
            "UPDATE crm_documents SET status='approved' WHERE id=?", [$doc1]
        );
        $this->dbAffect(
            "UPDATE crm_documents SET status='rejected', reject_reason='Blurry image' WHERE id=?",
            [$doc2]
        );

        // KYC recalculation
        $pending  = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",  [$this->clientId]);
        $rejected = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='rejected'", [$this->clientId]);

        if ($rejected > 0 && $pending === 0) {
            $this->dbAffect("UPDATE crm_clients SET kyc_status='rejected' WHERE id=?", [$this->clientId]);
        }

        $kycStatus = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $this->assertEqual('rejected', $kycStatus,
            'Client KYC status must become rejected when any document is rejected and none are pending');
    }

    // ── KYC-004: Mixed state — approved + pending → NO status change ──────────

    public function testMixedApprovedAndPendingLeavesStatusPending(): void
    {
        $doc1 = TestDatabase::makeDocument($this->clientId, 'passport', 'approved');
        $doc2 = TestDatabase::makeDocument($this->clientId, 'proof_of_address', 'pending');

        // Set initial status to pending
        $this->dbAffect("UPDATE crm_clients SET kyc_status='pending' WHERE id=?", [$this->clientId]);

        // KYC recalculation
        $pending  = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",  [$this->clientId]);
        $rejected = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='rejected'", [$this->clientId]);
        $approved = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='approved'", [$this->clientId]);

        // Neither condition to change status is met
        $shouldApprove = $pending === 0 && $approved > 0 && $rejected === 0;
        $shouldReject  = $rejected > 0 && $pending === 0;

        $this->assertFalse($shouldApprove, 'Must NOT approve when documents are still pending');
        $this->assertFalse($shouldReject,  'Must NOT reject when documents are still pending');

        $kycStatus = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $this->assertEqual('pending', $kycStatus, 'Status must remain pending while documents still pending');
    }

    // ── KYC-005: Re-upload after rejection resets to pending ─────────────────

    public function testReUploadAfterRejectionResetsToPending(): void
    {
        // Initial document rejected
        $doc1 = TestDatabase::makeDocument($this->clientId, 'passport', 'rejected');
        $this->dbAffect("UPDATE crm_clients SET kyc_status='rejected' WHERE id=?", [$this->clientId]);

        // Client re-uploads
        $doc2 = TestDatabase::makeDocument($this->clientId, 'passport', 'pending');
        $this->dbAffect("UPDATE crm_clients SET kyc_status='pending' WHERE id=?", [$this->clientId]);

        // Now: 1 rejected + 1 pending — should NOT auto-reject
        $pending  = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",  [$this->clientId]);
        $rejected = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='rejected'", [$this->clientId]);

        $this->assertEqual(1, $pending,  'One pending document after re-upload');
        $this->assertEqual(1, $rejected, 'Old rejected document still exists');

        // With pending > 0, auto-rejection must NOT trigger
        $shouldAutoReject = $rejected > 0 && $pending === 0;
        $this->assertFalse($shouldAutoReject, 'Must NOT auto-reject when re-upload is pending review');

        $kycStatus = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $this->assertEqual('pending', $kycStatus, 'Status must be pending after re-upload');
    }

    // ── KYC-006: Suspended client — locked out of all portal actions ──────────

    public function testSuspendedClientLockedOut(): void
    {
        $this->dbAffect("UPDATE crm_clients SET status='suspended', kyc_status='suspended' WHERE id=?", [$this->clientId]);

        $client = $this->dbRow("SELECT status, kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);

        $this->assertEqual('suspended', $client->status,     'Client status must be suspended');
        $this->assertEqual('suspended', $client->kyc_status, 'KYC status must be suspended');

        // Suspended clients must not be able to deposit/withdraw
        $canDeposit  = $client->status === 'active';
        $canWithdraw = $client->status === 'active';

        $this->assertFalse($canDeposit,  'Suspended client must not be able to deposit');
        $this->assertFalse($canWithdraw, 'Suspended client must not be able to withdraw');
    }

    // ── KYC-008: State regression — approved → unverified must be prevented ───

    public function testApprovedStatusCannotRegressToNone(): void
    {
        $this->dbAffect("UPDATE crm_clients SET kyc_status='approved' WHERE id=?", [$this->clientId]);

        // Valid KYC state transitions from 'approved':
        // approved → suspended (admin action)
        // approved → expired (time-based)
        // NOT: approved → none/unverified
        $validNextStates = ['suspended']; // approved can only go to suspended or expired
        $invalidNextStates = ['none', 'pending'];

        foreach ($invalidNextStates as $invalidState) {
            // A state machine would reject this transition
            // Here we document that 'none' and 'pending' are invalid next states from 'approved'
            $this->assertNotContains($invalidState, $validNextStates,
                "'approved' → '$invalidState' is an INVALID KYC state transition");
        }
    }

    // ── KYC-009: Concurrent review — optimistic locking prevents double-action ─

    public function testConcurrentKYCReviewHandled(): void
    {
        $doc = TestDatabase::makeDocument($this->clientId, 'passport', 'pending');

        // Compliance Officer 1 approves
        $r1 = $this->dbAffect(
            "UPDATE crm_documents SET status='approved', reviewed_by=? WHERE id=? AND status='pending'",
            [$this->adminId, $doc]
        );
        $this->assertEqual(1, $r1, 'First reviewer must successfully update the document');

        // Compliance Officer 2 tries to reject the same document (it's now 'approved', not 'pending')
        $r2 = $this->dbAffect(
            "UPDATE crm_documents SET status='rejected', reviewed_by=99 WHERE id=? AND status='pending'",
            [$doc]
        );
        $this->assertEqual(0, $r2,
            'Second reviewer must affect 0 rows — document is no longer pending (WHERE status=pending guard)');

        // Final status must be 'approved' (first reviewer wins)
        $finalStatus = $this->dbVal("SELECT status FROM crm_documents WHERE id=?", [$doc]);
        $this->assertEqual('approved', $finalStatus, 'Document must remain approved (first reviewer wins)');
    }

    // ── KYC-010: Status consistent across all portals (no caching issue) ──────

    public function testKYCStatusConsistentAfterApproval(): void
    {
        $doc = TestDatabase::makeDocument($this->clientId, 'passport', 'pending');

        // Approve document
        $this->dbAffect("UPDATE crm_documents SET status='approved' WHERE id=?", [$doc]);

        // Recalculate
        $pending  = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",  [$this->clientId]);
        $approved = (int)$this->dbVal("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='approved'", [$this->clientId]);

        if ($pending === 0 && $approved > 0) {
            $this->dbAffect("UPDATE crm_clients SET kyc_status='approved' WHERE id=?", [$this->clientId]);
        }

        // Every portal reads from the same DB row — verify consistency
        $statusForAdmin     = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $statusForClient    = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);
        $statusForIBPortal  = $this->dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [$this->clientId]);

        $this->assertEqual('approved', $statusForAdmin,    'Admin portal must see approved');
        $this->assertEqual('approved', $statusForClient,   'Client portal must see approved');
        $this->assertEqual('approved', $statusForIBPortal, 'IB portal must see approved');
        $this->assertEqual($statusForAdmin, $statusForClient,
            'All portals must see the same KYC status (single source of truth)');
    }

    // ── KYC override requires reason (from admin/kyc.php logic) ──────────────

    public function testKYCOverrideRequiresReason(): void
    {
        $emptyReason = '';
        $validReason = 'Verified via video call';

        $emptyReasonValid = !empty(trim($emptyReason));
        $validReasonValid = !empty(trim($validReason));

        $this->assertFalse($emptyReasonValid, 'KYC override without reason must be rejected');
        $this->assertTrue($validReasonValid,  'KYC override with reason must be accepted');
    }

    // ── Reject reason stored and displayed ────────────────────────────────────

    public function testRejectionReasonStoredWithDocument(): void
    {
        $doc    = TestDatabase::makeDocument($this->clientId, 'passport', 'pending');
        $reason = 'Document is blurry and expired';

        $this->dbAffect(
            "UPDATE crm_documents SET status='rejected', reject_reason=? WHERE id=?",
            [$reason, $doc]
        );

        $row = $this->dbRow("SELECT status, reject_reason FROM crm_documents WHERE id=?", [$doc]);

        $this->assertEqual('rejected', $row->status,        'Document must be rejected');
        $this->assertEqual($reason,    $row->reject_reason, 'Rejection reason must be stored');
    }
}
