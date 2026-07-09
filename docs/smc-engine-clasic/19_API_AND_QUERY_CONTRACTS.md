# 19 · API & Query Contracts

## 1 · Purpose

Specify the **internal** read contract consumers use — the shape of a query, the shape of a result,
and the "structure question" grammar that Lens conditions, Playbooks and Strategy Factory compile to.
This is the concrete surface of `07` (per-engine) and the seed of `30` (UTQL).

## 2 · Why this exists

"Consumers query facts, never candles" is only real if there is a precise, stable query contract. A
single documented contract lets six consumers and a query language target one surface.

## 3 · What belongs here

- **Query request** — `{ symbol, timeframe, as_of (index|ts), predicate, window?, scope-joins? }`.
- **Predicate grammar** — existence, latest, state (`live`/`mitigated`/…), windowed (`since`/`within`),
  geometric (`containsPrice`, `near`), graph (`derivedFrom`), composed with `AND/OR/NOT`.
- **Result contract** — facts (full envelope, `03`) or booleans/counts; always filtered to
  `confirmed_at ≤ as_of` (`07 §1`); deterministic ordering (by `confirmed_at`, then `fact_id`).
- **The "structure question"** — the named-condition form a Playbook/Lens uses (e.g.
  `unmitigated_bull_ob`, `bos(bull)`), which desugars to the predicate grammar. This is the seed
  vocabulary UTQL (`30`) namespaces as `Price.*`.

## 4 · What explicitly does NOT belong here

- Cross-*engine* federation (`30` UTQL) — this is the single-engine contract UTQL wraps.
- Storage/index details (`18`) or performance (`17`).
- Interpretation/meaning — the grammar is neutral; naming lives in Lens (`08`).

## 5 · MVP implementation

- Existence, latest, state, windowed, and simple geometric predicates for one `(symbol, timeframe)`;
  deterministic result ordering; strict as-of-T. Graph predicates and scope-joins = Phase 2.

## 6 · Future evolution

- **Phase 2:** graph predicates (`derivedFrom`), scope-joins (`16`), richer geometry.
- **Future:** the same request shape gains an `engine` namespace and becomes UTQL (`30`) — the seam
  is designed so this is additive, not a rewrite (CTO rule → Future).

## 7 · Dependencies

`03` Fact Model · `05` state rules · `07` Query Engine · `04` graph (Phase 2). Compiled-to by `08`,
`32`, `20`; generalized by `30`.

## 8 · Risks

- **Grammar over-design** — inventing operators no consumer needs. Mitigation: MVP grammar = exactly
  what SMC Playbooks require; extend on real demand.
- **Contract churn** breaking consumers. Mitigation: additive-only evolution; versioned contract;
  golden query tests.

## 9 · Acceptance criteria

- Every MVP Playbook condition (`32`) expresses in the grammar with no candle access.
- Results are deterministic and never include `confirmed_at > as_of`.
- The contract is engine-neutral enough that adding an `engine` namespace yields UTQL without
  reshaping requests.
