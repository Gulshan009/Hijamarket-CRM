using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class SymbolController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public SymbolController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Get all available symbols/instruments</summary>
    [HttpGet]
    public IActionResult GetSymbols()
    {
        try
        {
            var symbols = _mt5.GetSymbols();
            return Ok(new { count = symbols.Count, symbols });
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

    /// <summary>Get details for a specific symbol</summary>
    [HttpGet("{name}")]
    public IActionResult GetSymbol(string name)
    {
        try
        {
            var symbol = _mt5.GetSymbol(name);
            return Ok(symbol);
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

    /// <summary>Get current bid/ask tick for a symbol</summary>
    [HttpGet("{name}/tick")]
    public IActionResult GetTick(string name)
    {
        try
        {
            var tick = _mt5.GetTick(name);
            return Ok(tick);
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

    /// <summary>Get ticks for multiple symbols at once</summary>
    [HttpPost("ticks")]
    public IActionResult GetMultipleTicks([FromBody] string[] symbols)
    {
        try
        {
            var ticks = new List<object>();
            foreach (var symbol in symbols)
            {
                try
                {
                    var tick = _mt5.GetTick(symbol);
                    ticks.Add(tick);
                }
                catch
                {
                    ticks.Add(new { symbol, error = "Failed to get tick" });
                }
            }
            return Ok(new { count = ticks.Count, ticks });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }
}
