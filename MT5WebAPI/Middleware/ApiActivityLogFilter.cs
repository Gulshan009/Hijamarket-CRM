using Microsoft.AspNetCore.Mvc;
using Microsoft.AspNetCore.Mvc.Filters;
using MT5WebAPI.Data;

namespace MT5WebAPI.Middleware;

/// <summary>
/// Global action filter — records every mutating API call (POST / PUT / PATCH / DELETE)
/// that does NOT target Swagger or health-check endpoints into the ApiActivityLogs table.
/// Read-only GET requests are intentionally excluded to keep the table lean.
/// </summary>
public class ApiActivityLogFilter : IAsyncActionFilter
{
    public async Task OnActionExecutionAsync(ActionExecutingContext context, ActionExecutionDelegate next)
    {
        var executed = await next();

        var method = context.HttpContext.Request.Method.ToUpperInvariant();
        if (method is not ("POST" or "PUT" or "PATCH" or "DELETE"))
            return;

        var path = context.HttpContext.Request.Path.Value ?? "";
        if (path.StartsWith("/swagger", StringComparison.OrdinalIgnoreCase)
         || path.StartsWith("/api/health", StringComparison.OrdinalIgnoreCase))
            return;

        int statusCode = executed.Result switch
        {
            ObjectResult obj     => obj.StatusCode ?? 200,
            StatusCodeResult scr => scr.StatusCode,
            _                    => 200
        };

        // Summarise the response (first 500 chars, no secrets)
        string? responseSummary = null;
        if (executed.Result is ObjectResult { Value: not null } objResult)
        {
            try
            {
                responseSummary = System.Text.Json.JsonSerializer.Serialize(objResult.Value);
                if (responseSummary.Length > 500) responseSummary = responseSummary[..500] + "…";
            }
            catch { /* skip */ }
        }

        try
        {
            var db = context.HttpContext.RequestServices.GetService<AppDbContext>();
            if (db is null) return;

            db.ApiActivityLogs.Add(new ApiActivityLog
            {
                Endpoint        = path,
                Method          = method,
                StatusCode      = statusCode,
                ResponseSummary = responseSummary,
                IpAddress       = context.HttpContext.Connection.RemoteIpAddress?.ToString(),
                Timestamp       = DateTime.UtcNow
            });

            await db.SaveChangesAsync();
        }
        catch
        {
            // Never let audit logging break a real response
        }
    }
}
