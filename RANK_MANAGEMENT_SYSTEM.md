# XPortal Rank Management System - Complete Documentation

## Overview

The rank management system is a **multi-level marketing (MLM) / affiliate structure** that rewards users based on their referral network and rank progression. It enables automatic commission distribution, tier-based earnings, and progressive rank advancement.

---

## 1. Core Architecture

### Database Tables

The system relies on five main database tables:

| Table | Purpose |
|-------|---------|
| `rank_user_profiles` | User rank data (current rank, deposits, balances, withdrawal tracking) |
| `rank_definitions` | Rank level requirements (conditions to achieve Rank 1-7) |
| `rank_referral_links` | Referrer-referee relationships (builds the MLM tree) |
| `rank_profit_distributions` | Profit deposits awaiting admin approval |
| `rank_income_payouts` | Historical commission payouts to upline members |
| `rank_mt5_accounts` | Dedicated trading accounts for rank participants |
| `rank_direct_commissions` | 5% bonuses from direct referral signups |

---

## 2. Rank Progression System

### How Ranks Are Determined

Users achieve ranks based on **cumulative conditions**:

1. **Direct referee count** - Must have X direct referrals
2. **Referee qualification** - Referrals must meet deposit or rank thresholds

### Calculation Algorithm

```
Ranked Achievement Logic:
├─ Scan rank definitions in ascending order (Rank 1 → 7)
├─ For each rank level:
│  ├─ If rank requires another rank qualification:
│  │  └─ Count direct referrals who are AT that required rank
│  └─ Else (base rank):
│     └─ Count direct referrals with minimum deposit
│
├─ If count >= required direct refs:
│  └─ User achieves this rank level
├─ Else:
│  └─ STOP (sequential progression - no rank skipping)
│
└─ Return highest achieved rank
```

### Example Progression

| Rank | Requirements | Notes |
|------|--------------|-------|
| **Rank 1** | 2 direct refs with $500+ deposit | Base level (no qualification needed from refs) |
| **Rank 2** | 2 direct refs who are Rank 1 | Refs must have achieved Rank 1 |
| **Rank 3** | 3 direct refs who are Rank 2 | Refs must have achieved Rank 2 |
| **Rank 4** | 4 direct refs who are Rank 3 | Refs must have achieved Rank 3 |
| **Rank 5** | 5 direct refs who are Rank 4 | Progressive difficulty |
| **Rank 6** | 6 direct refs who are Rank 5 | Progressive difficulty |
| **Rank 7** | 7 direct refs who are Rank 6 | Maximum rank |

### Key Characteristics

- **Dynamic Recomputation**: Ranks are recalculated every time a user accesses the dashboard
- **Sequential Progression**: Users cannot skip ranks; must progress linearly
- **Inactive Refs Don't Count**: Only active users count towards rank requirements
- **Automatic Refresh Available**: Admin can run `run_rank_refresh` action to recompute all user ranks

---

## 3. Income Distribution - Rank-Based Differential Commission

### The Commission Structure

When a trader generates profit, it automatically cascades **up the referral chain** (maximum 7 levels):

#### Base Commission by Rank

```
Rank 1  → 10% of profit
Rank 2  → 20% of profit
Rank 3  → 30% of profit
Rank 4  → 40% of profit
Rank 5  → 50% of profit
Rank 6  → 60% of profit
Rank 7  → 70% of profit
```

### The Differential Rule (Anti-Double-Dipping)

The system prevents multiple payments for the same profit level:

- **Direct Referrer**: Earns their **full rank percentage**
- **Indirect Uplines**: Earn only the **increment above** what was already paid to someone below them in the chain

### Distribution Example

**Scenario**: Trader Z generates $100 profit
**Referral chain**: Z ← Y (Rank 1) ← X (Rank 3) ← W (Rank 5)

```
Profit: $100

Level 1 - Y (Rank 1, Direct Referrer):
├─ Entitled: 10%
├─ Already paid: 0%
├─ Effective: 10% - 0% = 10%
└─ Receives: $10 ✓

Level 2 - X (Rank 3, Indirect):
├─ Entitled: 30%
├─ Already paid: 10% (to Y)
├─ Effective: 30% - 10% = 20%
└─ Receives: $20 ✓

Level 3 - W (Rank 5, Indirect):
├─ Entitled: 50%
├─ Already paid: 30% (to X)
├─ Effective: 50% - 30% = 20%
└─ Receives: $20 ✓

Level 4+:
├─ No more upline
└─ Distribution stops

Total Distributed: $50 (50% of $100)
Remaining: $50 (held or distributed to platform/reserve)
```

### Edge Cases Handled

1. **Different direct referrer**: If X had directly referred Z instead:
   - X earns 30% (not 20%)
   - Y is not in Z's upline chain

