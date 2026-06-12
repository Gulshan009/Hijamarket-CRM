using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Account cleanup: find inactive accounts, archive them (disable trading + mark
/// read-only at the MT5 level and record locally), and restore archived accounts.
/// </summary>
[ApiController]
[Route("api/cleanup")]
public class CleanupController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly AppDbContext _db;

    public CleanupController(MT5ManagerService mt5, AppDbContext db)
    {
        _mt5 = mt5;
        _db = db;
    }

    /// <summary>List all currently archived accounts.</summary>
    [HttpGet("get-archive")]
    public async Task<IActionResult> GetArchive()
    {
        var rows = await _db.ArchivedAccounts.OrderByDescending(a => a.ArchivedAt).ToListAsync();
        return Ok(new { count = rows.Count, accounts = rows });
    }

    /// <summary>Archive a single account: disable trading/login and mark read-only, then record it.</summary>
    [HttpPost("archive/{login}")]
    public async Task<IActionResult> Archive(ulong login, [FromBody] ArchiveAccountRequest? req)
    {
        try
        {
            var result = await ArchiveOne(login, req?.Reason, req?.ArchivedBy);
            return Ok(result);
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

    /// <summary>Archive multiple accounts at once.</summary>
    [HttpPost("archive-batch")]
    public async Task<IActionResult> ArchiveBatch([FromBody] ArchiveBatchRequest req)
    {
        var results = new List<object>();
        foreach (var login in req.Logins)
        {
            try
            {
                results.Add(await ArchiveOne(login, req.Reason, req.ArchivedBy));
            }
            catch (Exception ex)
            {
                results.Add(new { login, success = false, error = ex.Message });
            }
        }
        return Ok(new { count = results.Count, results });
    }

    /// <summary>Restore a previously archived account (re-enable trading/login, clear read-only).</summary>
    [HttpPost("restore/{login}")]
    public async Task<IActionResult> Restore(ulong login)
    {
        try
        {
            var row = await _db.ArchivedAccounts.FirstOrDefaultAsync(a => a.Login == login);
            if (row == null)
                return NotFound(new { error = $"Login {login} is not archived" });

            var raw = _mt5.SetUserRights(login, new Dictionary<string, bool>
            {
                ["enabled"] = true,
                ["trade_disabled"] = false,
                ["readonly"] = false,
            });

            _db.ArchivedAccounts.Remove(row);
            await _db.SaveChangesAsync();

            return Ok(new { login, restored = true, rawRights = raw });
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

    /// <summary>Find accounts in a group with no trading activity in the last N days.</summary>
    [HttpGet("inactive/{group}")]
    public IActionResult Inactive(string group, [FromQuery] int days = 90)
    {
        try
        {
            var accounts = _mt5.GetInactiveAccounts(group, days);
            return Ok(new { count = accounts.Count, days, accounts });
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

    private async Task<object> ArchiveOne(ulong login, string? reason, string? archivedBy)
    {
        var rightsObj = _mt5.GetUserRights(login);
        ulong previousRights = (ulong)rightsObj.GetType().GetProperty("raw")!.GetValue(rightsObj)!;
        string group = "";
        try { group = _mt5.UserGet(login)?.Group ?? ""; } catch { /* best-effort */ }

        var raw = _mt5.SetUserRights(login, new Dictionary<string, bool>
        {
            ["enabled"] = false,
            ["trade_disabled"] = true,
            ["readonly"] = true,
        });

        var existing = await _db.ArchivedAccounts.FirstOrDefaultAsync(a => a.Login == login);
        if (existing == null)
        {
            _db.ArchivedAccounts.Add(new ArchivedAccount
            {
                Login = login,
                Group = group,
                Reason = reason,
                ArchivedBy = archivedBy,
                PreviousRights = previousRights,
                ArchivedAt = DateTime.UtcNow,
            });
        }
        else
        {
            existing.Reason = reason;
            existing.ArchivedBy = archivedBy;
            existing.PreviousRights = previousRights;
            existing.ArchivedAt = DateTime.UtcNow;
        }
        await _db.SaveChangesAsync();

        return new { login, archived = true, group, rawRights = raw };
    }
}
