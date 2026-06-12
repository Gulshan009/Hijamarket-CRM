using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Manager API tenant management — for your internal CRM/admin backend.
///
/// All endpoints require the X-Admin-Key header (set AdminKey in appsettings.json).
/// This controller lets you create/update/suspend/delete tenants and view usage stats.
///
/// PLAN IDs (single or combined with +):
///   basic | pro | trading | enterprise
///   Add-ons (append with +): copytrade | risk
///   Examples: "pro", "enterprise", "pro+copytrade", "trading+copytrade+risk"
/// </summary>
[ApiController]
[Route("api/tenants")]
public class TenantController : ControllerBase
{
    private readonly AppDbContext _db;
    private readonly IConfiguration _config;
    private readonly ILogger<TenantController> _logger;

    // Plan catalogue — informational, used for validation & responses
    private static readonly Dictionary<string, PlanInfo> _plans = new()
    {
        ["basic"]      = new("Basic",      99m,    5_000, "Account, Position, Deal, Symbol — read-only"),
        ["pro"]        = new("Pro",        299m,   30_000, "Basic + User management, Balance ops, Reports, Order reads"),
        ["trading"]    = new("Trading",    499m,   50_000, "Pro + Order execution, Deal deletion"),
        ["enterprise"] = new("Enterprise", 799m,   -1,     "All endpoints, unlimited calls"),
        ["copytrade"]  = new("Copy Trade Add-on", 199m, 0,  "Copy trading, Performance/Admin/Instant/Profit fees"),
        ["risk"]       = new("Risk Add-on", 149m,  0,      "Robot & scalp risk analysis"),
    };

    public TenantController(AppDbContext db, IConfiguration config, ILogger<TenantController> logger)
    {
        _db     = db;
        _config = config;
        _logger = logger;
    }

    // ── Auth helper ────────────────────────────────────────────────────────────

    private bool IsAdminAuthorized()
    {
        var adminKey = _config["AdminKey"] ?? "";
        if (string.IsNullOrEmpty(adminKey)) return false;
        return Request.Headers.TryGetValue("X-Admin-Key", out var k) && k.ToString() == adminKey;
    }

    private IActionResult Unauthorized401() =>
        StatusCode(401, new { error = "X-Admin-Key header required for this endpoint" });

    // ── Plans catalogue ────────────────────────────────────────────────────────

    /// <summary>List all available plans and their features</summary>
    [HttpGet("plans")]
    public IActionResult GetPlans()
    {
        return Ok(_plans.Select(kv => new
        {
            id           = kv.Key,
            name         = kv.Value.Name,
            priceUsd     = kv.Value.PriceUsd,
            monthlyLimit = kv.Value.MonthlyLimit,
            description  = kv.Value.Description,
        }));
    }

    // ── Tenant CRUD ────────────────────────────────────────────────────────────

    /// <summary>List all tenants (summary)</summary>
    [HttpGet]
    public async Task<IActionResult> List(
        [FromQuery] string? status = null,
        [FromQuery] string? plan   = null,
        [FromQuery] int     limit  = 200)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        var q = _db.ApiTenants.AsNoTracking().AsQueryable();
        if (!string.IsNullOrEmpty(status)) q = q.Where(t => t.Status == status);
        if (!string.IsNullOrEmpty(plan))   q = q.Where(t => t.PlanId == plan);

