using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Profit Fee Management — view group/account trading profit over custom
/// date ranges and perform fee deductions (withdrawals).
/// </summary>
[ApiController]
[Route("api/profitfee")]
public class ProfitFeeController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly AppDbContext _db;
    private readonly ILogger<ProfitFeeController> _log;

    public ProfitFeeController(MT5ManagerService mt5, AppDbContext db, ILogger<ProfitFeeController> log)
    {
        _mt5 = mt5;
        _db = db;
        _log = log;
    }

    // ─── Groups ─────────────────────────────────────────────

    /// <summary>List all MT5 groups</summary>
    [HttpGet("groups")]
    public IActionResult GetGroups()
    {
        try
        {
            var groups = _mt5.GetGroups();
            return Ok(new { count = groups.Count, groups });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Accounts with P&L ──────────────────────────────────

    /// <summary>
    /// Get all accounts in a group with their trading profit for a date range.
    /// </summary>
    [HttpGet("accounts")]
    public IActionResult GetAccountsByGroup(
        [FromQuery] string group,
        [FromQuery] string from,
        [FromQuery] string to)
    {
        try
        {
            if (string.IsNullOrWhiteSpace(group))
                return BadRequest(new { error = "group is required" });
            if (!DateTime.TryParse(from, out var fromDate))
                return BadRequest(new { error = "Invalid 'from' date. Use yyyy-MM-dd." });
            if (!DateTime.TryParse(to, out var toDate))
                return BadRequest(new { error = "Invalid 'to' date. Use yyyy-MM-dd." });

            long fromUnix = new DateTimeOffset(fromDate.ToUniversalTime()).ToUnixTimeSeconds();
            long toUnix = new DateTimeOffset(toDate.AddDays(1).ToUniversalTime()).ToUnixTimeSeconds();

            // Get all users in group with balances
            var users = _mt5.GetUsersByGroup(group);

            var accounts = new List<object>();
            foreach (var u in users)
            {
                try
                {
                    // Get account equity
                    double equity = 0;
                    try
                    {
                        var acct = _mt5.GetAccountInfo(u.Login);
                        equity = acct.Equity;
                    }
                    catch { equity = u.Balance; }

                    var deals = _mt5.GetDeals(u.Login, fromUnix, toUnix);
                    var tradingDeals = deals.Where(d => d.Volume > 0).ToList();

                    double totalProfit = tradingDeals.Sum(d => d.Profit);
                    double totalCommission = tradingDeals.Sum(d => d.Commission);
                    double totalSwap = tradingDeals.Sum(d => d.Swap);
                    double netProfit = totalProfit + totalCommission + totalSwap;

                    accounts.Add(new
                    {
                        login = u.Login,
                        name = u.Name,
                        group = u.Group,
                        balance = Math.Round(u.Balance, 2),
                        equity = Math.Round(equity, 2),
                        totalDeals = tradingDeals.Count,
                        tradingProfit = Math.Round(totalProfit, 2),
                        commission = Math.Round(totalCommission, 2),
                        swap = Math.Round(totalSwap, 2),
                        netProfit = Math.Round(netProfit, 2)
                    });
                }
                catch (Exception ex)
                {
                    _log.LogWarning("Failed to get deals for {Login}: {Error}", u.Login, ex.Message);
                    accounts.Add(new
                    {
                        login = u.Login,
                        name = u.Name,
                        group = u.Group,
                        balance = Math.Round(u.Balance, 2),
                        equity = Math.Round(u.Balance, 2),
                        totalDeals = 0,
                        tradingProfit = 0.0,
                        commission = 0.0,
                        swap = 0.0,
                        netProfit = 0.0
                    });
                }
            }

            return Ok(new
            {
                group,
                from,
                to,
                totalAccounts = accounts.Count,
                accounts
            });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Single Account P&L ─────────────────────────────────

    /// <summary>
    /// Get detailed P&L for a single account over a date range,
    /// including deal-level breakdown.
    /// </summary>
    [HttpGet("account/{login}")]
    public IActionResult GetAccountPnL(ulong login,
        [FromQuery] string from, [FromQuery] string to)
    {
        try
        {
            if (!DateTime.TryParse(from, out var fromDate))
                return BadRequest(new { error = "Invalid 'from' date. Use yyyy-MM-dd." });
            if (!DateTime.TryParse(to, out var toDate))
                return BadRequest(new { error = "Invalid 'to' date. Use yyyy-MM-dd." });

            long fromUnix = new DateTimeOffset(fromDate.ToUniversalTime()).ToUnixTimeSeconds();
            long toUnix = new DateTimeOffset(toDate.AddDays(1).ToUniversalTime()).ToUnixTimeSeconds();

            var acct = _mt5.GetAccountInfo(login);
            var deals = _mt5.GetDeals(login, fromUnix, toUnix);
            var tradingDeals = deals.Where(d => d.Volume > 0).ToList();

            double totalProfit = tradingDeals.Sum(d => d.Profit);
            double totalCommission = tradingDeals.Sum(d => d.Commission);
            double totalSwap = tradingDeals.Sum(d => d.Swap);
            double netProfit = totalProfit + totalCommission + totalSwap;
            int profitable = tradingDeals.Count(d => d.Profit > 0);
            int losing = tradingDeals.Count(d => d.Profit < 0);

            // Symbol breakdown
            var symbolBreakdown = tradingDeals
                .Where(d => !string.IsNullOrEmpty(d.Symbol))
                .GroupBy(d => d.Symbol)
                .Select(g => new
                {
                    symbol = g.Key,
                    trades = g.Count(),
                    volume = Math.Round(g.Sum(d => d.Volume), 2),
                    profit = Math.Round(g.Sum(d => d.Profit), 2)
                })
                .OrderByDescending(s => Math.Abs(s.profit))
                .ToList();

            // Daily P&L
            var dailyPnL = tradingDeals
                .GroupBy(d => d.Time.Date)
                .Select(g => new
                {
                    date = g.Key.ToString("yyyy-MM-dd"),
                    trades = g.Count(),
                    profit = Math.Round(g.Sum(d => d.Profit), 2),
                    commission = Math.Round(g.Sum(d => d.Commission), 2),
                    swap = Math.Round(g.Sum(d => d.Swap), 2),
                    net = Math.Round(g.Sum(d => d.Profit + d.Commission + d.Swap), 2)
                })
                .OrderBy(d => d.date)
                .ToList();

            return Ok(new
            {
                login,
                name = acct.Name,
                group = acct.Group,
                balance = Math.Round(acct.Balance, 2),
                equity = Math.Round(acct.Equity, 2),
                from,
                to,
                summary = new
                {
                    totalDeals = tradingDeals.Count,
                    profitableTrades = profitable,
                    losingTrades = losing,
                    winRate = tradingDeals.Count > 0 ? Math.Round((double)profitable / tradingDeals.Count * 100, 2) : 0,
                    tradingProfit = Math.Round(totalProfit, 2),
                    commission = Math.Round(totalCommission, 2),
                    swap = Math.Round(totalSwap, 2),
                    netProfit = Math.Round(netProfit, 2)
                },
                symbolBreakdown,
                dailyPnL,
                deals = tradingDeals.Select(d => new
                {
                    d.DealId,
                    d.Symbol,
                    d.Action,
                    d.Entry,
                    d.Volume,
                    d.Price,
                    profit = Math.Round(d.Profit, 2),
                    commission = Math.Round(d.Commission, 2),
                    swap = Math.Round(d.Swap, 2),
                    time = d.Time.ToString("yyyy-MM-dd HH:mm:ss"),
                    d.Comment
                })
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

    // ─── Slave Profit Summary (by Master) ───────────────────

    /// <summary>
    /// Get all slaves of a master with combined profit breakdown for a date range.
    /// Profit is split into: copy-trade profit (from master's trades replicated to slave)
    /// and manual profit (slave's own independent trades).
    /// Both are included in the combined profit used as the fee deduction basis.
    /// Also returns the master's own trading profit for the same period.
    /// </summary>
    [HttpGet("slave-profit-summary")]
    public async Task<IActionResult> GetSlaveProfitSummary(
        [FromQuery] ulong masterLogin,
        [FromQuery] string from,
        [FromQuery] string to)
    {
        try
        {
            if (masterLogin == 0)
                return BadRequest(new { error = "masterLogin is required" });
            if (!DateTime.TryParse(from, out var fromDate))
                return BadRequest(new { error = "Invalid 'from' date. Use yyyy-MM-dd." });
            if (!DateTime.TryParse(to, out var toDate))
                return BadRequest(new { error = "Invalid 'to' date. Use yyyy-MM-dd." });

            long fromUnix = new DateTimeOffset(fromDate.ToUniversalTime()).ToUnixTimeSeconds();
            long toUnix   = new DateTimeOffset(toDate.AddDays(1).ToUniversalTime()).ToUnixTimeSeconds();

            // Fetch all active slave configs for this master
            var configs = await _db.CopyTradeConfigs
                .Where(c => c.MasterLogin == masterLogin && c.IsActive)
                .AsNoTracking()
                .ToListAsync();

            // Get master account info
            string masterName = "";
            try { masterName = _mt5.GetAccountInfo(masterLogin).Name; } catch { }

            // Master's own profit in the period
            double masterTradingProfit = 0;
            int masterTotalDeals = 0;
            try
            {
                var masterDeals = _mt5.GetDeals(masterLogin, fromUnix, toUnix)
                                      .Where(d => d.Volume > 0).ToList();
                masterTotalDeals    = masterDeals.Count;
                masterTradingProfit = masterDeals.Sum(d => d.Profit + d.Commission + d.Swap);
            }
            catch (Exception ex)
            {
                _log.LogWarning("Could not fetch master deals for {Login}: {Err}", masterLogin, ex.Message);
            }

            if (configs.Count == 0)
            {
                return Ok(new
                {
                    masterLogin,
                    masterName,
                    from,
                    to,
                    masterTradingProfit = Math.Round(masterTradingProfit, 2),
                    masterTotalDeals,
                    slaveCount = 0,
                    slaves = new List<object>()
                });
            }

            // Load copy-trade ticket maps to identify which slave deals are copy-trades
            var followerLogins = configs.Select(c => c.FollowerLogin).ToHashSet();
            var ticketMaps = await _db.CopyTradeTicketMaps
                .Where(m => m.MasterLogin == masterLogin && followerLogins.Contains(m.FollowerLogin))
                .AsNoTracking()
                .Select(m => new { m.FollowerLogin, m.FollowerTicket })
                .ToListAsync();

            // Build per-follower set of copy-trade position IDs
            var copyPositionsByFollower = ticketMaps
                .GroupBy(m => m.FollowerLogin)
                .ToDictionary(g => g.Key, g => g.Select(x => x.FollowerTicket).ToHashSet());

            // Build per-slave profit summary
            var slaves = new List<object>();
            foreach (var cfg in configs)
            {
                try
                {
                    var acct  = _mt5.GetAccountInfo(cfg.FollowerLogin);
                    var deals = _mt5.GetDeals(cfg.FollowerLogin, fromUnix, toUnix)
                                    .Where(d => d.Volume > 0).ToList();

                    var copyPositions = copyPositionsByFollower
                        .GetValueOrDefault(cfg.FollowerLogin, new HashSet<ulong>());

                    // Deals whose PositionId matches a copy-trade map entry are copy-trade deals
                    var copyDeals   = deals.Where(d => copyPositions.Contains(d.PositionId)).ToList();
                    var manualDeals = deals.Where(d => !copyPositions.Contains(d.PositionId)).ToList();

                    double copyProfit   = copyDeals.Sum(d => d.Profit + d.Commission + d.Swap);
                    double manualProfit = manualDeals.Sum(d => d.Profit + d.Commission + d.Swap);
                    double combined     = copyProfit + manualProfit;

                    slaves.Add(new
                    {
                        login          = cfg.FollowerLogin,
                        name           = acct.Name,
                        email          = acct.Email,
                        group          = acct.Group,
                        balance        = Math.Round(acct.Balance, 2),
                        equity         = Math.Round(acct.Equity, 2),
                        totalDeals     = deals.Count,
                        copyTradeDeals = copyDeals.Count,
                        manualDeals    = manualDeals.Count,
                        copyTradeProfit = Math.Round(copyProfit, 2),
                        manualProfit    = Math.Round(manualProfit, 2),
                        combinedProfit  = Math.Round(combined, 2),
                        error = (string?)null
                    });
                }
                catch (Exception ex)
                {
                    _log.LogWarning("Failed to get slave profit for {Login}: {Err}", cfg.FollowerLogin, ex.Message);
                    slaves.Add(new
                    {
                        login          = cfg.FollowerLogin,
                        name           = cfg.FollowerName ?? "",
                        email          = "",
                        group          = "",
                        balance        = 0.0,
                        equity         = 0.0,
                        totalDeals     = 0,
                        copyTradeDeals = 0,
                        manualDeals    = 0,
                        copyTradeProfit = 0.0,
                        manualProfit    = 0.0,
                        combinedProfit  = 0.0,
                        error = ex.Message
                    });
                }
            }

            return Ok(new
            {
                masterLogin,
                masterName,
                from,
                to,
                masterTradingProfit = Math.Round(masterTradingProfit, 2),
                masterTotalDeals,
                slaveCount          = slaves.Count,
                slaves
            });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Fee Deduction ──────────────────────────────────────

    /// <summary>
    /// Deduct fees from selected accounts by performing MT5 withdrawals.
    /// Logs each deduction to the ProfitFeeDeductions table.
    /// </summary>
    [HttpPost("deduct")]
    public async Task<IActionResult> DeductFees([FromBody] ProfitFeeDeductRequest request)
    {
        if (request?.Deductions == null || request.Deductions.Count == 0)
            return BadRequest(new { error = "No deductions provided" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var d in request.Deductions)
        {
            try
            {
                if (d.Amount <= 0)
                {
                    results.Add(new { login = d.Login, status = "skipped", reason = "Amount must be positive" });
                    continue;
                }

                string comment = !string.IsNullOrWhiteSpace(d.Comment)
                    ? d.Comment
                    : $"Profit Fee {d.FeePercent}% | {request.PeriodFrom} to {request.PeriodTo}";

                // Perform MT5 withdrawal
                var dealId = _mt5.Withdraw(d.Login, d.Amount, comment);

                // Log to database
                var log = new ProfitFeeDeduction
                {
                    Login = d.Login,
                    Name = d.Name ?? "",
                    Group = d.Group ?? "",
                    TradingProfit = d.TradingProfit,
                    FeePercent = d.FeePercent,
                    FeeAmount = d.Amount,
                    PeriodFrom = DateTime.TryParse(request.PeriodFrom, out var pf) ? pf : DateTime.UtcNow,
                    PeriodTo = DateTime.TryParse(request.PeriodTo, out var pt) ? pt : DateTime.UtcNow,
                    DealId = dealId,
                    Comment = comment,
                    Status = "ok",
                    DeductedAt = DateTime.UtcNow
                };
                _db.ProfitFeeDeductions.Add(log);
                await _db.SaveChangesAsync();

                results.Add(new { login = d.Login, name = d.Name, status = "ok", dealId, amount = d.Amount });
                success++;
                _log.LogInformation("Profit fee deducted: Login={Login}, Amount={Amount}, DealId={DealId}",
                    d.Login, d.Amount, dealId);
            }
            catch (Exception ex)
            {
                failed++;
                _log.LogError(ex, "Fee deduction failed for login {Login}", d.Login);

                // Log the failure too
                try
                {
                    _db.ProfitFeeDeductions.Add(new ProfitFeeDeduction
                    {
                        Login = d.Login,
                        Name = d.Name ?? "",
                        Group = d.Group ?? "",
                        TradingProfit = d.TradingProfit,
                        FeePercent = d.FeePercent,
                        FeeAmount = d.Amount,
                        PeriodFrom = DateTime.TryParse(request.PeriodFrom, out var pf2) ? pf2 : DateTime.UtcNow,
                        PeriodTo = DateTime.TryParse(request.PeriodTo, out var pt2) ? pt2 : DateTime.UtcNow,
                        DealId = 0,
                        Comment = d.Comment ?? "",
                        Status = "failed",
                        Notes = ex.Message,
                        DeductedAt = DateTime.UtcNow
                    });
                    await _db.SaveChangesAsync();
                }
                catch { /* don't fail on log error */ }

                results.Add(new { login = d.Login, name = d.Name, status = "failed", error = ex.Message });
            }
        }

        return Ok(new { success, failed, total = request.Deductions.Count, results });
    }

    // ─── History ────────────────────────────────────────────

    /// <summary>Get deduction history with optional filters</summary>
    [HttpGet("history")]
    public async Task<IActionResult> GetHistory(
        [FromQuery] string? from = null,
        [FromQuery] string? to = null,
        [FromQuery] string? group = null,
        [FromQuery] ulong? login = null,
        [FromQuery] string? status = null,
        [FromQuery] double? amountMin = null,
        [FromQuery] double? amountMax = null,
        [FromQuery] int limit = 1000)
    {
        try
        {
            var query = _db.ProfitFeeDeductions.AsQueryable();

            if (login.HasValue && login.Value > 0)
                query = query.Where(x => x.Login == login.Value);

            if (!string.IsNullOrWhiteSpace(group))
                query = query.Where(x => x.Group == group);

            if (!string.IsNullOrWhiteSpace(status))
                query = query.Where(x => x.Status == status);

            if (amountMin.HasValue)
                query = query.Where(x => x.FeeAmount >= amountMin.Value);

            if (amountMax.HasValue)
                query = query.Where(x => x.FeeAmount <= amountMax.Value);

            if (DateTime.TryParse(from, out var fromDate))
                query = query.Where(x => x.DeductedAt >= fromDate);

            if (DateTime.TryParse(to, out var toDate))
                query = query.Where(x => x.DeductedAt <= toDate.AddDays(1));

            var logs = await query
                .OrderByDescending(x => x.DeductedAt)
                .Take(limit)
                .ToListAsync();

            // Summary covers all returned rows (not just ok)
            var okLogs       = logs.Where(x => x.Status == "ok").ToList();
            var reversedLogs = logs.Where(x => x.Status == "reversed").ToList();
            var summary = new
            {
                totalDeductions  = okLogs.Count,
                totalAmount      = Math.Round(okLogs.Sum(x => x.FeeAmount), 2),
                uniqueAccounts   = logs.Select(x => x.Login).Distinct().Count(),
                failedCount      = logs.Count(x => x.Status == "failed"),
                reversedCount    = reversedLogs.Count,
                reversedAmount   = Math.Round(reversedLogs.Sum(x => x.FeeAmount), 2),
                reversibleCount  = okLogs.Count   // how many can still be reversed
            };

            return Ok(new { count = logs.Count, summary, logs });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Bulk-reverse multiple deductions in one call.</summary>
    [HttpPost("bulk-reverse")]
    public async Task<IActionResult> BulkReverse([FromBody] BulkReverseRequest req)
    {
        if (req?.Ids == null || req.Ids.Count == 0)
            return BadRequest(new { error = "No IDs provided." });

        var results   = new List<object>();
        int succeeded = 0, failed = 0;

        foreach (var id in req.Ids.Distinct())
        {
            var log = await _db.ProfitFeeDeductions.FindAsync(id);
            if (log == null)                { failed++; results.Add(new { id, success = false, error = "Not found" }); continue; }
            if (log.Status == "reversed")   { failed++; results.Add(new { id, success = false, error = "Already reversed" }); continue; }
            if (log.Status != "ok")         { failed++; results.Add(new { id, success = false, error = $"Status is '{log.Status}'" }); continue; }

            var comment = string.IsNullOrWhiteSpace(req.Reason)
                ? $"BULK REVERSAL Deal#{log.DealId} | Profit Fee {log.FeePercent}% refund"
                : $"BULK REVERSAL Deal#{log.DealId}: {req.Reason.Trim()}";
            try
            {
                var depositDealId  = _mt5.Deposit(log.Login, log.FeeAmount, comment);
                log.Status         = "reversed";
                log.ReversalDealId = depositDealId;
                log.ReversedAt     = DateTime.UtcNow;
                log.Notes          = string.IsNullOrEmpty(log.Notes)
                    ? $"Bulk reversed: {comment}"
                    : log.Notes + $" | Bulk reversed: {comment}";
                await _db.SaveChangesAsync();
                succeeded++;
                results.Add(new { id, success = true, login = log.Login, amount = log.FeeAmount, reversalDealId = depositDealId });
            }
            catch (Exception ex)
            {
                failed++;
                results.Add(new { id, success = false, error = ex.Message });
            }
        }

        _log.LogInformation("BulkReverse: {S} succeeded, {F} failed out of {T}", succeeded, failed, req.Ids.Count);
        return Ok(new { succeeded, failed, total = req.Ids.Count, results });
    }

    /// <summary>Delete a deduction history record (admin correction)</summary>
    [HttpDelete("history/{id}")]
    public async Task<IActionResult> DeleteHistory(long id)
    {
        var log = await _db.ProfitFeeDeductions.FindAsync(id);
        if (log == null) return NotFound(new { error = "Record not found" });

        _db.ProfitFeeDeductions.Remove(log);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Record deleted", id });
    }

    // ─── Reversal ────────────────────────────────────────────

    /// <summary>
    /// Reverse a profit-fee deduction: re-deposits the exact fee amount back to the
    /// account, then marks the record as "reversed" with the new deposit deal ID.
    /// Only records with status "ok" can be reversed.
    /// </summary>
    [HttpPost("reverse/{id}")]
    public async Task<IActionResult> ReverseDeduction(long id, [FromBody] ReverseDeductionRequest? req)
    {
        var log = await _db.ProfitFeeDeductions.FindAsync(id);
        if (log == null)
            return NotFound(new { error = $"Deduction #{id} not found." });
        if (log.Status == "reversed")
            return BadRequest(new { error = "This deduction has already been reversed." });
        if (log.Status != "ok")
            return BadRequest(new { error = $"Cannot reverse a deduction with status '{log.Status}'." });

        var reason = string.IsNullOrWhiteSpace(req?.Reason) ? null : req.Reason.Trim();
        var comment = reason is not null
            ? $"REVERSAL Deal#{log.DealId}: {reason}"
            : $"REVERSAL Deal#{log.DealId} | Profit Fee {log.FeePercent}% refund";

        try
        {
            var depositDealId = _mt5.Deposit(log.Login, log.FeeAmount, comment);

            log.Status        = "reversed";
            log.ReversalDealId = depositDealId;
            log.ReversedAt    = DateTime.UtcNow;
            log.Notes         = string.IsNullOrEmpty(log.Notes)
                ? $"Reversed: {comment}"
                : log.Notes + $" | Reversed: {comment}";

            await _db.SaveChangesAsync();

            _log.LogInformation(
                "Reversed deduction #{Id}: Login={Login}, Amount={Amount}, ReversalDeal={Deal}",
                id, log.Login, log.FeeAmount, depositDealId);

            return Ok(new
            {
                message        = "Deduction reversed successfully.",
                id,
                login          = log.Login,
                name           = log.Name,
                amount         = log.FeeAmount,
                reversalDealId = depositDealId,
                comment
            });
        }
        catch (Exception ex)
        {
            _log.LogError(ex, "Failed to reverse deduction #{Id}", id);
            return StatusCode(500, new { error = ex.Message });
        }
    }
}

// ─── Request DTOs ───────────────────────────────────────

public class ReverseDeductionRequest
{
    /// <summary>Optional reason / note written into the MT5 deal comment and audit log.</summary>
    public string? Reason { get; set; }
}

public class BulkReverseRequest
{
    /// <summary>List of ProfitFeeDeduction IDs to reverse.</summary>
    public List<long> Ids { get; set; } = new();
    /// <summary>Optional reason appended to every MT5 deposit comment.</summary>
    public string? Reason { get; set; }
}

public class ProfitFeeDeductRequest
{
    public List<ProfitFeeDeductItem> Deductions { get; set; } = new();
    public string? PeriodFrom { get; set; }
    public string? PeriodTo { get; set; }
}

public class ProfitFeeDeductItem
{
    public ulong Login { get; set; }
    public string? Name { get; set; }
    public string? Group { get; set; }
    public double TradingProfit { get; set; }
    public double FeePercent { get; set; }
    public double Amount { get; set; }
    public string? Comment { get; set; }
}
