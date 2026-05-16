using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services.Brokers;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class MultiBrokerCopyController : ControllerBase
{
    private readonly IBrokerRegistry _brokerRegistry;
    private readonly ILogger<MultiBrokerCopyController> _logger;

    public MultiBrokerCopyController(IBrokerRegistry brokerRegistry, ILogger<MultiBrokerCopyController> logger)
    {
        _brokerRegistry = brokerRegistry;
        _logger = logger;
    }

    /// <summary>
    /// Get all available brokers
    /// </summary>
    [HttpGet("brokers/available")]
    public IActionResult GetAvailableBrokers()
    {
        try
        {
            var brokers = _brokerRegistry.GetAvailableBrokers()
                .Select(b => new
                {
                    b.BrokerId,
                    b.BrokerName,
                    b.Description,
                    b.LogoUrl,
                    b.IsActive,
                    b.SupportedOrderTypes,
                    b.SupportsSLTPModification,
                    b.MinLotSize,
                    b.MaxLotSize,
                    b.SupportsSymbolMapping
                })
                .ToList();

            return Ok(new { success = true, count = brokers.Count, data = brokers });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting available brokers");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Get broker details
    /// </summary>
    [HttpGet("brokers/{brokerId}")]
    public IActionResult GetBrokerInfo(string brokerId)
    {
        try
        {
            var broker = _brokerRegistry.GetBrokerInfo(brokerId);
            if (broker is null)
                return NotFound(new { success = false, message = $"Broker {brokerId} not found" });

            return Ok(new { success = true, data = broker });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting broker info");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Get broker connection health status
    /// </summary>
    [HttpGet("brokers/health/status")]
    public IActionResult GetBrokerHealthStatus()
    {
        try
        {
            var status = _brokerRegistry.GetHealthStatus();
            return Ok(new { success = true, data = status });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting broker health status");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Test connection to a broker
    /// </summary>
    [HttpPost("brokers/{brokerId}/test-connection")]
    public async Task<IActionResult> TestBrokerConnection(string brokerId, [FromBody] BrokerConnection config)
    {
        try
        {
            if (string.IsNullOrEmpty(config.Login) || string.IsNullOrEmpty(config.Password))
                return BadRequest(new { success = false, message = "Login and Password are required" });

            var (success, error) = await _brokerRegistry.ConnectBrokerAsync(brokerId, config);
            
            if (success)
            {
                return Ok(new { success = true, message = $"Connected to {brokerId}" });
            }
            else
            {
                return BadRequest(new { success = false, message = error });
            }
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error testing broker connection");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Setup multi-broker copy trading
    /// </summary>
    [HttpPost("setup")]
    public async Task<IActionResult> SetupMultiBrokerCopyTrade([FromBody] MultiBrokerCopyTradeSetupRequest request)
    {
        try
        {
            if (!ModelState.IsValid)
                return BadRequest(new { success = false, errors = ModelState.Values.SelectMany(v => v.Errors) });

            // Validate master broker connection
            var masterConfig = new BrokerConnection
            {
                BrokerId = request.MasterBrokerId,
                Login = request.MasterLogin,
                Password = request.MasterPassword
            };

            var (masterConnected, masterError) = await _brokerRegistry.ConnectBrokerAsync(request.MasterBrokerId, masterConfig);
            if (!masterConnected)
                return BadRequest(new { success = false, message = $"Failed to connect to master broker: {masterError}" });

            // Validate follower broker connection
            var followerConfig = new BrokerConnection
            {
                BrokerId = request.FollowerBrokerId,
                Login = request.FollowerLogin,
                Password = request.FollowerPassword
            };

            var (followerConnected, followerError) = await _brokerRegistry.ConnectBrokerAsync(request.FollowerBrokerId, followerConfig);
            if (!followerConnected)
                return BadRequest(new { success = false, message = $"Failed to connect to follower broker: {followerError}" });

            // Validate accounts exist
            var masterProvider = _brokerRegistry.GetBrokerInstance(request.MasterBrokerId);
            var followerProvider = _brokerRegistry.GetBrokerInstance(request.FollowerBrokerId);

            if (masterProvider is null)
                return BadRequest(new { success = false, message = "Master broker provider not available" });
            if (followerProvider is null)
                return BadRequest(new { success = false, message = "Follower broker provider not available" });

            // TODO: Verify accounts exist by retrieving account info
            // var masterAccount = await masterProvider.GetAccountAsync(ulong.Parse(request.MasterLogin));
            // var followerAccount = await followerProvider.GetAccountAsync(ulong.Parse(request.FollowerLogin));

            // TODO: Save configuration to database
            // var subscription = new MultiBrokerCopyTrade { ... }
            // await _db.SaveChangesAsync();

            return Ok(new
            {
                success = true,
                message = $"Multi-broker copy trade configured: {request.MasterBrokerId} → {request.FollowerBrokerId}",
                data = new
                {
                    masterBroker = request.MasterBrokerId,
                    masterLogin = request.MasterLogin,
                    followerBroker = request.FollowerBrokerId,
                    followerLogin = request.FollowerLogin,
                    subscriptionName = request.SubscriptionName
                }
            });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error setting up multi-broker copy trade");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Get all multi-broker copy trade subscriptions
    /// </summary>
    [HttpGet("subscriptions")]
    public IActionResult GetSubscriptions()
    {
        try
        {
            // TODO: Retrieve from database
            return Ok(new
            {
                success = true,
                count = 0,
                data = new List<MultiBrokerCopyTradeInfo>()
            });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting subscriptions");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Update multi-broker copy trade subscription
    /// </summary>
    [HttpPut("subscriptions/{subscriptionId}")]
    public async Task<IActionResult> UpdateSubscription(int subscriptionId, [FromBody] UpdateMultiBrokerCopyTradeRequest request)
    {
        try
        {
            // TODO: Update subscription in database

            return Ok(new { success = true, message = "Subscription updated" });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error updating subscription");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Pause multi-broker copy trade subscription
    /// </summary>
    [HttpPost("subscriptions/{subscriptionId}/pause")]
    public async Task<IActionResult> PauseSubscription(int subscriptionId)
    {
        try
        {
            // TODO: Pause subscription in database
            return Ok(new { success = true, message = "Subscription paused" });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error pausing subscription");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Resume multi-broker copy trade subscription
    /// </summary>
    [HttpPost("subscriptions/{subscriptionId}/resume")]
    public async Task<IActionResult> ResumeSubscription(int subscriptionId)
    {
        try
        {
            // TODO: Resume subscription in database
            return Ok(new { success = true, message = "Subscription resumed" });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error resuming subscription");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Delete multi-broker copy trade subscription
    /// </summary>
    [HttpDelete("subscriptions/{subscriptionId}")]
    public async Task<IActionResult> DeleteSubscription(int subscriptionId)
    {
        try
        {
            // TODO: Delete subscription from database
            return Ok(new { success = true, message = "Subscription deleted" });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error deleting subscription");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Get copy trade events/history for a subscription
    /// </summary>
    [HttpGet("subscriptions/{subscriptionId}/events")]
    public IActionResult GetSubscriptionEvents(int subscriptionId, [FromQuery] int take = 100, [FromQuery] int skip = 0)
    {
        try
        {
            // TODO: Retrieve from database
            return Ok(new
            {
                success = true,
                count = 0,
                data = new List<CrossBrokerTradeEvent>()
            });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting subscription events");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }

    /// <summary>
    /// Get quote for symbol on specific broker
    /// </summary>
    [HttpGet("brokers/{brokerId}/quote/{symbol}")]
    public async Task<IActionResult> GetQuote(string brokerId, string symbol)
    {
        try
        {
            var broker = _brokerRegistry.GetBrokerInstance(brokerId);
            if (broker is null)
                return NotFound(new { success = false, message = $"Broker {brokerId} not connected" });

            var price = await broker.GetPriceAsync(symbol);
            if (price.HasValue)
            {
                return Ok(new
                {
                    success = true,
                    data = new
                    {
                        symbol,
                        bid = price.Value.bid,
                        ask = price.Value.ask
                    }
                });
            }
            else
            {
                return NotFound(new { success = false, message = $"Quote not available for {symbol}" });
            }
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Error getting quote");
            return BadRequest(new { success = false, message = ex.Message });
        }
    }
}
