# XAU Senior EMA Coach — Handover for the office machine (2026-10-12)

Read-only, educational XAU-USDT 15m manual-trading coach. No orders, no private API credentials, no live trading.
Everything is in price points (never pips). Detail lives in the other docs in this folder.

## 1. What is in this commit

| Area | State | Doc |
|---|---|---|
| Canonical Trading Rulebook v1.0 (hash `4f12017437a9`), Trading Rules window, one rulebook for every module | done | `TRADING_RULEBOOK.md`, `RULEBOOK_AUDIT.md` |
| Historical Trade Simulator + canonical ladder engine | done | `HISTORICAL_TRADE_SIMULATOR.md` |
| Ladder Backtest + Analysis Dashboard + plain-language Summary + Trade Journey Analysis | done | `LADDER_BACKTEST.md` |
| Strategy experiment framework: baseline freeze, Batch 1, Batch 2 (plan v2), plan v3 (0.01% fee + exits) | done, **under review** | `STRATEGY_EXPERIMENTS.md` |
| Tk teardown crash (destroying a root with unprocessed toast windows) | fixed (`coach.desktop.destroy_root`, conftest) | — |

Research status: **no tested configuration is profitable after the confirmed 0.01% fee** on the development period.
Best gross edge so far +0.079 point-lots per trade vs ≈ 0.6 fee per trade. Nothing has been validated; the holdout
(2026-08-17 →) is sealed and has never been run for any candidate. No experimental rule set is active anywhere.

## 2. Set up the office machine

```powershell
git pull
py -3.14 -m venv bots\.venv                      # Python 3.14 (developed on 3.14.8)
bots\.venv\Scripts\pip install -r bots\xau_screenshot\requirements-dev.txt
copy bots\xau_screenshot\.env.example bots\xau_screenshot\.env   # only if the capture/vision tools are needed
```

### Copy the data that git does not carry (important)

`storage/` folders below are gitignored. Copy them from this machine (USB / cloud drive) into the same paths:

| Folder | Size | Needed for |
|---|---|---|
| `storage/bot-backtest/` | ~48 MB | **Required for the experiments.** Holds the candle cache (`xau_usdt_15m.json`, `xau_usdt_1m.json`) and every experiment result + `experiments/registry.jsonl`. All plans are pinned to dataset `fc03190649f0`; a fresh `fetch` creates a different dataset and the experiment commands will (correctly) refuse to run. |
| `storage/bot-coach/` | small | Optional: the live coach's learning log and state. `attempts.jsonl` and `auto_state.json` formats are frozen — copy, never edit. |
| `storage/bot-rules/` | — | Does not exist yet (no saved rulebook versions; v1.0 is built in). |

Check after copying (must print `fc03190649f0`):

```powershell
bots\.venv\Scripts\python -c "from bots.xau_screenshot.backtest.experiment import dataset_id; print(dataset_id())"
```

## 3. Test

```powershell
bots\.venv\Scripts\python -m pytest bots\xau_screenshot\tests -q -p no:cacheprovider
```

Expected on this machine at handover: **2,704 passed, 1 skipped** (~5 minutes), no Tk warnings. The skip is
`test_xau_live_check.py` (no captured live fixtures). The tests need a desktop session (Tk windows open hidden).

## 4. Run

```powershell
bots\.venv\Scripts\python -m bots.xau_screenshot.coach desktop      # the coach (Ladder Backtest + Trading Rules inside)
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest ladder     # Ladder Backtest reports (CLI)
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest run        # LEGACY Phase 1 reports (v0, reproduce only)
```

Experiments (write new folders only; earlier results are verified, never rewritten):

```powershell
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest.experiment_cli baseline   # verifies the frozen v1.0 baseline
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest.experiment_cli plan3      # re-runs plan v3 into a new folder
```

`screen` / `batch2` / `plan3` each append to the registry; re-running them adds new (identical) attempts, which is
allowed but adds noise to the record — run them only on purpose.

## 5. What to test at the office

1. Data check above prints `fc03190649f0`; full suite passes.
2. Coach desktop opens; Trading Rules window shows v1.0 · `4f12017437a9`.
3. Ladder Backtest window: Run → Summary opens by default (1,188 trades, −288.80 realized, 44.6% win, −400.65 max
   drawdown for Fixed 10.00 · Close All); Trade journeys tab; Technical details collapsed.
4. `experiment_cli baseline` returns the existing baseline folder without changing it.
5. Optional: `experiment_cli plan3` → its Phase 1 must reproduce every stored gross figure (it stops otherwise).

## 6. Open decisions (owner)

- Next research direction: exits alone do not close the gap; entries need a larger gross edge. Options and the
  not-expressible "EMA5 runner before +15" engine change are in `STRATEGY_EXPERIMENTS.md` (needs approval).
- Funding (every 4 h) is not modelled; whether CoinDCX's listed 0.0118% fee (likely 0.01% + 18% GST) should replace
  0.01% as the primary figure.
- Validation / holdout: only for a candidate that passes the plan v2 criteria; none has.
