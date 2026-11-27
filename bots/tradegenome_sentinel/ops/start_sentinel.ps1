# TradeGenome Sentinel supervisor: keeps the viewers and the Sentinel jobs running,
# as ordinary Windows processes (not Claude Code background jobs, which Claude Code stops under memory pressure).
# Every 30 s it starts whatever is not running; a job with Needs starts only once that viewer answers; and it checks the live
# feeds (Check-Feeds: alert when one stalls during the session). Logs: storage/bot-sentinel/logs/. Read-only market
# data, no orders. Stop everything with stop_sentinel.ps1.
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
    # only gold's viewer needs MySQL to start (natural gas computes its facts in memory)
    @{ Name = 'viewer-xau';     Port = 8766; NeedsDb = $true; Match = "'--port', '8766']"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8766']") + '"')) },
    @{ Name = 'viewer-natgas';  Port = 8768; Match = "'--port', '8768', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8768', '--instrument', 'natgas']") + '"')) },
    @{ Name = 'viewer-xag';     Port = 8772; Match = "'--port', '8772', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8772', '--instrument', 'xag']") + '"')) },
    @{ Name = 'viewer-cl';      Port = 8774; Match = "'--port', '8774', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8774', '--instrument', 'cl']") + '"')) },
    # bitcoin and ether (68_CRYPTO_LIVE_RECORDING.md): 24/7 recording, wired as the four markets
    @{ Name = 'viewer-btc';     Port = 8776; Match = "'--port', '8776', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8776', '--instrument', 'btc']") + '"')) },
    @{ Name = 'viewer-eth';     Port = 8778; Match = "'--port', '8778', '--instrument'"; Exe = $py;     Args = @('-I', '-c', ('"' + ($viewer -f "['lq-0.5', '--port', '8778', '--instrument', 'eth']") + '"')) },
    # CoinDCX feed worker (api-work 14 P2): one process polls the venue and publishes on Redis; the viewers follow it.
    # Same job as the T40's sentinel@feed-coindcx, so a Windows standby is never charts following a bus nobody feeds.
    @{ Name = 'feed-coindcx'; Match = "run_module('bots.tradegenome_sentinel.live.feed_worker'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['feed_worker']; runpy.run_module('bots.tradegenome_sentinel.live.feed_worker', run_name='__main__')" + '"')) }
    # alerts (34_ALERTS.md): strategy signals, price and zone alerts for every market → Windows notification + Telegram
    @{ Name = 'alerts'; Match = "run_module('bots.tradegenome_sentinel.alerts'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['alerts']; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')" + '"')) }
    # decisions (60_TRADE_DECISIONS.md): Telegram buttons, reply notes and reviews; saves notes only, no orders
    @{ Name = 'decisions'; Match = "run_module('bots.tradegenome_sentinel.decisions'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['decisions']; runpy.run_module('bots.tradegenome_sentinel.decisions', run_name='__main__')" + '"')) },
    # lens (97_ASK_BOT.md): TradeGenome Lens, its own Telegram bot; answers when asked, read-only
    @{ Name = 'lens'; Match = "run_module('bots.tradegenome_sentinel.lens'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['lens']; runpy.run_module('bots.tradegenome_sentinel.lens', run_name='__main__')" + '"')) },
    # account sync (36_COINDCX_ACCOUNT_SYNC.md P2): CoinDCX fills → journal trades every 15 s (read-only on CoinDCX)
    @{ Name = 'account-sync'; Match = "run_module('bots.tradegenome_sentinel.account'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['account', 'sync', '--loop']; runpy.run_module('bots.tradegenome_sentinel.account', run_name='__main__')" + '"')) }
    # auto (99_AUTO_TRADE_EXECUTION.md): auto trade, build step 1 DRY only, sends nothing
    @{ Name = 'auto'; Match = "run_module('bots.tradegenome_sentinel.auto'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['auto']; runpy.run_module('bots.tradegenome_sentinel.auto', run_name='__main__')" + '"')) },
    # account sync (36_COINDCX_ACCOUNT_SYNC.md P2): CoinDCX fills → journal trades every 15 s (read-only on CoinDCX)
    @{ Name = 'account-sync'; Match = "run_module('bots.tradegenome_sentinel.account'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['account', 'sync', '--loop']; runpy.run_module('bots.tradegenome_sentinel.account', run_name='__main__')" + '"')) }
    # news (62_NEWS_RISK.md): economic calendar, warnings before releases, reactions; warns only, no orders
    @{ Name = 'news'; Match = "run_module('bots.tradegenome_sentinel.news'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['news', 'run']; runpy.run_module('bots.tradegenome_sentinel.news', run_name='__main__')" + '"')) }
    # trail (64_TRAILING_SL.md): moves an armed position's own SL on CoinDCX, tighter only; follows the Close switch
    @{ Name = 'trail'; Match = "run_module('bots.tradegenome_sentinel.trail'"; Exe = $py;
       Args = @('-I', '-c', ('"' + "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['trail', 'run']; runpy.run_module('bots.tradegenome_sentinel.trail', run_name='__main__')" + '"')) }
)