2. **Deactivated uplines**: Inactive users don't receive payouts, but chain continues up

3. **Max 7 levels**: Distribution stops after 7 upline levels, regardless of chain length

---

## 4. Profit Distribution Flow

### Step-by-Step Process

```
1. TRADER GENERATES PROFIT (via MT5 Trading Account)
   └─ Account balance increases

2. ADMIN CREATES DISTRIBUTION REQUEST
   └─ Uses get_trading_profit to fetch current balance
   └─ Calculates: profit = (balance - initial_deposit)
   └─ Creates rank_profit_distributions record
   └─ Status: 'pending'

3. ADMIN APPROVES DISTRIBUTION
   └─ Calls approve_distribution action
   └─ Triggers distributeRankIncome() function

4. distributeRankIncome() EXECUTES
   ├─ Walks upline chain (max 7 levels)
   ├─ For each upline member:
   │  ├─ Gets their current_rank
   │  ├─ Calculates entitled % (rank * 10)
   │  ├─ Applies differential rule
   │  ├─ Inserts into rank_income_payouts
   │  └─ Credits their withdrawal_wallet
   └─ Updates distribution status to 'distributed'

5. USER REQUESTS WITHDRAWAL
   ├─ Max amount: 2 × initial_deposit
   ├─ Can withdraw: min(withdrawal_wallet, remaining_limit)
   └─ Transfers to main account wallet

6. WITHDRAWAL LIMIT REACHED
   ├─ If total_withdrawn >= (2 × initial_deposit)
   └─ Account auto-deactivates
      └─ Prevents further trading/commissions
```

### Withdrawal Limits

- **Max Withdrawable**: 2 × user's initial deposit
- **Source**: `withdrawal_wallet` (accumulated commissions)
- **Auto-Deactivation**: When limit reached, user rank profile marked inactive
- **Deactivation Effect**: User can no longer earn new commissions or trade

---

## 5. User-Facing API Endpoints

### API: `/api_rank_system.php`

All endpoints require session authentication (`$_SESSION['clogin']`).

#### `get_dashboard`
Returns user's rank profile and referral overview.

**Response Fields:**
```json
{
  "profile": {
    "user_id": 123,
    "current_rank": 2,
    "initial_deposit": 1000.00,
    "withdrawal_wallet": 500.50,
    "total_profit_earned": 2500.00,
    "total_withdrawn": 2000.00,
    "withdrawable_profit": 500.50,
    "withdrawal_limit": 2000.00,
    "remaining_limit": 0.00,
    "is_active": true,
    "direct_refs": 5
  },
  "rank_definitions": [...]
}
```

#### `get_referrals`
Returns list of direct referrals with their rank and deposit info.

**Response:**
```json
{
  "referrals": [
    {
      "id": 456,
      "name": "John Doe",
      "email": "john@example.com",
      "current_rank": 1,
      "initial_deposit": 500.00,
      "is_active": true,
      "joined_at": "2025-01-15 10:30:00"
    }
  ]
}
```

#### `get_income_history`
Paginated history of rank income payouts received.

**Parameters:** `page` (int, default 1)

**Response:**
```json
{
  "history": [
    {
      "id": 789,
      "trader_id": 999,
      "trader_name": "Jane Smith",
      "trader_email": "jane@example.com",
      "upline_level": 1,
      "percentage": 10,
      "amount": 25.50,
      "created_at": "2025-03-10 14:20:00"
    }
  ],
  "total": 47,
  "page": 1
}
```

#### `get_direct_commissions`
Returns 5% sign-up bonuses from direct referrals.

**Response:**
```json
{
  "commissions": [
    {
      "id": 555,
      "referee_id": 456,
      "referee_name": "John Doe",
      "referee_email": "john@example.com",
      "commission": 50.00,
      "paid_at": "2025-03-01 10:00:00"
    }
  ]
}
```

#### `get_rank_tree`
Returns upline chain (max 7 levels).

**Response:**
```json
{
  "upline_chain": [
    {"level": 1, "user_id": 789, "name": "Direct Referrer", "rank": 2},
    {"level": 2, "user_id": 890, "name": "Their Referrer", "rank": 3},
    ...
  ]
}
```

#### `get_rank_account`
Returns dedicated rank MT5 account information.

**Response:**
```json
{
  "account": {
    "mt5_login": "12345678",
    "account_type_name": "Standard",
    "initial_deposit": 1000.00,
    "balance": 1250.50,
    "equity": 1250.50
  }
}
```

#### `open_rank_account`
Creates a new dedicated rank MT5 account for the user.

**Response:**
```json
{
  "success": true,
  "account": {
    "mt5_login": "87654321",
    "password": "XXX",
    "platform": "MT5"
  }
}
```

#### `request_withdrawal`
Withdraws from rank wallet to main wallet.

