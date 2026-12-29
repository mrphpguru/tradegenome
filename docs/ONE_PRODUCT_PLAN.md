# TradeGenome — one product (Laravel + Sentinel combined)

**Status (27 Dec 2026): agreed and in use; the ownership split is the rule (SC-1 R2). Live trading: Sentinel doc 114. Builder and Sentinel: doc 116. Where each part
stands: `docs/PROGRESS.md`. The text below was written on 21 Nov 2026 and is history where it says "today".**

**First status: plan, no code (owner, 21 Nov 2026):** *"Read the complete Laravel project memory and docs to understand
completely, so that we can plan a combined project, not this project and that project."*

**What this is built from.**
- **Read in full:** `PRODUCT_VISION`, `SYSTEM_ARCHITECTURE`, `MASTER_PRODUCT_MAP`, `PROJECT_UNDERSTANDING` (core
  sections), `PRODUCT_PRINCIPLE_DECISION_SPINE`, `TRADEGENOME_TRADER_LIFECYCLE_ROADMAP` (phases 1–7),
  `api-work/README`, `PLATFORM_ARCHITECTURE` §0–3, `12_PROVIDER_ARCHITECTURE_PHASE2` §1–2,
  `13_DATA_COLLECTION_AND_STORAGE` §1–2, 5, 8–9, `engine-platform/README` + `00_ENGINE_MANIFEST`, Sentinel
  `00_MASTER_PLAN` and `46_ENGINE_MAP`, `CLAUDE.md`, the owner's memory.
- **Read by title and summary:** the other ~390 docs (smc-engine-clasic 1–37, option-structure-engine, strategy-lab,
  strategy-compiler, trader-os, MSE / MB / OE / LE engines, the Sentinel specs 01–92).
- **Checked against the code:** the domain sizes, the Price Structure Engine, the broker providers, the
  Sentinel ↔ Laravel links.

---

## 1 · What TradeGenome is (unchanged, frozen where frozen)

- **Promise:** *"Validate your edge. Decode your behaviour."* Two tracks on one spine:
  - **Systematic:** build → backtest → paper → compare → automate.
  - **Discretionary:** journal → review → behavioural insight.
- **Navigation (FROZEN):** the Decision Spine, **Day → Focus → Trust → Trigger → Self**. Every engine declares its beat.
- **Doctrine:** descriptive, never a market call; sample sizes shown; derive-on-read; accuracy before features.
- **Three pillars on one data foundation:**
  - **1 · Journal and learning:** decode MY behaviour.
  - **2 · Market reading:** read THE market (OI cockpit, structure).
  - **3 · Strategy validation:** prove an EDGE.
- **Already planned in `SYSTEM_ARCHITECTURE` / `PRODUCT_VISION`:** "AI as a service, not a monolith: a Python service
  is a separate process" beside the Laravel monolith. **Sentinel is that Python service, already built and live.**
  The combined product is not a merger of two projects. It finishes the architecture TradeGenome always had.

---

## 2 · What exists: one product in two languages

| Area | Laravel (PHP, ~1,320 files) | Sentinel (Python) |
|---|---|---|
| **Journal / executions / review / analytics** | ✅ the system of record (Execution 68 files, Analytics 61, Review, Journal, Behavior, Insights, Today DL-1, Calendar, Replay REF-1A) | reads it; posts trades through `internal/sentinel` (key-checked); Telegram Took / Left, setup tag |
| **Account ledger** | ✅ ACC-1 `/admin/account` | feeds it (hourly CoinDCX wallet entries) |
| **Market data** | ✅ the platform: identity (16,854 instruments), brokers (SmartAPI, Kotak, Fyers, Twelve Data, CSV, Bhavcopy), router, `instrument_bars`, quotes, option-chain warehouse (25M strike rows) — **collection stopped on the T40 since Sep / Oct (no scheduler)** | CoinDCX six markets, own caches and recordings, live |
| **Market-reading engines** | Price Structure Engine (PHP: swing, structure, FVG, OB, liquidity detectors), OI engine MD-3, Option Structure (designed), engine platform (Manifest / Contract), MSE / MB / OE designs | lq-0.5 facts, struct-0.1 / 0.2, regime-0.2 / 0.3 / 0.4, zone-0.1, ez-0.1, sessions — gated, replay-reviewed, live |
| **Charts** | price terminal, chart architecture docs | the live chart: multi-timeframe, replay, multi-chart, trade story, phone sheet, design system |
| **Strategies** | strategy + versions, strategy compiler (71 files), Validation (143), strategy lab / library / Mode A designs | strategy library, lifecycle rule (doc 81), backtest / paper / live / real by session (doc 76), live strategies (EMA5, EMA buy, trend200, FVG) |
| **Alerts and actions** | — | Telegram cards, place SL, close, trail, book 50%, news risk, decisions |
| **Coach** | Market Structure Coach (design), coach pages | decision coach (shadow) |
| **Home / shell** | admin shell, Trader OS preview (the Decision Spine) | home app (8760), app map |
| **Design** | DS-1 tokens (shared) | DS-1 tokens (shared) |
| **Database** | MySQL `tradegenome` (Laravel migrations) | the same MySQL, `sentinel_*` tables, Laravel migrations (rule) |

