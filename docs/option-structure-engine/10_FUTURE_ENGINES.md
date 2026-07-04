# 10 · Designing for Ten Future Engines

OSE-1 Rule 16 — do not optimize for Option Structure alone. The platform will eventually host many
deterministic fact engines. This package must leave the platform **more reusable than it found it**,
never less.

## 1 · The engine horizon

```
Price Structure ✅   Option Structure 🚀   Liquidity Structure   Market State   Behavior
Execution            Macro                News                   Sentiment       Fundamental
```

Each is the same shape: a deterministic detector pipeline that turns some raw input into immutable,
versioned, as-of-T facts on the shared substrate, consumed via UTQL.

## 2 · What Option Structure proves (that the next eight inherit)

Price Structure proved the substrate works for one engine. **Option Structure proves it works for a
*second, structurally different* engine** — different input (a chain, not candles), different atom (a
capture, not a bar), different clock (5-min captures vs arbitrary timeframes). Proving the substrate
survives that difference is what de-risks engines 3–10. Specifically it validates:

- the substrate is **input-agnostic** (chain vs candles) — payloads live in `attributes`, not the
  envelope;
- the two-clock model handles a **different cadence** (captures);
- **cross-clock temporal alignment** (`04 §4`) generalises — the same resolver aligns any two engines'
  clocks, so engine N+1 needs no new alignment design;
- the family-driven Strategy Builder + fact-query backtester are **genuinely family-neutral** — a
  second family plugging in with no builder change is the proof.

## 3 · What must be generalised here (so it is reusable, not option-specific)

Where this package introduces something new, it introduces it **generically**, keyed on engine/family,
not on "option":

- **Condition-namespace dispatch** — an evaluator that routes `Engine.Condition()` to the right engine
  by namespace. Built once here; engines 3–10 register a namespace, not a dispatcher.
- **Temporal-alignment resolver** — aligns *any* two engine clocks, not price↔option specifically.
- **Provenance version snapshot** — records "created under these engine versions" generically, so a
  future five-engine strategy records five engines' versions the same way.

Anything built option-specifically that could be generic is a design smell to fix before code.

## 4 · What must NOT be generalised prematurely (CTO discipline)

- Do **not** build a generic "N-engine fusion framework" now. Two engines is the rule-of-two; the
  patterns are validated with the second and generalised only as the third actually lands.
- Do **not** invent engines that do not exist (Liquidity/Behavior facts) — only leave the seams
  (namespaces, generic dispatch/alignment) so they are additive later.

## 5 · The reusability test for this package

> After Option Structure, adding the third engine must be *easier* than adding the second was.

If any decision here would make engine #3 harder (an option-specific coupling, a non-generic
dispatcher, a kernel change), it is wrong. The measure of success is that the platform's reusability
strictly increases.

## 6 · Reuse vs New

- **Reuse:** the whole "engine = deterministic facts on the substrate" pattern; every kernel component.
- **New (built generically):** namespace dispatch + cross-clock alignment + multi-engine provenance —
  each designed for *any* engine, so they are reused by engines 3–10 rather than rebuilt.
