using System.Reflection;
using MetaQuotes.MT5CommonAPI;
using MetaQuotes.MT5ManagerAPI;
using MT5WebAPI.Models;

namespace MT5WebAPI.Services;

/// <summary>
/// MT5 Manager API wrapper — direct interface to MetaTrader 5 server.
/// Handles connection, account management, trading, positions, deals, users, and symbols.
/// </summary>
public partial class MT5ManagerService : IDisposable
{
    private CIMTManagerAPI? _manager;
    private readonly ILogger<MT5ManagerService> _logger;
    private bool _disposed;
    private readonly object _lock = new();

    public bool IsConnected { get; private set; }
    public string? ConnectedServer { get; private set; }
    public ulong ConnectedLogin { get; private set; }

    /// <summary>
    /// Set to true when an admin deliberately disconnects via the API.
    /// Prevents the auto-reconnect watchdog from immediately reconnecting.
    /// Cleared automatically when Connect() is called.
    /// </summary>
    public bool ManuallyDisconnected { get; private set; }

    // Stored credentials for auto-reconnect
    private string? _lastServer;
    private ulong _lastLogin;
    private string? _lastPassword;

    // Optional deal sink registered by CopyTradingService for exact close price capture.
    // Stored here so Connect() can re-subscribe it automatically after reconnect.
    private CIMTDealSink? _registeredDealSink;

    public MT5ManagerService(ILogger<MT5ManagerService> logger)
    {
        _logger = logger;
    }

    // ═══════════════════════════════════════════════════════════
    // CONNECTION
    // ═══════════════════════════════════════════════════════════

