# 17 · Zero-loss feed — sources, limits, health, failover

Owner, 23 Nov 2026: *"Feed is important. That's why I signed multiple sources: if one fails the other takes
over, so feed health is never compromised. We need a proper plan to see and fix any error, or switch. Every feed
has its limitation, so the distribution of feed pulls must be managed properly. Plan how to achieve zero loss."*

**Plan only — no code until the owner says go.** It builds on, and closes, what exists:
`ZERO_DATA_LOSS_SPRINT.md` (increments 1–3 done, 4–6 open), `12_PROVIDER_ARCHITECTURE_PHASE2.md` (steps 1–5),
`config/provider_limits.php` (declared limits), `ProviderRouter` (candles only), `CaptureWatchdog` (logs only),
`14_ONE_FEED_PLATFORM.md` and `16_T40_ONE_MACHINE.md`. SC-1 applies, R16 above all (one job per process).

**Mockups:** [116](../AiBot/TradeGenomeSentinel/mockups/116_restart_charts_mockup.html) restart the charts with one click (built). Owner's words: [mockup list](../AiBot/TradeGenomeSentinel/mockups/README.md).

---

## 1 · What "zero loss" means

**Every instrument our collection policy names, every minute of its session, recorded exactly once on the T40,
from whichever source served it — and any minute that is not, detected within 2 minutes, alarmed, and recovered.**

Data falls into two kinds, and they need different protection:

| Kind | Examples | Can a missed minute be fetched later? | Protection |
|---|---|---|---|
| **Backfillable** | futures / index 1-minute bars, CoinDCX bars | yes, from broker history (SmartAPI, Fyers) or the venue archive | detect the gap → repair job fills it automatically |
| **Non-backfillable** | option-chain snapshots (OI per strike per minute), live quotes | **no** — the moment is gone | a **second source tries within the same minute**; machine and network redundancy |

