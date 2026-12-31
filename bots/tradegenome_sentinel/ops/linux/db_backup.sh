#!/usr/bin/env bash
# Nightly backup on the live machine (doc 71). Writes, in ~/backups (the HDD; MySQL itself is on the SSD), newest 3 of each:
#   tradegenome-YYYY-MM-DD.sql.gz  the whole tradegenome database (consistent snapshot, --single-transaction)
#   files-YYYY-MM-DD.tgz           .env files, broker logins (storage/app/private) and storage/bot-sentinel, mode 600
#                                  (owner 29 Dec 2026: "that must save along with database in another disk")
# Nothing leaves the T40 yet: the OptiPlex is closed; an external HDD copy comes later. Log: storage/bot-sentinel/logs/db_backup.log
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
FILES="$DIR/files-$(date +%F).tgz"
if ( umask 077; tar -czf "$FILES.part" --ignore-failed-read .env sidecar/.env sidecar-fyers/.env bots/tradegenome_sentinel/.env \
       storage/app/private storage/bot-sentinel 2>/dev/null; [ $? -le 1 ] ) && tar -tzf "$FILES.part" .env >/dev/null 2>&1; then
  mv "$FILES.part" "$FILES"; ln -sfn "$FILES" "$DIR/latest-files.tgz"
  echo "$(date -u '+%F %TZ') ok files $(du -h "$FILES" | cut -f1) $FILES" >> "$LOG"
  ls -1t "$DIR"/files-*.tgz | tail -n +4 | xargs -r rm -f
else
  rm -f "$FILES.part"; echo "$(date -u '+%F %TZ') FAILED files" >> "$LOG"
  bots/.venv/bin/python -I -c "import sys, runpy; sys.path.insert(0, sys.argv[1]); sys.argv=['alerts', 'notify', 'system', 'TradeGenome - backup', 'Nightly files backup (.env, logins, Sentinel files) FAILED on the T40 (storage/bot-sentinel/logs/db_backup.log)']; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')" "$(pwd)" >/dev/null 2>&1
  exit 1
fi
