# 96 · Live compute: a worker per market, then bar by bar

Owner decisions, 22 Nov 2026 (to-do 6e parts 2–6, 6b steps 3–4). **Plan only — no code until the owner says go.**

## 1 · Why

Every new minute each chart page rebuilds its whole history from scratch (`LiveSource.rebuild`, `live/source.py`):
liquidity + structure facts, the regime / bias layer, zones and setups, entry zones. Measured 20–21 Nov:

- gold ~12 s per rebuild (facts ~5, bias ~2, zones + entry zones ~5); 20–30 s of CPU per market per minute;
- the six charts together use ~2½ of the T40's 4 cores, the same work again and again;
- the rebuild runs inside the process that serves the page, so the chart stalls (p99 1–1¾ s);
- NIFTY + BANK NIFTY would add ~1 core: there is no room today.

## 2 · Decisions (owner, 22 Nov)

| # | Decision |
|---|---|
| D1 | **Order: worker first, then bar by bar, then push.** The worker removes the stalls fast with zero accuracy risk (the same code, moved); bar by bar is the slow careful part and is done inside the worker. |
| D2 | **Full check frequency:** every 15 min for an engine's first 2 weeks after it switches to bar by bar, then hourly. Always at a restart, at each session open, and whenever a past minute changes (CoinDCX revision or a refilled hole) — the incremental state rebuilds from the changed bar, it does not wait for the clock. |
| D3 | **On a mismatch:** use the full answer automatically and alarm on Telegram. The full rebuild is today's proven behaviour, so the worst case is "as today", never "wrong". Rules: the engine **stays** on the full answer until fixed and re-proven (never flips back by itself); **one** Telegram message per engine per day, listing the alerts sent since the last good check; the differing bar + fact saved and turned into a test; no money action depends on an unchecked result (close / SL from Telegram keep the PIN). |

## 3 · Steps (each proven before the next; the to-do records each)

### W · Worker + results store (6e parts 3 + 4)

- **W0 measure.** Size of a live snapshot per market (facts, bias rows, zones, entry zones, bars); how each page view
  reads it (`day`, `zones01_view`, `entryzones_view`, `mtf_view`, `bias_view`, `live_view`). Decide the shape that
  travels: plain JSON results, never Python objects (the zones layer is an object today; its views become results).
- **W1 compute worker.** `sentinel@compute-<market>`: follows the CoinDCX bus (Redis streams, built in C2 · P2),
  runs today's `rebuild` unchanged on each settled minute, writes the result to Redis (`md:live:<market>`: the
  snapshot + its minute + a version). Switch per market (like `feed_worker_markets.json`); empty = nothing changed.
- **W2 thin chart page.** A switched viewer reads the worker's result instead of building; it keeps no build
  thread. The alerts job reads the same result (one answer for page and alerts).
- **Proof.** Shadow first (the worker writes `md:shadow:live:*` while the viewer still builds): every minute's
  result identical to the viewer's for a full day per market; then switch one market (BTC first, gold last, as P2),
  restart the viewer mid-session → no gap, no stall. Measure stalls before / after (`/api/live/build` timings).
- **Memory.** One worker + one thin page per market must stay at or under today's memory (no extra full-market
  process on the T40 — lesson 20 Nov); measured at W1 before the second market.

### B · Bar by bar, one engine at a time (6e part 2)

Order = biggest cost first: **B1 zones + setups (zsu)** → **B2 entry zones** → **B3 liquidity + structure facts** →
**B4 the bias layer's remaining full parts** (it is already mostly bar by bar).

Per engine:

1. Running state + `step(bar)`; rules that look back (a swing confirmed later, a zone used up or invalidated, a
   break that changes the trend) carry "waiting to confirm" items in the state, as Pine Script does.
2. **Proof on history:** stepping bar by bar through every saved day gives exactly the full rebuild's facts
   (`answers` checker, all markets, all days).
3. **Shadow live:** a few days with the full rebuild still in charge, the full check (D2) comparing every 15 min.
4. **Switch** that engine; D2 / D3 apply from then on.

A revised or refilled past minute rewinds the state to that bar (kept checkpoints) and steps forward again.

### P · Push to the browser (6e part 5)

The page receives each new result the moment the worker writes it (server-sent events from the viewer, fed by the
Redis result). The 5-second poll stays as a fallback for a dropped connection.

### C · Checks everywhere (6e part 6)

The D2 full check runs inside the worker at low priority; its result, the last mismatch and the engine's mode
(bar by bar / full after a mismatch) show on the build-watch status and the home page health line.

## 4 · Done means

- No chart stalls; the page never waits on a computation.
- CPU per market per minute well under 1 s on the bar-by-bar engines; NIFTY + BANK NIFTY fit on the T40.
- Every engine's live answer identical to the full rebuild, proven on history, in shadow, and continuously by D2.
- Alerts and charts read the same result; a viewer restart loses nothing.

## 5 · Not in this plan

Strategy rules themselves (no rule changes; accuracy must not change). The feed (done: C2 · P1–P3). New markets
(C4, after this).
