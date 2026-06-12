using System.Collections.Concurrent;
using System.Text.Json;
using Microsoft.Data.Sqlite;
using MT5WebAPI.Models;
using MT5WebAPI.Services.Brokers;

namespace MT5WebAPI.Services;

/// <summary>
/// Background service that copies trades across any broker combination.
/// Reads subscriptions from MultiBrokerSubscriptions table (raw SQL — no EF DbSet).
/// Supports MT5 (local manager) ↔ RETAIL_MT5 (MetaAPI) in any combination.
/// </summary>
public class MultiBrokerCopyEngine : BackgroundService
{
    private readonly IServiceProvider _services;
    private readonly BrokerRegistry   _registry;
    private readonly ILogger<MultiBrokerCopyEngine> _logger;
    private readonly string _connStr;
    private readonly TimeSpan _pollInterval;

    private static readonly JsonSerializerOptions _json = new()
    {
        PropertyNamingPolicy        = JsonNamingPolicy.CamelCase,
        PropertyNameCaseInsensitive = true
    };

    // subscriptionId → known open master ticket strings
    private readonly ConcurrentDictionary<long, HashSet<string>> _known = new();

    public bool   IsRunning   { get; private set; }
    public string? LastError  { get; private set; }
    public DateTime? LastPoll { get; private set; }
    public int TotalCopied  => _totalCopied;
    public int TotalClosed  => _totalClosed;
    public int TotalFailed  => _totalFailed;
    private int _totalCopied, _totalClosed, _totalFailed;

    public MultiBrokerCopyEngine(
        IServiceProvider services,
        BrokerRegistry   registry,
        IConfiguration   configuration,
        ILogger<MultiBrokerCopyEngine> logger)
    {
        _services     = services;
        _registry     = registry;
        _logger       = logger;
        _connStr      = configuration.GetConnectionString("DefaultConnection")
                        ?? "Data Source=Data/mt5app.db";
        var ms        = configuration.GetValue("CopyTrading:PollIntervalMs", 500);
        _pollInterval = TimeSpan.FromMilliseconds(Math.Clamp(ms, 200, 5000));
    }

    protected override async Task ExecuteAsync(CancellationToken ct)
    {
        _logger.LogInformation("MultiBrokerCopyEngine started — poll={P}ms", _pollInterval.TotalMilliseconds);
        IsRunning = true;

        // Warm up: mark all currently-open maps as known so we don't re-copy on restart
        await WarmUpAsync(ct);

        while (!ct.IsCancellationRequested)
        {
            try
            {
                await PollAsync(ct);
                LastPoll  = DateTime.UtcNow;
                LastError = null;
            }
            catch (Exception ex)
            {
                LastError = ex.Message;
                _logger.LogError(ex, "MultiBrokerCopyEngine poll error");
            }
            await Task.Delay(_pollInterval, ct);
        }

        IsRunning = false;
        _logger.LogInformation("MultiBrokerCopyEngine stopped");
    }

    // ── Warm-up ───────────────────────────────────────────────────────────────

    private async Task WarmUpAsync(CancellationToken ct)
    {
        try
        {
            await using var conn = new SqliteConnection(_connStr);
            await conn.OpenAsync(ct);
            await using var cmd = conn.CreateCommand();
            cmd.CommandText = "SELECT SubscriptionId, MasterTicket FROM MultiBrokerTicketMaps WHERE IsClosed = 0";
            await using var r = await cmd.ExecuteReaderAsync(ct);
            int n = 0;
            while (await r.ReadAsync(ct))
            {
                var subId  = r.GetInt64(0);
                var ticket = r.GetString(1);
                _known.GetOrAdd(subId, _ => new HashSet<string>()).Add(ticket);
                n++;
            }
            _logger.LogInformation("MultiBrokerCopyEngine warm-up: {N} open positions loaded", n);
        }
        catch (Exception ex)
        {
            _logger.LogWarning("MultiBrokerCopyEngine warm-up failed (table may not exist yet): {Msg}", ex.Message);
        }
    }

