# 11 · Layer 3 · Liquidity Engine

## 1 · Purpose

Detect where **resting liquidity** sits and when it is **taken**: equal highs/lows, liquidity pools,
and liquidity sweeps. This is the "why price went there" layer — the fuel SMC/ICT setups run on.

## 2 · Why this exists

Sweeps and pools are central to modern price-action trading ("price grabbed liquidity above the
equal highs, then reversed"). Detecting them once from swing/structure facts gives Playbooks a shared
definition of a liquidity grab without candle scanning.

## 3 · What belongs here

Fact types (`liquidity.*`), derived from `swing.*` (`09`) and `structure.*` (`10`) + bars:

- `liquidity.equal_high` / `equal_low` — two or more swing highs (lows) within a tolerance band →
  a clustered level where stops rest. Attributes: member swing ids, tolerance used.
- `liquidity.pool` — an accumulation of equal levels / session/prior-day extremes marking a zone of
  concentrated resting orders. (MVP: equal-high/low clusters + prior-day & session high/low.)
- `liquidity.sweep` — a **lifecycle-style** fact: price pierces a liquidity level/pool and closes
  back (failure to hold). Carries the swept level id, side (above/below), `derived_from` = the pierced
  level + the piercing bar. This is what "stop hunt / liquidity grab" compiles to.

Parameters (versioned): equal-level tolerance (ticks or ATR fraction), sweep confirmation (pierce +
close-back within N bars), pool sources enabled.

## 4 · What explicitly does NOT belong here

- Swing/structure detection (Layers 1–2).
- Imbalance/FVG (Layer 4) or order blocks (Layer 5).
- Option-chain "liquidity" (OI walls) — that is the **separate** MSC Option Structure engine, not this.
- Interpretation ("this sweep is a Judas Swing") — Lens/Playbook (`08`/`32`).

## 5 · MVP implementation

- `equal_high` / `equal_low` (tolerance-clustered swing extremes), `sweep` (pierce-and-close-back),
  and a minimal `pool` = equal-level clusters + prior-day/session high & low.
- Sweep as the priority fact — it is the one most Playbooks need.

## 6 · Future evolution

- **Phase 2:** richer pools (relative-equal highs across sessions, trendline liquidity), sweep
  strength (displacement after the grab).
- **Future:** volume/where-available liquidity estimation — additive attributes; no shape change.

## 7 · Dependencies

`09` Swing · `10` Structure · `03`/`05`/`06`/`07`. Feeds Playbooks (Liquidity Grab, Turtle Soup) and
order-flow qualification (`13`).

## 8 · Risks

- **Tolerance sensitivity** — too tight misses equal highs, too loose over-clusters. Mitigation:
  per-instrument ATR-relative tolerance, versioned, validated.
- **Sweep vs breakout ambiguity** — a pierce that *holds* is a breakout, not a sweep. Mitigation:
  close-back confirmation window; unfilled pierces never emit a sweep (honest null).
- **Naming collision with MSC "liquidity."** Mitigation: this is price liquidity (`liquidity.*`);
  option liquidity lives in the `option.*` namespace (`24`).

## 9 · Acceptance criteria

- A sweep emits only after pierce **and** close-back within the window; `confirmed_at` = the close-
  back bar (no look-ahead).
- Equal highs within tolerance on a fixture cluster into one `equal_high` fact with all member ids.
- A pierce that holds (breakout) emits **no** sweep.
- Every liquidity fact's `derived_from` resolves to real swing/structure facts.
