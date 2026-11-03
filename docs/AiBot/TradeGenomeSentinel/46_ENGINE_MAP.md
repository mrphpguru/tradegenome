# 46 · Engine map — which structure engine drives what (Sentinel markets and the experiment)

Status as of **2026-11-03**: **gold, natural gas, silver and crude all run struct-0.1 live on main** (owner: all four
behave the same, ports 8766, 8768, 8772, 8774). The silver column below describes `feat/silver` / `feat/crude` only:
naming-0.1 is not on main. Keep this file current whenever an engine is switched anywhere: it is the one place that
answers "which engine is this on?". Each page also says it: the **Bias · multi-timeframe** panel ends with an
**Engine:** line (main `d311e9f`).

## 1 · The engines (glossary)

| Engine / version | What it is | Code | Branch | Status |
|---|---|---|---|---|
| **struct-0.1** | **Old engine.** 2-left / 2-right swings; a close beyond the latest confirmed swing is a break (BOS / CHoCH / MSS); trend states UNKNOWN / BULLISH / BEARISH / TRANSITION_*; **no protected level** | `state/structure.py`, `state/structure_events.py` | main | **Live** for gold and natural gas |
| struct-0.2 | struct-0.1 + CHoCH origin / confirming levels, internal breaks with ATR significance | `state/structure_events_v2.py` | main | Display only (proposed); not a trade input |
| regime-0.2 | Regime labels (trending / ranging / transition / unknown) built **from struct-0.1**, 4H / 1H / 15M | `facts/regime.py` | main | **Live** (bias votes of gold, natural gas) |
| regime-0.3 | regime-0.2's rules over 5M / 15M / 30M / 1H / 4H | `facts/regime.py`, `observer_mtf.py` | main | **Live** (30M / 5M rows of the bias panel) |
| **trader-structure-0.2** | **New engine.** Break-based protected level (the level drawn is the level tested), F-1 failed-break correction (8 candles), F-2 carried sessions, sweeps, real range state, gap reset | `state/trader_structure.py` | exp/structure-15m, **feat/silver** | Live on the labeller; **silver's bias** (feat/silver) |
| **regime-n0.1** | Regime labels built **from trader-structure-0.2**: unknown, transition_up / _down (a reversal still in its F-1 window), ranging, trending_up / _down, + protected levels | `facts/regime_naming.py` | **feat/silver** | Silver's bias panel and votes |
| **swing-naming-0.1** | Swing names (HH? / HL? / LH? / LL?) on top of trader-structure-0.2: fast confirmation (m × ATR), structural main label, promotion at breaks, F-1 demotion. Names only; never changes a trend | `state/swing_naming.py` | exp/structure-15m, **feat/silver** | Labeller default; silver chart (switch) |
| fast-structure-0.1 | Experiment engine: ATR-confirmed swings, flips at any fixed swing (44–75 % of flips at a level other than the one shown). **Not to be built on** (D-ENG-1) | `research/structure_labeller/fast_structure.py` | exp/structure-15m | Comparison only |
| trader-structure-0.1 | The first trader engine (no F-1 / F-2) | `state/trader_structure.py` with `carry=False, fail_mode=None` | exp/structure-15m | Superseded by 0.2 |

**Profile switch:** `instrument/profile.py` → `Profile.regime_engine`: `struct-0.1` (gold, natural gas) or `naming-0.1`
(silver). It selects the bias labels (regime-0.3 vs regime-n0.1) and turns on swing names. feat/silver only until merged.

## 2 · Sentinel — per market and surface

| Surface | Gold XAU (8766) | Natural gas (8768) | Silver XAG (8770, feat/silver, not live) |
|---|---|---|---|
| **Bias · multi-timeframe** labels | struct-0.1 → regime-0.2 (4H / 1H / 15M) + regime-0.3 (30M / 5M) | same as gold | **trader-structure-0.2 → regime-n0.1** (3M / 5M / 15M / 30M / 1H / 4H) |
| Bias votes (Stage A bias-0.1, default 4H + 1H + 30M + 15M majority) | struct-0.1 | struct-0.1 | **trader-structure-0.2** |
| 3M / 1M / 1D rows | not implemented / not implemented / chart data unavailable | same | **3M: regime-n0.1** · 1M not implemented · 1D unavailable |
| Zones (OB / FVG, zone-0.1) — "created by a break" | struct-0.1 breaks | struct-0.1 | struct-0.1 (unchanged) |
| Stage A chain → structure step | struct-0.1 | struct-0.1 | struct-0.1 (unchanged) |
| Chart structure markers (BOS / CHoCH / MSS, execution selector) | struct-0.1 (+ struct-0.2 display) | same | same (unchanged) |
| **Swing names on the chart** | — | — | **swing-naming-0.1**, ⚙ Chart → Swing names: Off / On · with other markers / On · names only (3M / 15M / 30M / 1H / 4H) |
| Setup alerts (forward tracker reads the page's chain) | struct-0.1 | struct-0.1 | not running yet |
| Research modules (sweep_reclaim, breakout_retest; P4 / P6) | struct-0.1 | not run | not run |

So on silver **only the bias (labels and votes) and the swing names** are on the new engine; zones, the Stage A
structure step and the break markers are still struct-0.1 (a later, separate decision).

## 3 · The experiment — structure labeller (exp/structure-15m, port 8791)

| Part of the page | Engine |
|---|---|
| Swing names, all six timeframes (1D 1.0 · 4H 1.5 · 1H 1.5 · 30M 1.25 · 15M 1.0 · 3M 1.5 ATR) — default, header **naming-0.1** | swing-naming-0.1 |
| Trend line, protected levels, breaks (pending k / 8, failed → "protected back to X", trend change) | trader-structure-0.2 (record) |
| Replay, "since your last look", live auto-update | the two above |
| Stack table and higher-timeframe context strips | **fast-structure-0.1** (still to switch to trader-structure-0.2) |
| Header **fast-0.1** button (comparison) | fast-structure-0.1 |
| **15M old** page | trader-structure-0.2 alone |

## 4 · Where each change lives

| Change | Branch / commit | Merged to main? |
|---|---|---|
| Header wraps in Live mode | main `549356b` | yes |
| Engine line in the bias panel | main `d311e9f` | yes |
| trader-structure-0.2, swing-naming-0.1, labeller pages, research | exp/structure-15m (`ea918d3` and earlier) | **no** (experiment) |
| Silver profile, regime-n0.1, engine switch, swing names | feat/silver (`139b182`, `eb777ca`, …) | **no** (owner go needed) |

## 5 · How to check on a page

- **Sentinel:** Bias · multi-timeframe → bottom line **Engine: …** ("struct-0.1 (old engine)" or "trader-structure-0.2
  (new engine)").
- **Labeller:** header button **naming-0.1** (on) or **fast-0.1**; the facts line names "swing-naming-0.1 on
  trader-structure-0.2".
