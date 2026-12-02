#!/usr/bin/env bash
# Daily archive (doc 71) of every registry market (config/markets.json), the paper records, then the data
# backup push. Run by sentinel-archive.timer at 06:00:30 IST on the live machine. Each paper record never stops the backup.
cd "$(dirname "$0")/../../../.." || exit 1
PY=bots/.venv/bin/python
REPO=$(pwd)
mkdir -p storage/bot-sentinel/archive storage/bot-sentinel/logs
$PY -I -c "import sys, runpy; sys.path.insert(0, '$REPO'); sys.argv=['archive'] + sys.argv[1:]; runpy.run_module('bots.tradegenome_sentinel.archive', run_name='__main__')" $($PY -m bots.tradegenome_sentinel.markets archive) >> storage/bot-sentinel/archive/task.log 2>&1
export TG_REPO="$REPO"
NG=docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/scripts/paper_daily.py
[ -f "$NG" ] && $PY -I "$NG" >> storage/bot-sentinel/logs/natgas_paper.log 2>&1
NIGHT=docs/AiBot/TradeGenomeSentinel/strategy_library/entries/ng-fvg-choch/research/natgas_choch_2026-11-04/scripts/paper_night.py
[ -f "$NIGHT" ] && $PY -I "$NIGHT" >> storage/bot-sentinel/logs/natgas_paper.log 2>&1
$PY -I -c "import sys; sys.path.insert(0, '$REPO'); from bots.tradegenome_sentinel.archive.__main__ import is_primary; raise SystemExit(0 if is_primary() else 4)" \
  && bots/tradegenome_sentinel/ops/linux/backup_data.sh
exit 0
