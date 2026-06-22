# TradeGenome — Instrument Cockpit (MK-1)

> **Canonical for MK-1 · Instrument Cockpit (design complete, no code).** Read
> before adding a per-instrument market page, a market-data assembler, or wiring
> `/admin/markets` into the option-chain warehouse. Rewritten 2026-06-16 from a
> product-strategy stance (CTO review of the original feature design). The earlier
> "decision cockpit" framing is superseded by the **market × self** thesis below.

---

## 0. The one principle everything serves

> **TradeGenome understands both the market and how YOU behave inside the market.**

Better option-chain analytics is a feature war we lose — Sensibull, Dhan,
TradingView have bigger teams and live depth we don't have. The **only** defensible
ground is the *intersection*: the market view as backdrop, **the user's own edge as
the subject.** Design rule, enforced in review: **every market signal carries a
personal annotation, or it does not ship.** A market fact with no "…and here's what
that's meant for *you*" belongs in the `/terminal/*` labs, not the cockpit.

This reframes three of the originally-proposed concepts (recorded in §11):
- We never make a **market call** ("longs are favorable"). We show the user's **own
  record** in this market type. Uncopyable, and it can't be "wrong".
- We never claim **what institutions are doing** (causal fiction). We state the
  **factual structural change** and let the trader interpret.
- We never **grade** a decision. We show a **transparent, descriptive breakdown.**

> **The filter for every cockpit feature, forever:** *Success is not measured by
> how accurately we describe the market. Success is measured by whether the user
> makes better decisions after using the cockpit.* If a proposed feature can't be
> traced to a better decision, it belongs in the labs, not the cockpit.

---

## 1. Core product vision

A per-instrument cockpit (`/admin/markets/NIFTY`) that, in one screen, fuses:

- **What the market is doing** — decoded from the MD-2 chain warehouse into plain English.
- **Whether this is *your* market** — your historical edge in today's market type, as a
  **Market Match Score**, computed from your own executions × regime.

It is **time-aware** (LIVE during hours → DEBRIEF after close, the learning loop) and
**dual-disclosure** (a `Simple | Pro` toggle: one assembler payload, two depths). The
emotional promise: *"this platform understands me, not just the market."*

What it is **not**: a signal service, an advice engine, or a fifth option-chain
screen. It makes no market calls and issues no instructions.

### 1a. The long-term north star — **User → Market** (not Market → User)

The current spec still opens with Market GPS, then annotates it with the user. The
*destination* is the inversion: when the trader opens NIFTY, the **first** thing on
screen is **YOUR STATUS TODAY**, and the market sits below it.

```
YOUR STATUS TODAY
  Market Match        82 / 100
  Today's environment Trending
  Rules followed      4 / 5 (last 10 trades)        ← descriptive, not "Good"
  Watch-outs (history): entered <2 min of open · added to a loser   ← neutral labels
─────────────────────────────────────────────
  …then Market GPS, levels, setups below.
```

> *Every broker shows the market. Only TradeGenome can show the trader.*

**Status**: this is a **long-term north star, not an MVP change.** Two binding
guardrails carry it safely: (a) **cold-start** — the status hero requires history +
recent trades, so for a new/thin user it degrades to "building your profile (n=X /
need Y)", never a fake score; (b) **wording** — discipline and watch-outs stay
descriptive ("rules followed 4/5", "entered <2 min of open, 3 of last 5"), never
"Good / risk / chasing", which fail the vocabulary guard and the no-grading rule
(§0). The status hero is a **re-composition** of Match Score (②) + edge (③) +
`behavioral_signals` + discipline — no new feature, only a new top-of-page priority.

## 2. User jobs-to-be-done

| Persona | Job | The cockpit's answer | <30s? |
|---|---|---|---|
| **Beginner** | "Tell me what's going on without 200 strikes of jargon." | Market GPS one-liner + level ladder + "is this my kind of market?" | Yes (Simple) |
| **Beginner** | "Should I even be trading right now?" | No-Trade Analysis — explicit "your edge here is unproven (n=2)" | Yes |
| **Intermediate** | "Does today match where I make money?" | Market Match Score + your edge-by-regime | Yes |
| **Intermediate** | "Which of my setups is live, and does it actually work?" | Active Setup Engine — win-rate + expectancy + confidence tier | Yes |
| **Both** | "After close, what happened and how did I trade it?" | DEBRIEF — day narrative + your-trades-vs-structure overlay | Reflective |

