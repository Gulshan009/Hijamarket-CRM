using System.ComponentModel.DataAnnotations;

namespace MT5WebAPI.Models;

// ═══════════════════════════════════════════════════════════
// BALANCE
// ═══════════════════════════════════════════════════════════

public class BalanceRequest
{
    [Required] public ulong Login { get; set; }
    [Required]
    [Range(0.01, 100000000, ErrorMessage = "Amount must be between 0.01 and 100,000,000")]
    public double Amount { get; set; }
    [MaxLength(200)]
    public string? Comment { get; set; }
}

public class TransferRequest
{
    [Required] public ulong FromLogin { get; set; }
    [Required] public ulong ToLogin { get; set; }
    [Required]
    [Range(0.01, 100000000, ErrorMessage = "Amount must be between 0.01 and 100,000,000")]
    public double Amount { get; set; }
}

// ═══════════════════════════════════════════════════════════
// TRADING
// ═══════════════════════════════════════════════════════════

public class MarketOrderRequest
{
    [Required] public ulong Login { get; set; }
    [Required]
    [MaxLength(32)]
    public string Symbol { get; set; } = "";
    [Required]
    [Range(0.01, 500, ErrorMessage = "Volume must be between 0.01 and 500 lots")]
    public double Volume { get; set; }
    public double Price { get; set; }
}

public class ClosePositionRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public ulong Ticket { get; set; }
}

public class BulkCloseAllRequest
{
    [Required] public ulong[] Logins { get; set; } = Array.Empty<ulong>();
}

public class ModifySlTpRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public ulong Ticket { get; set; }
    [Required] public string Symbol { get; set; } = "";
    public double Sl { get; set; }
    public double Tp { get; set; }
}

public class PartialCloseRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public ulong Ticket { get; set; }
    [Required] public double Volume { get; set; }
}

public class PendingOrderRequest
{
    [Required] public ulong Login { get; set; }
    [Required]
    [MaxLength(32)]
    public string Symbol { get; set; } = "";
    [Required]
    [Range(0.01, 500, ErrorMessage = "Volume must be between 0.01 and 500 lots")]
    public double Volume { get; set; }
    [Required]
    [Range(0.00001, 1000000, ErrorMessage = "Price must be positive")]
    public double Price { get; set; }
}

public class GenericOrderRequest
{
    [Required] public ulong Login { get; set; }
    [Required]
    [MaxLength(32)]
    public string Symbol { get; set; } = "";
    [Required]
    [Range(0.01, 500, ErrorMessage = "Volume must be between 0.01 and 500 lots")]
    public double Volume { get; set; }
    [Required]
    [Range(0, 1000000, ErrorMessage = "Price must be non-negative")]
    public double Price { get; set; }
    /// <summary>OP_BUY, OP_SELL, OP_BUY_LIMIT, OP_SELL_LIMIT, OP_BUY_STOP, OP_SELL_STOP</summary>
    [Required]
    [RegularExpression("^(OP_BUY|OP_SELL|OP_BUY_LIMIT|OP_SELL_LIMIT|OP_BUY_STOP|OP_SELL_STOP)$", ErrorMessage = "Invalid OrderType")]
    public string OrderType { get; set; } = "OP_BUY";
}

// ═══════════════════════════════════════════════════════════
// USER
// ═══════════════════════════════════════════════════════════

public class CreateUserRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public string Name { get; set; } = "";
    [Required] public string Group { get; set; } = "";
    [Required] public string MasterPassword { get; set; } = "";
    [Required] public string InvestorPassword { get; set; } = "";
    public uint Leverage { get; set; } = 100;
    public string? Email { get; set; }
    public string? Phone { get; set; }
    public string? Country { get; set; }
}

public class UpdateUserRequest
{
    public string? Name { get; set; }
    public string? Group { get; set; }
    public uint? Leverage { get; set; }
    public string? Email { get; set; }
    public string? Phone { get; set; }
    public string? Country { get; set; }
}

public class PasswordRequest
{
    [Required] public string Password { get; set; } = "";
}

