# Crude v0.2 — one-shot test on sealed data: pre-registration (30 Nov 2026)

Owner, 30 Nov 2026: "Yes run it" (REPORT §5 option 1). Written and committed **before** the sealed data is read.

## Rule v0.2 (frozen, no changes after the result)

Rule 0.1 (PREREGISTRATION §1) **plus the EMA50 trend filter**: at the reclaim candle C0, C0's close is on the trade's
side of the 5M EMA50 and EMA50 is rising for a buy (falling for a sell) against 3 candles earlier. Code:
`engine.Params(trend="ema50")` at commit `3f176358` — 5M, EMA20, 1:2, stop C0 low − tick / high + tick, order live to
the end of C3, both sides, one trade at a time. Costs as development (fee 0.0118 % a fill + 0.01 slippage a fill).

## Data

Crude only. Entries from **1 Aug 2026 00:00 IST** to the end of the cache (3 Nov 2026 10:39 UTC), the same
`cl_usdt_1m.json` (SHA-256 recorded by the run). Market hours only, as development. Candles before 1 Aug only warm
the EMAs. No other market and no other version is run on this data. **One run.**

## Pass line (all three)

1. at least **60** trades;
2. **net result > 0** after fees;
3. **profit factor (net) ≥ 1.10**.

Reported without being part of the pass: win %, gross PF, the same-risk random control, months, sides, sessions,
worst drawdown, the result without the best 3 trades.

## What follows

- **Pass:** proposal to put v0.2 on **paper** on the Strategies page (crude) — a live engine with parity (doc 81 §4),
  only after the owner's yes. Not real money.
- **Fail:** recommendation to delete (doc 81 §6), one line in the register.
- Either way, the result is final for v0.2; any later idea is a new version with its own pre-registration.
