# Strategy Lab (Pillar 3 · Mode-A Strategy Validation)

The operator surface + engine that answers **"does this strategy deserve capital?"** —
pre-register a hypothesis, then confront it with evidence (gross-vs-net after real costs,
descriptive-only). Mounted at `/admin/lab`. Code: `app/Domain/Validation/`, `app/Livewire/Lab/`.

| Doc | What it covers |
|---|---|
| [MODE_A_STRATEGY_VALIDATION_DESIGN.md](MODE_A_STRATEGY_VALIDATION_DESIGN.md) | The Mode-A engine: evaluate → backtest → simulate. Descriptive, derive-on-read. |
| [VALIDATION_CONTEXT_DESIGN.md](VALIDATION_CONTEXT_DESIGN.md) | The Validation bounded context (owns its own candle-based `RegimeClassifier`; boundary decisions). |
| [STRATEGY_LAB_UX.md](STRATEGY_LAB_UX.md) | Operator UX — Home / Detail / Backtest / Forward / Compare; the capability ledger (what may be shown). |
| [STRATEGY_CREATION_WIZARD.md](STRATEGY_CREATION_WIZARD.md) | Draft → Validate → **Lock** wizard; the immutable pre-registered Strategy Thesis (the spine). |
| [FT-1_FORWARD_TEST_ENGINE.md](FT-1_FORWARD_TEST_ENGINE.md) | Forward-test engine: deploy → watch → snapshot ledger → pause/kill. |
| [PHASE_3A_THESIS_VS_REALITY.md](PHASE_3A_THESIS_VS_REALITY.md) | **(design)** The graded "Thesis vs Reality" review artifact + the bridge to the Trader Journal. PF-by-regime (§2.5) is now wired. |
| [STRATEGY_INTELLIGENCE.md](STRATEGY_INTELLIGENCE.md) | Canonical strategy-intelligence design. |
| [STRATEGY_VALIDATION_STUDY.md](STRATEGY_VALIDATION_STUDY.md) | The validation study — the seed example strategies (`lab:seed-strategies`). |
| [VALIDATION_PROGRAM_STATUS.md](VALIDATION_PROGRAM_STATUS.md) | Rolling program status for the validation track. |
| [strategy-factory/](strategy-factory/README.md) | **Strategy Library ("Strategy Factory") — architecture handbook (design only, no code).** The curated, cloneable catalog that sits on top of the Lab: browse → study → Clone into Strategy Lab. Catalog identity decoupled from executable capability so all strategy types (SMC, options, futures combos) plug in one-by-one. Start here for any Library work. |

> Folder created 2026-06-27 — first folder of the `docs/` reorg (per-program grouping). The
> rest of `docs/` is still flat for now; related tracks (Pillar 1 / Trader Journal in
> `docs/PILLAR_1_*.md`, the cross-cutting `docs/MASTER_PRODUCT_MAP.md`) move in follow-up commits.
