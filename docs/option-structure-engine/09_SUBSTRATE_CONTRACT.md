# 09 · Substrate Contract — reuse without kernel change

OSE-1 Rules 4, 11, 17. Defines precisely how Option Structure becomes a first-class engine on the
frozen substrate **without modifying any kernel component**. If a proposal here required changing the
substrate, UTQL, the Query Engine, the Strategy Factory, the Validation Lab, the Backtester or the
Forward Evaluator, the design would be wrong (Rule 17). It does not.

## 1 · The contract it implements (unchanged)

The Fact Substrate (`docs/smc-engine-clasic/24`) is an interface, not a base engine. Option Structure
satisfies it by providing, for its own facts:

- the **universal fact envelope** (`option.*` types) — no envelope change;
- **content-hash identity** — the substrate's hasher, its own tuple;
- **event-sourced immutability** — the substrate's rule;
- an **as-of-T resolver** — its own Query Engine instance over the option partition;
- **version stamps** — the six axes of `07`;
- a **namespace + fact/condition catalog** — `Option` + its fact types and published conditions.

Providing this makes it a UTQL provider. Nothing in UTQL changes; a provider is a registration.

## 2 · What must NOT change (Rule 11, 17)

- **Fact Substrate** — used as-is; the option payloads live in `attributes`, not new envelope columns.
- **UTQL** — gains a provider by registration, not a code change; the grammar is unchanged.
- **Query Engine** — the option store gets *an instance* of the same as-of-T contract; the engine
  itself is untouched.
- **Strategy Factory / Builder** — gains an Option `FamilyConditionSchema` (a registration); the
  builder UI and the strategy model are unchanged.
- **Fact Backtester / Forward Evaluator / parity** — unchanged; they already evaluate conditions
  as-of-T. The only extension is *where a condition dispatches* (namespace → engine), which is additive
  and preserves parity (`04 §6`).
- **Validation Lab** — already fact-id-keyed and engine-agnostic (`docs/smc-engine-clasic/37`); it
  validates option facts with zero change.

## 3 · The one integration point that touches shared code

Cross-engine condition dispatch (`04 §6.1`) and the temporal-alignment resolver (`04 §4`) are additive
extensions at the *evaluator/UTQL* layer — a **new capability**, not a change to existing behaviour.
They are designed so a price-only strategy behaves identically to today (a strict superset). If they
could not be added additively, the design would be reconsidered (Rule 17).

## 4 · Boundary test (how we know the kernel is intact)

After Option Structure ships, these must still be true and are the acceptance guard:
- Every Price Structure test still passes unchanged.
- Backtest ≡ Forward parity still holds for price-only strategies (unchanged) and for cross-engine
  strategies (extended).
- The Validation Lab renders option facts through the same components as price facts.
- No migration altered a kernel table; the option store is additive.

## 5 · Reuse vs New

- **Reuse:** the substrate contract, UTQL, Query Engine, Strategy Factory, Builder, Backtester,
  Forward Evaluator, Validation Lab — every one used as-is.
- **New:** an Option provider registration (namespace, catalog, resolver), an Option condition schema,
  and the additive cross-engine dispatch + alignment resolver. New *code*, but no *change* to the
  kernel — the distinction OSE-1 requires.
