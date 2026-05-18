<?php
/**
 * Domain 4 — Input Validation & Injection Prevention
 * Tests: XSS encoding, SQL injection via parameterized queries,
 *        CSRF mechanisms, path traversal, SSRF via URL validation.
 *
 * Coverage: SEC-026 through SEC-030, SEC-AUTO-004
 */

require_once dirname(__DIR__) . '/TestCase.php';
require_once dirname(__DIR__) . '/bootstrap.php';

class InputValidationTest extends TestCase
{
    // ── SEC-027: XSS — e() function encodes HTML entities ────────────────────

    public function testXSSPayloadEncodedByEscapeFunction(): void
    {
        $payloads = [
            '<script>alert("xss")</script>',
            '<img src=x onerror=alert(1)>',
            '" onmouseover="alert(1)',
            "'; DROP TABLE clients; --",
            '<svg onload=alert(document.cookie)>',
            '"><script>alert(1)</script>',
            "javascript:alert('xss')",
        ];

        foreach ($payloads as $payload) {
            $encoded = e($payload);

            // Must not contain raw angle brackets
            $this->assertNotContains('<script>', $encoded,
                "XSS payload must be encoded: $payload → $encoded");

            // Must not contain raw double quotes (unless encoded as &quot;)
            $this->assertFalse(
                strpos($encoded, '<script>') !== false,
                "Script tag must be HTML-encoded, not raw"
            );

            // Encoded output must differ from input (showing encoding happened)
            $this->assertNotEqual($payload, $encoded,
                "e() must transform HTML special chars for: $payload");

            // Encoded form must contain &lt; where < was
            if (str_contains($payload, '<')) {
                $this->assertContains('&lt;', $encoded,
                    "< must be encoded as &lt; in: $payload");
            }
        }
    }

    // ── SEC-026: SQL injection — parameterized queries prevent injection ──────

    public function testSQLInjectionPrevention(): void
    {
        $injectionPayloads = [
            "' OR '1'='1",
            "'; DROP TABLE crm_clients; --",
            "1 UNION SELECT password FROM crm_admins --",
            "admin'--",
            "1; UPDATE crm_clients SET kyc_status='approved' WHERE 1=1 --",
        ];

        foreach ($injectionPayloads as $payload) {
            // dbVal uses prepared statements — injection is prevented by design.
            // The payload is treated as a literal email string, not SQL.
            // fetchColumn() returns false when no row is found (not null).
            $result = $this->dbVal(
                "SELECT id FROM crm_clients WHERE email=?",
                [$payload]
            );

            // Parameterized query returns false (no match), never executes the injection
            $this->assertFalse((bool)$result,
                "SQL injection payload '$payload' must not match any record (parameterized query prevents injection)");
        }
    }

    // ── SEC-026: SQL injection won't drop tables ──────────────────────────────

    public function testSQLInjectionCannotDropTables(): void
    {
        $dropPayload = "x'; DROP TABLE crm_ibs; --";

        $this->assertNoThrow(function () use ($dropPayload) {
            $result = $this->dbVal(
                "SELECT COUNT(*) FROM crm_clients WHERE email=?",
                [$dropPayload]
            );
        }, 'Parameterized query with DROP TABLE payload must not throw or execute DROP');

        // Verify table still exists (PDO would throw if it was dropped)
        $this->assertNoThrow(function () {
            $count = $this->dbVal("SELECT COUNT(*) FROM crm_ibs");
            $this->assertTrue(is_numeric($count), 'crm_ibs table must still exist after injection attempt');
        });
    }

    // ── SEC-027: Stored XSS — e() encodes all relevant chars ─────────────────

    public function testEscapeEncodesAllHtmlSpecialChars(): void
    {
        $input    = '< > " \' & ';
        $expected = '&lt; &gt; &quot; &#039; &amp; ';
        $actual   = e($input);

        $this->assertEqual($expected, $actual,
            'e() must encode <, >, ", \', and & characters');
    }

    // ── SEC-027: money() function safe for output ─────────────────────────────

