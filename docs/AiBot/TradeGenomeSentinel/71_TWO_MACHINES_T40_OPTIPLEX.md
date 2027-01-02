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
- [x] Fit a new CR2032 coin battery: done 2 Jan 2027 *(owner)*
- [x] Memory: 2 × SK hynix HMA81GU7DJR8N-XN 8 GB ECC UDIMM, a matched pair at 2666. ECC is active (ie31200_edac). The feed watch alerts on any new corrected or uncorrected error (0/0 since boot on 11 Nov)
- [ ] **DIMM2: keep using it, replace it only if it gets worse** *(owner decision, 11 Nov)*. BIOS → Dell Reliable Memory Technology Events shows DIMM1 = 0 and **DIMM2 = 7 defects** (seen 11 Nov). The BIOS blocks those spots at every start, so all 16 GB can be used and Linux counts 0 errors. The boot message "needs to be replaced" stays, because the count is stored on the stick; the BIOS is set to continue past it. **Replace DIMM2 if:**
  - (a) Telegram sends "MEMORY ERROR on the T40" (the feed watch reports any new ECC error, corrected or not), or
  - (b) the BIOS shows DIMM2 above 7 the next time you are in F2.

  Replacement: one 8 GB DDR4 ECC **unbuffered** (UDIMM) stick, 2666 or faster (e.g. SK hynix HMA81GU7…). DIMM1 alone (8 GB) is too tight: the T40 uses about 9 GB.
- [ ] BIOS (owner, F2):
  - Clear the BIOS Events log (done 11 Nov; the warning still shows until DIMM2 is replaced).
  - POST Behavior → Warnings and Errors → **Continue on Warnings and Errors** (the memory message is an error, so plain "Continue on Warnings" still stops). Otherwise the T40 waits for F1 after a power cut.
  - Power Management → AC Recovery → **Power On**.
  - Then restart it once without touching the keyboard.
- [ ] Get a UPS for the T40 and router (two power cuts in November) *(owner)*
- [ ] Update the BIOS from 1.6.0 to the latest, on a day with stable power *(owner, at the console)*

### B. T40 base setup
- [x] SSH (key only, password login off) and Tailscale `t40`
- [x] Code from GitHub (deploy key), PHP 8.3 + Composer, Node 24, Python 3.15.2, MySQL 8.0, nginx
- [x] App settings `.env` copied (own DB login, `db:pull` off, `APP_DEBUG=false`); `http://t40/` loads
- [x] Database: all 113 tables, with matching row counts for the trading tables
- [ ] Finish copying `option_chain_strikes`: resumable copy in its own window on the OptiPlex (21.9 M of 45 M rows at 19:03 on 11 Nov)
- [ ] Ubuntu 22.04 → 24.04 (later → 26.04) at the console *(owner)*, then I re-enable the PHP and Tailscale package sources
- [x] Pending Ubuntu updates installed (except 3 PHP-source packages: Launchpad unreachable on 11 Nov); automatic security updates on; restart test passed

### C. Make it run by itself (Linux services)
- [x] systemd services that restart on failure and start after a power cut (tested with a restart)
- [x] Daily archive and data push from the T40 (`sentinel-archive.timer`, 06:00:30 IST)
- [x] Queue worker running; scheduler timer installed but off until §G is decided (`db:pull` off in `.env`)
- [x] Windows-only parts checked: the desktop alert fails harmlessly on Linux (Telegram still sends); the home page finds `tailscale` on PATH
- [x] "Who is live" guard on both machines (`ops/live_guard.py`)
- [x] HTTPS links on `t40` for all eight ports and the app (443)
- [x] Nightly MySQL backup on the T40 (03:30 IST), pulled to the OptiPlex at 05:15 (task "TradeGenome DB backup pull", registered 11 Nov)

### D. Shadow day (T40 records, no Telegram, no trading)
- [x] Shortened at the owner's go-ahead: recording ran side by side from about 18:05 to 19:04 IST on 11 Nov
- [x] All six markets: 786 of 786 minutes identical on both machines
- [x] Memory: the desktop is off and 8 GB swap added; about 4.6 GB free after the restart (keep watching on busy sessions)

### E. Switch-over (only when no trade is open)
- [x] OptiPlex live jobs stopped and both Windows tasks disabled; its phone links are off (research ports kept)
- [x] Sentinel `.env` and trade state copied over SSH. The T40 now prefers IPv4, because the CoinDCX key is bound to 49.37.0.59
- [x] The PIN hash was copied, so the same PIN works. Place SL and Close are **OFF** until the owner runs `protect live` on the T40
- [x] Live on the T40 from 11 Nov ~19:05 IST: decisions listening, account sync reading CoinDCX, trail and alerts running. [ ] The owner checks `/price` and `/trades` on Telegram
- [x] New links: https://t40.taila10275.ts.net:8760/ (home), app https://t40.taila10275.ts.net/

