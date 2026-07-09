# 31 · Knowledge Layer

A **semantic + educational layer** over the platform's vocabulary. Where facts say *what happened*
and Lenses say *what a methodology calls it*, the Knowledge Layer says *what it means, how it relates
to other structures, how it's traded, and where people go wrong.* It is the foundation of the AI
Coach and the structured home of the educational content the Strategy Library already stores.

## 1 · What it stores

Knowledge entries are keyed to the platform's identifiers — a **fact type**, a **Lens term**, or a
**Playbook** — and hold:

| Element | Example (for `orderflow.order_block`) |
|---|---|
| **Definition** | "A zone left by the last opposing candle before a displacement leg that broke structure." |
| **Relationships** | *derives from* BOS; *invalidated by* CHoCH; *confluences with* FVG, liquidity sweep |
| **Examples** | references to real stored facts / Learning-Asset media that illustrate it |
| **Rules** | "valid only if the originating leg displaced ≥ 1 ATR" |
| **Common mistakes** | "trading every wick as an OB"; "ignoring higher-timeframe trend" |
| **Best practices** | "prefer OBs aligned with the HTF trend and unmitigated" |
| **References** | source material, methodology citations |

Definitions are **structured**, not just prose: relationships point to other Knowledge entries by id,
forming a **knowledge graph** parallel to the Structure Graph (`04`) — one is *what a structure is*,
the other is *what a specific occurrence was*.

## 2 · Why it is first-class (not just content)

- **The AI Coach reasons over it, not just displays it.** To explain a trade, the Coach walks the
  Structure Graph (`04`) to get the real facts, then the Knowledge graph to get their meaning,
  relationships and mistakes — producing an explanation in the trader's methodology. Unstructured
  prose can't be reasoned over; structured relationships can.
- **It powers Playbooks' teaching.** Each Playbook (`32`) inherits the Knowledge of the facts it
  composes, so a "Breaker Retest" page can auto-assemble "what a breaker is, why the retest matters,
  common mistakes" from the Knowledge of its constituent facts.
- **It gives the Learning Assets structure.** The Strategy Library's shipped **Learning Assets**
  (educational images/videos/PDFs) become *evidence attached to Knowledge entries and Playbooks*,
  instead of free-floating media. Knowledge supplies the skeleton; Learning Assets supply the flesh.

## 3 · Authored vs derived

- **Authored** (admin/curated): definitions, rules, best practices, common mistakes, references,
  curated example media. Governed like the Library's house content (super-admin), reusing the
  Learning-Asset storage + policy already built.
- **Derived** (computed): live example facts (query the store for recent real occurrences),
  relationship strength (how often an OB actually confluences with an FVG in the warehouse), and
  usage stats. Derived knowledge follows the same *computed, provenance-first* rule as reference
  backtests — never authored numbers.

## 4 · Position in the stack

```
Facts (03)  ──►  Lens (08, names them)  ──►  Knowledge (this, explains them)  ──►  Playbook (32, uses them)
                                                     │
                                                     ▼
                                     AI Coach (21) reasons; Learning Assets attach as evidence
```

Knowledge sits beside Lens (both interpret facts) and feeds Playbooks and the AI Coach. It never
detects anything and never scans candles — it annotates the vocabulary.

## 5 · Versioning & determinism

- **Authored knowledge** is content-versioned (edited over time; history kept), independent of
  detector versions.
- **Derived knowledge** carries the store/query versions it was computed under, so an example set or
  a relationship-strength number is reproducible and citable.

## 6 · Scope discipline (CTO)

The Knowledge Layer is a **semantic annotation layer, not a CMS or an LMS.** Adopt the model now
(keys, relationships, the authored/derived split) because it shapes how facts, Lens terms and
Playbooks are identified. Build the authored surfaces incrementally on top of the existing Learning-
Asset system — do not build a general knowledge-base product before the AI Coach and Playbooks
actually consume it. Definitions and relationships first; rich media and social knowledge later.
