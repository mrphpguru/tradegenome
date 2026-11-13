# 76 · Session analysis for every strategy (standing rule)

Status: **rule from 13 Nov 2026**. It applies to every strategy we have and every one we add.

Owner: "when we add any strategy we will follow same: backtest, paper, live, all will have session analysis
comparison so that we can enhance our strategy to avoid session which is not good for any instrument".

## The rule

Every strategy on every market has **one session table** on the Strategies page. It has the same four columns
everywhere:

| Column | What it counts |
|---|---|
| **Backtest** | The baseline's trades. If a rule has its own time window, this column uses its all-session baseline (below). |
| **Paper** | The engine's trades on the recorded candles after the backtest ends, at every hour. |
| **Since live** | The paper trades from the date the strategy went live on that market. |
| **Your trades** | Your journal trades on that market, put in the session they opened in. |

- **Rows** are the market's own session set from the one catalog (doc 75):
  - CoinDCX markets: Asia, London, LDN/NY overlap, NY, After-hours.
  - NSE: Pre-open, Opening, Mid-day, Closing.
  - MCX: India day, Europe, US evening.
- **A trade counts in the session of its entry.**
- Each cell shows trades, wins, win %, total R and average R, and money.

## Flags (they describe; they never act)

| Flag | When |
|---|---|
| **weak** | At least 20 backtest trades in that session, with a negative total R. |
| **weak, confirmed** | Also a negative total R in paper or since live, over at least 5 trades. |

Dropping a session is **the owner's decision**. It is made as a **new version** of the rule (for example "A2: no
Asia"). It gets its own baseline and its own paper record from the day it starts. The old version's record stays as
it is.

## What a new strategy must provide

To be added (doc 49 §5), a strategy must provide:

1. **Baseline trades with `entry_ms`.** Every baseline already has them.
2. **A live engine with `past()`.** The tracker uses it for the paper and since-live columns.
3. **`markets.<key>.since`** in `strategies/registry.json`.
4. **Journal linking** (the setup tag on Telegram, doc 66). Your trades then land in the table.
5. **If the rule trades only part of the day:**
   - set `HAS_WINDOW = True` on the engine;
   - add `past_all(minutes)`, which takes every signal as its own trade at any hour, with the rule otherwise unchanged;
   - build the all-session baseline:
     `python -m bots.tradegenome_sentinel.strategies.tracker build-sessions <id> <market>`. It writes
     `strategies/baselines/<id>_<version>_<market>_sessions.json`.
   - Its live messages carry the session, and say whether the trade is inside or outside the tested window.

Nothing else is needed: `strategies/sessions.py` builds the table, and the page shows it.

## Code

| File | What |
|---|---|
| `strategies/sessions.py` | `table()`, `cell()`, `real_cell()`, and the flag constants `WEAK_MIN = 20`, `CONFIRM_MIN = 5` |
| `strategies/tracker.py` | `detail()` adds `sessions`; `build_sessions_baseline()` and the `build-sessions` command |
| `viewer/static/strategies.js` | The "Sessions" card (the old IST-block table stays under it for FVG, doc 58) |
| `tests/test_sentinel_strategy_sessions.py` | Rows, flags and the real-trade column |

## First use: FVG after CHoCH (natural gas, crude), 13 Nov 2026

- Rule A stays as it is: 18:00–23:00 IST, one trade at a time, and its live score.
- **Alerts in every session.**
  - Each signal from the deploy onwards (`all_from_ms` in the alert state) gets PLACE NOW at once.
  - It is cancelled at 05:30 IST (the end of the CoinDCX day) if it has not filled.
  - Each signal is its own trade.
  - Messages carry `🕘 Session <name> · inside/outside the tested 18:00-23:00 IST window`, and the all-session backtest
    numbers for that session.
  - If another FVG trade is already open, the message says so.
  - Results show an "All-session score". Rule A's live score stays separate.
- Signals before the deploy keep the old 18:00–23:00 messages.
- All-session baselines: `ng-fvg-choch_A_natgas_sessions.json` and `ng-fvg-choch_A_cl_sessions.json`, each built
  over the same history as its baseline.
