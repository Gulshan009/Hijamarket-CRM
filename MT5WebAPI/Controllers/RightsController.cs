using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Account rights management — view and toggle per-account permission flags
/// (trading, account enabled, expert advisors, reports, read-only/investor, password reset).
/// </summary>
[ApiController]
[Route("api/rights")]
public class RightsController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public RightsController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    public class SetRightRequest
    {
        public bool Enabled { get; set; }
    }

    /// <summary>Get the decoded rights flags for an account.</summary>
    [HttpGet("{login}")]
    public IActionResult GetRights(ulong login)
    {
        try
        {
            return Ok(_mt5.GetUserRights(login));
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

    /// <summary>Enable/disable trading for an account.</summary>
    [HttpPut("{login}/trading")]
    public IActionResult SetTrading(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "trade_disabled", !req.Enabled);

    /// <summary>Enable/disable the account itself.</summary>
    [HttpPut("{login}/account")]
    public IActionResult SetAccount(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "enabled", req.Enabled);

    /// <summary>Allow/disallow expert advisors (automated trading).</summary>
    [HttpPut("{login}/expert-advisors")]
    public IActionResult SetExpertAdvisors(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "expert", req.Enabled);

    /// <summary>Allow/disallow sending reports to the client.</summary>
    [HttpPut("{login}/reports")]
    public IActionResult SetReports(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "reports", req.Enabled);

    /// <summary>Set/clear the read-only (investor-like) restriction on the account.</summary>
    [HttpPut("{login}/readonly")]
    public IActionResult SetReadOnly(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "readonly", req.Enabled);

    /// <summary>Force/clear the password-reset-required flag.</summary>
    [HttpPut("{login}/password-reset")]
    public IActionResult SetPasswordReset(ulong login, [FromBody] SetRightRequest req)
        => SetFlag(login, "password_reset", req.Enabled);

    private IActionResult SetFlag(ulong login, string flag, bool value)
    {
        try
        {
            var raw = _mt5.SetUserRights(login, new Dictionary<string, bool> { [flag] = value });
            return Ok(new { login, flag, value, rawRights = raw });
        }
        catch (ArgumentException ex)
        {
            return BadRequest(new { error = ex.Message });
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
}
