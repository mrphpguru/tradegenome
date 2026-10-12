# Canonical Trading Rulebook — Stage 1 Audit and Migration Plan

Status: **Stage 1 (audit only, no code changed)** · 2026-10-11 · scope `bots/xau_screenshot/`

Source of the canonical rules: `docs/AiBot/img/Trading Rulebook and Bot Settings Dashboard.png` and the
"Canonical Trading Rulebook and Project-Wide Strategy Settings" brief. Standing rule: **one rulebook, every module
follows it; a rule change reflects across the whole project.**

## 1. CoinDCX facts (checked 2026-10-11 against the public CoinDCX API)

| Fact | Value | Source |
|---|---|---|
| Pair | `B-XAU_USDT`, linear perpetual, quoted and settled in USDT | `/exchange/v1/derivatives/futures/data/instrument` |
| Contract | `unit_contract_value 1.0` → quantity 1 = 1 troy oz XAU | same |
| Price tick | 0.01 | same (`price_increment`) |
| Quantity step / minimum | 0.001 / 0.001 | same |
| USDT→INR | fixed `conversion_price 102.0` (last updated 2026-05-26) | `/api/v1/derivatives/futures/data/conversions` |
| Price scale | CoinDCX 4195.62 vs TradingView XAUUSD 4194.65 (same scale) | live, 2026-10-11 |

World XAUUSD convention: 1 pip = 0.10, so "100 pips" = 10.00 price points. The bot locked **1 pip = 0.01** on
2026-10-08, which made every pip-based distance 10× too small. The rulebook removes pips: all distances are price
points. Currency stays illustrative (the API evidence is noted, but no real fill has been reconciled).

## 2. Where rules are defined today (duplication inventory)

| Rule | Defined in | Value today | Rulebook v1.0 |
|---|---|---|---|
| Pip size | `config.py` `DEFAULT_PIP_SIZE` (+ `.env` `XAU_PIP_SIZE`) | 0.01 | removed — price points |
| Room minimum | `config.py` `DEFAULT_MIN_ROOM_PIPS` (+ `.env`), used by `rules.rule_room`, `diagnostics`, `replay`, `harness`, `live_check`, `battle`, `market_map` | 100 pips = **1.00** | **10.00** points |
| Ladder E1/E2/E3 qty, spacing | `backtest/ladder.py` `QTY`, `SPACING` | 0.30, 3.00 | 0.30, 3.00 (same) |
| Initial stop | `ladder.py` `FIXED_STOP`; `simulate.py` `INITIAL_STOP` | ladder 10.00; Phase 1 −100 pips = **1.00** | 10.00 |
| Milestones | `ladder.py` `M5, TP1, TP2`; `simulate.py` `T1, T2` | ladder 5/10/15; Phase 1 +5/+15 pips = **0.05/0.15** | 5.00 / 10.00 / 15.00 |
| Stop after +5.00 | `ladder.py` `STOP_AFTER_M5` | ref **+5.00** (zero room) | ref **−5.00** |
| Stop after +10.00 | `ladder.py` `STOP_AFTER_TP1` | ref **+3.00** (a loosening) | ref **+5.00** |
| Booking share | `ladder.py` `BOOK_SHARE`; `simulate.py` `T1_SHARE/T2_SHARE/RUNNER_SHARE` | ladder 30%/30%; Phase 1 30%/20%/50% | 30% / 30% |
| Lot rounding | `ladder.py` `LOT_STEP` | 0.01 down | 0.01 down (same) |
| TP2 behaviour | `ladder.py` `CLOSE_ALL/TRAIL`; Phase 1 has no TP2, a 1m EMA5-cross runner | — | Close All or Trail (15m close across EMA5) |
| Replay horizon | `ladder.py` `HORIZON` | 14 days | 14 days (same) |
| Coach "E2" retest tolerance | `coach/context.py` `E2_TOLERANCE` | 20 pips = 0.20 | see decision D4 |
| Stop/target drawing in Trade Explorer | `backtest/trade_explorer.py` (`INITIAL_STOP * PIP`, `T1 * PIP`) | Phase 1 levels | rulebook levels |
| Currency | `backtest/report.py` (`--qty`, `--usdt-inr`, `pips × PIP × qty`) | Phase 1 only | illustrative 102, labelled |
| Pip-denominated display | `battle.py`, `location.py`, `market_map.py`, `coach.py`, `desktop.py`, `inspector_view.py`, `formatter.py`, `diagnostics.py`, `questions.py`, `timeline*`, `trade_explorer_view.py`, `backtest_view.py` | "N pips" (0.01) | "N.NN points" |

### Modules that still run the Phase 1 (pip) strategy

The Phase 1 engine (`backtest/simulate.py`) is not only the "Backtest" button. It also produces:

- the live coach's **"WHAT HAPPENED NEXT"** line (`coach/desktop.py` via `coach/inspector.simulate_outcome`);
- the **Candle Inspector** outcome panel (`coach/inspector.py`, `inspector_view.py`);
- the **Decision Timeline** outcomes and overlap logic (`coach/timeline.py`);
- the **Trade Explorer** and **Backtest** windows (`backtest/report*.py`, `trade_explorer.py`, `coach/backtest_view.py`);
- `backtest run` CLI and `parity` (parity compares signals only — unaffected by the trade rules).

So today the coach shows Phase 1 outcomes in four places while the Trade Simulator and Ladder Backtest use the
ladder. That is the main violation of "one rulebook".

### Already canonical (no change needed)

