#!/usr/bin/env bash
# Nightly slow tests (owner 2 Dec 2026): the accuracy proofs on the full real history (tests marked `slow`, see
# bots/tradegenome_sentinel/tests/conftest.py). Run by sentinel-slowtests.timer at 04:40 IST on the T40.
#
# Never in the live checkout (memory feedback-never-test-in-live-checkout): a fresh detached checkout of origin/main is
# made from the WORK copy's git store in a temporary folder, tested there at low CPU priority, then removed. The live
# checkout is used only for its Python environment and to send the ops message (its .env holds the bot token).
# Result line: storage/bot-sentinel/logs/slow_tests.log (live checkout). Telegram (ops bot) only when
# something new fails or a failure is fixed (ops/slow_report.py; known failures: slow_tests_state.json).
set -u
LIVE=$(cd "$(dirname "$0")/../../../.." && pwd)
WORK=${TG_WORK_REPO:-$HOME/work/tradegenome}
PY="$LIVE/bots/.venv/bin/python"
WT=$(mktemp -d /tmp/tg-slowtests.XXXXXX)
OUT="$WT.out"
LOG="$LIVE/storage/bot-sentinel/logs/slow_tests.log"
mkdir -p "$(dirname "$LOG")"

say() {  # one ops message; never fails the job
  "$PY" -I -c "import sys; sys.path.insert(0, sys.argv[1]); from bots.tradegenome_sentinel.alerts import notify; print(notify.telegram(sys.argv[2], bot='ops'))" \
    "$LIVE" "$1" >/dev/null 2>&1 || true
}
cleanup() { git -C "$WORK" worktree remove --force "$WT" >/dev/null 2>&1; rm -rf "$WT"; git -C "$WORK" worktree prune >/dev/null 2>&1; }
trap cleanup EXIT

if ! git -C "$WORK" fetch -q origin main || ! git -C "$WORK" worktree add -q --detach "$WT" origin/main; then
  echo "$(date -u +%FT%TZ) setup-failed (git fetch / worktree in $WORK)" >> "$LOG"
  say "⚠️ Nightly slow tests did not start: could not check out origin/main from $WORK. Log: storage/bot-sentinel/logs/slow_tests.log"
  exit 1
fi
cd "$WT" || exit 1
SHA=$(git rev-parse --short HEAD)
START=$(date +%s)
nice -n 15 "$PY" -m pytest -q -p no:cacheprovider --slow -m slow bots/tradegenome_sentinel/tests > "$OUT" 2>&1
RC=$?
MIN=$(( ($(date +%s) - START) / 60 ))
SUMMARY=$(tail -n 1 "$OUT")
echo "$(date -u +%FT%TZ) rc=$RC main@$SHA ${MIN}min $SUMMARY" >> "$LOG"
# what it means, and one message about it (ops/slow_report.py, owner 30 Dec 2026): which change broke it, are the live charts
# fine, no repeat of a known failure. If the report itself breaks, the plain message goes out as before.
if ! nice -n 15 "$PY" -I -c "import sys; sys.path.insert(0, sys.argv.pop(1)); from bots.tradegenome_sentinel.ops.slow_report import main; sys.exit(main())" \
    "$LIVE" --live "$LIVE" --tree "$WT" --out "$OUT" --python "$PY" --rc "$RC" >> "$LIVE/storage/bot-sentinel/logs/slow_tests_report.log" 2>&1 && [ "$RC" -ne 0 ]; then
  FAILED=$(grep -E "^(FAILED|ERROR) " "$OUT" | head -n 8 | sed 's|bots/tradegenome_sentinel/tests/||')
  say "❌ Nightly slow tests FAILED on main@$SHA ($MIN min): $SUMMARY
$FAILED
The report about it failed too: storage/bot-sentinel/logs/slow_tests_report.log"
fi
cp "$OUT" "$LIVE/storage/bot-sentinel/logs/slow_tests_last.out" 2>/dev/null || true
rm -f "$OUT"
exit "$RC"
