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

## How the T40 runs (built 2026-11-11)

Everything is in `bots/tradegenome_sentinel/ops/linux/`.

**Jobs:**
- Each job is a systemd service: `sentinel@<job>.service`. They are grouped under `sentinel.target`, which starts after every boot or power cut.
- systemd restarts any job that stops, after 30 s.
- `sentinel_job.py <job>` starts one job. It uses the same job list as `start_sentinel.ps1`, and a test keeps the two lists the same.
- `sentinel-feedwatch.service` runs `feed_watch.py`: the Linux version of Check-Feeds/Check-Db, with the same thresholds.

**Daily and nightly runs:**
- `sentinel-archive.timer` (06:00:30 IST, live mode only) runs `run_archive.sh`: the archive, the paper records, then `backup_data.sh`, which pushes the data folders.
- `tradegenome-dbbackup.timer` (03:30 IST) runs `db_backup.sh`: a full MySQL dump to `~/backups`, keeping the newest 3.
- The OptiPlex copies the newest dump each morning (`ops/pull_db_backup.ps1`, Windows task "TradeGenome DB backup pull" at 05:15).

**Laravel:**
- `tradegenome-queue.service` runs the queue worker.
- `tradegenome-scheduler.timer` is installed but **not enabled** (see §G).
- nginx serves the app on `http://t40/`.

**Modes:** `sudo bots/tradegenome_sentinel/ops/linux/install.sh shadow|live|stop`
- `shadow`: recording, viewers, trackers, home, library, news and feed watch. There are no phone links and no `:8760` on the tailnet.
- `live`: shadow plus alerts, decisions, account sync, trail and the daily archive, and the phone links (`tailscale serve` on 8760/8766/8768/8772/8774/8776/8778/8795, and 443 for the app).
- `stop`: standby, with no Sentinel jobs.

**Live guard:** `ops/live_guard.py`. A machine holds back alerts, decisions, account sync and trail while the other live-capable machine (`t40` or `desktop-eulmnmo`) serves the home page `:8760` on the tailnet. Both machines use it: the Linux launcher and `start_sentinel.ps1`.

**Machine setup:**
- 8 GB swap, with swappiness 10.
- Logs: `storage/bot-sentinel/logs/<job>.service.log`, rotated weekly.
- Desktop off: the T40 boots to `multi-user.target`. Turn the desktop back on with `sudo systemctl set-default graphical.target`.
- Automatic Ubuntu security updates (`unattended-upgrades`).

## Deploying code to the T40

1. Change and test on the OptiPlex, then commit and push to main.
2. Run `ssh sunanda@t40 'cd ~/sentinel/tradegenome && git pull --ff-only'`.
3. Restart only what changed, for example `sudo systemctl restart sentinel@viewer-xau`. Static viewer files (app.js) are served from disk, so they need no restart.

If the T40's daily data push is rejected because origin moved on (new code was pushed), it alerts. A `git pull` on the T40 fixes it, and the next run pushes.

## Failover: the T40 is down, run live on the OptiPlex

1. Make sure the T40 is really off or stopped: `sudo .../install.sh stop`, or it is offline in Tailscale. Only one live machine is allowed.
2. On the OptiPlex, `git pull` (data up to the last daily push).
3. Restore the newest dump from `D:\tradegenome-db-backups` into Laragon MySQL. This is needed only if the database is needed newer than the OptiPlex's own copy.
4. Enable and start the Windows task "TradeGenome Sentinel" (`start_sentinel.ps1`), and check `tailscale serve status` (ports 8760…8795).
5. Phone links go back to `desktop-eulmnmo…`.
6. When the T40 is back: stop the OptiPlex jobs, commit and push the OptiPlex data, `git pull` on the T40, and run `install.sh live`.
