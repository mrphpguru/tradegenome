# Asia sweep → 1M shift + FVG (gold) · pre-registration 0.1

Owner, 10 Dec 2026 (thread "Plan gold Asian session sweep strategy"): a YouTube rule ("Gold Asian Session Strategy
2026"). Plan agreed in the thread, then "You have all permission" (go). Rules exactly as written below; this file is
committed **before** any result is read. Experiment only (doc 81 §2): nothing in Sentinel imports or runs it.

## Rule 0.1 (the primary, judged)

All times on the **New York clock** (`America/New_York`, so US summer time is handled). IST in winter = NY + 10:30.

| # | Step | Rule |
|---|---|---|
| 1 | Days | Asia sessions that start on a NY Sunday to Thursday evening. |
| 2 | Box | High and low of the 1M candles from 16:00 to 20:00 NY (the 4H candle before Asia), **without 17:00–18:00** (CME daily break: OANDA style, memory `oanda-style-default`). Skip the day if fewer than 150 of its 180 open minutes are present. |
| 3 | Window | Sweeps, shifts and fills only from 20:00 to 24:00 NY. |
| 4 | Sweep | A 1M candle trades above the box high (look for a **sell**) or below the box low (look for a **buy**). Both sides are watched independently; the first trade of the day wins. The sweep extreme = the highest high (sell) / lowest low (buy) since the sweep, updated until the shift. |
| 5 | Swings | 1M fractal swings, 2 candles each side (known 2 candles after they form). |
| 6 | Shift (MSS) | Sell: after the sweep, a 1M candle **closes below the last known swing low** that formed before the sweep extreme. Buy: mirror. |
| 7 | FVG | A 3-candle gap in the shift's direction inside the leg from the sweep extreme to the shift candle, or completed by the candle right after the shift. Sell FVG: low of candle 1 > high of candle 3. The latest such gap is used. None → no trade from this sweep (the side may sweep again later and re-arm). |
| 8 | Entry | Limit at the **FVG's near edge** (sell: candle 3's high; buy: candle 3's low), live from the candle after the FVG is known, for **5 minutes**. Not touched → no trade ("entry must come immediately"). A limit fills at its price, no slippage. |
| 9 | SL | Sweep extreme + 1 tick-buffer (gold 0.10, silver 0.01) beyond it. Stop fills with slippage (gold 0.10, silver 0.01 = profile `primary_slippage`). |
| 10 | Min stop | Risk must be at least **3 × the round-trip cost** (2 fills of fee 0.01 % gold / 0.0118 % silver of price + one slippage), else skip (fees first, lesson 1). |
| 11 | TP | Entry ± 3R, a limit (no slippage). |
| 12 | Break-even | When a candle reaches +1R, the SL moves to entry from the next candle (a stop: slippage applies). |
| 13 | Time exit | Anything still open is closed at the 04:00 NY candle's open (with slippage). |
| 14 | One a day | At most one trade per Asia session. |
| 15 | Same candle | If a candle touches SL and TP, it is the SL. On the fill candle only the SL is checked. |

Size for $: 0.40 lots as the other gold paper rules; results are reported in R after costs.

## Variations (fixed now; reported, NOT judged on validation/holdout)

Entry at FVG edge / middle × fill window 3 / 5 / 10 min × break-even on / off = 12 cells. A cell only counts as
interesting if it is positive in **both halves of development** (walk-forward, lesson 6) and is not an island
(its neighbours are also positive, lesson 3).

## Data and periods (gold profile, `instrument/profile.py`)

CoinDCX B-XAU_USDT 1M from the repo archive (`storage/bot-sentinel/archive/1`, ends 10 Nov 2026). Development
19 Feb – 24 Jun 2026; validation 24 Jun – 17 Aug (one look); holdout 17 Aug – 10 Nov (one look). These periods were
read by other gold studies, never by this rule. Silver (B-XAG_USDT, `instruments/xag/archive/1`): development
19 Feb – 1 Aug, sealed 1 Aug – 10 Nov (one look), same rule, silver ticks.

## Control

Same trades (same day, entry time, entry price, risk size and management), **side by coin flip**, 2,000 runs
(lesson 2). Report the rule's percentile.

## Pass line (all must hold, else the rule is not taken further)

1. Gold development: net R > 0 after costs, profit factor ≥ 1.2, at least 40 trades, beats ≥ 90 % of the random runs,
   still positive without its best 3 trades.
2. Gold validation (one look): net R > 0.
3. Gold holdout (one look): net R > 0.
4. Silver development and sealed: net R > 0 (replication, lesson 7).

Also reported for every run: trades, win %, net R, PF, fees as % of gross, hold time, how many stopped at BE,
time exits, the R saved vs given up by break-even (lesson 10), and sells vs buys.
