using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/audit")]
public class AuditController : ControllerBase
{
    private readonly AppDbContext _db;

    public AuditController(AppDbContext db) => _db = db;

    /// <summary>
    /// Query the admin action audit log (all POST/PUT/PATCH/DELETE calls recorded by ApiActivityLogFilter).
    /// </summary>
    [HttpGet]
    public async Task<IActionResult> List(
        [FromQuery] string?   method    = null,
        [FromQuery] string?   endpoint  = null,
        [FromQuery] string?   ip        = null,
        [FromQuery] int?      status    = null,
        [FromQuery] string?   from      = null,
        [FromQuery] string?   to        = null,
        [FromQuery] int       limit     = 200)
    {
        var q = _db.ApiActivityLogs.AsNoTracking().AsQueryable();

        if (!string.IsNullOrEmpty(method))
            q = q.Where(l => l.Method == method.ToUpperInvariant());

        if (!string.IsNullOrEmpty(endpoint))
            q = q.Where(l => l.Endpoint.Contains(endpoint));

        if (!string.IsNullOrEmpty(ip))
            q = q.Where(l => l.IpAddress == ip);

        if (status.HasValue)
            q = q.Where(l => l.StatusCode == status.Value);

        if (DateTime.TryParse(from, out var fd))
            q = q.Where(l => l.Timestamp >= fd);

        if (DateTime.TryParse(to, out var td))
            q = q.Where(l => l.Timestamp <= td.AddDays(1));

        var logs = await q
            .OrderByDescending(l => l.Timestamp)
            .Take(Math.Min(limit, 1000))
            .ToListAsync();

        return Ok(new
        {
            count = logs.Count,
            logs  = logs.Select(l => new
            {
                l.Id,
                l.Timestamp,
                l.Method,
                l.Endpoint,
                l.StatusCode,
                l.IpAddress,
                requestBody  = l.RequestBody?.Length > 500
                    ? l.RequestBody[..500] + "…"
                    : l.RequestBody,
                responseSummary = l.ResponseSummary,
            }),
        });
    }

    /// <summary>Audit log for balance operations specifically</summary>
    [HttpGet("balance")]
    public async Task<IActionResult> BalanceOps(
        [FromQuery] ulong?  login   = null,
        [FromQuery] string? opType  = null,
        [FromQuery] string? from    = null,
        [FromQuery] string? to      = null,
        [FromQuery] int     limit   = 200)
    {
        var q = _db.BalanceOpLogs.AsNoTracking().AsQueryable();

        if (login.HasValue && login > 0) q = q.Where(l => l.Login == login.Value);
        if (!string.IsNullOrEmpty(opType)) q = q.Where(l => l.OperationType == opType);
        if (DateTime.TryParse(from, out var fd)) q = q.Where(l => l.CreatedAt >= fd);
        if (DateTime.TryParse(to,   out var td)) q = q.Where(l => l.CreatedAt <= td.AddDays(1));

        var logs = await q
            .OrderByDescending(l => l.CreatedAt)
            .Take(Math.Min(limit, 2000))
            .ToListAsync();

        return Ok(new
        {
            count = logs.Count,
            totalAmount = logs.Where(l => l.Status == "ok").Sum(l => l.Amount),
            logs,
        });
    }

    /// <summary>Summary: operation counts and amounts grouped by type</summary>
    [HttpGet("balance/summary")]
    public async Task<IActionResult> BalanceSummary(
        [FromQuery] string? from = null,
        [FromQuery] string? to   = null)
    {
        var q = _db.BalanceOpLogs.AsNoTracking().Where(l => l.Status == "ok");

        if (DateTime.TryParse(from, out var fd)) q = q.Where(l => l.CreatedAt >= fd);
        if (DateTime.TryParse(to,   out var td)) q = q.Where(l => l.CreatedAt <= td.AddDays(1));

        var summary = await q
            .GroupBy(l => l.OperationType)
            .Select(g => new
            {
                operation   = g.Key,
                count       = g.Count(),
                totalAmount = g.Sum(l => l.Amount),
            })
            .OrderBy(x => x.operation)
            .ToListAsync();

        return Ok(new { from, to, summary });
    }
}
