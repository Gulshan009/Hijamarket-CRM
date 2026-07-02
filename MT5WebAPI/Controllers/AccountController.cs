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

    /// <summary>Aggregate balance/equity/position summary across every account on the server</summary>
    [HttpGet("/api/accounts/summary")]
    public IActionResult GetAccountsSummary()
    {
        try
        {
            var users = _mt5.GetUsersByGroup("*");
            double totalBalance = users.Sum(u => u.Balance);

            var logins = users.Select(u => u.Login).ToList();
            var byLogin = _mt5.GetAllPositionsBulk(logins);
            int totalPositions = byLogin.Sum(kv => kv.Value.Count);
            double floatingPl = byLogin.Sum(kv => kv.Value.Sum(p => p.Profit + p.Swap));

            return Ok(new
            {
                activeAccounts = users.Count,
                totalBalance = Math.Round(totalBalance, 2),
                totalEquity = Math.Round(totalBalance + floatingPl, 2),
                floatingPl = Math.Round(floatingPl, 2),
                totalPositions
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

    /// <summary>Get trading performance statistics (win rate, profit factor, Sharpe, etc.) over a period</summary>
    [HttpGet("{login}/stats")]
    public IActionResult GetStats(ulong login, [FromQuery] int days = 90)
    {
        try
        {
            days = Math.Clamp(days, 1, 365);
            var deals = _mt5.GetDeals(login, days)
                .Where(d => d.Volume > 0 && d.Entry.Contains("OUT"))
                .OrderBy(d => d.Time)
                .ToList();

            int totalTrades = deals.Count;
            var winners = deals.Where(d => d.Profit > 0).ToList();
            var losers  = deals.Where(d => d.Profit < 0).ToList();

            double grossProfit = winners.Sum(d => d.Profit);
            double grossLoss   = Math.Abs(losers.Sum(d => d.Profit));

            double winRate      = totalTrades > 0 ? (double)winners.Count / totalTrades * 100 : 0;
            double profitFactor = grossLoss > 0 ? grossProfit / grossLoss : 0;
            double avgWin       = winners.Count > 0 ? grossProfit / winners.Count : 0;
            double avgLoss      = losers.Count > 0 ? -(grossLoss / losers.Count) : 0;

            // Sharpe ratio from daily net P&L (profit + commission + swap), annualized
            var dailyPnl = deals
                .GroupBy(d => d.Time.Date)
                .Select(g => g.Sum(d => d.Profit + d.Commission + d.Swap))
                .ToList();
            double sharpe = 0;
            if (dailyPnl.Count > 1)
            {
                double mean = dailyPnl.Average();
                double variance = dailyPnl.Sum(x => (x - mean) * (x - mean)) / (dailyPnl.Count - 1);
                double stdev = Math.Sqrt(variance);
                if (stdev > 0) sharpe = mean / stdev * Math.Sqrt(252);
            }

            return Ok(new
            {
                login,
                days,
                totalTrades,
                winners = winners.Count,
                losers = losers.Count,
                winRate = Math.Round(winRate, 2),
                profitFactor = Math.Round(profitFactor, 2),
                avgWin = Math.Round(avgWin, 2),
                avgLoss = Math.Round(avgLoss, 2),
                grossProfit = Math.Round(grossProfit, 2),
                grossLoss = Math.Round(grossLoss, 2),
                sharpe = Math.Round(sharpe, 2)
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

    /// <summary>Get a daily equity curve for an account over a period</summary>
    [HttpGet("{login}/equity-curve")]
    public IActionResult GetEquityCurve(ulong login, [FromQuery] int days = 90)
    {
        try
        {
            days = Math.Clamp(days, 1, 365);
            var account = _mt5.GetAccountInfo(login);
            var deals = _mt5.GetDeals(login, days)
                .OrderBy(d => d.Time)
                .ToList();

            // Walk forward from a back-calculated starting balance to today's balance
            double startingBalance = account.Balance - deals.Sum(d => d.Profit + d.Commission + d.Swap);
            double running = startingBalance;

            var points = new List<object>();
            foreach (var dayGroup in deals.GroupBy(d => d.Time.Date).OrderBy(g => g.Key))
            {
                running += dayGroup.Sum(d => d.Profit + d.Commission + d.Swap);
                points.Add(new { date = dayGroup.Key.ToString("yyyy-MM-dd"), equity = Math.Round(running, 2) });
            }

            return Ok(new { login, days, startingBalance = Math.Round(startingBalance, 2), currentBalance = Math.Round(account.Balance, 2), points });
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
