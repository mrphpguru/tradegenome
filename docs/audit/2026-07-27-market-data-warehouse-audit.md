# CTO Review — Market Data Warehouse Audit

> **Date:** 2026-07-27 · **Scope:** the entire Market Data Platform, reviewed against the eight
> products TradeGenome intends to ship. **Product and data-architecture audit only — no code, no UI.**
>
> **Method:** every claim below was verified against the **production database** (`157.90.244.59`,
> read-only counts) and the local replica, not against documentation. Where the verified state
> contradicts a governing document, the document is named and the contradiction is stated.
>
> **Read against:** `docs/api-work/MARKET_DATA_POLICY.md` (governing),
> `docs/api-work/PRODUCT_DATA_READINESS_AUDIT.md`, `docs/api-work/02_CURRENT_STATE.md`,
> `docs/api-work/TECH_DEBT_REGISTER.md`, the `docs/MK-1_*` MSC stack,
> `docs/MB-1_MARKET_BREADTH_ENGINE.md`.

---

## 0 · Executive findings

Seven findings. Two of them invalidate current product plans.

### F1 — The historical candle warehouse does not exist. *(P0, blocking)*

Verified on production:

```
market_candles          73,541 rows total      2026-05-25 → 2026-07-27
NIFTY m1                 5,258 rows            2026-07-08 → 2026-07-27
NIFTY d1                    30 rows
NIFTY h1 / h4 / m15    70 / 30 / 255 rows      stops 2026-07-21
NIFTY m5                   450 rows            fossil, 2026-06-15 → 2026-06-22
```

**Fourteen trading days of 1-minute data across 8 instruments. Thirty daily bars for NIFTY.**

`02_CURRENT_STATE.md` records NIFTY m1 at **453,642 rows spanning 2021-06 → 2026-06**, hole-checked,
61/61 months full; BANKNIFTY at 449,446; CRUDEOIL/NATURALGAS d1 at ~1,200 bars each back to 2021.
**None of that is in the system of record.** It exists in no environment I can reach — prod holds
73k rows total, and the local replica's `market_candles.id` runs `1 … 73,274`, i.e. the table was
recreated from zero and topped up from prod.

`PRODUCT_DATA_READINESS_AUDIT.md` rates **Strategy Factory 🟢, Strategy Lab 🟢 (index/daily),
Forward Testing 🟢, MFE/MAE 🟢, Replay 🟡** — every one of those verdicts rests on the 5-year store.
**All five verdicts are void.** With 14 sessions and 30 daily bars there is no backtest, no verdict,
no ledger, no forward comparison, and no meaningful excursion analysis.

> This is the single most important finding in the audit. Everything else is repairable in weeks;
> this one determines whether Strategy Lab and Strategy Factory are quarters away or months away,
> and it hinges on a sourcing decision (D4) that is still open.

### F2 — The warehouse runs on two different timebases, and the dev replica corrupts one of them. *(P0, blocking)*

For the *same* trading day (2026-07-24), production holds:

| Store | Column | Type | Session range stored |
|---|---|---|---|
| `option_chain_captures` | `captured_at` | `DATETIME` | `03:45 → 10:00` (**UTC**) |
| `market_candles` | `ts` | `TIMESTAMP` | `09:15 → 15:30` (**IST wall-clock**) |

The true NSE session is 09:15–15:30 IST. Chains are stored in UTC; candles are stored in IST.
**A candle and an option-chain capture describing the same minute are 5 hours 30 minutes apart in
the database.** There is no join key, in either direction, that is correct today.

Compounding it: `ts` is a `TIMESTAMP` (MySQL converts it on read/write by session time zone) while
`captured_at` is a `DATETIME` (copied verbatim). Both servers run `@@time_zone = SYSTEM`. So
`db:pull` **shifts candles +5:30 on arrival and leaves chains alone**:

```
prod   NIFTY m1 2026-07-24   09:15 → 15:30
local  NIFTY m1 2026-07-24   14:37 → 20:59
```

**The local development database does not reproduce production.** Every calibration, sweep,
validation, or "check the data" exercise run on a dev box against candles has been run on
timestamps that are wrong by 5.5 hours. The Primitive Layer v2 band-calibration sweep and the
archetype validation corpus both need re-examination under this finding.

Downstream, silently wrong today: execution stamping (`entry_capture_id` ↔ candle), MFE/MAE
windows, Replay chart alignment, structure-fact ↔ chain overlay, and any "what did the chain look
like when price did X" question — the core MSC moat claim.

### F3 — The canonical identity and governance plane is migrated but completely empty. *(P0)*

Every table of the control plane holds **zero rows**:

```
instruments · underlyings · exchanges · exchange_segments · providers
provider_instrument_map · trading_calendar · watch_set · sync_checkpoints
sync_runs · data_gaps · provider_health_checks · datasets(3, catalog only)
```

The platform actually runs on `instrument_master` — **393,488 raw broker scrip rows**, keyed by
`(source, exchange, token)`, with `smartapi` and `kotak` as parallel unreconciled universes.
`market_candles.instrument_id` is **100% NULL** (logged as TD-5). Consequences:

