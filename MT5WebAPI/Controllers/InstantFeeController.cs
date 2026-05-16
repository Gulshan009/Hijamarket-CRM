using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Instant Fee — per-trade fee that is deducted from a slave's account and
/// credited to the master's account the moment a copied trade closes in profit.
///
/// Endpoints
/// ──────────────────────────────────────────────────────────────────────────
/// GET  /api/instantfee/logs                        – all logs (newest first)
/// GET  /api/instantfee/logs/master/{masterLogin}   – logs for a specific master
/// GET  /api/instantfee/logs/follower/{followerLogin} – logs for a specific slave
/// GET  /api/instantfee/summary                     – total fees per master/follower pair
/// PUT  /api/instantfee/master/{masterLogin}/setpercent?fee=X – update fee % for all followers of a master
/// </summary>
[ApiController]
[Route("api/instantfee")]
public class InstantFeeController : ControllerBase
{
    private readonly AppDbContext _db;

    public InstantFeeController(AppDbContext db) => _db = db;

    // ─── Bulk set fee % for all followers of a master ───────────────────────

    /// <summary>
    /// Update InstantFeePercent on every CopyTradeConfig where MasterLogin == masterLogin.
    /// Also updates configs where FollowerLogin is the master's own copy subscriptions.
    /// </summary>
    [HttpPut("master/{masterLogin}/setpercent")]
    public async Task<IActionResult> SetMasterPercent(ulong masterLogin, [FromQuery] double fee)
    {
        fee = Math.Clamp(fee, 0, 100);
        var configs = await _db.CopyTradeConfigs
            .Where(c => c.MasterLogin == masterLogin)
            .ToListAsync();

        if (configs.Count == 0)
            return Ok(new { updated = 0, masterLogin, fee });

        foreach (var c in configs)
            c.InstantFeePercent = fee;

        await _db.SaveChangesAsync();
        return Ok(new { updated = configs.Count, masterLogin, fee });
    }

    // ─── All logs ───────────────────────────────────────────────────────────

    /// <summary>List instant-fee log entries (most recent first).</summary>
    [HttpGet("logs")]
    public async Task<IActionResult> GetLogs([FromQuery] int limit = 200)
    {
        limit = Math.Clamp(limit, 1, 2000);
        var logs = await _db.InstantFeeLogs
            .AsNoTracking()
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();

        return Ok(new { count = logs.Count, logs });
    }

    // ─── By master ──────────────────────────────────────────────────────────

    /// <summary>List instant-fee logs for a specific master account.</summary>
    [HttpGet("logs/master/{masterLogin}")]
    public async Task<IActionResult> GetByMaster(ulong masterLogin, [FromQuery] int limit = 200)
    {
        limit = Math.Clamp(limit, 1, 2000);
        var logs = await _db.InstantFeeLogs
            .AsNoTracking()
            .Where(l => l.MasterLogin == masterLogin)
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();

        var totalFee = logs.Where(l => l.Status == "ok").Sum(l => l.FeeAmount);
        return Ok(new { masterLogin, count = logs.Count, totalFeeCollected = Math.Round(totalFee, 2), logs });
    }

    // ─── By follower ────────────────────────────────────────────────────────

    /// <summary>List instant-fee logs for a specific follower (slave) account.</summary>
    [HttpGet("logs/follower/{followerLogin}")]
    public async Task<IActionResult> GetByFollower(ulong followerLogin, [FromQuery] int limit = 200)
    {
        limit = Math.Clamp(limit, 1, 2000);
        var logs = await _db.InstantFeeLogs
            .AsNoTracking()
            .Where(l => l.FollowerLogin == followerLogin)
            .OrderByDescending(l => l.ProcessedAt)
            .Take(limit)
            .ToListAsync();

        var totalFee = logs.Where(l => l.Status == "ok").Sum(l => l.FeeAmount);
        return Ok(new { followerLogin, count = logs.Count, totalFeeDeducted = Math.Round(totalFee, 2), logs });
    }

    // ─── Summary ────────────────────────────────────────────────────────────

    /// <summary>
    /// Aggregated summary: total fees collected per master/follower pair.
    /// </summary>
    [HttpGet("summary")]
    public async Task<IActionResult> GetSummary()
    {
        var summary = await _db.InstantFeeLogs
            .AsNoTracking()
            .Where(l => l.Status == "ok")
            .GroupBy(l => new { l.MasterLogin, l.FollowerLogin, l.FeePercent })
            .Select(g => new
            {
                masterLogin   = g.Key.MasterLogin,
                followerLogin = g.Key.FollowerLogin,
                feePercent    = g.Key.FeePercent,
                tradeCount    = g.Count(),
                totalProfit   = Math.Round(g.Sum(x => x.CloseProfit), 2),
                totalFee      = Math.Round(g.Sum(x => x.FeeAmount), 2),
                lastSettled   = g.Max(x => x.ProcessedAt)
            })
            .OrderByDescending(s => s.totalFee)
            .ToListAsync();

        return Ok(new { count = summary.Count, summary });
    }
}
