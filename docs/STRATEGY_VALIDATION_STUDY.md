# Strategy Validation Study — Framework (no code)

> **Status: framework + registry, no implementation.** Pillar 3 (Strategy
> Validation). Purpose: stress-test the completed Mode-A pipeline
> (`signals → evaluate → backtest → simulate`) against multiple real strategies
> *before* building anything further (incl. Forward Test). The most valuable
> output of a stress test is an honest map of what the engine can and cannot do
> yet — that map is §6.

## The pipeline under test

One Strategy DSL path, four read-only commands over real candles via
`DatasetGateway`:

| Stage | Command | Produces |
|---|---|---|
| Signals | `strategy:signals` | entry edges, signal density |
| Trade events | `strategy:evaluate` | entries/exits, holding bars |
| Outcomes | `strategy:backtest` | return %, MFE %, MAE % per trade |
| Capital | `strategy:simulate` | gross vs net curves, max DD, CAGR-style, costs |

A study runs one strategy through all four and records the result.

---

## 1. Study framework

A **study** is a fixed, repeatable protocol applied identically to every
strategy so results are comparable:

1. **Register** the strategy (§2) — frozen DSL ruleset + its *claim* + scope
   (instrument, granularity, window).
2. **Coverage check** — does `DatasetGateway` have ≥ `DEFAULT_MIN_COMPLETENESS`
   (95%) candles for the scope? If not → status `blocked (data)`, stop.
3. **Expressibility check** — does the DSL cover every rule? If not → status
   `blocked (DSL gap)`, record the missing capability, stop.
4. **Run** the four stages over the *same* window with the *same* default cost
   model (§4) unless the claim specifies otherwise.
5. **Record** the full metric set (§4) into the comparison table (§3).
6. **Adjudicate the claim** (§5) — descriptive verdict, sample size shown.

Invariants (inherited from the codebase): read-only; `user_id`-scoped;
descriptive language only (no causal/judgmental words); sample size always
prominent; **in-sample** — a study backtest is not proof of a live edge, only a
necessary screen before forward testing (FT-1).

---

## 2. Strategy registry template

Each registry entry is the unit of input. Runnable entries can be seeded as
`strategy_definitions` rows; blocked ones are recorded with their gap.

```
- name:           <string>
  claim:                          # the assertion being tested
    source:       <who/where>
    metric:       <e.g. "70% win rate", "2% / day", "trend-following edge">
  instrument:     <NIFTY | NATURALGAS | …>
  granularity:    <m1 | m5 | m15 | h1 | d1>
  direction:      <bull | bear>
  window:         <from → to>
  cost_model:     <default | overrides>
  ruleset:        <DSL JSON: indicators, entry, exit>
  status:         <runnable | blocked (data) | blocked (DSL gap)>
  notes:          <what this exercises that prior strategies didn't>
```

### The five example strategies

**A · EMA trend (EMA Triple Trend)** — `runnable` (already validated; the
reference case).
```json
{
  "indicators": {"ema5":{"fn":"ema","input":"close","period":5},
                 "ema20":{"fn":"ema","input":"close","period":20},
                 "ema50":{"fn":"ema","input":"close","period":50}},
  "entry": {"all":[{"left":"close","op":"gt","right":"ema5"},
                   {"left":"close","op":"gt","right":"ema20"},
                   {"left":"close","op":"gt","right":"ema50"}]},
  "exit":  {"any":[{"consecutive":{"bars":2,"condition":{"op":"lt","left":"close","right":"ema5"}}}]}
}
```
Scope NIFTY m1. Result on record: gross +1.25% → **net −25.44%** (cost-dominated).

**B · RSI mean-reversion** — `runnable`. Exercises `rsi`, `crosses_above` with a
**literal** right-hand side, and a percent stop (untested on real data).
```json
{
  "indicators": {"rsi14":{"fn":"rsi","input":"close","period":14}},
  "entry": {"all":[{"left":"rsi14","op":"crosses_above","right":30}]},
  "exit":  {"signal":{"any":[{"left":"rsi14","op":"crosses_above","right":70}]},
            "stop":{"pct":0.5}}
}
```
Scope NIFTY m1, direction bull (buy the reclaim out of oversold).

**C · VWAP reclaim** — `runnable, with a data caveat`. Exercises the
session-anchored `vwap` indicator and `crosses_below` exits.
```json
{
  "indicators": {"vwap":{"fn":"vwap"}},
  "entry": {"all":[{"left":"close","op":"crosses_above","right":"vwap"}]},
  "exit":  {"signal":{"any":[{"left":"close","op":"crosses_below","right":"vwap"}]}}
}
```
Scope NIFTY m1. **Caveat:** NIFTY is an *index*, not a traded instrument — its
candle volume is absent/synthetic, so VWAP degenerates toward a typical-price
average. VWAP is only meaningful on a **traded** instrument (a future); this is
a data-validity finding, not a code bug (see §6).

**D · ORB (Opening Range Breakout)** — `blocked (DSL gap)`. The entry references
the high/low of the session's opening range (e.g. first 15 min), which the
IndicatorEngine **cannot express today**. Intended ruleset, to show the gap:
```json
{
  "indicators": {"orh":{"fn":"orb_high","window":15},   // ← orb_high / orb_low NOT IMPLEMENTED
                 "orl":{"fn":"orb_low","window":15}},
  "entry": {"all":[{"left":"close","op":"crosses_above","right":"orh"}]},
  "exit":  {"signal":{"any":[{"left":"close","op":"crosses_below","right":"orl"}]},
            "time":{"bars":75}}
}
```
**Gap:** needs a session-anchored opening-range indicator (`orb_high(window)` /
`orb_low(window)`) — directly analogous to how `vwap` already resets per
calendar day. This is the cleanest stress-test finding: a whole strategy
*class* (intraday breakout) is currently inexpressible.

