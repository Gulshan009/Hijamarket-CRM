using MetaQuotes.MT5CommonAPI;
using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class HealthController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly CopyTradingService _copyEngine;
    private readonly IConfiguration _configuration;
    private readonly IWebHostEnvironment _env;

    public HealthController(MT5ManagerService mt5, CopyTradingService copyEngine,
        IConfiguration configuration, IWebHostEnvironment env)
    {
        _mt5 = mt5;
        _copyEngine = copyEngine;
        _configuration = configuration;
        _env = env;
    }

    /// <summary>API health check</summary>
    [HttpGet]
    public IActionResult Get()
    {
        return Ok(new
        {
            status = "OK",
            timestamp = DateTime.UtcNow,
            uptime = (DateTime.UtcNow - System.Diagnostics.Process.GetCurrentProcess().StartTime.ToUniversalTime()).ToString(@"dd\.hh\:mm\:ss")
        });
    }

    /// <summary>Ping endpoint</summary>
    [HttpGet("ping")]
    public IActionResult Ping()
    {
        return Ok("pong");
    }

    /// <summary>MT5 connection status</summary>
    [HttpGet("mt5")]
    public IActionResult MT5Status()
    {
        return Ok(new
        {
            connected          = _mt5.IsConnected,
            manuallyDisconnected = _mt5.ManuallyDisconnected,
            server    = _mt5.ConnectedServer,
            login     = _mt5.ConnectedLogin > 0 ? _mt5.ConnectedLogin : (ulong?)null,
            copyEngine = new
            {
                running       = _copyEngine.IsRunning,
                lastPoll      = _copyEngine.LastPollTime,
                subscriptions = _copyEngine.ActiveSubscriptions,
                copiedTrades  = _copyEngine.TotalCopiedTrades
            }
        });
    }

    /// <summary>API and environment info (development only)</summary>
    [HttpGet("info")]
    public IActionResult Info()
    {
        if (!_env.IsDevelopment())
            return NotFound();

        return Ok(new
        {
            apiVersion = "1.0.0",
            appName = "MT5 Web API",
            framework = System.Runtime.InteropServices.RuntimeInformation.FrameworkDescription,
            os = System.Runtime.InteropServices.RuntimeInformation.OSDescription,
            machine = Environment.MachineName,
            processors = Environment.ProcessorCount,
            mt5Connected = _mt5.IsConnected,
            mt5Server = _mt5.ConnectedServer
        });
    }

    /// <summary>Server time info</summary>
    [HttpGet("time")]
    public IActionResult ServerTime()
    {
        return Ok(new
        {
            utc = DateTime.UtcNow,
            local = DateTime.Now,
            timezone = TimeZoneInfo.Local.DisplayName
        });
    }

    /// <summary>Reconnect to MT5 server using configured credentials (or override via body)</summary>
    [HttpPut("reconnect")]
    public IActionResult Reconnect([FromBody] ReconnectRequest? req = null)
    {
        try
        {
            var config = _configuration.GetSection("MT5");
            var server   = req?.Server   ?? config["Server"]!;
            var login    = req?.Login    ?? ulong.Parse(config["Login"]!);
            var password = req?.Password ?? config["Password"]!;

            if (_mt5.IsConnected)
                _mt5.Disconnect();

            _mt5.Connect(server, login, password);
            return Ok(new { message = "Reconnected to MT5", server, login });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Disconnect from MT5 server without reconnecting</summary>
    [HttpPut("disconnect")]
    public IActionResult Disconnect()
    {
        try
        {
            if (!_mt5.IsConnected)
            {
                // Still mark as manually disconnected so watchdog stays off
                _mt5.Disconnect(manual: true);
                return Ok(new { message = "Already disconnected (watchdog suppressed)" });
            }

            _mt5.Disconnect(manual: true);
            return Ok(new { message = "Disconnected from MT5" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    public class ReconnectRequest
    {
        public string? Server   { get; set; }
        public ulong?  Login    { get; set; }
        public string? Password { get; set; }
    }

    /// <summary>List available trade action enum values (diagnostic)</summary>
    [HttpGet("enums")]
    public IActionResult GetEnums()
    {
        var tradeActions = Enum.GetValues<CIMTRequest.EnTradeActions>()
            .Select(v => new { name = v.ToString(), value = (int)v }).ToList();
        var orderTypes = Enum.GetValues<CIMTOrder.EnOrderType>()
            .Select(v => new { name = v.ToString(), value = (int)v }).ToList();
        var fillTypes = Enum.GetValues<CIMTOrder.EnOrderFilling>()
            .Select(v => new { name = v.ToString(), value = (int)v }).ToList();

        return Ok(new { tradeActions, orderTypes, fillTypes });
    }

    /// <summary>Test trade with specific action enum value (DEVELOPMENT ONLY)</summary>
    [HttpPost("test-trade")]
    public IActionResult TestTrade([FromQuery] int actionValue, [FromQuery] int fillValue = 2,
        [FromQuery] ulong login = 90001, [FromQuery] string symbol = "EURUSD", [FromQuery] double volume = 0.01)
    {
        if (!_env.IsDevelopment())
            return NotFound();

        try
        {
            var result = _mt5.TestSendOrder(login, CIMTOrder.EnOrderType.OP_BUY, symbol, volume,
                (CIMTRequest.EnTradeActions)actionValue, (CIMTOrder.EnOrderFilling)fillValue);
            return Ok(result);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Test direct OrderAdd (DEVELOPMENT ONLY)</summary>
    [HttpPost("test-order-add")]
    public IActionResult TestOrderAdd([FromQuery] ulong login = 90001, [FromQuery] string symbol = "EURUSD",
        [FromQuery] double volume = 0.01, [FromQuery] string type = "BUY")
    {
        if (!_env.IsDevelopment())
            return NotFound();
        try
        {
            var orderType = type.ToUpper() == "SELL" ? CIMTOrder.EnOrderType.OP_SELL : CIMTOrder.EnOrderType.OP_BUY;
            var result = _mt5.TestOrderAdd(login, orderType, symbol, volume);
            return Ok(result);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>List all methods on the MT5 Manager API (diagnostic)</summary>
    [HttpGet("api-methods")]
    public IActionResult ApiMethods([FromQuery] string filter = "")
    {
        var methods = _mt5.GetManagerMethods(filter);
        return Ok(new { count = methods.Count, methods });
    }

    /// <summary>Get current tick price for a symbol</summary>
    [HttpGet("tick/{symbol}")]
    public IActionResult GetTick(string symbol)
    {
        try
        {
            var (bid, ask) = _mt5.GetTickPrice(symbol);
            return Ok(new { symbol, bid, ask });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get order history for a login (completed/cancelled orders)</summary>
    [HttpGet("order-history/{login}")]
    public IActionResult GetOrderHistory(ulong login, [FromQuery] int days = 7)
    {
        try
        {
            var orders = _mt5.GetOrderHistory(login, days);
            return Ok(new { count = orders.Count, orders });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>List CIMTRequest methods via reflection</summary>
    [HttpGet("request-methods")]
    public IActionResult RequestMethods()
    {
        try
        {
            var methods = _mt5.GetRequestMethods();
            return Ok(new { count = methods.Count, methods });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get group configuration</summary>
    [HttpGet("group-config/{groupName}")]
    public IActionResult GroupConfig(string groupName)
    {
        try
        {
            var config = _mt5.GetGroupConfig(groupName);
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get full symbol configuration</summary>
    [HttpGet("symbol-config/{symbol}")]
    public IActionResult SymbolConfig(string symbol)
    {
        try
        {
            var config = _mt5.GetSymbolConfig(symbol);
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get CIMTDealerSink methods</summary>
    [HttpGet("dealer-sink-methods")]
    public IActionResult DealerSinkMethods()
    {
        var methods = DealerSinkCallback.GetSinkMethods();
        return Ok(new { count = methods.Count, methods });
    }

    /// <summary>Get current manager configuration</summary>
    [HttpGet("manager-config")]
    public IActionResult ManagerConfig()
    {
        try
        {
            var config = _mt5.GetManagerConfig();
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get full user config with rights details</summary>
    [HttpGet("user-config/{login}")]
    public IActionResult UserConfig(ulong login)
    {
        try
        {
            var config = _mt5.GetUserConfig(login);
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }
}