    public void Initialize()
    {
        var res = SMTManagerAPIFactory.Initialize(null);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"MT5 API initialization failed: {res}", res);
        _logger.LogInformation("MT5 API factory initialized");
    }

    public void Connect(string server, ulong login, string password)
    {
        lock (_lock)
        {
            // Remember credentials up front (even if the connect attempt below fails)
            // so the auto-reconnect watchdog can keep retrying after a failed first connect.
            _lastServer = server;
            _lastLogin = login;
            _lastPassword = password;

            // Dispose any previous manager instance before creating a new one,
            // so its background pump thread doesn't linger.
            try { _manager?.Disconnect(); } catch { /* best-effort */ }

            _manager = SMTManagerAPIFactory.CreateManager(
                SMTManagerAPIFactory.ManagerAPIVersion, out var createRes);

            if (createRes != MTRetCode.MT_RET_OK || _manager == null)
                throw new MT5Exception($"Failed to create MT5 Manager: {createRes}", createRes);

            // The connection can drop ~1s after an initial successful authorization
            // and immediately re-establish itself (observed on flaky network paths).
            // Retry a few times with a short delay before giving up.
            //
            // The native Connect() call has no enforced timeout against a fully
            // black-holed address/port (as opposed to one that actively refuses —
            // those return MT_RET_ERR_NETWORK quickly). Without a bound here, a single
            // bad override (wrong IP/port) can block this call indefinitely while it
            // holds _lock — and _lock guards every trading/balance/position method in
            // this class, so one bad address freezes the whole API, not just reconnect.
            // Run each attempt on its own thread and cap how long we'll wait for it.
            const int maxAttempts = 4;
            var perAttemptTimeout = TimeSpan.FromSeconds(10);
            MTRetCode connectRes = MTRetCode.MT_RET_OK;
            var mgr = _manager;
            for (int attempt = 1; attempt <= maxAttempts; attempt++)
            {
                var connectTask = Task.Run(() => mgr.Connect(server, login, password, null,
                    CIMTManagerAPI.EnPumpModes.PUMP_MODE_FULL, 500000));

                if (connectTask.Wait(perAttemptTimeout))
                {
                    connectRes = connectTask.Result;
                }
                else
                {
                    // Give up waiting on this attempt; the abandoned task may still resolve
                    // on its own thread later, but we no longer block on it.
                    connectRes = MTRetCode.MT_RET_ERR_NETWORK;
                    _logger.LogWarning("MT5 Connect attempt {Attempt}/{Max} did not respond within {Timeout}s — treating as network failure",
                        attempt, maxAttempts, perAttemptTimeout.TotalSeconds);
                }

                if (connectRes == MTRetCode.MT_RET_OK)
                    break;

                _logger.LogWarning("MT5 Connect attempt {Attempt}/{Max} failed: {RetCode}", attempt, maxAttempts, connectRes);
                if (attempt < maxAttempts)
                    Thread.Sleep(2000);
            }

            if (connectRes != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"MT5 Connect failed: {connectRes}", connectRes);

            IsConnected = true;
            ManuallyDisconnected = false; // clear manual-disconnect flag on successful connect
            ConnectedServer = server;
            ConnectedLogin = login;
            _logger.LogInformation("Connected to MT5 server {Server} with login {Login}", server, login);

            // Start dealer module so we can process trading requests
            var dealerRes = _manager.DealerStart();
            _logger.LogInformation("DealerStart: {RetCode}", dealerRes);

            // Re-subscribe the deal sink so exact close prices are captured even after reconnect
            if (_registeredDealSink != null)
            {
                var sinkRes = _manager.DealSubscribe(_registeredDealSink);
                _logger.LogInformation("DealSubscribe (auto): {RetCode}", sinkRes);
            }
        }
    }

    /// <summary>
    /// Register a deal sink that receives OnDealAdd callbacks for every deal on the server.
    /// Called once by CopyTradingService; automatically re-subscribed on reconnect via Connect().
    /// </summary>
    public void RegisterDealSink(CIMTDealSink sink)
    {
        lock (_lock)
        {
            _registeredDealSink = sink;
            if (IsConnected && _manager != null)
            {
                var res = _manager.DealSubscribe(sink);
                _logger.LogInformation("DealSubscribe (manual): {RetCode}", res);
            }
        }
    }

    public void Disconnect(bool manual = false)
    {
        lock (_lock)
        {
            _manager?.Disconnect();
            IsConnected = false;
            if (manual) ManuallyDisconnected = true;
            _logger.LogInformation("Disconnected from MT5 server (manual={Manual})", manual);
        }
    }

    private void EnsureConnected()
    {
        if (!IsConnected || _manager == null)
            throw new InvalidOperationException("Not connected to MT5 server");
    }

    /// <summary>
    /// Lightweight connectivity check. Attempts a harmless API call to verify
    /// the MT5 Manager connection is alive. Marks IsConnected = false on failure.
    /// </summary>
    public bool Ping()
    {
        if (!IsConnected || _manager == null) return false;
        lock (_lock)
        {
            try
            {
                // TimeServer is the cheapest MT5 Manager API call
                var time = _manager.TimeServer();
                return time > 0;
            }
            catch (Exception ex)
            {
                _logger.LogWarning("MT5 Ping failed — marking disconnected: {Error}", ex.Message);
                IsConnected = false;
                return false;
            }
        }
    }

    /// <summary>
    /// Mark the connection as dead (called when an API call fails with a connection error).
    /// </summary>
    public void MarkDisconnected()
    {
        if (!IsConnected) return;
        lock (_lock)
        {
            IsConnected = false;
            _logger.LogWarning("MT5 connection marked as disconnected");
        }
    }

    /// <summary>
    /// Attempt reconnect using the last-used credentials.
    /// Returns true on success.
    /// </summary>
    public bool TryReconnect()
    {
        if (_lastServer == null || _lastPassword == null) return false;
        try
        {
            if (IsConnected) Disconnect();
            Connect(_lastServer, _lastLogin, _lastPassword);
            return true;
        }
        catch (Exception ex)
        {
            _logger.LogWarning("MT5 auto-reconnect failed: {Error}", ex.Message);
            return false;
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ACCOUNT INFO
    // ═══════════════════════════════════════════════════════════

    public AccountInfo GetAccountInfo(ulong login)
    {
        EnsureConnected();
        var account = _manager!.UserCreateAccount();
        if (account == null) throw new Exception("Failed to create account instance");

        account.Clear();
        var res = _manager.UserAccountRequest(login, account);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserAccountRequest failed: {res}", res);

        var info = new AccountInfo
        {
            Login = login,
            Balance = account.Balance(),
            Equity = account.Equity(),
            Margin = account.Margin(),
            MarginFree = account.MarginFree(),
            Credit = account.Credit()
        };

        // Get user details for name, leverage, currency
        try
        {
            var user = _manager.UserCreate();
            if (_manager.UserRequest(login, user) == MTRetCode.MT_RET_OK)
            {
                info.Name = user.Name();
                info.Email = user.EMail();
                info.Group = user.Group();
                info.Country = user.Country();
                info.Phone = user.Phone();
                info.Leverage = user.Leverage();
                // Currency comes from group config, set a default
                info.Currency = "USD";
            }
        }
        catch { /* User details not critical */ }

        account.Release();
        return info;
    }

    // ═══════════════════════════════════════════════════════════
    // USER MANAGEMENT
    // ═══════════════════════════════════════════════════════════

    public UserInfo UserGet(ulong login)
    {
        EnsureConnected();
        var user = _manager!.UserCreate();
        var res = _manager.UserRequest(login, user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequest failed: {res}", res);

        return MapUser(user);
    }

    public UserInfo UserAdd(string name, string group, ulong login, uint leverage,
        string masterPassword, string investorPassword,
        string? email = null, string? phone = null, string? country = null)
    {
        EnsureConnected();

        // When login=0 (auto-assign), find an available 6- or 7-digit login
        if (login == 0)
            login = FindAvailableLogin();

        var user = _manager!.UserCreate();
        user.Login(login);
        user.Name(name);
        user.Group(group);
        user.Rights(CIMTUser.EnUsersRights.USER_RIGHT_ENABLED);
        user.Leverage(leverage);
        if (email != null) user.EMail(email);
        if (phone != null) user.Phone(phone);
        if (country != null) user.Country(country);

        var res = _manager.UserAdd(user, masterPassword, investorPassword);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserAdd failed: {res}", res);

        _logger.LogInformation("User {Login} created in group {Group}", user.Login(), group);
        return MapUser(user);
    }

    // Returns an available 7-digit login in range 1000000–9999999.
    private ulong FindAvailableLogin()
    {
        var rng = new Random();

        for (int i = 0; i < 100; i++)
        {
            ulong candidate = (ulong)rng.Next(1000000, 10000000);
            var probe = _manager!.UserCreate();
            if (_manager.UserRequest(candidate, probe) != MTRetCode.MT_RET_OK)
                return candidate;
        }

        throw new InvalidOperationException("Could not find an available 7-digit MT5 login after 100 attempts.");
    }

    public void UserUpdate(ulong login, string? name = null, string? group = null,
        uint? leverage = null, string? email = null, string? phone = null, string? country = null)
    {
        EnsureConnected();
        var user = _manager!.UserCreate();
        var res = _manager.UserRequest(login, user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequest failed: {res}", res);

        if (name != null) user.Name(name);
        if (group != null) user.Group(group);
        if (leverage.HasValue) user.Leverage(leverage.Value);
        if (email != null) user.EMail(email);
        if (phone != null) user.Phone(phone);
        if (country != null) user.Country(country);

        res = _manager.UserUpdate(user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserUpdate failed: {res}", res);

        _logger.LogInformation("User {Login} updated", login);
    }

    public void UserDelete(ulong login)
    {
        EnsureConnected();
        var res = _manager!.UserDelete(login);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserDelete failed: {res}", res);
        _logger.LogInformation("User {Login} deleted", login);
    }

    public void UserPasswordChange(ulong login, string password, CIMTUser.EnUsersPasswords type)
    {
        EnsureConnected();
        var res = _manager!.UserPasswordChange(type, login, password);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserPasswordChange failed: {res}", res);
        _logger.LogInformation("Password changed for {Login} (type: {Type})", login, type);
    }

    private UserInfo MapUser(CIMTUser user)
    {
        return new UserInfo
        {
            Login = user.Login(),
            Name = user.Name(),
            Group = user.Group(),
            Leverage = user.Leverage(),
            Email = user.EMail(),
            Phone = user.Phone(),
            Country = user.Country(),
            Rights = user.Rights().ToString(),
            Balance = user.Balance(),
            Credit = user.Credit(),
            Registration = DateTimeOffset.FromUnixTimeSeconds(user.Registration()).UtcDateTime
        };
    }

    // ═══════════════════════════════════════════════════════════
    // BALANCE OPERATIONS
    // ═══════════════════════════════════════════════════════════

    public ulong BalanceOperation(ulong login, double amount, CIMTDeal.EnDealAction type, string comment)
    {
        EnsureConnected();
        var res = _manager!.DealerBalance(login, amount, (uint)type, comment, out ulong dealId);
        if (res != MTRetCode.MT_RET_REQUEST_DONE)
            throw new MT5Exception($"DealerBalance failed: {res}", res);

        _logger.LogInformation("{Type} {Amount} for login {Login}, deal {DealId}", type, amount, login, dealId);
        return dealId;
    }

    public ulong Deposit(ulong login, double amount, string comment = "API Deposit")
        => BalanceOperation(login, amount, CIMTDeal.EnDealAction.DEAL_BALANCE, comment);

    public ulong Withdraw(ulong login, double amount, string comment = "API Withdrawal")
        => BalanceOperation(login, -Math.Abs(amount), CIMTDeal.EnDealAction.DEAL_BALANCE, comment);

    public ulong CreditIn(ulong login, double amount, string comment = "API Credit")
        => BalanceOperation(login, amount, CIMTDeal.EnDealAction.DEAL_CREDIT, comment);

    public ulong CreditOut(ulong login, double amount, string comment = "API Credit Removal")
        => BalanceOperation(login, -Math.Abs(amount), CIMTDeal.EnDealAction.DEAL_CREDIT, comment);

    public ulong Bonus(ulong login, double amount, string comment = "API Bonus")
        => BalanceOperation(login, amount, CIMTDeal.EnDealAction.DEAL_BONUS, comment);

    public ulong Correction(ulong login, double amount, string comment = "API Correction")
        => BalanceOperation(login, amount, CIMTDeal.EnDealAction.DEAL_CORRECTION, comment);

    public (ulong withdrawDealId, ulong depositDealId) Transfer(ulong fromLogin, ulong toLogin, double amount)
    {
        var wid = Withdraw(fromLogin, amount, $"Transfer to {toLogin}");
        var did = Deposit(toLogin, amount, $"Transfer from {fromLogin}");
        return (wid, did);
    }

    // ═══════════════════════════════════════════════════════════
    // TICK / PRICE
    // ═══════════════════════════════════════════════════════════

    /// <summary>Get last tick (bid/ask) for a symbol</summary>
    public (double bid, double ask) GetTickPrice(string symbol)
    {
        EnsureConnected();
        var res = _manager!.TickLast(symbol, out MTTickShort tick);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"TickLast failed: {res}", res);
        return (tick.bid, tick.ask);
    }

    /// <summary>Get order history for a login (completed/cancelled orders)</summary>
    public List<object> GetOrderHistory(ulong login, int days = 7)
    {
        EnsureConnected();
        var orders = _manager!.OrderCreateArray();
        var from = new DateTimeOffset(DateTime.UtcNow.AddDays(-days)).ToUnixTimeSeconds();
        var to = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();
        var res = _manager.HistoryRequest(login, from, to, orders);
        if (res != MTRetCode.MT_RET_OK)
        {
            _logger.LogWarning("HistoryRequest failed: {Res}", res);
            return new List<object>();
        }

        var result = new List<object>();
        for (uint i = 0; i < orders.Total(); i++)
        {
            var o = orders.Next(i);
            result.Add(new
            {
                ticket = o.Order(),
                login = o.Login(),
                symbol = o.Symbol(),
                type = o.Type().ToString(),
                state = o.State().ToString(),
                timeSetup = DateTimeOffset.FromUnixTimeSeconds(o.TimeSetup()).DateTime,
                timeDone = DateTimeOffset.FromUnixTimeSeconds(o.TimeDone()).DateTime,
                volumeInitial = SMTMath.VolumeToDouble(o.VolumeInitial()),
                volumeCurrent = SMTMath.VolumeToDouble(o.VolumeCurrent()),
                priceOrder = o.PriceOrder(),
                priceCurrent = o.PriceCurrent(),
                priceTrigger = o.PriceTrigger(),
                comment = o.Comment(),
                reason = o.Reason().ToString(),
                positionID = o.PositionID()
            });
        }
        return result;
    }

    /// <summary>Inspect CIMTRequest methods via reflection</summary>
    public List<string> GetRequestMethods()
    {
        EnsureConnected();
        var request = _manager!.RequestCreate();
        var type = request.GetType();
        var methods = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName)
            .Select(m => $"{m.Name}({string.Join(", ", m.GetParameters().Select(p => $"{p.ParameterType.Name} {p.Name}"))})")
            .Distinct().OrderBy(m => m).ToList();
        request.Release();
        request.Dispose();
        return methods;
    }

    /// <summary>Get full user config via reflection</summary>
    public object GetUserConfig(ulong login)
    {
        EnsureConnected();
        var user = _manager!.UserCreate();
        var res = _manager.UserRequest(login, user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequest '{login}' failed: {res}", res);

        var type = user.GetType();
        var getters = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 &&
                   m.ReturnType != typeof(void) && m.Name != "GetType" &&
                   m.Name != "GetHashCode" && m.Name != "GetNative" &&
                   m.Name != "ToString" && m.Name != "Dispose" &&
                   !m.Name.StartsWith("ApiData") && !m.Name.StartsWith("Cert"))
            .Select(m =>
            {
                try
                {
                    var val = m.Invoke(user, null);
                    // Include raw numeric value for flag fields
                    if (m.ReturnType.IsEnum)
                        return new { name = m.Name, value = $"{val} ({Convert.ToUInt64(val)})" };
                    return new { name = m.Name, value = val?.ToString() ?? "null" };
                }
                catch { return new { name = m.Name, value = "error" }; }
            })
            .Where(x => x.value != "error" && x.value != "0" && x.value != "" && x.value != "null" && x.value != " (0)")
            .OrderBy(x => x.name)
            .ToList();

        user.Release();
        user.Dispose();
        return new { login, fields = getters };
    }

    /// <summary>Inspect current manager configuration</summary>
    public object GetManagerConfig()
    {
        EnsureConnected();
        var mgr = _manager!.ManagerCreate();
        var res = _manager.ManagerCurrent(mgr);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"ManagerCurrent failed: {res}", res);

        var type = mgr.GetType();
        var getters = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 &&
                   m.ReturnType != typeof(void) && m.Name != "GetType" && m.Name != "GetHashCode" &&
                   m.Name != "GetNative" && m.Name != "ToString" && m.Name != "Dispose" &&
                   !m.Name.StartsWith("ApiData") && !m.Name.StartsWith("Access"))
            .Select(m =>
            {
                try
                {
                    var val = m.Invoke(mgr, null);
                    return new { name = m.Name, value = val?.ToString() ?? "null" };
                }
                catch { return new { name = m.Name, value = "error" }; }
            })
            .Where(x => x.value != "error")
            .OrderBy(x => x.name)
            .ToList();

        mgr.Release();
        mgr.Dispose();
        return new { fields = getters };
    }

    /// <summary>Inspect group configuration</summary>
    public object GetGroupConfig(string groupName)
    {
        EnsureConnected();
        var group = _manager!.GroupCreate();
        var res = _manager.GroupRequest(groupName, group);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"GroupRequest failed: {res}", res);

        // Get all zero-arg getter methods via reflection to see the group config
        var type = group.GetType();
        var getters = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 &&
                   m.ReturnType != typeof(void) && m.Name != "GetType" && m.Name != "GetHashCode" &&
                   m.Name != "GetNative" && m.Name != "ToString" && m.Name != "Dispose" &&
                   !m.Name.StartsWith("Symbol") && !m.Name.StartsWith("Commission") &&
                   !m.Name.StartsWith("Tier") && !m.Name.StartsWith("ApiData"))
            .Select(m =>
            {
                try
                {
                    var val = m.Invoke(group, null);
                    return new { name = m.Name, value = val?.ToString() ?? "null" };
                }
                catch { return new { name = m.Name, value = "error" }; }
            })
            .Where(x => x.value != "error")
            .OrderBy(x => x.name)
            .ToList();

        group.Release();
        group.Dispose();
        return new { groupName, fields = getters };
    }

    // ═══════════════════════════════════════════════════════════
    // TRADING
    // ═══════════════════════════════════════════════════════════

    public uint SendOrder(ulong login, CIMTOrder.EnOrderType type, string symbol, double lots, double price = 0, string comment = "", double sl = 0, double tp = 0)
    {
        EnsureConnected();
        lock (_lock)
        {
            var request = _manager!.RequestCreate();
            if (request == null) throw new Exception("Failed to create trade request");

            try
            {
                // Get symbol digits for proper price precision
                var symInfo = _manager.SymbolCreate();
                uint symDigits = 5; // default
                if (symInfo != null && _manager.SymbolGet(symbol, symInfo) == MTRetCode.MT_RET_OK)
                {
                    symDigits = symInfo.Digits();
                    symInfo.Release();
                    symInfo.Dispose();
                }

                // Get current tick price
                var (bid, ask) = GetTickPrice(symbol);

                // Determine execution price
                double execPrice = price > 0 ? price :
                    (type == CIMTOrder.EnOrderType.OP_BUY || type == CIMTOrder.EnOrderType.OP_BUY_LIMIT ||
                     type == CIMTOrder.EnOrderType.OP_BUY_STOP) ? ask : bid;

                // Set request fields - DigitsSet MUST be set before PriceOrder
                // Without digits, prices are truncated to 0 decimal places
                request.Login(login);
                request.SourceLogin(ConnectedLogin);
                request.Symbol(symbol);
                request.Type(type);
                request.DigitsSet(symDigits);
                request.PriceOrder(execPrice);

                // SL / TP — set on the initial request so they appear immediately
                if (sl > 0) request.PriceSL(sl);
                if (tp > 0) request.PriceTP(tp);

                if (type == CIMTOrder.EnOrderType.OP_BUY || type == CIMTOrder.EnOrderType.OP_SELL)
                {
                    // Market order via dealer
                    request.Action(CIMTRequest.EnTradeActions.TA_DEALER_FIRST);
                    request.TypeFill(CIMTOrder.EnOrderFilling.ORDER_FILL_FOK);
                }
                else
                {
                    // Pending order
                    request.Action(CIMTRequest.EnTradeActions.TA_DEALER_ORD_PENDING);
                    request.TypeFill(CIMTOrder.EnOrderFilling.ORDER_FILL_RETURN);
                }

                request.Volume(SMTMath.VolumeToInt(lots));

                // Set comment on the trade (visible in MT5 terminal)
                if (!string.IsNullOrEmpty(comment))
                    request.Comment(comment);

                _logger.LogInformation("SendOrder: {Type} {Lots} {Symbol} at {Price} SL={SL} TP={TP} for login={Login} comment={Comment}",
                    type, lots, symbol, execPrice, sl, tp, login, comment);

                // Send the dealing request
                var res = _manager.DealerSend(request, null, out uint id);

                if (res != MTRetCode.MT_RET_OK)
                    throw new MT5Exception($"DealerSend failed: {res}", res);

                _logger.LogInformation("SendOrder: Success, id={Id}", id);
                return id;
            }
            finally
            {
                request.Release();
                request.Dispose();
            }
        }
    }

    /// <summary>
    /// Modify an open position to set/update SL and TP.
    /// Pass 0 to leave a value unchanged (0 = remove that level from MT5's perspective).
    /// </summary>
    public void ModifyPositionSLTP(ulong login, ulong ticket, string symbol, double sl, double tp)
    {
        EnsureConnected();
        lock (_lock)
        {
            var symInfo = _manager!.SymbolCreate();
            uint digits = 5;
            if (symInfo != null && _manager.SymbolGet(symbol, symInfo) == MTRetCode.MT_RET_OK)
            {
                digits = symInfo.Digits();
                symInfo.Release();
                symInfo.Dispose();
            }

            // Fetch current position to get live open price (needed by some brokers)
            var arr = _manager.PositionCreateArray();
            double openPrice = 0;
            if (_manager.PositionGet(login, arr) == MTRetCode.MT_RET_OK)
            {
                for (uint i = 0; i < arr.Total(); i++)
                {
                    var p = arr.Next(i);
                    if (p.Position() == ticket) { openPrice = p.PriceOpen(); break; }
                }
            }

            var request = _manager.RequestCreate();
            if (request == null) throw new Exception("Failed to create modify request");
            try
            {
                request.Login(login);
                request.SourceLogin(ConnectedLogin);
                request.Symbol(symbol);
                request.Action(CIMTRequest.EnTradeActions.TA_DEALER_POS_MODIFY);
                request.Position(ticket);
                request.DigitsSet(digits);
                if (openPrice > 0) request.PriceOrder(openPrice);
                request.PriceSL(sl);
                request.PriceTP(tp);

                _logger.LogInformation("ModifyPositionSLTP: ticket={T} login={L} symbol={S} SL={SL} TP={TP}", ticket, login, symbol, sl, tp);

                var res = _manager.DealerSend(request, null, out uint id);
                if (res != MTRetCode.MT_RET_OK)
                    _logger.LogWarning("ModifyPositionSLTP DealerSend failed: {Res} ticket={T} login={L}", res, ticket, login);
                else
                    _logger.LogInformation("ModifyPositionSLTP: success id={Id}", id);
            }
            finally
            {
                request.Release();
                request.Dispose();
            }
        }
    }

    public uint Buy(ulong login, string symbol, double lots, double price = 0)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_BUY, symbol, lots, price);

    /// <summary>Close a position by ticket (uses current market price)</summary>
    public uint ClosePosition(ulong login, ulong ticket)
        => ClosePositionAtPrice(login, ticket, 0);

    /// <summary>Close a position by ticket at a specific price (0 = use current market price). Pass volume to close only part of the position (0 = close in full).</summary>
    public uint ClosePositionAtPrice(ulong login, ulong ticket, double atPrice, string comment = "", double volume = 0)
    {
        EnsureConnected();
        lock (_lock)
        {
            // Get all positions for the login and find the one with matching ticket
            var positions = GetPositions(login);
            var targetPos = positions.FirstOrDefault(p => p.Ticket == ticket);
            if (targetPos == null)
                throw new MT5Exception($"Position {ticket} not found for login {login}", MTRetCode.MT_RET_ERR_NOTFOUND);

            // Validate and resolve the close volume (0 / >= full position volume => close in full)
            double closeVolume = targetPos.Volume;
            if (volume > 0)
            {
                if (volume > targetPos.Volume + 0.0000001)
                    throw new MT5Exception($"Close volume {volume} exceeds position volume {targetPos.Volume}", MTRetCode.MT_RET_REQUEST_INVALID_VOLUME);
                closeVolume = volume;
            }

            var symbol = targetPos.Symbol;
            var isBuy = targetPos.Action == "BUY";
            var closeType = isBuy ? CIMTOrder.EnOrderType.OP_SELL : CIMTOrder.EnOrderType.OP_BUY;

            // Get symbol digits
            var symInfo = _manager!.SymbolCreate();
            uint digits = 5;
            if (symInfo != null && _manager.SymbolGet(symbol, symInfo) == MTRetCode.MT_RET_OK)
            {
                digits = symInfo.Digits();
                symInfo.Release();
                symInfo.Dispose();
            }

            // Use specified price or fall back to current market price
            double closePrice;
            if (atPrice > 0)
            {
                closePrice = atPrice;
                _logger.LogInformation("ClosePositionAtPrice: Using master close price {Price} for ticket {Ticket}",
                    atPrice, ticket);
            }
            else
            {
                var (bid, ask) = GetTickPrice(symbol);
                closePrice = isBuy ? bid : ask;
            }

            var request = _manager.RequestCreate();
            if (request == null) throw new Exception("Failed to create trade request");

            try
            {
                request.Login(login);
                request.SourceLogin(ConnectedLogin);
                request.Symbol(symbol);
                request.Type(closeType);
                request.Position(ticket);
                request.Action(CIMTRequest.EnTradeActions.TA_DEALER_FIRST);
                request.TypeFill(CIMTOrder.EnOrderFilling.ORDER_FILL_FOK);
                request.DigitsSet(digits);
                request.PriceOrder(closePrice);
                request.Volume(SMTMath.VolumeToInt(closeVolume));

                // Set comment on the close trade (visible in MT5 terminal)
                if (!string.IsNullOrEmpty(comment))
                    request.Comment(comment);

                _logger.LogInformation("ClosePosition: Closing ticket {Ticket} {Type} {Vol}/{TotalVol} {Symbol} at {Price} comment={Comment}",
                    ticket, closeType, closeVolume, targetPos.Volume, symbol, closePrice, comment);

                var sendRes = _manager.DealerSend(request, null, out uint id);
                _logger.LogInformation("ClosePosition: DealerSend={RetCode}, id={Id}", sendRes, id);

                if (sendRes != MTRetCode.MT_RET_OK)
                    throw new MT5Exception($"DealerSend failed: {sendRes}", sendRes);

                return id;
            }
            finally
            {
                request.Release();
                request.Dispose();
            }
        }
    }

    public uint Sell(ulong login, string symbol, double lots, double price = 0)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_SELL, symbol, lots, price);

    public uint BuyLimit(ulong login, string symbol, double lots, double price)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_BUY_LIMIT, symbol, lots, price);

    public uint SellLimit(ulong login, string symbol, double lots, double price)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_SELL_LIMIT, symbol, lots, price);

    public uint BuyStop(ulong login, string symbol, double lots, double price)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_BUY_STOP, symbol, lots, price);

    public uint SellStop(ulong login, string symbol, double lots, double price)
        => SendOrder(login, CIMTOrder.EnOrderType.OP_SELL_STOP, symbol, lots, price);

    /// <summary>Diagnostic: test trade with full Result* logging + DealerGet polling</summary>
    public object TestSendOrder(ulong login, CIMTOrder.EnOrderType type, string symbol, double lots,
        CIMTRequest.EnTradeActions action, CIMTOrder.EnOrderFilling fill)
    {
        EnsureConnected();
        var request = _manager!.RequestCreate();
        if (request == null) throw new Exception("Failed to create trade request");

        try
        {
            // Get current price
            var (bid, ask) = GetTickPrice(symbol);
            double execPrice = (type == CIMTOrder.EnOrderType.OP_BUY) ? ask : bid;

            request.Login(login);
            request.SourceLogin(ConnectedLogin);
            request.Action(action);
            request.TypeFill(fill);
            request.Type(type);
            request.Volume(SMTMath.VolumeToInt(lots));
            request.Symbol(symbol);
            request.PriceOrder(execPrice);

            // Also try VolumeExt (extended volume: 1 lot = 10^8)
            ulong volumeOld = SMTMath.VolumeToInt(lots);
            ulong volumeExt = (ulong)(lots * 100000000.0);
            request.VolumeExt(volumeExt);

            // Use DealerSink callback to capture result
            var sink = new DealerSinkCallback();
            var res = _manager.DealerSend(request, sink, out uint id);

            // Read Result* fields from the request object immediately
            var resultRetcode = request.ResultRetcode();
            var resultDeal = request.ResultDeal();
            var resultOrder = request.ResultOrder();
            var resultPrice = request.ResultPrice();
            var resultVolume = request.ResultVolume();
            var resultComment = request.ResultComment();

            // Wait for callback
            bool gotResult = sink.WaitForResult(3000);

            // Also try DealerGet
            Thread.Sleep(500);
            string dealerGetInfo = "skipped";
            try
            {
                var getRequest = _manager.RequestCreate();
                var getRes = _manager.DealerGet(getRequest);
                dealerGetInfo = $"GetRes={getRes}, Retcode={getRequest.ResultRetcode()}, Deal={getRequest.ResultDeal()}, Order={getRequest.ResultOrder()}, Login={getRequest.Login()}, Symbol={getRequest.Symbol()}, Action={getRequest.Action()}";
                getRequest.Release();
                getRequest.Dispose();
            }
            catch (Exception ex) { dealerGetInfo = $"Error: {ex.Message}"; }

            var positions = GetPositions(login);
            var requestedPositions = GetPositionsViaRequest(login);

            return new
            {
                returnCode = res.ToString(),
                requestId = id,
                actionUsed = action.ToString(),
                fillUsed = fill.ToString(),
                priceSent = execPrice,
                bidAtSend = bid,
                askAtSend = ask,
                volumeOld,
                volumeExt,
                resultRetcode = resultRetcode.ToString(),
                resultDeal,
                resultOrder,
                resultPrice,
                resultVolume,
                resultComment,
                // DealerGet result
                dealerGetInfo,
                // Sink callback results
                sinkAnswerReceived = sink.AnswerReceived,
                sinkResultReceived = sink.ResultReceived,
                sinkGotResult = gotResult,
                sinkAnswerInfo = sink.AnswerInfo,
                sinkResultInfo = sink.ResultInfo,
                sinkCallbackLog = sink.CallbackLog,
                // Positions
                positionsFromPump = positions.Count,
                positionsFromRequest = requestedPositions.Count,
                pumpPositions = positions.Select(p => new { p.Ticket, p.Symbol, p.Action, p.Volume, p.PriceOpen }),
                requestPositions = requestedPositions.Select(p => new { p.Ticket, p.Symbol, p.Action, p.Volume, p.PriceOpen })
            };
        }
        finally
        {
            request.Release();
            request.Dispose();
        }
    }

    /// <summary>Attempt to place trade via direct OrderAdd (bypassing dealer)</summary>
    public object TestOrderAdd(ulong login, CIMTOrder.EnOrderType type, string symbol, double lots)
    {
        EnsureConnected();
        var order = _manager!.OrderCreate();
        if (order == null) throw new Exception("Failed to create order");

        try
        {
            var (bid, ask) = GetTickPrice(symbol);
            double execPrice = (type == CIMTOrder.EnOrderType.OP_BUY) ? ask : bid;

            order.Login(login);
            order.Symbol(symbol);
            order.Type((uint)type);
            order.VolumeInitial(SMTMath.VolumeToInt(lots));
            order.PriceOrder(execPrice);
            order.TypeFill((uint)CIMTOrder.EnOrderFilling.ORDER_FILL_FOK);
            order.TypeTime((uint)CIMTOrder.EnOrderTime.ORDER_TIME_GTC);
            order.Comment("API Direct Order");

            var res = _manager.OrderAdd(order);

            Thread.Sleep(500);
            var positions = GetPositions(login);

            // Get the order methods to see what's available
            var orderMethods = order.GetType().GetMethods(BindingFlags.Public | BindingFlags.Instance)
                .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 && m.Name.StartsWith("State"))
                .Select(m => {
                    try { return $"{m.Name}()={m.Invoke(order, null)}"; }
                    catch { return $"{m.Name}()=error"; }
                }).ToList();

            return new
            {
                returnCode = res.ToString(),
                returnCodeInt = (int)res,
                orderTicket = order.Order(),
                orderState = order.State().ToString(),
                priceSent = execPrice,
                volumeInt = SMTMath.VolumeToInt(lots),
                orderMethodResults = orderMethods,
                positionsAfter = positions.Count,
                positions = positions.Select(p => new { p.Ticket, p.Symbol, p.Action, p.Volume, p.PriceOpen })
            };
        }
        finally
        {
            order.Release();
            order.Dispose();
        }
    }

    // ═══════════════════════════════════════════════════════════
    // POSITIONS
    // ═══════════════════════════════════════════════════════════

    /// <summary>
    /// Bulk-fetch positions for multiple logins in a SINGLE lock scope.
    /// Critical for high-capacity (1000+ accounts) — avoids N lock acquisitions.
    /// Returns a dictionary keyed by login.
    /// </summary>
    public Dictionary<ulong, List<PositionInfo>> GetAllPositionsBulk(IEnumerable<ulong> logins)
    {
        EnsureConnected();
        var result = new Dictionary<ulong, List<PositionInfo>>();
        lock (_lock)
        {
            var arr = _manager!.PositionCreateArray();
            foreach (var login in logins)
            {
                arr.Clear();
                var res = _manager.PositionGet(login, arr);
                if (res != MTRetCode.MT_RET_OK) continue;

                var list = new List<PositionInfo>((int)arr.Total());
                for (uint i = 0; i < arr.Total(); i++)
                    list.Add(MapPosition(arr.Next(i)));
                result[login] = list;
            }
        }
        return result;
    }

    public List<PositionInfo> GetPositions(ulong login)
    {
        EnsureConnected();
        var arr = _manager!.PositionCreateArray();
        var res = _manager.PositionGet(login, arr);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"PositionGet failed: {res}", res);

        var positions = new List<PositionInfo>();
        for (uint i = 0; i < arr.Total(); i++)
        {
            var p = arr.Next(i);
            positions.Add(MapPosition(p));
        }
        return positions;
    }

    /// <summary>Get positions via server request (not pump cache)</summary>
    public List<PositionInfo> GetPositionsViaRequest(ulong login)
    {
        EnsureConnected();
        var arr = _manager!.PositionCreateArray();
        var res = _manager.PositionRequest(login, arr);
        if (res != MTRetCode.MT_RET_OK)
        {
            _logger.LogWarning("PositionRequest failed: {Res}", res);
            return new List<PositionInfo>();
        }

        var positions = new List<PositionInfo>();
        for (uint i = 0; i < arr.Total(); i++)
        {
            var p = arr.Next(i);
            positions.Add(MapPosition(p));
        }
        return positions;
    }

    public PositionInfo GetPositionByTicket(ulong ticket)
    {
        EnsureConnected();
        var pos = _manager!.PositionCreate();
        var res = _manager.PositionGetByTicket(ticket, pos);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"PositionGetByTicket failed: {res}", res);
        return MapPosition(pos);
    }

    private PositionInfo MapPosition(CIMTPosition p)
    {
        return new PositionInfo
        {
            Ticket = p.Position(),
            Login = p.Login(),
            Symbol = p.Symbol(),
            Action = (int)p.Action() == 0 ? "BUY" : "SELL",
            Volume = (double)p.Volume() / 10000.0,
            PriceOpen = p.PriceOpen(),
            PriceCurrent = p.PriceCurrent(),
            PriceSL = p.PriceSL(),
            PriceTP = p.PriceTP(),
            Profit = p.Profit(),
            Swap = p.Storage(),
            OpenTime = DateTimeOffset.FromUnixTimeSeconds(p.TimeCreate()).UtcDateTime
        };
    }

    // ═══════════════════════════════════════════════════════════
    // DEALS / HISTORY
    // ═══════════════════════════════════════════════════════════

    public List<DealInfo> GetDeals(ulong login, long fromUnix, long toUnix)
    {
        EnsureConnected();

        // MT5 requires history to be loaded before accessing deals
        // First, request history to ensure deal data is available
        var histOrders = _manager!.OrderCreateArray();
        var histRes = _manager.HistoryRequest(login, fromUnix, toUnix, histOrders);
        if (histRes != MTRetCode.MT_RET_OK)
            _logger.LogWarning("HistoryRequest pre-load for deals returned: {Res} (login {Login})", histRes, login);

        var arr = _manager!.DealCreateArray();
        var res = _manager.DealRequest(login, fromUnix, toUnix, arr);
        if (res == MTRetCode.MT_RET_ERR_NOTFOUND)
        {
            _logger.LogInformation("DealRequest returned NOTFOUND for login {Login} — no deals in range", login);
            return new List<DealInfo>();
        }
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"DealRequest failed: {res}", res);

        var deals = new List<DealInfo>();
        for (uint i = 0; i < arr.Total(); i++)
        {
            var d = arr.Next(i);
            deals.Add(MapDeal(d));
        }
        return deals;
    }

    public List<DealInfo> GetDeals(ulong login, int days = 30)
    {
        var from = new DateTimeOffset(DateTime.UtcNow.AddDays(-days)).ToUnixTimeSeconds();
        var to = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();
        return GetDeals(login, from, to);
    }

    /// <summary>
    /// Fetch the exact execution price of a position's closing deal directly from the MT5 server.
    /// Searches the last 5 minutes of deal history for ENTRY_OUT (1) or ENTRY_OUT_BY (3) deals
    /// matching the given positionTicket. Returns 0 if no closing deal is found.
    /// This is the reliable fallback when the pump deal sink fires after close detection.
    /// </summary>
    public double GetMasterClosePrice(ulong masterLogin, ulong positionTicket)
    {
        EnsureConnected();
        lock (_lock)
        {
            var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
            var from = now - 300; // search last 5 minutes

            var histOrders = _manager!.OrderCreateArray();
            _manager.HistoryRequest(masterLogin, from, now + 60, histOrders);

            var arr = _manager.DealCreateArray();
            var res = _manager.DealRequest(masterLogin, from, now + 60, arr);
            if (res != MTRetCode.MT_RET_OK && res != MTRetCode.MT_RET_ERR_NOTFOUND)
            {
                _logger.LogWarning("GetMasterClosePrice: DealRequest failed {Res} for login {Login}", res, masterLogin);
                return 0;
            }

            for (uint i = 0; i < arr.Total(); i++)
            {
                var d = arr.Next(i);
                var entry = d.Entry();
                if ((entry == 1 || entry == 3) && d.PositionID() == positionTicket && d.Price() > 0)
                {
                    var price = d.Price();
                    _logger.LogInformation(
                        "◎ DEAL HISTORY master={Login} posId={PosId} exactClosePrice={Price} (fallback query)",
                        masterLogin, positionTicket, price);
                    return price;
                }
            }

            _logger.LogWarning("GetMasterClosePrice: no closing deal found for login={Login} posId={PosId}", masterLogin, positionTicket);
            return 0;
        }
    }

    /// <summary>Delete a single deal from MT5 by ticket number. Throws MT5Exception on failure.</summary>
    public void DeleteDeal(ulong ticket)
    {
        EnsureConnected();
        var res = _manager!.DealDelete(ticket);
        _logger.LogInformation("DealDelete ticket={Ticket} result={Result}", ticket, res);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"DealDelete failed: {res}", res);
    }

    /// <summary>Delete multiple deals from MT5. Returns per-ticket (ticket, success, message).</summary>
    public List<(ulong Ticket, bool Success, string Message)> BatchDeleteDeals(ulong[] tickets)
    {
        EnsureConnected();
        var results = new List<(ulong, bool, string)>();
        foreach (var ticket in tickets)
        {
            try
            {
                var res = _manager!.DealDelete(ticket);
                _logger.LogInformation("DealDelete ticket={Ticket} result={Result}", ticket, res);
                bool ok = res == MTRetCode.MT_RET_OK;
                results.Add((ticket, ok, res.ToString()));
            }
            catch (Exception ex)
            {
                results.Add((ticket, false, ex.Message));
            }
        }
        return results;
    }

    private DealInfo MapDeal(CIMTDeal d)
    {
        return new DealInfo
        {
            DealId = d.Deal(),
            PositionId = d.PositionID(),
            OrderId = d.Order(),
            Time = DateTimeOffset.FromUnixTimeSeconds(d.Time()).UtcDateTime,
            Action = d.Action().ToString(),
            Entry = d.Entry().ToString(),
            Symbol = d.Symbol(),
            Volume = (double)d.Volume() / 10000.0,
            Price = d.Price(),
            PricePosition = d.PricePosition(),
            Profit = d.Profit(),
            Swap = d.Storage(),
            Commission = d.Commission(),
            Comment = d.Comment(),
            Reason = d.Reason().ToString()
        };
    }

    // ═══════════════════════════════════════════════════════════
    // ORDERS (PENDING)
    // ═══════════════════════════════════════════════════════════

    public List<OrderInfo> GetOrders(ulong login)
    {
        EnsureConnected();
        var arr = _manager!.OrderCreateArray();
        var res = _manager.OrderGetOpen(login, arr);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"OrderGetOpen failed: {res}", res);

        var orders = new List<OrderInfo>();
        for (uint i = 0; i < arr.Total(); i++)
        {
            var o = arr.Next(i);
            orders.Add(MapOrder(o));
        }
        return orders;
    }

    private OrderInfo MapOrder(CIMTOrder o)
    {
        return new OrderInfo
        {
            Ticket = o.Order(),
            Login = o.Login(),
            Symbol = o.Symbol(),
            Type = o.Type().ToString(),
            Volume = (double)o.VolumeInitial() / 10000.0,
            VolumeCurrent = (double)o.VolumeCurrent() / 10000.0,
            PriceOrder = o.PriceOrder(),
            PriceTrigger = o.PriceTrigger(),
            PriceSL = o.PriceSL(),
            PriceTP = o.PriceTP(),
            State = o.State().ToString(),
            TimeSetup = DateTimeOffset.FromUnixTimeSeconds(o.TimeSetup()).UtcDateTime,
            Comment = o.Comment()
        };
    }

    // ═══════════════════════════════════════════════════════════
    // SYMBOLS
    // ═══════════════════════════════════════════════════════════

    public List<SymbolInfo> GetSymbols()
    {
        EnsureConnected();
        var symbols = new List<SymbolInfo>();
        var total = _manager!.SymbolTotal();
        for (uint i = 0; i < total; i++)
        {
            var sym = _manager.SymbolCreate();
            if (_manager.SymbolNext(i, sym) == MTRetCode.MT_RET_OK)
                symbols.Add(MapSymbol(sym));
        }
        return symbols;
    }

    /// <summary>Get full symbol config via reflection</summary>
    public object GetSymbolConfig(string name)
    {
        EnsureConnected();
        var sym = _manager!.SymbolCreate();
        var res = _manager.SymbolGet(name, sym);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"SymbolGet '{name}' failed: {res}", res);

        var type = sym.GetType();
        var getters = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 &&
                   m.ReturnType != typeof(void) && m.Name != "GetType" &&
                   m.Name != "GetHashCode" && m.Name != "GetNative" &&
                   m.Name != "ToString" && m.Name != "Dispose" &&
                   !m.Name.StartsWith("ApiData") && !m.Name.StartsWith("Session"))
            .Select(m =>
            {
                try
                {
                    var val = m.Invoke(sym, null);
                    return new { name = m.Name, value = val?.ToString() ?? "null" };
                }
                catch { return new { name = m.Name, value = "error" }; }
            })
            .Where(x => x.value != "0" && x.value != "" && x.value != "null" && x.value != "error")
            .OrderBy(x => x.name)
            .ToList();

        sym.Release();
        sym.Dispose();
        return new { symbol = name, fields = getters };
    }

    public SymbolInfo GetSymbol(string name)
    {
        EnsureConnected();
        var sym = _manager!.SymbolCreate();
        var res = _manager.SymbolGet(name, sym);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"SymbolGet '{name}' failed: {res}", res);
        return MapSymbol(sym);
    }

    public TickInfo GetTick(string symbol)
    {
        EnsureConnected();
        var sym = _manager!.SymbolCreate();
        var res = _manager.SymbolGet(symbol, sym);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"SymbolGet '{symbol}' failed: {res}", res);

        // Get live price by reading a position or using symbol market data
        // The ManagerAPI tick methods vary by version — use position-based fallback
        return new TickInfo
        {
            Symbol = symbol,
            Bid = 0,
            Ask = 0,
            Last = 0,
            Volume = 0,
            Time = DateTime.UtcNow
        };
    }

    private SymbolInfo MapSymbol(CIMTConSymbol s)
    {
        return new SymbolInfo
        {
            Name = s.Symbol(),
            Path = s.Path(),
            Description = s.Description(),
            CurrencyBase = s.CurrencyBase(),
            CurrencyProfit = s.CurrencyProfit(),
            Digits = s.Digits(),
            ContractSize = s.ContractSize(),
            VolumeMin = (double)s.VolumeMin() / 10000.0,
            VolumeMax = (double)s.VolumeMax() / 10000.0,
            VolumeStep = (double)s.VolumeStep() / 10000.0,
            SpreadBalance = (int)s.Spread(),
            TradeMode = s.TradeMode().ToString()
        };
    }

    // ═══════════════════════════════════════════════════════════
    // USERS BY GROUP
    // ═══════════════════════════════════════════════════════════

    /// <summary>Get all users in a specific MT5 group (with balance info)</summary>
    public List<UserInfo> GetUsersByGroup(string group)
    {
        EnsureConnected();
        var users = _manager!.UserCreateArray();
        var res = _manager.UserRequestArray(group, users);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequestArray failed for group '{group}': {res}", res);

        var result = new List<UserInfo>((int)users.Total());
        // Also fetch account info for balances
        var accounts = _manager.UserCreateAccountArray();
        var acctRes = _manager.UserAccountRequestArray(group, accounts);
        var balanceMap = new Dictionary<ulong, (double balance, double equity)>();
        if (acctRes == MTRetCode.MT_RET_OK)
        {
            for (uint i = 0; i < accounts.Total(); i++)
            {
                var acct = accounts.Next(i);
                balanceMap[acct.Login()] = (acct.Balance(), acct.Equity());
            }
        }

        for (uint i = 0; i < users.Total(); i++)
        {
            var u = users.Next(i);
            var info = MapUser(u);
            if (balanceMap.TryGetValue(info.Login, out var bal))
            {
                info.Balance = bal.balance;
            }
            result.Add(info);
        }
        _logger.LogInformation("GetUsersByGroup '{Group}': {Count} users", group, result.Count);
        return result;
    }

    // ═══════════════════════════════════════════════════════════
    // GROUPS
    // ═══════════════════════════════════════════════════════════

    public List<string> GetGroups()
    {
        EnsureConnected();
        var groups = new List<string>();
        var group = _manager!.GroupCreate();
        uint index = 0;
        while (_manager.GroupNext(index++, group) == MTRetCode.MT_RET_OK)
        {
            groups.Add(group.Group());
        }
        return groups;
    }

    // ═══════════════════════════════════════════════════════════
    // SERVER TIME
    // ═══════════════════════════════════════════════════════════

    public DateTime ServerTime()
    {
        EnsureConnected();
        return DateTime.UtcNow; // MT5 server time approximated via local UTC
    }

    // ═══════════════════════════════════════════════════════════
    // HELPERS
    // ═══════════════════════════════════════════════════════════

    /// <summary>Set confirm properties via reflection (handles API version differences)</summary>
    private void SetConfirmAccept(object confirm, uint id, ulong login)
    {
        var type = confirm.GetType();
        var methods = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName)
            .Select(m => $"{m.Name}({string.Join(", ", m.GetParameters().Select(p => $"{p.ParameterType.Name} {p.Name}"))})")
            .Distinct().OrderBy(m => m).ToList();
        _logger.LogInformation("CIMTConfirm methods: {Methods}", string.Join(" | ", methods));

        // Try setting ID
        try { type.GetMethod("ID", new[] { typeof(uint) })?.Invoke(confirm, new object[] { id }); } catch { }
        // Try setting RetCode to accept
        try { type.GetMethod("RetCode", new[] { typeof(MTRetCode) })?.Invoke(confirm, new object[] { MTRetCode.MT_RET_OK }); } catch { }
        // Try setting Mode
        try { type.GetMethod("Mode", new[] { typeof(uint) })?.Invoke(confirm, new object[] { (uint)0 }); } catch { }
    }

    // ═══════════════════════════════════════════════════════════
    // DISPOSE
    // ═══════════════════════════════════════════════════════════

    public void Dispose()
    {
        if (!_disposed)
        {
            Disconnect();
            _manager?.Release();
            SMTManagerAPIFactory.Shutdown();
            _disposed = true;
            _logger.LogInformation("MT5 Manager disposed");
        }
    }

    /// <summary>Get available methods on the CIMTManagerAPI class via reflection</summary>
    public List<string> GetManagerMethods(string filter = "")
    {
        if (_manager == null) return new List<string> { "Manager not initialized" };

        var methods = _manager.GetType().GetMethods(BindingFlags.Public | BindingFlags.Instance)
            .Where(m => !m.IsSpecialName)
            .Select(m => $"{m.Name}({string.Join(", ", m.GetParameters().Select(p => $"{p.ParameterType.Name} {p.Name}"))})")
            .Distinct()
            .OrderBy(m => m);

        if (!string.IsNullOrEmpty(filter))
            methods = methods.Where(m => m.Contains(filter, StringComparison.OrdinalIgnoreCase)).OrderBy(m => m);

        return methods.ToList();
    }
}

