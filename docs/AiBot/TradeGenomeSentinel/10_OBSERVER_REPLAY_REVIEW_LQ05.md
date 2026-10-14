# 10 · Observer replay review — lq-0.5 and the Phase 1 exit

Date: 2026-10-13 · Reviewer: Claude, **delegated by the owner** ("complete end to end 1-3") · Method:
`08_OBSERVER_REPLAY_REVIEW.md` §1, the same 10 days plus 2026-04-06.

**Facts describe the market. Nothing here is a signal, a candidate or an edge claim.**

| | |
|---|---|
| Definition / dataset | `lq-0.5` / **`0c6c9a4616ea`** (MySQL `sentinel_datasets.id` 5), `regime-0.2` |
| Snapshot | `storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json` |
| facts_sha256 / snapshot_key | `dcd2bbfc5e78…` / `e15bc16472306f26` |
| Gate | `storage/bot-sentinel/reports/lq-0.5/stage2_2_20261013_154639/gate.json`: PASS |
| Tests | 187 Python passed (`bots/tradegenome_sentinel/tests`, incl. 11 in `test_sentinel_lq05.py`) |

## 1 · Evidence

| Evidence | Result |
|---|---|
| **Liquidity unchanged:** all 2,002 lq-0.5 liquidity facts and their events vs lq-0.4, with fact-id references resolved to content (ids carry the version) | ✅ identical |
| **lq-0.4 reproducibility:** rebuilt from code after the change | ✅ dataset `dda7bb8865fa`, facts `9ed2bf2206df`, `regime-0.1` |
| **Independent FVG re-derivation** from the 1H / 4H session candles (separate naive code, own ATR) | ✅ 391 + 125 FVGs, **0 differences** |
| **Independent zone lifecycle** (touch / CE / fill / invalid / mitigated / expired) for all zones | ✅ 589 zones, **0 mismatches** |
| **OB rule checks** on the real candles: break closes beyond the broken swing; leg origin is the extreme; OB candle is the last opposite candle in `[O−3, O]`; zone = its range; displacement FVG of the same side inside the leg | ✅ 73 OBs, **0 violations** |
| **Point in time:** truncation invariance of zones and `regime-0.2` at 3 cuts; every event after confirmation | ✅ tests |
| **Good Friday closure** (04-02 21:00 → 04-03 22:00 UTC): no zone forms, confirms or has an event inside it; a 4H FVG touched Thursday 14:37 is mitigated Sunday 23:37 = 383 + 97 open minutes | ✅ |
| **regime-0.2 vs regime-0.1:** structure, volatility, ATR identical; labels change only to `ranging` (15M 3,506 · 1H 844 · 4H 261 rows) | ✅ |
| **Visual inspection:** headless-Chrome screenshots of the lq-0.5 viewer at 1H and 15M, day end, for all 11 days | ✅ inspected by Claude |

## 2 · Day by day

| Day | Verdict | What was checked on the chart |
|---|---|---|
| 02-19 | match | Bullish 1H FVG 4920.88–4944.72 at its bars. 4H `ranging` matches the multi-day 4850–5040 chop. |
| 02-20 | match | Bullish 1H FVG 5029.24–5039.88 inside the late impulse, touched on the pullback. Trending up on all TFs. |
| 03-03 | match | Bearish 1H/4H FVGs in the drop from 5400. **Observation:** 4H reads `ranging` after the 5200 → 5400 → 5125 round trip — correct by rule (two-way breaks, net < 1.5 ATR). |
| 03-09 | match | Bearish 1H OB 5145.00–5174.58 = the last up candle before the drop, touched. 1H/4H `ranging` matches the 5000–5200 box. |
| 03-23 | match | Bearish 1H FVGs in the waterfall, bullish 1H FVG 4284.99–4340.56 in the V-rebound. |
| 03-27 | match | Bullish 1H FVG 4445.64–4503.52 and 4H FVG 4453.34–4486.67 in the late rally; 1H FVG touched. |
| 04-03 | match | Closed (lq-0.3): nothing forms or happens inside the closure. |
| 04-06 | match | Thursday zones resume; bearish 1H FVG 4702.78–4771.07 touched 09:44 UTC, mitigated 480 open minutes later. |
| 04-13 | match | Bullish 1H FVG 4676.98–4695.07 in the post-weekend rebound; liquidity sweeps unchanged. |
| 04-16 | match | Bullish 1H OB 4755.00–4786.40 touched then mitigated; bearish 1H FVG touched. 1H ranging 14/23 (unchanged), 15M 3 → 34 of 92. |
| 06-09 | match | Bearish 1H FVG 4250.37–4259.65 in the late sell-off; the 4366.58 spike stays a real print. |

Review records: eleven new files `storage/bot-sentinel/reviews/<date>_20261013T1555*.json`, saved through the viewer's
`/api/review`, each naming lq-0.5, the dataset, the snapshot keys and **"CLAUDE REVIEW, delegated by the owner … Not the
owner's own visual sign-off"**. Earlier records are untouched.

## 3 · Phase 1 exit

| Exit condition (master plan) | State |
|---|---|
| Facts tested | ✅ 187 tests; independent re-derivation of liquidity (09) and zones (here) |
| Time-correct | ✅ truncation invariance, confirmation ordering, closure handling |
| Reproducible | ✅ versioned definitions, content-addressed snapshots, gate PASS, lq-0.2…0.4 rebuild unchanged |
| Visually reviewed | ✅ by Claude under the owner's delegation |
| O-3 decided | ✅ `regime-0.2` |
| 1.6 decided | ✅ built (FVG / OB / POI with lifecycle) |

**Verdict: Observer Phase 1 exit — PASS (owner-delegated review, 2026-10-13).** The owner can re-open it at any time
by saving a `minor` or `wrong` verdict for a day in the viewer (`viewer lq-0.5`); a re-opened day blocks Phase 2 until
resolved.

Known limits, carried forward: the viewer's "✓ reviewed" marks are not version-aware; 3M/5M entry zones and POI
confluence/ranking are Phase 2 candidate-layer work; the credential rotation (HANDOVER §2) is still undecided.
