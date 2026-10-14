@echo off
rem TradeGenome Sentinel viewer, lq-0.5: Live CoinDCX XAU-USDT view + replay (docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md).
rem Usage: run_viewer.cmd [port]   (default 8765)  ->  http://127.0.0.1:<port>/?mode=live
rem Read-only: public candle endpoint, no credentials, no orders. Ctrl+C (or closing the window) stops it.
cd /d "%~dp0..\..\.."
set PORT=%~1
if "%PORT%"=="" set PORT=8765
"bots\.venv\Scripts\python.exe" -I -c "import sys; sys.path.insert(0, r'%CD%'); from bots.tradegenome_sentinel.viewer import server; server.main(['lq-0.5', '--port', '%PORT%'])"
