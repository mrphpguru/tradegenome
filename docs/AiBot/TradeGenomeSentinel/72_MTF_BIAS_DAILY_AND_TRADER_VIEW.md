# 72 · Multi-timeframe bias: 1D, 3M, 1M and the trader view (regime-0.4)

Status: **built 12 Nov 2026**. The owner asked: "check bias multi timeframe … 1 day chart data unavailable … suggest ideas
good for a trader to understand the market bias". Then: "go for 1 to 7 all; before that see 3 mins and 1 mins, we need to
define that too". Display only. Nothing here is a fact, a signal or an input to any rule, setup or order.

## Owner decisions (12 Nov 2026)

| Question | Decision |
|---|---|
| 1M / 3M trend labels | **Shown, not voted.** They get a label row (entry timing) but the bias headline and the agreement meter do not count them. They can be ticked in the bias settings. |
| 1D day | **CME trading day**: 18:00 → 17:00 New York (≈ 04:30 → 03:30 IST in winter). The same day as the PDH / PDL facts, so the 1D candle, the 1D label and those lines always agree. |

The bias headline (bias-0.1, default 4H · 1H · 30M · 15M, majority) is **unchanged**. It is the same rule as the Stage A
setup chain (`setups/stage_a_bias.py`), so it stays as it is. 1D enters the agreement meter (§3) and can be ticked in the
bias settings like 1M and 3M.

## 1 · 1D (data/daily.py)

- One entry per trading day, built from the 1H session series.
- **Valid** only when every 1H bucket of the day is present and valid, without a hole, from 18:00 New York to 17:00.
  Otherwise the day is an INVALID entry: a new regime run starts after it, and nothing is filled.
- A day is listed once it has closed. `closes_at` is the real 17:00 New York close, also on the DST change days.
- The first, partial day after the history start is invalid.
- On real gold data: 189 days, 1 invalid (the first), 0.01 s.
- The chart's 1D tab uses the same day. Closed days come from the server; today's candle is built in the page from 1H
  bars (a 4H bucket crosses the 18:00 open, so 4H cannot be used).

## 2 · regime-0.4 (facts/regime.py, observer_mtf.py)

regime-0.4 is regime-0.2's rules, unchanged, on **1M, 3M and 1D**. It is served **beside** regime-0.3 as `regime_x`, never
inside it.

These stay exactly as they were: regime-0.3's rows, `compute()`, the content-addressed artifact, the MySQL loader, and the
9-part verification rotation.

**Live:**
- 1M and 3M have their own resumable scanners (`ResumableStore.xtfs`).
- They are checked against a full recomputation: both on the first build, then one every 5th rebuild
  (`X_VERIFY_EVERY`). The full 1M check takes about 8 s.
- A mismatch or an exception switches only the extras to full recomputation, in the same rebuild.
- The extras' status is served as `verification_x`.
- 1D is a full recomputation on every rebuild (about 200 entries).

**Replay** computes the extras in full.

**Cost on gold's full history:** 1M 7.6 s, 3M 2.4 s, 1D 0.01 s (full). Live adds only the new bars.

## 3 · The trader view (viewer panel, top of Market context)

`context/trader_view.py` and `viewer/static/mtf.js` implement it twice. `tests/test_sentinel_trader_view.py` checks that
both give the same result on 300 random cases.

1. **One-line reading.** It reads the big picture (1D · 4H · 1H) and intraday (30M · 15M), then names what the pair
   describes.
   - Example: *"Big picture down (1D ▼ 4H ▼ 1H ▼) · intraday split (30M ↗ 15M ↔) = intraday undecided inside a
     downtrend."*
   - Group direction is the average score: trending ±1, transition ±½, ranging 0. A group is up or down at an average
     of ±0.5 or beyond, sideways when every label is ranging, and split otherwise.
2. **Agreement meter**, from −100 (all down) to +100 (all up).
   - Weights: 1D ×3, 4H ×3, 1H ×2, 30M ×1, 15M ×1. Trending counts 1, transition ½, ranging 0.
   - A timeframe without a label is left out and listed.
   - Words: strong when the score is at least 60, leaning when it is at least 25, mixed otherwise.
3. **Label age** on every row (for example "3d 4h"), with the previous label in the tooltip. "≥" means the run reaches
   the history start.
4. **Where the price sits:**
   - in yesterday's range (the last closed trading day) and in the last trading days' range, today included;
   - as low part (cheap end), middle, or high part (expensive end), split in thirds, or above / below the range;
   - and whether the price is above or below today's open.
5. **Your record vs the bias** (Live only, opened on demand, last 90 days). It takes each closed journal trade of this
   market and reads it against the labels known **at its entry minute** (rows closed at or before it, never later
   ones). Cohorts:
   - by the 4H label: with, against, sideways, no label;
   - by the meter, where |score| ≥ 25: with, against, mixed.

   For each cohort: count, trades won, P&L per currency, and R where the journal has it. Counts and sums only, never a
   verdict. Gold has 178 closed trades since 28 Aug; R is mostly not recorded, so P&L carries the comparison.

Words describe structure; they never instruct. A test refuses buy / sell / should / enter / avoid in the phrases.

## 4 · Telegram /bias (status/bias.py)

- **`/bias`** shows every market in one message: price, meter, the one-line reading, an arrow strip
  (1D 4H 1H · 30M 15M · 5M) and yesterday's location.
- **`/bias gold`** shows one market: all eight timeframes with their label age and previous label, both ranges with
  prices, and your record vs the 4H label (last 90 days).
- **🔄** edits the same message.
- It reads each viewer's `GET /api/live/bias` (a few hundred bytes, the six requests run in parallel) and
  `GET /api/live/record?days=90`, which reads the journal at most every 5 minutes.
- It works without Tailscale, because it uses Telegram only.

## Files

- New: `data/daily.py`, `context/trader_view.py`, `status/bias.py`.
- Tests: `test_sentinel_daily.py`, `test_sentinel_trader_view.py`, and an extras test in `test_sentinel_resumable.py`.
- Changed: `facts/regime.py` (REGIME_04), `observer_mtf.py` (extras), `live/source.py` (`_mtf_x`, `bias_view`,
  `record_view`), `viewer/server.py` (extras in replay and meta, `/api/live/bias`, `/api/live/record`),
  `viewer/static/{mtf,app,bias,execsel}.js`, `index.html`, `setups/stage_a_bias.py` (`BIAS_TFS` only: 1D / 3M / 1M
  selectable, default unchanged), and `decisions/__main__.py` (`/bias`).

## Deploy

1. `git pull` in the live copy.
2. Restart the six viewers. They serve the extras and the endpoints.
3. Restart `sentinel@decisions` (the /bias command).

The static files need no restart.
