# XAU Senior EMA Coach — Handover between machines (updated 2026-10-13, home → office)

Read-only, educational XAU-USDT 15m manual-trading coach. No orders, no private API credentials, no live trading.
Everything is in price points (never pips). Detail lives in the other docs in this folder.

## 0a. Office, 2026-10-13 afternoon — Early Watch + Candle Read tab (display and log only)

The 13 October rally (4156 → 4205) was WAIT all the way: Rule 4 stayed LH/LL because `market_structure` ignores a close
above the last lower high, and a one-way move confirms no new higher low. **Early Watch** (`coach/early_watch.py`,
definition `ew-0.1`) now shows sweep & reclaim (with fading push and 1H/4H swing location) and structure-break alerts.
They appear as an amber tag in the decision band and in a new *Early Watch* tab, and are logged to
`storage/bot-coach/early_watch.jsonl`. Nothing feeds the engine; the rulebook is unchanged. Details and the evidence
(a break alone is not an edge: 41% follow-through) are in `EARLY_WATCH.md`.

Also built the same afternoon (all display only): the **Candle Read** tab; the Market Map's **price scale** (left
margin), **time scale** and **hover crosshair**; and the **trading day at 05:30 IST** with **sessions and ICT Kill
Zones**. Session hours are chosen in Trading Rules → *Chart display*, stored outside the rule hash. See
`SESSIONS_AND_KILL_ZONES.md`.

**Test note:** 3 tests fail at the home commit `3f3c6fd` itself, with or without Early Watch:
`test_xau_coach_copy` ×2 (copy-panel order / live line) and `test_xau_simulator_view::test_end_to_end…` (907 > 900 px).

## 0. Latest from the home machine (2026-10-13) — read first at the office

**Rulebook v1.0 (`4f12017437a9`) unchanged; BUY/SELL/WAIT, entries, stops, targets and the ladder engine untouched.
Display-only changes to the coach, made on the owner's requests.**

| What | State | Where |
|---|---|---|
| **Candle countdown** in the MARKET CONTEXT cards: 4H / 1H small blue `closes in 3:42:47`; **15M a bold amber pill** (`12:47`, red in the last minute). UTC-aligned via `htf_context.bucket_open`, ticks every second, live mode only (blank in history). Owner asked for it **only in the boxes** (a top-bar copy was removed). | built | `coach/desktop.py` (`candle_countdown`, `_tick_countdowns`) |
| **CURRENT BATTLE rewritten for one glance**: coloured state pill; bold headline coloured by state (e.g. "Inside the range: no break either way yet."); two level lines ("▲ Upside break: a 15M close above X (n pts from close)" / "▼ Downside break …", or "Break stays valid while 15M closes hold above X" + next opposing level after a break); short LIVE line; one-line legend. The long engine paragraphs are no longer drawn (still on `Battle`: `explanation`, `structure_line`, `distances`, `live_line`). Level lines measure from the completed close, so the completed snapshot stays fixed while live moves. | built, **owner to review on screen** | `coach/battle.py` (`HEADLINE`, `watch_lines`, `short_live_line`, `draw_battle`) |
| **Detail tabs for one glance, colour by weight** (strong headline → dark facts → grey notes). Why · Senior: the senior's takeaway (always line 2 of 2 in all 256 scenarios) as an 11 pt bold headline coloured BUY green / SELL red / WAIT amber; "entry location does not apply" hidden when there is no setup. EMA Journey: one-line step strip (`✓ EMA cross 16:45 → ○ EMA retest → – EMA continuation`, green/red by side); `JOURNEY_NOTE` moved to a small grey footer. What changed: one change per line with →. Structure details: per timeframe a bold header in its context colour + only real facts ("not available" lines dropped; History kept small). Notes unchanged. | built, **owner to review on screen** | `coach/desktop.py` (`journey_strip`, `change_lines`, `htf_compact`) |
| Owner question "why did we miss the 13 Oct 07:15 → 08:45 rally (4156 → 4189)": replayed every candle with `inspector.reconstruct` — WAIT throughout; **Rule 4** (structure stayed LH/LL — a V move forms no confirmable higher low) and **Rule 5** (room 2–8 pts to resistance) blocked it; Rule 1 UNCLEAR on 07:45 / 08:00 / 08:30. Same mechanics as the 12 Oct structure-lag and Rule 5 diagnostics (no edge from faster structure or looser room). Answered in conversation only — **not recorded** as an experiment case. | answered | `STRATEGY_EXPERIMENTS.md` (12 Oct diagnostics) |

