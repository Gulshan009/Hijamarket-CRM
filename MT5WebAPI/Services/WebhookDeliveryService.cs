using System.Net.Http.Headers;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;

namespace MT5WebAPI.Services;

/// <summary>
/// Background service that processes queued webhook deliveries.
/// Retries failed deliveries with exponential backoff (30s, 5m, 30m).
/// </summary>
public class WebhookDeliveryService : BackgroundService
{
    private readonly IServiceScopeFactory         _scopeFactory;
    private readonly IHttpClientFactory           _httpFactory;
    private readonly ILogger<WebhookDeliveryService> _logger;

    private static readonly TimeSpan[] RetryDelays =
    [
        TimeSpan.FromSeconds(30),
        TimeSpan.FromMinutes(5),
        TimeSpan.FromMinutes(30),
    ];

    public WebhookDeliveryService(
        IServiceScopeFactory scopeFactory,
        IHttpClientFactory httpFactory,
        ILogger<WebhookDeliveryService> logger)
    {
        _scopeFactory = scopeFactory;
        _httpFactory  = httpFactory;
        _logger       = logger;
    }

    protected override async Task ExecuteAsync(CancellationToken stoppingToken)
    {
        _logger.LogInformation("WebhookDeliveryService started");
        while (!stoppingToken.IsCancellationRequested)
        {
            try
            {
                await ProcessPendingDeliveries(stoppingToken);
            }
            catch (Exception ex)
            {
                _logger.LogWarning("WebhookDelivery cycle error: {Err}", ex.Message);
            }
            await Task.Delay(TimeSpan.FromSeconds(10), stoppingToken);
        }
    }

    private async Task ProcessPendingDeliveries(CancellationToken ct)
    {
        using var scope = _scopeFactory.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var due = await db.WebhookDeliveries
            .Where(d => d.Status == "pending" && (d.NextRetryAt == null || d.NextRetryAt <= DateTime.UtcNow))
            .OrderBy(d => d.CreatedAt)
            .Take(20)
            .ToListAsync(ct);

        if (due.Count == 0) return;

        var hookIds  = due.Select(d => d.WebhookId).Distinct().ToList();
        var hooks    = await db.WebhookConfigs.AsNoTracking()
            .Where(w => hookIds.Contains(w.Id) && w.IsActive)
            .ToDictionaryAsync(w => w.Id, ct);

        var http = _httpFactory.CreateClient("webhook");

        foreach (var delivery in due)
        {
            if (!hooks.TryGetValue(delivery.WebhookId, out var hook))
            {
                delivery.Status = "abandoned";
                delivery.LastError = "Webhook config not found or disabled";
                continue;
            }

            delivery.Attempts++;
            try
            {
                var content = new StringContent(delivery.Payload, Encoding.UTF8, "application/json");

                // HMAC-SHA256 signature
                if (!string.IsNullOrEmpty(hook.Secret))
                {
                    var sig = ComputeSignature(hook.Secret, delivery.Payload);
                    content.Headers.Add("X-Webhook-Signature", $"sha256={sig}");
                }
                content.Headers.Add("X-Webhook-Event",     delivery.EventType);
                content.Headers.Add("X-Webhook-Delivery",  delivery.Id.ToString());

                using var req = new HttpRequestMessage(HttpMethod.Post, hook.Url) { Content = content };
                using var resp = await http.SendAsync(req, ct);

                delivery.LastStatusCode = (int)resp.StatusCode;
                if (resp.IsSuccessStatusCode)
                {
                    delivery.Status      = "delivered";
                    delivery.DeliveredAt = DateTime.UtcNow;
                    _logger.LogInformation("Webhook {Id} delivered (event={Event}, status={Status})", delivery.Id, delivery.EventType, resp.StatusCode);
                }
                else
                {
                    delivery.LastError = $"HTTP {resp.StatusCode}";
                    ScheduleRetry(delivery, hook.MaxRetries);
                }
            }
            catch (Exception ex)
            {
                delivery.LastError = ex.Message;
                ScheduleRetry(delivery, hook.MaxRetries);
                _logger.LogWarning("Webhook delivery {Id} failed: {Err}", delivery.Id, ex.Message);
            }
        }

        await db.SaveChangesAsync(ct);
    }

    private static void ScheduleRetry(WebhookDelivery delivery, int maxRetries)
    {
        if (delivery.Attempts >= maxRetries)
        {
            delivery.Status = "abandoned";
            return;
        }
        var idx = Math.Min(delivery.Attempts - 1, RetryDelays.Length - 1);
        delivery.NextRetryAt = DateTime.UtcNow + RetryDelays[idx];
    }

    private static string ComputeSignature(string secret, string payload)
    {
        var keyBytes = Encoding.UTF8.GetBytes(secret);
        var dataBytes = Encoding.UTF8.GetBytes(payload);
        return Convert.ToHexString(HMACSHA256.HashData(keyBytes, dataBytes)).ToLowerInvariant();
    }

    /// <summary>Queue a new webhook event for delivery to all matching active webhooks.</summary>
    public async Task EnqueueAsync(int webhookId, string eventType, object payload)
    {
        using var scope = _scopeFactory.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var json = JsonSerializer.Serialize(new
        {
            event_type  = eventType,
            timestamp   = DateTime.UtcNow,
            data        = payload,
        }, new JsonSerializerOptions { PropertyNamingPolicy = JsonNamingPolicy.CamelCase });

        db.WebhookDeliveries.Add(new WebhookDelivery
        {
            WebhookId    = webhookId,
            EventType    = eventType,
            Payload      = json,
            Status       = "pending",
            NextRetryAt  = DateTime.UtcNow,
        });
        await db.SaveChangesAsync();
    }

    /// <summary>
    /// Broadcast an event to all active webhooks for a tenant that subscribe to this event type.
    /// Call this from controllers when significant events occur.
    /// </summary>
    public async Task BroadcastAsync(int tenantId, string eventType, object payload)
    {
        using var scope = _scopeFactory.CreateScope();
        var db = scope.ServiceProvider.GetRequiredService<AppDbContext>();

        var hooks = await db.WebhookConfigs.AsNoTracking()
            .Where(w => w.TenantId == tenantId && w.IsActive)
            .ToListAsync();

        var json = JsonSerializer.Serialize(new
        {
            event_type = eventType,
            timestamp  = DateTime.UtcNow,
            data       = payload,
        }, new JsonSerializerOptions { PropertyNamingPolicy = JsonNamingPolicy.CamelCase });

        foreach (var hook in hooks)
        {
            var events = JsonSerializer.Deserialize<string[]>(hook.Events) ?? Array.Empty<string>();
            if (!events.Contains(eventType) && !events.Contains("*")) continue;

            db.WebhookDeliveries.Add(new WebhookDelivery
            {
                WebhookId   = hook.Id,
                EventType   = eventType,
                Payload     = json,
                Status      = "pending",
                NextRetryAt = DateTime.UtcNow,
            });
        }
        await db.SaveChangesAsync();
    }
}
