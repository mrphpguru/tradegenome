# 37 · Validation Dataset

> The owner's highest-value "one more document." Numbered `37` to preserve the existing scheme
> (the proposed `29` is taken by Ecosystem Vision). Tier 7 · Implementation Readiness.

## 1 · Purpose

A corpus of **~500 human-validated real market structures** — the ground-truth **regression suite for
every future detector version**. A detector version is only allowed to ship if it still reproduces the
labeled reality in this dataset.

## 2 · Why this exists (and why it beats more architecture)

There are two different oracles, and only one exists so far:

- **`36` golden fixtures** prove a detector is **deterministic and stable** — same input, same output.
- **This dataset** proves a detector is **correct** — its output matches how expert humans read real
  charts.

A detector can be perfectly deterministic (`36` green) and still be *wrong*. Only labeled real data
catches that. And because SMC/price-action definitions are contested, this corpus is also where we
discover exactly which choices our deterministic rules must make — turning subjective methodology into
a testable specification. It is worth more than ten more architecture docs because it is the thing that
keeps the engine honest across a decade of detector changes.

## 3 · What belongs here (the corpus)

**Composition (~500 cases, quota-balanced):**

| Bucket | ~Count | Notes |
|---|---|---|
| Canonical **BOS** | 80 | textbook bullish/bearish breaks |
| Canonical **CHoCH** | 60 | clean character changes |
| **Invalid BOS** (near-miss) | 60 | wick-through-not-close, internal vs external confusion → must NOT emit |
| **FVG** | 60 | valid bull/bear, plus sub-size non-FVGs |
| **Order Block** | 70 | valid + refined + non-OB lookalikes |
| **Liquidity** (equal highs/lows, sweeps) | 50 | sweep vs breakout distinction |
| **Edge cases** | 60 | plateaus, gaps, series edges, low-liquidity bars |
| **Failed cases** | 30 | structures that formed then invalidated (lifecycle) |
| **Disagreement cases** | 30 | experts legitimately disagree — captured, never forced |

**Each case record:**
- `case_id`, `symbol`, `timeframe`, candle window (`from_ts`, `to_ts`) referencing the real warehouse.
- `category` (bucket above) + `difficulty` (easy/medium/hard).
- **Expected facts** — the fact types + `price_ref` + direction + `formed_at`/`confirmed_at` a correct
  detector must emit (or must NOT emit, for invalid cases).
- **Label metadata** — labeler id(s), date, the **rule reference** into `09`–`13` the label relies on,
  and a short rationale.
- **Screenshot** — an annotated chart image (stored via the shipped Learning-Asset media store).
- `disagreement` flag + the differing readings when experts split.
- `label_version` — labels are versioned (a label can be revised → new version; history kept), the
  same immutability discipline as facts (`05`).

## 4 · What explicitly does NOT belong here

- Synthetic hand-built fixtures — those are `36` (determinism), this is real, labeled data (correctness).
- Detection logic or thresholds — the dataset judges detectors; it is not one.
- Interpretation/strategy performance — a label says "this IS a BOS," not "this BOS was profitable."
- Authored performance stats (that's the marketplace, `34`).

## 5 · How it is used (the scoring model)

A detector version (`14`) runs over every case's candle window; its emitted facts are matched against
the expected facts → **precision / recall / F1 per fact type**, plus explicit pass/fail on invalid and
edge cases. A new detector version **must not regress** the score vs the active version, or it does not
ship. Disagreement cases are scored separately (they measure "does the detector fall on a defensible
side," not "is it the one true answer").

This makes "every future detector version" a graded, gated change — exactly the regression suite the
owner asked for.

## 6 · Labeling process & governance

- **Rubric-driven.** Every label cites the specific rule in the layer doc (`09`–`13`). "Correct" is
  defined by the spec, not by vibes — and where the spec is silent/ambiguous, the case becomes a
  **disagreement case** and a feedback item to sharpen the doc (or an ADR, `26`).
- **Sourced from the real warehouse** (1.8M candles, 8 instruments) so cases are representative, not
  cherry-picked toy data.
- **Multi-labeler for hard/disagreement buckets;** single-labeler acceptable for canonical buckets.
- **Immutable + versioned labels** — revising a label creates a new `label_version`; prior labels and
  their rationale are retained for audit.

## 7 · MVP implementation

A **starter 100** across the core buckets (BOS, CHoCH, invalid-BOS, FVG, OB, edge, failed,
disagreement) — enough to gate the MVP detectors (`35`) meaningfully. Format frozen so the corpus can
grow to 500 without rework. Screenshots reuse the Learning-Asset store; case records are checked-in
data (`36` fixtures + this dataset live side by side in the test suite).

## 8 · Future evolution

- **Phase 2:** grow to 500; add Liquidity/inverse-FVG/breaker cases as those detectors land.
- **Future:** multi-methodology labels (an ICT vs Wyckoff reading of the same window) feeding per-Lens
  validation; adversarial/hard-negative mining from detector disagreements; community-contributed,
  reviewed cases. All additive — the record schema already carries `category`, `disagreement` and
  `label_version` (CTO rule → Future without schema change).

## 9 · Dependencies

`09`–`13` (the rules being validated) · `14` (each detector version scored against it) · `36` (the
harness runs it) · `18` (candle windows) · shipped **Learning-Asset store** (screenshots). It is the
oracle `35`'s Definition-of-Done leans on for "correct," not just "deterministic."

## 10 · Risks

- **Labeler subjectivity** (BOS/CHoCH/OB are contested). Mitigation: rubric tied to the layer docs;
  disagreement cases captured as first-class, never forced to a single answer; multi-labeler on hard
  buckets.
- **Encoding a wrong reading as ground truth.** Mitigation: rule-referenced labels + review; a label is
  revisable (new `label_version`) when the spec sharpens.
- **Overfitting detectors to the corpus.** Mitigation: keep a held-out slice; grow the corpus over
  time; score on unseen cases before shipping a version.
- **Staleness** as detectors/definitions evolve. Mitigation: labels are versioned and re-reviewed when
  a layer doc changes.

## 11 · Acceptance criteria

- The corpus exists with the bucket quotas met (MVP: 100; target: 500), sourced from the real warehouse.
- Every case has expected facts, a rule-referenced label, a screenshot, and provenance.
- A detector version can be **scored** (precision/recall/F1 + invalid/edge pass-fail) against it, and a
  regression blocks the version (`14`).
- Disagreement and failed/lifecycle cases are represented and scored appropriately.
- The dataset runs inside the `36` test harness in CI.