### F. After the switch
- [x] Failover runbook (below)
- [ ] OptiPlex Python 3.15: blocked, because `pydantic-core` (used by `anthropic`) has no Python 3.15 Windows build yet. Retry when it ships
- [x] 2 out-of-date tests fixed. [ ] The third is the P3 core-freeze guard: `instrument/pipeline.py` and `profile.py` changed since the freeze, and it needs owner/CTO approval to re-pin
- [x] Code update rule (below)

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

## Power-off runbook: coin battery and RAM test (prepared 1 Jan 2027, waits for the owner's time)

**Checked 1 Jan 2027, about 19:00 IST (read-only):**
- T40 RAM: 2 × 8 GB DDR4 ECC UDIMM in DIMM1 and DIMM2, DIMM3 and DIMM4 empty. ECC errors 0 / 0 since 6 Dec.
- OptiPlex 3050 (`homedesk`) RAM, read from Windows: 2 × 8 GB full-size DDR4 UDIMM, **not ECC**: Samsung M378A1K43CB2-CTD (2667) and Micron 8ATF1G64AZ-3G2R1 (3200). Same 16 GB total as the T40, without ECC. Never mix with the ECC sticks.
- HDD `sda` healthy. SSD `sdb` (MySQL, CT240BX500SSD1): no bad sectors, about 87 % life left, but hot: 52 °C now, SMART worst value points to about 78 °C. 9 SATA cable (CRC) errors in its life. Clean the fan and airflow and reseat its cable while the case is open.
- Backups of 1 Jan 03:30 IST: database 4.5 GB and files 621 MB, both pass `gzip -t`. Both are on the T40's own HDD only; the newest copy on the OptiPlex `D:` is 28 Nov 2026.
- Starts by itself after boot: `sentinel.target`, feed watch, queue, scheduler, both sidecars, Fyers ticks, MySQL, Redis, nginx, Tailscale, both Claude services.
- The 1 Jan 00:10 IST Ubuntu catch-up stopped at `mysql-server-8.0` ("Job for mysql.service canceled"): `mysql-server-core-8.0` is unpacked and not configured, 66 packages wait, including kernel 6.8.0-163. Repair this before any release upgrade.
- `/var/run/reboot-required` is set, so the Sunday 04:00 IST timer restarts the T40 on 3 Jan unless it was restarted before.

**Order:** repair the Ubuntu packages → normal restart and check → power off → battery, set BIOS, start and check → (RAM test with Dell diagnostics only) → ECC sticks back → start and check. Ubuntu 24.04 on another weekend.
**RAM test rule:** do not start Ubuntu on untested or non-ECC sticks; MySQL would write through them. Use F12 → Diagnostics.
**BIOS clock is UTC** (IST minus 5:30), because Ubuntu keeps the hardware clock in UTC.
**BIOS settings to photograph and restore:** boot mode UEFI with "ubuntu" first, Secure Boot off, SATA mode, AC Recovery = Power On, Warnings and Errors = Continue on Warnings and Errors.

