namespace MT5WebAPI.Services;

/// <summary>
/// Background service that monitors the MT5 Manager connection and
/// automatically reconnects when the connection drops.
///
/// - Pings every 30 seconds when connected
/// - Retries every 15 seconds when disconnected (with exponential back-off up to 2 minutes)
/// - Logs connection state changes
/// </summary>
public class MT5ReconnectService : BackgroundService
{
    private readonly MT5ManagerService _mt5;
    private readonly ILogger<MT5ReconnectService> _logger;

    private static readonly TimeSpan PingInterval   = TimeSpan.FromSeconds(30);
    private static readonly TimeSpan RetryMin       = TimeSpan.FromSeconds(15);
    private static readonly TimeSpan RetryMax       = TimeSpan.FromMinutes(2);

    public MT5ReconnectService(MT5ManagerService mt5, ILogger<MT5ReconnectService> logger)
    {
        _mt5    = mt5;
        _logger = logger;
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        _logger.LogInformation("MT5 auto-reconnect watchdog started");

        var retryDelay = RetryMin;
        bool wasConnected = _mt5.IsConnected;

        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                if (_mt5.IsConnected)
                {
                    // Connected — do a lightweight ping to detect silent disconnects
                    var alive = _mt5.Ping();

                    if (alive)
                    {
                        // Connection healthy
                        if (!wasConnected)
                        {
                            _logger.LogInformation("MT5 connection restored");
                            wasConnected = true;
                        }
                        retryDelay = RetryMin; // reset back-off
                        await Task.Delay(PingInterval, stoppingToken);
                    }
                    else
                    {
                        // Ping failed — Ping() already set IsConnected = false
                        _logger.LogWarning("MT5 ping failed — connection lost, will attempt reconnect");
                        wasConnected = false;
                        await Task.Delay(retryDelay, stoppingToken);
                    }
                }
                else if (_mt5.ManuallyDisconnected)
                {
                    // Admin deliberately disconnected — do not auto-reconnect
                    if (wasConnected)
                    {
                        _logger.LogInformation("MT5 manually disconnected by admin — auto-reconnect suppressed");
                        wasConnected = false;
                        retryDelay = RetryMin;
                    }
                    await Task.Delay(PingInterval, stoppingToken); // check again after a normal ping interval
                }
                else
                {
                    // Disconnected — attempt reconnect
                    _logger.LogInformation("MT5 disconnected — attempting reconnect (retry in {Delay}s)...",
                        retryDelay.TotalSeconds);

                    var ok = _mt5.TryReconnect();

                    if (ok)
                    {
                        _logger.LogInformation("MT5 auto-reconnect succeeded");
                        wasConnected = true;
                        retryDelay = RetryMin;
                        await Task.Delay(PingInterval, stoppingToken);
                    }
                    else
                    {
                        wasConnected = false;
                        await Task.Delay(retryDelay, stoppingToken);
                        // Exponential back-off: 15s → 30s → 60s → 120s (capped)
                        retryDelay = TimeSpan.FromSeconds(
                            Math.Min(retryDelay.TotalSeconds * 2, RetryMax.TotalSeconds));
                    }
                }
            }
            catch (OperationCanceledException)
            {
                break; // Service shutting down
            }
            catch (Exception ex)
            {
                _logger.LogError(ex, "MT5 reconnect watchdog error");
                await Task.Delay(RetryMin, stoppingToken);
            }
        }

        _logger.LogInformation("MT5 auto-reconnect watchdog stopped");
    }
}
