# News-event bracket — gold (and silver) around Fed / CPI / jobs (10 Dec 2026)

Owner 10 Dec 2026: "Last night event gold move huge — analyse and plan a strategy" → "Please do in details as we will
paper testing and live automate". Pre-registration: `PREREGISTRATION.md` (committed 887b7a02 before any script).
Page: `results/index.html` (home page 8760 lists it).

## 1. The night of 9–10 Dec (IST, CoinDCX gold 1M)

FOMC 00:30 IST: +0.25 % to 4.00–4.25 % (expected, 12–0; dots two more hikes). 3,790 → **3,721.6 at 00:47 (−$68)**;
press conference 01:00: 3,731 ↔ 3,809 ↔ 3,746; **02:00–02:30 rally to 3,857.6** (+$136 off the low); faded to 3,757 by
07:30. A rare night: only 4 of 41 releases this year moved ≥ $25 both ways within 4 h.

## 2. What the data shows (41 US releases, Jan–Dec 2026)

- The first 5 minutes set the direction: same sign at +60 min in 38/41, at +4 h in 32/41.
- After 15 minutes, further follow-through is a coin flip (18/41). The move happens at once.
- The 2 h drift before a release does not predict it (21/41).

## 3. Pre-registered test (34 variants, gold, $3 slippage a fill, conservative 1M fills)

| Family | Result |
|---|---|
| A release bracket | 8 of 18 pass; all ±0.25A / ±0.5A·3A / ±1.0A·3A pass; ±1.0A·1.5A fails |
| B first 5/15-min range breakout | all fail (the move is over before the range is set) |
| C next-morning fade / follow | all fail (n 9–16; 06:30 fade of a ≥ 6A move +4.9R/9 is a lead only) |

**Finalist A: bracket ±0.25 × ATR(15M), stop 1.5 × ATR, out at +15 min (Fed before the presser).**

| | trades | won | total | mean | notes |
|---|---|---|---|---|---|
| Gold (all data, re-test) | 29 | 15 | **+15.6R** | +0.54R | control −0.62R; Jan–Jun +5.8R, Jul–Dec +9.8R; −best 3 +2.6R; $6 slip +0.18R; CPI +4.0R, Fed +7.9R, jobs +3.6R |
| Silver development | 17 | 11 | +13.5R | +0.79R | control −0.48R |
| **Silver sealed (one look)** | 11 | 5 | **+7.6R** | +0.69R | −best 3 −3.5R |
| MCX gold (CPI + jobs) | 7 | 5 | +9.3R | +1.33R | thin |

Pre-registered bar met (gold passes all 7 checks; silver sealed > 0 and MCX > 0). Money: gold +$260 a unit, **≈ +$104 at
0.4 lot** over 29 events; max drawdown 5.0R, longest losing run 5. Gold 4H bias split (record only): against the 4H
+13.3R / 10, with +0.6R / 11, range +1.7R / 8 — n far too small to use.

## 4. What is NOT known yet (why it is paper first)

1. **Order inside the release minute.** In 12 of 29 gold trades the release minute touched both sides; the test
   assumed the losing side every time (still +0.54R). Bar-close side gives +1.22R. The truth is in between.
2. **Real fill cost.** The rule survives $6 a fill, not more. CoinDCX's book is $0.01 wide with ~24 oz at the top in
   quiet times; at the release second it is unknown. `scripts/book_recorder.py` (systemd user unit
   `news-book-recorder`, read-only public order book every 0.5 s, −5 → +15 min, gold + silver, to 31 Jan 2027) records
   every release from tonight's CPI (10 Dec 19:00 IST). Data in `data/book/` (gitignored, large).
3. **Sample.** 29 gold events in 11 months, ~3 a month. Paper at 30 trades takes ~10 months on gold alone; gold +
   silver halves that.

## 5. Paper → auto design (for the owner's yes, nothing built)

- **Engine:** a new Sentinel strategy `news-bracket` (doc 81 path), triggered by the News Risk Engine calendar (trade
  set only), one card per release in the shared card layout with the full bias reading (doc 106 `BIAS_KINDS`).
  Card "armed" at t0−5 min (A, both trigger prices, stop distance, exit time), then filled side / result.
- **Paper fills from the recorded book**, not 1M bars: the first side whose best ask/bid crosses its trigger; fill =
  the book walk for 0.4 lot at that snapshot. This measures items 1 and 2 above on every paper trade.
- **Auto blockers found in `auto/gates.py`:** the hard **spike** gate (1M range > 4 × ATR(1M) in the last 3 min) and the
  **chasing** gate would refuse every market entry at a release. So auto must place **two resting stop entries at
  t0−60 s** (gates evaluated then, in a quiet minute), cancel the other on fill, attach the stop at once, and close at
  +15 min with the existing `_time_exit`. Needs: CoinDCX futures accepting a standalone `stop_market` / `stop_limit`
  ENTRY order (our code uses them only as position stops — to confirm with the owner's go), and a "both filled" guard
  (second fill within the cancel latency → close at once).

## 6. Random-direction control (added 10 Dec after the owner's rule check)

`scripts/random_control.py` → `results/random_control.json`. Same entry minute, stop distance, 15-minute exit and costs;
side by coin flip; 2,000 runs. Gold: rule +15.6R, random median +5.3R, 95th percentile +18.6R, random ≥ rule 10.8 %
(not significant). Silver (all data incl. sealed): rule +21.1R, random median +5.9R, random ≥ rule 1.9 %. The coin flip
is positive because release moves are big against a 1.5 ATR stop with no target. The order-book recorder moved into
Sentinel as job `news-book` (`news/book.py`); `scripts/book_recorder.py` is kept as the research record only.
