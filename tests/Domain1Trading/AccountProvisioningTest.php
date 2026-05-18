<?php
/**
 * Domain 1 — Trading Platform Integration
 * Tests: Account provisioning, group mapping, password sync, multi-account management
 *
 * Coverage: TP-001 through TP-010, TP-AUTO-001, TP-AUTO-007
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class AccountProvisioningTest extends TestCase
{
    private int $clientId;

    public function setUp(): void
    {
        // Fresh client for each test, rolls back to clean state
        TestDatabase::truncate(
            'crm_client_accounts',
            'crm_client_events',
            'crm_notifications'
        );

        $this->clientId = TestDatabase::makeClient([
            'mt5_login'  => 123456,
            'mt5_group'  => 'USD_Retail',
            'kyc_status' => 'approved',
        ]);
    }

    // ── TP-001: Standard account creation stores correct data ────────────────

    public function testAddClientAccountStoresLoginAndGroup(): void
    {
        addClientAccount($this->clientId, 200001, 'USD_Retail', 'Primary', true);

        $acc = $this->dbRow(
            "SELECT * FROM crm_client_accounts WHERE client_id=? AND mt5_login=?",
            [$this->clientId, 200001]
        );

        $this->assertNotNull($acc, 'Account record must exist in crm_client_accounts');
        $this->assertEqual('USD_Retail', $acc->mt5_group, 'MT5 group persisted correctly');
        $this->assertEqual('Primary', $acc->label, 'Label persisted correctly');
        $this->assertEqual(1, (int)$acc->is_primary, 'Account flagged as primary');
        $this->assertEqual('active', $acc->status, 'Account status is active');
    }

    // ── TP-003: Duplicate provisioning — ON DUPLICATE KEY UPDATE, not double-insert ──

    public function testDuplicateProvisioningDoesNotDoubleInsert(): void
    {
        addClientAccount($this->clientId, 200002, 'USD_Retail', '', true);
        addClientAccount($this->clientId, 200002, 'USD_Pro',   '', true); // same login, new group

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_client_accounts WHERE client_id=? AND mt5_login=?",
            [$this->clientId, 200002]
        );

        $this->assertEqual(1, $count, 'Duplicate mt5_login must not create two rows');

        // Verify the group was updated (ON DUPLICATE KEY UPDATE mt5_group)
        $acc = $this->dbRow(
            "SELECT mt5_group FROM crm_client_accounts WHERE client_id=? AND mt5_login=?",
            [$this->clientId, 200002]
        );
        $this->assertEqual('USD_Pro', $acc->mt5_group, 'Group updated on duplicate provisioning');
    }

    // ── TP-005: Group mapping by account type ────────────────────────────────

    public function testGroupMappingPersitsToClientRecord(): void
    {
        addClientAccount($this->clientId, 200003, 'USD_VIP', 'VIP Account', true);

        $clientGroup = $this->dbVal(
            "SELECT mt5_group FROM crm_clients WHERE id=?",
            [$this->clientId]
        );

        $this->assertEqual('USD_VIP', $clientGroup,
            'Primary account group must be synced to crm_clients.mt5_group');
    }

    // ── TP-006: Primary login propagated to crm_clients ─────────────────────

    public function testPrimaryLoginSyncedToClient(): void
    {
        addClientAccount($this->clientId, 200004, 'USD_Pro', 'Pro', true);

        $mt5Login = (int)$this->dbVal(
            "SELECT mt5_login FROM crm_clients WHERE id=?",
            [$this->clientId]
        );

        $this->assertEqual(200004, $mt5Login,
            'crm_clients.mt5_login must match the newly designated primary account');
    }

    // ── TP-009 / TP-AUTO-007: Group matrix — multiple accounts, distinct groups ─

    public function testMultipleAccountsWithDifferentGroups(): void
    {
        $groups = ['USD_Retail', 'USD_Pro', 'USD_VIP'];
        $logins = [300001, 300002, 300003];

        foreach ($groups as $i => $group) {
            addClientAccount($this->clientId, $logins[$i], $group, $group, $i === 0);
        }

        $accounts = getClientAccounts($this->clientId);

        $this->assertCount(3, $accounts, 'Three accounts must be retrievable');

        $storedGroups = array_map(fn($a) => $a->mt5_group, $accounts);
        foreach ($groups as $g) {
            $this->assertContains($g, $storedGroups, "Group $g must be present");
        }
    }

    // ── getClientAccounts: only returns non-closed accounts ──────────────────

    public function testClosedAccountsExcludedFromGetClientAccounts(): void
    {
        addClientAccount($this->clientId, 400001, 'USD_Retail', 'Active', true);
        addClientAccount($this->clientId, 400002, 'USD_Pro',    'Closed', false);

        // Manually close one account
        $this->dbAffect(
            "UPDATE crm_client_accounts SET status='closed' WHERE client_id=? AND mt5_login=?",
            [$this->clientId, 400002]
        );

        $accounts = getClientAccounts($this->clientId);

        $logins = array_map(fn($a) => (int)$a->mt5_login, $accounts);
        $this->assertContains(400001, $logins, 'Active account must appear');
        $this->assertNotContains(400002, $logins, 'Closed account must NOT appear');
    }

    // ── removeClientAccount: primary promotion when primary removed ───────────

    public function testRemovePrimaryAccountPromotesNext(): void
    {
        addClientAccount($this->clientId, 500001, 'USD_Retail', 'Primary', true);
        addClientAccount($this->clientId, 500002, 'USD_Pro',    'Secondary', false);

        removeClientAccount($this->clientId, 500001); // remove primary

        $accounts = getClientAccounts($this->clientId);

        $this->assertCount(1, $accounts, 'Only one account should remain');
        $this->assertEqual(500002, (int)$accounts[0]->mt5_login, 'Remaining account is correct');
        $this->assertEqual(1, (int)$accounts[0]->is_primary, 'Remaining account promoted to primary');

        $clientLogin = (int)$this->dbVal(
            "SELECT mt5_login FROM crm_clients WHERE id=?", [$this->clientId]
        );
        $this->assertEqual(500002, $clientLogin,
            'crm_clients.mt5_login updated to new primary');
    }

    // ── removeClientAccount: removing last account clears crm_clients.mt5_login ─

    public function testRemoveLastAccountClearsMt5Login(): void
    {
        addClientAccount($this->clientId, 600001, 'USD_Retail', 'Solo', true);
        removeClientAccount($this->clientId, 600001);

        $login = (int)$this->dbVal(
            "SELECT mt5_login FROM crm_clients WHERE id=?", [$this->clientId]
        );
        $this->assertEqual(0, $login, 'mt5_login must be 0 after last account removed');

        $accounts = getClientAccounts($this->clientId);
        $this->assertCount(0, $accounts, 'Account list must be empty');
    }

    // ── TP-010: Unicode/special characters in client name ────────────────────

    public function testUnicodeClientNameStoredCorrectly(): void
    {
        $unicodeId = TestDatabase::makeClient([
            'first_name' => 'François',
            'last_name'  => 'Müller',
            'email'      => 'unicode_' . uniqid() . '@test.com',
        ]);

        $client = $this->dbRow("SELECT first_name, last_name FROM crm_clients WHERE id=?", [$unicodeId]);

        $this->assertEqual('François', $client->first_name, 'Unicode first name stored correctly');
        $this->assertEqual('Müller',   $client->last_name,  'Unicode last name stored correctly');
    }

    // ── TP-AUTO-005: Idempotency of addClientAccount ────────────────────────

    public function testAddClientAccountIsIdempotent(): void
    {
        // Call three times with the same login — only 1 row should exist
        for ($i = 0; $i < 3; $i++) {
            addClientAccount($this->clientId, 700001, 'USD_Retail', 'Idempotent', true);
        }

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_client_accounts WHERE client_id=? AND mt5_login=?",
            [$this->clientId, 700001]
        );
        $this->assertEqual(1, $count, 'Repeated addClientAccount calls must not duplicate rows');
    }

    // ── Fallback: getClientAccounts reads from crm_clients when table empty ──

    public function testGetClientAccountsFallsBackToClientRecord(): void
    {
        // Client has mt5_login but no rows in crm_client_accounts yet
        $freshId = TestDatabase::makeClient([
            'mt5_login' => 800001,
            'mt5_group' => 'USD_Retail',
        ]);

        // Ensure no account rows exist for this client
        $this->dbAffect(
            "DELETE FROM crm_client_accounts WHERE client_id=?",
            [$freshId]
        );

        $accounts = getClientAccounts($freshId);

        $this->assertGreaterThan(0, count($accounts), 'Must return at least one account via fallback');
        $this->assertEqual(800001, (int)$accounts[0]->mt5_login, 'Fallback login matches crm_clients.mt5_login');
    }
}