The two **habit-forming** jobs — "is this my market?" (open) and "how did I trade it?"
(close) — are the retention spine. They bracket the trading day.

## 3. Information architecture

> **Wireframes & screen hierarchy:** see `docs/MK-1_WIREFRAMES.md` — the
> presentation-only pass for Simple (mobile), Pro, and DEBRIEF, laid out in the
> **User → Market** order (§1a) and optimised for the first 10 seconds.

One route, one component, one assembler. Sections render in **trader-decision
order**, and the **personal layer (P) is interleaved with the market layer (M)** so
the two are never separable.

| # | Layer | Section | Concept | Source (all exists) |
|---|---|---|---|---|
| ① | M | **Market GPS** — what's happening / bias / what invalidates / what to watch | A | `RuleBasedCommentaryEngine`, `OptionChainAnalytics`, `WallMigration` |
| ② | **P** | **Market Match Score /100** — is today *your* market type? | F | `Execution` × `RegimeClassifier` × `AnalyticsService` |
| ③ | **P** | **Your-edge traffic light** — your record for longs / shorts / opt-buy / opt-sell *in this regime* | B (reframed) | executions grouped by direction × regime |
| ④ | M | **Active Setups** — patterns live now, each with win-rate / expectancy / confidence tier | C | `PatternDetection`, `PatternStats`, `IntelligenceScorecard` |
| ⑤ | M | **Structure Change Translator** — factual OI/PCR shifts in plain English (no mind-reading) | E (reframed) | `OptionChainHistory`, `OptionChainAnalytics` |
| ⑥ | M+P | **Playbook scaffold** — bull/bear scenario: trigger / invalidation / target / RR, prefilled, user confirms | D | `TradePlanScenario`, walls |
| ⑦ | **P** | **No-Trade Analysis** — when opportunity + your edge are both thin, say "waiting is the position" (logged) | H | Match Score + setup confidence |
| ⑧ | M+P | **DEBRIEF** (post-close) — day narrative + *your trades over the day's structure* + Decision Quality breakdown | E+G+F | day captures + EOD bhavcopy + `ReplayWorkspaceForTrade` |
| ⑨ | — | **Drill-downs** — links to `/terminal/*` labs | — | existing terminals re-parented as labs |

**Simple view** shows ①②③④⑦ (+ ⑧ after close) — ④ in its lightweight tier-only form.
**Pro view** adds the deep ④ scorecard, ⑤⑥⑨, and full chain depth. The toggle is
`public string $view` on the component; it changes disclosure only, never the data
contract.

## 4. Moat analysis

| Capability | Sensibull / Opstra / Dhan / TradingView / broker | TradeGenome | Copyable? |
|---|---|---|---|
| Option-chain, PCR, max pain, OI | ✅ better than us | ✅ enough | **Yes — concede it** |
| Plain-English market view | Some | ✅ | Partly |
| **Signal carries its own hit-rate** | ✗ (never self-score) | ✅ Intelligence Scorecard | Hard — needs a validated history |
| **Your edge by market type** | ✗ (no user fills) | ✅ Market Match Score | **No — structurally impossible for them** |
| **Your trades over the day's structure** | ✗ | ✅ DEBRIEF overlay | **No** |
| **No-Trade as a logged, edge-aware action** | ✗ | ✅ | **No** |

The moat is the four "No"/"Hard" rows. They all depend on owning the user's fills +
journal + replay **and** the market warehouse in one system. Everything above them is
table stakes we keep cheap. **Strategic instruction: spend engineering on the bottom
four rows; buy/borrow the top two.**

**The cold-start caveat (the honest risk).** Rows 4–6 need the user's own history. A
new user has none, so the cockpit must **degrade gracefully**: day 1 = Market GPS +
"building your profile (n=3 / need 15)". Over-promising the Match Score before there's
data fakes the moat and breaks trust. Graceful degradation is a hard requirement.