    // ── Main poll ─────────────────────────────────────────────────────────────

    private async Task PollAsync(CancellationToken ct)
    {
        var subs = await LoadActiveSubscriptionsAsync(ct);
        if (subs.Count == 0) return;

        var tasks = subs.Select(s => ProcessSubscriptionAsync(s, ct));
        await Task.WhenAll(tasks);
    }

    private async Task ProcessSubscriptionAsync(SubscriptionRow sub, CancellationToken ct)
    {
        try
        {
            // Ensure connections are available
            var masterProvider   = await EnsureConnectedAsync(sub.MasterBrokerId,   sub.MasterLogin,   sub.MasterPassword,   sub.MasterServer);
            var followerProvider = await EnsureConnectedAsync(sub.FollowerBrokerId, sub.FollowerLogin, sub.FollowerPassword, sub.FollowerServer);
            if (masterProvider == null || followerProvider == null)
            {
                await SetLastErrorAsync(sub.Id, masterProvider == null
                    ? $"Cannot connect to master broker {sub.MasterBrokerId} (login {sub.MasterLogin}). Check MetaApi:Token in appsettings.json if using RETAIL_MT5."
                    : $"Cannot connect to follower broker {sub.FollowerBrokerId}");
                return;
            }

            if (!ulong.TryParse(sub.MasterLogin,   out var masterLogin))   return;
            if (!ulong.TryParse(sub.FollowerLogin, out var followerLogin)) return;

            // Fetch master positions
            var masterPositions  = await masterProvider.GetPositionsAsync(masterLogin);
            var currentTickets   = masterPositions.Select(p => p.Ticket.ToString()).ToHashSet();
            var known            = _known.GetOrAdd(sub.Id, _ => new HashSet<string>());

            // Load open ticket maps for this subscription
            var openMaps = await LoadOpenMapsAsync(sub.Id, ct);

            // ── Detect NEW positions ──────────────────────────────────────────
            var tasks = new List<Task>();
            foreach (var pos in masterPositions)
            {
                var ticketStr = pos.Ticket.ToString();
                bool isNew;
                lock (known) isNew = known.Add(ticketStr);
                if (!isNew) continue;

                if (!PassesFilter(pos.Symbol, sub.Params))
                {
                    lock (known) known.Remove(ticketStr);
                    continue;
                }

                tasks.Add(CopyOpenAsync(sub, followerProvider, followerLogin, pos, ct));
            }

            // ── Detect CLOSED positions ───────────────────────────────────────
            foreach (var map in openMaps)
            {
                if (!currentTickets.Contains(map.MasterTicket))
                {
                    lock (known) known.Remove(map.MasterTicket);
                    tasks.Add(CopyCloseAsync(sub, followerProvider, followerLogin, map, ct));
                }
            }

            if (tasks.Count > 0) await Task.WhenAll(tasks);
        }
        catch (Exception ex)
        {
            _logger.LogWarning("Sub#{Id} error: {Msg}", sub.Id, ex.Message);
            await SetLastErrorAsync(sub.Id, ex.Message);
        }
    }

    // ── Copy Open ─────────────────────────────────────────────────────────────

