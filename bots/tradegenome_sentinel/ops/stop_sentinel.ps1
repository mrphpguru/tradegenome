# Stops the Sentinel supervisor (start_sentinel.ps1), both viewers (:8766, :8768) and both forward trackers.
$ErrorActionPreference = 'SilentlyContinue'
Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" | Where-Object { $_.CommandLine -like '*start_sentinel.ps1*' -and $_.ProcessId -ne $PID } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -Confirm:$false; "stopped supervisor $($_.ProcessId)" }
Get-CimInstance Win32_Process -Filter "Name='node.exe'" | Where-Object { $_.CommandLine -like '*stagea_forward.mjs*' } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -Confirm:$false; "stopped tracker $($_.ProcessId)" }
foreach ($port in 8766, 8768) {
    Get-NetTCPConnection -LocalPort $port -State Listen | Select-Object -ExpandProperty OwningProcess -Unique |
        ForEach-Object { Stop-Process -Id $_ -Force -Confirm:$false; "stopped viewer :$port ($_)" }
}
