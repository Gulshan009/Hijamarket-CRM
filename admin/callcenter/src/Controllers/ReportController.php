<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{DB, Request, Response};

final class ReportController
{
    /**
     * GET /api/v1/reports/dashboard
     * Returns real-time KPIs for the admin dashboard.
     */
    public function dashboard(Request $req): never
    {
        $compId = $req->user['CompanyID'];
        $today  = date('Y-m-d');
        $month  = date('Y-m-01');

        // Parallel-ish queries (MySQL executes them sequentially, but minimal round-trips)
        $totalLeads   = (int) DB::scalar("SELECT COUNT(*) FROM LeadsDataBase WHERE CompanyID = ?", [$compId]);
        $totalCallers = (int) DB::scalar(
            "SELECT COUNT(*) FROM LoginDetails WHERE CompanyID = ? AND UserStatus = 1", [$compId]
        );
        $todayCalls   = (int) DB::scalar(
            "SELECT COUNT(*) FROM LeadResponse WHERE CompanyID = ? AND DATE(AddStamp) = ?",
            [$compId, $today]
        );
        $monthCalls   = (int) DB::scalar(
            "SELECT COUNT(*) FROM LeadResponse WHERE CompanyID = ? AND AddStamp >= ?",
            [$compId, $month]
        );
        $freeleads    = (int) DB::scalar(
            "SELECT COUNT(*) FROM LeadsDataBase WHERE CompanyID = ? AND (IssuedID = 'NA' OR IssuedID IS NULL)",
            [$compId]
        );
        $issuedLeads  = (int) DB::scalar(
            "SELECT COUNT(*) FROM LeadsDataBase WHERE CompanyID = ? AND IssuedID NOT IN ('NA', '') AND IssuedID IS NOT NULL",
            [$compId]
        );

        // Response breakdown (top 10)
        $responseBreakdown = DB::fetchAll(
            "SELECT LastResponse AS response, COUNT(*) AS count
             FROM LeadsDataBase
             WHERE CompanyID = ?
             GROUP BY LastResponse
             ORDER BY count DESC
             LIMIT 10",
            [$compId]
        );

        // Daily call volume (last 14 days)
        $dailyVolume = DB::fetchAll(
            "SELECT DATE(AddStamp) AS date, COUNT(*) AS calls
             FROM LeadResponse
             WHERE CompanyID = ? AND AddStamp >= DATE_SUB(NOW(), INTERVAL 14 DAY)
             GROUP BY DATE(AddStamp)
             ORDER BY date ASC",
            [$compId]
        );

        // Today's active callers
        $activeCallers = DB::fetchAll(
            "SELECT lr.Userid AS user_id, ld.FullName AS name,
                    COUNT(*) AS calls_today
             FROM LeadResponse lr
             LEFT JOIN LoginDetails ld ON ld.UserID = lr.Userid AND ld.CompanyID = lr.CompanyID
             WHERE lr.CompanyID = ? AND DATE(lr.AddStamp) = ?
             GROUP BY lr.Userid, ld.FullName
             ORDER BY calls_today DESC
             LIMIT 10",
            [$compId, $today]
        );

        Response::success([
            'kpis' => [
                'total_leads'    => $totalLeads,
                'free_leads'     => $freeleads,
                'issued_leads'   => $issuedLeads,
                'total_callers'  => $totalCallers,
                'calls_today'    => $todayCalls,
                'calls_this_month' => $monthCalls,
            ],
            'response_breakdown' => $responseBreakdown,
            'daily_volume'       => $dailyVolume,
            'active_callers'     => $activeCallers,
        ]);
    }

    /**
     * GET /api/v1/reports/callers?from=YYYY-MM-DD&to=YYYY-MM-DD
     * Caller performance report.
     */
    public function callers(Request $req): never
    {
        $compId = $req->user['CompanyID'];
        $from   = $req->query('from', date('Y-m-01'));
        $to     = $req->query('to', date('Y-m-d'));

        $rows = DB::fetchAll(
            "SELECT lr.Userid AS user_id,
                    ld.FullName AS name,
                    ld.Designation AS designation,
                    COUNT(*) AS total_calls,
                    COUNT(DISTINCT lr.LeadID) AS unique_leads,
                    AVG(lr.CallDuration) AS avg_duration,
                    SUM(lr.CallDuration) AS total_duration,
                    SUM(CASE WHEN lr.Response = 'Converted' THEN 1 ELSE 0 END) AS conversions,
                    MIN(lr.AddStamp) AS first_call,
                    MAX(lr.AddStamp) AS last_call
             FROM LeadResponse lr
             LEFT JOIN LoginDetails ld ON ld.UserID = lr.Userid AND ld.CompanyID = lr.CompanyID
             WHERE lr.CompanyID = ? AND DATE(lr.AddStamp) BETWEEN ? AND ?
             GROUP BY lr.Userid, ld.FullName, ld.Designation
             ORDER BY total_calls DESC",
            [$compId, $from, $to]
        );

        Response::success(['rows' => $rows, 'from' => $from, 'to' => $to]);
    }

    /**
     * GET /api/v1/reports/leads?from=YYYY-MM-DD&to=YYYY-MM-DD&group=day|week|month
     * Lead pipeline and funnel stats.
     */
    public function leads(Request $req): never
    {
        $compId = $req->user['CompanyID'];
        $from   = $req->query('from', date('Y-m-01'));
        $to     = $req->query('to', date('Y-m-d'));

        $funnel = DB::fetchAll(
            "SELECT LastResponse AS stage, COUNT(*) AS count
             FROM LeadsDataBase
             WHERE CompanyID = ?
             GROUP BY LastResponse
             ORDER BY count DESC",
            [$compId]
        );

        $addedTrend = DB::fetchAll(
            "SELECT DATE(AddStamp) AS date, COUNT(*) AS added
             FROM LeadsDataBase
             WHERE CompanyID = ? AND DATE(AddStamp) BETWEEN ? AND ?
             GROUP BY DATE(AddStamp)
             ORDER BY date ASC",
            [$compId, $from, $to]
        );

        $deptBreakdown = DB::fetchAll(
            "SELECT LastDepartment AS department, COUNT(*) AS count,
                    SUM(CASE WHEN LastResponse = 'Converted' THEN 1 ELSE 0 END) AS conversions
             FROM LeadsDataBase
             WHERE CompanyID = ? AND LastDepartment IS NOT NULL AND LastDepartment != ''
             GROUP BY LastDepartment
             ORDER BY count DESC",
            [$compId]
        );

        Response::success([
            'funnel'         => $funnel,
            'added_trend'    => $addedTrend,
            'dept_breakdown' => $deptBreakdown,
            'from'           => $from,
            'to'             => $to,
        ]);
    }

    /**
     * GET /api/v1/reports/followups?date=YYYY-MM-DD
     * Leads with follow-up scheduled for a given date.
     */
    public function followups(Request $req): never
    {
        $compId = $req->user['CompanyID'];
        $date   = $req->query('date', date('Y-m-d'));

        [$rows, $total] = DB::paginate(
            "SELECT Table_id, FullName, Mobile, LastResponse, LastDepartment,
                    LastIntDate, IssuedUser, LastRemark
             FROM LeadsDataBase
             WHERE CompanyID = ? AND LastIntDate = ? AND LastResponse NOT IN ('DNC','Converted')
             ORDER BY FullName",
            [$compId, $date],
            $req->page(),
            $req->perPage()
        );

        Response::paginated($rows, $req->page(), $req->perPage(), $total);
    }
}
