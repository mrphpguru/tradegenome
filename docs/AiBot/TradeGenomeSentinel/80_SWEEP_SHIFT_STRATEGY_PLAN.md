# 80 · Sweep + shift: strategy plan (lifecycle step 1, no code)

Status: **researched 18 Nov 2026: NO CANDIDATE on all six instruments (§9).** Plan below as written before the run. The owner agreed (18 Nov) to split doc 79 in two:
- the **decision coach** is a tool for every strategy (doc 79);
- **"Sweep + shift"** is a strategy of its own, which follows the strategy lifecycle like every other.

This doc is step 1 of that lifecycle: the rule in plain words, one worked example, the variants to compare, and the
tests fixed **before** any data is read.

Strategy id: **`sweep-shift`**, first version **`ss-0.1`** with 8 variants (§4).

---

## 1 · The idea in one line

Price runs the stops on one side (a **sweep** of liquidity), then structure **shifts** the other way on the 3-minute
chart. Trade the shift, with the stop beyond the sweep's wick and the target at the next liquidity on the other side.

## 2 · The rule (sell; buy is the mirror)

| # | Step | Rule |
|---|---|---|
| 1 | **Context** | The context timeframe is **trending down** at the sweep candle's close: 15M only, or 15M and 1H both (variant). Labels come from the regime labels the viewer already shows (regime-0.2 / 0.3 `trending_down`). Transition, range or unknown → no trade. |
| 2 | **Liquidity** | A named level **above** price, not yet taken: a 1H or 4H swing high, an equal-highs pool, the previous day's high (PDH), or **the Asia session high** (owner, 18 Nov). These are lq-0.5 facts, as drawn in Trading view today, plus the session level. |
| 3 | **Sweep** | A closed **3M** candle whose high trades at least 1 tick above the level and that **closes back below it**. The sweep high is the highest high of that candle. A close above the level is a break, not a sweep: the level counts as taken, no setup. |
| 4 | **Shift** | Within **20 3M candles (1 hour)** after the sweep, a struct-0.1 **CHoCH down** or **MSS down** on 3M (variant), on a candle close. If price closes above the sweep high first, the setup ends. |
| 5 | **Entry** | (a) **On close:** sell at the open of the candle after the shift candle. Or (b) **FVG retest:** a sell limit at the middle of the first 3M bearish FVG made by the shift move; it fills when a 1M candle trades through it. The limit is cancelled after 10 3M candles (30 min), or if price reaches the target or closes above the sweep high first. |
| 6 | **Stop** | The sweep high **+ 0.1 × ATR(15M)**, rounded up to the tick. Never fixed points. |
| 7 | **Target** | The **next untaken liquidity below** the entry: a 1H / 4H swing low, an equal-lows pool, the PDL or the Asia session low. |
| 8 | **R:R gate** | Reward ÷ risk at the entry price must be **≥ 1.5**, otherwise no trade, recorded as "no room". |
| 9 | **Manage** | Stop or target only. Both in one 1M minute counts as the stop. One trade at a time per instrument. A skipped setup does not block the next one. |

**Costs:** each instrument's CoinDCX fee per fill, plus 1 tick of slippage on the entry and on the stop. A limit entry
at the FVG gets no slippage.

**Units:** every price distance is in the instrument's own ATR and tick, so one rule fits every instrument, current
and future. No "points" are hard-coded.

## 3 · Worked example (sample prices, gold, sell)

1. **Context:** 15M is trending down; 1H is also down.
2. **Liquidity:** the 1H high at 3872.40 is untaken.
3. **Sweep:** the 17:51 3M candle trades to 3873.60, then closes at 3870.90, back below the level.
4. **Shift:** the 18:00 3M candle closes at 3861.20, below the last swing low 3863.80. That is a **CHoCH down**.
5. **Stop:** 3873.60 + 0.1 × ATR(15M) of 10.0 = **3874.60**. **Target:** PDL **3842.10**.
6. **Entry and R:R:**
   - On close: entry 3861.20 → risk 13.40, reward 19.10 → **R:R 1.43, under 1.5: no trade.**
   - FVG retest: the FVG runs 3862.90–3865.10, so the limit is at 3864.00 → risk 10.60, reward 21.90 → **R:R 2.07: the
     trade is taken** if the limit fills within 30 min.

## 4 · The 8 variants (fixed now)

| Variant | Shift | Entry | Context |
|---|---|---|---|
| A | CHoCH | close | 15M |
| B | CHoCH | FVG retest | 15M |
| C | MSS | close | 15M |
| D | MSS | FVG retest | 15M |
| E | CHoCH | close | 15M + 1H |
| F | CHoCH | FVG retest | 15M + 1H |
| G | MSS | close | 15M + 1H |
| H | MSS | FVG retest | 15M + 1H |

**Reported, never chosen:**
- **counter-trend sweeps:** the same steps with context against the trade, for the coach's counter-trend option;
- every R:R gate refusal ("no room").

## 5 · How it differs from SBR (parked 13 Nov, no edge)

SBR (doc 74) is a close cousin: sweep → break → retest. It found 37 trades, 4 wins, −37R on gold. The differences are
deliberate, and the research must show whether they matter:

