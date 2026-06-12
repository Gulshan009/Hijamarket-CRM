using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/ib")]
public class IbController : ControllerBase
{
    private readonly AppDbContext       _db;
    private readonly MT5ManagerService  _mt5;

    public IbController(AppDbContext db, MT5ManagerService mt5)
    {
        _db  = db;
        _mt5 = mt5;
    }

    // ── Config CRUD ───────────────────────────────────────────────────────────

    [HttpGet("configs")]
    public async Task<IActionResult> ListConfigs()
    {
        var configs = await _db.IbConfigs.AsNoTracking().OrderBy(c => c.IbLogin).ToListAsync();
        return Ok(new { count = configs.Count, configs });
    }

    [HttpGet("configs/{id:int}")]
    public async Task<IActionResult> GetConfig(int id)
    {
        var c = await _db.IbConfigs.AsNoTracking().FirstOrDefaultAsync(x => x.Id == id);
        return c == null ? NotFound(new { error = "IB config not found" }) : Ok(c);
    }

    [HttpPost("configs")]
    public async Task<IActionResult> CreateConfig([FromBody] CreateIbConfigRequest req)
    {
        if (!ModelState.IsValid) return BadRequest(ModelState);

        var config = new IbConfig
        {
            IbLogin         = req.IbLogin,
            IbName          = req.IbName,
            RebatePerLot    = req.RebatePerLot,
            RestrictToGroup = req.RestrictToGroup,
            Notes           = req.Notes,
            IsActive        = true,
        };
        _db.IbConfigs.Add(config);
        await _db.SaveChangesAsync();
        return Ok(new { message = "IB config created", config });
    }

    [HttpPut("configs/{id:int}")]
    public async Task<IActionResult> UpdateConfig(int id, [FromBody] CreateIbConfigRequest req)
    {
        var config = await _db.IbConfigs.FindAsync(id);
        if (config == null) return NotFound(new { error = "IB config not found" });

        config.IbName          = req.IbName;
        config.RebatePerLot    = req.RebatePerLot;
        config.RestrictToGroup = req.RestrictToGroup;
        config.Notes           = req.Notes;
        await _db.SaveChangesAsync();
        return Ok(new { message = "IB config updated", config });
    }

    [HttpDelete("configs/{id:int}")]
    public async Task<IActionResult> DeleteConfig(int id)
    {
        var config = await _db.IbConfigs.FindAsync(id);
        if (config == null) return NotFound(new { error = "IB config not found" });
        _db.IbConfigs.Remove(config);
        await _db.SaveChangesAsync();
        return Ok(new { message = "IB config deleted", id });
    }

    // ── Client links ──────────────────────────────────────────────────────────

    /// <summary>Link a client account to an IB for rebate attribution</summary>
    [HttpPost("link")]
    public async Task<IActionResult> LinkClient([FromBody] LinkIbClientRequest req)
    {
        if (!ModelState.IsValid) return BadRequest(ModelState);

        if (await _db.IbClientLinks.AnyAsync(l => l.IbLogin == req.IbLogin && l.ClientLogin == req.ClientLogin))
            return Conflict(new { error = "This client is already linked to this IB" });

        var link = new IbClientLink { IbLogin = req.IbLogin, ClientLogin = req.ClientLogin };
        _db.IbClientLinks.Add(link);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Client linked to IB", ibLogin = req.IbLogin, clientLogin = req.ClientLogin });
    }

    /// <summary>Remove IB → client link</summary>
    [HttpDelete("link")]
    public async Task<IActionResult> UnlinkClient([FromQuery] ulong ibLogin, [FromQuery] ulong clientLogin)
    {
        var link = await _db.IbClientLinks.FirstOrDefaultAsync(l => l.IbLogin == ibLogin && l.ClientLogin == clientLogin);
        if (link == null) return NotFound(new { error = "Link not found" });
        _db.IbClientLinks.Remove(link);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Client unlinked from IB" });
    }

    /// <summary>List all clients linked to an IB</summary>
    [HttpGet("{ibLogin}/clients")]
    public async Task<IActionResult> Clients(ulong ibLogin)
    {
        var links = await _db.IbClientLinks.AsNoTracking()
            .Where(l => l.IbLogin == ibLogin)
            .ToListAsync();
        return Ok(new { ibLogin, count = links.Count, clients = links.Select(l => new { l.ClientLogin, l.LinkedAt }) });
    }

    // ── Volume query ──────────────────────────────────────────────────────────

