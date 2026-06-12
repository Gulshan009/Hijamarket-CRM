using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.EntityFrameworkCore;
using Microsoft.Extensions.Caching.Memory;
using MT5WebAPI.Data;

namespace MT5WebAPI.Middleware;

/// <summary>
/// Multi-tenant API key middleware.
///
/// PLAN FEATURE MAP
/// ────────────────
/// basic      ($99 /mo, 5 000 calls) — read-only account, position, deal, symbol data
/// pro        ($299/mo, 30 000 calls) — + user management, balance ops, reports, order reads
/// trading    ($499/mo, 50 000 calls) — + order execution, deal deletion
/// enterprise ($799/mo, unlimited)   — everything
/// copytrade  (+$199 add-on)         — copy trading, performance/admin/instant/profit fees
/// risk       (+$149 add-on)         — risk analysis / robot-scalp scan
///
/// Tenants may additionally have CustomAllowedEndpoints (extra) and BlockedEndpoints (deny-list).
///
/// Every authenticated request is logged to ApiUsageLogs (fire-and-forget, non-blocking).
/// </summary>
public class TenantApiKeyMiddleware
{
    private readonly RequestDelegate _next;
    private readonly string _adminKey;
    private readonly ILogger<TenantApiKeyMiddleware> _logger;
    private readonly IMemoryCache _cache;

    // Paths that skip auth entirely
    private static readonly HashSet<string> _exemptPaths = new(StringComparer.OrdinalIgnoreCase)
    {
        "/api/health", "/api/health/ping", "/api/health/time"
    };

    // ── Plan endpoint allow-lists ──────────────────────────────────────────────
    private static readonly Dictionary<string, string[]> _planEndpoints = new()
    {
        ["basic"] =
        [
            "GET /api/account",
            "GET /api/position",
            "GET /api/deal",
            "GET /api/symbol",
            "GET /api/health",
            "GET /api/report/server-time",
        ],
        ["pro"] =
        [
            // inherits basic +
            "GET /api/account",
            "POST /api/account",
            "PUT /api/account",
            "GET /api/position",
            "GET /api/deal",
            "GET /api/symbol",
            "POST /api/symbol",
            "GET /api/user",
            "POST /api/user",
            "PUT /api/user",
            "DELETE /api/user",
            "GET /api/balance",
            "POST /api/balance",
            "GET /api/report",
            "GET /api/health",
            "GET /api/trade/orders",
        ],
        ["trading"] =
        [
            // inherits pro +
            "GET /api/account",
            "POST /api/account",
            "PUT /api/account",
            "GET /api/position",
            "GET /api/deal",
            "POST /api/deal",
            "DELETE /api/deal",
            "GET /api/symbol",
            "POST /api/symbol",
            "GET /api/user",
            "POST /api/user",
            "PUT /api/user",
            "DELETE /api/user",
            "GET /api/balance",
            "POST /api/balance",
            "GET /api/report",
            "GET /api/health",
            "GET /api/trade",
            "POST /api/trade",
            "DELETE /api/trade",
        ],
        ["enterprise"] = ["*"],   // all endpoints
        // add-ons (combined with base plan)
        ["copytrade"] =
        [
            "GET /api/copytrading",
            "POST /api/copytrading",
            "PUT /api/copytrading",
            "DELETE /api/copytrading",
            "GET /api/performancefee",
            "POST /api/performancefee",
            "DELETE /api/performancefee",
            "GET /api/adminfee",
            "POST /api/adminfee",
            "DELETE /api/adminfee",
            "GET /api/instantfee",
            "POST /api/instantfee",
            "DELETE /api/instantfee",
            "GET /api/profitfee",
            "POST /api/profitfee",
            "DELETE /api/profitfee",
            "GET /api/multibrokercopy",
            "POST /api/multibrokercopy",
            "PUT /api/multibrokercopy",
            "DELETE /api/multibrokercopy",
        ],
        ["risk"] =
        [
            "GET /api/riskanalysis",
        ],
    };

    public TenantApiKeyMiddleware(
        RequestDelegate next,
        IConfiguration config,
        IMemoryCache cache,
        ILogger<TenantApiKeyMiddleware> logger)
    {
        _next     = next;
        _logger   = logger;
        _cache    = cache;
        _adminKey = config["AdminKey"] ?? "";
    }

