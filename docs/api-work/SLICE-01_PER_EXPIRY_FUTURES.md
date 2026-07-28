# Slice 01 — Per-Expiry Futures Capture

> **Date:** 2026-07-28 · **Status:** scoped, not started · **Size:** ~1 week focused
> **Implements:** `MARKET_DOMAIN_MODEL.md` + `MARKET_DOMAIN_SCHEMA.md`, first vertical slice
>
> The first slice of the new domain model. Chosen because it is simultaneously **the only
> irreversible data loss still running** and **the only capture area with zero legacy** — so it can
> be built native to the model with no migration and no risk to anything that currently works.

---

## 1 · Why this slice

### It is urgent for a reason that does not apply to anything else

`market_candles` contains **zero futures rows** for any of the nine watch underlyings — every row is
`contract_expiry = ''` (spot/index). Meanwhile:

> Broker scrip masters drop expired contracts. Angel exposes no historical/expired-contract endpoint
> (`MARKET_DATA_POLICY.md` P4, confirmed 2026-06-28). **Per-expiry futures history is
> prospective-only.** Every session not captured is permanently unrecoverable.

This is now the *only* clock running. Spot turned out to be recoverable from the m1 index series
(91% of captures, 100% of the dense period). Futures are not recoverable at all.

### It is the ideal architectural first slice

| Property | Why it matters |
|---|---|
| **Zero legacy** | Nothing to migrate — the data does not exist. Built native, no compatibility layer |
| **Touches nothing that works** | New tables, new command, new schedule slot. Option-chain capture is not modified |
| **Exercises the full stack** | asset → product → instrument → provider map → facts → market service → read |
| **Small** | 34 contracts, ~13k rows/day. If the architecture is wrong, we find out cheaply |
| **Instruments already exist** | All 34 are already in `instrument_master`; only the watch set is missing |

---

## 2 · The data

Live contracts as of 2026-07-28 (verified against prod `instrument_master`, `source=smartapi`):

| Underlying | Live contracts | Front | Far |
|---|---|---|---|
| NIFTY · BANKNIFTY · FINNIFTY · MIDCPNIFTY | 3 each | 2026-07-28 | 2026-09-29 |
| SENSEX | 3 | 2026-07-30 | 2026-09-24 |
| CRUDEOIL | 5 | 2026-08-19 | 2026-12-18 |
| NATURALGAS | 6 | 2026-07-28 | 2026-12-28 |
| GOLD | 6 | 2026-08-05 | 2027-06-04 |
| SILVER | 5 | 2026-09-04 | 2027-07-05 |

**Collect the nearest 3 per underlying** = **27 instruments**. Beyond the third contract, liquidity is
negligible and the rows are noise. (Total listed is 34; the tail is deliberately excluded and the
policy can widen later.)

### Volume

27 instruments × 375 min ≈ **10k bar rows/day** + ~10k quote rows/day.
**~5M rows/year.** Trivially small — deliberately so for a first slice.

### One acquisition fact that shapes the design

`SmartApiMarketDataProvider::toCandles` — *"getCandleData carries no open interest, so openInterest
stays null."*

**Futures OI is not available from the candle API.** It must come from a quote poll. Since rollover,
long/short buildup and the audit's MF-19 all depend on futures OI, this slice needs **two fact
streams, not one**:

| Stream | Source | Carries |
|---|---|---|
| `instrument_bars` | SmartAPI `getCandleData` | OHLCV |
| `instrument_quotes` | SmartAPI quotes (FULL mode) | **OI**, bid/ask, depth, circuit band |

Both are already proven against SmartAPI in production — the option-chain capture verified FULL-mode
depth and circuit limits live on 2026-07-27.

---

## 3 · Scope

### In

- The minimal identity plane needed to describe 27 futures contracts
- `instrument_bars` and `instrument_quotes` tables (per `MARKET_DOMAIN_SCHEMA.md`)
- A bar-sync command and a quote-poll command, both driven by **collection policy**, not a hardcoded map
- The **first Market Service**: front/next/far month resolution
- Provider mapping for SmartAPI (Fyers registered as fallback)
- Tests + prod deployment + one full session of verification

