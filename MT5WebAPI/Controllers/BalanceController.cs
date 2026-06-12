using Microsoft.AspNetCore.Mvc;
using Microsoft.EntityFrameworkCore;
using MT5WebAPI.Data;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>
/// Balance operations — deposit, withdraw, credit, bonus, correction, transfer.
/// Every successful (and failed) operation is recorded in BalanceOpLogs for audit.
/// </summary>
[ApiController]
[Route("api/[controller]")]
public class BalanceController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly AppDbContext _db;
    private readonly ILogger<BalanceController> _log;

    public BalanceController(MT5ManagerService mt5, AppDbContext db, ILogger<BalanceController> log)
    {
        _mt5 = mt5;
        _db  = db;
        _log = log;
    }

    private string CallerIp => HttpContext.Connection.RemoteIpAddress?.ToString() ?? "";

    // ─── internal helper ───────────────────────────────────────────────
    private async Task AuditAsync(string opType, ulong login, double amount, ulong dealId,
        string? comment, string status, string? error = null,
        ulong? fromLogin = null, ulong? toLogin = null)
    {
        try
        {
            _db.BalanceOpLogs.Add(new BalanceOpLog
            {
                Login         = login,
                OperationType = opType,
                Amount        = Math.Abs(amount),
                DealId        = dealId,
                Comment       = comment,
                FromLoginRef  = fromLogin?.ToString(),
                ToLoginRef    = toLogin?.ToString(),
                Status        = status,
                ErrorMessage  = error,
                IpAddress     = CallerIp,
                CreatedAt     = DateTime.UtcNow
            });
            await _db.SaveChangesAsync();
        }
        catch (Exception ex)
        {
            _log.LogWarning("BalanceOpLog write failed: {Error}", ex.Message);
        }
    }

    // ─── Deposit ───────────────────────────────────────────────────────

    /// <summary>Deposit funds into an account</summary>
    [HttpPost("deposit")]
    public async Task<IActionResult> Deposit([FromBody] BalanceRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = _mt5.Deposit(request.Login, request.Amount, request.Comment ?? "API Deposit");
            await AuditAsync("deposit", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Deposit successful", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("deposit", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Withdraw ──────────────────────────────────────────────────────

    /// <summary>Withdraw funds from an account</summary>
    [HttpPost("withdraw")]
    public async Task<IActionResult> Withdraw([FromBody] BalanceRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = _mt5.Withdraw(request.Login, request.Amount, request.Comment ?? "API Withdrawal");
            await AuditAsync("withdraw", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Withdrawal successful", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("withdraw", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Credit ────────────────────────────────────────────────────────

    /// <summary>Add credit to an account</summary>
    [HttpPost("credit")]
    public async Task<IActionResult> Credit([FromBody] BalanceRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = _mt5.CreditIn(request.Login, request.Amount, request.Comment ?? "API Credit");
            await AuditAsync("credit", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Credit added", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("credit", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Remove credit from an account</summary>
    [HttpPost("credit/remove")]
    public async Task<IActionResult> RemoveCredit([FromBody] BalanceRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = _mt5.CreditOut(request.Login, request.Amount, request.Comment ?? "API Credit Removal");
            await AuditAsync("credit_remove", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Credit removed", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("credit_remove", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Bonus ─────────────────────────────────────────────────────────

    /// <summary>Add bonus to an account</summary>
    [HttpPost("bonus")]
    public async Task<IActionResult> Bonus([FromBody] BalanceRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = _mt5.Bonus(request.Login, request.Amount, request.Comment ?? "API Bonus");
            await AuditAsync("bonus", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Bonus added", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("bonus", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Correction ────────────────────────────────────────────────────

    /// <summary>Apply a balance correction (amount may be negative)</summary>
    [HttpPost("correction")]
    public async Task<IActionResult> Correction([FromBody] BalanceRequest request)
    {
        try
        {
            var dealId = _mt5.Correction(request.Login, request.Amount, request.Comment ?? "API Correction");
            await AuditAsync("correction", request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = "Correction applied", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync("correction", request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── Extended finance operations ───────────────────────────────────

    private async Task<IActionResult> ApplyOp(string opType, BalanceRequest request, Func<ulong, double, string, ulong> op, string defaultComment)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });
        try
        {
            var dealId = op(request.Login, request.Amount, request.Comment ?? defaultComment);
            await AuditAsync(opType, request.Login, request.Amount, dealId, request.Comment, "ok");
            return Ok(new { message = $"{opType} applied", dealId, login = request.Login, amount = request.Amount });
        }
        catch (Exception ex)
        {
            await AuditAsync(opType, request.Login, request.Amount, 0, request.Comment, "failed", ex.Message);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Apply a generic charge/fee to an account</summary>
    [HttpPost("charge")]
    public Task<IActionResult> Charge([FromBody] BalanceRequest request)
        => ApplyOp("charge", request, _mt5.Charge, "API Charge");

    /// <summary>Apply a commission charge to an account</summary>
    [HttpPost("commission")]
    public Task<IActionResult> Commission([FromBody] BalanceRequest request)
        => ApplyOp("commission", request, _mt5.Commission, "API Commission");

    /// <summary>Apply a daily commission charge to an account</summary>
    [HttpPost("commission/daily")]
    public Task<IActionResult> DailyCommission([FromBody] BalanceRequest request)
        => ApplyOp("commission_daily", request, _mt5.DailyCommission, "Daily Commission");

    /// <summary>Apply a monthly commission charge to an account</summary>
    [HttpPost("commission/monthly")]
    public Task<IActionResult> MonthlyCommission([FromBody] BalanceRequest request)
        => ApplyOp("commission_monthly", request, _mt5.MonthlyCommission, "Monthly Commission");

    /// <summary>Apply interest to an account</summary>
    [HttpPost("interest")]
    public Task<IActionResult> Interest([FromBody] BalanceRequest request)
        => ApplyOp("interest", request, _mt5.Interest, "Interest");

    /// <summary>Apply a dividend payment to an account</summary>
    [HttpPost("dividend")]
    public Task<IActionResult> Dividend([FromBody] BalanceRequest request)
        => ApplyOp("dividend", request, _mt5.Dividend, "Dividend");

    /// <summary>Apply a franked dividend payment to an account</summary>
    [HttpPost("dividend/franked")]
    public Task<IActionResult> DividendFranked([FromBody] BalanceRequest request)
        => ApplyOp("dividend_franked", request, _mt5.DividendFranked, "Franked Dividend");

    /// <summary>Apply a tax charge to an account</summary>
    [HttpPost("tax")]
    public Task<IActionResult> Tax([FromBody] BalanceRequest request)
        => ApplyOp("tax", request, _mt5.Tax, "Tax");

    /// <summary>Pay an agent commission</summary>
    [HttpPost("agent-commission")]
    public Task<IActionResult> AgentCommission([FromBody] BalanceRequest request)
        => ApplyOp("agent_commission", request, _mt5.AgentCommission, "Agent Commission");

    /// <summary>Pay a daily agent commission</summary>
    [HttpPost("agent-commission/daily")]
    public Task<IActionResult> AgentDailyCommission([FromBody] BalanceRequest request)
        => ApplyOp("agent_commission_daily", request, _mt5.AgentDailyCommission, "Agent Daily Commission");

    /// <summary>Pay a monthly agent commission</summary>
    [HttpPost("agent-commission/monthly")]
    public Task<IActionResult> AgentMonthlyCommission([FromBody] BalanceRequest request)
        => ApplyOp("agent_commission_monthly", request, _mt5.AgentMonthlyCommission, "Agent Monthly Commission");

    /// <summary>Apply a stop-out compensation credit to an account</summary>
    [HttpPost("stop-out-compensation")]
    public Task<IActionResult> StopOutCompensation([FromBody] BalanceRequest request)
        => ApplyOp("stop_out_compensation", request, _mt5.StopOutCompensation, "Stop Out Compensation");

    // ─── Transfer ──────────────────────────────────────────────────────

    /// <summary>Transfer funds between two accounts</summary>
    [HttpPost("transfer")]
    public async Task<IActionResult> Transfer([FromBody] TransferRequest request)
    {
        if (request.Amount <= 0)
            return BadRequest(new { message = "Amount must be positive" });

        ulong withdrawDealId = 0, depositDealId = 0;
        try
        {
            (withdrawDealId, depositDealId) = _mt5.Transfer(request.FromLogin, request.ToLogin, request.Amount);

            // Two log lines: one for the sending side, one for the receiving side
            await AuditAsync("transfer_out", request.FromLogin, request.Amount, withdrawDealId,
                $"Transfer to #{request.ToLogin}", "ok",
                fromLogin: request.FromLogin, toLogin: request.ToLogin);

            await AuditAsync("transfer_in", request.ToLogin, request.Amount, depositDealId,
                $"Transfer from #{request.FromLogin}", "ok",
                fromLogin: request.FromLogin, toLogin: request.ToLogin);

            return Ok(new
            {
                message = "Transfer successful",
                fromLogin = request.FromLogin,
                toLogin = request.ToLogin,
                amount = request.Amount,
                withdrawDealId,
                depositDealId
            });
        }
        catch (Exception ex)
        {
            // Log the failure against the source account
            await AuditAsync("transfer_out", request.FromLogin, request.Amount, withdrawDealId,
                $"Transfer to #{request.ToLogin} FAILED", "failed", ex.Message,
                fromLogin: request.FromLogin, toLogin: request.ToLogin);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ─── History ───────────────────────────────────────────────────────

    /// <summary>
    /// Query balance operation history stored in BalanceOpLogs.
    /// Filter by login, operation type, date range.
    /// Operation types: deposit | withdraw | credit | credit_remove | bonus | correction | transfer_out | transfer_in
    /// </summary>
    [HttpGet("history")]
    public async Task<IActionResult> GetHistory(
        [FromQuery] ulong?  login   = null,
        [FromQuery] string? opType  = null,
        [FromQuery] string? from    = null,
        [FromQuery] string? to      = null,
        [FromQuery] int     limit   = 500)
    {
        try
        {
            var query = _db.BalanceOpLogs.AsNoTracking().AsQueryable();

            if (login.HasValue && login.Value > 0)
                query = query.Where(x => x.Login == login.Value);

            if (!string.IsNullOrWhiteSpace(opType))
                query = query.Where(x => x.OperationType == opType);

            if (DateTime.TryParse(from, out var fromDate))
                query = query.Where(x => x.CreatedAt >= fromDate);

            if (DateTime.TryParse(to, out var toDate))
                query = query.Where(x => x.CreatedAt <= toDate.AddDays(1));

            var logs = await query
                .OrderByDescending(x => x.CreatedAt)
                .Take(limit)
                .ToListAsync();

            var okLogs = logs.Where(x => x.Status == "ok").ToList();

            return Ok(new
            {
                count   = logs.Count,
                summary = new
                {
                    totalOk         = okLogs.Count,
                    totalFailed     = logs.Count(x => x.Status == "failed"),
                    totalDeposited  = Math.Round(okLogs.Where(x => x.OperationType == "deposit").Sum(x => x.Amount), 2),
                    totalWithdrawn  = Math.Round(okLogs.Where(x => x.OperationType == "withdraw").Sum(x => x.Amount), 2),
                    totalCredit     = Math.Round(okLogs.Where(x => x.OperationType == "credit").Sum(x => x.Amount), 2),
                    totalBonus      = Math.Round(okLogs.Where(x => x.OperationType == "bonus").Sum(x => x.Amount), 2),
                    totalTransferOut= Math.Round(okLogs.Where(x => x.OperationType == "transfer_out").Sum(x => x.Amount), 2),
                    totalTransferIn = Math.Round(okLogs.Where(x => x.OperationType == "transfer_in").Sum(x => x.Amount), 2)
                },
                logs
            });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }
}