public class CheckPasswordRequest
{
    [Required] public string Password { get; set; } = "";
    /// <summary>main, investor, or api</summary>
    public string Type { get; set; } = "main";
}

public class NotifyRequest
{
    [Required] public string Message { get; set; } = "";
    public string? Subject { get; set; }
}

// ═══════════════════════════════════════════════════════════
// COMMUNICATION
// ═══════════════════════════════════════════════════════════

public class SendMailRequest
{
    [Required] public ulong ToLogin { get; set; }
    [Required] public string Subject { get; set; } = "";
    [Required] public string Message { get; set; } = "";
}

public class BroadcastNewsRequest
{
    [Required] public string Subject { get; set; } = "";
    [Required] public string Body { get; set; } = "";
    public string Category { get; set; } = "general";
    public string Language { get; set; } = "EN";
}

// ═══════════════════════════════════════════════════════════
// ORDER / DEAL ADMIN
// ═══════════════════════════════════════════════════════════

public class UpdateOrderRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public string Symbol { get; set; } = "";
    public double? Price { get; set; }
    public double? Sl { get; set; }
    public double? Tp { get; set; }
}

public class CancelOrderRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public string Symbol { get; set; } = "";
}

public class UpdateDealRequest
{
    [Required] public ulong Login { get; set; }
    [Required] public long FromUnix { get; set; }
    [Required] public long ToUnix { get; set; }
    public double? Profit { get; set; }
    public double? Commission { get; set; }
    public string? Comment { get; set; }
}

// ═══════════════════════════════════════════════════════════
// SYMBOL / GROUP ADMIN
// ═══════════════════════════════════════════════════════════

public class AddSymbolRequest
{
    [Required] public string Name { get; set; } = "";
    [Required] public string SourceSymbol { get; set; } = "";
}

public class AddGroupRequest
{
    [Required] public string Name { get; set; } = "";
    [Required] public string SourceGroup { get; set; } = "";
}

// ═══════════════════════════════════════════════════════════
// CLEANUP / ARCHIVE
// ═══════════════════════════════════════════════════════════

public class ArchiveAccountRequest
{
    public string? Reason { get; set; }
    public string? ArchivedBy { get; set; }
}

public class ArchiveBatchRequest
{
    [Required] public List<ulong> Logins { get; set; } = new();
    public string? Reason { get; set; }
    public string? ArchivedBy { get; set; }
}

// ═══════════════════════════════════════════════════════════
// COPY TRADING
// ═══════════════════════════════════════════════════════════

public class CopyTradeSetupRequest
{
    [Required] public ulong MasterLogin { get; set; }
    [Required] public ulong FollowerLogin { get; set; }
    /// <summary>Display name for follower (optional)</summary>
    [MaxLength(100)]
    public string? FollowerName { get; set; }
    /// <summary>Fixed lot size (0 = proportional)</summary>
    [Range(0, 100, ErrorMessage = "FixedLots must be between 0 and 100")]
    public double FixedLots { get; set; }
    /// <summary>Multiplier for proportional lot sizing (default 1.0)</summary>
    [Range(0.01, 100, ErrorMessage = "LotMultiplier must be between 0.01 and 100")]
    public double LotMultiplier { get; set; } = 1.0;
    /// <summary>Max lot size limit (0 = no limit)</summary>
    [Range(0, 500, ErrorMessage = "MaxLots must be between 0 and 500")]
    public double MaxLots { get; set; }
    /// <summary>Min lot size (default 0.01)</summary>
    [Range(0.01, 100, ErrorMessage = "MinLots must be between 0.01 and 100")]
    public double MinLots { get; set; } = 0.01;
    /// <summary>Copy in reverse direction</summary>
    public bool Reverse { get; set; }
    /// <summary>Copy SL/TP from master (default true)</summary>
    public bool CopySLTP { get; set; } = true;
    /// <summary>Comma-separated symbol filter (empty = all)</summary>
    [MaxLength(500)]
    public string? SymbolFilter { get; set; }
    /// <summary>Copy mode: "fixed", "ratio", "equity"</summary>
    [RegularExpression("^(fixed|ratio|equity)$", ErrorMessage = "CopyMode must be 'fixed', 'ratio', or 'equity'")]
    public string CopyMode { get; set; } = "ratio";
    /// <summary>Admin fee category: 50 or 100 (default 50)</summary>
    [Range(0, 100, ErrorMessage = "AdminFeePercent must be between 0 and 100")]
    public int AdminFeePercent { get; set; } = 50;