### Out — explicitly

| Deferred | Why |
|---|---|
| Migrating `market_candles` | 14 days of thin data; rebuild later is cheaper than migrate now |
| Touching option-chain capture | Gate 0 was just passed. Do not risk continuity |
| Unpacking chains into per-instrument quotes | Deferred per the revised §7 storage decision |
| `trading_days` / holiday calendar | A holiday yields an empty run, which is harmless — not wrong data |
| Continuous front-month series | Needs the roll rule; comes after front-month resolution exists |
| Read models beyond front month | No consumer yet |
| Kotak as a source | No historical candles; single-session sidecar is already contended |
| Bonds, spreads, order flow | Known gaps, not this slice |

---

## 4 · Identity plane — the rows this slice creates

Under 100 rows total. This is the whole point: identity is cheap.

| Table | Rows | Content |
|---|---|---|
| `venues` | 3 | NSE, BSE, MCX |
| `session_schedules` | 3 | nse_fo, bse_fo, mcx_fo |
| `assets` | 9 | NIFTY50, BANKNIFTY, FINNIFTY, MIDCPNIFTY, SENSEX, CRUDEOIL, NATURALGAS, GOLD, SILVER |
| `products` | 9 | one futures product per underlying, carrying tick/lot/settlement/expiry rule |
| `product_capabilities` | ~45 | `tradeable, bars, quotes, book, depth, open_interest, settlement_price` |
| `instruments` | 27 | the dated contracts |
| `instrument_assets` | 27 | base role |
| `instrument_capabilities` | ~135 | resolved from product |
| `provider_instruments` | 27–54 | SmartAPI tokens (Kotak mapped for future use) |
| `collection_policies` | 18 | 9 products × {bars, quotes} |

**Populated from `instrument_master`, which stays exactly as it is** — demoted to provider staging,
per the model. No existing table is altered.

### Canonical keys

```
NSE:NIFTY:FUT:2026-07-28
MCX:CRUDEOIL:FUT:2026-08-19
```

---

## 5 · Acquisition

Two commands, both **driven by `collection_policies`** — not by a hardcoded instrument map.

This contrast is deliberate and is the point of the slice. Today `SyncLiveCandlesCommand` carries a
literal map (`'INDIAVIX' => ['NSE','99926017','nse_idx','']`). Adding an instrument means editing
code. Under the new model, adding an instrument is **a policy row**.

| Command | Cadence | Reads | Writes |
|---|---|---|---|
| `futures:sync-bars` | every 1 min, session-gated | policy → instruments → provider map | `instrument_bars` |
| `futures:poll-quotes` | every 1 min, session-gated | same | `instrument_quotes` |

**Both run in their own scheduler slot**, separate from `market:capture-chains`, with their own
mutex. Nothing shares a lock with the option-chain cycle.

Provider precedence comes from `collection_policies.provider_precedence` = `["smartapi","fyers"]`.
A provider that fails is skipped; all failing degrades to no row, never a wrong row.

---

## 6 · The first Market Service

`FrontMonthResolver` — the first member of the Market Services layer.

```
frontMonth(product, as_of)  → Instrument
nextMonth(product, as_of)   → Instrument
farMonth(product, as_of)    → Instrument
```

**It must honour the two layer invariants**, and this slice is where they get their first test:

> **MS-1 · Pure.** A deterministic function of (instruments + calendar + as_of). No I/O, no provider.
> **MS-2 · Explicit `as_of`. Never reads the clock.**

MS-2 is non-negotiable here. On 2026-07-27 the NIFTY front month is JUL; on 2026-07-29 it is AUG. A
resolver that calls `now()` internally is correct today and **silently wrong in every Replay and
every backtest** — returning plausible answers, never an error. This slice is the cheapest possible
place to establish that discipline, before ten services inherit the mistake.