    private async Task CopyOpenAsync(SubscriptionRow sub, IBrokerProvider follower, ulong followerLogin,
        PositionInfo masterPos, CancellationToken ct)
    {
        var p       = sub.Params;
        var volume  = CalcVolume(p, masterPos.Volume);
        var action  = p.Reverse
            ? (masterPos.Action == "BUY" ? "SELL" : "BUY")
            : masterPos.Action;
        double? sl  = p.CopySLTP && masterPos.PriceSL > 0 ? masterPos.PriceSL : null;
        double? tp  = p.CopySLTP && masterPos.PriceTP > 0 ? masterPos.PriceTP : null;

        _logger.LogInformation("Sub#{Id} COPY OPEN {A} {V} {S}  master={ML} → follower={FL}",
            sub.Id, action, volume, masterPos.Symbol, sub.MasterLogin, sub.FollowerLogin);

        var (ok, ticket, err) = await follower.PlaceMarketOrderAsync(
            followerLogin, masterPos.Symbol, action, volume, sl, tp);

        Interlocked.Add(ref ok ? ref _totalCopied : ref _totalFailed, 1);

        if (ok && ticket.HasValue)
        {
            await SaveOpenResultAsync(sub, masterPos, (long)ticket.Value, volume, action, ct);
        }
        else
        {
            _logger.LogWarning("Sub#{Id} OPEN failed {S}: {E}", sub.Id, masterPos.Symbol, err);
            await LogEventAsync(sub, "OPEN", masterPos.Symbol, volume, masterPos.PriceOpen,
                masterPos.Ticket.ToString(), null, false, err, ct);
        }
    }

    // ── Copy Close ────────────────────────────────────────────────────────────

    private async Task CopyCloseAsync(SubscriptionRow sub, IBrokerProvider follower, ulong followerLogin,
        TicketMapRow map, CancellationToken ct)
    {
        if (string.IsNullOrEmpty(map.FollowerTicket)) { await MarkMapClosedAsync(map.Id, ct); return; }
        if (!ulong.TryParse(map.FollowerTicket, out var ft)) { await MarkMapClosedAsync(map.Id, ct); return; }

        _logger.LogInformation("Sub#{Id} COPY CLOSE {S} follower ticket={T}",
            sub.Id, map.Symbol, ft);

        var (ok, err) = await follower.ClosePositionAsync(followerLogin, ft);

        Interlocked.Add(ref ok ? ref _totalClosed : ref _totalFailed, 1);

        if (!ok)
            _logger.LogWarning("Sub#{Id} CLOSE failed #{T}: {E}", sub.Id, ft, err);

        await SaveCloseResultAsync(sub, map, ok, err, ct);
    }

    // ── DB helpers ────────────────────────────────────────────────────────────

    private async Task<List<SubscriptionRow>> LoadActiveSubscriptionsAsync(CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"SELECT Id, MasterBrokerId, MasterLogin, MasterPasswordEncrypted,
            MasterServer, FollowerBrokerId, FollowerLogin, FollowerPasswordEncrypted,
            FollowerServer, ParametersJson
            FROM MultiBrokerSubscriptions WHERE IsActive = 1";
        var list = new List<SubscriptionRow>();
        await using var r = await cmd.ExecuteReaderAsync(ct);
        while (await r.ReadAsync(ct))
        {
            var paramsJson = r.IsDBNull(9) ? "{}" : r.GetString(9);
            CopyTradingParameters? p = null;
            try { p = JsonSerializer.Deserialize<CopyTradingParameters>(paramsJson, _json); } catch { }
            list.Add(new SubscriptionRow
            {
                Id               = r.GetInt64(0),
                MasterBrokerId   = r.GetString(1),
                MasterLogin      = r.GetString(2),
                MasterPassword   = r.GetString(3),
                MasterServer     = r.IsDBNull(4) ? null : r.GetString(4),
                FollowerBrokerId = r.GetString(5),
                FollowerLogin    = r.GetString(6),
                FollowerPassword = r.GetString(7),
                FollowerServer   = r.IsDBNull(8) ? null : r.GetString(8),
                Params           = p ?? new CopyTradingParameters()
            });
        }
        return list;
    }

