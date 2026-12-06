You are the lead architect of TradeGenome.

TradeGenome is NOT primarily an option-chain platform.

It is an AI-powered trading intelligence platform focused on:

* Trade journaling
* Strategy validation
* MFE/MAE analysis
* Behavioral analytics
* Strategy execution tracking
* Broker integrations
* Market data intelligence

I am considering building a Weekly Expiry Analysis Cockpit for NIFTY and SENSEX.

Before proposing architecture, evaluate whether this feature aligns with the existing TradeGenome vision.

Please:

1. Identify dependencies that must exist first.
2. Review the logical build sequence.
3. Explain what should be built before an Expiry Cockpit.
4. Identify reusable components already implied by:

   * instrument master
   * market data layer
   * strategy engine
   * journal system
5. Propose a phased roadmap that maximizes long-term value and avoids building isolated analytics.
6. Explain how option-chain intelligence should integrate with:

   * trade journal
   * strategy executions
   * MFE/MAE analysis
   * mistake detection
   * AI coaching

Do not design the cockpit yet.

First determine whether it is the correct next step in the overall TradeGenome architecture.

---

# Architect's Evaluation & Decision — recorded 2026-06-12

> Status: **DECIDED.** Evaluation accepted ("we will follow you"). This is the
> canonical decision for the Expiry Cockpit idea. Do not design or build the
> cockpit until the prerequisites below are met. Revisit at Phase 11/12.

## Verdict

**An Expiry Cockpit is a legitimate idea, but it is NOT the correct next step —
and the version as proposed risks being exactly what this brief warns against:
isolated analytics.** Keep the idea; change its *shape* and its *timing*.

Two reasons:

1. **Strategic.** "Weekly Expiry Analysis for NIFTY/SENSEX" as written is a
   *market-analysis* surface (what is the market doing into expiry). That is
   commoditized — Sensibull, Opstra, every broker already has it. It does not
   touch the TradeGenome moat (journaling, strategy validation, MFE/MAE,
   behavior, coaching). Without a link to the trader's own executions it is a
   widget, not intelligence.
2. **Physical.** Expiry analysis is the most data-hungry slice there is — it
   needs many *past expiry sessions* to say anything. The MD-2/MD-3 archive is
   effectively empty (forward capture only went live broadly on 2026-06-12).
   `phase4d.md` (the latest directive) says the bottleneck is regime/data
   coverage, not new surfaces. Building the cockpit now is a telescope before
   there are stars.

## The reframe that makes it worth building

Do not build *"what is the market doing on expiry."* Build
**"how do I trade expiry days, and what does the OI structure say about my
decisions."** Same data, opposite center of gravity:

- generic (commodity): *max-pain 24,500, PCR 0.8*
- TradeGenome (moat): *your expiry-day win rate is 38% vs 61% other days; you
  size up into theta; your 3 worst expiry trades were short-gamma chases after 2pm*

The second is impossible to copy because it requires the trader's own execution
history — which already exists. Note: that last sentence is literally a Phase-12
Digital Twin example. **The Expiry Cockpit is not a Phase-3 detour; it is a
natural Phase-11/12 capability** that should be built *after* the data and the
execution-quality layer exist to feed it.

## 1. Dependencies that must exist first

| Dependency | Status (2026-06-12) |
|---|---|
| Instrument master w/ expiry metadata + nearest-expiry roll | ✅ `OptionChainCaptureService::nearestExpiry`; 177k Kotak instruments synced |
| Option-chain capture archive across **many** expiry sessions | ❌ thin/empty — **the real blocker, time-gated** |
| OI-migration / commentary / pattern / max-pain / PCR history | ✅ MD-2 ⑤ + MD-3 |
| **Historical price candles** for cash/futures/index | ✅ live (MFE-2, SmartAPI Historical, 2026-06-12) |
| **Historical *expired-option* intraday candles** (MFE/MAE on the expiry trades themselves) | ❌ **NOT available from SmartAPI or Kotak — needs a vendor** (see below) |
| Execution ↔ plan/scenario linkage to tag expiry-day trades | ✅ DL-1 plan→execution bridge; scenarios A/B/C |

> **Hard data-source prerequisite (evidence-backed 2026-06-12).** SmartAPI purges
> expired contracts from its scrip master (0 expired rows; earliest expiry was
> `2026-06-16`), so historical candles for an *expired* option cannot be fetched —
> the token no longer resolves. Kotak retains some tokens but has no historical
> candle API. Therefore: (a) MFE/MAE on option trades is only obtainable by
> enriching **before expiry** (same-day), and (b) any retrospective expiry-day
> *execution-quality* analysis — the cockpit's core — requires a specialized
> Indian options-history **vendor** (GDFL / TrueData / similar). This is now a
> prerequisite, not an optimization. The OI/structure side (chain captures,
> patterns, PCR) is unaffected — that archive is already accumulating.

## 2 & 3. Build sequence / what must come before the cockpit

1. Accumulate the archive (phase4d) — passive, already running.
2. Wire a **historical candle source** (the MFE/MAE unblock) — "expiry execution
   quality" is meaningless without intra-trade price.
3. *Then* the cockpit, as a **derive-on-read lens over existing captures filtered
   to expiry sessions** — **NO new tables, NO new capture pipeline.** It is a
   `Report` behind `AnalyticsService`, the same shape as the Portfolio Calendar.

## 4. Reusable components (almost everything — the tell that it's a lens, not a pillar)

- **Instrument master** → expiry-date detection. Data-driven only — never hardcode
  NIFTY/SENSEX expiry weekdays (SEBI keeps changing them); read from the master.
- **Market-data layer** → `OptionChainCapture`/`_strikes`, `DailyBaseline`,
  PCR/max-pain history, pattern occurrences → filter `captured_at::date == expiry_date`.
- **Strategy engine** → `strategy_executions` + `trade_plan_scenarios` → which
  strategies run on expiry, outcomes via existing `AnalyticsService::outcomeBaseline()`.
- **Journal** → expiry-day reflections.
- **AnalyticsService facade + descriptive-vocabulary guard + DL-1/REF-1A UI patterns**
  → reuse wholesale. Cohort splits + n-gating fit the analytics invariants exactly.

## 5 & 6. Integration model (decides whether it's worth building at all)

The cockpit earns its place only by closing the loop into the existing pillars:

- **journal** → expiry-day notes/emotions beside the structure
- **executions** → expiry-day outcomes vs the trader's own baseline (cohort split, n-gated)
- **MFE/MAE** → how expiry trades behaved intra-trade (needs candles first)
- **behavioral / mistake detection** → expiry-specific patterns (late-day theta
  chasing, size creep)
- **AI coaching** → "skip this — your expiry shorts after 2pm lose 70%"

## Recommended sequence (accepted)

1. **Now (passive):** let capture run; accumulate regime + expiry sessions (phase4d).
2. **Next build:** unblock **MFE/MAE** via a historical candle source — built-but-dark,
   and a hard dependency for any execution-quality lens, expiry included.
3. **Then:** the Expiry Cockpit as a derive-on-read, trader-centric lens, wired to
   journal/executions/behavior from day one.
