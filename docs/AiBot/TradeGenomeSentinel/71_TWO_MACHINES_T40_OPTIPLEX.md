# 71 · Two machines: T40 live server + OptiPlex workbench

Started 2026-11-11. This doc covers the whole TradeGenome stack, not just Sentinel: the Laravel app, MySQL, the scheduler and queue, the sidecar, the Sentinel jobs and the viewers.

## Roles

| | **Dell PowerEdge T40** (`t40`, Ubuntu) | **Dell OptiPlex 3050** (`desktop-eulmnmo`, Windows) |
|---|---|---|
| Hardware | Xeon, 4 cores, 16 GB ECC, 281 GB disk | i5-7500T, 16 GB, 500 GB SSD; low on memory with the live jobs running |
| Job | **The only live machine**, always on | **Workbench + cold standby** |
| Runs | All Sentinel jobs (recording, alerts, Telegram, trail, decisions, news, live build watch), the six market viewers and home page, the TradeGenome Laravel app (nginx + PHP-FPM), the scheduler and queue worker, MySQL (main copy), the daily data push to GitHub | Claude Code, coding and tests, research worktrees (`exp/*`, `tg-*`), backtests and replays, the office sync |
| Live jobs | Yes | **No**, except during a failover |

**One live machine only.** Telegram has one update reader, the trailing stop has one writer, and price recording has one recorder. If two machines run live at once, they fight over Telegram replies and stop orders. A "who is live" guard in the start script will enforce this.

**Data flow:**
- T40 → GitHub (daily `storage/bot-*` push) → OptiPlex and the office PC (`git pull`).
- T40 MySQL → nightly backup copied to the OptiPlex. This doubles as the standby copy.
- Code: write and test it on the OptiPlex, push to main, then `git pull` on the T40 and restart the affected job.

**Phone links after the switch-over:** the home page and viewers move from `desktop-eulmnmo…` to `t40`. The app is at `http://t40/`.

## To-do

### A. T40 hardware
- [x] Fix the display (DP-to-VGA adapter)
- [x] Check memory: the full Dell memory test passed, and both 8 GB sticks are in
- [ ] Fit a new CR2032 coin battery (the clock resets on every unplug) *(owner)*
- [ ] Watch the memory error counters (EDAC) for several days with zero errors before going live
- [ ] Get a UPS for the T40 and router (two power cuts in November) *(owner)*
- [ ] Update the BIOS from 1.6.0 to the latest, on a day with stable power *(owner, at the console)*

### B. T40 base setup
- [x] SSH (key only, password login off) and Tailscale `t40`
- [x] Code from GitHub (deploy key), PHP 8.3 + Composer, Node 24, Python 3.15.2, MySQL 8.0, nginx
- [x] App settings `.env` copied (own DB login, `db:pull` off, `APP_DEBUG=false`); `http://t40/` loads
- [x] Database: all 113 tables, with matching row counts for the trading tables
- [ ] Finish copying `option_chain_strikes` (11.9 M of 45 M rows; run in its own window)
- [ ] Ubuntu 22.04 → 24.04 (later → 26.04): install pending updates and restart first, then upgrade at the console *(owner)*, then I re-enable the PHP and Tailscale package sources
- [ ] Install the pending Ubuntu updates and turn on automatic security updates

### C. Make it run by itself (Linux services)
- [ ] Replace `ops/start_sentinel.ps1` / `stop_sentinel.ps1` with systemd services that restart on failure and start after a power cut
- [ ] `ops/backup_data.ps1` → a systemd timer for the daily data push from the T40
- [ ] Laravel scheduler (`schedule:run` every minute) and queue worker as services, keeping `db:pull` OFF on the T40
- [ ] Linux versions of the Windows-only parts: the desktop alert (`alerts/notify.py`) and the Tailscale path in `home/server.py`
- [ ] "Who is live" guard: a machine refuses to start live jobs while the other one is live
- [ ] HTTPS links for the viewers on `t40` (as on the OptiPlex today)
- [ ] Nightly MySQL backup copied to the OptiPlex

### D. Shadow day (T40 records, no Telegram, no trading)
- [ ] Run recording and viewers on the T40 for one full day next to the OptiPlex
- [ ] Compare the 1-minute recordings of all six markets minute by minute; they must match
- [ ] Check memory, CPU and disk on the T40 during a busy session

### E. Switch-over (only when no trade is open)
- [ ] Stop the live jobs on the OptiPlex and turn off their auto-start
- [ ] Copy the Sentinel `.env` (Telegram and CoinDCX keys) to the T40 over SSH, never through git
- [ ] Set a fresh trade PIN on the T40's command line *(owner)*
- [ ] Start live on the T40, then check the Telegram buttons, `/price`, `/trades`, the trailing stop and the alerts
- [ ] Give the owner the new phone links (`t40`) and update the home page

### F. After the switch
- [ ] OptiPlex as standby: write a failover runbook (pull the data, restore the last DB backup, start live there)
- [ ] Update Python on the OptiPlex to 3.15 so both machines use the same version
- [ ] Fix the 3 out-of-date Sentinel tests (they fail on both machines)
- [ ] Rule for code updates: test on the OptiPlex → push → pull on the T40 → restart only the affected job

### G. Owner decisions
- [ ] Restart MCX/NSE data collection on the T40? Laravel market capture has been stopped since September.
- [ ] Kotak sidecar: GitHub disabled Kotak's code repository, so wait for Kotak or drop the sidecar?
- [ ] Ubuntu 24.04 → 26.04: when?
