using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class CopyTradingController : ControllerBase
{
    private readonly AppDbContext _db;
    private readonly CopyTradingService _copyEngine;
    private readonly MT5ManagerService _mt5;

    public CopyTradingController(AppDbContext db, CopyTradingService copyEngine, MT5ManagerService mt5)
    {
        _db = db;
        _copyEngine = copyEngine;
        _mt5 = mt5;
    }

    /// <summary>Get copy trading engine status</summary>
    [HttpGet("status")]
    public IActionResult GetStatus()
    {
        return Ok(new
        {
            isRunning = _copyEngine.IsRunning,
            isPaused = _copyEngine.IsPaused,
            lastPollTime = _copyEngine.LastPollTime,
            activeSubscriptions = _copyEngine.ActiveSubscriptions,
            totalCopiedTrades = _copyEngine.TotalCopiedTrades,
            totalClosedTrades = _copyEngine.TotalClosedTrades,
            totalFailedTrades = _copyEngine.TotalFailedTrades,
            lastError = _copyEngine.LastError,
            mt5Connected = _mt5.IsConnected,
            mt5Server = _mt5.ConnectedServer
        });
    }

    /// <summary>Pause the copy trading engine (stops copying new trades)</summary>
    [HttpPost("stop")]
    public IActionResult StopEngine()
    {
        _copyEngine.Pause();
        return Ok(new { message = "Copy trading engine paused", isPaused = true });
    }

    /// <summary>Resume the copy trading engine</summary>
    [HttpPost("start")]
    public IActionResult StartEngine()
    {
        _copyEngine.Resume();
        return Ok(new { message = "Copy trading engine resumed", isPaused = false });
    }

    /// <summary>Get all copy trading subscriptions (lightweight — no per-account MT5 calls)</summary>
    [HttpGet("subscriptions")]
    public async Task<IActionResult> GetSubscriptions()
    {
        var configs = await _db.CopyTradeConfigs.AsNoTracking().ToListAsync();

        return Ok(new { count = configs.Count, subscriptions = configs });
    }

    /// <summary>Get subscriptions for a specific master account</summary>
    [HttpGet("subscriptions/master/{masterLogin}")]
    public async Task<IActionResult> GetByMaster(ulong masterLogin)
    {
        var configs = await _db.CopyTradeConfigs
            .Where(c => c.MasterLogin == masterLogin)
            .ToListAsync();
        return Ok(new { masterLogin, count = configs.Count, subscriptions = configs });
    }

    /// <summary>Get subscriptions for a specific follower account</summary>
    [HttpGet("subscriptions/follower/{followerLogin}")]
    public async Task<IActionResult> GetByFollower(ulong followerLogin)
    {
        var configs = await _db.CopyTradeConfigs
            .Where(c => c.FollowerLogin == followerLogin)
            .ToListAsync();
        return Ok(new { followerLogin, count = configs.Count, subscriptions = configs });
    }

    /// <summary>Create a new copy trading subscription (master → follower)</summary>
    [HttpPost("subscribe")]
    public async Task<IActionResult> Subscribe([FromBody] CopyTradeSetupRequest request)
    {
        // Validation: Model state (Range, Required, etc.)
        if (!ModelState.IsValid)
            return BadRequest(new { message = "Validation failed", errors = ModelState.Values.SelectMany(v => v.Errors).Select(e => e.ErrorMessage) });

        // Validation: MinLots <= MaxLots (when MaxLots is set)
        if (request.MaxLots > 0 && request.MinLots > request.MaxLots)
            return BadRequest(new { message = "MinLots cannot be greater than MaxLots" });

        // Check for duplicate
        var existing = await _db.CopyTradeConfigs
            .FirstOrDefaultAsync(c => c.MasterLogin == request.MasterLogin && c.FollowerLogin == request.FollowerLogin);

        if (existing != null)
            return BadRequest(new { message = "Subscription already exists", id = existing.Id });

        if (request.MasterLogin == request.FollowerLogin)
            return BadRequest(new { message = "Master and follower cannot be the same account" });

        var config = new CopyTradeConfig
        {
            MasterLogin = request.MasterLogin,
            FollowerLogin = request.FollowerLogin,
            FollowerName = request.FollowerName,
            FixedLots = request.FixedLots,
            LotMultiplier = request.LotMultiplier,
            MaxLots = request.MaxLots,
            MinLots = request.MinLots,
            Reverse = request.Reverse,
            CopySLTP = request.CopySLTP,
            SymbolFilter = request.SymbolFilter,
            CopyMode = request.CopyMode,
            AdminFeePercent = request.AdminFeePercent,
            InstantFeePercent = request.InstantFeePercent,
            IsActive = true,
            CreatedAt = DateTime.UtcNow
        };

        _db.CopyTradeConfigs.Add(config);
        await _db.SaveChangesAsync();
        _copyEngine.InvalidateConfigCache();

        return Ok(new { message = "Subscription created", subscription = config });
    }

    /// <summary>Update copy trading subscription settings</summary>
    [HttpPut("subscriptions/{id}")]
    public async Task<IActionResult> UpdateSubscription(int id, [FromBody] CopyTradeUpdateRequest request)
    {
        // Validation: Model state (Range, Required, etc.)
        if (!ModelState.IsValid)
            return BadRequest(new { message = "Validation failed", errors = ModelState.Values.SelectMany(v => v.Errors).Select(e => e.ErrorMessage) });

        var config = await _db.CopyTradeConfigs.FindAsync(id);
        if (config == null)
            return NotFound(new { message = "Subscription not found" });

        // Calculate effective MinLots and MaxLots after update
        var newMinLots = request.MinLots ?? config.MinLots;
        var newMaxLots = request.MaxLots ?? config.MaxLots;
        if (newMaxLots > 0 && newMinLots > newMaxLots)
            return BadRequest(new { message = "MinLots cannot be greater than MaxLots" });

        if (request.FixedLots.HasValue) config.FixedLots = request.FixedLots.Value;
        if (request.LotMultiplier.HasValue) config.LotMultiplier = request.LotMultiplier.Value;
        if (request.MaxLots.HasValue) config.MaxLots = request.MaxLots.Value;
        if (request.MinLots.HasValue) config.MinLots = request.MinLots.Value;
        if (request.Reverse.HasValue) config.Reverse = request.Reverse.Value;
        if (request.CopySLTP.HasValue) config.CopySLTP = request.CopySLTP.Value;
        if (request.SymbolFilter != null) config.SymbolFilter = request.SymbolFilter;
        if (request.CopyMode != null) config.CopyMode = request.CopyMode;
        if (request.FollowerName != null) config.FollowerName = request.FollowerName;
        if (request.IsActive.HasValue) config.IsActive = request.IsActive.Value;
        if (request.AdminFeePercent.HasValue)
            config.AdminFeePercent = request.AdminFeePercent.Value;
        if (request.InstantFeePercent.HasValue)
            config.InstantFeePercent = request.InstantFeePercent.Value;
        config.UpdatedAt = DateTime.UtcNow;

        await _db.SaveChangesAsync();
        _copyEngine.InvalidateConfigCache();
        return Ok(new { message = "Subscription updated", subscription = config });
    }

    /// <summary>Delete (unsubscribe) a copy trading subscription</summary>
    [HttpDelete("subscriptions/{id}")]
    public async Task<IActionResult> Unsubscribe(int id)
    {
        var config = await _db.CopyTradeConfigs.FindAsync(id);
        if (config == null)
            return NotFound(new { message = "Subscription not found" });

        _db.CopyTradeConfigs.Remove(config);
        await _db.SaveChangesAsync();
        _copyEngine.InvalidateConfigCache();

        return Ok(new { message = "Subscription removed", id });
    }

    /// <summary>Pause a copy trading subscription</summary>
    [HttpPost("subscriptions/{id}/pause")]
    public async Task<IActionResult> Pause(int id)
    {
        var config = await _db.CopyTradeConfigs.FindAsync(id);
        if (config == null)
            return NotFound(new { message = "Subscription not found" });

        config.IsActive = false;
        config.UpdatedAt = DateTime.UtcNow;
        await _db.SaveChangesAsync();
        _copyEngine.InvalidateConfigCache();

        return Ok(new { message = "Subscription paused", id });
    }

    /// <summary>Resume a paused copy trading subscription</summary>
    [HttpPost("subscriptions/{id}/resume")]
    public async Task<IActionResult> Resume(int id)
    {
        var config = await _db.CopyTradeConfigs.FindAsync(id);
        if (config == null)
            return NotFound(new { message = "Subscription not found" });

        config.IsActive = true;
        config.UpdatedAt = DateTime.UtcNow;
        await _db.SaveChangesAsync();
        _copyEngine.InvalidateConfigCache();

        return Ok(new { message = "Subscription resumed", id });
    }

    /// <summary>Get copy trade logs (recent activity)</summary>
    [HttpGet("logs")]
    public async Task<IActionResult> GetLogs([FromQuery] int limit = 100)
    {
        var logs = await _db.CopyTradeLogs
            .AsNoTracking()
            .OrderByDescending(l => l.Timestamp)
            .Take(limit)
            .ToListAsync();

        return Ok(new { count = logs.Count, logs });
    }

    /// <summary>Get only failed/missed copy trade logs with optional filters</summary>
    [HttpGet("missed")]
    public async Task<IActionResult> GetMissed(
        [FromQuery] ulong? masterLogin   = null,
        [FromQuery] ulong? followerLogin = null,
        [FromQuery] string? from         = null,
        [FromQuery] string? to           = null,
        [FromQuery] int limit            = 500)
    {
        var query = _db.CopyTradeLogs
            .AsNoTracking()
            .Where(l => !l.Success);

        if (masterLogin.HasValue && masterLogin.Value > 0)
            query = query.Where(l => l.MasterLogin == masterLogin.Value);
        if (followerLogin.HasValue && followerLogin.Value > 0)
            query = query.Where(l => l.FollowerLogin == followerLogin.Value);
        if (DateTime.TryParse(from, out var fromDt))
            query = query.Where(l => l.Timestamp >= fromDt);
        if (DateTime.TryParse(to,   out var toDt))
            query = query.Where(l => l.Timestamp <= toDt.AddDays(1));

        var logs = await query
            .OrderByDescending(l => l.Timestamp)
            .Take(limit)
            .ToListAsync();

        var summary = new
        {
            total            = logs.Count,
            uniqueFollowers  = logs.Select(l => l.FollowerLogin).Distinct().Count(),
            uniqueMasters    = logs.Select(l => l.MasterLogin).Distinct().Count(),
            topErrors        = logs
                .Where(l => !string.IsNullOrEmpty(l.ErrorMessage))
                .GroupBy(l => l.ErrorMessage!)
                .OrderByDescending(g => g.Count())
                .Take(5)
                .Select(g => new { error = g.Key, count = g.Count() })
                .ToList()
        };

        return Ok(new { count = logs.Count, summary, logs });
    }

    /// <summary>
    /// For a given master, return coverage of every open position:
    /// which subscribers have a copy opened and which are missing one.
    /// </summary>
    [HttpGet("coverage")]
    public async Task<IActionResult> GetCoverage([FromQuery] ulong? masterLogin = null)
    {
        // Open ticket maps (limit to master if specified)
        var mapQuery = _db.CopyTradeTicketMaps.AsNoTracking().Where(m => !m.IsClosed);
        if (masterLogin.HasValue && masterLogin.Value > 0)
            mapQuery = mapQuery.Where(m => m.MasterLogin == masterLogin.Value);
        var openMaps = await mapQuery.ToListAsync();

        // Active subscriptions
        var subQuery = _db.CopyTradeConfigs.AsNoTracking().Where(c => c.IsActive);
        if (masterLogin.HasValue && masterLogin.Value > 0)
            subQuery = subQuery.Where(c => c.MasterLogin == masterLogin.Value);
        var subs = await subQuery.ToListAsync();

        // Master tickets that exist in open maps
        var masterTicketKeys = openMaps.Select(m => m.MasterTicket).Distinct().ToList();

        // For each master ticket, look up last failure per follower
        var failedLogs = masterTicketKeys.Count > 0
            ? await _db.CopyTradeLogs
                .AsNoTracking()
                .Where(l => !l.Success && masterTicketKeys.Contains(l.MasterTicket))
                .OrderByDescending(l => l.Timestamp)
                .ToListAsync()
            : new System.Collections.Generic.List<CopyTradeLog>();

        // Build per master-ticket coverage
        var coverage = openMaps
            .GroupBy(m => new { m.MasterLogin, m.MasterTicket, m.Symbol, m.Action, m.MasterVolume })
            .Select(g =>
            {
                var masterLog  = g.Key.MasterLogin;
                var ticket     = g.Key.MasterTicket;
                var copiedFollowers = g.Select(m => m.FollowerLogin).ToHashSet();
                var subscribedFollowers = subs
                    .Where(s => s.MasterLogin == masterLog)
                    .Select(s => s.FollowerLogin)
                    .ToList();

                var copied = g.Select(m => new
                {
                    followerLogin  = m.FollowerLogin,
                    followerTicket = m.FollowerTicket,
                    followerVolume = m.FollowerVolume,
                    openedAt       = m.OpenedAt,
                    status         = "copied"
                }).ToList<object>();

                var missed = subscribedFollowers
                    .Where(fl => !copiedFollowers.Contains(fl))
                    .Select(fl =>
                    {
                        var lastErr = failedLogs
                            .Where(l => l.FollowerLogin == fl && l.MasterTicket == ticket)
                            .FirstOrDefault();
                        return (object)new
                        {
                            followerLogin  = fl,
                            followerTicket = (ulong)0,
                            followerVolume = 0.0,
                            openedAt       = lastErr?.Timestamp,
                            status         = "missed",
                            errorMessage   = lastErr?.ErrorMessage ?? "No attempt logged"
                        };
                    }).ToList<object>();

                return new
                {
                    masterLogin   = masterLog,
                    masterTicket  = ticket,
                    symbol        = g.Key.Symbol,
                    action        = g.Key.Action,
                    masterVolume  = g.Key.MasterVolume,
                    copiedCount   = copied.Count,
                    missedCount   = missed.Count,
                    totalExpected = copied.Count + missed.Count,
                    firstOpenedAt = g.Min(m => m.OpenedAt),
                    followers     = copied.Concat(missed).ToList()
                };
            })
            .OrderBy(x => x.masterLogin)
            .ThenBy(x => x.firstOpenedAt)
            .ToList();

        return Ok(new
        {
            masterLogin,
            totalOpenTrades  = coverage.Count,
            totalCopied      = coverage.Sum(c => c.copiedCount),
            totalMissed      = coverage.Sum(c => c.missedCount),
            coverage
        });
    }

    /// <summary>Get copy trade logs for a specific master</summary>
    [HttpGet("logs/master/{masterLogin}")]
    public async Task<IActionResult> GetLogsByMaster(ulong masterLogin, [FromQuery] int limit = 100)
    {
        var logs = await _db.CopyTradeLogs
            .AsNoTracking()
            .Where(l => l.MasterLogin == masterLogin)
            .OrderByDescending(l => l.Timestamp)
            .Take(limit)
            .ToListAsync();

        return Ok(new { masterLogin, count = logs.Count, logs });
    }

    /// <summary>Get copy trade logs for a specific follower</summary>
    [HttpGet("logs/follower/{followerLogin}")]
    public async Task<IActionResult> GetLogsByFollower(ulong followerLogin, [FromQuery] int limit = 100)
    {
        var logs = await _db.CopyTradeLogs
            .AsNoTracking()
            .Where(l => l.FollowerLogin == followerLogin)
            .OrderByDescending(l => l.Timestamp)
            .Take(limit)
            .ToListAsync();

        return Ok(new { followerLogin, count = logs.Count, logs });
    }

    /// <summary>Get open ticket maps (master position → follower position mapping)</summary>
    [HttpGet("ticket-maps")]
    public async Task<IActionResult> GetTicketMaps([FromQuery] ulong? masterLogin, [FromQuery] bool openOnly = true)
    {
        var query = _db.CopyTradeTicketMaps.AsQueryable();
        if (masterLogin.HasValue)
            query = query.Where(m => m.MasterLogin == masterLogin.Value);
        if (openOnly)
            query = query.Where(m => !m.IsClosed);

        var maps = await query.OrderByDescending(m => m.OpenedAt).Take(500).ToListAsync();
        return Ok(new { count = maps.Count, ticketMaps = maps });
    }

    /// <summary>Get performance stats per subscription (DB-aggregated)</summary>
    [HttpGet("performance")]
    public async Task<IActionResult> GetPerformance()
    {
        var bySubscription = await _db.CopyTradeTicketMaps
            .AsNoTracking()
            .Where(m => m.IsClosed && m.CloseProfit.HasValue)
            .GroupBy(m => new { m.MasterLogin, m.FollowerLogin })
            .Select(g => new
            {
                masterLogin = g.Key.MasterLogin,
                followerLogin = g.Key.FollowerLogin,
                totalTrades = g.Count(),
                totalProfit = Math.Round(g.Sum(m => m.CloseProfit ?? 0), 2),
                winningTrades = g.Count(m => (m.CloseProfit ?? 0) > 0),
                losingTrades = g.Count(m => (m.CloseProfit ?? 0) < 0),
                bestTrade = Math.Round(g.Max(m => m.CloseProfit ?? 0), 2),
                worstTrade = Math.Round(g.Min(m => m.CloseProfit ?? 0), 2),
                avgProfit = Math.Round(g.Average(m => m.CloseProfit ?? 0), 2)
            })
            .ToListAsync();

        // Add win rate (calculated in memory since it's simple math)
        var results = bySubscription.Select(x => new
        {
            x.masterLogin, x.followerLogin, x.totalTrades, x.totalProfit,
            x.winningTrades, x.losingTrades,
            winRate = x.totalTrades > 0 ? Math.Round(100.0 * x.winningTrades / x.totalTrades, 1) : 0,
            x.bestTrade, x.worstTrade, x.avgProfit
        }).OrderByDescending(x => x.totalProfit).ToList();

        var openMapsCount = await _db.CopyTradeTicketMaps.CountAsync(m => !m.IsClosed);
        var closedCount = await _db.CopyTradeTicketMaps.CountAsync(m => m.IsClosed);
        var totalProfit = bySubscription.Sum(x => x.totalProfit);

        return Ok(new
        {
            openPositions = openMapsCount,
            closedPositions = closedCount,
            totalProfit = Math.Round(totalProfit, 2),
            subscriptions = results
        });
    }

    /// <summary>Get performance for a specific follower</summary>
    [HttpGet("performance/{followerLogin}")]
    public async Task<IActionResult> GetFollowerPerformance(ulong followerLogin)
    {
        var maps = await _db.CopyTradeTicketMaps
            .Where(m => m.FollowerLogin == followerLogin)
            .OrderByDescending(m => m.OpenedAt)
            .ToListAsync();

        var openPositions = maps.Where(m => !m.IsClosed).ToList();
        var closedPositions = maps.Where(m => m.IsClosed).ToList();

        return Ok(new
        {
            followerLogin,
            openCount = openPositions.Count,
            closedCount = closedPositions.Count,
            totalProfit = Math.Round(closedPositions.Sum(m => m.CloseProfit ?? 0), 2),
            openPositions = openPositions.Select(m => new
            {
                m.MasterTicket, m.FollowerTicket, m.Symbol, m.Action,
                m.MasterVolume, m.FollowerVolume, m.OpenedAt
            }),
            recentClosed = closedPositions.Take(50).Select(m => new
            {
                m.MasterTicket, m.FollowerTicket, m.Symbol, m.Action,
                m.MasterVolume, m.FollowerVolume, m.CloseProfit, m.OpenedAt, m.ClosedAt
            })
        });
    }

    /// <summary>Dashboard summary for the copier</summary>
    [HttpGet("dashboard")]
    public async Task<IActionResult> GetDashboard()
    {
        var totalSubs = await _db.CopyTradeConfigs.CountAsync();
        var activeSubs = await _db.CopyTradeConfigs.CountAsync(c => c.IsActive);
        var openMaps = await _db.CopyTradeTicketMaps.CountAsync(m => !m.IsClosed);
        var closedCount = await _db.CopyTradeTicketMaps.CountAsync(m => m.IsClosed);
        var totalProfit = await _db.CopyTradeTicketMaps
            .Where(m => m.IsClosed && m.CloseProfit.HasValue)
            .SumAsync(m => m.CloseProfit ?? 0);
        var todayLogs = await _db.CopyTradeLogs.CountAsync(l => l.Timestamp > DateTime.UtcNow.Date);
        var failedToday = await _db.CopyTradeLogs.CountAsync(l => l.Timestamp > DateTime.UtcNow.Date && !l.Success);

        var masters = await _db.CopyTradeConfigs.Select(c => c.MasterLogin).Distinct().CountAsync();

        return Ok(new
        {
            engine = new
            {
                isRunning = _copyEngine.IsRunning,
                lastPoll = _copyEngine.LastPollTime,
                mt5Connected = _mt5.IsConnected
            },
            subscriptions = new { total = totalSubs, active = activeSubs },
            positions = new { open = openMaps, closed = closedCount },
            profit = new { total = Math.Round(totalProfit, 2) },
            today = new { trades = todayLogs, failed = failedToday },
            masters,
            copiedTotal = _copyEngine.TotalCopiedTrades,
            closedTotal = _copyEngine.TotalClosedTrades,
            failedTotal = _copyEngine.TotalFailedTrades
        });
    }

    // ══════════════════════════════════════════════════════════════
    // TRADE CLEANUP (delete trade history + reverse balance)
    // ══════════════════════════════════════════════════════════════

    /// <summary>
    /// List closed copy trades for a given follower (or all followers) within a date range.
    /// Used by the cleanup UI to let the user pick which trades to erase.
    /// </summary>
    [HttpGet("trades/closed")]
    public async Task<IActionResult> GetClosedTrades(
        [FromQuery] ulong? followerLogin = null,
        [FromQuery] int days = 7)
    {
        var since = DateTime.UtcNow.AddDays(-days);
        var query = _db.CopyTradeTicketMaps
            .AsNoTracking()
            .Where(m => m.IsClosed && m.ClosedAt >= since);

        if (followerLogin.HasValue && followerLogin.Value > 0)
            query = query.Where(m => m.FollowerLogin == followerLogin.Value);

        var maps = await query
            .OrderByDescending(m => m.ClosedAt)
            .ToListAsync();

        return Ok(new { success = true, count = maps.Count, trades = maps });
    }

    /// <summary>
    /// Preview what will happen when a trade is erased — shows deals that will be deleted
    /// and the balance adjustment amount. No changes are made.
    /// </summary>
    [HttpGet("trades/erase-preview/{mapId:int}")]
    public async Task<IActionResult> PreviewErase(int mapId)
    {
        var map = await _db.CopyTradeTicketMaps.AsNoTracking().FirstOrDefaultAsync(m => m.Id == mapId);
        if (map == null)
            return NotFound(new { success = false, message = "Trade map not found" });

        try
        {
            var preview = BuildErasePreview(map);
            return Ok(new { success = true, preview });
        }
        catch (Exception ex)
        {
            return Ok(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Erase a closed copy trade completely:
    ///   1. Delete all MT5 deals for the follower position (open + close deals)
    ///   2. Reverse the net P&L via a balance correction
    ///   3. Delete the balance correction deal so no trace remains
    ///   4. Remove the CopyTradeTicketMap record from the DB
    /// </summary>
    [HttpPost("trades/erase")]
    public async Task<IActionResult> EraseTrade([FromBody] EraseTradeRequest req)
    {
        if (req.MapId <= 0)
            return BadRequest(new { success = false, message = "mapId is required" });

        var map = await _db.CopyTradeTicketMaps.FirstOrDefaultAsync(m => m.Id == req.MapId);
        if (map == null)
            return NotFound(new { success = false, message = "Trade map not found" });

        var steps = new List<string>();
        var errors = new List<string>();

        try
        {
            // ── Step 1: Find all deals for this follower position ──
            // Use a broad 90-day window so we're not tripped up by clock differences
            // between the .NET server and the MT5 server. Position ID filter is specific enough.
            var deals  = _mt5.GetDeals(map.FollowerLogin, days: 90);
            var posDeals = deals.Where(d => d.PositionId == map.FollowerTicket).ToList();

            if (!posDeals.Any())
                steps.Add($"No deals found for position {map.FollowerTicket} — balance correction only");

            // ── Step 2: Calculate net P&L to reverse (profit + swap + commission) ──
            double netPnl = posDeals.Sum(d => d.Profit + d.Swap + d.Commission);
            // Fallback to stored value if deals not found
            if (!posDeals.Any() && map.CloseProfit.HasValue)
                netPnl = map.CloseProfit.Value;

            // ── Step 3: Delete the position deals ──
            foreach (var deal in posDeals)
            {
                try
                {
                    _mt5.DeleteDeal(deal.DealId);
                    steps.Add($"Deleted deal {deal.DealId} ({deal.Entry} {deal.Price:F5} P&L={deal.Profit:F2})");
                }
                catch (Exception ex)
                {
                    errors.Add($"DeleteDeal {deal.DealId}: {ex.Message}");
                }
            }

            // ── Step 4: Reverse the balance ──
            if (Math.Abs(netPnl) >= 0.01)
            {
                ulong corrDealId = 0;
                if (netPnl < 0)
                {
                    // Loss — deposit the amount back
                    corrDealId = _mt5.Deposit(map.FollowerLogin, Math.Abs(netPnl), "Correction");
                    steps.Add($"Deposited {Math.Abs(netPnl):F2} to follower {map.FollowerLogin} (reversal deal {corrDealId})");
                }
                else
                {
                    // Gain — withdraw the amount
                    corrDealId = _mt5.Withdraw(map.FollowerLogin, netPnl, "Correction");
                    steps.Add($"Withdrew {netPnl:F2} from follower {map.FollowerLogin} (reversal deal {corrDealId})");
                }

                // ── Step 5: Delete the balance correction deal so no trace ──
                if (corrDealId > 0)
                {
                    try
                    {
                        _mt5.DeleteDeal(corrDealId);
                        steps.Add($"Deleted correction deal {corrDealId}");
                    }
                    catch (Exception ex)
                    {
                        errors.Add($"DeleteDeal correction {corrDealId}: {ex.Message}");
                    }
                }
            }
            else
            {
                steps.Add("Net P&L ≈ 0 — no balance correction needed");
            }

            // ── Step 6: Remove from DB ──
            _db.CopyTradeTicketMaps.Remove(map);
            await _db.SaveChangesAsync();
            steps.Add($"Removed ticket map id={map.Id} from database");

            return Ok(new
            {
                success = true,
                followerLogin = map.FollowerLogin,
                followerTicket = map.FollowerTicket,
                symbol = map.Symbol,
                netPnlReversed = Math.Round(netPnl, 2),
                dealsDeleted = posDeals.Count,
                steps,
                errors
            });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { success = false, message = ex.Message, steps, errors });
        }
    }

    private object BuildErasePreview(CopyTradeTicketMap map)
    {
        var deals  = _mt5.GetDeals(map.FollowerLogin, days: 90);
        var posDeals = deals.Where(d => d.PositionId == map.FollowerTicket).ToList();

        double netPnl = posDeals.Any()
            ? posDeals.Sum(d => d.Profit + d.Swap + d.Commission)
            : (map.CloseProfit ?? 0);

        return new
        {
            mapId         = map.Id,
            followerLogin = map.FollowerLogin,
            followerTicket = map.FollowerTicket,
            masterTicket  = map.MasterTicket,
            symbol        = map.Symbol,
            action        = map.Action,
            openedAt      = map.OpenedAt,
            closedAt      = map.ClosedAt,
            storedProfit  = map.CloseProfit,
            netPnlToReverse = Math.Round(netPnl, 2),
            balanceAction = netPnl < -0.01 ? $"Deposit {Math.Abs(netPnl):F2} then delete that deal"
                          : netPnl > 0.01  ? $"Withdraw {netPnl:F2} then delete that deal"
                          : "No balance change needed",
            deals = posDeals.Select(d => new {
                d.DealId, d.Entry, d.Price, d.Volume,
                profit = d.Profit, swap = d.Swap, commission = d.Commission
            })
        };
    }
}

public class EraseTradeRequest
{
    public int MapId { get; set; }
}
