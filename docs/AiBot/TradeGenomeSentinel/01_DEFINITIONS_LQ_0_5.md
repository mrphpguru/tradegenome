# TradeGenome Sentinel — Definitions `lq-0.5` (zone facts + `regime-0.2`)

Version **`lq-0.5`**, decided 2026-10-13 under the owner's instruction to complete the Phase 1 exit items end to end
(HANDOVER §5 items 2 and 3). It closes:

- **Master plan 1.6 — FVG / order-block facts with lifecycle:** built, not deferred.
- **O-3 — regime-0.1 "ranging" is rare** (`08_OBSERVER_REPLAY_REVIEW.md` §4): resolved by `regime-0.2`.

**`lq-0.5` = `lq-0.4` liquidity, unchanged, plus §1 and §2 below, built with the §3 regime.** `lq-0.2`, `lq-0.3` and
`lq-0.4` stay as historical records; the code still rebuilds `lq-0.4` to facts hash `9ed2bf2206df` with `regime-0.1`.

## 1 · Zones (FVG, order block)

The rules are `01_DEFINITIONS.md` §1.6–1.8 with the `01_DEFINITIONS_LQ_0_2.md` §1.6–1.8 session rules. Implementation:
`bots/tradegenome_sentinel/facts/zones.py`.

| Item | Rule |
|---|---|
| Timeframes | **1H and 4H** only — the POI timeframes (P20). 3M/5M entry zones are a candidate-layer (Phase 2) use of the same functions. |
| FVG formation | Three consecutive session entries `i−1, i, i+1` of one contiguous run. Bullish: `high[i−1] < low[i+1]`, zone `bottom = high[i−1]`, `top = low[i+1]`; bearish mirrored. `formed_at` = open of `i`, `confirmed_at` = close of `i+1`. Entries that straddle a closure are allowed and flagged `spans_closure`. |
| FVG qualification | Created **only when qualified**: size ≥ **0.15 × ATR** (P13) and middle bar range ≥ **1.0 × ATR**, body ≥ **0.5 × range**, body in the gap direction (P14). ATR = Wilder 14 known when entry `i−1` opens (§0 "as of" convention). No ATR yet → no FVG. |
| OB trigger and leg | Every structure break (BOS or CHoCH, `state/structure.py`) of the timeframe. Leg = from the **broken reference swing's pivot entry** to the break entry `b`. Origin `O` = the entry with the lowest low (bullish) / highest high (bearish) in the leg, rightmost on ties. |
| OB candle | The **last opposite candle** in `[O − 3, O]` of the same run (bullish OB: `close < open`; dojis never). None → no OB (P19). |
| OB displacement | The leg `[O, b]` must contain a qualified same-direction FVG (all three bars inside). Its id is the OB's `derived_from`. |
| OB zone | Full range of the OB candle (P17). `formed_at` = its open, `confirmed_at` = close of `b`. One OB per candle and side (the first break wins). |
| Fact shape | `kind` `fvg` / `ob`, `side` `bull` / `bear`, `price` = zone midpoint (consequent encroachment), `top` / `bottom` in attributes, `poi: true`. |
| Not stored | Confluence and POI ranking are as-of values of the candidate layer (`01_DEFINITIONS.md` §3: never cached across `t`). |

### Lifecycle events (each stamped when it became knowable)

| Event | Rule |
|---|---|
| `touch` | First open-market 1M bar after confirmation whose range enters the zone. |
| `ce` / `fill` | FVG only, recorded: first 1M bar from the touch reaching the midpoint / trading ≥ 1 tick through the far side. Neither changes the state. |
| `invalid` | First **session close of the zone's own timeframe** beyond the far side (bullish: `close < bottom`). Permanent. |
| `mitigated` | **480 open-market minutes** after the first touch without invalidation: the POI's usable window is over (P21). Closures are not counted. |
| `expired` | 120 session bars of its own timeframe without a touch. |
| `gap` | An invalid entry before the next event: outcome unknown, zone dropped. |

A zone is observed until it ends (invalid, mitigated or expired); nothing is recorded after that. States:
`active` (fresh) → `touched` → `invalidated` / `mitigated`, or `expired` / `unknown`.

## 2 · Identity

- Identity adds nothing beyond `definition: lq-0.5`, so the dataset is **`0c6c9a4616ea`** (periods `ef5d6df58cda`).
- Gate: `storage/bot-sentinel/reports/lq-0.5/stage2_2_20261013_154639/gate.json` — **PASS** (DQ-1 … DQ-9).
- Snapshot: `storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json`, loaded as
  MySQL `sentinel_datasets.id` 5 (snapshot key `e15bc16472306f26`): 2,591 facts, 6,756 events, 22,838 regime rows.
- Code: `definition.py` (`ZONE_FACTS`, `REGIME_VERSION`, `LATEST = lq-0.5`), `facts/zones.py`, `facts/regime.py`,
  `state/structure.py` (break events record the broken swing, `ref`), `facts/model.py` (zone states), `observer.py`,
  the viewer (zones drawn as top/bottom lines, Z / I / M markers, regime version from the snapshot, `?date=&tf=`).
- Tests: `tests/test_sentinel_lq05.py` (11).

## 3 · `regime-0.2`

`regime-0.1` labels a bar `ranging` only with no structure break in 20 bars — rare, because breaks come every 9–10 bars
(O-3). In sideways markets breaks alternate, so the label flipped between `transition_up` and `transition_down`.

**`regime-0.2` ranging** = the `regime-0.1` rule **or** (two-way rule):
the last 20 session bars of the same run contain **at least one up and one down** structure break **and** the net move
`|close − open of the first window bar|` ≤ **1.5 × ATR** (Wilder 14 through this bar). Sensitivity rows: 1.0 / 2.0 × ATR.
Everything else (structure, volatility, ATR, the other labels) is unchanged.

Measured on the gated data, before choosing (share of labelled bars):

| Rule | 15M | 1H | 4H |
|---|---|---|---|
| regime-0.1 ranging | 3.6% | 5.1% | 3.1% |
| two-way breaks only | 39.5% | 38.5% | 36.0% |
| two-way + net ≤ 1.0 ATR | 14.5% | 13.6% | 17.5% |
| **two-way + net ≤ 1.5 ATR (chosen)** | 20.2% | 19.6% | 22.8% |
| efficiency ratio < 0.25 (rejected: not discriminating) | 59.3% | 55.2% | 57.1% |

Result in the lq-0.5 snapshot: ranging **23.8% (15M) · 24.6% (1H) · 25.3% (4H)**. Against `regime-0.1` only labels change,
and only to `ranging`. `regime-0.2` is descriptive; it is a research input, not a gate.
