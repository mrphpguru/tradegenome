# Chart Visualization Spec — the 3-Second Read (Design, No Code)

> **Design specification only. No engineering, no rendering technology.** This document is about
> **trader cognition** — how a human eye and brain extract market structure from the chart — not about
> Lightweight Charts, primitives, or draw calls (those live in `CHART_ARCHITECTURE.md`). It is the
> contract every current and future overlay's *visual salience* is judged against.
>
> **Status: FROZEN 2026-07-25.** This is the long-term visual contract; it does not change without a
> recorded product decision. It is implemented in **two deliberate stages** — the philosophy is the
> destination, not the first commit:
>
> - **Stage A (this sprint) — the calm default.** Replace the cluttered default with the minimum that
>   passes the 3-second read: **candles · current price · nearest active Demand · nearest active
>   Supply · Option Walls. Nothing else.** No other zones, no structure segments, no ghosting, no
>   salience scoring, no hover metadata, no layer manager. Success = a trader identifies those five
>   things in three seconds. This is Tiers 0–1 of §3, hard-coded, with the archive simply *not drawn*.
> - **Stage B (later, after live validation) — the philosophy.** Historical toggle · ghosting ·
>   the salience model (§4) · hover metadata · the archive · the layer manager. Layered on only once
>   the calm core proves itself in real market sessions.
>
> Do not implement the whole philosophy at once. Prove the calm default live first.

---

## The one success criterion

> **A trader understands the market structure within 3 seconds of opening the chart.**

Everything below exists to serve that single sentence. If a design choice does not help a trader read
the chart faster, it does not belong. The enemy is not missing information — the engines already have
it — the enemy is **density**. A chart that shows every fact shows nothing.

---

## 0 · Why this exists (the problem, stated plainly)

The detection engines are strong and getting stronger: Price Structure emits FVGs, order blocks,
swings, BOS/CHoCH; Option Structure emits walls, max pain, migration; Liquidity is next. The chart
currently draws **all of it, unfiltered**. Observed on real NIFTY data (2026-07-25): the Price
Structure overlay rendered **100+ zones on the 1h/4h/1d timeframes**, stacking into a near-solid band
of colour (`CHART_TECH_DEBT.md` §3). The rendering was *correct*; the **reading was impossible**.

That is the gap. This spec closes it by deciding, before more overlays are added, **what earns a
pixel** — because the moment Liquidity, Trade Markers, Journal and AI annotations land on the same
canvas without this discipline, the chart becomes unreadable permanently.

This is the same discipline the Option side already adopted (`MK-1_SALIENCE_ENGINE.md`:
*"relevance-never-probability, which facts surface"*). This document extends that principle from the
option chain to the **visual layer** of the whole chart.

---

## 1 · What "understand in 3 seconds" actually means

A trader opening the chart is answering four questions, in this order, pre-verbally:

| # | Question | The visual it maps to |
|---|---|---|
| 1 | **Where is price now?** | The last candle / current-price line — the anchor for everything else. |
| 2 | **Which way is structure leaning?** | Trend/bias — up, down, or balanced — legible from candle shape + the dominant structure, without reading a label. |
| 3 | **What is price bracketed by?** | The **nearest demand below** and **nearest supply above** — the two zones price sits between. This is the spatial twin of the Price Structure card's Price Position. |
| 4 | **Am I at a decision point?** | Is price *at/approaching* one of those two zones (act soon) or in open space between them (nothing yet)? |

That is the entire 3-second job. Notice what is **not** in it: every FVG, every order block, every
wall, the full structure history, exact OI numbers. Those are second-look details, not first-glance
structure. **The 3-second read is four things, and the chart must make exactly those four
pre-attentive** (grasped before conscious effort) and everything else quieter.

---

## 2 · Principles

1. **Calm by default.** The resting state of the chart is near-empty: candles, the current price, and
   the two bracketing zones. Whitespace is a feature. A trader should feel the chart is *waiting*, not
   *shouting*.
2. **One question, one answer.** Each visual element answers one of the four questions. If an element
   answers none of them at first glance, it is not first-glance — demote it (§6).
3. **Descriptive, never predictive.** The chart shows *what is true* (a zone is here, price is N points
   from it), never *what to do* ("buy here"). Salience is about **relevance** (nearest, open,
   actionable), not a market call — the invariant every engine doc enforces. Emphasis ≠ advice.
4. **The chart is the card, spatially.** The nearest demand/supply drawn on the chart **must be the
   same zone** the Price Structure card names — same `MarketContext`, same facts. If the eye and the
   card disagree, trust is gone. The chart is the map; the card is the legend.
5. **Progressive disclosure.** Depth is available, not imposed. The full structure is one hover or one
   toggle away — never on by default.

---

## 3 · The Attention Hierarchy

Every element on the canvas is assigned one of four attention tiers. The tier decides its default
visual weight — not whether the data exists, only how loudly it speaks.

