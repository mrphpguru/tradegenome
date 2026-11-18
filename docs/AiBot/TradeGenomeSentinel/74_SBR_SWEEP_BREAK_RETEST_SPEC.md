# 74 · SBR — Sweep · Break · Retest (with the trend) · spec

Status: **REMOVED from Sentinel (owner, 18 Nov 2026: "SBR I do not want").** The SBR chain, the Stage A forward tracker
and its jobs, the setup alerts, the hidden Trading-view card and chart markers, the "Stage A" trade tag and the journal
review's "system at your entry" block were deleted from the code. Kept, because other features use them: the bias reader
(`setups/stage_a_bias.py`, `bias.js`), the Liquidity taken panel (`setups/stage_a_liquidity.py`, `liquidity.js`), the
structure events and the entry zones (whose ez-0.2 wording moved to `entryzones.js` `EZ.qualityReason`). Its successor
idea, Sweep + shift (doc 80), was tested on 18 Nov and found no edge either. The `exp/sbr` branch and its research
folder were deleted too (owner, 18 Nov 2026); this doc is the only record. Everything after this paragraph describes SBR
as it was.

Earlier status: **parked, research only (13 Nov 2026).** After the gold backtest (no edge: sbr-0.1 37 trades, 4 wins, −37.0 R;
sbr-0.2 5 trades, 0 wins) the owner removed SBR from every view and from alerts (`SBR_ON = false` in app.js,
`SETUP_ALERTS = False` in alerts/__main__.py, tracker-* services stopped and no longer installed). The Trading view stays,
for a strategy chosen later. Research: `research_sbr_2026-11-13` on `exp/sbr`, listed under Experiments on the home page
(the T40 live copy holds it as the sparse worktree `~/sentinel/tg-sbr`; after a push to exp/sbr run `git -C ~/sentinel/tg-sbr pull`).

Earlier status: specced, 13 Nov 2026 (Phase 1 of the plan the owner approved on 13 Nov). Owner accepted every §7 answer
on 13 Nov; Q9 was then corrected to the project's seal rule (see Q9).
- **Former name:** "Stage A". The owner renamed it: "use SBR".
- **Former versions:** `stagea-0.1` and `stagea-0.2`, now **`sbr-0.1`** and **`sbr-0.2`**, with the rules unchanged.
- **Library entry:** `strategy_library/entries/sbr/`.

**Why this doc:** SBR produces trade signals today (chart markers, ENTER cards, setup alerts, the forward tracker) but has
no tested evidence. This spec writes the rules exactly as the code runs them, lists what a backtest still has to define,
and fixes the verdict gates **before** any result is seen. No code changes in Phase 1.

## 1 · The idea in one line

The trend agrees on the higher timeframes → liquidity on the other side is **swept** → structure **breaks** in the trend
direction and leaves a zone (FVG or order block) → price **retests** that zone once and rejects it → enter on the
rejection, stop beyond the zone, target at the next liquidity in the trade direction.

It is a **continuation** setup: it trades with the trend after a stop-run against it, never against the trend.

## 2 · Rules of sbr-0.2 (the page's rule; sbr-0.1 differs only in step 5)

Every step is evaluated at the close C of the rejection candle, on closed candles and facts known at or before C. Nothing
after C is read. The chain passes only when every step passes; the first failing step is the reason shown.

| # | Name part | Step (code name) | Rule | Parameters (current) |
|---|---|---|---|---|
| 1 | *with the trend* | `bias` | bias-0.1: of the selected timeframes, a strict majority are **trending** the same way (`trending_up` = bull, `trending_down` = bear). `transition_*`, ranging, unknown, stale, unverified, missing all count as **no vote** but stay in the denominator. | 4H · 1H · 30M · 15M, MAJORITY (3 of 4); labels regime-0.2/0.3 (`setups/stage_a_bias.py`) |
| 2 | *with the trend* | `zone_side` | The rejection's trade side equals the bias direction (bull zone → long, bear zone → short). | — |
| 3 | **Sweep** | `liquidity` | lqtaken-0.1: liquidity on the **opposite** side was taken or swept within the window before C. Long needs sell-side (below price) taken or swept; short needs buy-side (above). | Facts lq-0.5 `liq.level` and `liq.pool` on **1H** (PDH/PDL never count); events `taken` or `sweep` (SWEEP_OR_TAKEN); window **240 min** (`setups/stage_a_liquidity.py`) |
| 4 | **Break** | `structure` | The zone was created by a struct-0.1 structure break in the trade direction (an OB's own break; an FVG through the OB built on it, the zone's "move" tag), and that break closed **at or after** a qualifying liquidity event of the window (event ≤ break close ≤ C). | struct-0.1 swings (k = 2), breaks on closes |
| 5 | **Retest** | `valid_rejection` | ez-0.2 verdict **VALID** (see §3). | — |
| 5′ | **Retest** (sbr-0.1) | `first_rejection` | The rejection is the zone's **first** ez-0.1 rejection (n = 1), with no quality check. | — |