So zero loss is mostly a **live** problem: option chains and quotes must never miss a minute, because nothing
can bring that minute back. (NSE's end-of-day bhavcopy gives settlement OI only; MCX has none.)

---

## 2 · What 23 Nov 2026 showed (the reasons for this plan)

| # | What happened | Lesson |
|---|---|---|
| L1 | The server captured every **2** minutes: the scheduler started the runs one after another; once they passed 60 s, each run's lock skipped the next minute. | Every pull job its own process; never a chain that can outgrow the minute. |
| L2 | Two machines on **one** Kotak and **one** SmartAPI account → "too many request received", lost minutes. | Limits belong to an **account**, not a machine. One collector per account at a time. |
| L3 | Runs on one account starting in the **same second** → Kotak burst limit, SmartAPI login 403. | Spread pulls inside the minute; plan against a budget. |
| L4 | Kotak and Fyers limits are written down as **unknown** (`config/provider_limits.php`). | Measure every limit; plan with headroom. |
| L5 | The watchdog only writes a log (no alarm channel); the T40 collected **nothing** for 26 minutes before a scheduled check noticed. | Alarms must reach the owner's phone within 2 minutes. |
| L6 | Failover exists for candles (`ProviderRouter`) and inside capture (Kotak → SmartAPI), but is not planned per account budget, and there is no "who serves what now" view. | One place decides and shows who serves each feed. |
| L7 | One machine: a power or internet cut on the T40 loses live minutes. | Power + network backup; a standby that takes over only if the T40 is gone. |

---

## 3 · The design (industry practice)

### 3.0 The sources we have (23 Nov 2026)

| Source (account) | Serves today | Limits known | Known problems |
|---|---|---|---|
| **Kotak Neo** (via its sidecar) | NIFTY option chains (4 expiries), NSE run (BANKNIFTY, SENSEX …), live quotes | ≤ 200 streaming scrips, 1 session; per second / minute **unknown** | "too many request received" when two runs start together (23 Nov); reuses option tokens after expiry (TODO) |
| **SmartAPI** (Angel One) | MCX option chains, second NSE run (FINNIFTY, MIDCPNIFTY), futures 1-minute bars + history | 350 ms between requests (observed), ~3 / s (internal note); per minute, logins per minute **unknown** | HTTP 403 on two logins at once (23 Nov); 184 × 403 in one session when it served everything (Aug) |
| **Fyers** | futures bars fallback (used today when SmartAPI rate-limited), history; option chains supported by its API, not wired | one symbol per history call; everything else **unknown** | idle most of the time — spare capacity not used |
| **CoinDCX** | the six crypto-margined markets, 1-minute bars (own feed worker, Redis bus) | its public candle API; per-minute limit not declared | — |

All four are sources in this plan: each gets its limits measured (Z2), a budget, items assigned as primary or
secondary, and a place on the feed page.

### 3.1 Sources and accounts, declared as data

One registry (extending `provider_capabilities` + `config/provider_limits.php`, never a second list):

- **Account**: each broker login is its own source with its own limits (Kotak account, SmartAPI account, Fyers
  account, CoinDCX key; a second account of a broker = a second source).
- **Capabilities per account and segment**: option chain (NSE / BSE / MCX), quotes, 1-minute bars (live,
  history), depth, streaming — with status VERIFIED / UNVERIFIED / DEGRADED / DISABLED.
- **Limits per account, measured**: requests per second / minute, burst, concurrent sessions, logins per
  minute, symbols per call, history depth — each with its source (`observed` after a probe). No "unknown" left on a
  source we depend on.

### 3.2 Budgeted distribution (the planner)

Every minute has a **budget** per account = its measured limit × 0.7 (30 % headroom for retries and failover).
The planner assigns each policy item (e.g. "NIFTY option chain, 4 expiries, every minute") to a **primary** and a
**secondary** account, so that:

- each account's planned load stays inside its budget, with the failover load of the other accounts included;
- pulls on one account are spread across the minute (no same-second bursts, L3);
- each account has exactly **one** collector process (feed handler) at a time (L2, R16);
- the assignment is data (a table / config), shown on a page, changed by the owner without code.

### 3.3 Failover and failback, within the minute

For each item, each minute:

1. The primary pulls. Success → recorded (who, when, how long).
2. Error, rate-limit, timeout, or a **partial** result (fewer strikes than expected) → the secondary pulls **in
   the same minute**, out of its reserved headroom.
3. A primary that fails N minutes in a row is marked DEGRADED and its items move to the secondary
   automatically; it is probed in the background and **fails back** after M healthy minutes.
4. Every decision is recorded: intended source, actual source, reason, latency (the routing trail of doc 12 §13).

### 3.4 Seeing it: one completeness ledger, alarms, one page

- **Completeness ledger**: for every policy item and every minute of its session — expected / captured / source /
  late / missing. Filled live, from the data itself (never from "the job said OK").
- **Alarms to Telegram** (the existing alert bot), within 2 minutes: a minute missing for an open market, a source
  DEGRADED, a failover happened, a limit at > 80 %, a login failed, a feed silent. One message per incident, a
  "back to normal" message when it clears; MCX critical (no end-of-day net).
- **Feed page** (Laravel market-data area, DS-1 design): per source — health, load vs budget, items served;
  per item — today's minutes captured / missing, which source served; the routing trail. Health summary on the
  Sentinel home page.
- **Daily report** (after MCX close): per item — minutes expected / captured / recovered / lost (target: 0 lost),
  failovers, limit peaks.

### 3.5 Recovering what can be recovered

- **Backfillable** gaps: the repair job (`GapScanner` → repair) runs every few minutes for the current day and
  nightly for the past week, from whichever history source has it; recorded as `recovered`.
- **Non-backfillable** gaps: reported as `lost` with the reason; each one is a finding in `docs/TODO.md` and a
  test, so the same cause never loses data twice.

### 3.6 The machine and the network (L7)

- **UPS** for the T40 and the router (owner purchase); MySQL already on the SSD.
- **Backup internet**: a 4G/5G router as automatic second line.
- **Warm standby collector** (industry "active / passive with fencing"): a second machine with the same code
  watches the T40's heartbeat; it starts collecting **only** when the T40 has been silent for 2 minutes, and stops
  the moment the T40 is back — so two collectors never share an account (L2). Candidate: keep the Hetzner server
  for this role instead of deleting it (owner decision D3).
- Nightly backups + binary log (point-in-time recovery, 23 Nov restore procedure) — unchanged.

### 3.8 The Feed Guard — one worker that watches, alerts and repeats (owner, 23 Nov)

A dedicated long-running process (SC-1 R16: its own job, its own `systemd` service, restarts by itself), next to
the feed handlers, never inside them. Every minute, for every policy item whose market is open, it:

1. **Watches**: reads the completeness ledger — is this minute captured, complete (all strikes / expiries), on
   time? Is each source healthy (errors, rate-limit replies, latency, login state), and inside its budget?
2. **Repeats**: a missing or partial minute → asks the secondary source to pull it now (same minute, within its
   reserved budget); a failed login → re-login once, then hand over; a backfillable gap → starts the repair.
3. **Switches**: a source failing N minutes in a row → its items move to the secondary (the assignment changes,
   recorded); probes it quietly; switches back after M healthy minutes.
4. **Alerts**: sends through Sentinel's one Telegram sender (the alerts job, as the nightly backup does) — what
   broke, what it did, whether it worked; "back to normal" when it clears. Never silent, never a message storm
   (one per incident).
5. **Records**: every check and action in the ledger and the routing trail; the daily report reads them.

**Language and place (SC-1 R2, decided 23 Nov):** Python — a new worker is never PHP. It runs as the Sentinel job
`sentinel@feed-guard`. It reads the ledger and source health from MySQL; it asks for a re-pull through Laravel's
own command door (`php artisan market:capture-chains … --provider <secondary>`, as Python jobs already write bars
through `marketdata:write-bars`); it alerts through Sentinel's one Telegram sender; its tables come from Laravel
migrations. The NSE / MCX feed handlers stay in Laravel until their Python owner is proven identical
(ONE_PRODUCT_PLAN C5).

**Light by design (owner asked, 23 Nov):** one long-running process that sleeps between checks (cheaper than starting
Python every minute, and it remembers open incidents so it never repeats an alert). No history in memory: each
minute a few short indexed queries (captures of the last minute per underlying, source health), then sleep.
Budget: **≤ 100 MB memory, ≤ 2 s CPU per minute** (expected ~40–80 MB, < 1 s), measured at Z1 (SC-1 R11) and
watched by the home page's health check.

It never pulls the market itself (that is the feed handlers' job) and never changes a collection policy (that is
the owner's). If the Feed Guard itself stops, the Sentinel home page's health watch alarms (who watches the
watcher).

### 3.7 Drills (prove it, don't assume it)

Monthly, outside market hours or on paper data: stop the Kotak sidecar, block SmartAPI, revoke a login, kill the
scheduler, drop the network, pull the T40's power (standby takes over) → each must detect, fail over, alarm and
recover with **0 lost** minutes in the ledger. Results recorded.

---

## 4 · Steps (each proven before the next; recorded in `docs/TODO.md`)

| Step | What | Proof |
|---|---|---|
| **Z0** | Baseline: the completeness ledger, read-only, from the stored data (per policy item per minute, last 30 days) | the real loss today, per item and source |
| **Z1** | **Feed Guard v1**: its own worker — watch the ledger + sources every minute, alert on Telegram within 2 min, re-login / retry once | drill: stop capture → message ≤ 2 min, retry recorded, "back to normal" after |
| **Z2** | Measure every limit (probe each account, low and slow, outside market hours) → `provider_limits.php` with source `observed` | no "unknown" on a source we use |
| **Z3** | Accounts + capabilities registry; the assignment (primary / secondary per item) as data; feed page shows it | page shows who serves what, load vs budget |
| **Z4** | One feed handler per account (R16), pulls spread across the minute inside its budget | 1 week: 0 rate-limit errors, every minute captured |
| **Z5** | **Feed Guard v2**: in-minute failover + failback for option chains and quotes (extends the router beyond candles), routing trail | drills: primary down → secondary same minute, 0 lost |
| **Z6** | Repair loop for backfillable gaps, intraday + nightly | injected gap → recovered within 10 min |
| **Z7** | Machine + network: UPS, 4G line, warm standby with heartbeat fencing | power-pull drill: standby collects, T40 back → standby stops, 0 lost |
| **Z8** | Daily zero-loss report + monthly drills | 4 weeks of reports with 0 lost |

Order: Z0 → Z1 first (see and hear problems at once), then Z2 → Z3 → Z4 → Z5 (the core), Z6 alongside, Z7 when
the owner has bought the hardware, Z8 last.

## 5 · Owner decisions

| # | Decision | Recommendation |
|---|---|---|
| D1 | Which account is primary / secondary for each segment (NSE chains, BSE, MCX, quotes, bars) | decided from Z2's measured limits; proposed by the planner, approved once |
| D2 | Buy a UPS (T40 + router) and a 4G/5G backup router | yes — the only protection against power / line cuts |
| D3 | Keep the Hetzner server as a warm standby instead of deleting it | yes, if Z7 is wanted; costs its monthly fee |
| D4 | A second account at a broker (more budget, true redundancy) | after Z2 shows the budget |

## 6 · Status

- **Z0 done (23 Nov)**: `python -m bots.tradegenome_sentinel.feedguard baseline --days 30` (read-only, 1 s). Last 30
  days: only 83.7 % (NIFTY) – 91.5 % (FINNIFTY) of option-chain minutes complete; worst 2 Nov (MCX ~230 lost minutes each).
- **Z1 done (23 Nov)**: the Feed Guard runs inside `sentinel-feedwatch` (the one feed watcher): option-chain minutes
  judged from the data every 10 s, one in-minute re-pull through the other broker, outage messages at once + one
  "OK again", single lost minutes in a 5-minute summary, a silent run at the open reported once; morning check of
  the logins / instrument syncs (re-run once, alert), nightly check of the backup and automatic updates. Plan from
  `php artisan market:feed-plan`. Measured: 34 MB, < 1 s CPU in 11 minutes.
- **Found by Z1 and fixed the same day**: strike-save deadlocks (range-lock delete for new captures; retries),
  SmartAPI login every run every minute (shared cached login), capture runs started together (5 s stagger per account),
  runs chained one after another (background). After the fixes: every underlying, every minute (8 / 8), 0 deadlocks,
  0 login refusals. Still seen: occasional SmartAPI market-data 403 and Kotak "too many requests" → Z2.
- Next: **Z2** — measure every account's limits (outside market hours).
- **Z2 done (23 Nov), changed on evidence**: probing up to a broker's limit would risk a block (Fyers: three per-minute
  breaches in a day = blocked for the day), so published limits are recorded with their source and **our own requests
  are counted**: `ProviderUsage` (one listener on every outgoing HTTP request: SmartAPI direct, Kotak and Fyers via their
  sidecars; Redis, per minute / day / endpoint) and the Feed Guard warns at 80 % and on OVER. Limits: Fyers Standard
  5/s, 50/min, 5,000/day (official; plan to be confirmed by the owner), SmartAPI quotes 10/s, 500/min, login 1/s (forum,
  moderator), Kotak 10/s all APIs (official). First minute counted: SmartAPI 147, Kotak 84, Fyers 10 — inside the limits;
  Kotak's refusals were same-second bursts → per-second view needed in Z3. CoinDCX (Python feed worker) not counted yet.

## Self-repair: a chain expiry partial from old contracts (owner 7 Dec 2026: "the Feed Guard must fix it if that happens — that's why the bot")
7 Dec 09:17–10:13 IST the guard reported "NSE option chains not captured" while NIFTY and BANKNIFTY were captured every
minute: only SENSEX 31 Dec was partial, because Kotak's instrument list kept 18 rows from a June load beside the
re-issued contracts (old tokens, never quoted). Now, on its own:
- **Diagnose** (`chains.stale_contracts`): an underlying partial 3 minutes in a row → for each partial expiry, how many
  instrument rows are an old row of a contract that has a newer one.
- **Repair** (`guard._heal`): resync that broker's instrument list for the segment (`instruments:sync-kotak
  --segments=<seg>`). The sync now marks live contracts (expiry today or later) missing from the broker's fresh file **inactive —
  never deleted** — when the file looks whole (≥ half of the active live rows); expired contracts' rows stay as history, and the capture uses only active rows, newest per strike × CE/PE.
  At most once per broker × segment per 30 min; a resync that hangs is stopped after 5 min.
- **Report accurately:** a partial-only incident names only that underlying and expiry ("SENSEX 31 Dec partial: 18
  old contracts (option chain)"), says what the guard did ("guard: … → ✔ 18 old contracts retired") and ends FIXED when
  the next minutes are whole; the playbook records it as fixed by the guard. Tests: test_sentinel_feedguard
  (stale count, partial → resync → fixed), Laravel KotakRetireMissingTest, NewestPerContractTest.

## A routine contract roll is fixed without a message (30 Dec 2026; owner: "Why bots fails", "Why not fixed")
The day after an expiry the nearest three futures contracts are one short until the contract job registers the new one. SmartAPI's
list arrives at 08:30 IST and the job runs at 08:57, so the guard saw the gap first, fixed it in 2 minutes and sent an alert at
every roll (4 times since 27 Nov; every time fixed by its own run). Now (`feedguard/pages.py _routine_roll`): first sight = run
`market:seed-futures-identity --no-policies`, no message, counted in the playbook. A message goes out only when the contract is
still missing on the next check (2 min), the job fails, or the daily job itself is overdue (after 09:10 IST).
