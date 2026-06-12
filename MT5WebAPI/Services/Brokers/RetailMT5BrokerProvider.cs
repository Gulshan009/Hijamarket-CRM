using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;
using MT5WebAPI.Models;

namespace MT5WebAPI.Services.Brokers;

/// <summary>
/// Connects to ANY retail MT5 account (Exness, ECMarkets, StarTrader, Vantage, 700+ brokers)
/// using MetaAPI.cloud — a managed REST bridge to MT5 client protocol.
///
/// Setup:
///   1. Sign up at https://app.metaapi.cloud (free tier: 2 accounts)
///   2. Copy your API token → appsettings.json "MetaApi:Token"
///   3. When creating a MultiBrokerSubscription, set BrokerId = "RETAIL_MT5"
///      and provide Server (e.g. "Exness-MT5Real"), Login, Password.
///
/// The provider lazily provisions the account with MetaAPI on first connection
/// and caches the account ID for the lifetime of the process.
/// </summary>
public class RetailMT5BrokerProvider : IBrokerProvider
{
    private readonly IHttpClientFactory _http;
    private readonly IConfiguration     _config;
    private readonly ILogger<RetailMT5BrokerProvider> _logger;

    // Set by ConnectAsync — one provider instance = one retail MT5 account
    private string? _metaApiAccountId;
    private string? _tradingApiBase;
    private string  _token = "";
    private string? _connectedLogin;

    private static readonly JsonSerializerOptions _json = new()
    {
        PropertyNameCaseInsensitive = true,
        PropertyNamingPolicy        = JsonNamingPolicy.CamelCase,
    };

    public string  BrokerId    { get; private set; } = "RETAIL_MT5";
    public string  BrokerName  { get; private set; } = "Retail MT5";
    public bool    IsConnected { get; private set; }
    public string? LastError   { get; private set; }

    public RetailMT5BrokerProvider(
        IHttpClientFactory httpClientFactory,
        IConfiguration configuration,
        ILogger<RetailMT5BrokerProvider> logger)
    {
        _http   = httpClientFactory;
        _config = configuration;
        _logger = logger;
    }

    // ── Connection ────────────────────────────────────────────────────────────

    public async Task<bool> ConnectAsync(BrokerConnection config)
    {
        _token = _config["MetaApi:Token"] ?? "";
        if (string.IsNullOrEmpty(_token))
        {
            LastError = "MetaApi:Token not configured in appsettings.json";
            _logger.LogError(LastError);
            return false;
        }

        if (string.IsNullOrEmpty(config.Server))
        {
            LastError = "Server is required for retail MT5 connections (e.g. Exness-MT5Real)";
            return false;
        }

        BrokerId   = config.BrokerId;
        BrokerName = $"Retail MT5 ({config.Server})";
        _connectedLogin = config.Login;

        try
        {
            // Find or provision account with MetaAPI
            _metaApiAccountId = await FindOrProvisionAsync(config.Server, config.Login, config.Password);
            if (_metaApiAccountId == null)
            {
                IsConnected = false;
                return false;
            }

            // Wait up to 30s for the account to reach "CONNECTED" state
            var connected = await WaitForConnectionAsync(_metaApiAccountId, timeoutSeconds: 30);
            if (!connected)
            {
                LastError = $"MetaAPI account {_metaApiAccountId} did not reach CONNECTED state within 30s";
                IsConnected = false;
                return false;
            }

            // Get trading API base URL from account info
            _tradingApiBase = await GetTradingApiBaseAsync(_metaApiAccountId);
            IsConnected = true;
            LastError   = null;
            _logger.LogInformation("RetailMT5: connected account {Id} server={S} login={L}",
                _metaApiAccountId, config.Server, config.Login);
            return true;
        }
        catch (Exception ex)
        {
            LastError   = ex.Message;
            IsConnected = false;
            _logger.LogError(ex, "RetailMT5 ConnectAsync failed");
            return false;
        }
    }

