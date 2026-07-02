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
        // Base config from appsettings.json — what an admin would expect this
        // service to be connected to, ignoring any in-memory or persisted override.
        var config = _configuration.GetSection("MT5");
        var configuredServer = config["Server"];
        ulong? configuredLogin = ulong.TryParse(config["Login"], out var cl) && cl > 0 ? cl : (ulong?)null;

        bool mismatch = _mt5.IsConnected
            && !string.IsNullOrEmpty(configuredServer)
            && (!string.Equals(_mt5.ConnectedServer, configuredServer, StringComparison.OrdinalIgnoreCase)
                || _mt5.ConnectedLogin != (configuredLogin ?? 0));

        return Ok(new
        {
            connected          = _mt5.IsConnected,
            manuallyDisconnected = _mt5.ManuallyDisconnected,
            server    = _mt5.ConnectedServer,
            login     = _mt5.ConnectedLogin > 0 ? _mt5.ConnectedLogin : (ulong?)null,
            configuredServer,
            configuredLogin,
            // True when the live connection has drifted from appsettings.json — e.g. a
            // "reconnect with override" call pointed this service at a different broker
            // and nobody has reconnected it back. Surfaced as a warning banner in the UI.
            configMismatch = mismatch,
            persistedOverride = System.IO.File.Exists(GetOverrideFilePath()),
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

            if (req?.Persist == true)
                WriteOverrideFile(server, login, password);

            return Ok(new { message = "Reconnected to MT5", server, login, persisted = req?.Persist == true });
        }
        catch (MT5Exception ex)
        {
            // MT5Exception carries an MTRetCode (e.g. MT_RET_ERR_NETWORK, MT_RET_ERR_PARAMS) and no
            // secrets — safe to surface in production so admins can actually diagnose a bad override
            // instead of seeing a generic 500.
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    /// <summary>Drop a persisted credential override and reconnect using appsettings/env defaults</summary>
    [HttpPut("reconnect/clear-override")]
    public IActionResult ClearOverride()
    {
        try
        {
            var overridePath = GetOverrideFilePath();
            if (System.IO.File.Exists(overridePath))
                System.IO.File.Delete(overridePath);

            // Reload config now that the override provider's file is gone, so we pick up
            // whatever appsettings.json/env vars define underneath it.
            if (_configuration is IConfigurationRoot root)
                root.Reload();

            var config = _configuration.GetSection("MT5");
            var server   = config["Server"]!;
            var login    = ulong.Parse(config["Login"]!);
            var password = config["Password"]!;

            if (_mt5.IsConnected)
                _mt5.Disconnect();

            _mt5.Connect(server, login, password);
            return Ok(new { message = "Override cleared — reconnected with default credentials", server, login });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}", code = ex.ErrorCode.ToString() });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    private string GetOverrideFilePath() => Path.Combine(_env.ContentRootPath, "mt5-override.json");

    /// <summary>
    /// Persists the override to mt5-override.json, which is registered in Program.cs as the
    /// highest-priority configuration source — so it still wins after an app pool recycle,
    /// service restart, or server reboot, without ever touching the committed appsettings.json.
    /// </summary>
    private void WriteOverrideFile(string server, ulong login, string password)
    {
        var json = System.Text.Json.JsonSerializer.Serialize(new
        {
            MT5 = new { Server = server, Login = login, Password = password }
        }, new System.Text.Json.JsonSerializerOptions { WriteIndented = true });

        System.IO.File.WriteAllText(GetOverrideFilePath(), json);
    }

    public class ReconnectRequest
    {
        public string? Server   { get; set; }
        public ulong?  Login    { get; set; }
        public string? Password { get; set; }
        public bool    Persist  { get; set; } = false;
    }

    /// <summary>List available trade action enum values (diagnostic, development only)</summary>
    [HttpGet("enums")]
    public IActionResult GetEnums()
    {
        if (!_env.IsDevelopment())
            return NotFound();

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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    /// <summary>List all methods on the MT5 Manager API (diagnostic, development only)</summary>
    [HttpGet("api-methods")]
    public IActionResult ApiMethods([FromQuery] string filter = "")
    {
        if (!_env.IsDevelopment())
            return NotFound();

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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    /// <summary>List CIMTRequest methods via reflection (development only)</summary>
    [HttpGet("request-methods")]
    public IActionResult RequestMethods()
    {
        if (!_env.IsDevelopment())
            return NotFound();

        try
        {
            var methods = _mt5.GetRequestMethods();
            return Ok(new { count = methods.Count, methods });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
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
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    /// <summary>Get CIMTDealerSink methods (development only)</summary>
    [HttpGet("dealer-sink-methods")]
    public IActionResult DealerSinkMethods()
    {
        if (!_env.IsDevelopment())
            return NotFound();

        var methods = DealerSinkCallback.GetSinkMethods();
        return Ok(new { count = methods.Count, methods });
    }

    /// <summary>Get current manager configuration (development only)</summary>
    [HttpGet("manager-config")]
    public IActionResult ManagerConfig()
    {
        if (!_env.IsDevelopment())
            return NotFound();

        try
        {
            var config = _mt5.GetManagerConfig();
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }

    /// <summary>Get full user config with rights details (development only)</summary>
    [HttpGet("user-config/{login}")]
    public IActionResult UserConfig(ulong login)
    {
        if (!_env.IsDevelopment())
            return NotFound();

        try
        {
            var config = _mt5.GetUserConfig(login);
            return Ok(config);
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = _env.IsDevelopment() ? ex.Message : "An internal error occurred." });
        }
    }
}
