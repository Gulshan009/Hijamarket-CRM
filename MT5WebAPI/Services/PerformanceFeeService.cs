using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;

namespace MT5WebAPI.Services;

/// <summary>
/// Background service that runs every minute and credits performance fees
/// to master traders based on their followers' closed-trade profits.
///
/// For each active PerformanceFeeConfig the service decides whether the
/// scheduled window has arrived (daily / weekly / monthly at a configured
/// UTC hour), then:
///   1. Fetches all closed deals for the follower since the last run.
///   2. Sums the net profit of those closing deals (Entry == "OUT").
///   3. Calculates fee = profit × FeePercent / 100.
///   4. If fee > 0 → deposits the fee to the master account via MT5.
///   5. Writes a PerformanceFeeLog record and updates LastProcessedAt.
/// </summary>
public class PerformanceFeeService : BackgroundService
{
    private readonly IServiceScopeFactory _scopeFactory;
    private readonly MT5ManagerService _mt5;
    private readonly ILogger<PerformanceFeeService> _logger;

    // Check schedule once per minute
    private static readonly TimeSpan _checkInterval = TimeSpan.FromMinutes(1);

    // Reentrancy guard — prevent overlapping runs
    private readonly SemaphoreSlim _processingLock = new(1, 1);

    public PerformanceFeeService(
        IServiceScopeFactory scopeFactory,
        MT5ManagerService mt5,
        ILogger<PerformanceFeeService> logger)
    {
        _scopeFactory = scopeFactory;
        _mt5 = mt5;
        _logger = logger;
    }

