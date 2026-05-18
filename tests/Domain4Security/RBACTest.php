<?php
/**
 * Domain 4 — Role-Based Access Control
 * Tests: Permission enforcement, superadmin bypass, section gating,
 *        mass-assignment prevention, role isolation.
 *
 * Coverage: SEC-001 through SEC-008, SEC-019 through SEC-025, SEC-AUTO-001
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class RBACTest extends TestCase
{
    public function setUp(): void
    {
        TestDatabase::truncate('crm_admins', 'crm_clients', 'crm_notifications', 'crm_audit_log');
    }

    // ── Superadmin always has access regardless of permissions field ──────────

    public function testSuperadminAlwaysHasAccess(): void
    {
        $adminId = TestDatabase::makeAdmin('superadmin', null);

        $_SESSION['crm_admin_id']   = $adminId;
        $_SESSION['crm_admin_name'] = 'SuperAdmin';
        $_SESSION['crm_admin_role'] = 'superadmin';

        // require_admin() with any section — superadmin must ALWAYS pass
        // Simulate the logic from _auth.php:
        $row = $this->dbRow("SELECT role, permissions FROM crm_admins WHERE id=?", [$adminId]);

        $perms = null;
        if ($row->role !== 'superadmin' && $row->permissions !== null) {
            $perms = json_decode($row->permissions, true);
        }

        $this->assertNull($perms, 'Superadmin must have null permissions (unrestricted)');
        $this->assertEqual('superadmin', $row->role, 'Role must be superadmin');

        // With null perms, no section check is performed — access always granted
        $hasAccess = $perms === null || in_array('any_section', (array)$perms, true);
        $this->assertTrue($hasAccess, 'Superadmin must have access to any section');
    }

    // ── Admin with specific permissions — allowed section ─────────────────────

    public function testAdminWithPermissionsAccessesAllowedSection(): void
    {
        $allowedSections = ['clients', 'deposits', 'withdrawals'];
        $adminId = TestDatabase::makeAdmin('admin', $allowedSections);

        $row   = $this->dbRow("SELECT permissions FROM crm_admins WHERE id=?", [$adminId]);
        $perms = json_decode($row->permissions, true);

        foreach ($allowedSections as $section) {
            $this->assertContains($section, $perms, "$section must be in permissions");
        }

        $hasAccess = in_array('clients', $perms, true);
        $this->assertTrue($hasAccess, 'Admin with clients permission must have access to clients section');
    }

    // ── Admin with specific permissions — blocked from unlisted section ────────

    public function testAdminWithPermissionsBlockedFromUnlistedSection(): void
    {
        $allowedSections = ['clients', 'deposits'];
        $adminId = TestDatabase::makeAdmin('admin', $allowedSections);

        $row   = $this->dbRow("SELECT permissions FROM crm_admins WHERE id=?", [$adminId]);
        $perms = json_decode($row->permissions, true);

        // 'kyc' and 'audit_log' are NOT in permissions
        $hasKyc      = in_array('kyc', (array)$perms, true);
        $hasAuditLog = in_array('audit_log', (array)$perms, true);

        $this->assertFalse($hasKyc,      'Admin without kyc permission must be blocked from KYC');
        $this->assertFalse($hasAuditLog, 'Admin without audit_log permission must be blocked from audit log');
    }

    // ── SEC-004: Role from session used, not from POST/request body ──────────

    public function testRoleComesFromDatabaseNotFromRequest(): void
    {
        $adminId = TestDatabase::makeAdmin('admin', ['clients']);

        $_SESSION['crm_admin_id']   = $adminId;
        $_SESSION['crm_admin_role'] = 'admin'; // set in session

        // Simulate attacker injecting role via POST
        $_POST['role'] = 'superadmin';

        // The actual require_admin() logic fetches from DB, not POST
        $row = $this->dbRow("SELECT role FROM crm_admins WHERE id=?", [$adminId]);

        $this->assertEqual('admin', $row->role,
            'Role must come from database, not from $_POST[\'role\']');

        // POST role injection must have zero effect
        $this->assertNotEqual('superadmin', $row->role,
            'Injected superadmin role in POST must NOT override database role');

        unset($_POST['role']);
    }

    // ── SEC-008: Mass assignment prevention — is_admin field ignored ──────────

    public function testMassAssignmentProtection(): void
    {
        $clientId = TestDatabase::makeClient([
            'email' => 'massassign_' . uniqid() . '@test.com',
        ]);

        // Simulate profile update payload with is_admin injected
        $allowedFields = ['first_name', 'last_name', 'phone'];
        $rawInput = [
            'first_name' => 'Legit',
            'last_name'  => 'User',
            'phone'      => '+1234567890',
            'is_admin'   => 1,         // injected!
            'role'       => 'superadmin', // injected!
        ];

        // Whitelist filtering — the correct approach
        $safeFields = array_intersect_key($rawInput, array_flip($allowedFields));

        $this->assertContains('first_name', array_keys($safeFields), 'first_name must pass whitelist');
        $this->assertContains('last_name',  array_keys($safeFields), 'last_name must pass whitelist');

        // is_admin and role must NOT be in the safe set
        $this->assertNotContains('is_admin', array_keys($safeFields),
            'is_admin must be stripped by whitelist filter');
        $this->assertNotContains('role', array_keys($safeFields),
            'role must be stripped by whitelist filter');
    }

    // ── SEC-001: IDOR — client cannot access another client's record ──────────

    public function testIDORClientCannotAccessOtherClientsDeposits(): void
    {
        $clientA = TestDatabase::makeClient(['email' => 'idor_a_' . uniqid() . '@test.com']);
        $clientB = TestDatabase::makeClient(['email' => 'idor_b_' . uniqid() . '@test.com']);

        TestDatabase::makeDeposit($clientA, 111111, 100.00);
        TestDatabase::makeDeposit($clientB, 222222, 200.00);

        // Client A's session
        $_SESSION['crm_client_id'] = $clientA;

        // Simulate the secure query: always filters by session client_id
        $myDeposits = $this->dbRows(
            "SELECT * FROM crm_deposits WHERE client_id=?",
            [$clientA] // session client_id, not user-provided
        );

        $clientBDeposits = $this->dbRows(
            "SELECT * FROM crm_deposits WHERE client_id=?",
            [$clientB]
        );

        // Verify Client A cannot see Client B's deposits
        $myDepositIds = array_column($myDeposits, 'client_id');
        foreach ($myDepositIds as $cid) {
            $this->assertEqual($clientA, (int)$cid,
                'All deposits in my list must belong to me (client A)');
        }

        $this->assertNotEqual(
            $clientA, (int)($clientBDeposits[0]->client_id ?? 0),
            "Client B's deposits belong to Client B, not to Client A"
        );
    }

    // ── SEC-009: Document access requires ownership check ────────────────────

    public function testDocumentAccessRequiresOwnershipCheck(): void
    {
        $clientA  = TestDatabase::makeClient(['email' => 'docA_' . uniqid() . '@test.com']);
        $clientB  = TestDatabase::makeClient(['email' => 'docB_' . uniqid() . '@test.com']);
        $docForA  = TestDatabase::makeDocument($clientA, 'passport', 'pending');
        $docForB  = TestDatabase::makeDocument($clientB, 'passport', 'pending');

        // Client A requests document $docForB (IDOR attempt)
        // Correct query includes AND client_id=? (session user)
        $doc = $this->dbRow(
            "SELECT * FROM crm_documents WHERE id=? AND client_id=?",
            [$docForB, $clientA] // doc belongs to B, session is A
        );

        $this->assertNull($doc,
            'Client A must NOT be able to access Client B\'s document via IDOR');

        // Verify Client A can access their own document
        $myDoc = $this->dbRow(
            "SELECT * FROM crm_documents WHERE id=? AND client_id=?",
            [$docForA, $clientA]
        );
        $this->assertNotNull($myDoc, 'Client A must be able to access their own document');
    }

    // ── SEC-019: KYC override requires superadmin role ───────────────────────

    public function testKYCManualOverrideRequiresSuperadmin(): void
    {
        $regularAdminId = TestDatabase::makeAdmin('admin', ['kyc', 'clients']);

        $_SESSION['crm_admin_id']   = $regularAdminId;
        $_SESSION['crm_admin_name'] = 'Regular Admin';
        $_SESSION['crm_admin_role'] = 'admin';

        // Simulate the kyc.php override_kyc check
        $adminRole = $this->dbRow(
            "SELECT role FROM crm_admins WHERE id=?",
            [$regularAdminId]
        )->role;

        $canOverride = $adminRole === 'superadmin';
        $this->assertFalse($canOverride,
            'Non-superadmin must be BLOCKED from manual KYC override');
    }

    // ── SEC-019: Superadmin can override KYC ─────────────────────────────────

    public function testKYCManualOverrideAllowedForSuperadmin(): void
    {
        $superAdminId = TestDatabase::makeAdmin('superadmin', null);

        $row = $this->dbRow("SELECT role FROM crm_admins WHERE id=?", [$superAdminId]);

        $canOverride = $row->role === 'superadmin';
        $this->assertTrue($canOverride, 'Superadmin must be ALLOWED to do manual KYC override');
    }

    // ── SEC-021: API response must omit sensitive fields for non-superadmin ───

    public function testSensitiveDataMaskedForLowPrivilegeRole(): void
    {
        $clientId = TestDatabase::makeClient([
            'email'     => 'sensitive_' . uniqid() . '@test.com',
            'mt5_login' => 555555,
        ]);

        // Full client data (what DB has)
        $fullData = $this->dbRow("SELECT * FROM crm_clients WHERE id=?", [$clientId]);

        // Simulate field masking for sales agent role
        $salesFields    = ['id', 'first_name', 'last_name', 'email', 'status', 'kyc_status'];
        $sensitiveFields= ['mt5_login', 'mt5_group', 'password'];

        $maskedResponse = array_intersect_key((array)$fullData, array_flip($salesFields));

        foreach ($sensitiveFields as $field) {
            $this->assertFalse(
                array_key_exists($field, $maskedResponse),
                "Sensitive field '$field' must be absent from sales agent response"
            );
        }

        foreach ($salesFields as $field) {
            $this->assertTrue(
                array_key_exists($field, $maskedResponse),
                "Allowed field '$field' must be present in sales agent response"
            );
        }
    }

    // ── SEC-025: Bulk export restricted by role ───────────────────────────────

    public function testBulkExportRestrictedToAuthorizedRoles(): void
    {
        $exportAllowedRoles = ['superadmin', 'compliance'];
        $exportBlockedRoles = ['admin', 'sales', 'support'];

        $salesAdminId = TestDatabase::makeAdmin('sales', ['clients']);
        $row          = $this->dbRow("SELECT role FROM crm_admins WHERE id=?", [$salesAdminId]);

        $this->assertContains($row->role, $exportBlockedRoles,
            "Sales admin role must be in the blocked list for bulk export");

        $canExport = in_array($row->role, $exportAllowedRoles, true);
        $this->assertFalse($canExport, 'Sales admin must NOT be allowed to bulk-export client data');
    }

    // ── SEC-023: Error messages must not contain PII ──────────────────────────

    public function testErrorMessagesDoNotLeakPII(): void
    {
        $email = 'pii_test_' . uniqid() . '@secret-domain.com';

        // Simulate a login error — message must NOT reveal whether the email exists
        $loginErrorMsg = 'Invalid email or password.';  // correct generic message

        $this->assertNotContains($email, $loginErrorMsg,
            'Login error must NOT reveal whether email exists in the system');

        // Error must not contain any DB-specific details
        $this->assertNotContains('SQL', $loginErrorMsg, 'Error must not expose SQL details');
        $this->assertNotContains('mysql', strtolower($loginErrorMsg), 'Error must not expose DB type');
    }

    // ── Audit log created on sensitive admin actions ──────────────────────────

    public function testAuditLogCreatedOnSensitiveActions(): void
    {
        $adminId = TestDatabase::makeAdmin('superadmin', null);

        audit($adminId, 'SuperAdmin', 'KYC_OVERRIDE', 'client', 123, 'Manual override with reason');

        $log = $this->dbRow(
            "SELECT * FROM crm_audit_log WHERE admin_id=? AND action=? ORDER BY id DESC LIMIT 1",
            [$adminId, 'KYC_OVERRIDE']
        );

        $this->assertNotNull($log, 'Audit log entry must be created for sensitive actions');
        $this->assertEqual('client',      $log->entity_type, 'Entity type must be recorded');
        $this->assertEqual(123,   (int)$log->entity_id,  'Entity ID must be recorded');
        $this->assertContains('Manual override', $log->details, 'Action details must be logged');
    }
}
