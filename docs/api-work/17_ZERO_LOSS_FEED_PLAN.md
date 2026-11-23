# 17 · Zero-loss feed — sources, limits, health, failover

Owner, 23 Nov 2026: *"Feed is important. That's why I signed multiple sources: if one fails the other takes
over, so feed health is never compromised. We need a proper plan to see and fix any error, or switch. Every feed
has its limitation, so the distribution of feed pulls must be managed properly. Plan how to achieve zero loss."*

**Plan only — no code until the owner says go.** It builds on, and closes, what exists:
`ZERO_DATA_LOSS_SPRINT.md` (increments 1–3 done, 4–6 open), `12_PROVIDER_ARCHITECTURE_PHASE2.md` (steps 1–5),
`config/provider_limits.php` (declared limits), `ProviderRouter` (candles only), `CaptureWatchdog` (logs only),
`14_ONE_FEED_PLATFORM.md` and `16_T40_ONE_MACHINE.md`. SC-1 applies, R16 above all (one job per process).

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

### 3.7 Drills (prove it, don't assume it)

Monthly, outside market hours or on paper data: stop the Kotak sidecar, block SmartAPI, revoke a login, kill the
scheduler, drop the network, pull the T40's power (standby takes over) → each must detect, fail over, alarm and
recover with **0 lost** minutes in the ledger. Results recorded.

---

## 4 · Steps (each proven before the next; recorded in `docs/TODO.md`)

| Step | What | Proof |
|---|---|---|
| **Z0** | Baseline: the completeness ledger, read-only, from the stored data (per policy item per minute, last 30 days) | the real loss today, per item and source |
| **Z1** | Alarms to Telegram (watchdog + ledger), within 2 min | drill: stop capture → message ≤ 2 min, "back to normal" after |
| **Z2** | Measure every limit (probe each account, low and slow, outside market hours) → `provider_limits.php` with source `observed` | no "unknown" on a source we use |
| **Z3** | Accounts + capabilities registry; the assignment (primary / secondary per item) as data; feed page shows it | page shows who serves what, load vs budget |
| **Z4** | One feed handler per account (R16), pulls spread across the minute inside its budget | 1 week: 0 rate-limit errors, every minute captured |
| **Z5** | In-minute failover + failback for option chains and quotes (extends the router beyond candles), routing trail | drills: primary down → secondary same minute, 0 lost |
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
