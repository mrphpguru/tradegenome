# Ensures the Kotak Neo sidecar is running and logged in.
# Idempotent: safe to run at logon AND on a daily schedule. Starts the sidecar
# only if it isn't already healthy, then runs `php artisan kotak:connect`.
# Logs to sidecar/ensure-kotak.log. See docs/KN-1_KOTAK_NEO_FEED.md.

$ErrorActionPreference = 'Continue'

$sidecarDir = 'C:\laragon\www\tradegenome\sidecar'
$appDir     = 'C:\laragon\www\tradegenome'
$python     = Join-Path $sidecarDir '.venv\Scripts\python.exe'
$php        = 'C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe'
$health     = 'http://127.0.0.1:8765/health'
$log        = Join-Path $sidecarDir 'ensure-kotak.log'

function Write-Log($msg) {
    $line = "{0}  {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $msg
    Add-Content -Path $log -Value $line -Encoding utf8
}

function Test-Health {
    try {
        $r = Invoke-WebRequest -Uri $health -UseBasicParsing -TimeoutSec 3
        return $r.StatusCode -eq 200
    } catch {
        return $false
    }
}

Write-Log '--- ensure-kotak-connected start ---'

if (Test-Health) {
    Write-Log 'Sidecar already healthy.'
} else {
    Write-Log 'Sidecar not responding — starting uvicorn (hidden, detached).'
    $sidecarLog = Join-Path $sidecarDir 'sidecar.log'
    Start-Process -FilePath $python `
        -ArgumentList '-m','uvicorn','main:app','--host','127.0.0.1','--port','8765','--ws','none' `
        -WorkingDirectory $sidecarDir `
        -WindowStyle Hidden `
        -RedirectStandardOutput $sidecarLog `
        -RedirectStandardError (Join-Path $sidecarDir 'sidecar.err.log')

    $up = $false
    foreach ($i in 1..20) {
        Start-Sleep -Seconds 1
        if (Test-Health) { $up = $true; Write-Log "Sidecar healthy after ${i}s."; break }
    }
    if (-not $up) { Write-Log 'ERROR: sidecar did not become healthy within 20s. Aborting connect.'; exit 1 }
}

Write-Log 'Running php artisan kotak:connect ...'
$out = & $php (Join-Path $appDir 'artisan') 'kotak:connect' 2>&1 | Out-String
Write-Log ("kotak:connect output: " + $out.Trim())
Write-Log '--- ensure-kotak-connected end ---'
