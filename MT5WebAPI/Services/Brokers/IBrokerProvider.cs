using MT5WebAPI.Models;

namespace MT5WebAPI.Services.Brokers;

/// <summary>
/// Abstraction layer for different broker connections and operations.
/// Implementations: MT5BrokerProvider, ForexBrokerProvider, etc.
/// </summary>
public interface IBrokerProvider
{
    /// <summary>Unique broker identifier (e.g., "MT5", "Forex", "FXCM")</summary>
    string BrokerId { get; }

    /// <summary>Human-readable broker name</summary>
    string BrokerName { get; }

    /// <summary>Check if broker connection is active</summary>
    bool IsConnected { get; }

    /// <summary>Establish connection to broker API/server</summary>
    Task<bool> ConnectAsync(BrokerConnection config);

    /// <summary>Disconnect from broker</summary>
    Task DisconnectAsync();

    /// <summary>Get account information</summary>
    Task<AccountInfo?> GetAccountAsync(ulong login);

    /// <summary>Get all open positions for account</summary>
    Task<List<PositionInfo>> GetPositionsAsync(ulong login);

    /// <summary>Get position by ticket</summary>
    Task<PositionInfo?> GetPositionAsync(ulong login, ulong ticket);

    /// <summary>Place a market order (BUY/SELL)</summary>
    Task<(bool success, ulong? ticket, string? error)> PlaceMarketOrderAsync(
        ulong login, string symbol, string action, double volume, double? slPrice = null, double? tpPrice = null);

    /// <summary>Place a pending order (LIMIT/STOP)</summary>
    Task<(bool success, ulong? ticket, string? error)> PlacePendingOrderAsync(
        ulong login, string symbol, string orderType, double volume, double triggerPrice, double? slPrice = null, double? tpPrice = null);

    /// <summary>Close a position</summary>
    Task<(bool success, string? error)> ClosePositionAsync(ulong login, ulong ticket, double? volume = null);

    /// <summary>Modify SL/TP on open position</summary>
    Task<(bool success, string? error)> ModifyPositionAsync(ulong login, ulong ticket, double? slPrice = null, double? tpPrice = null);

    /// <summary>Get symbol details (pip size, contract size, etc.)</summary>
    Task<SymbolInfo?> GetSymbolAsync(string symbol);

    /// <summary>Get current price for symbol</summary>
    Task<(double bid, double ask)?> GetPriceAsync(string symbol);

    /// <summary>Get recent deals for account</summary>
    Task<List<DealInfo>> GetDealsAsync(ulong login, DateTime from, DateTime to);

    /// <summary>Validate symbol exists on broker (symbol mapping)</summary>
    Task<bool> ValidateSymbolAsync(string symbol);

    /// <summary>Convert symbol name between brokers if needed (e.g., "EURUSD" on MT5 vs "EUR/USD" on others)</summary>
    string MapSymbol(string symbol);

    /// <summary>Get broker-specific error message</summary>
    string? LastError { get; }
}

/// <summary>Broker connection configuration</summary>
public class BrokerConnection
{
    /// <summary>Broker type identifier</summary>
    public required string BrokerId { get; set; }

    /// <summary>Server hostname/IP</summary>
    public string? Server { get; set; }

    /// <summary>Port number (default varies by broker)</summary>
    public int? Port { get; set; }

    /// <summary>Account login/username</summary>
    public required string Login { get; set; }

    /// <summary>Master password for API access</summary>
    public required string Password { get; set; }

    /// <summary>API key (for some brokers)</summary>
    public string? ApiKey { get; set; }

    /// <summary>Connection timeout in seconds</summary>
    public int TimeoutSeconds { get; set; } = 5;

    /// <summary>Use encrypted connection</summary>
    public bool UseCryption { get; set; } = true;

    /// <summary>Broker-specific settings (JSON)</summary>
    public Dictionary<string, string> Settings { get; set; } = new();
}

/// <summary>Broker registration info (metadata)</summary>
public class BrokerInfo
{
    /// <summary>Unique broker ID</summary>
    public required string BrokerId { get; set; }

    /// <summary>Display name</summary>
    public required string BrokerName { get; set; }

    /// <summary>Description</summary>
    public string? Description { get; set; }

    /// <summary>Logo URL</summary>
    public string? LogoUrl { get; set; }

    /// <summary>Whether this broker is currently active/supported</summary>
    public bool IsActive { get; set; } = true;

    /// <summary>Supported order types</summary>
    public List<string> SupportedOrderTypes { get; set; } = new() 
    { 
        "OP_BUY", "OP_SELL", "OP_BUY_LIMIT", "OP_SELL_LIMIT", "OP_BUY_STOP", "OP_SELL_STOP" 
    };

    /// <summary>Supports SL/TP modification</summary>
    public bool SupportsSLTPModification { get; set; } = true;

    /// <summary>Minimum lot size</summary>
    public double MinLotSize { get; set; } = 0.01;

    /// <summary>Maximum lot size</summary>
    public double MaxLotSize { get; set; } = 500;

    /// <summary>Supports symbol mapping (different naming conventions)</summary>
    public bool SupportsSymbolMapping { get; set; } = false;
}
