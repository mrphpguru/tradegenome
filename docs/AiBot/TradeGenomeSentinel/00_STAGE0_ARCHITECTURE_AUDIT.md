# TradeGenome Sentinel — Stage 0 Architecture Audit

Status: **audit only, 2026-10-13. Nothing is built; no code, config, migration or rulebook was changed.**
Implementation waits for owner review of this audit and approval of the open definitions in §4.

All documents for this bot live in `docs/AiBot/TradeGenomeSentinel/`.

Scope: a separate, read-only research bot for XAU-USDT (CoinDCX perpetual `B-XAU_USDT`) that reads
liquidity-to-liquidity price action across 4H → 1H → 15M → 5M → 3M. **It must never modify, import into, or activate
anything in the Senior EMA Coach** (`bots/xau_screenshot/`, rulebook v1.0 `4f12017437a9`, frozen). No orders, no
broker credentials, no fabricated candles.

---

## 1 · What exists and can be reused

Two independent code bases already hold relevant pieces. Neither is a drop-in.

### 1.1 Python — Senior EMA Coach (`bots/xau_screenshot/`)

| Component | File | What it does | Reuse verdict |
|---|---|---|---|
| Candle download (public, read-only, paged) | `backtest/history.py` (`fetch_rows`, `download`, `load_cache`) | Pages the public CoinDCX candle endpoint, caches 1m and 15m to `storage/bot-backtest/` | **Reuse as is** (read-only import). Add a 1m-only path in the new bot rather than editing this one. |
| Candle validation | `backtest/history.py` (`_parse`, `parse_series`, `validate`, `validation_lines`) | Alignment, exact duplicates, conflicting duplicates, OHLC consistency, gaps, bars still forming at download, **1m → 15m parity** | **Reuse `parse_series`** for the 1m series. The parity check exists only for 15m; parity for 3m/5m/1H/4H must be added in the new bot. |
| Forming vs completed split | `market_data/candles.py` (`split_forming`) | A bar whose close time has not passed is never "completed" | Reuse the rule, **not the type**: `Candle.closes_at` is hard-wired to 15 minutes (`BAR` from `config.TIMEFRAME_MINUTES`). A 3m/5m/1H/4H candle built on `Candle` reports the wrong close time. The new bot needs a timeframe-aware bar type. |
| EMA | `market_data/candles.py` (`ema`, `ema_with_live`) | Standard EMA(5), SMA-seeded, Decimal | **Reuse** for the 15M EMA5 confirmation (same definition as the coach, which keeps the two bots comparable). |
| Higher-timeframe aggregation | `coach/htf_context.py` (`bucket_open`, `aggregate`, `Bars`) | UTC-aligned 1H/4H buckets from complete 15m candles only; forming bucket reported, never used; history cut at the first gap; **verified identical to CoinDCX native 1H/4H (95/95, 23/23)** | Reuse the **method**. It aggregates from 15m only and lives in `coach/` (UI package). The new bot aggregates from 1m to every timeframe with the same rules. |
| Swing detection | `market_data/structure.py` (`swing_highs`, `swing_lows`) | Strict fractal, `SWING_CONFIRM_BARS = 2` each side; only fully confirmed pivots are returned | Reuse the definition. Limitation: returns `Swing(index, price)` with **no confirmation index**; look-ahead safety depends on the caller cutting the window. The new bot should record `confirmed_at` explicitly. |
| Structure state | `market_data/structure.py` (`market_structure`) | Last two swing highs/lows → HH/HL, LH/LL, TRANSITION | **Do not reuse for this bot.** It keeps LH/LL after a close above the last lower high until a new swing confirms; a one-way move never confirms one (the documented 13 Oct 4156 → 4205 miss). |
| HTF classification | `coach/htf_context.py` (`classify`, `relate`) | Structure-first BULLISH / BEARISH / TRANSITION / RANGE / UNKNOWN, with "developing" vs "confirmed" separated; EMA5 supporting only | **Reuse the vocabulary and the developing/confirmed split** as the 4H/1H context reader's reference design. |
| Sweep & reclaim (exploratory) | `coach/early_watch.py` (`sweep_reclaim`, definition `ew-0.1`) | Completed candle is the **first** to trade beyond the last confirmed swing and **closes back** inside; flags "fading push" and proximity (≤ 5.00) to a 1H/4H swing | Closest existing liquidity concept. **Not graded yet** (log only). Its structure-break cousin had 41% follow-through 8 candles later (`docs/AiBot/EARLY_WATCH.md`) — no edge is established. Reuse as a candidate definition, not as evidence. |
| Chronological replay | `backtest/replay.py` | Each completed 15m candle evaluated as the live coach saw it at close + 20 s; entry = next candle's open; invalid/non-contiguous window → not evaluable | Reuse the **pattern** (decision at close + delay, entry at next open, invalid data → no signal). Calls the v1 rule engine, so the module itself is not reusable. |
| Trade lifecycle on 1m bars | `backtest/ladder.py`, `backtest/simulate.py` (legacy) | Adverse-first inside a 1m bar, stop passed at the open fills at the open, ambiguities recorded, MFE/MAE | Reuse the **conventions**. `ladder.py` is bound to `RuleSet` v1.0 milestones and is frozen: **do not import it**; write a separate simulator that follows the same conventions. |
| Costs | `backtest/experiment.py` (`CostModel`) | Fee % of notional per fill and slippage in price points per lot per fill, **reported separately** | **Reuse the model** (copy, or import read-only). Fee 0.01% per fill is **confirmed by the trader**; listed `maker_fee = taker_fee = 0.0118%` (interpreted as 0.01% + 18% GST, unconfirmed). Slippage values are assumptions. |
| Experiment discipline | `backtest/experiment.py` (`SealedPeriod`, dataset id = hash of cache files, plan hash) and `docs/AiBot/STRATEGY_EXPERIMENTS.md` | Plans fixed before running; dataset-id check; sealed holdout opened once for one finalist | **Reuse the discipline and the code pattern.** Period boundaries need a fresh decision for this bot (§6.3). |
| Desktop UI | `coach/desktop.py`, `coach/market_map.py`, `coach/battle.py` | The coach dashboard | Not reusable: coupled to `CoachContext` (the v1 engine). Reuse visual idioms only. |

