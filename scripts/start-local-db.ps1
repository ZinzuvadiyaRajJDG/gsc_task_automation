# Starts the project's PRIVATE MariaDB (127.0.0.1:3307, data in .local-db/) for local development and tests.
# Why: the shared XAMPP MariaDB on 3306 wedged during development (a stuck ALTER TABLE blocked all queries).
# Usage:  powershell -File scripts/start-local-db.ps1
$root = Split-Path -Parent $PSScriptRoot
$cfg = Join-Path $root ".local-db\my.ini"
$mysqld = "C:\xampp\mysql\bin\mysqld.exe"
if (-not (Test-Path $cfg)) { Write-Error "Missing $cfg - see docs/DEPLOYMENT_GUIDE.md (Local development database)."; exit 1 }
if (Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue) { Write-Host "Local DB already listening on 3307."; exit 0 }
Start-Process -FilePath $mysqld -ArgumentList "--defaults-file=`"$cfg`"", "--console" -WindowStyle Hidden
Write-Host "Starting private MariaDB on 127.0.0.1:3307 ... wait a few seconds, then run: php artisan migrate --seed"
