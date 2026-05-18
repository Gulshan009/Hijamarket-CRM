<?php
/**
 * TestRunner — discovers, runs, and reports all CRM test suites.
 *
 * Usage:
 *   php tests/run_tests.php [--domain=1] [--filter=ClassName] [--html]
 *
 * Options:
 *   --domain=N   Only run tests for domain N (1–5)
 *   --filter=X   Only run test classes whose name contains X
 *   --html       Also write a full HTML report to tests/reports/report.html
 *   --bail       Stop on first failure
 */

declare(strict_types=1);

class TestRunner
{
    private array $results  = [];
    private int   $total    = 0;
    private int   $passed   = 0;
    private int   $failed   = 0;
    private int   $skipped  = 0;
    private float $start;

    private array $domainDirs = [
        1 => 'Domain1Trading',
        2 => 'Domain2Financial',
        3 => 'Domain3IB',
        4 => 'Domain4Security',
        5 => 'Domain5KYC',
    ];

    public function __construct(
        private readonly ?int    $domainFilter = null,
        private readonly ?string $classFilter  = null,
        private readonly bool    $generateHtml = false,
        private readonly bool    $bail         = false,
    ) {}

    public function run(): int
    {
        $this->start = microtime(true);
        $this->banner();

        $testFiles = $this->discover();
        if (!$testFiles) {
            $this->line('No test files found.', 'yellow');
            return 1;
        }

        foreach ($testFiles as $file) {
            require_once $file;
            $className = basename($file, '.php');

            if (!class_exists($className)) {
                $this->line("  [WARN] Class $className not found in $file", 'yellow');
                continue;
            }

            $instance = new $className();
            $result   = $instance->run();
            $this->recordResult($result);

            if ($this->bail && $this->failed > 0) break;
        }

        $this->printSummary();

        if ($this->generateHtml) {
            $this->writeHtmlReport();
        }

        return $this->failed > 0 ? 1 : 0;
    }

    // ── Discovery ──────────────────────────────────────────────────────────

