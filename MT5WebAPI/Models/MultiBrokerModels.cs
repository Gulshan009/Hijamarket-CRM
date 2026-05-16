using System.ComponentModel.DataAnnotations;

namespace MT5WebAPI.Models;

/// <summary>
/// Multi-broker copy trading configuration.
/// Extends CopyTradeSetupRequest to support different brokers.
/// </summary>
public class MultiBrokerCopyTradeSetupRequest
{
    /// <summary>Master account broker ID (e.g., "MT5", "OANDA")</summary>
    [Required]
    [RegularExpression("^(MT5|MT4|INTERACTIVE|OANDA|ALPACA)$")]
    public required string MasterBrokerId { get; set; }

    /// <summary>Master account login on the broker</summary>
    [Required]
    public required string MasterLogin { get; set; }

    /// <summary>Master account password/API key</summary>
    [Required]
    public required string MasterPassword { get; set; }

    /// <summary>Follower account broker ID (can be different from master)</summary>
    [Required]
    [RegularExpression("^(MT5|MT4|INTERACTIVE|OANDA|ALPACA)$")]
    public required string FollowerBrokerId { get; set; }

    /// <summary>Follower account login on their broker</summary>
    [Required]
    public required string FollowerLogin { get; set; }

    /// <summary>Follower account password/API key</summary>
    [Required]
    public required string FollowerPassword { get; set; }

    /// <summary>Display name for this copy subscription</summary>
    [MaxLength(100)]
    public string? SubscriptionName { get; set; }

    /// <summary>Copy trading parameters</summary>
    public CopyTradingParameters? Parameters { get; set; }

    /// <summary>Symbol mapping (for cross-broker trading)</summary>
    public Dictionary<string, string>? SymbolMapping { get; set; }
}

/// <summary>Copy trading parameters (unified across brokers)</summary>
public class CopyTradingParameters
{
    /// <summary>Fixed lot size (0 = proportional)</summary>
    [Range(0, 100)]
    public double FixedLots { get; set; } = 0;

    /// <summary>Multiplier for proportional lot sizing</summary>
    [Range(0.01, 100)]
    public double LotMultiplier { get; set; } = 1.0;

    /// <summary>Max lot size limit (0 = no limit)</summary>
    [Range(0, 500)]
    public double MaxLots { get; set; } = 0;

    /// <summary>Min lot size</summary>
    [Range(0.01, 100)]
    public double MinLots { get; set; } = 0.01;

    /// <summary>Copy in reverse</summary>
    public bool Reverse { get; set; } = false;

    /// <summary>Copy stop loss and take profit levels</summary>
    public bool CopySLTP { get; set; } = true;

    /// <summary>Comma-separated symbol whitelist (empty = all)</summary>
    [MaxLength(500)]
    public string? SymbolFilter { get; set; }

    /// <summary>Copy mode: "fixed", "ratio", "equity"</summary>
    [RegularExpression("^(fixed|ratio|equity)$")]
    public string CopyMode { get; set; } = "ratio";

    /// <summary>Admin fee percent</summary>
    [Range(0, 100)]
    public int AdminFeePercent { get; set; } = 50;

    /// <summary>Instant per-trade fee percent</summary>
    [Range(0, 100)]
    public double InstantFeePercent { get; set; } = 0;

    /// <summary>Max spread tolerance (pips)</summary>
    [Range(0, 1000)]
    public double MaxSpreadTolerance { get; set; } = 0;

    /// <summary>Skip if balance would be below this</summary>
    [Range(0, 1000000)]
    public double MinFollowerBalance { get; set; } = 0;

    /// <summary>Enable trade copy logging</summary>
    public bool EnableLogging { get; set; } = true;
}

/// <summary>Multi-broker copy trade status/info</summary>
public class MultiBrokerCopyTradeInfo
{
    public int Id { get; set; }
    public string MasterBrokerId { get; set; } = "";
    public string MasterLogin { get; set; } = "";
    public string FollowerBrokerId { get; set; } = "";
    public string FollowerLogin { get; set; } = "";
    public string? SubscriptionName { get; set; }
    public CopyTradingParameters? Parameters { get; set; }
    public bool IsActive { get; set; }
    public DateTime CreatedAt { get; set; }
    public DateTime? LastCopyTime { get; set; }
    public int TotalTradesCopied { get; set; }
    public int TotalTradesFailed { get; set; }
    public string? LastError { get; set; }
    public Dictionary<string, string>? SymbolMapping { get; set; }
}

/// <summary>Cross-broker trade copy event</summary>
public class CrossBrokerTradeEvent
{
    public int Id { get; set; }
    public int SubscriptionId { get; set; }
    public string MasterBrokerId { get; set; } = "";
    public string MasterLogin { get; set; } = "";
    public ulong MasterTicket { get; set; }
    public string FollowerBrokerId { get; set; } = "";
    public string FollowerLogin { get; set; } = "";
    public ulong? FollowerTicket { get; set; }
    public string Symbol { get; set; } = "";
    public string Action { get; set; } = "";
    public double Volume { get; set; }
    public double Price { get; set; }
    public bool Success { get; set; }
    public string? ErrorMessage { get; set; }
    public DateTime EventTime { get; set; }
    public string EventType { get; set; } = ""; // "OPEN", "CLOSE", "MODIFY", "FAILED"
}

/// <summary>Request to update multi-broker copy trade</summary>
public class UpdateMultiBrokerCopyTradeRequest
{
    public string? SubscriptionName { get; set; }
    public CopyTradingParameters? Parameters { get; set; }
    public bool? IsActive { get; set; }
    public Dictionary<string, string>? SymbolMapping { get; set; }
}