    /// <summary>Traded volume (lots) for a client account in a date range — basis for rebate calculation</summary>
    [HttpGet("{login}/volume")]
    public IActionResult Volume(
        ulong   login,
        [FromQuery] string? from = null,
        [FromQuery] string? to   = null)
    {
        try
        {
            var dtTo   = to   != null && DateTime.TryParse(to,   out var t) ? t : DateTime.UtcNow;
            var dtFrom = from != null && DateTime.TryParse(from, out var f) ? f : dtTo.AddDays(-30);

            var fromTs = new DateTimeOffset(dtFrom, TimeSpan.Zero).ToUnixTimeSeconds();
            var toTs   = new DateTimeOffset(dtTo,   TimeSpan.Zero).ToUnixTimeSeconds();

            var deals  = _mt5.GetDeals(login, fromTs, toTs)
                .Where(d => d.Entry.Contains("IN") || d.Action == "DEAL_BUY" || d.Action == "DEAL_SELL")
                .ToList();

            double totalLots   = deals.Sum(d => d.Volume);
            double totalProfit = deals.Sum(d => d.Profit + d.Commission + d.Swap);

            var bySymbol = deals
                .GroupBy(d => d.Symbol)
                .Select(g => new { symbol = g.Key, lots = Math.Round(g.Sum(d => d.Volume), 2), trades = g.Count() })
                .OrderByDescending(x => x.lots)
                .ToList();

            return Ok(new { login, from = dtFrom, to = dtTo, totalLots = Math.Round(totalLots, 2), totalTrades = deals.Count, totalProfit = Math.Round(totalProfit, 2), bySymbol });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    // ── Rebate payment ────────────────────────────────────────────────────────

    /// <summary>
    /// Pay a rebate to the IB account based on volume traded by a client.
    /// The rebate amount = volume × config.RebatePerLot.
    /// </summary>
    [HttpPost("rebate")]
    public async Task<IActionResult> PayRebate([FromBody] PayIbRebateRequest req)
    {
        if (!ModelState.IsValid) return BadRequest(ModelState);

        var config = await _db.IbConfigs.FirstOrDefaultAsync(c => c.IbLogin == req.IbLogin && c.IsActive);
        if (config == null) return NotFound(new { error = "No active IB config for this IB login" });

        double amount = Math.Round(req.Volume * config.RebatePerLot, 2);
        if (amount <= 0) return BadRequest(new { error = "Calculated rebate amount is 0. Check volume and RebatePerLot." });

        string comment = req.Comment ?? $"IB rebate: {req.Volume} lots {req.Symbol} client {req.ClientLogin}";

        var log = new IbRebateLog
        {
            IbLogin      = req.IbLogin,
            ClientLogin  = req.ClientLogin,
            Symbol       = req.Symbol,
            Volume       = req.Volume,
            RebatePerLot = config.RebatePerLot,
            RebateAmount = amount,
            Comment      = comment,
        };

        try
        {
            var dealId = _mt5.Deposit(req.IbLogin, amount, comment);
            log.DealId = dealId;
            log.Status = "ok";
        }
        catch (Exception ex)
        {
            log.Status       = "failed";
            log.ErrorMessage = ex.Message;
            _db.IbRebateLogs.Add(log);
            await _db.SaveChangesAsync();
            return StatusCode(500, new { error = $"Rebate deposit failed: {ex.Message}", ibLogin = req.IbLogin, amount });
        }

        _db.IbRebateLogs.Add(log);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Rebate paid", ibLogin = req.IbLogin, clientLogin = req.ClientLogin, amount, dealId = log.DealId });
    }

    // ── Rebate logs ───────────────────────────────────────────────────────────

    [HttpGet("logs")]
    public async Task<IActionResult> Logs(
        [FromQuery] ulong?  ibLogin     = null,
        [FromQuery] ulong?  clientLogin = null,
        [FromQuery] string? from        = null,
        [FromQuery] string? to          = null,
        [FromQuery] int     limit       = 200)
    {
        var q = _db.IbRebateLogs.AsNoTracking().AsQueryable();

        if (ibLogin.HasValue     && ibLogin > 0)     q = q.Where(l => l.IbLogin     == ibLogin.Value);
        if (clientLogin.HasValue && clientLogin > 0) q = q.Where(l => l.ClientLogin == clientLogin.Value);
        if (DateTime.TryParse(from, out var fd)) q = q.Where(l => l.PaidAt >= fd);
        if (DateTime.TryParse(to,   out var td)) q = q.Where(l => l.PaidAt <= td.AddDays(1));

        var logs = await q.OrderByDescending(l => l.PaidAt).Take(limit).ToListAsync();

        return Ok(new
        {
            count       = logs.Count,
            totalRebate = Math.Round(logs.Where(l => l.Status == "ok").Sum(l => l.RebateAmount), 2),
            logs,
        });
    }

    /// <summary>Summary per IB: total volume, total rebates paid</summary>
    [HttpGet("summary")]
    public async Task<IActionResult> Summary()
    {
        var summary = await _db.IbRebateLogs
            .AsNoTracking()
            .Where(l => l.Status == "ok")
            .GroupBy(l => l.IbLogin)
            .Select(g => new
            {
                ibLogin      = g.Key,
                totalVolume  = g.Sum(l => l.Volume),
                totalRebate  = g.Sum(l => l.RebateAmount),
                tradeCount   = g.Count(),
            })
            .OrderByDescending(x => x.totalRebate)
            .ToListAsync();

        return Ok(new { count = summary.Count, summary });
    }
}
