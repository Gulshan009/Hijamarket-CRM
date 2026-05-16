using Microsoft.Extensions.DependencyInjection;

namespace MT5WebAPI.Services.Brokers;

/// <summary>
/// Service for managing multiple broker instances.
/// Maintains connections to different brokers and routes operations to correct provider.
/// </summary>
public class BrokerRegistry : IBrokerRegistry
{
    private readonly IServiceProvider _serviceProvider;
    private readonly ILogger<BrokerRegistry> _logger;
    private readonly Dictionary<string, IBrokerProvider> _brokerInstances = new();
    private readonly Dictionary<string, BrokerInfo> _brokerMetadata = new();
    private readonly SemaphoreSlim _registryLock = new(1, 1);

    public BrokerRegistry(IServiceProvider serviceProvider, ILogger<BrokerRegistry> logger)
    {
        _serviceProvider = serviceProvider;
        _logger = logger;
        RegisterDefaultBrokers();
    }

    /// <summary>Register default supported brokers</summary>
    private void RegisterDefaultBrokers()
    {
        RegisterBroker(new BrokerInfo
        {
            BrokerId = "MT5",
            BrokerName = "MetaTrader 5",
            Description = "MetaTrader 5 trading platform",
            LogoUrl = "/assets/brokers/mt5.png",
            IsActive = true,
            SupportedOrderTypes = new() { "OP_BUY", "OP_SELL", "OP_BUY_LIMIT", "OP_SELL_LIMIT", "OP_BUY_STOP", "OP_SELL_STOP" },
            SupportsSLTPModification = true,
            MinLotSize = 0.01,
            MaxLotSize = 500
        });

        RegisterBroker(new BrokerInfo
        {
            BrokerId = "MT4",
            BrokerName = "MetaTrader 4",
            Description = "MetaTrader 4 trading platform",
            LogoUrl = "/assets/brokers/mt4.png",
            IsActive = false,
            SupportedOrderTypes = new() { "OP_BUY", "OP_SELL", "OP_BUYLIMIT", "OP_SELLLIMIT", "OP_BUYSTOP", "OP_SELLSTOP" },
            SupportsSLTPModification = true,
            MinLotSize = 0.01,
            MaxLotSize = 500
        });

        RegisterBroker(new BrokerInfo
        {
            BrokerId = "INTERACTIVE",
            BrokerName = "Interactive Brokers",
            Description = "Interactive Brokers API",
            LogoUrl = "/assets/brokers/ib.png",
            IsActive = false,
            SupportedOrderTypes = new() { "MKT", "LMT", "STP", "STP_LMT" },
            SupportsSLTPModification = true,
            MinLotSize = 1,
            MaxLotSize = 10000
        });

        RegisterBroker(new BrokerInfo
        {
            BrokerId = "OANDA",
            BrokerName = "OANDA",
            Description = "OANDA REST API",
            LogoUrl = "/assets/brokers/oanda.png",
            IsActive = false,
            SupportedOrderTypes = new() { "MARKET", "LIMIT", "STOP", "MARKET_IF_TOUCHED" },
            SupportsSLTPModification = true,
            MinLotSize = 1,
            MaxLotSize = 50000000,
            SupportsSymbolMapping = true
        });

        RegisterBroker(new BrokerInfo
        {
            BrokerId = "ALPACA",
            BrokerName = "Alpaca",
            Description = "Alpaca Trading API",
            LogoUrl = "/assets/brokers/alpaca.png",
            IsActive = false,
            SupportedOrderTypes = new() { "market", "limit", "stop", "stop_limit", "trailing_stop" },
            SupportsSLTPModification = false,
            MinLotSize = 1,
            MaxLotSize = 1000000,
            SupportsSymbolMapping = true
        });

        _logger.LogInformation("Registered {count} default brokers", _brokerMetadata.Count);
    }

    /// <summary>Register a broker metadata</summary>
    public void RegisterBroker(BrokerInfo info)
    {
        if (_brokerMetadata.ContainsKey(info.BrokerId))
        {
            _logger.LogWarning("Broker {brokerId} already registered, updating", info.BrokerId);
            _brokerMetadata[info.BrokerId] = info;
        }
        else
        {
            _brokerMetadata[info.BrokerId] = info;
            _logger.LogInformation("Registered broker: {brokerId} - {brokerName}", info.BrokerId, info.BrokerName);
        }
    }