| | SBR (sbr-0.1 / 0.2) | Sweep + shift (ss-0.1) |
|---|---|---|
| Context | 3 of 4 timeframes (4H · 1H · 30M · 15M) trending: very strict, so very rare | 15M (or 15M + 1H) trending |
| Liquidity | 1H levels and pools only; PDH / PDL never count; a 240-min window | 1H / 4H swings, equal highs / lows **and PDH / PDL** |
| Sweep | "taken or swept" (a break counts too) | **wick through, close back**: a break is not a sweep |
| Shift | any struct-0.1 break that created a zone | **CHoCH or MSS only**, within 1 hour of the sweep |
| Entry | a rejection candle at a zone retest (ez-0.2 shape) | on the close, or a limit at the FVG middle (no candle-shape test) |
| Stop | beyond the zone | **beyond the sweep wick** |
| Target | next liquidity | next liquidity, **with an R:R ≥ 1.5 gate** |

**Honest prior:** gold's 3M results so far are weak. EMA5 is thin, SBR found nothing, and "valid" rejection candles did
not help (doc 32 §6). Expect most cells of the matrix to be flat or negative. The point of the research is to find out
**where, if anywhere**, this works, not to make it look like it works.

## 6 · Research (lifecycle step 2): data, periods and the pre-registered test

**Branch and folder:** `exp/sweep-shift` and worktree `~/sentinel/tg-sweep-shift` on the T40 (sparse, as tg-sbr). The
folder is `research_sweep_shift_<date>`. Both links (PC and phone) come from the home page.

**Instruments and data** (CoinDCX 1M from the database; periods from each instrument's profile):

| Instrument | Data | Development | Sealed (test) |
|---|---|---|---|
| Gold | 9 Jan 2026 → | 19 Feb – 24 Jun | 24 Jun → (validation + holdout together) |
| Silver | 19 Jan 2026 → | 19 Feb – 1 Aug | 1 Aug → |
| Natural gas | 1 Apr 2026 → | 1 Apr – 1 Aug | 1 Aug → |
| Crude | 1 Apr 2026 → | 1 Apr – 1 Aug | 1 Aug → |
| BTC · ETH | 2021 / 2022 → | profile start – 1 Aug | 1 Aug → |

Every sealed period ends where that instrument's research data ends. Live recordings after that are the paper record.

**The test, fixed now** (for each instrument):

1. **Development:** run all 8 variants. On each instrument, the variant with the best average net R among those with
   **≥ 30 trades** becomes that instrument's candidate. If no variant reaches 30 trades or a positive average, the
   instrument has **no candidate** and its result is "no winner".
2. **Sealed:** run **only the candidate**, once. **PASS** = average net R > 0, with ≥ 30 trades, and the
   random-direction control as good in **≤ 5 %** of 1,000 runs. The control uses the same entry minutes, stops and
   target distances, with a random side.
3. All 8 variants are also **reported** on the sealed period, for the matrix only. A variant that looks better there
   cannot be chosen from it: that would need a new pre-registered test on forward (paper) data.
4. **Reported:**
   - CHoCH vs MSS and close vs FVG, side by side per instrument (the owner's question);
   - by session (doc 76 table);
   - by month;
   - "no room" refusals;
   - counter-trend sweeps;
   - win %, PF, worst drawdown and longest losing run.

With 6 instruments × 8 variants, some cells will look good by luck. That is why only one candidate per instrument
meets the sealed data, and why the random control sits beside every cell.

## 7 · After the research (lifecycle steps 3–8)

| Step | What |
|---|---|
| Library | `strategy_library/entries/sweep-shift/` with ss-0.1 and the frozen variant definitions (doc 48) |
| Owner decision | Per instrument: go live on paper with its candidate (PASS), go live anyway on paper (as EMA5 silver), or park (as SBR) |
| Registry | `sweep-shift` with per-market `settings` (the chosen variant), `since`, `backtest_to`, baselines from the live engine's own code (parity with the research, as EMA5 silver: 536 = 536) |
| Strategies page | Backtest · paper · since live · your trades; the session table; plus the **"which works where" card**, the 8-variant matrix for that instrument (mockup screen 5) |
| Alerts | Forming ("ready if a 3M close < …"), READY, void / no room, result, as EMA5. The decision coach (doc 79) adds your size and your rules to the READY message |
| Paper | Judged after 30 closed trades per instrument |
| Changes | A new version (ss-0.2 …) with its own record. Dropping a session is a new version (doc 76) |

## 8 · Owner answers (18 Nov 2026)

1. **Liquidity set:** PDH / PDL, 1H / 4H swings, equal highs / lows, **plus the Asia session high / low**: the high and
   low of the doc 75 Asia session, usable from that session's close until the end of the same CoinDCX day (05:30 IST).
2. **Windows kept:** the shift within 1 hour, the FVG limit's life of 30 min, the stop buffer of 0.1 × ATR(15M).
3. **3M only** for ss-0.1.
4. **Crypto included:** BTC and ETH run in the same research as the four commodities.

Next: the research (§6), pre-registered and committed before any result is read.

## 9 · Result (18 Nov 2026)

Pre-registered run on branch `exp/sweep-shift` (pre-registration cef3d60a, results 112333ad), folder
`research_sweep_shift_2026-11-18` (home page → Experiments).

- **No variant reached 30 development trades on any instrument**, so no candidate exists and nothing met the sealed
  test.
- **Gold traded once in 10 months.** On the metals and energy, **24 of 24 trades lost**. BTC had 54 trades over A–D and
  lost on every variant. ETH: +1.1R on 7 trades.
- **Why:**
  1. The 15M trend filter removes ~90 % of sweeps.
  2. A 3M CHoCH / MSS within an hour of a sweep is uncommon.
  3. The nearest untaken liquidity is usually 3–18R away, so a stop just beyond the wick is almost always hit first.
- **Next (owner's choice):**
  - park it, as SBR; or
  - write an ss-0.2 in advance (looser context, a nearer target) and judge it only on forward / paper data, because
    every stored month has now been read for this idea.
