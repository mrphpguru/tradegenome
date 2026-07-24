# Chart Architecture (Sprint 8)

> Phase 3 of the Market Chart Foundation. Defines the chart's layers and the **extension seam every
> future visual engine plugs into**. Library choice and rationale live in `CHART_LIBRARY_DECISION.md`
> (Lightweight Charts, Apache-2.0). The chart is the visual canvas for Price Structure, Liquidity,
> Option Structure, Trade Replay, Journal and AI Explanations — **none of which are built yet**. This
> sprint ships the candle foundation and the empty overlay pipeline they will each register into.

## 1 · The layers

```
MarketChart (Livewire)            app/Livewire/Market/Detail/MarketChart.php
   │  decides symbol + timeframe; owns nothing visual
   ▼
ChartReadModel                    app/Domain/MarketData/Chart/Query/ChartReadModel.php
   │  1. resolve the shared MarketContext (instrument · session · expiry · capture)
   │  2. fetch candles via MarketDataProvider (the seam) for the timeframe window
   │  3. ask the Overlay Registry for overlay layers
   ▼
ChartOverlayRegistry              app/Domain/MarketData/Chart/Overlays/ChartOverlayRegistry.php
   │  ordered list of providers — EMPTY in Sprint 8
   ▼
ChartOverlayProvider[]            app/Domain/MarketData/Chart/Contracts/ChartOverlayProvider.php
   │  each reads its own engine, scoped to the context + visible window,
   │  and returns drawing primitives (never touches the chart or the candles)
   ▼
MarketContext                     app/Domain/MarketData/Context/MarketContext.php
      the one instrument / expiry / capture the whole page shares (see MARKET_CONTEXT.md)
```

The base candles and the overlays travel to the browser in **one payload** (`ChartRead`), where the
JS (`resources/js/market-detail-chart.js`, an Alpine factory over Lightweight Charts) draws candles +
volume and iterates the overlay layers. In Sprint 8 the overlay array is always `[]`.

## 2 · Why MarketContext is the base, not a parameter

The chart resolves the **same** `MarketContext` every other card on the page uses. That is what makes
overlays line up with the rest of the surface: when the Option Walls overlay lands, it reads
`$ctx->captureId` — the identical capture the Option Structure card read — so the wall drawn on the
chart is the wall in the card. Candles come from the `MarketDataProvider` seam (never a broker API
directly); the context anchors *which* instrument/session, the seam supplies the *bars*.

Freshness note: the chart's "as of" label is the **last candle's** timestamp (a price chart's
freshness is its last bar), while the context still anchors the instrument/expiry/capture for overlays.

## 3 · The extension seam (how a future overlay is added)

An overlay is **one class** implementing `ChartOverlayProvider`:

```php
interface ChartOverlayProvider {
    public function key(): string;          // 'price-structure' — layer id + toggle key
    public function title(): string;        // 'Price Structure'
    public function defaultVisible(): bool;
    public function cadence(): OverlayCadence;            // Sprint 9 — how often its data changes
    public function capabilities(): OverlayCapabilities;  // Sprint 9 — replay/interaction/live/export/mobile
    public function collect(MarketContext $context, ChartWindow $window): OverlaySet;
}
```

The registry stamps `cadence`, `capabilities` and `defaultVisible` onto each emitted layer, so the
client and future chart modes drive behaviour from that metadata rather than per-layer code. These
two methods were added in Sprint 9 (see §"Sprint 9 — Architecture Validation").

It reads its own engine (Price Structure, Liquidity, Option Structure, …) **scoped to the shared
context and the visible window**, and returns an `OverlaySet` built from four drawing primitives.
Then you register it in one place:

```php
// DomainServiceProvider — the ONLY wiring change an overlay needs
new ChartOverlayRegistry([
    $app->make(PriceStructureOverlayProvider::class),   // ← add this line
]);
```

Nothing else changes: `ChartReadModel` already calls the registry, `ChartRead` already carries the
`overlays` array, the payload already ships it, and the JS `renderOverlays()` loop already iterates
it. That is the whole contract.

### The primitive vocabulary

Four primitives cover every named overlay (`app/Domain/MarketData/Chart/Overlays/Primitives/`):

| Primitive | Shape | Lightweight Charts call | Serves |
|---|---|---|---|
| `OverlayLine` | horizontal price line | `series.createPriceLine()` | Option walls, max pain, liquidity barriers, risk SL/TP |
| `OverlayMarker` | point at a bar | `series.setMarkers()` | Trade entry/exit, journal notes, replay steps, AI annotations |
| `OverlayZone` | price band (± time bounds) | v4 pane primitive (box) | Liquidity zones, FVG, order blocks, value areas |
| `OverlaySegment` | two-point line | v4 pane primitive (line) | BOS / CHoCH breaks, swing connectors, trendlines |

A provider returns an `OverlaySet { key, title, visible, lines[], markers[], zones[], segments[] }`.
The registry drops empty sets, so the client only receives layers with something to draw.

