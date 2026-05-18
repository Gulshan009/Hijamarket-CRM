<?php
/**
 * Test Bootstrap — Forex CRM Master Test Suite
 *
 * Wires up a dedicated forex_crm_test database, overrides API_URL to
 * point at the bundled mock MT5 server, and exposes helpers used by
 * every test class.
 *
 * Usage (internal — called by TestRunner.php):
 *   require_once __DIR__ . '/bootstrap.php';
 */

declare(strict_types=1);

// ── Prevent production config from sending HTTP headers (CLI mode) ────────────
if (!defined('STDIN')) {
    echo "Bootstrap must be run from CLI.\n";
    exit(1);
}

// ── Silence header() warnings that config.php emits in CLI mode ───────────────
// PHP still fires them; we just suppress them so test output stays clean.
set_error_handler(function (int $errno, string $errstr) {
    if (str_contains($errstr, 'Cannot modify header information')) return true;
    if (str_contains($errstr, 'session_set_cookie_params'))       return true;
    return false;   // let everything else propagate
});

// ── Override environment BEFORE config.php loads it ──────────────────────────
$_ENV['CRM_DB_HOST'] = $_ENV['CRM_DB_HOST'] ?? 'localhost';
$_ENV['CRM_DB_USER'] = $_ENV['CRM_DB_USER'] ?? 'root';
$_ENV['CRM_DB_PASS'] = $_ENV['CRM_DB_PASS'] ?? '';
$_ENV['CRM_DB_NAME'] = 'forex_crm_test';        // always use test DB
$_ENV['MT5_API_URL'] = 'http://127.0.0.1:5200'; // mock server
$_ENV['MT5_API_KEY'] = 'test-key';

putenv('CRM_DB_NAME=forex_crm_test');
putenv('MT5_API_URL=http://127.0.0.1:5200');

// ── Fake enough of $_SERVER so config.php is happy ───────────────────────────
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';

// ── Session: configure ONLY if session hasn't started yet ─────────────────────
// In CLI mode, suppress any header-related warnings from session functions.
if (session_status() === PHP_SESSION_NONE) {
    $testSessionDir = sys_get_temp_dir() . '/crm_test_sessions';
    if (!is_dir($testSessionDir)) {
        @mkdir($testSessionDir, 0700, true);
    }
    @session_save_path($testSessionDir);
}
// Pre-initialize $_SESSION so tests can set it without session_start() in CLI
if (!isset($_SESSION)) {
    $_SESSION = [];
}

