# Step 3 · One rule on gold validation — pre-registration (2026-12-08)

Owner, 8 Dec 2026 19:02 IST, on the question "spend gold's one validation look on this one rule?": **"Yes do"**.
Written and committed before the validation data is read. Step 2 did not meet its gate A; this is a separately
registered step (REPORT.md step 2 records why).

## Rule (frozen, exactly as step 2 variant 06:00 · K1 · S2 · X4 · F1, code `scripts/breakout.py`)

- Asia box 00:00 → 06:00 London; break level = box high + 0.1 × ATR(15M) (sell: box low − 0.1 × ATR).
- Entries 06:00 → 10:00 London, one a day: a stop order at the break level, **only in the direction of the 15M EMA200**
  at the break (buy above it, sell below it); a break against the EMA is ignored and the other side may still trade.
- Stop: 1.5 × ATR inside the box from the broken edge. No target. Close at 16:00 London. Costs as step 1.

## Data

Gold **validation 24 Jun → 17 Aug 2026** (profile `xau`), never read for this idea. Indicators warm up on the 5 days
before (already-open development data). One run, no change after it.

## Pass line (all)

1. Net positive after costs;
2. profit factor > 1.1;
3. reported beside the same-risk random control (500 seeds) and both halves (information, not a gate: ~38 weekdays).

Pass → owner decides the holdout one-shot (17 Aug → now; also the silver / crude sealed periods), then paper. Fail →
the lead is not confirmed; the owner decides what next.
