# Replay Foundation — Market Time as a First-Class Concept

> **Status:** design, no code. Audit completed 2026-08-16 against production
> (`157.90.244.59`, branch `prod-live-2026-08-05`, HEAD `cad0c9ec` + 96 uncommitted files).
> Supersedes nothing. Read `docs/api-work/13_DATA_COLLECTION_AND_STORAGE.md` first for the
> canonical-store contract this builds on.

---

## 1 · What already exists (and is good)

The audit found the hard half of this problem **already solved**.

`app/Domain/MarketData/PointInTime/PointInTimeMarketData.php` is a complete, correct,
provider-neutral point-in-time reader. It enforces the contract:

```
bars           ts_utc      <= asOf
quotes         ts_utc      <= asOf
option chains  captured_at <= asOf
identities     not expired at asOf
```

It clamps rather than validates (a caller asking for the future gets less, never an exception),
it re-filters after the gateway read rather than delegating its own guarantee, it reads canonical
stores only, and it is honest about the one thing it cannot do — see §6.

It has **12 tests** covering exactly the acceptance criteria this project needs: future bars
invisible, future captures invisible, expired contracts excluded, every leg of a structure priced
from one instant, stale board refused, determinism, and restatement counting.

**This is the foundation. It does not need to be rebuilt, wrapped, or replaced.**

---

## 2 · The actual gap

`PointInTimeMarketData` takes `asOf` as an **explicit parameter on every method**. That is the
right design — but it means the instant has to come from somewhere, and today there is nowhere
for it to come from.

| Question | Today |
|---|---|
| What object owns "what instant are we simulating"? | **None** |
| How does that instant survive an HTTP request? | **It cannot** |
| How does it survive a Livewire POST? | **It cannot** |
| Who consumes `PointInTimeMarketData`? | **Nobody** (only its own test) |

`MarketContext` is *not* that object. It is a per-request page DTO for Market Detail — instrument,
expiry, tradeDate, pinned captureId, timeframe. It happens to carry an `asOf`, and
`MarketContextResolver::resolve()` happens to accept one, but:

- **no caller anywhere passes an `asOf`** — the historical parameter is dead capability;
- the resolver is bound `scoped`, so its memo dies at the end of the request;
- `MarketContext` has no id, no mode, and nothing persists it;
- when `asOf` is absent it **silently falls back to `CarbonImmutable::now()`**
  (`MarketContextResolver.php:38`), which is exactly the wall-clock fallback the doctrine forbids.

So the gap is narrow and specific: **there is no cursor.** Not a missing engine — a missing
value object plus the plumbing to carry it.

---

## 3 · The design

```
        MarketCursor  (id, asOf UTC, mode)          ← the ONE global cursor
               │
        MarketCursorStore                           ← carries it across request boundaries
               │
        PointInTimeMarketData(asOf: $cursor->asOf)  ← already built, unchanged
               │
        canonical stores                            ← already built, unchanged
```

Three new classes. No new tables for market data. No replay data model. No copies.

### 3.1 `MarketCursor` — the value object

```php
final readonly class MarketCursor
{
    public function __construct(
        public string $id,              // ULID — stable across requests
        public CarbonImmutable $asOf,   // ALWAYS UTC. One instant, globally.
        public CursorMode $mode,        // Live | Historical
    ) {}

    public function at(CarbonImmutable $asOf): self;
}
```

Pure time. **No database queries, no market knowledge, no venue awareness.** One UTC instant.

Venue/session state is *derived* from the cursor, never stored on it. NSE being closed and MCX
being open at `2026-08-13T11:00:00Z` is a question you ask `MarketSession`/`trading_calendar` with
the cursor's instant — it is not a property of the cursor. This is what keeps requirement #2
(one clock) and requirement #9 (multi-market) from fighting each other.

### 3.2 `MarketCursorStore` — the request boundary

```php
interface MarketCursorStore
{
    public function current(): MarketCursor;   // throws MissingMarketCursorException
    public function bind(MarketCursor $c): void;
}
```

