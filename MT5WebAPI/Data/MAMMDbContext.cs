using Microsoft.EntityFrameworkCore;

namespace MT5WebAPI.Data;

/// <summary>
/// Local SQLite context replacing the remote MAMM_TcopierTwo SQL Server database.
/// Stores profiles, master/investor accounts, sessions, and related data locally.
/// </summary>
public class MAMMDbContext : DbContext
{
    public MAMMDbContext(DbContextOptions<MAMMDbContext> options) : base(options) { }

    public DbSet<ProfileEntity>       Profiles       => Set<ProfileEntity>();
    public DbSet<MasterEntity>        Masters        => Set<MasterEntity>();
    public DbSet<InvestorEntity>      Investors      => Set<InvestorEntity>();
    public DbSet<SessionEntity>       Sessions       => Set<SessionEntity>();
    public DbSet<MasterRequestEntity> MasterRequests => Set<MasterRequestEntity>();
    public DbSet<TraderAccountEntity> TraderAccounts => Set<TraderAccountEntity>();
    public DbSet<AccountDWEntity>     AccountDW      => Set<AccountDWEntity>();

    protected override void OnModelCreating(ModelBuilder modelBuilder)
    {
        modelBuilder.Entity<ProfileEntity>(e =>
        {
            e.HasKey(x => x.ProfileId);
            e.HasIndex(x => x.Email).IsUnique();
            e.Property(x => x.ProfileId).ValueGeneratedOnAdd();
        });

        modelBuilder.Entity<MasterEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.ProfileId);
        });

        modelBuilder.Entity<InvestorEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.ProfileId);
        });

        modelBuilder.Entity<SessionEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Account);
        });

        modelBuilder.Entity<MasterRequestEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Status);
        });

        modelBuilder.Entity<TraderAccountEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Account);
        });

        modelBuilder.Entity<AccountDWEntity>(e =>
        {
            e.HasKey(x => x.Id);
            e.HasIndex(x => x.Account);
        });
    }
}

// ─── Entity Models ────────────────────────────────────────

public class ProfileEntity
{
    public int       ProfileId    { get; set; }
    public string?   Name         { get; set; }
    public string?   Email        { get; set; }
    public string?   Password     { get; set; }
    public string?   Country      { get; set; }
    public int       IsMaster     { get; set; }
    public int       IsInvestor   { get; set; }
    public int       Status       { get; set; }
    public int       MentorStatus { get; set; }
    public DateTime  CreatedOn    { get; set; }
    public DateTime? LastLogin    { get; set; }
    public string?   Session      { get; set; }
    public string?   Permission   { get; set; }
}

public class MasterEntity
{
    public int      Id            { get; set; }
    public int      ProfileId     { get; set; }
    public long?    Account       { get; set; }
    public string?  TradeType     { get; set; }
    public int      Status        { get; set; }
    public string?  Allocation    { get; set; }
    public decimal? AllocateValue { get; set; }
}

public class InvestorEntity
{
    public int      Id         { get; set; }
    public int      ProfileId  { get; set; }
    public decimal? Account    { get; set; }
    public decimal? Account_M  { get; set; }
    public int      Status     { get; set; }
    public decimal? Investment { get; set; }
    public decimal? PL         { get; set; }
}

public class SessionEntity
{
    public int      Id        { get; set; }
    public string   Account   { get; set; } = "";
    public string   Session   { get; set; } = "";
    public DateTime CreatedOn { get; set; }
    public int      Status    { get; set; }
}

public class MasterRequestEntity
{
    public int       Id        { get; set; }
    public int       ProfileId { get; set; }
    public long?     Account   { get; set; }
    public string?   Note      { get; set; }
    public int       Status    { get; set; }
    public DateTime  CreatedOn { get; set; }
}

public class TraderAccountEntity
{
    public int      Id        { get; set; }
    public long     Account   { get; set; }
    public string?  Name      { get; set; }
    public string?  Email     { get; set; }
    public string?  Group     { get; set; }
    public DateTime Timestamp { get; set; }
}

public class AccountDWEntity
{
    public int      Id        { get; set; }
    public long     Account   { get; set; }
    public decimal  Amount    { get; set; }
    public string?  Type      { get; set; }
    public string?  Comment   { get; set; }
    public DateTime CreatedOn { get; set; }
}
