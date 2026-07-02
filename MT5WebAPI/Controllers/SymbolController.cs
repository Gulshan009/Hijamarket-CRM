using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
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

    /// <summary>Get current bid/ask and computed spread (points & pips) for a symbol</summary>
    [HttpGet("{name}/spread")]
    public IActionResult GetSpread(string name)
    {
        try
        {
            var symbol = _mt5.GetSymbol(name);
            var (bid, ask) = _mt5.GetTickPrice(name);

            double point = Math.Pow(10, -symbol.Digits);
            double spreadPoints = point > 0 ? Math.Round((ask - bid) / point, 1) : 0;
            // Pips are points/10 for 5/3-digit symbols, equal to points for 4/2-digit symbols
            double spreadPips = (symbol.Digits == 5 || symbol.Digits == 3) ? spreadPoints / 10.0 : spreadPoints;

            return Ok(new
            {
                symbol = name,
                bid,
                ask,
                digits = symbol.Digits,
                spreadPoints,
                spreadPips = Math.Round(spreadPips, 1)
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

    /// <summary>Get trading session / quoting configuration fields for a symbol</summary>
    [HttpGet("{name}/sessions")]
    public IActionResult GetSessions(string name)
    {
        try
        {
            var config = _mt5.GetSymbolConfig(name);
            return Ok(new { symbol = name, config });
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

    /// <summary>Total number of symbols configured on the server</summary>
    [HttpGet("total")]
    public IActionResult GetTotal()
    {
        try
        {
            return Ok(new { total = _mt5.GetSymbolTotal() });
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

    /// <summary>Add a new symbol (or update an existing one) by cloning settings from a source symbol</summary>
    [HttpPost("add")]
    public IActionResult Add([FromBody] AddSymbolRequest req)
    {
        try
        {
            _mt5.AddOrUpdateSymbol(req.Name, req.SourceSymbol);
            return Ok(new { success = true, name = req.Name, sourceSymbol = req.SourceSymbol });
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

    /// <summary>Delete a symbol from the server</summary>
    [HttpDelete("{name}")]
    public IActionResult Delete(string name)
    {
        try
        {
            _mt5.DeleteSymbol(name);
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