**Parameters:**
```json
{
  "amount": 500.00
}
```

**Validations:**
- Amount ≤ remaining withdrawal limit
- Amount ≤ current withdrawal_wallet balance

---

## 6. Admin-Facing API Endpoints

### API: `/api_rank_admin.php`

All endpoints require admin authentication (`$_SESSION['admin_id']`).

#### `get_dashboard_stats`
System-wide analytics for rank system.

**Response:**
```json
{
  "stats": {
    "total_users": 150,
    "active_users": 120,
    "pending_distributions": 5,
    "total_distributed": 50000.00,
    "total_rank_payouts": 12500.00,
    "total_direct_commissions": 2500.00,
    "rank_distribution": [
      {"current_rank": 1, "cnt": 45},
      {"current_rank": 2, "cnt": 30},
      {"current_rank": 3, "cnt": 20}
    ]
  }
}
```

#### `list_users`
Paginated user list with optional search and rank filtering.

**Parameters:**
```json
{
  "page": 1,
  "search": "john",
  "rank": 2
}
```

**Response:** User profiles with rank details

#### `get_user_detail`
Full profile and distribution history for single user.

**Parameters:**
```json
{
  "user_id": 123
}
```

**Response:**
```json
{
  "user": {
    "user_id": 123,
    "email": "user@example.com",
    "current_rank": 2,
    "initial_deposit": 1000.00,
    "total_profit_earned": 2500.00,
    "direct_ref_count": 5,
    "distributions": [...]
  }
}
```

#### `list_distributions`
List profit distributions by status.

**Parameters:**
```json
{
  "status": "pending",
  "page": 1
}
```

**Status values:** `pending`, `approved`, `distributed`, `rejected`, `all`

#### `create_distribution`
Admin creates a profit entry (typically from MT5 sync).

**Parameters:**
```json
{
  "user_id": 123,
  "profit_amount": 500.00,
  "notes": "Manual entry from MT5"
}
```

#### `approve_distribution`
Approve a pending distribution and trigger rank income cascade.

**Parameters:**
```json
{
  "distribution_id": 555,
  "csrf_token": "XXX"
}
```

**Triggers:**
- `distributeRankIncome()` function
- Updates status to 'distributed'
- Credits all uplines' wallets

#### `reject_distribution`
Reject a pending distribution.

**Parameters:**
```json
{
  "distribution_id": 555,
  "reason": "Invalid profit amount",
  "csrf_token": "XXX"
}
```

#### `get_income_levels`
Retrieve current rank commission percentage configuration.

**Response:**
```json
{
  "levels": [
    {"rank": 1, "percentage": 10},
    {"rank": 2, "percentage": 20},
    ...
  ]
}
```

#### `update_income_levels`
Modify rank commission percentages.

**Parameters:**
```json
{
  "levels": [
    {"rank": 1, "percentage": 12},
    {"rank": 2, "percentage": 22}
  ],
  "csrf_token": "XXX"
}
```

#### `deactivate_user`
Manually deactivate a user's rank account (prevents trading/earning).

**Parameters:**
```json
{
  "user_id": 123,
  "csrf_token": "XXX"
}
```

#### `reactivate_user`
Re-enable a deactivated rank account.

**Parameters:**
```json
{
  "user_id": 123,
  "csrf_token": "XXX"
}
```

#### `set_initial_deposit`
Override initial deposit (for manual corrections).

**Parameters:**
```json
{
  "user_id": 123,
  "amount": 1500.00,
  "csrf_token": "XXX"
}
```

#### `run_rank_refresh`
Recompute ranks for all users (resource-intensive).

**Parameters:**
```json
{
  "csrf_token": "XXX"
}
```

---

## 7. Key Concepts & Terms

| Term | Definition |
|------|-----------|
| **Rank Profile** | Auto-created user record tracking: initial deposit, total withdrawn, rank wallet balance, total earned, active status |
| **Rank Wallet** | Internal account where rank commissions are credited; separate from main trading wallet |
| **Direct Referral** | User you personally recruited (Level 1 in upline chain) |
| **Upline Chain** | Path of referrers from a user up to 7 levels maximum |
| **Rank Level** | User's current achievement (1-7) based on referral network quality |
| **Differential Commission** | Anti-fraud mechanism ensuring uplines only earn increment above what direct referrer earned |
| **Withdrawal Limit** | 2× initial deposit; account auto-deactivates when reached |
| **Direct Commission** | 5% signup bonus when your direct referral deposits into their rank account |
| **Rank Income** | Percentage payout from traders' profits in your upline tree |
| **Distribution Status** | Workflow: pending → approved → distributed (or rejected) |
| **Active Status** | User can trade/earn; inactive users excluded from rank calculations and don't receive payouts |

---

## 8. Security Features

### Authentication & Authorization

