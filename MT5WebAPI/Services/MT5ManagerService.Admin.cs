using System.Linq;
using MetaQuotes.MT5CommonAPI;
using MetaQuotes.MT5ManagerAPI;
using MT5WebAPI.Models;

namespace MT5WebAPI.Services;

/// <summary>
/// Extended MT5 Manager API wrappers — admin-level operations:
/// rights management, password validation, internal mail/news,
/// extended finance operation types, symbol/group admin CRUD,
/// order/position/deal admin edits, dealer result lookup,
/// paginated history, and inactive-account detection.
///
/// Several of these wrap MT5 Manager API methods that live in a binary-only
/// SDK (MetaQuotes.MT5ManagerAPI64.dll) with no in-repo documentation. Where
/// the exact method/enum name can vary between SDK builds, these wrappers
/// resolve the target member via reflection at runtime and throw a clear
/// <see cref="NotSupportedException"/> if the SDK build doesn't expose it,
/// rather than failing to compile.
/// </summary>
public partial class MT5ManagerService
{
    // ═══════════════════════════════════════════════════════════
    // REFLECTION HELPERS
    // ═══════════════════════════════════════════════════════════

    private static bool TryParseFlag<TEnum>(string[] candidates, out ulong value) where TEnum : struct, Enum
    {
        foreach (var name in candidates)
        {
            if (Enum.TryParse<TEnum>(name, true, out var parsed))
            {
                value = Convert.ToUInt64(parsed);
                return true;
            }
        }
        value = 0;
        return false;
    }

    private static CIMTDeal.EnDealAction ResolveDealAction(params string[] candidates)
    {
        if (TryParseFlag<CIMTDeal.EnDealAction>(candidates, out var value))
            return (CIMTDeal.EnDealAction)Enum.ToObject(typeof(CIMTDeal.EnDealAction), value);
        throw new NotSupportedException(
            $"None of the deal action types [{string.Join(", ", candidates)}] are available in this MT5 Manager API build");
    }

    /// <summary>Best-effort call of a single-arg setter method, ignoring it if the method doesn't exist.</summary>
    private static bool TrySet(object target, string methodName, object value)
    {
        var method = target.GetType().GetMethods()
            .FirstOrDefault(m => m.Name == methodName && m.GetParameters().Length == 1
                && m.GetParameters()[0].ParameterType.IsInstanceOfType(value));
        if (method == null) return false;
        method.Invoke(target, new[] { value });
        return true;
    }

    private static System.Reflection.MethodInfo? FindMethod(object target, string name, int paramCount)
        => target.GetType().GetMethods().FirstOrDefault(m => m.Name == name && m.GetParameters().Length == paramCount);

    // ═══════════════════════════════════════════════════════════
    // RIGHTS MANAGEMENT
    // ═══════════════════════════════════════════════════════════

    /// <summary>Logical right name → candidate CIMTUser.EnUsersRights enum member names.</summary>
    private static readonly Dictionary<string, string[]> RightsFlagMap = new(StringComparer.OrdinalIgnoreCase)
    {
        ["enabled"] = new[] { "USER_RIGHT_ENABLED" },
        ["trade_disabled"] = new[] { "USER_RIGHT_TRADE_DISABLED" },
        ["investor"] = new[] { "USER_RIGHT_INVESTOR" },
        ["expert"] = new[] { "USER_RIGHT_EXPERT" },
        ["reports"] = new[] { "USER_RIGHT_REPORTS", "USER_RIGHT_CLIENT_REPORTS" },
        ["password_reset"] = new[] { "USER_RIGHT_RESET_PASS", "USER_RIGHT_CHANGE_PASS" },
        ["readonly"] = new[] { "USER_RIGHT_READONLY", "USER_RIGHT_INVESTOR" },
        ["api"] = new[] { "USER_RIGHT_API_ENABLED" },
        ["confirmed"] = new[] { "USER_RIGHT_CONFIRMED" },
        ["trailing"] = new[] { "USER_RIGHT_TRAILING" },
    };

