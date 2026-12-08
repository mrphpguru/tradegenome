# Asia sweep → London reversal — pre-registration (2026-12-08)

Written and committed **before any result was read** (doc 81 §2.2). Research only: nothing here touches Sentinel
(doc 81 §2.3). Branch `exp/asia-sweep-london`, worktree `~/sentinel/tg-asia-sweep-london` (T40).

Owner, 8 Dec 2026: "new strategy of gold: 1. Asia session high low; 2. London pre-session Asia liquidity sweep; 3. in
the first hours of London we try to catch the move; plan an entry model, risk management, target." Then, on the
draft plan: "test every aspect; both directions, and side by side follow the trend also; data will decide; no fixed
rule, test in different angles; follow the research rule; if it does not make money we delete it."

**What is already known (why the question is narrow).** Sweep · Break · Retest (doc 74), Sweep + shift (doc 80, which
already used the Asia high / low as one liquidity level among many, at any hour) and SMC sweep → CHoCH → OB (5 Dec)
had no edge. **The question here is the time-of-day version only:** the Asia box, swept in the pre-London / first
London hours, traded back to the other side of the box. If the time window carries no edge, this fails like the others.

Lessons applied (memory `strategy-research-lessons` 1–12): costs first, same-risk random control, islands
(neighbours, net without the best 3), halves, replication on markets that did not shape the rule, sealed data untouched,
confirmation entry tested, wide targets before exit tuning, management rules reported as R saved vs R given up.

## 0 · Session times (owner: "what does the world say")

There is no single standard. The common ones, all on the **London clock** (so UK summer time is handled the same way
as the doc 75 session catalog):

| Name | London time | IST in winter (summer: −1 h) |
|---|---|---|
| Tokyo / Asia session (doc 75) | 00:00 – 09:00 | 05:30 – 14:30 |
| Frankfurt open ("pre-London", 1 h) | 07:00 | 12:30 |
| London open | 08:00 | 13:30 |
| London kill zone (doc 75) | 07:00 – 10:00 | 12:30 – 15:30 |
| NY open (approx.) | 13:00 | 18:30 |

"Pre-London is 2 h" = the box ends at 06:00; "90 min" = 06:30; "Frankfurt" = 07:00. All three are tested (§1.1).
The doc 75 catalog has no pre-London window; it is **not** added (that would change Sentinel). Only if a variant goes
live would a neutral window be proposed to the owner.

## 1 · The rule family (sell; buy is the exact mirror)

1M data from `instrument_bars` (read-only), 5M candles built on UTC 5-minute boundaries, 15M ATR(14, Wilder). Days
Monday–Friday (London date). All times London clock.

1. **Asia box:** high and low of the 1M bars from 00:00 to the box end **B** (§1.1). ATR = 15M ATR(14) at B.
   Skip the day if fewer than 80 % of the box minutes exist (data hole).
2. **Sweep (window B → 10:00):** a 1M high above the box high by at least max(1 tick, 0.05 × ATR). The sweep extreme
   **X** is the highest high since the sweep, updated until entry. A sweep that runs away dies: a 5M close more than
   1.0 × ATR above the box high (a real breakout, not a trap).
3. **One trade a day.** The first side to give an entry trades. If **both** sides were swept before any entry, the day
   is skipped (counted as "both swept").
