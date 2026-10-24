# TradeGenome Sentinel supervisor: keeps the gold and natural gas viewers and their Stage A forward trackers running,
# as ordinary Windows processes (not Claude Code background jobs, which Claude Code stops under memory pressure).
# Every 30 s it starts whatever is not running; a tracker starts only once its viewer answers. Logs:
# storage/bot-sentinel/logs/. Read-only market data, no orders. Stop everything with stop_sentinel.ps1.
#
#   powershell -NoProfile -ExecutionPolicy Bypass -File bots\tradegenome_sentinel\ops\start_sentinel.ps1
#   (add -Once to start what is missing and exit)
param([switch]$Once)

$ErrorActionPreference = 'Continue'
$repo = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$py = Join-Path $repo 'bots\.venv\Scripts\python.exe'
$logs = Join-Path $repo 'storage\bot-sentinel\logs'
New-Item -ItemType Directory -Force $logs | Out-Null
$viewer = "import sys; sys.path.insert(0, r'$repo'); from bots.tradegenome_sentinel.viewer import server; server.main({0})"

$jobs = @(
    @{ Name = 'viewer-xau';     Port = 8766; Match = "'--port', '8766']"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8766']") + '"')) },
    @{ Name = 'viewer-natgas';  Port = 8768; Match = "'--port', '8768', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8768', '--instrument', 'natgas']") + '"')) },
    @{ Name = 'tracker-xau';    Needs = 8766; Match = 'stagea_forward.mjs http://127.0.0.1:8766'; Exe = 'node';
       Args = @('bots/tradegenome_sentinel/research/stagea_forward.mjs', 'http://127.0.0.1:8766', '60') },
    # both trackers share one headless Chrome (default STAGEA_CDP_PORT 9341), one tab each
    @{ Name = 'tracker-natgas'; Needs = 8768; Match = 'stagea_forward.mjs http://127.0.0.1:8768'; Exe = 'node';
       Args = @('bots/tradegenome_sentinel/research/stagea_forward.mjs', 'http://127.0.0.1:8768', '60', 'storage/bot-sentinel/instruments/natgas/stagea_forward') }
)

function Log($msg) { Add-Content -Path (Join-Path $logs 'supervisor.log') -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $msg) }

function Listening($port) { [bool](Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) }

function Answers($port) {
    try { (Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 "http://127.0.0.1:$port/api/meta").StatusCode -eq 200 } catch { $false }
}

# Running = its process exists (a viewer needs a minute or more to load before it opens its port), or its port listens.
function Running($job) {
    if ($job.Port -and (Listening $job.Port)) { return $true }
    $exe = if ($job.Port) { 'python.exe' } else { 'node.exe' }
    [bool](Get-CimInstance Win32_Process -Filter "Name='$exe'" | Where-Object { $_.CommandLine -and $_.CommandLine.Contains($job.Match) })
}

function Start-Job1($job) {
    $stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMdd_HHmmss')
    if ($job.Env) { foreach ($k in $job.Env.Keys) { Set-Item "env:$k" $job.Env[$k] } }
    Start-Process -FilePath $job.Exe -ArgumentList $job.Args -WorkingDirectory $repo -WindowStyle Hidden `
        -RedirectStandardOutput (Join-Path $logs "$($job.Name)_$stamp.out.log") -RedirectStandardError (Join-Path $logs "$($job.Name)_$stamp.err.log") | Out-Null
    if ($job.Env) { foreach ($k in $job.Env.Keys) { Remove-Item "env:$k" -ErrorAction SilentlyContinue } }
    Log "started $($job.Name)"
}

$other = Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" |
    Where-Object { $_.ProcessId -ne $PID -and $_.CommandLine -like '*start_sentinel.ps1*' -and $_.CommandLine -notlike '*-Once*' }
if ($other -and -not $Once) { Log "supervisor already running (pid $($other.ProcessId -join ',')); exiting"; exit 0 }

Log "supervisor up (pid $PID)"
do {
    foreach ($job in $jobs) {
        if (Running $job) { continue }
        if ($job.Needs -and -not (Answers $job.Needs)) { continue }  # a tracker waits for its viewer
        Start-Job1 $job
    }
    if ($Once) { break }
    Start-Sleep -Seconds 30
} while ($true)
