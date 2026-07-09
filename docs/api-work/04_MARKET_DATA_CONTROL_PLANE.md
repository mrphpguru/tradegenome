# 04 · Market Data Control Plane — **FROZEN · Market Data v1 architecture**

> **Status:** FROZEN 2026-07-06 as the Market Data v1 architecture. Step 1 of the build sequence —
> exception-safe provider failover — is **shipped** (`80ace4e`). Everything else here is the
> approved plan, to be executed **exactly in the §9 sequence**.
>
> **Governance rule (owner, 2026-07-06):** *No new architecture documents until Market Data
> Platform v1 is complete.* Refinements land as edits to this doc; the team builds, it does not
> redesign.
>
> **DESIGN PERMANENTLY FROZEN 2026-07-06** (after the delivery-guarantee + operational-authority
> refinements in §5B). **No more architecture discussions.** Every sprint from here delivers an
> executable capability validated against real market data. Next: Step 4 · Neo WS → Canonical Candle
> ingestion, starting with the WS field-discovery spike (§5B).
>
> **Supersedes the framing of:** "provider registry" / ad-hoc sync jobs. Unifies
> `LIVE_CANDLE_INGESTION.md`, `ORCHESTRATION_LAYER.md`, `ZERO_DATA_LOSS_SPRINT.md`,
> `PROVIDER_EXPANSION.md` under one control plane. Read `01_DATA_SYNC_ARCHITECTURE.md`
> (two-store model) and `MARKET_DATA_POLICY.md` (per-asset policy) first; this is the reliability
> + provenance layer above them.

## 0 · Why this exists

Everything in TradeGenome — Market Structure Coach, backtests, Strategy Check, MFE/MAE, the future
AI Coach — depends on **one trustworthy, continuously maintained market history**. Today we do not
have that: on 2026-07-06 a timezone bug silently dropped ~5h of captures, and a Neo timeout threw
past the failover loop leaving a permanent minute-gap. Both are fixed, but they set the bar:

> **The go-live bar:** During market hours, every minute TradeGenome automatically stores
> spot/index candles, front-month futures candles, and full option-chain snapshots — using **any
> capable provider** with **automatic failover** — and historical APIs are used only to **verify,
> repair, and certify** stored data, never as the primary way of creating market history.

Three non-negotiables: **one canonical market history · zero permanent data loss · no dependence on
any single broker or vendor.**

## 1 · Core principle — capabilities, not brokers

The warehouse depends on **capabilities**; providers are interchangeable suppliers of them. This is
the **Market Data Control Plane** — not a passive registry. It governs:

**priority · health · capability · failover · repair · certification · provenance.**

```
Capability            Providers (ordered, config)      SLA
────────────────────  ───────────────────────────────  ──────────────
stream_candles        [neo_ws, …]                       live  < 10s
poll_chain            [neo_rest, smartapi_rest, …]      chain < 60s
historical_repair     [smartapi_hist, …]                repair < 5 min (intraday) / overnight
certify_source        [bhavcopy_nse, bhavcopy_bse,      before next open
                       smartapi_hist, …]
```

- A `CaptureOrchestrator` selects sources **by capability + configured priority**, never by name.
  Neo is "whoever currently holds `stream_candles`+`poll_chain` at priority 1."
- The capability→ordered-providers map is **config**. Demoting Neo or adding Dhan/TwelveData is a
  config edit, not a code change. This is how "no single-vendor dependence" is enforced.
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

### Success KPI = market completeness, not command success

`market:sync → SUCCESS` is the **wrong** KPI. The right KPI is per-session, per-data-type:

| Metric | Meaning |
|---|---|
| Expected minutes | (Expected Data Matrix, §3) × session length × cadence × instruments |
| Collected minutes | actually stored live |
| Verified minutes | corroborated by a second source |
| Repaired minutes | recovered intraday/EOD |
| Missing minutes | still absent (must reach 0) |
| Certification % | share stamped `certified` |
| Confidence | derived roll-up |

The product cares about **market completeness**, not whether a command exited 0.

## 3 · Expected Data Matrix — the source of truth for completeness

Completeness can only be measured against what *should* exist. The **Expected Data Matrix** defines,
per **market type × data artifact**, whether the artifact is **Mandatory (M)**, **Optional (O)**, or
**Unsupported (—)**. It is the single input to "Expected minutes" in §2, and it is what stops the
scorer from false-lowing on artifacts that don't exist (e.g. a spot candle for an MCX commodity).
It operationalizes `MARKET_DATA_POLICY.md` (governing) for the completeness engine.