- One ladder engine (`backtest/ladder.simulate`) behind one door (`backtest/ladder_inputs.run_signal`), used by
  both the Trade Simulator and the Ladder Backtest; an AST test enforces the door and parity tests prove identical
  snapshots.
- Data rules (verified 1m inside parity-verified 15m, no look-ahead, no invented exits, 14-day horizon,
  adverse-first + ambiguity flag, next-minute stop activation) live once in `ladder.py` / `ladder_inputs.py`.
- Six-rule signal engine: one implementation (`rules.evaluate`); only its room threshold and unit come from config.

### Persistence available

No configuration or versioning infrastructure exists in the bot. Local state lives under `storage/` (gitignored):
`storage/bot-coach/` (`attempts.jsonl`, `auto_state.json`) and `storage/bot-backtest/` (cache + `reports/`). Three
Phase 1 report folders exist (`20261010_171720`, `_172114`, `_185113`); they hold no rule-set stamp.

## 3. Proposed architecture (smallest safe design)

```
bots/xau_screenshot/rulebook/
  model.py      RuleSet (frozen dataclass, Decimal fields) + validate() → list of errors
  builtin.py    DEFAULT_V1 — the canonical v1.0, in code (immutable, ships with the repo)
  store.py      versions on disk: storage/bot-rules/versions/<id>.json (write-once), active.json (pointer),
                history.jsonl (append-only: saved/activated, when, by "local user", note); import/export JSON
  __init__.py   active() → the one active RuleSet; get(version_id) → a pinned RuleSet
```

- **Saved versions are immutable** (write-once files, checked by content hash); editing creates a new version.
- **Exactly one active version**; if `storage/bot-rules/` is missing or invalid the built-in v1.0 is active, and the
  UI says so (no silent fallback to anything else).
- **Every run pins a snapshot:** the engine takes a `RuleSet` argument (no module constants); every Ladder Backtest
  report folder gets `rules.json` (the full snapshot) and the report/CSV/simulator header show
  `Rule set v1.0 (hash …)`. Opening an old report re-reads its own `rules.json`; if it differs from the active one,
  a warning banner says so. Old reports are never recalculated.
- **Live coach:** reads `active()` once per evaluated candle and shows the version in the header. `attempts.jsonl`
  format is unchanged; `history.jsonl` (activation times) maps any past attempt to the rules in force.
- **Editable in the UI (v1):** room minimum, entry spacing and quantities, initial stop distance, milestone distances,
  booking shares, stop-after-milestone offsets, TP2 mode default, stop policy default, lot step, replay horizon,
  illustrative INR rate. **Not editable:** the six rules' logic, EMA length 5, data/fill rules (shown read-only).
- **Validation:** positive distances; milestones strictly increasing; quantities ≥ lot step, total ≤ max; booking
  shares sum < 100%; E3 offset > E2 offset; ladder entries inside the initial stop or explicitly cancelled; stop
  after each milestone protective-or-better and never looser than the previous stop.

## 4. Migration plan (stages from the brief)

| Stage | Work | Risk control |
|---|---|---|
| 2 | `rulebook/` package, validation, versions, history, import/export; **Trading Rules window** (tabs: Signal, Entries, Stops & Exits, Execution & Data, Units & P&L, Display, History) with formulas/examples, compare-with-active, Save as new version, Activate, Reset unsaved. Header button + active-version badge. | No engine reads it yet → zero behaviour change in this stage. |
| 3 | Ladder engine takes a `RuleSet` (constants removed); simulator + Ladder Backtest pass the active/pinned set; `rules.evaluate` room threshold from the rulebook in points (`room_points`); pips removed from config and display ("points"). Parity + regression tests (4197.76 → 4187.76 / 4207.76, milestone stops, quantities). Guard test: no strategy literal outside `rulebook/`. | The v1.0 numbers change results deliberately (−5/+5 stops, room 10.00); tests pin them. |
| 4 | Phase 1 → **"Legacy · pip strategy (v0)"**: engine + 3 old report folders kept read-only, labelled everywhere as legacy and not current; the Backtest button opens the Ladder Backtest; coach "What happened next", Inspector, Timeline and Trade Explorer switch to the canonical ladder engine. | Old reports untouched on disk; each shows a "legacy rules" banner. |
| 5 | Full suite, docs (`docs/AiBot/TRADING_RULEBOOK.md`), final architecture. | — |

## 5. Decisions required before Stage 3

- **D1 — Stop never loosens (clamp).** With the fixed 10.00 stop the "ref − 5.00" stop is always tighter than the
  initial stop. But under the Structural, Wider or Manual policy the initial stop can be closer than 5.00, so
  "ref − 5.00" would *loosen* it. Proposal: the stop after a milestone = the tighter of (current stop, rule level),
  logged when the clamp applies.
- **D2 — Room 10.00 applies to the live coach.** Approved in the brief; the coach will answer WAIT more often. The
  rule's logic is unchanged; only its threshold and unit move to the rulebook.
- **D3 — Phase 1 is retired as current strategy** (kept as labelled legacy) and the coach's "What happened next",
  Inspector, Timeline and Trade Explorer switch to the ladder engine.
- **D4 — Coach "E1/E2/E3" phase labels.** `coach/context.py` names EMA-sequence labels E1/E2/E3 (E2 = an EMA retest
  within 0.20 inside 6 candles). They are context labels only, but they clash with the ladder's E1/E2/E3 entries.
  Proposal: keep the logic and the 0.20 tolerance (moved into the rulebook as `ema_retest_tolerance`), rename the
  labels in the UI to "EMA cross / retest / continuation" so "E2" means only the ladder entry.
