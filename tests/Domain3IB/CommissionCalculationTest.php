<?php
/**
 * Domain 3 — IB Commission Calculation Accuracy
 * Tests the core calcIbTradeCommission() function exhaustively.
 *
 * Coverage: IB-008 through IB-016, IB-AUTO-002, IB-AUTO-003, NM-IB-002
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class CommissionCalculationTest extends TestCase
{
    private string $group = 'USD_Retail';

    public function setUp(): void
    {
        TestDatabase::truncate(
            'crm_ib_commissions',
            'crm_ibs',
            'crm_clients',
            'crm_client_accounts',
            'crm_ib_group_rates',
            'crm_notifications'
        );
        // Re-seed global rates for USD_Retail: L1=$5, L2=$2, L3=$1
        TestDatabase::setLotRate('USD_Retail', 1, 5.00);
        TestDatabase::setLotRate('USD_Retail', 2, 2.00);
        TestDatabase::setLotRate('USD_Retail', 3, 1.00);
    }

    // ── IB-008: Standard lot-based commission ────────────────────────────────

    public function testStandardLotCommissionOneFullLot(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 10001, 'EURUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 10001]
        );

        $this->assertFloatEqual(5.00, $comm, 0.001,
            '1.0 lot × $5/lot must equal $5.00 commission');
    }

    // ── IB-009: Fractional lot commission ───────────────────────────────────

    public function testFractionalLotCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 0.01, 10002, 'EURUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 10002]
        );

        $this->assertFloatEqual(0.05, $comm, 0.001,
            '0.01 lot × $5/lot must equal $0.05 (not rounded to $0.00)');
    }

    // ── IB-009: Micro lot commission — must not be zero ──────────────────────

    public function testMicroLotCommissionNonZero(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        // 0.001 lots × $5/lot = $0.005 → round(0.005, 2) = $0.01 or $0.00 depending on PHP rounding
        // This documents the boundary behavior
        calcIbTradeCommission($clientId, 0.001, 10003, 'EURUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 10003]
        );

        // round(0.001 × 5, 2) = round(0.005, 2) = 0.01 in PHP (rounds half up)
        $expected = round(0.001 * 5.00, 2);
        $this->assertFloatEqual($expected, $comm, 0.001,
            "0.001 lot × $5/lot = $expected");
    }

    // ── IB-008: Large lot commission ────────────────────────────────────────

    public function testLargeLotCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 100.0, 10004, 'XAUUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 10004]
        );

        $this->assertFloatEqual(500.00, $comm, 0.01,
            '100 lots × $5/lot must equal $500.00');
    }

    // ── Zero lots — no commission created ────────────────────────────────────

    public function testZeroLotsProducesNoCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 0.0, 10005, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [10005]
        );

        $this->assertEqual(0, $count, 'Zero lots must produce no commission record');
    }

    // ── Negative lots — no commission created ────────────────────────────────

    public function testNegativeLotsProducesNoCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, -1.0, 10006, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [10006]
        );

        $this->assertEqual(0, $count, 'Negative lots must produce no commission record');
    }

    // ── No IB assigned — no commission ──────────────────────────────────────

    public function testClientWithNoIBProducesNoCommission(): void
    {
        $clientId = TestDatabase::makeClient(['ib_id' => null, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 10007, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [10007]
        );

        $this->assertEqual(0, $count, 'Client without IB must produce no commission');
    }

    // ── Inactive IB — no commission ──────────────────────────────────────────

    public function testInactiveIBProducesNoCommission(): void
    {
        $ibId     = TestDatabase::makeIB(['status' => 'suspended']);
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 10008, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [10008]
        );

        $this->assertEqual(0, $count, 'Suspended/inactive IB must produce no commission');
    }

    // ── IB-AUTO-003: Deduplication — same deal_id + ib_id + level ────────────

    public function testDeduplicationPreventsDoubleCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        $dealId = 20001;

        // Fire commission twice for same deal
        calcIbTradeCommission($clientId, 1.0, $dealId, 'EURUSD');
        calcIbTradeCommission($clientId, 1.0, $dealId, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=1",
            [$ibId, $dealId]
        );

        $this->assertEqual(1, $count, 'Deduplication must prevent double commission for same deal_id + ib_id + level');

        $totalComm = (float)$this->dbVal(
            "SELECT total_commission FROM crm_ibs WHERE id=?",
            [$ibId]
        );
        $this->assertFloatEqual(5.00, $totalComm, 0.01,
            'IB total_commission must be $5.00 (not $10.00 from double-credit)');
    }

    // ── Per-IB group rate override — higher priority than global rate ─────────

    public function testPerIBGroupRateOverridesGlobalRate(): void
    {
        $ibId = TestDatabase::makeIB();

        // Global rate for USD_Retail level 1 = $5/lot (seeded in setUp)
        // Set a per-IB override of $10/lot for this specific IB
        TestDatabase::setIBGroupRate($ibId, 'USD_Retail', 1, 10.00);

        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => 'USD_Retail']);

        calcIbTradeCommission($clientId, 1.0, 30001, 'EURUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 30001]
        );

        $this->assertFloatEqual(10.00, $comm, 0.01,
            'Per-IB override rate ($10) must take priority over global rate ($5)');
    }

    // ── IB total_commission counter updated atomically ───────────────────────

    public function testIBTotalCommissionUpdatedOnTrade(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        $initialTotal = (float)$this->dbVal("SELECT total_commission FROM crm_ibs WHERE id=?", [$ibId]);
        $this->assertFloatEqual(0.00, $initialTotal, 0.001, 'Initial total_commission must be 0');

        calcIbTradeCommission($clientId, 2.0, 40001, 'GBPUSD');

        $newTotal = (float)$this->dbVal("SELECT total_commission FROM crm_ibs WHERE id=?", [$ibId]);
        $this->assertFloatEqual(10.00, $newTotal, 0.01,
            '2 lots × $5/lot = $10.00 added to total_commission');
    }

    // ── NM-IB-002: Rate snapshot — commission uses rate at trade time ────────

    public function testCommissionRateSnapshotAtTradeTime(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        // Rate is $5/lot at trade time
        calcIbTradeCommission($clientId, 1.0, 50001, 'EURUSD');

        $commAtTradeTime = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 50001]
        );

        // Now admin changes the rate to $10/lot
        TestDatabase::setLotRate('USD_Retail', 1, 10.00);

        // The already-calculated commission must NOT change
        $commAfterRateChange = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 50001]
        );

        $this->assertFloatEqual(5.00, $commAtTradeTime,   0.01, 'Commission at trade time must be $5.00');
        $this->assertFloatEqual(5.00, $commAfterRateChange, 0.01,
            'Existing commission record must NOT change when rate is updated (rate snapshot)');

        // Restore rate
        TestDatabase::setLotRate('USD_Retail', 1, 5.00);
    }

    // ── Commission notification created for IB ────────────────────────────────

    public function testCommissionNotificationCreatedForIB(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 60001, 'EURUSD');

        $notif = $this->dbRow(
            "SELECT * FROM crm_notifications WHERE user_id=? AND user_type='ib' ORDER BY id DESC LIMIT 1",
            [$ibId]
        );

        $this->assertNotNull($notif, 'Commission notification must be created for IB');
        $this->assertContains('Commission', $notif->title, 'Notification title must mention Commission');
    }

    // ── Unknown group — no commission (no rate configured) ───────────────────

    public function testUnknownGroupProducesNoCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => 'UNKNOWN_GROUP_XYZ']);

        calcIbTradeCommission($clientId, 1.0, 70001, 'EURUSD');

        $count = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [70001]
        );

        $this->assertEqual(0, $count,
            'Client in an unconfigured MT5 group must produce no commission (no rate defined)');
    }
}
