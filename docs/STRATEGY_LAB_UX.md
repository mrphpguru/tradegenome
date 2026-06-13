# Strategy Lab — UX Design (no implementation)

> **Status: design complete, no code.** Pillar 3 (Strategy Validation). The
> Strategy Lab is the **primary operational interface** for the Mode-A engine:
> Strategy Registry, Backtesting, Forward Testing, Capital Simulation, and
> Strategy Comparison. After design approval → implement (Livewire 3 on the
> AdminLTE 3 + Tailwind shell, mounted under `/admin/lab`).
>
> **Iron rule:** every surface below is backed by an output the engine already
> produces. §0 is the capability ledger that enforces it — nothing is drawn that
> the pipeline can't fill, and §0.2 lists what is deliberately absent so the UI
> can't quietly imply a metric we don't compute.

---

## 0. Capability ledger (what the UI is allowed to show)

### 0.1 Real, backed surfaces

| UI element | Backed by |
|---|---|
| Registry rows, definition panel, ruleset render | `StrategyDefinition` (name, instrument_scope, timeframe, style, status, ruleset JSON, source_url, claim in metadata) |
| Rule builder palette | DSL only: indicators `ema/sma/rsi/vwap/atr`; ops `gt/lt/gte/lte/crosses_above/crosses_below`; `consecutive`; barriers `stop/target` (`points/pct/atr×mult`), `time`; `direction` |
| Data coverage badge | `DatasetGateway::coverage()` vs `DEFAULT_MIN_COMPLETENESS` (95%) |
| Signals panel | `SignalReport` — count, signals/month, first/last |
| Trades panel | `EvaluationReport` — entries, exits, open-at-end, avg/min/max holding bars |
| Outcomes panel + per-trade table | `BacktestReport` / `TradeOutcome` — return %, MFE %, MAE %, holding bars, exit reason; avg/min/max |
| Capital hero + curve chart + costs | `SimulationReport` — gross/net final & return %, gross/net max DD, net CAGR-style, ruin, `grossCurve`/`netCurve` arrays, per-component costs, `costDragPct()` |
| Forward status, snapshots, deviation, open position | FT-1 `forward_tests` + append-only `forward_test_snapshots` (designed) |
| Compare table | one `SimulationReport`+`BacktestReport` per strategy, same window/costs |

### 0.2 Deliberately absent (do NOT render — the engine doesn't compute these)

Win rate · profit factor · expectancy · Sharpe/Sortino · benchmark comparison ·
regime breakdown (Mode-A trades carry no regime) · parameter optimization /
sweeps · AI suggestions · a single composite "strategy score". Comparison is
**descriptive columns with Gross % and Net % side by side**, never a ranking
number. (These guardrails mirror the analytics descriptive-only invariants.)

---

## 1. Information architecture

Three first-class objects + two cross-cutting views:

```
Strategy (StrategyDefinition)         ← durable; the registry unit
  ├── Backtest run                    ← ephemeral, derive-on-read (no storage)
  │     └── stages: Signals → Trades → Outcomes → Capital
  └── Forward Test (deployment)       ← durable; frozen ruleset + baseline
        └── Snapshot ledger           ← append-only daily performance

Compare        ← view across N Strategies (one shared window + cost model)
Registry/Home  ← the index over all Strategies + active Forward Tests
```

