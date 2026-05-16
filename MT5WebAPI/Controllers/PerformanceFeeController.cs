using System.Collections.Concurrent;
using System.Text.RegularExpressions;
using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Manages performance-fee configurations and logs.
///
/// A performance fee lets a master trader automatically receive a
/// percentage of their followers' realised profits at a scheduled time.
///
/// Endpoints
/// ─────────────────────────────────────────────────────────────────────
/// POST   /api/performancefee/config           – create or update a fee config
/// GET    /api/performancefee/configs           – list all configs
/// GET    /api/performancefee/config/{id}       – get single config
/// PUT    /api/performancefee/config/{id}       – update config
/// DELETE /api/performancefee/config/{id}       – delete config
/// POST   /api/performancefee/process/{id}      – manually trigger a config now
/// GET    /api/performancefee/logs              – all fee payment logs
/// GET    /api/performancefee/logs/{masterLogin}– logs for a specific master
/// </summary>
[ApiController]
[Route("api/performancefee")]
public class PerformanceFeeController : ControllerBase
{
    private readonly AppDbContext _db;
    private readonly PerformanceFeeService _feeService;
    private readonly MT5ManagerService _mt5;

    // ── Duplicate-prevention: one concurrent settlement per master ────────
    private static readonly ConcurrentDictionary<ulong, SemaphoreSlim> _settleLocks = new();
    private static readonly TimeSpan _duplicateWindow = TimeSpan.FromSeconds(15);

    public PerformanceFeeController(AppDbContext db, PerformanceFeeService feeService, MT5ManagerService mt5)
    {
        _db = db;
        _feeService = feeService;
        _mt5 = mt5;
    }

    // ─────────────────────────────────────────────────────────
    // Create or upsert a fee config
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Create or update the performance-fee rule for a master/follower pair.
    /// If a config already exists for this pair it will be updated.
    /// </summary>
    /// <remarks>
    /// Sample body:
    /// {
    ///   "masterLogin": 1001,
    ///   "followerLogin": 2001,
    ///   "feePercent": 20,
    ///   "schedule": "monthly",   // "daily" | "weekly" | "monthly"
    ///   "scheduleHour": 0,       // UTC hour (0-23)
    ///   "scheduleDay": 1         // day-of-month (monthly) or day-of-week 1=Mon…7=Sun (weekly)
    /// }
    /// </remarks>
    [HttpPost("config")]
    public async Task<IActionResult> CreateConfig([FromBody] CreateFeeConfigRequest req)
    {
        if (req.FeePercent <= 0 || req.FeePercent > 100)
            return BadRequest("feePercent must be between 0 and 100.");

        var schedule = (req.Schedule ?? "").ToLower();
        if (schedule is not ("daily" or "weekly" or "monthly"))
            return BadRequest("schedule must be 'daily', 'weekly', or 'monthly'.");

        // Upsert
        var existing = await _db.PerformanceFeeConfigs
            .FirstOrDefaultAsync(c => c.MasterLogin == req.MasterLogin && c.FollowerLogin == req.FollowerLogin);

        if (existing is not null)
        {
            existing.FeePercent   = req.FeePercent;
            existing.Schedule     = schedule;
            existing.ScheduleHour = req.ScheduleHour;
            existing.ScheduleDay  = req.ScheduleDay;
            existing.IsActive     = true;
        }
        else
        {
            _db.PerformanceFeeConfigs.Add(new PerformanceFeeConfig
            {
                MasterLogin   = req.MasterLogin,
                FollowerLogin = req.FollowerLogin,
                FeePercent    = req.FeePercent,
                Schedule      = schedule,
                ScheduleHour  = req.ScheduleHour,
                ScheduleDay   = req.ScheduleDay,
                IsActive      = true,
                CreatedAt     = DateTime.UtcNow
            });
        }

        await _db.SaveChangesAsync();
        return Ok(new { message = "Performance fee config saved.", masterLogin = req.MasterLogin, followerLogin = req.FollowerLogin });
    }

    // ─────────────────────────────────────────────────────────
    // List all configs
    // ─────────────────────────────────────────────────────────
    [HttpGet("configs")]
    public async Task<IActionResult> ListConfigs()
    {
        var configs = await _db.PerformanceFeeConfigs
            .AsNoTracking()
            .OrderBy(c => (long)c.MasterLogin)
            .ThenBy(c => (long)c.FollowerLogin)
            .Select(c => new
            {
                c.Id, c.MasterLogin, c.FollowerLogin,
                c.FeePercent, c.Schedule, c.ScheduleHour, c.ScheduleDay,
                c.IsActive, c.LastProcessedAt, c.CreatedAt
            })
            .ToListAsync();

        return Ok(configs);
    }

    // ─────────────────────────────────────────────────────────
    // Get single config
    // ─────────────────────────────────────────────────────────
    [HttpGet("config/{id:int}")]
    public async Task<IActionResult> GetConfig(int id)
    {
        var cfg = await _db.PerformanceFeeConfigs.FindAsync(id);
        return cfg is null ? NotFound() : Ok(cfg);
    }

    // ─────────────────────────────────────────────────────────
    // Update config
    // ─────────────────────────────────────────────────────────
    [HttpPut("config/{id:int}")]
    public async Task<IActionResult> UpdateConfig(int id, [FromBody] CreateFeeConfigRequest req)
    {
        var cfg = await _db.PerformanceFeeConfigs.FindAsync(id);
        if (cfg is null) return NotFound();

        if (req.FeePercent <= 0 || req.FeePercent > 100)
            return BadRequest("feePercent must be between 0 and 100.");

        var schedule = (req.Schedule ?? "").ToLower();
        if (schedule is not ("daily" or "weekly" or "monthly"))
            return BadRequest("schedule must be 'daily', 'weekly', or 'monthly'.");

        cfg.FeePercent   = req.FeePercent;
        cfg.Schedule     = schedule;
        cfg.ScheduleHour = req.ScheduleHour;
        cfg.ScheduleDay  = req.ScheduleDay;
        cfg.IsActive     = req.IsActive;

        await _db.SaveChangesAsync();
        return Ok(cfg);
    }

    // ─────────────────────────────────────────────────────────
    // Delete config
    // ─────────────────────────────────────────────────────────
    [HttpDelete("config/{id:int}")]
    public async Task<IActionResult> DeleteConfig(int id)
    {
        var cfg = await _db.PerformanceFeeConfigs.FindAsync(id);
        if (cfg is null) return NotFound();

        _db.PerformanceFeeConfigs.Remove(cfg);
        await _db.SaveChangesAsync();
        return Ok(new { message = $"Config {id} deleted." });
    }

