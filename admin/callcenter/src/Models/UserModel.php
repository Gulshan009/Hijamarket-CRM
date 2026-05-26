<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\DB;

/**
 * Wraps LoginDetails + UserDetails tables.
 * Passwords: supports plaintext (legacy) and bcrypt (new).
 * On successful plaintext login, transparently upgrades to bcrypt.
 */
final class UserModel
{
    /** Authenticate by userId + plaintext/bcrypt password. Returns user row or null. */
    public static function authenticate(string $userId, string $password, string $companyId): ?array
    {
        $user = DB::fetchOne(
            "SELECT ld.*, ud.Mobile, ud.Email, ud.Designation, ud.Department,
                    ud.Permission, ud.City, ud.Country, ud.State
             FROM LoginDetails ld
             LEFT JOIN UserDetails ud ON ud.UserID = ld.UserID AND ud.CompanyID = ld.CompanyID
             WHERE ld.UserID = ? AND ld.CompanyID = ? LIMIT 1",
            [strtolower($userId), $companyId]
        );

        if (!$user) return null;

        $storedPw = $user['UserPassword'] ?? '';

        // Bcrypt path
        if (str_starts_with($storedPw, '$2y$')) {
            if (!password_verify($password, $storedPw)) return null;
        } else {
            // Legacy plaintext
            if ($password !== $storedPw) return null;
            // Silently upgrade to bcrypt
            self::upgradePassword($userId, $companyId, $password);
        }

        return (int) $user['UserStatus'] === 1 ? $user : null;
    }

    /** List users for a company with optional filters. */
    public static function list(string $companyId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $where = ['ld.CompanyID = ?'];
        $params = [$companyId];

        if (!empty($filters['status'])) {
            $where[] = 'ld.UserStatus = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(ld.FullName LIKE ? OR ld.UserID LIKE ?)';
            $s = '%' . $filters['search'] . '%';
            $params[] = $s; $params[] = $s;
        }
        if (!empty($filters['designation'])) {
            $where[] = 'ld.Designation = ?';
            $params[] = $filters['designation'];
        }

        $sql = "SELECT ld.UserID, ld.FullName, ld.Designation, ld.Departments,
                       ld.UserStatus, ld.LastLogin, ld.AddStamp,
                       ud.Mobile, ud.Email, ud.City, ud.Department, ud.Permission
                FROM LoginDetails ld
                LEFT JOIN UserDetails ud ON ud.UserID = ld.UserID AND ud.CompanyID = ld.CompanyID
                WHERE " . implode(' AND ', $where) . "
                ORDER BY ld.AddStamp DESC";

        [$rows, $total] = DB::paginate($sql, $params, $page, $perPage);
        return compact('rows', 'total');
    }

    public static function findById(string $userId, string $companyId): ?array
    {
        return DB::fetchOne(
            "SELECT ld.UserID, ld.FullName, ld.Designation, ld.Departments,
                    ld.UserStatus, ld.LastLogin, ld.CompanyID, ld.CompanyName,
                    ud.Mobile, ud.Email, ud.City, ud.Country, ud.State,
                    ud.Department, ud.Permission, ud.Designation AS UDDesignation
             FROM LoginDetails ld
             LEFT JOIN UserDetails ud ON ud.UserID = ld.UserID AND ud.CompanyID = ld.CompanyID
             WHERE ld.UserID = ? AND ld.CompanyID = ? LIMIT 1",
            [$userId, $companyId]
        );
    }

    public static function create(string $companyId, string $companyName, array $data): string
    {
        $userId = strtolower($data['user_id']);
        $hash   = password_hash($data['password'], PASSWORD_BCRYPT);
        $stamp  = date('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            DB::execute(
                "INSERT INTO LoginDetails
                 (AddStamp, CompanyID, CompanyName, CompanyStatus, UserID, UserPassword,
                  UserStatus, FullName, Designation, Departments)
                 VALUES (?, ?, ?, '1', ?, ?, 1, ?, ?, ?)",
                [$stamp, $companyId, $companyName, $userId, $hash,
                 $data['name'], $data['designation'] ?? 'Caller', $data['departments'] ?? '']
            );

            DB::execute(
                "INSERT INTO UserDetails
                 (AddStamp, CompanyID, CompanyName, UserID, FullName, Mobile, Email, Designation, Department)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$stamp, $companyId, $companyName, $userId, $data['name'],
                 $data['mobile'] ?? '', $data['email'] ?? '',
                 $data['designation'] ?? 'Caller', $data['department'] ?? '']
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }

        return $userId;
    }

    public static function update(string $userId, string $companyId, array $data): bool
    {
        DB::beginTransaction();
        try {
            // LoginDetails fields
            $ldFields = [];
            $ldParams = [];
            if (isset($data['name']))        { $ldFields[] = 'FullName = ?';    $ldParams[] = $data['name']; }
            if (isset($data['designation'])) { $ldFields[] = 'Designation = ?'; $ldParams[] = $data['designation']; }
            if (isset($data['status']))      { $ldFields[] = 'UserStatus = ?';  $ldParams[] = $data['status']; }
            if (isset($data['departments'])) { $ldFields[] = 'Departments = ?'; $ldParams[] = $data['departments']; }
            if (isset($data['password'])) {
                $ldFields[] = 'UserPassword = ?';
                $ldParams[] = password_hash($data['password'], PASSWORD_BCRYPT);
            }
            if ($ldFields) {
                $ldParams[] = $userId; $ldParams[] = $companyId;
                DB::execute(
                    "UPDATE LoginDetails SET " . implode(', ', $ldFields) . " WHERE UserID = ? AND CompanyID = ?",
                    $ldParams
                );
            }

            // UserDetails fields
            $udFields = [];
            $udParams = [];
            if (isset($data['mobile']))     { $udFields[] = 'Mobile = ?';      $udParams[] = $data['mobile']; }
            if (isset($data['email']))      { $udFields[] = 'Email = ?';       $udParams[] = $data['email']; }
            if (isset($data['department'])) { $udFields[] = 'Department = ?';  $udParams[] = $data['department']; }
            if ($udFields) {
                $udParams[] = $userId; $udParams[] = $companyId;
                DB::execute(
                    "UPDATE UserDetails SET " . implode(', ', $udFields) . " WHERE UserID = ? AND CompanyID = ?",
                    $udParams
                );
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }

        return true;
    }

    public static function delete(string $userId, string $companyId): bool
    {
        DB::execute("DELETE FROM LoginDetails WHERE UserID = ? AND CompanyID = ?", [$userId, $companyId]);
        DB::execute("DELETE FROM UserDetails  WHERE UserID = ? AND CompanyID = ?", [$userId, $companyId]);
        return true;
    }

    /** Work hours report for a user within a date range. */
    public static function workReport(string $userId, string $companyId, string $from, string $to): array
    {
        return DB::fetchAll(
            "SELECT WorkDate, lable, WorkDuration, LastWorkStamp
             FROM UserWorkhrs
             WHERE User_Id = ? AND Comp_Id = ? AND WorkDate BETWEEN ? AND ?
             ORDER BY WorkDate DESC",
            [$userId, $companyId, $from, $to]
        );
    }

    private static function upgradePassword(string $userId, string $companyId, string $plaintext): void
    {
        $hash = password_hash($plaintext, PASSWORD_BCRYPT);
        DB::execute(
            "UPDATE LoginDetails SET UserPassword = ? WHERE UserID = ? AND CompanyID = ?",
            [$hash, $userId, $companyId]
        );
    }
}
