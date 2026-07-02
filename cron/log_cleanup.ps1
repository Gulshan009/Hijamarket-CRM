# Log rotation & cleanup for c:\crm\logs.
# Schedule via Windows Task Scheduler (e.g. daily 03:00):
#   powershell -ExecutionPolicy Bypass -File C:\crm\cron\log_cleanup.ps1
#
# - Deletes stale rate-limit counter files (_rl_*.json) older than $RateLimitMaxAgeHours
# - Rotates large MT5WebAPI stdout/stderr logs (renames with timestamp, truncates original)
# - Deletes rotated/old *.log files older than $LogMaxAgeDays

param(
  [string]$LogDir = "C:\crm\logs",
  [int]$RateLimitMaxAgeHours = 24,
  [int]$LogMaxAgeDays = 30,
  [long]$RotateSizeBytes = 10MB
)

$ErrorActionPreference = "Stop"
if (-not (Test-Path $LogDir)) { Write-Host "Log directory $LogDir not found, nothing to do."; exit 0 }

# ── Prune stale rate-limit counter files ────────────────────────────────────
$cutoff = (Get-Date).AddHours(-$RateLimitMaxAgeHours)
Get-ChildItem $LogDir -Filter "_rl_*.json" | Where-Object { $_.LastWriteTime -lt $cutoff } |
  ForEach-Object { Remove-Item $_.FullName -Force; Write-Host "Removed stale rate-limit file $($_.Name)" }

# ── Rotate large application logs ───────────────────────────────────────────
Get-ChildItem $LogDir -Filter "*.log" | Where-Object { $_.Length -gt $RotateSizeBytes } |
  ForEach-Object {
    $stamp    = Get-Date -Format "yyyyMMdd_HHmmss"
    $rotated  = Join-Path $LogDir "$($_.BaseName)_$stamp.log"
    Copy-Item $_.FullName $rotated -Force
    Clear-Content $_.FullName
    Write-Host "Rotated $($_.Name) -> $(Split-Path $rotated -Leaf)"
  }

# ── Delete old rotated/log files ────────────────────────────────────────────
$logCutoff = (Get-Date).AddDays(-$LogMaxAgeDays)
Get-ChildItem $LogDir -Filter "*.log" | Where-Object { $_.LastWriteTime -lt $logCutoff -and $_.Name -match '_\d{8}_\d{6}\.log$' } |
  ForEach-Object { Remove-Item $_.FullName -Force; Write-Host "Deleted old log $($_.Name)" }

Write-Host "Log cleanup complete."
