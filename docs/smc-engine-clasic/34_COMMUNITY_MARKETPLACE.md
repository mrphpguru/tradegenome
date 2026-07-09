# 34 · Community & Marketplace

The network-effect layer: Playbooks, Templates and Strategies become **reusable, shareable assets
with computed reputation.** A user browses "Bullish Breaker · 145 strategies · 58% win · 2.4 RR ·
★★★★★," clicks, deploys, done.

> **Verdict: design-for now, build last.** It needs a user base and *real forward results* to be
> meaningful. This document reserves the architectural seams so nothing built earlier blocks it; it
> is not a pre-PMF build.

## 1 · The assets and their stats

| Asset | Shareable unit | Computed stats (never authored) |
|---|---|---|
| **Playbook** (`32`) | the named pattern | # strategies deployed · aggregate win rate · avg RR · popularity · robustness across instruments |
| **Template** (`33`) | pattern + parameters | per-instrument/timeframe performance · adoption |
| **Strategy** | a user's deployed instance | its own forward record (shared opt-in) |

**Every number is computed from real forward results**, exactly like the Strategy Library's
reference backtests (computed, provenance-first, ≥N-sample gated). No authored win rates, no star
ratings a human types — "58% over 145 strategies" is an aggregation with provenance, or it is not
shown. This is the single most important integrity rule of the marketplace.

## 2 · Why it is powerful

- **Social proof on honest data.** Reputation derives from forward performance, not marketing.
- **Compounding catalog.** Every deployed strategy enriches its Playbook's stats; popular playbooks
  surface; the catalog curates itself from real usage.
- **Distribution.** Templates are the deployable unit users exchange; deploying someone's Template is
  the existing clone flow with attribution.

## 3 · Seams to reserve now (so build-last stays cheap)

The architecture must, from the start, make these true — none require building the social product:

1. **Identifiable, versioned assets.** Playbooks, Templates and Strategies have stable ids and
   versions (already required by `32`/`33`). Sharing is addressing an id.
2. **Provenance everywhere.** A Strategy records the Template it came from; a Template records its
   Playbook (`cloned_from_id` pattern already shipped in the Library). Roll-ups are graph walks.
3. **Computed-stats pipeline.** Performance is aggregated from forward results through the same
   provenance-first, sample-gated mechanism as reference backtests — reuse it, don't reinvent.
4. **Opt-in sharing + isolation.** Single-tenant `user_id` scoping (a platform invariant) stays; a
   user opts a Strategy's *results* into aggregation without exposing their account.
5. **Determinism → trust.** Because Playbooks/UTQL are deterministic and no-look-ahead, a shared
   backtest reproduces on the recipient's side identically — a marketplace claim is verifiable, not
   taken on faith.

## 4 · What it explicitly is not (guardrails)

- **Not authored ratings.** No human-entered win rates or stars; all stats computed with provenance.
- **Not signal-selling.** The unit is a *reusable pattern/template a user deploys and owns*, not a
  tip. Ownership and reflection (the product's core stance) are preserved.
- **Not a pre-PMF build.** With few users and little forward data, stats are noise. Sequenced after
  the platform, Playbooks, Templates and a real user base exist (`29 §5`).

## 5 · Position in the stack

Community sits at the top of the ecosystem (`29 §1`), consuming everything below: it ranks
**Playbooks** (`32`) by the computed results of the **Strategies** deployed from their **Templates**
(`33`), which run on **UTQL** (`30`) over **facts** (`03`) from all engines — with **Knowledge**
(`31`) supplying the educational context on each asset's page and the shipped **Learning Assets**
attached as media. It is the capstone that makes the whole stack compound into a trading ecosystem.