### 1.2 PHP — classic candle-SMC Structure engine (`app/Domain/MarketData/Structure/`)

Design: `docs/smc-engine-clasic/` (00–37). Code exists for layers 1, 2, 4, 5. **Layer 3 (liquidity) is designed
(`11_LIQUIDITY_ENGINE.md`) but not implemented** — there is no equal-high/low, pool or sweep detector.

| Detector | File | Definition as coded | Limitations found |
|---|---|---|---|
| Swings | `Detectors/SwingDetector.php` | Strict fractal; internal strength 2, external 5; `confirmedAtIndex = i + k` | A pivot is tiered "by the highest strength it satisfies **in the given series**": a pivot within 5 bars of the series end can be Internal now and External later. The tier can change as the series grows (needs a test to confirm). |
| BOS / CHoCH | `Detectors/StructureDetector.php` | Close beyond the last **External** swing; BOS with trend (or from neutral), CHoCH = first break against it; formed = confirmed = breaking bar | Sound and causal. External-only means 5-bar confirmation lag. |
| FVG | `Detectors/FvgDetector.php` | Three-bar wick gap: bullish `high[i-1] < low[i+1]`; zone = (`high[i-1]`, `low[i+1]`); confirmed at `i+1`; `min_gap = 0.0` | No minimum size, no displacement requirement, no relation to structure. Every tiny gap qualifies. |
| FVG fill | `Detectors/FvgFillDetector.php` | First **full** fill only | No partial fill / consequent-encroachment (50%) state, which most LTF entry methods use. |
| Order block | `Detectors/OrderBlockDetector.php` | Last opposite-colour candle walking back from the BOS bar; zone = full candle range; confirmed at the BOS | No displacement or FVG requirement; walk-back is **unbounded** (can land before the swing that started the leg); doji (`open == close`) never qualifies. |
| OB lifecycle | `Detectors/OrderBlockLifecycleDetector.php` | Mitigation = first bar whose range re-enters the zone; invalidation = first **close** beyond the far side | Usable as a candidate POI-invalidation rule. |

