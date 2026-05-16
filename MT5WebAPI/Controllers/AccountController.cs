using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;
using MetaQuotes.MT5CommonAPI;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class AccountController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public AccountController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Reset main/investor password for an MT5 account</summary>
    [HttpPost("{login}/password")]
    public IActionResult ResetPassword(ulong login, [FromBody] PasswordResetRequest req)
    {
        try
        {
            var pwType = req.Type?.ToLower() == "investor"
                ? CIMTUser.EnUsersPasswords.USER_PASS_INVESTOR
                : CIMTUser.EnUsersPasswords.USER_PASS_MAIN;
            _mt5.UserPasswordChange(login, req.Password, pwType);
            return Ok(new { success = true, message = $"Password changed for account {login}" });
        }
        catch (MT5Exception ex) { return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() }); }
        catch (Exception ex)    { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Change leverage for an MT5 account</summary>
    [HttpPut("{login}/leverage")]
    public IActionResult ChangeLeverage(ulong login, [FromBody] LeverageChangeRequest req)
    {
        try
        {
            _mt5.UserUpdate(login, leverage: (uint)req.Leverage);
            return Ok(new { success = true, message = $"Leverage changed to {req.Leverage} for account {login}" });
        }
        catch (MT5Exception ex) { return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() }); }
        catch (Exception ex)    { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Update account group (move client to different MT5 group)</summary>
    [HttpPut("{login}/group")]
    public IActionResult ChangeGroup(ulong login, [FromBody] GroupChangeRequest req)
    {
        try
        {
            _mt5.UserUpdate(login, group: req.Group);
            return Ok(new { success = true, message = $"Group changed to {req.Group} for account {login}" });
        }
        catch (MT5Exception ex) { return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() }); }
        catch (Exception ex)    { return StatusCode(500, new { error = ex.Message }); }
    }

    /// <summary>Get full account information including balance, equity, margin</summary>
    [HttpGet("{login}")]
    public IActionResult GetAccount(ulong login)
    {
        try
        {
            var account = _mt5.GetAccountInfo(login);
            return Ok(account);
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get account balance only</summary>
    [HttpGet("{login}/balance")]
    public IActionResult GetBalance(ulong login)
    {
        try
        {
            var account = _mt5.GetAccountInfo(login);
            return Ok(new { login, balance = account.Balance, currency = account.Currency });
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

    /// <summary>Get account margin details</summary>
    [HttpGet("{login}/margin")]
    public IActionResult GetMargin(ulong login)
    {
        try
        {
            var account = _mt5.GetAccountInfo(login);
            double marginLevel = account.Margin > 0 ? (account.Equity / account.Margin) * 100 : 0;
            return Ok(new
            {
                login,
                equity = account.Equity,
                margin = account.Margin,
                marginFree = account.MarginFree,
                marginLevel = Math.Round(marginLevel, 2)
            });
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

    /// <summary>Get account P&L summary from open positions</summary>
    [HttpGet("{login}/pnl")]
    public IActionResult GetPnL(ulong login)
    {
        try
        {
            var positions = _mt5.GetPositions(login);
            double totalProfit = positions.Sum(p => p.Profit);
            double totalSwap = positions.Sum(p => p.Swap);

            return Ok(new
            {
                login,
                openPositions = positions.Count,
                totalProfit = Math.Round(totalProfit, 2),
                totalSwap = Math.Round(totalSwap, 2),
                totalNet = Math.Round(totalProfit + totalSwap, 2)
            });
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

    /// <summary>Get full account profile with open positions and recent deal count</summary>
    [HttpGet("{login}/profile")]
    public IActionResult GetProfile(ulong login)
    {
        try
        {
            var account = _mt5.GetAccountInfo(login);

            var positions = new List<Models.PositionInfo>();
            try { positions = _mt5.GetPositions(login); } catch { }

            int recentDeals = 0;
            try
            {
                var deals = _mt5.GetDeals(login, 7);
                recentDeals = deals.Count(d => d.Volume > 0);
            }
            catch { }

            return Ok(new { account, openPositions = positions, recentDealsCount = recentDeals });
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

// ── Request models ─────────────────────────────────────
public record PasswordResetRequest(string Password, string? Type = "main");
public record LeverageChangeRequest(int Leverage);
public record GroupChangeRequest(string Group);
