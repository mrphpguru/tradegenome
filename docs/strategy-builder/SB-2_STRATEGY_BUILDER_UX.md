# SB-2 · Strategy Builder UX

> **Status:** Design — principles only, no pixel layouts yet (owner decision 2026-07-14).
> **Spine:** the **visual block builder** (the canonical producer). Natural-language import
> and AI generation are secondary producers of the same IR (§9), deferred.
> **Depends on:** `SB-1_STRATEGY_GRAMMAR.md` (FROZEN 2026-07-14) — SB-2 never changes the
> language; it only designs how a trader *produces* it. Section refs like "§4.2" point at
> SB-1 unless prefixed "SB-2".
> **Read before** designing any strategy-builder screen, the block palette, the
> vocabulary/macro layer, or the debug/replay surface.

---

## 0 · The one law

> **The trader never meets the language.**
> They speak trading; the builder compiles to the IR silently. Every SB-1 primitive must
> have a **trader-native gesture** that produces it, and the primitive's *name* — Collection,
> Variable, Expression, `AGGREGATE`, `SET`, `phase` — **must never appear on screen.**

Every builder that fails does so by leaking its own abstractions: it makes a trader think
about variables, loops, and sets. SB-1 earned the right to be invisible — a small, complete
core means the surface can be *entirely* trader-vocabulary, with the primitives as the hidden
compile target. This doc is the translation layer, not a new model.

Corollary — **the altitude test:** if a trader who has never programmed cannot produce a
block by doing something they already do at their broker terminal, that block is wrong.

---

## 1 · The translation model — gestures compile to primitives

The entire UX is one mapping: *trader gesture → IR node*. This table is the contract; the
rest of the doc elaborates the hard rows.

| Trader gesture (on screen) | Compiles to (SB-1) | Primitive stays hidden as… |
|---|---|---|
| Pick an instrument / "the option chain" / "my watchlist" | an Object (§2.1); a plural pick = a Collection (§4.1) | "a thing you're watching" |
| "only the ones where…" filter on a plural thing | `AGGREGATE`'s `where` (§4.1) | a **filter chip**, not a comprehension |
| "the biggest / most / top 3 …" on a plural thing | `AGGREGATE` op = argmax/top-k (§4.1) | a **ranking phrase** |
| Add a signal ("RSI", "yesterday's high") | a Signal (§2.2), typed (§2.3) | "a number the market gives you" |
| "when X crosses / breaks / is above Y" | a Condition (§2.4) | a **when-row** |
| "and / or / but not" between when-rows | AND/OR/NOT (§2.4) | connector chips |
| "when A happens, then B" | SEQUENCE (§2.4) | an ordered **step list** |
| "the level it swept / the candle before the move" | `SET` bind + later read (§4.2) | the **verb carries it** (see SB-2 §3) |
| "buy / sell / add / close" | an Action (§2.5) | a **do-row** |
| "size to X% / risk ₹Y" | Action sizing, incl. absolute-target (§4.3) | a sizing field on the do-row |
| "every 6 min / at 2pm / on expiry" | schedule Condition (§4.4) | a **timing chip** |
| trade stages ("waiting → in → managing") | a `phase` Variable + guarded rules (§12) | "**stages of the trade**" (SB-2 §7) |

If a gesture in the product doesn't appear in this table, it either maps to an existing row
or it's out of scope — it never means "add a primitive."

---

## 2 · What a trader sees: blocks, not primitives

The canvas is made of **blocks** in trader vocabulary. There are only a handful of block
*kinds*, and each is a costume over an IR node:

