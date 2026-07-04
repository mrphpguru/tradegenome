# 01 · Content Model — the universal `LibraryProfile`

## 1 · Purpose

Every catalog entry — an EMA crossover, an Iron Condor, a Break-of-Structure setup — carries the
**same content shape**. That uniformity is what makes "all strategy types" tractable: the browse
card, the detail page, filtering, and search all read one schema. Only the *executable* half
(`02`) is family-specific.

The content is a **typed, versioned metadata schema**, not free-form markdown. It is stored on the
existing `StrategyDefinition.metadata_json` under a `library` key, so no new table is needed.

## 2 · Where it lives

```
StrategyDefinition
├── name, instrument_scope, timeframe, style, status   ← existing executable identity
├── ruleset / process_json / position_plan             ← existing executable binding (02)
└── metadata_json
      ├── claim          ← existing (string | {metric,min,max}) — kept
      ├── thesis         ← existing {summary,best,worst} — kept, subsumed by profile.overview
      └── library        ← NEW: the LibraryProfile (this document)
```

`metadata_json.library` is **authored content** (research narrative). It is never computed and
never mutated by a run. The *computed* facts (tier, reference-backtest metrics) live elsewhere
(`02`, `04`) and are merged in at read time — content and evidence stay separate, per doctrine.

## 3 · The `LibraryProfile` schema

A versioned DTO. `schema_version` lets us evolve the shape without breaking older seeded entries.
All fields are optional except `family`, `category`, `overview.summary`, and `difficulty` — an
entry with only those still renders a valid (thin) detail page.

```
LibraryProfile
├── schema_version: int                      (e.g. 1)
│
├── 1. Identity
│     family: string                         → ExecutionFamily id (02); the ONLY link to execution
│     category: string                       → "Trend Following" | "Breakout" | "Mean Reversion" |
│                                               "Smart Money Concepts" | "Options" | "Volatility" | …
│     strategy_family: ?string               → free grouping ("EMA systems")
│     alt_names: string[]
│     popularized_by: ?string
│     difficulty: enum(beginner,intermediate,advanced)
│     tags: string[]                          → ["ema","breakout","intraday","nifty","low-risk"]
│
├── 2. Overview
│     summary: string                         (1–2 sentences; the card subtitle)
│     market_logic: ?string                   (why the edge is thought to exist — descriptive)
│     suitable_for: ?string                   (who/what this fits)
│     best_conditions: ?string                (subsumes legacy thesis.best)
│     worst_conditions: ?string               (subsumes legacy thesis.worst)
│
├── 3. Applicability
│     markets: string[]                       → ["equity","futures","options","commodity","forex","crypto"]
│     instruments: string[]                   → ["NIFTY","BANKNIFTY","NATURALGAS", …]
│     styles: string[]                        → ["scalping","intraday","swing","positional"]
│     timeframes: { primary, secondary?[], confirmation?[] }
│     regimes: { works: Regime[], avoid: Regime[] }   (uses existing Regime enum)
│     sessions: string[]                      → ["opening","morning","lunch","closing","overnight"]
│
├── 4. Method (rules-as-prose — human-readable; the machine rules are the execution binding, 02)
│     required_indicators: string[]           ("EMA20","RSI14","ATR14")
│     required_price_action: string[]         ("breakout","pullback","rejection","inside bar")
│     setup_rules: string[]
│     entry_rules: { long: string[], short: string[] }
│     confirmation_rules: string[]
│     filters_avoid_if: string[]              ("news","low volume","ADX<20","gap>1%","expiry")
│
├── 5. Risk & management (template — a starting point the trader tunes in Lab)
│     position_sizing: ?string                ("risk 1% / trade", "max 3 lots")
│     stop_loss: ?string                      ("swing low", "1×ATR", "other side of range")
│     target: ?string                         ("1:2 RR", "previous day high", "trail EMA20")
│     trade_management: string[]              ("+1R → SL to cost","+2R → book 50%","trail EMA20")
│     exit_rules: string[]
│     reentry: ?string
│     risk_management: ?string                ("max daily loss","max trades/day","max drawdown")
│
├── 6. Expectation (authored, descriptive — NOT a computed backtest; that is 04)
│     what_good_looks_like: ?string           (qualitative; no fabricated numbers)
│     common_mistakes: string[]
│     when_it_fails: ?string
│     when_it_shines: ?string
│
├── 7. Examples
│     examples: Example[]                      (title, kind: winning|losing|no-trade, note, image_ref?)
│
├── 8. Relationships
│     similar: string[]                        (library slugs)
│     opposite: string[]
│     advanced_version: ?string
│     simplified_version: ?string
│
└── 9. Provenance
      research_sources: string[]               (urls / references)
      authored_by: string                      ("house" | contributor)
      last_reviewed: ?date
```