    public async Task InvokeAsync(HttpContext context, AppDbContext db)
    {
        var path   = context.Request.Path.Value ?? "";
        var method = context.Request.Method;

        // Skip auth for Swagger, CORS preflight, exempt paths
        if (method == "OPTIONS"
            || path.StartsWith("/swagger", StringComparison.OrdinalIgnoreCase)
            || _exemptPaths.Contains(path))
        {
            await _next(context);
            return;
        }

        if (!context.Request.Headers.TryGetValue("X-Api-Key", out var providedKey)
            || string.IsNullOrWhiteSpace(providedKey))
        {
            await Reject(context, 401, "Missing X-Api-Key header");
            return;
        }

        var rawKey = providedKey.ToString();

        // Admin key bypasses tenant lookup (used by CRM backend)
        if (!string.IsNullOrEmpty(_adminKey) && rawKey == _adminKey)
        {
            context.Items["TenantId"]   = 0;
            context.Items["TenantName"] = "admin";
            context.Items["PlanId"]     = "enterprise";
            await _next(context);
            return;
        }

        var keyHash = Sha256(rawKey);
        var sw      = System.Diagnostics.Stopwatch.StartNew();

        var tenant = await db.ApiTenants
            .AsNoTracking()
            .FirstOrDefaultAsync(t => t.ApiKeyHash == keyHash);

        if (tenant == null)
        {
            _logger.LogWarning("Unknown API key from {IP}", context.Connection.RemoteIpAddress);
            await Reject(context, 401, "Invalid API key");
            return;
        }

        if (tenant.Status != "active")
        {
            await Reject(context, 403, $"Account is {tenant.Status}. Contact support.");
            return;
        }

        // ── IP whitelist check ────────────────────────────────────────────────
        if (!string.IsNullOrWhiteSpace(tenant.AllowedIPs))
        {
            var clientIp = context.Connection.RemoteIpAddress;
            if (clientIp != null && !IsIpAllowed(clientIp, tenant.AllowedIPs))
            {
                _logger.LogWarning("IP {IP} blocked for tenant {Id} ({Name})", clientIp, tenant.Id, tenant.Name);
                await Reject(context, 403, "Your IP address is not whitelisted for this API key.");
                return;
            }
        }

        // ── Per-minute rate limit ─────────────────────────────────────────────
        if (tenant.RateLimitPerMinute > 0)
        {
            var rateKey   = $"ratelimit:{tenant.Id}:{DateTime.UtcNow:yyyyMMddHHmm}";
            var callCount = _cache.GetOrCreate(rateKey, entry =>
            {
                entry.AbsoluteExpiration = DateTimeOffset.UtcNow.AddMinutes(1);
                return 0;
            });
            if (callCount >= tenant.RateLimitPerMinute)
            {
                await Reject(context, 429, $"Rate limit of {tenant.RateLimitPerMinute} requests/minute exceeded. Slow down.");
                return;
            }
            _cache.Set(rateKey, callCount + 1, DateTimeOffset.UtcNow.AddMinutes(1));
        }

        if (tenant.ExpiresAt.HasValue && tenant.ExpiresAt.Value < DateTime.UtcNow)
        {
            await Reject(context, 402, "Subscription expired. Please renew.");
            return;
        }

        if (tenant.MonthlyLimit > 0 && tenant.CallsThisMonth >= tenant.MonthlyLimit)
        {
            await Reject(context, 429, $"Monthly limit of {tenant.MonthlyLimit:N0} calls reached. Upgrade your plan.");
            return;
        }

        if (!IsEndpointAllowed(tenant, method, path))
        {
            await Reject(context, 403,
                $"Endpoint [{method} {path}] is not included in your '{tenant.PlanId}' plan. " +
                "Contact sales to upgrade.");
            return;
        }

        // Attach tenant to request
        context.Items["TenantId"]   = tenant.Id;
        context.Items["TenantName"] = tenant.Name;
        context.Items["PlanId"]     = tenant.PlanId;

        await _next(context);

        sw.Stop();

        // Fire-and-forget: increment counter + write usage log
        _ = Task.Run(async () =>
        {
            try
            {
                using var scope = context.RequestServices.CreateScope();
                var scopedDb = scope.ServiceProvider.GetRequiredService<AppDbContext>();

                // Reset counter if billing cycle rolled over
                var cycleAge = (DateTime.UtcNow - tenant.BillingCycleStart).TotalDays;
                if (cycleAge >= 30)
                {
                    await scopedDb.ApiTenants
                        .Where(t => t.Id == tenant.Id)
                        .ExecuteUpdateAsync(s => s
                            .SetProperty(t => t.CallsThisMonth, 0)
                            .SetProperty(t => t.BillingCycleStart, DateTime.UtcNow)
                            .SetProperty(t => t.UpdatedAt, DateTime.UtcNow));
                }
                else
                {
                    await scopedDb.ApiTenants
                        .Where(t => t.Id == tenant.Id)
                        .ExecuteUpdateAsync(s => s
                            .SetProperty(t => t.CallsThisMonth, t => t.CallsThisMonth + 1)
                            .SetProperty(t => t.UpdatedAt, DateTime.UtcNow));
                }

                scopedDb.ApiUsageLogs.Add(new ApiUsageLog
                {
                    TenantId   = tenant.Id,
                    Endpoint   = path,
                    Method     = method,
                    StatusCode = context.Response.StatusCode,
                    DurationMs = (int)sw.ElapsedMilliseconds,
                    IpAddress  = context.Connection.RemoteIpAddress?.ToString(),
                    CalledAt   = DateTime.UtcNow,
                });
                await scopedDb.SaveChangesAsync();
            }
            catch (Exception ex)
            {
                _logger.LogWarning("Usage log write failed: {Error}", ex.Message);
            }
        });
    }