    private function discover(): array
    {
        $baseDir = __DIR__;
        $dirs    = $this->domainFilter
            ? [$baseDir . '/' . ($this->domainDirs[$this->domainFilter] ?? '')]
            : array_map(fn($d) => $baseDir . '/' . $d, $this->domainDirs);

        $files = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) continue;
            foreach (glob($dir . '/*Test.php') as $f) {
                $className = basename($f, '.php');
                if ($this->classFilter && !str_contains($className, $this->classFilter)) continue;
                $files[] = $f;
            }
        }
        sort($files);
        return $files;
    }

    // ── Result recording ───────────────────────────────────────────────────

    private function recordResult(array $result): void
    {
        $this->results[] = $result;

        $className = $result['class'];
        $domain    = $this->detectDomain($className);

        $this->line("\n  ┌─ $domain > $className", 'cyan');

        foreach ($result['passes'] as $method) {
            $this->total++;
            $this->passed++;
            $this->line("  │  ✓ $method", 'green');
        }
        foreach ($result['fails'] as $fail) {
            $this->total++;
            $this->failed++;
            $this->line("  │  ✗ {$fail['method']}", 'red');
            $this->line("  │    → {$fail['message']}", 'red');
            $this->line("  │    @ {$fail['file']}:{$fail['line']}", 'dark');
        }
        foreach ($result['skipped'] as $skip) {
            $this->total++;
            $this->skipped++;
            $this->line("  │  ⊘ $skip", 'yellow');
        }
        $this->line("  └─────────────────────", 'dark');
    }

    // ── Output ─────────────────────────────────────────────────────────────

    private function banner(): void
    {
        $this->line('');
        $this->line('╔══════════════════════════════════════════════════════╗', 'cyan');
        $this->line('║     Forex CRM — Master QA Test Suite                ║', 'cyan');
        $this->line('║     Running on PHP ' . PHP_VERSION . str_pad('', 35 - strlen(PHP_VERSION)) . '║', 'cyan');
        $this->line('╚══════════════════════════════════════════════════════╝', 'cyan');
        $this->line('');
    }

    private function printSummary(): void
    {
        $elapsed = round(microtime(true) - $this->start, 3);
        $this->line('');
        $this->line('══════════════════════════════════════════════════════', 'dark');
        $this->line("  Results: {$this->total} tests · {$elapsed}s", 'white');
        $this->line("  ✓ Passed:  {$this->passed}", 'green');

        if ($this->failed > 0) {
            $this->line("  ✗ Failed:  {$this->failed}", 'red');
        }
        if ($this->skipped > 0) {
            $this->line("  ⊘ Skipped: {$this->skipped}", 'yellow');
        }

        $this->line('══════════════════════════════════════════════════════', 'dark');
        $this->line('');

        if ($this->failed === 0) {
            $this->line('  ALL TESTS PASSED', 'green');
        } else {
            $this->line("  {$this->failed} TEST(S) FAILED — see details above", 'red');
        }
        $this->line('');
    }

    private function line(string $text, string $color = 'default'): void
    {
        $colors = [
            'red'     => "\033[0;31m",
            'green'   => "\033[0;32m",
            'yellow'  => "\033[0;33m",
            'cyan'    => "\033[0;36m",
            'white'   => "\033[1;37m",
            'dark'    => "\033[0;90m",
            'default' => "\033[0m",
        ];
        $reset = "\033[0m";
        $code  = $colors[$color] ?? $colors['default'];
        echo $code . $text . $reset . "\n";
    }

    private function detectDomain(string $className): string
    {
        return match (true) {
            str_contains($className, 'Account')     ||
            str_contains($className, 'BalanceSync') ||
            str_contains($className, 'ApiResilience') => 'Domain 1 — Trading',

            str_contains($className, 'Deposit')     ||
            str_contains($className, 'Withdrawal')  ||
            str_contains($className, 'Idempotency') => 'Domain 2 — Financial',

            str_contains($className, 'Commission')  ||
            str_contains($className, 'Hierarchy')   ||
            str_contains($className, 'Circular')    => 'Domain 3 — IB',

            str_contains($className, 'RBAC')        ||
            str_contains($className, 'InputValid')  ||
            str_contains($className, 'Session')     => 'Domain 4 — Security',

            str_contains($className, 'KYC')         ||
            str_contains($className, 'Document')    ||
            str_contains($className, 'DataAccuracy')=> 'Domain 5 — KYC',

            default => 'General',
        };
    }

    // ── HTML Report ────────────────────────────────────────────────────────

    private function writeHtmlReport(): void
    {
        $reportDir = __DIR__ . '/reports';
        if (!is_dir($reportDir)) mkdir($reportDir, 0755, true);

        $elapsed  = round(microtime(true) - $this->start, 3);
        $date     = date('Y-m-d H:i:s');
        $passRate = $this->total > 0 ? round($this->passed / $this->total * 100, 1) : 0;
        $statusClass = $this->failed === 0 ? 'pass' : 'fail';

        $rows = '';
        foreach ($this->results as $result) {
            foreach ($result['passes'] as $m) {
                $rows .= "<tr class='pass'><td>{$result['class']}</td><td>$m</td><td><span class='badge pass'>PASS</span></td><td>—</td></tr>\n";
            }
            foreach ($result['fails'] as $f) {
                $msg  = htmlspecialchars($f['message'], ENT_QUOTES);
                $loc  = htmlspecialchars("{$f['file']}:{$f['line']}", ENT_QUOTES);
                $rows .= "<tr class='fail'><td>{$result['class']}</td><td>{$f['method']}</td><td><span class='badge fail'>FAIL</span></td><td>$msg<br><small>$loc</small></td></tr>\n";
            }
            foreach ($result['skipped'] as $s) {
                $rows .= "<tr class='skip'><td>{$result['class']}</td><td>$s</td><td><span class='badge skip'>SKIP</span></td><td>—</td></tr>\n";
            }
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Forex CRM — QA Test Report</title>
<style>
  body{font-family:'Segoe UI',Arial,sans-serif;background:#0f1322;color:#c9d1f0;margin:0;padding:24px}
  h1{color:#6c8cff;margin-bottom:4px}
  .meta{color:#6b7280;font-size:13px;margin-bottom:24px}
  .summary{display:flex;gap:16px;margin-bottom:24px;flex-wrap:wrap}
  .stat{background:#161c34;border:1px solid rgba(255,255,255,.07);border-radius:12px;padding:16px 24px;text-align:center;min-width:100px}
  .stat .num{font-size:2rem;font-weight:700;line-height:1}
  .stat .lbl{font-size:12px;color:#6b7280;margin-top:4px}
  .pass .num{color:#22c55e} .fail .num{color:#ef4444} .skip .num{color:#f59e0b}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th{background:#161c34;color:#9ca3af;padding:10px 12px;text-align:left;position:sticky;top:0}
  td{padding:8px 12px;border-bottom:1px solid rgba(255,255,255,.05)}
  tr.pass td{background:rgba(34,197,94,.04)}
  tr.fail td{background:rgba(239,68,68,.06)}
  tr.skip td{background:rgba(245,158,11,.04)}
  .badge{padding:2px 8px;border-radius:4px;font-size:11px;font-weight:700}
  .badge.pass{background:#166534;color:#4ade80}
  .badge.fail{background:#7f1d1d;color:#fca5a5}
  .badge.skip{background:#78350f;color:#fcd34d}
  .overall-pass{color:#22c55e} .overall-fail{color:#ef4444}
</style>
</head>
<body>
<h1>Forex CRM — Master QA Test Report</h1>
<p class="meta">Generated: $date · Duration: {$elapsed}s · PHP {PHP_VERSION}</p>
<div class="summary">
  <div class="stat pass"><div class="num">{$this->passed}</div><div class="lbl">Passed</div></div>
  <div class="stat fail"><div class="num">{$this->failed}</div><div class="lbl">Failed</div></div>
  <div class="stat skip"><div class="num">{$this->skipped}</div><div class="lbl">Skipped</div></div>
  <div class="stat"><div class="num">{$this->total}</div><div class="lbl">Total</div></div>
  <div class="stat $statusClass"><div class="num">{$passRate}%</div><div class="lbl">Pass Rate</div></div>
</div>
<table>
  <thead><tr><th>Class</th><th>Test Method</th><th>Status</th><th>Details</th></tr></thead>
  <tbody>$rows</tbody>
</table>
</body>
</html>
HTML;

        $reportFile = $reportDir . '/report_' . date('Ymd_His') . '.html';
        file_put_contents($reportFile, $html);
        echo "\n  HTML report: $reportFile\n";
    }
}