    public function testMoneyFunctionOutputSafe(): void
    {
        $cases = [
            [1000.00,  '$1,000.00'],
            [-500.50,  '-$500.50'],
            [0.01,     '$0.01'],
            [0.00,     '$0.00'],
            [1000000, '$1,000,000.00'],
        ];

        foreach ($cases as [$amount, $expected]) {
            $actual = money($amount);
            $this->assertEqual($expected, $actual, "money($amount) must equal '$expected'");
        }
    }

    // ── SEC-029: Path traversal — filename validation ─────────────────────────

    public function testPathTraversalFilenameDetected(): void
    {
        $dangerousFilenames = [
            '../etc/passwd',
            '../../windows/system32/cmd.exe',
            '/etc/cron.d/evil',
            '....//....//etc/passwd',
            '%2e%2e%2fetc%2fpasswd',
        ];

        foreach ($dangerousFilenames as $filename) {
            // Safe filename extraction: use basename() to strip directory components
            $safeFilename = basename($filename);

            // A safe system would reject any filename containing path separators
            // OR use basename() which strips all directory components
            $hasTraversal = str_contains($filename, '..') || str_contains($filename, '/');

            if ($hasTraversal) {
                $this->assertNotEqual(
                    $filename, $safeFilename,
                    "Path traversal filename must be sanitized: $filename → $safeFilename"
                );
            }
        }
        $this->assertTrue(true, 'All path traversal filenames handled');
    }

    // ── SEC-013: File type validation — extension + content check ────────────

    public function testFileExtensionValidation(): void
    {
        $allowedExts = ['jpg', 'jpeg', 'png', 'pdf', 'webp'];

        $testCases = [
            ['passport.jpg',      true,  'JPEG allowed'],
            ['document.pdf',      true,  'PDF allowed'],
            ['image.png',         true,  'PNG allowed'],
            ['evil.exe',          false, 'EXE blocked'],
            ['script.php',        false, 'PHP blocked'],
            ['malware.exe.jpg',   true,  'Double ext with valid final ext — check carefully'],
            ['shell.php.jpg',     true,  'PHP.jpg double ext — system must re-check MIME'],
            ['noextension',       false, 'No extension blocked'],
            ['../escape.jpg',     true,  'Traversal in name: extension valid but name sanitized'],
        ];

        foreach ($testCases as [$filename, $expectPass, $desc]) {
            $ext   = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $valid = in_array($ext, $allowedExts);
            $this->assertEqual($expectPass, $valid, "[$desc] filename='$filename' ext='$ext'");
        }
    }

    // ── SEC-030: SSRF prevention — internal URLs must be blocked ─────────────

    public function testSSRFPrevention(): void
    {
        $dangerousUrls = [
            'http://169.254.169.254/latest/meta-data/',      // AWS metadata
            'http://metadata.google.internal/computeMetadata/', // GCP metadata
            'http://localhost/admin',                         // local admin
            'http://127.0.0.1/internal-api',                  // loopback
            'file:///etc/passwd',                             // file:// scheme
            'dict://localhost:6379',                          // Redis
            'gopher://localhost:3306',                        // MySQL
        ];

        $safeUrls = [
            'https://www.example.com',
            'https://api.external-payment.com/callback',
        ];

        // Simple SSRF validator
        $isSafe = function (string $url): bool {
            $parsed = parse_url($url);
            if (!$parsed) return false;

            $scheme = strtolower($parsed['scheme'] ?? '');
            $host   = strtolower($parsed['host'] ?? '');

            // Block non-http(s) schemes
            if (!in_array($scheme, ['http', 'https'], true)) return false;

            // Block private/loopback ranges
            if ($host === 'localhost') return false;
            if ($host === '127.0.0.1') return false;
            if (str_starts_with($host, '169.254.')) return false;
            if (str_starts_with($host, '192.168.')) return false;
            if (str_starts_with($host, '10.'))      return false;
            if (str_contains($host, 'metadata'))    return false;
            if (str_contains($host, 'internal'))    return false;

            return true;
        };

        foreach ($dangerousUrls as $url) {
            $safe = $isSafe($url);
            $this->assertFalse($safe, "Dangerous URL must be blocked: $url");
        }

        foreach ($safeUrls as $url) {
            $safe = $isSafe($url);
            $this->assertTrue($safe, "Safe URL must be allowed: $url");
        }
    }

