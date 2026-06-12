using Microsoft.EntityFrameworkCore;

namespace MT5WebAPI.Data;

public class AppDbContext : DbContext
{
    public AppDbContext(DbContextOptions<AppDbContext> options) : base(options) { }

    public DbSet<CopyTradeConfig> CopyTradeConfigs => Set<CopyTradeConfig>();
    public DbSet<CopyTradeLog> CopyTradeLogs => Set<CopyTradeLog>();
    public DbSet<CopyTradeTicketMap> CopyTradeTicketMaps => Set<CopyTradeTicketMap>();
    public DbSet<ApiActivityLog> ApiActivityLogs => Set<ApiActivityLog>();
    public DbSet<PerformanceFeeConfig> PerformanceFeeConfigs => Set<PerformanceFeeConfig>();
    public DbSet<PerformanceFeeLog> PerformanceFeeLogs => Set<PerformanceFeeLog>();
    public DbSet<PerformanceFeeGroupConfig> PerformanceFeeGroupConfigs => Set<PerformanceFeeGroupConfig>();
    public DbSet<AdminFeeConfig> AdminFeeConfigs => Set<AdminFeeConfig>();
    public DbSet<AdminFeeLog> AdminFeeLogs => Set<AdminFeeLog>();
    public DbSet<ProfitFeeDeduction> ProfitFeeDeductions => Set<ProfitFeeDeduction>();
    public DbSet<BalanceOpLog> BalanceOpLogs => Set<BalanceOpLog>();
    public DbSet<InstantFeeLog> InstantFeeLogs => Set<InstantFeeLog>();
    public DbSet<ArchivedAccount> ArchivedAccounts => Set<ArchivedAccount>();
    public DbSet<ApiTenant> ApiTenants => Set<ApiTenant>();
    public DbSet<ApiUsageLog> ApiUsageLogs => Set<ApiUsageLog>();
    public DbSet<WebhookConfig> WebhookConfigs => Set<WebhookConfig>();
    public DbSet<WebhookDelivery> WebhookDeliveries => Set<WebhookDelivery>();
    public DbSet<IbConfig> IbConfigs => Set<IbConfig>();
    public DbSet<IbClientLink> IbClientLinks => Set<IbClientLink>();
    public DbSet<IbRebateLog> IbRebateLogs => Set<IbRebateLog>();

    protected override void OnModelCreating(ModelBuilder modelBuilder)
    {
        modelBuilder.Entity<CopyTradeConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => new { x.MasterLogin, x.FollowerLogin }).IsUnique();
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<CopyTradeLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.MasterLogin);
            e.HasIndex(x => x.FollowerLogin);
            e.HasIndex(x => x.Timestamp);
        });

        modelBuilder.Entity<CopyTradeTicketMap>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => new { x.MasterLogin, x.MasterTicket });
            e.HasIndex(x => new { x.FollowerLogin, x.FollowerTicket });
        });

        modelBuilder.Entity<ApiActivityLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Timestamp);
            e.Property(x => x.Timestamp).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<PerformanceFeeGroupConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => new { x.MasterLogin, x.Mt5Group }).IsUnique();
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<PerformanceFeeConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => new { x.MasterLogin, x.FollowerLogin }).IsUnique();
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<PerformanceFeeLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.MasterLogin);
            e.HasIndex(x => x.FollowerLogin);
            e.HasIndex(x => x.ProcessedAt);
        });

        modelBuilder.Entity<AdminFeeConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.MasterLogin).IsUnique();
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<AdminFeeLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.MasterLogin);
            e.HasIndex(x => x.ProcessedAt);
        });

        modelBuilder.Entity<ProfitFeeDeduction>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Login);
            e.HasIndex(x => x.Group);
            e.HasIndex(x => x.DeductedAt);
            e.Property(x => x.DeductedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<BalanceOpLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Login);
            e.HasIndex(x => x.OperationType);
            e.HasIndex(x => x.CreatedAt);
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<InstantFeeLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.MasterLogin);
            e.HasIndex(x => x.FollowerLogin);
            e.HasIndex(x => x.ProcessedAt);
            e.Property(x => x.ProcessedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<ArchivedAccount>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Login).IsUnique();
            e.Property(x => x.ArchivedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<ApiTenant>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Email).IsUnique();
            e.HasIndex(x => x.ApiKeyHash).IsUnique();
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<ApiUsageLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.TenantId);
            e.HasIndex(x => x.CalledAt);
            e.Property(x => x.CalledAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<WebhookConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.TenantId);
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<WebhookDelivery>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.WebhookId);
            e.HasIndex(x => x.Status);
            e.Property(x => x.CreatedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<IbConfig>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.IbLogin).IsUnique();
        });

        modelBuilder.Entity<IbClientLink>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => new { x.IbLogin, x.ClientLogin }).IsUnique();
            e.Property(x => x.LinkedAt).HasDefaultValueSql("datetime('now')");
        });

        modelBuilder.Entity<IbRebateLog>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.IbLogin);
            e.HasIndex(x => x.ClientLogin);
            e.HasIndex(x => x.PaidAt);
            e.Property(x => x.PaidAt).HasDefaultValueSql("datetime('now')");
        });
    }
}