**The apex moat — the closed loop.** `MarketMatchService` is only the entry point. The
true, un-replicable asset is the full loop **Structure + Behavior + Outcome Feedback**:

```
Market → Decision → Outcome → Reflection → Improved Behavior
```

The Match Score says *"is this your market?"* The loop says the thing no competitor can:

> *"Today aligned with your historical edge profile — and your executions were in the
> opposite direction."*

That contrarian, behavior-aware reflection (delivered in DEBRIEF, §3 ⑧) is the
strategic #1 of the whole program. **Note the sequencing distinction:** it is #1 in
*priority* but stays Phase 2 in *build order* — it is heavier and requires the user to
have actually traded, so the MVP Match Score is deliberately its on-ramp. **Wording
guardrail:** the mechanic is "you traded against your edge"; the *copy* must stay
factual ("executions were in the opposite direction"), never "mistake / you keep losing"
— that judgmental phrasing fails our vocabulary guard and the no-grading rule (§0).

## 5. MVP — 2 weeks (prove the thesis, nothing more)

Goal: validate that *"is this my market?"* changes behavior. Thinnest cut that shows
market × self.

**In scope**
- Route `/admin/markets/{instrument}` + clickable tiles from `LiveMarketWatch`.
- `InstrumentCockpit` Livewire + `Simple|Pro` toggle scaffold (Simple is the focus).
- **① Market GPS** — reuse `RuleBasedCommentaryEngine` + walls/max-pain (read-only).
- **② Market Match Score (v0)** — coarse: classify today's regime
  (`RegimeClassifier`), pull the user's executions for this instrument in that
  regime, show win-rate / avg-R / n with the **"need Y" gate** when thin.
- **⑦ No-Trade Analysis (v0)** — if Match Score is low or n<threshold, render the
  explicit "your edge here is unproven — waiting is a position" panel.
- **④ Active Setups (lightweight)** — *added to MVP* so the page has energy and a
  reason to revisit intraday (GPS + Match Score alone are informational but flat).
  Shows which library setups are firing now (`PatternDetection`) — but **never as a
  naked "Active" label**: each row carries the trust tier we already compute
  (`PatternStats`/`IntelligenceScorecard` → High/Medium/Low), or "still validating
  (n=X)" when thin. A label without accountability is the unaccountable-signal
  anti-pattern this product exists to beat, and it's the one panel a competitor can
  copy — the tier is what they can't. This row is visible in **Simple** view too.
- Forbidden-vocabulary test over **all new copy** at this surface.

**Explicitly out**: DEBRIEF, Decision Quality, Structure Translator, Playbook, replay
scrubber, and the **deep** Intelligence-Scorecard surface (full expectancy/calibration
panels). They are Phase 2/3. MVP ships setup *visibility + tier*, not the scorecard.

**Definition of done**: a seeded persona (carol) opens NIFTY, sees a plain-English
read **and** her own edge-in-this-regime with honest sample sizing, in <30s, on mobile.

### 5a. SHIPPED (2026-06-16) — MVP slice 1

Built per the approved build order. Simple view only; Pro/DEBRIEF/Structure
Translator/Playbook/Decision-Quality deliberately not built.

| Layer | File(s) |
|---|---|
| Analytics seam (facade-only) | `Analytics/DTOs/InstrumentOutcomeRow`, `InstrumentOutcomesResult`; `Analytics/Reports/InstrumentOutcomesReport`; `AnalyticsService::instrumentOutcomes()` |
| Moat service | `MarketData/Services/MarketMatchService` (+ `DTOs/MarketMatchScore`) — today's regime via `RegimeClassifier`, edge via the facade, bucketed by each trade's stored `market_regime` |
| Assembler | `MarketData/Services/InstrumentCockpitAssembler` (+ `DTOs/InstrumentCockpitView`, `CockpitGps`, `CockpitSetup`) |
| Surface | route `/admin/markets/{instrument}` → `Livewire/Market/InstrumentCockpit` → `livewire/market/instrument-cockpit.blade.php`; index tiles in `LiveMarketWatch` now link in |
| Tests | `MarketMatchServiceTest` (regime bucketing + cold-start), `InstrumentCockpitTest` (smoke + forbidden-vocab guard + toggle) — 5 green; full Analytics+Market suites 76 green |

