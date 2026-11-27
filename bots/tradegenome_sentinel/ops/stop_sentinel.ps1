# Stops the Sentinel supervisor (start_sentinel.ps1), the viewers (:8766, :8768, :8772, :8774, :8776, :8778), the alerts
# loop and the account sync.
$ErrorActionPreference = 'SilentlyContinue'
Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" | Where-Object { $_.CommandLine -like '*start_sentinel.ps1*' -and $_.ProcessId -ne $PID } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -Confirm:$false; "stopped supervisor $($_.ProcessId)" }
Get-CimInstance Win32_Process -Filter "Name='python.exe'" | Where-Object { $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.alerts'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.decisions'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.account'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.news'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.trail'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.lens'*" -or $_.CommandLine -like "*run_module('bots.tradegenome_sentinel.auto'*" } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -Confirm:$false; "stopped alerts/decisions/account/news/trail/lens/auto $($_.ProcessId)" }
foreach ($port in 8760, 8795, 8766, 8768, 8772, 8774, 8776, 8778) {
    Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $port -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique |
        ForEach-Object { Stop-Process -Id $_ -Force -Confirm:$false; "stopped viewer :$port ($_)" }
}
