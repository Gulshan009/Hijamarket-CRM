using System.Collections.Concurrent;
using MetaQuotes.MT5CommonAPI;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Models;

namespace MT5WebAPI.Services;

/// <summary>
/// High-performance copy trading engine for 5000+ accounts.
/// - Bulk position fetch: ONE lock scope for all masters per cycle
/// - ConcurrentDictionary: lock-free known-key tracking
/// - Parallel.ForEachAsync: all masters processed concurrently
/// - Task.WhenAll: all followers per master copied concurrently
/// - SemaphoreSlim: controlled concurrent MT5 order execution
/// - In-memory config cache: DB hit only every 10 seconds
/// - 500ms poll interval for sub-second reaction
/// </summary>
public class CopyTradingService : BackgroundService
{
    private readonly IServiceProvider _serviceProvider;
    private readonly ILogger<CopyTradingService> _logger;

    // 500ms poll gives sub-second trade detection
    private readonly TimeSpan _pollInterval = TimeSpan.FromMilliseconds(500);

    // Config cache: refreshed every 10s — avoids DB hit every 500ms poll
    private readonly TimeSpan _configCacheTimeout = TimeSpan.FromSeconds(10);
    private List<CopyTradeConfig> _cachedConfigs = new();
    private DateTime _configCacheTime = DateTime.MinValue;
    private readonly SemaphoreSlim _configCacheLock = new(1, 1);

    // Lock-free known master tickets (ConcurrentDictionary as a thread-safe HashSet)
    private readonly ConcurrentDictionary<string, byte> _knownMasterKeys = new();

    // In-memory SL/TP cache: masterLogin:masterTicket → (SL, TP)
    // Used to detect SL/TP changes on open positions without DB writes
    private readonly ConcurrentDictionary<string, (double SL, double TP)> _sltpCache = new();

    // Max concurrent MT5 order sends — DealerSend is synchronous; cap at 8 to prevent timeouts
    private readonly SemaphoreSlim _orderSemaphore = new(8, 8);

    // Thread-safe stat counters
    private int _totalCopied;
    private int _totalFailed;
    private int _totalClosed;

    // Pause/resume control
    private volatile bool _isPaused;

    // ── Public stats ────────────────────────────────────────
    public bool IsRunning { get; private set; }
    public bool IsPaused => _isPaused;
    public DateTime? LastPollTime { get; private set; }
    public int ActiveSubscriptions { get; private set; }
    public int TotalCopiedTrades => Volatile.Read(ref _totalCopied);
    public int TotalFailedTrades => Volatile.Read(ref _totalFailed);
    public int TotalClosedTrades => Volatile.Read(ref _totalClosed);
    public string? LastError { get; private set; }

    public CopyTradingService(IServiceProvider serviceProvider, ILogger<CopyTradingService> logger)
    {
        _serviceProvider = serviceProvider;
        _logger = logger;
    }

    // Called externally to force config reload (e.g. when subscription added/removed)
    public void InvalidateConfigCache() => _configCacheTime = DateTime.MinValue;

    /// <summary>Pause the copy trading engine (stops copying but keeps polling)</summary>
    public void Pause()
    {
        _isPaused = true;
        _logger.LogWarning("══════ Copy Trading Engine PAUSED by user ══════");
    }

    /// <summary>Resume the copy trading engine</summary>
    public void Resume()
    {
        _isPaused = false;
        _logger.LogWarning("══════ Copy Trading Engine RESUMED by user ══════");
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        _logger.LogInformation("══════ Copy Trading Engine STARTED (High-Performance Mode, poll=500ms) ══════");
        IsRunning = true;

        await WarmUpTicketMaps();

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                if (!_isPaused)
                {
                    await PollAndCopy(stoppingToken);
                    LastPollTime = DateTime.UtcNow;
                    LastError = null;
                }
            }
            catch (Exception ex)
            {
                LastError = ex.Message;
                _logger.LogError(ex, "Copy Trading poll error");
            }

