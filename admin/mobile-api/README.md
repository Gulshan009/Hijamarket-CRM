# ForexCRM Mobile API (`/api/v1`)

Stateless **JWT** REST API powering the native mobile app (Admin / Client / IB).
Reuses the CRM core: `config.php` (PDO `forex_crm`, helpers, MT5WebAPI bridge).
**Not** part of the PHP-session web portals — auth here is bearer-token only.

## Layout
```
api/
  index.php           Front controller (bootstrap, CORS, error->JSON, dispatch)
  routes.php          Route table
  _devrouter.php      Router for `php -S` local testing only
  src/
    Core/             Router, Request, Response, Jwt
    Auth.php          Token issuing + role middleware (client|ib|admin)
    Controllers/      Auth, Client, Ib, Admin, Meta
```

## Auth model
- Three identity tables: `crm_clients`, `crm_ibs`, `crm_admins` (all bcrypt `password`).
- Login requires an explicit `role`. Access token TTL 2h, refresh 60d.
- Each token embeds `pwv` (a hash of the password hash) — changing the password
  invalidates all existing tokens automatically.
- Client TOTP 2FA is honored: login returns `{twofa:"totp", challenge}`; submit the
  code to `POST /v1/auth/2fa`.

## Response envelope
```json
{ "success": true,  "data": <payload>, "meta": {...}, "message": "..." }
{ "success": false, "message": "...", "errors": {...} }
```

## Endpoints
| Method | Path | Role | Purpose |
|---|---|---|---|
| GET  | /v1/health | – | DB + MT5 bridge status |
| GET  | /v1/meta/branding | – | brand name, currency |
| POST | /v1/auth/login | – | `{role,email|username,password}` |
| POST | /v1/auth/2fa | – | `{challenge,code}` |
| POST | /v1/auth/refresh | – | `{refresh_token}` |
| GET  | /v1/auth/me | any | current profile |
| POST | /v1/auth/logout | any | invalidate (client session_token) |
| POST | /v1/auth/change-password | any | `{current_password,new_password}` |
| POST | /v1/push/register | any | `{token,platform}` register Expo push token |
| POST | /v1/push/unregister | any | `{token}` remove token |
| GET  | /v1/client/dashboard | client | totals + badges (live MT5) |
| GET  | /v1/client/accounts | client | accounts w/ live balance/equity |
| GET  | /v1/client/accounts/{login}/deals | client | recent deals |
| GET  | /v1/client/accounts/{login}/positions | client | open positions + account snapshot + P&L totals |
| GET/POST | /v1/client/accounts/{login}/orders | client | list pending orders / place market\|limit\|stop order |
| DELETE | /v1/client/accounts/{login}/orders/{ticket} | client | cancel pending order |
| POST | /v1/client/accounts/{login}/positions/{ticket}/close | client | full or partial (`{volume}`) close |
| POST | /v1/client/accounts/{login}/positions/{ticket}/sltp | client | set SL/TP (`{symbol,sl,tp}`) |
| GET  | /v1/client/symbols | client | tradable symbol list |
| GET  | /v1/client/symbols/{name}/tick | client | live bid/ask |
| POST | /v1/client/ticks | client | batch quotes (`{symbols:[..]}`) for watchlist |
| GET  | /v1/client/transactions | client | merged dep/wd/transfer feed |
| GET/POST | /v1/client/deposits | client | list / create request |
| GET/POST | /v1/client/withdrawals | client | list / create request |
| POST | /v1/client/transfers | client | internal transfer (MT5) |
| GET  | /v1/client/notifications | client | list |
| POST | /v1/client/notifications/{id}/read | client | mark read |
| GET/POST | /v1/client/tickets | client | list / create |
| GET  | /v1/client/tickets/{id} | client | thread |
| POST | /v1/client/tickets/{id}/reply | client | reply |
| GET/PUT | /v1/client/profile | client | view / update |
| GET  | /v1/ib/dashboard | ib | commission + network totals |
| GET  | /v1/ib/clients | ib | referred clients |
| GET  | /v1/ib/commissions | ib | commission ledger |
| GET  | /v1/ib/wallet | ib | wallet + txns |
| GET/POST | /v1/ib/withdrawals | ib | list / request |
| GET  | /v1/ib/links | ib | referral links |
| GET  | /v1/admin/overview | admin | KPIs + pending queues |
| GET  | /v1/admin/clients | admin | search clients |
| GET  | /v1/admin/deposits | admin | by status |
| POST | /v1/admin/deposits/{id}/approve\|reject | admin | posts to MT5 on approve |
| GET  | /v1/admin/withdrawals | admin | by status |
| POST | /v1/admin/withdrawals/{id}/approve\|reject | admin | posts to MT5 on approve |
| GET  | /v1/admin/ibs | admin | IB list |

## Local testing
```bash
php -S 127.0.0.1:8099 -t api api/_devrouter.php
curl http://127.0.0.1:8099/v1/health
```
In production Apache serves it at `/api/...` via `api/.htaccess`.

## Required `.env` keys (already present)
`CRM_DB_*`, `MT5_API_URL`, `MT5_API_KEY`, `MOBILE_JWT_SECRET`.