- **User API**: Requires `$_SESSION['clogin']` (user logged in)
- **Admin API**: Requires `$_SESSION['admin_id']` (admin logged in)
- **CSRF Protection**: Mutation actions require valid CSRF token
- **CORS Headers**: Configured for cross-origin requests

### Data Integrity

- **Prepared Statements**: All SQL queries use parameterized statements (prevents SQL injection)
- **Type Binding**: Parameters validated with explicit type declarations
- **Automatic Deactivation**: Withdrawal limit enforcement prevents abuse
- **Audit Logging**: Distribution approval/rejection tracked (via DB timestamps)

---

## 9. Workflow Examples

### Example 1: User Achieves Rank 2

```
User A (initial_deposit: $1000)
├─ Recruits 2 Rank 1 referrals (must have 2 Rank 1 refs)
│  ├─ User B: Rank 1 ($500+ deposit) ✓
│  └─ User C: Rank 1 ($500+ deposit) ✓
│
└─ System computes: A is Rank 2 ✓
   (Dashboard get_dashboard action will refresh rank dynamically)
```

### Example 2: Profit Distribution Cascade

```
User Z (Rank 1) generates $100 profit
├─ $100 goes to pending_distributions
├─ Admin approves → approve_distribution called
├─ distributeRankIncome() executes:
│  ├─ Find Z's direct referrer: Y (Rank 3)
│  │  ├─ Y entitled: 30% = $30
│  │  ├─ Already paid: $0
│  │  └─ Y receives: $30 ✓
│  │
│  ├─ Find Y's referrer: X (Rank 5)
│  │  ├─ X entitled: 50%
│  │  ├─ Already paid: 30% (to Y)
│  │  └─ X receives: 20% = $20 ✓
│  │
│  └─ No more uplines (max 7 levels)
│
└─ Distribution complete
   Y's wallet: +$30
   X's wallet: +$20
   Total paid: $50
```

### Example 3: Withdrawal Process

```
User A wants to withdraw
├─ Initial deposit: $1000
├─ Withdrawal limit: $2000
├─ Total already withdrawn: $1500
├─ Remaining limit: $500
│
├─ Rank wallet balance: $300
├─ Requested withdrawal: $400
│
├─ Validation:
│  ├─ $400 ≤ $500 (remaining limit)? YES ✓
│  └─ $400 ≤ $300 (wallet balance)? NO ✗
│
└─ Result: Cannot withdraw $400
   (User can only withdraw up to $300)
```

---

## 10. Performance Considerations

### Database Queries

- **Rank Computation**: O(n) where n = number of rank definitions (~7)
- **Referral Count**: Indexed on `rank_referral_links(referrer_id)`
- **Distribution Cascade**: Linear up upline chain (max 7 iterations)

### Caching Opportunities

- Rank definitions could be cached (static config)
- User rank could be cached if refresh frequency is low

### Bottlenecks

- `run_rank_refresh` is resource-intensive (recomputes all users)
- Recommend running during off-peak hours or as background job

---

## 11. Troubleshooting

### User's Rank Not Increasing

**Cause**: Direct referrals don't meet requirements
**Solution**: 
1. Check `rank_definitions` for actual requirements
2. Verify referrals are active (`is_active = 1`)
3. For Rank N, confirmalready-ranked referrals are actually Rank N-1
4. Run `get_referrals` to inspect referee details

### Commissions Not Received

**Cause**: Distribution not approved by admin
**Solution**:
1. Admin checks `list_distributions` for pending items
2. Admin calls `approve_distribution` (triggers cascade)
3. Check `rank_income_payouts` table for records

### Withdrawal Limit Reached

**Cause**: User hit 2× initial deposit limit
**Solution**:
1. Account auto-deactivates
2. Admin can `reactivate_user` if needed
3. User cannot earn new commissions while inactive

---

## 12. Related Files

| File | Purpose |
|------|---------|
| `api_rank_system.php` | User-facing API (dashboard, withdrawals, history) |
| `api_rank_admin.php` | Admin API (user management, distributions, config) |
| `cron_tier_progression.php` | Daily cron job for tier progression (IBs) |
| `Database.php` | Database connection abstraction |
| `session_bootstrap.php` | Session initialization & security |

---

## Summary

The XPortal Rank Management System is a sophisticated MLM platform that:

✅ **Tracks hierarchical referral networks** with sequential rank progression (0-7)
✅ **Automates commission distribution** using rank-based differential percentages
✅ **Ensures financial limits** with withdrawal caps and auto-deactivation
✅ **Provides transparent reporting** via user and admin dashboards
✅ **Maintains security** through authentication, CSRF protection, and input validation

**Key Innovation**: The differential commission rule prevents double-dipping, ensuring uplines earn fair incremental rewards while respecting their direct referrer's claim on a portion of profit.