// ── Ensure test database exists (drop & recreate for clean schema) ────────────
try {
    $__host = $_ENV['CRM_DB_HOST'] ?? 'localhost';
    $__user = $_ENV['CRM_DB_USER'] ?? 'root';
    $__pass = $_ENV['CRM_DB_PASS'] ?? '';
    $__setup = new PDO("mysql:host=$__host;charset=utf8mb4", $__user, $__pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Drop and recreate so the schema is always fresh (prevents stale-table errors)
    $__setup->exec("DROP DATABASE IF EXISTS `forex_crm_test`");
    $__setup->exec("CREATE DATABASE `forex_crm_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $__setup = null;
    unset($__host, $__user, $__pass);
} catch (\PDOException $e) {
    die("[CRM Test] Cannot connect to MySQL: " . $e->getMessage() . "\n" .
        "Ensure MySQL is running and set CRM_DB_HOST/CRM_DB_USER/CRM_DB_PASS env vars.\n");
}

// ── Load the CRM application ──────────────────────────────────────────────────
require_once dirname(__DIR__) . '/config.php';

restore_error_handler();

// ── Create & seed the test database ──────────────────────────────────────────
TestDatabase::init($crm_db);

// ── Start the mock MT5 server (PHP built-in server, port 5200) ───────────────
MockMT5Server::start();

// ── Register shutdown: stop mock server & drop test DB ───────────────────────
register_shutdown_function(function () {
    MockMT5Server::stop();
});


// ════════════════════════════════════════════════════════════════════════════
//  TestDatabase — creates tables and provides seed/truncate helpers
// ════════════════════════════════════════════════════════════════════════════
class TestDatabase
{
    private static PDO $db;

    public static function init(PDO $pdo): void
    {
        self::$db = $pdo;
        self::createTables();
        self::seedBaseData();
    }

    public static function pdo(): PDO { return self::$db; }

    /** Truncate a list of tables and reset auto-increment */
    public static function truncate(string ...$tables): void
    {
        self::$db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $t) {
            self::$db->exec("TRUNCATE TABLE `$t`");
        }
        self::$db->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Begin a savepoint so a single test can roll back its writes */
    public static function savepoint(string $name = 'test'): void
    {
        self::$db->exec("SAVEPOINT $name");
    }

    public static function rollbackTo(string $name = 'test'): void
    {
        self::$db->exec("ROLLBACK TO SAVEPOINT $name");
    }

    public static function beginTransaction(): void
    {
        if (!self::$db->inTransaction()) self::$db->beginTransaction();
    }

    public static function rollback(): void
    {
        if (self::$db->inTransaction()) self::$db->rollBack();
    }

    private static function createTables(): void
    {
        $sql = file_get_contents(__DIR__ . '/fixtures/schema.sql');
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            try {
                self::$db->exec($stmt);
            } catch (\PDOException $e) {
                $code = $e->getCode();
                // Silently skip: table already exists (42S01) or duplicate index (42000 with specific msg)
                if ($code === '42S01') continue;
                if ($code === '42000' && str_contains($e->getMessage(), 'already exists')) continue;
                // Re-throw anything else
                throw $e;
            }
        }
    }

    private static function seedBaseData(): void
    {
        $sql = file_get_contents(__DIR__ . '/fixtures/seed.sql');
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            try { self::$db->exec($stmt); } catch (\PDOException $e) {
                // Ignore duplicate entry on seed re-runs
                if ($e->getCode() !== '23000') throw $e;
            }
        }
    }

    /** Insert a test client and return its id */
    public static function makeClient(array $overrides = []): int
    {
        global $crm_db;
        $defaults = [
            'first_name' => 'Test',
            'last_name'  => 'Client_' . uniqid(),
            'email'      => 'testclient_' . uniqid() . '@example.com',
            'password'   => password_hash('Test1234!', PASSWORD_BCRYPT),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'mt5_login'  => rand(100000, 999999),
            'mt5_group'  => 'USD_Retail',
            'ib_id'      => null,
        ];
        $d = array_merge($defaults, $overrides);
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_clients (first_name,last_name,email,password,status,kyc_status,mt5_login,mt5_group,ib_id)
             VALUES (?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([
            $d['first_name'], $d['last_name'], $d['email'], $d['password'],
            $d['status'], $d['kyc_status'], $d['mt5_login'], $d['mt5_group'],
            $d['ib_id'],
        ]);
        return (int)$crm_db->lastInsertId();
    }

    /** Insert a test IB and return its id */
    public static function makeIB(array $overrides = []): int
    {
        global $crm_db;
        $defaults = [
            'name'             => 'IB_' . uniqid(),
            'email'            => 'ib_' . uniqid() . '@example.com',
            'status'           => 'active',
            'parent_ib_id'     => null,
            'total_commission' => 0,
        ];
        $d = array_merge($defaults, $overrides);
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_ibs (name,email,status,parent_ib_id,total_commission)
             VALUES (?,?,?,?,?)"
        );
        $stmt->execute([
            $d['name'], $d['email'], $d['status'],
            $d['parent_ib_id'], $d['total_commission'],
        ]);
        return (int)$crm_db->lastInsertId();
    }

    /** Insert a lot commission rate for (group, level) */
    public static function setLotRate(string $group, int $level, float $rate): void
    {
        global $crm_db;
        $crm_db->exec(
            "INSERT INTO crm_lot_commission_rates (mt5_group, level, lot_rate)
             VALUES ('$group', $level, $rate)
             ON DUPLICATE KEY UPDATE lot_rate=$rate"
        );
    }

    /** Insert a per-IB group rate override */
    public static function setIBGroupRate(int $ibId, string $group, int $level, float $rate): void
    {
        global $crm_db;
        $crm_db->exec(
            "INSERT INTO crm_ib_group_rates (ib_id, mt5_group, level, lot_rate)
             VALUES ($ibId, '$group', $level, $rate)
             ON DUPLICATE KEY UPDATE lot_rate=$rate"
        );
    }

    /** Create a pending withdrawal record and return its id */
    public static function makeWithdrawal(int $clientId, int $mt5Login, float $amount, array $extra = []): int
    {
        global $crm_db;
        $method  = $extra['method']  ?? 'Wire Transfer';
        $status  = $extra['status']  ?? 'pending';
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_withdrawals (client_id,mt5_login,amount,method,status,created_at)
             VALUES (?,?,?,?,?,NOW())"
        );
        $stmt->execute([$clientId, $mt5Login, $amount, $method, $status]);
        return (int)$crm_db->lastInsertId();
    }

    /** Create a pending deposit record and return its id */
    public static function makeDeposit(int $clientId, int $mt5Login, float $amount, array $extra = []): int
    {
        global $crm_db;
        $method = $extra['method'] ?? 'Wire Transfer';
        $status = $extra['status'] ?? 'pending';
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,method,status,created_at)
             VALUES (?,?,?,?,?,NOW())"
        );
        $stmt->execute([$clientId, $mt5Login, $amount, $method, $status]);
        return (int)$crm_db->lastInsertId();
    }

    /** Create a KYC document record */
    public static function makeDocument(int $clientId, string $docType, string $status = 'pending'): int
    {
        global $crm_db;
        $stored = 'test_' . uniqid() . '.jpg';
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_documents (client_id,doc_type,stored_name,status,created_at)
             VALUES (?,?,?,?,NOW())"
        );
        $stmt->execute([$clientId, $docType, $stored, $status]);
        return (int)$crm_db->lastInsertId();
    }

    /** Create an admin record and return its id */
    public static function makeAdmin(string $role = 'admin', ?array $permissions = null): int
    {
        global $crm_db;
        $username = 'admin_' . uniqid();
        $permsJson = $permissions !== null ? json_encode($permissions) : null;
        $stmt = $crm_db->prepare(
            "INSERT INTO crm_admins (username,password_hash,role,permissions,mask_data)
             VALUES (?,?,?,?,0)"
        );
        $stmt->execute([$username, password_hash('Admin1234!', PASSWORD_BCRYPT), $role, $permsJson]);
        return (int)$crm_db->lastInsertId();
    }
}