/// <summary>
/// Copy trading subscription: master → follower mapping with settings.
/// </summary>
public class CopyTradeConfig
{
    public int Id { get; set; }
    public ulong MasterLogin { get; set; }
    public ulong FollowerLogin { get; set; }

    /// <summary>Fixed lot override (0 = proportional based on equity ratio)</summary>
    public double FixedLots { get; set; }

    /// <summary>Lot multiplier for proportional sizing (default 1.0)</summary>
    public double LotMultiplier { get; set; } = 1.0;

    /// <summary>Maximum lot size cap (0 = unlimited)</summary>
    public double MaxLots { get; set; }

    /// <summary>Minimum lot size floor (default 0.01)</summary>
    public double MinLots { get; set; } = 0.01;

    /// <summary>If true, copies in reverse direction</summary>
    public bool Reverse { get; set; }

    /// <summary>If true, copy SL/TP from master positions</summary>
    public bool CopySLTP { get; set; } = true;

    /// <summary>Comma-separated symbol whitelist (empty = all symbols)</summary>
    public string? SymbolFilter { get; set; }

    /// <summary>Copy mode: "fixed", "ratio", "equity"</summary>
    public string CopyMode { get; set; } = "ratio";

    /// <summary>Display name for the follower (optional)</summary>
    public string? FollowerName { get; set; }

    /// <summary>
    /// Admin fee percentage for this follower (1–100).
    /// Determines what percentage of the master's earnings from this follower
    /// the admin/company can withdraw during Layer 2 settlement.
    /// Default is 50 (50%).
    /// </summary>
    public int AdminFeePercent { get; set; } = 50;

    /// <summary>
    /// Instant (per-trade) fee percentage (0–100, default 0 = disabled).
    /// When > 0, this percentage of the follower's realised profit is immediately
    /// withdrawn from the follower and deposited to the master each time a
    /// copied trade closes in profit.
    /// </summary>
    public double InstantFeePercent { get; set; } = 0;

    public bool IsActive { get; set; } = true;
    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
    public DateTime? UpdatedAt { get; set; }
}

/// <summary>
/// Maps master position tickets to follower position tickets for exact close matching.
/// </summary>
public class CopyTradeTicketMap
{
    public long Id { get; set; }
    public ulong MasterLogin { get; set; }
    public ulong FollowerLogin { get; set; }
    public ulong MasterTicket { get; set; }
    public ulong FollowerTicket { get; set; }
    public string Symbol { get; set; } = "";
    public string Action { get; set; } = "";
    public double MasterVolume { get; set; }
    public double FollowerVolume { get; set; }
    public bool IsClosed { get; set; }
    public double? CloseProfit { get; set; }
    public DateTime OpenedAt { get; set; } = DateTime.UtcNow;
    public DateTime? ClosedAt { get; set; }
}