- **No canonical instrument id.** Joining a Kotak chain to a SmartAPI candle is a string match on
  `name`, per call site. The two masters disagree on symbology (`NIFTY26JULFUT` vs `NIFTY28JUL26FUT`).
- **No trading calendar.** Expected-bar counts, session boundaries, holidays and special sessions are
  inferred from hardcoded `MarketSession` windows. Nothing can compute "is this day supposed to have data".
- **No gap register, no sync audit, no provider health.** `market:gap-scan` / `gap-repair` /
  `provider-health` exist as commands and have never written a row.

The architecture for all of this is designed and migrated. It was never turned on.

### F4 — The option chain captures seven columns and discards the rest. *(P0/P1)*

`option_chain_strikes` stores exactly: `strike, ce_oi, ce_ltp, ce_volume, pe_oi, pe_ltp, pe_volume`.

Not stored, and **not recoverable after the fact** (options have no historical source anywhere —
policy P5): bid/ask, depth, vendor IV, greeks-at-capture, previous-day OI, per-strike OI change
baseline, spot.

`option_chain_captures` stores `future_ref` but **never the cash spot**. So:

- Cash-future **basis is unrecoverable** for every capture taken so far.
- PCR, max-pain, walls and `spotPos` are all computed against the **future**, not spot — a 44–254
  point offset on NIFTY today (verified: spot 23,995.95 vs JUL 24,040 / AUG 24,118 / SEP 24,250).
  Every band-relative primitive in Primitive Layer v2 inherits that offset.
- Meanwhile Kotak's `/quotes` endpoint already returns `market_depth` and `circuit_limits`
  (`sidecar/neo_client.py`), and `MarketQuote` **drops both fields at the DTO boundary**.

Greeks/IV are derive-on-read Black-76 from captured LTP (`config/marketdata.php`). That is defensible
for ATM, but wing LTPs are stale and illiquid, so derived IV degrades exactly where the structure
signal lives — and because nothing is stored, a re-tuned model silently rewrites history.

### F5 — Certification is stale, under-reports, and is never repaired. *(P0)*

`capture_completeness_daily` reports NIFTY at **avg score 0.081, healthy on 1 of 27 days**, with
`actual_slots = 0` on 2026-07-08 and 2026-07-09. Those two days actually hold **189 and 185** capture
slots. The table has **no rows after 2026-07-24**, and it covers days from 2026-05-27 when captures
only begin 2026-06-12.

The certifier is the mechanism the whole MSC program uses to decide whether Gate 0 is passed. It is
wrong in both directions and nothing repairs it.

### F6 — Gate 0 (capture continuity) has probably been passed for two weeks, and nobody knows. *(positive finding)*

Actual NIFTY option-chain capture, by day, front-expiry, Kotak:

```
2026-07-13   336 slots    09:15 → 15:30 IST
2026-07-14   350          full session
2026-07-15   362          full session
…
2026-07-27   371 slots    09:15 → 15:30 IST      (375 minutes in the session)
```

That is **~11 consecutive dense sessions at ≥ 89% minute coverage**, across 9 NIFTY expiries,
82k captures and **15.0 million strike rows** in total. `CLAUDE.md` and
`MK-1_PHASE1_READINESS_REVIEW.md` still describe the corpus as "only one dense intraday session
(2026-06-12, 2 instruments)". **That is a month out of date.** The capture pipeline is the healthiest
part of this platform; the certifier that reports on it is the broken part.

The correct reading: **MSC is no longer blocked on capture continuity. It is blocked on F2 (timebase)
and F4 (missing spot / OI baseline), which is a different and smaller problem.**

### F7 — Derived series have no precedence rule, and derivation coverage doesn't match the product contract. *(P1)*

- **Multi-source collision.** GOLD and SILVER m1 exist from **both** `kotak_capture_derived` (1,411 /
  1,019 rows) and `smartapi_historical` (9,449 / 9,844). They don't currently overlap on `ts`, so the
  last-writer-wins `CandleWriter` has not yet corrupted anything — but TD-8's justification ("candles
  are single-source") is **already false**, and the first overlapping minute wins silently.
- **Derivation coverage gap.** The market page offers `1d/4h/1h/15m/5m/1m`. `structure_facts` exist
  only for `m15/h1/h4/d1`, **only for NIFTY**, last derived **2026-07-21**. `m5` was never aggregated
  (the June fossil is `nse_fo`, the page reads `nse_idx`); `m1` is aggregated but not derived.
  Selecting 5M or 1M yields a card of nulls with `hasData: true` — the surface asserts data it lacks.
- **Two sources on one screen.** The chart pulls candles **live from SmartAPI**; the structure
  overlay reads the **warehouse** (shifted, per F2). Chart and overlay cannot agree by construction.

---

## 1 · Current Market Data Architecture (as built, verified)

### 1.1 Acquisition

