# MySQL backup for forex_crm with rotation.
# Schedule via Windows Task Scheduler (e.g. daily 02:00):
#   powershell -ExecutionPolicy Bypass -File C:\crm\cron\db_backup.ps1
#
# Keeps the last $Keep daily dumps (gzipped) in $Dest. Test a restore monthly:
#   gzip -d forex_crm_YYYYMMDD.sql.gz ; mysql -uUSER -p forex_crm_restore_test < forex_crm_YYYYMMDD.sql

param(
  [string]$DbName = "forex_crm",
  [string]$DbUser = "root",
  [string]$DbPass = "",
  [string]$MysqlDir = "C:\tools\mysql\current\bin",
  [string]$Dest = "C:\crm\backups",
  [int]$Keep = 14
)

$ErrorActionPreference = "Stop"
if (-not (Test-Path $Dest)) { New-Item -ItemType Directory -Force -Path $Dest | Out-Null }

$stamp = Get-Date -Format "yyyyMMdd_HHmmss"
$sql   = Join-Path $Dest "$DbName`_$stamp.sql"
$dump  = Join-Path $MysqlDir "mysqldump.exe"

$args = @("-u$DbUser", "--single-transaction", "--quick", "--routines", "--triggers", $DbName)
if ($DbPass -ne "") { $args = @("-p$DbPass") + $args }

Write-Host "Dumping $DbName -> $sql"
& $dump @args | Out-File -FilePath $sql -Encoding ascii
if ($LASTEXITCODE -ne 0) { throw "mysqldump failed (exit $LASTEXITCODE)" }

# gzip if 7-zip or gzip is available, else leave raw .sql
$gz = "$sql.gz"
try {
  $in  = [System.IO.File]::OpenRead($sql)
  $out = [System.IO.File]::Create($gz)
  $gzs = New-Object System.IO.Compression.GzipStream($out, [System.IO.Compression.CompressionLevel]::Optimal)
  $in.CopyTo($gzs); $gzs.Close(); $out.Close(); $in.Close()
  Remove-Item $sql -Force
  Write-Host "Compressed -> $gz"
} catch { Write-Host "gzip skipped: $_" }

# Rotation: keep newest $Keep
Get-ChildItem $Dest -Filter "$DbName`_*.sql*" | Sort-Object LastWriteTime -Descending |
  Select-Object -Skip $Keep | ForEach-Object { Remove-Item $_.FullName -Force; Write-Host "Pruned $($_.Name)" }

Write-Host "Backup complete."
