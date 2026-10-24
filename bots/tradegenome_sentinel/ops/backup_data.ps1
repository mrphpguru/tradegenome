# Daily off-machine backup of the primary machine's bot data (owner decision 2026-10-24: "commit push and daily auto
# push"). Run by archive\run_archive.cmd after the daily archive. Commits ONLY the data folders (storage/bot-*), never
# code or anything else staged, and pushes main to origin. Nothing to commit = nothing done. Any failure (commit, a
# rejected push because origin moved on, no network) is logged and shown as a Windows message; nothing is forced,
# rebased or reset — the data stays committed locally and the next run pushes it.
#   log: storage\bot-sentinel\logs\backup.log
$ErrorActionPreference = 'Continue'
$repo = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$logs = Join-Path $repo 'storage\bot-sentinel\logs'
New-Item -ItemType Directory -Force $logs | Out-Null
$log = Join-Path $logs 'backup.log'
function Log($msg) { Add-Content -Path $log -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $msg) }
function Fail($msg) {
    Log "FAILED: $msg"
    $text = "Data backup failed: $msg (see storage\bot-sentinel\logs\backup.log)"
    $py = Join-Path $repo 'bots\.venv\Scripts\python.exe'
    $code = "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['alerts', 'notify', 'system', 'TradeGenome - backup', sys.argv[1]]; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')"
    & $py -I -c $code $text *> $null
    if ($LASTEXITCODE -ne 0) { try { & msg.exe $env:USERNAME /TIME:3600 "TradeGenome $text" 2>$null } catch { } }
    exit 1
}

Set-Location $repo
$data = @('storage/bot-sentinel', 'storage/bot-coach', 'storage/bot-backtest', 'storage/bot-captures')
$branch = (git rev-parse --abbrev-ref HEAD).Trim()
if ($branch -ne 'main') { Fail "repository is on '$branch', not main; nothing committed" }

# untracked data files are added; tracked ones are committed with --only, which leaves anything else staged untouched
git add -- $data 2>&1 | Out-Null
$changed = git diff --cached --name-only -- $data
if ($changed) {
    $day = (Get-Date).ToUniversalTime().ToString('yyyy-MM-dd')
    $out = git commit --only -m "Data: daily backup $day (archive, live recordings, tracker records)" -m "Automatic: ops/backup_data.ps1 on the primary machine (data folders only)." -- $data 2>&1
    if ($LASTEXITCODE -ne 0) { Fail "commit: $($out -join ' ')" }
    Log "committed $(@($changed).Count) data files: $((git log -1 --format=%h).Trim())"
} else {
    Log 'no data changes to commit'
}

$ahead = (git rev-list --count origin/main..main 2>$null)
if ($ahead -eq '0') { Log 'origin/main already up to date'; exit 0 }
$out = git push origin main 2>&1
if ($LASTEXITCODE -ne 0) { Fail "push: $($out -join ' ')" }
Log "pushed main ($ahead commit(s))"
exit 0
