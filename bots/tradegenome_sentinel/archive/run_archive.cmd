@echo off
rem TradeGenome Sentinel daily archive (read-only, append-only). Registered as the Windows task
rem "TradeGenome Sentinel Archive" on the primary machine only: gold, natural gas, silver, crude, ether, bitcoin (the command writes nothing on a
rem machine without SENTINEL_ARCHIVE_PRIMARY=1). Output is appended to storage\bot-sentinel\archive\task.log.
cd /d "%~dp0..\..\.."
"bots\.venv\Scripts\python.exe" -I -c "import sys, runpy; sys.path.insert(0, r'%CD%'); sys.argv=['archive', 'gold', 'natgas', 'silver', 'crude', 'eth', 'btc']; runpy.run_module('bots.tradegenome_sentinel.archive', run_name='__main__')" >> "storage\bot-sentinel\archive\task.log" 2>&1
rem then the FCR Break paper record and its Telegram message (research worktree ..\tg-fcr; skipped where absent; never stops the backup)
set "TG_REPO=%CD%"
set "FCR_DAILY=..\tg-fcr\docs\AiBot\TradeGenomeSentinel\research_fcr_2026-11-02\scripts\forward_daily.py"
if exist "%FCR_DAILY%" "bots\.venv\Scripts\python.exe" -I "%FCR_DAILY%" >> "storage\bot-sentinel\logs\fcr_paper.log" 2>&1
rem then the natural gas rules A and B paper record (doc 58; never stops the backup)
set "NG_PAPER=docs\AiBot\TradeGenomeSentinel\strategy_library\entries\ng-fvg-choch\research\natgas_choch_2026-11-04\scripts\paper_daily.py"
if exist "%NG_PAPER%" "bots\.venv\Scripts\python.exe" -I "%NG_PAPER%" >> "storage\bot-sentinel\logs\natgas_paper.log" 2>&1
rem then the night session paper record, natural gas and crude (doc 59; never stops the backup)
set "NIGHT_PAPER=docs\AiBot\TradeGenomeSentinel\strategy_library\entries\ng-fvg-choch\research\natgas_choch_2026-11-04\scripts\paper_night.py"
if exist "%NIGHT_PAPER%" "bots\.venv\Scripts\python.exe" -I "%NIGHT_PAPER%" >> "storage\bot-sentinel\logs\natgas_paper.log" 2>&1
rem then the off-machine backup: commit the data folders only and push main (ops\backup_data.ps1, primary machine only)
"bots\.venv\Scripts\python.exe" -I -c "import sys; sys.path.insert(0, r'%CD%'); from bots.tradegenome_sentinel.archive.__main__ import is_primary; raise SystemExit(0 if is_primary() else 4)" && powershell -NoProfile -ExecutionPolicy Bypass -File "bots\tradegenome_sentinel\ops\backup_data.ps1"