**E · Natural Gas trend** — `blocked (data)`. The ruleset is fully expressible
(it exercises the **ATR-based stop/target** barriers, which my code supports but
no study has yet run on real data, plus the **MCX front-contract** path), but
no NATURALGAS candles are ingested.
```json
{
  "indicators": {"ema20":{"fn":"ema","input":"close","period":20},
                 "ema50":{"fn":"ema","input":"close","period":50},
                 "atr14":{"fn":"atr","period":14}},
  "entry": {"all":[{"left":"close","op":"gt","right":"ema20"},
                   {"left":"ema20","op":"gt","right":"ema50"}]},
  "exit":  {"stop":{"atr":"atr14","mult":2.0},
            "target":{"atr":"atr14","mult":3.0},
            "time":{"bars":10}}
}
```
Scope NATURALGAS d1, `contract_expiry=front`. **Gap:** ingest NATURALGAS daily
candles (`dataset:ingest-candles`) before this can run.

---

## 3. Result comparison format

**Cross-strategy table** — one row per study, identical columns, so strategies
stack rank descriptively (never a single "score"):

| Strategy | Instr · TF | Window | Signals | Trades | Avg hold | Avg ret % | Avg MFE/MAE % | Gross % | **Net %** | Net maxDD % | Cost drag (× gross) | Verdict |
|---|---|---|---|---|---|---|---|---|---|---|---|---|

The **headline pair is always Gross % and Net %** side by side — the cost gap is
the story. Blocked strategies appear with their gap in the Verdict column rather
than fabricated numbers.

**Per-strategy one-pager** — the claim, the four-stage output, the gross/net
curves summary, the cost breakdown (brokerage / exchange / STT / slippage), and
the §5 verdict with sample size.

---

## 4. Metrics to capture

Everything the pipeline already emits — nothing new computed:

- **Signals** (`SignalReport`): signal count, signals/month, first/last.
- **Trades** (`EvaluationReport`): entries, exits, open-at-end, avg/min/max
  holding bars.
- **Outcomes** (`BacktestReport`): per-trade return %, MFE %, MAE %; their
  avg/min/max.
- **Capital** (`SimulationReport`): gross & net final / return %, gross & net
  max drawdown %, net CAGR-style, ruin flag.
- **Costs** (`SimulationReport`): total + per component (brokerage, exchange,
  STT, slippage), cost drag (× gross profit), brokerage share.
- **Provenance**: window, bar count, completeness %, frozen ruleset, cost model.

These are descriptive distributions, **not** profit factor / win rate /
expectancy / equity-vs-benchmark — those remain out of the Mode-A scope.

---

## 5. Process for evaluating strategy claims

A claim (e.g. an influencer's "ORB gives 70% accuracy", or "this EMA system
prints money") is confronted with data, not opinion:

1. **State the claim** verbatim + source + the metric it asserts.
2. **Screen expressibility & data** (§1.2–1.3). A claim that can't even be
   encoded or has no data is `unverifiable` — and *that itself is the finding*.
3. **Run** the pipeline on the claimed instrument/timeframe.
4. **Confront gross vs net.** The decisive question is almost always *does the
   edge survive costs?* — the EMA case (gross-positive, net-negative) is the
   template.
5. **Assign a descriptive verdict:**
   - `net-positive (in-sample)` — survives costs in-sample; candidate for FT-1.
   - `gross-positive / net-negative` — real pattern, killed by costs.
   - `no edge` — gross flat/negative.
   - `insufficient data (n=X)` — too few trades to say anything.
   - `unverifiable` — not expressible (DSL gap) or no data.
6. **Caveat every verdict:** in-sample only; sample size shown; a passing
   in-sample screen is *necessary, not sufficient* — only FT-1 forward testing
   addresses out-of-sample persistence. No causal or judgmental language.

---

## 6. What this stress test reveals (engine readiness)

Running the five examples against today's engine surfaces a concrete punch list
— the real payoff of doing the study before more building:

| Example | Status | Exercises / Gap |
|---|---|---|
| A · EMA trend | ✅ runnable | reference case (validated) |
| B · RSI | ✅ runnable | `rsi`, `crosses_above` literal RHS, **percent stop** — first real-data run |
| C · VWAP | ⚠️ runnable, caveat | session `vwap`; **index has no real volume → VWAP only valid on a traded future** |
| D · ORB | ⛔ DSL gap | needs `orb_high/orb_low` session-anchored indicators (a whole intraday-breakout class is inexpressible) |
| E · Natural Gas | ⛔ data gap | needs NATURALGAS candles; would first exercise **ATR stop/target** + **MCX front contract** on real data |

**Punch list (in priority order), all deferred — this phase is the study, not
the fix:**
1. **Opening-range indicator** (`orb_high`/`orb_low`, session-anchored like VWAP)
   — unblocks an entire strategy class.
2. **Tradable-instrument coverage** — VWAP/volume strategies need futures
   candles, not the index; pick a traded proxy (NIFTY FUT) for volume-based
   rules.
3. **NATURALGAS (and broader MCX) candle ingestion** — unblocks example E and
   the first real-data test of ATR barriers + front-contract stitching.
4. **Confirm crosses/percent-stop/ATR-barrier behaviour on real data** — these
   code paths are unit-tested but have only ever run on synthetic bars; examples
   B and E are their first contact with real candles.

---

**No implementation, no UI, no Forward Test coding in this phase** (brief). Next:
review this framework, decide the punch-list order, then either extend the
engine (items 1–3) or run the runnable studies (A/B/C) as the first real
multi-strategy comparison.
