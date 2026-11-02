# Starts the strategy library page on http://127.0.0.1:8795/ (doc 48) and opens it in the browser.
#   powershell -ExecutionPolicy Bypass -File D:\laragon\www\tradegenome\bots\tradegenome_sentinel\library\start_library.ps1
$ErrorActionPreference = 'Stop'
$port = 8795
$server = Join-Path $PSScriptRoot 'server.py'
$repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$py = Join-Path $repo 'bots\.venv\Scripts\python.exe'
if (-not (Test-Path $py)) { throw "Python not found at $py" }
$url = "http://127.0.0.1:$port/"
if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) {
    "Already running: $url"; Start-Process $url; return
}
$proc = Start-Process -FilePath $py -ArgumentList '-I', "`"$server`"", '--port', "$port" -WindowStyle Hidden -PassThru
for ($i = 0; $i -lt 60; $i++) {
    if (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { break }
    if ($proc.HasExited) { throw "The library page stopped while starting (exit code $($proc.ExitCode))" }
    Start-Sleep -Milliseconds 500
}
"Strategy library running (pid $($proc.Id)): $url"
Start-Process $url