| Market type | Spot/index candle | Front-month futures candle | Option chain snapshot |
|---|:--:|:--:|:--:|
| **NSE/BSE Index** (NIFTY, BANKNIFTY, FINNIFTY, MIDCPNIFTY, SENSEX) | **M** | **M** | **M** (MSC underlyings) |
| **Volatility index** (India VIX) | **M** | — | — |
| **MCX Commodity** (CRUDEOIL, NATURALGAS, GOLD, SILVER) | — *(no spot)* | **M** | **O** (M if MSC-traded) |
| **Equity / cash** (deferred) | O | O | O |
| **Global / Forex / Crypto** (vendor-gated, deferred) | — | — | — |

Rules that fall out (consistent with `MARKET_DATA_POLICY.md`):
- **Mandatory** cells define Expected minutes and drive alerts/SLA. A missing Mandatory artifact is
  a completeness failure.
- **Optional** cells are stored if the instrument is onboarded but never count against completeness.
- **Unsupported** cells are never expected — commodity spot, VIX options, etc. — so they cannot
  false-low a session. (Closes [[project_capture_completeness_gap]] at the definition level.)
- Options are **live-capture-only** (no history anywhere); commodities have **no spot** (front-month
  future is the mandatory price series); indices are **spot-mandatory**.
- The matrix is **config-as-data** on market type, so onboarding VIX / GOLD / SILVER / a new equity
  is a matrix + watch-set entry, not code.

## 4 · Recovery in four phases (a data *lifecycle*)

Data moves **live → repaired → certified**, confidence rising at each step.

### Phase 0 · Availability (before the open)
The market must **never open on an unhealthy primary.**

```
08:45  Neo login → healthy?  ──YES──► capture ready (primary = neo)
                     └──NO──► next stream_candles/poll_chain provider ready?
                                ──YES──► switch primary, alert
                                └──NO──► page: no capable primary
```

`feed:ensure` (08:50) only *warms* sessions — it does **not** switch primary when Neo is unhealthy.
Phase 0 adds that decision + a hard alert.

### Phase 1 · Immediate resilience (seconds — live) — *step 1 shipped*
- **Poll:** per-call timeout budget + **exception-safe failover** (✅ done) + retry-once.
- **Stream:** WS auto-reconnect w/ backoff + heartbeat/stale detection; on primary WS failure, fail
  over to the next `stream_candles` provider (subject to §6 key-scope reality).
- Guarantee: a source dying is invisible within seconds; **never a gap because one provider threw.**

### Phase 2 · Intraday repair (minutes — session still open)
A reconciler runs every few minutes *during the session*, detects missing Mandatory minutes (§3),
and refills them via the **`historical_repair` capability** (prioritized providers, §1) — never a
hard-coded vendor. Critical because **intraday OI / chain is non-backfillable from EOD bhavcopy** —
it must be recovered before close. Upgrades today's watchdog from *alert* to *alert + auto-repair*.
Repaired minutes are stamped `capture_method=intraday_repair`, `verification_status=repaired`.

### Phase 3 · EOD certification (overnight)
After close, reconcile every canonical minute against the **`certify_source` capability** (bhavcopy
for NSE/BSE, historical candles, prioritized), correct discrepancies, and stamp `certified` + a new
revision. Produces the single, auditable canonical history. Target: **certified before the next
market open.**

## 5 · Provenance + revision history (on every canonical record)

Every canonical candle and option-chain snapshot carries a **provenance envelope** — the warehouse
records not just data but its **confidence and lifecycle**. Additive columns on `market_candles` and
`option_chain_captures` / `_strikes`:

| Field | Values | Purpose |
|---|---|---|
| `source` | neo · smartapi · bhavcopy · … | who produced the current value (provenance, **not identity** — see §5A) |
| `capture_method` | ws_stream · rest_poll · intraday_repair · eod_backfill · historical_certify | *how* obtained |
| `lifecycle_state` | creating · live · verified · certified · locked | the candle's confidence/lifecycle state (§5A) — **subsumes** the earlier `verification_status` + `certification_status` |
| `revision` | int | increments on each in-place correction |

**Revision as a foundation only (Flag B).** `revision` is an in-row counter now; it is **not** in any
unique key (that would break the §5A invariant). Full retained history — keeping rev 1 after rev 2 —
requires a **separate history table** and is deferred until corrections actually occur (Steps 5–6).
Provenance columns go in **before** live capture writes at scale.

