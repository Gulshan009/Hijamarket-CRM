using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Middleware;
using MT5WebAPI.Services;

var builder = WebApplication.CreateBuilder(args);

// Persisted MT5 connection override (written by Settings → Override MT5 Credentials
// when "persist" is checked). Added last so it outranks appsettings.json and env vars —
// admins setting an explicit override expect it to survive a service restart.
// Gitignored; never committed (see HealthController.Reconnect).
builder.Configuration.AddJsonFile("mt5-override.json", optional: true, reloadOnChange: true);

// ═══════════════════════════════════════════════════════════
// SERVICES
// ═══════════════════════════════════════════════════════════

builder.Services.AddControllers(options =>
{
    // Record every mutating API call (POST/PUT/PATCH/DELETE) in ApiActivityLogs
    options.Filters.Add<MT5WebAPI.Middleware.ApiActivityLogFilter>();
})
.AddJsonOptions(o =>
{
    // Force camelCase on all model serialization (id, login, feeAmount, etc.)
    o.JsonSerializerOptions.PropertyNamingPolicy = System.Text.Json.JsonNamingPolicy.CamelCase;
    o.JsonSerializerOptions.DictionaryKeyPolicy  = System.Text.Json.JsonNamingPolicy.CamelCase;
});
builder.Services.AddEndpointsApiExplorer();

// Response compression (gzip + brotli) — cuts JSON payload size ~70%
builder.Services.AddResponseCompression(opts =>
{
    opts.EnableForHttps = true;
    opts.Providers.Add<Microsoft.AspNetCore.ResponseCompression.GzipCompressionProvider>();
    opts.Providers.Add<Microsoft.AspNetCore.ResponseCompression.BrotliCompressionProvider>();
});
builder.Services.Configure<Microsoft.AspNetCore.ResponseCompression.GzipCompressionProviderOptions>(o =>
    o.Level = System.IO.Compression.CompressionLevel.Fastest);
builder.Services.Configure<Microsoft.AspNetCore.ResponseCompression.BrotliCompressionProviderOptions>(o =>
    o.Level = System.IO.Compression.CompressionLevel.Fastest);
builder.Services.AddSwaggerGen(c =>
{
    c.SwaggerDoc("v1", new() { Title = "MT5 Web API", Version = "v1", Description = "MetaTrader 5 Manager API — Account, Trading, Copy Trading, Reporting" });
});

// CORS — restrict to configured AllowedOrigins (appsettings.json). Falls back
// to allowing any origin only in Development when none are configured.
var allowedOrigins = builder.Configuration.GetSection("AllowedOrigins").Get<string[]>() ?? Array.Empty<string>();
builder.Services.AddCors(options =>
{
    options.AddPolicy("AllowAll", policy =>
    {
        if (allowedOrigins.Length > 0)
        {
            policy.WithOrigins(allowedOrigins)
                  .AllowAnyMethod()
                  .AllowAnyHeader();
        }
        else if (builder.Environment.IsDevelopment())
        {
            policy.AllowAnyOrigin()
                  .AllowAnyMethod()
                  .AllowAnyHeader();
        }
    });
});

// SQLite (local cache)
builder.Services.AddDbContext<AppDbContext>(options =>
    options.UseSqlite(builder.Configuration.GetConnectionString("DefaultConnection")));

// SQLite (MAMM local database — replaces remote MAMM_TcopierTwo SQL Server)
builder.Services.AddDbContext<MT5WebAPI.Data.MAMMDbContext>(options =>
    options.UseSqlite(builder.Configuration.GetConnectionString("MAMMConnection")));

// MT5 Manager — singleton (single connection to MT5 server)
builder.Services.AddSingleton<MT5ManagerService>(sp =>
{
    var logger = sp.GetRequiredService<ILogger<MT5ManagerService>>();
    var config = builder.Configuration.GetSection("MT5");

    var mt5 = new MT5ManagerService(logger);
    mt5.Initialize();

    var server = config["Server"] ?? throw new Exception("MT5:Server not configured");
    var login = ulong.Parse(config["Login"] ?? throw new Exception("MT5:Login not configured"));
    var password = config["Password"] ?? throw new Exception("MT5:Password not configured");

    try
    {
        mt5.Connect(server, login, password);
        logger.LogInformation("MT5 API connected to server (login {Login})", login);
    }
    catch (Exception ex)
    {
        logger.LogWarning(ex, "MT5 connection failed. API will start without MT5 connection. Use PUT /api/health/reconnect to retry.");
    }

    return mt5;
});

