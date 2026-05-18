<?php
/**
 * TestCase — Base class for all CRM test suites.
 *
 * Provides assertion helpers, test lifecycle hooks (setUp/tearDown),
 * pass/fail accounting, and a fluent expectation API.
 */

declare(strict_types=1);

abstract class TestCase
{
    // ── Accounting ──────────────────────────────────────────────────────────
    private array $passes  = [];
    private array $fails   = [];
    private array $skipped = [];
    private string $currentTest = '';

    // ── Lifecycle (override in subclasses) ──────────────────────────────────

    /** Called once before the first test method in this class */
    public function setUpClass(): void {}

    /** Called once after the last test method in this class */
    public function tearDownClass(): void {}

    /** Called before EACH test method */
    public function setUp(): void {}

    /** Called after EACH test method */
    public function tearDown(): void {}

    // ── Runner (called by TestRunner) ────────────────────────────────────────

    public function run(): array
    {
        $this->setUpClass();

        $methods = array_filter(
            get_class_methods($this),
            fn(string $m) => str_starts_with($m, 'test')
        );
        sort($methods);

        foreach ($methods as $method) {
            $this->currentTest = $method;
            $this->setUp();

            try {
                $this->$method();
                // If no assertion was fired, count as a skip
                if (!$this->lastAssertionFor($method)) {
                    $this->skipped[] = $method;
                }
            } catch (AssertionError $e) {
                $this->fails[] = [
                    'method'  => $method,
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                ];
            } catch (\Throwable $e) {
                $this->fails[] = [
                    'method'  => $method,
                    'message' => get_class($e) . ': ' . $e->getMessage(),
                    'file'    => $e->getFile(),
                    'line'    => $e->getLine(),
                ];
            } finally {
                $this->tearDown();
            }
        }

        $this->tearDownClass();

        return [
            'class'   => static::class,
            'passes'  => $this->passes,
            'fails'   => $this->fails,
            'skipped' => $this->skipped,
        ];
    }

    // ── Assertion API ────────────────────────────────────────────────────────

    protected function assertTrue(mixed $value, string $msg = ''): void
    {
        if ($value !== true && !$value) {
            $this->fail($msg ?: "Expected truthy, got: " . $this->dump($value));
        }
        $this->pass();
    }

    protected function assertFalse(mixed $value, string $msg = ''): void
    {
        if ($value === true || $value) {
            $this->fail($msg ?: "Expected falsy, got: " . $this->dump($value));
        }
        $this->pass();
    }

