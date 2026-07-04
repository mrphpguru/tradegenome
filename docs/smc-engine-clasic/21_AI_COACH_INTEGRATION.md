# 21 · AI Coach Integration

## 1 · Purpose

Let the AI Coach **explain** structure — a setup, a trade, a chart moment — by reasoning over stored
facts and the Knowledge Layer, in the trader's own methodology, without hallucinating structure.

## 2 · Why this exists

An AI Coach that invents "there was a break of structure here" is worse than useless. Grounding
explanations in the same immutable facts the strategy traded makes the Coach trustworthy and
consistent with the backtest and the chart.

## 3 · What belongs here

- **Grounded explanation** — the Coach reads facts as-of-T (`07`/`30`), walks the Structure Graph
  (`04`) for provenance, and pulls meaning from the Knowledge Layer (`31`): "this is a bullish OB
  because a displacement leg broke structure here (BOS#…), leaving this zone (OB#…) unmitigated."
- **Methodology voice** — the Coach explains through a Lens (`08`): SMC terms for an SMC user.
- **Teaching assembly** — a Playbook explanation auto-composes from its facts' Knowledge + attached
  Learning Assets (`31`, and the shipped Strategy-Library media).
- **The AI Store relationship** — AI outputs (explanations, summaries) are themselves facts on the
  shared substrate (`24`), versioned and auditable — the Coach is a consumer *and* a fact producer.

## 4 · What explicitly does NOT belong here

- Detection — the Coach never decides what structure exists; it reads facts.
- Trade advice/signals — explanation, not recommendation (the product's reflective stance).
- Prompt/model implementation details — this is the architectural contract, not the LLM wiring.

## 5 · MVP implementation

- Given a `(symbol, timeframe, bar/trade)`, return the facts around it + their Knowledge, as a
  structured explanation payload (deterministic retrieval; the narration layer sits on top). Read-only,
  grounded, single-Lens (SMC).

## 6 · Future evolution

- **Phase 2:** multi-Lens explanations; Playbook-aware coaching ("you took a Breaker Retest but
  entered before the retest").
- **Future:** the AI Store as a first-class Fact-Substrate engine feeding UTQL — addable without
  changing this contract (CTO rule → Future).

## 7 · Dependencies

`04` Graph · `07`/`30` Query · `31` Knowledge · `24` Substrate · shipped Learning Assets. Consumes the
whole stack; produces AI facts.

## 8 · Risks

- **Hallucinated structure.** Mitigation: the Coach may only cite facts that exist in the store as-of-T;
  no fact → no claim (null over fabrication, applied to language).
- **Inconsistency with backtest/chart.** Mitigation: same fact source for all three, by construction.
- **Over-scope** into advice. Mitigation: explanation-only contract; guardrails in the narration layer.

## 9 · Acceptance criteria

- Every structural claim in an explanation resolves to a real fact id as-of the referenced bar.
- Explanations use no candle scanning and no future facts.
- The same setup yields the same grounded facts for the Coach, the chart and the backtest.