    /// <summary>Returns the raw rights bitmask plus decoded flags for a user.</summary>
    public object GetUserRights(ulong login)
    {
        EnsureConnected();
        var user = _manager!.UserCreate();
        var res = _manager.UserRequest(login, user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequest failed: {res}", res);

        ulong raw = Convert.ToUInt64(user.Rights());

        var allFlags = Enum.GetValues(typeof(CIMTUser.EnUsersRights))
            .Cast<CIMTUser.EnUsersRights>()
            .Where(f => Convert.ToUInt64(f) != 0 && (raw & Convert.ToUInt64(f)) == Convert.ToUInt64(f))
            .Select(f => f.ToString())
            .ToList();

        var decoded = new Dictionary<string, bool>();
        foreach (var (key, candidates) in RightsFlagMap)
        {
            if (TryParseFlag<CIMTUser.EnUsersRights>(candidates, out var bit))
                decoded[key] = (raw & bit) == bit;
        }

        return new
        {
            login,
            raw,
            flags = allFlags,
            decoded,
            tradingEnabled = !decoded.GetValueOrDefault("trade_disabled", false),
            accountEnabled = decoded.GetValueOrDefault("enabled", true),
            expertAdvisorsAllowed = decoded.GetValueOrDefault("expert", false),
            reportsAllowed = decoded.GetValueOrDefault("reports", false),
            readOnly = decoded.GetValueOrDefault("readonly", false),
            passwordResetRequired = decoded.GetValueOrDefault("password_reset", false),
        };
    }

    /// <summary>
    /// Set/clear one or more named rights flags for a user.
    /// Supported flag names: enabled, trade_disabled, investor, expert, reports,
    /// password_reset, readonly, api, confirmed, trailing.
    /// </summary>
    public ulong SetUserRights(ulong login, IDictionary<string, bool> flags)
    {
        EnsureConnected();
        var user = _manager!.UserCreate();
        var res = _manager.UserRequest(login, user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserRequest failed: {res}", res);

        ulong raw = Convert.ToUInt64(user.Rights());

        foreach (var (key, on) in flags)
        {
            if (!RightsFlagMap.TryGetValue(key, out var candidates))
                throw new ArgumentException($"Unknown rights flag '{key}'. Supported: {string.Join(", ", RightsFlagMap.Keys)}");

            if (!TryParseFlag<CIMTUser.EnUsersRights>(candidates, out var bit))
                throw new NotSupportedException($"None of [{string.Join(", ", candidates)}] are available in this MT5 Manager API build");

            raw = on ? (raw | bit) : (raw & ~bit);
        }

        user.Rights((CIMTUser.EnUsersRights)Enum.ToObject(typeof(CIMTUser.EnUsersRights), raw));
        res = _manager.UserUpdate(user);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"UserUpdate failed: {res}", res);

        _logger.LogInformation("Rights updated for {Login}: {Flags} -> raw={Raw}", login,
            string.Join(", ", flags.Select(f => $"{f.Key}={f.Value}")), raw);
        return raw;
    }

    // ═══════════════════════════════════════════════════════════
    // PASSWORD VALIDATION
    // ═══════════════════════════════════════════════════════════

    /// <summary>Validate a master/investor password against MT5. Returns true if it matches.</summary>
    public bool CheckPassword(ulong login, string password, CIMTUser.EnUsersPasswords type)
    {
        EnsureConnected();
        var method = FindMethod(_manager!, "UserPasswordCheck", 3);
        if (method == null)
            throw new NotSupportedException("UserPasswordCheck is not available in this MT5 Manager API build");

        var result = method.Invoke(_manager, new object[] { type, login, password });
        return result is MTRetCode rc && rc == MTRetCode.MT_RET_OK;
    }

    // ═══════════════════════════════════════════════════════════
    // COMMUNICATION (MAIL / NEWS / PUSH)
    // ═══════════════════════════════════════════════════════════

    /// <summary>Send an internal MT5 mail message to a user's mailbox.</summary>
    public void SendMail(ulong toLogin, string subject, string message)
    {
        EnsureConnected();
        var createMethod = FindMethod(_manager!, "MailCreate", 0);
        var sendMethod = FindMethod(_manager!, "MailSend", 1);
        if (createMethod == null || sendMethod == null)
            throw new NotSupportedException("Internal mail (MailSend) is not available in this MT5 Manager API build");

        var mail = createMethod.Invoke(_manager, null);
        if (mail == null) throw new Exception("Failed to create mail object");

        try
        {
            TrySet(mail, "Login", toLogin);
            TrySet(mail, "Subject", subject);
            if (!TrySet(mail, "Message", message))
                TrySet(mail, "Body", message);

            var sendRes = sendMethod.Invoke(_manager, new[] { mail });
            if (sendRes is MTRetCode rc && rc != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"MailSend failed: {rc}", rc);

            _logger.LogInformation("Mail sent to {Login}: {Subject}", toLogin, subject);
        }
        finally
        {
            FindMethod(mail, "Release", 0)?.Invoke(mail, null);
            FindMethod(mail, "Dispose", 0)?.Invoke(mail, null);
        }
    }

