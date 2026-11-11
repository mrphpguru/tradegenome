# 32 · Trader decision view: valid zones, valid rejections, one-screen decision

**Status:** implemented 2026-10-21 (working tree, uncommitted). The owner delegated Q1–Q8 ("you call, no need to
wait for my answer"): the calls are in §5, the development results in §6, the implementation in §8. Both
viewers were restarted with it (owner authorization, 2026-10-21).

**Goal (owner, 2026-10-21):** *"Mechanical does not mean marks only for display. We need a valid FVG / OB and a valid
rejection, so that in one view the trader can decide to enter or not."*

Evidence: owner screenshots `ref.png`, `ref1.png`, `ref3.png`, `ref4.png` (Downloads, 2026-10-20 / 21) — gold and
natural gas, live and replay.

---

## 1. Problems found (owner screenshots)

| # | Problem | Where | Cause (verified in code / data) |
|---|---|---|---|
| P1 | Unlabelled horizontal lines: "what are these for?" | ref.png | 1H/4H FVG / OB zones (lq-0.5 POI facts) drawn as two bare price lines (top, bottom) with no label. Labelled liquidity levels ("1H level 3.376", "1D PDH") were judged *perfect*. |
| P2 | Cryptic letters (Z, T, CH?, EZ, R) stacked on candles | ref1.png | Marker letters are explained only in the page footnote; several facts on one candle stack. |
| P3 | Zone lines span the whole chart; the candle that created the zone is not visible | owner | Zones are price lines, not boxes anchored at their origin candle. |
| P4 | "Why so many yellow R?" | ref3.png | ez-0.1 draws an `R` for **every** rejection of every move-linked zone on the entry timeframe. A zone produces a rejection on almost every candle that dips into it and closes outside (`facts/zones01_reject.rejections` numbers them 1, 2, 3 … until the zone ends); overlapping zones stack (`RR`, `RRR`); long and short Rs appear together while Stage A bias says WAIT. Gold, 2026-10-20: 408 1M rejections, 0 Stage A passes. Natural gas development: 49,844 rejections, 15,118 first rejections (≈ 70 % repeats). |
| P5 | "These are not rejection candles — if they are, which FVG?" | ref4.png | The Rs belong to small 1M/3M/5M zones that are **not drawn**; the marker never names its zone. The rule is purely mechanical: a one-tick touch plus a close outside. It does not check (a) that price left the zone and came back — candles continuing the move that created the FVG count from the very next bar; (b) candle shape — dojis / indecisive candles count; (c) which zone the trader is looking at. A genuine pin bar can be counted against a *different* zone. |

The ez-0.1 rule is a correct *description* (price did trade into a zone and close outside), but not a trading
signal: after costs all rejections average ≈ −0.4 R on both markets (gold dev; natural gas dev Apr–Jul, §6).

---

## 2. Agreed principles

1. ~~Trading view is the default (owner, 2026-10-20).~~ **Superseded 2026-10-27 (owner): every page opens in Analysis view and on Live**, desktop and phone; the switch is not remembered. `?view=trading` opens Trading view; `?mode=replay` (or a `?date=` / `?at=` / `?zone=` link) opens Replay.
2. **Nothing on the chart without a name.** Every line, box and marker says what it is (axis tag or label) and has a
   plain-language hover tooltip: *what · timeframe · when formed · state · why it matters*.
3. **Zones are boxes anchored at their origin candle** (owner, 2026-10-20), not lines across the chart.
4. **Only valid zones and valid rejections are signals.** Mechanical facts stay available in Analysis view; the
   trading screen shows what passes the rules in §3–§4.
5. **One screen, one decision.** The trader sees bias → liquidity → structure → zone → rejection → entry / stop /
   target, and the answer *enter / not yet / nothing to do*.
6. **Display never changes the engines.** Accepted facts (lq-0.5, zone-0.1, ez-0.1, regime-0.3, struct-0.1, Stage A
   stagea-0.1) are unchanged; new rules are new versions beside the old ones, tested on development data first.

---

## 3. Valid FVG / OB (entry zone)

A zone is a **valid entry zone** when all hold:

| # | Condition | Source |
|---|---|---|
| V1 | Qualified FVG or OB by the existing detection rules (FVG: gap ≥ 0.15 ATR, middle candle ≥ 1 ATR range with a body ≥ 50 % in the gap direction, no session discontinuity; OB: last opposite candle before a structure break with a displacement FVG) | zone-0.1 §5 / lq-0.5 — unchanged |
| V2 | On the selected **entry timeframe** | owner setting |
| V3 | Created by the **structure move in the bias direction** (the move OB's break at or after the qualifying liquidity event) | Stage A `structure` step |
| V4 | Confirmed (FVG: candle 3 closed; OB: break candle closed) and known at the decision instant | zone-0.1 times |
| V5 | Still valid: not fully mitigated, not invalidated (no close through), not expired | zone-0.1 lifecycle |
| V6 | Fresh: the number of earlier returns allowed (*open*, §5 Q4) | new |

Zones failing V3 are context (Analysis view), not entry zones.

**Drawing.**
- FVG box from candle 1 of the three-candle pattern; the displacement (middle) candle subtly outlined; top / bottom =
  the stored gap. A small tick at candle 3's close marks *became valid* (no look-ahead in replay).
- OB box from the OB candle; top / bottom = the engine's high / low (no body-vs-wick reinterpretation); a faint link to
  the structure break that confirmed it.
- Box extends right while active; shade changes when touched; ends (and fades, hidden in Trading view) when
  mitigated, invalidated or expired.
- Other-timeframe zones start at the origin candle's opening time (a 5M zone on a 1M chart covers the five 1M bars
  of its candle); the label carries timeframe and formation time, e.g. `5M FVG ▲ 4150.64–4152.00 · 19:55`.
- If a zone type's origin candle is not stored, report it — never guess.

---

## 4. Valid rejection candle (proposed `ez-0.2`, beside ez-0.1)

A **valid rejection** is a closed candle of the entry timeframe that meets all of:

| # | Condition | ez-0.1 today |
|---|---|---|
| R1 | On the **valid entry zone** (§3), not any zone | any move-linked zone |
| R2 | After the zone is confirmed | yes |
| R3 | **Price left and came back**: after confirmation, price moved away from the zone by a minimum distance before this return (*open*, Q1); candles continuing the creating move are never rejections | no — counts from the next candle |
| R4 | **Wick enters the zone** by a minimum depth (*open*, Q2) | one tick of overlap |
| R5 | **Closes back outside on the trade side** (bull: close > top; bear: close < bottom) | yes |
| R6 | **Rejection shape**: zone-side wick clearly larger than the body; close in the trade-side part of the range; no doji / indecisive candle; candle colour rule (*open*, Q3) | no |
| R7 | Zone still valid at the candle's close (V5) | yes |
| R8 | **Touch count** within the allowed limit (*open*, Q4) | unlimited (numbered) |

Entry reference = the rejection close; stop = zone far edge ± the profile's stop buffer (unchanged from ez-0.1);
target per the plan under test.

**On the chart:** Trading view marks only full Stage A setups (`Setup ▲ / ▼`, with the zone box and entry / stop /
target lines); Analysis view marks `✓ Rejection` (ez-0.2 valid) and the zone's first close-outside `R1`, every
verdict explained on hover.

---

## 5. Decisions (Claude, under owner delegation 2026-10-21)

| Q | Decision (implemented) | Why |
|---|---|---|
| Q1 | Left and came back = at least **2 consecutive closed candles fully outside** the zone on the trade side **and** an excursion of at least **max(zone height, 0.5 × ATR14)** of the zone's own timeframe before the return. A candle on the far side (crossing the zone) or an invalid candle resets the count. | Separates the creating move and chop inside the zone from a real retest; ATR keeps it market-neutral (gold and natural gas). |
| Q2 | The wick must reach **≥ 25 % of the zone's height** inside it (strictly inside). | A one-tick touch is not a test of the zone. A midpoint (50 %) rule was not measured. |
| Q3 | Two shapes, both closing **in the trade direction**: *rejection wick* (zone-side wick ≥ body and ≥ 40 % of the range, close in the trade-side 40 %) and *reclaim body* (body ≥ 60 % of the range, close in the trade-side 25 %). Dojis / balanced candles pass neither. | The two rejection candles traders use (pin bar / hammer and engulfing-type reclaim). |
| Q4 | **First return only.** Within that return only its first ez-0.1 rejection is graded (a failed first candle is not retried later in the same return). | "Fresh zone". |
| Q5 | One selected entry timeframe (the existing Entry selector: 1M / 3M / 5M). | Unchanged selector. |
| Q6 | Only the **Stage A entry zone** (bias + zone side + liquidity + structure). | One screen, one decision. |
| Q7 | Near misses: Analysis view only — the zone's first close outside as grey `R1`, every ez-0.2 verdict in the hover. | Trading view stays clean. |
| Q8 | Zone retirement **not adopted**; first return only (Q4) already stops a zone producing more setups. | No evidence for a separate rule (§6). |

Verdict codes per ez-0.1 rejection: `VALID`, `NO_DEPARTURE`, `LATER_RETURN`, `REPEAT`, `SHALLOW`, `SHAPE`
(`facts/rejection_quality.py`). The page's Stage A chain is **stagea-0.2**: bias → zone side → liquidity → structure →
**valid rejection** (the ez-0.2 verdict). stagea-0.1 (first close-outside) stays in code and the forward trackers record
both rules for every rejection.

---

## 6. Results (development data only; gold validation / holdout and natural gas from 1 Aug sealed)

Method: the cached ez-0.1 signals and sim-0.1 outcomes (stop guard on, one trade at a time, primary cost row), each
rejection graded by ez-0.2 from the same per-day payload the viewer builds; entry timeframes 1M + 3M + 5M unless noted.
Mean net R per trade [90 % bootstrap range].

**Grading funnel (entry timeframes)**

| | Gold (48,481 rejections) | Natural gas (49,844) |
|---|---|---|
| NO_DEPARTURE (creating move / chop) | 17,772 | 20,665 |
| LATER_RETURN | 10,528 | 12,303 |
| REPEAT (same return) | 9,162 | 7,952 |
| SHALLOW | 4,755 | 5,942 |
| SHAPE | 3,556 | 1,401 |
| **VALID** | **2,708 (5.6 %)** | **1,581 (3.2 %)** |

**Outcomes, 2R target** (1R, 3R and no target point the same way; `quality_*.json` in the session scratch)

| Set | Gold n | Gold mean | Natural gas n | Natural gas mean |
|---|---|---|---|---|
| all ez-0.1 rejections | 3,449 | −0.20 [−0.24, −0.16] | 2,624 | −0.45 [−0.50, −0.40] |
| ez-0.2 VALID | 1,190 | −0.26 [−0.33, −0.20] | 829 | −0.44 [−0.53, −0.35] |
| VALID on the bias side | 225 | −0.20 [−0.35, −0.04] | 186 | −0.63 [−0.81, −0.45] |
| stagea-0.1 chain (first close-outside) | 13 | +0.22 | 21 | +0.34 [−0.23, +0.93] |
| **stagea-0.2 chain (valid rejection)** | **2** | −1.22 | **7** | −1.08 |
| 15M all ez-0.1 rejections | 510 | −0.08 [−0.17, +0.01] | 536 | −0.23 [−0.33, −0.13] |
| 15M ez-0.2 VALID | 49 | −0.37 [−0.66, −0.07] | 44 | −0.31 [−0.60, −0.02] |

**Reading (no target picked after the fact):**
1. ez-0.2 does what the owner asked of the *chart*: it removes ≈ 95 % of the rejection marks, and every remaining one is
   a first return with a real wick and shape on a zone the trader can see.
2. It does **not** improve outcomes on either market. Gross R stays ≈ 0 and costs decide: a valid-looking rejection
   candle is not, by itself, an edge on 1M–15M. On 15M it is worse than all rejections.
3. stagea-0.2 leaves 2 (gold) and 7 (natural gas) development trades — far too few to judge; stagea-0.1 stays
   inconclusive (13 / 21 trades). Neither rule is evidence of an edge.
4. Next evidence: the forward trackers (both chain rules per rejection) and the owner's chart review of ez-0.2
   rejections (D5). Research directions not yet tested: higher-timeframe entry zones (15M / 1H) with a lower-timeframe
   valid rejection; a target at the next opposite liquidity instead of fixed R; session filters.

---

## 7. To-do list (status 2026-10-21)

### A. Readability (display only)
- [x] A1 Every chart object named: zones as labelled boxes, liquidity lines titled, marker words.
- [x] A2 Hover tooltip for every box, line and marker in plain language (`#tvtip`, `TV.hit`).
- [x] A3 Marker letters replaced by words (Taken, Swept, Run, Touched, Invalidated, Mitigated, ✓ Rejection, Setup ▲/▼,
      BOS ▲ …); markers on one candle and side merged into one chip (`TV.mergeMarkers`).
- [x] A4 One colour per meaning: bull zone sky, bear zone pink, buy-side orange, sell-side teal, previous day purple,
      spent grey, setup amber; key in the "On this chart" list.

### B. Zones as boxes
- [x] B1 FVG box from candle 1, OB box from the OB candle; ▾ where it became valid; dotted outline on the candle that
      made it (when its timeframe is on the chart); Trading view marks each entry zone's structure break.
- [x] B2 Lifecycle: the box ends at invalidation / expiry / gap / full mitigation; spent zones grey (Analysis) or hidden
      (Trading).
- [x] B3 Other-timeframe zones start at the origin candle's open; labels carry timeframe and formation time.
- [x] B4 Trading view: zones beyond 3 × ATR(15M) of price hidden; liquidity = the 2 nearest active levels above and
      below, active levels near price and levels taken / swept inside the Stage A window.
- [x] B5 Every ez / lq-0.5 zone stores its origin (`formed_at`); none missing.

### C. Trading view / Analysis view
- [x] C1 View switch in the chart toolbar; Trading view default until 2026-10-27, now **Analysis view on every open** (not remembered).
- [x] C2 Trading view: Stage A entry zones, liquidity, `Setup ▲/▼` markers only, entry / stop / first-target lines;
      analysis-only side panels hidden.
- [x] C3 Analysis view: every fact as before, zones as named boxes (no bare lines), all markers.
- [x] C4 "On this chart" list in the decision panel; hovering a listed zone highlights its box, clicking selects it.
- [x] C5 ez markers: Analysis only, `✓ Rejection` (ez-0.2 valid) and grey `R1` (first close-outside); repeats in the
      hover; all shown for the selected zone.

### D. Valid rules
- [x] D1 Q1–Q8 decided (§5, owner delegation).
- [x] D2 Rule written (§4, §5; `facts/rejection_quality.py`).
- [x] D3 ez-0.2 implemented beside ez-0.1 (ez-0.1 rejections unchanged; the verdict is an 8th element of each payload
      entry); stagea-0.2 in `setups/stage_a_chain.py` and `chain.js` (parity-tested).
- [x] D4 Development backtest, both markets (§6).
- [ ] D5 Owner chart review of ez-0.2 rejections on sample days: Pass / Not a rejection / Unsure.
- [x] D6 Q8 decided: no retirement rule (§5).

### E. One-screen decision
- [x] E1 Setup chart: the setup zone box, its structure break, entry / stop / target lines.
- [x] E2 Decision card: **▲ LONG / ▼ SHORT setup on the last closed candle**, **Wait for a rejection candle at N entry
      zones**, or **Nothing to do** with the step that stops it; levels with the first target in R; each step's reason.
- [x] E3 Near misses in Analysis view (C5).
- [x] E4 Forward trackers record stagea-0.2 and stagea-0.1 per rejection (`passes`, `quality`, both step lists).

### F. Open
- [ ] D5 owner chart review.
- [ ] Owner: keep stagea-0.2 as the page's rule, or also show stagea-0.1 setups, once forward data exists.
- [ ] Commit: only on the owner's explicit request.

---

## 8. Implementation record (2026-10-21)

| Area | Files |
|---|---|
| ez-0.2 rule | `facts/rejection_quality.py` (new); `facts/entry_zones.py` (`Result.quality`); `viewer/entry_overlay.py` (8th entry element, `quality` block) |
| Chain | `setups/stage_a_chain.py`, `viewer/static/chain.js` (`rule`: first / valid; `quality_reason`) |
| Page | `viewer/static/tradeview.js` (new, tv-0.1); `viewer/static/app.js` (views, boxes, tooltips, markers, decision card); `viewer/static/index.html`; `viewer/server.py` (serves tradeview.js) |
| Tracker | `research/stagea_forward.mjs` (both rules, verdicts) |
| Tests | `tests/test_sentinel_rejection_quality.py` (new, 11), `tests/test_sentinel_trade_view.py` (new, 9), chain parity for the valid rule; the wiring tests of the old display updated to the new design (entry zones, chain, candidates, mtf, sessions). Page, live and profile modules: 403 passed. |
| Browser check | Natural gas development day 2026-06-02 (1M): Nothing to do, Wait (3 entry zones) and the ▲ LONG setup at 14:44 rendered with boxes, lines, steps and hover tips; Analysis view boxes; no page errors. |

Unchanged: zone-0.1, lq-0.5, `facts/zones.py`, the ez-0.1 rejection set, regime / structure engines, accepted
artifacts, database. The ez payload gains the verdict element and the `quality` block; ez-0.1 rows are otherwise
unchanged.

## Only what can still happen (2026-11-11, owner)

Trading view draws an EMA5 / EMA buy setup only while it can still lead to a trade: a heads-up still **forming**
(gap + return printed, waiting for the confirm candle, with its "ready if the next close is …" line) or a signal trade
still **waiting / open**. Failed setups (grey G · R · ✕ no confirm) and finished ones (win, loss, void, skipped) are
hidden there and stay in Analysis view for review. A **picked** setup always draws in Trading view too: the one whose
🔔 alert was shown from Telegram or the alerts list (the alert time falls between its gap candle and 15 min after its
end), or the one clicked in a strategy list — so every message still lands on its marks. Code: `setupOnChart()` in
`viewer/static/app.js`; test `test_trading_view_draws_only_setups_that_can_still_happen`.

Same day, same idea for your own trades: the **Active only | Full day** switch beside the Trading view button
(⚙ Chart → Your trades holds Off / Active only / Full day / All). Active only draws just the open position and its own
fills (from its oldest open lot), never the fills of closed trades.
