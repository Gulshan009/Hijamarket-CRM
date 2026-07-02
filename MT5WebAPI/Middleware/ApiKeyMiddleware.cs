using System.Security.Cryptography;
using System.Text;

namespace MT5WebAPI.Middleware;

/// <summary>
/// Simple API key authentication middleware.
/// All requests must include X-Api-Key header matching the configured key.
/// Health check (GET /api/health, /api/health/ping) is exempt.
/// </summary>
public class ApiKeyMiddleware
{
    private readonly RequestDelegate _next;
    private readonly string _apiKey;
    private readonly ILogger<ApiKeyMiddleware> _logger;

    // Paths that don't require authentication
    private static readonly HashSet<string> _exemptPaths = new(StringComparer.OrdinalIgnoreCase)
    {
        "/api/health",
        "/api/health/ping",
        "/api/health/time"
    };

    public ApiKeyMiddleware(RequestDelegate next, IConfiguration config, ILogger<ApiKeyMiddleware> logger)
    {
        _next = next;
        _logger = logger;
        _apiKey = config["ApiKey"] ?? "";
    }

    public async Task InvokeAsync(HttpContext context)
    {
        var path = context.Request.Path.Value ?? "";

        // Skip auth for Swagger, exempt paths, CORS preflight, and when no API key is configured
        if (string.IsNullOrEmpty(_apiKey)
            || context.Request.Method == "OPTIONS"
            || path.StartsWith("/swagger", StringComparison.OrdinalIgnoreCase)
            || _exemptPaths.Contains(path))
        {
            await _next(context);
            return;
        }

        // Check X-Api-Key header (constant-time comparison to avoid timing attacks)
        if (!context.Request.Headers.TryGetValue("X-Api-Key", out var providedKey)
            || !FixedTimeEquals(providedKey.ToString(), _apiKey))
        {
            _logger.LogWarning("Unauthorized API request to {Path} from {IP}",
                path, context.Connection.RemoteIpAddress);
            context.Response.StatusCode = 401;
            context.Response.ContentType = "application/json";
            await context.Response.WriteAsync("{\"error\":\"Unauthorized. Provide a valid X-Api-Key header.\"}");
            return;
        }

        await _next(context);
    }

    private static bool FixedTimeEquals(string a, string b)
    {
        var aBytes = Encoding.UTF8.GetBytes(a);
        var bBytes = Encoding.UTF8.GetBytes(b);
        // Hash both to a fixed length first so length differences don't leak via timing
        var aHash = SHA256.HashData(aBytes);
        var bHash = SHA256.HashData(bBytes);
        return CryptographicOperations.FixedTimeEquals(aHash, bHash) && a.Length == b.Length;
    }
}

/// <summary>Extension method to register the middleware.</summary>
public static class ApiKeyMiddlewareExtensions
{
    public static IApplicationBuilder UseApiKeyAuth(this IApplicationBuilder app)
        => app.UseMiddleware<ApiKeyMiddleware>();
}
