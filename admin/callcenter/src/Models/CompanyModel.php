<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\DB;

final class CompanyModel
{
    public static function list(int $page = 1, int $perPage = 25, array $filters = []): array
    {
        $where  = ['1=1'];
        $params = [];

        if (isset($filters['status'])) {
            $where[] = 'CompanyStatus = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(CompanyName LIKE ? OR CompanyID LIKE ?)';
            $s = '%' . $filters['search'] . '%';
            $params[] = $s; $params[] = $s;
        }

        $sql = "SELECT Table_id, AddStamp, CompanyID, CompanyName, CompanyStatus,
                       Mobile, Email, Website, City, State, Country
                FROM CompaniesDetails
                WHERE " . implode(' AND ', $where) . "
                ORDER BY AddStamp DESC";

        [$rows, $total] = DB::paginate($sql, $params, $page, $perPage);
        return compact('rows', 'total');
    }

    public static function findById(string $companyId): ?array
    {
        return DB::fetchOne(
            "SELECT * FROM CompaniesDetails WHERE CompanyID = ? LIMIT 1",
            [$companyId]
        );
    }

    public static function create(array $data, string $createdBy): string
    {
        $stamp     = date('Y-m-d H:i:s');
        $companyId = strtoupper($data['company_id']);

        DB::execute(
            "INSERT INTO CompaniesDetails
             (AddStamp, CompanyID, CompanyName, CompanyStatus, FullAddress,
              Mobile, Email, Website, Country, State, City, Pincode, LastUpdateBy, LastUpdateStamp)
             VALUES (?, ?, ?, '1', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $stamp, $companyId, $data['name'], $data['address'] ?? '',
                $data['mobile'] ?? '', $data['email'] ?? '', $data['website'] ?? '',
                $data['country'] ?? '', $data['state'] ?? '', $data['city'] ?? '',
                $data['pincode'] ?? '', $createdBy, $stamp,
            ]
        );

        return $companyId;
    }

    public static function update(string $companyId, array $data, string $updatedBy): bool
    {
        $map = [
            'name'    => 'CompanyName', 'address' => 'FullAddress',
            'mobile'  => 'Mobile',      'email'   => 'Email',
            'website' => 'Website',     'city'    => 'City',
            'state'   => 'State',       'country' => 'Country',
            'pincode' => 'Pincode',     'status'  => 'CompanyStatus',
        ];

        $fields = [];
        $params = [];
        foreach ($data as $k => $v) {
            if (isset($map[$k])) {
                $fields[] = "{$map[$k]} = ?";
                $params[] = $v;
            }
        }

        if (empty($fields)) return false;

        $fields[] = 'LastUpdateBy = ?';    $params[] = $updatedBy;
        $fields[] = 'LastUpdateStamp = ?'; $params[] = date('Y-m-d H:i:s');
        $params[] = $companyId;

        DB::execute(
            "UPDATE CompaniesDetails SET " . implode(', ', $fields) . " WHERE CompanyID = ?",
            $params
        );

        return true;
    }

    public static function departments(string $companyId): array
    {
        return DB::fetchAll(
            "SELECT Table_id, Department, Responses FROM DepartmentsDetails WHERE CompanyID = ?",
            [$companyId]
        );
    }

    public static function responses(string $companyId, ?string $department = null): array
    {
        if ($department) {
            return DB::fetchAll(
                "SELECT * FROM ResponsesDetails WHERE CompanyID = ? AND Response IN
                 (SELECT TRIM(value) FROM JSON_TABLE(
                    CONCAT('[\"', REPLACE(Responses, ',', '\",\"'), '\"]'),
                    '$[*]' COLUMNS(value VARCHAR(200) PATH '$')) AS jt)
                 ORDER BY Response",
                [$companyId]
            );
        }
        return DB::fetchAll(
            "SELECT * FROM ResponsesDetails WHERE CompanyID = ? ORDER BY Response",
            [$companyId]
        );
    }
}
