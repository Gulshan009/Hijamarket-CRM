using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Data;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Bulk balance operations — deposit, withdraw, credit, bonus, correction, transfer
/// applied to multiple MT5 accounts in a single request.
///
/// Every item is processed independently; failures don't abort the batch.
/// The response includes a per-item result and an aggregate summary.
/// All operations are logged to BalanceOpLogs.
/// </summary>
[ApiController]
[Route("api/bulk/balance")]
public class BulkBalanceController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly AppDbContext _db;
    private readonly ILogger<BulkBalanceController> _log;

    public BulkBalanceController(MT5ManagerService mt5, AppDbContext db, ILogger<BulkBalanceController> log)
    {
        _mt5 = mt5;
        _db  = db;
        _log = log;
    }

    // ── Request / Response models ───────────────────────────────────────────

    public record BulkBalanceItem(ulong Login, double Amount, string? Comment = null);
    public record BulkTransferItem(ulong FromLogin, ulong ToLogin, double Amount, string? Comment = null);
    public record BulkBalanceRequest(BulkBalanceItem[] Items, bool DryRun = false);
    public record BulkTransferRequest(BulkTransferItem[] Items, bool DryRun = false);

    // ── Helpers ─────────────────────────────────────────────────────────────

    private async Task<object> ProcessBulk(
        string opType,
        BulkBalanceItem[] items,
        bool dryRun,
        Func<ulong, double, string, (ulong dealId, bool ok, string msg)> processor)
    {
        if (items.Length == 0)
            return BadRequest(new { error = "No items provided" });
        if (items.Length > 1000)
            return BadRequest(new { error = "Maximum 1,000 items per bulk request" });

        var results  = new List<object>();
        int success  = 0, failed = 0;
        double totalAmount = 0;

        foreach (var item in items)
        {
            if (item.Login == 0 || item.Amount <= 0)
            {
                results.Add(new { login = item.Login, ok = false, msg = "Invalid login or amount", dealId = 0ul });
                failed++;
                continue;
            }

            if (dryRun)
            {
                results.Add(new { login = item.Login, ok = true, msg = "dry-run", dealId = 0ul, amount = item.Amount });
                success++;
                totalAmount += item.Amount;
                continue;
            }

            try
            {
                var comment = item.Comment ?? $"Bulk {opType}";
                var (dealId, ok, msg) = processor(item.Login, item.Amount, comment);

                results.Add(new { login = item.Login, ok, msg, dealId, amount = item.Amount });
                if (ok) { success++; totalAmount += item.Amount; }
                else failed++;

                _db.BalanceOpLogs.Add(new BalanceOpLog
                {
                    Login         = item.Login,
                    OperationType = opType,
                    Amount        = Math.Abs(item.Amount),
                    DealId        = dealId,
                    Comment       = comment,
                    Status        = ok ? "ok" : "failed",
                    ErrorMessage  = ok ? null : msg,
                    IpAddress     = HttpContext.Connection.RemoteIpAddress?.ToString(),
                    CreatedAt     = DateTime.UtcNow,
                });
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = ex.Message, dealId = 0ul, amount = item.Amount });
                failed++;
                _db.BalanceOpLogs.Add(new BalanceOpLog
                {
                    Login = item.Login, OperationType = opType, Amount = item.Amount,
                    Status = "failed", ErrorMessage = ex.Message,
                    IpAddress = HttpContext.Connection.RemoteIpAddress?.ToString(), CreatedAt = DateTime.UtcNow,
                });
            }
        }

        if (!dryRun)
        {
            try { await _db.SaveChangesAsync(); }
            catch (Exception ex) { _log.LogWarning("BulkBalance audit log save failed: {Error}", ex.Message); }
        }

        return Ok(new
        {
            op          = opType,
            dryRun,
            total       = items.Length,
            successCount= success,
            failedCount = failed,
            totalAmount = Math.Round(totalAmount, 2),
            results
        });
    }

    // ── Endpoints ───────────────────────────────────────────────────────────

    /// <summary>Bulk deposit — credit real funds to multiple accounts</summary>
    [HttpPost("deposit")]
    public async Task<IActionResult> BulkDeposit([FromBody] BulkBalanceRequest req)
        => (IActionResult)await ProcessBulk("deposit", req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = _mt5.Deposit(login, amount, comment);
                return (id, true, $"Deposited {amount}");
            });

    /// <summary>Bulk withdraw — debit funds from multiple accounts</summary>
    [HttpPost("withdraw")]
    public async Task<IActionResult> BulkWithdraw([FromBody] BulkBalanceRequest req)
        => (IActionResult)await ProcessBulk("withdraw", req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = _mt5.Withdraw(login, amount, comment);
                return (id, true, $"Withdrawn {amount}");
            });

    /// <summary>Bulk credit add — add trading credit (not real funds)</summary>
    [HttpPost("credit")]
    public async Task<IActionResult> BulkCredit([FromBody] BulkBalanceRequest req)
        => (IActionResult)await ProcessBulk("credit", req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = _mt5.CreditIn(login, amount, comment);
                return (id, true, $"Credit added {amount}");
            });

    /// <summary>Bulk credit remove — remove credit from multiple accounts</summary>
    [HttpPost("credit-remove")]
    public async Task<IActionResult> BulkCreditRemove([FromBody] BulkBalanceRequest req)
        => (IActionResult)await ProcessBulk("credit_remove", req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = _mt5.CreditOut(login, amount, comment);
                return (id, true, $"Credit removed {amount}");
            });

    /// <summary>Bulk bonus — grant bonus funds to multiple accounts</summary>
    [HttpPost("bonus")]
    public async Task<IActionResult> BulkBonus([FromBody] BulkBalanceRequest req)
        => (IActionResult)await ProcessBulk("bonus", req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = _mt5.Bonus(login, amount, comment);
                return (id, true, $"Bonus {amount}");
            });

    // ── Extended finance operations (bulk) ──────────────────────────────────

    private async Task<IActionResult> BulkOp(string opType, BulkBalanceRequest req, Func<ulong, double, string, ulong> op, string defaultComment)
        => (IActionResult)await ProcessBulk(opType, req.Items, req.DryRun,
            (login, amount, comment) =>
            {
                var id = op(login, amount, string.IsNullOrWhiteSpace(comment) ? defaultComment : comment);
                return (id, true, $"{opType} {amount}");
            });

    /// <summary>Bulk charge — apply a generic charge/fee to multiple accounts</summary>
    [HttpPost("charge")]
    public Task<IActionResult> BulkCharge([FromBody] BulkBalanceRequest req)
        => BulkOp("charge", req, _mt5.Charge, "API Charge");

    /// <summary>Bulk commission — apply a commission charge to multiple accounts</summary>
    [HttpPost("commission")]
    public Task<IActionResult> BulkCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("commission", req, _mt5.Commission, "API Commission");

    /// <summary>Bulk daily commission</summary>
    [HttpPost("commission/daily")]
    public Task<IActionResult> BulkDailyCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("commission_daily", req, _mt5.DailyCommission, "Daily Commission");

    /// <summary>Bulk monthly commission</summary>
    [HttpPost("commission/monthly")]
    public Task<IActionResult> BulkMonthlyCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("commission_monthly", req, _mt5.MonthlyCommission, "Monthly Commission");

    /// <summary>Bulk interest payment</summary>
    [HttpPost("interest")]
    public Task<IActionResult> BulkInterest([FromBody] BulkBalanceRequest req)
        => BulkOp("interest", req, _mt5.Interest, "Interest");

    /// <summary>Bulk dividend payment</summary>
    [HttpPost("dividend")]
    public Task<IActionResult> BulkDividend([FromBody] BulkBalanceRequest req)
        => BulkOp("dividend", req, _mt5.Dividend, "Dividend");

    /// <summary>Bulk franked dividend payment</summary>
    [HttpPost("dividend/franked")]
    public Task<IActionResult> BulkDividendFranked([FromBody] BulkBalanceRequest req)
        => BulkOp("dividend_franked", req, _mt5.DividendFranked, "Franked Dividend");

    /// <summary>Bulk tax charge</summary>
    [HttpPost("tax")]
    public Task<IActionResult> BulkTax([FromBody] BulkBalanceRequest req)
        => BulkOp("tax", req, _mt5.Tax, "Tax");

    /// <summary>Bulk agent commission payment</summary>
    [HttpPost("agent-commission")]
    public Task<IActionResult> BulkAgentCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("agent_commission", req, _mt5.AgentCommission, "Agent Commission");

    /// <summary>Bulk daily agent commission payment</summary>
    [HttpPost("agent-commission/daily")]
    public Task<IActionResult> BulkAgentDailyCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("agent_commission_daily", req, _mt5.AgentDailyCommission, "Agent Daily Commission");

    /// <summary>Bulk monthly agent commission payment</summary>
    [HttpPost("agent-commission/monthly")]
    public Task<IActionResult> BulkAgentMonthlyCommission([FromBody] BulkBalanceRequest req)
        => BulkOp("agent_commission_monthly", req, _mt5.AgentMonthlyCommission, "Agent Monthly Commission");

    /// <summary>Bulk stop-out compensation credit</summary>
    [HttpPost("stop-out-compensation")]
    public Task<IActionResult> BulkStopOutCompensation([FromBody] BulkBalanceRequest req)
        => BulkOp("stop_out_compensation", req, _mt5.StopOutCompensation, "Stop Out Compensation");

    /// <summary>
    /// Bulk correction — set each account to a target balance.
    /// Amount = target balance; system fetches current and applies the signed difference.
    /// Positive difference = credit, negative = debit.
    /// </summary>
    [HttpPost("fix-balance")]
    public async Task<IActionResult> BulkFixBalance([FromBody] BulkBalanceRequest req)
    {
        if (req.Items.Length == 0)   return BadRequest(new { error = "No items provided" });
        if (req.Items.Length > 200)  return BadRequest(new { error = "Maximum 200 accounts per fix-balance batch" });

        var results = new List<object>();
        int success = 0, failed = 0, skipped = 0;

        foreach (var item in req.Items)
        {
            if (item.Login == 0)
            {
                results.Add(new { login = item.Login, ok = false, msg = "Invalid login", adjustment = 0.0 });
                failed++; continue;
            }

            double currentBalance;
            try
            {
                var acc = _mt5.GetAccountInfo(item.Login);
                currentBalance = acc.Balance;
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = $"Cannot fetch balance: {ex.Message}", adjustment = 0.0 });
                failed++; continue;
            }

            var adjustment = Math.Round(item.Amount - currentBalance, 2);

            if (Math.Abs(adjustment) < 0.01)
            {
                results.Add(new { login = item.Login, ok = true, msg = "Already at target", current = currentBalance, target = item.Amount, adjustment = 0.0 });
                skipped++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { login = item.Login, ok = true, msg = "dry-run", current = currentBalance, target = item.Amount, adjustment });
                success++; continue;
            }

            try
            {
                var comment  = item.Comment ?? $"Balance fix: {currentBalance} → {item.Amount}";
                var dealId   = _mt5.Correction(item.Login, adjustment, comment);
                results.Add(new { login = item.Login, ok = true, msg = "Fixed", current = currentBalance, target = item.Amount, adjustment, dealId });
                success++;

                _db.BalanceOpLogs.Add(new BalanceOpLog
                {
                    Login = item.Login, OperationType = "correction", Amount = Math.Abs(adjustment),
                    DealId = dealId, Comment = comment, Status = "ok",
                    IpAddress = HttpContext.Connection.RemoteIpAddress?.ToString(), CreatedAt = DateTime.UtcNow,
                });
            }
            catch (Exception ex)
            {
                results.Add(new { login = item.Login, ok = false, msg = ex.Message, current = currentBalance, target = item.Amount, adjustment });
                failed++;
            }
        }

        if (!req.DryRun)
        {
            try { await _db.SaveChangesAsync(); } catch { /* non-fatal */ }
        }

        return Ok(new
        {
            op = "fix-balance", dryRun = req.DryRun,
            total = req.Items.Length, successCount = success, failedCount = failed, skippedCount = skipped,
            results
        });
    }

    /// <summary>Bulk transfer — move funds between pairs of accounts</summary>
    [HttpPost("transfer")]
    public async Task<IActionResult> BulkTransfer([FromBody] BulkTransferRequest req)
    {
        if (req.Items.Length == 0)   return BadRequest(new { error = "No items provided" });
        if (req.Items.Length > 200)  return BadRequest(new { error = "Maximum 200 transfers per batch" });

        var results = new List<object>();
        int success = 0, failed = 0;

        foreach (var item in req.Items)
        {
            if (item.FromLogin == 0 || item.ToLogin == 0 || item.Amount <= 0 || item.FromLogin == item.ToLogin)
            {
                results.Add(new { from = item.FromLogin, to = item.ToLogin, ok = false, msg = "Invalid parameters" });
                failed++; continue;
            }

            if (req.DryRun)
            {
                results.Add(new { from = item.FromLogin, to = item.ToLogin, ok = true, msg = "dry-run", amount = item.Amount });
                success++; continue;
            }

            try
            {
                var comment = item.Comment ?? "Bulk transfer";
                var (withdrawId, depositId) = _mt5.Transfer(item.FromLogin, item.ToLogin, item.Amount);
                results.Add(new { from = item.FromLogin, to = item.ToLogin, ok = true, msg = "Transferred", amount = item.Amount, withdrawDealId = withdrawId, depositDealId = depositId });
                success++;

                foreach (var (lg, op, did) in new[] { (item.FromLogin, "transfer_out", withdrawId), (item.ToLogin, "transfer_in", depositId) })
                {
                    _db.BalanceOpLogs.Add(new BalanceOpLog
                    {
                        Login = lg, OperationType = op, Amount = item.Amount, DealId = did,
                        Comment = comment, FromLoginRef = item.FromLogin.ToString(), ToLoginRef = item.ToLogin.ToString(),
                        Status = "ok", IpAddress = HttpContext.Connection.RemoteIpAddress?.ToString(), CreatedAt = DateTime.UtcNow,
                    });
                }
            }
            catch (Exception ex)
            {
                results.Add(new { from = item.FromLogin, to = item.ToLogin, ok = false, msg = ex.Message, amount = item.Amount });
                failed++;
            }
        }

        if (!req.DryRun)
        {
            try { await _db.SaveChangesAsync(); } catch { /* non-fatal */ }
        }

        return Ok(new
        {
            op = "bulk-transfer", dryRun = req.DryRun,
            total = req.Items.Length, successCount = success, failedCount = failed,
            results
        });
    }

    /// <summary>Summary of available bulk balance operations</summary>
    [HttpGet("operations")]
    public IActionResult GetOperations() => Ok(new[]
    {
        new { op = "deposit",      route = "POST /api/bulk/balance/deposit",       desc = "Deposit real funds to multiple accounts" },
        new { op = "withdraw",     route = "POST /api/bulk/balance/withdraw",       desc = "Withdraw funds from multiple accounts" },
        new { op = "credit",       route = "POST /api/bulk/balance/credit",         desc = "Add trading credit to multiple accounts" },
        new { op = "credit-remove",route = "POST /api/bulk/balance/credit-remove",  desc = "Remove credit from multiple accounts" },
        new { op = "bonus",        route = "POST /api/bulk/balance/bonus",          desc = "Grant bonus to multiple accounts" },
        new { op = "fix-balance",  route = "POST /api/bulk/balance/fix-balance",    desc = "Set each account to an exact target balance (auto-calculates correction)" },
        new { op = "transfer",     route = "POST /api/bulk/balance/transfer",       desc = "Transfer funds between multiple account pairs" },
    });
}
