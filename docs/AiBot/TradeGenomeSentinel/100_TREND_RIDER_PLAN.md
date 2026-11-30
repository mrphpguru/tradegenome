# 100 · Trend Rider: strategy plan (lifecycle step 1, no code)

Status: **plan written 30 Nov 2026; owner "Ok" to all defaults; researched 30 Nov on `exp/trend-rider` — FAIL in stages 1–2: tr-0.1 and its 9 variants pass on 0 of 4 CME-type markets (best: gold + 3R target, PF 1.34, failed only the random control). No finalist; sealed data not opened. Report: `research_trend_rider_2026-11-30/REPORT.md`. Owner to choose delete / archive.**
Owner, 30 Nov 2026: "Yes I like your idea, we will do … Write the trend following."

It is built from the lessons of the EMA 5/9 hammer and EMA20 reclaim studies
(`exp/ema20-reclaim-5m`: `CONCLUSION.md`, `LEARNINGS.md` 1–28; shared memory `strategy-research-lessons`):
candle patterns alone have no edge here; **trend** and **letting winners run** do; break-even and tight trails cut
the winners; a **confirmation entry** removes the trades that are wrong from the start; fees decide 1–5M trades.

Strategy id: **`trend-rider`**, first version **`tr-0.1`**, with a short list of variants (§5).

---

## 1 · The idea in one line

Trade only **with an established 15-minute trend**. Use the owner's **5M EMA20 reclaim** as the timing of the
pullback inside that trend, **enter only once price proves it** (+0.5R beyond the break), and **let the trade run**
to a wide target with no break-even.

## 2 · The rule (buy; sell is the mirror)