    /// <summary>Broadcast a news item to all clients (or a group, if supported).</summary>
    public void BroadcastNews(string subject, string body, string category = "general", string language = "EN")
    {
        EnsureConnected();
        var createMethod = FindMethod(_manager!, "NewsCreate", 0);
        var sendMethod = FindMethod(_manager!, "NewsSend", 1) ?? FindMethod(_manager!, "NewsAdd", 1);
        if (createMethod == null || sendMethod == null)
            throw new NotSupportedException("News broadcast (NewsSend) is not available in this MT5 Manager API build");

        var news = createMethod.Invoke(_manager, null);
        if (news == null) throw new Exception("Failed to create news object");

        try
        {
            TrySet(news, "Subject", subject);
            if (!TrySet(news, "Body", body))
                TrySet(news, "Message", body);
            TrySet(news, "Category", category);
            TrySet(news, "Language", language);

            var sendRes = sendMethod.Invoke(_manager, new[] { news });
            if (sendRes is MTRetCode rc && rc != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"NewsSend failed: {rc}", rc);

            _logger.LogInformation("News broadcast: {Subject} ({Category}/{Language})", subject, category, language);
        }
        finally
        {
            FindMethod(news, "Release", 0)?.Invoke(news, null);
            FindMethod(news, "Dispose", 0)?.Invoke(news, null);
        }
    }

    /// <summary>
    /// Send a push notification to a user's mobile terminal. Falls back to internal
    /// mail if this MT5 Manager API build doesn't expose a push-notification method.
    /// </summary>
    public object SendPushNotification(ulong login, string message, string? subject = null)
    {
        EnsureConnected();
        var pushMethod = _manager!.GetType().GetMethods()
            .FirstOrDefault(m => m.Name.Contains("Push", StringComparison.OrdinalIgnoreCase)
                && m.GetParameters().Length is >= 1 and <= 3);

        if (pushMethod != null)
        {
            try
            {
                var args = pushMethod.GetParameters().Select(p =>
                {
                    if (p.ParameterType == typeof(ulong)) return (object)login;
                    if (p.ParameterType == typeof(string))
                        return (object)(subject != null && p.Name?.Contains("subject", StringComparison.OrdinalIgnoreCase) == true
                            ? subject : message);
                    return Activator.CreateInstance(p.ParameterType)!;
                }).ToArray();

                var result = pushMethod.Invoke(_manager, args);
                if (result is MTRetCode rc && rc == MTRetCode.MT_RET_OK)
                {
                    _logger.LogInformation("Push notification sent to {Login} via {Method}", login, pushMethod.Name);
                    return new { method = "push", success = true };
                }
                _logger.LogWarning("Push notification via {Method} failed: {Result}", pushMethod.Name, result);
            }
            catch (Exception ex)
            {
                _logger.LogWarning("Push notification via {Method} threw: {Error}", pushMethod.Name, ex.Message);
            }
        }

        // Fallback: deliver as internal mail
        SendMail(login, subject ?? "Notification", message);
        return new
        {
            method = "mail_fallback",
            success = true,
            note = "Push notifications are not supported by this MT5 Manager API build; delivered via internal mail instead."
        };
    }

    // ═══════════════════════════════════════════════════════════
    // EXTENDED FINANCE OPERATIONS
    // ═══════════════════════════════════════════════════════════

    public ulong Charge(ulong login, double amount, string comment = "API Charge")
        => BalanceOperation(login, -Math.Abs(amount), ResolveDealAction("DEAL_CHARGE"), comment);

    public ulong Commission(ulong login, double amount, string comment = "API Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_COMMISSION"), comment);

