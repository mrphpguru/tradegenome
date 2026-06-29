# Live Candle Ingestion — target architecture (design, define before code)

> **Target (CTO, 2026-06-30):** live data is the **primary** candle source; historical is the
> **verification/repair** layer.
>
> 1. During market hours, live ticks continuously build & store **1-minute candles**; every completed
>    minute is **immediately** in `market_candles`.
> 2. **Neo is the primary live source; SmartAPI is the automatic fallback** (via the orchestration layer).
> 3. After close, **historical APIs only verify & repair** the day — never the primary source.
> 4. Historical reconciliation **certifies** the warehouse and fills outage/provider gaps.
>
> Today's model (post-close historical pull) is an accepted **temporary** state. This document is the
> target and the build contract — **to build after agreement** (two prerequisites flagged below).

## How this composes with what's built
- **Orchestration layer** (Increment 4 design) provides the **failover**: a new `LiveCandle`
  capability with priority `[kotak, smartapi]`; the live ingester asks the orchestrator for the
  current healthy live provider and switches automatically on health transitions.
- **Gap detect/repair + certification** (Sprint B + planned) become the **historical verification
  layer**: post-close, SmartAPI historical reconciles the live-built day and repairs discrepancies.
- **Checkpoints/runs/health/calendar** are reused unchanged.

## Reality #1 — Neo gives live *ticks/quotes*, not candles
Verified (KN-1): Kotak Neo provides LTP + current-day OHLC snapshot + depth + a **websocket tick
stream** — but **no minute-candle series**. So "Neo builds 1-minute candles" means **we aggregate
Neo's ticks into 1-minute OHLCV ourselves**:

```
Neo WS ticks ──► TickAggregator (per instrument, per minute: O=first, H=max, L=min, C=last, V=Σ)
                      │  on minute close (or first tick of next minute)
                      ▼
                 CandleWriter ──► market_candles (m1, source = serving live provider)
```
SmartAPI live (LTP/websocket) is the **fallback** aggregator source when Neo is down. The aggregator,
not the broker, produces the bar. (This is the live→candle writer the policy named as the unbuilt piece.)

## Reality #2 (prerequisite) — needs **one canonical bar** (decision D8)
Today `market_candles`'s unique key includes `source`, so a *live* bar (`source=kotak_live`) and a
*historical* bar (`source=smartapi_historical`) for the same `(instrument, m1, ts)` are **two rows**.
But the target says **historical verifies/repairs the live bar** — that only works if they are the
**same canonical bar** with `source` as **provenance, not identity** (decision **D8**, ratified in
principle, not yet migrated).

**Therefore the target requires the D8 migration first:** unique key →
`(instrument_id, timeframe, ts)`; `source` becomes an attribute recording the *current* owner; a
`candle_revisions`/provenance trail keeps the live value if historical later overrides it. Without
D8, live + historical produce parallel series and "verification" can't correct in place.

## Verification / reconciliation (the new role of historical)
Post-close, per instrument/day:
1. Fetch the day's candles from **SmartAPI historical** (authoritative OHLC).
2. **Reconcile** vs the live-built bars: fill minutes the live feed missed (outage), and **correct**
   bars that differ beyond a tolerance (live aggregation vs official). Record corrections (provenance).
3. **Certify** the day: mark it verified once complete + reconciled (feeds Market Data Certification).

So historical stops being ingestion and becomes the **truth/repair** layer — exactly the Zero-Data-Loss
intent: live = continuity, historical = correctness.

## Open design decisions (confirm before build)
1. **D8 migration now?** It's the prerequisite. Additive (re-key + backfill instrument_id already done),
   but consequential. Approve doing D8 before live ingestion?
2. **Bar finalization:** write a minute bar **on minute close** (clean) vs a provisional in-progress
   bar updated each tick (lower latency, more writes). Recommend **on-close** (every completed minute,
   per the target wording).
3. **Reconciliation authority:** when live and historical differ, **historical wins** (official),
   live value retained in provenance. Confirm.
4. **Tick source:** the Neo websocket runs in the Python sidecar (KN-1). Live ingestion needs the
   sidecar streaming + a Laravel-side consumer (or the sidecar posts bars). Confirm the sidecar↔Laravel
   tick path (this is the main new infra).

## Build plan (after agreement)
1. **D8 migration** — one canonical bar per `(instrument_id, timeframe, ts)`; source = provenance.
2. **Orchestration layer** (Increment 4) incl. the `LiveCandle` capability + failover.
3. **TickAggregator + live ingester** — Neo WS (sidecar) → 1-min OHLCV → `CandleWriter` on minute close;
   Neo primary, SmartAPI-live fallback via orchestration.
4. **Historical reconciliation/certification** — post-close verify + repair + certify (extends gap-repair
   to value-reconciliation).
5. **Full live-week soak** — observe Mon–Fri (opens, lunch, close, weekly/monthly expiry, reconnects,
   overnight resume, weekend) with **zero permanent loss** → declare **v1.0**.

> Recommendation: approve **D8 first** (the structural prerequisite) and the four design decisions,
> then build in the order above. The orchestration layer (already designed) slots in at step 2.
