using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Layer 2 Admin Fee: admin withdraws a percentage of the master's accumulated
/// performance-fee earnings and transfers it to a company/admin MT5 account.
///
/// Each follower (slave) has an AdminFeePercent category (50 or 100) stored on
/// CopyTradeConfig. At settlement time, the system sums each follower's
/// fee-log contributions, applies that follower's category %, and totals the
/// amount to withdraw from the master.
///
/// Endpoints
/// ─────────────────────────────────────────────────────────────────────
/// POST   /api/adminfee/config              – upsert admin fee config (set company account)
/// GET    /api/adminfee/configs             – list all admin fee configs
/// DELETE /api/adminfee/config/{id}         – delete config
/// GET    /api/adminfee/categories/{master} – list followers with their admin fee category
/// POST   /api/adminfee/categories          – bulk-set admin fee category for followers
/// GET    /api/adminfee/preview/{master}    – preview with per-follower category breakdown
/// POST   /api/adminfee/settle              – settle using per-follower categories
/// GET    /api/adminfee/logs                – settlement history
/// GET    /api/adminfee/logs/summary        – monthly aggregated totals
/// </summary>
[ApiController]
[Route("api/adminfee")]
public class AdminFeeController : ControllerBase
{
    private readonly AppDbContext _db;
    private readonly IConfiguration _config;

    public AdminFeeController(AppDbContext db, IConfiguration config)
    {
        _db = db;
        _config = config;
    }

    // ─────────────────────────────────────────────────────────
    // Config CRUD
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Create or update admin fee config for a master.
    /// Sets which company/admin MT5 account receives the fee.
    /// </summary>
    [HttpPost("config")]
    public async Task<IActionResult> UpsertConfig([FromBody] AdminFeeConfigRequest req)
    {
        if (req.MasterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });
        if (req.AdminAccountLogin == 0)
            return BadRequest(new { error = "adminAccountLogin is required." });

        var existing = await _db.AdminFeeConfigs
            .FirstOrDefaultAsync(c => (long)c.MasterLogin == (long)req.MasterLogin);

        if (existing is not null)
        {
            existing.AdminAccountLogin = req.AdminAccountLogin;
            existing.IsActive = true;
        }
        else
        {
            _db.AdminFeeConfigs.Add(new AdminFeeConfig
            {
                MasterLogin = req.MasterLogin,
                AdminAccountLogin = req.AdminAccountLogin,
                IsActive = true,
                CreatedAt = DateTime.UtcNow
            });
        }