**Tests:** only the affected files were run (owner preference: targeted tests, full suite only when asked). Battle
map, cockpit, history mode, coach desktop, EMA journey, HTF context, candle psychology, coach presence, entry
location, coaching v1 — all pass (1,030 after the tab change; 983 after the colour pass on the files it touched).
Tests changed on purpose: battle-map drawing tags + vocabulary guard now cover the new headline / level / live text;
cockpit snapshot reads `headline` / `watch`; EMA journey checks the footer and the step strip; a countdown unit test.
**Known, not caused by this work:** `test_xau_simulator_view.py::test_end_to_end_with_the_loader_and_live_isolation`
fails on the home machine with window height 907 > 900 (fails identically without these changes — fonts / DPI).

**Open:** owner to look at the new Battle and tabs on screen; owner offered (not yet chosen) recording 13 Oct as an
experiment case and a live "why no trade" line in the coach.

## 0b. Previous — from the office machine (2026-10-12)


**Rulebook v1.0 (`4f12017437a9`) is frozen and unchanged; nothing is activated; the 15M BUY/SELL/WAIT decision,
entries, stops, targets and ladder engine are untouched.** Everything below is display or exploratory research.

| What | State | Where |
|---|---|---|
| **Coach redesigned to the owner's light dashboard** (mockup `img/Senior EMA Coach Trading Dashboard.png`): MARKET CONTEXT band (4H / 1H / 15M cards + Timeframe Relationship), dark CURRENT DECISION panel, LIVE NOW, SIX RULE CHECKLIST with PASS/FAIL, tabs (Why · Senior default, EMA Journey, What changed, Notes, Structure details). Every existing feature kept. | built, **under owner review** | `MARKET_CONTEXT_4H_1H.md`, screenshots `img/coach_dashboard_*.png` |
| 4H / 1H context: structure first (confirmed HH/HL, LH/LL, transition, range, unknown), EMA5 supporting only, 1H-vs-4H relation (pullback / break / range); bars derived from CoinDCX 15m on UTC boundaries (verified identical to CoinDCX native), no look-ahead; the live app fetches 16 days in the background | built | `coach/htf_context.py` |
| **Vertical scroll** (mouse wheel / scrollbar) when the screen is shorter than the cockpit; **question bar and CURRENT BATTLE docked at the bottom, always visible** | built | `coach/desktop.py` |
| **Market Map zoom**: mouse wheel over the map or − / + : 15–120 candles (default 40); display only | built | `coach/desktop.py` (`zoom_map`) |
| CURRENT BATTLE: swing labels no longer overlap on a narrow range | fixed | `coach/battle.py` |
| Play (history mode) waits until a candle is drawn before the next one | fixed | `coach/desktop.py` (`_schedule_play`) |
| Three exploratory diagnostics (structure lag, Rule 5 room, timeframes) — no edge found | recorded | `STRATEGY_EXPERIMENTS.md` (last sections) |

**Test status at handover:** the last *full* XAU suite run (before the scroll / zoom / dock change) was 2,773 passed,
1 skipped, frozen baseline verified. After the scroll / zoom / dock change the affected files were re-run and pass
(cockpit, history mode, battle map, HTF context: 780 passed; new `test_xau_cockpit_scroll_zoom.py`: 4 passed) — **the
full suite was not re-run after that last change (interrupted).** First thing at home:

```powershell
git pull
bots\.venv\Scripts\python -m pytest bots\xau_screenshot\tests -q -p no:cacheprovider
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest.experiment_cli baseline
```

Then restart the coach (desktop shortcut or `python -m bots.xau_screenshot.coach desktop`) to see the new design.

**Open / not done:** full-suite confirmation (above); screenshots of the scroll / zoom / dock version (the ones in
`img/` show the dashboard before the dock); the mockup's chart timeframe switch and "Indicators" button were not built
(out of scope); the timeframe diagnostic aligned its 1h / 4h buckets to IST midnight, not CoinDCX's UTC boundaries
(the coach context uses the correct ones). Office machine: Python 3.14.7 (home 3.14.8); 1366 × 768 screen — the
900 px window does not fit there, which is why scrolling was added.

## 1. What is in this commit