# Home page (53_HOME_PAGE.md) and strategy library: read-only pages, one address for everything on phone and PC
$jobs += @{ Name = 'home'; Port = 8760; Match = "home import server; server.main()"; Exe = $py; Args = @('-I', '-c', ('"' + "import sys; sys.path.insert(0, r'$repo'); from bots.tradegenome_sentinel.home import server; server.main()" + '"')) }
$jobs += @{ Name = 'library'; Port = 8795; Match = 'library\server.py'; Exe = $py; Args = @('-I', ('"' + (Join-Path $repo 'bots\tradegenome_sentinel\library\server.py') + '"'), '--port', '8795') }


function Log($msg) { Add-Content -Path (Join-Path $logs 'supervisor.log') -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $msg) }

# the viewers bind 127.0.0.1; `tailscale serve` (phone access) listens on the same port numbers on the tailnet address
function Listening($port) { [bool](Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $port -State Listen -ErrorAction SilentlyContinue) }

# Laragon starts MySQL (port from .env, 3306 on both machines); after a boot that can take minutes, or need Start All.
$dbPort = 3306
$dbAlertMinutes = 3
$dbDownSince = $null
$dbAlerted = $false
function DbUp {
    $tcp = New-Object Net.Sockets.TcpClient
    try { $tcp.ConnectAsync('127.0.0.1', $dbPort).Wait(2000) -and $tcp.Connected } catch { $false } finally { $tcp.Close() }
}

function Check-Db {
    if (DbUp) {
        if ($script:dbAlerted) { Alert 'MySQL is running again' }
        $script:dbDownSince, $script:dbAlerted = $null, $false
        return
    }
    if (-not $script:dbDownSince) { $script:dbDownSince = Get-Date; Log 'MySQL not running; gold viewer waits for it' }
    if (-not $script:dbAlerted -and ((Get-Date) - $script:dbDownSince).TotalMinutes -ge $dbAlertMinutes) {
        Alert "MySQL NOT RUNNING for $dbAlertMinutes min: the gold viewer is waiting. Open Laragon and press Start All."
        $script:dbAlerted = $true
    }
}

function Answers($port) {
    try { (Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 "http://127.0.0.1:$port/api/meta").StatusCode -eq 200 } catch { $false }
}

# Running = its process exists (a viewer needs a minute or more to load before it opens its port), or its port listens.
function Running($job) {
    if ($job.Port -and (Listening $job.Port)) { return $true }
    $exe = [IO.Path]::GetFileNameWithoutExtension($job.Exe) + '.exe'
    [bool](Get-CimInstance Win32_Process -Filter "Name='$exe'" | Where-Object { $_.CommandLine -and $_.CommandLine.Contains($job.Match) })
}

# Feed watch: during the session, a viewer whose newest completed minute is more than $staleMinutes old (or that has
# not answered for that long) is STALE. Each change is logged once to supervisor.log and feed_alerts.log and shown as
# a Windows message; feed_health.json holds the latest check for both markets.
$staleMinutes = 5
# A viewer that has just opened reports "not fresh" with no error until its first poll catches up (38 s seen on 3 Nov), so
# that answer must last this long before it alerts. An answer with an error, or no answer, follows its own rule above.
$quietGraceMinutes = 2
$buildAlertMinutes = 5  # live/build_watch.py ALERT_AFTER
$feeds = @{ 8766 = @{ Name = 'gold'; Key = 'xau'; Stale = $false; Session = $true; LastAnswer = Get-Date }
            8768 = @{ Name = 'natural gas'; Key = 'natgas'; Stale = $false; Session = $true; LastAnswer = Get-Date }
            8772 = @{ Name = 'silver'; Key = 'xag'; Stale = $false; Session = $true; LastAnswer = Get-Date }
            8774 = @{ Name = 'crude'; Key = 'cl'; Stale = $false; Session = $true; LastAnswer = Get-Date }
            8776 = @{ Name = 'bitcoin'; Key = 'btc'; Stale = $false; Session = $true; LastAnswer = Get-Date }
            8778 = @{ Name = 'ether'; Key = 'eth'; Stale = $false; Session = $true; LastAnswer = Get-Date } }

# A health alert goes out like every alert (alerts notify: Windows notification + Telegram, listed on the page); if
# that fails, the plain Windows message box.
function Alert($msg, $market = 'system') {
    Log $msg
    Add-Content -Path (Join-Path $logs 'feed_alerts.log') -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $msg)
    $code = "import sys, runpy; sys.path.insert(0, r'$repo'); sys.argv=['alerts', 'notify', '$market', 'TradeGenome - health', sys.argv[1]]; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')"
    & $py -I -c $code $msg *> $null
    if ($LASTEXITCODE -ne 0) { try { & msg.exe $env:USERNAME /TIME:3600 "TradeGenome Sentinel: $msg" 2>$null } catch { } }
}

