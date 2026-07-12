# MVP-001 — Developer Notes (architectural deltas per story)

Lightweight running notes for the MVP-001 slice (per CTO: no comprehensive per-story
design writeups; record only architectural deltas + developer notes). Full context lives in
`MVP-001_VERTICAL_SLICE_ROADMAP.md` (frozen). Per-story compliance reviews exist for 01–03.

## MVP-001-04 · Builder Projection
- `Slice/Projection/{BuilderProjection, BuilderBlock}`. Pure, read-only derivation of a nested
  human-labelled block tree from the AST (trader-first view). Type-switched on the six slice nodes.
- No public compiler-contract change. **Labs-page test: YES** — this is the first (and top) section
  the page renders.