    public ulong DailyCommission(ulong login, double amount, string comment = "Daily Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_COMMISSION_DAILY"), comment);

    public ulong MonthlyCommission(ulong login, double amount, string comment = "Monthly Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_COMMISSION_MONTHLY"), comment);

    public ulong Interest(ulong login, double amount, string comment = "Interest")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_INTEREST"), comment);

    public ulong Dividend(ulong login, double amount, string comment = "Dividend")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_DIVIDEND"), comment);

    public ulong DividendFranked(ulong login, double amount, string comment = "Franked Dividend")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_DIVIDEND_FRANKED"), comment);

    public ulong Tax(ulong login, double amount, string comment = "Tax")
        => BalanceOperation(login, -Math.Abs(amount), ResolveDealAction("DEAL_TAX"), comment);

    public ulong AgentCommission(ulong login, double amount, string comment = "Agent Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_AGENT"), comment);

    public ulong AgentDailyCommission(ulong login, double amount, string comment = "Agent Daily Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_COMMISSION_AGENT_DAILY"), comment);

    public ulong AgentMonthlyCommission(ulong login, double amount, string comment = "Agent Monthly Commission")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_COMMISSION_AGENT_MONTHLY"), comment);

    public ulong StopOutCompensation(ulong login, double amount, string comment = "Stop Out Compensation")
        => BalanceOperation(login, amount, ResolveDealAction("DEAL_SO_COMPENSATION"), comment);

    // ═══════════════════════════════════════════════════════════
    // SYMBOL ADMIN (ADD / DELETE / TOTAL)
    // ═══════════════════════════════════════════════════════════

    /// <summary>Clone an existing symbol's configuration under a new name and add it to the server.</summary>
    public void AddOrUpdateSymbol(string name, string sourceSymbol)
    {
        EnsureConnected();
        var src = _manager!.SymbolCreate();
        var res = _manager.SymbolGet(sourceSymbol, src);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"SymbolGet '{sourceSymbol}' (source) failed: {res}", res);

        try
        {
            src.Symbol(name);

            var addMethod = _manager.GetType().GetMethods().FirstOrDefault(m => m.Name == "SymbolAdd" && m.GetParameters().Length == 1);
            if (addMethod == null)
                throw new NotSupportedException("SymbolAdd is not available in this MT5 Manager API build");

            var addRes = (MTRetCode)addMethod.Invoke(_manager, new object[] { src })!;
            if (addRes != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"SymbolAdd failed: {addRes}", addRes);

            _logger.LogInformation("Symbol {Name} added/updated from source {Source}", name, sourceSymbol);
        }
        finally
        {
            src.Release();
            src.Dispose();
        }
    }

    public void DeleteSymbol(string name)
    {
        EnsureConnected();
        var method = _manager!.GetType().GetMethods().FirstOrDefault(m => m.Name == "SymbolDelete" && m.GetParameters().Length == 1);
        if (method == null)
            throw new NotSupportedException("SymbolDelete is not available in this MT5 Manager API build");

        var res = (MTRetCode)method.Invoke(_manager, new object[] { name })!;
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"SymbolDelete failed: {res}", res);

        _logger.LogInformation("Symbol {Name} deleted", name);
    }

    public uint GetSymbolTotal()
    {
        EnsureConnected();
        return _manager!.SymbolTotal();
    }

    // ═══════════════════════════════════════════════════════════
    // GROUP ADMIN (ADD / DELETE / TOTAL)
    // ═══════════════════════════════════════════════════════════

    /// <summary>Clone an existing group's configuration under a new name and add it to the server.</summary>
    public void AddOrUpdateGroup(string name, string sourceGroup)
    {
        EnsureConnected();
        var grp = _manager!.GroupCreate();
        var res = _manager.GroupRequest(sourceGroup, grp);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"GroupRequest '{sourceGroup}' (source) failed: {res}", res);

        try
        {
            grp.Group(name);

            var addMethod = _manager.GetType().GetMethods().FirstOrDefault(m => m.Name == "GroupAdd" && m.GetParameters().Length == 1);
            if (addMethod == null)
                throw new NotSupportedException("GroupAdd is not available in this MT5 Manager API build");

            var addRes = (MTRetCode)addMethod.Invoke(_manager, new object[] { grp })!;
            if (addRes != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"GroupAdd failed: {addRes}", addRes);

            _logger.LogInformation("Group {Name} added/updated from source {Source}", name, sourceGroup);
        }
        finally
        {
            grp.Release();
            grp.Dispose();
        }
    }

    public void DeleteGroup(string name)
    {
        EnsureConnected();
        var method = _manager!.GetType().GetMethods().FirstOrDefault(m => m.Name == "GroupDelete" && m.GetParameters().Length == 1);
        if (method == null)
            throw new NotSupportedException("GroupDelete is not available in this MT5 Manager API build");

        var res = (MTRetCode)method.Invoke(_manager, new object[] { name })!;
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"GroupDelete failed: {res}", res);

        _logger.LogInformation("Group {Name} deleted", name);
    }

    public int GetGroupTotal()
    {
        EnsureConnected();
        var method = _manager!.GetType().GetMethods().FirstOrDefault(m => m.Name == "GroupTotal" && m.GetParameters().Length == 0);
        if (method != null)
            return Convert.ToInt32(method.Invoke(_manager, null));

        // Fallback: count via GroupNext iteration
        var group = _manager.GroupCreate();
        int count = 0;
        uint idx = 0;
        while (_manager.GroupNext(idx++, group) == MTRetCode.MT_RET_OK) count++;
        group.Release();
        group.Dispose();
        return count;
    }

    // ═══════════════════════════════════════════════════════════
    // ORDER ADMIN (CANCEL / MODIFY)
    // ═══════════════════════════════════════════════════════════

    /// <summary>Cancel a pending order (moves it to history as cancelled).</summary>
    public void CancelOrder(ulong login, ulong ticket, string symbol)
    {
        EnsureConnected();
        lock (_lock)
        {
            var request = _manager!.RequestCreate();
            if (request == null) throw new Exception("Failed to create cancel request");
            try
            {
                request.Login(login);
                request.SourceLogin(ConnectedLogin);
                request.Symbol(symbol);
                TrySet(request, "Order", ticket);

                if (TryParseFlag<CIMTRequest.EnTradeActions>(new[] { "TA_DEALER_ORD_CANCEL" }, out var bit))
                {
                    request.Action((CIMTRequest.EnTradeActions)Enum.ToObject(typeof(CIMTRequest.EnTradeActions), bit));
                }
                else
                {
                    // Fall back to raw OrderDelete if the dealer cancel action isn't available
                    var delMethod = _manager.GetType().GetMethods().FirstOrDefault(m => m.Name == "OrderDelete" && m.GetParameters().Length == 1);
                    if (delMethod == null)
                        throw new NotSupportedException("Order cancel is not available in this MT5 Manager API build");
                    var delRes = (MTRetCode)delMethod.Invoke(_manager, new object[] { ticket })!;
                    if (delRes != MTRetCode.MT_RET_OK)
                        throw new MT5Exception($"OrderDelete failed: {delRes}", delRes);
                    _logger.LogInformation("CancelOrder (via OrderDelete): ticket={Ticket} login={Login}", ticket, login);
                    return;
                }

                var res = _manager.DealerSend(request, null, out uint id);
                if (res != MTRetCode.MT_RET_OK)
                    throw new MT5Exception($"DealerSend (cancel order) failed: {res}", res);

                _logger.LogInformation("CancelOrder: ticket={Ticket} login={Login} id={Id}", ticket, login, id);
            }
            finally
            {
                request.Release();
                request.Dispose();
            }
        }
    }

    /// <summary>Modify a pending order's price, SL and/or TP.</summary>
    public void UpdateOrder(ulong login, ulong ticket, string symbol, double? price = null, double? sl = null, double? tp = null)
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

            var request = _manager.RequestCreate();
            if (request == null) throw new Exception("Failed to create modify request");
            try
            {
                request.Login(login);
                request.SourceLogin(ConnectedLogin);
                request.Symbol(symbol);
                request.DigitsSet(digits);
                TrySet(request, "Order", ticket);

                if (!TryParseFlag<CIMTRequest.EnTradeActions>(new[] { "TA_DEALER_ORD_MODIFY" }, out var bit))
                    throw new NotSupportedException("Order modify (TA_DEALER_ORD_MODIFY) is not available in this MT5 Manager API build");
                request.Action((CIMTRequest.EnTradeActions)Enum.ToObject(typeof(CIMTRequest.EnTradeActions), bit));

                if (price.HasValue) request.PriceOrder(price.Value);
                if (sl.HasValue) request.PriceSL(sl.Value);
                if (tp.HasValue) request.PriceTP(tp.Value);

                var res = _manager.DealerSend(request, null, out uint id);
                if (res != MTRetCode.MT_RET_OK)
                    throw new MT5Exception($"DealerSend (modify order) failed: {res}", res);

                _logger.LogInformation("UpdateOrder: ticket={Ticket} login={Login} price={Price} sl={SL} tp={TP} id={Id}",
                    ticket, login, price, sl, tp, id);
            }
            finally
            {
                request.Release();
                request.Dispose();
            }
        }
    }

    // ═══════════════════════════════════════════════════════════
    // DEAL ADMIN (UPDATE)
    // ═══════════════════════════════════════════════════════════

    /// <summary>Modify a historical deal's profit/commission/comment fields.</summary>
    public void UpdateDeal(ulong login, ulong ticket, long fromUnix, long toUnix,
        double? profit = null, double? commission = null, string? comment = null)
    {
        EnsureConnected();
        var arr = _manager!.DealCreateArray();
        var res = _manager.DealRequest(login, fromUnix, toUnix, arr);
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"DealRequest failed: {res}", res);

        CIMTDeal? target = null;
        for (uint i = 0; i < arr.Total(); i++)
        {
            var d = arr.Next(i);
            if (d.Deal() == ticket) { target = d; break; }
        }
        if (target == null)
            throw new MT5Exception($"Deal {ticket} not found for login {login} in the given range", MTRetCode.MT_RET_ERR_NOTFOUND);

        if (profit.HasValue) target.Profit(profit.Value);
        if (commission.HasValue) target.Commission(commission.Value);
        if (comment != null) target.Comment(comment);

        var updateMethod = _manager.GetType().GetMethods().FirstOrDefault(m => m.Name == "DealUpdate" && m.GetParameters().Length == 1);
        if (updateMethod == null)
            throw new NotSupportedException("DealUpdate is not available in this MT5 Manager API build");

        var updRes = (MTRetCode)updateMethod.Invoke(_manager, new object[] { target })!;
        if (updRes != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"DealUpdate failed: {updRes}", updRes);

        _logger.LogInformation("UpdateDeal: ticket={Ticket} login={Login} profit={Profit} commission={Commission}",
            ticket, login, profit, commission);
    }

    // ═══════════════════════════════════════════════════════════
    // POSITION ADMIN (RAW DELETE — DANGEROUS)
    // ═══════════════════════════════════════════════════════════

    /// <summary>
    /// Permanently delete a raw position record from MT5. This does NOT close the
    /// position in the market — use the trading "close position" flow for that.
    /// This is an admin-only correction tool for orphaned/erroneous records.
    /// </summary>
    public void DeletePositionRecord(ulong ticket)
    {
        EnsureConnected();
        var method = _manager!.GetType().GetMethods().FirstOrDefault(m => m.Name == "PositionDelete" && m.GetParameters().Length == 1);
        if (method == null)
            throw new NotSupportedException("PositionDelete is not available in this MT5 Manager API build");

        var paramType = method.GetParameters()[0].ParameterType;
        object arg;
        if (paramType == typeof(ulong) || paramType == typeof(long) || paramType == typeof(uint))
        {
            arg = Convert.ChangeType(ticket, paramType);
        }
        else
        {
            var pos = _manager.PositionCreate();
            var getRes = _manager.PositionGetByTicket(ticket, pos);
            if (getRes != MTRetCode.MT_RET_OK)
                throw new MT5Exception($"Position {ticket} not found: {getRes}", getRes);
            arg = pos;
        }

        var res = (MTRetCode)method.Invoke(_manager, new object[] { arg })!;
        if (res != MTRetCode.MT_RET_OK)
            throw new MT5Exception($"PositionDelete failed: {res}", res);

        _logger.LogWarning("PositionDelete (raw record): ticket={Ticket}", ticket);
    }

    // ═══════════════════════════════════════════════════════════
    // DEALER REQUEST RESULT
    // ═══════════════════════════════════════════════════════════

    /// <summary>Look up the result of a previously-submitted dealer request by its ID.</summary>
    public object GetDealerRequestResult(uint requestId)
    {
        EnsureConnected();
        var getMethod = _manager!.GetType().GetMethods().FirstOrDefault(m => m.Name == "DealerGet" && m.GetParameters().Length >= 1);
        if (getMethod == null)
            throw new NotSupportedException("DealerGet is not available in this MT5 Manager API build");

        var request = _manager.RequestCreate();
        try
        {
            TrySet(request, "ID", requestId);

            var args = getMethod.GetParameters().Length == 1
                ? new object[] { request }
                : new object[] { request, null! };

            var result = getMethod.Invoke(_manager, args);

            return new
            {
                requestId,
                resultRetcode = request.ResultRetcode().ToString(),
                resultDeal = request.ResultDeal(),
                resultOrder = request.ResultOrder(),
                resultPrice = request.ResultPrice(),
                resultVolume = request.ResultVolume(),
                resultComment = request.ResultComment(),
                callResult = result?.ToString()
            };
        }
        finally
        {
            request.Release();
            request.Dispose();
        }
    }

    // ═══════════════════════════════════════════════════════════
    // PAGINATED HISTORY
    // ═══════════════════════════════════════════════════════════

    /// <summary>Get a page of historical (completed/cancelled) orders for a login within a date range.</summary>
    public (int total, List<object> items) GetHistoryPaged(ulong login, long fromUnix, long toUnix, int page, int pageSize)
    {
        EnsureConnected();
        var orders = _manager!.OrderCreateArray();
        var res = _manager.HistoryRequest(login, fromUnix, toUnix, orders);
        if (res != MTRetCode.MT_RET_OK)
        {
            _logger.LogWarning("HistoryRequest failed: {Res}", res);
            return (0, new List<object>());
        }

        int total = (int)orders.Total();
        page = Math.Max(1, page);
        pageSize = Math.Clamp(pageSize, 1, 500);
        int skip = (page - 1) * pageSize;

        var items = new List<object>();
        for (uint i = (uint)skip; i < orders.Total() && items.Count < pageSize; i++)
        {
            var o = orders.Next(i);
            items.Add(new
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
                comment = o.Comment(),
                reason = o.Reason().ToString()
            });
        }
        return (total, items);
    }

    // ═══════════════════════════════════════════════════════════
    // INACTIVE ACCOUNT DETECTION
    // ═══════════════════════════════════════════════════════════

    /// <summary>Find accounts in a group with no deal activity in the last <paramref name="days"/> days.</summary>
    public List<object> GetInactiveAccounts(string group, int days)
    {
        EnsureConnected();
        var users = GetUsersByGroup(group);
        var from = new DateTimeOffset(DateTime.UtcNow.AddDays(-days)).ToUnixTimeSeconds();
        var to = new DateTimeOffset(DateTime.UtcNow.AddDays(1)).ToUnixTimeSeconds();

        var inactive = new List<object>();
        foreach (var u in users)
        {
            bool hasActivity = false;
            try
            {
                var arr = _manager!.DealCreateArray();
                var res = _manager.DealRequest(u.Login, from, to, arr);
                hasActivity = res == MTRetCode.MT_RET_OK && arr.Total() > 0;
            }
            catch { /* treat lookup failures as inactive */ }

            if (!hasActivity)
            {
                inactive.Add(new
                {
                    login = u.Login,
                    name = u.Name,
                    group = u.Group,
                    balance = u.Balance,
                    registration = u.Registration
                });
            }
        }
        return inactive;
    }

    // ═══════════════════════════════════════════════════════════
    // CHART BARS
    // ═══════════════════════════════════════════════════════════

    /// <summary>Get OHLCV chart bars for a symbol within a date range.</summary>
    public List<ChartBar> GetChartBars(string symbol, DateTime from, DateTime to)
    {
        EnsureConnected();
        long fromUnix = new DateTimeOffset(DateTime.SpecifyKind(from, DateTimeKind.Utc)).ToUnixTimeSeconds();
        long toUnix = new DateTimeOffset(DateTime.SpecifyKind(to, DateTimeKind.Utc)).ToUnixTimeSeconds();

        var raw = _manager!.ChartRequest(symbol, fromUnix, toUnix, out var res);
        if (res != MTRetCode.MT_RET_OK || raw == null)
        {
            _logger.LogWarning("ChartRequest failed for {Symbol}: {Res}", symbol, res);
            return new List<ChartBar>();
        }

        return raw.Select(b => new ChartBar
        {
            Time = DateTimeOffset.FromUnixTimeSeconds(b.datetime).DateTime,
            Open = b.open,
            High = b.high,
            Low = b.low,
            Close = b.close,
            Volume = b.tick_volume
        }).ToList();
    }
}

/// <summary>OHLCV bar returned by <see cref="MT5ManagerService.GetChartBars"/>.</summary>
public class ChartBar
{
    public DateTime Time { get; set; }
    public double Open { get; set; }
    public double High { get; set; }
    public double Low { get; set; }
    public double Close { get; set; }
    public ulong Volume { get; set; }
}