    public Task DisconnectAsync()
    {
        IsConnected = false;
        return Task.CompletedTask;
        // Note: we do NOT deprovision from MetaAPI — keep the account registered
        // so subsequent connects are instant (no re-provisioning delay).
    }

    // ── Account Info ──────────────────────────────────────────────────────────

    public async Task<AccountInfo?> GetAccountAsync(ulong login)
    {
        if (!IsConnected || _metaApiAccountId == null) return null;
        try
        {
            var r = await TradingGetAsync<JsonElement>($"account-information");
            return new AccountInfo
            {
                Login    = login,
                Balance  = r.GetProperty("balance").GetDouble(),
                Equity   = r.GetProperty("equity").GetDouble(),
                Margin   = r.TryGetProperty("margin", out var m) ? m.GetDouble() : 0,
                MarginFree = r.TryGetProperty("freeMargin", out var fm) ? fm.GetDouble() : 0,
                Name     = r.TryGetProperty("name", out var n) ? n.GetString() ?? "" : "",
                Currency = r.TryGetProperty("currency", out var c) ? c.GetString() ?? "USD" : "USD",
            };
        }
        catch (Exception ex) { _logger.LogWarning("RetailMT5 GetAccount: {E}", ex.Message); return null; }
    }

    // ── Positions ─────────────────────────────────────────────────────────────

    public async Task<List<PositionInfo>> GetPositionsAsync(ulong login)
    {
        if (!IsConnected || _metaApiAccountId == null) return new();
        try
        {
            var arr = await TradingGetAsync<JsonElement[]>("positions");
            var list = new List<PositionInfo>();
            foreach (var p in arr)
            {
                list.Add(new PositionInfo
                {
                    Ticket       = ulong.TryParse(p.TryGetString("id"), out var t) ? t : 0,
                    Symbol       = p.TryGetString("symbol") ?? "",
                    Action       = p.TryGetString("type") == "POSITION_TYPE_BUY" ? "BUY" : "SELL",
                    Volume       = p.TryGetDouble("volume"),
                    PriceOpen    = p.TryGetDouble("openPrice"),
                    PriceSL      = p.TryGetDouble("stopLoss"),
                    PriceTP      = p.TryGetDouble("takeProfit"),
                    Profit       = p.TryGetDouble("profit"),
                    OpenTime     = p.TryGetDateTime("time"),
                });
            }
            return list;
        }
        catch (Exception ex) { _logger.LogWarning("RetailMT5 GetPositions: {E}", ex.Message); return new(); }
    }

    public async Task<PositionInfo?> GetPositionAsync(ulong login, ulong ticket)
    {
        var positions = await GetPositionsAsync(login);
        return positions.FirstOrDefault(p => p.Ticket == ticket);
    }

    // ── Trade Execution ───────────────────────────────────────────────────────

    public async Task<(bool success, ulong? ticket, string? error)> PlaceMarketOrderAsync(
        ulong login, string symbol, string action, double volume,
        double? slPrice = null, double? tpPrice = null)
    {
        if (!IsConnected || _metaApiAccountId == null)
            return (false, null, "Not connected");
        try
        {
            var body = new Dictionary<string, object>
            {
                ["actionType"] = action.ToUpper() == "BUY" ? "ORDER_TYPE_BUY" : "ORDER_TYPE_SELL",
                ["symbol"]     = symbol,
                ["volume"]     = volume,
            };
            if (slPrice.HasValue && slPrice > 0) body["stopLoss"]   = slPrice.Value;
            if (tpPrice.HasValue && tpPrice > 0) body["takeProfit"] = tpPrice.Value;

            var resp = await TradingPostAsync<JsonElement>("trade", body);
            var orderId = resp.TryGetString("orderId") ?? resp.TryGetString("positionId") ?? "0";
            return (true, ulong.TryParse(orderId, out var t) ? t : 0, null);
        }
        catch (Exception ex)
        {
            _logger.LogWarning("RetailMT5 PlaceMarketOrder {S} {A} {V}: {E}", symbol, action, volume, ex.Message);
            return (false, null, ex.Message);
        }
    }

