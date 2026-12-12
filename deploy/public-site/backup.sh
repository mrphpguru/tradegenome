#!/usr/bin/env bash
# Daily backup of the public site's database to the T40 (doc 111 §10): ~/backups/lab/lab-YYYY-MM-DD.sql.gz, 14 kept.
# Visitors' guesses, votes, requests, comments (later: accounts + journals) must never be lost.
set -o pipefail
DIR="$HOME/backups/lab"; mkdir -p "$DIR"; OUT="$DIR/lab-$(date +%F).sql.gz"
if ssh -i "$HOME/.ssh/tg_archive_ed25519" -o IdentitiesOnly=yes -o BatchMode=yes tgsync@157.90.244.59 \
     'mysqldump --defaults-file=$HOME/.my.cnf --single-transaction --quick --no-tablespaces tradegenome' | gzip -1 > "$OUT.part" \
   && [ "$(zcat "$OUT.part" | grep -c 'CREATE TABLE')" -gt 0 ]; then
  mv "$OUT.part" "$OUT"; ls -1t "$DIR"/lab-*.sql.gz | tail -n +15 | xargs -r rm -f; echo "ok $(du -h "$OUT" | cut -f1)"
else
  rm -f "$OUT.part"; echo "FAILED"; exit 1
fi