// ════════════════════════════════════════════════════════════════════════════
//  MockMT5Server — starts/stops PHP's built-in server on port 5200
// ════════════════════════════════════════════════════════════════════════════
class MockMT5Server
{
    private static mixed $proc = null;
    private static int   $port = 5200;

    public static function start(): void
    {
        if (self::$proc) return;

        $script = __DIR__ . '/mock_mt5_server.php';

        // Windows: use `php` directly via proc_open
        $cmd = sprintf('php -S 127.0.0.1:%d %s', self::$port, escapeshellarg($script));
        $desc = [
            0 => ['pipe', 'r'],
            1 => ['file', sys_get_temp_dir() . '/crm_mock_mt5_stdout.log', 'w'],
            2 => ['file', sys_get_temp_dir() . '/crm_mock_mt5_stderr.log', 'w'],
        ];
        self::$proc = proc_open($cmd, $desc, $pipes);

        // Give the server 800ms to bind
        usleep(800_000);
    }

    public static function stop(): void
    {
        if (self::$proc) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
            self::$proc = null;
        }
    }

    /** Configure what the mock returns for a given path (persisted via temp file) */
    public static function setResponse(string $path, array $response): void
    {
        $map = self::loadMap();
        $map[$path] = $response;
        self::saveMap($map);
    }

    public static function clearResponses(): void
    {
        self::saveMap([]);
    }

    private static function mapFile(): string
    {
        // Use a project-relative path so the main process and the mock server
        // subprocess both resolve to the identical absolute path on Windows,
        // avoiding sys_get_temp_dir() short-form / long-form divergence.
        return __DIR__ . '/mock_responses.json';
    }

    private static function loadMap(): array
    {
        $f = self::mapFile();
        return file_exists($f) ? (json_decode(file_get_contents($f), true) ?: []) : [];
    }

    private static function saveMap(array $map): void
    {
        file_put_contents(self::mapFile(), json_encode($map), LOCK_EX);
    }
}