| Path | Provider | Writes | Cadence | Status |
|---|---|---|---|---|
| Option-chain capture | **Kotak Neo** (sidecar) → SmartAPI failover | `option_chain_captures` + `_strikes` | every 1 min, per session | ✅ healthy, dense since 2026-07-13 |
| Live candles | SmartAPI historical (`candles:sync-live`) | `market_candles` (m1) | intraday | ⚠️ 14 days deep |
| Historical backfill | SmartAPI `getCandleData` | `market_candles` | on demand | ❌ never completed / lost |
| Higher timeframes | `structure:aggregate` (m1 rollup) | `market_candles` | manual | ⚠️ NIFTY only, stale |
| EOD OI | Bhavcopy (NSE/BSE UDiFF) | `option_chain_captures` (`source=bhavcopy`) | daily | ⚠️ 20 rows/instrument; MCX bot-blocked (TD-10) |
| Live quotes | Kotak `/quotes`, SmartAPI | **nothing — ephemeral** | on read | ⚠️ depth discarded |
| Chart read path | SmartAPI, **live, bypassing the warehouse** | — | per render | ❌ architectural inconsistency |

### 1.2 Storage (the fact plane, as it exists)

| Table | Rows (prod) | Grain | Timebase | Notes |
|---|---|---|---|---|
| `option_chain_strikes` | **15,059,224** | capture × strike | — | 7 columns; no bid/ask/IV/greeks/ΔOI |
| `option_chain_captures` | **82,257** | instrument × expiry × minute | **UTC** | `future_ref` only, **no spot** |
| `option_chain_pattern_occurrences` | 366,590 | derived | — | detected patterns |
| `option_structure_facts` | 91,664 | derived | — | versioned, well-modelled |
| `market_candles` | **73,541** | instrument × granularity × ts | **IST** | m1 only; `instrument_id` 100% NULL |
| `capture_completeness_daily` | 205 | instrument × day | — | stale + wrong (F5) |
| `structure_facts` | 310 | symbol × tf | — | NIFTY only, 4 timeframes, stale |
| `instrument_master` | **393,488** | provider scrip row | — | the *de facto* identity plane |

### 1.3 The plane that is missing entirely

Identity (`instruments`, `underlyings`, `exchanges`, `exchange_segments`), provider mapping
(`providers`, `provider_instrument_map`), calendar (`trading_calendar`), acquisition governance
(`watch_set`, `sync_checkpoints`, `sync_runs`, `data_gaps`, `provider_health_checks`) — **all zero rows.**

### 1.4 Architectural assessment

The **design** is sound and, in places, excellent: the five data levels in `MARKET_DATA_POLICY.md`,
the research-vs-execution series split (§9), the versioned fact model in `option_structure_facts`
(`primitives_version` / `band_config_version` / `schema_version`), and the derive-on-read discipline
are all the right calls and should be preserved verbatim.

The **implementation** is a single working pipeline (option-chain capture) surrounded by a designed
platform that was never populated, and a candle store that has lost its history. The gap between
`MARKET_DATA_POLICY.md` and the database is the real technical debt — larger than everything in
`TECH_DEBT_REGISTER.md` combined, and not currently recorded there.

---

## 2 · Missing Market Facts

Grouped by layer. **Priority:** P0 = a named product cannot ship without it · P1 = product ships
degraded or unprovable · P2 = strategic, schedulable.

Legend for *Repair*: how a missing/wrong value gets corrected. For *Certification*: how the system
proves the value is right. "**None**" means exactly that today.

### 2.1 Identity & governance layer

| # | Fact | Why required | Source | Storage today | Frequency | Retention | Repair | Certification | P |
|---|---|---|---|---|---|---|---|---|---|
| **MF-01** | **Canonical instrument identity** (one id per tradeable thing) | Every product joins on it. Without it Kotak chains and SmartAPI candles cannot be reconciled — MSC's "structure × execution × outcome" moat is a string match | derived from `instrument_master` (both providers) | ❌ `instruments` = 0 rows | on scrip-master import (daily) | permanent | re-derive from masters; `first_seen`/`last_seen` audit | uniqueness on `canonical_key`; both providers map to one id | **P0** |
| **MF-02** | **Provider→instrument map** (token per provider) | Failover between Kotak and SmartAPI, and provenance of every row | scrip masters | ❌ `provider_instrument_map` = 0 | daily | permanent | re-verify tokens on import; `last_verified_at` | token resolves to a live quote | **P0** |
| **MF-03** | **Trading calendar** (sessions, holidays, muhurat, special) | Expected-bar counts, gap detection, completeness scoring, "is today a trading day" — all currently guessed from hardcoded windows | exchange circulars / NSE+MCX calendars / bhavcopy presence | ❌ `trading_calendar` = 0 | annual + amendments | permanent | reconcile against observed bhavcopy days | observed-vs-expected session count | **P0** |
| **MF-04** | **Sync audit** (`sync_runs`, `sync_checkpoints`) | "What did we fetch, when, from where, and where do we resume" — a backfill cannot be resumed or trusted without it | pipeline self-report | ❌ 0 rows | per run | 2y operational | n/a (is the audit) | run-count vs schedule | **P0** |
| **MF-05** | **Gap register** (`data_gaps`) | The list of what is missing. Today no system knows what it lacks | derived: calendar × watch set × observed bars | ❌ 0 rows | per scan (daily) | until resolved + 1y | `market:gap-repair` (built, unused) | closed gaps re-verified against expected bars | **P0** |
| **MF-06** | **Data certification / grade** per (instrument, tf, day) | The gate that lets a product say "this backtest ran on certified data". Today's certifier is wrong in both directions (F5) | derived | ⚠️ `capture_completeness_daily` — stale, under-reports, no rows after 2026-07-24 | nightly | permanent | must be **recomputable** for any past day | independent EOD source (bhavcopy) cross-check | **P0** |
| **MF-07** | **Provider health / failover telemetry** | Kotak is the primary and single-session (TD-12); Fyers 403s from the prod IP. Failover today is untelemetered | pipeline self-report | ❌ `provider_health_checks` = 0 | per run | 1y | n/a | alert on consecutive failures | **P1** |
| **MF-08** | **Revision & lifecycle provenance** (`capture_method`, `revision`, `lifecycle_state`) | Distinguishes a live-captured bar from a repaired one from a derived one. Required before any multi-source merge (TD-3, TD-8) | writer | ❌ (TD-3, deferred) | per write | permanent | supersede-in-place with revision bump | grade never decreases silently | **P1** |

