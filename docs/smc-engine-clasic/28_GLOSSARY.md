# 28 · Glossary

## 1 · Purpose

One authoritative definition per term and fact type, so every document and future implementation uses
words identically. No duplication — if a term is defined here, other docs reference, not redefine.

## 2 · Why this exists

A platform spanning detection, storage, query, methodology and product accumulates overloaded words
("liquidity", "structure", "sweep"). A single glossary prevents drift and cross-doc contradiction.

## 3 · What belongs here (the definitions)

**Platform terms**
- **Fact** — an immutable, versioned, typed record that a structure was observed (`03`).
- **Fact envelope** — the common fields every fact carries (`03 §2`).
- **formed_at / confirmed_at** — where a fact sits vs when it became knowable (`03 §3`).
- **Structure Graph** — the DAG of facts-derive-facts (`04`).
- **Structure Timeline** — facts ordered by `confirmed_at` (`05 §5`).
- **Lifecycle fact** — a fact recording a state transition (mitigation/fill/sweep) (`05`).
- **Projection** — a derived, disposable read model over the log (`06`).
- **Derivation Run** — one versioned detection pass over a range (`14`).
- **as-of-T** — evaluating a query at a point in time, returning only `confirmed_at ≤ T` (`07`).
- **Lens** — a registered methodology that interprets facts (`08`).
- **Playbook** — a named trading pattern composed from facts + entry + risk (`32`).
- **Template** — a Playbook with bound parameters (`33`).
- **UTQL** — the federated, temporal query language across engines (`30`).
- **Fact Substrate** — the contract every engine implements to be a UTQL provider (`24`).

**Fact types (canonical names)**
- `swing.high/low`, scope Internal/External (`09`).
- `structure.hh/hl/lh/ll`, `structure.bos`, `structure.choch`, `structure.trend` (`10`).
- `liquidity.equal_high/low`, `liquidity.pool`, `liquidity.sweep` (`11`).
- `imbalance.fvg`, `imbalance.fill`, `imbalance.inverse_fvg`, `imbalance.gap`,
  `imbalance.balanced_range` (`12`).
- `orderflow.order_block`, `orderflow.mitigation`, `orderflow.breaker`,
  `orderflow.mitigation_block`, `orderflow.rejection_block`, `orderflow.invalidation` (`13`).

**Methodology terms (Lens-owned, not fact names)**
- **BOS / CHoCH** — break of / change of structure (fact: `structure.*`; SMC naming via Lens).
- **Order Block / Breaker / FVG / Liquidity Grab / Judas Swing / Power of Three / Turtle Soup** —
  SMC/ICT terms; each maps to facts or a Playbook composition (`08`, `32`).

## 4 · What does NOT belong here

Explanations, rules, examples — those live in the Knowledge Layer (`31`) and the owning docs. The
glossary is one line per term.

## 5–9

MVP: define every term used by MVP docs. Future: grow as fact types/Lenses are added. Dependencies:
all docs. Risks: drift — mitigated by "define once, reference elsewhere." Acceptance: no term is
defined in two places; every fact type and platform term has exactly one entry here.