    protected function assertEqual(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected != $actual) {
            $this->fail($msg ?: sprintf(
                "Expected %s, got %s",
                $this->dump($expected),
                $this->dump($actual)
            ));
        }
        $this->pass();
    }

    protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            $this->fail($msg ?: sprintf(
                "Expected (strict) %s, got %s",
                $this->dump($expected),
                $this->dump($actual)
            ));
        }
        $this->pass();
    }

    protected function assertNotEqual(mixed $unexpected, mixed $actual, string $msg = ''): void
    {
        if ($unexpected == $actual) {
            $this->fail($msg ?: "Expected values to differ, both are: " . $this->dump($actual));
        }
        $this->pass();
    }

    protected function assertNull(mixed $value, string $msg = ''): void
    {
        if ($value !== null) {
            $this->fail($msg ?: "Expected null, got: " . $this->dump($value));
        }
        $this->pass();
    }

    protected function assertNotNull(mixed $value, string $msg = ''): void
    {
        if ($value === null) {
            $this->fail($msg ?: "Expected non-null value");
        }
        $this->pass();
    }

    protected function assertGreaterThan(float|int $threshold, float|int $actual, string $msg = ''): void
    {
        if (!($actual > $threshold)) {
            $this->fail($msg ?: "Expected $actual > $threshold");
        }
        $this->pass();
    }

    protected function assertGreaterThanOrEqual(float|int $threshold, float|int $actual, string $msg = ''): void
    {
        if (!($actual >= $threshold)) {
            $this->fail($msg ?: "Expected $actual >= $threshold");
        }
        $this->pass();
    }

    protected function assertLessThan(float|int $threshold, float|int $actual, string $msg = ''): void
    {
        if (!($actual < $threshold)) {
            $this->fail($msg ?: "Expected $actual < $threshold");
        }
        $this->pass();
    }

    protected function assertContains(mixed $needle, array|string $haystack, string $msg = ''): void
    {
        $found = is_array($haystack)
            ? in_array($needle, $haystack)
            : str_contains((string)$haystack, (string)$needle);
        if (!$found) {
            $this->fail($msg ?: "Expected to find " . $this->dump($needle) . " in " . $this->dump($haystack));
        }
        $this->pass();
    }

    protected function assertNotContains(mixed $needle, array|string $haystack, string $msg = ''): void
    {
        $found = is_array($haystack)
            ? in_array($needle, $haystack)
            : str_contains((string)$haystack, (string)$needle);
        if ($found) {
            $this->fail($msg ?: "Expected NOT to find " . $this->dump($needle) . " in haystack");
        }
        $this->pass();
    }

    protected function assertCount(int $expected, array|\Countable $collection, string $msg = ''): void
    {
        $actual = count($collection);
        if ($actual !== $expected) {
            $this->fail($msg ?: "Expected count $expected, got $actual");
        }
        $this->pass();
    }

    protected function assertMatch(string $pattern, string $subject, string $msg = ''): void
    {
        if (!preg_match($pattern, $subject)) {
            $this->fail($msg ?: "Pattern $pattern did not match: $subject");
        }
        $this->pass();
    }

    protected function assertFloatEqual(float $expected, float $actual, float $delta = 0.001, string $msg = ''): void
    {
        if (abs($expected - $actual) > $delta) {
            $this->fail($msg ?: "Expected float ~$expected, got $actual (delta $delta)");
        }
        $this->pass();
    }

    /**
     * Assert that calling $callable throws an exception of $exceptionClass.
     * Optionally checks that the message contains $msgContains.
     */
    protected function assertThrows(string $exceptionClass, callable $callable, string $msgContains = ''): void
    {
        try {
            $callable();
            $this->fail("Expected exception $exceptionClass was NOT thrown");
        } catch (\Throwable $e) {
            if (!($e instanceof $exceptionClass)) {
                $this->fail(sprintf(
                    "Expected %s, but got %s: %s",
                    $exceptionClass, get_class($e), $e->getMessage()
                ));
            }
            if ($msgContains && !str_contains($e->getMessage(), $msgContains)) {
                $this->fail("Exception message did not contain '$msgContains': " . $e->getMessage());
            }
            $this->pass();
        }
    }

    /** Assert a callable does NOT throw */
    protected function assertNoThrow(callable $callable, string $msg = ''): void
    {
        try {
            $callable();
            $this->pass();
        } catch (\Throwable $e) {
            $this->fail($msg ?: "Unexpected exception: " . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /** Skip the current test with a reason */
    protected function skip(string $reason = ''): void
    {
        $this->skipped[] = $this->currentTest . ($reason ? " — $reason" : '');
        throw new SkipException($reason);
    }

    // ── DB helpers available to all tests ────────────────────────────────────

    protected function dbVal(string $q, array $p = []): mixed
    {
        return dbVal($q, $p);
    }

    protected function dbRow(string $q, array $p = []): ?object
    {
        return dbRow($q, $p);
    }

    protected function dbRows(string $q, array $p = []): array
    {
        return dbRows($q, $p);
    }

    protected function dbExec(string $q, array $p = []): int
    {
        return dbExec($q, $p);
    }

    protected function dbAffect(string $q, array $p = []): int
    {
        return dbAffect($q, $p);
    }

    // ── Internal helpers ─────────────────────────────────────────────────────

    private array $_assertedMethods = [];

    private function pass(): void
    {
        $this->passes[] = $this->currentTest;
        $this->_assertedMethods[$this->currentTest] = true;
    }

    private function fail(string $msg): never
    {
        throw new AssertionError($msg);
    }

    private function lastAssertionFor(string $method): bool
    {
        return isset($this->_assertedMethods[$method]);
    }

    private function dump(mixed $value): string
    {
        if (is_bool($value))   return $value ? 'true' : 'false';
        if (is_null($value))   return 'null';
        if (is_array($value))  return 'array(' . count($value) . ')';
        if (is_object($value)) return get_class($value);
        return var_export($value, true);
    }
}

class SkipException extends \RuntimeException {}
