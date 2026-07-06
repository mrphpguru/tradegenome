# 04 · Market Data Control Plane — Design

> **Status:** design (no feature code yet). Step 1 of the build sequence — exception-safe
> provider failover — is **shipped** (`80ace4e`, 2026-07-06). Everything else here is the plan.
>
> **Supersedes the framing of:** "provider registry" / ad-hoc sync jobs. Unifies
> `LIVE_CANDLE_INGESTION.md`, `ORCHESTRATION_LAYER.md`, `ZERO_DATA_LOSS_SPRINT.md`,
> `PROVIDER_EXPANSION.md` under one control plane. Read `01_DATA_SYNC_ARCHITECTURE.md`
> (the two-store model) first; this doc is the reliability + provenance layer above it.

## 0 · Why this exists

Everything in TradeGenome — Market Structure Coach, backtests, Strategy Check, MFE/MAE,
the future AI Coach — depends on **one trustworthy, continuously maintained market history**.
Today we do not have that: this morning (2026-07-06) a timezone bug silently dropped ~5h of
captures, and a Neo timeout threw past the failover loop and left a permanent minute-gap. Both
are now fixed, but they exposed the real requirement:

> **The go-live bar (owner, 2026-07-06):** During market hours, every minute TradeGenome
> automatically stores spot/index candles, front-month futures candles, and full option-chain
> snapshots — using **any capable provider** with **automatic failover** — and historical APIs
> are used only to **verify, repair, and certify** stored data, never as the primary way of
> creating market history.

Three non-negotiables fall out of that: **one canonical market history · zero permanent data
loss · no dependence on any single broker or vendor.**

## 1 · Core principle — capabilities, not brokers

The warehouse must never be "Neo-centric." It depends on **capabilities**, and providers are
interchangeable suppliers of those capabilities. This is the **Market Data Control Plane** — it
is no longer a passive registry; it governs:

**priority · health · capability · failover · repair · certification · provenance.**

```
Capability            Providers (ordered, config)     SLA
────────────────────  ──────────────────────────────  ──────────────
stream_candles        [neo_ws, smartapi_ws?]          live  < 10s
poll_chain            [neo_rest, smartapi_rest]        chain < 60s
historical_candles    [smartapi_hist]                  overnight
bhavcopy              [nse_bhav, bse_bhav]             before next open
intraday_repair       [smartapi_hist, neo_rest]        repair < 5 min
```

- A `CaptureOrchestrator` selects sources **by capability + configured priority**, never by name.
  Neo is "whoever currently holds `stream_candles`+`poll_chain` at priority 1."
- The capability→ordered-providers map is **config**. Demoting Neo or adding Dhan/TwelveData is a
  config edit, not a code change. This is literally how "no single-vendor dependence" is enforced.
- Generalizes the existing `ChainCaptureProviderRegistry.ordered()` from chains to every data type.

## 2 · The Market Session — the central aggregate

Everything revolves around a **trading session**, not individual jobs. A `MarketSession` is a
first-class domain object with a lifecycle:

```
Session 2026-07-07
  Start → Capture → Repair → Certification → Complete
```

At end of day you ask **one** question — *"Was session 2026-07-07 captured?"* — and get:

```
YES · 99.998% · certified · 2 repaired · 0 missing
        …or…
NO  · 97.0%   · awaiting repair · 14 missing
```

This is far more useful than reading individual job logs, and it is the unit the health
dashboard, alerts, and consumers all key off.

### Success KPI = market completeness, not command success

`market:sync → SUCCESS` is the **wrong** KPI. The right KPI is per-session, per-data-type:

| Metric | Meaning |
|---|---|
| Expected minutes | session length × cadence × instruments |
| Collected minutes | actually stored live |
| Verified minutes | corroborated by a second source |
| Repaired minutes | recovered intraday/EOD |
| Missing minutes | still absent (the number that must reach 0) |
| Certification % | share stamped `certified` |
| Confidence | derived roll-up |

The product cares about **market completeness**, not whether a command exited 0.

## 3 · Recovery in four phases (a data *lifecycle*)

Data moves **live → repaired → certified**, confidence rising at each step.

### Phase 0 · Availability (before the open)
The market must **never open on an unhealthy primary.**

```
08:45  Neo login → healthy?  ──YES──► capture ready (primary = neo)
                     └──NO──► SmartAPI ready? ──YES──► switch primary = smartapi, alert
                                                └──NO──► page: no capable primary
```

We already run `feed:ensure` at 08:50, but it only *warms* sessions — it does **not** switch
primary when Neo is unhealthy. Phase 0 adds that decision + a hard alert.

### Phase 1 · Immediate resilience (seconds — live trading) — *step 1 shipped*
- **Poll:** per-call timeout budget + **exception-safe failover** (✅ done — a throw now fails over
  instead of gapping) + retry-once.
- **Stream:** WS auto-reconnect with backoff + heartbeat/stale detection; on primary WS failure,
  fail over to the next `stream_candles` provider (subject to §5 key-scope reality).
- Guarantee: a source dying is invisible within seconds; **never a gap because one provider threw.**

