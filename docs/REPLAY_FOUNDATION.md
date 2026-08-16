# Replay Foundation — Market Time as a First-Class Concept

> **Status:** SHIPPED (slice 1), 2026-08-16. Design audit 2026-08-16 against production
> (`157.90.244.59`); implementation on `main`.
> Canonical for `app/Domain/MarketData/Time/`. Read before touching the market cursor,
> `PointInTimeMarketData` consumers, or anything that asks what time the market is.

---

## 1 · The one-sentence contract

> **The Market Context layer decides WHICH INSTANT we are examining.
> `PointInTimeMarketData` decides WHAT WAS VISIBLE THEN.**

Those responsibilities never merge. The Time layer performs no filtering and reads no market data;
`PointInTimeMarketData` owns no clock. Every rule about visibility lives in exactly one place, so
there is never a second copy to drift.

```
   MarketContext (id, mode, cursor_utc, universe, version)   ← time only, one row
            │
   MarketContextBinding   (scoped: one answer per request)
            │
   MarketClock.instant()  ← the ONLY sanctioned reader of the wall clock, LIVE branch only
            │
   PointInTimeMarketData(asOf: cursor)     ← unchanged, pre-existing
            │
   canonical stores (instrument_bars, instrument_quotes, option_chain_*)
```

## 2 · Naming — read this before grepping

`MarketContext` used to mean two unrelated things. It now means one:

| Class | Meaning |
|---|---|
| `MarketData\Time\Models\MarketContext` | **the research cursor** — which instant we are examining |
| `MarketData\Context\InstrumentContext` | the Market Detail page DTO — which instrument/expiry/capture a page is about (renamed 2026-08-16, was `MarketContext`) |
| `MarketData\Liquidity\DTOs\MarketContext` | unrelated liquidity-geometry label; untouched |

`MarketContextResolver` → `InstrumentContextResolver` in the same rename (17 files).

## 3 · Lifecycle

`ContextConductor` is the only way a cursor is created or moved.

```php
$ctx = $conductor->createReplay(CarbonImmutable::parse('2026-08-13 04:00', 'UTC'), 'NSE_FO');
$ctx = $conductor->advance($ctx, StepInterval::Minute, 1, $ctx->version);
$ctx = $conductor->rewind($ctx,  StepInterval::Minute, 1, $ctx->version);
$ctx = $conductor->setCursor($ctx, $instant, $ctx->version);
$ctx = $conductor->bind($id);     // load + bind for this request
```

- **Optimistic concurrency.** Every mutation is a conditional `UPDATE … WHERE id AND version`.
  A stale writer gets `StaleContextVersion` and the winner's cursor is untouched. There is no
  force path.
- **Mode is immutable.** `ContextMode` has no setter, and `advance`/`rewind` on a LIVE context
  throw `InvalidContextTransition`. A replay cannot decay into live.

## 4 · The fail-fast rule (the point of the whole layer)

The old `$asOf ??= CarbonImmutable::now('Asia/Kolkata')` in `MarketContextResolver` is **deleted**.
It is not replaced by another default:

```php
public function current(): MarketContext
{
    return $this->context ?? throw MarketContextBindingException::notBound();
}
```

`MarketContextBinding::current()` has no return value meaning "no context", so no caller can treat
absence as permission to use the wall clock. **LIVE is declared explicitly**, once, at the edge:

- web requests → `EstablishMarketContext` middleware (appended to the `web` group)
- tests → `TestCase::setUp()` calls `bindLive()`

A request carrying a replay context id binds that; everything else binds LIVE. REPLAY is never a
default — it must be asked for by id.

## 5 · Cursor semantics

One `cursor_utc`, always UTC, one row. Venue state is **derived** from it, never stored beside it.
`04:00 UTC` on 2026-08-13 is simultaneously 09:30 IST for NSE and MCX; a different instant may be
mid-session for CME and closed for NSE. There is no NSE clock, no MCX clock, no crypto clock.

`universe` (an `exchange_segments.code`) is a **stepping hint** for the trading calendar, not a
second clock.

## 6 · Stepping

| Interval | Behaviour |
|---|---|
| `Minute` | pure UTC arithmetic — no calendar, works at any instant |
| `Day` | the next/previous **observed** trading day, time-of-day preserved |

A day step is never `cursor + 24h`; applied on a Friday that lands on Saturday and every read there
silently returns nothing. `CalendarStepper` reads `TradingCalendar::tradingDays()` — deliberately
**not** `isTradingDay()`, which falls back to a weekday guess beyond its observed range (correct for
gap detection, wrong for a cursor). Past the calendar's real edge it throws
`CalendarCoverageException` rather than guessing.

## 7 · Livewire / HTTP persistence

Context survives three distinct boundaries, by two mechanisms:

| Boundary | Mechanism |
|---|---|
| browser refresh | `#[Url(as: 'context')]` on the component |
| Livewire POST (`wire:click`) | `booted()` re-binds on **every** round-trip |
| `wire:poll` | same `booted()` hook |
| plain HTTP in the same tab | session pointer, read by `EstablishMarketContext` |

`booted()` rather than `mount()` is the load-bearing detail: Livewire updates POST to
`/livewire/update` carrying no page query string, so a URL-only mechanism drops to LIVE on the first
interaction — showing today's market inside what still looks like a replay. `Referer` is
deliberately not consulted (client-controlled, frequently absent).