            await Task.Delay(_pollInterval, stoppingToken);
        }

        IsRunning = false;
        _logger.LogInformation("══════ Copy Trading Engine STOPPED ══════");
    }

    // ══════════════════════════════════════════════════════════════
    // WARM-UP
    // ══════════════════════════════════════════════════════════════

    private async Task WarmUpTicketMaps()
    {
        try
        {
            using var scope = _serviceProvider.CreateScope();
            var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();
            var openMaps = await db.CopyTradeTicketMaps
                .Where(m => !m.IsClosed)
                .AsNoTracking()
                .ToListAsync();

            foreach (var map in openMaps)
                _knownMasterKeys.TryAdd($"{map.MasterLogin}:{map.MasterTicket}", 0);

            _logger.LogInformation("Warm-up: loaded {Count} open ticket maps", openMaps.Count);
        }
        catch (Exception ex)
        {
            _logger.LogWarning(ex, "Warm-up failed (first run?)");
        }
    }

    // ══════════════════════════════════════════════════════════════
    // CONFIG CACHE
    // ══════════════════════════════════════════════════════════════

    private async Task<List<CopyTradeConfig>> GetConfigsAsync(CancellationToken ct)
    {
        if (DateTime.UtcNow - _configCacheTime < _configCacheTimeout)
            return _cachedConfigs;

        await _configCacheLock.WaitAsync(ct);
        try
        {
            if (DateTime.UtcNow - _configCacheTime < _configCacheTimeout)
                return _cachedConfigs;

            using var scope = _serviceProvider.CreateScope();
            var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();
            _cachedConfigs = await db.CopyTradeConfigs
                .Where(c => c.IsActive)
                .AsNoTracking()
                .ToListAsync(ct);
            _configCacheTime = DateTime.UtcNow;
            _logger.LogDebug("Config cache refreshed: {Count} active subscriptions", _cachedConfigs.Count);
        }
        finally
        {
            _configCacheLock.Release();
        }
        return _cachedConfigs;
    }

    // ══════════════════════════════════════════════════════════════
    // MAIN POLL LOOP
    // ══════════════════════════════════════════════════════════════

    private async Task PollAndCopy(CancellationToken ct)
    {
        using var mt5Scope = _serviceProvider.CreateScope();
        var mt5 = mt5Scope.ServiceProvider.GetRequiredService<MT5ManagerService>();
        if (!mt5.IsConnected) return;

        var configs = await GetConfigsAsync(ct);
        if (configs.Count == 0) return;

        ActiveSubscriptions = configs.Count;
        var byMaster = configs.GroupBy(c => c.MasterLogin).ToList();
        var masterLogins = byMaster.Select(g => g.Key).ToArray();

        // ── STEP 1: Bulk-fetch ALL master positions in ONE lock scope ──
        // Single lock acquisition for all masters → critical for 5000+ account scale
        Dictionary<ulong, List<PositionInfo>> allPositions;
        try { allPositions = mt5.GetAllPositionsBulk(masterLogins); }
        catch (Exception ex)
        {
            _logger.LogWarning("Bulk position fetch failed: {Msg}", ex.Message);
            return;
        }

        // ── STEP 2: Fetch all open ticket maps in ONE DB query ──
        List<CopyTradeTicketMap> allOpenMaps;
        using (var dbScope = _serviceProvider.CreateScope())
        {
            var db = dbScope.ServiceProvider.GetRequiredService<AppDbContext>();
            allOpenMaps = await db.CopyTradeTicketMaps
                .Where(m => !m.IsClosed && masterLogins.Contains((ulong)m.MasterLogin))
                .AsNoTracking()
                .ToListAsync(ct);
        }
        var mapsByMaster = allOpenMaps
            .GroupBy(m => m.MasterLogin)
            .ToDictionary(g => g.Key, g => g.ToList());

        // ── STEP 3: Process all masters in parallel ──
        await Parallel.ForEachAsync(byMaster,
            new ParallelOptions
            {
                CancellationToken = ct,
                MaxDegreeOfParallelism = Math.Min(byMaster.Count, Environment.ProcessorCount * 4)
            },
            async (masterGroup, innerCt) =>
            {
                var masterLogin = masterGroup.Key;
                var currentPositions = allPositions.GetValueOrDefault(masterLogin) ?? new List<PositionInfo>();
                var currentTickets = new HashSet<string>(currentPositions.Count);

                var tradeTasks = new List<Task>();

                // ── Detect NEW positions ──
                foreach (var pos in currentPositions)
                {
                    var key = $"{masterLogin}:{pos.Ticket}";
                    currentTickets.Add(key);

                    if (_knownMasterKeys.TryAdd(key, 0))
                    {
                        // New position — copy to all followers concurrently
                        var capturedPos = pos;
                        foreach (var config in masterGroup)
                        {
                            var capturedConfig = config;
                            tradeTasks.Add(Task.Run(() =>
                                ExecuteCopyOpen(mt5, capturedConfig, capturedPos, innerCt), innerCt));
                        }
                    }
                    else
                    {
                        // Existing position — check if SL/TP changed and propagate
                        var copySLTP = masterGroup.Any(c => c.CopySLTP);
                        if (copySLTP)
                        {
                            var newSl = pos.PriceSL;
                            var newTp = pos.PriceTP;
                            var cacheKey = key; // same as $"{masterLogin}:{pos.Ticket}"
                            var changed = !_sltpCache.TryGetValue(cacheKey, out var cached) ||
                                          Math.Abs(cached.SL - newSl) > 0.000001 ||
                                          Math.Abs(cached.TP - newTp) > 0.000001;
                            if (changed)
                            {
                                _sltpCache[cacheKey] = (newSl, newTp);
                                if ((newSl > 0 || newTp > 0) && mapsByMaster.TryGetValue(masterLogin, out var sltpMaps))
                                {
                                    foreach (var followerMap in sltpMaps.Where(m => m.MasterTicket == pos.Ticket && !m.IsClosed))
                                    {
                                        var capturedMap = followerMap;
                                        var cSl = newSl; var cTp = newTp;
                                        tradeTasks.Add(Task.Run(() =>
                                        {
                                            try
                                            {
                                                mt5.ModifyPositionSLTP(
                                                    capturedMap.FollowerLogin,
                                                    capturedMap.FollowerTicket,
                                                    capturedMap.Symbol, cSl, cTp);
                                            }
                                            catch (Exception ex)
                                            {
                                                _logger.LogWarning("SL/TP propagation failed follower={F} ticket={T}: {Msg}",
                                                    capturedMap.FollowerLogin, capturedMap.FollowerTicket, ex.Message);
                                            }
                                        }, innerCt));
                                    }
                                }
                            }
                        }
                    }
                }

                // ── Detect CLOSED positions ──
                if (mapsByMaster.TryGetValue(masterLogin, out var masterMaps))
                {
                    foreach (var map in masterMaps)
                    {
                        var key = $"{masterLogin}:{map.MasterTicket}";
                        if (!currentTickets.Contains(key))
                        {
                            _knownMasterKeys.TryRemove(key, out _);
                            _sltpCache.TryRemove(key, out _); // clean up SL/TP cache for closed position
                            var capturedMap = map;
                            tradeTasks.Add(Task.Run(() =>
                                ExecuteCopyClose(mt5, capturedMap, innerCt), innerCt));
                        }
                    }
                }

                if (tradeTasks.Count > 0)
                    await Task.WhenAll(tradeTasks);
            });
    }

    // ══════════════════════════════════════════════════════════════
    // COPY OPEN
    // ══════════════════════════════════════════════════════════════

    private async Task ExecuteCopyOpen(MT5ManagerService mt5, CopyTradeConfig config,
        PositionInfo masterPos, CancellationToken ct)
    {
        await _orderSemaphore.WaitAsync(ct);
        try { await CopyOpenTrade(mt5, config, masterPos, ct); }
        finally { _orderSemaphore.Release(); }
    }

    private async Task CopyOpenTrade(MT5ManagerService mt5, CopyTradeConfig config,
        PositionInfo masterPos, CancellationToken ct)
    {
        // Symbol filter
        if (!string.IsNullOrEmpty(config.SymbolFilter))
        {
            var allowed = config.SymbolFilter.Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
            if (!allowed.Any(s => masterPos.Symbol.StartsWith(s, StringComparison.OrdinalIgnoreCase)))
                return;
        }

        double followerVolume = CalculateFollowerVolume(mt5, config, masterPos.Volume);
        if (followerVolume <= 0) return;

        var isBuy = masterPos.Action.Contains("BUY", StringComparison.OrdinalIgnoreCase) || masterPos.Action == "0";
        CIMTOrder.EnOrderType orderType;
        if (config.Reverse)
            orderType = isBuy ? CIMTOrder.EnOrderType.OP_SELL : CIMTOrder.EnOrderType.OP_BUY;
        else
            orderType = isBuy ? CIMTOrder.EnOrderType.OP_BUY : CIMTOrder.EnOrderType.OP_SELL;

        // Each task gets its own DB context (EF Core is not thread-safe)
        using var scope = _serviceProvider.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var log = new CopyTradeLog
        {
            MasterLogin = config.MasterLogin,
            FollowerLogin = config.FollowerLogin,
            Symbol = masterPos.Symbol,
            Action = orderType.ToString(),
            MasterVolume = masterPos.Volume,
            FollowerVolume = followerVolume,
            Price = masterPos.PriceOpen,
            MasterTicket = masterPos.Ticket,
            Timestamp = DateTime.UtcNow
        };

        try
        {
            var sl = config.CopySLTP ? masterPos.PriceSL : 0;
            var tp = config.CopySLTP ? masterPos.PriceTP : 0;
            var copyComment = $"Copy M:{config.MasterLogin} T:{masterPos.Ticket}";
            var dealId = mt5.SendOrder(config.FollowerLogin, orderType, masterPos.Symbol,
                followerVolume, masterPos.PriceOpen, copyComment, sl, tp);
            log.FollowerDealId = dealId;
            log.Success = true;
            Interlocked.Increment(ref _totalCopied);

            // Wait for position to register, then create ticket map
            await Task.Delay(400, ct);
            var followerPositions = mt5.GetPositions(config.FollowerLogin);
            var expectedAction = orderType == CIMTOrder.EnOrderType.OP_BUY ? "BUY" : "SELL";
            var newPos = followerPositions
                .Where(p => p.Symbol == masterPos.Symbol &&
                       p.Action.Equals(expectedAction, StringComparison.OrdinalIgnoreCase))
                .OrderByDescending(p => p.OpenTime)
                .ThenByDescending(p => p.Ticket)
                .FirstOrDefault();

            if (newPos != null)
            {
                db.CopyTradeTicketMaps.Add(new CopyTradeTicketMap
                {
                    MasterLogin = config.MasterLogin,
                    FollowerLogin = config.FollowerLogin,
                    MasterTicket = masterPos.Ticket,
                    FollowerTicket = newPos.Ticket,
                    Symbol = masterPos.Symbol,
                    Action = expectedAction,
                    MasterVolume = masterPos.Volume,
                    FollowerVolume = followerVolume,
                    OpenedAt = DateTime.UtcNow
                });

                // Fallback: explicitly set SL/TP via position modify in case broker ignored them on order
                if (config.CopySLTP && (sl > 0 || tp > 0))
                {
                    try
                    {
                        await Task.Delay(200, ct);
                        mt5.ModifyPositionSLTP(config.FollowerLogin, newPos.Ticket, masterPos.Symbol, sl, tp);
                    }
                    catch (Exception slEx)
                    {
                        _logger.LogWarning("SL/TP modify after open failed follower={F} ticket={T}: {Msg}",
                            config.FollowerLogin, newPos.Ticket, slEx.Message);
                    }
                }
            }

            _logger.LogInformation("✓ OPEN {Action} {Vol} {Symbol} {Master}→{Follower} @{Price} SL={SL} TP={TP} ticket={FTicket}",
                orderType, followerVolume, masterPos.Symbol,
                config.MasterLogin, config.FollowerLogin,
                masterPos.PriceOpen, sl, tp, newPos?.Ticket ?? 0);
        }
        catch (Exception ex)
        {
            log.Success = false;
            log.ErrorMessage = ex.Message;
            Interlocked.Increment(ref _totalFailed);
            _logger.LogWarning("✗ OPEN failed {Master}→{Follower} {Symbol}: {Msg}",
                config.MasterLogin, config.FollowerLogin, masterPos.Symbol, ex.Message);
        }

        db.CopyTradeLogs.Add(log);
        await db.SaveChangesAsync(ct);
    }

    // ══════════════════════════════════════════════════════════════
    // COPY CLOSE
    // ══════════════════════════════════════════════════════════════

    private async Task ExecuteCopyClose(MT5ManagerService mt5, CopyTradeTicketMap map, CancellationToken ct)
    {
        await _orderSemaphore.WaitAsync(ct);
        try { await CopyCloseTrade(mt5, map, ct); }
        finally { _orderSemaphore.Release(); }
    }

    private async Task CopyCloseTrade(MT5ManagerService mt5, CopyTradeTicketMap map, CancellationToken ct)
    {
        using var scope = _serviceProvider.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var log = new CopyTradeLog
        {
            MasterLogin = map.MasterLogin,
            FollowerLogin = map.FollowerLogin,
            Symbol = map.Symbol,
            Action = "CLOSE",
            MasterVolume = map.MasterVolume,
            FollowerVolume = map.FollowerVolume,
            MasterTicket = map.MasterTicket,
            Timestamp = DateTime.UtcNow
        };

        // ── Retry until master's close deal appears in deal history ──
        double masterClosePrice = 0;
        const int maxRetries = 5;
        const int retryDelayMs = 500;

        for (int attempt = 1; attempt <= maxRetries; attempt++)
        {
            await Task.Delay(retryDelayMs, ct);
            try
            {
                var recentDeals = mt5.GetDeals(map.MasterLogin, 1);
                var closeDeal = recentDeals
                    .Where(d => d.PositionId == map.MasterTicket &&
                           (d.Entry.Contains("OUT", StringComparison.OrdinalIgnoreCase) || d.Entry == "1"))
                    .OrderByDescending(d => d.Time)
                    .FirstOrDefault();

                if (closeDeal != null && closeDeal.Price > 0)
                {
                    masterClosePrice = closeDeal.Price;
                    _logger.LogDebug("Close deal {DealId} found for ticket {Ticket} @{Price} (attempt {A})",
                        closeDeal.DealId, map.MasterTicket, masterClosePrice, attempt);
                    break;
                }
                if (attempt == maxRetries)
                    _logger.LogWarning("Close deal not found after {Max} retries for ticket {Ticket}, using market price",
                        maxRetries, map.MasterTicket);
            }
            catch (Exception ex)
            {
                _logger.LogDebug("Deal lookup attempt {A} failed for ticket {Ticket}: {Msg}",
                    attempt, map.MasterTicket, ex.Message);
            }
        }

        try
        {
            // Reload map with tracking for update
            var trackedMap = await db.CopyTradeTicketMaps
                .FirstOrDefaultAsync(m => m.Id == map.Id, ct);

            var followerPositions = mt5.GetPositions(map.FollowerLogin);
            var targetPos = followerPositions.FirstOrDefault(p => p.Ticket == map.FollowerTicket);

            if (targetPos != null)
            {
                var closeComment = $"Close Copy M:{map.MasterLogin} T:{map.MasterTicket}";
                mt5.ClosePositionAtPrice(map.FollowerLogin, map.FollowerTicket, masterClosePrice, closeComment);
                log.FollowerDealId = map.FollowerTicket;
                log.Price = masterClosePrice;
                log.Success = true;
                Interlocked.Increment(ref _totalClosed);

                if (trackedMap != null)
                {
                    trackedMap.IsClosed = true;
                    trackedMap.ClosedAt = DateTime.UtcNow;
                    trackedMap.CloseProfit = targetPos.Profit + targetPos.Swap;
                }

                // ── Instant fee: deduct % from follower → credit master on every profitable close ──
                double closeProfit = targetPos.Profit + targetPos.Swap;
                if (closeProfit > 0)
                {
                    var cfg = await db.CopyTradeConfigs
                        .AsNoTracking()
                        .FirstOrDefaultAsync(c => c.MasterLogin == map.MasterLogin && c.FollowerLogin == map.FollowerLogin, ct);

                    if (cfg != null && cfg.InstantFeePercent > 0)
                    {
                        double feeAmount = Math.Round(closeProfit * cfg.InstantFeePercent / 100.0, 2);
                        if (feeAmount >= 0.01)
                        {
                            var feeLog = new MT5WebAPI.Data.InstantFeeLog
                            {
                                MasterLogin   = map.MasterLogin,
                                FollowerLogin = map.FollowerLogin,
                                FeePercent    = cfg.InstantFeePercent,
                                FollowerTicket = map.FollowerTicket,
                                Symbol        = map.Symbol,
                                CloseProfit   = closeProfit,
                                FeeAmount     = feeAmount
                            };
                            try
                            {
                                feeLog.FollowerWithdrawDealId = mt5.Withdraw(
                                    map.FollowerLogin, feeAmount,
                                    $"InstantFee {cfg.InstantFeePercent}% M:{map.MasterLogin}");
                                feeLog.MasterDepositDealId = mt5.Deposit(
                                    map.MasterLogin, feeAmount,
                                    $"InstantFee from F:{map.FollowerLogin} T:{map.FollowerTicket}");
                                feeLog.Status = "ok";
                                _logger.LogInformation(
                                    "💰 InstantFee {Pct}% = {Fee:F2} | {Symbol} | F:{F}→M:{M} | profit={P:F2}",
                                    cfg.InstantFeePercent, feeAmount, map.Symbol,
                                    map.FollowerLogin, map.MasterLogin, closeProfit);
                            }
                            catch (Exception feeEx)
                            {
                                feeLog.Status = "failed";
                                feeLog.Notes  = feeEx.Message;
                                _logger.LogWarning("InstantFee transfer failed F:{F}→M:{M}: {Msg}",
                                    map.FollowerLogin, map.MasterLogin, feeEx.Message);
                            }
                            db.InstantFeeLogs.Add(feeLog);
                        }
                    }
                }

                _logger.LogInformation("✓ CLOSE ticket {FTicket} {Symbol} follower {Follower} @{Price} P&L={PnL}",
                    map.FollowerTicket, map.Symbol, map.FollowerLogin,
                    masterClosePrice > 0 ? masterClosePrice.ToString("F5") : "market",
                    targetPos.Profit + targetPos.Swap);
            }
            else
            {
                log.Success = true;
                log.ErrorMessage = "Follower position already closed";
                if (await db.CopyTradeTicketMaps.FirstOrDefaultAsync(m => m.Id == map.Id, ct) is { } tm)
                {
                    tm.IsClosed = true;
                    tm.ClosedAt = DateTime.UtcNow;
                }
            }
        }
        catch (Exception ex)
        {
            log.Success = false;
            log.ErrorMessage = ex.Message;
            Interlocked.Increment(ref _totalFailed);
            _logger.LogWarning("✗ CLOSE failed ticket {FTicket} follower {Follower}: {Msg}",
                map.FollowerTicket, map.FollowerLogin, ex.Message);
        }

        db.CopyTradeLogs.Add(log);
        await db.SaveChangesAsync(ct);
    }

    // ══════════════════════════════════════════════════════════════
    // VOLUME CALCULATION
    // ══════════════════════════════════════════════════════════════

    private double CalculateFollowerVolume(MT5ManagerService mt5, CopyTradeConfig config, double masterVolume)
    {
        double volume;
        switch (config.CopyMode.ToLowerInvariant())
        {
            case "fixed":
                volume = config.FixedLots > 0 ? config.FixedLots : 0.01;
                break;
            case "equity":
                try
                {
                    var masterAcc = mt5.GetAccountInfo(config.MasterLogin);
                    var followerAcc = mt5.GetAccountInfo(config.FollowerLogin);
                    volume = masterAcc.Equity > 0
                        ? masterVolume * (followerAcc.Equity / masterAcc.Equity) * config.LotMultiplier
                        : masterVolume * config.LotMultiplier;
                }
                catch { volume = masterVolume * config.LotMultiplier; }
                break;
            default: // "ratio"
                volume = masterVolume * config.LotMultiplier;
                break;
        }
        if (config.MinLots > 0) volume = Math.Max(volume, config.MinLots);
        if (config.MaxLots > 0) volume = Math.Min(volume, config.MaxLots);
        return Math.Round(Math.Max(volume, 0.01), 2);
    }
}
