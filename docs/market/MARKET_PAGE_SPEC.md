# Market Page Spec — the frozen section contract for `/admin/markets/{symbol}`

> **Canonical for the Market Detail page layout.** Every card docblock in
> `app/Livewire/Market/Detail/` and the page blade
> (`resources/views/livewire/market/detail/market-detail-page.blade.php`) cite this file — it had
> been referenced but never actually written; this reconstructs it from the code that already
> treats it as authoritative, and is now the real source of truth going forward. For *how a card
> reads the warehouse* (which expiry, which capture), see the separate
> `docs/architecture/MARKET_CONTEXT.md` — this doc is about section identity and layout, not data
> access. Not to be confused with `/admin/markets/{instrument}/cockpit`
> (`App\Livewire\Market\InstrumentCockpit`), the older MK-1 Instrument Cockpit — a different
> component, out of scope here.

## 1 · The rule

**The page has exactly 12 numbered sections. The set and the order are frozen.** A new engine
populates an existing section's fields — it does not get a 13th section without a deliberate spec
change here first. This is what lets an engine go from placeholder to live (as 8 of the 12 already
have) without the page's shape changing under the trader.

Each section is one independent Livewire component under `App\Livewire\Market\Detail\`, receiving
only `:symbol` — no props threaded from the page, no cross-card coupling. Every component's
docblock opens with `Section N · <name>` naming its slot; that line is the binding pointer back to
this table.

## 2 · The 12 sections

| # | Section | Component | Status | Reads |
|---|---|---|---|---|
| 1 | Header | `MarketHeader` | **Live** | `MarketHeaderReadModel` — symbol, price, change, exchange, freshness, session status. `wire:poll`. |
| 2 | Market Summary | `MarketSummaryCard` | **Live** (Sprint 5, 2026-07-21) | `MarketSummaryReadModel` — a summary of summaries over Evidence + `MarketStateEngine`. Market State / Volatility are honestly blank outside market hours (live-data-only engine). |
| 3 | Price Structure | `PriceStructureCard` | **Live** (Sprint 1, 2026-07-21) | `PriceStructureReadModel` over the Price Structure engine's stored `structure_facts`. Trend, structure, smart-money sub-cards. Degrades per field — a field the engine hasn't produced stays null and renders as a placeholder rather than inventing a value. |
| 4 | Option Structure | `OptionStructureCard` | **Live** (Sprint 2, 2026-07-21) | `OptionStructureReadModel` over `option_structure_facts` + the Greeks solver for ATM IV. Same per-field degrade rule as §3. |
| 5 | Liquidity | `LiquidityCard` | **Live** (Sprint 3, 2026-07-21) | `LiquidityCardReadModel` projecting `LiquidityEngine::analyze()`. Runs no detector itself; the engine's own `NO_PRICE_DATA` / `WARMUP` degradation passes straight through as placeholders. |
| 6 | Evidence | `EvidenceCard` | **Live** (Sprint 4, 2026-07-21) | `MarketEvidenceReadModel` — an aggregation over §3/§4/§5, no detector of its own. Factual evidence, never a verdict. |
| 7 | Opportunity | `OpportunityCard` | **Live** (Sprint 6, 2026-07-21) | `OpportunityCardReadModel` projecting `OpportunityEngine` (OE-1). Answers "is there a setup worth preparing for" — never "should I buy"; no buy/sell field; setup names restricted to the five canonical opportunities. |
| 8 | Risk | `RiskCard` | **Placeholder** | Collapsed by default. Reserved fields: Volatility Risk, Trend Risk, Structure Risk, Liquidity Risk, Position Risk. No risk engine exists yet — see `docs/audit/2026-07-21-product-audit.md` ("the largest genuine hole in the product"). |
| 9 | Timeline | `MarketTimeline` | **Placeholder** | Reserved event vocabulary: Market Open, Structure Break, Liquidity Sweep, OI Migration, Volatility Expansion, Evidence Change. Rail renders empty (not hidden) so it reads as "nothing yet," not "broken." |
| 10 | My Performance | `MarketPerformanceCard` | **Placeholder** | Reserved fields: Market Match, Win Rate, Average R, Trades, Behaviour Score. Connects market intelligence to the trader's own record — will read `MarketMatchScore` + `AnalyticsService` once wired (see `docs/MARKETS_INSTRUMENT_COCKPIT.md` for the existing Market Match Score used elsewhere). |
| 11 | Chart | `MarketChart` | **Live** (Sprint 8, 2026-07-23) | `ChartReadModel` — candlestick chart on Lightweight Charts v5, anchored to the shared `MarketContext`. The canvas every future visual engine renders on via the overlay seam (`ChartOverlayProvider`) — see `docs/architecture/CHART_ARCHITECTURE.md`. Two live overlays as of Sprint 10: Option Walls, Price Structure. |
| 12 | Developer Facts | `DeveloperFactsPanel` | **Placeholder** | Collapsed by default. Internal validation surface, not a trader surface — fact counts + latest timestamp per engine, plus an engine-connection status grid. Deliberately still unwired (queries nothing itself) even though §3–7 are live; when built, wire it to report the *other* sections' live state, don't duplicate their read models. |
| 13 | Candle Battle | `CandleBattleCard` | **Preview** (visual only) | Hardcoded NIFTY 09:15–09:24 sample. No engine, no bars, no poll. Layout sign-off before live wiring. Follows the page Analysis Timeframe as a displayed label only. Deliberate 13th section — product north star (bias × live execution-timeframe sequence). |

**8 of 12 original sections are live.** Candle Battle (§13) is a visual preview, not live data. Risk (§8), Timeline (§9), My Performance (§10) and Developer Facts (§12) remain V1 skeletons.

## 3 · Layout (frozen)

Desktop-first: a 12-column grid at `lg`, 8/4 split. Below `lg` everything collapses to one column
in the order below.

```
Header (§1) — full width, sticky under the app chrome
┌─────────────────────────────────────┬───────────────────┐
│ Evidence column (8 cols)             │ Decision sidebar   │
│                                       │ (4 cols, sticky)   │
│ §3 Price Structure                   │ §2 Market Summary  │
│ §4 Option Structure                  │ §7 Opportunity     │
│ §5 Liquidity                         │ §10 My Performance │
│ §6 Evidence                          │                    │
│ §13 Candle Battle (preview)          │                    │
│ §11 Chart                            │                    │
│ §9 Timeline                          │                    │
│ §8 Risk           (collapsed)        │                    │
│ §12 Developer Facts (collapsed)      │                    │
└─────────────────────────────────────┴───────────────────┘
```

Render order in the left column is a layout decision, not the section numbering — §9/§8/§12
render after §11 despite being numbered earlier. The number is the section's permanent identity;
position on the page is free to move without renumbering.

## 4 · Rules for future development

1. **Don't add a 14th section.** §13 Candle Battle is the one deliberate addition (visual preview
   first, live wiring after sign-off). Any further section still requires a spec change here first.
2. **A placeholder section's reserved fields are load-bearing.** `RiskCard`, `MarketTimeline`,
   `MarketPerformanceCard` and `DeveloperFactsPanel` already declare the exact field names their
   blade renders (see §2). Wiring the engine means populating those fields, not redesigning the
   card.
3. **Degrade per field, not per card.** Every activated section (§1–§7, §11) follows the same rule:
   a field the source engine hasn't produced renders as an honest placeholder, never an invented
   value. New wiring must keep this.
4. **A card that reads the chain resolves `MarketContext` — see `docs/architecture/MARKET_CONTEXT.md`.**
   This spec fixes *what* each section shows; that doc fixes *which slice of the warehouse* it reads.
5. **Update the Status column here the same day a section goes live** — this table drifting from
   the code is exactly the failure mode this file exists to prevent (see the 2026-07-21 product
   audit's finding that engine docblocks and `CLAUDE.md` had gone stale relative to running code).