/// <summary>
/// Dealer sink callback to receive trade execution results
/// </summary>
public class DealerSinkCallback : CIMTDealerSink
{
    public bool AnswerReceived { get; private set; }
    public bool ResultReceived { get; private set; }
    public List<string> CallbackLog { get; } = new();
    public string? AnswerInfo { get; private set; }
    public string? ResultInfo { get; private set; }
    private readonly ManualResetEventSlim _event = new(false);

    public override void OnDealerAnswer(CIMTRequest request)
    {
        AnswerReceived = true;
        try
        {
            AnswerInfo = $"Login={request.Login()}, Symbol={request.Symbol()}, Action={request.Action()}, " +
                        $"ResultRetcode={request.ResultRetcode()}, ResultDeal={request.ResultDeal()}, " +
                        $"ResultOrder={request.ResultOrder()}, ResultPrice={request.ResultPrice()}, " +
                        $"ResultVolume={request.ResultVolume()}, ResultComment={request.ResultComment()}";
            CallbackLog.Add($"OnDealerAnswer: {AnswerInfo}");
        }
        catch (Exception ex)
        {
            CallbackLog.Add($"OnDealerAnswer error: {ex.Message}");
        }
    }

    public override void OnDealerResult(CIMTConfirm result)
    {
        ResultReceived = true;
        try
        {
            // Read all available properties via reflection
            var type = result.GetType();
            var info = type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
                .Where(m => !m.IsSpecialName && m.GetParameters().Length == 0 &&
                       m.ReturnType != typeof(void) && m.Name != "GetType" &&
                       m.Name != "GetHashCode" && m.Name != "ToString" &&
                       m.Name != "Dispose" && m.Name != "GetNative")
                .Select(m =>
                {
                    try { return $"{m.Name}={m.Invoke(result, null)}"; }
                    catch { return $"{m.Name}=error"; }
                })
                .ToList();
            ResultInfo = string.Join(", ", info);
            CallbackLog.Add($"OnDealerResult: {ResultInfo}");
        }
        catch (Exception ex)
        {
            CallbackLog.Add($"OnDealerResult error: {ex.Message}");
        }
        _event.Set();
    }

    // Discover all overridable methods via static method
    public static List<string> GetSinkMethods()
    {
        var type = typeof(CIMTDealerSink);
        return type.GetMethods(BindingFlags.Public | BindingFlags.Instance | BindingFlags.DeclaredOnly)
            .Concat(type.GetMethods(BindingFlags.Public | BindingFlags.Instance)
                .Where(m => m.IsVirtual && !m.IsFinal && m.DeclaringType != typeof(object)))
            .Select(m => $"{(m.IsVirtual ? "virtual " : "")}{m.ReturnType.Name} {m.Name}({string.Join(", ", m.GetParameters().Select(p => $"{p.ParameterType.Name} {p.Name}"))})")
            .Distinct()
            .OrderBy(m => m)
            .ToList();
    }

    public bool WaitForResult(int timeoutMs = 5000)
    {
        return _event.Wait(timeoutMs);
    }
}

/// <summary>
/// Custom exception for MT5 API errors.
/// </summary>
public class MT5Exception : Exception
{
    public MTRetCode ErrorCode { get; }

    public MT5Exception(string message, MTRetCode errorCode)
        : base(message)
    {
        ErrorCode = errorCode;
    }
}