A **Backtest** is a computation, not a saved entity — it re-runs on demand
(consistent with the engine's pure/derive-on-read stance). A **Forward Test** is
the only durable *result* object (its snapshots persist). The IA makes that
distinction visible: backtests live *inside* a strategy as a re-runnable page;
forward tests are listed at home because they have persistent state.

---

## 2. Navigation

- **Sidebar** gains one Pillar-3 section, **"Strategy Lab"**, with children
  **Home** and **Compare** (AdminLTE treeview, same pattern as existing
  `/admin` entries). Everything else is reached by drilling in.
- **Breadcrumb** carries depth: `Strategy Lab / EMA Triple Trend / Backtest`.
- **In-workspace tabs** on a strategy: `Overview · Backtest · Forward Test`
  (these route to `…/strategies/{id}`, `/backtest`, `/forward` — real URLs, not
  client-only tabs, so they're deep-linkable and back-button-correct).
- **Primary actions** are always top-right of their surface: `New Strategy`
  (home), `Run Backtest` (backtest), `Deploy` / `Pause` / `Stop` (forward),
  `Compare selected` (home/registry).

---

## 3. Page hierarchy

| Route | Livewire component | Purpose |
|---|---|---|
| `/admin/lab` | `Lab\StrategyLabHome` | registry + active forward tests |
| `/admin/lab/strategies/new` | `Lab\StrategyEditor` | DSL builder (create) |
| `/admin/lab/strategies/{id}` | `Lab\StrategyDetail` | Overview (definition, coverage, claim) |
| `/admin/lab/strategies/{id}/edit` | `Lab\StrategyEditor` | DSL builder (edit) |
| `/admin/lab/strategies/{id}/backtest` | `Lab\BacktestPage` | run + 4-stage results |
| `/admin/lab/strategies/{id}/forward` | `Lab\ForwardTestPage` | deploy + snapshots + deviation |
| `/admin/lab/compare` | `Lab\ComparePage` | cross-strategy table |

---

## 4. Strategy Lab — Home

```
┌─ Strategy Lab ───────────────────────────────────────────[ + New Strategy ]─┐
│                                                                              │
│  STRATEGIES                                              [ Compare selected ]│
│  ┌──┬───────────────────┬───────────┬────────┬──────────┬──────────────────┐│
│  │☐ │ Name              │ Instr·TF  │ Status │ Data      │ Forward          ││
│  ├──┼───────────────────┼───────────┼────────┼──────────┼──────────────────┤│
│  │☑ │ EMA Triple Trend  │ NIFTY·m1  │ Active │ ●95%+ ok │ ▶ live  net −3.1%││
│  │☑ │ RSI Mean-Revert   │ NIFTY·m1  │ Draft  │ ●95%+ ok │ — not deployed   ││
│  │☐ │ VWAP Reclaim      │ NIFTY·m1  │ Draft  │ ⚠ no vol │ — not deployed   ││
│  │☐ │ ORB 15m           │ NIFTY·m1  │ Draft  │ ⛔ DSL gap│ —                ││
│  │☐ │ NatGas Trend      │ NATGAS·d1 │ Draft  │ ⛔ no data│ —                ││
│  └──┴───────────────────┴───────────┴────────┴──────────┴──────────────────┘│
│   Row click → detail.  "Data" = coverage/expressibility screen (study §1).   │
│                                                                              │
│  ACTIVE FORWARD TESTS                                                        │
│  ┌────────────────────┬───────────┬──────────────┬───────────┬────────────┐ │
│  │ Strategy           │ Deployed  │ Trades→date  │ Net return│ Feed       │ │
│  ├────────────────────┼───────────┼──────────────┼───────────┼────────────┤ │
│  │ EMA Triple Trend   │ 8d ago    │ 41           │ −3.1%     │ ● fresh    │ │
│  └────────────────────┴───────────┴──────────────┴───────────┴────────────┘ │
└──────────────────────────────────────────────────────────────────────────────┘
```

- **Registry** lists every `StrategyDefinition`. The **Data** column runs the
  study's coverage + expressibility screen so blocked strategies (ORB DSL gap,
  NatGas data gap, VWAP no-volume caveat) are visible *before* a wasted run.
- The **Forward** column shows persisted state only (net % from the latest
  snapshot). Backtest results are NOT shown here — they're ephemeral; home never
  implies a stored backtest number.
- Checkbox select → **Compare selected** (≥2 runnable strategies).
- **Active Forward Tests** surfaces the only durable results, with a **feed
  freshness** dot (FT-1's hard dependency — stale feed must be visible).

---

## 5. Strategy detail workspace

```
Strategy Lab / EMA Triple Trend
┌──────────────────────────────────────────────────────────────[ Edit ][ ⋯ ]─┐
│ EMA Triple Trend          NIFTY · m1 · Bull · Active                          │
│ Claim: "trend-following edge"   Source: house                                 │
├─[ Overview ]─[ Backtest ]─[ Forward Test ]───────────────────────────────────┤
│                                                                              │
│  DEFINITION                              DATA COVERAGE                        │
│  Indicators                              NIFTY m1                             │
│   • ema5  = EMA(close,5)                 ●  7,500 bars                        │
│   • ema20 = EMA(close,20)                   2026-05-14 → 06-11               │
│   • ema50 = EMA(close,50)                   completeness 98%  ✓ runnable      │
│  Entry  (ALL)                                                                 │
│   • close > ema5                         EXPRESSIBILITY                       │
│   • close > ema20                        ✓ all rules supported by the engine  │
│   • close > ema50                                                            │
│  Exit                                    LATEST RESULT (forward, 8d)          │
│   • 2 consecutive closes < ema5          gross +0.4%  ·  net −3.1%            │
│                                          [ Run backtest → ]  [ Forward → ]    │
└──────────────────────────────────────────────────────────────────────────────┘
```

- The **ruleset renders human-readable** straight from the DSL (indicators,
  entry/exit trees) — the same JSON the engine parses, no parallel definition.
- **Coverage** and **Expressibility** are the study screens, inline. A blocked
  strategy shows the gap here and disables Run.
- **Latest result** prefers persisted forward data; if none, shows "Run backtest
  to see results" (never a stale/implied number).
- `[ ⋯ ]` = duplicate / archive / change status (state-machine transitions).

---

## 6. Backtest page

```
Strategy Lab / EMA Triple Trend / Backtest
┌─ RUN ────────────────────────────────────────────────────────────[ Run ▶ ]─┐
│ Window [2026-05-14]→[2026-06-12]  Gran (m1)  Capital ₹[100,000]              │
│ Costs  Brokerage ₹[20]/order  Exch [0.5]bps  STT [1.25]bps  Slip [1.0]bps   │
└──────────────────────────────────────────────────────────────────────────────┘
┌─ CAPITAL (the headline) ─────────────────────────────────────────────────────┐
│   GROSS  ₹101,249  (+1.25%)   maxDD 1.37%        ┌────────────────────────┐   │
│   NET    ₹ 74,558  (−25.44%)  maxDD 25.81% ⚠     │  ╱╲   gross ───        │   │
│   net CAGR-style −97.5%   ·   no ruin             │ ╱  ╲╲  net  ───       │   │
│                                                   │      ╲╲___            │   │
│   Cost drag ₹26,691  =  21× gross profit          └────────────────────────┘   │
│   Brokerage ₹14,840 · Exch ₹2,788 · STT ₹3,486 · Slippage ₹5,577              │
└──────────────────────────────────────────────────────────────────────────────┘
┌─ SIGNALS ────────────┬─ TRADES ─────────────┬─ OUTCOMES ─────────────────────┐
│ 577 signals          │ 372 entries          │ avg ret  +0.004%  (−1.13…+0.98)│
│ ~29 / day            │ 371 exits  (1 open)  │ avg MFE  +0.089%               │
│ first 05-14 09:50    │ hold avg 8.1 bars    │ avg MAE  −0.050%               │
│ last  06-11 15:10    │ min 2 · max 39       │                               │
└──────────────────────┴──────────────────────┴────────────────────────────────┘
┌─ TRADES (371) ───────────────────────────────────────────────[ csv ][ ▾ ]──┐
│ Dir  Entry              In       Exit               Out     Ret%  MFE  MAE  R│
│ Bull 05-14 09:50  24,812  05-14 10:04  24,798  −0.06 0.12 −0.21 Signal      │
│ …                                                                          │
└──────────────────────────────────────────────────────────────────────────────┘
```

- **Controls = exactly the `strategy:simulate` flags** (window, granularity,
  capital, the four costs). Nothing more — no optimizer.
- **Capital is the hero, gross vs net always paired**, with the **gross/net
  capital curve** (the real `grossCurve`/`netCurve` arrays) and the cost
  breakdown beneath — the cost gap is the whole point.
- The three stage panels (Signals / Trades / Outcomes) expose every other DTO
  field. The **per-trade table** is `TradeOutcome[]` (sortable, CSV export).
- Re-running with new inputs just re-renders — backtests are ephemeral.

---

## 7. Forward test page

**Not deployed** → a deploy form (freezes ruleset + captures baseline):
```
┌─ DEPLOY FORWARD TEST ───────────────────────────────────────────[ Deploy ]─┐
│ Freezes the current ruleset & cost model, captures the in-sample backtest    │
│ as the baseline, then tracks live candles forward.                           │
│ Capital ₹[100,000]   Costs (default ▾)   Baseline window [last 30d backtest] │
│ ⓘ Forward testing needs the candle feed running — see feed health after.     │
└──────────────────────────────────────────────────────────────────────────────┘
```

**Deployed:**
```
Strategy Lab / EMA Triple Trend / Forward Test
┌──────────────────────────────────────────────────[ Pause ][ Stop ]──────────┐
│ ● ACTIVE · deployed 8d ago · last advanced 2026-06-13 15:45 IST              │
│ FEED  ● fresh — 2,140 bars evaluated, completeness 97%                       │
├─ CURRENT (latest snapshot) ──────────────┬─ vs BACKTEST BASELINE ───────────┤
│ Signals→date     63                       │            live    expected  Δ   │
│ Trades completed 41                       │ trades/day 5.1     6.4      −1.3 │
│ Open position    Bull @ 24,910 (3 bars)   │ avg ret %  −0.01   +0.004   −0.01│
│ Net  ₹96,900  (−3.1%)   maxDD 4.2%        │ net ret %  −3.1    (in-samp) —   │
│ Gross ₹100,420 (+0.4%)                    │  n=41 live — read with caution    │
├──────────────────────────────────────────┴──────────────────────────────────┤
│ NET CAPITAL OVER TIME (snapshot ledger)                                       │
│ ₹100k┤●─●─●╲                                                                  │
│      │      ╲●─●╲   ●─●                                                        │
│  ₹96k┤          ╲●─●                                                          │
│      └─ 06-06 ─────────────── 06-13 ──                                        │
└──────────────────────────────────────────────────────────────────────────────┘
```

- **Current** = the latest `forward_test_snapshots` row: signals/trades to date,
  **open position** card, gross/net/maxDD.
- **Deviation** = live vs the frozen baseline, **with live n shown and a "read
  with caution" note** (FT-1 risk 5 — early deviation is noise; descriptive
  only, no "underperforming" judgment).
- **Net capital over time** plots the snapshot ledger (the only durable
  performance history).
- **Feed health** is first-class (FT-1's hard dependency): bars evaluated +
  completeness; a stale feed shows amber/red, not silence.
- Lifecycle buttons are **state-machine** transitions.

---

## 8. Compare page

```
Strategy Lab / Compare
┌─ SETUP ──────────────────────────────────────────────────────────[ Run ▶ ]─┐
│ Strategies: [EMA Triple Trend ✕][RSI Mean-Revert ✕][+ add]                    │
│ Held constant →  Window [2026-05-14…06-12]   Costs (default ▾)                │
└──────────────────────────────────────────────────────────────────────────────┘
┌─ RESULTS (same window, same costs) ──────────────────────────────────────────┐
│ Strategy          Sig  Trd  Hold  AvgRet  Gross%   NET%    NetDD  Drag  Verdict│
│ EMA Triple Trend  577  371  8.1   +0.004  +1.25   −25.44   25.8   21×   gross+/net−│
│ RSI Mean-Revert   120   58  14.2  +0.031  +1.80   − 6.40    9.1    4×   gross+/net−│
│ VWAP Reclaim       —    —    —      —       —        —       —      —    ⚠ no volume│
│ ORB 15m            —    —    —      —       —        —       —      —    ⛔ DSL gap  │
│                                                                              │
│ NET CAPITAL CURVES (overlaid)        ┌───────────────────────────────────┐  │
│                                      │ EMA ╲▁▁          RSI ╲▁            │  │
│                                      └───────────────────────────────────┘  │
└──────────────────────────────────────────────────────────────────────────────┘
```

- The **study comparison format**: identical columns, **Gross % and Net %
  adjacent**, no composite score. Each row is a real `SimulationReport`.
- **Verdict** uses the study's descriptive taxonomy (`gross+/net−`, `no edge`,
  `insufficient data n=X`, `unverifiable`). Blocked strategies occupy a row with
  their gap, never fabricated cells.
- Overlaid **net capital curves** (real arrays) for visual comparison.
- Window + cost model are **held constant across all rows** — the only fair
  comparison the engine supports.

---

## 9. Mobile adaptation

AdminLTE collapses the sidebar to a hamburger; Tailwind responsive stacking
(same approach as the CAL-1A calendar's vertical stack):

- **Home / Compare tables → card lists.** Each registry row becomes a card
  (name, instr·TF, status, data badge, forward chip). The compare table becomes
  stacked per-strategy cards with the **Gross/Net pair kept on one line** (the
  one comparison that must never wrap).
- **Backtest:** run controls collapse into a top **drawer** ("Run setup ▾"); the
  **Capital hero stays first and full-width**, curve chart full-width below,
  stage panels stack, per-trade table becomes a horizontally-scrollable region
  (or card list) — outcomes summary shown before the raw rows.
- **Forward test:** status + feed health pinned top; Current and Deviation stack;
  the ledger chart is full-width; **Pause/Stop in a sticky bottom action bar**.
- **Charts** render the same curve arrays at reduced density (fewer x-labels);
  no horizontal scrolling of charts.
- Touch targets ≥44px; primary action (`Run`/`Deploy`) is a sticky bottom button
  on each page.

---

## 10. Build notes & open decisions (for after approval)

- **One new front-end concern: charting.** The capital/ledger curves are the
  only genuinely new UI primitive (everything else is tables/cards on the
  existing shell). Decide the lightweight approach (inline SVG vs a small chart
  lib) at implementation — the data is just `float[]`.
- **Strategy editor depth.** §0.1 limits the builder palette to real
  indicators/operators; a raw-JSON editor with live validation is the honest
  fallback for power users. A full visual rule-tree builder is optional polish,
  not required for capability parity.
- **Backtest result caching.** Backtests are ephemeral by design; if re-running
  on every visit proves heavy in practice, a per-(strategy, window, costs)
  memo is an option — but it is *not* in this design (keeps the derive-on-read
  invariant intact).
- **Forward test depends on the candle feed** (FT-1) — the Forward page must
  degrade gracefully (feed-health amber/red) rather than show stale numbers as
  current.

**No implementation, no new engine capabilities** (brief). Next: review →
implement the Livewire components against the routes in §3.
