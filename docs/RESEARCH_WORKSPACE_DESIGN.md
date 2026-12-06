# TradeGenome — Research Workspace Design

> Design brief source: `docs/archive/backfronttest.md`. Status: **design only, no code.**
> North star: *TradingView + Notion + Bloomberg* — a research notebook, not a broker terminal.
> Primary goal: **validate YouTube-influencer trading strategies** on out-of-sample evidence.
> Secondary goal: let traders **forward-test, replay, and backtest** any strategy.

This document specifies the seven research surfaces as one coherent workspace. It is written
as an *extension* of the existing TradeGenome architecture — it reuses the replay, analytics,
regime, and statistical-confidence machinery already shipped (REF-1A, AN-1/AN-2, MD-2/3/4,
the 4D Research Scorecard) rather than inventing a parallel stack.

---

## 0. The core idea (and the one product decision)

TradeGenome already does one rare thing: **it can falsify its own ideas** (the Research
Scorecard scores TradeGenome's *own* commentary/patterns by regime, with sample-size honesty).
The Research Workspace points that same muscle outward — at **other people's** strategies,
above all the confident YouTube influencer.

> **The question the whole workspace answers:**
> *"Does this strategy actually have an edge — out of sample, by market regime, with enough
> samples to believe it — or does it just sound good on camera?"*

### Decision — what "influencer validation" means

Two readings of the brief; we support **both**, as two input modes feeding one scoring spine:

| Mode | Input | Validation | Reuses |
|---|---|---|---|
| **A · Codified strategy** | An influencer's *stated rules* encoded as a ruleset (entry/exit/risk) | **Backtest + forward-test** over historical/live data | Backtest engine, `RegimeClassifier`, MFE/MAE |
| **B · Tracked calls** | The influencer's *dated public calls* ("long BANKNIFTY 48000CE today") | **Forward-outcome scoring** of each call | `CommentaryValidation::forwardReturns` pattern, deadband, regime tag |

Mode B is shippable far sooner (it only needs dated calls + forward price, which the live
capture already produces); Mode A is the deeper asset but is gated on historical candles
(see §9). The **Influencer Validation Dashboard** presents both under one accuracy/expectancy
model so the leaderboard is apples-to-apples. *Recommended sequencing: B first, A second.*

Everything inherits TradeGenome's load-bearing invariants: **descriptive language only**
(no "should/aggressive/disciplined"), **sample size always prominent**, **cohort/regime
splits not correlation coefficients**, and **`user_id` scoping** for anything a trader authors
(influencer catalog + market data stay global).

---

## 1. Information architecture

A new top-level **Research** section sits beside the existing Trading / Daily-Loop nav. It is
organized as a **library → object → run** hierarchy (Notion-like), not a screen-per-button
terminal.

```
Research
├── Explorer            Strategy & influencer catalog (the "library" home)
├── Validation          Influencer leaderboard → influencer → strategy report  ← flagship
├── Backtesting         Configure → run → immutable report
├── Forward Testing     Live paper cockpit (extends DL-1 Today)
├── Replay              Historical bar-by-bar scrubber (extends REF-1A + MD-4)
├── Compare             Side-by-side N strategies / influencers
└── Datasets            Market-data coverage explorer (extends Capture Health + MD-2/4)
```

**Three-pane shell** (Bloomberg/Notion hybrid), consistent across every surface:

```
┌───────────┬───────────────────────────────────────────┬────────────────┐
│ LEFT      │ CENTER  — the workspace                    │ RIGHT          │
│ nav tree  │ (catalog / chart / report / cockpit)       │ inspector /    │
│ + saved   │                                            │ context panel  │
│ views     │                                            │ (metadata,     │
│           │                                            │  stats, notes) │
└───────────┴───────────────────────────────────────────┴────────────────┘
              ⌘K command palette — jump to any strategy / influencer / instrument / run
```

- **Left** = navigation + the user's saved views/watchlists (Notion sidebar feel).
- **Center** = the single active object; never a wall of widgets.
- **Right** = inspector: the metadata, live stats, and rich-text notes for the focused object.
- **⌘K command palette** = Bloomberg command line, democratized — type a name, jump anywhere.

This shell is the anti-"broker terminal" decision: one focused object at a time, with context,
instead of a dense multi-panel cockpit.

---

## 2. Screen hierarchy

```
Research
└── Explorer (L0 home)
    ├── Strategy card → Strategy Detail (L1)
    │   ├── Overview (Notion-rich description + source video embed)
    │   ├── Rules (entry / exit / risk — the encoded ruleset)
    │   ├── Backtest Report (L2)         → opens Backtesting result
    │   ├── Forward Test (L2)            → opens Forward Cockpit
    │   ├── Replay (L2)                  → opens Replay scrubber
    │   └── Validation summary (regime-split accuracy + confidence tier)
    └── Influencer card → Influencer Detail (L1)
        ├── Profile (channel, cadence, coverage)
        ├── Leaderboard rank + overall validated edge
        ├── Strategies[] (Mode A)        → each is a Strategy Detail
        └── Calls[] (Mode B)             → call ledger with forward outcomes
```

Depth is capped at three levels (home → object → run) so the user is never lost — every run
(backtest / forward / replay) is reachable from, and returns to, the strategy that owns it.

---

## 3. User journeys

**J1 — "Is this YouTuber legit?"** (the headline journey)
Explorer → search influencer → Influencer Detail. Sees overall **validated edge** with a
confidence tier and a **regime-split** ("Trending Up 71% · Range 44%"), not a single vanity %.
Drills into one strategy's Backtest Report → equity curve + per-regime stats + MFE/MAE. Leaves
knowing *where* and *whether* this person's approach holds up.

**J2 — "Encode a strategy from a video."**
Explorer → New Strategy → paste YouTube URL (embeds, timestamps). Rule Builder: add entry
conditions (indicator/operator/value), exit (target/stop/time), risk (size/RR). Status moves
`draft → encoded`. One click → Backtest → report. Status → `validated` once a run exists.

**J3 — "Forward-test before I trust it."**
Strategy Detail → Start Forward Test. A paper session opens in the Forward Cockpit; as live
captures arrive, signals fire and paper fills accrue. After N sessions the cockpit shows
**forward vs backtest side-by-side** — the overfit check (does live match the curve-fit?).

**J4 — "Compare three momentum strategies."**
Explorer → multi-select 3 cards → Compare. Normalized metric table + a **regime heatmap**
(rows = strategies, cols = regimes, cell = expectancy). Pick the one that survives the most
regimes, not the highest headline number.

**J5 — "Replay how it would have traded last Tuesday."**
Strategy Detail → Replay → pick a date. The scrubber plays the session bar-by-bar with the
strategy's signals + paper fills overlaid on the candle chart, OI-migration panels beside it
(reusing MD-3 `_oi-panels`), and a synced event timeline (reusing REF-1A's narrative timeline).

**J6 — "What data do I even have?"**
Datasets → coverage matrix (instrument × timeframe × date-range) with green/amber/red fill +
the **regime coverage** bars from the Research Scorecard. Shows exactly which backtests are
runnable today vs blocked on a historical-candle source.

---

## 4. Desktop wireframes

### 4.1 Strategy Explorer (L0 — the library home)

```
┌ Research ───────────────────────────────────────────────────────────────────────────┐
│ ⌘K  Search strategies, influencers, instruments…                          [+ New ▾]  │
├──────────────┬────────────────────────────────────────────────────────┬──────────────┤
│ ◫ Explorer   │  STRATEGIES                          ▦ grid  ☰ table     │ INSPECTOR    │
│ ★ Validation │  ┌──────────────┐ ┌──────────────┐ ┌──────────────┐     │ ─ pick a     │
│ ⟲ Backtest   │  │ VWAP Reclaim │ │ PCR Reversal │ │ Gap-n-Go     │     │   card to    │
│ ▶ Forward    │  │ @ProTraderXY │ │ @OptionGuru  │ │ @MomoMike    │     │   preview    │
│ ⤺ Replay     │  │ NIFTY · 5m   │ │ BANKNIFTY    │ │ NIFTY · 1m   │     │              │
│ ⇌ Compare    │  │ ● validated  │ │ ◐ encoded    │ │ ○ draft      │     │  · edge      │
│ ◳ Datasets   │  │ edge +0.38R  │ │ edge  —      │ │ edge  —      │     │  · samples   │
│ ───────────  │  │ Range 44%▼   │ │              │ │              │     │  · regimes   │
│ SAVED VIEWS  │  │ HIGH conf    │ │ LOW conf     │ │ —            │     │  · notes     │
│ · My options │  └──────────────┘ └──────────────┘ └──────────────┘     │              │
│ · Intraday   │  Filter: instrument▾  style▾  status▾  regime-fit▾  conf▾ │              │
│ · Watching 3 │  Sort: validated edge ▼                                   │              │
└──────────────┴────────────────────────────────────────────────────────┴──────────────┘
```
Cards carry the **honest signal at a glance**: validation status, edge (expectancy in R),
the *weakest* regime (so strength isn't oversold), and a confidence tier. Draft/encoded
strategies show `—` for edge — never a fake number.

### 4.2 Influencer Validation Dashboard (flagship)

```
┌ Validation ▸ @OptionGuru ───────────────────────────────────────────────────────────┐
│ @OptionGuru · YouTube · 412k subs · 36 calls · 4 strategies        Rank #3 of 27      │
├───────────────────────────────────────────────────────────────────────────────────────┤
│  VALIDATED EDGE                 SAMPLE          CONFIDENCE        COVERAGE              │
│  +0.21R / call                  36 scored       ◑ MEDIUM         3 of 5 regimes        │
│                                                                                         │
│  ACCURACY BY REGIME  (this is the headline — never a single number)                     │
│  Trending Up    ████████████░░░░  68%   n=14   ● enough                                 │
│  Trending Down  ██████████░░░░░░  61%   n=11   ● enough                                 │
│  Range Bound    ███████░░░░░░░░░  44%   n=8    ⚠ thin  (need 12 more)                   │
│  Volatile       —                       n=0    ✕ no data                                │
│  Low Volatility —                       n=3    ⚠ thin                                    │
│                                                                                         │
│  CALLS LEDGER (Mode B)                          STRATEGIES (Mode A)                      │
│  date     instrument  dir  result  ret  regime  · PCR Reversal   bt +0.4R  HIGH         │
│  06-11    BANKNIFTY   ▲   ✓ Correct +1.2 ↓Trend  · Gamma Scalp   bt  —      —            │
│  06-10    NIFTY       ▼   ✗ Wrong  +0.6 →Range   · …                                     │
│  …                                              [ Compare all ▸ ]                        │
└───────────────────────────────────────────────────────────────────────────────────────┘
```
The dashboard *leads with the regime split and the sample sizes*, inheriting the exact
discipline of the 4D scorecard: a high headline over one regime or n<threshold is shown as
**not yet trustworthy**, never hidden.

### 4.3 Backtest Report (L2 — immutable run)

```
┌ Backtest ▸ PCR Reversal ▸ run #84  (BANKNIFTY · 2025-06→2026-06 · OI-driven) ─────────┐
│ status ✓ complete · reproducible (clock seed 84) · 211 trades            [Re-run ▸]    │
├───────────────────────────────────────┬───────────────────────────────────────────────┤
│ EQUITY CURVE (R)                       │ HEADLINE                                       │
│        ╱╲      ╱╲╱╲                     │ Expectancy   +0.34R                            │
│   ╱╲ ╱╯  ╲╱╲ ╱╯    ╲╱╲___                │ Win rate     57%        Profit factor 1.7     │
│  ╱  ╲      max DD −6.2R ↑                │ Max DD       −6.2R      Avg R  +0.34          │
│                                         │ Trades       211        Conf  HIGH (≥100)     │
│ BY REGIME (the real verdict)            │ MFE/MAE      +1.1R / −0.7R                     │
│  Trending Down  72%  +0.61R  n=120 ●    │                                                │
│  Range Bound    44%  −0.12R  n=55  ●    │ TRADES (ledger, virtualized)                   │
│  Trending Up    61%  +0.30R  n=20  ⚠    │ entry      exit   dir  R     regime  reason    │
│  Volatile        —      —     n=0  ✕    │ 06-02 → 06-02  ▼  +1.4  ↓Tr   target           │
│                                         │ 06-03 → 06-03  ▲  −1.0  →Rg   stop             │
│ ⚠ Edge concentrates in Trending Down;   │ …                                              │
│   unproven in Volatile (no samples).    │                                  [Export CSV]  │
└───────────────────────────────────────┴───────────────────────────────────────────────┘
```
Backtest runs are **immutable + reproducible** (deterministic clock seed — reuses the SD-1
determinism muscle), so a stored summary per run is legitimate (unlike live analytics, which
stay derive-on-read). The plain-language caption is descriptive, never prescriptive.

### 4.4 Replay Environment (extends REF-1A + MD-4 + MD-3 panels)

```
┌ Replay ▸ VWAP Reclaim ▸ 2026-06-09 ──────────────────────────────────────────────────┐
│ ◀◀  ◀  ▮▶  ▶  ▶▶     09:47:00   ●━━━━━━━━━━━━○━━━━━━━━  15:30      speed ×4   [live OI▸] │
├───────────────────────────────────────────────────────┬───────────────────────────────┤
│ CANDLES + SIGNALS (lightweight-charts, MD-4)           │ EVENT TIMELINE (REF-1A)        │
│        ▲ entry 18,402                                   │ 09:47 ▲ signal: VWAP reclaim   │
│     ┃┃┃╿     ╿┃                                         │ 09:47 ▸ paper fill +1 @18,402  │
│   ┃╿┃ ┃┃╽┃ ╿┃ ┃╽   ◇ exit 18,455 (+1.0R)                │ 10:20 ◆ OI: fresh put wall ↑   │
│   VWAP ─────────────────────                            │ 10:31 ◇ exit target +1.0R      │
├───────────────────────────────────────────────────────┤ regime: ↓ Trending Down        │
│ OI-MIGRATION PANELS (MD-3 _oi-panels.blade)            │ ─────────────────────────────  │
│ PCR 1.18→1.04  ·  ATM 18,400  ·  walls: P 18,300 C 18,5│ NOTES (Notion inline)          │
└───────────────────────────────────────────────────────┴───────────────────────────────┘
```
Replay is the convergence surface: MD-4 candles + MD-3 OI panels + REF-1A narrative timeline,
with the strategy's signals/paper-fills overlaid and a per-moment regime label.

---

## 5. Mobile wireframes

Mobile is **read-and-monitor**, not authoring (rule-building stays desktop). Single column,
the right-pane inspector becomes a bottom sheet.

```
Validation ▸ @OptionGuru        Strategy ▸ PCR Reversal        Forward ▸ live
┌─────────────────────────┐     ┌─────────────────────────┐    ┌─────────────────────────┐
│ @OptionGuru    Rank #3  │     │ PCR Reversal  ● valid   │    │ ▶ PCR Reversal (paper)  │
│ +0.21R · ◑ MED · n=36   │     │ +0.34R · HIGH · n=211   │    │ day 4 of forward test   │
│─────────────────────────│     │─────────────────────────│    │─────────────────────────│
│ BY REGIME               │     │ [Overview][Rules][BT][▶]│    │ open  BANKNIFTY ▲ +0.6R │
│ ↑Trend ███████░ 68% n14 │     │ EQUITY ╱╲╱╲╱╯           │    │ ───────────────────────  │
│ ↓Trend ██████░░ 61% n11 │     │ DD −6.2R                │    │ FORWARD vs BACKTEST     │
│ →Range ████░░░░ 44% n8⚠ │     │ ↓Tr 72% · →Rg 44%       │    │ exp  +0.29 vs +0.34     │
│ Volat  — no data      ✕ │     │ ⚠ edge in ↓Trend only   │    │ win  55% vs 57%  ✓ holds │
│─────────────────────────│     │─────────────────────────│    │─────────────────────────│
│ [ Calls ]  [ Strategies]│     │  ⌄ swipe up: ledger     │    │  ⌄ paper trades         │
└─────────────────────────┘     └─────────────────────────┘    └─────────────────────────┘
```

UX rationale (mobile): the regime split + sample size are the *first* thing on every object —
the trustworthiness verdict must survive a glance on a phone. Authoring is intentionally
desktop-only; mobile is for checking "did the forward test hold up?" between other things.

---

## 6. Navigation structure (routes & components)

Mounts under the existing `/admin` shell as a `research` prefix; each surface is a full-page
Livewire component (consistent with OiTerminal/PriceTerminal), most on the dark research layout.

```
/admin/research                     Explorer            App\Livewire\Research\Explorer
/admin/research/strategy/{strategy} StrategyDetail      App\Livewire\Research\StrategyDetail
/admin/research/influencer/{handle} InfluencerDashboard App\Livewire\Research\InfluencerDashboard
/admin/research/validation          Leaderboard         App\Livewire\Research\ValidationLeaderboard
/admin/research/backtest/{run}      BacktestReport      App\Livewire\Research\BacktestReport
/admin/research/forward/{session}   ForwardCockpit      App\Livewire\Research\ForwardCockpit
/admin/research/replay/{strategy}   StrategyReplay      App\Livewire\Research\StrategyReplay
/admin/research/compare             CompareScreen       App\Livewire\Research\CompareScreen
/admin/research/datasets            DatasetExplorer     App\Livewire\Research\DatasetExplorer
```
New sidebar group **Research** in `components/app-layout.blade.php`, mirroring the existing
Trading group. The ⌘K palette is a global Alpine component over a lightweight search endpoint.

---

## 7. Database entities

New bounded context **`app/Domain/Research/`**. Trader-authored rows scope by `user_id`;
the influencer catalog + market data are global. (Distinct from the existing user-trading
`strategies` table — these are *research strategy definitions*.)

```
influencers
  id, handle, name, platform('youtube'), channel_url, avatar_url,
  follower_count, cadence_note, created_at                                  (global)

strategy_definitions
  id, influencer_id?(fk, null = user-authored), created_by(user_id, null=global),
  name, instrument_scope(json), timeframe, style(intraday|swing|positional|options),
  description(text, Notion-rich), source_url, source_timestamps(json),
  ruleset(json: {entries[], exits[], risk{}}),         -- structured DSL
  status(draft|encoded|validated), created_at, updated_at

strategy_calls                                          -- Mode B (tracked calls)
  id, influencer_id(fk), instrument, direction(bull|bear), entry_zone, target, stop,
  called_at, source_url, captured_at,
  price_at, ret_30m, ret_close, mfe, mae, regime, result(Correct|Incorrect|Flat|Pending)
  -- forward outcomes mirror ValidationOutcome; regime via RegimeClassifier

backtest_runs                                           -- immutable + reproducible
  id, strategy_definition_id(fk), instrument, timeframe, period_start, period_end,
  params(json), clock_seed, provider('fake'|'smartapi'|'oi'),
  status(queued|running|complete|failed), created_at, completed_at

backtest_trades                                         -- per-trade ledger
  id, backtest_run_id(fk), instrument, direction, entry_at, entry_px, exit_at, exit_px,
  qty, pnl, r_multiple, mfe, mae, regime, exit_reason(target|stop|time|signal)

backtest_metrics                                        -- snapshot per run (run is immutable)
  backtest_run_id(fk), trades, win_rate, expectancy_r, profit_factor, max_dd_r,
  avg_r, mfe_avg, mae_avg, by_regime(json), confidence_tier

forward_tests
  id, strategy_definition_id(fk), created_by(user_id), started_at, status(live|stopped),
  paper_capital, notes
forward_test_trades
  id, forward_test_id(fk), … (same shape as backtest_trades, accrued live)

strategy_validation  (DERIVE-ON-READ, no table)        -- the scorecard rollup
  per strategy/influencer: blends backtest_metrics + forward_test results + calls,
  regime-split + confidence tier, computed by a ValidationScorecard service
```

**Reuse, do not duplicate:**
- `RegimeClassifier` (4D) tags every call / backtest-trade with its regime.
- The 4D **research thresholds** (pattern ≥50, regime ≥20 sessions, bucket ≥30) and the
  **statistical-confidence tiers** govern when an edge is "trustworthy" here too.
- `CommentaryValidation::forwardReturns` + the 0.1% deadband score Mode-B calls.
- `MarketDataProviderInterface` (per `docs/marketdataarchitecture.md`) feeds the backtest
  engine candles — `fake` | `smartapi` | an `oi` provider over the option-chain warehouse.
- MD-4 `lightweight-charts`, MD-3 `_oi-panels`, REF-1A timeline render the Replay surface.

---

## 8. Backtest engine (architecture sketch — design only)

```
StrategyDefinition.ruleset ─┐
                            ▼
   BacktestEngine.run(strategy, instrument, period, provider)
     for each bar from MarketDataProviderInterface:           (seam-first; deterministic)
        evaluate entries → open paper position(s)
        manage exits (target/stop/time/signal)
        on close → backtest_trade { r, mfe, mae, regime=RegimeClassifier::classify(...) }
     → persist backtest_run + trades + metrics(by_regime, confidence_tier)
```
Deterministic (`DeterministicClock`, `clock_seed`) so a run is reproducible and a stored
`backtest_metrics` snapshot is sound. Regime-tags each trade so the report leads with the
regime split. Forward testing is the *same* evaluator pointed at live captures instead of
historical bars — backtest and forward share one engine, which is what makes the overfit
comparison (J3) honest.

---

## 9. Reconciliation — what's buildable now vs blocked (binding)

Mirrors the seam-first rule in `docs/marketdataarchitecture.md`. **Be honest about the data
floor before building screens:**

| Capability | Data needed | Status today |
|---|---|---|
| **Mode B — tracked calls** | dated calls + forward price (front-future) | **Buildable now** — live capture already produces forward returns + regime |
| **OI-driven backtests** | option-chain warehouse (1yr bhavcopy + forward) | **Buildable now** — MD-2 warehouse exists |
| **Price-candle backtests** (VWAP, gaps, MAs) | historical intraday candles | **Blocked** — SmartAPI historical key / vendor pending (MFE-2 + marketdataarchitecture finding) |
| **Regime-conditioned trust** | ≥20 sessions/regime, ≥50 samples | **Accruing** — 0 Trending-Up / 0 Volatile today (4D coverage) |

**Recommended sequencing:**
1. **Influencer catalog + Mode-B call tracking + Validation Dashboard** (reuses everything; ships the headline value first).
2. **OI-driven Backtesting Workspace** against the warehouse (proves the engine + report).
3. **Strategy Explorer / Compare / Datasets** (the library shell over 1+2).
4. **Forward Cockpit + Replay** (engine reuse; richest UI, lowest marginal risk once 2 exists).
5. **Price-candle backtests** — unblock when a historical-candle source lands; *no screen
   rework needed* because the engine consumes `MarketDataProviderInterface`.

This keeps faith with the current owner directive (collect regime data, don't over-build): the
first deliverable is mostly *reuse + one new domain*, and it makes the growing dataset directly
valuable by turning it into influencer verdicts.

---

## 10. UX rationale (why these choices)

- **Notion library, not a broker terminal.** One focused object + inspector + notes beats a
  dense multi-panel cockpit for *research* (the user is deciding what to trust, not scalping).
- **Bloomberg ⌘K command line, democratized.** Power-user speed without the $24k/yr opacity.
- **TradingView-grade chart only where it earns it** (Replay/Backtest), via the MD-4
  `lightweight-charts` already bundled — not on catalog screens that don't need it.
- **Trust is the product, so trust is the UI.** Every object leads with regime-split accuracy +
  sample size + confidence tier; a high headline over thin/one-regime data renders as "not yet
  trustworthy," never as a green number. This is the 4D discipline applied to external strategies.
- **Descriptive, never prescriptive copy** — the forbidden-vocabulary guard extends to these
  surfaces; the workspace *shows evidence*, it does not tell the trader what to do.
- **Backtest = forward (one engine).** Sharing the evaluator is what makes the overfit
  comparison meaningful and stops the classic curve-fit lie.
- **Honest data floor.** Screens that can't be backed by data yet are shown as such (Datasets
  coverage matrix), rather than rendering confident-looking empty backtests.

---

## 11. Open product questions (for the owner)

1. **Mode-B call sourcing** — manual entry, or scrape/transcribe YouTube? Manual first is the
   honest MVP (and avoids ToS/transcription risk); automation is a later accelerant.
2. **Instrument scope for v1** — keep to the existing watch set (NIFTY/BANKNIFTY/FINNIFTY +
   MCX), where data already accrues, before promising equities/crypto.
3. **Public vs private** — is the influencer leaderboard a shareable/marketing asset, or an
   internal research tool first? (Changes auth + caching, not the design.)
4. **Historical-candle decision** — the §9 blocker; the single biggest unlock for Mode-A price
   strategies. Same open decision as `docs/marketdataarchitecture.md`.

> This is a design document — **no code has been written.** It is scoped so the first shippable
> slice (influencer catalog + Mode-B validation) is mostly reuse of shipped machinery, with the
> heavy backtest engine sequenced behind a clear data-availability gate.