    // ── Endpoint matching ──────────────────────────────────────────────────────

    private static bool IsEndpointAllowed(ApiTenant tenant, string method, string path)
    {
        // Build effective allow-list: plan + add-ons + custom
        var allowed = new List<string>();

        // Base plan endpoints
        var planParts = tenant.PlanId.Split('+', StringSplitOptions.RemoveEmptyEntries);
        foreach (var part in planParts)
        {
            var key = part.Trim().ToLowerInvariant();
            if (_planEndpoints.TryGetValue(key, out var endpoints))
                allowed.AddRange(endpoints);
        }

        // Custom extra endpoints (JSON array stored on tenant)
        if (!string.IsNullOrWhiteSpace(tenant.CustomAllowedEndpoints))
        {
            try
            {
                var extras = JsonSerializer.Deserialize<string[]>(tenant.CustomAllowedEndpoints);
                if (extras != null) allowed.AddRange(extras);
            }
            catch { /* ignore malformed JSON */ }
        }

        // Wildcard = everything
        if (allowed.Contains("*")) return true;

        var target = $"{method.ToUpperInvariant()} {path.ToLowerInvariant()}";

        bool permitted = allowed.Any(pattern =>
        {
            if (pattern == "*") return true;
            // "GET /api/account" matches "GET /api/account/12345/balance" etc.
            var norm = pattern.ToUpperInvariant();
            if (!norm.Contains(' ')) norm = "* " + norm;   // no method = any method
            var parts = norm.Split(' ', 2);
            var m = parts[0];
            var p = parts[1].ToLowerInvariant();
            return (m == "*" || m == method.ToUpperInvariant())
                && target.Split(' ')[1].StartsWith(p, StringComparison.OrdinalIgnoreCase);
        });

        if (!permitted) return false;

        // Apply deny-list (BlockedEndpoints)
        if (string.IsNullOrWhiteSpace(tenant.BlockedEndpoints)) return true;
        try
        {
            var blocked = JsonSerializer.Deserialize<string[]>(tenant.BlockedEndpoints);
            if (blocked == null) return true;
            return !blocked.Any(pattern =>
            {
                var norm = pattern.ToUpperInvariant();
                if (!norm.Contains(' ')) norm = "* " + norm;
                var parts = norm.Split(' ', 2);
                var m = parts[0];
                var p = parts[1].ToLowerInvariant();
                return (m == "*" || m == method.ToUpperInvariant())
                    && target.Split(' ')[1].StartsWith(p, StringComparison.OrdinalIgnoreCase);
            });
        }
        catch { return true; }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static bool IsIpAllowed(IPAddress clientIp, string allowedIpsJson)
    {
        try
        {
            var allowed = JsonSerializer.Deserialize<string[]>(allowedIpsJson);
            if (allowed == null || allowed.Length == 0) return true;
            var normalized = clientIp.MapToIPv4();
            return allowed.Any(entry =>
            {
                if (entry.Contains('/'))
                {
                    // CIDR notation
                    var parts = entry.Split('/', 2);
                    if (!IPAddress.TryParse(parts[0], out var network)) return false;
                    if (!int.TryParse(parts[1], out var prefix))       return false;
                    return IsInCidr(normalized, network.MapToIPv4(), prefix);
                }
                return IPAddress.TryParse(entry, out var ip) && normalized.Equals(ip.MapToIPv4());
            });
        }
        catch { return true; }
    }

    private static bool IsInCidr(IPAddress ip, IPAddress network, int prefix)
    {
        var ipBytes  = ip.GetAddressBytes();
        var netBytes = network.GetAddressBytes();
        if (ipBytes.Length != netBytes.Length) return false;
        int fullBytes = prefix / 8, remainBits = prefix % 8;
        for (int i = 0; i < fullBytes; i++)
            if (ipBytes[i] != netBytes[i]) return false;
        if (remainBits > 0)
        {
            var mask = (byte)(0xFF << (8 - remainBits));
            if ((ipBytes[fullBytes] & mask) != (netBytes[fullBytes] & mask)) return false;
        }
        return true;
    }

    private static string Sha256(string input)
    {
        var bytes = SHA256.HashData(Encoding.UTF8.GetBytes(input));
        return Convert.ToHexString(bytes).ToLowerInvariant();
    }

    private static async Task Reject(HttpContext ctx, int code, string message)
    {
        ctx.Response.StatusCode  = code;
        ctx.Response.ContentType = "application/json";
        await ctx.Response.WriteAsJsonAsync(new { error = message, code });
    }
}

public static class TenantApiKeyMiddlewareExtensions
{
    public static IApplicationBuilder UseTenantApiKeyAuth(this IApplicationBuilder app)
        => app.UseMiddleware<TenantApiKeyMiddleware>();
}