    public async Task<(bool success, ulong? ticket, string? error)> PlacePendingOrderAsync(
        ulong login, string symbol, string orderType, double volume, double triggerPrice,
        double? slPrice = null, double? tpPrice = null)
    {
        if (!IsConnected || _metaApiAccountId == null)
            return (false, null, "Not connected");
        try
        {
            var metaType = orderType.ToUpper() switch
            {
                "OP_BUY_LIMIT"  or "BUY_LIMIT"  => "ORDER_TYPE_BUY_LIMIT",
                "OP_SELL_LIMIT" or "SELL_LIMIT" => "ORDER_TYPE_SELL_LIMIT",
                "OP_BUY_STOP"   or "BUY_STOP"   => "ORDER_TYPE_BUY_STOP",
                "OP_SELL_STOP"  or "SELL_STOP"  => "ORDER_TYPE_SELL_STOP",
                _ => orderType
            };
            var body = new Dictionary<string, object>
            {
                ["actionType"] = metaType,
                ["symbol"]     = symbol,
                ["volume"]     = volume,
                ["openPrice"]  = triggerPrice,
            };
            if (slPrice.HasValue && slPrice > 0) body["stopLoss"]   = slPrice.Value;
            if (tpPrice.HasValue && tpPrice > 0) body["takeProfit"] = tpPrice.Value;

            var resp = await TradingPostAsync<JsonElement>("trade", body);
            var orderId = resp.TryGetString("orderId") ?? "0";
            return (true, ulong.TryParse(orderId, out var t) ? t : 0, null);
        }
        catch (Exception ex) { return (false, null, ex.Message); }
    }

    public async Task<(bool success, string? error)> ClosePositionAsync(ulong login, ulong ticket, double? volume = null)
    {
        if (!IsConnected || _metaApiAccountId == null)
            return (false, "Not connected");
        try
        {
            var body = new Dictionary<string, object>
            {
                ["actionType"] = "POSITION_CLOSE_ID",
                ["positionId"] = ticket.ToString(),
            };
            if (volume.HasValue && volume > 0) body["volume"] = volume.Value;

            await TradingPostAsync<JsonElement>("trade", body);
            return (true, null);
        }
        catch (Exception ex)
        {
            _logger.LogWarning("RetailMT5 ClosePosition #{T}: {E}", ticket, ex.Message);
            return (false, ex.Message);
        }
    }

    public async Task<(bool success, string? error)> ModifyPositionAsync(
        ulong login, ulong ticket, double? slPrice = null, double? tpPrice = null)
    {
        if (!IsConnected || _metaApiAccountId == null)
            return (false, "Not connected");
        try
        {
            var body = new Dictionary<string, object>
            {
                ["actionType"] = "POSITION_MODIFY",
                ["positionId"] = ticket.ToString(),
            };
            if (slPrice.HasValue) body["stopLoss"]   = slPrice.Value;
            if (tpPrice.HasValue) body["takeProfit"] = tpPrice.Value;

            await TradingPostAsync<JsonElement>("trade", body);
            return (true, null);
        }
        catch (Exception ex) { return (false, ex.Message); }
    }

    // ── Market Data ───────────────────────────────────────────────────────────

    public async Task<SymbolInfo?> GetSymbolAsync(string symbol)
    {
        if (!IsConnected || _metaApiAccountId == null) return null;
        try
        {
            var s = await TradingGetAsync<JsonElement>($"symbols/{Uri.EscapeDataString(symbol)}");
            return new SymbolInfo
            {
                Name         = symbol,
                Digits       = (uint)s.TryGetInt("digits"),
                ContractSize = s.TryGetDouble("contractSize"),
                VolumeMin    = s.TryGetDouble("minVolume"),
                VolumeMax    = s.TryGetDouble("maxVolume"),
                VolumeStep   = s.TryGetDouble("volumeStep"),
            };
        }
        catch { return null; }
    }