Also: floats, not Decimal; MySQL/Laravel runtime; built for Indian instruments. **Recommendation: do not call the PHP
engine from the bot.** Port its fact model (formed_at / confirmed_at, immutable lifecycle facts, versioned detector
params) into Python, and treat its detectors as reference definitions to compare against, not as correct by assumption.

---

## 2 · Data feasibility — can 1m support 3m / 5m / 15m / 1H / 4H?

Measured on the local cache `storage/bot-backtest/xau_usdt_1m.json` / `xau_usdt_15m.json` (downloaded
2026-10-10 17:14 IST) with the existing validator:

| Fact | Value |
|---|---|
| 1m coverage | 2026-01-09 15:46 → 2026-10-10 17:13 IST, 394,684 rows (requested from 2025-12-14; **the endpoint returned nothing before 2026-01-09**) |
| 1m gaps | 4 single-minute gaps (2026-04-12, 06-20, 07-11 ×2); 40 exact duplicates (dropped); 0 conflicting; 0 bad OHLC |
| 15m | 26,304 rows; one 6-bar gap 2026-03-27 02:15 → 04:00 that the 1m series does **not** have |
| 1m → 15m parity | 26,298 checked, **27 mismatched**, 5 without all fifteen 1m bars → 26,271 valid 15m bars in 31 spans |
| Volume | Present in raw rows (`volume`), **dropped by every existing parser** |
| Weekend | 1m bars with `high == low`: Sat 969, Sun 1,804 vs weekdays 7–174. CoinDCX trades 24/7 while spot gold is closed at weekends: weekend bars are thin and partly flat. |

Conclusions:

1. **Yes, 1m can build every timeframe**, provided a higher-timeframe bar exists only when every 1m bar inside it is
   present and valid (the `aggregate` rule). The 4 one-minute gaps invalidate the containing 3m/5m/15m/1H/4H bars.
2. **Alignment:** UTC epoch alignment works for all five. IST offset is +330 min, divisible by 3, 5 and 15, so 3m/5m/15m
   open on the same minutes in either zone; 1H opens at :30 IST; 4H at 01:30, 05:30, … IST (already verified for 1H/4H).
3. **Unverified:** whether CoinDCX serves native 3m/5m and whether they equal the 1m aggregate; what the 27 parity
   mismatches are (size and cause — late revision of a 1m bar?). Both must be measured before Stage 2 closes.
4. **Sample size is the binding limit.** ~9 months ≈ 1,640 four-hour candles. With 2-bar fractals that is on the order
   of a hundred or two confirmed 4H swings, and far fewer setups that pass every stage. The source returns nothing
   before 2026-01-09, so there is no deeper history from this endpoint. Expect wide confidence intervals; a 4H-driven
   result over this sample is a screening result, not proof.
5. **No bid/ask, spread or order book.** Slippage cannot be measured from this data; it must be modelled and reported
   as a separate assumption row.

---

## 3 · Proposed module boundaries and contracts

New sibling package — **`bots/tradegenome_sentinel/`** — never inside `bots/xau_screenshot/`.

```
bots/tradegenome_sentinel/
  data/        bars.py        Bar(tf, opened_at, closes_at, o,h,l,c, volume) — timeframe-aware, Decimal
               loader.py      reads the 1m cache (read-only import of history.parse_series), validates
               aggregate.py   1m → 3m,5m,15m,1H,4H; complete buckets only; parity report per timeframe
               asof.py        AsOfView(t): every series cut to bars with closes_at <= t   ← the only door
  facts/       swings.py      confirmed + developing swings, with confirmed_at
               liquidity.py   liquidity levels/pools, sweep, reclaim, run (taken and held)
               structure.py   break / change of character, with confirmed_at
               imbalance.py   FVG + lifecycle (partial, CE, full fill, invalidation)
               orderblock.py  OB + lifecycle
               poi.py         POI registry (zone, origin fact ids, state, invalidation)
               targets.py     opposing-liquidity target selection
  decision/    flow.py        4H → 1H → 15M → 5M → 3M state machine → WAIT / WATCH / SETUP (never an order)
               reasons.py     every WAIT carries a machine-readable reason code
  replay/      runner.py      bar-by-bar chronological replay over AsOfView
               simulate.py    separate 1m trade simulator (copies the ladder conventions, not the code)
               costs.py       fee + slippage, reported separately
               periods.py     dev / validation / sealed holdout (+ forward shadow)
  view/        (later)        read-only chart of facts per timeframe at time t
  tests/
```