    // ─────────────────────────────────────────────────────────
    // Manually trigger fee processing for one config
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Force-process performance fee for a specific config right now,
    /// regardless of schedule. Useful for testing or one-off credits.
    /// </summary>
    [HttpPost("process/{id:int}")]
    public async Task<IActionResult> ForceProcess(int id)
    {
        try
        {
            await _feeService.ForceProcessAsync(id);

            var cfg = await _db.PerformanceFeeConfigs.FindAsync(id);
            var log = cfg is null ? null : await _db.PerformanceFeeLogs
                .Where(l => l.MasterLogin == cfg.MasterLogin && l.FollowerLogin == cfg.FollowerLogin)
                .OrderByDescending(l => l.ProcessedAt)
                .FirstOrDefaultAsync();

            return Ok(new
            {
                message = "Fee processing triggered.",
                status  = log?.Status,
                feeAmount = log?.FeeAmount,
                followerProfit = log?.FollowerProfit,
                masterDealId = log?.MasterDealId
            });
        }
        catch (KeyNotFoundException ex)
        {
            return NotFound(new { error = ex.Message });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─────────────────────────────────────────────────────────
    // Manual credit — admin overrides the calculated amount
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Admin manually credits a fixed amount to a master trader's MT5 account
    /// and writes a PerformanceFeeLog with status = "manual".
    /// No deal-history calculation is performed.
    /// </summary>
    [HttpPost("manual-credit")]
    public async Task<IActionResult> ManualCredit([FromBody] ManualCreditRequest req)
    {
        if (req.Amount <= 0)
            return BadRequest(new { error = "amount must be > 0." });
        if (req.MasterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        var comment = string.IsNullOrWhiteSpace(req.Comment)
            ? $"Manual PerfFee credit by admin"
            : req.Comment;

        // Deposit to master MT5 account
        var mt5 = HttpContext.RequestServices.GetRequiredService<MT5WebAPI.Services.MT5ManagerService>();
        ulong dealId = mt5.Deposit(req.MasterLogin, req.Amount, comment);
        if (dealId == 0)
            return StatusCode(500, new { error = "MT5 deposit failed. Check master login and server connection." });

        // Write audit log
        var now = DateTime.UtcNow;
        var log = new PerformanceFeeLog
        {
            MasterLogin   = req.MasterLogin,
            FollowerLogin = req.FollowerLogin,
            FeePercent    = 0,
            FollowerProfit = 0,
            FeeAmount     = req.Amount,
            PeriodStart   = now,
            PeriodEnd     = now,
            MasterDealId  = dealId,
            Status        = "manual",
            Notes         = comment,
            ProcessedAt   = now
        };
        _db.PerformanceFeeLogs.Add(log);
        await _db.SaveChangesAsync();

        return Ok(new
        {
            message       = $"Credited {req.Amount:F2} to master #{req.MasterLogin}.",
            masterLogin   = req.MasterLogin,
            followerLogin = req.FollowerLogin,
            amount        = req.Amount,
            dealId        = dealId,
            comment
        });
    }

    // ─────────────────────────────────────────────────────────
    // Preview: calculate copied-trade profit for a follower
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Returns the total closed-trade profit for a master→follower pair.
    /// Default source: CopyTradeTicketMaps.CloseProfit (engine-tracked trades).
    /// When useMt5Deals=true: queries MT5 deal history directly for each
    /// follower — more accurate, shows ALL closing deals in the date range.
    /// followerLogin = 0  → all active followers for the master.
    /// sinceDate (optional, UTC ISO string) → only trades closed on/after that date.
    /// untilDate (optional, UTC ISO string) → only trades closed on/before that date.
    /// </summary>
    [HttpGet("calc-profit")]
    public async Task<IActionResult> CalcProfit(
        [FromQuery] ulong masterLogin,
        [FromQuery] ulong followerLogin = 0,
        [FromQuery] string? sinceDate = null,
        [FromQuery] string? untilDate = null,
        [FromQuery] bool useMt5Deals = false)
    {
        if (masterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        DateTime since = DateTime.MinValue;
        if (!string.IsNullOrEmpty(sinceDate) && DateTime.TryParse(sinceDate, out var parsed))
            since = parsed.ToUniversalTime();

        DateTime until = DateTime.MaxValue;
        if (!string.IsNullOrEmpty(untilDate) && DateTime.TryParse(untilDate, out var parsedUntil))
            until = parsedUntil.ToUniversalTime();

        // ── MT5 deal history mode ──────────────────────────────────────
        if (useMt5Deals)
            return await CalcProfitFromMt5Deals(masterLogin, followerLogin, since, until);

        // ── Default: CopyTradeTicketMaps mode ──────────────────────────
        // If no sinceDate supplied, default to the last fee settlement date for this pair
        if (since == DateTime.MinValue && followerLogin != 0)
        {
            var lastLog = await _db.PerformanceFeeLogs
                .Where(l => (long)l.MasterLogin == (long)masterLogin
                         && (long)l.FollowerLogin == (long)followerLogin
                         && (l.Status == "ok" || l.Status == "manual"))
                .OrderByDescending(l => l.ProcessedAt)
                .FirstOrDefaultAsync();
            if (lastLog != null) since = lastLog.PeriodEnd;
        }

        var query = _db.CopyTradeTicketMaps
            .AsNoTracking()
            .Where(m => (long)m.MasterLogin == (long)masterLogin
                     && m.IsClosed
                     && m.CloseProfit.HasValue);

        if (followerLogin != 0)
            query = query.Where(m => (long)m.FollowerLogin == (long)followerLogin);

        if (since > DateTime.MinValue)
            query = query.Where(m => m.ClosedAt.HasValue && m.ClosedAt.Value >= since);

        if (until < DateTime.MaxValue)
            query = query.Where(m => m.ClosedAt.HasValue && m.ClosedAt.Value <= until);

        var rows = await query.Select(m => new { m.FollowerLogin, m.CloseProfit }).ToListAsync();

        // Group by follower
        var grouped = rows
            .GroupBy(r => r.FollowerLogin)
            .Select(g => new
            {
                followerLogin = g.Key,
                closedTrades = g.Count(),
                totalProfit  = Math.Round(g.Sum(r => r.CloseProfit ?? 0), 2)
            })
            .OrderBy(x => x.followerLogin)
            .ToList();

        // Enrich each follower with balance, name, group from MT5
        var perFollower = new List<object>();
        foreach (var f in grouped)
        {
            string name = $"#{f.followerLogin}";
            string group = "";
            double balance = 0;
            double profitPct = 0;
            try
            {
                var acct = _mt5.GetAccountInfo(f.followerLogin);
                balance = acct.Balance;
                name = acct.Name ?? name;
                group = acct.Group ?? "";
                if (balance > 0)
                    profitPct = Math.Round(f.totalProfit / balance * 100, 2);
            }
            catch { /* MT5 lookup may fail for deleted accounts */ }

            perFollower.Add(new
            {
                f.followerLogin,
                followerName = name,
                followerGroup = group,
                f.closedTrades,
                f.totalProfit,
                balance = Math.Round(balance, 2),
                profitPercent = profitPct
            });
        }

        double totalProfit = Math.Round(rows.Sum(r => r.CloseProfit ?? 0), 2);

        return Ok(new
        {
            masterLogin,
            followerLogin,
            since = since == DateTime.MinValue ? (DateTime?)null : since,
            until = until == DateTime.MaxValue ? DateTime.UtcNow : until,
            totalProfit,
            closedTradesCount = rows.Count,
            perFollower
        });
    }

    /// <summary>
    /// Profit analysis powered by actual MT5 deal history.
    /// Queries the MT5 server for each follower's closed deals in the date range,
    /// then cross-references with CopyTradeTicketMaps to identify copied trades.
    /// </summary>
    private async Task<IActionResult> CalcProfitFromMt5Deals(
        ulong masterLogin, ulong followerLogin, DateTime since, DateTime until)
    {
        // Determine followers to analyse
        List<ulong> followerLogins;
        if (followerLogin > 0)
        {
            followerLogins = new List<ulong> { followerLogin };
        }
        else
        {
            // All active followers subscribed to this master
            followerLogins = await _db.CopyTradeConfigs
                .Where(c => (long)c.MasterLogin == (long)masterLogin && c.IsActive)
                .Select(c => c.FollowerLogin)
                .Distinct()
                .ToListAsync();

            // Also include followers that have ticket maps (may have been unsubscribed)
            var ticketFollowers = await _db.CopyTradeTicketMaps
                .Where(m => (long)m.MasterLogin == (long)masterLogin)
                .Select(m => m.FollowerLogin)
                .Distinct()
                .ToListAsync();

            foreach (var tf in ticketFollowers)
                if (!followerLogins.Contains(tf))
                    followerLogins.Add(tf);
        }

        if (!followerLogins.Any())
            return Ok(new
            {
                masterLogin, followerLogin,
                since = since == DateTime.MinValue ? (DateTime?)null : since,
                until = until == DateTime.MaxValue ? DateTime.UtcNow : until,
                totalProfit = 0.0, closedTradesCount = 0,
                perFollower = Array.Empty<object>()
            });

        // Convert date range to Unix timestamps for MT5 API
        long fromUnix = since > DateTime.MinValue
            ? new DateTimeOffset(since).ToUnixTimeSeconds()
            : new DateTimeOffset(DateTime.UtcNow.AddYears(-2)).ToUnixTimeSeconds();
        long toUnix = until < DateTime.MaxValue
            ? new DateTimeOffset(until).ToUnixTimeSeconds()
            : new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();

        // Pre-load copied trade tickets for this master (to flag copied vs own trades)
        var copiedTickets = await _db.CopyTradeTicketMaps
            .AsNoTracking()
            .Where(m => (long)m.MasterLogin == (long)masterLogin)
            .Select(m => new { m.FollowerLogin, m.FollowerTicket })
            .ToListAsync();
        var copiedTicketSet = copiedTickets
            .GroupBy(t => t.FollowerLogin)
            .ToDictionary(g => g.Key, g => new HashSet<ulong>(g.Select(t => t.FollowerTicket)));

        var perFollower = new List<object>();
        int totalTradesAll = 0;
        double totalProfitAll = 0;

        foreach (var fLogin in followerLogins)
        {
            try
            {
                var deals = _mt5.GetDeals(fLogin, fromUnix, toUnix);

                // Filter to closing deals with volume (real trades, not balance ops)
                // Entry: "0"=ENTRY_IN, "1"=ENTRY_OUT, "2"=ENTRY_INOUT, "3"=ENTRY_OUT_BY
                var closingDeals = deals
                    .Where(d => d.Entry != "0" && d.Volume > 0)
                    .ToList();

                double profit = Math.Round(closingDeals.Sum(d => d.Profit + d.Swap), 2);
                int trades = closingDeals.Count;

                // Identify which deals are from copied trades
                var fCopiedSet = copiedTicketSet.GetValueOrDefault(fLogin);
                int copiedTrades = 0;
                double copiedProfit = 0;
                if (fCopiedSet != null)
                {
                    var copiedDeals = closingDeals
                        .Where(d => fCopiedSet.Contains(d.PositionId))
                        .ToList();
                    copiedTrades = copiedDeals.Count;
                    copiedProfit = Math.Round(copiedDeals.Sum(d => d.Profit + d.Swap), 2);
                }

                // Get account info
                string name = $"#{fLogin}";
                string group = "";
                double balance = 0;
                double profitPct = 0;
                try
                {
                    var acct = _mt5.GetAccountInfo(fLogin);
                    balance = acct.Balance;
                    name = acct.Name ?? name;
                    group = acct.Group ?? "";
                    if (balance > 0)
                        profitPct = Math.Round(profit / balance * 100, 2);
                }
                catch { /* MT5 lookup may fail for deleted accounts */ }

                totalTradesAll += trades;
                totalProfitAll += profit;

                perFollower.Add(new
                {
                    followerLogin = fLogin,
                    followerName = name,
                    followerGroup = group,
                    closedTrades = trades,
                    totalProfit = profit,
                    copiedTrades,
                    copiedProfit,
                    balance = Math.Round(balance, 2),
                    profitPercent = profitPct
                });
            }
            catch (Exception ex)
            {
                // If MT5 call fails for this follower, include error info
                perFollower.Add(new
                {
                    followerLogin = fLogin,
                    followerName = $"#{fLogin}",
                    followerGroup = "",
                    closedTrades = 0,
                    totalProfit = 0.0,
                    copiedTrades = 0,
                    copiedProfit = 0.0,
                    balance = 0.0,
                    profitPercent = 0.0,
                    error = $"MT5 lookup failed: {ex.Message}"
                });
            }
        }

        return Ok(new
        {
            masterLogin,
            followerLogin,
            since = since == DateTime.MinValue ? (DateTime?)null : since,
            until = until == DateTime.MaxValue ? DateTime.UtcNow : until,
            totalProfit = Math.Round(totalProfitAll, 2),
            closedTradesCount = totalTradesAll,
            source = "mt5deals",
            perFollower
        });
    }

    // ─────────────────────────────────────────────────────────
    // Group-based fee configs: one rule per master + MT5 group
    // ─────────────────────────────────────────────────────────

    /// <summary>Upsert a group-based fee config (one fee % per master + MT5 group).</summary>
    [HttpPost("group-config")]
    public async Task<IActionResult> UpsertGroupConfig([FromBody] GroupFeeConfigRequest req)
    {
        if (req.FeePercent <= 0 || req.FeePercent > 100)
            return BadRequest("feePercent must be between 0 and 100.");
        if (req.MasterLogin == 0 || string.IsNullOrWhiteSpace(req.Mt5Group))
            return BadRequest("masterLogin and mt5Group are required.");

        var existing = await _db.PerformanceFeeGroupConfigs
            .FirstOrDefaultAsync(c => (long)c.MasterLogin == (long)req.MasterLogin
                                   && c.Mt5Group.ToLower() == req.Mt5Group.ToLower());
        if (existing is not null)
        {
            existing.FeePercent = req.FeePercent;
            existing.IsActive   = req.IsActive;
        }
        else
        {
            _db.PerformanceFeeGroupConfigs.Add(new PerformanceFeeGroupConfig
            {
                MasterLogin = req.MasterLogin,
                Mt5Group    = req.Mt5Group.Trim(),
                FeePercent  = req.FeePercent,
                IsActive    = req.IsActive,
                CreatedAt   = DateTime.UtcNow
            });
        }
        await _db.SaveChangesAsync();
        return Ok(new { message = "Group fee config saved.", masterLogin = req.MasterLogin, mt5Group = req.Mt5Group, feePercent = req.FeePercent });
    }

    /// <summary>List all group fee configs (optionally filtered by masterLogin).</summary>
    [HttpGet("group-configs")]
    public async Task<IActionResult> ListGroupConfigs([FromQuery] ulong masterLogin = 0)
    {
        var q = _db.PerformanceFeeGroupConfigs.AsNoTracking().AsQueryable();
        if (masterLogin > 0) q = q.Where(c => (long)c.MasterLogin == (long)masterLogin);
        var list = await q.OrderBy(c => (long)c.MasterLogin).ThenBy(c => c.Mt5Group).ToListAsync();
        return Ok(list);
    }

    /// <summary>Delete a group fee config by id.</summary>
    [HttpDelete("group-config/{id:int}")]
    public async Task<IActionResult> DeleteGroupConfig(int id)
    {
        var cfg = await _db.PerformanceFeeGroupConfigs.FindAsync(id);
        if (cfg is null) return NotFound();
        _db.PerformanceFeeGroupConfigs.Remove(cfg);
        await _db.SaveChangesAsync();
        return Ok(new { message = $"Group config {id} deleted." });
    }

    /// <summary>
    /// Returns the unique MT5 groups of all followers of a master by fetching
    /// each follower's user record from MT5. Used to populate the group dropdown
    /// in the admin UI without having to type group names manually.
    /// </summary>
    [HttpGet("follower-groups")]
    public async Task<IActionResult> GetFollowerGroups([FromQuery] ulong masterLogin)
    {
        if (masterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        var mt5 = HttpContext.RequestServices.GetRequiredService<MT5WebAPI.Services.MT5ManagerService>();

        // Collect follower logins from CopyTradeTicketMaps + PerformanceFeeConfigs
        var fromMaps = await _db.CopyTradeTicketMaps
            .Where(m => (long)m.MasterLogin == (long)masterLogin)
            .Select(m => m.FollowerLogin)
            .Distinct()
            .ToListAsync();

        var fromConfigs = await _db.PerformanceFeeConfigs
            .Where(c => (long)c.MasterLogin == (long)masterLogin)
            .Select(c => c.FollowerLogin)
            .ToListAsync();

        var allFollowers = fromMaps.Union(fromConfigs).Distinct().OrderBy(x => x).ToList();

        var groups = new List<string>();
        var errors = new List<string>();
        foreach (var fl in allFollowers)
        {
            try
            {
                var user = mt5.UserGet(fl);
                var grp  = user.Group ?? "";
                if (!string.IsNullOrWhiteSpace(grp) && !groups.Contains(grp, StringComparer.OrdinalIgnoreCase))
                    groups.Add(grp);
            }
            catch (Exception ex) { errors.Add($"#{fl}: {ex.Message}"); }
        }

        groups.Sort(StringComparer.OrdinalIgnoreCase);
        return Ok(new { masterLogin, followerCount = allFollowers.Count, groups, errors });
    }

    // ─────────────────────────────────────────────────────────
    // Admin Settle — deduct from follower(s) and/or credit master
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Admin settles performance fees.
    /// Set useGroupConfig=true to look up fee% from PerformanceFeeGroupConfigs
    /// based on each follower's MT5 group; otherwise feePercent is used for all.
    /// Set followerLogin = 0 to process ALL followers for the master at once.
    /// </summary>
    [HttpPost("admin-settle")]
    public async Task<IActionResult> AdminSettle([FromBody] AdminSettleRequest req)
    {
        if (!req.UseGroupConfig && !req.UseIndividualConfig
            && (req.PerFollowerFees == null || req.PerFollowerFees.Count == 0)
            && (req.FeePercent <= 0 || req.FeePercent > 100))
            return BadRequest(new { error = "feePercent must be between 0 and 100 when neither useGroupConfig, useIndividualConfig, nor perFollowerFees is used." });
        if ((req.UseGroupConfig || req.UseIndividualConfig) && req.FeePercent > 100)
            return BadRequest(new { error = "feePercent (fallback) must be \u2264 100." });
        if (req.MasterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });
        if (!req.DeductFromFollower && !req.CreditToMaster)
            return BadRequest(new { error = "At least one of deductFromFollower or creditToMaster must be true." });

        // ── Duplicate prevention: acquire per-master lock ─────────────────
        var masterLock = _settleLocks.GetOrAdd(req.MasterLogin, _ => new SemaphoreSlim(1, 1));
        if (!await masterLock.WaitAsync(TimeSpan.Zero))
            return Conflict(new { error = "A settlement is already in progress for this master. Please wait." });

        try
        {

        // Check for duplicate settlement within the last 15 seconds
        if (!req.DryRun)
        {
            var recentCutoff = DateTime.UtcNow.Subtract(_duplicateWindow);
            var recentLog = await _db.PerformanceFeeLogs
                .Where(l => (long)l.MasterLogin == (long)req.MasterLogin
                         && l.ProcessedAt >= recentCutoff
                         && (l.Status == "ok" || l.Status == "admin-manual"))
                .OrderByDescending(l => l.ProcessedAt)
                .FirstOrDefaultAsync();
            if (recentLog != null)
            {
                if (req.FollowerLogin == 0 || (long)recentLog.FollowerLogin == (long)req.FollowerLogin)
                    return Conflict(new {
                        error = $"A settlement for this master was already processed {(int)(DateTime.UtcNow - recentLog.ProcessedAt).TotalSeconds}s ago (log #{recentLog.Id}). Wait {_duplicateWindow.TotalSeconds}s between settlements to avoid duplicates.",
                        recentLogId = recentLog.Id,
                        processedAt = recentLog.ProcessedAt
                    });
            }
        }

        var mt5     = HttpContext.RequestServices.GetRequiredService<MT5WebAPI.Services.MT5ManagerService>();
        var comment = string.IsNullOrWhiteSpace(req.Comment) ? "Admin fee settlement" : req.Comment;
        var now     = DateTime.UtcNow;

        // Parse sinceDate & untilDate
        DateTime globalSince = DateTime.MinValue;
        if (!string.IsNullOrEmpty(req.SinceDate) && DateTime.TryParse(req.SinceDate, out var parsedSince))
            globalSince = parsedSince.ToUniversalTime();

        DateTime globalUntil = DateTime.MaxValue;
        if (!string.IsNullOrEmpty(req.UntilDate) && DateTime.TryParse(req.UntilDate, out var parsedUntil))
            globalUntil = parsedUntil.ToUniversalTime();

        // Build per-follower fee override map
        var perFollowerFeeMap = new Dictionary<ulong, double>();
        if (req.PerFollowerFees is { Count: > 0 })
        {
            foreach (var pf in req.PerFollowerFees)
                if (pf.FeePercent > 0 && pf.FeePercent <= 100)
                    perFollowerFeeMap[pf.FollowerLogin] = pf.FeePercent;
        }

        // Pre-load group configs for this master (used when UseGroupConfig=true)
        var groupConfigs = new Dictionary<string, PerformanceFeeGroupConfig>(StringComparer.OrdinalIgnoreCase);
        if (req.UseGroupConfig)
        {
            var gcs = await _db.PerformanceFeeGroupConfigs
                .Where(c => (long)c.MasterLogin == (long)req.MasterLogin && c.IsActive)
                .ToListAsync();
            foreach (var gc in gcs) groupConfigs[gc.Mt5Group] = gc;
        }

        // Determine which followers to process
        List<ulong> followerLogins;
        if (req.FollowerLogin > 0)
        {
            followerLogins = new List<ulong> { req.FollowerLogin };
        }
        else if (req.UseGroupConfig || perFollowerFeeMap.Count > 0)
        {
            // Group-based or per-follower custom: discover followers from copy-trade history
            followerLogins = await _db.CopyTradeTicketMaps
                .Where(m => (long)m.MasterLogin == (long)req.MasterLogin)
                .Select(m => m.FollowerLogin)
                .Distinct()
                .ToListAsync();
            // If per-follower overrides specified, filter to just those logins
            if (perFollowerFeeMap.Count > 0 && !req.UseGroupConfig)
                followerLogins = followerLogins.Where(fl => perFollowerFeeMap.ContainsKey(fl)).ToList();
            if (!followerLogins.Any())
                return BadRequest(new { error = "No copy-trade records found for this master." });
        }
        else
        {
            followerLogins = await _db.PerformanceFeeConfigs
                .Where(c => (long)c.MasterLogin == (long)req.MasterLogin && c.IsActive)
                .Select(c => c.FollowerLogin)
                .Distinct()
                .ToListAsync();

            if (!followerLogins.Any())
                return BadRequest(new { error = "No active fee configs found for this master." });
        }

        var results = new List<object>();

        // ══════════════════════════════════════════════════════════════
        // PHASE 1: Gather data for all followers (sequential DB reads)
        // ══════════════════════════════════════════════════════════════

        // Pre-load individual configs if needed (batch instead of per-follower)
        Dictionary<ulong, double> individualFeeMap = new();
        if (req.UseIndividualConfig)
        {
            var cfgs = await _db.PerformanceFeeConfigs
                .Where(c => (long)c.MasterLogin == (long)req.MasterLogin && c.IsActive)
                .ToListAsync();
            foreach (var c in cfgs) individualFeeMap[c.FollowerLogin] = c.FeePercent;
        }

        // Batch-load all "since" dates (last OK/manual log per follower)
        var lastLogMap = new Dictionary<ulong, DateTime>();
        if (globalSince == DateTime.MinValue)
        {
            var allLogs = await _db.PerformanceFeeLogs
                .Where(l => (long)l.MasterLogin == (long)req.MasterLogin
                         && followerLogins.Select(f => (long)f).Contains((long)l.FollowerLogin)
                         && (l.Status == "ok" || l.Status == "manual"))
                .GroupBy(l => l.FollowerLogin)
                .Select(g => new { FollowerLogin = g.Key, LastEnd = g.Max(l => l.PeriodEnd) })
                .ToListAsync();
            foreach (var ll in allLogs) lastLogMap[ll.FollowerLogin] = ll.LastEnd;
        }

        // Batch-load all ticket maps for profit calculation
        var allTickets = await _db.CopyTradeTicketMaps
            .Where(m => (long)m.MasterLogin == (long)req.MasterLogin
                     && followerLogins.Select(f => (long)f).Contains((long)m.FollowerLogin)
                     && m.IsClosed && m.CloseProfit.HasValue)
            .Select(m => new { m.FollowerLogin, m.CloseProfit, m.ClosedAt })
            .ToListAsync();

        // Build per-follower work items
        var workItems = new List<(ulong followerLogin, double copiedProfit, int tradeCount,
                                   DateTime periodStart, double usedFeePercent, string followerGroup,
                                   double feeAmount, string? skipReason)>();

        foreach (var followerLogin in followerLogins)
        {
            DateTime since = globalSince;
            if (since == DateTime.MinValue)
                since = lastLogMap.GetValueOrDefault(followerLogin, DateTime.MinValue);

            var fTickets = allTickets
                .Where(t => t.FollowerLogin == followerLogin
                         && (since <= DateTime.MinValue || (t.ClosedAt.HasValue && t.ClosedAt.Value >= since))
                         && (globalUntil >= DateTime.MaxValue || (t.ClosedAt.HasValue && t.ClosedAt.Value <= globalUntil)))
                .ToList();

            double copiedProfit = Math.Round(fTickets.Sum(t => t.CloseProfit ?? 0), 2);
            int tradeCount = fTickets.Count;
            DateTime periodStart = since == DateTime.MinValue
                ? (fTickets.Count > 0 ? fTickets.Min(t => t.ClosedAt ?? now) : now)
                : since;

            double usedFeePercent = req.FeePercent;
            string followerGroup = "";
            string? skipReason = null;

            if (req.UseGroupConfig)
            {
                try { followerGroup = mt5.UserGet(followerLogin).Group ?? ""; } catch { }
                if (groupConfigs.TryGetValue(followerGroup, out var gc))
                    usedFeePercent = gc.FeePercent;
                else if (req.FeePercent <= 0)
                    skipReason = $"No group config for group '{followerGroup}'.";
            }
            else if (req.UseIndividualConfig)
            {
                if (individualFeeMap.TryGetValue(followerLogin, out var indFee))
                    usedFeePercent = indFee;
                else
                    skipReason = $"No active individual fee config found for follower #{followerLogin}.";
            }

            // Per-follower fee override takes highest priority
            if (perFollowerFeeMap.TryGetValue(followerLogin, out var overrideFee))
            {
                usedFeePercent = overrideFee;
                skipReason = null; // clear any skip from group/individual not found
            }

            double feeAmount = skipReason != null ? 0 : Math.Round(copiedProfit * usedFeePercent / 100.0, 2);
            if (feeAmount <= 0 && skipReason == null && copiedProfit <= 0)
                skipReason = $"Follower #{followerLogin} had no positive copied-trade profit in the period.";
            else if (feeAmount <= 0 && skipReason == null)
                skipReason = $"No positive copied profit (profit={copiedProfit:F2}, fee%={usedFeePercent})";

            workItems.Add((followerLogin, copiedProfit, tradeCount, periodStart,
                           usedFeePercent, followerGroup, feeAmount, skipReason));
        }

        // ══════════════════════════════════════════════════════════════
        // PHASE 2: Execute MT5 operations in parallel (8 concurrent)
        // ══════════════════════════════════════════════════════════════

        // Items that need MT5 ops (feeAmount > 0 and not dry run)
        var mt5WorkItems = workItems.Where(w => w.feeAmount > 0).ToList();
        var mt5Results = new System.Collections.Concurrent.ConcurrentDictionary<ulong,
            (ulong followerDealId, ulong masterDealId, string status, string? error)>();

        if (!req.DryRun && mt5WorkItems.Any())
        {
            var semaphore = new SemaphoreSlim(8, 8);
            var tasks = mt5WorkItems.Select(async w =>
            {
                await semaphore.WaitAsync();
                try
                {
                    ulong followerDealId = 0, masterDealId = 0;
                    string status = "ok";
                    string? errorMsg = null;

                    try
                    {
                        if (req.DeductFromFollower)
                        {
                            followerDealId = mt5.Withdraw(w.followerLogin, w.feeAmount,
                                $"{comment} | {w.usedFeePercent}% of {w.copiedProfit:F2} profit");
                            if (followerDealId == 0) { status = "failed"; errorMsg = $"Withdrawal from follower #{w.followerLogin} failed."; }
                        }
                        if (req.CreditToMaster && (status == "ok" || !req.DeductFromFollower))
                        {
                            masterDealId = mt5.Deposit(req.MasterLogin, w.feeAmount,
                                $"{comment} | {w.usedFeePercent}% of {w.copiedProfit:F2} from #{w.followerLogin}");
                            if (masterDealId == 0)
                            {
                                status = "failed";
                                errorMsg = (errorMsg ?? "") + $" Deposit to master #{req.MasterLogin} failed.";
                                // Rollback: re-deposit to follower if withdrawal succeeded
                                if (followerDealId > 0)
                                {
                                    try
                                    {
                                        var rbId = mt5.Deposit(w.followerLogin, w.feeAmount,
                                            $"ROLLBACK: master deposit failed | orig withdraw deal={followerDealId}");
                                        errorMsg += rbId > 0
                                            ? $" Rollback OK (re-deposited to follower, deal={rbId})."
                                            : " CRITICAL: Rollback deposit also failed! Manual intervention required.";
                                    }
                                    catch (Exception rbEx)
                                    {
                                        errorMsg += $" CRITICAL: Rollback failed: {rbEx.Message}";
                                    }
                                }
                            }
                        }
                    }
                    catch (Exception ex) { status = "failed"; errorMsg = ex.Message; }

                    mt5Results[w.followerLogin] = (followerDealId, masterDealId, status, errorMsg);
                }
                finally { semaphore.Release(); }
            });
            await Task.WhenAll(tasks);
        }

        // ══════════════════════════════════════════════════════════════
        // PHASE 3: Collect results and write logs (sequential DB writes)
        // ══════════════════════════════════════════════════════════════

        foreach (var w in workItems)
        {
            if (w.feeAmount <= 0 || w.skipReason != null)
            {
                // Skipped item
                if (!req.DryRun)
                {
                    _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
                    {
                        MasterLogin    = req.MasterLogin,
                        FollowerLogin  = w.followerLogin,
                        FeePercent     = w.skipReason != null && !req.UseGroupConfig && !req.UseIndividualConfig ? w.usedFeePercent : 0,
                        FollowerProfit = w.copiedProfit,
                        FeeAmount      = 0,
                        PeriodStart    = w.periodStart,
                        PeriodEnd      = globalUntil < DateTime.MaxValue ? globalUntil : now,
                        MasterDealId   = 0,
                        FollowerDealId = 0,
                        Status         = "skipped",
                        Notes          = $"{w.skipReason} | {comment}",
                        ProcessedAt    = now
                    });
                }
                results.Add(new
                {
                    followerLogin  = w.followerLogin,
                    followerGroup  = w.followerGroup,
                    status         = "skipped",
                    copiedProfit   = w.copiedProfit,
                    tradeCount     = w.tradeCount,
                    feePercent     = w.usedFeePercent,
                    feeAmount      = 0.0,
                    followerDealId = 0UL,
                    masterDealId   = 0UL,
                    error          = w.skipReason
                });
                continue;
            }

            // Items with fee > 0
            ulong followerDealId = 0, masterDealId = 0;
            string status = req.DryRun ? "preview" : "ok";
            string? errorMsg = null;

            if (!req.DryRun && mt5Results.TryGetValue(w.followerLogin, out var mt5Res))
            {
                followerDealId = mt5Res.followerDealId;
                masterDealId   = mt5Res.masterDealId;
                status         = mt5Res.status;
                errorMsg       = mt5Res.error;
            }

            if (!req.DryRun)
            {
                _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
                {
                    MasterLogin    = req.MasterLogin,
                    FollowerLogin  = w.followerLogin,
                    FeePercent     = w.usedFeePercent,
                    FollowerProfit = w.copiedProfit,
                    FeeAmount      = w.feeAmount,
                    PeriodStart    = w.periodStart,
                    PeriodEnd      = globalUntil < DateTime.MaxValue ? globalUntil : now,
                    MasterDealId   = masterDealId,
                    FollowerDealId = followerDealId,
                    Status         = status == "ok" ? "admin-manual" : "failed",
                    Notes          = errorMsg ?? $"Deduct={req.DeductFromFollower} CreditMaster={req.CreditToMaster} Group={w.followerGroup} Trades={w.tradeCount} | {comment}",
                    ProcessedAt    = now
                });
            }

            results.Add(new
            {
                followerLogin  = w.followerLogin,
                followerGroup  = w.followerGroup,
                status,
                copiedProfit   = w.copiedProfit,
                tradeCount     = w.tradeCount,
                feePercent     = w.usedFeePercent,
                feeAmount      = w.feeAmount,
                followerDealId,
                masterDealId,
                error = errorMsg
            });
        }

        if (!req.DryRun) await _db.SaveChangesAsync();

        var okCount      = results.Count(r => (string)((dynamic)r).status is "ok" or "skipped" or "preview");
        var succeededFee = results
            .Where(r => (string)((dynamic)r).status == "ok")
            .Sum(r => (double)((dynamic)r).feeAmount);

        return Ok(new
        {
            message              = req.DryRun
                ? $"DRY RUN: Would process {followerLogins.Count} follower(s). Estimated fee: ${succeededFee:F2}."
                : $"Processed {followerLogins.Count} follower(s). Fee total: ${succeededFee:F2}.",
            masterLogin          = req.MasterLogin,
            feePercent           = req.FeePercent,
            useGroupConfig       = req.UseGroupConfig,
            useIndividualConfig  = req.UseIndividualConfig,
            dryRun               = req.DryRun,
            deductFromFollower   = req.DeductFromFollower,
            creditToMaster       = req.CreditToMaster,
            results
        });

        } // end try
        finally
        {
            masterLock.Release();
        }
    }

    // ─────────────────────────────────────────────────────────
    // Logs
    // ─────────────────────────────────────────────────────────

    /// <summary>Get all performance-fee payment logs (newest first).</summary>
    [HttpGet("logs")]
    public async Task<IActionResult> GetLogs([FromQuery] int limit = 100)
    {
        var logs = await _db.PerformanceFeeLogs
            .AsNoTracking()
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();
        return Ok(logs);
    }

    /// <summary>Get performance-fee logs for a specific master account.</summary>
    [HttpGet("logs/{masterLogin:long}")]
    public async Task<IActionResult> GetLogsByMaster(ulong masterLogin, [FromQuery] int limit = 100)
    {
        long loginSigned = (long)masterLogin;
        var logs = await _db.PerformanceFeeLogs
            .AsNoTracking()
            .Where(l => (long)l.MasterLogin == loginSigned)
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();
        return Ok(logs);
    }

    /// <summary>
    /// Returns monthly aggregated fee totals for the last 12 months.
    /// Used by the dashboard chart — avoids fetching 500 raw rows to PHP.
    /// </summary>
    [HttpGet("logs/monthly-summary")]
    public async Task<IActionResult> GetMonthlySummary()
    {
        var cutoff = DateTime.UtcNow.AddMonths(-12);
        var rows = await _db.PerformanceFeeLogs
            .AsNoTracking()
            .Where(l => (l.Status == "ok" || l.Status == "manual") && l.FeeAmount > 0 && l.ProcessedAt >= cutoff)
            .Select(l => new { l.ProcessedAt, l.FeeAmount })
            .ToListAsync();

        var months = rows
            .GroupBy(r => r.ProcessedAt.ToString("yyyy-MM"))
            .Select(g => new { month = g.Key, totalFees = Math.Round(g.Sum(r => r.FeeAmount), 2) })
            .OrderBy(x => x.month)
            .ToList();

        return Ok(new { months });
    }

    /// <summary>
    /// Reverse a completed fee payment. Refunds the fee to the follower and
    /// withdraws it from the master, then logs a reversal entry.
    /// </summary>
    [HttpPost("logs/{id}/reverse")]
    public async Task<IActionResult> ReverseLog(long id)
    {
        var log = await _db.PerformanceFeeLogs.FindAsync(id);
        if (log == null)
            return NotFound(new { error = $"Fee log #{id} not found." });
        if (log.Status == "reversed")
            return BadRequest(new { error = "This entry has already been reversed." });
        if (log.Status is "skipped" or "failed" or "preview")
            return BadRequest(new { error = $"Cannot reverse a log with status '{log.Status}'." });
        if (log.FeeAmount <= 0)
            return BadRequest(new { error = "No positive fee amount to reverse." });

        var mt5  = HttpContext.RequestServices.GetRequiredService<MT5WebAPI.Services.MT5ManagerService>();
        var now  = DateTime.UtcNow;
        ulong followerRefundDealId     = 0;
        ulong masterChargebackDealId   = 0;
        string revStatus = "reversed";
        string? revError = null;

        try
        {
            // Refund fee back to follower (if it was originally deducted)
            if (log.FollowerDealId > 0)
            {
                followerRefundDealId = mt5.Deposit(log.FollowerLogin, log.FeeAmount,
                    $"Fee reversal of log #{id} | orig deal #{log.FollowerDealId}");
                if (followerRefundDealId == 0)
                { revStatus = "failed"; revError = $"Refund deposit to follower #{log.FollowerLogin} failed."; }
            }

            // Chargeback from master (if it was originally credited)
            if (log.MasterDealId > 0 && (revStatus == "reversed" || log.FollowerDealId == 0))
            {
                masterChargebackDealId = mt5.Withdraw(log.MasterLogin, log.FeeAmount,
                    $"Fee reversal of log #{id} | orig deal #{log.MasterDealId}");
                if (masterChargebackDealId == 0)
                { revStatus = "failed"; revError = (revError ?? "") + $" Withdrawal from master #{log.MasterLogin} failed."; }
            }
        }
        catch (Exception ex) { revStatus = "failed"; revError = ex.Message; }

        if (revStatus == "reversed")
        {
            log.Status = "reversed";
            log.Notes  = (log.Notes ?? "") + $" | Reversed {now:yyyy-MM-dd HH:mm} UTC";
        }

        _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
        {
            MasterLogin    = log.MasterLogin,
            FollowerLogin  = log.FollowerLogin,
            FeePercent     = log.FeePercent,
            FollowerProfit = 0,
            FeeAmount      = -(log.FeeAmount),
            PeriodStart    = log.PeriodStart,
            PeriodEnd      = log.PeriodEnd,
            MasterDealId   = masterChargebackDealId,
            FollowerDealId = followerRefundDealId,
            Status         = revStatus,
            Notes          = $"Reversal of log #{id}" + (revError != null ? $" | {revError}" : ""),
            ProcessedAt    = now
        });

        await _db.SaveChangesAsync();
        return Ok(new { success = revStatus == "reversed", status = revStatus, error = revError,
                        followerRefundDealId, masterChargebackDealId });
    }

    // ─────────────────────────────────────────────────────────
    // Equity-Based Settlement: preview per-follower equity profit
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Returns current MT5 equity, balance, baseline equity (from last settlement),
    /// calculated profit and suggested fee for every active follower of a master.
    /// Profit = currentEquity - baselineEquity (baseline = balance if never settled).
    /// </summary>
    [HttpGet("equity-summary")]
    public async Task<IActionResult> GetEquitySummary([FromQuery] ulong masterLogin)
    {
        if (masterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        var mt5 = HttpContext.RequestServices.GetRequiredService<MT5ManagerService>();

        // All active fee-config followers for this master
        var followerLogins = await _db.PerformanceFeeConfigs
            .AsNoTracking()
            .Where(c => (long)c.MasterLogin == (long)masterLogin && c.IsActive)
            .Select(c => c.FollowerLogin)
            .Distinct()
            .ToListAsync();

        if (!followerLogins.Any())
            return Ok(new { masterLogin, followers = Array.Empty<object>(),
                            message = "No active fee configs found for this master." });

        // Batch-load all fee configs for this master (avoid N+1)
        var allConfigs = await _db.PerformanceFeeConfigs
            .AsNoTracking()
            .Where(c => (long)c.MasterLogin == (long)masterLogin && c.IsActive)
            .ToDictionaryAsync(c => c.FollowerLogin);

        // Batch-load all baseline equity logs (last equity-ok per follower)
        var allBaselineLogs = await _db.PerformanceFeeLogs
            .AsNoTracking()
            .Where(l => (long)l.MasterLogin == (long)masterLogin
                     && l.Status == "equity-ok"
                     && followerLogins.Select(f => (long)f).Contains((long)l.FollowerLogin))
            .GroupBy(l => l.FollowerLogin)
            .Select(g => new { FollowerLogin = g.Key, LastLog = g.OrderByDescending(l => l.ProcessedAt).First() })
            .ToListAsync();
        var baselineLogMap = allBaselineLogs.ToDictionary(x => x.FollowerLogin, x => x.LastLog);

        var now = DateTime.UtcNow;
        var results = new List<object>();

        foreach (var fl in followerLogins)
        {
            // Individual fee config for this follower (from batch)
            double feePercent = allConfigs.TryGetValue(fl, out var cfg) ? cfg.FeePercent : 0;

            // Find baseline equity from the last REAL equity settlement only (not dry-run previews)
            double baselineEquity = 0;
            if (baselineLogMap.TryGetValue(fl, out var lastLog) && lastLog.Notes != null)
            {
                var m = Regex.Match(lastLog.Notes, @"equity_now=([\d.]+)");
                if (m.Success && double.TryParse(m.Groups[1].Value,
                        System.Globalization.NumberStyles.Any,
                        System.Globalization.CultureInfo.InvariantCulture, out var e))
                    baselineEquity = e;
            }

            // Fetch live equity from MT5
            double equity = 0, balance = 0;
            string name = "", group = "";
            string? fetchError = null;
            try
            {
                var acct  = mt5.GetAccountInfo(fl);
                equity    = acct.Equity;
                balance   = acct.Balance;
                name      = acct.Name;
                group     = acct.Group;
            }
            catch (Exception ex) { fetchError = ex.Message; }

            // If no prior equity-settle, use current balance as baseline
            if (baselineEquity <= 0)
                baselineEquity = balance;

            double profit       = Math.Round(equity - baselineEquity, 2);
            double suggestedFee = profit > 0 ? Math.Round(profit * feePercent / 100.0, 2) : 0;

            results.Add(new
            {
                followerLogin  = fl,
                followerName   = name,
                followerGroup  = group,
                equity,
                balance,
                baselineEquity,
                profit,
                feePercent,
                suggestedFee,
                configId       = cfg?.Id,
                error          = fetchError
            });
        }

        return Ok(new { masterLogin, asOf = now, followers = results });
    }

    // ─────────────────────────────────────────────────────────
    // Equity-Based Settlement: execute per-follower deductions
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Settles per-follower fees based on equity growth (not closed-trade profit).
    /// Each follower entry specifies profit, fee%, and the equity snapshot for audit.
    /// </summary>
    [HttpPost("equity-settle")]
    public async Task<IActionResult> EquitySettle([FromBody] EquitySettleRequest req)
    {
        if (req.MasterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });
        if (!req.DeductFromFollower && !req.CreditToMaster)
            return BadRequest(new { error = "At least one of deductFromFollower or creditToMaster must be true." });
        if (req.Followers == null || req.Followers.Count == 0)
            return BadRequest(new { error = "followers list is empty." });

        // ── Duplicate prevention: acquire per-master lock ─────────────────
        var eqLock = _settleLocks.GetOrAdd(req.MasterLogin, _ => new SemaphoreSlim(1, 1));
        if (!await eqLock.WaitAsync(TimeSpan.Zero))
            return Conflict(new { error = "A settlement is already in progress for this master. Please wait." });

        try
        {

        if (!req.DryRun)
        {
            var recentCutoff = DateTime.UtcNow.Subtract(_duplicateWindow);
            var recentLog = await _db.PerformanceFeeLogs
                .Where(l => (long)l.MasterLogin == (long)req.MasterLogin
                         && l.ProcessedAt >= recentCutoff
                         && l.Notes != null && l.Notes.Contains("equity-settle")
                         && (l.Status == "ok" || l.Status == "admin-manual"))
                .OrderByDescending(l => l.ProcessedAt)
                .FirstOrDefaultAsync();
            if (recentLog != null)
                return Conflict(new {
                    error = $"An equity settlement for this master was already processed {(int)(DateTime.UtcNow - recentLog.ProcessedAt).TotalSeconds}s ago (log #{recentLog.Id}). Wait {_duplicateWindow.TotalSeconds}s to avoid duplicates.",
                    recentLogId = recentLog.Id,
                    processedAt = recentLog.ProcessedAt
                });
        }

        var mt5     = HttpContext.RequestServices.GetRequiredService<MT5ManagerService>();
        var comment = string.IsNullOrWhiteSpace(req.Comment) ? "Equity-based fee settlement" : req.Comment;
        var now     = DateTime.UtcNow;
        var results = new List<object>();

        foreach (var f in req.Followers)
        {
            double feeAmount = Math.Round(f.EquityProfit * f.FeePercent / 100.0, 2);

            if (feeAmount <= 0)
            {
                if (!req.DryRun)
                {
                    _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
                    {
                        MasterLogin    = req.MasterLogin,
                        FollowerLogin  = f.FollowerLogin,
                        FeePercent     = f.FeePercent,
                        FollowerProfit = f.EquityProfit,
                        FeeAmount      = 0,
                        PeriodStart    = now,
                        PeriodEnd      = now,
                        Status         = "skipped",
                        Notes          = $"equity-settle | baseline={f.BaselineEquity:F2} | equity_now={f.CurrentEquity:F2} | no positive profit | {comment}",
                        ProcessedAt    = now
                    });
                }
                results.Add(new { followerLogin = f.FollowerLogin, status = "skipped",
                                  feeAmount = 0.0, profit = f.EquityProfit });
                continue;
            }

            ulong followerDealId = 0, masterDealId = 0;
            string status = req.DryRun ? "preview" : "equity-ok";
            string? errorMsg = null;

            if (!req.DryRun)
            {
                try
                {
                    if (req.DeductFromFollower)
                    {
                        followerDealId = mt5.Withdraw(f.FollowerLogin, feeAmount,
                            $"{comment} | {f.FeePercent}% of equity profit {f.EquityProfit:F2}");
                        if (followerDealId == 0) { status = "failed"; errorMsg = $"Withdrawal from #{f.FollowerLogin} failed."; }
                    }

                    if (req.CreditToMaster && (status == "equity-ok" || !req.DeductFromFollower))
                    {
                        masterDealId = mt5.Deposit(req.MasterLogin, feeAmount,
                            $"{comment} | {f.FeePercent}% of equity profit {f.EquityProfit:F2} from #{f.FollowerLogin}");
                        if (masterDealId == 0)
                        {
                            status = "failed";
                            errorMsg += $" Deposit to master failed.";
                            // Rollback: re-deposit to follower if withdrawal succeeded
                            if (followerDealId > 0)
                            {
                                try
                                {
                                    var rbId = mt5.Deposit(f.FollowerLogin, feeAmount,
                                        $"ROLLBACK: master deposit failed | orig withdraw deal={followerDealId}");
                                    errorMsg += rbId > 0
                                        ? $" Rollback OK (re-deposited to follower, deal={rbId})."
                                        : " CRITICAL: Rollback also failed! Manual intervention required.";
                                }
                                catch (Exception rbEx)
                                {
                                    errorMsg += $" CRITICAL: Rollback failed: {rbEx.Message}";
                                }
                            }
                        }
                    }
                }
                catch (Exception ex) { status = "failed"; errorMsg = ex.Message; }

                _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
                {
                    MasterLogin    = req.MasterLogin,
                    FollowerLogin  = f.FollowerLogin,
                    FeePercent     = f.FeePercent,
                    FollowerProfit = f.EquityProfit,
                    FeeAmount      = feeAmount,
                    PeriodStart    = now,
                    PeriodEnd      = now,
                    MasterDealId   = masterDealId,
                    FollowerDealId = followerDealId,
                    Status         = status,
                    Notes          = $"equity-settle | baseline={f.BaselineEquity:F2} | equity_now={f.CurrentEquity:F2} | {comment}" +
                                     (errorMsg != null ? $" | ERROR: {errorMsg}" : ""),
                    ProcessedAt    = now
                });
            }
            else
            {
                // Dry run — log preview entry WITHOUT equity_now so it cannot become a baseline
                _db.PerformanceFeeLogs.Add(new PerformanceFeeLog
                {
                    MasterLogin    = req.MasterLogin,
                    FollowerLogin  = f.FollowerLogin,
                    FeePercent     = f.FeePercent,
                    FollowerProfit = f.EquityProfit,
                    FeeAmount      = feeAmount,
                    PeriodStart    = now,
                    PeriodEnd      = now,
                    Status         = "preview",
                    Notes          = $"[DRY RUN] equity-settle | baseline={f.BaselineEquity:F2} | would_deduct={feeAmount:F2} | {comment}",
                    ProcessedAt    = now
                });
            }

            results.Add(new { followerLogin = f.FollowerLogin, status, feeAmount,
                              profit = f.EquityProfit, feePercent = f.FeePercent,
                              followerDealId, masterDealId, error = errorMsg });
        }

        await _db.SaveChangesAsync();
        return Ok(new { masterLogin = req.MasterLogin, dryRun = req.DryRun, results });

        } // try
        finally { eqLock.Release(); }
    }
}

