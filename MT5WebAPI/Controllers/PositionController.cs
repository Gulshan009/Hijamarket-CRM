using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class PositionController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public PositionController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Get all open positions for an account</summary>
    [HttpGet("{login}")]
    public IActionResult GetPositions(ulong login)
    {
        try
        {
            var positions = _mt5.GetPositions(login);
            if (positions.Count == 0)
                return Ok(new { message = "No open positions", login, count = 0 });

            return Ok(new { login, count = positions.Count, positions });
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

    /// <summary>Get a specific position by ticket number</summary>
    [HttpGet("ticket/{ticket}")]
    public IActionResult GetPositionByTicket(ulong ticket)
    {
        try
        {
            var position = _mt5.GetPositionByTicket(ticket);
            return Ok(position);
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

    /// <summary>Get total P&L across all open positions</summary>
    [HttpGet("{login}/pnl")]
    public IActionResult GetTotalPnL(ulong login)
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

    /// <summary>
    /// Admin-only: delete a raw position record from the server (does not place a closing trade).
    /// Use with caution — this is for correcting erroneous records, not for closing live positions.
    /// </summary>
    [HttpDelete("{ticket}")]
    public IActionResult DeletePositionRecord(ulong ticket)
    {
        try
        {
            _mt5.DeletePositionRecord(ticket);
            return Ok(new { success = true, ticket });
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

    /// <summary>Get positions filtered by symbol</summary>
    [HttpGet("{login}/symbol/{symbol}")]
    public IActionResult GetPositionsBySymbol(ulong login, string symbol)
    {
        try
        {
            var positions = _mt5.GetPositions(login);
            var filtered = positions
                .Where(p => p.Symbol.Equals(symbol, StringComparison.OrdinalIgnoreCase))
                .ToList();

            return Ok(new { login, symbol, count = filtered.Count, positions = filtered });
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