        await _db.SaveChangesAsync();
        return Ok(new { message = "Admin fee config saved.", masterLogin = req.MasterLogin, adminAccountLogin = req.AdminAccountLogin });
    }

    /// <summary>List all admin fee configs.</summary>
    [HttpGet("configs")]
    public async Task<IActionResult> GetConfigs()
    {
        var configs = await _db.AdminFeeConfigs.AsNoTracking().ToListAsync();
        return Ok(configs);
    }

    /// <summary>Delete an admin fee config by ID.</summary>
    [HttpDelete("config/{id:int}")]
    public async Task<IActionResult> DeleteConfig(int id)
    {
        var cfg = await _db.AdminFeeConfigs.FindAsync(id);
        if (cfg == null) return NotFound(new { error = $"Config #{id} not found." });
        _db.AdminFeeConfigs.Remove(cfg);
        await _db.SaveChangesAsync();
        return Ok(new { message = $"Config #{id} deleted." });
    }

    // ─────────────────────────────────────────────────────────
    // Follower Categories (50% / 100%)
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// List all followers for a master with their admin fee category (50 or 100).
    /// </summary>
    [HttpGet("categories/{masterLogin:long}")]
    public async Task<IActionResult> GetCategories(ulong masterLogin)
    {
        if (masterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        var subs = await _db.CopyTradeConfigs
            .AsNoTracking()
            .Where(c => (long)c.MasterLogin == (long)masterLogin)
            .Select(c => new
            {
                c.Id,
                c.FollowerLogin,
                c.FollowerName,
                c.AdminFeePercent,
                c.IsActive
            })
            .OrderBy(c => (long)c.FollowerLogin)
            .ToListAsync();

        return Ok(new { masterLogin, followers = subs });
    }

    /// <summary>
    /// Bulk-set admin fee category for multiple followers.
    /// Body: { masterLogin, followers: [{ followerLogin, adminFeePercent }] }
    /// Or use: { masterLogin, followerLogins: [1001, 1002], adminFeePercent: 100 }
    /// to set the same category for all listed followers.
    /// </summary>
    [HttpPost("categories")]
    public async Task<IActionResult> SetCategories([FromBody] SetCategoriesRequest req)
    {
        if (req.MasterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        int updated = 0;

        if (req.Followers != null && req.Followers.Count > 0)
        {
            // Per-follower overrides
            foreach (var f in req.Followers)
            {
                if (f.AdminFeePercent < 1 || f.AdminFeePercent > 100)
                    continue;
                var cfg = await _db.CopyTradeConfigs
                    .FirstOrDefaultAsync(c => (long)c.MasterLogin == (long)req.MasterLogin
                                           && (long)c.FollowerLogin == (long)f.FollowerLogin);
                if (cfg != null)
                {
                    cfg.AdminFeePercent = f.AdminFeePercent;
                    cfg.UpdatedAt = DateTime.UtcNow;
                    updated++;
                }
            }
        }
        else if (req.FollowerLogins != null && req.FollowerLogins.Count > 0 && req.AdminFeePercent >= 1 && req.AdminFeePercent <= 100)
        {
            // Bulk-set same category for a list of followers
            var loginsSigned = req.FollowerLogins.Select(l => (long)l).ToList();
            var configs = await _db.CopyTradeConfigs
                .Where(c => (long)c.MasterLogin == (long)req.MasterLogin
                          && loginsSigned.Contains((long)c.FollowerLogin))
                .ToListAsync();
            foreach (var cfg in configs)
            {
                cfg.AdminFeePercent = req.AdminFeePercent;
                cfg.UpdatedAt = DateTime.UtcNow;
                updated++;
            }
        }
        else if (req.AdminFeePercent >= 1 && req.AdminFeePercent <= 100)
        {
            // Apply to ALL followers of this master
            var configs = await _db.CopyTradeConfigs
                .Where(c => (long)c.MasterLogin == (long)req.MasterLogin)
                .ToListAsync();
            foreach (var cfg in configs)
            {
                cfg.AdminFeePercent = req.AdminFeePercent;
                cfg.UpdatedAt = DateTime.UtcNow;
                updated++;
            }
        }
        else
        {
            return BadRequest(new { error = "adminFeePercent must be between 1 and 100." });
        }

        await _db.SaveChangesAsync();
        return Ok(new { message = $"Updated {updated} follower(s).", updated, masterLogin = req.MasterLogin });
    }

    // ─────────────────────────────────────────────────────────
    // Preview: accumulated master earnings with per-follower breakdown
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Preview a master's accumulated performance-fee earnings since the last
    /// admin-level settlement, broken down by follower and their admin fee category.
    /// </summary>
    [HttpGet("preview/{masterLogin:long}")]
    public async Task<IActionResult> Preview(ulong masterLogin)
    {
        if (masterLogin == 0)
            return BadRequest(new { error = "masterLogin is required." });

        var breakdown = await CalcCategoryBreakdown(masterLogin);

        double totalAccumulated = breakdown.Sum(b => b.accumulated);
        double totalFeeAmount = breakdown.Sum(b => b.feeAmount);
        double sum50 = breakdown.Where(b => b.category == 50).Sum(b => b.accumulated);
        double sum100 = breakdown.Where(b => b.category == 100).Sum(b => b.accumulated);
        int count50 = breakdown.Count(b => b.category == 50);
        int count100 = breakdown.Count(b => b.category == 100);

        double blendedFeePercent = totalAccumulated > 0
            ? Math.Round(totalFeeAmount / totalAccumulated * 100.0, 1) : 0;

        return Ok(new
        {
            masterLogin,
            accumulatedProfit = Math.Round(totalAccumulated, 2),
            totalFeeAmount = Math.Round(totalFeeAmount, 2),
            periodStart = breakdown.Any() ? breakdown.Min(b => b.periodStart) : DateTime.UtcNow,
            periodEnd = DateTime.UtcNow,
            feeLogCount = breakdown.Sum(b => b.logCount),
            blendedFeePercent,
            category50Count = count50,
            category50Amount = Math.Round(sum50 * 50.0 / 100.0, 2),
            category100Count = count100,
            category100Amount = Math.Round(sum100, 2),
            category50 = new { followers = count50, accumulated = Math.Round(sum50, 2), fee = Math.Round(sum50 * 50.0 / 100.0, 2) },
            category100 = new { followers = count100, accumulated = Math.Round(sum100, 2), fee = Math.Round(sum100, 2) },
            followers = breakdown.Select(b => new
            {
                b.followerLogin,
                b.followerName,
                b.category,
                accumulated = Math.Round(b.accumulated, 2),
                feeAmount = Math.Round(b.feeAmount, 2),
                b.logCount
            })
        });
    }

    // ─────────────────────────────────────────────────────────
    // Settle: withdraw % from master → admin/company account
    // ─────────────────────────────────────────────────────────

    /// <summary>
    /// Admin-level settlement. Uses each follower's admin fee category (50 or 100)
    /// to calculate how much to withdraw from the master's accumulated earnings
    /// and transfer to the company (admin) MT5 account.
    ///
    /// masterLogin = 0 → process ALL masters with an active AdminFeeConfig.
    /// </summary>
    [HttpPost("settle")]
    public async Task<IActionResult> Settle([FromBody] AdminFeeSettleRequest req)
    {
        var mt5 = HttpContext.RequestServices.GetRequiredService<MT5ManagerService>();
        var now = DateTime.UtcNow;

        // Determine which masters to process
        List<(ulong masterLogin, ulong adminAccountLogin)> targets = new();

        if (req.MasterLogin > 0)
        {
            // Single master
            var adminAcct = await ResolveAdminAccount(req.MasterLogin);
            if (adminAcct == 0)
                return BadRequest(new { error = $"No admin account configured for master #{req.MasterLogin}. Create a config first or set AdminFee:DefaultAdminAccountLogin in appsettings." });
            targets.Add((req.MasterLogin, adminAcct));
        }
        else
        {
            // All masters with active configs
            var configs = await _db.AdminFeeConfigs
                .Where(c => c.IsActive)
                .ToListAsync();
            if (!configs.Any())
                return BadRequest(new { error = "No active admin fee configs found. Create configs first." });
            targets.AddRange(configs.Select(c => (c.MasterLogin, c.AdminAccountLogin)));
        }

        // Process masters (sequential for DbContext safety; masters are few)
        var results = new List<AdminFeeSettleResult>();

        foreach (var target in targets)
        {
            try
            {
                var result = await ProcessOneMaster(target.masterLogin, target.adminAccountLogin,
                    req.DryRun, mt5, now);
                results.Add(result);
            }
            catch (Exception ex)
            {
                results.Add(new AdminFeeSettleResult
                {
                    MasterLogin = target.masterLogin,
                    AdminAccountLogin = target.adminAccountLogin,
                    Status = "failed",
                    Error = $"Unhandled error: {ex.Message}"
                });
            }
        }

        if (!req.DryRun) await _db.SaveChangesAsync();

        var totalFee = results
            .Where(r => r.Status == "ok")
            .Sum(r => r.FeeAmount);

        return Ok(new
        {
            message = req.DryRun
                ? $"DRY RUN: Would settle {targets.Count} master(s). Estimated total: ${totalFee:F2}."
                : $"Settled {targets.Count} master(s). Total fee: ${totalFee:F2}.",
            dryRun = req.DryRun,
            mastersProcessed = targets.Count,
            results
        });
    }

    // ─────────────────────────────────────────────────────────
    // Logs
    // ─────────────────────────────────────────────────────────

    /// <summary>Get admin fee settlement logs.</summary>
    [HttpGet("logs")]
    public async Task<IActionResult> GetLogs(
        [FromQuery] ulong masterLogin = 0,
        [FromQuery] int limit = 200)
    {
        var query = _db.AdminFeeLogs.AsNoTracking().AsQueryable();
        if (masterLogin > 0)
            query = query.Where(l => (long)l.MasterLogin == (long)masterLogin);

        var logs = await query
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();
        return Ok(logs);
    }

    /// <summary>Monthly aggregated admin fee totals (last 12 months).</summary>
    [HttpGet("logs/summary")]
    public async Task<IActionResult> GetMonthlySummary()
    {
        var cutoff = DateTime.UtcNow.AddMonths(-12);
        var rows = await _db.AdminFeeLogs
            .AsNoTracking()
            .Where(l => l.Status == "ok" && l.FeeAmount > 0 && l.ProcessedAt >= cutoff)
            .Select(l => new { l.ProcessedAt, l.FeeAmount, l.MasterLogin })
            .ToListAsync();

        var months = rows
            .GroupBy(r => r.ProcessedAt.ToString("yyyy-MM"))
            .Select(g => new
            {
                month = g.Key,
                totalFees = Math.Round(g.Sum(r => r.FeeAmount), 2),
                masters = g.Select(r => r.MasterLogin).Distinct().Count()
            })
            .OrderBy(x => x.month)
            .ToList();

        return Ok(new { months });
    }

    // ═══════════════════════════════════════════════════════════
    // Private helpers
    // ═══════════════════════════════════════════════════════════

    /// <summary>
    /// Calculate per-follower breakdown of accumulated fees with admin fee categories.
    /// </summary>
    private async Task<List<(ulong followerLogin, string followerName, int category,
        double accumulated, double feeAmount, int logCount, DateTime periodStart)>>
        CalcCategoryBreakdown(ulong masterLogin)
    {
        var now = DateTime.UtcNow;

        // Find last successful admin fee settlement for this master
        var lastAdminLog = await _db.AdminFeeLogs
            .AsNoTracking()
            .Where(l => (long)l.MasterLogin == (long)masterLogin && l.Status == "ok")
            .OrderByDescending(l => l.ProcessedAt)
            .FirstOrDefaultAsync();

        DateTime since = lastAdminLog?.PeriodEnd ?? DateTime.MinValue;

        // Get all fee logs (Layer 1 credits) since last admin settle, grouped by follower
        var query = _db.PerformanceFeeLogs
            .AsNoTracking()
            .Where(l => (long)l.MasterLogin == (long)masterLogin
                     && (l.Status == "ok" || l.Status == "manual" || l.Status == "admin-manual" || l.Status == "equity-ok")
                     && l.FeeAmount > 0);

        if (since > DateTime.MinValue)
            query = query.Where(l => l.ProcessedAt > since);

        var feeLogs = await query
            .Select(l => new { l.FollowerLogin, l.FeeAmount, l.ProcessedAt })
            .ToListAsync();

        // Group by follower
        var byFollower = feeLogs
            .GroupBy(l => l.FollowerLogin)
            .ToDictionary(g => g.Key, g => new
            {
                total = g.Sum(l => l.FeeAmount),
                count = g.Count(),
                earliest = g.Min(l => l.ProcessedAt)
            });

        // Get follower categories from CopyTradeConfigs
        var followerLogins = byFollower.Keys.ToList();
        var configs = await _db.CopyTradeConfigs
            .AsNoTracking()
            .Where(c => (long)c.MasterLogin == (long)masterLogin
                      && followerLogins.Select(f => (long)f).Contains((long)c.FollowerLogin))
            .Select(c => new { c.FollowerLogin, c.FollowerName, c.AdminFeePercent })
            .ToListAsync();

        var configMap = configs.ToDictionary(c => c.FollowerLogin);

        var result = new List<(ulong, string, int, double, double, int, DateTime)>();
        foreach (var kv in byFollower)
        {
            var fl = kv.Key;
            var data = kv.Value;
            int category = configMap.TryGetValue(fl, out var cfg) ? cfg.AdminFeePercent : 50;
            string name = cfg?.FollowerName ?? $"#{fl}";
            double feeAmt = Math.Round(data.total * category / 100.0, 2);
            DateTime ps = since > DateTime.MinValue ? since : data.earliest;
            result.Add((fl, name, category, data.total, feeAmt, data.count, ps));
        }

        return result;
    }

    /// <summary>
    /// Resolve admin account for a master: from AdminFeeConfig, or from appsettings default.
    /// </summary>
    private async Task<ulong> ResolveAdminAccount(ulong masterLogin)
    {
        var cfg = await _db.AdminFeeConfigs
            .FirstOrDefaultAsync(c => (long)c.MasterLogin == (long)masterLogin && c.IsActive);

        if (cfg != null) return cfg.AdminAccountLogin;

        // Fallback to global default
        var defaultAcct = _config.GetValue<ulong>("AdminFee:DefaultAdminAccountLogin");
        return defaultAcct;
    }

    /// <summary>
    /// Process a single master's admin fee settlement using per-follower categories.
    /// </summary>
    private async Task<AdminFeeSettleResult> ProcessOneMaster(
        ulong masterLogin, ulong adminAccountLogin,
        bool dryRun, MT5ManagerService mt5, DateTime now)
    {
        var breakdown = await CalcCategoryBreakdown(masterLogin);

        double accumulatedProfit = Math.Round(breakdown.Sum(b => b.accumulated), 2);
        double feeAmount = Math.Round(breakdown.Sum(b => b.feeAmount), 2);
        int logCount = breakdown.Sum(b => b.logCount);
        DateTime periodStart = breakdown.Any() ? breakdown.Min(b => b.periodStart) : now;

        if (feeAmount <= 0)
        {
            if (!dryRun)
            {
                _db.AdminFeeLogs.Add(new AdminFeeLog
                {
                    MasterLogin = masterLogin,
                    AdminAccountLogin = adminAccountLogin,
                    FeePercent = 0,
                    MasterAccumulatedProfit = accumulatedProfit,
                    FeeAmount = 0,
                    PeriodStart = periodStart,
                    PeriodEnd = now,
                    MasterWithdrawDealId = 0,
                    AdminDepositDealId = 0,
                    Status = "skipped",
                    Notes = $"No accumulated profit to settle (profit={accumulatedProfit:F2}, {logCount} fee logs)",
                    ProcessedAt = now
                });
            }

            return new AdminFeeSettleResult
            {
                MasterLogin = masterLogin,
                AdminAccountLogin = adminAccountLogin,
                Status = "skipped",
                AccumulatedProfit = accumulatedProfit,
                FeePercent = 0.0,
                FeeAmount = 0.0,
                FeeLogCount = logCount,
                MasterWithdrawDealId = 0UL,
                AdminDepositDealId = 0UL,
                Error = accumulatedProfit <= 0
                    ? "No accumulated performance-fee earnings in the period."
                    : null
            };
        }

        // Compute blended fee % for logging: (feeAmount / accumulatedProfit * 100)
        double blendedPct = accumulatedProfit > 0 ? Math.Round(feeAmount / accumulatedProfit * 100.0, 1) : 0;

        ulong masterWithdrawDealId = 0;
        ulong adminDepositDealId = 0;
        string status = dryRun ? "preview" : "ok";
        string? errorMsg = null;

        if (!dryRun)
        {
            try
            {
                var (wid, did) = mt5.Transfer(masterLogin, adminAccountLogin, feeAmount);
                masterWithdrawDealId = wid;
                adminDepositDealId = did;

                if (wid == 0 && did == 0)
                {
                    status = "failed";
                    errorMsg = "Transfer failed: both withdraw and deposit returned deal ID 0.";
                }
                else if (wid > 0 && did == 0)
                {
                    // Withdrawal succeeded but deposit failed — rollback: re-deposit to master
                    status = "failed";
                    errorMsg = $"Partial transfer: withdrew from master (deal={wid}) but deposit to admin failed. Attempting rollback...";
                    try
                    {
                        var rollbackDealId = mt5.Deposit(masterLogin, feeAmount,
                            $"ROLLBACK: admin fee deposit to #{adminAccountLogin} failed | original withdraw deal={wid}");
                        if (rollbackDealId > 0)
                            errorMsg += $" Rollback OK (re-deposited to master, deal={rollbackDealId}).";
                        else
                            errorMsg += " CRITICAL: Rollback deposit also failed! Manual intervention required.";
                    }
                    catch (Exception rbEx)
                    {
                        errorMsg += $" CRITICAL: Rollback failed: {rbEx.Message}. Manual intervention required.";
                    }
                }
                else if (wid == 0 && did > 0)
                {
                    status = "failed";
                    errorMsg = $"Partial transfer: withdraw from master failed but deposit to admin succeeded (deal={did}). Attempting rollback...";
                    try
                    {
                        var rollbackDealId = mt5.Withdraw(adminAccountLogin, feeAmount,
                            $"ROLLBACK: admin fee withdraw from #{masterLogin} failed | original deposit deal={did}");
                        if (rollbackDealId > 0)
                            errorMsg += $" Rollback OK (withdrew from admin, deal={rollbackDealId}).";
                        else
                            errorMsg += " CRITICAL: Rollback withdraw also failed! Manual intervention required.";
                    }
                    catch (Exception rbEx)
                    {
                        errorMsg += $" CRITICAL: Rollback failed: {rbEx.Message}. Manual intervention required.";
                    }
                }
            }
            catch (Exception ex)
            {
                status = "failed";
                errorMsg = ex.Message;
            }

            int n50 = breakdown.Count(b => b.category == 50);
            int n100 = breakdown.Count(b => b.category == 100);

            _db.AdminFeeLogs.Add(new AdminFeeLog
            {
                MasterLogin = masterLogin,
                AdminAccountLogin = adminAccountLogin,
                FeePercent = blendedPct,
                MasterAccumulatedProfit = accumulatedProfit,
                FeeAmount = feeAmount,
                PeriodStart = periodStart,
                PeriodEnd = now,
                MasterWithdrawDealId = masterWithdrawDealId,
                AdminDepositDealId = adminDepositDealId,
                Status = status,
                Notes = errorMsg ?? $"Per-category settle: {n50}×50% + {n100}×100% | {logCount} fee logs",
                ProcessedAt = now
            });
        }

        return new AdminFeeSettleResult
        {
            MasterLogin = masterLogin,
            AdminAccountLogin = adminAccountLogin,
            Status = status,
            AccumulatedProfit = accumulatedProfit,
            FeePercent = blendedPct,
            FeeAmount = feeAmount,
            FeeLogCount = logCount,
            MasterWithdrawDealId = masterWithdrawDealId,
            AdminDepositDealId = adminDepositDealId,
            Error = errorMsg
        };
    }
}

// ─────────────────────────────────────────────────────────────────────────
// Request DTOs
// ─────────────────────────────────────────────────────────────────────────

public record AdminFeeConfigRequest(
    ulong MasterLogin,
    ulong AdminAccountLogin
);

public record AdminFeeSettleRequest(
    ulong  MasterLogin,    // 0 = all masters with active configs
    bool   DryRun = false
);

/// <summary>
/// Bulk-set admin fee category for followers.
/// Option A: { masterLogin, followers: [{ followerLogin, adminFeePercent }] } — per-follower
/// Option B: { masterLogin, followerLogins: [1001, 1002], adminFeePercent: 100 } — batch same %
/// Option C: { masterLogin, adminFeePercent: 50 } — apply to ALL followers of this master
/// </summary>
public record SetCategoriesRequest(
    ulong MasterLogin,
    int AdminFeePercent = 50,
    List<FollowerCategoryItem>? Followers = null,
    List<ulong>? FollowerLogins = null
);

public record FollowerCategoryItem(
    ulong FollowerLogin,
    int   AdminFeePercent
);

/// <summary>Typed result for admin fee settlement per master (replaces dynamic/anonymous types).</summary>
public class AdminFeeSettleResult
{
    public ulong MasterLogin { get; set; }
    public ulong AdminAccountLogin { get; set; }
    public string Status { get; set; } = "";
    public double AccumulatedProfit { get; set; }
    public double FeePercent { get; set; }
    public double FeeAmount { get; set; }
    public int FeeLogCount { get; set; }
    public ulong MasterWithdrawDealId { get; set; }
    public ulong AdminDepositDealId { get; set; }
    public string? Error { get; set; }
}