### Phase 2 · Intraday repair (minutes — session still open)
A reconciler runs every few minutes *during the session*, detects missing minutes in the canonical
store, and refills them from a repair-capable source. Critical because **intraday OI / chain is
non-backfillable from EOD bhavcopy** — it must be recovered before close. Upgrades today's
watchdog from *alert* to *alert + auto-repair*. Repaired minutes are stamped
`capture_method=intraday_repair`, `verification_status=repaired`.

### Phase 3 · EOD certification (overnight)
After close, reconcile every canonical minute against the authoritative EOD source (bhavcopy for
NSE/BSE, SmartAPI historical for candles), correct discrepancies, and stamp `certified` + a new
revision. Produces the single, auditable canonical history. Target: **certified before the next
market open.**

## 4 · Provenance + revision history (on every canonical record)

Every canonical candle and option-chain snapshot carries a **provenance envelope** — the warehouse
records not just data but the **confidence and lifecycle** of that data. Additive columns on
`market_candles` and `option_chain_captures` / `_strikes`:

| Field | Values | Purpose |
|---|---|---|
| `provider` | neo · smartapi · bhavcopy · … | who produced this record |
| `capture_method` | ws_stream · rest_poll · intraday_repair · eod_backfill · historical_certify | *how* obtained |
| `verification_status` | unverified · verified · repaired | did a second source corroborate |
| `certification_status` | uncertified · certified · disputed | did EOD reconciliation confirm |
| `revision` | int | increments on each correction |

**Revision history, never overwrite.** A correction does **not** mutate the record in place — it
writes a **new revision**, retaining the original:

```
candle(2026-07-07 09:31)  rev 1  neo/ws_stream/unverified
                          rev 2  smartapi_hist/historical_certify/certified  ← current
```

Keeping `rev 1` is invaluable for debugging and for explaining *why a candle changed*. Consumers
read the current (max) revision; auditors can walk the chain. (Richer lineage fields —
`superseded_by`, `verified_by`, per-field timestamps — are a later refinement; the five fields
above + retained revisions ship first.)

Provenance columns go in **before** live capture writes at scale — data written without provenance
is un-provenanceable, and retrofitting is painful.

## 5 · Known provider-scope reality (from the 2026-07-06 probes)

- **Neo WS** — SDK ships `NeoWebSocket`/`HSWebSocketLib`; `subscribe(tokens, isIndex, isDepth)`
  covers **spot (index) + futures**. Capability confirmed; needs sidecar wiring. ~20 scrips for
  all spot+futures — well under the 200-scrip cap. Chains (100s of strikes ×7) exceed the cap, so
  **chains stay on hardened polling**; only candles stream.
- **SmartAPI WS** — **not wired**, and we hold a **Historical** key, not a **Market Feeds** key, so
  a *second live WS stream* as failover is likely key-gated. **Design consequence:** candle failover
  is **Neo WS (live) → SmartAPI historical repair**, not dual live WS. This is exactly the owner's
  clause #5 (historical = repair/certify), so it fits rather than compromises.
- **SmartAPI historical** — access confirmed (RELIANCE daily returned real OHLCV through today), but
  **rate-limited/bursty** (one call 403'd then succeeded) → the certifier/repairer must use
  retry + backoff. Intraday index/futures 1-min needs a real date-range test during build.

## 6 · Data SLA (the definition of "good")

| Data | SLA |
|---|---|
| Live candles | < 10 seconds |
| Option chain | < 60 seconds |
| Intraday repair | < 5 minutes |
| Historical verification | overnight |
| Certification | before next market open |

## 7 · Scope deltas from the go-live statement
- **VIX, GOLD, SILVER** are new instruments (not in today's 7) — need `instrument_master` entries +
  subscriptions. VIX = spot/index; GOLD/SILVER = MCX futures.
- **Futures candles** are a genuinely new stream (today we store only options + a `future_ref` spot
  snapshot per chain).
- **Certification** is a new component (source proven, logic new).

## 8 · Build sequence (owner-approved)

1. ✅ **Fix exception-based failover** (today) — `80ace4e`.
2. **Write this Control Plane design** — this doc.
3. **Add provenance columns** (+ retained-revision model) — additive migration, before scaled writes.
4. **Neo WebSocket live candle ingestion** — sidecar WS consumer → 1-min OHLC for spot + futures.
5. **SmartAPI intraday repair** (Phase 2) — the non-backfillable safety net.
6. **EOD certification** (Phase 3) — reconcile + stamp `certified`.
7. **Market Session health dashboard** — the "was the session captured?" surface + Phase 0 primary switch.
8. **Only then** higher-level consumers (MSC, AI Coach, Automation).

**Market Data Platform v1 = steps 1–7 complete.** No product feature above this line ships before
then, because everything else depends on a trustworthy, continuously maintained market history.

## 9 · CTO rulings on added complexity
- Capability control plane → **justified now** (small extension; the whole point).
- Provenance columns + retained revisions → **justified now** (cheap, must precede scaled writes).
- 4-phase recovery → **sequence, don't big-bang** (Phase 0/1 first, then 2, then 3).
- Market Session aggregate + completeness KPI → **justified now** (it's the correct unit of success).
- Richer lineage (`superseded_by`, `verified_by`, timestamps) → **defer**.
- SmartAPI live WS failover → **reject for now** (key-gated) — use historical repair instead.