| Area | State | Doc |
|---|---|---|
| Canonical Trading Rulebook v1.0 (hash `4f12017437a9`), Trading Rules window, one rulebook for every module | done | `TRADING_RULEBOOK.md`, `RULEBOOK_AUDIT.md` |
| Historical Trade Simulator + canonical ladder engine | done | `HISTORICAL_TRADE_SIMULATOR.md` |
| Ladder Backtest + Analysis Dashboard + plain-language Summary + Trade Journey Analysis | done | `LADDER_BACKTEST.md` |
| Strategy experiment framework: baseline freeze, Batch 1, Batch 2 (plan v2), plan v3 (0.01% fee + exits), plan v4 (combined RRR candidate), plan v5 (exit changes on c_ladder) | done, **under review** | `STRATEGY_EXPERIMENTS.md` |
| Diagnostic: structure-confirmation lag (12 Oct question) — exploratory, not a candidate; neither faster variant improved net after fees | recorded 2026-10-12, **under review** | `STRATEGY_EXPERIMENTS.md` (last section) |
| Diagnostic: Rule 5 room to opposing structure (H1 significant / H2 next significant / H3 unbroken) — exploratory, not a candidate; no hypothesis gives an edge (H2 ahead of v1.0 by a negligible +8.47 net) | recorded 2026-10-12, **under review** | `STRATEGY_EXPERIMENTS.md` (last section) |
| Diagnostic: v1.0 on 3m / 5m / 1h / 4h (unchanged and √-time scaled distances) — exploratory, not a candidate; shorter is worse, 1h scaled near break-even, 4h net positive on 25 / 14 trades (not evidence) | recorded 2026-10-12, **under review** | `STRATEGY_EXPERIMENTS.md` (last section) |
| Coach: light dashboard (owner-chosen design) with read-only 4H / 1H Market Context; all features kept; never changes BUY/SELL/WAIT | built 2026-10-12, **under review** | `MARKET_CONTEXT_4H_1H.md` |
| Tk teardown crash (destroying a root with unprocessed toast windows) | fixed (`coach.desktop.destroy_root`, conftest) | — |

Research status: **no tested configuration is profitable after the confirmed 0.01% fee** on the development period.
Best gross edge so far: plan v4 `c_ladder` (EMA5 retest + structural stop + Trail) +0.70 points per lot vs ≈ 0.95 needed
for 0.01% fees — still net negative. Plan v5's exit changes on it all lowered the edge. Nothing has been validated; the holdout
(2026-08-17 →) is sealed and has never been run for any candidate. No experimental rule set is active anywhere.

## 2. Set up the office machine

```powershell
git pull
py -3.14 -m venv bots\.venv                      # Python 3.14 (developed on 3.14.8)
bots\.venv\Scripts\pip install -r bots\xau_screenshot\requirements-dev.txt
copy bots\xau_screenshot\.env.example bots\xau_screenshot\.env   # only if the capture/vision tools are needed
```

### Data travels with git (owner decision 2026-10-12)

All bot data is tracked, so `git pull` on any machine brings it — nothing is copied by hand:
`storage/bot-backtest/` (candle cache, every experiment result, the registry, legacy reports), `storage/bot-coach/`
(learning log `attempts.jsonl` and `auto_state.json` — formats frozen, never edit), `storage/bot-captures/`
(screenshots) and `storage/bot-rules/` (saved rulebook versions, once any exist). Commit and push new results from
these folders like code. **Secrets never go in git:** `.env` and `bots/xau_screenshot/.env` stay ignored — recreate
them on each machine (`bots/xau_screenshot/.env.example`; only the screenshot/vision tools need one).

All experiment plans are pinned to dataset `fc03190649f0`; do not run `fetch` over this cache — a fresh download is a
different dataset and the experiment commands will (correctly) refuse to run.

Check after pulling (must print `fc03190649f0`):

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
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest.experiment_cli plan4      # re-runs plan v4 into a new folder
bots\.venv\Scripts\python -m bots.xau_screenshot.backtest.experiment_cli plan5      # re-runs plan v5 into a new folder
```

`structure-lag --case <coindcx.json>` re-runs the structure-lag diagnostic into a new folder (exploratory, never a
candidate); `rule5-room --case <history.json>` re-runs the Rule 5 room diagnostic the same way; `timeframe` re-runs the timeframe diagnostic. `screen` / `batch2` /
`plan3` / `plan4` / `plan5` / `structure-lag` / `rule5-room` / `timeframe` each append to the registry; re-running them adds new (identical) attempts, which is
allowed but adds noise to the record — run them only on purpose.

## 5. What to test at the office

1. The data check above prints `fc03190649f0`; full suite passes.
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
