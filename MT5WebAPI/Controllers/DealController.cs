using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class DealController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public DealController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Get deals/trade history for an account (default: last 30 days)</summary>
    [HttpGet("{login}")]
    public IActionResult GetDeals(ulong login, [FromQuery] int days = 30)
    {
        try
        {
            var deals = _mt5.GetDeals(login, days);
            if (deals.Count == 0)
                return Ok(new { message = "No deals found", login, days });

            return Ok(new { login, count = deals.Count, deals });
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

    /// <summary>Get today's deals only</summary>
    [HttpGet("{login}/today")]
    public IActionResult GetDealsToday(ulong login)
    {
        try
        {
            long from = new DateTimeOffset(DateTime.UtcNow.Date).ToUnixTimeSeconds();
            long to = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();

            var deals = _mt5.GetDeals(login, from, to);
            var tradingDeals = deals.Where(d => d.Volume > 0).ToList();

            if (tradingDeals.Count == 0)
                return Ok(new { message = "No deals today", login });

            return Ok(new { login, count = tradingDeals.Count, deals = tradingDeals });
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

    /// <summary>Get deals within a specific date range (yyyy-MM-dd format)</summary>
    [HttpGet("{login}/range")]
    public IActionResult GetDealsRange(ulong login, [FromQuery] string from, [FromQuery] string to)
    {
        try
        {
            if (!DateTime.TryParse(from, out var fromDate))
                return BadRequest(new { message = "Invalid 'from' date. Use yyyy-MM-dd format." });
            if (!DateTime.TryParse(to, out var toDate))
                return BadRequest(new { message = "Invalid 'to' date. Use yyyy-MM-dd format." });

            long fromUnix = new DateTimeOffset(fromDate.ToUniversalTime()).ToUnixTimeSeconds();
            long toUnix = new DateTimeOffset(toDate.AddDays(1).ToUniversalTime()).ToUnixTimeSeconds();

            var deals = _mt5.GetDeals(login, fromUnix, toUnix);
            if (deals.Count == 0)
                return Ok(new { message = "No deals in range", login, from, to });

            return Ok(new { login, from, to, count = deals.Count, deals });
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

    /// <summary>Get trading performance summary (wins, losses, P&L)</summary>
    [HttpGet("{login}/summary")]
    public IActionResult GetDealsSummary(ulong login, [FromQuery] int days = 30)
    {
        try
        {
            var deals = _mt5.GetDeals(login, days);
            if (deals.Count == 0)
                return Ok(new { message = "No deals found", login, days });

            var tradingDeals = deals.Where(d => d.Volume > 0).ToList();
            double totalProfit = tradingDeals.Sum(d => d.Profit);
            double totalCommission = tradingDeals.Sum(d => d.Commission);
            double totalSwap = tradingDeals.Sum(d => d.Swap);
            int profitable = tradingDeals.Count(d => d.Profit > 0);
            int losing = tradingDeals.Count(d => d.Profit < 0);

            return Ok(new
            {
                login,
                days,
                totalTrades = tradingDeals.Count,
                profitableTrades = profitable,
                losingTrades = losing,
                winRatePercent = tradingDeals.Count > 0 ? Math.Round((double)profitable / tradingDeals.Count * 100, 2) : 0,
                totalProfit = Math.Round(totalProfit, 2),
                totalCommission = Math.Round(totalCommission, 2),
                totalSwap = Math.Round(totalSwap, 2),
                netProfit = Math.Round(totalProfit + totalCommission + totalSwap, 2)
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

    /// <summary>Delete a single deal from MT5 by ticket number</summary>
    [HttpDelete("deal/{ticket}")]
    public IActionResult DeleteDeal(ulong ticket)
    {
        try
        {
            _mt5.DeleteDeal(ticket);
            return Ok(new { success = true, message = "Deal deleted", ticket });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { success = false, error = $"MT5 Error: {ex.Message}", ticket });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { success = false, error = ex.Message, ticket });
        }
    }

    /// <summary>Modify a historical deal's profit/commission/comment fields</summary>
    [HttpPut("deal/{ticket}")]
    public IActionResult UpdateDeal(ulong ticket, [FromBody] UpdateDealRequest request)
    {
        try
        {
            _mt5.UpdateDeal(request.Login, ticket, request.FromUnix, request.ToUnix, request.Profit, request.Commission, request.Comment);
            return Ok(new { success = true, ticket, login = request.Login, request.Profit, request.Commission, request.Comment });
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

    /// <summary>Delete multiple deals from MT5 by ticket numbers</summary>
    [HttpPost("batch-delete")]
    public IActionResult BatchDeleteDeals([FromBody] BatchDeleteDealRequest request)
    {
        if (request?.Tickets == null || request.Tickets.Length == 0)
            return BadRequest(new { error = "No tickets provided" });

        var rawResults = _mt5.BatchDeleteDeals(request.Tickets);
        int successCount = 0, failCount = 0;
        var results = new List<object>();
        foreach (var (ticket, ok, msg) in rawResults)
        {
            if (ok) successCount++; else failCount++;
            results.Add(new { ticket, success = ok, message = msg });
        }

        return Ok(new { total = request.Tickets.Length, successCount, failCount, results });
    }
}
public class BatchDeleteDealRequest
{
    public ulong[] Tickets { get; set; } = Array.Empty<ulong>();
}