**Already joined:** one database, one migration path, one design system, the journal (both ways), the account
ledger, the app map.

---

## 3 · Where it is two projects today (the overlaps)

| # | Overlap | Risk if left |
|---|---|---|
| O1 | **Two market-data worlds:** `instrument_bars` and brokers (Laravel) vs CoinDCX caches (Sentinel) | NIFTY cannot reach the Sentinel engine; switching markets means rebuilding |
| O2 | **Two structure / liquidity engines:** PHP Price Structure Engine vs Python lq / struct / zone | the same "FVG" or "BOS" answered two ways for one candle: trust breaks |
| O3 | **Two chart stacks:** price terminal vs the Sentinel chart | double work on every chart feature |
| O4 | **Two strategy systems:** registry, compiler, lab (Laravel) vs library, lifecycle, tracker (Sentinel) | a strategy's evidence split across two places |
| O5 | **Two session catalogs:** `SessionCatalog.php` vs Sentinel's catalog (doc 75) | sessions disagree between pages |
| O6 | **Two homes:** admin shell + Trader OS vs Sentinel home | the trader does not know where to start |
| O7 | **Two coaches:** MSC design vs decision coach | two voices |
| O8 | **One owner only:** Sentinel is single-owner (one Telegram, one journal user id, keys in `.env`) | not ready for other users |

---

## 4 · The combined architecture

**One product, one data platform, one owner per concept, two languages by role.**

```
                         ┌─────────────────────── ONE APP (one shell, Decision Spine home) ───────────────────────┐
  Trader ───────────────►│  Day · Focus · Trust · Trigger · Self   │  Charts (Sentinel chart, any instrument)      │
                         │  Journal · Review · Analytics · Account │  Strategies · Validation · Alerts (Telegram)  │
                         └───────────────▲─────────────────────────┴───────────────────▲──────────────────────────┘
                                         │ system of record                             │ facts, live state
                         ┌───────────────┴──────────────┐                ┌───────────────┴──────────────────────┐
                         │  LARAVEL (PHP)               │  contracts     │  ENGINE SERVICE (Python, "Sentinel") │
                         │  users · identity · journal  │◄──────────────►│  market-reading engines · strategy   │
                         │  executions · analytics      │  standard      │  evaluation · backtest / paper / live│
                         │  strategy registry · results │  record ·      │  alerts · chart data                 │
                         │  market-data platform        │  fact contract │                                      │
                         │  (brokers, store, calendar)  │  · strategy ·  │                                      │
                         └───────────────▲──────────────┘  execution     └───────────────▲──────────────────────┘
                                         │                                                  │
                                 feed handlers per broker (CoinDCX · Kotak · Angel · Fyers · …) → bus → store
```

**Who owns what (one owner per concept):**

| Concept | Owner | Reason |
|---|---|---|
| Users, identity, auth, per-user settings and keys | **Laravel** | system of record, policies, `user_id` scoping |
| Journal, executions, review, analytics, account | **Laravel** | built, tested, frozen invariants |
| Instruments, calendar, sessions, brokers, history store | **Laravel market-data platform** | provider-independent design already built (doc api-work 14) |
| Live feed | **feed handler per broker** (own processes) + bus | industry standard (to-do 6e) |
| Market-reading facts (structure, liquidity, FVG / OB, zones, regime, sessions-in-use) | **one engine per concept** (decision D-E below) | one answer per candle |
| Charts | **the Sentinel chart**, served for any instrument | the stronger chart; design-system native |
| Strategies: definition, version, evidence | **Laravel registry** (strategy + version) | one place for a strategy's whole life |
| Strategy evaluation: backtest / paper / live | **engine service (Python)**, the same code for all three | backtest ≡ live parity |
| Alerts, Telegram, broker actions (SL, close, trail) | **engine service**, per user | built and live |
| Coach | **one coach on the Decision Spine** (MSC doctrine + decision coach evidence) | one voice |
| Design | **DS-1** | already one |