**Done 2 Jan 2027 (08:22 to 12:19 IST):** new CR2032 fitted; the clock holds.
- **BIOS values (owner's photos, 1.6.0):** UEFI, "ubuntu" first then the ST1000DM010 disk, Legacy Option ROMs off; **SATA Operation = RAID On** (confirmed from Ubuntu with `lspci`); Secure Boot off (Deployed Mode); Warnings and Errors = Continue on Warnings and Errors; keyboard error detection on; clock in UTC. AC Recovery was "Last Power State"; selected as Power On after the battery change (not re-read since).
- **RAM:** the T40 starts Ubuntu with one Samsung 8 GB non-ECC stick, and the owner reports that all Dell diagnostics passed on it. Two non-ECC sticks together are not proven. The OptiPlex did not start with the ECC sticks. The ECC pair is back in DIMM1 + DIMM2 (dmidecode 12:28 IST), ECC errors 0 / 0.
- **Lesson:** after every RAM change read `sudo dmidecode -t memory` again on that start. At 11:42 Ubuntu ran live on one 8 GB stick while everyone believed the ECC pair was back.
- **Lesson:** the starts of 09:21 and 11:42 ended without a clean shutdown; MySQL ran crash recovery at 09:40 and 12:20 and came back. Power off only with `systemctl poweroff` or one short press of the power button.

## Sharing the work: plan of 2 Jan 2027 (PLAN ONLY, waits for the owner's yes)

Owner 17:04 IST: "solve ram crunch we face in t40 … enjoy the power of 2 machine and 32 gb ram all together". Earlier the same day: split by market, main goal the live MCX chart, takeover if one fails, save electricity. For him: https://claude.ai/artifact/XbfZXT5EqmjVJkFE6dPGW7

**Measured 2 Jan 17:05 IST (Saturday, NSE / MCX closed), PSS, 1.85 GB more in swap:** MySQL 1,232 MB; gold 894, crude 815, silver 810, natural gas 773, NIFTY 510 MB; chart-lines 221, strategy-stats 203, alerts 163, public-lab 137, feed-coindcx 117, Redis 111 MB; Claude about 940 MB and desktop about 450 MB (RSS; the T40 boots to `graphical.target` again). CPU since 12:20: each crypto chart about 0.32 to 0.40 core, NIFTY 0.01.

**Split:** T40 = every live job, broker logins, main MySQL, crypto + NIFTY charts (alerts/`auto/run.py` and `auto/gates.py` ask those viewers for status, coach, levels before a trade, so they stay beside it). OptiPlex = MCX charts (natural gas, gold, crude, silver), then BTC / ETH, builder tests, search, nightly slow tests, Claude, a MySQL replica.

**Facts for the build:**
- MCX minutes reach MySQL 74 s (gold) and 96 s (natural gas) late on average, worst 530 / 986 s (1 Jan). Moving price = the one Fyers socket (`sidecar-fyers/ticks.py`, already carries MCX legs) → Redis → OptiPlex. [Fyers](https://fyers.in/api-docs/v3/getting-started/plans-and-limits/): 100 symbols per user on the data socket, one connection asked for. So never a second Fyers socket.
- MCX history: front contracts from 31 Jul 2026, about 45,000 to 50,000 minutes each; `contracts/venues/mcx.json` has no markets yet; the chart needs the doc 103 steps for MCX (calendar, contract roll, venue row).
- MySQL here 8.0.46, binlog ROW on, GTID off; replica there 8.4 (supported direction). Both machines leave over the same IPv4 (checked), LAN 1 ms.
- `config/app_map.json` knows one `local_host`; a market's host must come from config (memory `feedback-no-hardcoded-hosts`), the T40 stays the one front door.
- **`ops/live_guard.py` fails open** (Tailscale not answering = "no other machine live") and still lists `desktop-eulmnmo`. It must fail closed and know `optiplex` before any takeover. The OptiPlex never takes over by itself: the owner confirms the T40 is off.

**Data (owner 17:22 IST: "Data is importent I do not want any gap"), proposed to him 17:30 IST:** the T40 is the one collector and the one writer; the OptiPlex's MySQL is a read-only replica and also records CoinDCX prices itself; a nightly compare of both databases, gaps refilled, a message if something was missing. T40 down about 2 to 3 min on LAN and Tailscale → the OptiPlex starts **collecting by itself**; **trading only after his confirmation**. Binlog is kept 30 days, so a stopped OptiPlex catches up. Before the T40 takes over again it copies back what it missed (MySQL 8.4 → 8.0 replication is not generally supported, so this needs our own table copy, or 8.4 on the T40). Cannot be refilled: option chain snapshots (told to him); a UPS is the only cure for a power cut.

**Order:** 1 T40 relief (desktop off; slow tests, research, Claude move) · 2 replica + price relay · 3 natural gas MCX chart, one full session measured · 4 gold, crude, silver · 5 BTC, ETH · 6 takeover, practised on a weekend with no open trade. The T40's Ubuntu upgrade before step 2 or after step 4.

## Ubuntu on the OptiPlex: install plan (2 Jan 2027, PLAN ONLY, waits for the owner's yes)

Owner 2 Jan 13:35 IST: "As optiplus I am planning to install Ubuntu. Backup I move to homelapi. So plan how you take care this installation as downlod complete".

**Checked 13:35 to 13:45 IST, read-only:**
- OptiPlex: one SSD (CT500BX500SSD1, 466 GB, C: and D:), BIOS 1.31.0, UEFI, Windows reports the disk as RAID. Installing Ubuntu erases both C: and D:.
- `homelapi` has only the T40 backup of 2 Jan (database + files) and 9.8 GB free. None of the OptiPlex's own data was found there (projects, database folders, new top folders looked at; not a full search).
- Still only on the OptiPlex: 14 unpushed research commits (`exp/gold-trendline`, `exp/gold-upmoves`, `exp/ema5-sell-ema200`), uncommitted files, `globetrader` and `globetrader-modernization` (1 stash), 21.5 GB of MySQL data, files of the Windows users `mrphpguru`, `DELL` and `anush`.
- T40 has room for it: 149 GB free on the HDD, 163 GB on the SSD.
- No Ubuntu file in the Downloads folders of either PC.

**Owner 2 Jan 14:13 IST: the OptiPlex's own data is not needed, "no need to copy".** So step 1 below is dropped and everything in that list goes with the install. Checked after that: `ubuntu-26.04.1-desktop-amd64.iso` in `mrphpguru`'s Downloads equals Ubuntu's signed SHA-256; the T40 backup of 2 Jan on `homelapi` and on the T40 HDD are identical (SHA-256). Steps given to him: Rufus, SATA = AHCI, AC Recovery = Power On, erase disk without encryption, name `optiplex`, user `sunanda`.

**DONE 2 Jan 15:47 IST: the OptiPlex runs Ubuntu 26.04.1 LTS** (checked 16:21 IST over SSH): host `OptiPlex`, user `mrphpguru` (owner's choice, not `sunanda`), LAN 192.168.29.135, kernel 7.0, 15 GB RAM, 423 GB free, no encryption, Secure Boot on, AHCI. The T40 logs in with `~/.ssh/hub_ed25519` (the owner added the key himself). Set up the same day (17:10 IST), from the T40 with `ssh optiplex`: Tailscale `optiplex` 100.98.238.73; sudo without a password (the owner added it); SSH by key only; PHP 8.5.4, MySQL 8.4.13, Valkey 9.0.6 (both on 127.0.0.1 only), Node 24.24, uv, Python 3.15 in `bots/.venv`, Composer 2.9; nginx installed but off; work copy `~/work/tradegenome` without `.env`. Tests there: Sentinel 2,632 passed, 95 skipped, 17 min on one core; PHP 1 failed (`OpsPanelsTest` weekend, fails the same in the T40's work copy). Open: no TradeGenome database on it, no GitHub key (code came from the T40), no TradeGenome service or live job. Idle suspend on mains is off. The temporary network start below was removed from the T40 16:25 IST. Our scripts say `/home/sunanda`: adapt for this user. The old Windows notes in this doc (roles table, failover steps, `desktop-eulmnmo`) are history.

**No USB stick (owner 2 Jan 14:33 IST): install over the LAN from the T40.** Set up 14:37 IST, temporary:
- `/srv/netboot/` (on the HDD, about 6.6 GB): `http/ubuntu.iso` (26.04.1 Desktop, SHA-256 equal to Ubuntu's), `tftp/` (signed `bootx64.efi`, `grubx64.efi`, kernel, initrd, `grub/grub.cfg`), `dnsmasq.conf`.
- Transient units `netboot-dhcp` (dnsmasq proxy: gives no addresses, answers only MAC 54:bf:64:61:cc:d2) and `netboot-http` (port 8899, LAN address only). They end after 2 days or at a T40 restart. So no T40 restart while the install runs.
- **Worked 2 Jan 15:06 IST:** the installer started on the OptiPlex. Lesson: this Dell hands shim its boot entry's name as the next file (`Onboard…`, with bytes dnsmasq's TFTP could not match), so the start fell back to the hardware scan. Fix: a third unit `netboot-tftp` (`/srv/netboot/tftp_server.py`) answers any such name with `grubx64.efi`; dnsmasq's own TFTP is off.
- OptiPlex BIOS: UEFI Network Stack on, Integrated NIC "Enabled w/PXE", SATA = AHCI, AC Recovery = Power On; F12 → Onboard NIC (IPv4). The installer runs from memory (needs 16 GB), so it can erase the whole disk.
- Afterwards: `sudo systemctl stop netboot-dhcp netboot-http netboot-tftp` and delete `/srv/netboot`.

**Order (one machine at a time; not while the T40 upgrade runs):**
1. Agent: copy the OptiPlex-only data to the T40 HDD (`git bundle --all`, working folders, database dumps, user files), compare checksums, test-read the dumps. Small, irreplaceable parts also to `homelapi`.
2. Agent: check the Ubuntu **26.04.1** file against Ubuntu's published SHA-256. (The owner was told 26.04.1 at 12:26 IST; this plan first said 24.04, corrected 2 Jan.) Fits our software by its package list, not yet tested on the machine: PHP 8.5 and MySQL 8.4 are in Ubuntu itself, Valkey replaces Redis, our Pythons (3.13, 3.14, 3.15) come from uv, not from Ubuntu. One limit: the T40 has MySQL 8.0. A live copy T40 → OptiPlex (8.0 → 8.4) is supported by MySQL; the way back needs a dump, and is not a general guarantee, until the T40 is on 8.4 too. So test the way back before the OptiPlex may ever take over.
3. Owner: write it to a USB stick (8 GB or more, erased), give the final yes to erase the OptiPlex.
4. Owner at the OptiPlex: F2 → SATA Operation = AHCI (Windows no longer starts after this, so only after step 1), AC Recovery = Power On; F12 → USB; erase the whole disk; user `sunanda`, name `optiplex`, OpenSSH on.
5. Agent over the network: key-only SSH, Tailscale (owner approves the sign-in), updates, time zone, then PHP, Python, MySQL, Redis and the work copy. **No live Sentinel job** until the sharing plan is agreed.
6. Agent: `ops/live_guard.py` knows the OptiPlex as `desktop-eulmnmo`; add the new name before any Sentinel job can start there.

## Failover: the T40 is down, run live on the OptiPlex

1. Make sure the T40 is really off or stopped: `sudo .../install.sh stop`, or it is offline in Tailscale. Only one live machine is allowed.
2. On the OptiPlex, `git pull` (data up to the last daily push).
3. Restore the newest dump from `D:\tradegenome-db-backups` into Laragon MySQL. This is needed only if the database is needed newer than the OptiPlex's own copy.
4. Enable and start the Windows task "TradeGenome Sentinel" (`start_sentinel.ps1`), and check `tailscale serve status` (ports 8760…8795).
5. Phone links go back to `desktop-eulmnmo…`.
6. When the T40 is back: stop the OptiPlex jobs, commit and push the OptiPlex data, `git pull` on the T40, and run `install.sh live`.

## Claude hub on the T40 (owner decision, 11 Nov)

**Changed 29 Dec 2026 (owner: "Yes restart fix"): `claude-hub.service` is switched off at boot; the lines below about it are history.** Two services run Claude now, one per account:

| Account | Config folder | Service | See it |
|---|---|---|---|
| mrphpguru (TradeGenome project) | `~/.claude` | user unit `claude-remote.service` | `tmux attach -t claude` |
| dev1 (other projects) | `~/.claude-quantamo` | system unit `claude-hub-dev1.service` | `tmux -L hub-qm attach` |

- Both start at boot (seen at the 6 Dec reboot) and restart after a crash or a normal exit: `Restart=always` in a drop-in `restart-always.conf` beside each unit. `systemctl stop` still stops them.
- For `claude-remote` the drop-in also sets `RemainAfterExit=no` (else a normal exit looks "active" and never restarts) and clears `ExecStop`.
- Stopping `claude-remote` cuts off every project thread on the T40.
- Sign in again from the phone: `claude auth login --claudeai --email <account>` in its own tmux (dev1: with `CLAUDE_CONFIG_DIR=~/.claude-quantamo`); the owner opens the link in a private tab and sends the code back. No restart needed. Both sign-ins run to 27 Jan 2027.

The T40 is the one place to run Claude from the phone, because it is always on. The OptiPlex can sleep.

- **Service:** `claude-hub.service` (copy in `ops/linux/claude-hub.service`) runs `claude remote-control --name t40-hub --spawn=same-dir` inside tmux session `hub`. It starts at boot. It is capped at 1.5 GB of memory (`MemoryMax`), so it can never starve the Sentinel jobs.
- **Phone:** in the Claude app → Code, open **t40-hub**.
- **Working copy:** `~/work/tradegenome`, with its own Python 3.15 in `bots/.venv` for tests. Claude edits only this copy. The live copy `~/sentinel/tradegenome` changes only through the deploy rule above (push to main, then `git pull` in the live copy).
- **Login:** Claude Code is installed with npm in `~/.npm-global`. The login renews itself. If it ever asks again, run `claude auth login` in a tmux window and paste the code from the phone.
- **Other machines:** the hub reaches them over Tailscale SSH with the key `~/.ssh/hub_ed25519` (`t40-hub`). Each Windows PC (`homedesk` OptiPlex, `homelapi` laptop, `officedesk` office) needs, once, in an admin PowerShell: install OpenSSH Server, start `sshd` automatically, and add the `t40-hub` public key to `C:\ProgramData\ssh\administrators_authorized_keys` (admins only). [x] homedesk (user `mrphpguru`, 12 Nov) · [x] homelapi (user `pc`, 12 Nov) · [ ] officedesk. Each one gets a `Host` entry in the T40 `~/.ssh/config`, so `ssh homelapi` just works
- **Watch it:** `ssh sunanda@t40 tmux attach -t hub` (detach with Ctrl+B then D).
