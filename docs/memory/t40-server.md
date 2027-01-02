---
name: t40-server
description: "Dell PowerEdge T40 (16 GB, Ubuntu) bought 2026-11-08 to become the single live Sentinel runner; home PC becomes workbench + cold standby"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-11T10:08:48.917Z
---

On 2026-11-08 the owner bought a Dell PowerEdge T40 with 16 GB RAM, running Ubuntu.

**Plan agreed:**
- Keep Ubuntu.
- The T40 runs **all** live Sentinel jobs as systemd services, with MySQL and Python 3.14 via uv.
- The home PC becomes the dev/research/replay machine and a cold standby.
- Only one live runner may exist at a time, because there is one Telegram getUpdates consumer, one trail.json writer, and one data recorder. A "who is live" guard in the start script is to be built.

**Why:** the owner wants to combine both machines. Live trading cannot be split across two machines safely.

**How to apply:**
1. The owner runs the setup commands on the T40: openssh-server, timezone Asia/Kolkata, tailscale up, and adding the home PC's SSH key. The key is home PC `~/.ssh/id_ed25519` (comment `home-pc-sentinel`), created 2026-11-08.
2. The owner sends `whoami`, the Tailscale IP, the hostname and the Ubuntu version.
3. I then work over SSH:
   - install the stack
   - copy `.env` over SSH, never through git
   - set a fresh PIN on the T40's command line
   - convert the ops `.ps1` scripts to systemd
   - run a shadow day
   - switch over with no open trade
   - turn live mode on only on the T40's command line