### 3.1 Reconciliation with existing fields

- `metadata_json.thesis.{summary,best,worst}` (used today by `StrategyDetail::thesis()`) maps to
  `library.overview.{summary,best_conditions,worst_conditions}`. **Keep the legacy keys populated**
  for the existing Lab Detail page; the Library Detail page reads the richer `library.overview`.
  The seeder writes both from one source (no divergence).
- `metadata_json.claim` (string | `{metric,min,max}`) is **kept as-is** — it is the pre-registered
  assertion the Lab confronts with data, orthogonal to the content profile.

### 3.2 Strategy Genome dimensions (controlled vocabulary) — V1 refinement

The "Strategy DNA / Genome" (V2 similarity engine — see `06`) is only computable if its dimensions
are **controlled vocabularies, not free text**. So the following `LibraryProfile` fields are, from
V1, drawn from fixed enums/registries — even though nothing consumes them for similarity yet. This
is the one change made purely to keep the future cheap; it costs nothing now.

| Genome dimension | Field | Vocabulary source |
|---|---|---|
| Family | `family` | `ExecutionFamily` (02) |
| Category | `category` | fixed category list |
| Edge type | `overview.edge_type` | existing `EdgeThesis` enum |
| Regime fit | `regimes.works` / `.avoid` | existing `Regime` enum |
| Indicators | `required_indicators` | indicator registry (ema/sma/rsi/vwap/atr + future) |
| Price-action primitives | `required_price_action` | fixed primitive list |
| Entry type | `method.entry_type` | fixed list (market/limit/stop) |
| Exit type | `method.exit_type` | fixed list (target/stop/trailing/time/signal) |
| Risk model | `risk.stop_model` / `risk.target_model` | fixed list (fixed/atr/structure/rr) |
| Style | `styles` | fixed list |

Free-text prose fields (`summary`, `market_logic`, rule sentences) stay free — the genome is the
*controlled* subset. A future `StrategyGenome` value object is a projection over these fields plus a
similarity function; no schema change is needed to build it.

### 3.3 The profile is a promotable aggregate

`metadata_json.library` is deliberately a **single self-contained object** (not columns scattered on
`StrategyDefinition`), carrying its own `schema_version`. This is what lets it lift cleanly to a
first-class `library_profiles` table (own PK, `strategy_definition_id`, `content_version`, `status`)
the moment **Versioning** or **Editorial Workflow** land (`06`, items 2–3) — no data reshaping, just
a move. Until then, JSON-in-metadata is the correct simplest choice for a house-authored catalog of
~12 entries. This is why `StrategyDefinition` never risks the "300 columns" failure mode.

## 4 · What content must NEVER contain

Enforced by extending the existing **forbidden-vocabulary guard** to `library` authored strings:

- No fabricated performance numbers (`"61% win rate"`, `"32% CAGR"`, `"Sharpe 2.0"`). Numbers about
  *how it performed* come only from computed reference backtests (`04`) and are rendered from a
  separate, labeled field — never from authored prose.
- No causal/promotional/judgmental language in the same spirit as the analytics guards
  (`"guaranteed"`, `"best strategy"`, `"you should"`, `"always works"`). Descriptive method and
  conditions only.
- No star ratings, no "verified" claims in prose (tier + reference-backtest state are computed and
  rendered by the system, not authored).

**A content lint test** (mirroring the analytics forbidden-vocab tests) runs over every seeded
`LibraryProfile` string and fails CI on violation.

## 5 · Versioning

- `schema_version` is stamped per profile. A reader tolerant of the current version renders; an
  older profile with missing new fields renders with those sections omitted (never errors).
- The seeder is the single writer of house profiles and always emits the current version; a
  migration/backfill bumps older ones if the shape changes materially.
- **Content is idempotent by strategy `name`** (same key the existing `lab:seed-strategies` uses).

## 6 · Rendering contract (for `05`)

The Library Detail page renders `LibraryProfile` sections in order, **skipping empty sections**
silently (a thin entry shows only Identity + Overview + Method). The card (index) reads only:
`overview.summary`, `category`, `difficulty`, `tags`, `regimes`, `markets`, + the *computed* tier
badge and (phase 4) the reference-backtest strip. Authored content and computed evidence are
visually and structurally separated on the page.
