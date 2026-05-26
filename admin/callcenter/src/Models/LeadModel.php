<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\DB;

/**
 * Wraps LeadsDataBase + LeadResponse tables.
 * All queries use prepared statements — no string interpolation.
 */
final class LeadModel
{
    public static function list(string $companyId, array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $where  = ['CompanyID = ?'];
        $params = [$companyId];

        if (!empty($filters['response'])) {
            $where[] = 'LastResponse = ?';
            $params[] = $filters['response'];
        }
        if (!empty($filters['department'])) {
            $where[] = 'LastDepartment = ?';
            $params[] = $filters['department'];
        }
        if (!empty($filters['issued_to'])) {
            $where[] = 'IssuedUser = ?';
            $params[] = $filters['issued_to'];
        }
        if (!empty($filters['search'])) {
            $s = '%' . $filters['search'] . '%';
            $where[] = '(FullName LIKE ? OR Mobile LIKE ? OR Email LIKE ?)';
            $params[] = $s; $params[] = $s; $params[] = $s;
        }
        if (!empty($filters['city'])) {
            $where[] = 'City = ?';
            $params[] = $filters['city'];
        }
        if (!empty($filters['data_code'])) {
            $where[] = 'DataCode = ?';
            $params[] = $filters['data_code'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'DATE(AddStamp) >= ?';
            $params[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'DATE(AddStamp) <= ?';
            $params[] = $filters['date_to'];
        }

        $orderField = in_array($filters['sort'] ?? '', ['AddStamp', 'LastUpdateStamp', 'RespCount'], true)
            ? $filters['sort']
            : 'AddStamp';
        $orderDir = ($filters['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

        $sql = "SELECT Table_id, AddStamp, FullName, Mobile, AltMobile, Email,
                       Profile, Experience, City, Locality, Qualification, Departments,
                       DataCode, GRepeateCount, CRepeateCount,
                       IssuedID, IssueStamp, IssuedUser,
                       LastDepartment, LastResponse, LastIntDate, LastRemark,
                       LastCallDuration, RespStamp, RespCount, LastUpdateStamp, LastUpdateBy
                FROM LeadsDataBase
                WHERE " . implode(' AND ', $where) . "
                ORDER BY $orderField $orderDir";

        [$rows, $total] = DB::paginate($sql, $params, $page, $perPage);
        return compact('rows', 'total');
    }

    public static function findById(int $id, string $companyId): ?array
    {
        return DB::fetchOne(
            "SELECT * FROM LeadsDataBase WHERE Table_id = ? AND CompanyID = ? LIMIT 1",
            [$id, $companyId]
        );
    }

    public static function create(string $companyId, string $companyName, string $addedBy, array $data): int
    {
        $stamp = date('Y-m-d H:i:s');
        $mobile = $data['mobile'];

        // Check duplicate within company
        $existing = DB::fetchOne(
            "SELECT Table_id, GRepeateCount, CRepeateCount FROM LeadsDataBase WHERE CompanyID = ? AND Mobile = ? LIMIT 1",
            [$companyId, $mobile]
        );

        // Global duplicate count
        $globalCount = (int) DB::scalar(
            "SELECT COUNT(*) FROM LeadsDataBase WHERE Mobile = ?",
            [$mobile]
        );

        DB::execute(
            "INSERT INTO LeadsDataBase
             (AddStamp, CompanyID, CompanyName, AddedBy, FullName, Mobile, AltMobile, Email,
              Profile, Experience, City, Locality, Qualification, Departments, DataCode,
              GRepeateCount, CRepeateCount, LastResponse, LastUpdateBy, LastUpdateStamp)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'NA', ?, ?)",
            [
                $stamp, $companyId, $companyName, $addedBy,
                $data['full_name'], $mobile, $data['alt_mobile'] ?? '',
                $data['email'] ?? '', $data['profile'] ?? '',
                $data['experience'] ?? '', $data['city'] ?? '',
                $data['locality'] ?? '', $data['qualification'] ?? '',
                $data['departments'] ?? '', $data['data_code'] ?? '',
                $globalCount, $existing ? $existing['CRepeateCount'] + 1 : 0,
                $addedBy, $stamp,
            ]
        );

        return (int) DB::scalar("SELECT LAST_INSERT_ID()");
    }

    public static function bulkCreate(string $companyId, string $companyName, string $addedBy, array $leads): array
    {
        $created = 0;
        $skipped = 0;
        DB::beginTransaction();
        try {
            foreach ($leads as $lead) {
                try {
                    self::create($companyId, $companyName, $addedBy, $lead);
                    $created++;
                } catch (\Throwable) {
                    $skipped++;
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }
        return compact('created', 'skipped');
    }

    public static function update(int $id, string $companyId, array $data, string $updatedBy): bool
    {
        $allowed = ['FullName', 'Mobile', 'AltMobile', 'Email', 'Profile',
                    'Experience', 'City', 'Locality', 'Qualification', 'Departments'];

        $fields = [];
        $params = [];
        foreach ($data as $k => $v) {
            if (in_array($k, $allowed, true)) {
                $fields[] = "$k = ?";
                $params[] = $v;
            }
        }

        if (empty($fields)) return false;

        $fields[] = 'LastUpdateBy = ?';    $params[] = $updatedBy;
        $fields[] = 'LastUpdateStamp = ?'; $params[] = date('Y-m-d H:i:s');
        $params[] = $id;
        $params[] = $companyId;

        DB::execute(
            "UPDATE LeadsDataBase SET " . implode(', ', $fields) . " WHERE Table_id = ? AND CompanyID = ?",
            $params
        );

        return true;
    }

    public static function delete(int $id, string $companyId): bool
    {
        $affected = DB::execute(
            "DELETE FROM LeadsDataBase WHERE Table_id = ? AND CompanyID = ?",
            [$id, $companyId]
        );
        return $affected > 0;
    }

    /**
     * Issue (assign) the next available lead to a caller.
     * Leads eligible: IssuedID = 'NA' (free) OR IssueStamp older than 24h (timed out).
     */
    public static function issue(string $companyId, string $userId, string $department): ?array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-24 hours'));
        $stamp  = date('Y-m-d H:i:s');
        $issueId = uniqid('ISS_', true);

        DB::beginTransaction();
        try {
            // Grab a lock on one lead
            $lead = DB::fetchOne(
                "SELECT Table_id FROM LeadsDataBase
                 WHERE CompanyID = ?
                   AND (
                       (IssuedID = 'NA' OR IssuedID IS NULL)
                       OR IssueStamp < ?
                   )
                   AND LastResponse NOT IN ('DNC','Converted','Not Interested')
                   AND FIND_IN_SET(?, REPLACE(Departments, ' ', ''))
                 ORDER BY RAND()
                 LIMIT 1
                 FOR UPDATE",
                [$companyId, $cutoff, $department]
            );

            if (!$lead) {
                DB::rollback();
                return null;
            }

            DB::execute(
                "UPDATE LeadsDataBase
                 SET IssuedID = ?, IssueStamp = ?, IssuedUser = ?,
                     CallStartStamp = NULL, CallEndStamp = NULL
                 WHERE Table_id = ?",
                [$issueId, $stamp, $userId, $lead['Table_id']]
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }

        return self::findById((int) $lead['Table_id'], $companyId);
    }

    /** Caller submits a call response. Updates lead + inserts history row. */
    public static function respond(int $leadId, string $companyId, string $userId, array $data): bool
    {
        $stamp = date('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            DB::execute(
                "UPDATE LeadsDataBase
                 SET IssuedID = 'NA', IssuedUser = NULL, IssueStamp = NULL,
                     LastDepartment = ?, LastResponse = ?, LastIntDate = ?,
                     LastRemark = ?, LastCallDuration = ?, RespStamp = ?,
                     RespCount = RespCount + 1, LastUpdateBy = ?, LastUpdateStamp = ?,
                     CallStartStamp = ?, CallEndStamp = ?
                 WHERE Table_id = ? AND CompanyID = ?",
                [
                    $data['department'] ?? '', $data['response'], $data['int_date'] ?? null,
                    $data['remark'] ?? '', $data['call_duration'] ?? 0, $stamp,
                    $userId, $stamp,
                    $data['call_start'] ?? null, $data['call_end'] ?? null,
                    $leadId, $companyId,
                ]
            );

            DB::execute(
                "INSERT INTO LeadResponse
                 (AddStamp, CompanyID, LeadID, Userid, Department, Response, IntDate,
                  Remark, CallDuration, DataCode, RespCount, LastUpdateStamp, LastUpdateBy)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $stamp, $companyId, $leadId, $userId,
                    $data['department'] ?? '', $data['response'],
                    $data['int_date'] ?? null, $data['remark'] ?? '',
                    $data['call_duration'] ?? 0, $data['data_code'] ?? '',
                    DB::scalar("SELECT RespCount FROM LeadsDataBase WHERE Table_id = ?", [$leadId]),
                    $stamp, $userId,
                ]
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }

        return true;
    }

    public static function callHistory(int $leadId, string $companyId): array
    {
        return DB::fetchAll(
            "SELECT lr.*, ld.FullName AS CallerName
             FROM LeadResponse lr
             LEFT JOIN LoginDetails ld ON ld.UserID = lr.Userid AND ld.CompanyID = lr.CompanyID
             WHERE lr.LeadID = ? AND lr.CompanyID = ?
             ORDER BY lr.AddStamp DESC",
            [$leadId, $companyId]
        );
    }

    public static function callStart(int $leadId, string $companyId, string $userId): void
    {
        DB::execute(
            "UPDATE LeadsDataBase SET CallStartStamp = ? WHERE Table_id = ? AND CompanyID = ? AND IssuedUser = ?",
            [date('Y-m-d H:i:s'), $leadId, $companyId, $userId]
        );
    }

    public static function callEnd(int $leadId, string $companyId, string $userId): void
    {
        DB::execute(
            "UPDATE LeadsDataBase SET CallEndStamp = ? WHERE Table_id = ? AND CompanyID = ? AND IssuedUser = ?",
            [date('Y-m-d H:i:s'), $leadId, $companyId, $userId]
        );
    }
}
