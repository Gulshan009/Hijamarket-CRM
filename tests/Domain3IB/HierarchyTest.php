<?php
/**
 * Domain 3 — Multi-Tier IB Hierarchy
 * Tests commission flow through parent-child IB chains.
 *
 * Coverage: IB-001 through IB-007, IB-AUTO-001, IB-AUTO-006, NM-IB-001
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class HierarchyTest extends TestCase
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
            'crm_lot_commission_rates',
            'crm_notifications'
        );

        // Re-seed commission rates: L1=$5, L2=$2, L3=$1
        TestDatabase::setLotRate('USD_Retail', 1, 5.00);
        TestDatabase::setLotRate('USD_Retail', 2, 2.00);
        TestDatabase::setLotRate('USD_Retail', 3, 1.00);
    }

    // ── IB-001 / IB-AUTO-001: 2-tier hierarchy commission flow ──────────────

    public function testTwoTierHierarchyCommissionFlow(): void
    {
        // IB_A (Tier 1) ← IB_B (Tier 2) ← Client
        $ibA      = TestDatabase::makeIB(['name' => 'IB_A_Parent']);
        $ibB      = TestDatabase::makeIB(['name' => 'IB_B_Child', 'parent_ib_id' => $ibA]);
        $clientId = TestDatabase::makeClient([
            'ib_id'    => $ibB,
            'mt5_group'=> $this->group,
        ]);

        calcIbTradeCommission($clientId, 1.0, 80001, 'EURUSD');

        // IB_B (Level 1) gets $5/lot
        $commB = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=1",
            [$ibB, 80001]
        );
        // IB_A (Level 2) gets $2/lot
        $commA = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=2",
            [$ibA, 80001]
        );

        $this->assertFloatEqual(5.00, $commB, 0.01, 'Tier-1 IB (B) must receive $5.00 (L1 rate)');
        $this->assertFloatEqual(2.00, $commA, 0.01, 'Tier-2 IB (A) must receive $2.00 (L2 rate)');
    }

    // ── IB-001: 3-tier hierarchy — all tiers receive correct amounts ──────────

    public function testThreeTierHierarchyAllTiersReceiveCommission(): void
    {
        // IB_A ← IB_B ← IB_C ← Client
        $ibA      = TestDatabase::makeIB(['name' => 'Top_A']);
        $ibB      = TestDatabase::makeIB(['name' => 'Mid_B', 'parent_ib_id' => $ibA]);
        $ibC      = TestDatabase::makeIB(['name' => 'Bot_C', 'parent_ib_id' => $ibB]);
        $clientId = TestDatabase::makeClient(['ib_id' => $ibC, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 2.5, 81001, 'GBPUSD');

        // Level 1 (IB_C): 2.5 lots × $5/lot = $12.50
        $commC = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=1",
            [$ibC, 81001]
        );
        // Level 2 (IB_B): 2.5 lots × $2/lot = $5.00
        $commB = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=2",
            [$ibB, 81001]
        );
        // Level 3 (IB_A): 2.5 lots × $1/lot = $2.50
        $commA = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=? AND level=3",
            [$ibA, 81001]
        );

        $this->assertFloatEqual(12.50, $commC, 0.01, 'Tier-1 IB (C) must receive $12.50');
        $this->assertFloatEqual( 5.00, $commB, 0.01, 'Tier-2 IB (B) must receive $5.00');
        $this->assertFloatEqual( 2.50, $commA, 0.01, 'Tier-3 IB (A) must receive $2.50');

        // Total commissions recorded
        $totalRecords = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE deal_id=?",
            [81001]
        );
        $this->assertEqual(3, $totalRecords, 'Must have exactly 3 commission records (one per tier)');
    }

    // ── IB-007: Suspended IB in chain stops upward propagation ───────────────

    public function testSuspendedIBInChainStopsCommissionPropagation(): void
    {
        // IB_A ← IB_B (SUSPENDED) ← IB_C ← Client
        $ibA      = TestDatabase::makeIB(['name' => 'Top_Active']);
        $ibB      = TestDatabase::makeIB(['name' => 'Mid_Suspended', 'parent_ib_id' => $ibA, 'status' => 'suspended']);
        $ibC      = TestDatabase::makeIB(['name' => 'Bot_Active', 'parent_ib_id' => $ibB]);
        $clientId = TestDatabase::makeClient(['ib_id' => $ibC, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 82001, 'EURUSD');

        // IB_C should get commission (it's active, level 1)
        $commC = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibC, 82001]
        );

        // IB_B is suspended — no commission
        $commBCount = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibB, 82001]
        );

        // IB_A should NOT receive commission because chain breaks at IB_B
        $commACount = (int)$this->dbVal(
            "SELECT COUNT(*) FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibA, 82001]
        );

        $this->assertFloatEqual(5.00, $commC, 0.01, 'Active bottom IB (C) must receive commission');
        $this->assertEqual(0, $commBCount, 'Suspended IB (B) must NOT receive commission');
        $this->assertEqual(0, $commACount,
            'Top IB (A) must NOT receive commission — chain broken at suspended IB (B)');
    }

    // ── IB-005: Commission for multiple clients under same IB ────────────────

    public function testMultipleClientsUnderSameIB(): void
    {
        $ibId     = TestDatabase::makeIB();
        $client1  = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);
        $client2  = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($client1, 1.0, 83001, 'EURUSD');
        calcIbTradeCommission($client2, 1.0, 83002, 'EURUSD');

        $totalComm = (float)$this->dbVal(
            "SELECT total_commission FROM crm_ibs WHERE id=?", [$ibId]
        );

        $this->assertFloatEqual(10.00, $totalComm, 0.01,
            'IB with 2 clients (1 lot each) must accumulate $10.00 total commission');
    }

    // ── NM-IB-001: Commission explosion guard — rate must not exceed trade value ─

    public function testCommissionRateSanityCheck(): void
    {
        // Configure wildly excessive rate ($1000/lot)
        TestDatabase::setLotRate('USD_Retail', 1, 1000.00);

        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        // 1 lot trade — typical value might be $10-100 depending on instrument
        // Commission of $1000 on a small trade is a config error
        calcIbTradeCommission($clientId, 1.0, 84001, 'EURUSD');

        $comm = (float)$this->dbVal(
            "SELECT amount FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 84001]
        );

        // Document: current system will create the commission regardless of size
        // This test proves the ABSENCE of a cap — the nightmare scenario is real
        $this->assertGreaterThan(0, $comm, 'Commission is created even with $1000/lot rate');
        $this->assertFloatEqual(1000.00, $comm, 0.01,
            'Current system has NO cap on commission amount — NM-IB-001 risk documented');

        // Restore rate
        TestDatabase::setLotRate('USD_Retail', 1, 5.00);
    }

    // ── IB-003: Circular reference prevention (visited[] guard) ──────────────

    public function testCircularReferenceInIBChainDoesNotInfiniteLoop(): void
    {
        // Create IBs: A ← B ← C, then manually set C's parent to A (creating A ← B ← C ← A)
        $ibA = TestDatabase::makeIB(['name' => 'CircA']);
        $ibB = TestDatabase::makeIB(['name' => 'CircB', 'parent_ib_id' => $ibA]);
        $ibC = TestDatabase::makeIB(['name' => 'CircC', 'parent_ib_id' => $ibB]);

        // Force circular reference: C → A
        $this->dbAffect("UPDATE crm_ibs SET parent_ib_id=? WHERE id=?", [$ibC, $ibA]);

        $clientId = TestDatabase::makeClient(['ib_id' => $ibC, 'mt5_group' => $this->group]);

        $start = microtime(true);

        // This must NOT infinite loop — the $visited[] guard in calcIbTradeCommission prevents it
        $this->assertNoThrow(function () use ($clientId) {
            calcIbTradeCommission($clientId, 1.0, 85001, 'EURUSD');
        }, 'Circular IB chain must not cause infinite loop or exception');

        $elapsed = microtime(true) - $start;
        // 30-second ceiling: the $visited[] guard terminates the loop in ≤3 iterations;
        // the generous limit accounts for slow CI/Windows MySQL connection overhead.
        $this->assertLessThan(30.0, $elapsed,
            'Circular chain traversal must complete within 30 seconds (visited[] guard must prevent infinite loop)');
    }

    // ── IB-AUTO-006: Commission report amounts match ledger ──────────────────

    public function testCommissionRecordsSumMatchesIBTotalCommission(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        // Multiple trades
        calcIbTradeCommission($clientId, 1.0, 86001, 'EURUSD');
        calcIbTradeCommission($clientId, 2.0, 86002, 'GBPUSD');
        calcIbTradeCommission($clientId, 0.5, 86003, 'XAUUSD');

        $sumFromRecords = (float)$this->dbVal(
            "SELECT SUM(amount) FROM crm_ib_commissions WHERE ib_id=?",
            [$ibId]
        );
        $ibTotal = (float)$this->dbVal(
            "SELECT total_commission FROM crm_ibs WHERE id=?",
            [$ibId]
        );

        $this->assertFloatEqual($sumFromRecords, $ibTotal, 0.001,
            'Sum of commission records must exactly match crm_ibs.total_commission');

        // Verify the expected total: (1+2+0.5) × $5 = $17.50
        $expectedTotal = (1.0 + 2.0 + 0.5) * 5.00;
        $this->assertFloatEqual($expectedTotal, $ibTotal, 0.01,
            "IB total commission must be $$expectedTotal (3.5 lots × $5/lot)");
    }

    // ── Level number stored correctly ────────────────────────────────────────

    public function testCommissionLevelNumberStoredCorrectly(): void
    {
        $ibA      = TestDatabase::makeIB(['name' => 'LevelA']);
        $ibB      = TestDatabase::makeIB(['name' => 'LevelB', 'parent_ib_id' => $ibA]);
        $ibC      = TestDatabase::makeIB(['name' => 'LevelC', 'parent_ib_id' => $ibB]);
        $clientId = TestDatabase::makeClient(['ib_id' => $ibC, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 87001, 'EURUSD');

        $levelC = (int)$this->dbVal(
            "SELECT level FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibC, 87001]
        );
        $levelB = (int)$this->dbVal(
            "SELECT level FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibB, 87001]
        );
        $levelA = (int)$this->dbVal(
            "SELECT level FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibA, 87001]
        );

        $this->assertEqual(1, $levelC, 'Direct IB (C) must be at level 1');
        $this->assertEqual(2, $levelB, 'Parent IB (B) must be at level 2');
        $this->assertEqual(3, $levelA, 'Grandparent IB (A) must be at level 3');
    }

    // ── Symbol stored in commission record ────────────────────────────────────

    public function testSymbolStoredInCommissionRecord(): void
    {
        $ibId     = TestDatabase::makeIB();
        $clientId = TestDatabase::makeClient(['ib_id' => $ibId, 'mt5_group' => $this->group]);

        calcIbTradeCommission($clientId, 1.0, 88001, 'XAUUSD');

        $symbol = $this->dbVal(
            "SELECT symbol FROM crm_ib_commissions WHERE ib_id=? AND deal_id=?",
            [$ibId, 88001]
        );

        $this->assertEqual('XAUUSD', $symbol, 'Trade symbol must be stored in commission record');
    }
}
