using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/chart")]
public class ChartController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public ChartController(MT5ManagerService mt5) => _mt5 = mt5;

    /// <summary>
    /// OHLCV bars for a symbol over a date range.
    /// Returns raw tick-aggregated bars from the MT5 server.
    /// </summary>
    [HttpGet("{symbol}")]
    public IActionResult GetBars(
        string symbol,
        [FromQuery] string? from  = null,
        [FromQuery] string? to    = null,
        [FromQuery] int     count = 200)
    {
        try
        {
            var dtTo   = to   != null && DateTime.TryParse(to,   out var t) ? t : DateTime.UtcNow;
            var dtFrom = from != null && DateTime.TryParse(from, out var f) ? f : dtTo.AddDays(-30);

            var bars = _mt5.GetChartBars(symbol, dtFrom, dtTo);

            if (bars.Count == 0)
                return Ok(new
                {
                    symbol,
                    from    = dtFrom,
                    to      = dtTo,
                    count   = 0,
                    bars    = Array.Empty<object>(),
                    note    = "No chart data returned. The MT5 SDK on this server may not support TickChartRequest, or no data exists for this range.",
                });

            if (count > 0 && bars.Count > count)
                bars = bars.TakeLast(count).ToList();

            return Ok(new
            {
                symbol,
                from  = dtFrom,
                to    = dtTo,
                count = bars.Count,
                bars  = bars.Select(b => new
                {
                    time   = b.Time,
                    open   = b.Open,
                    high   = b.High,
                    low    = b.Low,
                    close  = b.Close,
                    volume = b.Volume,
                }),
            });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Last N bars for quick charting (convenience shortcut)</summary>
    [HttpGet("{symbol}/last")]
    public IActionResult LastBars(string symbol, [FromQuery] int count = 100, [FromQuery] int days = 30)
    {
        try
        {
            var dtTo   = DateTime.UtcNow;
            var dtFrom = dtTo.AddDays(-Math.Max(days, 1));
            var bars   = _mt5.GetChartBars(symbol, dtFrom, dtTo);

            if (count > 0 && bars.Count > count)
                bars = bars.TakeLast(count).ToList();

            return Ok(new
            {
                symbol,
                count  = bars.Count,
                bars   = bars.Select(b => new { time = b.Time, open = b.Open, high = b.High, low = b.Low, close = b.Close, volume = b.Volume }),
            });
        }
        catch (Exception ex) { return StatusCode(500, new { error = ex.Message }); }
    }
}
