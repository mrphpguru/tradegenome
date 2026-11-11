#!/usr/bin/env bash
# Linux port of ops/backup_data.ps1 (doc 71): commit ONLY the data folders (storage/bot-*) and push main. Nothing is
# forced, rebased or reset; a failure is logged and alerted, and the next run pushes. Log: storage/bot-sentinel/logs/backup.log
cd "$(dirname "$0")/../../../.." || exit 1
REPO=$(pwd)
LOG=storage/bot-sentinel/logs/backup.log
mkdir -p storage/bot-sentinel/logs
log() { echo "$(date -u '+%Y-%m-%d %H:%M:%SZ') $*" >> "$LOG"; }
fail() {
  log "FAILED: $*"
  bots/.venv/bin/python -I -c "import sys, runpy; sys.path.insert(0, sys.argv[1]); sys.argv=['alerts', 'notify', 'system', 'TradeGenome - backup', sys.argv[2]]; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')" "$REPO" "Data backup failed: $* (see storage/bot-sentinel/logs/backup.log)" >/dev/null 2>&1
  exit 1
}
DATA=(storage/bot-sentinel storage/bot-coach storage/bot-backtest storage/bot-captures)
EXIST=(); for d in "${DATA[@]}"; do [ -e "$d" ] && EXIST+=("$d"); done
[ "$(git rev-parse --abbrev-ref HEAD)" = main ] || fail "repository is not on main; nothing committed"
git add -- "${EXIST[@]}" >/dev/null 2>&1
if [ -n "$(git diff --cached --name-only -- "${EXIST[@]}")" ]; then
  N=$(git diff --cached --name-only -- "${EXIST[@]}" | wc -l)
  OUT=$(git commit --only -m "Data: daily backup $(date -u +%F) (archive, live recordings, tracker records)" \
        -m "Automatic: ops/linux/backup_data.sh on the live machine (T40, data folders only)." -- "${EXIST[@]}" 2>&1) || fail "commit: $OUT"
  log "committed $N data files: $(git log -1 --format=%h)"
else
  log "no data changes to commit"
fi
git fetch -q origin main 2>/dev/null
AHEAD=$(git rev-list --count origin/main..main 2>/dev/null)
[ "$AHEAD" = 0 ] && { log "origin/main already up to date"; exit 0; }
OUT=$(git push origin main 2>&1) || fail "push: $OUT"
log "pushed main ($AHEAD commit(s))"
