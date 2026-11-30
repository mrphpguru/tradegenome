# Conclusion — EMA 5/9 hammer and EMA20 reclaim research (29–30 Nov 2026)

Owner, 30 Nov 2026: "What points we discussed, what angles, what outcome, what rules we follow — complete
conclusion; if you were a trader what would you do." Detail: `REPORT.md` §1–13, `LEARNINGS.md` (28 findings).

## 1 · What we did, in order

| # | Step | Outcome |
|---|---|---|
| 1 | EMA 5/9 cross hammer, 1/3/5M, 6 markets | No edge (596 configs, coin flip before fees). **Archived.** |
| 2 | EMA20 reclaim → pullback → break, 5M, 6 markets (owner's rule) | Fails all 6 (163 configs). Fees small; direction ≈ coin flip. |
| 3 | Best variant: crude + EMA50 trend (v0.2) | Dev PF 1.22 → **one-shot sealed test FAILED** (PF 0.98). |
| 4 | All data to 27 Nov + 8 exit/trail styles | Wide target (3R/4R) best; break-even and tight trails worst. |
| 5 | Deep study: winners that turned into losers | 55 % of losers wrong from the first minute; winners dip −0.5R then run +5R. Filter "2 h prior run" → v0.3 (PF 1.64). |
| 6 | Drill: v0.3 on 5 other markets | **Failed** (0 of 5 ≥ PF 1.10) → prior-run filter is crude-specific. Wide target travels. |
| 7 | Trade management (BE, soft BE, trails, partials, deadlines) | Every BE/trail/partial gives up more than it saves; a 30-min no-progress deadline helps (PF 1.78). |
| 8 | Wait, then enter (owner's idea) | +0.75R confirmation: stop-outs 69 % → 48 %, PF 2.02, DD −3.7, same money with 40 % fewer trades. |

## 2 · Angles covered

Entry pattern · timeframes 1–15M · EMA lengths · six markets · direction (buys / sells) · trend filters (1H EMA20,
5M EMA50, 15M EMA50, EMA200) · prior move · sessions and hours · risk vs cost · targets 1–5R / none · EMA exits ·
break-even (touch, close, soft, timed) · trails (candle, swing, R-steps, behind best, EMA) · partial booking · time
stops · no-progress deadline · early invalidation · confirmation entries (price, close, time, retest) · fees and
slippage stress · luck (random control, best-3 removal, neighbours, halves, other markets, sealed data).

## 3 · Rules followed

- Doc 81: every study isolated on its own `exp/` branch + worktree; nothing touches Sentinel; owner chooses live /
  archive / delete.
- Plan before code; **pre-registration committed before any result**; development data first; sealed data opened
  once, only with the owner's yes.
- Every result: fees + slippage, same-risk random control, net without the best 3 trades, neighbouring settings,
  both halves (walk-forward), replication on markets that did not shape the rule.
- Exploratory findings labelled as such; every finding written to `LEARNINGS.md`; cross-study rules in shared memory
  `strategy-research-lessons`; hand-over (TODO, task, memory) pushed to main after each step.

## 4 · Conclusion

1. **Candle patterns alone (hammer, reclaim) have no edge here.** What made money was **trend** (EMA50) and
   **letting winners run** (wide target).
2. **Exits:** winners need room — no break-even, no tight trail, no partial; target ≈ 4R; a deadline (no progress
   in 30 min) is the only protection that pays.
3. **Entries:** waiting for +0.5–0.75R confirmation removes the trades that are wrong from the start and halves
   stop-outs, at the cost of a worse price — same money, smoother ride.
4. **Crude is the only market where it works, and that is not proven.** The crude-specific filter failed on five
   other markets and v0.2 failed its sealed test; every later crude number is on data already studied.
5. **Nothing here is ready for real money.** The only honest proof left is new data (crude from 30 Nov on).

## 5 · What a trader would do

1. **No real money on this yet.**
2. **Freeze one crude rule and paper-trade it forward** (from 30 Nov, no changes, judged at ~50 trades ≈ 3–4
   months at ~0.5 a day): EMA20 reclaim (green / red C0) + pullback + EMA50 trend + prior 2 h run ≥ 0.75 ATR; buy-stop
   0.75R beyond the marked level; stop C0 low / high; target the original 4R price; no break-even, no trail.
   Pass: PF ≥ 1.3 and net > 0 after fees on ≥ 50 trades.
3. **Execution habits from this study for any trade:** risk the same money per trade; don't move to break-even
   early; give a trade 30 minutes to start working; let the target do the work; skip crypto scalps at 1–5M.
4. **Build the trend-following redesign** (owner agreed): established 15M / 1H trend, 5M reclaim as timing,
   confirmation entry, wide target — pre-registered and tested on all six markets at once.
5. **Only after the paper record passes:** small real size, with the doc 79 brakes (daily loss limit, losing-streak
   pause), and review against the paper numbers every week.