## 5A · Canonical Candle Identity, Lifecycle & Merge — **CANDLES ONLY**

Approved 2026-07-06 after a four-part design review. **Scope is candles only** — option chains keep
their current identity (different lifecycle: timestamped observations; EOD bhavcopy is arguably a
distinct observation, not a competing value). Chains get their own justification later, if ever.

### Decision
`source` (provider) **leaves the canonical candle identity and becomes provenance.** The warehouse
holds **one canonical candle per (instrument, timeframe, timestamp)**, not parallel per-provider
series. Justification: the "verify/repair in place" model is *impossible* while source is in identity
(historical can only insert a parallel row); and it is **zero-risk today** — verified 0 cross-source
collisions, single source per table (candles 100% `smartapi_historical`, 470 rows).

### The invariant (structurally enforced)
`UNIQUE (instrument, granularity, contract_expiry, ts)` on `market_candles` — `source` **removed**,
`contract_expiry` **kept** (separates NIFTY spot `''` from front future `'front'`). `revision` and
`lifecycle_state` are **attributes, never in the key**. This makes a second canonical candle for the
same identity a **duplicate-key error at the storage layer** — no app code can bypass it. When
`instrument_id` is later backfilled NOT-NULL the key tightens to `(instrument_id, granularity, ts)`
with the identical guarantee.

### Dataset abstraction — Option A (minimal)
Remove `source` from `DatasetId` → `(kind, instrument, granularity)`; demote source to a provenance
facet on `DatasetDescriptor`/`DatasetSeries`. **Do not** evolve `DatasetId` to `instrument_id` now —
the canonical instrument_id abstraction already lives at `MarketDataRepository`, and `instrument_id`
is 100% null (would drag in a separate backfill + duplicate the Repository). `coverage/has` go
source-agnostic; catalog `health` recomputes from canonical freshness, not per-source.

### Source-confidence hierarchy (historical ≠ exchange-certified)
| Grade | Earned by | Certifies? |
|---|---|---|
| **G5 · Exchange-certified** | reconciled vs official exchange EOD (bhavcopy/settlement) | **only G5** |
| **G4 · Cross-verified** | two independent sources agree within tolerance | no |
| **G3 · Trusted-historical** | SmartAPI historical alone (vendor, exchange-derived) | no |
| **G2 · Live-primary** | Neo `ws_stream`, minute-closed | no |
| **G1 · Provisional** | intraday-repair / failover fill | no |

SmartAPI historical is **G3** — trusted, *not* authoritative. It corroborates (→ G4) or fills, but
**certification is reserved for the exchange-official source**.

### Candle lifecycle (the merge runs inside this state machine — forward-only)
```
Creating ─(minute closes)─► Live ─(2nd source agrees)─► Verified ─┐
                             │                                     ├─(exchange EOD)─► Certified ─(finalize)─► Locked
                             └───────────(exchange EOD)────────────┘
```
| State | Write policy |
|---|---|
| **creating** | freely mutable by the live aggregator (tick-by-tick H/L/C/V) |
| **live** | field-merge rules apply; G3/G4 may correct |
| **verified** | mutable only by a correcting authoritative source or certification |
| **certified** | **immutable** to live/historical writes; `revision++` on correction |
| **locked** | **sealed** — rejects all writes (admin correction = new revision) |

### Field-by-field merge (applies only in creating/live/verified)
| Field | Rule |
|---|---|
| open | authoritative replaces; else first non-null |
| high | **max** across live sources pre-cert; **replace** with authoritative on certify |
| low | **min** pre-cert; replace on certify |
| close | authoritative replaces; else last non-null |
| volume | **max** pre-cert; authoritative replaces on certify |
| oi | **never overwrite present OI with null**; authoritative OI replaces |

`widen` (max-high/min-low/max-volume) is a **pre-certification** heuristic only — never widen against
exchange truth. Implemented as one atomic `INSERT … ON DUPLICATE KEY UPDATE` gated on
`incoming_grade ≥ current` + state mutability → idempotent, arrival-order-independent, race-safe.

### Sequencing
**Step 2.5 · Canonical Candle Identity migration** (this) → **then Step 3 · Provenance columns**
(now trivially correct, since source is already provenance and `lifecycle_state` replaces the two
status columns).

