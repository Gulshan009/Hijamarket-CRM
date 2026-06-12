using ClosedXML.Excel;
using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class ReportController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly AppDbContext _db;

    public ReportController(MT5ManagerService mt5, AppDbContext db)
    {
        _mt5 = mt5;
        _db = db;
    }

    /// <summary>Get comprehensive trading report for an account</summary>
    [HttpGet("{login}")]
    public IActionResult GetReport(ulong login, [FromQuery] int days = 30)
    {
        try
        {
            var account = _mt5.GetAccountInfo(login);
            var positions = new List<Models.PositionInfo>();
            try { positions = _mt5.GetPositions(login); } catch { }

            var deals = _mt5.GetDeals(login, days);
            var tradingDeals = deals.Where(d => d.Volume > 0).ToList();

            double totalProfit = tradingDeals.Sum(d => d.Profit);
            double totalCommission = tradingDeals.Sum(d => d.Commission);
            double totalSwap = tradingDeals.Sum(d => d.Swap);
            int profitable = tradingDeals.Count(d => d.Profit > 0);
            int losing = tradingDeals.Count(d => d.Profit < 0);

            double openProfit = positions.Sum(p => p.Profit);
            double openSwap = positions.Sum(p => p.Swap);

            // Symbols traded
            var symbolsTraded = tradingDeals
                .Where(d => !string.IsNullOrEmpty(d.Symbol))
                .GroupBy(d => d.Symbol)
                .Select(g => new
                {
                    symbol = g.Key,
                    trades = g.Count(),
                    volume = Math.Round(g.Sum(d => d.Volume), 2),
                    profit = Math.Round(g.Sum(d => d.Profit), 2)
                })
                .OrderByDescending(s => s.trades)
                .ToList();

            // Daily P&L
            var dailyPnL = tradingDeals
                .GroupBy(d => d.Time.Date)
                .Select(g => new
                {
                    date = g.Key.ToString("yyyy-MM-dd"),
                    trades = g.Count(),
                    profit = Math.Round(g.Sum(d => d.Profit), 2)
                })
                .OrderBy(d => d.date)
                .ToList();

            return Ok(new
            {
                account = new
                {
                    login = account.Login,
                    name = account.Name,
                    group = account.Group,
                    balance = account.Balance,
                    equity = account.Equity,
                    margin = account.Margin,
                    marginFree = account.MarginFree,
                    credit = account.Credit,
                    leverage = account.Leverage,
                    currency = account.Currency
                },
                openPositions = new
                {
                    count = positions.Count,
                    unrealizedProfit = Math.Round(openProfit, 2),
                    unrealizedSwap = Math.Round(openSwap, 2)
                },
                closedTrades = new
                {
                    period = $"Last {days} days",
                    totalTrades = tradingDeals.Count,
                    profitableTrades = profitable,
                    losingTrades = losing,
                    winRate = tradingDeals.Count > 0 ? Math.Round((double)profitable / tradingDeals.Count * 100, 2) : 0,
                    grossProfit = Math.Round(tradingDeals.Where(d => d.Profit > 0).Sum(d => d.Profit), 2),
                    grossLoss = Math.Round(tradingDeals.Where(d => d.Profit < 0).Sum(d => d.Profit), 2),
                    totalProfit = Math.Round(totalProfit, 2),
                    totalCommission = Math.Round(totalCommission, 2),
                    totalSwap = Math.Round(totalSwap, 2),
                    netProfit = Math.Round(totalProfit + totalCommission + totalSwap, 2),
                    averageProfit = tradingDeals.Count > 0 ? Math.Round(totalProfit / tradingDeals.Count, 2) : 0,
                    largestWin = tradingDeals.Count > 0 ? Math.Round(tradingDeals.Max(d => d.Profit), 2) : 0,
                    largestLoss = tradingDeals.Count > 0 ? Math.Round(tradingDeals.Min(d => d.Profit), 2) : 0
                },
                symbolBreakdown = symbolsTraded,
                dailyPerformance = dailyPnL,
                generatedAt = DateTime.UtcNow
            });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get a paginated page of historical (completed/cancelled) orders for an account</summary>
    [HttpGet("{login}/history")]
    public IActionResult GetHistoryPaged(ulong login, [FromQuery] string? from = null, [FromQuery] string? to = null,
        [FromQuery] int page = 1, [FromQuery] int pageSize = 50)
    {
        try
        {
            var dtTo = to != null && DateTime.TryParse(to, out var t) ? t : DateTime.UtcNow;
            var dtFrom = from != null && DateTime.TryParse(from, out var f) ? f : dtTo.AddDays(-30);

            var fromUnix = new DateTimeOffset(DateTime.SpecifyKind(dtFrom, DateTimeKind.Utc)).ToUnixTimeSeconds();
            var toUnix = new DateTimeOffset(DateTime.SpecifyKind(dtTo, DateTimeKind.Utc)).ToUnixTimeSeconds();

            var (total, items) = _mt5.GetHistoryPaged(login, fromUnix, toUnix, page, pageSize);
            return Ok(new { login, from = dtFrom, to = dtTo, page, pageSize, total, items });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Look up the result of a previously submitted dealer request by its request ID</summary>
    [HttpGet("dealer/request/{id}")]
    public IActionResult GetDealerRequestResult(uint id)
    {
        try
        {
            return Ok(_mt5.GetDealerRequestResult(id));
        }
        catch (NotSupportedException ex)
        {
            return StatusCode(501, new { error = ex.Message });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get server time</summary>
    [HttpGet("server-time")]
    public IActionResult GetServerTime()
    {
        try
        {
            var serverTime = _mt5.ServerTime();
            return Ok(new
            {
                serverTime,
                localTime = DateTime.Now,
                utcTime = DateTime.UtcNow
            });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>
    /// Export a filtered XLSX report covering selected fee / trading sheets
    /// within the specified date range (inclusive).
    /// GET /api/report/export/xlsx?from=2024-01-01&amp;to=2024-12-31&amp;sheets=perf,instant,profit,admin,copy,balance
    /// Omit 'sheets' to include all. Available keys: perf, instant, profit, admin, copy, balance
    /// Returns application/vnd.openxmlformats-officedocument.spreadsheetml.sheet
    /// </summary>
    [HttpGet("export/xlsx")]
    public async Task<IActionResult> ExportXlsx(
        [FromQuery] string? from   = null,
        [FromQuery] string? to     = null,
        [FromQuery] string? sheets = null)
    {
        try
        {
            // ── Date range ─────────────────────────────────────────────────
            var fromDate = from != null && DateTime.TryParse(from, out var fd)
                ? fd.Date
                : DateTime.UtcNow.AddMonths(-1).Date;
            var toDate = to != null && DateTime.TryParse(to, out var td)
                ? td.Date.AddDays(1).AddSeconds(-1)   // end-of-day inclusive
                : DateTime.UtcNow.Date.AddDays(1).AddSeconds(-1);

            // ── Sheet filter ────────────────────────────────────────────────
            // If 'sheets' is omitted, include everything.
            var requested = string.IsNullOrWhiteSpace(sheets)
                ? new HashSet<string> { "perf", "instant", "profit", "admin", "copy", "balance" }
                : sheets.Split(',', StringSplitOptions.RemoveEmptyEntries)
                         .Select(s => s.Trim().ToLowerInvariant())
                         .ToHashSet();

            bool want(string key) => requested.Contains(key);

            string fileName = $"CopierReport_{fromDate:yyyyMMdd}_{toDate:yyyyMMdd}.xlsx";

            // ── Fetch only requested data (parallel where applicable) ───────
            var tasks = new List<Task>();

            Task<List<PerformanceFeeLog>>?  perfLogsTask    = null;
            Task<List<InstantFeeLog>>?      instantLogsTask = null;
            Task<List<ProfitFeeDeduction>>? profitDeductTask = null;
            Task<List<AdminFeeLog>>?        adminFeeTask    = null;
            Task<List<CopyTradeLog>>?       copyLogsTask    = null;
            Task<List<BalanceOpLog>>?       balanceLogsTask = null;

            if (want("perf"))
            {
                perfLogsTask = _db.PerformanceFeeLogs
                    .Where(x => x.ProcessedAt >= fromDate && x.ProcessedAt <= toDate)
                    .OrderBy(x => x.ProcessedAt).AsNoTracking().ToListAsync();
                tasks.Add(perfLogsTask);
            }
            if (want("instant"))
            {
                instantLogsTask = _db.InstantFeeLogs
                    .Where(x => x.ProcessedAt >= fromDate && x.ProcessedAt <= toDate)
                    .OrderBy(x => x.ProcessedAt).AsNoTracking().ToListAsync();
                tasks.Add(instantLogsTask);
            }
            if (want("profit"))
            {
                profitDeductTask = _db.ProfitFeeDeductions
                    .Where(x => x.DeductedAt >= fromDate && x.DeductedAt <= toDate)
                    .OrderBy(x => x.DeductedAt).AsNoTracking().ToListAsync();
                tasks.Add(profitDeductTask);
            }
            if (want("admin"))
            {
                adminFeeTask = _db.AdminFeeLogs
                    .Where(x => x.ProcessedAt >= fromDate && x.ProcessedAt <= toDate)
                    .OrderBy(x => x.ProcessedAt).AsNoTracking().ToListAsync();
                tasks.Add(adminFeeTask);
            }
            if (want("copy"))
            {
                copyLogsTask = _db.CopyTradeLogs
                    .Where(x => x.Timestamp >= fromDate && x.Timestamp <= toDate)
                    .OrderBy(x => x.Timestamp).AsNoTracking().ToListAsync();
                tasks.Add(copyLogsTask);
            }
            if (want("balance"))
            {
                balanceLogsTask = _db.BalanceOpLogs
                    .Where(x => x.CreatedAt >= fromDate && x.CreatedAt <= toDate)
                    .OrderBy(x => x.CreatedAt).AsNoTracking().ToListAsync();
                tasks.Add(balanceLogsTask);
            }

            if (tasks.Count == 0)
                return BadRequest(new { error = "No valid sheet keys specified. Use: perf, instant, profit, admin, copy, balance" });

            await Task.WhenAll(tasks);

            var perfLogs     = perfLogsTask    != null ? await perfLogsTask    : [];
            var instantLogs  = instantLogsTask != null ? await instantLogsTask : [];
            var profitDeduct = profitDeductTask != null ? await profitDeductTask : [];
            var adminFees    = adminFeeTask    != null ? await adminFeeTask    : [];
            var copyLogs     = copyLogsTask    != null ? await copyLogsTask    : [];
            var balanceLogs  = balanceLogsTask != null ? await balanceLogsTask : [];

            // ── Build workbook ──────────────────────────────────────────────
            using var wb = new XLWorkbook();

            // ── Sheet 1: Performance Fees ───────────────────────────────────
            if (want("perf"))
            {
                var ws = wb.Worksheets.Add("Performance Fees");
                string[] headers = ["Date", "Master Login", "Follower Login", "Fee %",
                                    "Period Start", "Period End", "Follower Profit ($)",
                                    "Fee Amount ($)", "Master Deal ID", "Follower Deal ID",
                                    "Status", "Notes"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in perfLogs)
                {
                    ws.Cell(row, 1).Value  = l.ProcessedAt.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.MasterLogin;
                    ws.Cell(row, 3).Value  = l.FollowerLogin > 0 ? (double)l.FollowerLogin : 0;
                    ws.Cell(row, 4).Value  = l.FeePercent;
                    ws.Cell(row, 5).Value  = l.PeriodStart.ToString("yyyy-MM-dd");
                    ws.Cell(row, 6).Value  = l.PeriodEnd.ToString("yyyy-MM-dd");
                    ws.Cell(row, 7).Value  = Math.Round(l.FollowerProfit, 2);
                    ws.Cell(row, 8).Value  = Math.Round(l.FeeAmount, 2);
                    ws.Cell(row, 9).Value  = (double)l.MasterDealId;
                    ws.Cell(row, 10).Value = (double)l.FollowerDealId;
                    ws.Cell(row, 11).Value = l.Status;
                    ws.Cell(row, 12).Value = l.Notes ?? "";
                    row++;
                }
                AddTotalsRow(ws, row, new[]{ 7, 8 });
                ws.Columns().AdjustToContents();
            }

            // ── Sheet 2: Instant Fees ───────────────────────────────────────
            if (want("instant"))
            {
                var ws = wb.Worksheets.Add("Instant Fees");
                string[] headers = ["Date", "Master Login", "Follower Login", "Symbol",
                                    "Fee %", "Trade Profit ($)", "Fee Amount ($)",
                                    "Follower Ticket", "Master Deal ID", "Follower Deal ID",
                                    "Status", "Notes"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in instantLogs)
                {
                    ws.Cell(row, 1).Value  = l.ProcessedAt.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.MasterLogin;
                    ws.Cell(row, 3).Value  = (double)l.FollowerLogin;
                    ws.Cell(row, 4).Value  = l.Symbol;
                    ws.Cell(row, 5).Value  = l.FeePercent;
                    ws.Cell(row, 6).Value  = Math.Round(l.CloseProfit, 2);
                    ws.Cell(row, 7).Value  = Math.Round(l.FeeAmount, 2);
                    ws.Cell(row, 8).Value  = (double)l.FollowerTicket;
                    ws.Cell(row, 9).Value  = (double)l.MasterDepositDealId;
                    ws.Cell(row, 10).Value = (double)l.FollowerWithdrawDealId;
                    ws.Cell(row, 11).Value = l.Status;
                    ws.Cell(row, 12).Value = l.Notes ?? "";
                    row++;
                }
                AddTotalsRow(ws, row, new[]{ 6, 7 });
                ws.Columns().AdjustToContents();
            }

            // ── Sheet 3: Profit Fee Deductions ──────────────────────────────
            if (want("profit"))
            {
                var ws = wb.Worksheets.Add("Profit Fee Deductions");
                string[] headers = ["Date", "Login", "Name", "Group", "Period From", "Period To",
                                    "Trading Profit ($)", "Fee %", "Fee Amount ($)",
                                    "Deal ID", "Comment", "Status", "Notes"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in profitDeduct)
                {
                    ws.Cell(row, 1).Value  = l.DeductedAt.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.Login;
                    ws.Cell(row, 3).Value  = l.Name;
                    ws.Cell(row, 4).Value  = l.Group;
                    ws.Cell(row, 5).Value  = l.PeriodFrom.ToString("yyyy-MM-dd");
                    ws.Cell(row, 6).Value  = l.PeriodTo.ToString("yyyy-MM-dd");
                    ws.Cell(row, 7).Value  = Math.Round(l.TradingProfit, 2);
                    ws.Cell(row, 8).Value  = l.FeePercent;
                    ws.Cell(row, 9).Value  = Math.Round(l.FeeAmount, 2);
                    ws.Cell(row, 10).Value = (double)l.DealId;
                    ws.Cell(row, 11).Value = l.Comment;
                    ws.Cell(row, 12).Value = l.Status;
                    ws.Cell(row, 13).Value = l.Notes ?? "";
                    row++;
                }
                AddTotalsRow(ws, row, new[]{ 7, 9 });
                ws.Columns().AdjustToContents();
            }

            // ── Sheet 4: Admin Fee Settlements ──────────────────────────────
            if (want("admin"))
            {
                var ws = wb.Worksheets.Add("Admin Fee Settlements");
                string[] headers = ["Date", "Master Login", "Admin Account", "Fee %",
                                    "Master Accumulated ($)", "Fee Amount ($)",
                                    "Period Start", "Period End",
                                    "Master Withdraw Deal", "Admin Deposit Deal",
                                    "Status", "Notes"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in adminFees)
                {
                    ws.Cell(row, 1).Value  = l.ProcessedAt.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.MasterLogin;
                    ws.Cell(row, 3).Value  = (double)l.AdminAccountLogin;
                    ws.Cell(row, 4).Value  = l.FeePercent;
                    ws.Cell(row, 5).Value  = Math.Round(l.MasterAccumulatedProfit, 2);
                    ws.Cell(row, 6).Value  = Math.Round(l.FeeAmount, 2);
                    ws.Cell(row, 7).Value  = l.PeriodStart.ToString("yyyy-MM-dd");
                    ws.Cell(row, 8).Value  = l.PeriodEnd.ToString("yyyy-MM-dd");
                    ws.Cell(row, 9).Value  = (double)l.MasterWithdrawDealId;
                    ws.Cell(row, 10).Value = (double)l.AdminDepositDealId;
                    ws.Cell(row, 11).Value = l.Status;
                    ws.Cell(row, 12).Value = l.Notes ?? "";
                    row++;
                }
                AddTotalsRow(ws, row, new[]{ 5, 6 });
                ws.Columns().AdjustToContents();
            }

            // ── Sheet 5: Copy Trade Logs ─────────────────────────────────────
            if (want("copy"))
            {
                var ws = wb.Worksheets.Add("Copy Trade Logs");
                string[] headers = ["Date", "Master Login", "Follower Login", "Symbol",
                                    "Action", "Master Volume", "Follower Volume",
                                    "Price", "Master Ticket", "Follower Deal ID",
                                    "Success", "Error"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in copyLogs)
                {
                    ws.Cell(row, 1).Value  = l.Timestamp.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.MasterLogin;
                    ws.Cell(row, 3).Value  = (double)l.FollowerLogin;
                    ws.Cell(row, 4).Value  = l.Symbol;
                    ws.Cell(row, 5).Value  = l.Action;
                    ws.Cell(row, 6).Value  = l.MasterVolume;
                    ws.Cell(row, 7).Value  = l.FollowerVolume;
                    ws.Cell(row, 8).Value  = l.Price;
                    ws.Cell(row, 9).Value  = (double)l.MasterTicket;
                    ws.Cell(row, 10).Value = (double)l.FollowerDealId;
                    ws.Cell(row, 11).Value = l.Success ? "Yes" : "No";
                    ws.Cell(row, 12).Value = l.ErrorMessage ?? "";
                    row++;
                }
                ws.Columns().AdjustToContents();
            }

            // ── Sheet 6: Balance Operations ──────────────────────────────────
            if (want("balance"))
            {
                var ws = wb.Worksheets.Add("Balance Operations");
                string[] headers = ["Date", "Login", "Operation Type", "Amount ($)",
                                    "Deal ID", "Comment", "From Login", "To Login",
                                    "Status", "Error"];
                WriteHeaders(ws, headers);
                int row = 2;
                foreach (var l in balanceLogs)
                {
                    ws.Cell(row, 1).Value  = l.CreatedAt.ToString("yyyy-MM-dd HH:mm");
                    ws.Cell(row, 2).Value  = (double)l.Login;
                    ws.Cell(row, 3).Value  = l.OperationType;
                    ws.Cell(row, 4).Value  = Math.Round(l.Amount, 2);
                    ws.Cell(row, 5).Value  = (double)l.DealId;
                    ws.Cell(row, 6).Value  = l.Comment ?? "";
                    ws.Cell(row, 7).Value  = l.FromLoginRef ?? "";
                    ws.Cell(row, 8).Value  = l.ToLoginRef ?? "";
                    ws.Cell(row, 9).Value  = l.Status;
                    ws.Cell(row, 10).Value = l.ErrorMessage ?? "";
                    row++;
                }
                AddTotalsRow(ws, row, new[]{ 4 });
                ws.Columns().AdjustToContents();
            }

            // ── Serialize and return ────────────────────────────────────────
            using var ms = new MemoryStream();
            wb.SaveAs(ms);
            return File(ms.ToArray(),
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
                fileName);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private static void WriteHeaders(IXLWorksheet ws, string[] headers)
    {
        for (int i = 0; i < headers.Length; i++)
        {
            var cell = ws.Cell(1, i + 1);
            cell.Value = headers[i];
            cell.Style.Font.Bold = true;
            cell.Style.Fill.BackgroundColor = XLColor.FromHtml("#1e3a5f");
            cell.Style.Font.FontColor = XLColor.White;
            cell.Style.Alignment.Horizontal = XLAlignmentHorizontalValues.Center;
        }
        ws.Row(1).Height = 18;
    }

    private static void AddTotalsRow(IXLWorksheet ws, int row, int[] amountCols)
    {
        if (row <= 2) return;  // no data
        ws.Cell(row, 1).Value = "TOTAL";
        ws.Cell(row, 1).Style.Font.Bold = true;
        foreach (var col in amountCols)
        {
            var cell = ws.Cell(row, col);
            cell.FormulaA1 = $"=SUM({ws.Cell(2, col).Address}:{ws.Cell(row - 1, col).Address})";
            cell.Style.Font.Bold = true;
            cell.Style.Fill.BackgroundColor = XLColor.FromHtml("#dbeafe");
            cell.Style.NumberFormat.Format = "#,##0.00";
        }
    }
}
