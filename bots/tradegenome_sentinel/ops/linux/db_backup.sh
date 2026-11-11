#!/usr/bin/env bash
# Nightly MySQL backup of the whole tradegenome database on the live machine (doc 71). Writes
# ~/backups/tradegenome-YYYY-MM-DD.sql.gz (consistent snapshot, --single-transaction) and keeps the newest 3; the OptiPlex
# copies the newest one each morning (Windows task "TradeGenome DB backup pull"). Log: storage/bot-sentinel/logs/db_backup.log
set -o pipefail
cd "$(dirname "$0")/../../../.." || exit 1
DIR="$HOME/backups"; mkdir -p "$DIR"
LOG=storage/bot-sentinel/logs/db_backup.log
OUT="$DIR/tradegenome-$(date +%F).sql.gz"
if sudo -n mysqldump --single-transaction --quick --routines --triggers --set-gtid-purged=OFF tradegenome | gzip -1 > "$OUT.part"; then
  mv "$OUT.part" "$OUT"; ln -sfn "$OUT" "$DIR/latest.sql.gz"
  echo "$(date -u '+%F %TZ') ok $(du -h "$OUT" | cut -f1) $OUT" >> "$LOG"
  ls -1t "$DIR"/tradegenome-*.sql.gz | tail -n +4 | xargs -r rm -f
else
  rm -f "$OUT.part"; echo "$(date -u '+%F %TZ') FAILED" >> "$LOG"
  bots/.venv/bin/python -I -c "import sys, runpy; sys.path.insert(0, sys.argv[1]); sys.argv=['alerts', 'notify', 'system', 'TradeGenome - backup', 'Nightly database backup FAILED on the T40 (storage/bot-sentinel/logs/db_backup.log)']; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')" "$(pwd)" >/dev/null 2>&1
  exit 1
fi
