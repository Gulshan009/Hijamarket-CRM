using MetaQuotes.MT5CommonAPI;
using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Bulk user/account operations — leverage change, group change, password reset, account creation.
/// Each item is processed independently; failures don't abort the batch.
/// </summary>
[ApiController]
[Route("api/bulk/user")]
public class BulkUserController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly ILogger<BulkUserController> _log;

    public BulkUserController(MT5ManagerService mt5, ILogger<BulkUserController> log)
    {
        _mt5 = mt5;
        _log = log;
    }

    // ── Request models ──────────────────────────────────────────────────────

    public record BulkLeverageItem(ulong Login, int Leverage);
    public record BulkGroupItem(ulong Login, string Group);
    public record BulkPasswordItem(ulong Login, string Password, string Type = "main");
    public record BulkLeverageRequest(BulkLeverageItem[] Items, bool DryRun = false);
    public record BulkGroupRequest(BulkGroupItem[] Items, bool DryRun = false);
    public record BulkPasswordRequest(BulkPasswordItem[] Items, bool DryRun = false);
    public record BulkCreateRequest(CreateUserRequest[] Users, bool DryRun = false);

    // ── Bulk Leverage Change ────────────────────────────────────────────────

    /// <summary>Change leverage for multiple accounts in one call</summary>
    [HttpPost("leverage")]
    public IActionResult BulkLeverage([FromBody] BulkLeverageRequest req)
    {
        if (req.Items.Length == 0)   return BadRequest(new { error = "No items provided" });
        if (req.Items.Length > 1000) return BadRequest(new { error = "Maximum 1,000 items per batch" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var item in req.Items)
        {
            if (item.Login == 0 || item.Leverage < 1 || item.Leverage > 3000)
            {
                results.Add(new { login = item.Login, ok = false, msg = "Invalid login or leverage (must be 1–3000)" });
                failed++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { login = item.Login, ok = true, msg = "dry-run", leverage = item.Leverage });
                success++; continue;
            }

            try
            {
                _mt5.UserUpdate(item.Login, leverage: (uint)item.Leverage);
                results.Add(new { login = item.Login, ok = true, msg = $"Leverage set to {item.Leverage}", leverage = item.Leverage });
                success++;
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = ex.Message, leverage = item.Leverage });
                failed++;
            }
        }

        return Ok(new { op = "bulk-leverage", dryRun = req.DryRun, total = req.Items.Length, successCount = success, failedCount = failed, results });
    }

    /// <summary>Change group for multiple accounts in one call</summary>
    [HttpPost("group")]
    public IActionResult BulkGroup([FromBody] BulkGroupRequest req)
    {
        if (req.Items.Length == 0)   return BadRequest(new { error = "No items provided" });
        if (req.Items.Length > 1000) return BadRequest(new { error = "Maximum 1,000 items per batch" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var item in req.Items)
        {
            if (item.Login == 0 || string.IsNullOrWhiteSpace(item.Group))
            {
                results.Add(new { login = item.Login, ok = false, msg = "Invalid login or empty group" });
                failed++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { login = item.Login, ok = true, msg = "dry-run", group = item.Group });
                success++; continue;
            }

            try
            {
                _mt5.UserUpdate(item.Login, group: item.Group);
                results.Add(new { login = item.Login, ok = true, msg = $"Moved to group '{item.Group}'", group = item.Group });
                success++;
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = ex.Message, group = item.Group });
                failed++;
            }
        }

        return Ok(new { op = "bulk-group", dryRun = req.DryRun, total = req.Items.Length, successCount = success, failedCount = failed, results });
    }

    /// <summary>
    /// Reset passwords for multiple accounts.
    /// Type: "main" (default) or "investor".
    /// WARNING: Notify clients after bulk password reset.
    /// </summary>
    [HttpPost("password-reset")]
    public IActionResult BulkPasswordReset([FromBody] BulkPasswordRequest req)
    {
        if (req.Items.Length == 0)   return BadRequest(new { error = "No items provided" });
        if (req.Items.Length > 500)  return BadRequest(new { error = "Maximum 500 items per batch" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var item in req.Items)
        {
            if (item.Login == 0 || string.IsNullOrWhiteSpace(item.Password))
            {
                results.Add(new { login = item.Login, ok = false, msg = "Invalid login or empty password" });
                failed++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { login = item.Login, ok = true, msg = "dry-run", type = item.Type });
                success++; continue;
            }

            try
            {
                var pwType = item.Type?.ToLower() == "investor"
                    ? CIMTUser.EnUsersPasswords.USER_PASS_INVESTOR
                    : CIMTUser.EnUsersPasswords.USER_PASS_MAIN;
                _mt5.UserPasswordChange(item.Login, item.Password, pwType);
                results.Add(new { login = item.Login, ok = true, msg = $"Password changed ({item.Type ?? "main"})" });
                success++;
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = ex.Message });
                failed++;
            }
        }

        return Ok(new { op = "bulk-password-reset", dryRun = req.DryRun, total = req.Items.Length, successCount = success, failedCount = failed, results });
    }

    /// <summary>Create multiple MT5 accounts in a single request</summary>
    [HttpPost("create")]
    public IActionResult BulkCreate([FromBody] BulkCreateRequest req)
    {
        if (req.Users.Length == 0)  return BadRequest(new { error = "No users provided" });
        if (req.Users.Length > 100) return BadRequest(new { error = "Maximum 100 accounts per batch" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var u in req.Users)
        {
            if (string.IsNullOrWhiteSpace(u.Name) || string.IsNullOrWhiteSpace(u.Group)
                || string.IsNullOrWhiteSpace(u.MasterPassword))
            {
                results.Add(new { name = u.Name, ok = false, msg = "Name, Group, and MasterPassword are required" });
                failed++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { name = u.Name, ok = true, msg = "dry-run", group = u.Group });
                success++; continue;
            }

            try
            {
                var created = _mt5.UserAdd(u.Name, u.Group, u.Login, u.Leverage, u.MasterPassword,
                    u.InvestorPassword, u.Email, u.Phone, u.Country);
                results.Add(new { name = u.Name, ok = true, msg = "Created", login = created.Login, group = u.Group });
                success++;
            }
            catch (Exception ex)
            {
                results.Add(new { name = u.Name, ok = false, msg = ex.Message });
                failed++;
            }
        }

        return Ok(new { op = "bulk-create", dryRun = req.DryRun, total = req.Users.Length, successCount = success, failedCount = failed, results });
    }

    /// <summary>Summary of available bulk user operations</summary>
    [HttpGet("operations")]
    public IActionResult GetOperations() => Ok(new[]
    {
        new { op = "leverage",       route = "POST /api/bulk/user/leverage",        desc = "Change leverage for multiple accounts" },
        new { op = "group",          route = "POST /api/bulk/user/group",           desc = "Move multiple accounts to a new group" },
        new { op = "password-reset", route = "POST /api/bulk/user/password-reset",  desc = "Reset password for multiple accounts (main or investor)" },
        new { op = "create",         route = "POST /api/bulk/user/create",          desc = "Create multiple MT5 accounts in one request" },
    });
}
