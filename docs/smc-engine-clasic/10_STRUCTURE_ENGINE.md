# 10 · Layer 2 · Structure Engine

## 1 · Purpose

Turn swings into **market structure**: label the swing series (HH/HL/LH/LL), detect **Break of
Structure (BOS)** and **Change of Character (CHoCH)**, and maintain a **Trend state**. This is the
layer most methodologies argue over — and the one Playbooks lean on most.

## 2 · Why this exists

"The market broke structure to the upside" is the single most-used statement in price-action trading.
Computing it once, deterministically, from swing facts gives every Lens and Playbook a shared,
non-repainting definition of trend and structural breaks.

## 3 · What belongs here

Fact types (`structure.*`), all derived **only** from `swing.*` facts (`09`) + bars for the break level:

- `structure.hh` / `hl` / `lh` / `ll` — a swing labeled relative to the prior same-kind external swing.
- `structure.bos` — price closes beyond the last relevant **external** swing **in the trend
  direction** (continuation break). Carries `direction`, `broken_level` (the swing price),
  `derived_from` = the broken swing + the confirming swing.
- `structure.choch` — the first break **against** the prevailing trend (structure character change).
- `structure.trend` — a lifecycle/state fact: `up` / `down` / `range`, advanced by BOS (extends) and
  CHoCH (flips). Trend is a **projection** over BOS/CHoCH facts (`05`), not a mutable field.

Parameters (versioned): break confirmation rule (`close-through` vs `wick-through`; MVP =
close-through), which swing scope defines "structure" (MVP = External).

## 4 · What explicitly does NOT belong here

- Swing detection (Layer 1).
- Liquidity semantics of the broken level (was it a sweep?) — Layer 3 (`11`).
- Order blocks / breakers created by a BOS — Layer 5 (`13`).
- Methodology naming ("this BOS is a MSS", "this is a Wyckoff sign of strength") — Lens (`08`).

## 5 · MVP implementation

- Close-through BOS/CHoCH on **External** swings; Trend projection = last CHoCH sets direction, BOS
  extends it, absence of a fresh break = range.
- HH/HL/LH/LL labels for External swings.
- Internal-structure (BOS on internal swings, "internal vs external structure") = Phase 2.

## 6 · Future evolution

- **Phase 2:** internal structure (internal BOS/CHoCH within an external leg) — the ICT
  "internal/external structure" distinction; addable as new fact subtypes without changing existing
  ones.
- **Future:** displacement-qualified breaks (BOS only if the breaking move is impulsive) — a new
  attribute, additive.

## 7 · Dependencies

`09` Swing Engine (sole structural input) · `03`/`05`/`06`/`07`. Feeds `11`, `13` and most Playbooks.

## 8 · Risks

- **Ambiguous "relevant swing"** (which prior swing defines the break) → inconsistent BOS. Mitigation:
  a single, documented rule (last unbroken external swing in the trend direction), versioned + golden-
  tested.
- **Range whipsaw** — repeated tiny CHoCHs in chop. Mitigation: External-swing basis raises the bar;
  displacement qualification available in Phase 2.
- **Definition disputes across methodologies** — resolved by keeping the fact neutral and letting
  Lenses rename/qualify (`08`).

## 9 · Acceptance criteria

- Trend projection is a pure function of the BOS/CHoCH fact stream as-of-T (flips only on CHoCH).
- BOS/CHoCH `confirmed_at` = the confirming bar's close; never earlier (no look-ahead).
- On a canonical uptrend fixture: a sequence of HH/HL + BOS(up) and no CHoCH; injecting a lower low
  produces exactly one CHoCH(down) and flips Trend.
- Every structure fact's `derived_from` resolves to real swing facts (graph integrity).