    private async Task<List<TicketMapRow>> LoadOpenMapsAsync(long subId, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"SELECT Id, MasterTicket, FollowerTicket, Symbol, FollowerVolume
            FROM MultiBrokerTicketMaps WHERE SubscriptionId = $sid AND IsClosed = 0";
        cmd.Parameters.AddWithValue("$sid", subId);
        var list = new List<TicketMapRow>();
        await using var r = await cmd.ExecuteReaderAsync(ct);
        while (await r.ReadAsync(ct))
            list.Add(new TicketMapRow
            {
                Id             = r.GetInt64(0),
                MasterTicket   = r.GetString(1),
                FollowerTicket = r.IsDBNull(2) ? null : r.GetString(2),
                Symbol         = r.GetString(3),
                FollowerVolume = r.IsDBNull(4) ? 0 : r.GetDouble(4)
            });
        return list;
    }

    private async Task SaveOpenResultAsync(SubscriptionRow sub, PositionInfo masterPos,
        long followerTicket, double volume, string action, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"
            INSERT INTO MultiBrokerTicketMaps
                (SubscriptionId, MasterBrokerId, MasterLogin, MasterTicket,
                 FollowerBrokerId, FollowerLogin, FollowerTicket,
                 Symbol, FollowerSymbol, Action, MasterVolume, FollowerVolume, IsClosed, OpenedAt)
            VALUES
                ($sid, $mbId, $ml, $mt, $fbId, $fl, $ft, $sym, $sym, $act, $mv, $fv, 0, datetime('now'));
            INSERT INTO CrossBrokerTradeEvents
                (SubscriptionId, MasterBrokerId, MasterLogin, MasterTicket,
                 FollowerBrokerId, FollowerLogin, FollowerTicket,
                 Symbol, Action, OriginalVolume, CopiedVolume, PriceOpen, Success, EventType, EventTime)
            VALUES
                ($sid, $mbId, $ml, $mti, $fbId, $fl, $fti, $sym, $act, $mv, $fv, $price, 1, 'OPEN', datetime('now'))";
        cmd.Parameters.AddWithValue("$sid",  sub.Id);
        cmd.Parameters.AddWithValue("$mbId", sub.MasterBrokerId);
        cmd.Parameters.AddWithValue("$ml",   sub.MasterLogin);
        cmd.Parameters.AddWithValue("$mt",   masterPos.Ticket.ToString());
        cmd.Parameters.AddWithValue("$fbId", sub.FollowerBrokerId);
        cmd.Parameters.AddWithValue("$fl",   sub.FollowerLogin);
        cmd.Parameters.AddWithValue("$ft",   followerTicket.ToString());
        cmd.Parameters.AddWithValue("$sym",  masterPos.Symbol);
        cmd.Parameters.AddWithValue("$act",  action);
        cmd.Parameters.AddWithValue("$mv",   masterPos.Volume);
        cmd.Parameters.AddWithValue("$fv",   volume);
        cmd.Parameters.AddWithValue("$price",masterPos.PriceOpen);
        cmd.Parameters.AddWithValue("$mti",  (long)masterPos.Ticket);
        cmd.Parameters.AddWithValue("$fti",  followerTicket);
        await cmd.ExecuteNonQueryAsync(ct);

        await UpdateSubStatsAsync(sub.Id, copyIncrement: 1, ct: ct);
    }

