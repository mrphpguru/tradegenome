# PD-1 · Trader Decision Workspace — Product Specification (No Code)

> ## FROZEN — 2026-07-25
>
> **PD-1 is the frozen product contract. No further product changes.** Implementation proceeds from
> here (starting with the foundational MarketContext timeframe wiring — "Page Timeframe" section).
>
> **Final terminology:** the **"Bias"** section is renamed **"Higher Timeframe Alignment"** — the
> intentionally multi-timeframe reading (Daily / 4H / 1H) that provides market *context*, shown as a
> per-timeframe direction (🟢 bullish / 🔴 bearish). It does **not** follow the chart timeframe.
> Everything else on the page follows the single **MarketContext timeframe** selected on the chart,
> surfaced separately as **"Current Structure (<tf>)"** — the directional read of the *selected*
> timeframe. Wherever this document says "Bias" below, read "Higher Timeframe Alignment."
>
> ```
> Higher Timeframe Alignment          Current Structure (5m)
>   Daily   🟢                           Bullish
>   4H      🟢
>   1H      🔴
> ```

> **Product specification only. No engineering design, no implementation.** This is the contract
> engineering implements after approval — it redesigns **Section 3 · Price Structure** of the
> Market Detail page (`/admin/markets/{symbol}`; see `docs/market/MARKET_PAGE_SPEC.md`) from the
> ground up, from the perspective of an active intraday trader rather than the engine that feeds
> it. It does not change `docs/architecture/MARKET_CONTEXT.md` (how a card resolves the warehouse)
> or the page's other 11 sections — Liquidity (§5) and Chart (§11) are referenced, not redesigned,
> here.

---

## Governing Principle (added on product review, 2026-07-25 — outranks everything below)

> **The workspace must always answer: Where is price right now, relative to the nearest actionable
> demand and supply zones?**
>
> Everything else on this page is secondary.

In this codebase's vocabulary a **demand zone** is a bullish Order Block or bullish FVG (buyers
expected), a **supply zone** is a bearish one (sellers expected) — the same objects the engine
already stores, renamed to how a discretionary trader actually thinks about them. "Actionable"
means the zone passes the qualification tests §5 already defines: still open (no lifecycle-close
fact), on a Structure or Decision timeframe (§4), not execution-timeframe noise.

This principle is **unconditional** — it resolves before Bias, before Liquidity confluence, before
a Structure Event, before any playbook confirmation. If the rest of the flow (§2) has nothing else
to say yet — bias is flat, no structure event has fired, no playbook confirms — the page still
answers this one question. It never goes blank waiting for a better story. Every other design
choice below is downstream of it; where the first draft of this spec conflicted with that
ordering, it's corrected in place and marked as such.

---

## Page Timeframe — one selector, one context (added on product review, 2026-07-25 — architecture)

> The **Chart owns the page's ONE timeframe.** Every analytical card is a view of the same
> `MarketContext`. No card has its own timeframe selector, and no card owns its own timeframe.

The first draft let the chart carry its timeframe locally while the Price Structure card computed its
structure detail on a fixed `m15`. That splits control — a trader could face two timeframes on one
page and two places to change them. Corrected here, and this ranks with the Governing Principle as a
structural rule for the page.

**The rule:**

- **One selector, on the Chart/Header.** The chart's timeframe is the page's single source of truth.
  There is no timeframe control anywhere else on the Market Detail page — the Price Structure card
  never renders `[1H] [15M] [5M] [1M]` or any selector of its own.
- **`MarketContext` carries the timeframe.** `{ instrument, timeframe }`, alongside the chain
  expiry/capture it already pins. Every card resolves the same context; changing the chart timeframe
  re-renders every card that has a timeframe dimension (Price Structure, Liquidity, Opportunity,
  chart overlays).
- **Price Structure binds its execution fields to the page timeframe.** Price Position (Demand /
  Supply), Latest Swing, BOS, CHoCH, Trend Strength, Structure Event and Readiness all read the
  current page timeframe — not a fixed `m15`, and not a scan across all timeframes. **This supersedes
  §4/§5's multi-timeframe framing for the execution fields**: the nearest Demand/Supply are now the
  nearest OPEN zones *on the page timeframe*, not candidates gathered across d1/h4/h1/m15.
