# TradeGenome Sentinel — Master Plan

Written 2026-10-13. It is built from `todo.md` (the owner's roadmap), the dashboard mock in `img/dashboard.png`, and
what the repository and data actually show today.

`todo.md` stays as the owner's checklist. This document is the **reality-checked version**: what we are trying to
achieve, where we really are, what can and cannot work, and the order that gives the best chance of a useful product.

---

## 1 · What we are trying to achieve

**A read-only AI scalping analyst for CoinDCX XAU-USDT** that sits beside the trader like a senior analyst. The mock's
subtitle says it: *"Like a Senior Trader Beside You"*. It must:

1. **Observe:** know exactly what the market is doing on 4H / 1H / 15M / 5M / 3M (trend, structure, liquidity, zones,
   volatility, data quality), using only information available at that moment.
2. **Find candidates:** spot several *kinds* of possible trades (pullback, breakout, sweep, reversal, …), not one
   hard-wired strategy.
3. **Explain:** for the best-supported candidate, show entry area, stop, targets, costs, evidence for and against,
   what confirms it, what kills it, and what to watch next. Or say clearly **why it is waiting**.
4. **Earn trust with evidence:** every "this works" claim must come from chronological testing with real costs, out
   of sample, then from live shadow tracking.

**What it is not:** an auto-trader, a profit guarantee, or a replacement for the frozen Senior EMA Coach. No orders,
no credentials, no live execution unless separately authorised.

**The first real milestone is not a BUY/SELL signal.** It is a Market Observer the trader trusts, because it is right
about the facts. This matches the closing line of `todo.md`.

---

## 2 · Where we really are (2026-10-13)

| Area | `todo.md` says | Actual state |
|---|---|---|
| Data foundation | Gate blocked, 0/6 | **5 of 6 done.** lq-0.2 adopted and written (`01_DEFINITIONS_LQ_0_2.md`); January cut applied; history-dependent rules specified **and coded** (`bots/tradegenome_sentinel/state/`); DQ-1…9 re-run; identity, hashes, tzdata and commands recorded. **101 tests pass.** The one open item: the gate is BLOCKED on DQ-7 only, because development is 12.5% unevaluable while the 4H fact set warms up (until 2026-02-18 16:00 UTC). It needs **your decision**: Option A, start development ≥ 2026-02-19 IST. |
| Market Observer | Not started | **About 25% exists:** session-aware bars, ATR, EMA5, swing confirmation and the structure state machine are built and tested. Missing: regime, liquidity facts, FVG/OB, visual replay. |
| Opportunity research | Not started | Not started. Stage 0/1 specs and the lq-0.1 liquidity rules exist as *one* candidate's definition. |
| Validation engine | — | Not started for Sentinel. The coach has a mature harness (sealed holdout, plan hashes, cost models) whose *patterns* we reuse. |
| Sentinel UI | Concept (mock) | Mock only. No platform chosen yet (§5). |
| Live / shadow | Out of scope | Not started. The coach already has a working read-only CoinDCX live fetch to learn from. |

---

## 3 · Reality check — the "ifs and buts"

These are facts from our own data and earlier work, not opinions.

### 3.1 An edge is not guaranteed — the honest odds

- **The coach's evidence:**
  - Every EMA-based variant tested on this exact market was **net negative after the confirmed 0.01% fee**
    (`STRATEGY_EXPERIMENTS.md`: *"Nothing is net positive"*; the best needed +0.95 gross per lot and made +0.70).
  - A structure break alone followed through only **41%** of the time (`EARLY_WATCH.md`).
- **Costs are heavy for scalping.** At about 4,200, the fee is about **0.84 price points per round trip** before
  slippage. Against a 6–10 point target, that is 8–14% of the reward. Many scalping ideas that look good gross
  disappear net.
- **Realistic outcomes**, and the plan must be good in all three:
  1. A candidate family survives costs and out-of-sample tests, and Sentinel can highlight it with real evidence.
  2. Nothing survives, but the **Observer is still valuable**: an accurate, explained, multi-timeframe read that keeps
     the trader disciplined (WAIT is a valid answer).
  3. The evidence says scalping this instrument at these costs is not viable. That is worth knowing early, before
     building a large UI around signals.

### 3.2 Not much history

- **Coverage:** CoinDCX 1M data starts 2026-01-09. After the January cut and warm-up, roughly:
  - **Development:** about 4 months (2026-02-19 → 06-24, if Option A).
  - **Validation:** about 7.5 weeks.
  - **Holdout:** about 7.5 weeks.
- **Too few trades to prove much.** A good scalping setup may fire only 1–3 times a day, which gives **tens to low
  hundreds of trades per candidate** per period. That is enough to *reject* bad ideas, rarely enough to *prove* a good
  one. Expect many "inconclusive" results.
- **Fix: start archiving data now.** We do not know how long CoinDCX keeps 1M history. It returned data back to
  2026-01-09 on both 10-10 and 10-13, but the window may be rolling. A small daily read-only archive job is cheap and
  every week it runs adds evaluation data.

### 3.3 Testing many ideas finds false winners

- **The risk:** with 8 candidate families × several settings each, some will look profitable by pure chance.
- **The rules:**
  - Limit the first round to **2–3 families**.
  - Freeze definitions before testing.
  - Open the holdout once.
  - Treat **forward shadow mode as the real exam**.
  - Report how many things were tried, every time.

### 3.4 The mock shows things we cannot honestly show yet

The dashboard (`img/dashboard.png`) is a good target design, but several panels need research results that do not
exist. Showing invented numbers would break `todo.md`'s own rule (*"No fabricated live values"*).

| Mock panel | Honest status |
|---|---|
| ① 4H context, ② 1H liquidity & POIs, ③ 15M confirmation, ④ 5M setup, ⑤ 3M entry, ⑥ main chart, ⑩ market state | **Buildable from the Observer** (Phase 1) |
| ⑦ "POTENTIAL LONG", entry / stop / targets, R:R, fees | Buildable **as a rule output** once candidates exist (Phase 2). Fees can be real now. |
| ⑦ "Setup Quality 78/100", ⑭ "Confidence 78%" | **Not until research supports it.** A score is not a probability. Show it as "evidence count / matched conditions" until validated. |
| ⑫ "Win rate 62%, avg R:R 1:2.1, +3.4 pts/trade" | **Only from real research or shadow results**, labelled with sample size and period. Before then the panel says "No validated history yet." |
| ⑪ Recent opportunities | Real once shadow logging runs (Phase 5) |
| ⑧ Evidence for/against, ⑨ proceed/invalidate, ⑬ what to watch next | **Very achievable**, mostly rule-based text from facts; an LLM can phrase it but must not invent numbers |
| Header "Spread 0.2 points" | The candle feed has no spread. It needs CoinDCX's public order-book/ticker endpoint (to be verified). |
| "Auto refresh 3s" | Feasible for price display; facts only change on candle closes (1M/3M) |

**Also note:**
- The mock prices (≈ 2,660) are illustrative. Real XAU-USDT trades around 4,100–4,700.
- **The logo in `img/icon.jpg` says "TradeVision", not TradeGenome Sentinel.** It needs a new wordmark or a decision.

### 3.5 What "AI" should mean here

- **Do:** deterministic engines produce facts, candidates and numbers. A language model (Claude, already wired in
  the coach's `vision/` module) can turn those facts into the plain-English brief (⑭) and answer "why?" questions.
- **Don't:** let the model decide trades or produce prices or statistics. That is how fabricated confidence happens.
- **Cost and latency:** one short model call per 3M close is affordable. It must fall back to rule-based text if the
  API is unavailable.

### 3.6 Platform and other practical limits

- **Platform:** the coach is a Tkinter desktop app (stdlib, no extra installs). The mock looks like a web dashboard.
  The options have different cost and effort (§5, decision D3).
- **Libraries:** no charting or numeric libraries (matplotlib, plotly, numpy, pandas) are installed in `bots/.venv`.
  Each needs approval first. A browser page can use a charting library from a CDN without installing anything in
  Python.
- **Calendar:** US holidays and early closes are not modelled (lq-0.2 §9). They are rare but real.
- **External gold data:**
  - TradingView has no official data API for this use.
  - OANDA needs an account and its terms.
  - Both are correctly left for Phase 6.

---

## 4 · Master list

Status: ✅ done · 🔶 blocked or needs a decision · ⬜ to do · ➖ deliberately later.
Size: **S** about a session, **M** a few sessions, **L** a week or more of sessions.

### Phase 0 — Trustworthy data foundation

| # | Item | Status | Done when | Size |
|---|---|---|---|---|
| 0.1 | lq-0.2 session-aware policy | ✅ | `01_DEFINITIONS_LQ_0_2.md` | — |
| 0.2 | January history cut 2026-01-19 12:00 UTC | ✅ | In identity `1bc363b5ff5c` | — |
| 0.3 | History-dependent rules (state, swings, taken, POI lifecycle, ages) | ✅ | Coded and tested in `state/` | — |
| 0.4 | DQ-1…9 re-run | ✅ | `02_2_STAGE2_GATE_LQ_0_2.md` | — |
| 0.5 | Reproducibility record | ✅ | Hashes, tzdata, commands in the reports | — |
| 0.6 | **Gate passes** | 🔶 | **Owner chooses Option A** (development from 2026-02-19 IST) → re-run → DQ-7 should read 0% | S |
| 0.7 | **NEW · Daily read-only data archive** (1M + native 15M, append-only, with provenance; check CoinDCX retention) | ⬜ | Runs daily; gaps reported; never overwrites | S |

### Phase 1 — Market Observer (facts, no trade decisions)

Recommended order: smallest useful slice first.

| # | Item | Status | Done when | Size | Reality note |
|---|---|---|---|---|---|
| 1.1 | Time-aware data, session series, as-of view | ✅ | — | — | Built in Stage 2 |
| 1.2 | Swings and structure state per timeframe | ✅ (core) | Add protected levels and labels for display | S | Engine exists; needs a reporting layer |
| 1.3 | Volatility and momentum features (ATR, EMA5, ranges, volume) | ✅ ATR/EMA · ⬜ rest | Documented, tested | S | Volume is reliable but slightly under-counted on 1M (Stage 2 DQ-6) |
| 1.4 | **Regime v0**: trending / ranging / transition / compression / expansion | ✅ `regime-0.2` (`01_DEFINITIONS_LQ_0_5.md` §3) | Rule-based from structure + ATR percentile, versioned | M | Start simple and descriptive; "one classifier everywhere" will not work, so report per timeframe |
| 1.5 | **Liquidity facts**: levels, equal highs/lows, PDH/PDL, taken / sweep / reclaim / run | ✅ lq-0.4 | lq-0.2 definitions, truncation-invariance tests | M | Definitions are written; implementation is straightforward |
| 1.6 | FVG / order-block facts with lifecycle | ✅ lq-0.5 (1H/4H POIs; `facts/zones.py`) | Same | M | Do after 1.5; most over-generation risk |
| 1.7 | Point-in-time verification for every fact | ✅ truncation tests + independent re-derivation (09, 10) | Truncation, no-future and swing-stability tests | S each | Pattern already proven in Stage 2 |
| 1.8 | **Visual fact review (replay viewer)** | ✅ lq-0.5, owner-delegated (`10_…`) | Owner reviews about 10 chosen days and agrees the facts match the chart | M | **Most important trust step.** Needs the platform decision (D3). A static HTML replay page is the cheapest start. |

**Exit:** facts are tested, time-correct, reproducible, and visually approved by you.

### Phase 2 — Opportunity Researcher (candidates and lifecycle)

| # | Item | Status | Reality note |
|---|---|---|---|
| 2.1 | Candidate library, **first round: max 3 families**: (a) liquidity sweep & reclaim, (b) breakout & retest, (c) trend pullback / continuation. Plus a no-trade / conflict detector. | ⬜ | The other families (reversal, momentum expansion, range mean-reversion, FVG/OB combos) wait for round 2, to limit false winners (§3.3) |
| 2.2 | Lifecycle per candidate: Detected → Developing → Awaiting confirmation → Actionable → Triggered → Closed / Invalidated / Expired, each transition timestamped with a reason code | ⬜ | The corrected execution timing (lq-0.1 §3.1) applies: no retroactive entries |
| 2.3 | Fair comparison: same data, costs, periods; features tested alone and combined | ⬜ | With this sample size, keep combinations few |
| 2.4 | Ranking engine: evidence for / against, room to target, risk, feasibility | ⬜ | **Label it "evidence rank", never "probability"** until validation calibrates it |

**Exit:** several explainable candidates, or a justified WAIT, with no edge claimed yet.

### Phase 3 — Research and Validation Engine

| # | Item | Status | Reality note |
|---|---|---|---|
| 3.1 | Chronological replay through the as-of view | ⬜ | Foundation exists |
| 3.2 | 1M execution simulator (eligible entry, adverse-first, gap fills, max hold, session close) | ⬜ | Spec is written (lq-0.1 §4); separate from the frozen ladder simulator |
| 3.3 | Costs: confirmed 0.01% fee per fill; slippage rows 0 / 0.10 / 0.25 / 0.50; spread when the order book is available | ⬜ | Contract multiplier stays "unverified": results in points and R |
| 3.4 | Metrics: net expectancy, PF, win rate, avg win/loss, drawdown, losing streaks, counts, intervals | ⬜ | Always show the sample size |
| 3.5 | Regime / session / direction breakdowns | ⬜ | Small cells: report, don't conclude |
| 3.6 | Out-of-sample: frozen plan, sealed holdout, every version kept | ⬜ | Reuse the coach's `SealedPeriod` / plan-hash pattern |
| 3.7 | Sensitivity grids (parameters, costs, slippage) | ⬜ | Fragile = rejected |
| 3.8 | Promotion: pass / reject / inconclusive with written criteria | ⬜ | **Expect many "inconclusive"** (§3.2) |

**Exit:** each promoted candidate has an auditable record. If none qualify, Sentinel ships as an Observer (§3.1,
outcome 2).

### Phase 4 — Sentinel interface

Build in **three releases**, so something useful exists early:

| Release | Panels (mock numbers) | Needs |
|---|---|---|
| **4a · Observer view** | ① ② ③ ④ ⑤ ⑥ ⑩, data freshness and quality banner, ⑬ what to watch (fact-based) | Phase 1 |
| **4b · Candidate view** | ⑦ entry / stop / targets / costs, ⑧ evidence for and against, ⑨ proceed / invalidate, WAIT reason codes, ⑭ AI brief (model phrases the facts only) | Phase 2 |
| **4c · Evidence view** | ⑫ performance, ⑪ recent opportunities, quality score, all labelled with source, period and n | Phase 3 + Phase 5 data |

Also:
- [ ] Log every assessment exactly as shown.
- [ ] Validate on replay days before going live.
- [ ] Final logo and wordmark (the current icon says "TradeVision").

### Phase 5 — Forward shadow mode (no orders)

- **Start early.** Run the Observer live in read-only shadow mode as soon as 4a exists. It measures data freshness,
  disconnects, gaps and clock drift, and collects clean forward data.
- **Add candidate shadow logging** after Phase 2: simulated entries, costs, outcomes, missed and stale signals.
- **Freeze parameters during each shadow interval.** Any change is a new version.
- **This is the only truly blind test** (§3.3). The lq-0.1 spec suggests at least 6 weeks and at least 30 setups.

### Phase 6 — External gold context ➖ (later, as planned)

- **Sources:** OANDA via an official API (needs an account and terms). TradingView only as a manual reference. Both
  are stored with their own timestamps and never mixed with CoinDCX candles.
- **Added only if** a measured need appears in Phase 3/5 results.

### Engineering rules (throughout)

Unchanged from `todo.md`:
- Isolated package `bots/tradegenome_sentinel/`; the coach is frozen and untouched.
- Everything versioned.
- Raw data never overwritten.
- Deterministic tests.
- No secrets.
- No commits, pushes, orders or credentials without approval.
- No documents that do not unlock the next milestone.

---

## 5 · Decisions needed from you

| # | Decision | Recommendation | Why |
|---|---|---|---|
| **D1** | Development start for the gate (DQ-7) | **2026-02-19 00:00 IST** (Option A) | Passes the gate without changing the strategy or the strictness |
| **D2** | Start the daily data archive now | **Yes** | Cheap; every week adds out-of-sample data; protects against unknown retention |
| **D3** | UI platform | **A local web page served from Python, reading the Sentinel's output files**, with a charting library from a CDN | Matches the mock's web look and keeps the coach untouched. The other options: Tkinter (no installs, but a dated look and slower to reach the mock), or a page inside the Laravel app (fits TradeGenome, but adds PHP↔Python plumbing). Any Python web framework would be a new dependency, so it needs approval. |
| **D4** | First-round candidate families | **Sweep & reclaim, breakout & retest, trend pullback** | Covers reversal, breakout and continuation behaviour with few hypotheses |
| **D5** | Name and logo | Replace the "TradeVision" icon text | Brand consistency |
| **D6** | AI brief model use | **Phrasing only, from computed facts**, with a rule-based fallback | Prevents fabricated numbers |
| **D7** | Order-book / spread data | Verify CoinDCX's public endpoint, then decide | Needed for the spread header and better cost realism |

---

## 6 · Immediate next steps (in order)

1. **D1 → re-run the gate** (S). Expected PASS. If anything else fails, stop and report.
2. **Data archive job** (S, after D2): read-only, append-only, provenance, gap report.
3. **Phase 1 slice 1** (M):
   - regime v0 and liquidity facts (1.4, 1.5) with point-in-time tests;
   - a **replay viewer** (1.8), so you can check facts on real days.
4. **Your visual review** of about 10 days. Fix definitions until you agree.
5. Only then **Phase 2 round 1** (three families) and the validation engine.
6. Release **4a Observer view** as soon as step 4 passes. It is useful before any signal exists.

**One-line summary:** build the part that can only succeed — an accurate, explained market read — first. Then let
real costs and out-of-sample data decide whether any trade idea earns a place on the screen.