### 5b. SHIPPED (2026-06-16) — Simple section ③ + Pro view v1

Continuing the Simple-view hierarchy and opening the Pro disclosure, **presentation
only — one assembler payload, two depths** (§1); no new tables, derive-on-read.

| Increment | What shipped |
|---|---|
| Full-width responsive shell | Cockpit moved off the narrow `max-w-xl` strip onto the app's standard `max-w-7xl` width; cards restyled to the light card family (the dark hero is gone). |
| ③ **Your edge here** (Simple) | Per-direction record (Long / Short) in today's regime — avg-R, trade count, strength bar — read from `MarketMatchScore.byDirection`; gated on a real sample, honest empty lines when a direction is thin. |
| **Pro view v1** | The `Simple | Pro` toggle now renders a real two-column **trader-left / market-right** layout (§2) instead of a placeholder. Shared sections extracted to `partials/cockpit/*` so both views reuse them. |
| Focused option chain (Pro) | New `CockpitChainRow` on the payload + `InstrumentCockpitAssembler::chainFrom()` — ATM±5 strikes with CE/PE OI, ΔOI vs the day-open capture, and call/put-wall + ATM flags, from the same `OptionChainAnalytics::latestView` GPS already reads (one query, shared). Factual OI only — no interpretation. |
| Tests | `InstrumentCockpitTest` now seeds a real warm NIFTY state (Trending Up; 4 long +1R / 2 short −1R) + ATM±5 strikes, asserting the edge section, the Pro layout, and the focused chain (incl. wall flags), all under the forbidden-vocab guard — 6 green; MarketData + Market suites 63 green. |

Still deferred to Phase 2 (unchanged): ⑧ DEBRIEF, the deep ④ scorecard, ⑤ Structure
Translator, ⑥ Playbook, and the 4-way edge (opt-buy / opt-sell).

**Known MVP limitations (follow-ups):** (a) Match Score matches `Scope.symbol`
*exactly*, so option/future contract symbols that aren't the bare underlying won't
bucket yet — needs an underlying-extraction step. (b) Today's regime needs an
option-chain capture for today; on a no-capture day the environment shows "not
classified yet" and Match degrades to cold-start. (c) Status-hero "rules followed /
watch-outs" (behavioural signals) deferred — hero ships with Match + environment +
per-direction record only. (d) Active-setup tiers read `OptionChainPatternOccurrence`,
which is populated EOD, so intraday tiers may show "Validating" until the day's
occurrences are recorded.

## 6. Phase 2 — the market depth + the close loop (≈3–4 weeks)

- **⑧ DEBRIEF v1 — strategic #1.** Post-close day narrative (commentary across the
  day's captures) + the **your-trades-over-structure overlay** (reuse
  `ReplayWorkspaceForTrade` + nearest-capture match), surfacing the apex closed-loop
  insight (§4): *"today aligned with your edge profile; your executions were in the
  opposite direction."* This is the un-replicable feature and the retention engine —
  it is Phase 2 only because it is heavy and needs the user to have traded, not
  because it is low priority.
- **④ Active Setup Engine (deep)** — the full scorecard surface: expectancy,
  calibration, regime breakdown (`IntelligenceScorecard`, `PatternStats`). The
  lightweight tier-only form already shipped in the MVP (§5).
- **⑤ Structure Change Translator** — factual intraday OI/PCR deltas in plain English.
- **③ Your-edge traffic light** — longs/shorts/opt-buy/opt-sell record *in this regime*.
- Pro-view full chain + the `/terminal/*` re-parenting (IA cleanup).

## 7. Phase 3 — the learning engine (earn it with usage)

- **⑥ Playbook scaffold** — prefilled bull/bear `TradePlanScenario`s the user confirms,
  bridging cockpit → `/admin/today` planning.