4. **Entry models (all reported):**
   - **E1 · back inside:** the first 5M close back below the box high after the sweep; sell at the next minute's open.
   - **E2 · CHoCH:** reference = the most recent confirmed 5M swing low (2 candles each side) before the sweep extreme's
     candle; the first 5M close below it after the sweep; sell at the next minute's open.
   - **E3 · CHoCH + 50 % pullback:** after the E2 signal, a sell limit at X − 0.5 × (X − LL), LL = lowest low since
     the CHoCH, re-set at each 5M close; fills at the first minute whose high reaches it (at the limit, or the
     minute's open if higher). Cancelled at 11:00 or if price trades above X.
   - Entries (E1, E2 signals) only until 10:00.
5. **Stop:** X + 0.1 × ATR. R = stop − entry. No trade if R < 0.2 × ATR or R > 2 × ATR.
6. **Targets / exits (same trades, management only; all reported):**
   - **X1 · other side:** all at the box low.
   - **X2 · fixed 2R:** all at entry − 2R.
   - **X3 · half and half:** half at the box middle, the rest at the box low, stop unchanged.
   - No trade if the box low is less than 1.0 R from the entry (same trade set for every exit).
7. **Time exit T:** close what is left at **13:00** (before New York) or **16:00** (London close). Both reported.
8. **Trend filter F (owner: "side by side follow the trend"):**
   - **F0** none (both directions);
   - **F1** with the 15M EMA200 at entry (sell only below it, buy only above);
   - **F2** with the previous London day (sell only if yesterday closed down, buy only if up).
9. **Fills:** stop and a target in the same minute → stop. In the entry minute a target counts only if the minute
   closes beyond it. Costs: the profile fee per fill + the profile primary slippage per market fill (limit entries
   have no entry slippage).

### 1.1 · The grid (fixed now, nothing added after results)

Box end B ∈ {06:00, 06:30, 07:00} × entry {E1, E2, E3} × exit {X1, X2, X3} × time exit {13:00, 16:00} × filter
{F0, F1, F2} = **162 variants**. **Primary (named before results):** B 07:00 · E2 · X1 · 13:00 · F0.

## 2 · Data and periods

- **Gold** (CoinDCX XAU-USDT perpetual): **development 19 Feb → 24 Jun 2026** (profile `xau`) is the only gold data
  read for choosing. **Validation 24 Jun → 17 Aug** is opened once, for at most 3 finalists. **Holdout 17 Aug → now**
  stays sealed: opened once, for one finalist, only with the owner's yes.
- **Replication** (markets that did not shape the rule; development periods only, sealed data never read): silver,
  crude, natural gas, BTC, ETH.
- Honest limit: gold development has ~89 weekdays, so at most ~89 trades per variant. Small samples are noisy; the pass
  line below is built for that.

## 3 · Measures

Per variant: trades, win %, profit factor on net R (primary), average and total net R, worst drawdown (R), worst losing
streak, costs as % of gross, hold time, funnel (days / box ok / swept / both swept / entered / skipped by R or
target), by side, by development half, net without the best 3, by box-width third, by weekday. For X3 and the time
exit: R saved vs R given up against X1.

## 4 · Random control

Same entry minute and price, side by coin flip, **same risk and the same target distances** (mirrored), same exit and
time exit, 500 seeds. Two bars:
- **plain:** the variant's own random 95th-percentile profit factor;
- **selection-adjusted:** for each seed, the best profit factor among all 162 random variants; its 95th percentile.
  Any variant other than the primary must beat this bar (we picked it as the best of 162).

## 5 · Pass line

**Gold development, for the primary or the best variant, all of:**
1. ≥ 40 trades (fewer → "too few to judge", never a pass);
2. profit factor ≥ 1.30 and average net R > 0;
3. beats the random bar (§4: plain for the primary, selection-adjusted for any other);
4. net positive in both development halves;
5. net > 0 after removing the 3 best trades;
6. not an island: at least 2 of its neighbours (box end ± 30 min, the other time exit) have profit factor > 1.0.

**Then, in order (each a stop if it fails):** validation (one look, ≤ 3 finalists): profit factor > 1.1 and net
positive → replication: profit factor > 1.0 and average R > 0 on at least 2 of the 5 other markets with ≥ 20 trades →
holdout one-shot (owner's yes) → paper. Anything less = no edge, and the owner chooses delete (owner: "if it does not
make money we delete it") or archive.

## 6 · What is not done

No parameter search beyond the 162 variants. Any later idea is a new, separately registered step with its own entry in
REPORT.md.
