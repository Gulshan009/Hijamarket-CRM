using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class RiskAnalysisController : ControllerBase
{
    private readonly MT5ManagerService _mt5;
    private readonly ILogger<RiskAnalysisController> _logger;

    public RiskAnalysisController(MT5ManagerService mt5, ILogger<RiskAnalysisController> logger)
    {
        _mt5 = mt5;
        _logger = logger;
    }

    /// <summary>Analyse a single account for robot/EA and scalping behaviour</summary>
    [HttpGet("{login}/summary")]
    public IActionResult GetSummary(ulong login, [FromQuery] int days = 30, [FromQuery] int maxDurationSec = 120)
    {
        try
        {
            List<DealInfo> deals;
            try
            {
                deals = _mt5.GetDeals(login, days);
            }
            catch (Exception ex) when (ex.Message.Contains("NOTFOUND") || ex.Message.Contains("NOT_FOUND"))
            {
                // Login not found or no deals — return empty analysis
                deals = new List<DealInfo>();
            }

            var analysis = AnalyseAccount(login, deals, days, maxDurationSec);
            return Ok(analysis);
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "RiskAnalysis summary failed for login {Login}", login);
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Bulk scan multiple accounts</summary>
    [HttpGet("bulk")]
    public IActionResult BulkScan(
        [FromQuery] string logins = "",
        [FromQuery] int days = 14,
        [FromQuery] bool includeAll = false,
        [FromQuery] int maxDurationSec = 120)
    {
        try
        {
            if (string.IsNullOrWhiteSpace(logins))
                return BadRequest(new { error = "No logins provided" });

            var loginList = logins.Split(',', StringSplitOptions.RemoveEmptyEntries)
                                  .Select(s => ulong.TryParse(s.Trim(), out var v) ? v : 0)
                                  .Where(v => v > 0)
                                  .Distinct()
                                  .ToList();

            if (loginList.Count == 0)
                return BadRequest(new { error = "No valid logins" });

            var results = new List<object>();

            foreach (var login in loginList)
            {
                try
                {
                    List<DealInfo> deals;
                    try
                    {
                        deals = _mt5.GetDeals(login, days);
                    }
                    catch (Exception ex) when (ex.Message.Contains("NOTFOUND") || ex.Message.Contains("NOT_FOUND"))
                    {
                        deals = new List<DealInfo>();
                    }

                    var analysis = AnalyseAccount(login, deals, days, maxDurationSec);

                    var robot = analysis["robot"] as Dictionary<string, object?>;
                    var scalping = analysis["scalping"] as Dictionary<string, object?>;

                    bool isRobot = robot != null && robot.ContainsKey("isRobot") && (bool)robot["isRobot"]!;
                    bool isScalper = scalping != null && scalping.ContainsKey("isScalper") && (bool)scalping["isScalper"]!;

                    // Include only flagged accounts unless includeAll is true
                    if (!includeAll && !isRobot && !isScalper)
                        continue;

                    results.Add(new
                    {
                        login,
                        robot,
                        scalping
                    });
                }
                catch (Exception ex)
                {
                    _logger.LogWarning(ex, "Bulk scan: failed for login {Login}, skipping", login);
                    // Skip accounts that fail (e.g. no deals, invalid login)
                }
            }

            return Ok(new
            {
                accounts = results,
                count = results.Count,
                days,
                scannedTotal = loginList.Count
            });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Bulk scan failed");
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Bulk scan all accounts in a MT5 group fetched directly from the manager (no login list needed)</summary>
    [HttpGet("bulk-mt5")]
    public IActionResult BulkScanFromManager(
        [FromQuery] string group = "*",
        [FromQuery] int days = 14,
        [FromQuery] bool includeAll = false,
        [FromQuery] int maxDurationSec = 120)
    {
        try
        {
            List<UserInfo> users;
            try
            {
                users = _mt5.GetUsersByGroup(group);
            }
            catch (Exception ex)
            {
                return StatusCode(503, new { error = $"Could not fetch accounts from MT5 manager: {ex.Message}" });
            }

            var results = new List<object>();

            foreach (var user in users)
            {
                var login = user.Login;
                try
                {
                    List<DealInfo> deals;
                    try
                    {
                        deals = _mt5.GetDeals(login, days);
                    }
                    catch (Exception ex) when (ex.Message.Contains("NOTFOUND") || ex.Message.Contains("NOT_FOUND"))
                    {
                        deals = new List<DealInfo>();
                    }

                    var analysis = AnalyseAccount(login, deals, days, maxDurationSec);
                    var robot    = analysis["robot"]    as Dictionary<string, object?>;
                    var scalping = analysis["scalping"] as Dictionary<string, object?>;

                    bool isRobot   = robot    != null && robot.ContainsKey("isRobot")   && (bool)robot["isRobot"]!;
                    bool isScalper = scalping != null && scalping.ContainsKey("isScalper") && (bool)scalping["isScalper"]!;

                    if (!includeAll && !isRobot && !isScalper)
                        continue;

                    results.Add(new
                    {
                        login,
                        mt5Name  = user.Name,
                        mt5Email = user.Email,
                        mt5Group = user.Group,
                        robot,
                        scalping
                    });
                }
                catch (Exception ex)
                {
                    _logger.LogWarning(ex, "Bulk MT5 scan: failed for login {Login}, skipping", login);
                }
            }

            return Ok(new
            {
                accounts     = results,
                count        = results.Count,
                days,
                scannedTotal = users.Count
            });
        }
        catch (Exception ex)
        {
            _logger.LogError(ex, "Bulk MT5 scan from manager failed");
            return StatusCode(500, new { error = ex.Message });
        }
    }

    // ═══════════════════════════════════════════════════════════
    // ANALYSIS ENGINE
    // ═══════════════════════════════════════════════════════════

    private Dictionary<string, object?> AnalyseAccount(ulong login, List<DealInfo> allDeals, int days, int maxDurationSec)
    {
        // Filter to actual trading deals (buy/sell with volume)
        // MT5 Action: 0 = DEAL_BUY, 1 = DEAL_SELL, 2 = DEAL_BALANCE, etc.
        // Handles both numeric ("0","1") and string ("DEAL_BUY") enum formats
        var tradingDeals = allDeals
            .Where(d => d.Volume > 0 && IsTradingAction(d.Action))
            .OrderBy(d => d.Time)
            .ToList();

        var robot = AnalyseRobot(tradingDeals, days);
        var scalping = AnalyseScalping(tradingDeals, days, maxDurationSec);

        return new Dictionary<string, object?>
        {
            ["login"] = login,
            ["days"] = days,
            ["totalDeals"] = allDeals.Count,
            ["tradingDeals"] = tradingDeals.Count,
            ["robot"] = robot,
            ["scalping"] = scalping
        };
    }

    // ─── Robot / EA Detection ────────────────────────────────

    private Dictionary<string, object?> AnalyseRobot(List<DealInfo> deals, int days)
    {
        int tradeCount = deals.Count;

        if (tradeCount == 0)
        {
            return new Dictionary<string, object?>
            {
                ["isRobot"] = false,
                ["confidence"] = "none",
                ["riskScore"] = 0,
                ["tradeCount"] = 0,
                ["tradesPerDay"] = 0.0,
                ["expertReasonRatio"] = 0.0,
                ["numericCommentRatio"] = 0.0,
                ["nightTradeRatio"] = 0.0,
                ["intervalCV"] = 0.0,
                ["reason"] = "No trades found in this period",
                ["signals"] = new List<string>(),
                ["sampleComments"] = new List<string>()
            };
        }

        double tradesPerDay = (double)tradeCount / Math.Max(1, days);

        // 1. Expert reason ratio — deals opened via Expert Advisor
        // MT5 Reason: 0=CLIENT, 1=EXPERT, 2=DEALER, 3=SL, 4=TP, 5=SO, 16=GATEWAY
        int expertCount = deals.Count(d =>
        {
            var r = d.Reason.Trim();
            return r.Equals("DEAL_REASON_EXPERT", StringComparison.OrdinalIgnoreCase)
                || r.Equals("1")
                || r.Contains("EXPERT", StringComparison.OrdinalIgnoreCase);
        });
        double expertRatio = (double)expertCount / tradeCount;

        // 2. Numeric comment pattern — EAs often put numeric IDs as comments
        int numericCommentCount = deals.Count(d =>
        {
            var c = d.Comment?.Trim() ?? "";
            return c.Length > 0 && c.All(ch => char.IsDigit(ch) || ch == '.' || ch == '-');
        });
        double numericCommentRatio = (double)numericCommentCount / tradeCount;

        // 3. Night trading ratio (22:00 - 06:00 UTC)
        int nightCount = deals.Count(d =>
        {
            int hour = d.Time.Hour;
            return hour >= 22 || hour < 6;
        });
        double nightRatio = (double)nightCount / tradeCount;

        // 4. Interval regularity — coefficient of variation of intervals between trades
        double intervalCV = 0;
        if (tradeCount >= 3)
        {
            var intervals = new List<double>();
            for (int i = 1; i < deals.Count; i++)
            {
                intervals.Add((deals[i].Time - deals[i - 1].Time).TotalSeconds);
            }
            var positiveIntervals = intervals.Where(x => x > 0).ToList();
            if (positiveIntervals.Count >= 2)
            {
                double mean = positiveIntervals.Average();
                double stdDev = Math.Sqrt(positiveIntervals.Average(x => Math.Pow(x - mean, 2)));
                intervalCV = mean > 0 ? stdDev / mean : 0;
            }
        }

        // ── Scoring ──
        int riskScore = 0;
        var signals = new List<string>();

        // Expert reason is the strongest signal
        if (expertRatio > 0.8)
        {
            riskScore += 40;
            signals.Add($"Expert Advisor reason on {expertRatio * 100:F0}% of trades (very high)");
        }
        else if (expertRatio > 0.5)
        {
            riskScore += 25;
            signals.Add($"Expert Advisor reason on {expertRatio * 100:F0}% of trades (elevated)");
        }
        else if (expertRatio > 0.2)
        {
            riskScore += 10;
            signals.Add($"Expert Advisor reason on {expertRatio * 100:F0}% of trades (moderate)");
        }

        // Numeric comments (typical of EAs)
        if (numericCommentRatio > 0.7)
        {
            riskScore += 20;
            signals.Add($"Numeric-only comments on {numericCommentRatio * 100:F0}% of trades");
        }
        else if (numericCommentRatio > 0.4)
        {
            riskScore += 10;
            signals.Add($"Numeric-only comments on {numericCommentRatio * 100:F0}% of trades");
        }

        // High trade frequency
        if (tradesPerDay > 50)
        {
            riskScore += 15;
            signals.Add($"Very high trade frequency: {tradesPerDay:F1} trades/day");
        }
        else if (tradesPerDay > 20)
        {
            riskScore += 10;
            signals.Add($"High trade frequency: {tradesPerDay:F1} trades/day");
        }

        // Night trading
        if (nightRatio > 0.6)
        {
            riskScore += 10;
            signals.Add($"Night trading: {nightRatio * 100:F0}% of trades between 22:00-06:00 UTC");
        }

        // Regular intervals (low CV means robot-like consistency)
        if (intervalCV > 0 && intervalCV < 0.3 && tradeCount >= 10)
        {
            riskScore += 15;
            signals.Add($"Very regular trade intervals (CV={intervalCV:F3}) — machine-like consistency");
        }
        else if (intervalCV > 0 && intervalCV < 0.5 && tradeCount >= 10)
        {
            riskScore += 8;
            signals.Add($"Somewhat regular trade intervals (CV={intervalCV:F3})");
        }

        // Determine confidence
        string confidence;
        bool isRobot;

        if (riskScore >= 60)
        {
            isRobot = true;
            confidence = "high";
        }
        else if (riskScore >= 35)
        {
            isRobot = true;
            confidence = "medium";
        }
        else if (riskScore >= 20)
        {
            isRobot = false;
            confidence = "low";
        }
        else
        {
            isRobot = false;
            confidence = "none";
        }

        string reason = isRobot
            ? $"Robot/EA detected with {confidence} confidence (score {riskScore}/100)"
            : $"No strong robot indicators (score {riskScore}/100)";

        // Sample deal comments for evidence
        var sampleComments = deals
            .Where(d => !string.IsNullOrWhiteSpace(d.Comment))
            .Select(d => d.Comment)
            .Distinct()
            .Take(8)
            .ToList();

        return new Dictionary<string, object?>
        {
            ["isRobot"] = isRobot,
            ["confidence"] = confidence,
            ["riskScore"] = riskScore,
            ["tradeCount"] = tradeCount,
            ["tradesPerDay"] = Math.Round(tradesPerDay, 2),
            ["expertReasonRatio"] = Math.Round(expertRatio, 4),
            ["numericCommentRatio"] = Math.Round(numericCommentRatio, 4),
            ["nightTradeRatio"] = Math.Round(nightRatio, 4),
            ["intervalCV"] = Math.Round(intervalCV, 4),
            ["reason"] = reason,
            ["signals"] = signals,
            ["sampleComments"] = sampleComments
        };
    }

    // ─── Scalping Detection ──────────────────────────────────

    private Dictionary<string, object?> AnalyseScalping(List<DealInfo> deals, int days, int maxDurationSec)
    {
        // Build closed trades by pairing ENTRY_IN and ENTRY_OUT by PositionId
        // MT5 Entry: 0 = ENTRY_IN, 1 = ENTRY_OUT, 2 = ENTRY_INOUT, 3 = ENTRY_OUT_BY
        var entryDeals = deals.Where(d => IsEntryIn(d.Entry)).ToList();
        var exitDeals = deals.Where(d => IsEntryOut(d.Entry)).ToList();

        var closedTrades = new List<ClosedTrade>();
        foreach (var exit in exitDeals)
        {
            var entry = entryDeals.FirstOrDefault(e => e.PositionId == exit.PositionId);
            if (entry != null)
            {
                double durationSec = (exit.Time - entry.Time).TotalSeconds;
                closedTrades.Add(new ClosedTrade
                {
                    PositionId = exit.PositionId,
                    CloseDealId = exit.DealId,
                    Symbol = exit.Symbol,
                    OpenTime = entry.Time,
                    CloseTime = exit.Time,
                    DurationSec = durationSec,
                    Profit = exit.Profit + exit.Swap + exit.Commission
                });
            }
        }

        int totalClosed = closedTrades.Count;

        if (totalClosed == 0)
        {
            return new Dictionary<string, object?>
            {
                ["isScalper"] = false,
                ["scalpRatio"] = 0.0,
                ["scalpTradeCount"] = 0,
                ["ultraScalpCount"] = 0,
                ["avgDurationSec"] = null,
                ["medianDurationSec"] = null,
                ["scalpWinRate"] = null,
                ["avgScalpProfit"] = null,
                ["avgNonScalpProfit"] = null,
                ["totalClosedTrades"] = 0,
                ["reason"] = "No closed trades found in this period",
                ["thresholds"] = new { maxDurationSec, minRatio = 0.4 },
                ["scalpTrades"] = new List<object>()
            };
        }

        // Scalp trades = trades closed within maxDurationSec
        var scalpTrades = closedTrades.Where(t => t.DurationSec <= maxDurationSec && t.DurationSec >= 0).ToList();
        var nonScalpTrades = closedTrades.Where(t => t.DurationSec > maxDurationSec).ToList();

        int scalpCount = scalpTrades.Count;
        int ultraScalpCount = scalpTrades.Count(t => t.DurationSec <= 60);
        double scalpRatio = (double)scalpCount / totalClosed;

        // Duration stats for scalp trades
        double? avgDuration = scalpTrades.Count > 0 ? scalpTrades.Average(t => t.DurationSec) : null;
        double? medianDuration = null;
        if (scalpTrades.Count > 0)
        {
            var sorted = scalpTrades.Select(t => t.DurationSec).OrderBy(x => x).ToList();
            int mid = sorted.Count / 2;
            medianDuration = sorted.Count % 2 == 0 ? (sorted[mid - 1] + sorted[mid]) / 2.0 : sorted[mid];
        }

        // Win rates
        double? scalpWinRate = scalpCount > 0
            ? (double)scalpTrades.Count(t => t.Profit > 0) / scalpCount
            : null;
        double? avgScalpProfit = scalpCount > 0 ? scalpTrades.Average(t => t.Profit) : null;
        double? avgNonScalpProfit = nonScalpTrades.Count > 0 ? nonScalpTrades.Average(t => t.Profit) : null;

        // Flag as scalper if scalp ratio >= 40%
        double minRatioThreshold = 0.4;
        bool isScalper = scalpRatio >= minRatioThreshold && scalpCount >= 3;

        string reason = isScalper
            ? $"Scalper detected: {scalpRatio * 100:F0}% of trades closed within {maxDurationSec}s"
            : $"Scalp ratio ({scalpRatio * 100:F0}%) is below {minRatioThreshold * 100:F0}% threshold";

        // Return all scalp trades for the table
        var scalpTradeDetails = scalpTrades
            .OrderByDescending(t => t.CloseTime)
            .Select(t => new
            {
                closeTime = t.CloseTime.ToString("yyyy-MM-ddTHH:mm:ssZ"),
                symbol = t.Symbol,
                positionId = t.PositionId,
                closeDealId = t.CloseDealId,
                durationSec = Math.Round(t.DurationSec, 1),
                profit = Math.Round(t.Profit, 2)
            })
            .ToList();

        return new Dictionary<string, object?>
        {
            ["isScalper"] = isScalper,
            ["scalpRatio"] = Math.Round(scalpRatio, 4),
            ["scalpTradeCount"] = scalpCount,
            ["ultraScalpCount"] = ultraScalpCount,
            ["avgDurationSec"] = avgDuration.HasValue ? Math.Round(avgDuration.Value, 1) : null,
            ["medianDurationSec"] = medianDuration.HasValue ? Math.Round(medianDuration.Value, 1) : null,
            ["scalpWinRate"] = scalpWinRate.HasValue ? Math.Round(scalpWinRate.Value, 4) : null,
            ["avgScalpProfit"] = avgScalpProfit.HasValue ? Math.Round(avgScalpProfit.Value, 2) : null,
            ["avgNonScalpProfit"] = avgNonScalpProfit.HasValue ? Math.Round(avgNonScalpProfit.Value, 2) : null,
            ["totalClosedTrades"] = totalClosed,
            ["reason"] = reason,
            ["thresholds"] = new { maxDurationSec, minRatio = minRatioThreshold },
            ["scalpTrades"] = scalpTradeDetails
        };
    }

    // ─── Helpers for MT5 enum matching ─────────────────────

    private static bool IsTradingAction(string action)
    {
        var a = action.Trim();
        // Numeric: 0 = BUY, 1 = SELL
        return a == "0" || a == "1"
            || a.Contains("BUY", StringComparison.OrdinalIgnoreCase)
            || a.Contains("SELL", StringComparison.OrdinalIgnoreCase);
    }

    private static bool IsEntryIn(string entry)
    {
        var e = entry.Trim();
        return e == "0"
            || e.Equals("ENTRY_IN", StringComparison.OrdinalIgnoreCase)
            || e.Contains("_IN", StringComparison.OrdinalIgnoreCase) && !e.Contains("OUT", StringComparison.OrdinalIgnoreCase);
    }

    private static bool IsEntryOut(string entry)
    {
        var e = entry.Trim();
        return e == "1" || e == "2" || e == "3"
            || e.Contains("OUT", StringComparison.OrdinalIgnoreCase)
            || e.Contains("INOUT", StringComparison.OrdinalIgnoreCase);
    }

    private class ClosedTrade
    {
        public ulong PositionId { get; set; }
        public ulong CloseDealId { get; set; }
        public string Symbol { get; set; } = "";
        public DateTime OpenTime { get; set; }
        public DateTime CloseTime { get; set; }
        public double DurationSec { get; set; }
        public double Profit { get; set; }
    }
}
