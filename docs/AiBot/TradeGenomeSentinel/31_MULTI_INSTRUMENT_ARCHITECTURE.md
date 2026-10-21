# 31 · Multi-instrument architecture (natural gas first)

**Status:** design + profile registry (working tree, 2026-10-20). Owner request: run the same Sentinel setup on CoinDCX
natural gas, and keep the architecture open for more markets. Nothing for gold changes; no engine reads a profile yet.

## 1. Principles

1. **Gold is byte-identical.** Every accepted gold artifact (zone-0.1 G5 rows `f93151d8…`, the lq-0.5 snapshot
   `dcd2bbfc5e78`, P4/P6 runs, ez-0.1, Stage A outputs) must reproduce exactly after any change. Each wiring step ships
   with a gold-identity test.
2. **One profile per market** (`instrument/profile.py`), extending the existing `instrument/` contracts (spec, calendar,
   costs, risk, sources) as doc 12 §6 intends: *values live in the adapter or the plan, never in the engine*.
3. **Rules stay instrument-neutral.** Most rules are already ATR- or tick-relative (FVG/OB detection, regime, structure,
   liquidity levels, stop sanity). Only the values in §3 are in gold price points; they move into the profile.
4. **One process per market.** A viewer, live recorder and forward tracker run per market (e.g. :8766 gold, :8768
   natural gas). The engine's definition state is process-global (finding F3), so markets never share a process.
5. **Separate data and seals.** Each market has its own storage namespace, its own data gate and its own
   development / validation / holdout split. Nothing is mixed across markets.

## 2. Natural gas on CoinDCX (measured 2026-10-20, public endpoints, read-only)

| | Gold `B-XAU_USDT` | Natural gas `B-NATGAS_USDT` |
|---|---|---|
| Tick / quantity step | 0.01 / 0.001 | 0.001 / 0.1 |
| Listed fee per fill | 0.0118% (0.01% confirmed by the trader) | 0.0118% (unconfirmed) |
| Max leverage · funding | 100× · 4 h | 30× · 4 h |
| First 1M data | Jan 2026 (cut 19 Jan) | ~27–31 Mar 2026 (first bar used 1 Apr 10:10 UTC) |
| Median price (1 Apr – 20 Oct) | 4357 | 2.941 |
| Median ATR(5M) / ATR(15M) | 3.44 / 6.59 | 0.0035 / 0.0069 |
| ATR(5M) in ticks | ~344 | **~3.5** |
| Volatility ratio XAU/NATGAS | — | ATR5 985, ATR15 951, 5M range 933 |

Findings: CoinDCX prints natural gas continuously (no weekend or roll gaps; the largest 5M open-vs-previous-close move
is 4 ticks), so no contract-roll gaps appear. **Granularity is coarse**: 26% of 5M bars move at most one tick and 6%
not at all; one tick of slippage is ~0.3 ATR(5M) (gold ~0.003). `B-GAS_USDT` is an unrelated crypto token.

## 3. Gold-specific values (inventory)

| Value | Gold | Where | Protected? | Natural gas proposal |
|---|---|---|---|---|
| Tick ("traded beyond") | 0.01 | `state/lifecycle.TICK`; used by `facts/zones.py` (fill test) | `facts/zones.py` yes | 0.001 |
| FVG/OB stop buffer | 0.5 | `facts/entry_zones.STOP_BUFFER` | no | 0.001 (1 tick) |
| Pool tolerance floor | 0.20 | `facts/liquidity.POOL_FLOOR` (lq-0.5, accepted) | accepted engine | 0.001 |
| Risk min room | 10.00 | `instrument/coindcx_xau.RISK_POLICY` | no | 0.010 |
| Slippage rows | 0 / 0.10 / 0.25 / 0.50 | `research/plan.py` | **staged (parallel session)** | 0 / 1 / 2 / 3 ticks |
| Primary slippage | 0.10 | `research/plan.py` | **staged** | 0.001 |
| zsu-0.1 slippage, buffer min | 0.25, 0.20 | `setups/zone_setup.py` | no | 0.001, 0.001 |
| sweep_reclaim floors | 0.20, 0.20 | `modules/sweep_reclaim/params.py` | **yes (sweep_reclaim)** | 0.001, 0.001 |
| Parity material difference | 0.10 | `data/parity.MATERIAL_POINTS` | no | 0.001 |
| Pair | B-XAU_USDT | `data/native.PAIR`, `live/feed`, `facts/zones01.PAIR` (zone key), `archive/daily` | zones01 key is part of accepted G5 identity | B-NATGAS_USDT |
| Prices on the page | 2 decimals | viewer JS (`toFixed(2)` in many places) | no | 3 decimals |
| Fees | 0.01% | `instrument/coindcx_xau.FEES` | no | 0.0118% until confirmed |
| History start, periods | 19 Jan 2026; dev → 24 Jun | `data/session_series.HISTORY_START`, `data/gate_lq02.PERIODS` | gold periods sealed | 1 Apr 2026; split = owner decision |
| Storage | `storage/bot-sentinel/…`, `storage/bot-backtest/xau_usdt_1m.json` | ~20 modules | gold paths stay | `storage/bot-sentinel/instruments/natgas/…` |

