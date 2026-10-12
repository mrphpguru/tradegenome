# Senior EMA Coach — Light dashboard with 4H / 1H Market Context

Status: **built 2026-10-12, under review** · read-only context · rulebook v1.0 (`4f12017437a9`) frozen and unchanged

The coach was rebuilt to the owner's chosen light design (`img/Senior EMA Coach Trading Dashboard.png`), keeping every
existing feature. The 4H / 1H context is **context only**: nothing in it is an input to the six rules, and BUY / SELL
/ WAIT, entries, stops, targets and the ladder engine are exactly as before (tested: every recorded scenario gives an
identical decision and rule view with or without it, and no engine, backtest or live module imports it).

## Layout (1110 × 900; tallest state ≤ 900 px; scrolls on shorter screens)

| Area | What it holds |
|---|---|
| **MARKET CONTEXT band** (top) | 4H *Major trend*, 1H *Intermediate trend* and 15M *Decision timeframe* cards — each: direction badge, structure tag, Structure / Now / EMA5 / Last close — and **TIMEFRAME RELATIONSHIP** (one row per timeframe + a one-line summary). History navigation (Previous / Next / Live / Play / Go to) sits in the band's header row. |
| **CURRENT DECISION (15M)** | the completed candle's BUY / SELL / WAIT, Market State and WATCH THIS (dark panel) |
| **LIVE NOW** | unchanged: the only place live facts change; Simulate trade in history mode |
| **SIX RULE CHECKLIST (v1.0 — unchanged)** | one row per rule in order 1–6 (the LIVE row marked) with a PASS / FAIL pill, then EMA phase / Context |
| **Detail tabs** | **Why · Senior** (default: Senior, Candle, Entry location) · EMA Journey · What changed · Notes · **Structure details** (the full 4H / 1H evidence, scrollable) |
| **Bottom dock** (outside the scroll area, always visible) | the question bar (Rule 1–6, Skip, your ungraded decision, reason, grade) and **CURRENT BATTLE** |
| **Right column** | Market Map (+ past signals, click-to-inspect; **zoom**: mouse wheel over the map or − / +, 15–120 candles, default 40 — display only) |

On a screen shorter than the cockpit (e.g. 1366 × 768) everything above the dock scrolls (mouse wheel or the
scrollbar); the question bar and CURRENT BATTLE never scroll away.

## How a timeframe is classified — structure first, EMA5 only supporting

| Label | When |
|---|---|
| **BULLISH** | confirmed higher high **and** higher low, no close below the last higher low |
| **BEARISH** | confirmed lower high **and** lower low, no close above the last lower high |
| **TRANSITION** | a confirmed trend has closed through its own break level, or a mixed shape has closed beyond one — developing, not confirmed by a new swing |
| **RANGE** | mixed swings (narrowing, widening or equal) with the close inside both break levels |
| **UNKNOWN** | fewer than two confirmed swing highs or lows — the card says how many there are; no direction is claimed |

- Swings are the engine's own confirmed swings (`swing_highs` / `swing_lows`, two candles each side). A new extreme
  made after the last confirmed swing is shown under **Now** as developing and never counted as confirmed.
- **EMA5** is shown as *price above / below EMA5 (supports / conflicts / neutral)*. It is not an input to the
  classifier at all (tested: the function takes no EMA, and a conflicting EMA5 leaves the label unchanged).
- **Relationship** (prices and closes only): aligned; a **countertrend pullback** while the 1H close stays on the
  right side of the 4H's last higher low / lower high (the level is quoted); a 4H break developing when it closes
  through it; 1H inside the 4H range; or "no relation is claimed" when either side is unknown or changing. The 15M row
  says whether the engine's 15M structure is with or against the 4H.

## Data

Unchanged from Phase 1: bars are the exact aggregate of complete fifteen-minute CoinDCX candles on CoinDCX's own
UTC-aligned boundaries (verified identical to CoinDCX's native 1H / 4H: 95 / 95 and 23 / 23 candles); the forming
candle is reported, never classified; gaps are never bridged; everything is cut at the shown candle's close (no
look-ahead in history mode or Play). The view first reads the engine's own 3-day window; the running app replaces it
with 16 days of validated history fetched in the background (`HtfSource`), and says so if that request fails.

## Code and tests

`coach/htf_context.py` (data, classification, relationship, `HtfSource`); `coach/desktop.py` (the dashboard);
`coach/cli.py` (passes the history source to the real app); `coach/simulator_view.py` (chart height from its canvas).
`tests/test_xau_htf_context.py`: boundaries, aggregation, forming / partial buckets, gaps, short history, timestamps,
the cut, every label from hand-built swings, developing vs confirmed, EMA5 supporting only, the relationship cases,
identical engine results, no engine imports, card / band / tab space and the 900 px window, no fetch offline, a failing
source shown, a stale result dropped. Layout assertions in `test_xau_cockpit.py`, `test_xau_coach_presence.py`,
`test_xau_battle_map.py` and `test_xau_past_signals.py` were updated to the new positions and names (same intent).

Screenshots (12 October, recorded CoinDCX data; office screen 1366 × 768): before `img/coach_context_before_0915.png`;
after `img/coach_dashboard_0915.png`, `img/coach_dashboard_1030.png`, `img/coach_dashboard_0915_details.png`.

## Limitations

- 4H needs the background request; until it arrives (or if it fails) 4H reads from three days and is usually unknown.
- Structure, levels and phase on 4H / 1H are the 15M engine's definitions applied to those candles — descriptive only,
  never validated as trading rules there.
- The mockup's chart timeframe switch and "Indicators" button were not built (the first is a separate display
  feature; the second would add indicators, which is out of scope).