### 2.2 Price-series layer

| # | Fact | Why required | Source | Storage today | Frequency | Retention | Repair | Certification | P |
|---|---|---|---|---|---|---|---|---|---|
| **MF-09** | **Deep historical OHLCV** — 5y d1 + 3–5y m1, index spot + commodity continuous | **Strategy Lab, Strategy Factory, Replay, AI Coach, MFE/MAE all require it.** 14 sessions and 30 daily bars support none of them (F1) | SmartAPI historical (index ~5y; commodity m1 partial ~47%) → **vendor (D4)** for the rest | ⚠️ `market_candles`, 14 days | one-time backfill + daily top-up | **permanent, append-only** (policy §8) | `gap-scan` → `gap-repair`; interior holes need a full pass | monthly bar-count vs calendar; EOD close vs bhavcopy | **P0** |
| **MF-10** | **Unambiguous candle timebase** (UTC-normalised, tz-explicit) | F2. Without it no candle can be joined to a chain, an execution, or a structure fact | — (a modelling defect, not a sourcing one) | ❌ `ts` = tz-converting `TIMESTAMP` holding IST | — | permanent | one-time normalisation migration | round-trip prod→dev equality test | **P0** |
| **MF-11** | **Official EOD settlement close** | The independent source that certifies the candle store. Currently the store certifies itself | Bhavcopy NSE/BSE (✅), MCX (❌ bot-blocked, TD-10) | ⚠️ chains only, never candles (policy P7) | daily | permanent | re-download by date | *is* the certification source | **P1** |
| **MF-12** | **Per-expiry futures candles** (prospective) | Execution-accurate backtest, rollover/basis analysis, MFE/MAE on real futures trades (policy §9 "execution series") | SmartAPI forward-only — **expired tokens vanish, cannot be backfilled** (policy P4) | ❌ none | daily, per listed contract | permanent | none retroactively — **prospective-only** | contract count vs scrip master | **P1** |
| **MF-13** | **Continuous front-month series + explicit roll rule** | The canonical commodity research series (policy P2). Today's continuous data is mislabeled — 2023→2026 crude bars all stamped `contract_expiry=2026-07-20` (`02_CURRENT_STATE.md` §3, still unfixed) | derived from MF-12 | ⚠️ mislabeled | derived | permanent, **re-derivable** | re-derive on roll-rule change | stitch points continuous within tick tolerance | **P1** |
| **MF-14** | **Corporate actions / adjustment factors** | Splits, bonuses, dividends. Silently corrupts every equity backtest. Not yet biting because only indices + commodities are onboarded — becomes P0 the day single-stock F&O goes live (already configured: RELIANCE, TCS, HDFCBANK, ICICIBANK, ADANIENT) | exchange corporate-action feed / vendor | ❌ none (`instruments.adjustment` column exists, empty) | as announced | permanent | re-adjust series from raw + factor table | adjusted vs unadjusted close reconciliation | **P2** → P0 on equity onboarding |

### 2.3 Option-structure layer