| Tier | Name | Cognitive budget | Default treatment |
|---|---|---|---|
| **0** | **The frame** | Grasped without looking | Candles + current price. Neutral, low-contrast. The stage, not an actor. |
| **1** | **The bracket** | The 2-second read | **Nearest demand + nearest supply.** Full colour, labelled with distance. The *only* elements that "pop." |
| **2** | **The reason** | The 5-second read | The one structure event (BOS/CHoCH) that made the live zone live; a wall/level *only if* price is right at it. Muted until relevant, then present. |
| **3** | **The archive** | On demand | Every other zone, every wall, full structure history, liquidity map. **Hidden or ghosted** by default; revealed by hover or a layer toggle. |

Mapping today's overlays:

| Overlay / element | Tier | Why |
|---|---|---|
| Candles, current price | 0 | The anchor. |
| Nearest open Demand zone | 1 | Question 3. |
| Nearest open Supply zone | 1 | Question 3. |
| The BOS/CHoCH that validated the live zone | 2 | Question 2's "reason," shown when it explains the bracket. |
| Nearest option wall / max pain **iff price is near it** | 2 | A decision point only when price is at it (Question 4). |
| All other open FVGs / order blocks (the other 100+) | 3 | Archive — ghosted/hidden; the density problem lives entirely here. |
| Mitigated / filled zones | 3 | Resolved — historical context at most, never Tier 1–2. |
| Older option walls, full OI ladder | 3 | Second-look. |
| Liquidity map, trade markers, journal, replay, AI (future) | 3 by default | Each earns Tier ≤2 only by the salience rule (§4), never automatically. |

**The rule for new overlays:** an overlay arrives at **Tier 3** and must *earn* promotion for a given
element via §4. Nothing is Tier 1 by virtue of existing.

---

## 4 · The Salience Rule — what earns a pixel

This is the mechanism that turns 100+ zones into 2. An element's visual strength is a function of
three factors, in priority order:

1. **Proximity to price.** Nearer = stronger. Opacity/weight scale with inverse distance to the
   current price. The nearest demand and nearest supply are, by definition, the strongest of their
   kind. Distant zones fade toward invisible.
2. **Openness / liveness.** An *open* zone (no lifecycle-close fact) can be Tier 1–2; a
   *mitigated/filled* one is Tier 3 at most — it may ghost for context but never competes for
   attention. (Same "open" definition the card uses.)
3. **Recency of relevance.** The structure event that *validated the current bracket* outranks
   historical breaks. Old BOS/CHoCH that no live zone depends on are archive.

On top of those, two hard limits:

- **The pair is mandatory and capped.** Exactly the nearest Demand and nearest Supply render at full
  strength — always both, however far (the Governing Principle: the page must always answer "where is
  price relative to demand and supply"). Beyond that pair, a **hard cap** (recommend ≤ 2–3 additional,
  ghosted) — never the full set. The chart must not show more structure than the card
  (`CHART_TECH_DEBT.md` §3 / PD-1 §6).
- **Fade, don't clip.** Distant/older elements fade continuously rather than vanishing at a hard
  threshold, so the trader keeps peripheral awareness without foreground clutter. The threshold that
  flips "near" (labelled, act-soon) vs "far" (present but quiet) is an open calibration (§12), matching
  PD-1 §10.

---

## 5 · Pre-attentive encoding — use the eye's automatic channels correctly

The brain processes a handful of visual channels *before* conscious attention: **colour, position,
size/weight, opacity, motion**. Each must carry exactly one meaning, consistently, or they become
noise instead of signal.

| Channel | Encodes | Rule |
|---|---|---|
| **Colour (hue)** | Semantic role | **One meaning per hue, everywhere (chart AND card).** Green = demand / support. Red = supply / resistance. Amber = the pin (max pain). Neutral gray = context/archive. Colour is never decorative and never a gradient-for-prettiness. |
| **Position** | The anchor relationship | Zones are read *relative to the current-price line*. The bracket (nearest demand below, supply above) is a spatial fact the eye reads instantly — preserve it. |
| **Opacity** | Proximity / liveness | Near + open = solid; far + resolved = faint. The single most important declutter lever (§4). |
| **Size / weight** | Importance | The live bracket is drawn heavier; archive is hairline. Reserve bold for Tier 1. |
| **Motion** | *Change only* | Motion is the most attention-grabbing channel — spend it almost never. A zone that *just formed or just broke* may pulse once; the resting chart is **static**. Never animate for decoration; never poll-flicker the whole overlay. |

**Colour discipline is the highest-value rule here.** Today the chart risks a rainbow (red walls,
green/red zones, amber max pain, blue liquidity, purple CHoCH…). Under this spec, hue is a *closed
vocabulary of roles*: support-ish things are one family, resistance-ish another, the pin its own, and
everything non-actionable desaturates to gray. A trader learns the palette once and reads it forever.

---

## 6 · Default view vs. progressive disclosure

**Default (resting) view — what loads:**
- Candles + current price (Tier 0).
- Nearest demand + nearest supply, labelled with distance (Tier 1).
- The validating structure event, *if* it explains the bracket (Tier 2).
- Nothing else drawn at full strength.