## 5B · Live Candle Ingestion (Step 4) — delivery guarantees & operational authority

**DESIGN PERMANENTLY FROZEN 2026-07-06.** No further architecture discussion — from here every sprint
delivers executable capability validated against real market data. Neo WS → 1-min OHLC → canonical
warehouse; SmartAPI repairs gaps + certifies history.

### Seam & delivery — producer→ACK transactional outbox (not polling)
Sidecar (owns the Neo session/WS) buffers ticks + aggregates 1-min OHLC. On minute close it commits the
bar to a **durable SQLite outbox** (status=pending), then **POSTs to Laravel**, which does the canonical
upsert in a txn and returns an **ACK**; the sidecar drops the row only on ACK (retry w/ backoff). Chosen
over polling: delivery is *confirmed*, retention is ACK-tied, latency meets the <10s SLA.

### Two-layer durability
- **Tick WAL** (sidecar) — every raw tick appended (group-commit fsync ~200ms) **before** aggregation →
  a sidecar crash loses no *received* tick; restart replays the WAL to rebuild the in-flight minute and
  re-seeds price from Neo **SNAPSHOT**. **Neo cannot replay missed ticks** (verified: SNAPSHOT + channel
  resume only, no sequence/gap-fill) — so *disconnect* gaps are recovered at candle level by Repair+Cert.
- **Outbox** (sidecar) — closed bars durable until ACKed. WAL protects the aggregating minute; outbox
  protects delivery of closed minutes.

### Exactly-once = at-least-once + idempotent-by-identity
Idempotency key **is** the canonical identity `(instrument, granularity, ts)` (why Step 2.5 came first).
At-least-once delivery + upsert on the UNIQUE canonical key ⇒ a redelivery is a deterministic no-op,
never a duplicate. Crash matrix: sidecar dies pre-send → replay outbox; ACK lost → retry → one row;
Laravel dies mid-write → txn rollback → retry → committed once; any dup send → invariant absorbs it.

### Three provider capabilities (kept separate)
- **Live Source** `[neo_ws]` — streams ticks. *SmartAPI live failover needs a Market-Feeds key we do
  NOT hold* → today Neo is the only qualified live provider; the slot is provider-agnostic (config).
- **Historical Repair** `[smartapi_historical]` — fills missing/suspect minutes intraday (G3).
- **Certification** `[bhavcopy_nse/bse, smartapi_historical]` — reconciles vs exchange-official EOD (G5).

