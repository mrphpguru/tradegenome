# TradeGenome Sentinel — Stage 1: Definitions and Strategy Specification

Definition version: **`lq-0.1` (provisional, not frozen)** · Written 2026-10-13 · Builds on
`00_STAGE0_ARCHITECTURE_AUDIT.md`.

Change log:
- 2026-10-13 (Stage 2): execution timing corrected (§2.6, §3.1, §4, §6). Entry now uses the earliest 1M open at or
  after decision availability (close + 20 s), with a recheck at the entry reference. No strategy parameter changed.

This is a specification, not code. It defines the market facts, the 4H → 3M decision sequence, the trade simulation
contract and the experiment rules for an independent, read-only XAU-USDT (CoinDCX `B-XAU_USDT`) research bot in
`bots/tradegenome_sentinel/`. Nothing here changes the Senior EMA Coach or rulebook v1.0. No orders, no credentials, no live
execution.

**Status of the numbers.** Every value below is a *research default chosen for testability*, not a trading truth.
Each parameter is tagged:

| Tag | Meaning |
|---|---|
| **F** | Fixed rule: part of the strategy's identity or the brief; changes need a new strategy, not a new version |
| **D** | Provisional default: used in the primary `lq-0.1` run |
| **S** | Sensitivity-tested: a pre-registered grid around the default is reported (robustness only, never used to pick a winner on the same data) |
| **U** | Unevaluable condition: when true, no decision is made and the case is counted separately (neither WAIT nor SETUP) |

---

## 0 · Conventions

- **Prices** in XAU-USDT price points (tick 0.01). Never pips.
- **Times** stored in UTC; displayed in IST (UTC+05:30) as the coach does. Market-session rules use
  `America/New_York` (DST-aware). Stage 2 dependency: Python's `zoneinfo` on Windows needs the `tzdata` package. That is
  an install for a later stage, not done here.
- **Timeframes:** 1M (source), 3M, 5M, 15M, 1H, 4H. All are built from 1M (§9). Buckets are UTC-epoch aligned:
  3M/5M/15M open on the same minutes in IST, 1H opens at :30 IST, and 4H at 01:30, 05:30, … IST.
- **ATR(tf)** = Wilder ATR, length 14, on *completed* bars of that timeframe. When a fact needs ATR "as of" a bar, it
  uses the ATR known at the close of the **previous** bar, so a displacement bar never inflates its own threshold.
  Fewer than 15 contiguous valid bars → **U** `ATR_WARMUP`. ATR-relative thresholds are used instead of point values
  because volatility in this period is not yet measured. Point floors are given only where a tick-level floor is
  needed.
- **Inferred, not observed.** Candle data shows prices that traded. It does not show resting orders, stops or
  institutional intent. A "liquidity level" is a price where stops *may* rest, inferred from a swing extreme. All copy
  and reports say "inferred liquidity" and never "stops were hit" or "institutions bought".

### 0.1 Every fact has the same shape

```
Fact {
  id                 deterministic hash(kind, tf, anchor bar, side, price_ref, definition_version, params_hash)
  kind               swing.high | swing.low | liq.level | liq.pool | liq.pdh | liq.pdl | liq.taken | liq.sweep
                     | liq.run | liq.sweep_failed | struct.bos | struct.choch | fvg | fvg.touch | fvg.ce | fvg.fill
                     | fvg.invalid | ob | ob.touch | ob.invalid | poi | poi.expired | target | context | ...
  tf                 source timeframe
  side               bull | bear  (for liquidity: buy_side | sell_side)
  price_ref          level(p) | zone(top, bottom)
  formed_at          open time of the anchor bar (the swing bar, the FVG middle bar, …)
  confirmed_at       the instant the fact first became knowable = close time of the confirming bar
  derived_from       ids of the facts and bar times it was built from
  lifecycle_of       for lifecycle facts: the id of the fact whose state changed (facts are never mutated)
  attributes         measured values (depth, gap size, ATR used, flags such as thin_market)
  definition_version lq-0.1
  params_hash        hash of the parameter table in §11
}
```

A fact's **state** at time `t` is a projection over its lifecycle facts with `confirmed_at <= t`. It is never stored as
a mutable field.

---

## 1 · Market model

### 1.1 Swings — confirmed vs developing

