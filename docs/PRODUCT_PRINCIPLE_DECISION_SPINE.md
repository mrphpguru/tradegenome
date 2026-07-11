# TradeGenome — The Decision Spine (FROZEN PRODUCT PRINCIPLE)

> **This is a frozen product principle, not a design doc.** Adopted 2026-07-05. It ranks
> ABOVE any engine, schema, or UI component. Engines and screens are replaceable; this
> ordering is not. Read it before designing any user-facing decision surface, and before
> deciding where a new feature "belongs." Changing this spine is a product-identity change,
> not a refactor — it requires an explicit, deliberate reversal recorded here, never a drift.

---

## The principle

> **Every decision surface in TradeGenome walks the trader down one ordered conversation:**
>
> ## Day → Focus → Trust → Trigger → Self
>
> Each answer is the *premise of the next question*. The trader should be able to close the
> app after a minute — **positioned, not searching** — because there is no gap between the
> beats for doubt to leak into and send them elsewhere for confirmation.

This is the **primary navigation of the product.** It is not a homepage layout; it is the
order in which TradeGenome helps a trader think.

## The five beats

| # | Beat | The question it answers | It resolves to |
|---|------|------------------------|----------------|
| 1 | **Day** | *What kind of day is this?* | The frame — trend/range/expansion, volatility, expiry, event risk, breadth. Colors everything below; commits to nothing. |
| 2 | **Focus** | *What deserves my attention?* | The ranking of the trader's own markets/books for *this* day. Can resolve to **"nothing today."** |
| 3 | **Trust** | *Why should I believe that?* | The evidence: market facts (why the pick is real) **fused with the trader's own record in conditions like this** (why it's worth risking money). |
| 4 | **Trigger** | *What exactly am I waiting for?* | The one live, named condition between watching and acting. Converts belief into a concrete next action. |
| 5 | **Self** | *Am I personally ready to execute?* | The trader-side gate — discipline, risk state, limits. The final permission, independent of the market. |

**The order is the product.** Day before Focus (the frame precedes the pick). Trust before
Trigger (belief precedes action). Self last (the execution gate, checked once everything
market-side is settled). The connective handoffs between beats — *"you won't act on what you
don't believe…", "it isn't a trade yet…"* — are the mechanism, not decoration: they close the
doubt-gaps.

## Where the engines live on the spine

The spine gives every engine built (and planned) a single, unambiguous place. This is why it
resolves a year of engine work into one flow:

| Beat | Powered by |
|------|-----------|
| **Day** | Market Internals / Breadth (MB-1) + Option/Price structure *regime* |
| **Focus** | Strategy Engine (which of my setups fit this day), synthesised over the structure engines |
| **Trust** | Price + Option + Breadth facts (the *why*) **+ Journal/edge** (my record here) — the moat |
| **Trigger** | Strategy Engine, live condition evaluation (`LiveStrategyEvaluator`) |
| **Self** | Journal + the trader's risk configuration |

If a proposed feature cannot name the beat it serves, that is a signal to question the feature —
not to add a sixth beat.

## What "frozen" means operationally

1. **Every decision surface maps to the spine.** The morning home, the daily loop, any future
   "what should I do now" surface renders these five beats *in this order*, or a justified
   subset of them in this order — never a re-ordering.
2. **Every user-facing engine declares its beat.** A new engine's design doc states which beat(s)
   it feeds. "It doesn't fit any beat" is a reason to reconsider, not to extend the spine.
3. **The do-nothing path is first-class.** The spine must resolve gracefully to *"nothing deserves
   your attention today"* — Focus can return empty and the conversation still closes cleanly.
   Protecting a trader from a bad day is a valid, complete outcome of the spine.
4. **The doctrine still governs the words.** Facts only; no buy/sell, no predictions, no
   fabricated confidence. The spine tells the trader *where to spend attention*, never *what
   will happen* (consistent with `MK-1_MARKET_STRUCTURE_COACH.md` §0 and the CI vocab guard).

## What is explicitly NOT frozen

- **Wording, tone, copy** — free to evolve (the owner's point: "not because of the wording").
- **Visual layout, one-screen vs progressive, card vs conversation styling** — free, provided
  the *order of the beats* is preserved and the handoffs remain.
- **Which facts fill each beat** — the salience/selection inside a beat evolves as engines mature.
- **The instruments, the trader** — single-tenant today; the spine is trader-agnostic.

Freeze the **spine and its order.** Keep the **expression** liquid.

## The one seam to resolve before it's truly durable

The spine as written is the **engagement** flow (a flat trader deciding whether to enter). The
trader who is **already holding a position** runs a parallel need — *manage / trail / exit* —
which is not "waiting for a trigger to enter." Two clean ways to keep the freeze robust:

- **(A)** Generalise **Trigger** to *"what's my next action"* — enter *or* manage/exit — so an
  open position's trail/exit condition lives in the same beat; or
- **(B)** Treat position-management as a parallel mode that still reads down the same spine:
  Day (has the frame changed?) → Focus (this is where you're committed) → Trust (is my thesis
  intact — facts + edge?) → Trigger (my exit/trail line) → Self (am I managing per plan?).

Recommendation: **(B)** — one spine, two modes (engage / manage), because it keeps a single
mental model. Resolve this before building the home surface so the freeze doesn't crack the
first time the trader opens the app holding something.

> **RESOLVED 2026-07-05 — neither (A) nor (B).** Open positions, decision points, and
> management are **responsibilities**, and responsibilities live in **Self (Beat #5)**, not in a
> Focus "mode." The clean axis: **Focus = the market's *opportunities*; Self = the trader's
> *responsibilities*.** So there is no manage-mode bolted onto Focus — the holder's needs surface
> in Self. This keeps every beat single-purpose. (Emerged while designing Beat #2.)

## History

- **2026-07-05** — Frozen. Emerged from the "first 30 seconds" product exercise (see the
  conversation design and `docs/task.md` at that date). Owner declared it the primary
  navigation of TradeGenome and directed it be frozen before any further feature work.
