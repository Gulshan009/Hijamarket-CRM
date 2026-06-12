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
