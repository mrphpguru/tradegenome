---
name: mcx-collection-stopped
description: "TradeGenome (Laravel) MCX/NSE market-data collection found stopped on 2026-11-09: last MCX bar 4 Sep, NSE chains 1 Oct; no scheduler/worker on home PC"
metadata:
  node_type: memory
  type: project
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T09:55:55.439Z
---

Checked 2026-11-09 on the home PC (owner asked "tradegenome mcx gold collection data status"). Laravel side, not Sentinel.
- MCX GOLD FUT Oct/Dec 2026 + Feb 2027 1m bars in instrument_bars from 31 Jul to **4 Sep 2026 16:30 UTC**; MCX:GOLD:CONT has 0 bars; GOLD option_chain_captures 8 Jul → 4 Sep. All MCX (gold, silver, crude, natgas) stop 4 Sep; NSE/BSE chain captures stop 1 Oct 10:00. `market:data-health` = all STALE.
- Home PC has no Laravel scheduler task and no queue worker (only Sentinel tasks); 380 jobs queued since 21 Oct; sync_runs / sync_checkpoints / provider_health_checks empty → this DB holds data collected elsewhere (likely office).
- php is at D:/laragon/bin/php/php-8.3.30-Win32-vs16-x64/php.exe (not on PATH in shells).

**Why:** owner deferred ("we will come back"). Nothing was started or changed.
**How to apply:** restarting needs an owner decision on WHERE it runs (office, home, or the T40 server [[t40-server]]): schedule:run every minute + queue worker + live SmartAPI/Kotak session. Futures candles since 4 Sep can be partly backfilled; option-chain snapshots for the gap cannot. Sentinel's CoinDCX gold is unaffected and complete.

**21 Nov 2026 CORRECTION:** the production server (Hetzner 157.90.244.59, /var/www/tradegenome, systemd tradegenome-scheduler/worker/sidecar/sidecar-fyers) IS collecting bars, quotes and option chains (to Fri 20 Nov close). The stop was only the T40/home PC copy (db:pull schedule off). Server issues in docs/TODO.md 0g (disk 95 %, OOM, errors, code 3 months behind). SSH: root + password from the live .env DB_PULL_SSH_PASS (key path there is the home PC one).

21 Nov: server pulls — only the OFFICE PC (officedesk = DESKTOP-4M3H02I, key sunanda@DESKTOP-4M3H02I) pulls, only while on; OptiPlex = homedesk (DESKTOP-EULMNMO) does not reach the server; T40 never. Plan docs/api-work/15: T40 pulls every 15 min, keeps everything; server keeps 30/60 days.