    private async Task SaveCloseResultAsync(SubscriptionRow sub, TicketMapRow map,
        bool success, string? error, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"
            UPDATE MultiBrokerTicketMaps SET IsClosed = 1, ClosedAt = datetime('now') WHERE Id = $mid;
            INSERT INTO CrossBrokerTradeEvents
                (SubscriptionId, MasterBrokerId, MasterLogin, MasterTicket,
                 FollowerBrokerId, FollowerLogin, FollowerTicket,
                 Symbol, Action, OriginalVolume, CopiedVolume, PriceOpen,
                 Success, ErrorMessage, EventType, EventTime)
            VALUES
                ($sid, $mbId, $ml, $mti, $fbId, $fl, $fti,
                 $sym, 'CLOSE', $mv, $fv, 0,
                 $ok, $err, 'CLOSE', datetime('now'))";
        cmd.Parameters.AddWithValue("$mid",  map.Id);
        cmd.Parameters.AddWithValue("$sid",  sub.Id);
        cmd.Parameters.AddWithValue("$mbId", sub.MasterBrokerId);
        cmd.Parameters.AddWithValue("$ml",   sub.MasterLogin);
        cmd.Parameters.AddWithValue("$fbId", sub.FollowerBrokerId);
        cmd.Parameters.AddWithValue("$fl",   sub.FollowerLogin);
        cmd.Parameters.AddWithValue("$mti",  long.TryParse(map.MasterTicket, out var mt) ? mt : 0);
        cmd.Parameters.AddWithValue("$fti",  long.TryParse(map.FollowerTicket, out var ft) ? ft : 0);
        cmd.Parameters.AddWithValue("$sym",  map.Symbol);
        cmd.Parameters.AddWithValue("$mv",   map.FollowerVolume);
        cmd.Parameters.AddWithValue("$fv",   map.FollowerVolume);
        cmd.Parameters.AddWithValue("$ok",   success ? 1 : 0);
        cmd.Parameters.AddWithValue("$err",  (object?)error ?? DBNull.Value);
        await cmd.ExecuteNonQueryAsync(ct);

        if (success) await UpdateSubStatsAsync(sub.Id, copyIncrement: 0, ct: ct);
        else         await SetLastErrorAsync(sub.Id, error ?? "Close failed");
    }

    private async Task MarkMapClosedAsync(long mapId, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = "UPDATE MultiBrokerTicketMaps SET IsClosed = 1, ClosedAt = datetime('now') WHERE Id = $id";
        cmd.Parameters.AddWithValue("$id", mapId);
        await cmd.ExecuteNonQueryAsync(ct);
    }

    private async Task LogEventAsync(SubscriptionRow sub, string eventType, string symbol,
        double volume, double price, string masterTicket, string? followerTicket,
        bool success, string? error, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"INSERT INTO CrossBrokerTradeEvents
            (SubscriptionId, MasterBrokerId, MasterLogin, MasterTicket,
             FollowerBrokerId, FollowerLogin, FollowerTicket,
             Symbol, Action, OriginalVolume, CopiedVolume, PriceOpen, Success, ErrorMessage, EventType, EventTime)
            VALUES
            ($sid, $mb, $ml, $mt, $fb, $fl, $ft, $sym, $et, $vol, $vol, $price, $ok, $err, $et, datetime('now'))";
        cmd.Parameters.AddWithValue("$sid",  sub.Id);
        cmd.Parameters.AddWithValue("$mb",   sub.MasterBrokerId);
        cmd.Parameters.AddWithValue("$ml",   sub.MasterLogin);
        cmd.Parameters.AddWithValue("$mt",   long.TryParse(masterTicket, out var mt) ? mt : 0);
        cmd.Parameters.AddWithValue("$fb",   sub.FollowerBrokerId);
        cmd.Parameters.AddWithValue("$fl",   sub.FollowerLogin);
        cmd.Parameters.AddWithValue("$ft",   followerTicket != null && long.TryParse(followerTicket, out var ft) ? (object)ft : DBNull.Value);
        cmd.Parameters.AddWithValue("$sym",  symbol);
        cmd.Parameters.AddWithValue("$et",   eventType);
        cmd.Parameters.AddWithValue("$vol",  volume);
        cmd.Parameters.AddWithValue("$price",price);
        cmd.Parameters.AddWithValue("$ok",   success ? 1 : 0);
        cmd.Parameters.AddWithValue("$err",  (object?)error ?? DBNull.Value);
        await cmd.ExecuteNonQueryAsync(ct);
    }