Session-backed, keyed by cursor id. The Livewire component holds only the **id** (via `#[Url]`),
never the cursor itself — so the cursor survives POST/update round-trips without serialising a
Carbon into component state.

**Fail-fast is the whole point.** `current()` throws `MissingMarketCursorException` rather than
returning a live cursor. There is no `?? now()` anywhere in this class. A replay-aware operation
with no bound cursor is a bug, and it must surface as one.

### 3.3 `TradingCursorAdvancer` — calendar-aware movement

```php
public function advance(MarketCursor $c, int $minutes, string $segment): MarketCursor;
public function rewind(MarketCursor $c, int $minutes, string $segment): MarketCursor;
```

Reads the existing `trading_calendar` table (`exchange_segment_id`, `date`, `is_trading_day`,
`session_open`, `session_close`). Stepping past a session close rolls to the next trading day's
open; stepping back past the open rolls to the previous trading day's close. Weekends and
holidays are skipped because the calendar says so, not because of a `isWeekend()` check.

⚠️ **The calendar holds only 51 rows, all `exchange_segment_id = 1`, all NSE 09:15–15:30, sourced
`observed`.** It cannot currently answer holiday or session questions for MCX (09:00–23:30) or
BSE. Populating it is a prerequisite for acceptance test #11 and is scoped as work item S1-3 below.

---

## 4 · The slice — what actually gets built

**Goal: prove the cursor drives `PointInTimeMarketData` deterministically across a real request
boundary. Nothing else.**

| # | Item | Notes |
|---|---|---|
| S1-1 | `MarketCursor`, `CursorMode`, `MissingMarketCursorException` | pure VOs, no I/O |
| S1-2 | `MarketCursorStore` + session-backed impl | fail-fast `current()` |
| S1-3 | `TradingCursorAdvancer` + backfill `trading_calendar` for NSE/BSE/MCX | calendar is the blocker |
| S1-4 | `ReplayCursorProbe` Livewire component at `/admin/replay-probe` | the one consumer |
| S1-5 | Feature tests (18 acceptance criteria) + first architecture test | see §7 |

### The consumer

`ReplayCursorProbe` — an admin preview page, deliberately ugly, deliberately small:

- pick instrument + date + time → binds a Historical cursor
- renders m1 bars visible at the cursor (via `PointInTimeMarketData::bars`)
- renders the option board at the cursor (via `::optionChain`)
- **← prev minute** / **next minute →** buttons
- shows `restatementsAfter()` for the window, so the §6 caveat is visible rather than implied

It reads through `PointInTimeMarketData` and nothing else. It is not the Replay UI and should not
grow into one.

### Explicitly NOT in this slice

Strategy execution, fills, P&L, Candle Battle, AI, the real Replay UI, backtest wiring, and
**the chart** (see §5 — the chart needs its own slice first).

---

## 5 · Blocker found: the chart cannot be a replay consumer yet

`ChartReadModel::compute()` does two things that make it unusable for replay today:

```php
$ctx = $this->context->resolve($symbol);      // line 58 — no asOf, therefore always Live
$candles = $this->provider->getCandles(...);  // line 69 — MarketDataProvider, NOT canonical
```

`MarketDataProvider` binds to `SmartApiMarketDataProvider` when
`config('marketdata.candle.provider') === 'smartapi'` — **which it is on production**
(`DomainServiceProvider.php:255`). So the Market Detail chart currently makes **live SmartAPI
API calls** and never touches `instrument_bars`, `DatasetGateway` or `CandleReader`.

This violates critical requirements #5 (no live provider calls) and #7 (no silent repair) for any
replay use — though it is harmless in Live mode today, which is why it has gone unnoticed.

Separately, the chart's **Price Structure overlay** still reads the frozen store:
`PriceStructureReadModel.php:348,378` and `BarNormalizer.php:24,39` query `MarketCandle`
(`market_candles`) directly. That is a live production read path pointed at a table frozen on
2026-08-05 — requirement #6.

**Neither is in scope for Slice 1.** They are Slice 2 ("move the chart onto canonical"), and they
are the reason acceptance test #16 is scoped to *a research consumer*, not the chart.

