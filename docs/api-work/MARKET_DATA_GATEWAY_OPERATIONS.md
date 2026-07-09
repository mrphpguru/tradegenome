# Market Data Gateway — Operations Manual

> **This is an operations runbook, not architecture.** The architecture is frozen
> (`04_MARKET_DATA_CONTROL_PLANE.md`, §5A/§5B). This document is the production operating manual for
> running that architecture unattended. It does not change any design decision.
>
> **Scope:** the **Market Data Gateway** = the sidecar process that owns the single Neo session, plus
> the Laravel-side ingest/warehouse it feeds. Written 2026-07-06, before Step 4 implementation.

## 0 · Operational invariants (violate these and you lose data)

1. **Exactly ONE sidecar per Neo account.** Neo is one-session-per-account; a second login **evicts**
   the first. The sidecar is the *sole* owner of the Neo session. It cannot be horizontally scaled.
2. **All Neo consumers go through the one sidecar** — option-chain REST capture *and* the WS tick
   stream share the same session. No other process (local dev, a second host, a cron) may log in to
   the same Neo account, ever.
3. **Closed candles are durable; the in-flight minute is best-effort** (recovered by Tick WAL on a
   sidecar crash, or by Repair+Certification on a disconnect).
4. **The canonical identity + idempotent upsert make every re-run safe** — replay, retry, and DR
   backfills cannot create duplicates.

## 1 · One Neo session shared by all consumers?

**Yes — by hard necessity.** Because Neo is single-session, the sidecar is the **single session
authority**; every Neo read (chains + ticks) is a client of it. Consequences the operator must accept:

- The WS tick stream and the REST chain capture **share one session** — a session drop affects both.
- **Chaos tests that kill the session (kill-sidecar, disconnect-Neo) also drop live option-chain
  capture** for their duration. Intraday OI is non-backfillable, so schedule those tests deliberately.
- **Local dev must never run `kotak:connect` against the prod account** — it would evict prod's live
  session. (Standing rule; see the go-live notes.)

## 2 · Sidecar responsibilities (the data plane)

The sidecar is a **thin, durable data-plane gateway** — it moves and protects data, it does not make
warehouse decisions.

**Owns:**
- The single Neo session (login via TOTP+MPIN, daily refresh).
- REST endpoints for option-chain capture (existing: `/session/*`, `/quotes`, `/positions`, …).
- The WS connection + **Connection Manager** (states CONNECTING/CONNECTED/DEGRADED/REPAIR_MODE/STOPPED).
- Tick buffer + 1-min OHLC **aggregator**.
- **Tick WAL** (raw ticks, durable) + **outbox** (closed bars, durable) — both SQLite on local disk.
- Delivery of closed bars to Laravel via **producer→ACK**.
- Health/heartbeat: `/health` (liveness), `/stream/health` (per-scrip `last_tick_age`, connection
  state, outbox depth).