| # | Fact | Why required | Source | Storage today | Frequency | Retention | Repair | Certification | P |
|---|---|---|---|---|---|---|---|---|---|
| **MF-15** | **Cash spot stamped on every capture** | Every band-relative primitive (`spotPos`, walls, concentration, max-pain distance) is currently measured against `future_ref`, off by the basis — 44 to 254 pts on NIFTY today. **Not recoverable retroactively.** Directly corrupts Primitive Layer v2 and the archetype calibration | Kotak/SmartAPI index quote at capture instant | ❌ only `future_ref` | per capture (1 min) | permanent | **none retroactively** — every capture to date is permanently basis-contaminated | spot vs index d1 close at EOD | **P0** |
| **MF-16** | **Per-strike previous-day OI baseline** | `θ_defend` / `θ_cover` are *relative* ΔOI thresholds. Today ΔOI is diffed between consecutive captures, so any capture gap silently produces a false defend/cover event | Bhavcopy EOD OI (✅ available) or first-capture-of-day | ❌ none (`option_chain_daily_baselines` = 223 rows, capture-level only, not per strike) | daily | permanent | re-derivable from bhavcopy for past days ✅ | sum(strike OI) vs bhavcopy total | **P0** |
| **MF-17** | **Per-strike bid/ask + depth** | Distinguishes a real wall from an untradeable print. Wing LTPs are stale, so derived IV and wall strength are least reliable exactly where the signal is. Also the only honest basis for Option Structure Engine spread/slippage estimates | **Kotak `/quotes` already returns `market_depth`** — dropped at the `MarketQuote` DTO | ❌ none | per capture | fine-grained N days → roll up | **none retroactively** | quoted spread vs traded LTP | **P1** |
| **MF-18** | **Vendor IV + greeks snapshot at capture** | Greeks are derive-on-read Black-76 (correct default), but nothing pins *what was believed at the time*. A re-tuned rate silently rewrites history, and there is no vendor IV to cross-check the model | Kotak/SmartAPI chain payload | ❌ derive-on-read only | per capture | permanent (small) | recompute from stored LTP ✅ | derived IV vs vendor IV | **P1** |
| **MF-19** | **Futures OI + rollover series** (per-expiry OI) | Rollover %, long/short buildup, and the "is this expiry still the active one" question — a core Morning Brief and MSC input | SmartAPI/Kotak quotes; bhavcopy EOD | ⚠️ `option_chain_captures.future_ref`/`future_oi` (front only) | daily + intraday | permanent | bhavcopy backfill ✅ | OI sum vs bhavcopy | **P1** |
| **MF-20** | **Strike-level capture completeness** | Completeness is scored per *capture*, not per *leg*. A capture marked `ok` with 476 legs and one marked `ok` with 200 are indistinguishable. 1,103 captures are `partial` and nothing records *which strikes* were missed | derived | ⚠️ capture-level only | per capture | permanent | re-quote missed legs within session only | expected strike grid vs observed | **P1** |
| **MF-21** | **Historical option chains** (pre-2026-06-12) | MSC calibration, archetype base rates, and any option-strategy backtest. Currently the corpus is **6 weeks old** — enough to validate a classifier, not enough to establish base rates across regimes | **No source exists** (policy P5). Vendor-only (D4) | ❌ none | — | permanent | none | — | **P2** (vendor-gated) |

### 2.4 Market-context layer