**Zones (ez-0.1, from zone-0.1):** FVGs and order blocks detected on the **entry timeframe itself**, one of 1M / 3M / 5M /
15M, with the lq-0.5 detectors.
- FVG triples that span a session gap are dropped.
- OBs are built only on kept FVGs.
- A zone is usable while live in its lifecycle.
- The page lists entry zones **near price**, within 3 × ATR(15M) of the reference price.

**Rejection (ez-0.1):** a closed candle of the zone's own timeframe that trades into the zone and **closes outside it on
the trade side** (bull: close > top; bear: close < bottom). It has no body-colour condition.

## 3 · Retest quality (ez-0.2, step 5 of sbr-0.2)

| Check | Rule | Value |
|---|---|---|
| Left and came back | Before this return, price stayed fully outside the zone on the trade side for ≥ `DEPART_BARS` closed candles and moved ≥ max(zone height, `DEPART_ATR` × ATR) away from its near edge | 2 candles, 0.5 ATR (Wilder ATR of the zone's timeframe) |
| First return only | Only the first return after a departure; within it only its first rejection | `RETURNS` = 1 |
| Depth | The wick reaches ≥ `MIN_DEPTH` of the zone's height inside it | 25 % |
| Shape | **Rejection wick:** close in the trade direction, zone-side wick ≥ body and ≥ 40 % of the range, close in the trade-side 40 % of the range. **Or reclaim:** close in the trade direction, opens inside or beyond the zone, body ≥ 60 % of the range, close in the trade-side 25 % | `WICK_RANGE` 0.4, `CLOSE_ZONE` 0.4, `BODY_RANGE` 0.6, `RECLAIM_CLOSE` 0.25 |

Verdicts: VALID, NO_DEPARTURE, LATER_RETURN, REPEAT, SHALLOW, SHAPE. Only VALID passes.

## 4 · Trade levels (as the page computes them today)

| Level | Rule |
|---|---|
| Entry (reference) | The rejection candle's **close** |
| Stop | The zone's far edge ± buffer (long: bottom − buffer; short: top + buffer). Buffer per instrument profile (`ez_stop_buffer`): gold **0.5**, other markets their own value |
| Risk (R) | \|entry − stop\| |
| Target | The **nearest active liquidity level in the trade direction** beyond the entry (long: the nearest buy-side level above; short: the nearest sell-side level below), from the lq-0.5 facts active at C. No such level → no target |
| R multiple | \|target − entry\| / risk |

## 5 · Where SBR runs today

- **Chart (Trading view):** "Setup ▲ / ▼" markers with entry, stop and target lines.
- **Now panel and trade deck:** ENTER / WAIT / "No setup · stopped at <step>".
- **Alerts:** a Setup alert when sbr-0.2 passes on a switched-on entry timeframe. The defaults are gold **5M** and natgas
  **15M** (34_ALERTS.md).
- **Forward tracker** (`research/stagea_forward.mjs`, `storage/bot-sentinel/stagea_forward/`): logs every passing setup.
  It does **not** record outcomes.

## 6 · Evidence so far (13 Nov 2026)

| What | Result |
|---|---|
| Forward tracker, 26 Oct → 13 Nov (gold, live) | **4** setups passed sbr-0.1; **1** passed sbr-0.2. All four on **1M**, with stops of about 1.8–3 points. Outcomes not recorded |
| One day of live rejections (13 Nov) | 846 rejections across 1M–15M, **0** passed. First failing step: bias 54 %, liquidity 27 %, zone side 19 % |
| Owner's journal | **0** trades tagged SBR / Stage A. 200 closed trades: 185 untagged, 45 % wins, −230 USDT |
| Backtest | **none** |

So SBR is **unproven** and **very rare**. Its rare signals sit on 1M, with stops close to spread plus fees.

## 7 · What the backtest must define (the live rule never needed it)

The owner decides these before Phase 2. Each has a **suggested** answer.

| # | Question | Suggested |
|---|---|---|
| Q1 | Entry fill | The **next 1M candle's open** after the rejection closes (the close itself is not tradable in time) |
| Q2 | Exit | Stop or target, **whichever the 1M candles reach first**; both in the same minute = loss. No time exit |
| Q3 | No target level | **Skip** the setup in the main run; a second run with a fixed 2R target as a setting |
| Q4 | Overlapping setups | **One trade at a time per market and entry timeframe**; signals during an open trade are skipped |
| Q5 | Costs | CoinDCX taker fee **on both sides** + **1 tick** slippage on entry and on a stop exit |
| Q6 | Sessions | None (as live); results also **reported by session** |
| Q7 | Entry timeframes | 1M, 3M, 5M and 15M, **each its own run** (no mixing) |
| Q8 | Markets | **Gold first** (most data, the owner's trades); silver, natgas and crude after |
| Q9 | Periods | **Corrected 13 Nov** to the project's binding seal (01_DEFINITIONS: the holdout is opened once, for one finalist, by an explicit `unseal`). Gold: **development** 19 Jan → 24 Jun 2026 (open) · **forward** 10 Oct → run date (open, never seen by any rule; the validation check) · **holdout** 24 Jun → 10 Oct (zone-0.1's sealed period: stays sealed; opened once by the owner only if SBR passes development and forward) |
| Q10 | Settings vs versions | Bias timeframes or mode, the liquidity window or events, or the entry timeframe as **run settings** of a version; any change to a step's logic = a **new version** |

## 8 · Verdict gates (fixed now, before results)

| Gate | Pass when |
|---|---|
| Sample | ≥ **30 trades** on that entry timeframe in development + forward |
| Edge | Expectancy **> 0 R after costs** in development **and** forward; then, once unsealed by the owner, in the holdout |
| Not luck | Beats a **random-entry baseline** with the same sides, times of day and stop sizes, at the 95th percentile of 1,000 random runs |
| Stability | No single month contributes more than 50 % of the total R |

| Outcome | Library status | Page and alerts |
|---|---|---|
| All gates pass | **promising → validation** | Card kept, with an evidence badge (n, win %, avg R) |
| Positive in development only, or n < 30 | **parked** | Card removed; the deck shows levels only; setup alerts off |
| Negative or no better than random | **rejected** | Removed from page and alerts; spec and runs kept |

**Tuning** happens only as new versions (e.g. sbr-0.3 counting `transition_*` as half a vote, or 5M/15M only), each
judged on the holdout. No version is tuned on the data that judges it.

## 9 · Next phases (from the approved plan)

| Phase | What |
|---|---|
| 0 | **Done 13 Nov:** "Now · SBR 🧪 experiment" panel, "🧪 SBR" deck lines (ENTER as a dashed note), "SBR ▲/▼" chart markers, a "not an instruction" line on the card, and setup alerts starting "🧪 SBR (experiment, untested)" |
| 2 | Backtest on branch `exp/sbr`, worktree `../tg-sbr`, folder `research_sbr/`, linked from the home page |
| 3 | The owner's 200 journal trades checked against the chain at their entry minute: groups by steps passed, with P&L |
| 4 | Verdict by §8 |
| 5 | Only if it passes: tracker registry (backtest · paper · real) with `/tag` → `sbr` |

## Code map (unchanged in Phase 1)

| Part | File |
|---|---|
| Chain (steps, order, reasons) | `setups/stage_a_chain.py` + `viewer/static/chain.js` (parity tested) |
| Bias | `setups/stage_a_bias.py` + `viewer/static/bias.js` |
| Liquidity | `setups/stage_a_liquidity.py` + `viewer/static/liquidity.js` |
| Zones, rejections, levels | `facts/entry_zones.py` (ez-0.1), `facts/rejection_quality.py` (ez-0.2), `facts/zones01*.py` |
| Target | `viewer/static/tradeview.js` `TV.target` |
| Forward tracker | `research/stagea_forward.mjs` |