// Copy Trading background service
builder.Services.AddSingleton<CopyTradingService>();
builder.Services.AddHostedService(sp => sp.GetRequiredService<CopyTradingService>());

// Performance Fee background service
builder.Services.AddSingleton<PerformanceFeeService>();
builder.Services.AddHostedService(sp => sp.GetRequiredService<PerformanceFeeService>());

// MT5 auto-reconnect watchdog (pings every 30s, reconnects on failure)
builder.Services.AddHostedService<MT5ReconnectService>();

// Multi-Broker support
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.IBrokerRegistry, MT5WebAPI.Services.Brokers.BrokerRegistry>();
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.MT5BrokerProvider>();
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.MT4BrokerProvider>();
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.InteractiveBrokerProvider>();
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.OandaBrokerProvider>();
builder.Services.AddScoped<MT5WebAPI.Services.Brokers.AlpacaBrokerProvider>();

// Webhook delivery background service
builder.Services.AddHttpClient("webhook");
builder.Services.AddHostedService<WebhookDeliveryService>();

// ═══════════════════════════════════════════════════════════
// APP
// ═══════════════════════════════════════════════════════════

var app = builder.Build();

// Auto-create/migrate SQLite databases
using (var scope = app.Services.CreateScope())
{
    // MAMM local database (profiles, masters, investors, sessions)
    var mammDb = scope.ServiceProvider.GetRequiredService<MT5WebAPI.Data.MAMMDbContext>();
    mammDb.Database.EnsureCreated();

    var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();
    db.Database.EnsureCreated();

    // Ensure new tables added after initial schema creation exist
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS PerformanceFeeConfigs (
            Id            INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin   INTEGER NOT NULL,
            FollowerLogin INTEGER NOT NULL,
            FeePercent    REAL    NOT NULL,
            Schedule      TEXT    NOT NULL DEFAULT 'monthly',
            ScheduleHour  INTEGER NOT NULL DEFAULT 0,
            ScheduleDay   INTEGER NOT NULL DEFAULT 1,
            IsActive      INTEGER NOT NULL DEFAULT 1,
            LastProcessedAt TEXT  NULL,
            CreatedAt     TEXT    NOT NULL DEFAULT (datetime('now')),
            UNIQUE(MasterLogin, FollowerLogin)
        )");

    // Enable WAL mode for faster concurrent reads (no reader/writer blocking)
    db.Database.ExecuteSqlRaw("PRAGMA journal_mode=WAL;");
    db.Database.ExecuteSqlRaw("PRAGMA synchronous=NORMAL;");
    db.Database.ExecuteSqlRaw("PRAGMA cache_size=-8000;"); // 8 MB page cache
    db.Database.ExecuteSqlRaw("PRAGMA temp_store=MEMORY;");

    // Indexes for the hot query paths
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_pflogs_master_processed ON PerformanceFeeLogs(MasterLogin, ProcessedAt DESC);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_pflogs_status ON PerformanceFeeLogs(Status);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_copymaps_master_closed ON CopyTradeTicketMaps(MasterLogin, IsClosed) WHERE IsClosed = 1;");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS PerformanceFeeLogs (
            Id             INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin    INTEGER NOT NULL,
            FollowerLogin  INTEGER NOT NULL,
            FeePercent     REAL    NOT NULL,
            FollowerProfit REAL    NOT NULL,
            FeeAmount      REAL    NOT NULL,
            PeriodStart    TEXT    NOT NULL,
            PeriodEnd      TEXT    NOT NULL,
            MasterDealId   INTEGER NOT NULL DEFAULT 0,
            FollowerDealId INTEGER NOT NULL DEFAULT 0,
            Status         TEXT    NOT NULL DEFAULT 'ok',
            Notes          TEXT    NULL,
            ProcessedAt    TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

    // Safely add FollowerDealId column to existing databases
    try { db.Database.ExecuteSqlRaw("ALTER TABLE PerformanceFeeLogs ADD COLUMN FollowerDealId INTEGER NOT NULL DEFAULT 0"); }
    catch { /* column already exists */ }

    // Group-based fee configs: one rule per master+MT5Group combination
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS PerformanceFeeGroupConfigs (
            Id          INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin INTEGER NOT NULL,
            Mt5Group    TEXT    NOT NULL,
            FeePercent  REAL    NOT NULL,
            IsActive    INTEGER NOT NULL DEFAULT 1,
            CreatedAt   TEXT    NOT NULL DEFAULT (datetime('now')),
            UNIQUE(MasterLogin, Mt5Group)
        )");

    // ── Layer 2: Admin Fee tables & columns ────────────────────────────────
    // AdminFeePercent on each follower subscription (50 or 100)
    try { db.Database.ExecuteSqlRaw("ALTER TABLE CopyTradeConfigs ADD COLUMN AdminFeePercent INTEGER NOT NULL DEFAULT 50"); }
    catch { /* column already exists */ }

    // Admin-fee config: which company account receives fees per master
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS AdminFeeConfigs (
            Id                INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin       INTEGER NOT NULL UNIQUE,
            AdminAccountLogin INTEGER NOT NULL,
            IsActive          INTEGER NOT NULL DEFAULT 1,
            CreatedAt         TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

    // Admin-fee settlement log
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS AdminFeeLogs (
            Id                       INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin              INTEGER NOT NULL,
            AdminAccountLogin        INTEGER NOT NULL,
            FeePercent               REAL    NOT NULL,
            MasterAccumulatedProfit  REAL    NOT NULL,
            FeeAmount                REAL    NOT NULL,
            PeriodStart              TEXT    NOT NULL,
            PeriodEnd                TEXT    NOT NULL,
            MasterWithdrawDealId     INTEGER NOT NULL DEFAULT 0,
            AdminDepositDealId       INTEGER NOT NULL DEFAULT 0,
            Status                   TEXT    NOT NULL DEFAULT 'ok',
            Notes                    TEXT    NULL,
            ProcessedAt              TEXT    NOT NULL DEFAULT (datetime('now'))
        )");

    // ── Profit Fee deduction log ────────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS ProfitFeeDeductions (
            Id             INTEGER PRIMARY KEY AUTOINCREMENT,
            Login          INTEGER NOT NULL,
            Name           TEXT    NOT NULL DEFAULT '',
            [Group]        TEXT    NOT NULL DEFAULT '',
            TradingProfit  REAL    NOT NULL DEFAULT 0,
            FeePercent     REAL    NOT NULL DEFAULT 0,
            FeeAmount      REAL    NOT NULL DEFAULT 0,
            PeriodFrom     TEXT    NOT NULL,
            PeriodTo       TEXT    NOT NULL,
            DealId         INTEGER NOT NULL DEFAULT 0,
            Comment        TEXT    NOT NULL DEFAULT '',
            Status         TEXT    NOT NULL DEFAULT 'ok',
            Notes          TEXT    NULL,
            DeductedAt     TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_pfd_login ON ProfitFeeDeductions(Login);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_pfd_group ON ProfitFeeDeductions([Group]);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_pfd_deducted ON ProfitFeeDeductions(DeductedAt DESC);");

    // ── Balance operation audit log ─────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS BalanceOpLogs (
            Id            INTEGER PRIMARY KEY AUTOINCREMENT,
            Login         INTEGER NOT NULL,
            OperationType TEXT    NOT NULL DEFAULT '',
            Amount        REAL    NOT NULL DEFAULT 0,
            DealId        INTEGER NOT NULL DEFAULT 0,
            Comment       TEXT    NULL,
            FromLoginRef  TEXT    NULL,
            ToLoginRef    TEXT    NULL,
            Status        TEXT    NOT NULL DEFAULT 'ok',
            ErrorMessage  TEXT    NULL,
            IpAddress     TEXT    NULL,
            CreatedAt     TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ballog_login   ON BalanceOpLogs(Login);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ballog_optype  ON BalanceOpLogs(OperationType);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ballog_created ON BalanceOpLogs(CreatedAt DESC);");

    // Reversal columns (added after initial release — safe on existing DBs)
    try { db.Database.ExecuteSqlRaw("ALTER TABLE ProfitFeeDeductions ADD COLUMN ReversalDealId INTEGER NULL"); }
    catch { /* already exists */ }
    try { db.Database.ExecuteSqlRaw("ALTER TABLE ProfitFeeDeductions ADD COLUMN ReversedAt TEXT NULL"); }
    catch { /* already exists */ }

    // ── Instant Fee (per-trade settlement) ────────────────────────────────
    // InstantFeePercent column on each subscription (0 = disabled)
    try { db.Database.ExecuteSqlRaw("ALTER TABLE CopyTradeConfigs ADD COLUMN InstantFeePercent REAL NOT NULL DEFAULT 0"); }
    catch { /* already exists */ }

    // Per-trade fee audit log
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS InstantFeeLogs (
            Id                       INTEGER PRIMARY KEY AUTOINCREMENT,
            MasterLogin              INTEGER NOT NULL,
            FollowerLogin            INTEGER NOT NULL,
            FeePercent               REAL    NOT NULL,
            FollowerTicket           INTEGER NOT NULL DEFAULT 0,
            Symbol                   TEXT    NOT NULL DEFAULT '',
            CloseProfit              REAL    NOT NULL DEFAULT 0,
            FeeAmount                REAL    NOT NULL DEFAULT 0,
            FollowerWithdrawDealId   INTEGER NOT NULL DEFAULT 0,
            MasterDepositDealId      INTEGER NOT NULL DEFAULT 0,
            Status                   TEXT    NOT NULL DEFAULT 'ok',
            Notes                    TEXT    NULL,
            ProcessedAt              TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_iflog_master   ON InstantFeeLogs(MasterLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_iflog_follower ON InstantFeeLogs(FollowerLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_iflog_time     ON InstantFeeLogs(ProcessedAt DESC);");

    // ── Account archive/cleanup ───────────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS ArchivedAccounts (
            Id             INTEGER PRIMARY KEY AUTOINCREMENT,
            Login          INTEGER NOT NULL UNIQUE,
            [Group]        TEXT    NOT NULL DEFAULT '',
            Reason         TEXT    NULL,
            ArchivedBy     TEXT    NULL,
            PreviousRights INTEGER NOT NULL DEFAULT 0,
            ArchivedAt     TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_archived_login ON ArchivedAccounts(Login);");

    // ── Multi-Broker Copy Trading ────────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS MultiBrokerSubscriptions (
            Id                          INTEGER PRIMARY KEY AUTOINCREMENT,
            UserId                      INTEGER NOT NULL,
            MasterBrokerId              TEXT    NOT NULL,
            MasterLogin                 TEXT    NOT NULL,
            MasterPasswordEncrypted     TEXT    NOT NULL,
            MasterServer                TEXT    NULL,
            MasterPort                  INTEGER NULL,
            FollowerBrokerId            TEXT    NOT NULL,
            FollowerLogin               TEXT    NOT NULL,
            FollowerPasswordEncrypted   TEXT    NOT NULL,
            FollowerServer              TEXT    NULL,
            FollowerPort                INTEGER NULL,
            SubscriptionName            TEXT    NULL,
            SymbolMappingJson           TEXT    NULL,
            ParametersJson              TEXT    NOT NULL DEFAULT '{{}}',
            IsActive                    INTEGER NOT NULL DEFAULT 1,
            CreatedAt                   TEXT    NOT NULL DEFAULT (datetime('now')),
            UpdatedAt                   TEXT    NOT NULL DEFAULT (datetime('now')),
            LastCopyTime                TEXT    NULL,
            TotalTradesCopied           INTEGER NOT NULL DEFAULT 0,
            TotalTradesFailed           INTEGER NOT NULL DEFAULT 0,
            LastErrorMessage            TEXT    NULL,
            LastErrorTime               TEXT    NULL
        )");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS CrossBrokerTradeEvents (
            Id                  INTEGER PRIMARY KEY AUTOINCREMENT,
            SubscriptionId      INTEGER NOT NULL,
            MasterBrokerId      TEXT    NOT NULL,
            MasterLogin         TEXT    NOT NULL,
            MasterTicket        INTEGER NOT NULL,
            FollowerBrokerId    TEXT    NOT NULL,
            FollowerLogin       TEXT    NOT NULL,
            FollowerTicket      INTEGER NULL,
            Symbol              TEXT    NOT NULL,
            Action              TEXT    NOT NULL,
            OriginalVolume      REAL    NOT NULL,
            CopiedVolume        REAL    NOT NULL,
            PriceOpen           REAL    NOT NULL,
            PriceSL             REAL    NULL,
            PriceTP             REAL    NULL,
            Success             INTEGER NOT NULL DEFAULT 1,
            ErrorMessage        TEXT    NULL,
            EventTime           TEXT    NOT NULL DEFAULT (datetime('now')),
            EventType           TEXT    NOT NULL,
            FOREIGN KEY(SubscriptionId) REFERENCES MultiBrokerSubscriptions(Id)
        )");

    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_mbs_user       ON MultiBrokerSubscriptions(UserId);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_mbs_active     ON MultiBrokerSubscriptions(IsActive) WHERE IsActive = 1;");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_mbs_master     ON MultiBrokerSubscriptions(MasterBrokerId, MasterLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_cte_sub        ON CrossBrokerTradeEvents(SubscriptionId);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_cte_time       ON CrossBrokerTradeEvents(EventTime DESC);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_cte_success    ON CrossBrokerTradeEvents(Success);");

    // ── Multi-Tenant API ─────────────────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS ApiTenants (
            Id                       INTEGER PRIMARY KEY AUTOINCREMENT,
            Name                     TEXT    NOT NULL,
            Email                    TEXT    NOT NULL,
            Company                  TEXT    NULL,
            ApiKeyHash               TEXT    NOT NULL,
            PlanId                   TEXT    NOT NULL DEFAULT 'basic',
            Status                   TEXT    NOT NULL DEFAULT 'active',
            CustomAllowedEndpoints   TEXT    NULL,
            BlockedEndpoints         TEXT    NULL,
            AllowedGroups            TEXT    NULL,
            MonthlyLimit             INTEGER NOT NULL DEFAULT 0,
            CallsThisMonth           INTEGER NOT NULL DEFAULT 0,
            PriceUsd                 REAL    NOT NULL DEFAULT 0,
            Mt5Server                TEXT    NULL,
            Mt5Login                 INTEGER NULL,
            Notes                    TEXT    NULL,
            AllowedIPs               TEXT    NULL,
            RateLimitPerMinute       INTEGER NOT NULL DEFAULT 60,
            ExpiresAt                TEXT    NULL,
            BillingCycleStart        TEXT    NOT NULL DEFAULT (datetime('now')),
            CreatedAt                TEXT    NOT NULL DEFAULT (datetime('now')),
            UpdatedAt                TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE UNIQUE INDEX IF NOT EXISTS idx_apitenants_email   ON ApiTenants(Email);");
    db.Database.ExecuteSqlRaw("CREATE UNIQUE INDEX IF NOT EXISTS idx_apitenants_apikey  ON ApiTenants(ApiKeyHash);");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS ApiUsageLogs (
            Id          INTEGER PRIMARY KEY AUTOINCREMENT,
            TenantId    INTEGER NOT NULL,
            Endpoint    TEXT    NOT NULL,
            Method      TEXT    NOT NULL,
            StatusCode  INTEGER NOT NULL,
            DurationMs  INTEGER NOT NULL,
            IpAddress   TEXT    NULL,
            CalledAt    TEXT    NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY(TenantId) REFERENCES ApiTenants(Id)
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_apiusage_tenant ON ApiUsageLogs(TenantId);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_apiusage_called ON ApiUsageLogs(CalledAt DESC);");

    // ── Webhooks ──────────────────────────────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS WebhookConfigs (
            Id          INTEGER PRIMARY KEY AUTOINCREMENT,
            TenantId    INTEGER NOT NULL,
            Url         TEXT    NOT NULL,
            Events      TEXT    NOT NULL DEFAULT '[]',
            Secret      TEXT    NULL,
            IsActive    INTEGER NOT NULL DEFAULT 1,
            MaxRetries  INTEGER NOT NULL DEFAULT 3,
            CreatedAt   TEXT    NOT NULL DEFAULT (datetime('now')),
            UpdatedAt   TEXT    NULL,
            FOREIGN KEY(TenantId) REFERENCES ApiTenants(Id)
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_webhookcfg_tenant ON WebhookConfigs(TenantId);");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS WebhookDeliveries (
            Id              INTEGER PRIMARY KEY AUTOINCREMENT,
            WebhookId       INTEGER NOT NULL,
            EventType       TEXT    NOT NULL,
            Payload         TEXT    NOT NULL,
            Status          TEXT    NOT NULL DEFAULT 'pending',
            Attempts        INTEGER NOT NULL DEFAULT 0,
            LastStatusCode  INTEGER NULL,
            LastError       TEXT    NULL,
            NextRetryAt     TEXT    NULL,
            CreatedAt       TEXT    NOT NULL DEFAULT (datetime('now')),
            DeliveredAt     TEXT    NULL,
            FOREIGN KEY(WebhookId) REFERENCES WebhookConfigs(Id)
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_webhookdel_webhook ON WebhookDeliveries(WebhookId);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_webhookdel_status  ON WebhookDeliveries(Status);");

    // ── IB (Introducing Broker) Rebates ─────────────────────────────────
    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS IbConfigs (
            Id              INTEGER PRIMARY KEY AUTOINCREMENT,
            IbLogin         INTEGER NOT NULL,
            IbName          TEXT    NULL,
            RebatePerLot    REAL    NOT NULL DEFAULT 0,
            RestrictToGroup TEXT    NULL,
            Notes           TEXT    NULL,
            IsActive        INTEGER NOT NULL DEFAULT 1
        )");
    db.Database.ExecuteSqlRaw("CREATE UNIQUE INDEX IF NOT EXISTS idx_ibconfig_login ON IbConfigs(IbLogin);");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS IbClientLinks (
            Id           INTEGER PRIMARY KEY AUTOINCREMENT,
            IbLogin      INTEGER NOT NULL,
            ClientLogin  INTEGER NOT NULL,
            LinkedAt     TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE UNIQUE INDEX IF NOT EXISTS idx_ibclient_pair ON IbClientLinks(IbLogin, ClientLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ibclient_client ON IbClientLinks(ClientLogin);");

    db.Database.ExecuteSqlRaw(@"
        CREATE TABLE IF NOT EXISTS IbRebateLogs (
            Id            INTEGER PRIMARY KEY AUTOINCREMENT,
            IbLogin       INTEGER NOT NULL,
            ClientLogin   INTEGER NOT NULL,
            Symbol        TEXT    NOT NULL,
            Volume        REAL    NOT NULL,
            RebatePerLot  REAL    NOT NULL,
            RebateAmount  REAL    NOT NULL,
            Comment       TEXT    NULL,
            DealId        INTEGER NULL,
            Status        TEXT    NOT NULL DEFAULT 'ok',
            ErrorMessage  TEXT    NULL,
            PaidAt        TEXT    NOT NULL DEFAULT (datetime('now'))
        )");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ibrebate_ib     ON IbRebateLogs(IbLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ibrebate_client ON IbRebateLogs(ClientLogin);");
    db.Database.ExecuteSqlRaw("CREATE INDEX IF NOT EXISTS idx_ibrebate_paid   ON IbRebateLogs(PaidAt DESC);");
}

if (app.Environment.IsDevelopment())
{
    app.UseDeveloperExceptionPage();

    // Swagger UI — development only (exposes full API surface, kept off production)
    app.UseSwagger();
    app.UseSwaggerUI(c =>
    {
        c.SwaggerEndpoint("/swagger/v1/swagger.json", "MT5 Web API v1");
        c.RoutePrefix = "swagger";  // Swagger at /swagger URL
    });
}
else
{
    // Production: hide error details. No UseHsts/UseHttpsRedirection here — this API
    // only ever binds http://localhost:5199 (see appsettings.json "Urls") and is reached
    // exclusively via the PHP proxy on the same box; there's no HTTPS endpoint to redirect
    // to, so those would just log "Failed to determine the https port" noise on every request.
    app.UseExceptionHandler(errApp =>
    {
        errApp.Run(async context =>
        {
            context.Response.StatusCode = 500;
            context.Response.ContentType = "application/json";
            await context.Response.WriteAsync("{\"error\":\"An internal error occurred.\"}");
        });
    });
}

app.UseResponseCompression();
app.UseCors("AllowAll");
app.UseApiKeyAuth();
app.UseAuthorization();
app.MapControllers();

var startupLogger = app.Services.GetRequiredService<ILogger<Program>>();
startupLogger.LogInformation("MT5 Web API started in {Environment} environment", app.Environment.EnvironmentName);

app.Run();