    public async Task<(double bid, double ask)?> GetPriceAsync(string symbol)
    {
        if (!IsConnected || _metaApiAccountId == null) return null;
        try
        {
            var p = await TradingGetAsync<JsonElement>($"symbols/{Uri.EscapeDataString(symbol)}/current-price");
            return (p.TryGetDouble("bid"), p.TryGetDouble("ask"));
        }
        catch { return null; }
    }

    public async Task<bool> ValidateSymbolAsync(string symbol)
    {
        var s = await GetSymbolAsync(symbol);
        return s != null;
    }

    public string MapSymbol(string symbol) => symbol; // MT5 symbols match across brokers

    // ── Deals (history) ───────────────────────────────────────────────────────

    public async Task<List<DealInfo>> GetDealsAsync(ulong login, DateTime from, DateTime to)
    {
        if (!IsConnected || _metaApiAccountId == null) return new();
        try
        {
            var url = $"history-deals/time/{from:yyyy-MM-ddTHH:mm:ssZ}/{to:yyyy-MM-ddTHH:mm:ssZ}";
            var arr = await TradingGetAsync<JsonElement[]>(url);
            var list = new List<DealInfo>();
            foreach (var d in arr)
            {
                list.Add(new DealInfo
                {
                    DealId  = ulong.TryParse(d.TryGetString("id"), out var t) ? t : 0,
                    Symbol  = d.TryGetString("symbol") ?? "",
                    Action  = d.TryGetString("type") ?? "",
                    Volume  = d.TryGetDouble("volume"),
                    Price   = d.TryGetDouble("price"),
                    Profit  = d.TryGetDouble("profit"),
                    Time    = d.TryGetDateTime("time"),
                });
            }
            return list;
        }
        catch { return new(); }
    }

    // ── MetaAPI Provisioning Helpers ──────────────────────────────────────────

    private async Task<string?> FindOrProvisionAsync(string server, string login, string password)
    {
        var http = _http.CreateClient();
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", _token);

        // Search existing accounts for this login+server combination
        var resp = await http.GetAsync("https://mt-provisioning-api-v1.agiliumtrade.ai/users/current/accounts?limit=1000");
        if (resp.IsSuccessStatusCode)
        {
            var accounts = await resp.Content.ReadFromJsonAsync<JsonElement[]>(_json) ?? [];
            foreach (var a in accounts)
            {
                var aLogin  = a.TryGetString("login");
                var aServer = a.TryGetString("server");
                if (aLogin == login && aServer != null &&
                    aServer.Contains(server, StringComparison.OrdinalIgnoreCase))
                {
                    _logger.LogInformation("RetailMT5: found existing MetaAPI account {Id}", a.TryGetString("_id"));
                    return a.TryGetString("_id");
                }
            }
        }

        // Provision new account
        _logger.LogInformation("RetailMT5: provisioning new MetaAPI account server={S} login={L}", server, login);
        var body = new
        {
            login,
            password,
            server,
            platform = "mt5",
            name     = $"CopyTrader-{login}",
            magic    = 0,
            type     = "cloud",
        };
        var json = JsonSerializer.Serialize(body, _json);
        var post = await http.PostAsync(
            "https://mt-provisioning-api-v1.agiliumtrade.ai/users/current/accounts",
            new StringContent(json, Encoding.UTF8, "application/json"));

        if (!post.IsSuccessStatusCode)
        {
            var err = await post.Content.ReadAsStringAsync();
            LastError = $"MetaAPI provision failed ({(int)post.StatusCode}): {err}";
            _logger.LogError(LastError);
            return null;
        }

        var created = await post.Content.ReadFromJsonAsync<JsonElement>(_json);
        return created.TryGetString("id") ?? created.TryGetString("_id");
    }

