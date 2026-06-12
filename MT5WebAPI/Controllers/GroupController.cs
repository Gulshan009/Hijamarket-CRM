using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/group")]
public class GroupController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public GroupController(MT5ManagerService mt5) => _mt5 = mt5;

    /// <summary>List all MT5 groups on the server</summary>
    [HttpGet]
    public IActionResult List()
    {
        try
        {
            var groups = _mt5.GetGroups();
            return Ok(new { count = groups.Count, groups });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Full config for a single group (spread, commission, margin, etc.)</summary>
    [HttpGet("{name}")]
    public IActionResult Config(string name)
    {
        try
        {
            var config = _mt5.GetGroupConfig(name);
            return Ok(config);
        }
        catch (MT5Exception ex) when (ex.Message.Contains("not found") || ex.Message.Contains("NOTFOUND"))
        {
            return NotFound(new { error = $"Group '{name}' not found" });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>All accounts in a group with balance info</summary>
    [HttpGet("{name}/accounts")]
    public IActionResult Accounts(string name, [FromQuery] int limit = 500)
    {
        try
        {
            var users = _mt5.GetUsersByGroup(name);
            if (limit > 0) users = users.Take(limit).ToList();
            return Ok(new { group = name, count = users.Count, accounts = users });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Total number of groups configured on the server</summary>
    [HttpGet("total")]
    public IActionResult Total()
    {
        try
        {
            return Ok(new { total = _mt5.GetGroupTotal() });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Add a new group (or update an existing one) by cloning settings from a source group</summary>
    [HttpPost("add")]
    public IActionResult Add([FromBody] AddGroupRequest req)
    {
        try
        {
            _mt5.AddOrUpdateGroup(req.Name, req.SourceGroup);
            return Ok(new { success = true, name = req.Name, sourceGroup = req.SourceGroup });
        }
        catch (NotSupportedException ex)
        {
            return StatusCode(501, new { error = ex.Message });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Delete a group from the server</summary>
    [HttpDelete("{name}")]
    public IActionResult Delete(string name)
    {
        try
        {
            _mt5.DeleteGroup(name);
            return Ok(new { success = true, name });
        }
        catch (NotSupportedException ex)
        {
            return StatusCode(501, new { error = ex.Message });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Aggregate stats for a group: total balance, equity, active traders, open positions</summary>
    [HttpGet("{name}/stats")]
    public IActionResult Stats(string name)
    {
        try
        {
            var users = _mt5.GetUsersByGroup(name);
            if (users.Count == 0)
                return Ok(new { group = name, accounts = 0, totalBalance = 0, totalEquity = 0, totalCredit = 0, activeTraders = 0 });

            var logins = users.Select(u => u.Login).ToList();
            var posMap = _mt5.GetAllPositionsBulk(logins);

            double totalBalance = users.Sum(u => u.Balance);
            double totalEquity  = users.Sum(u => u.Balance); // equity requires live account fetch — use balance as approximation
            double totalCredit  = users.Sum(u => u.Credit);
            int activeTraders   = posMap.Count(kv => kv.Value.Count > 0);
            int totalPositions  = posMap.Values.Sum(v => v.Count);
            double totalOpenPnL = posMap.Values.SelectMany(v => v).Sum(p => p.Profit);

            return Ok(new
            {
                group           = name,
                accounts        = users.Count,
                totalBalance    = Math.Round(totalBalance, 2),
                totalCredit     = Math.Round(totalCredit, 2),
                activeTraders,
                totalOpenPositions = totalPositions,
                totalOpenPnL    = Math.Round(totalOpenPnL, 2),
                avgBalance      = users.Count > 0 ? Math.Round(totalBalance / users.Count, 2) : 0,
            });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }
}
