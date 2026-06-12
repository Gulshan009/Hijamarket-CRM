using MetaQuotes.MT5CommonAPI;
using Microsoft.AspNetCore.Mvc;
using MT5WebAPI.Models;
using MT5WebAPI.Services;

namespace MT5WebAPI.Controllers;

[ApiController]
[Route("api/[controller]")]
public class UserController : ControllerBase
{
    private readonly MT5ManagerService _mt5;

    public UserController(MT5ManagerService mt5)
    {
        _mt5 = mt5;
    }

    /// <summary>Get all users in a specific MT5 group</summary>
    [HttpGet]
    public IActionResult GetUsers([FromQuery] string? group = null)
    {
        if (string.IsNullOrWhiteSpace(group))
            return BadRequest(new { error = "'group' query parameter is required" });

        try
        {
            var users = _mt5.GetUsersByGroup(group);
            return Ok(new { count = users.Count, users });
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

    /// <summary>Get user details by login</summary>
    [HttpGet("{login}")]
    public IActionResult GetUser(ulong login)
    {
        try
        {
            var user = _mt5.UserGet(login);
            return Ok(user);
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

    /// <summary>Create a new MT5 user account</summary>
    [HttpPost("create")]
    public IActionResult CreateUser([FromBody] CreateUserRequest request)
    {
        try
        {
            var user = _mt5.UserAdd(
                request.Name, request.Group, request.Login, request.Leverage,
                request.MasterPassword, request.InvestorPassword,
                request.Email, request.Phone, request.Country);

            return Ok(new { message = "User created successfully", user });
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

    /// <summary>Update user properties (name, group, leverage, etc.)</summary>
    [HttpPut("{login}")]
    public IActionResult UpdateUser(ulong login, [FromBody] UpdateUserRequest request)
    {
        try
        {
            _mt5.UserUpdate(login, request.Name, request.Group, request.Leverage,
                request.Email, request.Phone, request.Country);
            return Ok(new { message = "User updated", login });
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

    /// <summary>Delete a user account</summary>
    [HttpDelete("{login}")]
    public IActionResult DeleteUser(ulong login)
    {
        try
        {
            _mt5.UserDelete(login);
            return Ok(new { message = "User deleted", login });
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

    /// <summary>Change master (main) password</summary>
    [HttpPost("{login}/password/master")]
    public IActionResult ChangeMasterPassword(ulong login, [FromBody] PasswordRequest request)
    {
        try
        {
            _mt5.UserPasswordChange(login, request.Password, CIMTUser.EnUsersPasswords.USER_PASS_MAIN);
            return Ok(new { message = "Master password changed", login });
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

    /// <summary>Change investor (read-only) password</summary>
    [HttpPost("{login}/password/investor")]
    public IActionResult ChangeInvestorPassword(ulong login, [FromBody] PasswordRequest request)
    {
        try
        {
            _mt5.UserPasswordChange(login, request.Password, CIMTUser.EnUsersPasswords.USER_PASS_INVESTOR);
            return Ok(new { message = "Investor password changed", login });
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

    /// <summary>Get user profile + positions + recent activity</summary>
    [HttpGet("{login}/profile")]
    public IActionResult GetProfile(ulong login)
    {
        try
        {
            var user = _mt5.UserGet(login);
            var account = _mt5.GetAccountInfo(login);

            var positions = new List<PositionInfo>();
            try { positions = _mt5.GetPositions(login); } catch { }

            var recentDeals = new List<DealInfo>();
            try { recentDeals = _mt5.GetDeals(login, 7).Where(d => d.Volume > 0).ToList(); } catch { }

            return Ok(new
            {
                user,
                account = new { account.Balance, account.Equity, account.Margin, account.MarginFree, account.Credit },
                openPositions = positions.Count,
                recentTrades = recentDeals.Count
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

    /// <summary>Get available trading groups</summary>
    [HttpGet("groups")]
    public IActionResult GetGroups()
    {
        try
        {
            var groups = _mt5.GetGroups();
            return Ok(new { count = groups.Count, groups });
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

    /// <summary>Validate a master/investor/API password for an account.</summary>
    [HttpPost("{login}/check-password")]
    public IActionResult CheckPassword(ulong login, [FromBody] CheckPasswordRequest req)
    {
        try
        {
            var type = req.Type?.ToLowerInvariant() switch
            {
                "investor" => CIMTUser.EnUsersPasswords.USER_PASS_INVESTOR,
                "api" => CIMTUser.EnUsersPasswords.USER_PASS_API,
                _ => CIMTUser.EnUsersPasswords.USER_PASS_MAIN,
            };

            var valid = _mt5.CheckPassword(login, req.Password, type);
            return Ok(new { login, type = type.ToString(), valid });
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

    /// <summary>Send a push notification to the account, falling back to internal mail if unsupported.</summary>
    [HttpPost("{login}/notify")]
    public IActionResult Notify(ulong login, [FromBody] NotifyRequest req)
    {
        try
        {
            var result = _mt5.SendPushNotification(login, req.Message, req.Subject);
            return Ok(result);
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
