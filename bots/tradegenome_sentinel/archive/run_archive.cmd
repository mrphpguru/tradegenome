@echo off
rem TradeGenome Sentinel daily archive (read-only, append-only). Registered as the Windows task
rem "TradeGenome Sentinel Archive". Output is appended to storage\bot-sentinel\archive\task.log.
cd /d "%~dp0..\..\.."
"bots\.venv\Scripts\python.exe" -I -c "import sys, runpy; sys.path.insert(0, r'%CD%'); sys.argv=['archive']; runpy.run_module('bots.tradegenome_sentinel.archive', run_name='__main__')" >> "storage\bot-sentinel\archive\task.log" 2>&1