// ─────────────────────────────────────────────────────────────────────────
// Request DTO
// ─────────────────────────────────────────────────────────────────────────
public record CreateFeeConfigRequest(
    ulong  MasterLogin,
    ulong  FollowerLogin,
    double FeePercent,
    string Schedule,      // "daily" | "weekly" | "monthly"
    int    ScheduleHour,  // 0–23 (UTC)
    int    ScheduleDay,   // 1–28 for monthly; 1=Mon…7=Sun for weekly; ignored for daily
    bool   IsActive = true
);

public record ManualCreditRequest(
    ulong  MasterLogin,
    ulong  FollowerLogin,   // 0 = not tied to a specific follower
    double Amount,
    string Comment = ""
);

/// <summary>Per-follower fee override: admin specifies a custom fee % for each follower.</summary>
public record FollowerFeeOverride(
    ulong  FollowerLogin,
    double FeePercent             // 0-100
);

public record AdminSettleRequest(
    ulong   MasterLogin,
    ulong   FollowerLogin,           // 0 = ALL active followers for this master
    double  FeePercent,              // % of copied-trade profit; 0 = auto from group/individual config
    bool    DeductFromFollower,      // true = withdraw calculated fee from follower MT5 account
    bool    CreditToMaster,          // true = deposit calculated fee into master MT5 account
    bool    UseGroupConfig      = false, // true = look up fee% per follower's MT5 group
    bool    UseIndividualConfig = false, // true = use each follower's own PerformanceFeeConfig.FeePercent
    bool    DryRun              = false, // true = preview only – calculate fees but make NO MT5 balance changes
    string? SinceDate = null,        // null = since last settlement for each pair
    string? UntilDate = null,        // null = up to now; ISO date = trades closed on/before this date
    string  Comment   = "",
    List<FollowerFeeOverride>? PerFollowerFees = null  // optional per-follower fee overrides
);

public record GroupFeeConfigRequest(
    ulong  MasterLogin,
    string Mt5Group,
    double FeePercent,
    bool   IsActive = true
);

/// <summary>Per-follower override for equity-based settlement.</summary>
public record EquityFollowerOverride(
    ulong  FollowerLogin,
    double EquityProfit,      // Profit amount used for fee calc (equity - baseline)
    double FeePercent,        // Fee% for this follower
    double CurrentEquity,     // Current MT5 equity (for audit)
    double BaselineEquity     // Baseline equity (for audit)
);

/// <summary>Request body for POST /api/performancefee/equity-settle.</summary>
public record EquitySettleRequest(
    ulong  MasterLogin,
    bool   DeductFromFollower,
    bool   CreditToMaster,
    bool   DryRun = false,
    string Comment = "",
    List<EquityFollowerOverride>? Followers = null
);
