# 18 · Three sources, one truth — 100% data that a backtest can trust

**Status:** BUILT + DEPLOYED 27 Nov 2026 (owner: "need a complete solution; the Feed Guard must take care by itself").
R0–R4 + R6 + spare trimming are live; R2b (Kotak live bars from its stream) and R5 (the backtest engine reading the
research series) are next. Owner answers taken as recommended: D1 primary + proven stand-ins only, D2 keep labelled,
D3 identical = identical, D4 Fyers ~5 chains/min + bars after close, D5 spares trimmed after 30 days.

**What runs by itself, every day (nobody needs to look):**
| When | What | Where |
|---|---|---|
| every minute | main boards as before; SPARE boards: Fyers NSE front expiries (NIFTY, BANKNIFTY, SENSEX, FINNIFTY, MIDCPNIFTY), Kotak MCX front expiries after 15:35 | `option_chain_spare_captures/_strikes` (main table keeps one board per minute) |
| every minute | futures quotes: SmartAPI + Kotak side by side (Fyers only for what both miss) | `instrument_quotes` (provider column) |
| 00:20 IST (Feed Guard) | `market:dataset settle` (each broker's final 1-min bars) → `reconcile` (completeness + identical values, vs bhavcopy too) → `trim` → `status` → ONE ops message | `instrument_bars_raw`, `feed_reconciliation` |
| on read | proven equivalence (`SourceEquivalence`), the research series (`ResearchSeries::bars / chainAt / chainCoverage`) | derived, rule `ds-1` |

**First measurement (26 Nov, 27 Nov evening):** Fyers sends a flat zero-volume bar for every no-trade minute, SmartAPI
sends none — not missing data (excluded). Traded minutes: SmartAPI 96.5% (misses 14 minutes on every index and most of
thin SENSEX next-month); Fyers and SmartAPI bars DIFFER on many shared minutes (crude Dec 449 of 891 identical) → never
interchangeable for bars. Chains 99.5% from the main broker. Kotak futures quotes identical to SmartAPI (27 Nov).

**Owner, 27 Nov 2026:** "I want to utilise all 3 APIs so we have 100% data — option chain and futures — without
breaking our consistency. We have to test strategies on them (NIFTY straddle, strangle, my own ideas), so consistency
is important." Same day: "if mixing Fyers would mix two vendors and break the accuracy rule, we cannot break it"
(docs/memory/feedback-no-vendor-mixing.md).
Builds on doc 17 (zero-loss feed) and MARKET_DATA_POLICY; SC-1 accuracy-first applies to every step.

## 1 · What the data looks like today (measured 27 Nov 2026, T40)

| Data | Who collects it | Consistency today |
|---|---|---|
| 1-min bars, futures + index | SmartAPI first; when SmartAPI refuses a window, the router fills **that window from Fyers** | **Mixed minute by minute.** Gold Feb: 525 SmartAPI + 122 Fyers minutes today; silver Dec 498 + 160; NIFTY Dec future: 384 Fyers (all). `instrument_bars` holds ONE row per minute (key: instrument, granularity, minute), so a second vendor can never be stored beside the first. |
| Bars agreement SmartAPI vs Fyers | — | Not identical: crude today ~78% of minutes equal in OHLC, gold Feb ~93% (not a time-label offset; checked ±1 min). Not yet measured cleanly (the comparison was partly Fyers vs Fyers). |
| Bars SmartAPI never publishes | nobody | Holes (gold Dec 19, silver Dec 9 minutes today). Stay holes (owner rule). |
| Option chains | NSE: Kotak; FINNIFTY / MIDCPNIFTY + MCX: SmartAPI; full chains (NIFTY 554 legs) every minute | One source per underlying per day, BUT failover minutes come from the other broker (BANKNIFTY 1 SmartAPI minute, crude 3 Kotak minutes today) — **mixed**. Fyers chains not used. ~367–370 of 375 NSE minutes. |
| Futures quotes (OI, depth, circuit) | SmartAPI; since 27 Nov Kotak / Fyers for what SmartAPI misses | Kotak proven identical on OI, depth, circuit (24 contracts) — safe stand-in; Fyers price-only. Stored per provider. |
| Exchange end-of-day (bhavcopy) | NSE / BSE F&O bhavcopy | The official referee — not yet used to judge the vendors. |

So consistency is **already broken** in two places (bars, chain failover). A backtest today can mix two vendors inside
one trade without knowing.

## 2 · The design (industry practice: redundant capture, one canonical series, provenance)

1. **Collect from every source that can serve, store each one separately, never overwrite.** Raw layer = per-vendor
   observations (bars: `provider` joins the key; chains + quotes already carry `source` / `provider`).
2. **Measure agreement every day**, vendor vs vendor and vendor vs the exchange (bhavcopy close, settle, OI), field by
   field, per market. A report, a page, and a Feed Guard line.
3. **Equivalence is proven, never assumed.** Per (market, data type, field) a source is *equivalent* to the primary only
   after N sessions of identical values (owner approves each one). Kotak futures OI/depth/circuit = the first one.
4. **One canonical series per instrument per day** (the *research view* every backtest reads): the primary vendor's
   values; a missing minute may be filled ONLY from a proven-equivalent source (marked as such); otherwise it is a hole.
   Never interleave non-equivalent vendors. The rule is versioned (`source_rule_version`).
5. **A whole option-chain minute comes from ONE capture** (one vendor, one instant). A straddle's CE and PE, a
   strangle's wings, a spread's legs are always priced from the same snapshot. A minute missing from the primary and from
   every equivalent source = **not testable**, and the backtest says so ("trade skipped: no chain 10:14").
6. **Every backtest records its dataset**: rule version + per-day source + coverage %, so the same test gives the same
   answer later and two results can be compared honestly.

The three brokers and what each one can give (owner 27 Nov: "Kotak Neo also — we have 3"):

| | Kotak Neo | Angel One SmartAPI | Fyers |
|---|---|---|---|
| Live quotes (LTP, OI, depth, circuit) | ✅ every field, many contracts per request | ✅ every field, ≤ 50 tokens per request | price, bid/ask, volume only (OI/depth: one symbol per request) |
| Option chains | ✅ (quote per leg, batched) — NSE primary today | ✅ (quote per leg) — MCX primary today | ✅ whole chain in ONE request |
| 1-min bars, history | ❌ no candle API (KN-1) | ✅ | ✅ (whole day per request) |
| 1-min bars, live | only by building them ourselves from its live stream (WebSocket, ≤ 200 scrips; the sidecar has only a discovery stub today) | ✅ | ✅ |
| Limits | own pacing (doc 17 Z2) | 10/s, data key | Standard plan 5/s, 50/min, 5,000/day |

So every data type has at least two brokers, and option chains and futures quotes have all three.

How the three APIs are used (inside each plan's limits, doc 17 Z2):

| | Primary (canonical) | Parallel / standby (stored separately, used only where proven equivalent) |
|---|---|---|
| NSE option chains | Kotak | Fyers whole chain in one request (front expiries of NIFTY, BANKNIFTY, SENSEX every minute ≈ 3/min; others every 5 min); SmartAPI as today's failover |
| MCX option chains | SmartAPI | Kotak |
| Futures quotes | SmartAPI | Kotak every minute (1 request) — already proven equivalent; Fyers price only |
| 1-min bars | SmartAPI | Kotak: our own 1-min bars from its live stream (R2b, a new series measured like any other — a bar we build from ticks is not automatically equal to a broker's bar); Fyers once after each close (one request returns the whole day per instrument: ~32/day), stored as its own series; bars can be fetched later, so no need to pull them live |
| End of day | bhavcopy (exchange) | the referee for all of the above |

## 3 · Steps (each proven before the next; dated lines in docs/TODO.md)

- **R0 · Measure (read-only, no collection change).** `market:reconcile --date=` : per market and data type, each
  vendor's completeness and field agreement, vs the other vendors and vs bhavcopy. Run on the last sessions we hold.
  Output: page + daily Feed Guard summary. *Shows which vendor is right where they differ.*
- **R1 · Raw per-vendor store for bars** (Laravel migration: `provider` in the bars key, or a sibling raw table; the
  existing rows keep their provider label). Stop the minute-by-minute Fyers fill of the SmartAPI series; Fyers bars go
  to their own series instead — nothing is lost, nothing is mixed.
- **R2 · Parallel capture within budget**: Fyers NSE chains, Kotak MCX chains, Kotak futures quotes every minute.
  Chain failover rows keep their source and are marked not-canonical unless proven equivalent.
- **R2b · Kotak live bars**: Kotak stream (≤ 200 scrips) → our own 1-min bars for the futures + indices we trade,
  stored as provider `kotak`. Kept only if R0-style measurement shows them identical to SmartAPI's; else they stay a
  standby series for checking, never mixed in.
- **R3 · Equivalence table** (data, owner-approved per field, from ≥ 5 sessions of R0/R2), versioned.
- **R4 · Research view** (canonical series + provenance + holes), the only thing a backtest reads. Existing mixed
  minutes are labelled, not deleted.
- **R5 · Backtest dataset contract**: straddle / strangle / own ideas price every leg from one chain snapshot; skipped
  trades reported; dataset version recorded with each result. First test: NIFTY straddle.
- **R6 · Feed Guard**: completeness per series per vendor; alert when the primary is short and no equivalent standby
  covered it.

## 4 · Owner decisions (before R1)

- **D1** Canonical rule: primary vendor per series, holes filled only from a proven-equivalent source, otherwise a
  hole (recommended) — or a different rule?
- **D2** Existing mixed bars and chain-failover minutes: keep with their provider label and exclude non-equivalent
  ones from the research view (recommended; no deletion).
- **D3** "Equivalent" means identical values (recommended), not "within a tolerance".
- **D4** Fyers budget for parallel capture (Standard plan, 50/min, 5,000/day): 3 front NSE chains each minute
  (~1,125/day) + bars once after the close (~32/day) + today's fallback use (~8/min while SmartAPI refuses). Fits
  Standard; live bars from Fyers every 2 min would NOT (~6,500/day). OK?