Contracts:

- **Fact** (Python port of the PHP fact model): `kind, timeframe, side, price_ref (level | zone), formed_at,
  confirmed_at, derived_from[ids], params_version, definition_version`. Lifecycle changes are new facts pointing at the
  original (`lifecycle_of`) — never mutation.
- **AsOfView(t)** is the only way any detector or decision reads data. It exposes completed bars (`closes_at <= t`) and,
  separately and explicitly, the forming bar. Facts are visible only when `confirmed_at <= t`.
- **Decision record** (append-only JSONL, like `early_watch.jsonl`): `t, stage reached, state, reason codes, fact ids
  used, target, distance to target, invalidation level, definition_version`. Graded later; never edited.
- **Isolation tests:** `tradegenome_sentinel` imports nothing from `bots.xau_screenshot.rules`, `.rulebook`, `.coach`,
  `.backtest.ladder`; `bots.xau_screenshot` imports nothing from `tradegenome_sentinel`. Allowed read-only imports:
  `backtest.history` (`parse_series`, `load_cache`), `market_data.candles.ema`, `backtest.experiment.CostModel` (or
  copies of them).

Storage: files only (JSON cache in `storage/bot-backtest/`, outputs in a new `storage/bot-sentinel/`). No database,
no migrations — matches the coach and keeps it separate from the Laravel app.

---

## 4 · Candidate definitions — **all parameters are UNRESOLVED until approved**

Notation: `[Pn]` = parameter needing an owner decision. Suggested starting values are marked *(suggestion)* and are
not approved. Prices in XAU-USDT price points; "close" always means a **completed** bar's close.

