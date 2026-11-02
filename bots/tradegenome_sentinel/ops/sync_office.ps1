# Office-machine sync (owner decision 2026-10-26: "home and office must work exactly same"). The home machine is the
# primary and owns the data (HANDOVER §00000); the office runs the same Sentinel stack, and its own copies of tracked
# data are throwaway. One command brings the office level with home:
#   1. stop the Sentinel stack;
#   2. back up the office's changes under storage/bot-* outside the repo, then discard them (home's copy wins);
#   3. git pull --ff-only (never merges, rebases or forces);
#   4. composer / pip installs when their lock files changed; Laravel migrations; Sentinel DDL;
#   5. load the pulled archive files into the local MySQL (idempotent);
#   6. start the Sentinel stack again.
# Refuses to run on the primary. Code changes made in the office are untouched: commit and push them as usual.
#   powershell -NoProfile -ExecutionPolicy Bypass -File bots\tradegenome_sentinel\ops\sync_office.ps1
#   log: storage\bot-sentinel\logs\sync.log · backups: %USERPROFILE%\tg-office-backup\<time>\
$ErrorActionPreference = 'Continue'
$repo = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$ops = $PSScriptRoot
$py = Join-Path $repo 'bots\.venv\Scripts\python.exe'
$logs = Join-Path $repo 'storage\bot-sentinel\logs'
New-Item -ItemType Directory -Force $logs | Out-Null
function Log($msg) { $line = "{0:u} {1}" -f (Get-Date).ToUniversalTime(), $msg; Add-Content -Path (Join-Path $logs 'sync.log') -Value $line; Write-Host $msg }
function Start-Stack {
    if (Get-ScheduledTask -TaskName 'TradeGenome Sentinel' -ErrorAction SilentlyContinue) { Start-ScheduledTask -TaskName 'TradeGenome Sentinel' }
    else { Start-Process powershell.exe -WindowStyle Hidden -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $ops 'start_sentinel.ps1')) }
    Log 'Sentinel stack started'
}
function Fail($msg) { Log "FAILED: $msg"; Start-Stack; exit 1 }

Set-Location $repo
& $py -I -c "import sys; sys.path.insert(0, r'$repo'); from bots.tradegenome_sentinel.archive.__main__ import is_primary; raise SystemExit(0 if is_primary() else 4)"
if ($LASTEXITCODE -eq 0) { Log 'this is the primary machine (SENTINEL_ARCHIVE_PRIMARY=1): nothing done'; exit 2 }
$branch = (git rev-parse --abbrev-ref HEAD).Trim()
if ($branch -ne 'main') { Log "repository is on '$branch', not main: nothing done"; exit 1 }

Log '--- office sync'
& (Join-Path $ops 'stop_sentinel.ps1') | ForEach-Object { Log $_ }

$data = @('storage/bot-sentinel', 'storage/bot-coach', 'storage/bot-backtest', 'storage/bot-captures') | Where-Object { Test-Path $_ }
$tracked = git diff --name-only HEAD -- $data
$untracked = git ls-files -o --exclude-standard -- $data
if ($tracked -or $untracked) {
    $backup = Join-Path $env:USERPROFILE ("tg-office-backup\{0:yyyy-MM-dd_HHmmss}" -f (Get-Date))
    New-Item -ItemType Directory -Force $backup | Out-Null
    git diff HEAD -- $data | Set-Content -Encoding utf8 (Join-Path $backup 'tracked.patch')
    foreach ($f in $untracked) {
        $dest = Join-Path $backup ("untracked\" + $f)
        New-Item -ItemType Directory -Force (Split-Path -Parent $dest) | Out-Null
        Copy-Item -LiteralPath $f -Destination $dest
    }
    git checkout HEAD -- $data 2>&1 | Out-Null
    git clean -fdq -- $data 2>&1 | Out-Null
    Log ("office data discarded ({0} changed, {1} new), backup: {2}" -f @($tracked).Count, @($untracked).Count, $backup)
}

$before = (git rev-parse HEAD).Trim()
git fetch origin 2>&1 | Out-Null
$pull = git pull --ff-only origin main 2>&1
if ($LASTEXITCODE -ne 0) { Fail "git pull --ff-only: $($pull -join ' ')" }
$after = (git rev-parse HEAD).Trim()
$changed = if ($before -ne $after) { git diff --name-only $before $after } else { @() }
Log ("pulled {0} -> {1} ({2} files)" -f $before.Substring(0, 7), $after.Substring(0, 7), @($changed).Count)

$laragon = Split-Path -Parent (Split-Path -Parent $repo)
$php = Get-ChildItem (Join-Path $laragon 'bin\php') -Directory -Filter 'php-8.3*' -ErrorAction SilentlyContinue | Sort-Object Name -Descending | Select-Object -First 1
if (-not $php) { Fail "Laragon PHP 8.3 not found under $laragon\bin\php" }
$php = Join-Path $php.FullName 'php.exe'

if ($changed -contains 'composer.lock') {
    $composer = Join-Path $laragon 'bin\composer\composer.phar'
    & $php $composer install --no-interaction 2>&1 | Select-Object -Last 2 | ForEach-Object { Log "composer: $_" }
}
if ($changed -contains 'bots/tradegenome_sentinel/requirements.txt') {
    & $py -m pip install -q -r bots\tradegenome_sentinel\requirements.txt 2>&1 | Select-Object -Last 2 | ForEach-Object { Log "pip: $_" }
}

& $php artisan migrate --force 2>&1 | Where-Object { $_ -match 'DONE|FAIL|Nothing|ERROR' } | ForEach-Object { Log "migrate: $($_.Trim())" }
if ($LASTEXITCODE -ne 0) { Fail 'artisan migrate' }

$dbPass = (Get-Content .env | Where-Object { $_ -match '^DB_PASSWORD=' } | Select-Object -First 1) -replace '^DB_PASSWORD=', ''
$env:SENTINEL_ADMIN_PASSWORD = $dbPass.Trim('"')
& $php database\sentinel\sentinel_db.php migrate 2>&1 | Select-Object -Last 2 | ForEach-Object { Log "sentinel ddl: $_" }
$ddl = $LASTEXITCODE
Remove-Item Env:\SENTINEL_ADMIN_PASSWORD -ErrorAction SilentlyContinue
if ($ddl -ne 0) { Fail 'sentinel_db.php migrate' }

$ingest = "import sys, json; sys.path.insert(0, r'$repo'); from bots.tradegenome_sentinel.archive import daily; from bots.tradegenome_sentinel.archive.__main__ import sync_to_mysql; [print(n, json.dumps(sync_to_mysql(market=daily.MARKETS[n]), default=str)) for n in ('gold', 'natgas', 'silver', 'crude') if daily.MARKETS[n].root.joinpath('manifest.jsonl').exists()]"
& $py -I -c $ingest 2>&1 | ForEach-Object { Log "mysql: $_" }
if ($LASTEXITCODE -ne 0) { Fail 'archive load into MySQL' }

Start-Stack
Log '--- office sync done'