/// <summary>
/// Log of copy trade actions taken by the engine.
/// </summary>
public class CopyTradeLog
{
    public long Id { get; set; }
    public ulong MasterLogin { get; set; }
    public ulong FollowerLogin { get; set; }
    public string Symbol { get; set; } = "";
    public string Action { get; set; } = "";  // BUY, SELL, CLOSE
    public double MasterVolume { get; set; }
    public double FollowerVolume { get; set; }
    public double Price { get; set; }
    public ulong MasterTicket { get; set; }
    public ulong FollowerDealId { get; set; }
    public bool Success { get; set; }
    public string? ErrorMessage { get; set; }
    public DateTime Timestamp { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// API activity audit log.
/// </summary>
public class ApiActivityLog
{
    public long Id { get; set; }
    public string Endpoint { get; set; } = "";
    public string Method { get; set; } = "";
    public string? RequestBody { get; set; }
    public int StatusCode { get; set; }
    public string? ResponseSummary { get; set; }
    public string? IpAddress { get; set; }
    public DateTime Timestamp { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Configures what percentage of follower's profit should be credited to the master
/// trader and when (daily / weekly / monthly at a specific hour).
/// </summary>
public class PerformanceFeeConfig
{
    public int Id { get; set; }

    /// <summary>Master trader who receives the fee.</summary>
    public ulong MasterLogin { get; set; }

    /// <summary>Follower account whose profits are evaluated.</summary>
    public ulong FollowerLogin { get; set; }

    /// <summary>Fee percentage, e.g. 20 = 20% of follower's net profit.</summary>
    public double FeePercent { get; set; }

    /// <summary>Schedule: "daily", "weekly", or "monthly".</summary>
    public string Schedule { get; set; } = "monthly";

    /// <summary>Hour of day (0–23, UTC) at which the fee is processed.</summary>
    public int ScheduleHour { get; set; } = 0;

    /// <summary>
    /// For "weekly": day-of-week 1=Monday … 7=Sunday.
    /// For "monthly": day-of-month 1–28.
    /// Ignored for "daily".
    /// </summary>
    public int ScheduleDay { get; set; } = 1;

    public bool IsActive { get; set; } = true;

    /// <summary>UTC timestamp of the last successful fee processing run.</summary>
    public DateTime? LastProcessedAt { get; set; }

    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Audit log of every performance-fee payment (or skipped / failed attempt).
/// </summary>
public class PerformanceFeeLog
{
    public long Id { get; set; }
    public ulong MasterLogin { get; set; }
    public ulong FollowerLogin { get; set; }
    public double FeePercent { get; set; }

    /// <summary>Net profit of the follower account during the measured period.</summary>
    public double FollowerProfit { get; set; }

    /// <summary>Actual amount credited to the master (= FollowerProfit * FeePercent / 100).</summary>
    public double FeeAmount { get; set; }

    public DateTime PeriodStart { get; set; }
    public DateTime PeriodEnd { get; set; }

    /// <summary>MT5 deal ID of the balance credit written to the master account.</summary>
    public ulong MasterDealId { get; set; }

    /// <summary>MT5 deal ID of the balance withdrawal from the follower account (if deducted).</summary>
    public ulong FollowerDealId { get; set; }

    /// <summary>"ok", "skipped" (no profit or fee ≤ 0), "failed", "manual".</summary>
    public string Status { get; set; } = "ok";

    public string? Notes { get; set; }
    public DateTime ProcessedAt { get; set; } = DateTime.UtcNow;
}
/// <summary>
/// Group-based performance fee rule: all followers of a master who belong to a
/// specific MT5 group are charged the same fee percentage.
/// </summary>
public class PerformanceFeeGroupConfig
{
    public int Id { get; set; }

    /// <summary>Master trader login who receives the fee.</summary>
    public ulong MasterLogin { get; set; }

    /// <summary>MT5 group name (e.g. "real\\retail", "real\\vip"). Case-insensitive match.</summary>
    public string Mt5Group { get; set; } = "";

    /// <summary>Fee percentage, e.g. 20 = 20%.</summary>
    public double FeePercent { get; set; }

    public bool IsActive { get; set; } = true;

    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Profit-fee deduction log: tracks withdrawals made from accounts
/// based on their trading profit over a custom date range.
/// </summary>
public class ProfitFeeDeduction
{
    public long Id { get; set; }

    /// <summary>MT5 login from which fee was deducted.</summary>
    public ulong Login { get; set; }

    /// <summary>Account holder name at the time of deduction.</summary>
    public string Name { get; set; } = "";

    /// <summary>MT5 group at the time of deduction.</summary>
    public string Group { get; set; } = "";

    /// <summary>Trading profit in the measured period that the fee was based on.</summary>
    public double TradingProfit { get; set; }

    /// <summary>Fee percentage applied.</summary>
    public double FeePercent { get; set; }

    /// <summary>Actual amount deducted (withdrawn).</summary>
    public double FeeAmount { get; set; }

    /// <summary>Start of the measurement period.</summary>
    public DateTime PeriodFrom { get; set; }

    /// <summary>End of the measurement period.</summary>
    public DateTime PeriodTo { get; set; }

    /// <summary>MT5 deal ID of the withdrawal.</summary>
    public ulong DealId { get; set; }

    /// <summary>Comment written to the MT5 deal.</summary>
    public string Comment { get; set; } = "";

    /// <summary>"ok", "failed", or "reversed".</summary>
    public string Status { get; set; } = "ok";

    /// <summary>Error details if failed.</summary>
    public string? Notes { get; set; }

    /// <summary>MT5 deal ID of the reversal deposit (populated when status = "reversed").</summary>
    public ulong? ReversalDealId { get; set; }

    /// <summary>UTC timestamp when this deduction was reversed.</summary>
    public DateTime? ReversedAt { get; set; }

    public DateTime DeductedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Audit log for all balance operations performed via the API:
/// deposit, withdraw, credit, credit_remove, bonus, correction, transfer.
/// Complements MT5's own deal history with an app-side searchable record.
/// </summary>
public class BalanceOpLog
{
    public long Id { get; set; }

    /// <summary>Primary MT5 account affected.</summary>
    public ulong Login { get; set; }

    /// <summary>deposit | withdraw | credit | credit_remove | bonus | correction | transfer_out | transfer_in</summary>
    public string OperationType { get; set; } = "";

    /// <summary>Absolute amount (always positive).</summary>
    public double Amount { get; set; }

    /// <summary>MT5 deal ID returned by the server (0 if the operation failed).</summary>
    public ulong DealId { get; set; }

    /// <summary>MT5 deal comment / reason.</summary>
    public string? Comment { get; set; }

    /// <summary>Source login for transfers.</summary>
    public string? FromLoginRef { get; set; }

    /// <summary>Destination login for transfers.</summary>
    public string? ToLoginRef { get; set; }

    /// <summary>"ok" or "failed".</summary>
    public string Status { get; set; } = "ok";

    /// <summary>Error message when Status = "failed".</summary>
    public string? ErrorMessage { get; set; }

    /// <summary>Caller IP address.</summary>
    public string? IpAddress { get; set; }

    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Admin-level fee config: defines which company/admin MT5 account receives
/// the fee when admin withdraws profit from a master.
/// </summary>
public class AdminFeeConfig
{
    public int Id { get; set; }

    /// <summary>Master trader login whose earnings are subject to admin fee.</summary>
    public ulong MasterLogin { get; set; }

    /// <summary>Company / admin MT5 account that receives the withdrawn funds.</summary>
    public ulong AdminAccountLogin { get; set; }

    public bool IsActive { get; set; } = true;
    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Audit log for admin-level fee collections (Layer 2: master → admin/company).
/// Tracks every settlement where admin withdraws a percentage of the master's
/// accumulated performance-fee earnings.
/// </summary>
public class AdminFeeLog
{
    public long Id { get; set; }

    /// <summary>Master trader login from whom funds were withdrawn.</summary>
    public ulong MasterLogin { get; set; }

    /// <summary>Company/admin MT5 account that received the funds.</summary>
    public ulong AdminAccountLogin { get; set; }

    /// <summary>Fee percentage used (50 or 100).</summary>
    public double FeePercent { get; set; }

    /// <summary>Total performance-fee earnings the master accumulated in the period.</summary>
    public double MasterAccumulatedProfit { get; set; }

    /// <summary>Actual amount withdrawn from master (= AccumulatedProfit * FeePercent / 100).</summary>
    public double FeeAmount { get; set; }

    /// <summary>Start of the measurement period (end of last admin settle, or earliest fee log).</summary>
    public DateTime PeriodStart { get; set; }

    /// <summary>End of the measurement period (settlement time).</summary>
    public DateTime PeriodEnd { get; set; }

    /// <summary>MT5 deal ID of withdrawal from master account.</summary>
    public ulong MasterWithdrawDealId { get; set; }

    /// <summary>MT5 deal ID of deposit to admin/company account.</summary>
    public ulong AdminDepositDealId { get; set; }

    /// <summary>"ok", "failed", "preview" (dry run).</summary>
    public string Status { get; set; } = "ok";

    public string? Notes { get; set; }
    public DateTime ProcessedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// Instant (per-trade) fee log: records every fee deducted from a follower and
/// credited to the master immediately when a copied trade closes in profit.
/// </summary>
public class InstantFeeLog
{
    public long Id { get; set; }

    /// <summary>Master trader who received the credit.</summary>
    public ulong MasterLogin { get; set; }

    /// <summary>Follower (slave) from whom the fee was deducted.</summary>
    public ulong FollowerLogin { get; set; }

    /// <summary>Fee percentage configured on the subscription (e.g. 10 = 10%).</summary>
    public double FeePercent { get; set; }

    /// <summary>Follower MT5 position ticket that was closed.</summary>
    public ulong FollowerTicket { get; set; }

    public string Symbol { get; set; } = "";

    /// <summary>Follower's realised profit on this trade (Profit + Swap).</summary>
    public double CloseProfit { get; set; }

    /// <summary>Amount deducted from follower and deposited to master (CloseProfit × FeePercent / 100).</summary>
    public double FeeAmount { get; set; }

    /// <summary>MT5 deal ID of the withdrawal from the follower account.</summary>
    public ulong FollowerWithdrawDealId { get; set; }

    /// <summary>MT5 deal ID of the deposit to the master account.</summary>
    public ulong MasterDepositDealId { get; set; }

    /// <summary>"ok", "failed".</summary>
    public string Status { get; set; } = "ok";

    public string? Notes { get; set; }
    public DateTime ProcessedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// CRM-side record of an MT5 account that has been "archived" (disabled + flagged).
/// MT5 itself has no archive concept — archiving sets the account's rights to
/// disabled/read-only and records the action here so it can be reversed.
/// </summary>
public class ArchivedAccount
{
    public long Id { get; set; }
    public ulong Login { get; set; }
    public string Group { get; set; } = "";
    public string? Reason { get; set; }
    public string? ArchivedBy { get; set; }

    /// <summary>Rights bitmask the account had before archiving, so it can be restored.</summary>
    public ulong PreviousRights { get; set; }

    public DateTime ArchivedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>
/// A multi-tenant API customer — issued an API key to access the manager API
/// under a metered plan (basic/pro/trading/enterprise + add-ons).
/// </summary>
public class ApiTenant
{
    public int Id { get; set; }
    public string Name { get; set; } = "";
    public string Email { get; set; } = "";
    public string? Company { get; set; }

    /// <summary>SHA-256 hash of the raw API key (the raw key is never stored).</summary>
    public string ApiKeyHash { get; set; } = "";

    /// <summary>"basic" | "pro" | "trading" | "enterprise", optionally combined with "+copytrade" / "+risk".</summary>
    public string PlanId { get; set; } = "basic";

    /// <summary>"active" | "suspended" | "cancelled".</summary>
    public string Status { get; set; } = "active";

    /// <summary>JSON array of extra allowed endpoint patterns, e.g. ["GET /api/leaderboard"].</summary>
    public string? CustomAllowedEndpoints { get; set; }

    /// <summary>JSON array of denied endpoint patterns.</summary>
    public string? BlockedEndpoints { get; set; }

    /// <summary>JSON array of MT5 group name patterns this tenant is restricted to.</summary>
    public string? AllowedGroups { get; set; }

    /// <summary>-1 = unlimited.</summary>
    public int MonthlyLimit { get; set; }
    public int CallsThisMonth { get; set; }
    public decimal PriceUsd { get; set; }

    public string? Mt5Server { get; set; }
    public ulong? Mt5Login { get; set; }
    public string? Notes { get; set; }

    /// <summary>JSON array of allowed IPs/CIDRs. Null = allow all.</summary>
    public string? AllowedIPs { get; set; }
    public int RateLimitPerMinute { get; set; }

    public DateTime? ExpiresAt { get; set; }
    public DateTime BillingCycleStart { get; set; } = DateTime.UtcNow;
    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
    public DateTime UpdatedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>Per-call usage log for a tenant, used for billing and analytics.</summary>
public class ApiUsageLog
{
    public long Id { get; set; }
    public int TenantId { get; set; }
    public string Endpoint { get; set; } = "";
    public string Method { get; set; } = "";
    public int StatusCode { get; set; }
    public int DurationMs { get; set; }
    public string? IpAddress { get; set; }
    public DateTime CalledAt { get; set; } = DateTime.UtcNow;
}

/// <summary>A registered webhook endpoint for a tenant, subscribed to one or more event types.</summary>
public class WebhookConfig
{
    public int Id { get; set; }
    public int TenantId { get; set; }
    public string Url { get; set; } = "";

    /// <summary>JSON array of subscribed event type strings (or ["*"] for all).</summary>
    public string Events { get; set; } = "[]";

    /// <summary>HMAC-SHA256 signing secret, sent as X-Webhook-Signature header.</summary>
    public string? Secret { get; set; }
    public bool IsActive { get; set; } = true;
    public int MaxRetries { get; set; } = 3;
    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
    public DateTime? UpdatedAt { get; set; }
}

/// <summary>A single webhook delivery attempt (queued/retried by WebhookDeliveryService).</summary>
public class WebhookDelivery
{
    public int Id { get; set; }
    public int WebhookId { get; set; }
    public string EventType { get; set; } = "";
    public string Payload { get; set; } = "";

    /// <summary>"pending" | "delivered" | "abandoned".</summary>
    public string Status { get; set; } = "pending";
    public int Attempts { get; set; }
    public int? LastStatusCode { get; set; }
    public string? LastError { get; set; }
    public DateTime? NextRetryAt { get; set; }
    public DateTime CreatedAt { get; set; } = DateTime.UtcNow;
    public DateTime? DeliveredAt { get; set; }
}

/// <summary>Introducing-broker rebate configuration.</summary>
public class IbConfig
{
    public int Id { get; set; }
    public ulong IbLogin { get; set; }
    public string? IbName { get; set; }

    /// <summary>Rebate amount paid per traded lot.</summary>
    public double RebatePerLot { get; set; }

    /// <summary>Optional MT5 group restriction for rebate-eligible clients.</summary>
    public string? RestrictToGroup { get; set; }
    public string? Notes { get; set; }
    public bool IsActive { get; set; } = true;
}

/// <summary>Links a client account to the IB that referred them, for rebate attribution.</summary>
public class IbClientLink
{
    public int Id { get; set; }
    public ulong IbLogin { get; set; }
    public ulong ClientLogin { get; set; }
    public DateTime LinkedAt { get; set; } = DateTime.UtcNow;
}

/// <summary>Record of a rebate payment made to an IB based on a client's traded volume.</summary>
public class IbRebateLog
{
    public long Id { get; set; }
    public ulong IbLogin { get; set; }
    public ulong ClientLogin { get; set; }
    public string Symbol { get; set; } = "";
    public double Volume { get; set; }
    public double RebatePerLot { get; set; }
    public double RebateAmount { get; set; }
    public string? Comment { get; set; }
    public ulong? DealId { get; set; }

    /// <summary>"ok" | "failed".</summary>
    public string Status { get; set; } = "ok";
    public string? ErrorMessage { get; set; }
    public DateTime PaidAt { get; set; } = DateTime.UtcNow;
}