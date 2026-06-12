using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

/// <summary>Internal mail and news broadcast to MT5 clients.</summary>
[ApiController]
[Route("api/communication")]
public class CommunicationController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public CommunicationController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Send an internal MT5 mail message to a specific account's mailbox.</summary>
    [HttpPost("mail/send")]
    public IActionResult SendMail([FromBody] SendMailRequest req)
    {
        try
        {
            _mt5.SendMail(req.ToLogin, req.Subject, req.Message);
            return Ok(new { success = true, toLogin = req.ToLogin, req.Subject });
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

    /// <summary>Broadcast a news item to clients.</summary>
    [HttpPost("news/send")]
    public IActionResult SendNews([FromBody] BroadcastNewsRequest req)
    {
        try
        {
            _mt5.BroadcastNews(req.Subject, req.Body, req.Category, req.Language);
            return Ok(new { success = true, req.Subject, req.Category, req.Language });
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
}
