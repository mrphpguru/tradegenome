# TradeGenome — Market Breadth Intelligence Engine (MB-1)

> **Canonical for MB-1 · Market Breadth Intelligence Engine (design complete, no code).**
> Read before adding any breadth capture, snapshot table, participation metric, breadth
> event, or breadth UI. Requirements source: `docs/task.md`. This is a **foundational
> engine**, not a dashboard — the breadth panels of the Morning Brief (`docs/trader-os/img/morningbrief.png`)
> are one *consumer* of it.
>
> **STATUS: design v0.1 — awaiting owner approval of this document before any code.**
> Open owner decisions are collected in §14. Nothing is built until this doc is signed off.

---

## 0. The one-sentence north star

> **TradeGenome does not tell traders where the market will go. MB-1 shows how healthy the
> market is *internally* — who is participating, which sectors and indices are green, and how
> that participation is *evolving through the session* — as deterministic, explainable facts.**

If this holds through implementation, MB-1 is a market-*internals* instrument, not another
"market is bullish" screen. Everything below serves it.

**The hard doctrine (enforced by the CI forbidden-vocabulary guard, same as the analytics /
MSC surfaces):**
- No bullish/bearish labels. No buy/sell advice. No predictions of direction.
- **No fabricated confidence percentages** — never a number we cannot compute from counts.
- Facts only: participation *counts*, *ratios*, *changes*, and *factual events*.
- The **Participation label is descriptive of statistics, never predictive** (Very Broad …
  Very Narrow describes how many names are moving, not what price will do next).
- **Every metric is deterministic and explainable**, and the thresholds that produce a label
  or an event are **published config, never a hidden opinion** (the same rule that keeps MSC's
  "facts only" honest: choosing *what to surface* is itself disclosed and versioned).

> **Vocabulary boundary.** "Nifty rising but breadth weakening" is a **factual divergence
> statement** (price up + advancing-count falling — both computed), *not* a prediction. Allowed.
> "Nifty will fall because breadth is weak" is a prediction. Forbidden. The guard enforces the
> line; event copy is templated from computed facts only (§8).

## 1. Purpose — the problem MB-1 solves

Price alone is misleading. NIFTY can print **+0.30%** while **45 of its 50 constituents fall**
and two heavyweights (HDFC, Reliance) hold the index up. Or NIFTY is flat while *every sector
is green*. The index is a weighted average; it hides who is actually moving.

The trader's question MB-1 answers: **"How healthy is the market internally, right now, and is
that health improving or deteriorating as the day progresses?"** — a question no candle,
option chain, or price-structure surface in TradeGenome currently answers.

MB-1 is the platform's **market-internals engine**. It is a peer to the Option Structure Engine
and the Price Structure Engine: another immutable fact stream over which strategies, the Coach,
and the Morning Brief can later reason.

## 2. The trader questions it answers (from `docs/task.md`)

1. How many NIFTY50 stocks are advancing / declining? (e.g. 38 ▲ / 12 ▼)
2. Advancing % and declining %.
3. Advance/Decline ratio.
4. How many of the ~30 tracked indices are green? (e.g. 22 up / 8 down)
5. Index breadth split — Large / Mid / Small cap, and sector breadth.
6. **Market Participation label** — Very Broad · Broad · Balanced · Weak · Very Narrow —
   purely from participation statistics (descriptive, never a call).
7. Top contributing sectors (e.g. +IT, +Bank, +Auto).
8. Weak sectors (e.g. −Metal, −Realty).
9. Top advancing stocks.
10. Top declining stocks.
11. **Market Breadth Heatmap** — a green/red grid for every NIFTY50 stock.
12. **Breadth Progression** *(the most important part)* — the evolution of advance/decline
    through the session (09:15 → 15:30), so the trader sees participation improving or weakening.