    private async Task<bool> WaitForConnectionAsync(string accountId, int timeoutSeconds)
    {
        var http = _http.CreateClient();
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", _token);

        var deadline = DateTime.UtcNow.AddSeconds(timeoutSeconds);
        while (DateTime.UtcNow < deadline)
        {
            try
            {
                var resp = await http.GetAsync(
                    $"https://mt-provisioning-api-v1.agiliumtrade.ai/users/current/accounts/{accountId}");
                if (resp.IsSuccessStatusCode)
                {
                    var acct = await resp.Content.ReadFromJsonAsync<JsonElement>(_json);
                    var state = acct.TryGetString("connectionStatus");
                    if (state == "CONNECTED") return true;
                    if (state is "ERROR" or "DISCONNECTED")
                    {
                        LastError = $"MetaAPI connection state: {state}";
                        return false;
                    }
                }
            }
            catch { /* transient — keep retrying */ }

            await Task.Delay(2000);
        }

        return false;
    }

    private async Task<string> GetTradingApiBaseAsync(string accountId)
    {
        var http = _http.CreateClient();
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", _token);

        var resp = await http.GetAsync(
            $"https://mt-provisioning-api-v1.agiliumtrade.ai/users/current/accounts/{accountId}");
        if (resp.IsSuccessStatusCode)
        {
            var acct = await resp.Content.ReadFromJsonAsync<JsonElement>(_json);
            var region = acct.TryGetString("region") ?? "new-york";
            return $"https://mt-client-api-v1.{region}.agiliumtrade.ai/users/current/accounts/{accountId}/";
        }

        // Fallback region
        return $"https://mt-client-api-v1.new-york.agiliumtrade.ai/users/current/accounts/{accountId}/";
    }

    // ── HTTP Helpers ──────────────────────────────────────────────────────────

    private async Task<T> TradingGetAsync<T>(string path)
    {
        var http = _http.CreateClient();
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", _token);
        http.Timeout = TimeSpan.FromSeconds(15);

        var url  = (_tradingApiBase ?? throw new InvalidOperationException("Not connected")) + path;
        var resp = await http.GetAsync(url);

        if (!resp.IsSuccessStatusCode)
        {
            var err = await resp.Content.ReadAsStringAsync();
            throw new Exception($"MetaAPI GET {path} failed ({(int)resp.StatusCode}): {err}");
        }

        return await resp.Content.ReadFromJsonAsync<T>(_json)
               ?? throw new Exception($"MetaAPI GET {path} returned null");
    }

    private async Task<T> TradingPostAsync<T>(string path, object body)
    {
        var http = _http.CreateClient();
        http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", _token);
        http.Timeout = TimeSpan.FromSeconds(15);

        var url     = (_tradingApiBase ?? throw new InvalidOperationException("Not connected")) + path;
        var content = new StringContent(JsonSerializer.Serialize(body, _json), Encoding.UTF8, "application/json");
        var resp    = await http.PostAsync(url, content);

        if (!resp.IsSuccessStatusCode)
        {
            var err = await resp.Content.ReadAsStringAsync();
            throw new Exception($"MetaAPI POST {path} failed ({(int)resp.StatusCode}): {err}");
        }

        return await resp.Content.ReadFromJsonAsync<T>(_json)
               ?? throw new Exception($"MetaAPI POST {path} returned null");
    }
}

// ── JsonElement extension helpers ────────────────────────────────────────────

internal static class JsonElementExtensions
{
    public static string? TryGetString(this JsonElement e, string prop)
        => e.TryGetProperty(prop, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;

    public static double TryGetDouble(this JsonElement e, string prop)
        => e.TryGetProperty(prop, out var v) && v.ValueKind == JsonValueKind.Number ? v.GetDouble() : 0;

    public static int TryGetInt(this JsonElement e, string prop)
        => e.TryGetProperty(prop, out var v) && v.ValueKind == JsonValueKind.Number ? v.GetInt32() : 0;

    public static DateTime TryGetDateTime(this JsonElement e, string prop)
        => e.TryGetProperty(prop, out var v) && v.ValueKind == JsonValueKind.String
           && DateTime.TryParse(v.GetString(), out var dt) ? dt : DateTime.MinValue;
}