Good news: `CandleReader` is already correct — canonical-first, legacy reachable only behind
`marketdata.dataset.legacy_candle_mode`, **verified `false` on production**, and never merged with
canonical. The gateway path is ready; the chart just isn't on it.

---

## 6 · The limitation we are not going to pretend away

`instrument_bars` keeps only the **current** revision of a bar. If a bar was restated after the
cursor's instant, the value visible at that instant no longer exists anywhere and cannot be served.

`PointInTimeMarketData` already handles this the only honest way available: it returns the
corrected value and exposes `restatementsAfter()` so a research run can **assert** its window is
clean rather than hope. The probe surfaces that count in the UI.

True bitemporal reconstruction requires a schema change (revision history on
`instrument_bars`) that nobody has made. **It is not in this slice and must not be claimed.**

---

## 7 · Acceptance tests

| # | Criterion | Where |
|---|---|---|
| 1–2 | Context created, stable id | `MarketCursorTest` |
| 3–4 | Survives request + Livewire POST; deterministic retrieval | `ReplayCursorProbeTest` (Livewire) |
| 5 | Same cursor → same data | ✅ already covered by `PointInTimeMarketDataTest` |
| 6–8 | Future bars / future captures invisible, expired contracts excluded | ✅ already covered |
| 9–10 | Cursor forward / backward | `TradingCursorAdvancerTest` |
| 11 | Weekend/holiday movement | `TradingCursorAdvancerTest` — **needs S1-3 calendar data** |
| 12 | Multiple segments share one UTC cursor | `TradingCursorAdvancerTest` (NSE closed / MCX open at one instant) |
| 13 | Missing context throws | `MarketCursorStoreTest` |
| 14 | Zero live-provider calls | architecture test — assert no `MarketDataProvider` in the replay path |
| 15 | Zero `market_candles` reads | architecture test — assert no `MarketCandle` in the replay path |
| 16 | A research consumer uses the same cursor | `ReplayCursorProbeTest` |
| 17 | Guard catches wall-clock usage | architecture test — **first one in the repo, see below** |
| 18 | Live mode unchanged | existing suite stays green |

**There is currently no `tests/Feature/Architecture` directory and no architecture tests at all.**
Criteria #14, #15 and #17 require creating that harness from scratch. The guard for #17 should
assert that no class under `Domain/MarketData/PointInTime`, `Domain/MarketData/Time` or the replay
consumer path contains `now()` / `Carbon::now()` / `CarbonImmutable::now()` / `today()`.

Known wall-clock offenders to fix or explicitly exempt when the guard lands:

- `MarketContextResolver.php:38` — the silent live fallback (**fix**: make `asOf` required, or split live/historical resolution)
- `DatasetRegistrar.php:35`, `FuturesContractResolver.php:36` — `$asOf ??= now()` (**exempt**: acquisition-side, not replay-side)

---

## 8 · Data reality check

The example scenario in the brief — **1 July 2026, NIFTY, 09:30 → 15:30** — is **not replayable**.
Production holds, for NIFTY on 2026-07-01:

| Store | Coverage |
|---|---|
| `instrument_bars` m1 | 125 bars, 13:25–15:29 IST only — **09:30 IST has no bars** |
| `option_chain_captures` | 15 captures for the entire day (vs ~1,029/day in August) |
| `instrument_quotes` | **0** |

The canonical stores were populated from roughly August onward. `instrument_bars` spans
2023-02-20 → 2026-08-14 but sparsely (427,780 m1 rows total, most from one backfill).

**Use 2026-08-13 as the demonstration date** — dense m1 bars across 27 instruments, ~1,019 NIFTY
captures, quotes present. The July date can become replayable later via backfill; it is not a
reason to delay the slice.

---

## 9 · Doctrine restated

The Replay Engine controls **time**. `PointInTimeMarketData` controls **what was visible**.

- No DB filtering inside cursor classes.
- No second market-data repository.
- No copying data into replay tables.
- One UTC cursor; venue state is derived, never stored.
- Missing cursor throws; it never becomes `now()`.
- Canonical only; missing data returns empty and says so.
