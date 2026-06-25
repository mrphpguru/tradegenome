# TradeGenome — Salience Engine (MSC)

> **Canonical for the Market Structure Coach salience rule.** Read before changing how the
> Verdict card / Change feed / Battlefield decide *which* facts to surface, or before
> retuning the salience weights. Companion to `MK-1_MARKET_STRUCTURE_COACH.md` and
> `MK-1_ARCHETYPE_ENGINE.md`. Logging data-model lives in `MK-1_PHASE1_BUILD_PACKAGE.md` §3.
>
> **⚠ Reconciled 2026-06-23 (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`).** The §3 components are
> now **band-relative** and consume `MK-1_PRIMITIVE_LAYER_V2.md` (full-board normalisation
> inherited the same far-OTM dilution bug PL-v2 fixed); cadence is **5 min** (matches the live
> `*/5` scheduler). Original intent — relevance-never-probability, fixed slots, logged-model —
> is unchanged. See the change log at the foot of this doc.

---

## 1. Why a salience rule exists — it plugs the doctrine's one hole

The doctrine forbids fabricating *certainty*, but a card can only show ~4 facts out of
hundreds. **Which** 4 you surface is itself a judgment — headlining "compression forming"
over "PCR flat" is a soft directional nudge wearing a fact's clothes. "We only show facts"
is self-deceptive unless **selection is mechanical and disclosed**. The Salience Engine is
that mechanism: a fixed, published rule that ranks facts by decision-relevance, identically
every render. Same inputs → same selection. Selection becomes auditable, not opinion.

## 2. The cardinal guardrail — relevance, never probability

**Salience ranks *relevance*, never *probability*.** It says "this fact is the most
decision-relevant on the board", never "this is most likely to happen". If magnitude is
allowed to leak into a likelihood reading, salience becomes a backdoor confidence score and
the doctrine is violated. This distinction must be stated in code and covered by the
forbidden-vocabulary guard.

## 3. The salience score (orders the Battlefield + drives the event feed)

For any level, a normalised weighted sum, weights **frozen per release and published**:

```
salience(level) =
    0.25 · proximity      proximity = 1 − min(1, |spot−strike| / halfChannel)
                          halfChannel = gap/2 (PL-v2 §5); if gap is null/0, fall back to the
                          band half-width b (PL-v2 §7) — never divide by zero
  + 0.25 · |ΔOI today|    normalised by the day's max ΔOI within the band
  + 0.20 · strength       OI(strike) / max OI WITHIN THE BAND (PL-v2 §2–3) — NOT the full board
  + 0.20 · breaking       1 if covering (PL-v2 §6) while price approaches, else 0
  + 0.10 · persistence    sessions the level has held, normalised
```

All normalisations are **band-relative** (PL-v2 §2): normalising by full-board OI/ΔOI lets a
far-OTM round-strike dominate `strength`, the same dilution that broke `concentration` —
so the band that defines the walls also defines the salience denominators.

Closeness to spot, biggest change, and an actively-breaking level dominate — which matches
how a trader's eye actually moves. Weights are constants the user can inspect.

> The weight values are a **hypothesis, not truth** (see §6). v1 weights are an open
> calibration target.

## 4. The Verdict card = five fixed slots (not a flat ranked list)

A flat ranking lets one loud fact crowd the card. Instead the card has five semantic slots
that always answer the same five questions; salience decides only *what fills each slot*:

| Slot | Fill rule |
|---|---|
| **STATE** | the active archetype + its defining metric |
| **CHANGE** | the structural event with max \|ΔOI\| since last snapshot |
| **DEFENSE** | the near-spot wall with largest \|ΔOI\| + defend/cover + held-sessions |
| **WATCH** | the level whose break would flip the archetype (highest-proximity boundary) — stated as a level + a conditional over the *classifier's* state, never a price prediction |
| **MIRROR** | the trader's outcome distribution in this archetype, n-gated |

## 5. "Why surfaced" — the honesty affordance made real

Every fact placed by salience carries a machine-generated micro-tag: *"surfaced: largest
ΔOI today"* / *"surfaced: nearest level to spot"*. This is the doctrine's promise turned
into pixels — the trader can always see *why* a fact got their attention, and the answer is
always a mechanical rule, never our judgment. It also doubles as the audit trail for the
"zero market-call copy" manual review. **The same data that makes selection honest is the
data that makes salience analyzable (§6) — one mechanism, two payoffs.**

## 6. Salience is a logged model, not a truth

Owner's instruction: **treat salience as a model, not a truth.** Every surfaced fact
persists its `salience_score`, each **component score** (proximity / ΔOI / strength /
breaking / persistence), the `weights_version`, and the `why_surfaced` tag. Later we join
these logs against `workflow_events` (clicks/actions) to learn:

- Did traders actually click these facts?
- Did they act on them?

…and re-weight accordingly. Weights are **versioned**, so historical scores stay
interpretable and v1 vs v2 attention curves are comparable. Data-model, lifecycle,
volume-control, and the weights-version CI hash-guard are specified in
`MK-1_PHASE1_BUILD_PACKAGE.md` §3.

## 7. Cadence

Salience recomputes **every 5 min** with each new snapshot (it reads only fast-layer
primitives), matching the live `market:capture-chains */5` cadence (`CaptureHealth::STALE_MINUTES
= 12`). The active archetype is subject to the `θ_persist` hysteresis. The MIRROR slot reads
the **daily** edge buckets (stable intraday). So the card refreshes its facts every 5 minutes
while its personal layer stays steady through the session — the fast/slow split.

## 8. Failure modes

- Write failure on the salience log → swallowed, cockpit unaffected (fire-and-forget).
- Volume blowup → log *surfaced* facts only by default; sampled non-surfaced dump only in
  explicit calibration windows; scheduled prune after the analysis window.
- No session context (scheduled sync) → log with null user/session; still useful for
  structure-level analysis, just not attention analysis.
- Silent weight drift → caught by the CI hash-guard that asserts `weights_version` changed
  when the weights config changed.

---

## Change log — 2026-06-23 reconciliation (`MK-1_PHASE1_ARCHITECTURE_REVIEW.md`)

- **§3 score** — made all normalisations **band-relative** (PL-v2 §2–3): `strength` now
  divides by max OI *within the band*, not the full board; `proximity` adds a `gap=0` fallback
  to the band half-width; `breaking` re-pointed to PL-v2 §6 covering detection. Weights
  unchanged.
- **§7 cadence** — `10 min` → **`5 min`**, aligned to the live `*/5` capture scheduler.
- **Intent preserved:** §1, §2 (relevance-never-probability), §4 (five fixed slots), §5
  (why-surfaced), §6 (logged-model), §8 (failure modes) are unchanged. Phase-1 note: salience
  *scoring* fills the card derive-on-read; the salience *log table* is built but shadow-only
  (weights uncalibrated) until MSC-0 capture continuity — see the architecture review §6.