# True while "not fresh, no error" is younger than the grace. Once a market is already stale it stays stale.
function Hold-Quiet($f, $notFresh, $lastError, $now) {
    if (-not $notFresh -or $lastError) { $f.QuietSince = $null; return $false }
    if (-not $f.QuietSince) { $f.QuietSince = $now }
    (-not $f.Stale) -and (($now - $f.QuietSince).TotalMinutes -lt $quietGraceMinutes)
}

function Check-Feeds {
    $now = Get-Date
    $health = @{}
    foreach ($port in $feeds.Keys) {
        $f = $feeds[$port]
        $s = $null
        try { $s = Invoke-RestMethod -TimeoutSec 10 "http://127.0.0.1:$port/api/live/status" } catch { }
        if ($s -and $s.latest_completed_close) {
            $f.LastAnswer = $now
            $f.Session = [bool]$s.session_open
            $age = ($now.ToUniversalTime() - ([datetimeoffset]::Parse($s.latest_completed_close)).UtcDateTime).TotalMinutes
            $why = if (-not $s.feed_fresh) { "feed not fresh ($($s.last_error))" } elseif ($age -gt $staleMinutes) { "newest minute $([int]$age) min old" } else { $null }
            $hold = Hold-Quiet $f (-not $s.feed_fresh) $s.last_error $now
        } else {
            $age = $null
            $hold = Hold-Quiet $f $false $null $now
            $down = ($now - $f.LastAnswer).TotalMinutes
            $why = if ($down -gt $staleMinutes) { "viewer :$port not answering for $([int]$down) min" } else { $null }
        }
        $stale = $f.Session -and $why -and -not $hold
        if ($stale -and -not $f.Stale) { Alert "$($f.Name) FEED STALE: $why" $f.Key }
        if (-not $stale -and $f.Stale) { Alert "$($f.Name) feed OK again" $f.Key }
        $f.Stale = [bool]$stale
        # Live history build (live/build_watch.py bw-0.1, in every viewer): the viewer logs and repairs it itself; one
        # alert when it stays not ok for $buildAlertMinutes, one when it is OK again. Any hour, any market.
        $b = if ($s) { $s.build_health } else { $null }
        if ($b) {
            $bad = $b.state -notin @('ok', 'loading')
            if ($bad) { if (-not $f.BuildBadSince) { $f.BuildBadSince = $now } } else { $f.BuildBadSince = $null }
            if ($bad -and -not $f.BuildAlerted -and ($now - $f.BuildBadSince).TotalMinutes -ge $buildAlertMinutes) {
                Alert "$($f.Name) LIVE HISTORY $($b.state.ToUpper()): $($b.reason) - the viewer is repairing it (repairs $($b.repairs)); log: storage/bot-sentinel/logs/live_build.log" $f.Key
                $f.BuildAlerted = $true
            }
            if (-not $bad -and $b.state -eq 'ok' -and $f.BuildAlerted) { Alert "$($f.Name) live history OK again ($($b.reason))" $f.Key; $f.BuildAlerted = $false }
        }
        $health[$f.Name] = @{ port = $port; state = if ($s) { $s.state } else { 'NO ANSWER' }; session_open = $f.Session
            latest_completed_close = if ($s) { $s.latest_completed_close } else { $null }
            age_minutes = if ($null -ne $age) { [math]::Round($age, 1) } else { $null }; stale = [bool]$stale; reason = $why
            build = if ($b) { $b.state } else { $null }; build_reason = if ($b) { $b.reason } else { $null } }
    }
    @{ checked_utc = $now.ToUniversalTime().ToString('o'); stale_after_minutes = $staleMinutes; markets = $health } |
        ConvertTo-Json -Depth 4 | Set-Content -Path (Join-Path $logs 'feed_health.json') -Encoding utf8
}

# One live machine only (doc 71): a job that talks to Telegram or CoinDCX does not start while the other machine (the
# T40) serves the home page. Asked at most every 5 minutes.
$liveJobs = @('alerts', 'decisions', 'account-sync', 'trail', 'lens', 'auto')
$guardAt = [datetime]::MinValue
$guardPeer = $null
function OtherLive {
    if (((Get-Date) - $script:guardAt).TotalMinutes -lt 5) { return $script:guardPeer }
    $script:guardAt = Get-Date
    $out = & $py -I (Join-Path $PSScriptRoot 'live_guard.py') 2>$null
    $script:guardPeer = if ($LASTEXITCODE -eq 1) { "$out" } else { $null }
    if ($script:guardPeer) { Log "live jobs held: $($script:guardPeer)" }
    $script:guardPeer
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
        if ($job.Needs -and -not (Answers $job.Needs)) { continue }  # a job with Needs waits for its viewer
        if ($job.NeedsDb -and -not (DbUp)) { continue }  # waiting here beats a crash and a new log every 35 s
        if ($liveJobs -contains $job.Name -and (OtherLive)) { continue }
        Start-Job1 $job
    }
    try { Check-Db } catch { Log "database check failed: $_" }
    try { Check-Feeds } catch { Log "feed check failed: $_" }
    if ($Once) { break }
    Start-Sleep -Seconds 30
} while ($true)