### Connection Manager (transport-layer resilience, seconds — not minutes)
States: **CONNECTING · CONNECTED · DEGRADED · REPAIR_MODE · STOPPED** (published so every component knows
the operational truth). On Neo disconnect → immediate reconnect/backoff; promote an entitled live
provider if any; else **REPAIR_MODE** (live suspended, Repair fills, system *knows* it's not live).
STOPPED = intentional (market closed/operator), not a failure. This owns Phase-1 immediate resilience;
the Validator is the safety net that guarantees any residual gap is still caught.

### Data Integrity Validator (missing · corrupted · out-of-session)
- **Missing** — expected minute (Expected Data Matrix × Session Manager) has no candle.
- **Corrupted** — OHLC invariants (`low ≤ o,c ≤ high`, all `>0`), per-instrument jump-band, non-negative
  vol/OI, frozen-feed, exactly-one-per-minute (invariant asserts).
- **Session validation** — reject any candle/tick whose exchange-ts falls outside a legitimate session
  (holiday/weekend/pre-PREOPEN/post-CLOSE/outside HALFDAY·MUHURAT) **before** the canonical write.
- Findings raise integrity events → route to Historical Repair; Certification finalizes. Integrity is an
  **orthogonal dimension**, not a lifecycle state (the FSM stays a clean confidence progression).

### Market Session Manager — the single operational authority
One calendar-backed authority answers per exchange/segment + instant:
**`PREOPEN · OPEN · CLOSED · HOLIDAY · HALFDAY · MUHURAT`** (reads the Trading Calendar for holidays,
half-days, Muhurat; per-segment windows — NSE/BSE ≠ MCX). **Every component asks it** (capture scheduler,
Connection Manager, Validator, Gap Detector, Completeness scorer) instead of encoding its own hours.
This **retires the 2026-07-06 scattered-`between()` bug class** — session truth is defined once.

### Implementation task #1 — WS field-discovery spike
Neo tick field names (ltp / cumulative-volume / OI keys) are unverified against a live tick (same as the
REST normalizer's empty-account situation). First task: subscribe ~20 spot+futures tokens, dump raw
frames, confirm keys, *then* wire the aggregator. Everything downstream of the aggregator is specified.

### Build status
- **OFFLINE STEP 4 = CLOSED** (2026-07-06). The offline foundation is built + tested: OHLC aggregator ·
  Tick WAL · durable outbox · restart replay (sidecar) · Data Integrity Validator · producer→ACK ingest
  endpoint (Laravel) · systemd units. This is **not** "Step 4 complete."
- **Step 4 = PASS** requires **operational validation**: WS discovery spike → normalizer + WS consumer →
  pipeline glue → systemd install → **one full live-session soak** (KPI scorecard). Destructive chaos
  deferred to a 2nd Neo account (TD-12). The project now transitions from **construction → operational
  validation** — no further offline components.

## 6 · Known provider-scope reality (from the 2026-07-06 probes)

- **Neo WS** — SDK ships `NeoWebSocket`/`HSWebSocketLib`; `subscribe(tokens, isIndex, isDepth)`
  covers **spot (index) + futures**. Confirmed; needs sidecar wiring. ~20 scrips for all spot+futures
  — well under the 200-scrip cap. Chains (100s of strikes ×7) exceed it, so **chains stay polled**;
  only candles stream.
- **SmartAPI WS** — **not wired**, and we hold a **Historical** key, not a **Market Feeds** key, so a
  second live WS stream as failover is key-gated. **Consequence:** candle failover is Neo WS (live) →
  **`historical_repair` capability** (currently SmartAPI historical), not dual live WS — which is
  exactly the owner's clause #5. Note this is a *capability*, so a future market-feeds key or a new
  vendor slots in by config without changing the design.
- **SmartAPI historical** — access confirmed (RELIANCE daily returned real OHLCV through today) but
  **rate-limited/bursty** (one call 403'd then succeeded) → `historical_repair` / `certify_source`
  providers must use retry + backoff. Intraday index/futures 1-min needs a real date-range test in build.

## 7 · Data SLA (the definition of "good")

| Data | SLA |
|---|---|
| Live candles | < 10 seconds |
| Option chain | < 60 seconds |
| Intraday repair | < 5 minutes |
| Historical verification | overnight |
| Certification | before next market open |

## 8 · Scope deltas from the go-live statement
- **VIX, GOLD, SILVER** are new instruments (not in today's 7) — `instrument_master` + matrix (§3) +
  subscriptions. VIX = spot/index; GOLD/SILVER = MCX futures.
- **Futures candles** are a genuinely new stream (today we store only options + a `future_ref` spot
  snapshot per chain).
- **Certification** is a new component (source proven, logic new).

## 9 · Build sequence (owner-approved — execute exactly, do not redesign)

1. ✅ **Fix exception-based failover** (today) — `80ace4e`.
2. ✅ **Freeze this Control Plane design** — this doc.
3. **Add provenance columns** (+ retained-revision model) — additive migration, before scaled writes.
4. **Neo WebSocket live candle ingestion** — sidecar WS consumer → 1-min OHLC for spot + futures.
5. **SmartAPI-backed intraday repair** (Phase 2) via `historical_repair` — the non-backfillable safety net.
6. **EOD certification** (Phase 3) via `certify_source`.
7. **Market Session health dashboard** — the "was the session captured?" surface + Phase 0 primary switch.
8. **Only then** higher-level consumers (MSC, AI Coach, Automation).

**Market Data Platform v1 = steps 1–7 complete.** No product feature above this line ships before
then, and **no new architecture document is written before then** — everything else in TradeGenome
depends on a trustworthy, continuously maintained market history.

## 10 · CTO rulings on added complexity
- Capability control plane (incl. `historical_repair` / `certify_source` as capabilities) → **justified now**.
- Expected Data Matrix as completeness source of truth → **justified now** (defines "expected"; kills false-lows).
- Provenance columns + retained revisions → **justified now** (cheap, must precede scaled writes).
- 4-phase recovery → **sequence, don't big-bang** (Phase 0/1 first, then 2, then 3).
- Market Session aggregate + completeness KPI → **justified now** (correct unit of success).
- Richer lineage (`superseded_by`, `verified_by`, timestamps) → **defer**.
- SmartAPI live WS failover → **reject for now** (key-gated) — use `historical_repair` instead.