| | Definition | Tag |
|---|---|---|
| Swing high (bar `i`) | `high[i] >= high[j]` for the `k` bars left of `i` **and** `high[i] > high[j]` for the `k` bars right of `i`. Mirror for lows. A plateau gives exactly one pivot, its rightmost bar. Strict fractals (the coach's rule) give none, and equal highs are exactly what liquidity cares about. (P2) | **D** |
| `k` (P1) | `k = 2` on every timeframe | **D**; **S**: k = 3 on 4H/1H |
| Confirmation | `confirmed_at = closes_at(bar i + k)`. Lag after the pivot bar closes: 4H 8 h · 1H 2 h · 15M 30 min · 5M 10 min · 3M 6 min | **F** (follows from k) |
| Developing extreme | The highest high (lowest low) since the last confirmed swing on that side that cannot be confirmed yet. Shown as "developing" only. **Never** a liquidity level, structure reference, stop anchor or target. | **F** |
| Thin-market flag | Pivot bar's open falls inside a market-closed window (§1.11) → `thin_market = true` → excluded from liquidity, structure references and POIs in `lq-0.1` | **D** |

Why k = 2 everywhere: the data is about 9 months, so 4H swings are scarce (about 1,640 4H bars). k = 3 on 4H would
remove roughly a third of the swings and lengthen the lag to 12 h. k = 2 also matches the coach, so the two bots stay
comparable. Each tier is a separate fact with its own `confirmed_at`, so a swing is never re-labelled later. This avoids
the PHP engine's tier-repaint risk.

### 1.2 Internal vs external structure

- **Internal structure** of a timeframe = its own k = 2 swings.
- **External structure / external liquidity** for an execution timeframe (15M, 5M, 3M) = the **1H and 4H** swings. For
  1H, external = 4H. For 4H, its own swings are the external structure of the whole system.
- No second fractal strength is used (P11). This keeps one swing definition and makes "external" a role defined by
  timeframe, not a separate detector. **S**: an external tier of k = 5 on 15M, reported only.

### 1.3 Structure breaks, BOS, CHoCH, transition (per timeframe, causal walk)

State per timeframe ∈ {`UNKNOWN`, `BULLISH`, `BEARISH`, `TRANSITION_UP`, `TRANSITION_DOWN`}.

- **Reference levels:** the most recent confirmed, non-thin swing high `H` and swing low `L`, each confirmed before the
  bar being tested. A reference is consumed once it is broken. After that, the next confirmed swing becomes the
  reference.
- **Break:** a completed bar on that timeframe closes **strictly beyond** a reference: `close > H` (up) or `close < L`
  (down). A wick beyond is never a break. It may be a take or a sweep (§1.5). Minimum distance beyond the level: 0.00
  (P12, **D**). **S**: 0.10 × ATR. `confirmed_at` = that bar's close.
- **Classification of a break:**

| State before | Up break | Down break |
|---|---|---|
| UNKNOWN | BOS↑ (initial) → BULLISH | BOS↓ (initial) → BEARISH |
| BULLISH | BOS↑ → BULLISH | **CHoCH↓** → TRANSITION_DOWN |
| BEARISH | **CHoCH↑** → TRANSITION_UP | BOS↓ → BEARISH |
| TRANSITION_UP | BOS↑ → BULLISH (transition confirmed) | BOS↓ → BEARISH (failed CHoCH) |
| TRANSITION_DOWN | BOS↑ → BULLISH (failed CHoCH) | BOS↓ → BEARISH (transition confirmed) |

This is state-by-breaks, not "compare the last two swings". It fixes the coach's known blind spot, where a close above
the last lower high leaves the state LH/LL until a new swing confirms.

- **Dealing range (4H):** `[L4, H4]` = the current 4H reference low and high. Equilibrium = midpoint. Price below it is
  *discount*, above it is *premium*. Recorded for reporting and POI confluence. **Not a gate** in `lq-0.1`.

### 1.4 Liquidity levels and pools

| Fact | Definition | Tag |
|---|---|---|
| `liq.level` | Every confirmed, non-thin **1H and 4H** swing high (buy-side) and swing low (sell-side). 15M swings are *internal liquidity*: used only inside the 5M/3M setup logic, never as context levels or targets. (P3) | **D** |
| `liq.pool` (equal highs/lows) | Two or more active swing highs (lows) **on the same timeframe** whose prices are within tolerance `T`. Pool price = the most extreme member. A later member exceeding an earlier one by ≤ `T` does **not** count as taking it. The difference is absorbed into the cluster. `confirmed_at` = the later member's confirmation. | **D** |
| Tolerance `T` (P4) | `T = max(0.10 × ATR(tf) as of the later member, 0.20)` | **D**; **S**: 0.05 / 0.15 × ATR |
| `liq.pdh` / `liq.pdl` | High/low of the previous complete **trading day** (§1.11). `confirmed_at` = that day's close. If the day had an invalid 1M bar the level is not created (`liquidity unavailable`, logged) | **D** |
| Session highs/lows (Asia/London/NY) | **Not in `lq-0.1`.** They add a parameter family before the core is validated | **S** (later version) |
| Maximum age (P5) | A level/pool expires (`liq.expired`) if not taken within **120 bars of its own timeframe** (4H ≈ 20 trading days, 1H ≈ 5) and PDH/PDL after **1 trading day** | **D**; **S**: 60 / 240 bars |
| Active | Confirmed, not taken, not expired | **F** |

### 1.5 Taken, sweep, reclaim, run

| Fact | Definition | Tag |
|---|---|---|
| `liq.taken` | The first **1M** bar whose high is `>= level + 0.01` (buy-side), or whose low is `<= level − 0.01` (sell-side) (P7). `confirmed_at` = that 1M close. A level is taken once. | **D**; **S**: minimum penetration 0.10 × ATR(15M) |
| Judging timeframe (P9) | 1H/4H levels, pools and PDH/PDL are judged on **15M** closes | **D** |
| Window `W` (P8) | 3 judging bars: the 15M bar containing the take plus the next two | **D**; **S**: W = 1 (same-bar only), W = 5 |
| `liq.sweep` | Within `W`, a 15M bar closes back on the original side (`close < level` for buy-side), and no earlier 15M bar in `W` produced a `liq.run`. `confirmed_at` = that close. Attributes: `depth` = extreme beyond the level, `sweep_extreme` = most extreme 1M price from take to confirmation, `bars_to_reclaim`. | **D** |
| Reclaim (P10) | The close-back that confirms the sweep. No additional "hold" or retest is required in `lq-0.1`. The 15M confirmation stage (§2) provides the follow-through test. | **D** |
| `liq.run` (sustained) | All `W` judging bars close beyond the level → liquidity taken and held. `confirmed_at` = the W-th close. Never a reversal context. Recorded as evidence of continuation. | **D** |
| Undecided | Between the take and the end of `W` with neither outcome: the take is *developing*. Nothing may act on it. | **F** |
| `liq.sweep_failed` | After a sweep, a 15M close beyond `sweep_extreme`. The sweep context is invalidated. | **F** |

### 1.6 Fair value gaps

| Item | Definition | Tag |
|---|---|---|
| Formation | Three completed bars `i−1, i, i+1` on a timeframe. Bullish: `high[i−1] < low[i+1]`, zone = (`top = low[i+1]`, `bottom = high[i−1]`). Bearish mirrored. `formed_at` = open of `i`, `confirmed_at` = close of `i+1`. | **F** |
| Minimum size (P13) | `top − bottom >= 0.15 × ATR(tf)` as of bar `i−1`. Smaller gaps are not created. | **D**; **S**: 0.10 / 0.25 |
| Displacement (P14) | Middle bar `i`: range `>= 1.0 × ATR(tf)` as of `i−1` **and** body `>= 0.5 × range` **and** body direction = gap direction | **D**; **S**: range 0.8 / 1.3 × ATR |
| Structure link (P15) | 4H/1H POI FVGs: no link to a break required. 3M entry FVGs: must lie inside the 5M break leg by construction (§2.5). | **D** |
| `fvg.touch` | First 1M bar after confirmation whose range enters the zone | **F** |
| `fvg.ce` | First 1M bar reaching the zone midpoint (consequent encroachment) | **F** (recorded) |
| `fvg.fill` | First 1M bar trading through the far side | **F** (recorded; does not invalidate) |
| `fvg.invalid` (P16) | First completed bar **of the FVG's own timeframe** closing beyond the far side. Bullish zone: `close < bottom`. Permanent. | **D** |

One invalidation rule is used for every zone, FVG or OB, on every timeframe: **a close on the zone's own timeframe
beyond its far side.**

### 1.7 Order blocks

| Item | Definition | Tag |
|---|---|---|
| Trigger | A BOS or CHoCH on the timeframe (§1.3) | **F** |
| Leg | Bullish break of reference `H` at bar `b`: leg origin `O` = the bar with the lowest low in `[index(H), b]`, which is fully known at `b`'s close | **F** |
| Bounded origin search | The last bearish candle (`close < open`) in `[O − 3, O]`. If there is none, there is no OB. Dojis (`close == open`) never qualify (P19). The search never goes before `O − 3` and never after `O`. This fixes the PHP engine's unbounded walk-back. | **D**; **S**: window O−5 |
| Displacement required (P18) | The leg `[O, b]` must contain at least one qualified FVG on the same timeframe. Otherwise no OB. | **D** |
| Zone (P17) | Full candle range (high to low) of the origin candle | **D**; **S**: body only |
| `confirmed_at` | Close of the break bar `b` | **F** |
| `ob.touch` / `ob.invalid` | First 1M bar entering the zone / first own-timeframe close beyond the far side | **F** |

### 1.8 POIs

| Item | Definition | Tag |
|---|---|---|
| Qualifying facts (P20) | Displacement-qualified **FVGs and OBs on 4H and 1H** only | **D** |
| Direction | A bullish zone supports longs, a bearish zone supports shorts | **F** |
| Freshness | `fresh` until the first `touch` | **F** |
| Usable window (P21) | A POI may produce context from its **first touch** until 8 hours later (two 4H bars). After that it is `poi.expired` (mitigated), even if never invalidated. One context per POI. | **D**; **S**: 4 h / 16 h |
| Maximum age | 120 bars of its own timeframe without a touch → expired | **D** |
| Invalidation (P22) | Own-timeframe close beyond the far side (§1.6). The 15M timeframe does not invalidate an HTF POI. A 15M close beyond the far side **invalidates the context** (§2.3), not the POI. | **D** |
| Confluence (recorded) | Count of: overlapping FVG+OB · a liquidity level inside or within `T` of the zone · zone in 4H discount (longs) or premium (shorts) | **D** (reporting and ranking only) |
| Ranking (when several are touched at once) | 4H before 1H → fresh before touched → higher confluence → newer. The rank picks which POI is *reported as the context*. It never turns a non-qualifying setup into a qualifying one. | **D** |

### 1.9 Context events — where a setup may begin

| Context | Trigger | Direction | Start / confirmed |
|---|---|---|---|
| `CTX_SWEEP` | `liq.sweep` of an active 1H/4H level, pool, or PDH/PDL | sell-side swept → long, buy-side swept → short | start = take time; confirmed = sweep confirmation |
| `CTX_POI` | First touch of a qualifying POI | the POI's direction | start = confirmed = touch 1M close |
| Confluence | A sweep and a POI touch within 1 hour of each other in the same direction → a single context, flagged `confluence = true` | | earliest start, latest confirmation |

One attempt per context: once a context produces a SETUP, or expires, it can never produce another.

### 1.10 Targets

| Item | Definition | Tag |
|---|---|---|
| Candidates | Active (untaken, unexpired) opposing `liq.level` / `liq.pool` on 1H and 4H, plus PDH/PDL, confirmed by the decision time | **F** |
| Selection (P23) | **The nearest candidate in the trade direction**, whatever its timeframe. Price draws from one pool to the next, so the next pool is the intended destination. A farther 4H level is never chosen over a nearer 1H level. | **D**; **S**: "skip 1H levels closer than 10.00 and use the next" |
| Minimum room | `distance(entry reference, target) >= 10.00`. Otherwise WAIT `TARGET_TOO_CLOSE`. A nearer pool is never skipped to manufacture room. | **F** (brief) |
| Entry reference (P24) | The **close of the confirming 3M bar**, the last price known at decision time. The fill-to-target distance is also reported (`room_at_fill`). | **D** |
| Risk/reward (P25) | `room / stop_distance >= 1.5`. Otherwise WAIT `RR_TOO_LOW`. The 10.00 room never replaces this test. | **D**; **S**: 1.0 / 2.0 |
| Before entry | If the selected target is taken before the trigger, re-select. If the new target fails room or RR → WAIT. | **F** |
| After entry | The target is fixed for the life of the trade | **F** |
| No target | No opposing candidate exists → WAIT `NO_TARGET` | **F** |
| Obstacle (recorded) | An opposing, unmitigated 1H/4H POI between the entry and the target is flagged `obstacle = true`. It is not a gate in `lq-0.1`. | **D** |

### 1.11 Market-closed windows, weekends and flat bars (P6)

CoinDCX trades 24/7 while spot gold does not. Weekend 1M bars are often flat (Sat 969, Sun 1,804 `high == low`, against
7–174 on weekdays).

| Item | Definition | Tag |
|---|---|---|
| Closed windows | Weekend: Fri 17:00 → Sun 18:00 `America/New_York`. Daily break: Mon–Thu 17:00 → 18:00 New York time | **D** (to be confirmed by the hour-of-week flat-bar profile, DQ-8) |
| Trading day | 18:00 New York time → 17:00 the next day (Sunday's 18:00 opens Monday's day) | **D** |
| Facts | Swings, pools, FVGs and OBs whose anchor bar opens inside a closed window are flagged `thin_market` and excluded from liquidity, POIs and structure references. Bars are still built, never deleted. | **D** |
| Decisions | No context may start, and no entry may trigger, inside a closed window | **D** |
| Open trades | No new entry later than *max hold* (§4) before a closed window. Any trade still open is closed at the open of the last 1M bar before the window (`exit_reason = session_close`). | **D** |
| Weekday flat bars | Allowed, and counted in the data gate. A 15M bar made entirely of flat 1M bars → **U** `FLAT_DATA` for any decision on it. | **D** |

---

## 2 · Timeframe responsibilities and the decision sequence

Each stage gates the next. Failing a stage gives **WAIT** plus one reason code. Missing data gives **UNEVALUABLE** plus a
code. Output states: `WAIT` · `WATCH` (stages 1–3 passed) · `SETUP` (all passed: entry, stop, target, expiry). The bot
never outputs an order.

### 2.1 Setup class — with-trend, countertrend, transition

Classified from the **4H state** at the decision time (§1.3) against the setup direction. The 1H state is recorded and
reported, never required to agree.

| 4H state | Long | Short |
|---|---|---|
| BULLISH | WITH_TREND | COUNTERTREND |
| BEARISH | COUNTERTREND | WITH_TREND |
| TRANSITION_UP | TRANSITION | COUNTERTREND |
| TRANSITION_DOWN | COUNTERTREND | TRANSITION |
| UNKNOWN | **U** `HTF_UNKNOWN` | **U** `HTF_UNKNOWN` |

**COUNTERTREND requires stronger evidence** (both extra conditions):

- **(a)** the context must be `CTX_SWEEP`, or a sweep-plus-POI confluence. A POI touch alone is not enough.
- **(b)** stage 3 needs a **15M CHoCH or BOS in the setup direction** in addition to EMA5.

The target rule is unchanged: countertrend targets are naturally the nearest opposing pool. Every class is reported
separately (§7).

### 2.2 Stage 1 — 4H: major context

Reads the confirmed 4H state and dealing range, active 4H liquidity, and active 4H POIs.

| Code | Kind | When |
|---|---|---|
| `HTF_UNKNOWN` | U | 4H state UNKNOWN (no break yet since the data start) |
| `HTF_FORMING_ONLY` | WAIT | The only nearby 4H extreme is developing (unconfirmed); nothing confirmed to react to |
| `DATA_GAP_4H` | U | Any 4H bar needed (ATR window, swing window) is invalid |

### 2.3 Stage 2 — 1H: location and destination

A context event (§1.9) must exist from 1H/4H facts, with a provisional target (§1.10) in its direction.

| Code | Kind | When |
|---|---|---|
| `NO_CONTEXT` | WAIT | No sweep or POI touch is active |
| `TAKE_UNDECIDED` | WAIT | A take is inside its window `W`: neither sweep nor run yet |
| `LIQUIDITY_RUN` | WAIT | The take became a run (continuation, not reversal) |
| `POI_INVALIDATED` / `POI_EXPIRED` | WAIT | |
| `CONTEXT_INVALIDATED` | WAIT | 15M close beyond the sweep extreme, or beyond the POI's far side |
| `CONTEXT_USED` | WAIT | This context already produced a setup |
| `COUNTERTREND_NEEDS_SWEEP` | WAIT | §2.1(a) |
| `NO_TARGET` | WAIT | |
| `CONFLICT_CONTEXT` | WAIT | Simultaneous active long and short contexts: neither is taken |

### 2.4 Stage 3 — 15M: directional confirmation

After the context is confirmed, **within 8 completed 15M bars** (2 h, **D**; **S** 4 / 12 bars), a completed 15M close
on the setup side of **EMA5** (any such close, not necessarily the cross candle; P26 **D**). It uses the same EMA
function as the coach, on completed closes only. The bar must not invalidate the context. Countertrend also needs §2.1(b).

| Code | Kind | When |
|---|---|---|
| `EMA_AGAINST` | WAIT | Latest completed 15M close on the wrong side of EMA5 |
| `COUNTERTREND_NEEDS_15M_BREAK` | WAIT | §2.1(b) not yet met |
| `CONFIRMATION_EXPIRED` | WAIT | 8 bars passed without confirmation → context expires |
| `EMA_WARMUP` | U | Fewer than 50 completed contiguous 15M bars (the coach's minimum) |

Passing stage 3 → state **WATCH**.

### 2.5 Stage 4 — 5M: setup confirmation (P27)

A **5M internal break in the setup direction**:

- a completed 5M close beyond the last confirmed 5M swing (§1.3 rule) at a time **≥ context start** and **≤ 12 5M bars
  (60 min) after stage-3 confirmation** (**D**). The break may come before the 15M confirmation, as long as it is after
  the context start.
- The break leg `[O, b]` (§1.7) must contain at least one qualified FVG on **5M or 3M** (displacement).
- The leg origin `O` defines the **protected extreme** `PX`: the leg's lowest low for longs, highest high for shorts.

| Code | Kind | When |
|---|---|---|
| `NO_5M_BREAK` | WAIT | |
| `NO_DISPLACEMENT` | WAIT | Break leg has no qualified FVG |
| `SETUP_EXPIRED` | WAIT | 60 min passed after stage 3 |

### 2.6 Stage 5 — 3M: entry trigger, entry, stop, target, expiry (P28–P31)

| Item | Definition | Tag |
|---|---|---|
| Entry zone | The most recent qualified 3M FVG in the setup direction inside the 5M break leg. If there is none, the 3M OB from the same leg (§1.7 on 3M). If neither → WAIT `NO_3M_ZONE`. | **D** |
| Retest | After the zone's `confirmed_at`, a 1M bar trades into the zone | **F** |
| Confirming candle (P28) | A completed 3M bar that traded into the zone and closes **in the setup direction** (`close > open` for longs) **and beyond the zone's near edge** (`close > top` for longs). A 3M close beyond the far side → `ZONE_INVALIDATED`. | **D** |
| Decision availability | `A = closes_at(confirming bar) + D`, where `D` = the modelled processing/fetch delay = **20 s** (the coach's live delay). Nothing may act before `A`. | **F** (D: **D**; **S**: 60 s) |
| Entry (P29) | **Market at the earliest eligible 1M open**: the open of the first 1M bar with `opened_at >= A` (§3.1). With `D = 20 s` that is the 1M bar opening **one minute after** the confirming close. It is never the 1M bar opening at the close itself, which opened before the decision existed. | **D**; **S**: limit at the zone's near edge, valid 5 3M bars |
| Entry recheck | At the eligible open, room, stop distance, stop sanity and RR are recomputed from that open (the **entry reference**). The entry is **cancelled** if any no longer qualifies, or if price reached the stop or the target between the confirming close and the eligible open (§3.1). | **F** |
| Stop (P30) | Beyond the protected extreme: long `PX − buffer`, short `PX + buffer`, with `buffer = max(0.10 × ATR(5M), 0.20)`. If price goes back through PX, the setup's premise (a sweep, or reaction plus a break) is false. | **D**; **S**: zone stop (zone far side ± buffer) |
| Stop sanity | `stop_distance < 0.25 × ATR(15M)` → WAIT `STOP_TOO_TIGHT` (noise- and slippage-dominated) | **D** |
| Target and room | §1.10, measured from the confirming close | **F** |
| Trigger timeout (P31) | 10 3M bars (30 min) after the 5M break. Then → WAIT `TRIGGER_EXPIRED` and the context is consumed. | **D**; **S**: 5 / 20 bars |
| Overall expiry | A context can never produce an entry more than 4 h after its start | **D** |

| Code | Kind | When |
|---|---|---|
| `NO_3M_ZONE`, `NO_RETEST`, `NO_CONFIRMING_CANDLE`, `ZONE_INVALIDATED`, `TRIGGER_EXPIRED` | WAIT | |
| `TARGET_TOO_CLOSE`, `RR_TOO_LOW`, `STOP_TOO_TIGHT` | WAIT | |
| `ENTRY_ROOM_LOST`, `ENTRY_RR_LOST`, `ENTRY_STOP_TOO_TIGHT`, `STOP_HIT_BEFORE_ENTRY`, `TARGET_TAKEN_BEFORE_ENTRY`, `ENTRY_BAR_MISSING` | CANCELLED (counted separately from WAIT) | §3.1 entry recheck |
| `MARKET_CLOSED`, `SESSION_END_NEAR` | WAIT | §1.11 |
| `POSITION_OPEN`, `DAILY_LIMIT` | WAIT | §4 risk limits |

### 2.7 Global unevaluable codes

`DATA_GAP` (any required bar on any timeframe is invalid, §9) · `PARITY_EXCLUDED` (window excluded by the data gate) ·
`ATR_WARMUP` · `EMA_WARMUP` · `HTF_UNKNOWN` · `FLAT_DATA`. Unevaluable decisions are counted and reported by code. They
are never folded into WAIT.

---

## 3 · Point-in-time and causal safety

| Rule | Definition |
|---|---|
| Bar | `Bar(tf, opened_at, closes_at = opened_at + tf, o, h, l, c, volume, valid)` |
| Completed at `t` | `closes_at <= t`. Otherwise it is **forming**: visible only as a labelled forming bar, never input to any fact, ATR, EMA, swing, ranking or target. |
| HTF bar existence | A 3M/5M/15M/1H/4H bar exists only when every 1M bar in its bucket is present and valid (§9). At 10:47 IST the 4H bar opened 09:30 is forming. The 15M decision at 10:45 sees 1H bars closed by 10:30 and 4H bars closed by 09:30. |
| Fact visibility | Visible at `t` iff `confirmed_at <= t`. Lifecycle states are projected from lifecycle facts with `confirmed_at <= t`. |
| Confirmation timestamps | swing: close of `i + k` · break: the break bar's close · FVG: close of `i + 1` · OB: break close · take/touch/CE/fill: the 1M close · sweep/run: the judging 15M close · PDH/PDL: trading-day close · pool: the later member's confirmation · context: §1.9 |
| Derived values | ATR, EMA, dealing range, POI rank, confluence and target are computed **from the as-of view only**. A rank or target is never cached across `t`. |
| The single door | Every detector and stage reads through `AsOfView(t)`. No detector receives a series it could index past `t`. |
| Decision and entry timing | A decision is evaluated on the facts visible at the deciding bar's close and becomes **available** at `A = close + D` (§3.1). Entry happens at the earliest eligible 1M open at or after `A`. A fact confirmed at a 1M close inside a 3M bar becomes usable at the next 3M decision. |

### 3.1 Execution timing (corrected 2026-10-13 in Stage 2)

The earlier text entered at "the 1M bar starting at the confirming close". That bar opens **at** the close, 20 s
before the decision exists, so it used a price that could not be acted on. Corrected rule:

1. **Evaluation instant** `C` = `closes_at` of the deciding bar. Only bars with `closes_at <= C` and facts with
   `confirmed_at <= C` are used.
2. **Availability** `A = C + D`, with `D = 20 s` (modelled processing and fetch delay). A live run with a measured
   delay larger than `D` uses the measured delay and logs it.
3. **Earliest eligible 1M open:** the first 1M bar with `opened_at >= A`. The boundary is inclusive, so a bar opening
   exactly at `A` is eligible. A bar opening before `A` is never eligible, even by one second. 1M bars open on whole
   minutes, so for `0 < D <= 60 s` this is the bar opening at `C + 1 min`. The `D = 0` case appears only as a labelled
   sensitivity and never in the primary run.
4. **Approximation:** the data has no price at `A`. The real fill would occur somewhere in `[A, C + 1 min)`, during the
   1M bar that opened at `C`, whose path inside the bar is unknown. The model uses the eligible bar's open, the first
   recorded price at or after `A`. It is a later price than a real fill, never an earlier one, and the difference is
   covered by the separately reported slippage rows. No price is ever interpolated.
5. **Gap at the eligible bar:** if that 1M bar is missing or invalid, the entry is **cancelled** (`ENTRY_BAR_MISSING`).
   It is never moved to a later bar.
6. **Between `C` and the eligible open** (the 1M bar that opened at `C`):
   - If it reached the stop: cancelled, `STOP_HIT_BEFORE_ENTRY`.
   - If it reached the target: cancelled, `TARGET_TAKEN_BEFORE_ENTRY`. The target is not re-selected for this
     trigger.
7. **Recheck at the entry reference** (the eligible open):
   - `room = |target − open| >= 10.00`, otherwise `ENTRY_ROOM_LOST`.
   - `stop_distance = |open − stop|` must pass the stop-sanity test, otherwise `ENTRY_STOP_TOO_TIGHT`.
   - `room / stop_distance >= 1.5`, otherwise `ENTRY_RR_LOST`.
   - An open already beyond the stop or the target is caught by item 6.
8. **Reporting:** cancelled entries are counted by code. They are never a trade, a WAIT or a loss. The 1R used for
   every trade result is the stop distance measured from the entry reference.

**Mandatory tests (Stage 3 onwards, before any backtest):**

1. **Truncation invariance:** for random cut times `t` (a deterministic list), every fact and decision with
   `confirmed_at <= t` is identical whether the input ends at `t` or a month later.
2. **Swing stability:** a swing, once confirmed, keeps its price, timeframe, tier and id as more bars arrive. No swing is
   ever retracted.
3. **No future fact:** every decision record lists the ids of the facts it used, and each has `confirmed_at <=` the
   decision time.
4. **HTF leakage:** with the 4H forming bar replaced by arbitrary values, every decision before that bar's close is
   unchanged.
5. **Live = replay:** the same 1M input through the live reader and the replay runner gives identical decision logs.

**Gaps:** a decision whose required windows (swing `±k`, ATR 15, EMA 50, sweep `W`, FVG 3 bars) touch an invalid bar is
**U** `DATA_GAP`. Facts are never bridged across a gap.

---

## 4 · Trade simulation contract (separate from the ladder simulator)

The bot writes its own simulator. It copies the coach's conventions, not its code.

| Item | Rule |
|---|---|
| Positions | One at a time. A SETUP while a position is open → WAIT `POSITION_OPEN` (counted). |
| Entry | The earliest eligible 1M open at or after decision availability, after the entry recheck (§3.1). Cancelled entries are not trades. |
| Exits | Full position: stop, target, time limit or session close. No partials, no break-even move, no trailing in `lq-0.1` (smallest testable set). |
| Path | Walk 1M bars from the entry bar. Stop when `low <= stop` (long). Target when `high >= target` (long), a touch fill at the target price. **S**: target needs trade-through by 0.10. |
| Ambiguity | Stop and target inside the same 1M bar → **stop first** (adverse-first), flagged `ambiguous`. The entry bar is walked from its open: adverse first. The count of ambiguous trades is reported. |
| Stop gap | A 1M bar that **opens** beyond the stop fills at that open (`gap_fill = true`) |
| Max hold | **3 hours** (180 1M bars). Then exit at the close of the last 1M bar (`exit_reason = time`). |
| Session | Forced exit before a closed window (§1.11) |
| Unresolved | A data gap during the trade, or end of data → `unresolved` with a mark at the last valid close. Reported separately, never counted as a win or loss. |
| Per-trade output | entry/exit times and prices, exit reason, gross points, R multiple (`gross / stop_distance`), MFE/MAE in points and R, flags (ambiguous, gap_fill), setup class, context type, all decision fact ids |

Max hold is tagged **D**, with **S** at 1.5 h and 4 h.

**Costs:** each is reported in its own column, and they are never merged.

- **Fee:** **0.01% of notional per fill (confirmed by the trader)**, applied to entry and exit. In points per unit of
  underlying, that is `0.0001 × price`: about 0.42 per fill and about 0.84 per round trip at 4,200. That is roughly
  8% of the minimum 10.00 target, so it matters.
  - Second column: the listed 0.0118% (the GST interpretation, unconfirmed).
- **Slippage (assumed, P33):** rows of **0.00 / 0.10 / 0.25 / 0.50 points per fill**, applied to market fills (entry,
  stop, time and session exits). Touch-filled target limits get 0 in the base rows. Slippage is never in the headline.
- **Reported net** = gross − fee − slippage, one column per slippage row.

**Sizing and risk** (no verified contract multiplier is assumed; CoinDCX lists `unit_contract_value 1.0`, not
reconciled with a real fill):

- Results in **price points per 1 unit of underlying** and in **R** (1R = stop distance). No currency P&L, no
  leverage-based figures.
- Risk limits (**D**): at most 4 entries per trading day, and no new entries after −3R realized in a trading day.
  Setups blocked by limits are counted.
- **S**: no limits.

---

## 5 · Experiment discipline

| Item | Rule |
|---|---|
| Freeze | Before any outcome is measured, `lq-0.1` is frozen as a **plan file**: definition version, parameter table hash, dataset id (SHA-256 of the cache files, as in the coach's experiments), period dates, metrics and criteria. Plan hash recorded. A run on another dataset id or plan hash is refused. |
| Periods (P32) | **Warm-up** 2026-01-09 → 2026-02-01: facts only, no setups (4H needs swings before anything can be classified). **Development** 2026-02-01 → 2026-06-24. **Validation** 2026-06-24 → 2026-08-17. **Holdout** 2026-08-17 → end of cache (2026-10-10), **sealed**. Validation and holdout boundaries match `STRATEGY_EXPERIMENTS.md`, so the coach and this bot share them. Development subperiods: 02-01 → 03-24, 03-24 → 05-09, 05-09 → 06-24. |
| Holdout seal | Opened once, for one finalist, by an explicit `unseal` naming it (the existing `SealedPeriod` pattern) |
| Not blind | The owner has watched recent markets, including the 13 Oct rally and the Early Watch cases, and the liquidity concept comes from discretionary experience of these charts. **No period that the owner has seen is blind evidence for a discretionary concept.** The holdout is only "untouched by the code". |
| Forward shadow (P35) | The strongest test. After the holdout, the frozen version runs live, read-only, logging WAIT/WATCH/SETUP. Graded at the end of **at least 6 weeks and at least 30 SETUPs**, whichever comes later, reported anyway at 12 weeks. |
| Versions | Any definition change → new version (`lq-0.2`) and a full re-run. Validation is evaluated **once per version**. At most 3 versions may reach validation before a new validation period (forward data) is required. |
| Sensitivity | Every **S** parameter: one-at-a-time grid around the default on **development only**. Used to judge fragility, never to pick a better value on the same data. |

**Metrics** (per period, per development subperiod):

- Setup and trade counts, plus WAIT and UNEVALUABLE counts by reason.
- Win rate; average win and loss in points and R.
- **Net expectancy** (R and points) per slippage row.
- Profit factor; maximum drawdown (R, peak to trough on the trade sequence).
- MFE/MAE distributions.
- A 90% bootstrap interval for expectancy. Resampling uses a deterministic seed recorded in the plan, the only
  randomness allowed.

**Breakdowns:**

- Long / short.
- WITH_TREND / COUNTERTREND / TRANSITION.
- `CTX_SWEEP` / `CTX_POI` / confluence.
- 1H vs 4H vs PDH/PDL context and target.
- Regime: 4H state, and an ATR(4H) tercile against its trailing 60-bar median (causal).
- Session (Asia / London / New York by New York hours).

**Baselines** (deterministic, same periods, same costs):

1. **Mirror:** the same entry times and stop/target distances in the opposite direction.
2. **Sweep-only:** enter at the 15M sweep close-back, stop beyond the sweep extreme, same target and room/RR rules, no
   15M/5M/3M refinement. This tests whether the lower-timeframe stack adds anything.
3. Coach v1.0 signals over the same dates, for context only. It is never a target to tune toward.

**Rejection** (any one is enough):

- Validation net expectancy ≤ 0 at fee + 0.10 slippage.
- Profit factor < 1.15 at fee + 0.10.
- Fewer than **50 development trades** or **30 validation trades** → **inconclusive** (not promoted, not "failed").
- More than 60% of development net from one subperiod, or any subperiod net expectancy < −0.15R.
- The sign of development net expectancy flips at the adjacent grid step of any **S** parameter (fragile).
- The result does not beat the sweep-only baseline's expectancy.
- The result exists only in the COUNTERTREND class, or only in one direction, without a stated reason. Promoted only as
  that narrower hypothesis, as a new version.

**Promotion to holdout:** passes every rejection test, and net expectancy > 0 at fee + 0.25 slippage on validation.
**Promotion to forward shadow:** holdout net expectancy > 0 at fee + 0.10, with drawdown within 1.5× validation's.
Passing everything means *"worth observing live, read-only"*, never "profitable".

---

## 6 · Worked example — **HYPOTHETICAL** (invented prices for illustration; not market data)

A Tuesday; times in IST.

| Time | Timeframe | Facts available at that moment (confirmed ≤ t) | Stage result |
|---|---|---|---|
| 10:00 | 4H | State BULLISH (last BOS↑ at 4188.20). Dealing range 4141.50–4196.80. Bullish 4H FVG 4150.40–4156.90, fresh. | Stage 1 passes |
| 10:00 | 1H | Active sell-side level: 1H swing low 4158.06. Buy-side above: 1H swing high **4184.60**, PDH 4190.10, 4H high 4196.80. | — |
| 10:07 | 1M | Low 4156.10 → `liq.taken` 4158.06 (confirmed 10:08); `fvg.touch` of the 4H FVG | `TAKE_UNDECIDED` (WAIT) |
| 10:15 | 15M | Bar 10:00–10:15 closes 4161.20 > 4158.06 → `liq.sweep`, sweep extreme 4155.70. Confluence with the 4H FVG touch → `CTX_SWEEP+POI`, long. Class WITH_TREND. EMA5 = 4163.00, close below it. | **WAIT `EMA_AGAINST`** |
| 10:30 | 15M | Close 4166.40 > EMA5 4163.90 | Stage 3 passes → **WATCH** |
| 10:35 | 5M | Last confirmed 5M swing high 4165.20 (confirmed 10:25). Bar 10:30–10:35 closes 4167.80 → 5M BOS↑. Leg origin PX = 4155.70. Leg contains a qualified 3M FVG. | Stage 4 passes |
| 10:36 | 3M | FVG 4161.90–4163.70 from bars 10:27/10:30/10:33 (middle bar range 4.1 vs ATR(3M) 2.6, body 70%), confirmed 10:36 | Entry zone set |
| 10:45 | 3M | Bar 10:42–10:45: low 4163.10 (into the zone), open 4164.20, close **4166.00** > zone top 4163.70 | Trigger confirmed |

**Decision evaluated at 10:45:00, available at 10:45:20 (D = 20 s):**

- **Target:** nearest buy-side = 1H 4184.60 → room 18.60 ≥ 10.00 ✓.
- **Stop:** 4155.70 − max(0.10 × ATR(5M) 3.5, 0.20) = **4155.35**. Stop distance 10.65, RR 18.60 / 10.65 = **1.75 ≥ 1.5 ✓**.
  STOP_TOO_TIGHT check passes.
- **→ SETUP long.** The 1M bar opening at 10:45:00 opened before the decision existed, so it is **not** eligible. The
  earliest eligible 1M open is **10:46:00**.
- **Between decision and entry:** the 10:45 1M bar (high 4166.90, low 4165.40) reaches neither the stop nor the target.
- **Entry recheck** at the 10:46 open, say 4166.30: room 4184.60 − 4166.30 = 18.30 ✓; stop distance 4166.30 − 4155.35 =
  10.95; RR 1.67 ✓. **Entry at 4166.30**, 1R = 10.95. The trade is closed at the latest at 13:46 (max hold). Fees ≈
  0.42 + 0.42 points.
- Had the 10:46 open been 4170.00: room 14.60, stop distance 14.65, RR 1.00 → **CANCELLED `ENTRY_RR_LOST`**. Not a
  trade, not a loss.

**Counterfactuals (same hypothetical):**

- Had the nearest 1H high been 4179.35: room 13.35 passes the 10.00 rule, but RR = 1.25 → **WAIT `RR_TOO_LOW`**. The
  10.00 rule alone would have allowed a poor trade.
- Had the 4H been BEARISH: class COUNTERTREND. The sweep context qualifies, but stage 3 would also need a 15M BOS/CHoCH
  up → **WAIT `COUNTERTREND_NEEDS_15M_BREAK`** until one closes.
- Had the 10:15 bar closed at 4157.50 (below the level) and the next two as well: `liq.run` → **WAIT `LIQUIDITY_RUN`**.
  No long context.
- Had the 1M bar 10:21 been missing: the 10:15–10:30 15M bar does not exist → **UNEVALUABLE `DATA_GAP`** for decisions
  needing it.

---

## 7 · Data-quality gate (mandatory before any performance backtest)

This stage documents the gate. **The investigation is Stage 2 work; no data has been examined or altered for this
document.**

| # | Requirement | Pass condition |
|---|---|---|
| DQ-1 | **Dataset identity.** Every run names its dataset id (hash of the cache files). A refresh is a new dataset. | Recorded |
| DQ-2 | **1M integrity report** with the existing checks (alignment, duplicates, conflicts, OHLC, gaps, forming at download). **Volume parsed and preserved** (currently dropped by every parser): non-negative decimal, missing values counted. | Report produced; the 4 known 1M gaps listed |
| DQ-3 | **The 27 15M parity mismatches**, investigated without repair. Per bar: timestamp (UTC and IST), native OHLCV, aggregated OHLCV, field-by-field difference, the 1M bars involved, proximity to gaps / duplicates / closed windows / download time. Likely cause, *only where evidence supports it*: revision, alignment, duplicate/conflict, boundary, or **unexplained**. | Every mismatch classified. **Material** = any OHLC difference > 0.10 points. An unexplained material mismatch fails the gate unless its trading day is excluded (DQ-7). |
| DQ-4 | **Native comparison per timeframe:** 1H and 4H over the whole period (not just the 95/23 sample); 3M and 5M **if** the endpoint serves them (verify; if not, record "no native reference") | Match rate reported; mismatches handled as DQ-3 |
| DQ-5 | **Alignment and completeness:** every bucket boundary for 3M/5M/15M/1H/4H; incomplete buckets reported, never built | Unit tests and report |
| DQ-6 | **Volume parity:** Σ 1M volume vs native 15M/1H/4H volume | Reported. Volume is **not used** by `lq-0.1`; a failure here blocks only future volume features. |
| DQ-7 | **Exclusion map:** every invalid bar per timeframe and every window excluded by DQ-3/DQ-4, with counts and % of each period. Affected decisions → U `PARITY_EXCLUDED` / `DATA_GAP`. | Published with the run. Excluded share ≤ **2%** of development and of validation, otherwise the gate fails. |
| DQ-8 | **Closed-window profile:** flat-bar and range statistics per hour of week, to confirm or correct §1.11 | Windows confirmed before freezing `lq-0.1` |
| DQ-9 | **Never fabricate:** no interpolation, forward-fill, or substitution of native bars for 1M aggregates (or the reverse) | Enforced by tests |

**No strategy performance figure may be produced or quoted until DQ-1 to DQ-8 pass.**

---

## 8 · Parameter table (P1–P35 and added parameters)

| P | Parameter | `lq-0.1` value | Tag | Sensitivity grid |
|---|---|---|---|---|
| P1 | Swing strength | k = 2 on all timeframes | D | k = 3 on 1H/4H |
| P2 | Plateaus | ≥ left, > right (rightmost bar of a plateau) | D | strict both sides |
| P3 | Liquidity sources | 1H/4H swings, same-timeframe equal pools, PDH/PDL | D | + session highs/lows (later version) |
| P4 | Equal tolerance | max(0.10 × ATR(tf), 0.20) | D,S | 0.05 / 0.15 × ATR |
| P5 | Level age | 120 own-timeframe bars; PDH/PDL 1 trading day | D,S | 60 / 240 |
| P6 | Weekend / flat | §1.11 closed windows; thin facts excluded | D | include thin facts |
| P7 | Take penetration | ≥ 1 tick (0.01) on 1M | D,S | 0.10 × ATR(15M) |
| P8 | Sweep window | W = 3 15M bars | D,S | 1 / 5 |
| P9 | Judging timeframe | 15M | D | 5M |
| P10 | Reclaim | = sweep close-back | D | — |
| P11 | Break tier | internal k = 2; external = HTF role | D | 15M k = 5 tier (report only) |
| P12 | Break distance | close strictly beyond (0.00) | D,S | 0.10 × ATR |
| P13 | FVG minimum size | 0.15 × ATR(tf) | D,S | 0.10 / 0.25 |
| P14 | Displacement | range ≥ 1.0 × ATR, body ≥ 50% | D,S | 0.8 / 1.3 × ATR |
| P15 | FVG structure link | none for POIs; 3M entry FVG inside the 5M leg | D | — |
| P16 | Zone invalidation | own-timeframe close beyond the far side | F | — |
| P17 | OB zone | full candle range | D,S | body |
| P18 | OB displacement | leg must contain a qualified FVG | D | not required |
| P19 | Doji | never an OB | D | — |
| P20 | POI types | 4H/1H qualified FVG and OB | D | 4H only |
| P21 | POI usable window | 8 h after first touch, one context | D,S | 4 h / 16 h |
| P22 | POI invalidation timeframe | the POI's own | D | — |
| P23 | Target choice | nearest opposing 1H/4H/PD level | D,S | skip 1H levels < 10.00 |
| P24 | Room measured from | confirming 3M close (fill room also reported) | D | from the fill |
| P25 | Minimum RR | 1.5 | D,S | 1.0 / 2.0 |
| P26 | 15M EMA5 | any completed close on the setup side within 8 bars | D,S | window 4 / 12; cross candle only |
| P27 | 5M setup | 5M internal break after the context start, with displacement in the leg, ≤ 60 min after stage 3 | D | — |
| P28 | 3M confirming candle | traded into the zone, closes in the setup direction beyond the near edge | D | close beyond the midpoint |
| P29 | Entry | market at the earliest eligible 1M open at or after close + 20 s, with entry recheck (§3.1) | D,S | limit at the zone edge |
| P30 | Stop | PX ∓ max(0.10 × ATR(5M), 0.20) | D,S | zone stop |
| P31 | Trigger timeout | 10 3M bars after the 5M break; 4 h overall | D,S | 5 / 20 |
| P32 | Periods | §5 | D | — |
| P33 | Slippage rows | 0.00 / 0.10 / 0.25 / 0.50 per market fill | F (reporting) | — |
| P34 | Second data source | none in `lq-0.1` | D | — |
| P35 | Forward shadow | ≥ 6 weeks and ≥ 30 SETUPs; report at 12 weeks | D | — |
| A1 | ATR | Wilder 14, as of the previous bar | D | — |
| A2 | Max hold | 3 h | D,S | 1.5 h / 4 h |
| A3 | Risk limits | 4 entries/day, −3R daily stop | D,S | none |
| A4 | Stop too tight | < 0.25 × ATR(15M) | D | — |
| A5 | Confluence pairing | sweep and POI within 1 h | D | — |

Total S grid: about 22 one-at-a-time variants on development. That is reported as fragility evidence, not as a search.

---

## 9 · Data contract for Stage 2 (summary)

- **Source:** the 1M cache only. Higher timeframes are aggregated as: open of the first 1M bar, max high, min low,
  close of the last, Σ volume.
- A bucket is valid only when all of its 1M bars are present and valid. Invalid bars are kept in the exclusion map,
  never repaired.
- Native 15M/1H/4H (and 3M/5M if available) are used **only** for the parity reports in §7. They never replace an
  aggregate.

---

## 10 · Summary

### 10.1 Selected provisional defaults (the core of `lq-0.1`)

- Fractal swings with k = 2 on every timeframe. "External" means 1H/4H swings used by the lower timeframes. Breaks are
  close-through, tracked as a five-state machine with explicit TRANSITION states.
- Liquidity = 1H/4H swings, equal pools (tolerance 0.10 × ATR), and PDH/PDL. 120-bar age. Weekend and daily-break facts
  excluded.
- Take on a 1M tick-through. Sweep = 15M close back within 3 bars. Run = 3 closes beyond.
- FVG ≥ 0.15 × ATR with a displacement bar (range ≥ 1 × ATR, body ≥ 50%). OB = last opposite candle within 3 bars of
  the leg origin, and only when the leg displaced. One invalidation rule: an own-timeframe close beyond the far side.
- POIs = 4H/1H qualified FVG/OB, usable for 8 h after the first touch, one context each.
- Sequence: 4H context → 1H sweep/POI context with target → 15M EMA5 close on the right side (plus a 15M break when
  countertrend) → 5M displacing break → 3M FVG/OB retest with a confirming close beyond the near edge → market at the earliest
  eligible 1M open at or after close + 20 s, after the entry recheck (§3.1).
- Stop beyond the protected leg extreme. Target = the nearest opposing pool. Room ≥ 10.00 from the confirming close
  **and** RR ≥ 1.5.
- One position. Full exit at stop, target, 3 h or session close. Adverse-first. 0.01% fee per fill. Slippage rows
  0–0.50, reported separately.

### 10.2 Most consequential uncertainties

1. **Sample size.** About 9 months, 4H-gated contexts, and a 5-stage funnel may give only tens of setups per period.
   Every conclusion may be "inconclusive".
2. **Stop placement versus RR.** A structural stop beyond the sweep extreme is wide relative to 10–20-point targets. The
   RR ≥ 1.5 gate may reject most setups, or the zone-stop variant may behave very differently. This is the
   highest-impact sensitivity.
3. **Nearest-target rule.** Choosing the nearest pool (rather than skipping to a "significant" one) is a strong
   assumption about how price travels.
4. **Data:** the 27 unexplained parity mismatches, the unverified native 3M/5M, and whether CoinDCX's 24/7 gold tracks
   spot hours as §1.11 assumes.
5. **Fee weight:** about 0.84 points round trip is about 8% of the minimum target. Thin edges disappear after costs.
6. **Discretionary contamination:** the concept was formed on charts the owner has seen. Only the forward shadow is
   blind.
7. **Definition count.** Even at its minimum, the rule set has many moving parts. The sensitivity grid must show it is
   not tuned to a handful of episodes.

### 10.3 Data-quality conditions before Stage 2 closes / any strategy backtest

DQ-1 to DQ-8 pass:

- dataset id recorded;
- the 1M report, with volume preserved;
- **all 27 15M mismatches classified**, with no unexplained material mismatch outside excluded days;
- native 1H/4H parity over the full period, and 3M/5M verified or recorded as unavailable;
- alignment tests green;
- volume parity reported;
- exclusion map ≤ 2% of development and of validation;
- closed-window profile confirming §1.11.

No fabricated or repaired bar anywhere.

### 10.4 Proposed next stage

**Stage 2 — Data layer and data-quality gate** (`bots/tradegenome_sentinel/data/`):

- timeframe-aware `Bar`, the 1M loader with volume, 1M → 3M/5M/15M/1H/4H aggregation, and `AsOfView`;
- the DQ-1 to DQ-8 reports, including the 27-mismatch investigation;
- closed-window handling;
- tests for alignment, completeness, forming bars and HTF leakage.

No facts, no strategy, no outcomes. Stage 3 (fact detectors with truncation-invariance tests) starts only after the
owner has reviewed this document and the Stage 2 data-quality report.
