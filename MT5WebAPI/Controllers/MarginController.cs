using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/margin")]
public class MarginController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public MarginController(MT5ManagerService mt5) => _mt5 = mt5;

    /// <summary>
    /// Accounts with margin level below the given threshold.
    /// Scans all accounts in a group (or a comma-separated login list).
    /// </summary>
    [HttpGet("at-risk")]
    public IActionResult AtRisk(
        [FromQuery] string? group       = null,
        [FromQuery] string? logins      = null,
        [FromQuery] double  level       = 150,
        [FromQuery] int     limit       = 200)
    {
        try
        {
            var targets = ResolveLogins(group, logins);
            if (targets.Count == 0)
                return BadRequest(new { error = "Provide ?group=<name> or ?logins=<csv>" });

            var results = new List<object>();
            foreach (var login in targets.Take(2000))
            {
                try
                {
                    var acct = _mt5.GetAccountInfo(login);
                    if (acct.Margin <= 0) continue;
                    var marginLevel = acct.Equity / acct.Margin * 100.0;
                    if (marginLevel <= level)
                        results.Add(new
                        {
                            login,
                            name         = acct.Name,
                            group        = acct.Group,
                            balance      = Math.Round(acct.Balance, 2),
                            equity       = Math.Round(acct.Equity, 2),
                            margin       = Math.Round(acct.Margin, 2),
                            marginFree   = Math.Round(acct.MarginFree, 2),
                            marginLevel  = Math.Round(marginLevel, 2),
                        });
                }
                catch { /* skip accounts that fail to load */ }
            }

            results = results
                .OrderBy(r => (double)((dynamic)r).marginLevel)
                .Take(limit)
                .ToList();

            return Ok(new
            {
                threshold   = level,
                count       = results.Count,
                scanned     = targets.Count,
                accounts    = results,
            });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Accounts currently in margin call (margin level &lt; 100%)</summary>
    [HttpGet("calls")]
    public IActionResult MarginCalls(
        [FromQuery] string? group  = null,
        [FromQuery] string? logins = null,
        [FromQuery] int     limit  = 200)
        => AtRisk(group, logins, 100, limit);

    /// <summary>Accounts that would be stopped out (margin level &lt; stop-out level, approx 50%)</summary>
    [HttpGet("stopout-risk")]
    public IActionResult StopOutRisk(
        [FromQuery] string? group  = null,
        [FromQuery] string? logins = null,
        [FromQuery] double  level  = 50,
        [FromQuery] int     limit  = 200)
        => AtRisk(group, logins, level, limit);

    /// <summary>Summary: count of at-risk, margin-call, and healthy accounts in a group</summary>
    [HttpGet("summary")]
    public IActionResult Summary([FromQuery] string group)
    {
        if (string.IsNullOrWhiteSpace(group))
            return BadRequest(new { error = "?group= is required" });
        try
        {
            var users = _mt5.GetUsersByGroup(group);
            int healthy = 0, warning = 0, call = 0, stopout = 0, noMargin = 0;

            foreach (var u in users)
            {
                try
                {
                    var acct = _mt5.GetAccountInfo(u.Login);
                    if (acct.Margin <= 0) { noMargin++; continue; }
                    var ml = acct.Equity / acct.Margin * 100.0;
                    if      (ml < 50)  stopout++;
                    else if (ml < 100) call++;
                    else if (ml < 150) warning++;
                    else               healthy++;
                }
                catch { noMargin++; }
            }

            return Ok(new
            {
                group,
                total    = users.Count,
                healthy,
                warning,   // 100–150%
                marginCall = call,   // < 100%
                stopoutRisk = stopout, // < 50%
                noMargin,  // no open positions
            });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private List<ulong> ResolveLogins(string? group, string? loginsCsv)
    {
        if (!string.IsNullOrWhiteSpace(loginsCsv))
            return loginsCsv.Split(',', StringSplitOptions.RemoveEmptyEntries)
                .Select(s => ulong.TryParse(s.Trim(), out var l) ? l : 0UL)
                .Where(l => l > 0).ToList();

        if (!string.IsNullOrWhiteSpace(group))
            return _mt5.GetUsersByGroup(group).Select(u => u.Login).ToList();

        return new List<ulong>();
    }
}