- **G Decision Quality breakdown** — at *plan time* and *post-trade*: alignment with
  structure, alignment with your edge, risk quality, timing — as a **transparent
  descriptive breakdown, never a grade**. Feeds the REF-1A replay.
- **Match Score v2** — multi-factor regime (trend/range/volatility/breadth) once each
  cell has enough of the user's trades; "your best / worst market types" profile page.
- **Cross-instrument DNA** — "your edge is in NIFTY range days, not BANKNIFTY trend days."

## 8. Exact Livewire components

| Component | Route / mount | Responsibility |
|---|---|---|
| `App\Livewire\Market\InstrumentCockpit` | `/admin/markets/{instrument}` | Page shell; holds `$view` (Simple/Pro) + time mode; renders the assembler payload. No business logic. |
| `App\Livewire\Market\Concerns\RendersMatchScore` | trait | Match-score badge + degradation copy, reusable in cockpit + `/admin/today`. |
| `App\Livewire\Market\LiveMarketWatch` | `/admin/markets` (existing) | **Edit**: make index tiles + watch rows link to the cockpit. |
| (Phase 2) `App\Livewire\Market\InstrumentDebrief` | section of cockpit | Post-close narrative + overlay; split out if the Blade grows. |

No new top-level structure — extends the existing `App\Livewire\Market\*` namespace.

## 9. Service architecture

Read-only assembler hub, mirroring `MarketCockpitAssembler` / `TodayCockpitAssembler`.
**No new tables. Derive-on-read.**

```
InstrumentCockpit
  → App\Domain\MarketData\Services\InstrumentCockpitAssembler        ← NEW (read-only hub)
      ├─ MarketQuoteProvider                  live price proxy                ✅
      ├─ OptionChainAnalytics / WallMigration GPS levels, walls, max pain     ✅
      ├─ RuleBasedCommentaryEngine            GPS line + DEBRIEF narrative     ✅
      ├─ PatternDetection / PatternStats /    Active Setups + trust badges     ✅
      │   IntelligenceScorecard
      ├─ RegimeClassifier                     today's market type              ✅
      ├─ OptionChainHistory                   Structure Translator deltas      ✅
      └─ App\Domain\Market...\MarketMatchService  ← NEW (the moat service)
            ├─ reads Execution (user_id-scoped) × RegimeClassifier
            ├─ reuses AnalyticsService cohort splits (never re-queries raw)
            └─ returns MatchScore DTO {score, regime, n, sufficient, byDirection}
```

**`MarketMatchService` is the only genuinely new domain logic.** It is the moat in code:
"the user's edge, conditioned on the current market regime." Everything else is
assembly over shipped services. It **consumes `AnalyticsService`** for the user's
outcome stats (honouring the "insights consume the facade only" invariant) and
`RegimeClassifier` for the market label; it joins them and gates on sample size.

New read-only DTOs: `InstrumentCockpitView`, `MarketMatchScore`, `EdgeTrafficLight`,
`SignalBadge`, `DebriefMoment`.

**Invariants honoured** (all CI-enforced today):
- **Descriptive only.** GPS/translator/DEBRIEF copy flows through the commentary engine
  (already passes the vocab guard); Match Score states "your record: X over N", never
  "favorable/good/should". New copy gets its own forbidden-vocab test.
- **Sample-size prominent; thin → explicit "need Y".** Match Score and edge lights gate
  on a min-n and render the cold-start copy below it — never silently hidden.
- **Derive-on-read, no warehouse growth.** No rollup/snapshot table, no cache.
- **Single-tenant.** Every personal-layer query (§3 P-rows) scopes by `user_id`; the
  market warehouse is shared/read-only — the only user join is the overlay.
- **Single Livewire root**; bcmath truncation on any R/RR.
- **Market data ≠ execution data** (per `marketdataarchitecture.md`): structure from the
  warehouse, edge from the execution domain; never write one from the other.

## 10. Metrics to track after launch