        var tenants = await q.OrderByDescending(t => t.CreatedAt).Take(limit).ToListAsync();
        return Ok(tenants.Select(t => TenantSummary(t)));
    }

    /// <summary>Get single tenant by ID</summary>
    [HttpGet("{id:int}")]
    public async Task<IActionResult> Get(int id)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();
        var t = await _db.ApiTenants.AsNoTracking().FirstOrDefaultAsync(x => x.Id == id);
        if (t == null) return NotFound(new { error = "Tenant not found" });
        return Ok(TenantDetail(t));
    }

    /// <summary>Create a new tenant — returns the raw API key ONCE (not stored)</summary>
    [HttpPost]
    public async Task<IActionResult> Create([FromBody] CreateTenantRequest req)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        if (string.IsNullOrWhiteSpace(req.Name) || string.IsNullOrWhiteSpace(req.Email))
            return BadRequest(new { error = "Name and Email are required" });

        if (!ValidatePlan(req.PlanId))
            return BadRequest(new { error = $"Invalid PlanId '{req.PlanId}'. Valid: basic, pro, trading, enterprise (+ add-ons: +copytrade, +risk)" });

        if (await _db.ApiTenants.AnyAsync(t => t.Email == req.Email))
            return Conflict(new { error = "A tenant with this email already exists" });

        var rawKey  = GenerateApiKey();
        var keyHash = Sha256(rawKey);
        var limit   = req.MonthlyLimit ?? DefaultLimit(req.PlanId);
        var price   = req.PriceUsd    ?? DefaultPrice(req.PlanId);

        var tenant = new ApiTenant
        {
            Name                   = req.Name.Trim(),
            Email                  = req.Email.Trim().ToLower(),
            Company                = req.Company?.Trim(),
            ApiKeyHash             = keyHash,
            PlanId                 = req.PlanId,
            Status                 = "active",
            CustomAllowedEndpoints = req.CustomAllowedEndpoints,
            BlockedEndpoints       = req.BlockedEndpoints,
            AllowedGroups          = req.AllowedGroups,
            MonthlyLimit           = limit,
            PriceUsd               = price,
            Mt5Server              = req.Mt5Server,
            Mt5Login               = req.Mt5Login,
            Notes                  = req.Notes,
            ExpiresAt              = req.ExpiresAt,
            BillingCycleStart      = DateTime.UtcNow,
            CreatedAt              = DateTime.UtcNow,
            UpdatedAt              = DateTime.UtcNow,
        };

        _db.ApiTenants.Add(tenant);
        await _db.SaveChangesAsync();

        _logger.LogInformation("Tenant created: {Name} ({Email}) plan={Plan}", tenant.Name, tenant.Email, tenant.PlanId);

        return Ok(new
        {
            id       = tenant.Id,
            message  = "Tenant created. Save the apiKey — it will NOT be shown again.",
            apiKey   = rawKey,    // raw key returned only at creation time
            tenant   = TenantDetail(tenant),
        });
    }

    /// <summary>Update tenant settings (does not rotate API key)</summary>
    [HttpPut("{id:int}")]
    public async Task<IActionResult> Update(int id, [FromBody] UpdateTenantRequest req)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        var tenant = await _db.ApiTenants.FindAsync(id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        if (req.PlanId != null && !ValidatePlan(req.PlanId))
            return BadRequest(new { error = $"Invalid PlanId '{req.PlanId}'" });

        if (req.Name    != null) tenant.Name    = req.Name.Trim();
        if (req.Email   != null) tenant.Email   = req.Email.Trim().ToLower();
        if (req.Company != null) tenant.Company = req.Company.Trim();
        if (req.PlanId  != null) tenant.PlanId  = req.PlanId;
        if (req.Status  != null) tenant.Status  = req.Status;
        if (req.MonthlyLimit.HasValue)            tenant.MonthlyLimit           = req.MonthlyLimit.Value;
        if (req.PriceUsd.HasValue)                tenant.PriceUsd               = req.PriceUsd.Value;
        if (req.ExpiresAt.HasValue)               tenant.ExpiresAt              = req.ExpiresAt;
        if (req.CustomAllowedEndpoints != null)   tenant.CustomAllowedEndpoints = req.CustomAllowedEndpoints;
        if (req.BlockedEndpoints       != null)   tenant.BlockedEndpoints       = req.BlockedEndpoints;
        if (req.AllowedGroups          != null)   tenant.AllowedGroups          = req.AllowedGroups;
        if (req.Notes                  != null)   tenant.Notes                  = req.Notes;
        if (req.Mt5Server              != null)   tenant.Mt5Server              = req.Mt5Server;
        if (req.Mt5Login.HasValue)                tenant.Mt5Login               = req.Mt5Login;
        if (req.AllowedIPs             != null)   tenant.AllowedIPs             = req.AllowedIPs;
        if (req.RateLimitPerMinute.HasValue)       tenant.RateLimitPerMinute     = req.RateLimitPerMinute.Value;

        tenant.UpdatedAt = DateTime.UtcNow;
        await _db.SaveChangesAsync();

        return Ok(new { message = "Tenant updated", tenant = TenantDetail(tenant) });
    }

    /// <summary>Suspend or activate a tenant</summary>
    [HttpPost("{id:int}/status")]
    public async Task<IActionResult> SetStatus(int id, [FromBody] SetStatusRequest req)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        var allowed = new[] { "active", "suspended", "cancelled" };
        if (!allowed.Contains(req.Status))
            return BadRequest(new { error = "Status must be: active | suspended | cancelled" });

        var tenant = await _db.ApiTenants.FindAsync(id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        tenant.Status    = req.Status;
        tenant.UpdatedAt = DateTime.UtcNow;
        await _db.SaveChangesAsync();

        return Ok(new { message = $"Tenant status set to {req.Status}", id, status = req.Status });
    }

    /// <summary>Rotate API key — returns new raw key ONCE</summary>
    [HttpPost("{id:int}/rotate-key")]
    public async Task<IActionResult> RotateKey(int id)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        var tenant = await _db.ApiTenants.FindAsync(id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        var rawKey       = GenerateApiKey();
        tenant.ApiKeyHash = Sha256(rawKey);
        tenant.UpdatedAt  = DateTime.UtcNow;
        await _db.SaveChangesAsync();

        _logger.LogInformation("API key rotated for tenant {Id} ({Name})", id, tenant.Name);
        return Ok(new { message = "API key rotated. Save the new apiKey — it will NOT be shown again.", apiKey = rawKey });
    }

    /// <summary>Reset monthly call counter</summary>
    [HttpPost("{id:int}/reset-usage")]
    public async Task<IActionResult> ResetUsage(int id)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();
        var tenant = await _db.ApiTenants.FindAsync(id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        tenant.CallsThisMonth   = 0;
        tenant.BillingCycleStart = DateTime.UtcNow;
        tenant.UpdatedAt         = DateTime.UtcNow;
        await _db.SaveChangesAsync();

        return Ok(new { message = "Usage counter reset", id });
    }

    /// <summary>Delete tenant (irreversible)</summary>
    [HttpDelete("{id:int}")]
    public async Task<IActionResult> Delete(int id)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();
        var tenant = await _db.ApiTenants.FindAsync(id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        _db.ApiTenants.Remove(tenant);
        await _db.SaveChangesAsync();

        _logger.LogInformation("Tenant deleted: {Id} ({Name})", id, tenant.Name);
        return Ok(new { message = "Tenant deleted", id });
    }

    // ── Usage & stats ──────────────────────────────────────────────────────────

    /// <summary>Get usage stats for a tenant</summary>
    [HttpGet("{id:int}/usage")]
    public async Task<IActionResult> Usage(int id,
        [FromQuery] string? from  = null,
        [FromQuery] string? to    = null,
        [FromQuery] int     limit = 500)
    {
        if (!IsAdminAuthorized()) return Unauthorized401();
        var tenant = await _db.ApiTenants.AsNoTracking().FirstOrDefaultAsync(t => t.Id == id);
        if (tenant == null) return NotFound(new { error = "Tenant not found" });

        var q = _db.ApiUsageLogs.AsNoTracking().Where(l => l.TenantId == id);

        if (DateTime.TryParse(from, out var fd)) q = q.Where(l => l.CalledAt >= fd);
        if (DateTime.TryParse(to,   out var td)) q = q.Where(l => l.CalledAt <= td.AddDays(1));

        var logs = await q.OrderByDescending(l => l.CalledAt).Take(limit).ToListAsync();

        var byEndpoint = logs
            .GroupBy(l => $"{l.Method} {l.Endpoint}")
            .Select(g => new { endpoint = g.Key, calls = g.Count(), avgMs = (int)g.Average(l => l.DurationMs) })
            .OrderByDescending(x => x.calls)
            .Take(20)
            .ToList();

        var byDay = logs
            .GroupBy(l => l.CalledAt.Date)
            .Select(g => new { date = g.Key.ToString("yyyy-MM-dd"), calls = g.Count() })
            .OrderBy(x => x.date)
            .ToList();

        return Ok(new
        {
            tenantId     = id,
            tenantName   = tenant.Name,
            plan         = tenant.PlanId,
            callsThisMonth = tenant.CallsThisMonth,
            monthlyLimit = tenant.MonthlyLimit,
            usagePct     = tenant.MonthlyLimit > 0
                ? Math.Round((double)tenant.CallsThisMonth / tenant.MonthlyLimit * 100, 1)
                : 0,
            totalLogged  = logs.Count,
            byEndpoint,
            byDay,
            recentLogs   = logs.Take(100).Select(l => new
            {
                l.CalledAt,
                l.Method,
                l.Endpoint,
                l.StatusCode,
                l.DurationMs,
                l.IpAddress,
            }),
        });
    }

    /// <summary>Global usage summary across all tenants</summary>
    [HttpGet("usage/summary")]
    public async Task<IActionResult> GlobalUsage()
    {
        if (!IsAdminAuthorized()) return Unauthorized401();

        var tenants = await _db.ApiTenants.AsNoTracking().ToListAsync();
        var today   = DateTime.UtcNow.Date;
        var todayLogs = await _db.ApiUsageLogs
            .AsNoTracking()
            .Where(l => l.CalledAt >= today)
            .ToListAsync();

        return Ok(new
        {
            totalTenants    = tenants.Count,
            activeTenants   = tenants.Count(t => t.Status == "active"),
            suspendedTenants= tenants.Count(t => t.Status == "suspended"),
            callsToday      = todayLogs.Count,
            totalCallsThisMonth = tenants.Sum(t => t.CallsThisMonth),
            monthlyRevenue  = tenants.Where(t => t.Status == "active").Sum(t => t.PriceUsd),
            tenants = tenants.Select(t => new
            {
                t.Id, t.Name, t.Email, t.PlanId, t.Status,
                t.CallsThisMonth, t.MonthlyLimit, t.PriceUsd, t.ExpiresAt,
            }),
        });
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    private static string GenerateApiKey()
    {
        var bytes = RandomNumberGenerator.GetBytes(32);
        return "mapi_" + Convert.ToBase64String(bytes)
            .Replace("+", "")
            .Replace("/", "")
            .Replace("=", "")[..43];
    }

    private static string Sha256(string input)
    {
        var bytes = SHA256.HashData(Encoding.UTF8.GetBytes(input));
        return Convert.ToHexString(bytes).ToLowerInvariant();
    }

    private static bool ValidatePlan(string planId)
    {
        var parts = planId.Split('+', StringSplitOptions.RemoveEmptyEntries);
        return parts.Length > 0 && parts.All(p => _plans.ContainsKey(p.Trim().ToLowerInvariant()));
    }

    private static int DefaultLimit(string planId)
    {
        var base_ = planId.Split('+')[0].Trim().ToLowerInvariant();
        return base_ switch
        {
            "basic"      => 5_000,
            "pro"        => 30_000,
            "trading"    => 50_000,
            "enterprise" => -1,
            _            => 5_000,
        };
    }

    private static decimal DefaultPrice(string planId)
    {
        return planId.Split('+')
            .Select(p => _plans.TryGetValue(p.Trim().ToLowerInvariant(), out var pi) ? pi.PriceUsd : 0m)
            .Sum();
    }

    private static object TenantSummary(ApiTenant t) => new
    {
        t.Id, t.Name, t.Email, t.Company, t.PlanId, t.Status,
        t.MonthlyLimit, t.CallsThisMonth, t.PriceUsd,
        t.ExpiresAt, t.CreatedAt,
        usagePct = t.MonthlyLimit > 0
            ? Math.Round((double)t.CallsThisMonth / t.MonthlyLimit * 100, 1)
            : 0,
    };

    private static object TenantDetail(ApiTenant t) => new
    {
        t.Id, t.Name, t.Email, t.Company, t.PlanId, t.Status,
        t.MonthlyLimit, t.CallsThisMonth, t.PriceUsd, t.BillingCycleStart,
        t.ExpiresAt, t.CreatedAt, t.UpdatedAt,
        t.CustomAllowedEndpoints, t.BlockedEndpoints, t.AllowedGroups,
        t.Mt5Server, t.Mt5Login, t.Notes,
        t.AllowedIPs, t.RateLimitPerMinute,
        usagePct = t.MonthlyLimit > 0
            ? Math.Round((double)t.CallsThisMonth / t.MonthlyLimit * 100, 1)
            : 0,
    };

    private record PlanInfo(string Name, decimal PriceUsd, int MonthlyLimit, string Description);
}