**Test that proves it:** resolve front month for NIFTY at `as_of = 2026-07-27` → JUL contract; at
`as_of = 2026-07-29` → AUG contract. Same data, different answers, no clock involved.

---

## 7 · What this slice proves about the architecture

The real deliverable. Each row is a claim the model makes, tested against live data.

| Claim | How this slice tests it |
|---|---|
| Asset is global, instrument is venue-bound | GOLD asset with MCX contracts; a COMEX contract could be added with no schema change |
| One fact, one owner | Futures OI lands on the **futures instrument** — not on a chain capture, which is where it lives today |
| Identity cheap, collection by policy | 27 instruments collected; ~400k could exist without collecting them |
| Capability declared, not discovered | `open_interest` declared on the futures product; consumers branch on capability |
| Symbology confined | SmartAPI tokens exist only in `provider_instruments` |
| Services pure and as-of | `FrontMonthResolver` |
| Sparsity is normal | Commodity products have no cash instrument. Nothing null, nothing missing |
| `DATETIME` UTC timebase | New tables cannot reproduce the F2 defect structurally |

If any of these turns out to be awkward in practice, it surfaces here — on 27 instruments, in one
week, with nothing depending on it yet.

---

## 8 · Risks

| Risk | Severity | Mitigation |
|---|---|---|
| **Disturbing option-chain capture** | **High** | Separate tables, commands, schedule slots, mutexes. Zero edits to the capture path |
| SmartAPI rate limits from +27 pollers | Medium | Existing backoff/retry; batch quotes; measure before widening beyond 3 contracts |
| Prod deploy disrupting live capture | Medium | Deploy outside market hours; capture services untouched |
| Front-month resolution wrong at expiry | Medium | MS-2 test with explicit as-of on both sides of a roll |
| Duplicate/ambiguous provider rows | Low | `provider_instruments` unique on (provider, token) and (provider, instrument) |
| Scope creep into migration | **High** | §3 "Out" list is binding. This slice migrates nothing |

---

## 9 · Definition of done

1. Identity plane populated: 9 assets, 9 products, 27 instruments, provider map, capabilities, policies.
2. `instrument_bars` and `instrument_quotes` created, partitioned, `DATETIME` UTC.
3. `futures:sync-bars` and `futures:poll-quotes` running on prod, policy-driven, session-gated.
4. `FrontMonthResolver` implemented, pure, as-of, with the roll test passing.
5. **One full trading session captured** for all 27 contracts with ≥95% expected bars.
6. **Futures OI present and non-null** for every front-month contract — the fact that has never
   existed in this platform for anything but the front contract of a captured chain.
7. Option-chain capture completeness **unchanged** across that session — the proof of no disturbance.
8. Tests green; no regression in the existing suite.

**Item 7 is the real acceptance gate.** The slice is only a success if the thing that already works is
provably unaffected.

---

## 10 · Sequencing

| Step | Output |
|---|---|
| 1 | Migrations: identity plane + two fact tables |
| 2 | Populate identity from `instrument_master` (idempotent, re-runnable) |
| 3 | `futures:sync-bars` + tests |
| 4 | `futures:poll-quotes` + tests |
| 5 | `FrontMonthResolver` + as-of roll test |
| 6 | Deploy outside market hours; schedule enabled |
| 7 | Observe one full session; verify §9 |

Steps 1–2 are zero-risk (empty tables). Step 6 is the only one touching prod behaviour.

---

## 11 · What happens next, if this works

The slice deliberately leaves the door open and closes nothing:

- **Continuous front-month series** — needs the roll rule; `FrontMonthResolver` is its prerequisite
- **Index instruments** as `kind=index` — the same plane, and it retires `spot_ref` denormalisation
- **Widening collection** — a policy row, not a code change
- **Global venues** — COMEX gold beside MCX gold; no schema change
- **Chain unpacking** — revisit when a consumer needs per-strike history

And if it does *not* work, the cost is one week and 27 instruments, with nothing built on top.
