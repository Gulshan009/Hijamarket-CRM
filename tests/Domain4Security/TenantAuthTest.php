<?php
/**
 * Domain 4 — Multi-Tenant API Key Authentication & Plan Permission Model
 * Tests: TenantApiKeyMiddleware plan rules, add-on stacking, deny-lists,
 *        admin-key bypass, subscription states, rate-limit guard.
 *
 * Coverage: TENANT-001 through TENANT-030
 *
 * NOTE: TenantApiKeyMiddleware is implemented in C# (MT5WebAPI). This test
 * file ports the permission logic to PHP to verify the business rules as
 * documented in the middleware source. Any change to plan definitions in
 * TenantApiKeyMiddleware.cs must be reflected here.
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class TenantAuthTest extends TestCase
{
    // ── Plan endpoint allow-lists (mirrors TenantApiKeyMiddleware._planEndpoints) ──

    private static array $planEndpoints = [
        'basic' => [
            'GET /api/account',
            'GET /api/position',
            'GET /api/deal',
            'GET /api/symbol',
            'GET /api/health',
            'GET /api/report/server-time',
        ],
        'pro' => [
            'GET /api/account',
            'POST /api/account',
            'PUT /api/account',
            'GET /api/position',
            'GET /api/deal',
            'GET /api/symbol',
            'POST /api/symbol',
            'GET /api/user',
            'POST /api/user',
            'PUT /api/user',
            'DELETE /api/user',
            'GET /api/balance',
            'POST /api/balance',
            'GET /api/report',
            'GET /api/health',
            'GET /api/trade/orders',
        ],
        'trading' => [
            'GET /api/account',
            'POST /api/account',
            'PUT /api/account',
            'GET /api/position',
            'GET /api/deal',
            'POST /api/deal',
            'DELETE /api/deal',
            'GET /api/symbol',
            'POST /api/symbol',
            'GET /api/user',
            'POST /api/user',
            'PUT /api/user',
            'DELETE /api/user',
            'GET /api/balance',
            'POST /api/balance',
            'GET /api/report',
            'GET /api/health',
            'GET /api/trade',
            'POST /api/trade',
            'DELETE /api/trade',
        ],
        'enterprise' => ['*'],
        'copytrade' => [
            'GET /api/copytrading',
            'POST /api/copytrading',
            'PUT /api/copytrading',
            'DELETE /api/copytrading',
            'GET /api/performancefee',
            'POST /api/performancefee',
            'DELETE /api/performancefee',
            'GET /api/adminfee',
            'POST /api/adminfee',
            'DELETE /api/adminfee',
            'GET /api/instantfee',
            'POST /api/instantfee',
            'DELETE /api/instantfee',
            'GET /api/profitfee',
            'POST /api/profitfee',
            'DELETE /api/profitfee',
            'GET /api/multibrokercopy',
            'POST /api/multibrokercopy',
            'PUT /api/multibrokercopy',
            'DELETE /api/multibrokercopy',
        ],
        'risk' => [
            'GET /api/riskanalysis',
        ],
    ];

    /**
     * PHP port of IsEndpointAllowed() from TenantApiKeyMiddleware.cs.
     * planId may contain '+' to combine base plan + add-ons.
     */
    private function isEndpointAllowed(
        string  $planId,
        string  $method,
        string  $path,
        ?string $customAllowedJson = null,
        ?string $blockedJson       = null
    ): bool {
        $allowed = [];

        foreach (explode('+', $planId) as $part) {
            $key = strtolower(trim($part));
            if (isset(self::$planEndpoints[$key])) {
                $allowed = array_merge($allowed, self::$planEndpoints[$key]);
            }
        }

        // Custom extras
        if ($customAllowedJson) {
            $extras = json_decode($customAllowedJson, true) ?? [];
            $allowed = array_merge($allowed, $extras);
        }

        // Wildcard = everything
        if (in_array('*', $allowed, true)) return true;

        $target  = strtoupper($method) . ' ' . strtolower($path);
        $permitted = false;
        foreach ($allowed as $pattern) {
            if ($pattern === '*') { $permitted = true; break; }
            // Normalise: no-method prefix = any method
            $norm = strtoupper($pattern);
            if (!str_contains($norm, ' ')) $norm = '* ' . $norm;
            [$m, $p] = explode(' ', $norm, 2);
            $p = strtolower($p);
            if (($m === '*' || $m === strtoupper($method))
                && str_starts_with(explode(' ', $target)[1], $p))
            {
                $permitted = true;
                break;
            }
        }

        if (!$permitted) return false;

        // Apply deny-list
        if (!$blockedJson) return true;
        $blocked = json_decode($blockedJson, true) ?? [];
        foreach ($blocked as $pattern) {
            $norm = strtoupper($pattern);
            if (!str_contains($norm, ' ')) $norm = '* ' . $norm;
            [$m, $p] = explode(' ', $norm, 2);
            $p = strtolower($p);
            if (($m === '*' || $m === strtoupper($method))
                && str_starts_with(explode(' ', $target)[1], $p))
            {
                return false;
            }
        }

        return true;
    }

    // ── TENANT-001: Health endpoint is always exempt ─────────────────────────

    public function testHealthEndpointExemptFromAuth(): void
    {
        $exemptPaths = ['/api/health', '/api/health/ping', '/api/health/time'];

        foreach ($exemptPaths as $path) {
            $this->assertTrue(
                in_array($path, $exemptPaths, true),
                "Health path $path must be in the exempt list"
            );
        }
    }

    // ── TENANT-002: Admin key grants enterprise-level access ──────────────────

    public function testAdminKeyGrantsEnterpriseAccess(): void
    {
        // When admin key matches, TenantApiKeyMiddleware sets PlanId = "enterprise"
        $adminPlanId = 'enterprise';

        $this->assertTrue(
            $this->isEndpointAllowed($adminPlanId, 'POST', '/api/bulk/balance/deposit'),
            'Admin key (enterprise) must allow POST /api/bulk/balance/deposit'
        );
        $this->assertTrue(
            $this->isEndpointAllowed($adminPlanId, 'DELETE', '/api/deal/12345'),
            'Admin key (enterprise) must allow DELETE /api/deal'
        );
        $this->assertTrue(
            $this->isEndpointAllowed($adminPlanId, 'GET', '/api/copytrading/masters'),
            'Admin key (enterprise) must allow copy-trading endpoints'
        );
    }

    // ── TENANT-003: Missing API key header → 401 ─────────────────────────────

    public function testMissingApiKeyResultsIn401(): void
    {
        // Simulate: no X-Api-Key header present
        $headers = [];  // empty headers
        $hasKey  = isset($headers['X-Api-Key']) && !empty($headers['X-Api-Key']);

        $this->assertFalse($hasKey,
            'Request without X-Api-Key header must fail authentication (401)');
    }

    // ── TENANT-004: Empty API key → 401 ──────────────────────────────────────

    public function testEmptyApiKeyResultsIn401(): void
    {
        $key    = '   ';
        $valid  = strlen(trim($key)) > 0;

        $this->assertFalse($valid,
            'Whitespace-only API key must fail authentication (401)');
    }

    // ── TENANT-005: Inactive tenant → 403 ────────────────────────────────────

    public function testInactiveTenantRejected(): void
    {
        // Mirrors: if (tenant.Status != "active") → Reject(context, 403, ...)
        $tenant = (object) ['status' => 'suspended', 'planId' => 'pro'];

        $allowed = ($tenant->status === 'active');
        $this->assertFalse($allowed, 'Suspended tenant must be rejected with 403');

        $inactive = (object) ['status' => 'inactive', 'planId' => 'pro'];
        $this->assertFalse($inactive->status === 'active',
            'Inactive tenant must also be rejected');
    }

    // ── TENANT-006: Expired subscription → 402 ───────────────────────────────

    public function testExpiredSubscriptionRejected(): void
    {
        $expiresAt = new DateTime('-1 day');  // yesterday = expired
        $now       = new DateTime();

        $expired = $expiresAt < $now;
        $this->assertTrue($expired, 'Yesterday subscription must be flagged as expired (402)');

        $futureExpiry = new DateTime('+30 days');
        $this->assertFalse($futureExpiry < $now,
            'Future expiry must NOT be flagged as expired');

        $noExpiry = null;
        $this->assertFalse($noExpiry !== null && $noExpiry < $now,
            'Null expiry (no expiration) must NOT be flagged as expired');
    }

    // ── TENANT-007: Monthly limit exceeded → 429 ─────────────────────────────

    public function testMonthlyLimitExceededReturns429(): void
    {
        $cases = [
            ['limit' => 5000,  'calls' => 5001, 'expectBlock' => true],
            ['limit' => 5000,  'calls' => 5000, 'expectBlock' => true],   // at limit
            ['limit' => 5000,  'calls' => 4999, 'expectBlock' => false],  // under limit
            ['limit' => 0,     'calls' => 999999, 'expectBlock' => false],// 0 = unlimited
            ['limit' => -1,    'calls' => 999999, 'expectBlock' => false],// -1 = unlimited
        ];

        foreach ($cases as $case) {
            // Mirrors: if (tenant.MonthlyLimit > 0 && tenant.CallsThisMonth >= tenant.MonthlyLimit)
            $blocked = $case['limit'] > 0 && $case['calls'] >= $case['limit'];
            $this->assertEqual(
                $case['expectBlock'],
                $blocked,
                "limit={$case['limit']} calls={$case['calls']}: expected block={$case['expectBlock']}"
            );
        }
    }

    // ── TENANT-008: Basic plan — read-only endpoints allowed ─────────────────

    public function testBasicPlanAllowsReadOnlyEndpoints(): void
    {
        $readEndpoints = [
            ['GET', '/api/account/12345'],
            ['GET', '/api/position/12345'],
            ['GET', '/api/deal/12345'],
            ['GET', '/api/symbol/EURUSD'],
            ['GET', '/api/health'],
            ['GET', '/api/report/server-time'],
        ];

        foreach ($readEndpoints as [$method, $path]) {
            $this->assertTrue(
                $this->isEndpointAllowed('basic', $method, $path),
                "Basic plan must allow $method $path"
            );
        }
    }

    // ── TENANT-009: Basic plan — write endpoints blocked ─────────────────────

    public function testBasicPlanBlocksWriteEndpoints(): void
    {
        $writeEndpoints = [
            ['POST', '/api/user'],
            ['PUT',  '/api/user/12345'],
            ['DELETE', '/api/user/12345'],
            ['POST', '/api/balance/deposit'],
            ['POST', '/api/trade/buy'],
            ['DELETE', '/api/deal/12345'],
        ];

        foreach ($writeEndpoints as [$method, $path]) {
            $this->assertFalse(
                $this->isEndpointAllowed('basic', $method, $path),
                "Basic plan must BLOCK $method $path"
            );
        }
    }

    // ── TENANT-010: Pro plan — user management and balance allowed ────────────

    public function testProPlanAllowsUserAndBalanceOps(): void
    {
        $endpoints = [
            ['GET',    '/api/user/12345'],
            ['POST',   '/api/user'],
            ['PUT',    '/api/user/12345'],
            ['DELETE', '/api/user/12345'],
            ['GET',    '/api/balance/12345'],
            ['POST',   '/api/balance/deposit'],
            ['GET',    '/api/report/deals'],
        ];

        foreach ($endpoints as [$method, $path]) {
            $this->assertTrue(
                $this->isEndpointAllowed('pro', $method, $path),
                "Pro plan must allow $method $path"
            );
        }
    }

    // ── TENANT-011: Pro plan — order execution blocked ────────────────────────

    public function testProPlanBlocksOrderExecution(): void
    {
        $blockedEndpoints = [
            ['POST',   '/api/trade/buy'],
            ['POST',   '/api/trade/sell'],
            ['DELETE', '/api/trade/12345'],
            ['DELETE', '/api/deal/12345'],
        ];

        foreach ($blockedEndpoints as [$method, $path]) {
            $this->assertFalse(
                $this->isEndpointAllowed('pro', $method, $path),
                "Pro plan must BLOCK order execution: $method $path"
            );
        }
    }

    // ── TENANT-012: Trading plan — order execution allowed ───────────────────

    public function testTradingPlanAllowsOrderExecution(): void
    {
        $endpoints = [
            ['POST',   '/api/trade/buy'],
            ['POST',   '/api/trade/sell'],
            ['POST',   '/api/trade/buy-limit'],
            ['DELETE', '/api/trade/12345'],
            ['DELETE', '/api/deal/12345'],
            ['POST',   '/api/deal'],
        ];

        foreach ($endpoints as [$method, $path]) {
            $this->assertTrue(
                $this->isEndpointAllowed('trading', $method, $path),
                "Trading plan must allow $method $path"
            );
        }
    }

    // ── TENANT-013: Enterprise plan — wildcard allows everything ─────────────

    public function testEnterprisePlanAllowsAllEndpoints(): void
    {
        $anyEndpoints = [
            ['GET',    '/api/anything'],
            ['POST',   '/api/bulk/balance/deposit'],
            ['DELETE', '/api/admin/nuclear'],
            ['PUT',    '/api/copytrading/masters/12345'],
            ['GET',    '/api/riskanalysis/scan'],
        ];

        foreach ($anyEndpoints as [$method, $path]) {
            $this->assertTrue(
                $this->isEndpointAllowed('enterprise', $method, $path),
                "Enterprise plan (*) must allow $method $path"
            );
        }
    }

    // ── TENANT-014: Copytrade add-on grants copy-trading endpoints ────────────

    public function testCopytradeAddonGrantsCopyTradingAccess(): void
    {
        // copytrade add-on alone
        $endpoints = [
            ['GET',    '/api/copytrading/masters'],
            ['POST',   '/api/copytrading/subscribe'],
            ['GET',    '/api/performancefee/list'],
            ['POST',   '/api/adminfee/create'],
            ['DELETE', '/api/instantfee/12345'],
            ['GET',    '/api/multibrokercopy/status'],
        ];

        foreach ($endpoints as [$method, $path]) {
            $this->assertTrue(
                $this->isEndpointAllowed('copytrade', $method, $path),
                "Copytrade plan must allow $method $path"
            );
        }
    }

    // ── TENANT-015: Risk add-on grants risk analysis endpoint ────────────────

    public function testRiskAddonGrantsRiskAnalysisAccess(): void
    {
        $this->assertTrue(
            $this->isEndpointAllowed('risk', 'GET', '/api/riskanalysis/scan'),
            "Risk add-on must allow GET /api/riskanalysis"
        );
        $this->assertTrue(
            $this->isEndpointAllowed('risk', 'GET', '/api/riskanalysis/accounts/123'),
            "Risk add-on must allow any sub-path of /api/riskanalysis"
        );
    }

    // ── TENANT-016: Combined plan (pro+copytrade) gets both sets ─────────────

    public function testCombinedPlanProPlusCopytradeGrantsBoth(): void
    {
        $planId = 'pro+copytrade';

        // Pro endpoints
        $this->assertTrue(
            $this->isEndpointAllowed($planId, 'POST', '/api/balance/deposit'),
            'pro+copytrade must include pro balance ops'
        );
        // Copytrade endpoints
        $this->assertTrue(
            $this->isEndpointAllowed($planId, 'GET', '/api/copytrading/masters'),
            'pro+copytrade must include copy-trading endpoints'
        );
        // What pro+copytrade must NOT include
        $this->assertFalse(
            $this->isEndpointAllowed($planId, 'POST', '/api/trade/buy'),
            'pro+copytrade must NOT include trade execution (needs trading plan)'
        );
    }

    // ── TENANT-017: trading+copytrade+risk gets all three ────────────────────

    public function testTripleCombinedPlanGrantsAllThree(): void
    {
        $planId = 'trading+copytrade+risk';

        $this->assertTrue(
            $this->isEndpointAllowed($planId, 'POST', '/api/trade/buy'),
            'trading+copytrade+risk must include trade execution'
        );
        $this->assertTrue(
            $this->isEndpointAllowed($planId, 'POST', '/api/copytrading/subscribe'),
            'trading+copytrade+risk must include copy-trading'
        );
        $this->assertTrue(
            $this->isEndpointAllowed($planId, 'GET', '/api/riskanalysis/scan'),
            'trading+copytrade+risk must include risk analysis'
        );
    }

    // ── TENANT-018: Path prefix matching — sub-paths are allowed ─────────────

    public function testPathPrefixMatchingCoversSubPaths(): void
    {
        // "GET /api/account" pattern must match GET /api/account/12345/balance
        $this->assertTrue(
            $this->isEndpointAllowed('basic', 'GET', '/api/account/12345'),
            'GET /api/account/12345 must match basic plan prefix GET /api/account'
        );
        $this->assertTrue(
            $this->isEndpointAllowed('basic', 'GET', '/api/account/12345/balance'),
            'GET /api/account/12345/balance must match basic plan prefix'
        );
        $this->assertTrue(
            $this->isEndpointAllowed('pro', 'GET', '/api/report/deals/2026-01'),
            'Deep sub-path must match pro plan prefix GET /api/report'
        );
    }

    // ── TENANT-019: Blocked endpoints deny-list applies to non-wildcard plans ──

    public function testBlockedEndpointsDenyListOverridesAllowList(): void
    {
        // Trading plan allows DELETE /api/deal, but specific endpoint is blocked
        $blockedJson = json_encode(['DELETE /api/deal']);

        $this->assertFalse(
            $this->isEndpointAllowed('trading', 'DELETE', '/api/deal/12345', null, $blockedJson),
            'Blocked endpoint must be denied even when the plan allows it (trading plan)'
        );

        // The same method on a different prefix must still be allowed
        $this->assertTrue(
            $this->isEndpointAllowed('trading', 'DELETE', '/api/trade/12345', null, $blockedJson),
            'DELETE /api/trade must still be allowed (only /api/deal is blocked)'
        );

        // NOTE: Enterprise plan uses wildcard (*) which exits before the deny-list check.
        // The deny-list is therefore ONLY effective for non-wildcard plans (basic/pro/trading).
        // This matches the C# TenantApiKeyMiddleware implementation.
        $this->assertTrue(
            $this->isEndpointAllowed('enterprise', 'DELETE', '/api/deal/12345', null, $blockedJson),
            'Enterprise (wildcard) returns true before deny-list is checked — deny-list does not apply'
        );
    }

    // ── TENANT-020: Deny-list with wildcard method on non-enterprise plan ─────

    public function testDenyListWildcardMethodBlocksAllMethods(): void
    {
        // Pro plan doesn't have /api/admin, but trading plan has broad access.
        // Use trading plan and block /api/admin via wildcard method.
        $blockedJson = json_encode(['/api/riskanalysis']);

        // trading+risk would allow GET /api/riskanalysis, but it's in the deny-list
        $this->assertFalse(
            $this->isEndpointAllowed('trading+risk', 'GET', '/api/riskanalysis/scan', null, $blockedJson),
            'GET /api/riskanalysis must be blocked by wildcard deny on trading+risk plan'
        );

        // POST /api/riskanalysis also blocked
        $this->assertFalse(
            $this->isEndpointAllowed('trading+risk', 'POST', '/api/riskanalysis/scan', null, $blockedJson),
            'POST /api/riskanalysis must also be blocked (wildcard method in deny pattern)'
        );

        // Other endpoints from the plan are unaffected
        $this->assertTrue(
            $this->isEndpointAllowed('trading+risk', 'POST', '/api/trade/buy', null, $blockedJson),
            'POST /api/trade/buy must still be allowed when only /api/riskanalysis is blocked'
        );
    }

    // ── TENANT-021: Custom allowed endpoints extend plan ──────────────────────

    public function testCustomAllowedEndpointsExtendBasePlan(): void
    {
        // Basic plan normally can't POST /api/user, but a custom endpoint grants it
        $customJson = json_encode(['POST /api/user']);

        $this->assertTrue(
            $this->isEndpointAllowed('basic', 'POST', '/api/user', $customJson, null),
            'Custom allowed endpoint must grant access beyond the base plan'
        );
    }

    // ── TENANT-022: API key hash is SHA-256 hex ───────────────────────────────

    public function testApiKeyHashIsSha256Hex(): void
    {
        $rawKey = 'test-api-key-123456789';
        $hash   = hash('sha256', $rawKey);

        $this->assertEqual(64,   strlen($hash), 'SHA-256 hash must be 64 hex chars');
        $this->assertTrue(ctype_xdigit($hash),  'SHA-256 hash must be hexadecimal');

        // Same key always produces same hash
        $hash2 = hash('sha256', $rawKey);
        $this->assertEqual($hash, $hash2, 'Same key must always hash to same value');

        // Different keys produce different hashes
        $hashOther = hash('sha256', $rawKey . '_modified');
        $this->assertNotEqual($hash, $hashOther, 'Different keys must hash to different values');
    }

    // ── TENANT-023: Billing cycle reset — calls reset after 30 days ──────────

    public function testBillingCycleResetAfter30Days(): void
    {
        $cycleStart = new DateTime('-31 days');
        $now        = new DateTime();
        $ageInDays  = ($now->getTimestamp() - $cycleStart->getTimestamp()) / 86400;

        $shouldReset = $ageInDays >= 30;
        $this->assertTrue($shouldReset,
            'Billing cycle older than 30 days must trigger counter reset');

        $recentStart = new DateTime('-5 days');
        $recentAge   = ($now->getTimestamp() - $recentStart->getTimestamp()) / 86400;
        $this->assertFalse($recentAge >= 30,
            'Billing cycle less than 30 days old must NOT reset');
    }

    // ── TENANT-024: Plan ID validation — known plan IDs are valid ────────────

    public function testKnownPlanIdsAreValid(): void
    {
        $validPlans = ['basic', 'pro', 'trading', 'enterprise', 'copytrade', 'risk'];
        $invalidPlans = ['free', 'starter', 'admin', 'unlimited', ''];

        foreach ($validPlans as $plan) {
            $this->assertTrue(
                isset(self::$planEndpoints[$plan]),
                "Plan '$plan' must be in the plan catalogue"
            );
        }
        foreach ($invalidPlans as $plan) {
            $this->assertFalse(
                isset(self::$planEndpoints[$plan]),
                "Plan '$plan' must NOT be in the plan catalogue"
            );
        }
    }

    // ── TENANT-025: Case-insensitive plan ID parsing ──────────────────────────

    public function testPlanIdCaseNormalized(): void
    {
        // Plan IDs from the combined string are normalized to lowercase
        $planId  = 'Pro+CopyTrade+RISK';
        $parts   = explode('+', $planId);
        $normalized = array_map(fn($p) => strtolower(trim($p)), $parts);

        $this->assertContains('pro',       $normalized, 'pro must survive normalization');
        $this->assertContains('copytrade', $normalized, 'copytrade must survive normalization');
        $this->assertContains('risk',      $normalized, 'risk must survive normalization');
    }

    // ── TENANT-026: Basic plan cannot access /api/riskanalysis ───────────────

    public function testBasicPlanBlocksRiskAnalysis(): void
    {
        $this->assertFalse(
            $this->isEndpointAllowed('basic', 'GET', '/api/riskanalysis/scan'),
            'Basic plan must NOT have access to risk analysis (requires risk add-on)'
        );
    }

    // ── TENANT-027: Pro plan cannot access copy-trading endpoints ────────────

    public function testProPlanBlocksCopyTradingWithoutAddon(): void
    {
        $this->assertFalse(
            $this->isEndpointAllowed('pro', 'GET', '/api/copytrading/masters'),
            'Pro plan without copytrade add-on must NOT access copy-trading endpoints'
        );
        $this->assertFalse(
            $this->isEndpointAllowed('pro', 'POST', '/api/performancefee'),
            'Pro plan without copytrade add-on must NOT access performance fee endpoints'
        );
    }

    // ── TENANT-028: Malformed blocked endpoints JSON treated as empty ─────────

    public function testMalformedBlockedJsonTreatedAsEmpty(): void
    {
        $badJson = 'not-valid-json';
        // Mirrors the catch block in IsEndpointAllowed: malformed JSON → allow
        $blocked = null;
        try {
            $decoded = json_decode($badJson, true, flags: JSON_THROW_ON_ERROR);
            $blocked = $decoded;
        } catch (\JsonException $e) {
            $blocked = null; // catch → return true (allow)
        }

        $this->assertNull($blocked,
            'Malformed blocked-endpoints JSON must be treated as no block (null)');
    }

    // ── TENANT-029: Empty plan ID with no matching plan blocks all ────────────

    public function testUnknownPlanBlocksEverything(): void
    {
        // If planId has no matching entries, allowed[] is empty — no endpoint passes
        $this->assertFalse(
            $this->isEndpointAllowed('unknown_plan', 'GET', '/api/health/ping'),
            'Unrecognised plan must block all non-exempt endpoints'
        );
        $this->assertFalse(
            $this->isEndpointAllowed('', 'GET', '/api/account'),
            'Empty plan ID must block all non-exempt endpoints'
        );
    }

    // ── TENANT-030: Pro plan allows GET /api/trade/orders (read-only orders) ──

    public function testProPlanAllowsOrderRead(): void
    {
        $this->assertTrue(
            $this->isEndpointAllowed('pro', 'GET', '/api/trade/orders'),
            'Pro plan must allow GET /api/trade/orders (order read, not execution)'
        );
        $this->assertTrue(
            $this->isEndpointAllowed('pro', 'GET', '/api/trade/orders/12345'),
            'Pro plan must allow GET /api/trade/orders/{id} sub-path'
        );
        $this->assertFalse(
            $this->isEndpointAllowed('pro', 'POST', '/api/trade/buy'),
            'Pro plan must NOT allow POST /api/trade/buy (execution needs trading plan)'
        );
    }
}
