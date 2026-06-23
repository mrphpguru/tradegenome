# MSE-1 · Trader-Language Mapping

> **Canonical for how Market State Engine output is *spoken* to the trader.** Read
> before writing any cockpit copy that names a market state. The engine emits
> **system language** (stable enum tokens); the cockpit shows **trader language**
> (familiar desk vocabulary). These are deliberately **not identical** — the
> mapping lives in one place so the wording is consistent and vocab-guarded.

---

## 0. Why a separate language

- **The engine is a system.** Its tokens (`TRENDING`, `EXPANSION`, …) are stable
  contracts — code, tests, logs, and `engineVersion` snapshots depend on them never
  drifting. They are not for human eyes.
- **The trader has a desk vocabulary.** "Range day", "coil", "trend day up" are what
  a trader already thinks in. The cockpit must meet that, not teach a new ontology.
- **Decoupling protects both.** We can reword the trader label (A/B copy, regional
  language, Simple vs Pro tone) without touching the engine, and we can refactor the
  engine without rewording the UI.

> **Rule:** the engine layer **never** emits a trader-facing string. Translation
> happens in a single presentation-layer translator (`MarketStatePresenter`, §3),
> which is the only place that knows both vocabularies — and the only place the
> forbidden-vocabulary guard needs to cover for state labels.

---

## 1. State label mapping

| Engine state | Direction | Trader sees (label) | One-line trader caption (optional sublabel) |
|---|---|---|---|
| `TRENDING` | `UP` | **Trend Day Up** | "Directional — moving up with follow-through" |
| `TRENDING` | `DOWN` | **Trend Day Down** | "Directional — moving down with follow-through" |
| `RANGE_BOUND` | `NONE` | **Range Day** | "Contained — holding between two levels" |
| `EXPANSION` | `NONE` | **Expansion Phase** | "Opening up — range widening vs recent" |
| `COMPRESSION` | `NONE` | **Coil / Squeeze** | "Coiling — range tightening" |
| `UNKNOWN` | — | **Reading the market…** (warmup) / **Not enough data yet** (gap/stale) | reason-driven, never a fake state |

**Phase 2 states** (recorded now so the table is complete; not in MVP):

| Engine state | Direction | Trader sees |
|---|---|---|
| `REVERSAL_CANDIDATE` | `UP`/`DOWN` | **Possible Turn** (+ direction) |
| `EXHAUSTION_CANDIDATE` | `UP`/`DOWN` | **Move Looking Tired** |

> Candidate labels stay **non-predictive** ("Possible", "Looking") — they describe
> present conditions, matching the engine's `*_CANDIDATE` stance. No "Reversal
> incoming", no "will turn".

---

## 2. Transition & confidence language

The cockpit doesn't only show the current state — Setup Journey shows *change*, and
every card shows *how sure*. Both need trader phrasing.

### 2.1 Transition (from `pendingState` + `transitionProgress`)

| Engine field | Trader sees |
|---|---|
| `pendingState = TRENDING(UP)`, progress < 1 | "Starting to trend up" |
| `pendingState = RANGE_BOUND` | "Settling into a range" |
| `pendingState = EXPANSION` | "Starting to open up" |
| `pendingState = COMPRESSION` | "Starting to coil" |
| `previousState → primary` (committed) | "Was {prev label} · now {current label}" |

`transitionProgress` renders as the Setup-Journey progress affordance (e.g. a
partial bar), not a number the trader must interpret.

### 2.2 Confidence tier → trader phrasing

| Tier | Trader sees | Behavior |
|---|---|---|
| `HIGH` | shown plainly: "**Trend Day Up**" | drives setup gating |
| `MEDIUM` | "**Trend Day Up** · developing" | shown, softer |
| `LOW` | "**Mixed / unclear**" (state named in subtext) | not used to gate setups |
| `INSUFFICIENT` | "**Not enough signal yet**" | treated like `UNKNOWN` |

The `displayScore` (0–10) is the existing cockpit "8.2 / 10" affordance; the tier is
the word beside it.

---

## 3. Where translation lives

```
MarketStateEngine  ──►  MarketStateResult           (SYSTEM language: enums only)
                              │
                              ▼
        App\Livewire\Market\Support\MarketStatePresenter   (the ONLY translator)
              ├─ label(MarketStateResult): string          "Trend Day Up"
              ├─ caption(MarketStateResult): ?string        sublabel
              ├─ transitionLabel(MarketStateResult): ?string "Starting to coil"
              └─ confidenceWord(StateConfidenceTier): string "developing"
                              │
                              ▼
        Cockpit cards (Current Opportunity, Setup Journey, …)  (TRADER language)
```

- The presenter is **pure mapping** (enum → string), no business logic — trivially
  unit-testable and the single home of trader vocabulary.
- It lives in the **presentation layer** (`App\Livewire\Market\Support`), not in
  `app/Domain/MarketData` — the domain stays language-neutral.
- **Simple vs Pro** (the cockpit's existing toggle) may choose label vs label+caption,
  but both pull from this one presenter — never re-spelled inline in a blade.

---

## 4. Guardrails

- **Forbidden-vocabulary guard applies to every string this table produces.** "Trend
  Day Up", "Range Day", "Coil", "developing", "Mixed / unclear" are all descriptive
  and pass. Anything that creeps toward advice ("good day to buy", "favorable",
  "should fade") fails — caught by `MarketStatePresenterVocabularyTest`.
- **One token, one trader label.** No card invents its own wording for a state; if a
  surface needs different phrasing, it gets added here with a reason.
- **Engine tokens are append-only and stable.** Renaming a trader label is a copy
  change; renaming an engine token is a breaking contract change (touches snapshots,
  tests, `engineVersion`).
</content>
</invoke>
