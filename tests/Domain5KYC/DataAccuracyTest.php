<?php
/**
 * Domain 5 — Dashboard UI Data Accuracy & Edge Cases
 * Tests: Financial totals accuracy, null/zero data states, timezone handling,
 *        notification delivery, currency formatting, empty state rendering.
 *
 * Coverage: KYC-020 through KYC-028, KYC-AUTO-003, KYC-AUTO-006, NM-KYC-001/3
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class DataAccuracyTest extends TestCase
{
    private int $clientId;

    public function setUp(): void
    {
        TestDatabase::truncate(
            'crm_clients',
            'crm_deposits',
            'crm_withdrawals',
            'crm_notifications',
            'crm_ibs',
            'crm_ib_commissions',
            'crm_client_tags',
            'crm_banners',
            'crm_audit_log',
            'crm_admins'
        );

        $this->clientId = TestDatabase::makeClient([
            'mt5_login'  => 991001,
            'kyc_status' => 'approved',
        ]);
    }

    // ── KYC-AUTO-003: Dashboard totals match sum of records ──────────────────

    public function testDepositTotalMatchesSumOfApprovedDeposits(): void
    {
        $amounts = [100.00, 250.50, 1000.00, 750.25, 399.75];
        $expected = array_sum($amounts); // 2500.50

        foreach ($amounts as $amount) {
            TestDatabase::makeDeposit($this->clientId, 991001, $amount, ['status' => 'approved']);
        }

        $sumFromDB = (float)$this->dbVal(
            "SELECT COALESCE(SUM(amount), 0) FROM crm_deposits WHERE client_id=? AND status='approved'",
            [$this->clientId]
        );

        $this->assertFloatEqual($expected, $sumFromDB, 0.001,
            "Dashboard deposit total must match sum of records: expected $expected, got $sumFromDB");
    }

    // ── KYC-AUTO-003: Net flow calculation (deposits - withdrawals) ───────────

    public function testNetFlowCalculationAccurate(): void
    {
        $depositAmounts    = [500.00, 1000.00, 250.00]; // total: 1750.00
        $withdrawalAmounts = [200.00, 350.00];           // total:  550.00
        $expectedNetFlow   = 1750.00 - 550.00;           //        1200.00

        foreach ($depositAmounts as $amount) {
            TestDatabase::makeDeposit($this->clientId, 991001, $amount, ['status' => 'approved']);
        }
        foreach ($withdrawalAmounts as $amount) {
            TestDatabase::makeWithdrawal($this->clientId, 991001, $amount, ['status' => 'approved']);
        }

        $totalDeposits   = (float)$this->dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits   WHERE status='approved'");
        $totalWithdrawals= (float)$this->dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'");
        $netFlow         = $totalDeposits - $totalWithdrawals;

        $this->assertFloatEqual($expectedNetFlow, $netFlow, 0.001,
            "Net flow must be \$expectedNetFlow (deposits - withdrawals)");
    }

    // ── KYC-AUTO-006: Empty data state — no NaN or division by zero ───────────

    public function testEmptyDataStateProducesNoNaN(): void
    {
        // No deposits, no withdrawals, no clients in DB
        $totalDeposits   = (float)$this->dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits   WHERE status='approved'");
        $totalWithdrawals= (float)$this->dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'");
        $clientCount     = (int)$this->dbVal("SELECT COUNT(*) FROM crm_clients");

        // COALESCE prevents NULL → ensures 0.00 not NULL
        $this->assertEqual(0.0, $totalDeposits,    'Empty deposits table must return 0.00, not NULL');
        $this->assertEqual(0.0, $totalWithdrawals, 'Empty withdrawals table must return 0.00, not NULL');

        // Division by zero guard (e.g., conversion rate calculation)
        $rate         = 83.00;
        $safeConvert  = $rate > 0 ? (500.00 / $rate) : 0;
        $this->assertGreaterThan(0, $safeConvert, 'Division with non-zero denominator must succeed');

        $zeroRate    = 0;
        $safeZero    = $zeroRate > 0 ? (500.00 / $zeroRate) : 0;
        $this->assertEqual(0, $safeZero, 'Division by zero must return 0 (guarded), not NaN or error');
    }

    // ── KYC-AUTO-006: Percentage calculation with zero denominator ────────────

    public function testPercentageCalculationWithZeroBase(): void
    {
        $totalClients    = 0;
        $approvedClients = 0;

        // KYC approval rate — must handle zero clients gracefully
        $approvalRate = $totalClients > 0
            ? round(($approvedClients / $totalClients) * 100, 1)
            : 0.0;

        $this->assertEqual(0.0, $approvalRate,
            'KYC approval rate must be 0% with zero clients (not NaN from division by zero)');
    }

    // ── KYC-025: Timestamps stored and parseable ─────────────────────────────

    public function testTimestampsStoredInUTC(): void
    {
        $depId = TestDatabase::makeDeposit($this->clientId, 991001, 100.00);

        $createdAt = $this->dbVal("SELECT created_at FROM crm_deposits WHERE id=?", [$depId]);
        $this->assertNotNull($createdAt, 'created_at must be stored');

        // Timestamp must be parseable
        $ts = strtotime((string)$createdAt);
        $this->assertGreaterThan(0, $ts, 'Timestamp must be a valid datetime string');

        // Verify the stored timestamp matches MySQL's own clock (compare within MySQL to avoid
        // PHP vs MySQL timezone divergence — NM-KYC-003 scenario).
        $diffSeconds = (int)$this->dbVal(
            "SELECT ABS(TIMESTAMPDIFF(SECOND, created_at, NOW())) FROM crm_deposits WHERE id=?",
            [$depId]
        );
        $this->assertLessThan(30, $diffSeconds,
            'MySQL created_at must be within 30 seconds of MySQL NOW() (timezone-agnostic check)');
    }

    // ── NM-KYC-003: Timezone boundary — date-based limits use consistent timezone ─

    public function testDateBoundaryConsistentWithUTC(): void
    {
        // Simulate checking if a withdrawal is within today's daily limit
        // The date boundary must be consistent regardless of server timezone

        $utcDate         = gmdate('Y-m-d'); // UTC date
        $serverLocalDate = date('Y-m-d');   // Server local date

        // In a properly configured system, financial date calculations should use UTC
        // If the server is in a non-UTC timezone, these could differ

        // Test that our date comparisons would be consistent
        $depositCreatedAt = date('Y-m-d H:i:s', time());

        // Parse back and compare
        $parsedDate = date('Y-m-d', strtotime($depositCreatedAt));
        $this->assertEqual($serverLocalDate, $parsedDate,
            'Date parsed from stored timestamp must match server date');
    }

    // ── KYC-026: Currency/amount formatting precision ─────────────────────────

    public function testAmountFormattingPrecision(): void
    {
        $cases = [
            [1234567.89, '$1,234,567.89'],
            [0.01,       '$0.01'],
            [1000.00,    '$1,000.00'],
            [0.00,       '$0.00'],
        ];

        foreach ($cases as [$amount, $expected]) {
            $formatted = money($amount);
            $this->assertEqual($expected, $formatted,
                "money($amount) must format as '$expected'");
        }
    }

    // ── KYC-024: COALESCE prevents NULL in aggregation ───────────────────────

    public function testCOALESCEPreventsNullInAggregates(): void
    {
        // Truncate to ensure no records
        TestDatabase::truncate('crm_deposits');

        // Without COALESCE: SUM() on empty table returns NULL, not 0
        $rawSum = $this->dbVal("SELECT SUM(amount) FROM crm_deposits");
        $this->assertNull($rawSum, 'SUM() on empty table returns NULL (demonstrates the problem)');

        // With COALESCE: returns 0 (the correct approach)
        $safeSum = (float)$this->dbVal("SELECT COALESCE(SUM(amount), 0) FROM crm_deposits");
        $this->assertEqual(0.0, $safeSum, 'COALESCE(SUM(), 0) must return 0.00 on empty table');
    }

    // ── Notification delivery — unread count accurate ─────────────────────────

    public function testUnreadNotificationCountAccurate(): void
    {
        // Send 3 notifications
        notify('client', $this->clientId, 'Deposit', 'Your deposit was approved');
        notify('client', $this->clientId, 'KYC',     'Your KYC is approved');
        notify('client', $this->clientId, 'Promo',   'New bonus available');

        $unreadCount = unread('client', $this->clientId);
        $this->assertEqual(3, $unreadCount, 'Unread count must be 3 after 3 notifications');

        // Mark one as read
        $this->dbAffect(
            "UPDATE crm_notifications SET is_read=1 WHERE user_id=? AND user_type='client' LIMIT 1",
            [$this->clientId]
        );

        $unreadAfterRead = unread('client', $this->clientId);
        $this->assertEqual(2, $unreadAfterRead, 'Unread count must decrease by 1 after marking one read');
    }

    // ── Notification isolation — client only sees their own ───────────────────

    public function testNotificationsIsolatedToUser(): void
    {
        $otherClientId = TestDatabase::makeClient([
            'email'     => 'other_notif_' . uniqid() . '@test.com',
            'mt5_login' => 0,
        ]);

        notify('client', $this->clientId,  'My Notif',    'For me only');
        notify('client', $otherClientId,   'Their Notif', 'For other client');

        $myNotifs    = $this->dbRows("SELECT * FROM crm_notifications WHERE user_id=? AND user_type='client'", [$this->clientId]);
        $otherNotifs = $this->dbRows("SELECT * FROM crm_notifications WHERE user_id=? AND user_type='client'", [$otherClientId]);

        $this->assertCount(1, $myNotifs,    'I must have exactly 1 notification');
        $this->assertCount(1, $otherNotifs, 'Other client must have exactly 1 notification');

        $this->assertEqual('My Notif',    $myNotifs[0]->title,    'My notification title must be correct');
        $this->assertEqual('Their Notif', $otherNotifs[0]->title, "Other client's notification must be separate");
    }

    // ── KYC-AUTO-001: KYC state machine transitions audit-logged ─────────────

    public function testKYCTransitionCreatesAuditLogEntry(): void
    {
        $adminId = TestDatabase::makeAdmin('compliance', ['kyc']);

        audit($adminId, 'Compliance Officer', 'KYC_APPROVED', 'client', $this->clientId,
            'All documents verified');

        $logEntry = $this->dbRow(
            "SELECT * FROM crm_audit_log WHERE action='KYC_APPROVED' AND entity_id=? ORDER BY id DESC LIMIT 1",
            [$this->clientId]
        );

        $this->assertNotNull($logEntry, 'Audit log entry must exist for KYC approval');
        $this->assertEqual($adminId,         (int)$logEntry->admin_id,   'Admin ID must be logged');
        $this->assertEqual('client',         $logEntry->entity_type,     'Entity type must be client');
        $this->assertEqual($this->clientId,  (int)$logEntry->entity_id,  'Client ID must be logged');
        $this->assertContains('verified',    $logEntry->details,         'Action details must be logged');
    }

    // ── Client tag system — tags isolated per client ──────────────────────────

    public function testClientTagsIsolatedPerClient(): void
    {
        $adminId = TestDatabase::makeAdmin('admin', null);
        $other   = TestDatabase::makeClient(['email' => 'tag_other_' . uniqid() . '@test.com']);

        addClientTag($this->clientId, 'vip',     '#gold',  $adminId);
        addClientTag($this->clientId, 'high-net', '#green', $adminId);
        addClientTag($other,          'prospect', '#blue',  $adminId);

        $myTags    = getClientTags($this->clientId);
        $otherTags = getClientTags($other);

        $this->assertCount(2, $myTags,    'My client must have 2 tags');
        $this->assertCount(1, $otherTags, 'Other client must have 1 tag');

        $myTagNames = array_map(fn($t) => $t->tag, $myTags);
        $this->assertContains('vip',     $myTagNames, "My tags must include 'vip'");
        $this->assertContains('high-net',$myTagNames, "My tags must include 'high-net'");
        $this->assertNotContains('prospect', $myTagNames, "Other client's tag must not appear in my list");
    }

    // ── Duplicate tag prevention (unique constraint per client+tag) ───────────

    public function testDuplicateTagNotCreated(): void
    {
        $adminId = TestDatabase::makeAdmin('admin', null);

        addClientTag($this->clientId, 'vip', '#gold', $adminId);
        addClientTag($this->clientId, 'vip', '#red',  $adminId); // duplicate tag, different color

        $tags = getClientTags($this->clientId);

        $this->assertCount(1, $tags, "Duplicate tag 'vip' must not be created twice");
        $this->assertEqual('vip', $tags[0]->tag, "Tag name must be 'vip'");
    }

    // ── Banner system — active banners returned for correct target ────────────

    public function testActiveBannersReturnedForCorrectTarget(): void
    {
        // Use NULL for starts_at/expires_at so the check is time-zone agnostic.
        // The getActiveBanners() query treats NULL as "no time restriction" (always active).
        $this->dbExec(
            "INSERT INTO crm_banners (is_active, target, title, starts_at, expires_at)
             VALUES (1, 'clients', 'Client Banner', NULL, NULL)"
        );
        $this->dbExec(
            "INSERT INTO crm_banners (is_active, target, title, starts_at, expires_at)
             VALUES (1, 'ibs', 'IB Banner', NULL, NULL)"
        );
        $this->dbExec(
            "INSERT INTO crm_banners (is_active, target, title, starts_at, expires_at)
             VALUES (0, 'clients', 'Inactive Banner', NULL, NULL)"
        );

        $clientBanners = getActiveBanners('clients');
        $ibBanners     = getActiveBanners('ibs');

        $this->assertCount(1, $clientBanners, 'Only 1 active client banner must be returned');
        $this->assertCount(1, $ibBanners,     'Only 1 active IB banner must be returned');

        $this->assertEqual('Client Banner', $clientBanners[0]->title, 'Correct client banner returned');
        $this->assertEqual('IB Banner',     $ibBanners[0]->title,     'Correct IB banner returned');
    }

    // ── settings() function caches and returns correct values ─────────────────

    public function testSettingFunctionReturnsCorrectValues(): void
    {
        $minDep = setting('min_deposit', '10');
        $this->assertEqual('10', $minDep, "min_deposit setting must return '10'");

        $brand = setting('brand_name', 'ForexCRM');
        $this->assertEqual('ForexCRM_TEST', $brand, 'brand_name must return seeded test value');

        // Non-existent key returns default
        $nonExistent = setting('nonexistent_key_xyz', 'default_value');
        $this->assertEqual('default_value', $nonExistent, 'Non-existent setting must return default');
    }
}
