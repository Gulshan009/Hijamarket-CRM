using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/leaderboard")]
public class LeaderboardController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public LeaderboardController(MT5ManagerService mt5) => _mt5 = mt5;

    /// <summary>
    /// Top traders ranked by net profit, win rate, or equity growth.
    /// Provide either ?group= to scan a group, or ?logins= as a CSV list.
    /// </summary>
    [HttpGet]
    public IActionResult Get(
        [FromQuery] string? group   = null,
        [FromQuery] string? logins  = null,
        [FromQuery] string  metric  = "profit",   // profit | winrate | equity | trades
        [FromQuery] string  period  = "monthly",  // weekly | monthly | quarterly | alltime
        [FromQuery] int     limit   = 20,
        [FromQuery] bool    exclude_demo = true)
    {
        try
        {
            var targets = ResolveLogins(group, logins);
            if (targets.Count == 0)
                return BadRequest(new { error = "Provide ?group=<name> or ?logins=<csv>" });

            int days = period switch
            {
                "weekly"    => 7,
                "monthly"   => 30,
                "quarterly" => 90,
                "alltime"   => 3650,
                _           => 30,
            };

            var fromTs = new DateTimeOffset(DateTime.UtcNow.AddDays(-days)).ToUnixTimeSeconds();
            var toTs   = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();

            var entries = new List<object>();

            foreach (var login in targets.Take(500))
            {
                try
                {
                    var deals = _mt5.GetDeals(login, fromTs, toTs)
                        .Where(d => d.Entry == "DEAL_ENTRY_OUT" && d.Action == "DEAL_BUY" || d.Action == "DEAL_SELL" ||
                                    d.Entry.Contains("OUT"))
                        .ToList();

                    if (deals.Count == 0) continue;

                    double netProfit   = deals.Sum(d => d.Profit + d.Swap + d.Commission);
                    int    total       = deals.Count;
                    int    profitable  = deals.Count(d => d.Profit > 0);
                    double winRate     = total > 0 ? (double)profitable / total * 100.0 : 0;

                    UserInfo? user = null;
                    try { user = _mt5.UserGet(login); } catch { /* skip */ }
                    if (exclude_demo && (user?.Group?.Contains("demo", StringComparison.OrdinalIgnoreCase) == true)) continue;

                    entries.Add(new
                    {
                        login,
                        name        = user?.Name ?? "",
                        group       = user?.Group ?? "",
                        netProfit   = Math.Round(netProfit, 2),
                        trades      = total,
                        winRate     = Math.Round(winRate, 1),
                        balance     = user?.Balance ?? 0,
                    });
                }
                catch { /* skip accounts that error */ }
            }

            var ranked = metric switch
            {
                "winrate" => entries.OrderByDescending(e => ((dynamic)e).winRate).ToList(),
                "equity"  => entries.OrderByDescending(e => ((dynamic)e).balance).ToList(),
                "trades"  => entries.OrderByDescending(e => ((dynamic)e).trades).ToList(),
                _         => entries.OrderByDescending(e => ((dynamic)e).netProfit).ToList(),
            };

            var top = ranked.Take(limit).Select((e, i) =>
            {
                dynamic d = e;
                return new { rank = i + 1, d.login, d.name, d.group, d.netProfit, d.trades, d.winRate, d.balance };
            }).ToList();

            return Ok(new
            {
                metric,
                period,
                days,
                count   = top.Count,
                scanned = targets.Count,
                board   = top,
            });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>A single account's rank within its group for a given metric</summary>
    [HttpGet("rank/{login}")]
    public IActionResult Rank(
        ulong login,
        [FromQuery] string metric = "profit",
        [FromQuery] string period = "monthly")
    {
        try
        {
            UserInfo? user = null;
            try { user = _mt5.UserGet(login); } catch { }
            if (user == null) return NotFound(new { error = "Account not found" });

            var groupUsers = _mt5.GetUsersByGroup(user.Group).Select(u => u.Login).ToList();

            int days  = period switch { "weekly" => 7, "quarterly" => 90, "alltime" => 3650, _ => 30 };
            var from  = new DateTimeOffset(DateTime.UtcNow.AddDays(-days)).ToUnixTimeSeconds();
            var to    = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();

            double myValue = GetMetricValue(login, from, to, metric);
            int rank = 1;
            int total = 0;
            foreach (var l in groupUsers)
            {
                try
                {
                    double v = GetMetricValue(l, from, to, metric);
                    total++;
                    if (v > myValue) rank++;
                }
                catch { /* skip */ }
            }

            return Ok(new { login, group = user.Group, metric, period, rank, total, value = Math.Round(myValue, 2) });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    private double GetMetricValue(ulong login, long from, long to, string metric)
    {
        var deals = _mt5.GetDeals(login, from, to);
        return metric switch
        {
            "winrate" => deals.Count > 0 ? (double)deals.Count(d => d.Profit > 0) / deals.Count * 100 : 0,
            "trades"  => deals.Count,
            _         => deals.Sum(d => d.Profit + d.Swap + d.Commission),
        };
    }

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