| # | Fact | Why required | Source | Storage today | Frequency | Retention | Repair | Certification | P |
|---|---|---|---|---|---|---|---|---|---|
| **MF-22** | **India VIX series** | Beat #1 (Day) asks "what kind of day am I walking into" — volatility regime is the primary answer. Also MSC regime classification, Morning Brief, and option-strategy selection. **No VIX data exists anywhere in the platform** | SmartAPI/Kotak index quote (INDIA VIX is a quotable index) | ❌ none | m1 + d1 | permanent | standard candle repair | vs NSE published close | **P0** |
| **MF-23** | **Advance/decline breadth history** | `IndexBreadthService` computes breadth **live and discards it**. Beat #1 and Morning Brief need "today vs the last 20 sessions" — impossible without history | Kotak batch quotes over a versioned constituent file | ❌ **ephemeral, never stored** | per session snapshot (≥ EOD, ideally 5-min) | permanent | recomputable only if constituent quotes are stored | quoted count vs constituent count (already tracked) | **P0** |
| **MF-24** | **Index constituent membership, versioned** | Breadth is only comparable across time if membership changes are dated. Today it's a flat repo file with no effective dates | NSE rebalance circulars | ⚠️ static repo file | on rebalance | permanent, versioned | re-version on rebalance | constituent count vs index spec | **P1** |
| **MF-25** | **Sector / sub-index series** | "What deserves my attention" (Beat #2 Focus) is a *relative* question. Without sector series the Opportunity Board can only rank within a fixed watch set of 9 | SmartAPI index candles | ❌ none | m1 + d1 | permanent | standard candle repair | vs published close | **P1** |
| **MF-26** | **FII/DII flows** (cash + F&O participant-wise OI) | The single most-watched Indian positioning input; a Morning Brief without it reads as incomplete to any Indian trader | NSE participant-wise OI (EOD, free) | ❌ none | daily EOD | permanent | re-download by date | vs NSE published file | **P1** |
| **MF-27** | **Event calendar** (expiry, earnings, RBI, Fed, macro prints) | Context for Day/Focus, and a mandatory exclusion filter for backtests — a strategy validated across an unflagged event day is not validated | vendor / exchange / manual | ❌ none | as published | permanent | manual amendment | expiry dates vs scrip master ✅ | **P1** |
| **MF-28** | **Cross-market reference** (USDINR, DXY, Brent, COMEX gold) | Commodity and index context; correlation inputs for AI Coach | SmartAPI CDS (INR pairs) ✅; global = vendor (D4) | ❌ none | d1 + m1 | permanent | standard | vs published close | **P2** |

### 2.5 Microstructure / order-flow layer

> **The Order Flow Engine has no data of any kind today.** Not partial — zero. Every fact below is
> also **non-backfillable**: microstructure exists only at the moment it happens.

| # | Fact | Why required | Source | Storage today | Frequency | Retention | Repair | Certification | P |
|---|---|---|---|---|---|---|---|---|---|
| **MF-29** | **Best bid/ask + 5-level depth time series** | The minimum viable order-flow fact. Also the honest input for slippage and spread cost in Strategy Lab | **Kotak `/quotes` (`market_depth`) + NEO websocket (≤200 scrips)** — available now, discarded | ❌ none | 1s–1min snapshots | 30–90d fine, then aggregate | **none retroactively** | spread sanity vs tick size | **P1** |
| **MF-30** | **Trade prints with aggressor side** | Buy/sell imbalance, absorption, delta — the substance of order flow | NEO websocket | ❌ none | stream | **never raw to MySQL** (policy §8) → aggregate to 1-min | none | volume reconciliation vs candle volume | **P1** |
| **MF-31** | **Cumulative volume delta / footprint aggregates** | The consumable order-flow product surface | derived from MF-30 | ❌ none | 1-min aggregate | permanent (small) | re-derive from MF-30 | delta sums to candle volume | **P2** |
| **MF-32** | **Circuit limits / band state** | Explains why a move stopped; prevents a backtest from filling outside the band | **Kotak `/quotes` (`circuit_limits`)** — available now, discarded | ❌ none | per session | permanent | re-fetch intraday only | vs exchange band file | **P2** |

### 2.6 Per-product blocking summary

| Product | Blocked by | Verdict |
|---|---|---|
| **Market Structure Coach** | MF-10 (timebase), MF-15 (spot), MF-16 (OI baseline) | 🟡 **Closer than documented.** Capture continuity (Gate 0) is **passed** (F6). Now blocked on three data-modelling facts, two of which are non-backfillable — **fix before more capture accrues** |
| **Strategy Lab** | MF-09, MF-01, MF-03, MF-06 | 🔴 **Hard-blocked.** 14 sessions. Contradicts the 🟢 in `PRODUCT_DATA_READINESS_AUDIT.md` |
| **Strategy Factory** | MF-09, MF-01 | 🔴 **Hard-blocked** for anything with a backtest preview; authoring-only is viable |
| **Replay** | MF-09, MF-10, MF-12 | 🔴 Chart context is 14 days deep and 5.5h misaligned |
| **AI Coach** | MF-09, MF-22, MF-26, MF-27 + the engine | 🔴 Data-blocked **and** engine-blocked. `PRODUCT_DATA_READINESS_AUDIT.md` calls it "data-ready" — not correct |
| **Option Structure Engine** | MF-15, MF-16, MF-17, MF-18 | 🟡 Ships descriptively today; unprovable and basis-contaminated |
| **Morning Brief** | MF-22, MF-23, MF-26, MF-27, MF-19 | 🔴 The four facts an Indian trader expects first (VIX, breadth, FII/DII, events) are all absent |
| **Order Flow Engine** | MF-29 … MF-32 | 🔴 **Zero data.** Cheapest to unblock — the source is already connected and the fields are dropped at a DTO |

---

## 3 · Recommended Canonical Data Warehouse

Four planes. The rule that makes it canonical: **a fact enters through exactly one writer, carries
its provenance and grade, and is joined by canonical id and UTC instant — never by string and
never by local wall-clock.**

### 3.1 Identity plane — *what a thing is*

`exchanges` → `exchange_segments` → `underlyings` → `instruments` → `provider_instrument_map`
plus `trading_calendar`.

- `instruments.canonical_key` is the **only** join key any product uses.
- `instrument_master` is **demoted to a provider staging table** — the raw scrip import, never read
  by a product.
- Every fact row carries `instrument_id` **NOT NULL** (closes TD-5).

### 3.2 Fact plane — *what happened* (immutable, append-only)

| Store | Grain | Timebase | Retention |
|---|---|---|---|
| `candles` | instrument × granularity × **instant** | **UTC, `DATETIME(0)`, IST derived on read** | permanent (policy §8) |
| `chain_captures` | instrument × expiry × instant | **UTC** | permanent |
| `chain_strikes` | capture × strike | — | fine N days → roll up |
| `quote_snapshots` | instrument × instant (**bid/ask/depth/circuit**) | **UTC** | 90d fine → aggregate |
| `flow_minute` | instrument × minute (delta, aggressor split) | **UTC** | permanent (small) |
| `context_series` | series × instant (VIX, breadth, sector, FII/DII) | **UTC** | permanent |
| `reference_events` | date × event | — | permanent |

**Non-negotiable schema rules:**

1. **One timebase.** Every instant column is UTC in a **`DATETIME`**, never a `TIMESTAMP`
   (a `TIMESTAMP` re-interprets itself per session tz — that is the mechanism of F2). IST is a
   presentation concern, derived on read.
2. **Spot is a first-class column on every chain capture**, alongside `future_ref` and `basis`.
   This is the one change that must land before another day of capture accrues.
3. **Every fact row carries** `instrument_id`, `provider`, `capture_method`, `revision`, `grade`
   (closes TD-3 / TD-8 and makes multi-source merge safe).
4. **1-minute is the SSOT.** Higher timeframes are *derived*, live in a clearly-marked derived
   store, and are always re-derivable. Never hand-maintained (that is how NIFTY m15 came to stop on
   2026-07-21 while m1 ran on).

### 3.3 Derived plane — *what it means* (versioned, reproducible, disposable)

`structure_facts`, `option_structure_facts`, primitives, archetypes, completeness scores.

`option_structure_facts` is **already the model to copy** — it carries `primitives_version`,
`band_config_version`, `schema_version`, `detector`, `derivation_run_id`. Every derived store should
look like it. Rule: **any derived row must be reconstructible from the fact plane + a version stamp.**
Derived data is never a source of truth and may be dropped and rebuilt at any time.

### 3.4 Governance plane — *do we trust it*

`watch_set` (what we collect) · `sync_runs` + `sync_checkpoints` (what we fetched, where to resume) ·
`data_gaps` (what we're missing) · `provider_health_checks` (who is failing) ·
`certification` (grade per instrument × granularity × day).

**Certification contract** — the piece that is missing today and matters most:

- **Recomputable for any past day** from the fact plane (today's completeness table cannot be, which
  is why F5's `actual=0` rows are permanent lies).
- **Independent** — validated against a source that isn't the pipeline being certified (bhavcopy EOD
  close/OI for NSE/BSE; MCX leans on live cross-provider agreement per TD-10).
- **Blocking** — a product may refuse uncertified data. Strategy Lab should be *able* to say
  "this window is grade B, verdict withheld", and MSC already has the right instinct with its
  calibrate-before-surface gate.

### 3.5 Read contract

One door per plane: `MarketDataRepository` (candles) · option-chain read surface (chains) ·
context read surface (VIX/breadth/flows). **No product touches a provider, and no product touches
`instrument_master`.** The market chart's current live-SmartAPI read path (F7) is the standing
violation and should be routed through the warehouse.

---

## 4 · Migration plan

Sequenced by **irreversibility first**, not by effort. Facts that can never be recovered come before
facts that can be backfilled at any time.

### Phase 0 — Stop the bleeding *(days · non-backfillable · do first)*

Every day this waits, another session of permanently basis-contaminated captures accrues.

1. **Stamp spot on every capture** (MF-15). One column, one quote call already in the capture loop.
2. **Persist the per-strike OI baseline** (MF-16) — and **backfill history from bhavcopy**, which
   *is* available for NSE/BSE.
3. **Persist bid/ask + depth + circuit limits** (MF-17, MF-29, MF-32) — the sidecar already returns
   them; they are dropped at the `MarketQuote` DTO. This is the cheapest high-value change in the audit.
4. **Snapshot breadth and VIX to storage** (MF-22, MF-23) — breadth is computed live and thrown away today.

> Phase 0 does not fix anything. It stops making the problem permanently worse.

### Phase 1 — Fix the timebase *(1–2 weeks · blocks all cross-store analysis)*

5. Freeze the writer contract: **all instants UTC, `DATETIME`, never `TIMESTAMP`.**
6. Normalise `market_candles.ts` in place; record the shift per source in provenance.
7. Fix `db:pull` so the replica is byte-identical to prod (add a round-trip equality test — the
   absence of that test is why F2 survived).
8. **Re-examine every conclusion drawn from local candle data** — specifically the Primitive Layer v2
   band-calibration sweep and the archetype validation corpus.

### Phase 2 — Stand up the identity + governance planes *(2–3 weeks · unblocks everything downstream)*

9. Populate `exchanges` / `exchange_segments` / `underlyings` / `instruments` /
   `provider_instrument_map` from both scrip masters; reconcile Kotak ↔ SmartAPI symbology.
10. Backfill `instrument_id` on all fact tables; make it NOT NULL; tighten the candle key to
    `(instrument_id, granularity, ts)` — **closes TD-5**.
11. Load `trading_calendar` (NSE/BSE/MCX, ≥ 5 years back, to match the MF-09 target).
12. Turn on `watch_set` → `sync_runs` → `data_gaps` → `provider_health_checks`. They are built.
13. **Rewrite certification** to the §3.4 contract; recompute every past day (this alone corrects
    F5 and will likely show Gate 0 passed since 2026-07-13).

### Phase 3 — Rebuild the history *(the long pole · gated on a sourcing decision)*

14. **Resolve D4 — the vendor decision.** This is now the critical path for Strategy Lab, Strategy
    Factory, AI Coach and Replay, and it has been open since 2026-06-29. It should be escalated to a
    dated decision, not left as an open question.
15. Backfill what SmartAPI can still give: index m1 + d1 (~5y), commodity continuous d1 (~5y),
    commodity m1 (~47%, accept the ceiling).
16. Run `gap-scan` → `gap-repair` to completion; certify every day against bhavcopy.
17. Fix continuous-series labelling (MF-13) and start prospective per-expiry capture (MF-12) —
    prospective-only, so **starting late costs history permanently**.

### Phase 4 — Context and flow *(product-facing · unblocks Morning Brief and Order Flow)*

18. VIX, sector indices, FII/DII, event calendar (MF-22, MF-25, MF-26, MF-27) → `context_series` /
    `reference_events`.
19. Order-flow aggregation: NEO websocket → `flow_minute` (MF-30, MF-31). Aggregate on write;
    never persist the raw firehose (policy §8).
20. Route the market chart through the warehouse, retiring the live-SmartAPI read path (F7).

### Sequencing rationale

Phases 0 and 1 are **prerequisites for MSC**, which F6 shows is otherwise ready — that makes MSC the
**fastest product to unblock**, contradicting its current 🔴 "data-blocked" status. Phase 3 is the
long pole for everything else and is gated on a decision, not on engineering. Phase 2 can run in
parallel with Phase 3 and should, because certification is what makes the Phase 3 backfill provable.

### What this audit changes in existing docs

| Document | Change required |
|---|---|
| `api-work/PRODUCT_DATA_READINESS_AUDIT.md` | Strategy Factory / Strategy Lab / Forward / MFE-MAE / Replay 🟢 → 🔴 (F1). AI Coach "data-ready" → data-blocked. MSC 🔴 → 🟡 (F6) |
| `api-work/02_CURRENT_STATE.md` | Coverage table (453k NIFTY m1) does not match production — correct it and record what happened to the history |
| `CLAUDE.md`, `MK-1_PHASE1_READINESS_REVIEW.md` | "Only one dense session (2026-06-12)" is a month stale — ~11 dense sessions as of 2026-07-27 |
| `api-work/TECH_DEBT_REGISTER.md` | Add: TD-13 timebase collision (F2) · TD-14 identity plane unpopulated (F3) · TD-15 candle history absent (F1) · TD-16 certification incorrect (F5). TD-8's premise ("single-source") is already false |
| `api-work/MARKET_DATA_POLICY.md` | Sound; extend §1 with a **Context** level (VIX/breadth/flows) and a **Microstructure** level (depth/flow), both currently unmodelled |

---

## 5 · The three decisions this audit asks for

1. **D4 (vendor) — set a decision date.** It is the critical path for four of the eight products and
   has been open a month. Everything in Phase 3 waits on it.
2. **Phase 0 authorisation now.** Spot, OI baseline, depth and breadth are non-backfillable. Each day
   of delay is a permanent hole, and the work is small — one column, one DTO, one snapshot writer.
3. **What happened to the candle history.** Before rebuilding it, establish whether 453k rows were
   lost, or were never on production. The answer determines whether Phase 3 is a backfill or a
   recovery — and whether a safeguard is needed to stop it happening again.

---

### Appendix — verification queries

Every quantitative claim is reproducible:

```sql
-- F1: candle depth (run on prod)
SELECT instrument, granularity, COUNT(*), MIN(ts), MAX(ts)
FROM market_candles GROUP BY instrument, granularity;

-- F2: timebase collision, same trading day
SELECT MIN(ts), MAX(ts) FROM market_candles
 WHERE instrument='NIFTY' AND granularity='m1' AND DATE(ts)='2026-07-24';
SELECT MIN(captured_at), MAX(captured_at) FROM option_chain_captures
 WHERE underlying='NIFTY' AND source='kotak' AND DATE(captured_at)='2026-07-24';
SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.columns
 WHERE table_name IN ('market_candles','option_chain_captures')
   AND COLUMN_NAME IN ('ts','captured_at');

-- F3: empty control plane
SELECT (SELECT COUNT(*) FROM instruments)            AS instruments,
       (SELECT COUNT(*) FROM trading_calendar)       AS calendar,
       (SELECT COUNT(*) FROM watch_set)              AS watch_set,
       (SELECT COUNT(*) FROM data_gaps)              AS gaps,
       (SELECT COUNT(*) FROM sync_runs)              AS sync_runs,
       (SELECT COUNT(*) FROM provider_health_checks) AS health;

-- F5 vs F6: certifier says 0, warehouse says 189
SELECT trade_date, expected_slots, actual_slots, score, healthy
FROM capture_completeness_daily WHERE underlying='NIFTY' ORDER BY trade_date DESC;
SELECT DATE(captured_at), COUNT(DISTINCT captured_at)
FROM option_chain_captures WHERE underlying='NIFTY' AND source='kotak'
GROUP BY 1 ORDER BY 1;
```