**Does NOT own** (these are Laravel's control plane + warehouse):
- Canonical write, provenance/lifecycle/grade merge, Data Integrity Validator, Historical Repair
  orchestration, Certification, the Market Session Manager authority. The sidecar streams and delivers;
  Laravel decides and stores.

## 3 · Deployment model

| Component | Deploy |
|---|---|
| **Sidecar** | FastAPI/uvicorn, **single instance**, `127.0.0.1:8765`, shared-secret auth, in `/var/www/tradegenome/sidecar` (`.venv`). SQLite WAL+outbox on local disk. **Cannot be scaled** (one Neo session). |
| **Laravel** | nginx + php-fpm (`:8080`), one `schedule:work` daemon, queue workers, **redis** cache. Web tier scalable; the capture scheduler must stay singular (`withoutOverlapping`). |
| **Co-location** | Sidecar + Laravel on the same host (`root@157.90.244.59`) so ingest is a localhost call and the outbox is local. |

**Required hardening (current gap):** both the sidecar and `schedule:work` are today **manually
started (nohup), not supervised** — if either dies, nothing restarts it. **Step 4 must put both under
`systemd`** (`Restart=always`, backoff, health-gated). This is the single biggest reliability gap and
is a prerequisite for "runs unattended."

## 4 · Restart strategy

**Sidecar restart (idempotent, no closed-candle loss):**
1. Re-establish the Neo session (reuse token if valid, else re-login).
2. **Replay Tick WAL** → rebuild the in-flight minute bucket.
3. **Reload outbox** `pending` bars → resume delivery (Laravel upsert is idempotent).
4. Re-subscribe WS + request **SNAPSHOT** to re-seed current prices.

- **Caveat:** a mid-session sidecar restart briefly drops the Neo session for *all* consumers (chains +
  ticks). Prefer restarts in a **CLOSED/STOPPED** window. Laravel tolerates a sidecar blip because
  ingest is ACK-pull — bars queue in the outbox.
- **Daily:** Neo session refresh must complete **before PREOPEN** — `kotak:connect` 08:45 + `feed:ensure`
  08:50 (IST). The Market Session Manager gates the sidecar to STOPPED outside session windows.

**Laravel restart:** `schedule:work` + queue workers come back via systemd; capture resumes next minute
(per-cycle stateless). Redis/DB hold state. `queue:restart` after deploys.

## 5 · Monitoring

**Signals:**
- Sidecar `/health` (liveness) + `/stream/health` — connection state, per-scrip `last_tick_age`,
  **outbox depth** (a growing backlog = delivery stuck), WAL size.
- `capture:watchdog` (exists, every 3 min) — extend to check WS heartbeat + outbox depth. It must ask
  the **Market Session Manager** whether data is expected (no alarms when STOPPED/HOLIDAY).
- `capture:completeness` (23:58) — per-session completeness vs the Expected Data Matrix.

**Per-session metrics (the soak scorecard):** ticks received · candles created vs expected ·
**duplicates (must be 0)** · reconnects · delivery latency · repairs · certification %.

**Alert on:** connection DEGRADED/REPAIR_MODE, outbox backlog rising, heartbeat stale during OPEN,
completeness below floor. The Step-7 Market Session dashboard is the eventual human surface.

## 5A · Streaming is runtime-enabled (why only ONE restart is ever needed)

**Finding (2026-07-06, with SDK evidence):** attaching a Neo WebSocket does **not** require a re-login
or a per-feature restart. The limitation was our *deployed code*, not the SDK.
- `neo_api.subscribe()` reuses the live session — it guards on `edit_token`/`edit_sid` and constructs
  `NeoWebSocket(edit_sid, edit_token, …)`; `get_live_feed()` sends a subscribe frame with **no login
  call in the path**.
- The SDK runs the socket in a **background thread** (`NeoWebSocket.start_websocket_thread` →
  `threading.Thread(target=start_websocket).start()`), so **WS and REST coexist** in one process.

**Design rule:** the sidecar ships a **generic, dormant streaming-enable endpoint**
(`POST /stream/subscribe`) that calls `subscribe()` on the in-memory live client. Because the session
token lives only in the running process, the endpoint must be *inside* that process — so installing it
costs **exactly one** restart (do it in a CLOSED window). **After that, every streaming module —
discovery, then the real ingestion consumer — is enabled at runtime via the endpoint: no restart, no
re-login, no session interruption.** We never restart for a streaming feature again.

## 6 · Upgrade strategy

- **Streaming features never need a restart** (see §5A) — they enable at runtime once the WS-capable
  sidecar is installed. Only a change to the sidecar's *own code* needs a restart.
- **The single-session constraint forbids zero-downtime sidecar swaps** — a new instance evicts the
  session. So **restart the sidecar only in a CLOSED/STOPPED window** (between sessions / pre-PREOPEN).
  Never hot-swap mid-session except in an emergency.
- **Laravel upgrades** are low-impact (per-minute stateless capture): `git pull` → `migrate` (heed the
  pre-flight guards) → `optimize:clear` → `queue:restart`. Discard prod working-tree hotfixes first
  (see go-live notes).
- **Version the sidecar↔Laravel contract** (`/candles/closed` + ACK API) so the two upgrade
  independently. **Drain the outbox** before any WAL/outbox format change; keep schema changes additive.

## 7 · Disaster recovery

| Scenario | Recovery | Residual loss |
|---|---|---|
| Sidecar crash, **disk intact** | restart → WAL + outbox replay | none (closed candles) |
| Sidecar host lost, **disk gone** | undelivered closed bars gone → Historical Repair + Certification rebuild candles from SmartAPI/bhavcopy | intraday-only OI for the gap window (non-backfillable) |
| **Laravel DB loss** | restore from backup (`/root/tg_backup_*.sql.gz`); warehouse is the system of record; closed candles re-derivable from SmartAPI historical + bhavcopy | live intraday OI since last backup |
| **Neo outage** (broker down) | Connection Manager → REPAIR_MODE; Repair fills candles delayed; Certification catches up overnight | no live ticks during outage; history recovered |
| **Full host/region loss** | redeploy Laravel from git + re-provision sidecar venv + restore DB backup + re-establish Neo session | RTO = redeploy time · RPO = last backup + EOD-recoverable gap |

**Policy:** automate a **daily DB backup** with retention (currently ad-hoc). The canonical invariant +
idempotent upsert guarantee that **re-running any repair/backfill after DR is safe** — no duplicates,
no corruption. Candles are largely re-derivable from EOD sources; **the one truly non-recoverable asset
is live intraday OI during an un-captured window** — which is exactly why capture continuity + the WAL
matter.

---

**On approval, implementation of Step 4 begins and the design is not revisited.** Step 4's build
explicitly includes the systemd supervision from §3 (the current unattended-reliability gap).