**On hover / crosshair:** the element under the cursor reveals its detail (a zone's OI/intent, a
break's level) — detail comes to the trader on demand, it is not pre-printed.

**On layer toggle:** the trader can turn on "all structure," "all walls," "liquidity," etc. — Tier 3
made visible deliberately. The legend (already prototyped in Sprint 9) is the control surface; default
states come from each overlay's `defaultVisible`, and *most Tier-3 layers default off*.

The principle: **the chart earns the trader's trust by being quiet, then rewards curiosity with
depth.** Never the reverse.

---

## 7 · Consistency contract

- **Chart ⇄ card parity.** The nearest demand/supply on the chart is the identical zone the Price
  Structure card names (one `MarketContext`, one timeframe, one set of facts). Spatial view and text
  view can never disagree.
- **Timeframe coherence.** The chart draws the structure of the **Analysis Timeframe** the page
  selected (PD-1). Higher-timeframe context is an *annotation* (a faint HTF level, a bias tint), never
  a second dense structure layer competing on the same canvas.
- **One colour system** across chart, card, and future overlays (§5). A green in the card means the
  same thing as a green on the chart.

---

## 8 · Anti-patterns (explicitly forbidden)

- **Draw-everything.** Rendering all facts because the engine has them. This is the exact failure
  being corrected.
- **The rainbow.** More than the closed role-palette of hues; colour used decoratively.
- **Label-everything.** A price label on every zone/line. Labels are for Tier 1 (and hover); the
  archive is unlabelled until asked.
- **Motion abuse.** Animating overlays on every poll, flickering, decorative transitions.
- **Competing brackets.** Two "nearest" zones per side, or the chart's bracket disagreeing with the
  card's.
- **The market call.** Any encoding that reads as advice ("buy zone," a directional arrow of intent,
  a green "go"). Salience is relevance, not instruction (§2.3).

---

## 9 · Applying it to what's already on the canvas

Concrete before/after for today's two overlays, so this spec is not abstract:

**Price Structure overlay (Sprint 10) — the density offender.**
- *Today:* every open FVG + order block in the window (100+), all same opacity → solid band.
- *Under this spec:* nearest open demand + nearest open supply at full strength (Tier 1); the BOS/CHoCH
  that validated them (Tier 2); every other zone ghosted or off, revealed via the "all structure"
  toggle (Tier 3). Mitigated zones desaturate. Result: two clear zones instead of a wall of colour.

**Option Walls overlay (Sprint 9).**
- *Today:* call wall, put wall, max pain always drawn as full lines.
- *Under this spec:* drawn, but at Tier 2 weight (context), promoted to Tier 1 emphasis only when price
  is near one (a decision point). Max pain stays the amber "pin." They never out-shout the structure
  bracket.

---

## 10 · How we will know it works (validation, not opinion)

The 3-second criterion is testable — this spec is not "make it prettier," it is a measurable target:

- **The squint test.** Blur the chart (or literally squint). The nearest demand + supply + current
  price should still be the three things you can make out. If the blur is uniform mush, salience
  failed.
- **The 3-second reveal test.** Show a trader the chart for 3 seconds, hide it, ask: "where's price,
  which way is structure, what's it bracketed by?" Target: correct on all three, most of the time.
- **Time-to-first-read.** Instrument (later) how long from chart open to the trader's first
  interaction/decision. Lower is the win.
- **Chart ⇄ card agreement check.** Automated: the chart's Tier-1 zones equal the card's Price
  Position. A mismatch is a bug, not a taste debate.

A design is done when a stranger passes the 3-second reveal test — not when it looks nice to us.

---

## 11 · Phased path (for a later sprint — no code now)

1. **Salience model** — formalise §4 as a scoring function (proximity × openness × recency) the chart
   consumes, mirroring the Option `SalienceEngine`. Decide the near/far threshold from real data
   (calibration, not a guessed number — §12).
2. **Default view** — implement Tiers 0–1 as the resting state; move everything else to Tier 3
   (ghosted/toggle). This alone fixes the density problem.
3. **Colour system** — codify the closed role-palette (§5) as shared tokens used by chart + card.
4. **Progressive disclosure** — hover-detail + the layer toggles wired to salience.
5. **Validate** — run the 3-second reveal test with real traders before adding the next overlay
   (Liquidity). No new overlay ships onto the canvas until it declares its tier and passes the squint
   test.

---

## 12 · Open decisions for product review

1. **Near/far threshold** — the distance (%-of-price or ATR-scaled) at which a Tier-1 zone is labelled
   "near / act-soon" vs "present but quiet." Recommend calibration against the existing NIFTY corpus,
   not a picked number (same discipline as the Option archetype bands, and PD-1 §10).
2. **The additional-zones cap** — beyond the mandatory Demand/Supply pair, how many ghosted extras
   (0, 2, 3?) before "all structure" is a toggle-only reveal.
3. **Higher-timeframe on the chart** — does the HTF context appear as a faint level/tint on the chart,
   or stay card-only? (It must not become a second dense layer either way.)
4. **Motion budget** — is the "just formed / just broke" one-time pulse worth the attention cost, or do
   we keep the chart fully static and signal change only in the card?