    /// <summary>
    /// Instant per-trade fee % (0 = disabled). When > 0, this % of the follower's
    /// realised profit is immediately deducted from the follower and credited to the
    /// master each time a copied trade closes in profit.
    /// </summary>
    [Range(0, 100, ErrorMessage = "InstantFeePercent must be between 0 and 100")]
    public double InstantFeePercent { get; set; } = 0;
}

public class CopyTradeUpdateRequest
{
    [MaxLength(100)]
    public string? FollowerName { get; set; }
    [Range(0, 100, ErrorMessage = "FixedLots must be between 0 and 100")]
    public double? FixedLots { get; set; }
    [Range(0.01, 100, ErrorMessage = "LotMultiplier must be between 0.01 and 100")]
    public double? LotMultiplier { get; set; }
    [Range(0, 500, ErrorMessage = "MaxLots must be between 0 and 500")]
    public double? MaxLots { get; set; }
    [Range(0.01, 100, ErrorMessage = "MinLots must be between 0.01 and 100")]
    public double? MinLots { get; set; }
    public bool? Reverse { get; set; }
    public bool? CopySLTP { get; set; }
    [MaxLength(500)]
    public string? SymbolFilter { get; set; }
    [RegularExpression("^(fixed|ratio|equity)$", ErrorMessage = "CopyMode must be 'fixed', 'ratio', or 'equity'")]
    public string? CopyMode { get; set; }
    public bool? IsActive { get; set; }
    /// <summary>Admin fee category: 0-100</summary>
    [Range(0, 100, ErrorMessage = "AdminFeePercent must be between 0 and 100")]
    public int? AdminFeePercent { get; set; }

    /// <summary>Instant per-trade fee % (0 = disabled, null = no change).</summary>
    [Range(0, 100, ErrorMessage = "InstantFeePercent must be between 0 and 100")]
    public double? InstantFeePercent { get; set; }
}

// ═══════════════════════════════════════════════════════════
// WEBHOOKS
// ═══════════════════════════════════════════════════════════

public class CreateWebhookRequest
{
    [Required]
    [Url]
    public required string Url { get; set; }

    [Required]
    [MinLength(1)]
    public required string[] Events { get; set; }

    public string? Secret { get; set; }

    [Range(0, 10)]
    public int MaxRetries { get; set; } = 3;
}

public class UpdateWebhookRequest
{
    [Url]
    public string? Url { get; set; }
    public string[]? Events { get; set; }
    public string? Secret { get; set; }
    public bool? IsActive { get; set; }
    [Range(0, 10)]
    public int? MaxRetries { get; set; }
}

// ═══════════════════════════════════════════════════════════
// INTRODUCING BROKER (IB) REBATES
// ═══════════════════════════════════════════════════════════

public class CreateIbConfigRequest
{
    [Required]
    public ulong IbLogin { get; set; }
    public string? IbName { get; set; }

    [Range(0, 1_000_000)]
    public double RebatePerLot { get; set; }
    public string? RestrictToGroup { get; set; }
    public string? Notes { get; set; }
}

public class LinkIbClientRequest
{
    [Required]
    public ulong IbLogin { get; set; }

    [Required]
    public ulong ClientLogin { get; set; }
}

public class PayIbRebateRequest
{
    [Required]
    public ulong IbLogin { get; set; }

    [Required]
    public ulong ClientLogin { get; set; }

    [Required]
    public required string Symbol { get; set; }

    [Range(0.01, 1_000_000)]
    public double Volume { get; set; }

    public string? Comment { get; set; }
}
