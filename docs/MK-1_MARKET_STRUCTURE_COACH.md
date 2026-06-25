# TradeGenome — Market Structure Coach (MSC)

> **Canonical for the MK-1 · Market Structure Coach (design complete, no code).**
> Read before building any per-instrument structure surface, the Change/Battlefield/
> Migration/Heatmap layers, the Mirror (your-edge-by-structure), or the execution-
> stamping write. Supersedes the earlier "Instrument Cockpit" decision-cockpit framing;
> builds on it. Companion docs: `MK-1_ARCHETYPE_ENGINE.md`, `MK-1_SALIENCE_ENGINE.md`,
> `MK-1_PHASE1_BUILD_PACKAGE.md`. Presentation pass: `MK-1_WIREFRAMES.md`.
>
> **⚠ Reconciled 2026-06-23 (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`).** Primitive definitions
> (walls, ΔOI, clarity) are authoritative in `MK-1_PRIMITIVE_LAYER_V2.md`; Phase-1 archetype
> activation follows the MVA set in `MK-1_ARCHETYPE_VALIDATION.md` §9; capture/refresh cadence
> is **5 min** (live `*/5` scheduler). The north star, doctrine, layers, and moat are
> unchanged. See the change log at the foot of this doc.

---

## 0. The one-sentence north star

> **TradeGenome does not tell traders what will happen. TradeGenome shows the current
> market structure, highlights what changed, and reflects how the trader historically
> performs in similar structures.**

If this principle stays intact through implementation, the product stays differentiated
instead of becoming another options-analytics screen. Everything below serves it.

**The hard doctrine (enforced in review + CI vocab guard):**
- No Bullish/Bearish labels. No market predictions. No buy/sell recommendations.
- No fabricated confidence percentages — never a number we cannot compute.
- **Show facts. Show structure. Show changes. Show the trader's historical edge.**
- **Selection is mechanical and disclosed** — *which* facts surface is decided by the
  Salience Engine's published rule, never by a hidden opinion. (This is the 11th rule that
  keeps "facts only" from being self-deceptive: choosing what to surface is itself a
  judgment unless the selection rule is fixed and shown.)

## 1. What it is

A per-instrument surface (`/admin/markets/{instrument}`) that turns the option-chain
warehouse into **named market structure** (the Archetype Engine) annotated with **the
trader's own edge inside that structure** (the Mirror), with every surfaced fact selected
by a disclosed mechanical rule (the Salience Engine). Time-aware (LIVE → DEBRIEF),
dual-disclosure (`Simple | Pro`). It makes no market calls.

**The moat** is not migration, not heatmaps, not archetypes. It is:

```
Market Structure  +  Trade Execution  +  Outcome
```

No competitor (Sensibull / Opstra / Dhan / Zerodha) can build the Mirror, because none
owns the structure **and** the execution **and** the journal **and** the review loop
simultaneously. The deepest moat is not a feature at all — it is the **accumulating
personal structure→outcome dataset**: every day the trader trades, the buckets densify
and switching cost compounds. Visual features are a 6-month head start; the dataset is the
only durable moat.

## 2. The six trader questions it answers

1. Where is support?  2. Where is resistance?  3. Are they moving?  4. Who is defending?
5. What changed since the last update?  6. How do I historically perform in structures
like this?

## 3. Architecture — Verdict card over five layers

A top **Verdict card** synthesises five fixed slots, sourcing one fact each from the
layers below. The **Mirror is not a side panel** — it fills a Verdict slot *and* annotates
every layer (per §0: every market signal carries a personal annotation or it doesn't ship).

**Render order of the body (the "Where am I?" before "What changed?" rule):**

```
Verdict card (5 slots)
  → ⓪·⁵ Current Structure   (orientation — "where am I?")
  → ⓪   Change Engine        (what changed — now has context)
  → ①   Battlefield          (the detailed ladder)
  → ②   Migration            (the week's arc)
  → ③   Heatmap              (the proof, collapsed)
```

### The Verdict card — five fixed slots

The card has five *semantic slots that always answer the same five questions*; the Salience
Engine decides only *what fills each slot*, deterministically. Never a flat ranked list
(that lets one loud fact crowd the card).

| Slot | Filled by (deterministic rule) | Example |
|---|---|---|
| **STATE** | active archetype + its defining metric | "Compression: 24,700–24,900 · 200pts · narrowing 3 sessions" |
| **CHANGE** | structural event with max \|ΔOI\| since last snapshot | "Call wall −0.4 Cr · 25,000→24,900 · 11:05" |
| **DEFENSE** | near-spot wall with largest \|ΔOI\| + defend/cover + held-sessions | "Put writers adding at 24,700 · held 3 sessions" |
| **WATCH** | the level whose break would **flip the archetype** | "24,700 — if it covers → structure becomes Shelf Breaking" |
| **MIRROR** | your outcome distribution in this archetype, n-gated | "Your compression record: long +0.8R n=12 · short −0.3R n=5" |

The **WATCH slot is the if-then** — and it stays inside the doctrine because the trigger is
phrased about **what the classifier will do** ("if 24,700 covers, the structure becomes
Shelf Breaking"), **not** about what price will do. A factual conditional over our own
model's state, not a market prediction.

## 4. The five layers (each: purpose / inputs / outputs / cadence / decisions / failure / empty / mobile)

### Layer 0.5 — Current Structure ("Where am I?")
- **Purpose:** Orientation — the first body block; the always-on expanded form of the STATE slot. Gives Change its context.
- **Inputs:** Archetype classification, call/put walls, DTE, clarity. Pure read of engine output.
- **Outputs:** Archetype + plain gloss · support · resistance · DTE · gap width · clarity tag.
- **Cadence:** 5 min (archetype under hysteresis — stable).
- **Decisions:** Frame-setting — what structure, what boundaries, how much expiry risk.
- **Failure:** Diffuse → "No dominant structure right now (OI is diffuse)" — never a forced label.
- **Empty:** "Structure not classified yet (awaiting today's first capture)."
- **Mobile:** The hero block — always visible, never collapsed.

### Layer 0 — Change Engine ("What changed since I last looked?")
- **Purpose:** The trigger detector. Two snapshots → ranked diff + accumulating event feed. Most-revisited intraday surface.
- **Inputs:** Current snapshot + two baselines (last 5-min capture *and* session-open); salience scores; archetype at *t−1* vs *t*.
- **Outputs:** headline diff; vitals row (support/resistance/PCR/max-pain before→after); **archetype-transition banner** if the classifier flipped; timestamped event feed (each tagged factual + why-surfaced); "since open | since last refresh" toggle.
- **Cadence:** 5 min; feed accumulates, frozen into the DEBRIEF narrative at close.
- **Decisions:** "Is the structure I planned around still intact, or did it shift while I was away?"; re-entry timing; act-now vs wait.
- **Failure:** Stale feed → "updated HH:MM (X min ago)", grey out past threshold. Missed capture → diff actual last available, label gap. Noise flood → suppress sub-θ. No open baseline → "since open" disabled.
- **Empty:** "No changes yet — baseline set at HH:MM."
- **Mobile:** Collapses to transition-banner + headline diff + one expandable "vitals & feed."

### Layer 1 — Battlefield ("Where are the walls, who's defending?")
- **Purpose:** The spatial snapshot. Renders the active archetype as a price ladder.
- **Inputs:** `OptionChainAnalytics::latestView`, wall detection, per-strike ΔOI, concentration (clarity), spot, archetype; salience to order rows.
- **Outputs:** Vertical ladder (ATM±N, CE/PE OI bars, ΔOI ghost + arrow, defend/cover pill, spot line); wall flags (ceiling/floor + held-sessions); archetype label + defining metric; clarity indicator.
- **Cadence:** 5 min.
- **Decisions:** Level selection for entry/stop/target; "am I capped/floored?"; defense vs abandonment at *my* level.
- **Failure:** Diffuse → bars, **no fake wall flags** + explicit note. Illiquid → wider intervals, no false granularity. No ΔOI baseline → OI-only ladder. Gap move past window → recenter on spot + flag.
- **Empty:** "Structure loads when today's chain is captured (~09:20)."
- **Mobile:** Already vertical — ideal. ATM±3 (vs ±5 desktop), tap-to-expand, sticky spot line.

### Layer 2 — Migration ("Are the walls moving — the week's story?")
- **Purpose:** The temporal arc. The differentiator no broker shows. *(Phase 2.)*
- **Inputs:** `WallMigration` per-session wall strikes + today's live point; gap/compression trend; spot path.
- **Outputs:** Line chart (top + 2nd call/put walls, spot, over sessions); gap trend readout ("250→200→170"); factual migration summary ("resistance −100 / 3 sessions; support flat"); Mirror annotation.
- **Cadence:** Daily (1 point/session) + today's tail live every 5 min.
- **Decisions:** Multi-day bias context; compression/expansion building; positioning trend vs a single snapshot.
- **Failure:** Sparse history → "N sessions (building)". Wall identity jumps → persistence smoothing; if untrackable, **discrete points not a misleading line**. Expiry rollover → mark boundary, never connect across expiries.
- **Empty:** "< 2 sessions — migration building."
- **Mobile:** Summary line *above* the chart (takeaway first); fewer gridlines.

### Layer 3 — Heatmap ("Show me the proof")
- **Purpose:** Full-resolution drill-down for verification. Never the landing view. *(Phase 3.)*
- **Inputs:** `OptionChainHistory` full strike × snapshot series, CE/PE.
- **Outputs:** Grid, rows=strikes, cols=time (intraday) or sessions (weekly), brightness=OI, CE/PE two-tone.
- **Cadence:** 5 min (intraday) / daily (weekly).
- **Decisions:** Verify a wall is real/persistent; catch a migration the summary compressed away.
- **Failure:** Missing snapshots → blank columns, **never interpolated**. Too dense → window ATM±N + "show full".
- **Empty:** "Appears after several captures (needs ≥3 columns)."
- **Mobile:** **Not primary** — collapsed behind "View heatmap", horizontal-scroll, ATM±5 only.

### Mirror — Your Edge (the moat, woven everywhere)
- **Purpose:** Bind every structural fact to the trader's own outcome history in that structure. *(Phase 2 surface; the stamping write is Phase 1.)*
- **Inputs:** Current archetype → `AnalyticsService` outcome distribution conditioned on that archetype, `user_id`-scoped, n-gated. **Key dependency:** executions stamped with archetype-at-entry (see `MK-1_PHASE1_BUILD_PACKAGE.md` §1).
- **Outputs:** MIRROR slot (long/short avg-R + n); expandable "Your edge in {archetype}" panel; DEBRIEF contrarian line ("today's structure was {X}; your executions were {direction}; your record in {X}/{direction} is …").
- **Cadence:** Daily (recomputed EOD; stable intraday).
- **Decisions:** "Is this *my* kind of structure?"; no-trade when edge is thin/negative.
- **Failure:** Thin n → explicit "need Y", **never a fabricated stat**. Legacy unstamped → excluded, "based on N trades since tracking began (DATE)". Selection bias → show full distribution + n. **Conflict with Layer 1 (structure great, your edge negative) → surface both — that contradiction is the apex feature, not a bug.**
- **Empty:** "Building your profile in this structure (n=3 / need 8)."
- **Mobile:** MIRROR slot always visible; deep panel one tap.

## 5. Desktop wireframe (LIVE, Pro)

```
┌──────────────────────────────────────────────────────────────────────┐
│ NIFTY  24,850 ▲0.3%   weekly · 4 DTE        ● LIVE 11:05    Simple|Pro │
├──────────────────────────────────────────────────────────────────────┤
│ MARKET STRUCTURE                                          ⓘ why these  │
│  STATE    ▸ Compression  24,700–24,900 · 200pts · narrowing 3 sessions │
│  CHANGE   ▸ Call wall −0.4 Cr · 25,000→24,900 · 11:05                  │
│  DEFENSE  ▸ Put writers adding 24,700 · held 3 sessions                │
│  WATCH    ▸ 24,700 — if it covers → structure becomes Shelf Breaking   │
│  MIRROR   ▸ Your compression record: long +0.8R n=12 · short −0.3R n=5 │
├───────────────────────────────────┬──────────────────────────────────┤
│ ⓪·⁵ CURRENT STRUCTURE             │ ② BATTLEFIELD            Layer 1  │
│  Compression · 4 DTE              │   25,000 ████ cover ↓  (ceiling)  │
│  Support 24,700 · Resist 25,000   │  ── spot 24,850 ───────────────   │
│  clarity: sharp (68% top-2)       │   24,700 ████ defend ↑ (floor·3d) │
├───────────────────────────────────┤   [ Your edge in compression ▾ ] │
│ ⓪ CHANGE ENGINE          Layer 0  │                                  │
│  ⚡ Roof → Compression  10:40      │                                  │
│  Resist  25,000 → 24,900  ↓       │                                  │
│  PCR     0.92  → 1.08     ↑       │                                  │
│  [ since open | since last ] [▾]  │                                  │
├───────────────────────────────────┴──────────────────────────────────┤
│ ③ MIGRATION   Layer 2     resistance −100 / 3 sessions · support flat  │
│   [ wall lines Mon──Tue──Wed──Thu──Fri(live) + spot path ]            │
├──────────────────────────────────────────────────────────────────────┤
│ ④ HEATMAP   Layer 3     [ View proof ▾ ]                              │
└──────────────────────────────────────────────────────────────────────┘
```

> **Phase-1 note (MVA alignment, `MK-1_ARCHETYPE_VALIDATION.md` §9).** This wireframe depicts
> the mature LIVE surface. In **Phase 1** the *active* STATE archetypes are `at_resistance` /
> `at_support` / `diffuse`; `compression` (shown here) is **shadow-logged until ≥20 sessions**,
> and the MIRROR slot renders only its cold-start form ("n=3 / need 8") until Phase 2. The
> illustration is kept as the design target, not a Phase-1 screenshot.

**Simple view** drops the two-column split: Verdict → Current Structure → Change
(banner+headline) → Battlefield (ATM±3) → Migration summary line. Heatmap behind a link.

## 6. Information hierarchy & the three experiences

**Hierarchy:** Verdict (synthesis) → Current Structure + Change (orientation + trigger) →
Battlefield (detail) → Migration (arc) → Heatmap (proof). Mirror threads through all.

**First-glance (5s):** a returning trader, no scroll, absorbs only the **Verdict card**.
STATE = the structure, MIRROR = is it mine, CHANGE = did it move. The archetype name + the
your-edge value carry the strongest visual weight. If a break just fired, the
**archetype-transition banner is the loudest element** — the one thing that interrupts.

**Active trading (5-min cycle):** refresh → Change Engine recomputes both baselines → if
the archetype transitioned, banner (+ optional push) → vitals redraw before→after →
Battlefield arrows update → Migration tail extends → Verdict slots re-fill by salience. Eye
runs **Verdict → Change**. Hysteresis prevents flicker; Mirror stays steady (daily). The
page earns revisits because CHANGE is always fresh and the trigger is always *named*.

**End-of-day (DEBRIEF):** mode flips at close. Verdict → day-summary ("opened Resistance
Roof → closed Compression"). Event feed → the day's chronological narrative. **The apex
moment:** overlay your trades on the day's structure — "you entered long 11:10 while
structure was Roof Breaking; your record in Roof-Breaking longs is X (n)." Closes the
morning-open / evening-debrief retention bracket.

## 7. Integration with journal & execution records

- **Execution stamping (the enabling Phase-1 write):** at fill time, capture active
  archetype + nearest walls + DTE + clarity as execution metadata, derive-on-read from the
  structure at the fill timestamp. The data that powers Mirror + the DEBRIEF overlay. Spec:
  `MK-1_PHASE1_BUILD_PACKAGE.md` §1.
- **Journal:** structural events pin to a journal entry; DEBRIEF deep-links each trade to
  its **REF-1A replay**.
- **Replay (REF-1A):** the "morning plan vs outcome" panel gains a **"structure at entry"**
  line; reuses `ReplayWorkspaceForTrade` + nearest-capture match.
- **Today cockpit (DL-1):** Verdict WATCH levels + archetype prefill a `TradePlanScenario`
  (the Phase-3 playbook bridge) — cockpit → planning, one click.

## 8. Phase plan

| Phase | Theme | Ships | Quietly accumulates |
|---|---|---|---|
| **1** | **Capture** | Current Structure · Change Engine · Battlefield · **Execution Stamping** · engine built configurable + salience logged | archetype-at-entry stamps + salience component logs + structure events |
| **2** | **Reflect** | Migration · **Mirror** (n-gated) · Weekly Story | — |
| **3** | **Coach** | DEBRIEF · Replay · Structure-at-Entry overlay · Coach Insights · Final Assessment · runtime-editable registry · Heatmap | — |

The through-line: **Phase 1 captures, Phase 2 reflects on what was captured, Phase 3
coaches over the full loop.** Capture-before-surface is why stamping is forced into Phase 1
— it cannot be backfilled for trades taken before the data started accruing. In Phase 1 the
Verdict's MIRROR slot still renders, but only in its honest cold-start form ("building your
profile, n=3 / need 8") — real stats arrive Phase 2.

> **Phase-1 scope reconciliation (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md` §5–6).** Phase 1
> *activates* the 4-archetype MVA set only; the Structure-Events table and the Salience log
> table are **built but not validated** (they accrue meaningful data only once **MSC-0**
> capture continuity holds — gated, not a Phase-1 deliverable to surface). No archetype is
> surfaced to a user until its band constants are calibrated (the surfacing gate).

## 9. Sign-off checklist

**Doctrine (CI-enforceable):** ✅ no Bullish/Bearish, no fabricated %, no predictions, no
buy/sell · ✅ every surfaced fact carries a "why surfaced" salience tag (selection is
mechanical + disclosed) · ✅ salience ranks *relevance, never probability* · ✅ all Mirror
stats n-gated with explicit "need Y" · ✅ derive-on-read; the only user-data write is the
additive execution-stamp columns · ✅ single-tenant `user_id` scoping on personal layers ·
✅ market data ≠ execution data.

**Engineering principles (owner-mandated):** archetypes are **configurable, not hardcoded
in 50 places** (registry); salience is a **logged model, not a truth** (component scores +
weights version persisted for later calibration against attention/action).

**Open calibration values** (need data, not a guess; all config, versioned, post-launch
tunable): emission thresholds θ · salience weights v1 · per-archetype Mirror n-gate.

## 10. Metrics that decide success

- **Near-term (adoption proof):** share of sessions that view a **personal (Mirror)**
  section. If users only consume market structure, we shipped a copyable feature — kill/pivot signal.
- **Long-term (the real win): EDGE IMPROVEMENT RATE** — win rate, expectancy, avg-R, rule
  violations over trailing 30/60/90d. Not "did they open it?" but "did they become better
  traders because of it?" Pre-PMF: longitudinal pre/post-adoption self-comparison; cohort
  A/B only valid at multi-user scale.
- Habit proof: morning-open + evening-DEBRIEF same-day pairs.
- Salience-as-model: did traders click/act on surfaced facts (join salience logs ↔ workflow events)?

---

## Change log — 2026-06-23 reconciliation (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`)

- **Cadence** — every capture/refresh cadence changed `10 min` → **`5 min`** (Layers 0.5/0/1/
  2/3 and §6) to match the live `market:capture-chains */5` scheduler. Mirror stays daily.
- **§5 wireframe** — added the MVA-alignment note: the illustration is the mature target;
  Phase-1 active STATE archetypes are `at_resistance` / `at_support` / `diffuse` (compression
  shadow-logged); MIRROR is cold-start until Phase 2. ASCII art preserved as the design target.
- **§8 phase plan** — added the scope-reconciliation note (4-MVA active; Events + Salience
  log tables built-but-not-validated, gated on MSC-0; surfacing gate on calibration).
- **Header** — primitive definitions re-pointed to `MK-1_PRIMITIVE_LAYER_V2.md`.
- **Intent preserved:** §0 north star + hard doctrine, §1 moat, §2 six questions, §3 Verdict/
  five-slots, §4 layer purposes, §7 integration, §9 sign-off, §10 metrics are unchanged.
