# NIFTY edge scan — pre-registration (2026-12-05)

Written and committed **before any result was read** (doc 81 §2.2). Research only; nothing touches Sentinel.
Branch `exp/nifty-edge-scan`, worktree `~/sentinel/tg-nifty-edge-scan` (T40).

Owner, 5 Dec 2026, after seven pattern studies found no edge ("what mistake we are doing … looking for a rule which
can [work] over the time"): instead of testing a pattern from a picture, first measure **what NIFTY does again and
again**, then write rules only around what repeats. Owner: "Yes".

## 1 · Data and the split

- NIFTY 50 index 1M, `instrument_bars` (doc 18 canonical), 20 Aug 2021 → 31 Jul 2026 (the profile's development
  period; the same export as `research_smc_ob_ote_2026-12-05`, sha256 3ffc5069896e…). **Nothing after 1 Aug 2026 is
  read** (sealed).
- Days with fewer than 300 minutes (muhurat, special and broken sessions) are left out (17 of 1,226).
- **Discovery:** 20 Aug 2021 → 5 Feb 2024 (first half of the full days). **Confirmation:** 6 Feb 2024 → 31 Jul 2026.
  The search, the direction of each cell and the shortlist use **discovery only**. Confirmation is read **once**, for
  the shortlisted cells only.
- Times are IST. "Price at HH:MM" = the open of the first minute at or after HH:MM; "close at HH:MM" = the close of the
  last minute before HH:MM. Day open = 09:15 open, day close = 15:30 close (last minute), previous close = the previous
  full day's close.

## 2 · The cells (fixed list, 72)

Each cell = a condition + a time window; the trade is long or short for the window. Its direction is the sign of the
cell's mean gross return **in discovery** (so the test can find a "fade" as well as a "follow").

| Family | Cells |
|---|---|
| F1 Gap | gap = open / previous close − 1 in 6 bins (≤ −1 %, −1…−0.5, −0.5…−0.2, +0.2…+0.5, +0.5…+1, ≥ +1 %) × windows 09:20→11:00, 09:20→15:25, 11:00→15:25 (18) |
| F2 Time of day | every 30-min slot 09:15→09:45 … 15:15→15:29 on all days (13) |
| F2b Intraday momentum | first 30 min up / down → 15:00→15:29; 09:15→14:00 up / down → 14:00→15:25 (4) |
| F3 Weekday | Monday … Friday × open→close and previous close→open (10) |
| F3b Expiry | weekly expiry day open→close, expiry day 14:00→15:25, the day after expiry open→close (3). Expiry = Thursday until 31 Aug 2025, Tuesday from 1 Sep 2025, the trading day before when that day is a holiday |
| F4 After a big day | previous day close→close return in 4 bins (≤ −1.5 %, −1.5…−0.8, +0.8…+1.5, ≥ +1.5 %) × next day open→close and previous close→next close (8) |
| F5 Opening range | the 15M or 30M opening range; the first break after it, at the break price, long above / short below, exit 15:25 or the other side of the range; all days / range narrower / wider than its median of the last 60 days (6). The cell's "direction" decides follow vs fade |
| F6 Overnight vs day | previous close→open and open→close on all days (2) |
| F7 Trend | daily close above / below SMA50, above / below SMA200 (as of the previous close) × next open→close and previous close→next open (8) |

## 3 · Costs

Per round trip on the index price (a futures trade stands in for it): 2 × 0.60 pt slippage + 2 × 0.006 % of price
(STT, exchange, brokerage; an estimate). Reported also at 2× costs. Overnight cells: the index gap is not exactly a
futures gap (carry, basis); any overnight finding must be re-checked on futures before use (stated, not tested here).

## 4 · Shortlist (discovery) and confirmation

**Shortlisted in discovery** when all of:
1. n ≥ 60 days;
2. mean **net** return in the cell's direction > 0;
3. t-statistic of the net mean ≥ **3.0** (strict, because 72 cells are searched; Harvey–Liu–Zhu);
4. for conditional cells (F1, F2b, F3, F3b, F4, F7): the cell beats the same window on all discovery days by Welch
   t ≥ 2.0 in its direction (otherwise it is only the market's general drift).

**Confirmed** (one read of the confirmation half, shortlisted cells only) when all of:
1. n ≥ 40; same direction; mean net > 0; t ≥ 2.0;
2. net > 0 after removing the 3 best days;
3. positive in at least 2 of the 3 equal sub-periods of confirmation;
4. still > 0 at 2× costs.

Also reported for every cell (discovery only): n, mean gross / net (bps), hit rate, t, profit factor. Confirmation
numbers are shown only for shortlisted cells.

## 5 · What follows

A confirmed cell becomes a **candidate rule** with its own pre-registration (exact entry, stop, size), checked on
futures data, then paper (doc 101 stages). Nothing goes live from this scan. If nothing is confirmed, the report says
so: intraday NIFTY then has no simple repeating edge at these horizons, which is itself the answer.
