# TX-2 · Beat #2 — FOCUS (FROZEN)

> **Trader Experience series (TX). Beat 2 of 5 of the Decision Spine**
> (`docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`): **Day → Focus → Trust → Trigger → Self**.
>
> **STATUS: FROZEN — 2026-07-05.** Do not touch, reopen, or redesign this beat unless **real user
> feedback proves it is failing.** Design-iteration on Focus is closed. Wording/layout may be
> implemented faithfully; the definition, discipline, and boundaries below are frozen.

---

## The one question it answers

> **"Which opportunities are currently Ready, Building, or Quiet?"**

Focus is the **market's opportunity board** across the trader's own setups. It answers *what
deserves attention right now* — and nothing else. It never touches positions, P&L, or account
state; those are **responsibilities**, which belong to **Self (Beat #5)**. The clean axis:
**Focus = the market's opportunities · Self = the trader's responsibilities.**

**On-screen heading:** **"Opportunity Board"** (acceptable alternative: "Current Opportunities").
Deliberately *not* "which opportunities are live" — that phrasing collides with the READY state.

## Design principle — an Attention Engine on a standing landscape

Focus is an **Attention Engine, not a strategy-status list.** But attention is a *layer* on top of
a **standing answer** — never a replacement for it. Two layers:

- **Layer 1 — the standing landscape (stateless).** Every opportunity classified and ranked
  *right now*, from current facts, needing zero memory of any prior visit. This is the answer to
  the question, and it reads identically for a first-time visitor, a returning visitor, and someone
  who just switched devices.
- **Layer 2 — the change badge (session-anchored, not visit-anchored).** Recency rides on the
  *item's own change history against the session clock* — never on "since you last looked" — so it
  is device- and visitor-independent.

## Three states

- **READY** — all of this opportunity's conditions are present.
- **BUILDING** — some present, not yet all.
- **QUIET** — conditions absent.

Ranked **Ready → Building → Quiet**. **Quiet opportunities are kept on the board** (so a cold
visitor sees the full picture) but **may collapse** into a compact row to keep the glance tight.

## Change layer — two badges, and silence

- **NEW** — became Ready, or newly appeared as Building, within its recency window.
- **UPDATED** — an opportunity already on the board changed within its recency window (Building
  progressed, or Ready reverted).
- **no badge** — unchanged. **Silence is the indicator.** Nothing labels "unchanged"; the absence
  of a badge says it.

### Strategy-aware recency (frozen rule)
The NEW/UPDATED window is **not fixed wall-clock minutes** — it is **scaled to each opportunity's
own timeframe / holding horizon.** Freshness is measured in the strategy's clock:

- A fast setup (e.g. a 5-minute EMA scalp) stays NEW/UPDATED only for a handful of its own bars —
  a change 90 minutes ago is long stale.
- A slow setup (e.g. a multi-day swing) stays NEW for hours, or into the next session — a
  completion 90 minutes ago is still fresh.

Concretely: window = k × the opportunity's bar interval / holding horizon, parameterised per
strategy family. A swing and a scalp that both "completed 90 minutes ago" carry different badges,
correctly.

## GLANCE (read in under 3 seconds)

> **OPPORTUNITY BOARD**
> - **NIFTY Swing — READY** · conditions complete  `NEW · 12m`
> - **Nat Gas — BUILDING** · forming  `UPDATED · 5m`
> - **NIFTY Scalp — QUIET** · conditions absent
> `[ Explain ▸ ]`

The Ready line pulls the eye; the Quiet line is silent and settles to the bottom (collapsible).
The all-quiet session, legible from a cold open, is itself the "nothing to do" answer:

> **OPPORTUNITY BOARD**
> - Nothing is Ready or Building — all quiet.
> `[ Explain ▸ ]`

## EXPLAIN (behind an explicit tap — fact only)

> **NIFTY Swing — READY, NEW (12m):** all of your defined conditions came into place 12 minutes ago.
> **Nat Gas — BUILDING, UPDATED (5m):** progressed toward readiness 5 minutes ago; not yet complete.
> **NIFTY Scalp — QUIET:** conditions absent this session (no recent change → no badge).
>
> *Ranked Ready → Building → Quiet. Badges mark change against the session clock — scaled to each
> strategy's own timeframe, not your last visit. Mechanical rules, not an opinion.*

## The frozen boundaries

- **Self** owns positions, decision points, risk, readiness — responsibilities, not opportunities.
- **Trust** owns *why* an opportunity is worth it + the trader's edge — Focus never explains, only
  classifies.
- **Trigger** owns the exact entry level / the specific missing condition — Focus stays at the
  READY / BUILDING / QUIET altitude and hands specifics down.
- **Day** owns the frame — Focus assumes it, never re-describes it.

## The frozen design laws (inherited from Beat #1 + Focus-specific)

1. **Answers its one question from a cold open.** Layer 1 is stateless; change only enhances.
2. **Inform, never instruct.** Classifies opportunities by observable readiness + observable
   recency; never "trade this." The ranking is a disclosed mechanical sort, not an opinion.
3. **The "So what?" gate = "deserves a fresh look?"** Only changes that warrant re-engagement get
   a badge; everything else is silent.
4. **Glance first, reasoning behind an explicit expand.**
5. **Legible for all three visitor types** — first-time, returning, device-switch — because the
   standing landscape needs no memory and badges are session-anchored, not visit-anchored.
6. **Do-nothing is first-class** — and here it is literally silence / "all quiet."
7. **Single-purpose** — opportunities only; no account/portfolio state ever.

## The Attention Engine is a platform capability (noted, designed separately)

The NEW / UPDATED recency-and-change stamping is bigger than Focus: it is a reusable capability
that can badge *any* surfaced item from its session-anchored history. **Focus is its first
consumer;** Day and future surfaces may wear the same badges. To be designed as its own capability
when reached — not built into this beat.

## Why TradingView cannot replicate it

TV does not know your setups or their conditions, so it cannot classify *your* opportunities as
Ready / Building / Quiet, cannot rank them, and cannot stamp strategy-aware recency across them —
and it has no notion of *your* opportunity board at all. This is a personal attention layer, not a
chart, and it works statelessly across devices.

## Would Beat #2 alone provide value?

Yes. It is the triage a trader does by hand every session — "of my setups, which are ready, which
are building, which are dead?" — done mechanically, with what-just-changed surfaced and everything
stable kept silent. It directs the session and, through silence, grants permission to wait.

## History

- **2026-07-05** — Frozen. Redesigned across several passes: strategy-status list → Attention
  Engine → standing-landscape-first (stateless, three-visitor legible) → opportunities-only
  (responsibilities moved to Self, resolving the spine's open seam) → two-badge change layer with
  silence. Final approved changes: strategy-aware recency, Quiet kept (collapsible), heading
  renamed to "Opportunity Board." Owner approved and froze; iteration closed pending real user feedback.
