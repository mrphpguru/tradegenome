# 04 · The Structure Graph

Facts are not a flat list — they form a **directed acyclic graph**. Each fact records the lower-layer
facts it was built from (`derived_from`, `03`). An order block points to the BOS that created it;
the BOS points to the two swings that defined the break; a mitigation points to the block it closed.
The union of these edges is the **Structure Graph** — the provenance and dependency model of the
whole platform.

## 1 · Shape

```
swing.low#a        swing.high#b
      \               /
       ▼             ▼
        structure.bos#c  (bull)          ── derives ──►  the break used these two swings
              │
              ▼
     orderflow.order_block#d (bull)       ── derives ──►  block born from this break's leg
        │            ▲
        ▼            │
 orderflow.mitigation#e  (lifecycle_of = d)
```

Edges always point **from a higher-layer fact to the lower-layer facts it depends on**. The graph is
acyclic by construction: a Layer-N fact can only reference Layer-<N facts (`02 §3`), and lifecycle
facts reference their target (same or lower layer, always earlier in time).

## 2 · Why it is first-class

- **Provenance / explainability.** "Why is this a bullish order block?" is answered by walking its
  `derived_from` edges to the BOS and swings. The AI Coach (`21`) narrates a setup by traversing the
  graph; the chart overlay (`22`) can highlight the whole lineage.
- **Cascade on rebuild.** When a detector version changes and Layer-2 facts are recomputed, every
  fact transitively derived from the changed facts is invalidated/recomputed by following edges
  *upward* (`14`, `15`). No guesswork about what a change affects.
- **Integrity.** A fact whose `derived_from` points to a non-existent or wrong-type fact is invalid
  (test-guarded, `05 §7`). The graph is the referential-integrity model.
- **Query power.** "Give me order blocks created by a BOS that broke an external swing" is a graph
  traversal, expressible in the Query Engine (`07`) without re-detection.

## 3 · Storage

Edges are stored explicitly (a `structure_fact_edges` relation: `from_fact_id`, `to_fact_id`,
`role`) rather than only as an array on the fact, so the graph is traversable in **both** directions:

- **downward** (a fact → its inputs) for provenance/explanation;
- **upward** (a fact → its dependents) for cascade/invalidation.

`role` names the edge's meaning (`break_from_swing`, `block_origin_leg`, `lifecycle_target`, …) so
traversals can be selective.

## 4 · The graph vs the timeline

Two views of the same facts, both first-class:

- **Timeline** (`05 §5`) — facts ordered by `confirmed_at`; "what happened, in order." Used for
  replay, audit, narration, as-of-T truncation.
- **Graph** (this doc) — facts linked by derivation; "what depends on what." Used for provenance,
  cascade, structural queries.

A consumer picks the view its question needs; neither is derived from candles at read time.

## 5 · Invariants (test-guarded)

1. Acyclic: no edge from a fact to a fact of a strictly higher layer, and none to a later-confirmed
   fact.
2. Every `derived_from` id resolves to an existing fact of a type the producing detector is allowed
   to consume (enforces the down-only rule, `02 §3`).
3. Deleting a fact is forbidden in normal operation; a version rebuild replaces a *run's* facts and
   re-links edges atomically (`14`).
