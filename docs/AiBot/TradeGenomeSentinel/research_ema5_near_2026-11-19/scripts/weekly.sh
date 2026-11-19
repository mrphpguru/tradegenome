#!/usr/bin/env bash
# Weekly recheck (README §3): rerun the live record, the study, the check and the page. Research only; nothing in
# Sentinel runs this or reads its output. Removed with the worktree.
set -u
cd "$(dirname "$0")/.."
PY="$HOME/sentinel/tradegenome/bots/.venv/bin/python"
mkdir -p data
{ date -Is; "$PY" scripts/live.py && "$PY" scripts/study.py && "$PY" scripts/check.py; "$PY" scripts/build.py; echo "exit $?"; } >> data/weekly.log 2>&1
tail -n 30 data/weekly.log