| Concept | Candidate definition | Open parameters |
|---|---|---|
| **Swing (confirmed)** | Strict fractal: high > highs of `k` bars each side (mirror for lows). Confirmed at the close of bar `i + k`. Before that it is a *developing* extreme, never a liquidity level. | `[P1]` `k` per timeframe (coach uses 2; PHP external uses 5). `[P2]` equal highs (plateaus) — strict fractals ignore them; allow ties? |
| **Liquidity level** | A confirmed swing high (buy-side) / low (sell-side) not yet taken. Also optionally: equal highs/lows (two+ swings within tolerance), previous day / session high-low. | `[P3]` which sources count. `[P4]` equal-level tolerance (fixed points or ATR fraction). `[P5]` maximum age. `[P6]` exclude levels formed on weekend bars? |
| **Taken** | First completed bar on timeframe `TF` whose high (low) trades strictly beyond the level. | `[P7]` by how much (0.00 or a minimum tick distance). |
| **Sweep** | Taken, then a close back inside the level within `N` bars of the take, with no close beyond it in between. Confirmed at that closing bar. | `[P8]` `N` (Early Watch uses 0 — same candle). `[P9]` which timeframe's closes judge it (the level's timeframe or the execution timeframe). |
| **Reclaim** | After a sweep, a close back inside the level — i.e. the closing half of the sweep. If the owner means something stronger (e.g. close beyond the sweep candle's body or a retest that holds), it is a separate fact. | `[P10]` reclaim = sweep close-back, or a later confirmation? |
| **Run (not a sweep)** | Taken and a close beyond the level that holds for `N` bars → liquidity was run, the move may continue to the next pool. | `[P8]` shared. |
| **Structure break** | Close beyond the last confirmed swing of the relevant side (PHP StructureDetector rule). Break with trend = continuation; first break against = change of character. A wick beyond is an attempt (or a sweep), never a break. | `[P11]` which swing tier (internal/external) on each timeframe. `[P12]` close beyond by a minimum distance? |
| **FVG** | Three completed bars: bullish `high[i-1] < low[i+1]`, zone `(high[i-1], low[i+1])`; known at the close of `i+1`. | `[P13]` minimum gap size. `[P14]` middle candle must be displacement (body ≥ x% of range / range ≥ y × ATR)? `[P15]` must be inside a leg that broke structure? |
| **FVG lifecycle** | Touched (range enters zone) → consequent encroachment (50% reached) → filled (fully crossed) → invalidated (close beyond far side). | `[P16]` which state invalidates it as an entry zone. |
| **Order block** | Last opposite-colour candle before the displacement leg that produced a confirmed break, searched only between the leg's origin swing and the break bar. Zone = candle range (or body). Known at the break's confirmation. | `[P17]` zone = wick range or body. `[P18]` must the leg leave an FVG? `[P19]` doji handling. |
| **POI** | An unmitigated FVG or OB on 4H/1H (or one the owner names) that lies between price and the target, with its origin fact ids. | `[P20]` which fact types qualify on which timeframe. `[P21]` is a first touch enough to "use" it? |
| **POI invalidation** | A completed close beyond the far side of the zone on the POI's own timeframe (PHP OB lifecycle rule). After invalidation the POI is never revived. | `[P22]` close on POI timeframe or on 15M? |
| **Target selection** | The nearest **untaken opposing liquidity level** on the decision's direction, from 1H (else 4H), measured from the planned entry price. Setup is valid only if distance ≥ **10.00** (given by the brief). | `[P23]` nearest vs most significant (4H over 1H). `[P24]` distance from entry, from the 15M close, or net of the stop side? `[P25]` minimum reward-to-risk, if any (not in the brief). |
| **15M EMA5 confirmation** | Completed 15M close above EMA5 for longs / below for shorts (same EMA function as the coach). | Given by the brief; `[P26]` must it be the cross candle or any close on the right side? |
| **5M setup confirmation** | Undefined in the brief. Candidate: a 5M structure break in the trade direction after price reached the HTF POI or swept liquidity. | `[P27]` **must be defined by the owner.** |
| **3M entry refinement** | Undefined beyond "FVG, OB, retest, confirming candle". Candidate: after the 5M break, price retraces into a 3M FVG/OB created by that break; a 3M candle closes back in the trade direction from inside the zone; entry at the next 3M open. | `[P28]` confirming candle definition. `[P29]` entry price (next open vs limit at zone edge). `[P30]` stop placement (beyond swept extreme / beyond zone + buffer). `[P31]` timeout: how long a setup may wait for the 3M trigger. |

**Must be approved before any detector is coded:** P1, P3, P8, P10, P11, P13–P14, P17, P20, P22, P23–P24, P27–P31.
The rest can start at a stated default and be fixed per version.

---

## 5 · Look-ahead prevention — developing vs confirmed

1. **One door:** every read goes through `AsOfView(t)`. A detector never receives a list it could index past `t`.
2. **Every fact carries `confirmed_at`.** A swing at bar `i` with `k = 2` is confirmed at the close of `i + 2`; it is
   invisible before. FVGs at the close of `i + 1`; OBs at their break's confirmation; sweeps at the close-back bar.
3. **Higher timeframe bars exist only when closed.** At 10:47 IST the 4H bar opened 09:30 is *forming*: shown as such,
   never classified, never a source of swings. Its partial high/low may be reported as "developing", labelled.
4. **Lower timeframe cannot peek at the higher one.** A 15M decision at 10:45 sees only 1H bars closed by 10:30 and 4H
   bars closed by 09:30.
5. **Decision time** = bar close + fetch delay (coach uses 20 s); **entry** = next bar's open at the earliest.
6. **Tests (mandatory, per detector):** (a) *truncation invariance* — facts confirmed by `t` are identical whether the
   series ends at `t` or continues a month beyond; (b) *no future fact* — every fact used by a decision has
   `confirmed_at <= decision t`; (c) *swing-tier stability* — guard against the PHP tier-repaint case.
7. **Live = replay.** The live reader builds the same `AsOfView` from fetched bars, so live and replay share code.

---

## 6 · Decision flow, replay and validation

### 6.1 Multi-timeframe flow (each stage gates the next; failure = WAIT with a reason code)

| Stage | Question | Passes when | Example WAIT reasons |
|---|---|---|---|
| 4H | Where is major liquidity and which way is the draw? | ≥ 2 confirmed swings each side; an untaken opposing level exists | `HTF_UNKNOWN` (too few swings), `HTF_FORMING_ONLY` (only an unconfirmed extreme), `NO_DRAW` (both sides taken recently) |
| 1H | Is price at or reacting from a relevant POI / swept liquidity, with an opposing target ≥ 10.00 away? | Valid POI not invalidated, or a confirmed sweep; target selected | `NOT_AT_POI`, `POI_INVALIDATED`, `TARGET_TOO_CLOSE` (< 10.00), `TARGET_ALREADY_TAKEN` |
| 15M | Does direction confirm? | EMA5 rule in the trade direction **and** no 15M break against it since the POI reaction | `EMA_AGAINST`, `15M_BREAK_AGAINST`, `15M_FORMING` (rule uses the forming bar — refused) |
| 5M | Is there a setup? | `[P27]` | `NO_5M_SETUP`, `SETUP_EXPIRED` |
| 3M | Is there an entry? | `[P28]`–`[P31]` | `NO_3M_TRIGGER`, `ENTRY_ZONE_INVALIDATED`, `ROOM_LOST` (entry price leaves < 10.00 to target) |

Additional global WAITs: `DATA_GAP` (any required bar invalid), `WEEKEND_THIN` (if P6 says so), `CONFLICT_HTF`
(4H draw and 1H POI reaction disagree — unless the owner defines a counter-trend case).

Output states only: **WAIT / WATCH (stages 1–3 passed) / SETUP (all passed, with entry, stop, target and invalidation
levels)**. Never an order.

### 6.2 Chronological replay

- Step on every completed 3M bar (the finest decision timeframe); recompute only the stages whose timeframe closed.
- Facts and decisions logged per step; a setup's trade is simulated on 1m bars after entry with the coach's
  conventions: adverse-first inside a 1m bar, a stop already passed at the bar open fills at the open, ambiguous bars
  recorded, MFE/MAE in price points, one position at a time (or stated otherwise).
- Unresolved trades (data gap, end of data) are reported separately, never counted as wins or losses.

### 6.3 Out-of-sample plan

- **Freeze definitions (version id + hash) before measuring any outcome.** Every change = new version, re-run from
  scratch.
- Period split: reuse the dates already frozen in `STRATEGY_EXPERIMENTS.md` (Development 2026-01-15 → 06-24,
  Validation 06-24 → 08-17, Holdout 08-17 → end) **or** choose new ones — `[P32]` owner decision. Caveat: the owner has
  watched recent charts (13 Oct rally, Early Watch cases), so the newest weeks are not blind for a discretionary
  concept. Strongest test: a **forward shadow period** (live, read-only, logged, after definitions freeze), downloaded
  later and graded once.
- Report per period and per development sub-period; a result that only exists in one sub-period is not promoted.
- **Costs:** fee **0.01% of notional per fill (confirmed)** as the primary net figure; listed 0.0118% as a second column;
  slippage as **separate assumed rows** (e.g. 0.00 / 0.10 / 0.25 points per lot per fill — `[P33]` values to approve).
  Gross, fees and slippage never merged into one number.
- Baselines in the same report: (a) the same entries with a random direction, (b) "sweep-only" (Early Watch `ew-0.1`)
  without the MTF stack, (c) v1.0 coach signals over the same dates — for context only, never as a target to beat.

---

## 7 · Risks, unknowns, dependencies

| # | Risk / failure mode | Mitigation |
|---|---|---|
| 1 | **Undefined 5M/3M rules** become ad-hoc in code | Block coding until P27–P31 are written down and approved |
| 2 | **Too few setups** (9 months, 4H gating, ≥ 10.00 target) → noise looks like edge | Report counts and intervals first; forward shadow before any conclusion |
| 3 | **Look-ahead via HTF forming bars or swing confirmation lag** | `AsOfView` + truncation-invariance tests |
| 4 | **Definition drift** (tuning after seeing results) | Versioned definitions, plan hash, sealed holdout (existing discipline) |
| 5 | **Weekend bars** create artificial swings/liquidity | P6 decision; at minimum tag weekend-formed levels |
| 6 | **Sweep vs breakout ambiguity** | Separate `sweep` and `run` facts with an explicit window; undecided = no fact |
| 7 | **FVG/OB over-generation** (PHP `min_gap = 0`, unbounded OB walk-back) | Minimum size / displacement parameters; bounded walk-back |
| 8 | **Parity mismatches / data revisions** in CoinDCX 1m | Measure the 27 mismatches; per-timeframe parity report; invalid bars excluded, never patched |
| 9 | **Slippage unknown** (no bid/ask) | Separate assumption rows; never in the headline net |
| 10 | **Coupling to the frozen coach** | Separate package + import-isolation tests both ways |
| 11 | Intrabar ordering on 1m (stop and target in one bar) | Adverse-first + ambiguity log (coach convention) |
| 12 | CoinDCX history limit (nothing before 2026-01-09) | Accept; or decide on a second source later — `[P34]`, not needed for Stage 1 |

Dependencies: the existing cache (refresh with the existing `fetch` command when the owner asks — a network read,
not done in this audit); Python venv `bots/.venv` (no new packages needed for Stages 1–4).

---

## 8 · Staged plan

| Stage | Deliverable | Exit criterion |
|---|---|---|
| **0** | This audit | Owner review |
| **1 · Definitions** | `01_DEFINITIONS.md`: every `[Pn]` resolved, worked examples on real dates, WAIT reason catalogue, version `lq-0.1` | Owner approval |
| **2 · Data layer** | `data/` — timeframe-aware bars, 1m loader, 1m → 3m/5m/15m/1H/4H aggregation, per-TF parity report (incl. the 27 mismatches and native 3m/5m check), `AsOfView` | Tests: alignment, gaps, forming, parity equals coach's 15m and native 1H/4H |
| **3 · Fact detectors** | swings, liquidity, sweep/run, break, FVG, OB, POI, targets — each with `confirmed_at` | Hand-built fixtures + truncation-invariance tests per detector |
| **4 · Visual verification** | Read-only replay view: facts drawn per timeframe at time `t`; owner checks definitions on chosen days **before any outcome is measured** | Owner agrees the facts match what they see |
| **5 · Decision flow** | `decision/` state machine, WAIT/WATCH/SETUP with reason codes, append-only log | Fixture scenarios per WAIT reason |
| **6 · Pre-registered backtest** | Replay + simulator + costs over the development period only; validation once; holdout once | Plan fixed and hashed before running |
| **7 · Forward shadow** | Live read-only logging of WAIT/WATCH/SETUP; graded later | N weeks `[P35]` |

---

## 9 · Recommendation

**Build first:** Stage 1 (definitions document) and then the Stage 2 data layer — timeframe-aware bars, 1m → all-TF
aggregation with parity reports, and the `AsOfView` door. Every later stage depends on these and none of it involves a
strategy opinion.

**Reuse:** the CoinDCX loader and validator (`backtest/history.py`), EMA (`market_data/candles.py`), the UTC bucket and
complete-bucket aggregation rules (`coach/htf_context.py`), the swing fractal and the Early Watch sweep definition as
candidates, the 1m simulation conventions and `CostModel`, and the experiment discipline (dataset id, plan hash, sealed
period). Port the PHP fact model (formed/confirmed, lifecycle facts, versioned params); use its FVG/OB/BOS detectors as
reference definitions only.

**Decide before coding:** the 5M setup and 3M entry rules (P27–P31); sweep window and reclaim meaning (P8, P10);
liquidity sources and equal-level tolerance (P3, P4); swing strength per timeframe (P1, P11); FVG size/displacement and
OB zone (P13, P14, P17); POI qualification and invalidation timeframe (P20, P22); target choice and how the 10.00 is
measured (P23, P24); weekend handling (P6); period split and slippage rows (P32, P33).