    private async Task UpdateSubStatsAsync(long subId, int copyIncrement, CancellationToken ct)
    {
        await using var conn = new SqliteConnection(_connStr);
        await conn.OpenAsync(ct);
        await using var cmd = conn.CreateCommand();
        cmd.CommandText = @"UPDATE MultiBrokerSubscriptions
            SET TotalTradesCopied = TotalTradesCopied + $inc,
                LastCopyTime      = datetime('now'),
                LastErrorMessage  = NULL
            WHERE Id = $id";
        cmd.Parameters.AddWithValue("$inc", copyIncrement);
        cmd.Parameters.AddWithValue("$id",  subId);
        await cmd.ExecuteNonQueryAsync(ct);
    }

    private async Task SetLastErrorAsync(long subId, string error)
    {
        try
        {
            await using var conn = new SqliteConnection(_connStr);
            await conn.OpenAsync();
            await using var cmd = conn.CreateCommand();
            cmd.CommandText = "UPDATE MultiBrokerSubscriptions SET LastErrorMessage=$e, LastErrorTime=datetime('now') WHERE Id=$id";
            cmd.Parameters.AddWithValue("$e",  error);
            cmd.Parameters.AddWithValue("$id", subId);
            await cmd.ExecuteNonQueryAsync();
        }
        catch { /* best-effort */ }
    }

    // ── Broker connection helpers ─────────────────────────────────────────────

    private async Task<IBrokerProvider?> EnsureConnectedAsync(
        string brokerId, string login, string password, string? server)
    {
        // Use login-specific key for retail accounts so each account has its own provider
        var cacheKey = brokerId.Equals("RETAIL_MT5", StringComparison.OrdinalIgnoreCase)
            ? $"RETAIL_MT5:{login}"
            : brokerId;

        var existing = _registry.GetBrokerInstance(cacheKey);
        if (existing != null) return existing;

        var config = new BrokerConnection
        {
            BrokerId = cacheKey,
            Login    = login,
            Password = password,
            Server   = server
        };
        var (ok, err) = await _registry.ConnectBrokerAsync(cacheKey, config);
        if (!ok)
        {
            _logger.LogWarning("Cannot connect {B} login={L}: {E}", cacheKey, login, err);
            return null;
        }
        return _registry.GetBrokerInstance(cacheKey);
    }

    // ── Lot / symbol helpers ──────────────────────────────────────────────────

    private static double CalcVolume(CopyTradingParameters p, double masterVolume)
    {
        double vol = p.CopyMode.ToLower() == "fixed" && p.FixedLots > 0
            ? p.FixedLots
            : masterVolume * p.LotMultiplier;
        if (p.MinLots > 0) vol = Math.Max(vol, p.MinLots);
        if (p.MaxLots > 0) vol = Math.Min(vol, p.MaxLots);
        return Math.Round(Math.Max(vol, 0.01), 2);
    }

    private static bool PassesFilter(string symbol, CopyTradingParameters p)
    {
        if (!string.IsNullOrWhiteSpace(p.SymbolFilter))
        {
            var whitelist = p.SymbolFilter.Split(',', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries);
            if (!whitelist.Any(w => symbol.StartsWith(w, StringComparison.OrdinalIgnoreCase)))
                return false;
        }
        return true;
    }

    // ── Row types ─────────────────────────────────────────────────────────────

    private sealed class SubscriptionRow
    {
        public long   Id               { get; set; }
        public string MasterBrokerId   { get; set; } = "";
        public string MasterLogin      { get; set; } = "";
        public string MasterPassword   { get; set; } = "";
        public string? MasterServer    { get; set; }
        public string FollowerBrokerId { get; set; } = "";
        public string FollowerLogin    { get; set; } = "";
        public string FollowerPassword { get; set; } = "";
        public string? FollowerServer  { get; set; }
        public CopyTradingParameters Params { get; set; } = new();
    }

    private sealed class TicketMapRow
    {
        public long    Id             { get; set; }
        public string  MasterTicket   { get; set; } = "";
        public string? FollowerTicket { get; set; }
        public string  Symbol         { get; set; } = "";
        public double  FollowerVolume { get; set; }
    }
}