    /// <summary>Get all registered brokers</summary>
    public IEnumerable<BrokerInfo> GetAvailableBrokers() => _brokerMetadata.Values;

    /// <summary>Get broker info by ID</summary>
    public BrokerInfo? GetBrokerInfo(string brokerId)
    {
        return _brokerMetadata.TryGetValue(brokerId, out var info) ? info : null;
    }

    /// <summary>Connect to a broker and cache the instance</summary>
    public async Task<(bool success, string? error)> ConnectBrokerAsync(string brokerId, BrokerConnection config)
    {
        await _registryLock.WaitAsync();
        try
        {
            // Check if already connected
            if (_brokerInstances.TryGetValue(brokerId, out var existing) && existing.IsConnected)
            {
                _logger.LogInformation("Broker {brokerId} already connected", brokerId);
                return (true, null);
            }

            // Get broker provider for this broker type
            var provider = GetBrokerProvider(brokerId);
            if (provider == null)
            {
                var error = $"Broker provider not found for: {brokerId}";
                _logger.LogError(error);
                return (false, error);
            }

            // Attempt connection
            var connected = await provider.ConnectAsync(config);
            if (connected)
            {
                _brokerInstances[brokerId] = provider;
                _logger.LogInformation("Connected to broker: {brokerId}", brokerId);
                return (true, null);
            }
            else
            {
                var error = $"Failed to connect to {brokerId}: {provider.LastError}";
                _logger.LogError(error);
                return (false, error);
            }
        }
        finally
        {
            _registryLock.Release();
        }
    }

    /// <summary>Get connected broker provider instance</summary>
    public IBrokerProvider? GetBrokerInstance(string brokerId)
    {
        if (_brokerInstances.TryGetValue(brokerId, out var provider) && provider.IsConnected)
        {
            return provider;
        }
        return null;
    }

    /// <summary>Disconnect broker</summary>
    public async Task DisconnectBrokerAsync(string brokerId)
    {
        await _registryLock.WaitAsync();
        try
        {
            if (_brokerInstances.TryGetValue(brokerId, out var provider))
            {
                await provider.DisconnectAsync();
                _brokerInstances.Remove(brokerId);
                _logger.LogInformation("Disconnected broker: {brokerId}", brokerId);
            }
        }
        finally
        {
            _registryLock.Release();
        }
    }

    /// <summary>Get or create broker provider instance (factory method)</summary>
    private IBrokerProvider? GetBrokerProvider(string brokerId)
    {
        return brokerId.ToUpper() switch
        {
            "MT5" => _serviceProvider.GetRequiredService<MT5BrokerProvider>(),
            "MT4" => _serviceProvider.GetService<MT4BrokerProvider>(),
            "INTERACTIVE" => _serviceProvider.GetService<InteractiveBrokerProvider>(),
            "OANDA" => _serviceProvider.GetService<OandaBrokerProvider>(),
            "ALPACA" => _serviceProvider.GetService<AlpacaBrokerProvider>(),
            _ => null
        };
    }

    /// <summary>Get health status of all connected brokers</summary>
    public Dictionary<string, BrokerHealthStatus> GetHealthStatus()
    {
        var status = new Dictionary<string, BrokerHealthStatus>();
        lock (_brokerInstances)
        {
            foreach (var (brokerId, provider) in _brokerInstances)
            {
                status[brokerId] = new BrokerHealthStatus
                {
                    BrokerId = brokerId,
                    IsConnected = provider.IsConnected,
                    LastError = provider.LastError
                };
            }
        }
        return status;
    }
}

/// <summary>Health status for a broker connection</summary>
public class BrokerHealthStatus
{
    public required string BrokerId { get; set; }
    public bool IsConnected { get; set; }
    public string? LastError { get; set; }
    public DateTime CheckedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>Interface for broker registry</summary>
public interface IBrokerRegistry
{
    void RegisterBroker(BrokerInfo info);
    IEnumerable<BrokerInfo> GetAvailableBrokers();
    BrokerInfo? GetBrokerInfo(string brokerId);
    Task<(bool success, string? error)> ConnectBrokerAsync(string brokerId, BrokerConnection config);
    IBrokerProvider? GetBrokerInstance(string brokerId);
    Task DisconnectBrokerAsync(string brokerId);
    Dictionary<string, BrokerHealthStatus> GetHealthStatus();
}
