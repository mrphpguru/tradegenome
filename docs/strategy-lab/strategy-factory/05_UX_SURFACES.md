# 05 · UX Surfaces

> Two Livewire surfaces, one route group, read-only until Clone. Everything visible is backed by a
> real engine surface (content profile, computed tier, coverage, reference backtest) — nothing
> authored-as-performance, nothing fabricated. Mirrors the existing Strategy Lab UX discipline.

## 1 · Routes & components

```
/admin/library              → App\Livewire\Library\StrategyLibraryIndex
/admin/library/{strategy}   → App\Livewire\Library\StrategyLibraryDetail
```

Sidebar: one "Strategy Library" entry, above "Strategy Lab" (discovery precedes authoring). Both
components are read-only except the Clone action (`03`), which redirects out into the Lab.

Single-root-element rule applies (Livewire 3) — each component blade wraps in a stable `<div>`.

## 2 · Index — the shelf

### Card (family-agnostic, descriptive)

Reads only: `overview.summary`, `category`, `difficulty`, `tags`, `markets`, `regimes.works`, the
**computed tier badge**, and (Phase B) a one-line reference-backtest strip *for Deployable +
Verified entries only*.

```
┌────────────────────────────────────────────┐
│ EMA 20/50 Crossover              [Deployable]│   ← tier badge (computed, colored)
│ Trend Following · Intermediate               │
│ Ride sustained up-trends; step aside on a    │   ← overview.summary
│ short-term momentum break.                   │
│ NIFTY · BANKNIFTY   ·   works: Trending      │
│ #ema #trend #intraday                        │
│ ── Phase B ──────────────────────────────    │
│ Reference backtest · NIFTY m5 · 4,120 candles│   ← ONLY if Verified; always with provenance
│ 2026-01→06 · 214 trades · PF 1.4 · DD 8.1%   │
└────────────────────────────────────────────┘
```

Tier badges:
- **Deployable** (green) — clone → backtest ready.
- **Reference** (amber) — "expressible · awaiting data."
- **Encyclopedia** (grey) — "learn · not yet runnable in Lab."

No badge is ever authored — all three come from `CapabilityResolver` (`02`).

### Filters & search

Driven entirely by `LibraryProfile` fields (that is why the schema is universal):
`category`, `family`, `markets`, `styles`, `regimes`, `difficulty`, `tags`, and **tier**. A
"Deployable only" toggle is the fast path for a trader who wants something they can run *today*.

Grouping mirrors the brief's mental model: sections by `category` (Trend Following · Mean Reversion
· Breakout · Smart Money Concepts · Options · Volatility · …), each card carrying its own tier.

## 3 · Detail — study, then clone

Renders the full `LibraryProfile` (`01`) in section order, **skipping empty sections silently**.
Reuses the existing narrators (`StrategyNarrator`, `ProcessNarrator`) for the machine-rules → prose
of Deployable/Reference entries, so the human "Method" prose and the actual executable rules are
shown side-by-side and provably consistent.

Page skeleton:

```
Hero:  name · category · family · difficulty · tier badge · (Verified? computed)
       [ Clone into Strategy Lab ]        ← present ONLY if family cloner supportsClone()
                                            and tier ∈ {Deployable, Reference}

Overview        summary · market logic · suitable for · best/worst conditions
Applicability   markets · instruments · styles · timeframes · regimes · sessions
Method          indicators · price action · setup · entry(long/short) · confirmation · filters
                └─ (Deployable/Reference) the compiled rules rendered by the narrator, labeled
                   "How TradeGenome runs this"
Risk & Mgmt     sizing · stop · target · trade management · exit · reentry · risk limits
Expectation     what good looks like · common mistakes · when it fails / shines   (authored, no numbers)
Evidence        (Phase B) ReferenceBacktest block — labeled, provenance-first, ≥N-trade gated
Examples        winning / losing / no-trade (with images if present)
Relationships   similar · opposite · advanced · simplified   (links to other library entries)
Provenance      research sources · authored by · last reviewed
```

### The Clone affordance (the only interactive element)

Derived, never authored:

| Tier | Clone button | Copy |
|---|---|---|
| Deployable | **shown, enabled** | "Clone into Strategy Lab" → runs `CloneLibraryStrategyAction`, redirects to the Lab editor (`03` §5) |
| Reference | **shown, enabled** | "Clone into Strategy Lab" → lands on the Lab's "awaiting data" state (honest, same as a data-gapped user strategy) |
| Encyclopedia | **hidden** | replaced by an info note: *"Not yet runnable in Strategy Lab — this strategy family isn't supported by the engine yet."* (+ optional "notify me" later) |

The button's presence comes from `ClonerRegistry.for(family)?.supportsClone()` and the resolved
tier — the UI never guesses.

## 4 · Empty / edge states

- **No reference backtest yet (Phase A, or Phase B pre-run):** the Evidence block is absent; the
  page is complete without it. Never a "0%" placeholder.
- **Reference backtest below the trade gate:** *"Not enough trades in the reference window (n=X,
  need Y)"* — never hidden, never inflated.
- **Encyclopedia entry:** fully rich content, no Evidence block, no Clone — reads as a proper
  encyclopedia article. This is the "learn" experience the brief asks for.
- **Thin entry (only Identity + Overview + Method authored):** renders those sections only; still a
  valid, useful page.

## 5 · Consistency with Strategy Lab

- **Shared resolver:** the tier the Library shows and the runnable state the Lab shows come from the
  same `CapabilityResolver` (`02` §8) — they can never disagree.
- **Shared narrators & probes:** rules-as-prose, coverage, and expressibility are the exact surfaces
  the Lab already renders — no parallel implementations.
- **Descriptive-copy guard:** the same forbidden-vocabulary discipline that guards analytics and
  replay copy extends to authored `LibraryProfile` strings (`01` §4).

## 6 · Out of scope for the MVP UX

- Community reviews, comments, ratings — rejected/deferred (`00` §9).
- "Notify me when this lights up" for Encyclopedia entries — nice, deferred.
- Compare-two-library-entries — the Lab already owns a Compare tab; not duplicated here.
- Per-user reference backtests on library cards — cards show the *house* reference run; a user's own
  numbers appear only after they clone and backtest in the Lab (derive-on-read, their surface).