13. **Index Progression** — indices-green vs indices-red through the session.
14. **Breadth Events** — factual only ("80% of sectors turned green", "banking breadth
    collapsed", "participation became narrow", "midcaps started outperforming").
15. **Historical analytics** — today's evolution, yesterday-vs-today, last 5 days, average
    breadth by weekday, by expiry day, and around RBI / Budget / Fed events.

## 3. Architecture — five layers over an immutable snapshot stream

```
        ┌─────────────────────────────────────────────────────────────┐
        │  L5 · CONSUMPTION   BreadthAssembler → /admin/breadth (UI),   │
        │                     Morning Brief panel, future Coach/Strategy │
        ├─────────────────────────────────────────────────────────────┤
        │  L4 · ANALYTICS     cross-day: yesterday/5-day/weekday/event   │
        │  L3 · EVENTS        deterministic factual events over snapshots│
        │  L2 · TIMELINE      intraday progression (adv/decl, idx green) │
        │  L1 · BREADTH ENGINE  derive-on-read metrics from one snapshot │
        ├─────────────────────────────────────────────────────────────┤
        │  L0 · SNAPSHOT PIPELINE   capture 50 stocks + ~30 indices,     │
        │        every 5 min, immutable header + rows (the fact stream)  │
        └─────────────────────────────────────────────────────────────┘
```

**The spine is L0.** Every layer above is a *pure read* over stored snapshots — no layer
recomputes market data, and re-tuning a threshold re-derives history cleanly (derive-on-read,
exactly like PCR/greeks over the option warehouse). L0 is the only thing that touches a feed,
and it is the only thing that is **non-backfillable** (§11).

**Domain context:** `app/Domain/MarketData/Breadth/` — a new bounded context, peer to
`OptionStructure/` and `Structure/`. Sub-namespaces mirror the existing convention:
`Acquisition/` (capture), `Models/`, `DTOs/`, `Services/` (the L1–L4 engines), `Repositories/`,
`Jobs/`, `Enums/`, `Consumption/` (the assembler), `Providers/` (the quote seam).

## 4. Data Model

Global reference data (**not** user-scoped, like `option_chain_captures` / `instrument_master`).
Permanent archive; partition by month when volume demands (§12). Header + rows, everything else
derived.

### 4.1 `breadth_snapshots` — one row per capture instant (the header)
| column | type | note |
|---|---|---|
| `id` | bigint pk | |
| `captured_at` | datetime | snapshot instant (IST), aligned to the 5-min grid |
| `session_date` | date | trading date (for fast day queries) |
| `status` | string(12) | `ok` \| `partial` \| `failed` — partial = some quotes missing |
| `stocks_expected` / `stocks_received` | smallint | completeness of the constituent pull |
| `indices_expected` / `indices_received` | smallint | completeness of the index pull |
| `constituent_set_version` | string | which NIFTY50 membership list produced these rows (§4.4) |
| `index_set_version` | string | which index list |
| `source` | string(12) | `kotakneo` \| `smartapi` — provenance |
| timestamps | | |

Unique `(captured_at, source)` → idempotent re-runs. Indexes on `session_date`, `captured_at`.

### 4.2 `breadth_stock_members` — the 50 constituent rows per snapshot
| column | type | note |
|---|---|---|
| `id` | bigint pk | |
| `snapshot_id` | fk → breadth_snapshots | cascade delete |
| `symbol` | string(32) | e.g. RELIANCE |
| `sector` | string(32) | for sector rollups (from the constituent config) |
| `ltp` | decimal(16,4) | |
| `prev_close` | decimal(16,4) | for change % (previous session close) |
| `change_pct` | decimal(8,4) | **stored raw** as fetched — it *is* the observation, not a derivation |
| `state` | string(8) | `advancing` \| `declining` \| `unchanged` — derived at write from change_pct, but persisted so the heatmap/counts are a pure read |

Index `(snapshot_id, state)`, `(snapshot_id, sector)`.

> **Note on `change_pct`/`state`:** these are *observations at the instant of capture*, not
> analytics — so they live on the immutable row (like `ce_oi` on a strike). Everything built
> *from* them (counts, %, ratio, participation label) is derive-on-read and never stored on the
> snapshot.

### 4.3 `breadth_index_members` — the ~30 index rows per snapshot
Same shape as 4.2, minus `sector`, plus `category` (`broad` \| `sector` \| `cap`) and
`cap_tier` (`large` \| `mid` \| `small` \| null) so L1 can split "how many *sector* indices are
green" from "how many *cap* indices are green".

### 4.4 Constituent & index configuration (versioned) — `config/marketdata.php` → `breadth`
NIFTY50 membership **changes on rebalance**; sector maps change. So the constituent list and
the index list are **versioned config**, and the version is stamped on every snapshot (4.1).
A rebalance = bump `constituent_set_version`; historical snapshots keep their old version, so a
mid-series membership change never silently corrupts a progression. Shape:

```
'breadth' => [
  'enabled'  => env('BREADTH_CAPTURE_ENABLED', false),
  'cadence_minutes' => 5,                       // lockstep with the completeness scorer
  'constituent_set_version' => 'nifty50-2026-07.0',
  'index_set_version'       => 'idx-2026-07.0',
  'constituents' => [ ['symbol'=>'RELIANCE','sector'=>'Energy'], ... 50 rows ... ],
  'indices'      => [ ['symbol'=>'NIFTY 50','category'=>'broad','cap_tier'=>'large'], ... ~30 ... ],
  'participation' => [ 'version' => 'part-2026-07.0', /* thresholds, §6 */ ],
],
```

### 4.5 `breadth_events` — immutable factual events (L3)
`id`, `session_date`, `detected_at`, `type` (enum), `payload` (json — the computed facts that
fired it), `from_snapshot_id` / `to_snapshot_id` (the transition it describes), `rules_version`.
Append-only; re-derivable by replaying the rules over the snapshot stream at a given
`rules_version`.

### 4.6 `breadth_daily_aggregates` — derived cross-day cache (L4, rebuildable)
A **materialized read-model**, not a source of truth: one row per `session_date` with EOD +
session-shape summaries (open/high/low/close of advancing-count, min/max participation,
event counts, etc.) so multi-day / weekday / around-event analytics don't re-scan every raw
row. **Rebuildable from snapshots**, carries `aggregate_version`. *(This is the one concession
to `task.md`'s "aggregation tables" — see the CTO ruling in §14-D5.)*

## 5. Snapshot Pipeline (L0) — the data gate

**This is the make-or-break.** No layer above is real until L0 captures continuously.

- **Instrument set:** ~50 NIFTY50 constituents + ~30 indices = **~80 symbols per snapshot**
  (from §4.4 config).
- **Cadence:** every **5 min** during the NSE session (09:15–15:30 IST), via the existing
  scheduler (`*/5` weekday, session-gated by `Services\MarketSession`), same rhythm as the
  option-chain capture.
- **Provider seam:** `BreadthQuoteProvider` interface with a **batch quote** method
  (`quote(array $symbols): NormalizedQuote[]`), implemented over the existing broker feed
  (`config('brokerfeed.default')` → Kotak Neo sidecar or SmartAPI). Chunked like the option
  capture (`chunk_size`). **Index/stock quotes are far lighter than option chains** — one batch
  call for 80 symbols vs hundreds of strikes — so this is materially less failure-prone than the
  chain capture that times out today.
- **Job & command:** `breadth:snapshot` (scheduled) + `BreadthSnapshotJob`. Writes one
  `breadth_snapshots` header + 50 + ~30 rows in a transaction. Missing quotes → `status=partial`
  with `*_received` counts, never a fabricated row.
- **Reliability:** reuse the `capture:watchdog` pattern — alert when an open NSE session goes
  stale on breadth capture (intraday breadth is non-backfillable, §11). Cold-start guard so a
  late scheduler doesn't silently lose the morning (the known ~14:30 cold-start risk).
- **Idempotent & deterministic:** re-running a slot upserts the same `(captured_at, source)`.

## 6. Breadth Engine (L1) — one snapshot → the current picture (derive-on-read)

Pure functions over one `breadth_snapshots` row + its members. Nothing stored. DTO:
`BreadthReading`.

- **Advance/Decline:** counts, advancing %, declining %, A/D ratio (guard divide-by-zero:
  report `∞`/`—` honestly, never a fabricated number).
- **Index breadth:** indices green vs red; split by `category` (broad/sector/cap) and `cap_tier`.
- **Sector breadth:** per-sector advancing share + the sector index's own change_pct → **top
  contributing** and **weak** sectors (ranked by computed change, descriptive).
- **Top advancing / declining stocks:** ordered by `change_pct`.
- **Heatmap:** the 50 `state` values as a grid — literally the stored rows.
- **Participation label (descriptive, versioned):** a deterministic map from participation
  statistics (advancing %, indices-green %, sector-green %) to one of Very Broad · Broad ·
  Balanced · Weak · Very Narrow, using the published `participation` thresholds (§4.4). Same
  discipline as MSC bands: **thresholds are config, versioned, and calibrated-before-trusted** —
  shipped as descriptive starting bands, tuned against real captured sessions. The label is a
  *summary of how many names are moving*, explicitly not a forecast.

Every field on `BreadthReading` traces to counts a human can re-verify — "no hidden
calculations" (task.md).

## 7. Timeline Engine (L2) — progression through the session

The **most important part** per `task.md`. Reads *all* of today's snapshots (or any date's) and
produces two ordered series for the session:

- **Breadth progression:** advancing / declining counts at each 5-min slot (09:15 … 15:30).
- **Index progression:** indices-green / indices-red at each slot.

DTO: `BreadthTimeline` (array of `{ at, advancing, declining, indices_green, indices_red,
participation_label }`). The UI plots checkpoints (09:15, 09:45, 10:30, 11:30, 13:00, 14:30,
15:20 as in the spec) but the store keeps every 5-min point. **Rendered as server-side SVG**
(Livewire-safe, no JS-charting dependency — same pattern as the OI history charts). Missing
slots render as gaps, never interpolated (honest about capture holes).

## 8. Event Engine (L3) — factual events only

Deterministic rules over consecutive snapshots. Each rule is a pure predicate producing a
templated **factual** sentence from computed values; a `rules_version` stamps the set so events
re-derive. Starter rules (all count-based, all past-tense factual):

| Event type | Fires when (computed) |
|---|---|
| `sectors_broadly_green` | sector-green % crossed above 80% |
| `sectors_broadly_red` | sector-green % crossed below 20% |
| `banking_breadth_collapsed` | the Bank/PSU-Bank sector indices flipped green→red within N slots |
| `participation_narrowed` | participation label stepped down (e.g. Broad → Weak) |
| `participation_broadened` | participation label stepped up |
| `midcaps_outperforming` | Midcap index change_pct exceeded NIFTY50 by a threshold, sustained |
| `price_up_breadth_down` | NIFTY change_pct rose while advancing-count fell over N slots (factual divergence) |

Rules live in a registry (code-as-config, like the Archetype Registry) so adding one is one
entry + one threshold. **No rule may output a direction or recommendation** — a unit test
asserts every template passes the forbidden-vocabulary guard.

## 9. Analytics (L4) — cross-day, historical

Reads the snapshot stream + `breadth_daily_aggregates`. All derive-on-read / rebuildable:

- **Today's evolution** (= L2 for today).
- **Yesterday vs today** — two timelines side by side.
- **Last 5 days** — session shapes overlaid.
- **Average breadth by weekday** — is Monday structurally narrower than Thursday?
- **Average breadth by expiry day** — expiry-day participation profile.
- **Breadth around events** — RBI policy / Budget / Fed, via an **events calendar** (config or
  a small `market_events` table; the calendar is an input, not derived).

> **Honesty gate (non-backfillable, §11):** near-term only *today's evolution* and *yesterday
> vs today* have data. *Last-5-days / weekday / around-event* views populate **as snapshots
> accrue forward** — the UI shows an explicit "N sessions captured so far, need M" state, never
> a fabricated average from a thin sample (same discipline as the analytics layer's
> insufficient-sample copy).

## 10. UI Layers (L5)

- **Dedicated surface `/admin/breadth`** — the full engine: A/D header, index-green tally,
  participation label, sector breadth bars, top gainers/losers, the 50-stock heatmap, and the
  two progression charts. Desktop-first (like the OI terminal), then a stacked mobile layout
  (responsive Tailwind, single-column; the heatmap wraps).
- **Morning Brief panel** — a compact `BreadthAssembler` read used as the "Market Breadth &
  Depth" section of the Morning Brief. The Morning Brief itself is a *separate* assembler
  (future) stitching MB-1 + LiveStrategyEvaluator + option chain + price structure + journal;
  MB-1 only owns its own panel + page.
- Charts: **server-rendered SVG**, single Livewire root element per component, `overflow-x:auto`
  on wide content. No new JS chart dependency.

## 11. Failure Modes

- **Non-backfillable intraday history.** Snapshots start the day L0 goes live — every
  un-captured session is permanently gone (like execution stamping / intraday OI). This is why
  L0 ships first and why the watchdog matters. *Historical analytics is earned forward.*
- **Partial snapshot** (feed returns 60/80 symbols): stored `status=partial` with received
  counts; L1 computes over what's present and the UI flags "partial (60/80)"— never silently
  treats missing as declining.
- **Provider outage / stale feed:** a gap slot (no row), surfaced by the watchdog and rendered
  as a gap in the timeline. No interpolation.
- **Constituent rebalance mid-history:** version bump (§4.4); a progression that spans a
  rebalance is annotated, not silently mixed.
- **Holiday / half-day / special session:** session-aware via `MarketSession`; expected-slot
  count derives from the session window (avoids the known "abnormal day scores false-low"
  completeness bug — the scorer must consult the session calendar).
- **Divide-by-zero / empty open:** A/D ratio and % report honest sentinels (`—`, `∞`), never a
  made-up value.

## 12. Scalability

- Volume: ~80 rows × ~75 slots/session ≈ **6k rows/day**, ~1.5M/year. Trivial for MySQL with the
  month-partition plan already used for `option_chain_*`.
- Read cost: L1/L2 are single-day scans (indexed by `session_date`); L4 cross-day reads hit
  `breadth_daily_aggregates` (one row/day) not raw snapshots.
- Capture cost: one batched quote call per 5-min slot — negligible next to the option-chain
  pull already running.
- Caching: none in dev (derive-on-read, consistent with the platform); the daily-aggregate table
  *is* the cross-day cache. Redis later if a read is proven hot.

## 13. Future Roadmap

- **MB-1 (this doc):** capture → engine → timeline → events → analytics → UI. Ships as a
  standalone engine + `/admin/breadth`.
- **MB-2 · Morning Brief assembly:** wire MB-1's panel into the Morning Brief shell beside the
  existing engines.
- **MB-3 · Breadth in strategies:** expose breadth facts to the cross-engine strategy layer
  (a `Breadth.*` condition namespace) so a strategy can gate on "participation ≥ Broad" — the
  same federation seam Option/Price use.
- **MB-4 · Broader universe:** Midcap/Smallcap *constituent* breadth (hundreds of stocks) once
  the 50-stock pipeline is proven and the feed cost is understood.
- **MB-5 · AI narration:** rule-based factual summary first; LLM narration only if it stays
  inside the doctrine (descriptive, no calls) — consistent with the rest of TradeGenome.

## 14. Open owner decisions (resolve before / within build) — CTO recommendations

- **D1 · Data source.** *Recommend:* reuse `config('brokerfeed.default')` via the batch-quote
  seam — Kotak sidecar primary, SmartAPI fallback (same chain as capture). No new vendor.
- **D2 · Cadence.** *Recommend:* **5 min** (lockstep with existing capture + completeness scorer).
  1-min is deferrable (MB-4) — 5-min matches the spec's progression checkpoints and quadruples
  the data runway before any storage concern. **Justified-now: 5 min; defer 1-min.**
- **D3 · Universe.** *Recommend:* NIFTY50 constituents (stock breadth + heatmap) + ~30 indices
  (index breadth). Midcap/Smallcap at **index level only** for v1; their constituents = MB-4.
  **Reject (for v1): 500-stock breadth** — 10× the feed cost for marginal value over index-level.
- **D4 · Sequencing.** *Recommend:* build **MB-1 standalone first** (own page, own engine), then
  assemble into the Morning Brief (MB-2). De-risks the data gate before UI polish.
- **D5 · Aggregation tables.** *Recommend:* raw snapshots are the immutable source; add **one**
  derived `breadth_daily_aggregates` cache for cross-day analytics performance (rebuildable,
  versioned). **Justified-now** for L4; **reject** storing any *intraday* derived metric (stays
  derive-on-read, per platform discipline).
- **D6 · Events calendar** (RBI/Budget/Fed for §9). *Recommend:* small config-seeded
  `market_events` table; **defer** to the Analytics phase (not needed for capture/engine).

---

## Build order (phases — each gated on the prior)

0. **This architecture doc** — owner approval. *(current step)*
1. **L0 Snapshot pipeline** — config, tables, `BreadthQuoteProvider`, `breadth:snapshot` job,
   watchdog. *The clock starts here (non-backfillable).* Validate continuous capture on a real
   session before proceeding.
2. **L1 Breadth Engine** — `BreadthReading` + participation label (starter thresholds).
3. **L2 Timeline Engine** — progression series + SVG charts.
4. **L3 Event Engine** — factual event registry + guard test.
5. **L4 Analytics** — daily aggregate + cross-day views + events calendar.
6. **L5 UI** — `/admin/breadth` desktop + mobile; then MB-2 Morning Brief panel.

No code begins until §14 decisions are confirmed and this document is approved.
