namespace MT5WebAPI.Models;

// ═══════════════════════════════════════════════════════════
// ACCOUNT
// ═══════════════════════════════════════════════════════════

public class AccountInfo
{
    public ulong Login { get; set; }
    public string Name { get; set; } = "";
    public string Email { get; set; } = "";
    public string Group { get; set; } = "";
    public string Country { get; set; } = "";
    public string Phone { get; set; } = "";
    public double Balance { get; set; }
    public double Equity { get; set; }
    public double Margin { get; set; }
    public double MarginFree { get; set; }
    public double Credit { get; set; }
    public uint Leverage { get; set; }
    public string Currency { get; set; } = "";
}

// ═══════════════════════════════════════════════════════════
// USER
// ═══════════════════════════════════════════════════════════

public class UserInfo
{
    public ulong Login { get; set; }
    public string Name { get; set; } = "";
    public string Group { get; set; } = "";
    public uint Leverage { get; set; }
    public string Email { get; set; } = "";
    public string Phone { get; set; } = "";
    public string Country { get; set; } = "";
    public string Rights { get; set; } = "";
    public double Balance { get; set; }
    public double Credit { get; set; }
    public DateTime Registration { get; set; }
}

// ═══════════════════════════════════════════════════════════
// POSITION
// ═══════════════════════════════════════════════════════════

public class PositionInfo
{
    public ulong Ticket { get; set; }
    public ulong Login { get; set; }
    public string Symbol { get; set; } = "";
    public string Action { get; set; } = "";
    public double Volume { get; set; }
    public double PriceOpen { get; set; }
    public double PriceCurrent { get; set; }
    public double PriceSL { get; set; }
    public double PriceTP { get; set; }
    public double Profit { get; set; }
    public double Swap { get; set; }
    public DateTime OpenTime { get; set; }
}

// ═══════════════════════════════════════════════════════════
// DEAL
// ═══════════════════════════════════════════════════════════

public class DealInfo
{
    public ulong DealId { get; set; }
    public ulong PositionId { get; set; }
    public ulong OrderId { get; set; }
    public DateTime Time { get; set; }
    public string Action { get; set; } = "";
    public string Entry { get; set; } = "";
    public string Symbol { get; set; } = "";
    public double Volume { get; set; }
    public double Price { get; set; }
    public double PricePosition { get; set; }
    public double Profit { get; set; }
    public double Swap { get; set; }
    public double Commission { get; set; }
    public string Comment { get; set; } = "";
    public string Reason { get; set; } = "";
}

// ═══════════════════════════════════════════════════════════
// ORDER (PENDING)
// ═══════════════════════════════════════════════════════════

public class OrderInfo
{
    public ulong Ticket { get; set; }
    public ulong Login { get; set; }
    public string Symbol { get; set; } = "";
    public string Type { get; set; } = "";
    public double Volume { get; set; }
    public double VolumeCurrent { get; set; }
    public double PriceOrder { get; set; }
    public double PriceTrigger { get; set; }
    public double PriceSL { get; set; }
    public double PriceTP { get; set; }
    public string State { get; set; } = "";
    public DateTime TimeSetup { get; set; }
    public string Comment { get; set; } = "";
}

// ═══════════════════════════════════════════════════════════
// SYMBOL
// ═══════════════════════════════════════════════════════════

public class SymbolInfo
{
    public string Name { get; set; } = "";
    public string Path { get; set; } = "";
    public string Description { get; set; } = "";
    public string CurrencyBase { get; set; } = "";
    public string CurrencyProfit { get; set; } = "";
    public uint Digits { get; set; }
    public double ContractSize { get; set; }
    public double VolumeMin { get; set; }
    public double VolumeMax { get; set; }
    public double VolumeStep { get; set; }
    public int SpreadBalance { get; set; }
    public string TradeMode { get; set; } = "";
}

// ═══════════════════════════════════════════════════════════
// TICK
// ═══════════════════════════════════════════════════════════

public class TickInfo
{
    public string Symbol { get; set; } = "";
    public double Bid { get; set; }
    public double Ask { get; set; }
    public double Last { get; set; }
    public ulong Volume { get; set; }
    public DateTime Time { get; set; }
}
