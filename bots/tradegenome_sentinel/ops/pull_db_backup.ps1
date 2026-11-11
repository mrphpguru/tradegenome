# Copies the T40's newest nightly MySQL backup (ops/linux/db_backup.sh, 03:30 IST) to this PC every morning, so the
# OptiPlex holds a recent full copy for failover (doc 71). Keeps the newest 3. Windows task "TradeGenome DB backup pull".
#   log: storage\bot-sentinel\logs\db_backup_pull.log
$ErrorActionPreference = 'Continue'
$repo = Split-Path -Parent (Split-Path -Parent (Split-Path -Parent $PSScriptRoot))
$dest = 'D:\tradegenome-db-backups'
$log = Join-Path $repo 'storage\bot-sentinel\logs\db_backup_pull.log'
New-Item -ItemType Directory -Force $dest | Out-Null
$name = "tradegenome-$((Get-Date).ToString('yyyy-MM-dd')).sql.gz"
& scp -q -o BatchMode=yes "sunanda@100.127.179.8:backups/$name" (Join-Path $dest "$name.part")
if ($LASTEXITCODE -eq 0) {
    Move-Item -Force (Join-Path $dest "$name.part") (Join-Path $dest $name)
    Add-Content $log ("{0:u} ok {1}" -f (Get-Date).ToUniversalTime(), $name)
    Get-ChildItem $dest -Filter 'tradegenome-*.sql.gz' | Sort-Object Name -Descending | Select-Object -Skip 3 | Remove-Item -Force
} else {
    Remove-Item -Force (Join-Path $dest "$name.part") -ErrorAction SilentlyContinue
    Add-Content $log ("{0:u} FAILED scp {1} (exit {2})" -f (Get-Date).ToUniversalTime(), $name, $LASTEXITCODE)
}