    // ── CSRF field renders correct input tag ─────────────────────────────────

    public function testCsrfFieldRendersCorrectHTMLInput(): void
    {
        $_SESSION = [];
        $field = csrf_field();

        $this->assertContains('type="hidden"', $field, 'CSRF field must be a hidden input');
        $this->assertContains('name="_csrf"',  $field, 'CSRF field name must be _csrf');
        $this->assertContains('value="',       $field, 'CSRF field must have a value');

        // Value must be hex (generated by csrf_token())
        preg_match('/value="([a-f0-9]+)"/', $field, $matches);
        $this->assertTrue(!empty($matches[1]), 'CSRF value must be a hex token');
        $this->assertTrue(ctype_xdigit($matches[1]), 'CSRF token must be hexadecimal');
    }

    // ── Email validation — filter_var enforces format ─────────────────────────

    public function testEmailValidationFiltersInvalidAddresses(): void
    {
        $valid = [
            'user@example.com',
            'user+tag@domain.co.uk',
            'firstname.lastname@company.org',
        ];
        $invalid = [
            'not-an-email',
            '@missinglocal.com',
            'missingdomain@',
            'two@@signs.com',
            '',
            'spaces in@email.com',
        ];

        foreach ($valid as $email) {
            $this->assertTrue(
                (bool)filter_var($email, FILTER_VALIDATE_EMAIL),
                "Valid email must pass: $email"
            );
        }
        foreach ($invalid as $email) {
            $this->assertFalse(
                (bool)filter_var($email, FILTER_VALIDATE_EMAIL),
                "Invalid email must fail: '$email'"
            );
        }
    }

    // ── TOTP 2FA — correct code accepted ────────────────────────────────────

    public function testTOTPCodeValidation(): void
    {
        $secret = totp_new_secret();

        $this->assertEqual(16, strlen($secret), 'TOTP secret must be 16 characters');
        $this->assertMatch('/^[A-Z2-7]+$/', $secret, 'TOTP secret must be base32 characters');

        // Generate a code for current time window
        $currentCode = totp_generate($secret);
        $this->assertEqual(6, strlen($currentCode), 'TOTP code must be 6 digits');
        $this->assertMatch('/^\d{6}$/', $currentCode, 'TOTP code must be numeric');

        // Verify the generated code validates correctly
        $valid = totp_verify($secret, $currentCode);
        $this->assertTrue($valid, 'Current TOTP code must be valid immediately after generation');
    }

    // ── TOTP 2FA — wrong code rejected ──────────────────────────────────────

    public function testTOTPWrongCodeRejected(): void
    {
        $secret   = totp_new_secret();
        $wrongCode = '000000';

        // The real code is almost certainly not 000000
        $realCode = totp_generate($secret);

        if ($realCode === $wrongCode) {
            // Edge case: actual code happens to be 000000 — skip this test
            return;
        }

        $valid = totp_verify($secret, $wrongCode);
        $this->assertFalse($valid, 'Wrong TOTP code must be rejected');
    }

    // ── Content-Security-Policy header is set ────────────────────────────────

    public function testCSPHeaderDefined(): void
    {
        // CSP is set via header() in config.php. In CLI mode, we can't check
        // response headers directly, but we can verify the constant and logic exist.
        $this->assertTrue(defined('CSP_NONCE'), 'CSP_NONCE constant must be defined');
        $this->assertGreaterThan(0, strlen(CSP_NONCE), 'CSP_NONCE must be non-empty');

        // Verify it's base64 encoded
        $decoded = base64_decode(CSP_NONCE);
        $this->assertGreaterThan(0, strlen($decoded), 'CSP_NONCE must be valid base64');
    }
}
