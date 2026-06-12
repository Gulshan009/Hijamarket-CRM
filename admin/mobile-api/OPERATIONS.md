# Mobile API — Operations Runbook

## Endpoints & layout
- Lives at `C:\crm\admin\mobile-api`, served by IIS at `https://admin.hijamarket.com/mobile-api/v1` (rewrite in `admin/web.config`).
- Reuses `config.php` (PDO `forex_crm`), the MT5WebAPI bridge (`localhost:5199`), and CRM helpers.
- Request logs: `C:\crm\logs\mobile-api-YYYYMMDD.log` (JSONL: t/ip/method/path/status/ms).

## Health & monitoring
- Health: `GET /mobile-api/v1/health` → `{db, mt5}` booleans.
- **Monitor**: `php C:\crm\cron\mobile_health_monitor.php` — schedule every 2–5 min (Task Scheduler). Emails/Telegrams admins on DEGRADED and RECOVERED. State in `logs/mobile_health_state.json`.
- Quick latency view (PowerShell):
  ```powershell
  Get-Content C:\crm\logs\mobile-api-$(Get-Date -f yyyyMMdd).log |
    ConvertFrom-Json | Measure-Object ms -Average -Maximum
  ```

## Backups & DR
- **Backup**: `powershell -File C:\crm\cron\db_backup.ps1` — daily 02:00 via Task Scheduler. Gzipped dumps in `C:\crm\backups`, keeps 14.
- **RPO** target: ≤ 24h (daily). For ≤ 1h, add binlog/replica.
- **RTO** target: ≤ 1h. **Restore**:
  ```
  gzip -d forex_crm_YYYYMMDD.sql.gz
  mysql -uroot forex_crm < forex_crm_YYYYMMDD.sql
  ```
- **Test the restore monthly** into a scratch DB (`forex_crm_restore_test`) — an untested backup is not a backup.

## Common incidents
| Symptom | Likely cause | Action |
|---|---|---|
| `/health` `mt5:false` | MT5WebAPI (:5199) down | Restart the .NET service; check `MT5WebAPI` logs |
| `/health` `db:false` | MySQL down / creds | Start MySQL; verify `.env` `CRM_DB_*` |
| Login 500s | `MOBILE_JWT_SECRET` missing | It now fails closed by design — set it in `.env` |
| Multipart upload resets (HTTP 000) | IIS/WAF blocks binary multipart | Uploads use **base64 JSON** by design — no action |
| Many 429s | rate limiter tripping | Expected under abuse; check `crm_action_rate_limits` |

## Secrets
`.env` holds `CRM_DB_*`, `MT5_API_*`, `MOBILE_JWT_SECRET`. Rotate `MOBILE_JWT_SECRET` to force a global re-login (all tokens invalidate). Restrict file perms.

## Token/session model
- Access 2h, refresh 30d, one-time-use refresh (rotation) with reuse detection (`crm_mobile_sessions`).
- `mobile_token_version` per user — bump (or logout) to revoke everything.