- **Watch block** — "what I'm looking at": an Object or a filtered Collection. (*"Nifty
  option chain, only strikes 2% OTM"*)
- **When block** — a condition or a sequence of them. (*"when RSI crosses 60"*, *"when price
  sweeps yesterday's high, then closes back above it"*)
- **Do block** — an action with sizing. (*"sell 1 lot ATM straddle"*)
- **Until block** — the exit conditions (which are just When→Do pairs, §1 of SB-1). (*"until
  2:55pm, or if loss > ₹3,000"*)
- **Stage block** *(advanced, opt-in)* — groups When/Do into a named stage of the trade
  (SB-2 §7).

A strategy on screen reads as the **sentence** from SB-1 §1: *Watch … When … Do … Until …*.
The block palette is organized by that sentence, not by market or strategy type — there is
no "options tab" vs "SMC tab". A trader building an options idea and one building an ICT idea
use the *same* four blocks; only the Signals and vocabulary blocks they reach for differ.

---

## 3 · Answering the six questions (each = a UX pattern)

### Q1 · "Create a Collection without knowing what a collection is"

**Pattern: pick a thing, then narrow it.** Plurality is a property of the *noun*, never a
concept the trader invokes.

- The Watch block offers nouns that are *naturally* singular ("Nifty") or plural ("the
  option chain", "my open positions", "NSE-500 stocks"). Picking a plural noun silently
  yields a Collection.
- Narrowing is a **filter chip** in plain language: *"only the ones where IV > 30%"*,
  *"only strikes near 16 delta"*. Each chip is an `AGGREGATE.where` predicate — but the
  trader is just "filtering a list", which they already do on every screener.
- Aggregation hides inside **ranking/summary phrases** the trader picks from a menu on a
  plural thing: *"the strike with the most OI"* (argmax), *"the 3 most liquid"* (top-k),
  *"total put OI ÷ total call OI"* (offered as a named ready-made: "PCR"). The word "sum" or
  "aggregate" never appears.

Screener strategies (*"any NSE-500 stock breaking yesterday's high"*) fall out for free: the
Watch block is "NSE-500 stocks" + filter chip "broke yesterday's high" → a Collection the Do
block acts on for each.

### Q2 · "Remember a level without creating variables"

**Pattern: the verb carries the memory.** A trader never says "let x = the high"; they say
"when price *comes back to* the level it *swept*." The binding lives inside the verb phrase.

- Verbs that imply a captured reference — *swept, broke, tested, the candle before, the
  level it bounced from* — are offered as **relational phrases**. Choosing *"comes back to
  the swept level"* emits a `SET` at the sweep and a read at the return, with no visible
  variable.
- When a trader genuinely needs a named memory (a counter for martingale), it surfaces as a
  **"remember…" note on a Do block** ("after each loss, remember one more loss") — phrased as
  bookkeeping the trader already does mentally, not as declaring a variable. The word
  "variable" never appears; scope (§8.2, object-owned) is inferred from where the note lives
  (on a trade → trade-scope; on the strategy → strategy-scope).

### Q3 · "Build Hero-Zero in under two minutes"

**Pattern: recipes are editable starting points that *decompile into blocks* — never black
boxes.**

- A **recipe gallery** (Hero-Zero, Iron Condor, ORB, an ICT setup…) seeds the canvas with
  real blocks, pre-filled. The trader lands on an *editable* Watch/When/Do/Until, not an
  opaque preset. This is onboarding *and* teaching — they learn the sentence by editing one.
- Hero-Zero = 4 gestures: instrument (ATM CE+PE) · timing chip (2:00pm, expiry) · do (sell)
  · until (3:00pm). Because a recipe is just pre-placed blocks, "start from recipe" and
  "build from scratch" are the *same* surface — no separate templated mode to maintain.
- Recipes are themselves serialized IR graphs (SB-1 §13) — authored, shared, and versioned
  through the exact same pipeline as user strategies. No special "template" data model.

### Q4 · "Express ICT (and any school) naturally"

**Pattern: a vocabulary layer of named blocks that are pre-composed macros.**

- "Order block", "fair-value gap", "liquidity sweep", "break of structure" appear as
  **first-class When/Watch blocks** in the palette. Each is a **macro** — a saved
  `SEQUENCE`+`SET`+Signal composition (SB-1 §11 rows 11–18) — exposed under the trader's own
  word.
- This is a *named layer* (**SB-2 §5, the Vocabulary Registry**), not hardcoded UI. Adding a
  school = registering phrase→macro entries, never touching the engine. A trader can expand a
  vocabulary block to see/edit the underlying steps ("show me what 'order block' means") —
  transparency without obligation.
- Same mechanism serves indicator traders ("golden cross"), options traders ("short
  strangle"), and portfolio traders ("risk parity") — one vocabulary layer, many dialects,
  one IR underneath. This is the concrete payoff of *not* building per-domain builders
  (SB-1 §13).

### Q5 · "Debug a strategy"

**Pattern: make the invisible machine observable — step, inspect, explain.**

- **Step-through replay:** scrub a historical session bar-by-bar; the active **stage**
  (`phase`) and each When-row light up green/grey as they evaluate. The trader watches their
  logic think.
- **"Why didn't this fire?" inspector:** click any Do block that didn't trigger; it shows
  which When-rows were false at the moment expected, with the live values (*"RSI was 58, you
  needed > 60"*). This is the type system (§2.3) and Condition tree rendered as an
  explanation, not a stack trace.
- **Exhaustiveness/deadlock hints** (from §12.4 static checks) surface as gentle authoring
  warnings: *"nothing happens in the 'managing' stage after 3pm — did you mean to add an
  exit?"* — never as compiler errors.

### Q6 · "Visualize execution"

**Pattern: reuse REF-1A, do not build a second viewer.**

- The REF-1A Replay/Reflection Workspace already renders a typed narrative timeline
  (fills · evidence · signals · journal) on a trade. The builder's "visualize" is the **same
  surface** with the strategy's rule-firings and stage-transitions added as timeline events.
- This unifies *backtest* visualization and *live/journal* replay — a backtested run and a
  real traded run render identically because both are consumers of the same IR (SB-1 §13).
  A trader debugging a backtest and reviewing a live trade learn the same reading.

---

## 4 · Progressive disclosure — simple by default, power on summon

Adopt the MK-1 **Simple / Pro** discipline: never show a primitive until the trader's own
gesture summons it.

- **Simple** shows only Watch/When/Do/Until with plain phrases and recipes. Most retail
  strategies (SB-1 §11 families A/C-basic) never need more.
- **Pro affordances appear contextually**, not as a mode wall: filter chips appear when a
  plural noun is picked; the "stages" view (SB-2 §7) appears only when a strategy has more
  than one clear phase; ranking phrases appear only on collections. The trader grows into the
  power surface by doing, not by flipping a switch.
- **Guided-but-unlimited (from §2.3):** the type system constrains *shape*, never *content* —
  a When-row comparing a price only offers price-typed right-hand sides; an oscillator only
  offers `crosses`. The trader cannot build nonsense, and never sees a type error — they see
  a shorter, correct menu.

---

## 5 · The Vocabulary Registry (named architectural layer)

The single most load-bearing UX component. A registry mapping **trader phrase → IR macro**:

```
"order block"     → SEQUENCE[ SET ob = range(down-candle before impulse); Price returns to ob ]
"golden cross"    → EMA(50) crosses EMA(200) ↑
"PCR"             → AGGREGATE(sum,chain,OI,isPut) / AGGREGATE(sum,chain,OI,isCall)
"short strangle"  → Enter( select CE ≈16Δ sell ) + ( select PE ≈16Δ sell )
```

- **Curated first, community later** — mirrors the closed-vs-open Signal decision (SB-1 §8.1).
  Ship a curated set per school; user-defined and shared macros come later on the same rails.
- Every entry is **expandable and editable** — a macro is never a black box; "show me what
  this means" decompiles it into blocks (this is also how a trader *learns* the language
  without being taught it).
- This is what lets one builder serve options, SMC, indicators, and portfolios without
  per-domain code: the *dialects* live in the registry; the *grammar* is fixed.

---

## 6 · Authoring errors as guidance, not failures

- **No red errors during authoring.** Invalid combinations are simply *not offered* (§4,
  guided menus). Incomplete strategies show as **calm to-dos** ("add an exit to finish").
- **Backtest is the trust surface, not a linter.** The trader validates a strategy by
  *running* it (SB-1 §13 consumers), seeing it fire on real history (Q5/Q6), not by reading
  warnings. The AI producer's mistakes (SB-2 §9) are caught the same way — the same
  validators and backtester the human uses.

---

## 7 · Authoring the state machine without knowing it is one

From SB-1 §12: complex systems are a `phase` Variable + guarded rules — no primitive. On the
surface this is **"stages of the trade."**

- A trader who thinks in phases ("first I wait for the level, then I enter half, then I
  manage") gets a **Stage block** that groups When/Do rows under a named stage. Transitions
  ("move to 'managing' once I'm filled") are plain-language — the `phase` `SET` is invisible.
- Stages are **opt-in and emergent** (§4): a one-shot strategy never sees them; they appear
  when a strategy clearly has ordered phases. Retries, adjustments, and multiple exit paths
  (SB-1 §12.3 systems 1–2) are just *more rows in a stage* — the trader never learns the term
  "state machine."
- Concurrency (grid, portfolio supervisor — §12.3 systems 3–4) surfaces as **"do this for
  each"** (a Collection, Q1) and **"across my whole book"** (a strategy-scope stage) — again,
  no new vocabulary beyond what Q1 already taught.

---

## 8 · The producer pipeline (why this UX generalizes)

Everything the visual builder does is **emit and edit the serialized IR graph** (SB-1 §13).
This has three consequences SB-2 must preserve:

1. **Every edit round-trips through the IR** — there is no builder-only state. The canvas is
   a *view* of the graph; save = serialize; open = deserialize. This is what makes sharing,
   versioning, and AI-editing free.
2. **The builder is one producer among several** — it must not encode anything the IR can't
   hold, or NL/AI producers (§9) and consumers (backtest/live) would diverge from it.
3. **Recipes, shared strategies, and AI output all open in the same canvas** — because all
   are the same IR. "Import a strategy" and "edit my strategy" are one surface.

---

## 9 · Secondary producers (deferred, same IR)

Recorded so the visual-builder design doesn't foreclose them:

- **Natural-language import** — trader pastes an idea in English; an LLM emits the IR graph,
  which **opens in the visual builder for confirmation/edit** (never executed blind). The
  builder is the safety net; the type system + backtest catch the model's errors.
- **AI strategy generation** — trader states a goal; system proposes an IR graph, same
  open-in-builder flow. Highest leverage, sequenced *after* the visual builder proves the IR
  in practice.
- Both are "trading idea → IR" transforms. Their entire trust model is: *land the output in
  the human's builder and run it through the same validators.* No separate execution path.

---

## 10 · Reuse & reconciliation (CTO)

- **Reuse REF-1A** for debug/visualize (Q5/Q6) — extend its timeline, don't spawn a viewer.
- **Reconcile "strategy" with SI-1 + the Decision-Spine Trigger beat** (SB-1 §8.3) *before*
  any builder schema — the Trigger beat is live condition evaluation over the *same* Condition
  engine; the builder must produce what that beat consumes, one definition of "strategy".
- **Derive-on-read** for coaching/journaling consumers — read the graph + fills stamped per
  rule; no parallel analytics store (honors the OV-1 / AN-1 invariant).
- **Follow the product-validation cadence** (DL-1 / MK-1): principles → wireframe/North-Star
  → thin real slice, reviewed at each gate. This doc is the principles gate.

---

## 11 · Open UX decisions (settle before wireframes)

1. **Vocabulary Registry scope for v1** — which schools ship curated (indicators + one
   options set + one ICT set?), and is user-authored deferred? (Ties to SB-1 §8.1.)
2. **How much of a strategy is visible at once** — single-sentence linear canvas vs a
   node-graph. Recommendation: **linear Watch/When/Do/Until for Simple**, reveal a light
   graph only when stages/branches exist. (No pixels yet — flagged for the wireframe gate.)
3. **Recipe set for launch** — the ~6 recipes that cover the most trader intent in the first
   session (Hero-Zero, ORB, one straddle/condor, one ICT, one indicator cross, one
   portfolio). Each doubles as an SB-1 §11 acceptance test.
4. **Debug fidelity** — bar-stepping only, or also a "why didn't this fire" value inspector,
   in v1? Recommendation: ship the inspector — it's the single biggest trust lever (Q5).
5. **First producer + consumer pair to build** — recommend **visual builder + backtest**
   (SB-1 §13): smallest slice that validates the whole foundation.

---

## 12 · Next steps

1. **Settle §11.1–2** (vocabulary scope + canvas shape) — they gate the first wireframe.
2. **Reconcile with SI-1 + Trigger beat** (§10) — one "strategy" definition, before schema.
3. **Wireframe gate** — North-Star for the Simple canvas + the recipe→edit flow (owner to
   provide a PNG or request ASCII drafts; deferred per 2026-07-14 decision).
4. **Thin vertical slice** — one recipe (Hero-Zero) authored in the visual builder, emitting
   real IR, run through backtest, visualized in REF-1A. Proves producer + IR + consumer
   end-to-end (SB-1 §13) on the narrowest path.

---

## 13 · One-paragraph summary

The trader never meets the language. The visual builder is one producer that emits the frozen
SB-1 IR through four trader-vocabulary blocks — **Watch · When · Do · Until** — where every
hidden primitive has a natural gesture: Collections are "pick a list + filter chips",
Variables are verbs that "remember the swept level", state machines are "stages of the trade",
recipes are editable starting points, and schools like ICT are named macros in a **Vocabulary
Registry**. Debug and visualize **reuse REF-1A**. NL import and AI generation are just more
producers of the same graph, landing in the same builder for the human to confirm and run.
Because everything is the one IR (SB-1 §13), the first thing worth building is the narrowest
end-to-end slice: **visual builder → IR → backtest → REF-1A replay.**
