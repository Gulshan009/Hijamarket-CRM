using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using System.Text.Json;
using MT5WebAPI.Data;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/webhook")]
public class WebhookController : ControllerBase
{
    private readonly AppDbContext      _db;
    private readonly WebhookDeliveryService _delivery;

    public WebhookController(AppDbContext db, WebhookDeliveryService delivery)
    {
        _db       = db;
        _delivery = delivery;
    }

    private static readonly string[] ValidEvents =
    [
        "trade.opened", "trade.closed", "balance.changed",
        "margin.warning", "margin.stopout", "account.created",
        "account.deleted", "subscription.created", "subscription.deleted",
    ];

    // ── CRUD ──────────────────────────────────────────────────────────────────

    [HttpGet]
    public async Task<IActionResult> List()
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hooks = await _db.WebhookConfigs.AsNoTracking()
            .Where(w => w.TenantId == tenantId)
            .OrderByDescending(w => w.CreatedAt)
            .ToListAsync();
        return Ok(new { count = hooks.Count, webhooks = hooks.Select(w => Mask(w)) });
    }

    [HttpGet("{id:int}")]
    public async Task<IActionResult> Get(int id)
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hook = await _db.WebhookConfigs.AsNoTracking()
            .FirstOrDefaultAsync(w => w.Id == id && w.TenantId == tenantId);
        return hook == null ? NotFound(new { error = "Webhook not found" }) : Ok(Mask(hook));
    }

    [HttpPost]
    public async Task<IActionResult> Create([FromBody] CreateWebhookRequest req)
    {
        if (!ModelState.IsValid) return BadRequest(ModelState);

        var invalid = req.Events.Except(ValidEvents).ToList();
        if (invalid.Count > 0)
            return BadRequest(new { error = $"Invalid event types: {string.Join(", ", invalid)}. Valid: {string.Join(", ", ValidEvents)}" });

        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;

        var hook = new WebhookConfig
        {
            TenantId   = tenantId,
            Url        = req.Url,
            Events     = JsonSerializer.Serialize(req.Events),
            Secret     = req.Secret,
            MaxRetries = req.MaxRetries,
            IsActive   = true,
        };
        _db.WebhookConfigs.Add(hook);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Webhook created", webhook = Mask(hook) });
    }

    [HttpPut("{id:int}")]
    public async Task<IActionResult> Update(int id, [FromBody] UpdateWebhookRequest req)
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hook = await _db.WebhookConfigs.FirstOrDefaultAsync(w => w.Id == id && w.TenantId == tenantId);
        if (hook == null) return NotFound(new { error = "Webhook not found" });

        if (req.Url      != null) hook.Url      = req.Url;
        if (req.Events   != null) hook.Events   = JsonSerializer.Serialize(req.Events);
        if (req.Secret   != null) hook.Secret   = req.Secret;
        if (req.IsActive.HasValue) hook.IsActive = req.IsActive.Value;
        if (req.MaxRetries.HasValue) hook.MaxRetries = req.MaxRetries.Value;
        hook.UpdatedAt = DateTime.UtcNow;

        await _db.SaveChangesAsync();
        return Ok(new { message = "Webhook updated", webhook = Mask(hook) });
    }

    [HttpDelete("{id:int}")]
    public async Task<IActionResult> Delete(int id)
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hook = await _db.WebhookConfigs.FirstOrDefaultAsync(w => w.Id == id && w.TenantId == tenantId);
        if (hook == null) return NotFound(new { error = "Webhook not found" });
        _db.WebhookConfigs.Remove(hook);
        await _db.SaveChangesAsync();
        return Ok(new { message = "Webhook deleted", id });
    }

    // ── Test / logs ───────────────────────────────────────────────────────────

    /// <summary>Send a test ping event to verify the webhook URL is reachable</summary>
    [HttpPost("{id:int}/test")]
    public async Task<IActionResult> Test(int id)
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hook = await _db.WebhookConfigs.AsNoTracking()
            .FirstOrDefaultAsync(w => w.Id == id && w.TenantId == tenantId);
        if (hook == null) return NotFound(new { error = "Webhook not found" });

        await _delivery.EnqueueAsync(hook.Id, "webhook.test", new
        {
            event_type = "webhook.test",
            timestamp  = DateTime.UtcNow,
            message    = "This is a test delivery from the MT5 Manager API",
        });

        return Ok(new { message = "Test event queued for delivery", webhookId = id, url = hook.Url });
    }

    /// <summary>Recent delivery attempts for a webhook</summary>
    [HttpGet("{id:int}/deliveries")]
    public async Task<IActionResult> Deliveries(int id, [FromQuery] int limit = 50)
    {
        var tenantId = HttpContext.Items["TenantId"] as int? ?? 0;
        var hook = await _db.WebhookConfigs.AsNoTracking()
            .FirstOrDefaultAsync(w => w.Id == id && w.TenantId == tenantId);
        if (hook == null) return NotFound(new { error = "Webhook not found" });

        var deliveries = await _db.WebhookDeliveries.AsNoTracking()
            .Where(d => d.WebhookId == id)
            .OrderByDescending(d => d.CreatedAt)
            .Take(limit)
            .ToListAsync();

        return Ok(new
        {
            webhookId = id,
            count     = deliveries.Count,
            deliveries = deliveries.Select(d => new
            {
                d.Id, d.EventType, d.Status, d.Attempts,
                d.LastStatusCode, d.LastError, d.CreatedAt, d.DeliveredAt,
            }),
        });
    }

    /// <summary>List all valid event types</summary>
    [HttpGet("events")]
    public IActionResult EventTypes() => Ok(new { events = ValidEvents });

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static object Mask(WebhookConfig w) => new
    {
        w.Id, w.TenantId, w.Url,
        events     = JsonSerializer.Deserialize<string[]>(w.Events) ?? Array.Empty<string>(),
        hasSecret  = !string.IsNullOrEmpty(w.Secret),
        w.IsActive, w.MaxRetries, w.CreatedAt, w.UpdatedAt,
    };
}