Natural gas proposals scale gold's value by the volatility ratio (~970) and round to the tick with a one-tick minimum;
because ATR(5M) is ~3.5 ticks, the one-tick floor decides almost every value.

## 4. Wiring plan and status (each step: gold-identity check first, then natural gas)

1. **Profile registry — done.** `instrument/profile.py` (`profiles-0.1`): gold *accepted*, natural gas *approved*.
2. **Engine parameters — done (owner approval D-NG4, 2026-10-20).** Default-preserving parameters, nothing else:
   - `facts/liquidity.py`: `lifecycle(..., tick)`, `levels_and_pools(series, pool_floor, tick)`,
     `previous_day_levels(series, tick)`, `liquidity_facts(series, pool_floor, tick)`;
   - `facts/zones.py`: **not changed** — it is frozen code (ZT-22 and the zone-0.1 measurement hash it). It reads
     `state/lifecycle.TICK` at run time for the FVG fill test, so `instrument/pipeline.py` sets that value to the
     market's tick for the duration of the zone-facts call only and restores it (one market per process);
   - `state/lifecycle.taken(..., tick)` already had the parameter;
   - `facts/entry_zones.py`: `levels / evaluate / final_window(..., buffer)` (the FVG/OB stop buffer).
3. **Profile-driven entry points — done.** `instrument/pipeline.py`: `facts(profile, series)` (liquidity with the
   market's pool floor and tick; zone facts under the market tick),
   `entry_zones_day(profile, …)`, `fees(profile)`. Gold callers elsewhere are unchanged.
4. **Gold re-verified — done.** Before and after the change, from the gold cache: lq-0.5 facts sha256
   `dcd2bbfc5e78…` (2,591 facts, = the accepted snapshot), zone-0.1 rows `f93151d8…` (= accepted G5), regime-0.2 rows,
   and ez-0.1 payloads of 2026-03-16 / 04-15 / 05-20 / 06-10 — all byte-identical. A first version that added a
   parameter to `facts/zones.py` kept gold's results identical but changed the frozen file, so ZT-22 failed; that
   edit was reverted (the file is identical to HEAD) in favour of the run-time tick above.
5. **Not wired yet (by design):**
   - `research/plan.py` slippage rows — staged by the parallel session; changed only after that work is committed
     (natural gas research passes its own rows from the profile meanwhile);
   - `modules/sweep_reclaim` floors — untouched; sweep_reclaim is not run on another market;
   - `setups/zone_setup.py` (zsu-0.1, experimental) — only if zsu is run on natural gas;
   - feed pair, storage paths, page decimals, `--instrument` selection — the data and viewer step (§6).

## 5. Owner decisions (2026-10-20)

- D-NG1 Fee: **0.0118% per fill as listed** (confirmed).
- D-NG2 Periods: **development 1 Apr – 31 Jul 2026; from 1 Aug sealed** (its validation / holdout split decided when
  unsealed). The first days of development double as warm-up for the 4H / 1H labels.
- D-NG3 Unit values: **the §3 proposals accepted** (volatility-scaled, one-tick minimum).
- D-NG4 Protected files: **approved** for default-preserving parameters with gold re-verified (§4.2, §4.4).
- D-NG5 Calendar: proposed reuse of the CME Globex calendar — holidays still to verify against the NYMEX schedule.

## 6. Natural gas data and viewer — done (2026-10-20, working tree)

| Piece | What |
|---|---|
| `data/market_data.py` | `download <profile>`: CoinDCX public 1M history (data/native.fetch with the profile's pair) into `storage/bot-sentinel/instruments/natgas/cache/natgas_usdt_1m.json` in gold's cache format; `gate <profile>`: the loader's row checks + open-market coverage under the lq-0.5 calendar, missing runs, closed-window rows, tick grid, largest moves → `…/reports/gate_<time>.json`. Gold is refused (its own gated pipeline). |
| `live/feed.py` | `http_get(…, pair)`, `LiveCache(root, pair)`, `LiveFeed.pair`; gold's defaults unchanged |
| `live/source.py` | `LiveSource(…, profile)`: facts through `instrument/pipeline.py`, the profile's ez stop buffer |
| `viewer/server.py` | `--instrument <key>` (default gold, unchanged); `MarketState`: facts / regime computed in memory from the profile's gated cache (no MySQL read or write), zone-0.1 and ez-0.1 over its own development period (no accepted artifact), its own live folder, no archive; gold research routes (P4 candidates, P6, reviews) refused |
| `viewer/zones01_overlay.py`, `viewer/entry_overlay.py` | scope end, sealed text, stop buffer as parameters; the G5 check runs only where an accepted artifact exists (gold) |
| page (`app.js`, `drawings.js`, `nearby.js`) | market name in the header, chart price precision and tick, every price in the market's decimals (gold: 2, unchanged) |
| `research/stagea_forward.mjs` | output folder argument; one browser profile per CDP port |

Running: natural gas viewer `run … --instrument natgas --port 8768` and its forward tracker
(`STAGEA_CDP_PORT=9351 node …/stagea_forward.mjs http://127.0.0.1:8768 60 storage/bot-sentinel/instruments/natgas/stagea_forward`).

**Data (gate 2026-10-20):** 290,588 rows, 1 Apr 10:14 → 20 Oct; no row issues; prices all on the 0.001 grid;
99.95% of 197,251 open-market minutes present (104 missing in 98 runs, longest 4 min); median 1M range 1 tick, 35% of
minutes do not move.

**Finding — no-trade minutes reset the structure state (owner decision D-NG6).** The missing minutes are not recoverable
(a targeted re-download returns the neighbours but not them): on this thin book a minute without trades has no candle.
`state/structure.py` resets on any invalid entry, so each such minute makes its 15M / 1H / 4H bucket invalid and resets
the structure state; natural gas's 1H and 4H labels are mostly `unknown` (e.g. in the window around 2026-06-10: 1H 304
of 494, 4H 74 of 112), so Stage A bias rarely votes. Options: (a) treat an isolated missing open-market minute between
two present ones as a no-trade minute — a flat candle at the previous close with volume 0, flagged synthetic, as a
profile-level data rule (gold unaffected); (b) keep the rule as is.

**D-NG6 decided (owner, 2026-10-20): (a).** `Profile.no_trade_fill = 1` (gold 0) and `instrument/pipeline.fill_no_trade`:
a missing open-market minute with present open-market minutes immediately before and after it is filled flat at the
previous close, volume 0. Replay fills the cache once at viewer start (94 minutes); Live fills the merged minutes, and
in the zone-0.1 arrival stream a filled minute is known only when the minute after it arrives (causal). Filled minutes
are marked `"syn": 1` on the day's 1M bars, counted on the page's dataset line and in the gate report. Effect over the
whole history (regime-0.3 `unknown` share, without → with): 1H 28.4% → 4.8%, 30M 22.3% → 2.8%, 15M 13.5% → 1.7%,
5M 6.2% → 0.3%; around 2026-06-10, 15M 712 → 0 and 1H 304 → 0 of the window's rows.

**Open (D-NG7): 4H stays ~37% `unknown`** (gold 2.1%). Not missing open-market minutes (10 remain, all 2-minute runs or
the first minutes of the data): `data/aggregate.py` builds a bucket only when every one of its 1M minutes exists,
closed-window minutes included (mixed buckets); gold prints through its daily break, natural gas has ~76% of the
break's minutes, so most 20:00 UTC 4H buckets (which contain the 21:00-22:00 break) are invalid and reset the 4H
structure (21 resets, May-July). Options: extend the fill to missing minutes inside a closed window that lies within
a mixed bucket (flat at the previous close, volume 0, synthetic), or leave 4H as is.

**D-NG7 decided (owner, 2026-10-20): extend the fill.** `Profile.closed_fill = True` (gold False): after the isolated
minutes, a missing closed-window minute inside a mixed bucket of the largest aggregated timeframe (4H; every smaller
mixed bucket lies inside one, and 1H / 30M / 15M / 5M buckets never straddle the hour-aligned break) is filled flat at
the previous close, volume 0, synthetic, when a present minute exists before and after it (causal; in Live it is known
when the next present minute arrives). Wholly closed buckets (the weekend body) are not filled. One fill at 1M serves
every timeframe, since all of them aggregate from the same 1M minutes. History: 122 filled minutes (94 open-market,
28 closed-window); 4H `unknown` 35.1% → 17.4%. Every remaining invalid 4H session bucket is one of the three 2-minute
open-market runs (19 Jun, 1 Jul, 20 Jul) or the data's edges; each such reset costs ~40 4H rows of re-warm-up.
Measured, not adopted: `no_trade_fill = 2` gives 4H 3.5% (only the start's warm-up), 1H 1.8%, 15M 0.5% — an owner
decision (D-NG8).

**D-NG8 decided (owner, 2026-10-20): fill runs of up to 2 minutes.** `natgas.no_trade_fill = 2` (same conditions:
every minute open-market, present open-market minutes on both sides; runs of 3+ stay missing). History: 128 filled
minutes (100 open-market, 28 closed-window); `unknown` 4H 3.5% (the start's warm-up only; gold 2.1%), 1H 1.8%,
30M 1.5%, 15M 0.5%, 5M 0.1%.