| Question | Metric | Target signal |
|---|---|---|
| Does it form a habit? | DAU/WAU on `/admin/markets/{i}`; **morning-open + evening-DEBRIEF same-day pairs** | The bracket pair is the retention proof |
| Does it change decisions? | No-Trade panel shown → trade **not** taken within 30 min | Discipline lift |
| Is the personalization felt? | Match Score panel expand-rate; "is this right?" thumbs | Resonance |
| Is the moat real (not just GPS)? | % sessions where a **P-layer** section was viewed, not just ① | If only ① is used, we built a clone |
| Cold-start health | Median sessions until Match Score crosses the n-gate | How fast users reach the moat |
| Learning loop | DEBRIEF views per closed trade; replay click-through | Reflection adoption |
| Trust integrity | Manual audit: zero market-call / causal-claim copy in production strings | Brand guardrail |
| **Did they become better traders?** | **EDGE IMPROVEMENT RATE** — win rate, expectancy, avg-R, rule violations, impulsive-trade frequency over trailing 30/60/90d (`AnalyticsService` + `behavioral_signals`) | The ultimate success metric |

**Two metrics matter most, at two horizons:**

1. **Near-term (adoption proof):** the share of sessions that view a **personal (P)**
   section. If users only consume Market GPS, we shipped a copyable feature and the
   moat thesis failed — that is the kill/pivot signal.
2. **Long-term (the real win): EDGE IMPROVEMENT RATE.** "Did users open the cockpit?"
   is the wrong question; *"did they become better traders because of it?"* is the
   right one. If we can show measurable behavior change, this is a category-defining
   product, not another analytics dashboard. **Measurement form by stage:** pre-PMF
   (single owner) it is a **longitudinal pre/post-adoption** self-comparison; the
   **cohort A/B** (cockpit users vs non-users) only becomes valid at multi-user scale.

## 11. What changed from the original feature design (CTO review record)

| Original concept | Change | Reason |
|---|---|---|
| B — Traffic light "longs/shorts favorable" | → **your-edge** traffic light (your record in this regime) | A market call is advice (regulatory + trust risk) and violates the descriptive invariant; the personal mirror is uncopyable and can't be wrong. |
| E — "what institutions are doing" | → **Structure Change Translator** (factual deltas only) | We can't know intent from OI; causal fiction breaks credibility and the vocab guard. |
| G — Decision Quality **Score** (grade) | → descriptive **breakdown**, at plan + post-trade | A grade feels judgmental and edges into advice; a transparent breakdown teaches without instructing. |
| F — Trading DNA overlay | → **promoted to the spine** (§0, interleaved P-layer) | It is the moat; it can't be a side panel. |
| "2-week MVP" = full cockpit | → MVP is GPS + Match Score v0 + No-Trade only | The full DNA/Quality engine is months; the thin cut proves the thesis first. |

**Second review (2026-06-16, refinements locked):**

| Refinement | Decision | Reason |
|---|---|---|
| Active Setups deferred to Phase 2 | → **lightweight form pulled into MVP** (tier-only) | GPS + Match Score alone are emotionally flat; setups give the page energy + an intraday-revisit reason. Tier is mandatory (no naked labels) — the services already ship and accountability is the un-copyable part. |
| Moat = `MarketMatchService` | → **moat = the closed loop** (Structure + Behavior + Outcome Feedback); DEBRIEF elevated to strategic #1 | Match Score is the entry point; the contrarian "you traded against your edge" reflection is the un-replicable asset. Sequencing unchanged (Phase 2) — priority ≠ build order. |
| Metrics = engagement | → **EDGE IMPROVEMENT RATE added as the headline metric** | "Did they become better traders?" > "did they open it?". Longitudinal pre/post now; cohort A/B at scale. |
| — | → **Success-filter sentence adopted** (§0) | Becomes the gate for all future cockpit features. |

## 12. Open questions (decide before Phase 2)

- **DEBRIEF EOD anchor** differs by session (NSE chain stops 15:30; MCX runs to 23:30) —
  last clean capture vs. EOD bhavcopy as "where it closed".
- **Overlay time-matching**: reuse `ReplayTradePlanComparison`'s nearest-entry matcher
  for "you traded N pts under the wall" (preferred, for consistency).
- **Regime granularity for Match Score v0**: start with `RegimeClassifier::REGIMES` as-is;
  resist multi-factor regimes until each cell has enough of the user's trades (cold start).
