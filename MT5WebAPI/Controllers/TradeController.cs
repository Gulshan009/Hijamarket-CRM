using MetaQuotes.MT5CommonAPI;
using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class TradeController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public TradeController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Close a position by ticket</summary>
    [HttpPost("close")]
    public IActionResult ClosePosition([FromBody] ClosePositionRequest request)
    {
        try
        {
            var id = _mt5.ClosePosition(request.Login, request.Ticket);
            return Ok(new { message = "Position closed", dealId = id, login = request.Login, ticket = request.Ticket });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Set or update stop loss / take profit on an open position</summary>
    [HttpPost("modify/sltp")]
    public IActionResult ModifySlTp([FromBody] ModifySlTpRequest request)
    {
        try
        {
            _mt5.ModifyPositionSLTP(request.Login, request.Ticket, request.Symbol, request.Sl, request.Tp);
            return Ok(new { success = true, message = "SL/TP updated", login = request.Login, ticket = request.Ticket, sl = request.Sl, tp = request.Tp });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Close part of an open position's volume, leaving the remainder open</summary>
    [HttpPost("partial-close")]
    public IActionResult PartialClose([FromBody] PartialCloseRequest request)
    {
        if (request.Volume <= 0)
            return BadRequest(new { error = "Volume must be greater than 0" });

        try
        {
            var id = _mt5.ClosePositionAtPrice(request.Login, request.Ticket, 0, "", request.Volume);
            return Ok(new { success = true, message = "Position partially closed", dealId = id, login = request.Login, ticket = request.Ticket, volume = request.Volume });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Close every open position for an account at market price</summary>
    [HttpPost("close-all/{login}")]
    public IActionResult CloseAll(ulong login)
    {
        try
        {
            var positions = _mt5.GetPositions(login);
            var results = new List<object>();
            int success = 0, failed = 0;

            foreach (var pos in positions)
            {
                try
                {
                    var dealId = _mt5.ClosePosition(login, pos.Ticket);
                    results.Add(new { ticket = pos.Ticket, symbol = pos.Symbol, ok = true, dealId, msg = "Closed" });
                    success++;
                }
                catch (Exception ex)
                {
                    results.Add(new { ticket = pos.Ticket, symbol = pos.Symbol, ok = false, msg = ex.Message });
                    failed++;
                }
            }

            return Ok(new
            {
                login,
                totalPositions = positions.Count,
                successCount = success,
                failedCount = failed,
                closed = success,
                failed,
                results
            });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Close every open position for multiple accounts, sequentially per account</summary>
    [HttpPost("bulk-close-all")]
    public IActionResult BulkCloseAll([FromBody] BulkCloseAllRequest request)
    {
        if (request.Logins == null || request.Logins.Length == 0)
            return BadRequest(new { error = "No logins provided" });
        if (request.Logins.Length > 1000)
            return BadRequest(new { error = "Maximum 1,000 accounts per batch" });

        var accounts = new List<object>();
        int totalClosed = 0, totalFailed = 0;

        foreach (var login in request.Logins)
        {
            try
            {
                var positions = _mt5.GetPositions(login);
                int success = 0, failed = 0;

                foreach (var pos in positions)
                {
                    try
                    {
                        _mt5.ClosePosition(login, pos.Ticket);
                        success++;
                    }
                    catch
                    {
                        failed++;
                    }
                }

                accounts.Add(new
                {
                    login,
                    positionsFound = positions.Count,
                    closed = success,
                    failed,
                    msg = positions.Count == 0 ? "No open positions" : $"Closed {success}/{positions.Count}"
                });
                totalClosed += success;
                totalFailed += failed;
            }
            catch (Exception ex)
            {
                accounts.Add(new { login, positionsFound = 0, closed = 0, failed = 0, msg = ex.Message });
            }
        }

        return Ok(new { accounts, totalClosed, totalFailed });
    }

    /// <summary>Execute a market Buy order</summary>
    [HttpPost("buy")]
    public IActionResult Buy([FromBody] MarketOrderRequest request)
    {
        try
        {
            var id = _mt5.Buy(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Buy order executed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Execute a market Sell order</summary>
    [HttpPost("sell")]
    public IActionResult Sell([FromBody] MarketOrderRequest request)
    {
        try
        {
            var id = _mt5.Sell(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Sell order executed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Place a Buy Limit pending order</summary>
    [HttpPost("buy-limit")]
    public IActionResult BuyLimit([FromBody] PendingOrderRequest request)
    {
        try
        {
            var id = _mt5.BuyLimit(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Buy Limit placed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume, price = request.Price });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Place a Sell Limit pending order</summary>
    [HttpPost("sell-limit")]
    public IActionResult SellLimit([FromBody] PendingOrderRequest request)
    {
        try
        {
            var id = _mt5.SellLimit(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Sell Limit placed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume, price = request.Price });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Place a Buy Stop pending order</summary>
    [HttpPost("buy-stop")]
    public IActionResult BuyStop([FromBody] PendingOrderRequest request)
    {
        try
        {
            var id = _mt5.BuyStop(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Buy Stop placed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume, price = request.Price });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Place a Sell Stop pending order</summary>
    [HttpPost("sell-stop")]
    public IActionResult SellStop([FromBody] PendingOrderRequest request)
    {
        try
        {
            var id = _mt5.SellStop(request.Login, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Sell Stop placed", dealId = id, login = request.Login, symbol = request.Symbol, volume = request.Volume, price = request.Price });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Place a generic order by specifying order type string</summary>
    [HttpPost("order")]
    public IActionResult PlaceOrder([FromBody] GenericOrderRequest request)
    {
        try
        {
            if (!Enum.TryParse<CIMTOrder.EnOrderType>(request.OrderType, true, out var orderType))
                return BadRequest(new { message = $"Invalid order type: {request.OrderType}. Use: OP_BUY, OP_SELL, OP_BUY_LIMIT, OP_SELL_LIMIT, OP_BUY_STOP, OP_SELL_STOP" });

            var id = _mt5.SendOrder(request.Login, orderType, request.Symbol, request.Volume, request.Price);
            return Ok(new { message = "Order executed", dealId = id, login = request.Login, type = request.OrderType, symbol = request.Symbol, volume = request.Volume });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Modify a pending order's price, SL and/or TP</summary>
    [HttpPut("order/{ticket}")]
    public IActionResult UpdateOrder(ulong ticket, [FromBody] UpdateOrderRequest request)
    {
        try
        {
            _mt5.UpdateOrder(request.Login, ticket, request.Symbol, request.Price, request.Sl, request.Tp);
            return Ok(new { success = true, ticket, login = request.Login, request.Price, request.Sl, request.Tp });
        }
        catch (NotSupportedException ex)
        {
            return StatusCode(501, new { error = ex.Message });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Cancel a pending order (moves it to history as cancelled)</summary>
    [HttpPost("order/{ticket}/cancel")]
    public IActionResult CancelOrder(ulong ticket, [FromBody] CancelOrderRequest request)
    {
        try
        {
            _mt5.CancelOrder(request.Login, ticket, request.Symbol);
            return Ok(new { success = true, ticket, login = request.Login });
        }
        catch (NotSupportedException ex)
        {
            return StatusCode(501, new { error = ex.Message });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }

    /// <summary>Get pending orders for an account</summary>
    [HttpGet("orders/{login}")]
    public IActionResult GetOrders(ulong login)
    {
        try
        {
            var orders = _mt5.GetOrders(login);
            return Ok(new { login, count = orders.Count, orders });
        }
        catch (MT5Exception ex)
        {
            return StatusCode(500, new { error = $"MT5 Error: {ex.Message}" });
        }
        catch (Exception ex)
        {
            return StatusCode(500, new { error = ex.Message });
        }
    }
}
