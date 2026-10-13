# TradeGenome Sentinel — Observer Facts v0 and the Replay Review

Written 2026-10-13. These are master-plan steps 3 and 4 (Phase 1.4, 1.5 and 1.8).

**Facts describe the market. Nothing here is a trade signal, a candidate or a performance claim.**

---

## 1 · What was built

| Piece | Where | Version |
|---|---|---|
| Liquidity facts | `bots/tradegenome_sentinel/facts/liquidity.py` | `lq-0.2` (definitions from `01_DEFINITIONS.md` §1.4–1.5, as amended by `01_DEFINITIONS_LQ_0_2.md`) |
| Regime v0 | `bots/tradegenome_sentinel/facts/regime.py` | **`regime-0.1` (provisional, new)** |
| Observer snapshot | `bots/tradegenome_sentinel/observer.py` → `storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_0ac34bf32998.json` | Content-addressed; facts sha256 `0ac34bf32998…` |
| Replay viewer | `bots/tradegenome_sentinel/viewer/` (stdlib `http.server` + one page) | — |
| Branding (D5) | `viewer/static/sentinel-logo.svg` (copy in `img/sentinel-logo.svg`) | Eye motif from the supplied icon, wordmark "TradeGenome Sentinel" |

---

## 2 · Liquidity facts (as implemented)

| Fact | Rule |
|---|---|
| `liq.level` | Every confirmed 1H / 4H swing (k = 2, session series). High = buy-side liquidity (above price); low = sell-side (below). `confirmed_at` = close of pivot + 2 entries. |
| `liq.pool` | A newly confirmed swing within T of earlier same-side, same-timeframe swings that have not expired. Price must not have traded more than T beyond those earlier swings since they confirmed. T = max(0.10 × ATR(tf) through the confirming bar, 0.20). Pool price = the most extreme member. |
| `liq.pdh` / `liq.pdl` | High / low of the previous complete NY trading day, from open-market minutes only. Confirmed at that day's 17:00 NY close. The partial first day after the history cut is skipped. |

**Events:**

| Event | Rule |
|---|---|
| `taken` | First open-market 1M bar trading ≥ 1 tick beyond |
| `sweep` / `run` | Judged on W = 3 session 15M closes: the first close back inside gives a sweep; all three beyond gives a run |
| `sweep_failed` | A later 15M close beyond the sweep extreme |
| `expired` | 120 own-timeframe session bars with no take. PDH/PDL expire at the next trading day's close (calendar-based). |
| `pooled` | A level absorbed into a pool, or an older pool superseded |
| `gap` | An invalid open-market entry. None occur after the cut. |

**One interpretation to confirm in review.** The spec says a later equal-high member exceeding an earlier one by ≤ T
"does not count as taking it".
- A causal system cannot un-take a level after the fact. So the earlier level keeps its `taken` event, gets `pooled`
  when the pool confirms, and the **pool** carries the liquidity from then on.
- The viewer hides pooled members.

**Counts on the gated dataset** (cut → 2026-10-10):

| Fact | Count |
|---|---|
| 1H levels | 1,171 |
| 4H levels | 319 |
| 1H pools | 118 |
| 4H pools | 27 |
| PDH / PDL | 188 each |

Events: 1,570 taken → 1,103 sweeps (of which 1,048 later failed) and 467 runs; 423 expired.

**Observation for the review:** most sweeps are followed by a 15M close beyond the sweep extreme. Whether that matches
your reading of a "failed sweep" is exactly what the visual review should judge.

## 3 · Regime v0 (`regime-0.1`)

This is new and provisional. One label per closed 15M / 1H / 4H session bar, known at that bar's close.

| Field | Rule |
|---|---|
| Label | `unknown` (lq-0.2 structure state not yet known) · `ranging` (no structure break in the last 20 session bars **and** the close inside the latest confirmed swing high / low) · otherwise the state: `trending_up` (BULLISH), `trending_down` (BEARISH), `transition_up`, `transition_down` |
| Volatility | ATR(14) through the bar against the previous 100 ATR values of the same run: below the 20th percentile → `compression`, above the 80th → `expansion`, otherwise `normal`; `unknown` while fewer than 100 |

**Distribution on the gated data:**

| TF | Trending (up / down) | Transition | Ranging | Unknown |
|---|---|---|---|---|
| 15M | 5,503 / 5,709 | 5,566 | 631 | 19 |
| 1H | 1,452 / 1,143 | 1,518 | 219 | 25 |
| 4H | 339 / 472 | 309 | 29 | 25 |

**"Ranging" is rare under this rule.** If it looks wrong on the charts, that is a definition change for `regime-0.2`,
not a tuning knob.

## 4 · Point-in-time evidence

`tests/test_sentinel_facts.py` covers:

- **Hand-built cases:** take → sweep → sweep_failed with exact timestamps; take → run; expiry; undecided take at the
  end of the data; pools formed and refused (too far apart, or price ran beyond); PDH/PDL with the partial first day
  skipped and calendar expiry.
- **Truncation invariance** on an irregular deterministic series at three cut times. Liquidity facts and their events
  ≤ the cut, and regime rows ≤ the cut, are identical whether the data stops at the cut or continues.

**Two look-ahead defects were found and fixed while writing these tests:**
1. **ATR "through this bar"** was derived from the next bar. It is now computed directly.
2. **PDH/PDL expiry** came from the next day's last bar in the data. It now uses the calendar close.

---

## 5 · The replay review

**Start the viewer** (about 30 s to load):

```
bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); runpy.run_module('bots.tradegenome_sentinel.viewer', run_name='__main__')"
```

Then open **http://127.0.0.1:8765/**. It listens on this machine only. The chart library is loaded from
`unpkg.com/lightweight-charts@4.1.3`.

**How to review one day:**

1. Pick a review day on the left. The replay time starts at the end of that UTC day.
2. Switch timeframes (3M … 4H).
3. Drag the slider, step ◀ / ▶ by one 3M bar, or press Play. Only bars closed and facts confirmed by the replay time
   are drawn. All times are **IST**.
4. Check what you see:
   - Do the 1H/4H swing levels sit on real swing highs and lows?
   - Are equal highs/lows (thick lines, "EQ") real?
   - Are PDH/PDL right?
   - Do T / S / R / F markers appear where you would call a take, sweep, run or failed sweep?
   - Do the regime badges describe the chart?
5. Choose a verdict, tick anything wrong, and write notes with the IST time and price. Press **Save review**. Each save
   is a new file in `storage/bot-sentinel/reviews/`, stamped with the snapshot and facts hash it reviewed.

**The ten review days** (all in warm-up or development; validation and holdout are deliberately excluded so their
charts stay unstudied before their sealed tests):

| Date (UTC day) | Why it is in the set |
|---|---|
| 2026-02-19 | Development start |
| 2026-02-20 | Strongest one-way trend (close − open ≈ 95% of the range) |
| 2026-03-03 | Very large trending range (≈ 373 points) |
| 2026-03-09 | First session after the US DST change |
| 2026-03-23 | Largest range (≈ 389 points), two-way whipsaw |
| 2026-03-27 | CoinDCX native outage day (the 1M data is complete) |
| 2026-04-03 | **Good Friday:** a range of only 11 points. US holidays are not in the calendar; see how the facts behave. |
| 2026-04-13 | Monday after the weekend 1M gap (12 April) |
| 2026-04-16 | Most 1H "ranging" bars |
| 2026-06-09 | Most liquidity sweeps (18) |

**Exit condition (master plan Phase 1):** you agree the facts match the charts. Any wrong family becomes a new,
versioned definition and a re-run before candidate research starts.