**The contracts (written once, read by PHP and Python):**
1. **Standard market record:** bar, quote, tick keyed by `instruments.id` (api-work doc 14).
2. **Fact contract:** the engine platform's Manifest / Contract / Checklist (`docs/engine-platform`). Sentinel's
   engines adopt it, so every fact has a namespace, version axes and as-of time, whatever the language.
3. **Strategy contract:** one strategy + version id across registry, backtest, paper, live and journal (Sentinel's
   setup tag already points this way).
4. **Execution contract:** every trade is a Laravel execution (already true).

---

## 5 · Ready for any market (the crypto-ban case)

**Data, charts, facts and descriptive alerts follow the instrument.**
- Switching a trader to NIFTY is a data setting (doc 14 §5).
- Strategies are researched per market (doc 81). The edge does not travel; the tooling does.

---

## 6 · The convergence road (each step proven before the next, no behaviour change unless agreed)

| Step | What | Proof |
|---|---|---|
| **C0** | Agree this plan and decisions D-1 … D-6 (§7) | — |
| **C1 · Run the platform** | Laravel scheduler + queue as systemd services on the T40 beside Sentinel; NSE / MCX collection back on (stopped since Sep / Oct) | coverage + health report per instrument |
| **C2 · One feed** | api-work doc 14 P1–P3: the standard record, CoinDCX as a broker in the platform, the CoinDCX feed out of the viewers, one store | recorded answers identical |
| **C3 · One identity and calendar** | Sentinel reads instruments, sessions and holidays from the platform; one session catalog | every market's sessions identical before / after |
| **C4 · Any instrument in the engine** | the Sentinel chart and facts for NIFTY and BANK NIFTY (doc 14 P5) | gate report; the same checks as the crypto markets |
| **C5 · One engine per concept** | PHP Price Structure and Python lq / struct run on the same candles; differences listed; one canonical definition per concept chosen; the other becomes a reader; facts follow the engine contract | a fact-by-fact comparison report |
| **C6 · One strategy life** | Sentinel strategies registered as Laravel strategies + versions; evidence (backtest / paper / live / real by session) in one place; Mode A uses the engine service | one strategy page shows all of it |
| **C7 · One app** | one shell: the Decision Spine home (Trader OS) fed by the engines; Sentinel home, charts, alerts inside the same navigation | one start page; DS-1 checks pass |
| **C8 · More than one user** | per-user broker keys, Telegram, journal user, limits | when the product opens to others |

C1 and C2 come first because everything else needs both platforms running and one data path.

---

## 7 · Owner decisions

| # | Decision | Recommendation |
|---|---|---|
| **D-1** | The principle: Laravel = product shell and system of record; Python engine service (Sentinel) = market engines and strategy evaluation; one owner per concept (§4) | **yes** (it is the architecture already in `SYSTEM_ARCHITECTURE`) |
| **D-2** | Name: keep "Sentinel" as the engine service's name inside TradeGenome, or one name for everything | one product name (TradeGenome); "Sentinel" = the engine service |
| **D-3** | Feed decisions D1–D5 of api-work doc 14 (Redis bus, `instrument_bars`, NIFTY index + front future, Kotak live / SmartAPI-Fyers history, P1 → P2 first) | as in doc 14 |
| **D-4** | Canonical structure / liquidity engine (O2) | decide on evidence at C5; until then each stays where it is |
| **D-5** | Charts: the Sentinel chart becomes the chart for every instrument; the price terminal retired after parity | **yes** |
| **D-6** | Order: C1 → C2 → C3 → C4, then C5–C7 | **yes**; C8 when the product opens to other users |

---

## 8 · What does not change

- Every frozen rule:
  - Decision Spine, doctrine, vocabulary guards;
  - analytics read-only, derive-on-read;
  - `user_id` scoping;
  - execution state machines;
  - Sentinel's gates, rulebooks, strategy lifecycle, accuracy-first verification.
- The T40 limits (doc 92): CPU first, then the hard disk (to-do 6d). New markets come with bar-by-bar compute (to-do
  6e part 2).