## 8 · Chart integration

`ChartReadModel` branches on the bound context:

- **LIVE** — unchanged; still the `MarketDataProvider` seam.
- **REPLAY** — `PointInTimeMarketData::bars()` only. Zero provider calls, asserted by test.

Under replay the chart no longer requires an `InstrumentContext` (which needs a captured option
board) — the cursor anchors the window instead, so an instrument with candles but no chain is still
replayable. Overlays need the instrument context and are empty without one; a bare chart is honest,
a chart with overlays describing a different instant is not.

## 9 · Restatement — the limitation we do not hide

`instrument_bars` keeps only the current revision. If a bar was restated after the cursor, the value
visible then no longer exists and cannot be served. `PointInTimeMarketData::restatementsAfter()`
reports the count so a run can assert its window is clean. **This is not bitemporal storage and must
not be described as such.**

## 10 · Test coverage (26 tests, all passing)

| File | Covers |
|---|---|
| `Time/MarketContextLifecycleTest` (14) | create, load, persist, advance, rewind, stale-version, live-cannot-step, calendar day steps, coverage refusal, one-cursor-many-venues, fail-fast |
| `Time/ReplayIsolationTest` (4) | zero provider calls, cursor bounds visibility, determinism, exact rewind |
| `Livewire/Market/ReplayCursorTest` (6) | IST→UTC on create, Livewire POST, `wire:poll`, refresh, round-trip, no provider calls |
| `Architecture/WallClockGuardTest` (2) | no wall clock in replay-aware domains; guard proven able to fail |

Suite: **48 failed / 1956 passed**, against a pre-change baseline of **48 failed / 1930 passed** —
**zero regressions, +26**. The 48 pre-existing failures are untouched and predate this work.

## 11 · Architecture guard

`WallClockGuardTest` scans `Time/`, `PointInTime/`, `Context/`, `Chart/` for `now()`,
`Carbon::now()`, `today()`, `microtime()`, `new DateTime*`. Three files are allowlisted with stated
reasons (`MarketClock`, `MarketContextBinding`, `ContextConductor` — all LIVE composition roots).
A second test feeds the guard a known violation to prove it can fail.

**If this guard fails, inject the instant. Do not widen the allowlist.**

## 12 · Production proof (2026-08-13, real warehouse rows)

NIFTY, cursor 09:30 IST (04:00 UTC), walked T → T+1 → T+2 → back to T:

```
T (09:30)    bars=16  last=04:00:00  close=24,327.30  board=04:00:00  leak=0
T+1 (09:31)  bars=17  last=04:01:00  close=24,327.20  board=04:01:00  leak=0
T+2 (09:32)  bars=18  last=04:02:00  close=24,324.90  board=04:02:00  leak=0
back to T    bars=16  last=04:00:00  close=24,327.30  board=04:00:00  leak=0   ← identical to T
```

- option board follows `captured_at <= cursor`; 21 strikes, **all 21 carrying canonical identity**
- executable prices present: ATM 24400 CE `ltp=195 bid=194.85 ask=195.05 oi=2,155,790`
  (`instrument_id=21879`), PE `ltp=183.65 bid=183.85 ask=184.30` (`instrument_id=21880`)
- futures at the same instant: `FUT:20260825` close 24,404.00 · `FUT:20260929` close 24,549.60
- restatements after cursor: **0** · provider HTTP calls: **0** · `market_candles` reads: **0**

## 13 · Known limitations

1. **`trading_calendar` coverage is thin** — 51 rows, segments 1 & 2 only, ending 2026-07-27. Minute
   stepping is unaffected (no calendar needed); **day stepping throws for uncovered dates**, by
   design. Extending coverage is a prerequisite for day-stepping in the UI.
2. **Revision history does not exist** (§9). Reported, not solved.
3. **Only the chart is replay-aware.** Option chain, Market Detail cards and Price Structure remain
   LIVE-only; they do not silently read wall-clock data (they resolve through
   `InstrumentContextResolver`, which now takes its instant from `MarketClock`), but they have not
   been driven from a replay cursor end-to-end.
4. **`PriceStructureReadModel` / `BarNormalizer` still read frozen `market_candles`** — pre-existing,
   out of scope, and unreachable from the replay path.
5. **The replay UI is a probe, not a product** — `/admin/replay`, deliberately plain.

## 14 · Snapshot roadmap (documented, not built)

A future **Market Context Snapshot** will persist *what TradeGenome saw* at a cursor, so an AI
verdict, a Candle Battle round or a validation run can be re-examined even after canonical data is
restated or extended.

The extension point is clean: a snapshot is a child of a `market_contexts` row, and nothing else
needs to change — the cursor already identifies the instant, and `PointInTimeMarketData` already
produces the observation. **Not built now:** no snapshot tables, no speculative columns. It lands
when a consumer's real requirement proves the shape.

## 15 · Next steps

**Candle Battle** binds to the same `MarketContext` — freeze at a cursor, reveal by advancing it.
It must not create a clock, a store, or a context type of its own.

**Backtest** walks the same cursor forward. It needs (a) `trading_calendar` coverage for day
stepping, and (b) an execution/fill model, which is explicitly a downstream consumer of this
foundation, not part of it.