| # | Step | Rule |
|---|---|---|
| 1 | **Trend (15M)** | At the close of the 15M candle before C0: 15M close > 15M EMA50, 15M EMA20 > 15M EMA50, and 15M EMA50 higher than 4 candles (1 h) earlier. **Established:** EMA20 has been above EMA50 for at least 8 closed 15M candles (2 h). |
| 2 | **Reclaim C0 (5M)** | The previous 5M close was at or below the 5M EMA20; C0 is **green** and closes **above** the 5M EMA20. (The owner's rule, unchanged.) |
| 3 | **Pullback (C1, C2)** | At least one of the next two 5M candles is **red**; neither closes below the 5M EMA20 (a close below cancels). |
| 4 | **Mark** | The red candle's high (the later red one if both are red) = the **level**. R = level − C0 low + 1 tick. |
| 5 | **Size gates** | Skip if R < 4 × the round-trip cost (fees decide small trades) or R > 2.5 × ATR(14, 5M) (too wide a stop for a 5M entry). |
| 6 | **Confirmation entry** | Buy-stop at **level + 0.5R**, live until the end of C5 (25 min after C0). Not filled → no trade (these are the "wrong from the start" setups). Filled at the stop price, or at the minute's open if it gapped past. |
| 7 | **Stop** | C0 low − 1 tick. Never moved to break-even. |
| 8 | **Target** | **level + 4R** — measured from the level, not from the later fill (re-measuring from the fill put the target beyond where winners go). |
| 9 | **Deadline** | If the trade has not reached +0.5 × (its own risk) after **30 minutes**, move the stop to −0.5 × its risk. |
| 10 | **Trend exit** | If a 15M candle closes below the 15M EMA50, exit at that close (the reason for the trade is gone). |
| 11 | **Housekeeping** | One trade at a time per market. Stop and target in the same 1M minute = the stop. A setup while a trade is open is skipped and counted. |

**Costs:** each market's CoinDCX fee per fill and the profile's primary slippage on every fill.
**Units:** every distance is in the market's own R, ATR and tick; no points are hard-coded, so one rule fits every
market.

## 3 · Worked example (sample prices, crude, buy)

1. 15M at 10:45 IST: close 70.40, EMA20 70.22, EMA50 70.05, EMA50 an hour ago 69.92 (rising); EMA20 has been above
   EMA50 since 08:15 (10 candles) → **uptrend, established**.
2. 5M C0 at 10:50: previous close 70.18 below the 5M EMA20 (70.21); C0 opens 70.17, low 70.12, closes 70.30 → green
   reclaim.
3. C1 at 10:55: red, high 70.36, close 70.27 (above the EMA20, 70.24) → **level 70.36**. R = 70.36 − 70.12 + 0.01 = 0.25.
4. Gates: cost ≈ 0.04 → 4 × cost 0.16 ≤ 0.25 ✓; ATR(5M) 0.14 → 2.5 × ATR 0.35 ≥ 0.25 ✓.
5. Buy-stop at 70.36 + 0.125 = **70.49**, live until 11:15. Filled at 11:05.
6. Stop **70.11**; target 70.36 + 1.00 = **71.36**. Risk on the fill = 0.38; reward 0.87 (2.3 : 1 on the fill).
7. By 11:35 the trade has reached 70.68 (+0.5 × 0.38 = 70.68 ✓), so the deadline does not touch it; it runs to the
   target or the stop, unless a 15M candle closes below the 15M EMA50 first.

## 4 · Why each piece (evidence)

| Piece | Evidence (EMA20 reclaim study) |
|---|---|
| 15M trend | The 5M EMA50 trend lifted gross R on all four CME-type markets; the 15M EMA50 was the only entry feature that held in both crude halves (+0.31 / +0.20 R vs −0.09 / −0.09). |
| Confirmation +0.5R | Stop-outs fell from 69 % to 55 % (+0.5R) / 48 % (+0.75R); PF up in both halves; ~1 of 106 winners missed. |
| Target 4R, no BE | Winners dip ≈ −0.5R then run ≈ +5R; every BE / trail / partial gave up 1.4–2.3 × what it saved; 4R had the best expected R. |
| 30-min deadline | Helped in both halves; 20 min too early, 30–60 min a plateau. |
| Size gates | Small risks lose most to fees (risk < 1.4 × cost: worst bucket). |
| No prior-run filter | It worked on crude only and failed on the other five markets. |

## 5 · Variants (fixed now; each one factor at a time from tr-0.1)

| Factor | tr-0.1 | Variants |
|---|---|---|
| Trend timeframe | 15M | 1H (same rules on 1H); 15M **and** 1H agree |
| Confirmation | +0.5R | at the break (0); +0.75R |
| Target | 4R | 3R; no target, exit on the trend exit only |
| Deadline | 30 min → −0.5R | none |
| Trend exit | on | off |
| Timing candle | 5M | 3M (same rule on 3M) |

12 runs per market, 72 in all. No other variant is run before the sealed test.

## 6 · Tests (fixed before any data is read)

**Markets:** gold, silver, crude, natural gas, bitcoin, ether. Crypto is reported apart (its 0.059 % fee has
killed every 1–5M rule so far).

**Stage 1 · development** (each profile's development period; crude's has been read before, so crude counts only
as a check, not as evidence). Measures as before: trades, win %, PF net and gross, net, worst drawdown, full stops,
fees as % of gross, splits by side, month, session; the same-risk random control; net without the best 3; both
halves.

**Pass for tr-0.1 (development), all of:**
1. on at least **3 of the 4 CME-type markets** (gold, silver, crude, natgas): ≥ 60 trades, PF (net) ≥ 1.20,
   beats the random control's 95th percentile, positive without the best 3, positive in both halves;
2. no CME-type market below PF 0.9.

**Stage 2 · variants** (§5) on development, judged the same way; at most **one finalist** (tr-0.1 or one variant).

**Stage 3 · one-shot sealed test** of the finalist, with the owner's yes: gold validation + holdout (24 Jun → 10 Oct),
silver / natgas / bitcoin / ether from 1 Aug to the end of their data. Pass: PF ≥ 1.15 and net > 0 on at least
2 of 3 CME-type markets tested (gold, silver, natgas). **Crude:** forward paper record from 30 Nov (its sealed data
is used).

**Stage 4:** pass → owner decides on paper trading on the Strategies page (doc 81 §4: live engine with parity,
registry, baseline, session table, alert card per doc 86). Fail → delete with one line in doc 81 §7.

## 7 · Where it lives

Doc 81: branch `exp/trend-rider`, worktree `~/sentinel/tg-trend-rider`, folder
`research_trend_rider_<date>`; nothing in Sentinel until the owner chooses "go live". The pre-registration
(this §2, §5, §6 frozen) is committed before any data is read.

## 8 · Open for the owner

1. Name `trend-rider` / "Trend Rider" — OK?
2. Trend on **15M** (proposed) or 1H?
3. Confirmation **+0.5R** (proposed; more trades) or +0.75R (smoother)?
4. Keep crypto in the test (proposed: yes, reported apart)?
5. Stage 3 uses the sealed data of gold, silver, natgas, BTC, ETH once — agreed in advance?