Every primitive also carries an optional **`id`** and **`meta`** (Sprint 9): `id` is stable within
its layer so the client can correlate a click/hover back to the exact primitive, and `meta` is the
domain payload (e.g. a wall's OI and writer intent) an interaction or tooltip surfaces — the renderer
never reads `meta`, it only forwards it. This is what makes overlays *interactive* later without
re-plumbing; a decorative primitive omits both.

### The eight future overlays → primitives

| Overlay | Reads | Primarily emits |
|---|---|---|
| Price Structure | structure_facts (BOS/CHoCH/FVG/OB) | segments + zones |
| Liquidity | LiquidityEngine barriers/zones | lines + zones |
| Option Walls | Option Structure (call/put wall, max pain) @ `$ctx->captureId` | lines |
| Trade Markers | user executions | markers |
| Replay | timeline of a trade | markers (+ data up to T) |
| Journal | journal entries | markers |
| Risk | plan SL/TP levels | lines |
| AI annotations | AI explanation layer | markers |

None are implemented in Sprint 8 — this table is the build map for Sprint 9+.

## 4 · Data flow

- **First paint** — `MarketChart::render()` embeds `ChartRead::toArray()` into the Alpine
  `x-data`; the JS draws candles + volume and fits the view. The canvas is `wire:ignore`, so Livewire
  never touches it after mount.
- **Timeframe switch** — `setTimeframe()` re-reads and dispatches `chart-reload` with the full new
  `ChartRead`; the JS `setData`s and re-fits.
- **Live** — `wire:poll.15s="tick"` dispatches `chart-tick` with only the **tail** (last few bars +
  overlays); the JS `series.update()`s them, so the user's zoom/scroll is preserved. Overlays refresh
  with the tail. (Only the header and this chart poll; the other cards are static per load.)

## 5 · Files

```
app/Domain/MarketData/Chart/
  Query/ChartReadModel.php              resolve context → candles → overlays → ChartRead
  DTOs/ChartRead.php                    the payload (bars, volume, overlays, tail())
  DTOs/ChartWindow.php                  instrument + timeframe + [from,to] + mode, handed to overlays
  Enums/ChartMode.php                   Sprint 9 — Live | Replay | Historical (reserved)
  Enums/OverlayCadence.php              Sprint 9 — static | per_bar | per_capture | live
  Contracts/ChartOverlayProvider.php    the price-overlay extension interface
  Contracts/ChartPaneOverlayProvider.php  Sprint 9 — RESERVED pane-overlay sibling (unwired)
  Overlays/ChartOverlayRegistry.php     ordered providers (Option Walls registered in Sprint 9)
  Overlays/OverlaySet.php               one price-overlay's contribution
  Overlays/OverlayCapabilities.php      Sprint 9 — replay/interaction/live/export/mobile flags
  Overlays/PaneOverlaySet.php           Sprint 9 — RESERVED pane-overlay return type
  Overlays/Primitives/{OverlayLine,OverlayMarker,OverlayZone,OverlaySegment}.php   (+ id + meta)
  Overlays/Providers/OptionWallsOverlayProvider.php   Sprint 9 — the first live overlay
app/Domain/MarketData/OptionStructure/
  Query/OptionStructureReadModel.php    ::walls() — raw wall levels for the overlay (same facts as the card)
  DTOs/OptionWallLevels.php             raw numeric call/put/max-pain levels
app/Livewire/Market/Detail/MarketChart.php
resources/views/livewire/market/detail/market-chart.blade.php   (+ overlay legend/toggle)
resources/js/market-detail-chart.js                             (+ line/marker render, IST axis)
```

## 6 · Rules for future development

1. **An overlay never touches the chart JS or the candle series.** It emits primitives from
   `collect()`. If a primitive kind is missing, add it to the vocabulary (+ its JS draw branch) once,
   for all overlays — don't special-case a layer in the renderer.
2. **Overlays scope to `MarketContext` + `ChartWindow`.** Read `$ctx->instrument`/`$ctx->captureId`
   for identity and `$window` for the visible range; never run an independent capture/expiry query
   (same rule as `MARKET_CONTEXT.md`).
3. **Register in the registry, nowhere else.** Adding a provider to the registry list is the entire
   wiring surface.
4. **Candles come only from `MarketDataProvider`.** No broker API in the chart path.
5. **No fabricated bars.** Empty warehouse → honest "Collecting price data…", never invented candles.

## 7 · Known limitations (deliberate)

- **One overlay** — Option Walls only (Sprint 9), to validate the seam. Price Structure, Liquidity,
  Trade Markers, Journal, Risk and AI annotations are Sprint 10+.
- **Poll payload** — the live poll re-renders the component, so the base `ChartRead` is re-embedded
  each cycle even though the JS only consumes the dispatched tail. Acceptable for the foundation;
  optimise later by splitting the initial-embed from the poll (e.g. embed once, poll dispatches tail
  only) if payload size warrants it. The **overlay cadence** metadata (§Sprint 9) is the hook for
  recomputing only live layers per tick — declared now, not yet exploited.
- **Zones + segments not drawn yet** — the JS renders `lines` and `markers` (built-in
  lightweight-charts calls); `zones` and `segments` need the v4 `ISeriesPrimitive` pane-primitive
  work and land with the first overlay that needs them (Price Structure / Liquidity).
- **No drawing tools / indicators / replay** — out of scope. Replay is **not** an overlay; it is a
  *chart mode* (§Sprint 9) that lands in its own sprint.

## 8 · Sprint 9 — Architecture Validation

Sprint 9 did two things: **strengthened the contracts** for a 3-year horizon, and **proved the seam**
end to end with one real overlay (Option Walls). No feature overlays beyond Option Walls were built.

### 8.1 Primitive identity + meta

Every primitive (`OverlayLine/Marker/Zone/Segment`) gained optional `id` (stable within its layer) and
`meta` (domain payload). This is the seam for **interaction** and, later, **user-drawn/persisted
objects** — correlating a client click back to a domain object needs identity, and adding it after N
overlays exist would be a rewrite. The renderer forwards `meta` untouched; it never renders from it.

### 8.2 Chart Mode (replay is a mode, not an overlay)

`ChartMode { Live, Replay, Historical }` (reserved; only `Live` is used). **Replay is structurally not
an overlay**: overlays are pure `(context, window) → primitives` drawn *on top of* candles, whereas
replay *controls the candles* — it sets the window's `to` to a playhead T and advances it. Because a
mode sits **upstream** of overlays (it decides the `ChartWindow`), it could never be a
`ChartOverlayProvider`. The mode rides on `ChartWindow.mode`; when replay is built, `ChartReadModel`
produces the window with `to = T, mode = Replay`, and overlays that declare `supportsReplay` re-derive
as of `to`. Naming this now prevents the wrong (overlay-shaped) replay implementation later.

### 8.3 Pane overlays (reserved)

`ChartPaneOverlayProvider` + `PaneOverlaySet` are a **reserved sibling** to price overlays — no
implementations, not wired into `ChartOverlayRegistry`. A price overlay draws primitives *on the price
pane*; a pane overlay owns *its own sub-pane with its own series* — the shape an OI-by-strike
histogram, IV pane, RSI oscillator or cumulative-delta pane needs, none of which are expressible as
line/marker/zone/segment. Reserving the branch now means those features slot into a named seam instead
of being forced through the price primitives (or bolted on ad hoc). It gets its own registry and its
own client render branch when built.

### 8.4 Overlay cadence

`OverlayCadence { Static, PerBar, PerCapture, Live }`, declared per provider. The live path will use it
to recompute only the layers a given tick could have changed — a `Static` layer (trade markers,
journal) is drawn once; `PerCapture` (option walls) refreshes on a new capture; `PerBar` (price
structure) on a new candle. Without it, every open chart re-runs every overlay engine on every 15s
poll. Declared and stamped onto the payload now; the per-tick optimisation is a later sprint.

### 8.5 Overlay capabilities

`OverlayCapabilities { supportsReplay, supportsInteraction, supportsLive, supportsExport, supportsMobile }`,
declared per provider and stamped onto the layer. The client and future modes read these flags rather
than hard-coding per-layer behaviour (mobile hides non-mobile layers, export omits non-export layers,
replay skips layers that can't re-derive at T, only interactive layers accept clicks). A flag is a
**capability, not a promise the feature exists** — `supportsReplay=false` on Option Walls is honest:
the walls *could* be re-derived per historical capture, but that path isn't wired, so it declares false.

### 8.6 IST-pinned axis

The time axis and crosshair are now formatted in **Asia/Kolkata** (`tickMarkFormatter` +
`localization.timeFormatter`), so session boundaries (09:15 / 15:30) read correctly for every viewer
regardless of their own timezone. Bars stay UTC epoch seconds on the wire — only the *display* is
pinned. Every overlay's time anchoring inherits this convention, which is why it was fixed before more
overlays depend on it.

### 8.7 Option Walls — the proof overlay

`OptionWallsOverlayProvider` reads the call wall / put wall / max pain the Option Structure engine
already stored, via `OptionStructureReadModel::walls()` — the **same context-scoped facts the Option
Structure card reads**, so the wall on the chart *is* the wall in the card. It emits three
`OverlayLine`s (each with `id` + `meta` = OI, intent), declares `PerCapture` cadence and
interaction/live capabilities, and is registered with **one line** in `DomainServiceProvider`. It
picks no expiry/capture of its own — it takes the shared `MarketContext` (front expiry), covered by
`OptionWallsOverlayProviderTest::test_draws_the_front_expiry_not_an_arbitrary_captured_one`. This
validated the full path: **MarketContext → provider → registry → ChartReadModel → Livewire → JS →
chart**, including the client legend/toggle driven by the stamped `title` + `defaultVisible`.
