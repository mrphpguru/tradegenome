# Step 4 · Sealed data one-shot + full-data backtest — pre-registration (2026-12-08)

Owner, 8 Dec 2026 19:34 IST, answering "shall I open the sealed periods (gold holdout 17 Aug → now; silver / crude
sealed)?": **"Do back test on full data"**. Written and committed before any sealed data is read.

**Rule:** exactly step 3 (PREREGISTRATION_3.md), unchanged: 06:00 London box · stop order at box ± 0.1 ATR · only with
the 15M EMA200 · stop 1.5 ATR inside the box · no target · out 16:00 London · costs as step 1.

**Runs (each once, no change after):**
1. **Gold holdout** 17 Aug → the latest full day (the deciding test).
2. **Sealed periods** 1 Aug → now: silver, crude, natural gas, BTC, ETH.
3. **Full data** per market: every period joined (gold 19 Feb → now; others development + sealed), with month-by-month
   results, buys / sells, and the same-risk random control (500 seeds).

**Pass line:**
- **Gold holdout:** net positive after costs and profit factor > 1.1.
- **Replication:** net positive on the sealed period of at least **2 of silver and crude** (the markets where the
  development data agreed), reported with the other three.
- **Full data** is the owner's overall picture; it decides nothing alone (most of it was used to find the rule).

Pass both → owner decides paper trading (doc 81, a new strategy entry). Fail → reported plainly; the owner decides.