// ── Request models ─────────────────────────────────────────────────────────────

public class CreateTenantRequest
{
    public required string Name    { get; set; }
    public required string Email   { get; set; }
    public string? Company { get; set; }
    public required string PlanId  { get; set; }
    public int?     MonthlyLimit           { get; set; }
    public decimal? PriceUsd               { get; set; }
    public DateTime? ExpiresAt             { get; set; }
    public string?  CustomAllowedEndpoints { get; set; }
    public string?  BlockedEndpoints       { get; set; }
    public string?  AllowedGroups          { get; set; }
    public string?  Mt5Server              { get; set; }
    public ulong?   Mt5Login               { get; set; }
    public string?  Notes                  { get; set; }
    /// <summary>JSON array of allowed IPs/CIDRs. Null = allow all. E.g. ["1.2.3.4","10.0.0.0/8"]</summary>
    public string?  AllowedIPs             { get; set; }
    public int?     RateLimitPerMinute     { get; set; }
}

public class UpdateTenantRequest
{
    public string?  Name                   { get; set; }
    public string?  Email                  { get; set; }
    public string?  Company                { get; set; }
    public string?  PlanId                 { get; set; }
    public string?  Status                 { get; set; }
    public int?     MonthlyLimit           { get; set; }
    public decimal? PriceUsd               { get; set; }
    public DateTime? ExpiresAt             { get; set; }
    public string?  CustomAllowedEndpoints { get; set; }
    public string?  BlockedEndpoints       { get; set; }
    public string?  AllowedGroups          { get; set; }
    public string?  Notes                  { get; set; }
    public string?  Mt5Server              { get; set; }
    public ulong?   Mt5Login               { get; set; }
    public string?  AllowedIPs             { get; set; }
    public int?     RateLimitPerMinute     { get; set; }
}

public class SetStatusRequest
{
    public required string Status { get; set; }
}
