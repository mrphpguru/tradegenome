# 11 · Risks & Trade-offs

The architectural risks this package carries, the decisions taken, and the trade-offs — the honest
counterpart to the vision.

## 1 · Capture continuity (the dominant risk)

- **Risk:** Option Structure facts are only as good and as plentiful as the captured chain, and capture
  history is currently sparse/discontinuous. Cross-engine backtests need dense captures over the test
  window.
- **Decision:** design now, build detection now, validate/backtest on the dense captured sessions;
  widen as MSC-0 capture continuity lands. Capture continuity gates *value*, not *design* (`00 §5`).
- **Trade-off accepted:** early cross-engine backtests cover fewer sessions than price-only ones. The
  alternative (wait for capture before designing) wastes the reuse-heavy design window.

## 2 · Detector subjectivity (walls, archetypes)

- **Risk:** "call wall", "at support", "compression" are contestable, like SMC's BOS/OB. A wrong
  definition silently poisons cross-engine strategies.
- **Decision:** reuse the Validation Lab (fact-id-keyed) to human-validate option facts and the
  version-comparison tool to evolve the classifier measurably — the same discipline that de-risked the
  price detectors. Archetypes ship shadow-logged until calibrated (the existing MK-1 stance).

## 3 · Cross-clock temporal alignment (the one new mechanism)

- **Risk:** aligning 5-min captures to price bars wrongly could leak look-ahead (using an option
  capture not yet knowable at the bar) — the worst class of bug because it inflates backtests.
- **Decision:** a single alignment resolver enforcing `option.confirmed_at ≤ bar.close`, tested by
  extending the parity test to cross-engine strategies. Enforced once, centrally (`04 §4`, `08 §3`).
- **Trade-off:** a small alignment latency (a bar may not yet see the freshest capture) — correct and
  conservative, preferred over any look-ahead.

## 4 · Packaging PrimitiveSet into many facts (storage/perf)

- **Risk:** decomposing one `PrimitiveSet` into ~10 facts per capture multiplies row count.
- **Decision:** accept it — captures are 5-min (~75/session), so volume is far below m1 candle
  structure (`03 §6`); the benefit (each fact independently queryable/versionable/joinable) outweighs
  the row count. Projections serve the hot reads.

## 5 · Scope creep into greeks / dealer positioning

- **Risk:** the option domain invites rich greek-flow / gamma facts that are tempting to build now.
- **Decision:** explicitly out of MVP (`00 §6`, `01 §7`). Leave the `option.*` namespace open; add
  greek fact families only when capture depth + a real strategy use-case earn them.

## 6 · The risk of drift from the kernel

- **Risk:** a second engine is where architectural drift creeps in ("just this once, change the
  substrate").
- **Decision:** Rule 17 is absolute — no kernel change. The boundary test (`09 §4`) is the guard: every
  Price Structure test must still pass, parity must still hold, the option store must be additive. If a
  design needs a kernel change, the design is wrong.

## 7 · Summary of decisions

| Decision | Rationale |
|---|---|
| Reframe existing MSC math as facts (don't rewrite) | Maximum reuse; the math is proven |
| Capture is the atom; two clocks unchanged | Inherit no-look-ahead; enables cross-engine |
| Decompose PrimitiveSet into individual facts | Queryable, versionable, joinable |
| Salience is a Lens, not a fact | Detection≠interpretation |
| One generic alignment resolver + namespace dispatch | Reusable by engines 3–10 |
| No kernel change, ever | Preserve parity, Validation Lab, Strategy Factory |
| Greeks/dealer facts deferred | Earn them with capture + use-cases |

## 8 · Reuse vs New

- **Reuse:** the risk *mitigations* are all existing capabilities — the Validation Lab (subjectivity),
  the parity test (alignment look-ahead), projections (perf), the substrate's immutability/versioning
  (drift). No new risk-control machinery is invented.
- **New:** only the *identification* of option-specific risks and the decisions taken. The dominant
  risk (capture continuity) is an operational dependency (MSC-0), not an architectural one.