- **Higher Timeframe Alignment is the deliberate exception.** It stays multi-timeframe (Daily / 4H /
  1H) — a higher-timeframe *context* summary shown as a per-timeframe direction, not an execution
  reading, so it does NOT follow the page timeframe. It is the one section on the card that is
  intentionally cross-timeframe (§8.2). The *selected*-timeframe directional read is a separate line,
  **Current Structure (<tf>)**, which does follow the chart.
- **UI shows, never selects.** The card states the current timeframe informationally — "15 Minute
  Structure" / "Viewing: 15 Minute" — never a selector. A trader thinks *"I changed the chart to 5
  minutes,"* never *"I changed the Price Structure timeframe."*

**The mental model — the chart is the workspace; every card is another view of the same context:**

```
Chart  (instrument = NIFTY, timeframe = 15m)
        ↓
MarketContext { instrument, timeframe }
        ↓
Price Structure · Liquidity · Opportunity · Market Summary · Evidence · Chart Overlays
        (all read the identical context; change the chart timeframe → all update)
```

**Engineering implications (for the build, not frozen here):**

- `MarketContext` gains a `timeframe`, resolved from the chart's selected timeframe. The existing
  chain expiry/capture pinning is unchanged and orthogonal — chain-based cards (Header, Option
  Structure, Liquidity's OI side) have no timeframe dimension; candle/structure cards do. See
  `docs/architecture/MARKET_CONTEXT.md` (that doc gains the timeframe dimension when this is built).
- `PriceStructureReadModel` takes the page timeframe for its execution fields (replacing the fixed
  `DETAIL_TF = 'm15'`); Price Position scopes to that one timeframe; Bias keeps its fixed d1/h4/h1/m15
  vote.
- Structure facts exist only for m1/m15/h1/h4/d1 today (no m5/m3/m30 — §4/§10). Selecting a chart
  timeframe with no structure facts yields the honest empty state ("no structure computed for 5m"),
  never a fabricated reading — the honesty rule already in §1.

---

## 0 · Two corrections made before designing

A spec written straight from the brief would ship two problems. Fixing them first, because they
change the shape of everything below.

### 0.1 · "Buy / Sell / Wait" cannot be a field this page renders

Every engine doc in this repo enforces the same rule, and each enforces it with a
forbidden-vocabulary test, not just a comment:

> `docs/LE-1_LIQUIDITY_ENGINE.md`: *"LE makes no market calls, no advice, no predictions."*
> `docs/OE-1_OPPORTUNITY_ENGINE.md`: *"OE makes no market calls, no advice, and no grade."*
> `docs/MK-1_MARKET_STRUCTURE_COACH.md`: *"It makes no market calls."*
> `docs/MARKETS_INSTRUMENT_COCKPIT.md`: *"It makes no market calls and issues no instructions."*

A literal "Buy / Sell / Wait" field is a market call issued by the app — the exact thing every
sibling engine was explicitly redesigned to *not* do (`MARKETS_INSTRUMENT_COCKPIT.md` §11 records
the CTO reframe of a "longs/shorts favorable" traffic light into a descriptive, personal one, for
this precise reason: *"a market call is advice — regulatory and trust risk — and violates the
descriptive invariant."*). The brief itself invites this correction ("do not assume this is final
— evaluate and improve it").

**Fix:** the flow in §2 still ends where the brief wants it to end — at the moment the trader has
everything they need to act — but the page states a **readiness state**, not an instruction:
`Confirmed` / `Building` / `Not Yet`. The trader still pulls the trigger. The page's job stops one
step earlier than the brief's example: at "here is what is true right now," never at "here is what
to do."

### 0.2 · Most of "LTF Confirmation" already exists — this is a wiring/UI job, not a new engine

Two pieces of already-built, already-tested machinery answer most of §7's "lower timeframe
confirmation" step:

- **`PlaybookCatalog`** (`app/Domain/MarketData/Structure/Strategy/PlaybookCatalog.php`) — four
  house playbooks already expressed as pure fact-query conditions: `BOS + FVG Momentum`,
  `Bullish Order Block Retest`, `Bearish Order Block Retest`, `CHoCH Reversal`. Code-as-config —
  adding a fifth is authoring a definition, not writing an engine.
- **`LiveStrategyEvaluator`** (`.../Strategy/Live/LiveStrategyEvaluator.php`) — evaluates a
  playbook's entry conditions against the latest facts **right now**, tri-state per condition
  (`met` / `not-met` / `no-data`, so a missing feed never masquerades as "not met"). Its own
  docblock: *"This is NOT a market call: it evaluates the trader's OWN predefined rules."* — i.e.
  it already complies with §0.1. It reuses the identical `CrossEngineConditionRouter` path the
  backtester uses, so a live read and a backtested one can never disagree.

**Consequence for this spec:** V1's confirmation step (§8) is "surface `LiveStrategyEvaluator`
output for the house playbooks," not "invent a confirmation engine." This is the single biggest
reason V1 is smaller than the brief's structure implies.

---

## 1 · Purpose of the page

**Not** analytics, not engine statistics, not detector counts.

**The trader's objective, first and always:** *"Where does price sit right now relative to the
nearest demand and supply zone?"* (the Governing Principle, above). Everything past that —
*"Is there a structural reason to act on that position, and if not yet, what exactly am I waiting
for?"* — is the secondary question this page also answers, but never at the cost of the first one.

**What decision this page supports:** the decision to move from *ignoring* an instrument to
*preparing* for it — and, once a house playbook confirms, the decision to move from *preparing* to
*acting*. It does not decide direction, size, or timing on the trader's behalf; those stay the
trader's (§0.1). It is one input among the page's other live sections — Liquidity (§5, confluence),
Evidence (§6, the factual synthesis across engines), Opportunity (§7, setup staging) — not a
replacement for them.

**What it intentionally hides:**
- Raw engine bookkeeping (fact counts, detector versions, derivation-run ids) — moved to
  Developer Facts (§3, existing Section 12).
- Every open zone *beyond* the nearest Demand and nearest Supply — the mandatory pair always shows
  (however far away, flagged near/far, §5), but a third or fourth zone further out is noise the
  Governing Principle doesn't require; it stays one click away (§10 #5).
- Filled/mitigated history on the primary surface — a zone the market has already resolved isn't
  something to act on (§5).
- Structure on timeframes with no facts yet for the instrument — an empty row reads as "not
  computed," never a fabricated "neutral."

---

## 2 · The Structure Decision Flow

The brief calls this a "Decision Spine." TradeGenome already has a **frozen** Decision Spine
(`docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`: Day → Focus → Trust → Trigger → Self) that is the
primary navigation of the whole product and outranks any single engine. Reusing the name here would
collide with it, so this document names its flow **the Structure Decision Flow** and states its
place on the real spine plainly: it is what the **Trust** and **Trigger** beats look like,
concretely, for the Price Structure engine. (`CLAUDE.md`'s own beat mapping already says as much:
*"Trust = structure facts + Journal edge · Trigger = live condition eval."*) It is a zoom-in, not a
rival framework.

### The flow (revised from the brief's example, then re-ordered for the Governing Principle)

```
1 · Price Position        UNCONDITIONAL. Nearest Demand zone + nearest Supply zone relative to
     (Demand / Supply)    current price — both, always, regardless of bias. The one line that
                          never waits on anything else to resolve.
        ↓
2 · Bias                  Higher-timeframe direction agreement (Daily / 4H / 1H) — an annotation
                          on Price Position ("bias favors the Demand side"), not a gate on whether
                          a zone is shown. A flat or conflicted bias still leaves §1 answered.
        ↓
3 · Liquidity confluence  Does the nearer of the two zones coincide with a Liquidity-card level?
                          (swing/session/prev-day high-low, round number, OI wall) — cross-
                          reference, §5's existing card
        ↓
4 · Structure Event       Has price actually broken structure at/through that zone (BOS / CHoCH),
                          or is it still just geometry nobody has traded into yet?
        ↓
5 · Confirmation          Does a house playbook's entry condition set read "met" right now on the
                          execution timeframe? (LiveStrategyEvaluator, §0.2)
        ↓
6 · Readiness state       Confirmed / Building / Not Yet — descriptive, never an instruction (§0.1)
```

**What changed, and why (two passes — the brief, then the Governing Principle):**

| Version | Step | Why |
|---|---|---|
| Brief → v1 | "Important Zone" → **Zone**, ranked by proximity + bias agreement | "Important" is a judgment call the engine can't defensibly make; "nearest, in-bias, still open" is a fact. |
| Brief → v1 | "Liquidity" (unqualified) → **Liquidity confluence**, a cross-reference to §5's existing Liquidity card | Price Structure has no liquidity detectors of its own (`FactType` registers only `swing.*` / `structure.*` / `imbalance.*` / `orderflow.*`, no `liquidity.*` yet) — liquidity lives in a separate engine already shipped as Section 5. This step must not duplicate it. |
| Brief → v1 | "FVG / Order Block" folded into **Zone** | A zone *is* an FVG or an Order Block; listing it twice split one concept into two flow steps. |
| Brief → v1 | — (new) **Structure Event** | The brief's flow jumps from zone to confirmation with nothing verifying price actually *interacted* with the zone. Geometry a candle never touched isn't a live setup. |
| Brief → v1 | "Buy / Sell / Wait" → **Readiness state** | §0.1. |
| v1 → v1.1 (Governing Principle) | **Zone** (bias-filtered, one-sided) → **Price Position** (unconditional, two-sided: Demand *and* Supply), promoted to step 1 | v1 only surfaced a zone *in the bias direction* — so a flat/conflicted bias produced no zone at all, and the page had nothing to say. That violates "always answer." Price Position no longer waits on Bias; Bias moves to step 2 as an annotation on it. |

---

## 3 · Information Hierarchy

Four tiers. Every field on the current card (`price-structure-card.blade.php`) is placed below;
new fields this spec introduces are marked **(new)**.

| Tier | Meaning |
|---|---|
| **Always visible** | On the card with no interaction. The trader sees it in the first glance. |
| **Visible when relevant** | Rendered only when it applies to the current state — absent, not blank, when it doesn't. |
| **Hidden by default** | One click away (an expand), for the trader who wants the detail behind the headline. |
| **Developer / Validation only** | Inside the existing Section 12 (Developer Facts) panel. Not a trader surface. |

| Field (current) | New tier | Reasoning |
|---|---|---|
| Price Position — nearest Demand zone + nearest Supply zone, price/distance from spot for each **(new, replaces "Zone")** | **Always visible, unconditional** | The Governing Principle. Flow step 1. Renders even with no bias, no structure event, no confirmation — the one row this page is never allowed to have nothing to say for. |
| Trend, per timeframe (d1/h4/h1/m15) | **Always visible** — reframed as **Bias** | Flow step 2. Presented as one bias statement with per-TF agreement/conflict called out, and — since the Governing Principle rewrite — as an annotation on Price Position ("bias favors the Demand side") rather than a gate deciding whether a zone shows at all. |
| Latest Swing | **Hidden by default** | Reference data for *why* a level is a level — useful on demand, not a headline. |
| BOS / CHoCH (latest) | **Visible when relevant** — reframed as **Structure Event** | Flow step 4. Only shown when it postdates the nearer Price Position zone's formation (i.e., it's the event that makes that zone live); otherwise it's stale history, not a decision input. |
| Trend Strength ("N consecutive bullish") | **Visible when relevant**, relabeled | `docs/market/LATER_IMPROVEMENTS.md` already calls for Weak/Moderate/Strong labels with the raw count moved to Developer Facts — this spec adopts that decision as-is; no new call needed here. |
| **Active FVG count** | **Developer / Validation only** | A count is an engine statistic, exactly the brief's complaint. The *individual* nearest active FVG becomes half of **Price Position** (new field, above) — the count alone answers nothing a trader asked. |
| **Filled FVG count** | **Developer / Validation only** | A resolved zone is not an action input. Keep the count for validation; drop it from the decision surface entirely (not even hidden-by-default — it doesn't belong there at any tier). |
| **Active Order Block count** | **Developer / Validation only** | Same reasoning as Active FVG count; nearest active OB is the other half of **Price Position**. |
| **Mitigated Order Block count** | **Developer / Validation only** | Same reasoning as Filled FVG count. |
| Liquidity confluence flag on the nearer Price Position zone **(new)** | **Visible when relevant** | Flow step 3; a read-only cross-reference into the Liquidity card's existing output, not a new detector. |
| Playbook confirmation — per house playbook, condition-by-condition met/not-met/no-data **(new)** | **Visible when relevant** (shown once Price Position + a Structure Event exist; otherwise "nothing to confirm yet") | Flow step 5, via `LiveStrategyEvaluator` (§0.2). |
| Readiness state **(new)** | **Always visible** | Flow step 6; the card's single-line summary. |

---

## 4 · Timeframe Responsibilities

> **Amended 2026-07-25** (see "Page Timeframe — one selector, one context" above): the *execution*
> timeframe is no longer fixed at h1/m15 — it is the **page timeframe the trader selected on the
> chart**, and every execution field follows it. The roles below describe each timeframe's meaning;
> which one drives the execution fields is now the chart's selection, not a hard-coded assignment.
> Bias remains the fixed multi-timeframe reading (d1/h4/h1/m15).

Grounded in what the engine actually derives today — five timeframes hold facts in production
(`structure_facts`, current counts: `d1` 918 · `h4` 3,221 · `h1` 2,766 · `m15` 2,580 · `m1` 1,588;
no `m5` facts exist yet — see the open decision in §10).

| Timeframe | Role | What it answers |
|---|---|---|
| **Daily (d1)** | Structure timeframe | The multi-session frame. Changes rarely intraday; sets which direction is even worth looking at today. |
| **4 Hour (h4)** | Structure timeframe | Confirms or challenges the daily frame within the week. Two structure timeframes agreeing is the strongest form of Bias (flow step 2). |
| **1 Hour (h1)** | Decision timeframe | Where Price Position's Demand/Supply zones (flow step 1) are actually marked — the FVGs/Order Blocks a trader plans a session around live here. |
| **15 Minute (m15)** | Decision timeframe (refinement) | Sharpens the h1 zone's edges and is where the currently-shipped card's Structure/Smart-Money detail already computes (`PriceStructureReadModel::DETAIL_TF`) — kept as the refinement layer, not repurposed as the trigger. |
| **1 Minute (m1)** | Execution timeframe | Where flow steps 4–5 fire: the Structure Event (BOS/CHoCH) that proves price actually reached the zone, and the playbook confirmation candle. |
| *5 Minute (m5)* | *Not yet derived* | The brief's example workflow implies a 5m confirmation layer between m15 and m1; the engine doesn't produce it today. See §10 — this is a product decision (derive it, or formally assign m1 to both "confirm" and "execute"), not something this spec can silently resolve. |

---

## 5 · Zone Strategy

**"Zone" now means two named things, per the Governing Principle:** the nearest **Demand** zone
(a bullish FVG or Order Block, below or at price) and the nearest **Supply** zone (a bearish one,
above or at price). Both are shown together, always — this section's rules govern *which* FVG/OB
qualifies as *the* nearest Demand or Supply, not whether to show one at all.

**Should all FVGs be shown?** No. A zone qualifies as a Demand/Supply candidate (not the Developer
Facts count, which keeps everything) when **all** hold:
1. It is still open — no lifecycle fact (`imbalance.fill` / `orderflow.mitigation` /
   `orderflow.invalidation`) points at it. Same "open" definition the engine already uses
   (`lifecycle_of`) — no new state model.
2. It sits on a Structure or Decision timeframe (d1/h4/h1/m15, §4) — an m1 FVG is confirmation
   noise, not a zone to plan around.
3. Direction determines the side: bullish → Demand candidate, bearish → Supply candidate. The
   nearest qualifying candidate on each side is shown — no proximity cutoff excludes it, because
   the Governing Principle requires an answer even when the nearest zone is far away. Distance is
   *displayed and flagged* (near/far, threshold an open decision, §10), never used to hide the
   zone entirely — that would recreate the old failure mode of the page having nothing to say.

**Should all Order Blocks be shown?** Same tests, same reasoning — Order Blocks and FVGs are both
"Zone" in flow terms (§2) and follow one shared rule, not two.

**Should mitigated zones remain visible?** Not as the current Demand/Supply answer. They may still
render faintly on the chart (§6) for context — the engine already draws a filled/mitigated zone's
right edge at its lifecycle-close fact (`PriceStructureOverlayProvider`) — but a resolved zone
cannot be *the* nearest Demand or Supply; the read model walks past it to the next open one.

**How many active zones should exist?** Exactly two on the primary surface, unconditionally —
nearest Demand, nearest Supply. That count is no longer an open product call; it's set by the
Governing Principle. What *is* still open (§10) is how many *additional* zones (a "next Demand,"
a "next Supply") appear one click away, beyond the mandatory pair.

**How should overlapping zones behave?** Merge into one entry, per side. When an FVG and an Order
Block occupy overlapping price ranges on the same side, two independent detectors agreeing on a
range is itself a fact worth surfacing (a *stronger* zone) — shown as one confluence entry tagged
with both origins, never as two separate rows competing for the trader's attention.

---

## 6 · Chart Philosophy

The chart (Section 11, `MarketChart` — Sprint 8–10) already renders Price Structure zones via
`PriceStructureOverlayProvider`, and today it draws **every** fact in the visible window
unfiltered. These rules apply to that overlay going forward (an engineering follow-up, not this
document):

- **Maximum active zones on canvas:** the same cap as §5's decision-surface cap — the chart must
  not show more structure than the card does; a trader who declutters the card and then sees ten
  more zones on the chart has learned nothing.
- **Priority rule:** zones nearer to current price render at full opacity; farther zones fade. Pure
  a function of existing `priceHigh`/`priceLow`/spot distance — no new fact, a rendering rule only.
- **Visibility rule — corrected for the Governing Principle:** the nearest Demand and the nearest
  Supply zone **both** render by default, regardless of bias — the chart must never hide the side
  of the market the Governing Principle requires an answer for. (v1 of this section proposed
  hiding counter-trend zones by default; that's wrong the same way the old bias-filtered Zone step
  was — bias no longer gates *whether* a side shows, only how it's annotated.) Zones *beyond* the
  mandatory Demand/Supply pair may still be bias-filtered by default with a toggle to reveal them —
  that decluttering applies to the extras, never to the mandatory two.
- **Zone lifetime:** governed entirely by the engine's own lifecycle facts. No independent UI-side
  expiry timer — a zone stays live until the engine says it's filled/mitigated/invalidated, exactly
  as it does today.
- **Removal rule:** a zone leaves the decision *list* (§5) the instant its lifecycle-close fact
  lands. It may still linger, faintly, on the *chart* as historical context (current behavior) —
  the list and the canvas are allowed to disagree on "still worth looking at" vs. "still worth
  remembering happened."

---

## 7 · Trading Workflow

The real path, start to trade, naming the actual pages/sections involved:

```
Open /admin/markets/{symbol}
        ↓
Header (§1) confirms instrument is live, session open
        ↓
Price Structure card states Price Position — nearest Demand at X, nearest Supply at Y,
distance from spot to each. Always renders; this is the first thing the trader reads.
        ↓
Bias is read alongside it — d1/h4/h1 agree, or don't — annotating which side, if either,
the higher timeframes favor
        ↓
Liquidity card (§5, existing) cross-checked for confluence at the nearer of the two zones
        ↓
                    ·  ·  ·  wait  ·  ·  ·
   (Price Position keeps answering "where am I" the whole time; the page is never empty —
    it just hasn't reached a Structure Event or Confirmation yet)
        ↓
Structure Event fires — BOS/CHoCH lands at/through the zone in play
        ↓
Playbook confirmation ticks — a house playbook's entry conditions read "met"
        ↓
Readiness state: Confirmed
        ↓
Trader executes their own trade via the existing Execution flow
(plan → open, docs/DL-1_TODAY_COCKPIT.md — this page does not place trades)
        ↓
Trade Replay / Journal close the loop later (the Self beat of the frozen spine)
```

This page's job ends at "Confirmed." Everything from execution onward is the platform's existing
Execution domain, unchanged by this spec.

---

## 8 · V1 Scope

**V1 ships only what a trader needs to reach a Readiness state.** Grounded in what already exists
per §0.2 — this is smaller than a naive reading of the brief because most of the hard part is
already built.

**In scope:**
1. **Price Position** — nearest open Demand zone + nearest open Supply zone (§5's rules), each with
   price range, type, and distance from spot. **Non-negotiable, unconditional** — the one element
   of V1 that must render every time the page loads with any structure facts at all, independent of
   whether anything below it resolves. Replaces the four raw counts entirely on the primary surface.
2. **Higher Timeframe Alignment** (was "Bias") — d1/h4/h1 trend agreement, reusing the engine's existing "direction of the most recent
   break" logic (`PriceStructureReadModel::trendFor`), re-presented as one statement instead of
   three independent rows, and as an annotation on Price Position rather than a precondition for it.
3. **Liquidity confluence flag** — a read-only check against the existing Liquidity card's output
   for the nearer Price Position zone. No new detector.
4. **Structure Event** — latest BOS/CHoCH, shown only when it's the event that makes the relevant
   Price Position zone live (not stale history).
5. **Playbook confirmation** — `LiveStrategyEvaluator` output for `PlaybookCatalog`'s four house
   playbooks, tri-state per condition. §10 asks whether V1 watches all four at once or the trader
   selects one.
6. **Readiness state** — Confirmed / Building / Not Yet.
7. **Developer Facts (existing Section 12)** absorbs the four raw counts this spec removes from
   the primary surface — moved, not deleted; nothing the current card computes is lost, only
   relocated to where it belongs.

**Explicitly deferred (not V1):**
- User-authored custom playbooks (V1 = house playbooks only; see V2).
- The `m5` timeframe (not derived yet — §10).
- Alerts/notifications when a Zone is reached or a playbook confirms (V2).
- Per-playbook historical win-rate shown beside the live confirmation (V2 — the backtester exists
  but wiring its output into this card is new surface, not reuse).
- Any AI narration or "why" explanation (V3, explicit exclusion per the brief).
- Cross-instrument scanning ("show me every instrument near a Zone right now") — this page stays
  single-instrument.

---

## 9 · Future Roadmap

| Phase | Adds |
|---|---|
| **V1** | §8, above. Reuses existing engine output end to end; no new detection, no new persistence. |
| **V2** | `m5` timeframe (if §10 decides to derive it) · zone-reached / confirmation alerts (new allowlisted `workflow_events` type, per the existing `WorkflowEventRecorder::EVENTS` discipline) · user-defined custom playbooks via the Strategy Compiler (a small, concrete on-ramp toward closing the 2026-07-21 audit's "0 strategy_definitions in production" gap) · per-playbook historical win-rate/expectancy surfaced beside the live confirmation (reuses `FactBacktester`) · Liquidity engine persistence (currently derive-on-read per the audit — needed before "how did zones like this resolve historically" is answerable). |
| **V3** | AI narration of *why* a Zone or confirmation matters (must still pass the forbidden-vocabulary/no-market-calls discipline — an AI layer doesn't get an exemption §0.1 denies everything else) · fused Price + Option structure Trust reading (the "moat" pattern `CLAUDE.md` already names: structure × execution × outcome) · portfolio/multi-instrument structure scanning · Salience Engine integration so a confirmed Zone can interrupt the trader's attention on its own, under the same disclosed-rule discipline as the Option Structure side. |

No AI feature appears in V1 or V2, per the brief's explicit instruction.

---

## 10 · Open decisions for product review

Four things this spec cannot responsibly freeze on its own — each needs an explicit owner call
before engineering scopes V1:

1. **Readiness-state naming** (§0.1) — confirm `Confirmed / Building / Not Yet` (or propose
   alternates) before it's built into the card and the vocabulary guard.
2. **Near/far labeling threshold for Price Position** (§5) — the Governing Principle settled
   *whether* Demand/Supply always show (yes, unconditionally); what's still open is the
   percentage-of-price or ATR-scaled band that decides whether a shown zone gets flagged "near" vs
   "far," so a trader isn't misled into treating a distant zone as imminent. Recommend a short
   calibration pass against real NIFTY data (11,073 facts already in `structure_facts`) rather than
   picking a number now, the same discipline the Option Structure archetype bands went through
   before they were allowed to surface.
3. **Playbook scope for V1's confirmation step** — watch all four house playbooks simultaneously,
   or require the trader to select one to watch per session? Recommend one-at-a-time: it keeps the
   Readiness state a single, unambiguous line rather than four parallel confirmation trackers on
   one card.
4. **`m5` timeframe** (§4, §8) — derive it now (extends `DetectionOrchestrator` to a timeframe it
   doesn't currently run), or formally assign `m1` as both the confirmation and execution
   timeframe for V1 and revisit only if trader feedback asks for a slower execution cadence.
5. **How many zones beyond the mandatory Demand/Supply pair** (§5) appear on request — a "next
   Demand"/"next Supply" one click away, or none until V2? The mandatory pair itself is no longer
   an open question; only the extras are.
