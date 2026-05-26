<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * PDO singleton — thread-safe, prepared-statement-only.
 * Never use raw string interpolation for SQL. Use ? or :named placeholders.
 */
final class DB
{
    private static ?PDO $instance = null;

    private function __construct() {}
    private function __clone() {}

    public static function instance(): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $cfg = require dirname(__DIR__, 2) . '/config/config.php';
        $c   = $cfg['db'];

        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset={$c['charset']}";
        self::$instance = new PDO($dsn, $c['user'], $c['pass'], $c['options']);

        return self::$instance;
    }

    /** Execute a query and return the PDOStatement. */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::instance()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** Fetch a single row as associative array or null. */
    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** Fetch all rows as array of associative arrays. */
    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    /** Fetch a single scalar value. */
    public static function scalar(string $sql, array $params = []): mixed
    {
        return self::query($sql, $params)->fetchColumn();
    }

    /** Execute INSERT, UPDATE, DELETE — returns affected row count. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::query($sql, $params)->rowCount();
    }

    /** INSERT a row and return the last insert ID. */
    public static function insert(string $table, array $data): string
    {
        $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($data)));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        self::query("INSERT INTO `$table` ($cols) VALUES ($placeholders)", array_values($data));
        return self::instance()->lastInsertId();
    }

    /** UPDATE rows matching $where conditions. Returns affected count. */
    public static function update(string $table, array $data, array $where): int
    {
        $set   = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($data)));
        $cond  = implode(' AND ', array_map(fn($k) => "`$k` = ?", array_keys($where)));
        $params = [...array_values($data), ...array_values($where)];
        return self::execute("UPDATE `$table` SET $set WHERE $cond", $params);
    }

    /** Paginate a query — returns [rows, total_count]. */
    public static function paginate(string $sql, array $params, int $page, int $perPage): array
    {
        $countSql = "SELECT COUNT(*) FROM ($sql) AS _count_query";
        $total    = (int) self::scalar($countSql, $params);

        $offset = ($page - 1) * $perPage;
        $rows   = self::fetchAll("$sql LIMIT ? OFFSET ?", [...$params, $perPage, $offset]);

        return [$rows, $total];
    }

    public static function beginTransaction(): void  { self::instance()->beginTransaction(); }
    public static function commit(): void            { self::instance()->commit(); }
    public static function rollback(): void          { self::instance()->rollBack(); }
}