**Windows-only code spots:**
- alerts/notify.py, the desktop toast
- home/server.py, the tailscale.exe path
- the 5 ops/*.ps1 scripts

The other Python code is cross-platform.

**Setup state 2026-11-11:**
- Display fixed (DP-to-VGA works). BIOS warned "Memory is experiencing errors"; full Dell memory test passed. Both 8 GB sticks are back in (DIMM1+2), so watch for ECC/EDAC errors before going live.
- The CMOS coin battery is dead: the clock and settings reset on unplug, so a CR2032 is needed. BIOS is 1.6.0; update it later on stable power. Service tag 5M9YJM3.
- Ubuntu 22.04.5 desktop, user `sunanda`, hostname `sunanda`, LAN 192.168.29.73.
- Tailscale name `t40` (renamed from t40-sentinel 11 Nov; short URL http://t40/) at 100.127.179.8 (t40.taila10275.ts.net), installed from the apt repo; curl|sh was blocked by the auto-mode classifier.
- SSH works with the home PC key only. Password login is off (/etc/ssh/sshd_config.d/10-key-only.conf), and passwordless sudo is set in /etc/sudoers.d/sunanda-nopass.
- TZ is Asia/Kolkata with NTP synced. System Python is 3.10. The Chrome apt repo key is missing (harmless).
- Done 11 Nov:
  - Repo cloned to ~/sentinel/tradegenome over a deploy key (t40-sentinel, write access).
  - bots/.venv is Python 3.15.2. Sentinel tests on 3.15: 1497 passed, 3 failed; the same 3 fail on the home PC (stale tests).
  - PHP 8.3 (ondrej PPA) with fpm (pool user sunanda), Composer 2.11, Node 24.18 tarball, composer install, npm build.
  - nginx serves public/ on port 80.
  - MySQL 8.0, DB tradegenome, users sentinel_writer and tradegenome_app. Passwords live in ~/.sentinel-db-pass and ~/.tradegenome-app-db-pass on the T40 only.
  - The Laravel .env was copied with T40 DB creds, DB_PULL_SCHEDULE_ENABLED=false and APP_URL=http://t40.
  - The Sentinel .env (Telegram + CoinDCX trade keys) was deliberately NOT copied; it waits for cutover.
- Kotak sidecar is blocked: GitHub disabled the Kotak-Neo/Kotak-neo-api-v2 repo. The home PC has no sidecar venv either.
- The Ubuntu 22.04→24.04 in-place upgrade was chosen by the owner and will be done later at the T40 console. First apt full-upgrade and a reboot; re-enable the PPAs afterwards.
- The scheduler must keep db:pull OFF on the T40, because it would overwrite live data. Related: [[sentinel-power-cut-2026-11-02]], [[sentinel-owner-decisions]].
- **Switch-over done 2026-11-11 ~19:05 IST. The T40 is the live machine.**
  - `install.sh live`: 19 Sentinel jobs, feed watch, the archive timer, the DB backup timer, the queue, and tailscale serve on 443/8760/8766/8768/8772/8774/8776/8778/8795.
  - OptiPlex: the "TradeGenome Sentinel" and "…Archive" tasks are disabled and its jobs are stopped. Its tailscale serve now has only the research ports 8770/8771/8777.
  - CoinDCX key is IPv4-bound (49.37.0.59). The T40 used IPv6, which gave 401, so /etc/gai.conf now prefers IPv4.
  - protect.json was copied with the PIN hash kept and mode/close_mode **off**. The owner turns it on (`protect live`) on the T40.
  - The Windows task "TradeGenome DB backup pull" was NOT registered (blocked by the classifier). The owner must run it.
  - OptiPlex Python 3.15 is blocked: pydantic-core 2.46.5 has no 3.15 Windows wheel.
  - The desktop is off (multi-user.target), with 8 GB swap. After the reboot it had about 4.6 GB free.
- **Memory finding (11 Nov):** 2× SK hynix HMA81GU7DJR8N-XN 8 GB ECC, a matched pair; ECC works with EDAC 0/0. The BIOS boot warning comes from old logged errors, and F1 only continues. That warning BLOCKS an unattended boot.
  - The owner must clear the BIOS Events log, set Warnings and Errors to "Continue on Warnings" and AC Recovery to "Power On" (asked 11 Nov; confirm it was done).
  - feed_watch alerts on any new ECC error.

- 11 Nov 21:02: hands-off reboot passed (BIOS continues past the memory message). DIMM2 has 7 defects (Dell RMT, blocked by BIOS); owner decision: keep using, replace only on a Telegram "MEMORY ERROR on the T40" alert or a BIOS count above 7 (doc 71 §A). cryptography added to requirements (MySQL first login after restart).
- 29 Dec 2026: claude-hub.service switched off at boot (owner). Claude runs as claude-remote.service (user unit, mrphpguru, ~/.claude) and claude-hub-dev1.service (dev1, ~/.claude-quantamo), both `Restart=always`; doc 71 "Claude hub".
- 11-12 Nov: owner chose the T40 as the Claude hub: claude-hub.service (remote-control "t40-hub", tmux "hub", MemoryMax 1.5G) in ~/work/tradegenome (separate from live ~/sentinel/tradegenome). Hub key ~/.ssh/hub_ed25519; ~/.ssh/config names: homelapi (user pc) done; homedesk (OptiPlex) and officedesk still need the 4-line admin PowerShell (doc 71 "Claude hub").
- 12 Nov: hub reaches homedesk (user mrphpguru) and homelapi (user pc) by ssh; officedesk pending. homelapi repo C:\laragon\www	radegenome now uses GitHub deploy key homelapi-tradegenome (read-write, C:/Users/PC/.ssh/github_tradegenome via core.sshCommand; origin is SSH). Windows-remote PowerShell: send scripts with -EncodedCommand (UTF-16LE base64), PS5 drops empty native args.
- 23 Nov: owner works on GlobeTrader **modernization** (D:\laragon\www\globetrader-modernization, repo mrphpguru/globetrader-modernization) from the OptiPlex. Started from the hub via Windows task "Claude GlobeTrader Modernization" (interactive, run on demand, not at logon): `claude remote-control --name optiplex-globetrader --spawn=same-dir`. Restart = `Start-ScheduledTask` over ssh homedesk. Repo had 3 modified files + layouts/partials/ uncommitted since Aug — not touched.
- 23 Nov: GlobeTrader also on homelapi: C:\laragon\www\globetradernew (same repo mrphpguru/globetrader-modernization, branch feature/ui-v3-r3-foundation). Owner starts it by hand: `claude remote-control --name homelapi-globetrader --spawn=same-dir`. Registering a hub-startable task for it was blocked by the permission classifier. git fetch over ssh fails (wincredman not available non-interactively); pull from the laptop itself.

**RAM fitted (dmidecode, 24 Dec 2026):** 2 × 8 GB SK Hynix HMA81GU7DJR8N-XN, which is DDR4 ECC **unbuffered** (UDIMM), in DIMM1 and DIMM2. ECC is on and the memory runs at 2666 MT/s. DIMM3 and DIMM4 are empty; the board takes up to 64 GB. Only unbuffered DDR4 fits: ECC UDIMM keeps ECC on, a non-ECC stick turns ECC off for all sticks, and registered (RDIMM, "R" on the label) will not start. The matching 16 GB stick is SK Hynix HMA82GU7CJR8N-XN (or an equivalent 2Rx8 ECC UDIMM). On 24 Dec the owner bought a Starlite "16GB DDR4 PC 3200 R" stick, which is not yet installed.
- 31 Dec 2026 (owner: "First we have to fix permission issue. You have all permission regarding this project"): the dev1 account's Claude settings on the T40 (`~/.claude-quantamo/settings.json`) allow routine project commands without a prompt (git, php/artisan, npm, node, python in the venvs, curl, mysql, systemctl / journalctl, `sudo -n systemctl restart|enable --now` of sentinel@* / sentinel-feedwatch / tradegenome-*, edits under ~/work) and tell auto mode the owner authorised project work. Still asked first by the agent's own rule: real orders or order switches, deletes, chart restarts he did not ask for, Ubuntu source changes. The mrphpguru account (`~/.claude`) has its own settings, not changed.
- 1 Jan 2027 (owner 18:51 IST: put the OptiPlex RAM in the T40 to check, change the motherboard battery, discuss Ubuntu): prepared, no power-off yet; runbook and findings in doc 71 "Power-off runbook". OptiPlex sticks = 2 × 8 GB non-ECC desktop UDIMM (fit the slots, never mix with ECC, test with Dell diagnostics only). The MySQL SSD runs hot (52 °C, peak about 78 °C).
- 1 Jan 2027 19:08 IST (owner): the Starlite stick was returned; ECC UDIMM is not available to him. Plan: 2 Jan test the OptiPlex's non-ECC pair in the T40 (Dell diagnostics); if it passes he buys 2 × 16 GB non-ECC DDR4 UDIMM, which REPLACES the ECC pair (32 GB total, never mixed). After that ECC is off and the feed watch's "MEMORY ERROR" alert can no longer see errors.
- 2 Jan 2027: battery changed, ECC pair back in DIMM1 + DIMM2, all BIOS values in doc 71 "Power-off runbook" (SATA = RAID On). One non-ECC Samsung stick works in the T40; two together are not proven; the OptiPlex does not start with the ECC sticks. After any RAM change read dmidecode again on that start.
- 2 Jan 2027: owner plans Ubuntu on the OptiPlex; plan and order in doc 71 "Ubuntu on the OptiPlex: install plan". Owner 14:13 IST: the OptiPlex's own data is not needed, no copy; he installs 26.04.1 Desktop himself (name `optiplex`, user `sunanda`).
- 2 Jan 2027 16:21 IST: the OptiPlex runs Ubuntu 26.04.1 (host `OptiPlex`, user `mrphpguru`, LAN 192.168.29.135, key `hub_ed25519`). Windows and its data are gone. State: doc 71.
- 2 Jan 2027 17:10 IST: OptiPlex set up as a test machine: `ssh optiplex` from the T40, Tailscale 100.98.238.73, passwordless sudo, no live job, no database copy, no `.env`.
- 2 Jan 2027: plan for both machines in doc 71 "Sharing the work" (T40 = live; OptiPlex = MCX charts, BTC / ETH, research, replica); waits for the owner's yes, nothing built.