    // ─────────────────────────────────────────────────────────
    // Main loop
    // ─────────────────────────────────────────────────────────
    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        _logger.LogInformation("PerformanceFeeService started.");

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                await ProcessDueFeesAsync(stoppingToken);
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "PerformanceFeeService unhandled error.");
            }

            await Task.Delay(_checkInterval, stoppingToken);
        }
    }

    // ─────────────────────────────────────────────────────────
    // Process all configs that are due right now
    // ─────────────────────────────────────────────────────────
    private async Task ProcessDueFeesAsync(CancellationToken ct)
    {
        // Reentrancy guard — skip if previous run is still going
        if (!await _processingLock.WaitAsync(0, ct))
        {
            _logger.LogDebug("PerformanceFeeService: previous run still in progress, skipping.");
            return;
        }

        try
        {
            using var scope = _scopeFactory.CreateScope();
            var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

            // Check MT5 connection before processing
            if (!_mt5.IsConnected)
            {
                _logger.LogWarning("PerformanceFeeService: MT5 not connected, skipping cycle.");
                return;
            }

            var configs = await db.PerformanceFeeConfigs
                .Where(c => c.IsActive)
                .ToListAsync(ct);

            var now = DateTime.UtcNow;

            foreach (var cfg in configs)
            {
                if (!IsDue(cfg, now)) continue;

                await ProcessOneAsync(db, cfg, now, ct);
            }
        }
        finally
        {
            _processingLock.Release();
        }
    }

    // ─────────────────────────────────────────────────────────
    // Schedule logic
    // ─────────────────────────────────────────────────────────
    private static bool IsDue(PerformanceFeeConfig cfg, DateTime now)
    {
        // Must be at or past the configured hour
        if (now.Hour < cfg.ScheduleHour) return false;

        // Avoid re-running in the same window
        if (cfg.LastProcessedAt.HasValue)
        {
            var last = cfg.LastProcessedAt.Value;

            switch (cfg.Schedule.ToLower())
            {
                case "daily":
                    // Run once per day: not yet run today
                    if (last.Date >= now.Date) return false;
                    break;

                case "weekly":
                    // Run once per week on ScheduleDay (1=Mon … 7=Sun)
                    int todayDow = (int)now.DayOfWeek; // 0=Sun … 6=Sat
                    // Convert to 1-Mon … 7-Sun
                    int todayDow17 = todayDow == 0 ? 7 : todayDow;
                    if (todayDow17 != cfg.ScheduleDay) return false;
                    // Not already run this week
                    if (last.Date >= now.Date) return false;
                    break;

                case "monthly":
                    // Run once per month on ScheduleDay
                    if (now.Day != cfg.ScheduleDay) return false;
                    // Not already run this month
                    if (last.Year == now.Year && last.Month == now.Month) return false;
                    break;

                default:
                    return false;
            }
        }
        else
        {
            // Never run before → respect day/weekday/month-day but allow first run
            switch (cfg.Schedule.ToLower())
            {
                case "weekly":
                {
                    int todayDow = (int)now.DayOfWeek;
                    int todayDow17 = todayDow == 0 ? 7 : todayDow;
                    if (todayDow17 != cfg.ScheduleDay) return false;
                    break;
                }
                case "monthly":
                    if (now.Day != cfg.ScheduleDay) return false;
                    break;
            }
        }

        return true;
    }

    // ─────────────────────────────────────────────────────────
    // Process one config
    // ─────────────────────────────────────────────────────────
    private async Task ProcessOneAsync(
        AppDbContext db,
        PerformanceFeeConfig cfg,
        DateTime now,
        CancellationToken ct)
    {
        var periodStart = cfg.LastProcessedAt ?? DateTime.UtcNow.AddDays(-30);
        var periodEnd = now;

        var log = new PerformanceFeeLog
        {
            MasterLogin = cfg.MasterLogin,
            FollowerLogin = cfg.FollowerLogin,
            FeePercent = cfg.FeePercent,
            PeriodStart = periodStart,
            PeriodEnd = periodEnd,
            ProcessedAt = now
        };

        try
        {
            // ── 1. Fetch follower closed deals in the period ──────────────
            long fromUnix = new DateTimeOffset(periodStart).ToUnixTimeSeconds();
            long toUnix   = new DateTimeOffset(periodEnd).ToUnixTimeSeconds();

            var deals = _mt5.GetDeals(cfg.FollowerLogin, fromUnix, toUnix);

            // Only closing deals (trade profit is on the OUT deal)
            double followerProfit = deals
                .Where(d => d.Entry.Contains("OUT") || d.Entry == "1")
                .Sum(d => d.Profit);

            log.FollowerProfit = followerProfit;

            // ── 2. Calculate fee ──────────────────────────────────────────
            double fee = Math.Round(followerProfit * cfg.FeePercent / 100.0, 2);
            log.FeeAmount = fee;

            if (fee <= 0)
            {
                log.Status = "skipped";
                log.Notes = fee < 0
                    ? $"Net loss ({followerProfit:F2}) — no fee collected."
                    : $"Zero profit in period — nothing to charge.";

                _logger.LogInformation(
                    "PerfFee skipped: master={Master} follower={Follower} profit={Profit:F2}",
                    cfg.MasterLogin, cfg.FollowerLogin, followerProfit);
            }
            else
            {
                // ── 3. Credit master account ──────────────────────────────
                string comment =
                    $"PerfFee {cfg.FeePercent}% of {followerProfit:F2} " +
                    $"from #{cfg.FollowerLogin} [{periodStart:yyyy-MM-dd}→{periodEnd:yyyy-MM-dd}]";

                ulong dealId = _mt5.Deposit(cfg.MasterLogin, fee, comment);
                log.MasterDealId = dealId;

                if (dealId > 0)
                {
                    log.Status = "ok";
                    _logger.LogInformation(
                        "PerfFee credited: master={Master} +{Fee:F2} (follower={Follower} profit={Profit:F2}) dealId={Deal}",
                        cfg.MasterLogin, fee, cfg.FollowerLogin, followerProfit, dealId);
                }
                else
                {
                    log.Status = "failed";
                    log.Notes = $"MT5 deposit returned dealId=0. Fee of {fee:F2} NOT credited to master.";
                    _logger.LogWarning(
                        "PerfFee deposit failed: master={Master} fee={Fee:F2} follower={Follower} — dealId=0",
                        cfg.MasterLogin, fee, cfg.FollowerLogin);
                }
            }
        }
        catch (Exception ex)
        {
            log.Status = "failed";
            log.Notes = ex.Message;
            _logger.LogError(ex,
                "PerfFee failed: master={Master} follower={Follower}",
                cfg.MasterLogin, cfg.FollowerLogin);
        }

        // ── 4. Persist log + update LastProcessedAt ───────────────────────
        db.PerformanceFeeLogs.Add(log);
        cfg.LastProcessedAt = now;
        await db.SaveChangesAsync(ct);
    }

    // ─────────────────────────────────────────────────────────
    // Public: force-run a specific config immediately (used by controller)
    // ─────────────────────────────────────────────────────────
    public async Task ForceProcessAsync(int configId)
    {
        using var scope = _scopeFactory.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var cfg = await db.PerformanceFeeConfigs.FindAsync(configId)
            ?? throw new KeyNotFoundException($"PerformanceFeeConfig {configId} not found.");

        await ProcessOneAsync(db, cfg, DateTime.UtcNow, CancellationToken.None);
    }
}
