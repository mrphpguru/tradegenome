# Trading Rulebook — canonical rules and the Trading Rules window

Status: **Stage 3 shipped — the rulebook drives the whole project** · 2026-10-11 · audit and plan: `RULEBOOK_AUDIT.md`

**Standing rule:** there is one rulebook and every module follows it. A rule change is made once, as a new rulebook
version, and reaches the whole project. There are no per-phase rule variants.

> The **active** version is used by the live coach (Rule 5 room), the Candle Inspector, the Decision Timeline and
> "What happened next", the Trade Simulator and the Ladder Backtest. Every run pins the version active when it starts;
> activating another version applies to the next candle or run and never changes a past result. The retired Phase 1
> pip strategy is kept only as clearly labelled **legacy (v0)**.

## Units

All distances are **actual XAU-USDT price points**: 1.00 is a price change of 1.00, the smallest increment is 0.01.
Pips are not used anywhere in the rulebook. A 10.00 stop is never reinterpreted as 100 pips or as 1.00.

## Rulebook v1.0 (built in, approved 2026-10-11, D1–D4)

| Section | Rule |
|---|---|
| Signal | All six rules must pass, otherwise WAIT. Rule 5 room ≥ **10.00** points from the completed close to the next opposing confirmed structure (D2). EMA5 on completed 15-minute candles (locked). |
| Entries | E1 0.30 at the open of the candle after the completed signal candle; E2 0.30 at E1 ∓ 3.00; E3 0.30 at E1 ∓ 6.00; max 0.90. |
| Initial stop | BUY E1 − 10.00, SELL E1 + 10.00 (4197.76 → 4187.76 / 4207.76). Default policy Fixed; structure validates, never silently replaces. |
| +5.00 | From the weighted-average filled entry (frozen as the reference): book 30% of the original filled quantity, cancel pending E2/E3, stop = reference − 5.00 (BUY) / + 5.00 (SELL). |
| +10.00 | Book another 30%; stop = reference + 5.00 (BUY) / − 5.00 (SELL). |
| +15.00 | Close All (default) or Trail (exit on a completed 15-minute close across EMA5, or the stop). |
| D1 | Stops never loosen for Fixed, Structural, Wider and Manual initial-stop policies: at each stop movement the more protective of the proposed level and the active stop is kept; both candidates and the selected level are logged (`stop_move` / `stop_keep`). |
| Execution | Verified 1m inside verified 15m only; no look-ahead; adverse-first with ambiguity flag; moved stop from the next minute; no invented exit; 14-day window; quantities round down to 0.01. |
| Units & P&L | Price points × lots. CoinDCX: 1.00 lot = 1 troy oz (instrument API, not reconciled with a fill). ₹102/USDT is illustrative only. |
| D4 | E1/E2/E3 mean ladder entries only. The coach's EMA-sequence labels are shown as "EMA cross / retest / continuation" (logic and the 0.20 / 6-candle retest rule unchanged; the codes E1/E2/E3 stay internal and in `attempts.jsonl`). |

Locked fields (EMA length, EMA retest tolerance and window, stops-never-loosen, price tick, contract size, display
decimals) are stored in every version for reproducibility but cannot be changed by a saved version.

## Code

```
bots/xau_screenshot/rulebook/
  model.py     RuleSet (frozen, Decimal), FIELDS (one description per parameter), parse_value, validate, compare
  builtin.py   V1 — rulebook v1.0
  formulas.py  plain-language formulas and worked examples per section
  store.py     RulebookStore — versions, active pointer, history, import/export
bots/xau_screenshot/coach/rules_view.py   TradingRulesWindow
```

The coach header has a **Rules v1.x** button (the active version; `⚠` if the saved pointer is unusable).

## Storage and versioning

`storage/bot-rules/` (gitignored, local to this machine, like `storage/bot-coach/`):

| File | Written | Purpose |
|---|---|---|
| `versions/v1.N.json` | once (exclusive create; never overwritten) | one saved version: format, schema, id, created_at, note, parent, source, imported_from, hash, rules |
| `active.json` | atomic replace (temp file + rename) | `{"active", "hash", "activated_at"}` — the one active version |
| `history.jsonl` | append only | every save, import and activation: when, event, id, hash, by ("local user"), note |

- **Immutable versions:** a saved file is used only if its rules hash to the stored `hash`, its id matches its file
  name, and it validates. A file edited by hand is listed as unusable and never used.
- **Exactly one active version:** the pointer holds one id. With no pointer the built-in v1.0 is active. An unusable
  pointer shows the built-in v1.0 **with a visible warning** (window and header badge) — never silently.
- **Save** validates, refuses duplicates of an existing version, assigns the next id, and does **not** activate.
- **Activate** applies only to a saved version; unsaved form edits can never be activated.
- **Reset** discards unsaved form edits only; nothing on disk changes.
- **Compare** lists every field that differs between the active version and the viewed version or the form.
- **Export** writes the viewed saved version as JSON. **Import** checks format, schema, every field (exact text
  numbers only, no floats), unknown or missing fields, the hash when present and full validation, then saves it as
  a new inactive version. A rejected import changes nothing.

Rule-set identity for reports is the pair `id · hash` (for example `v1.0 · 4f12017437a9`). Stage 3 stamps it into
every report, CSV and simulator view, with a full rules snapshot per report folder.

## Validation (rejected configurations)

Negative or zero distances; more than 2 decimals on a price distance; quantities not on the lot step or zero;
E3 not beyond E2, or at/beyond the initial stop; milestones not increasing; bookings that leave nothing for
milestone 3 or round down to zero; a milestone stop at or beyond its own milestone level (not protective); a stop
after +5.00 looser than the initial stop, or a stop after +10.00 looser than the one after +5.00 (D1); a replay
window outside 1–14 days; a non-positive INR rate; unsupported choices; any change to a locked field.

## Stage 3 — integration

### Who reads what

| Module | Rule set | Pinning |
|---|---|---|
| Live coach (`coach/auto.py`, desktop, CLI `senior` / contest) | active version, read for every coached candle (`active_version`) | the candle's context carries its version; the live check reuses it |
| Six-rule engine (`rules.evaluate`, `diagnostics`, `replay`) | `min_room` in price points (Rule 5) | passed explicitly by every caller (guard test) |
| Candle Inspector, past-signal markers, Decision Timeline, "What happened next" | active version at the start of the inspection / marker set / timeline | one version per run; outcome = the canonical ladder engine (the Trade Simulator's), not the Phase 1 engine |
| Trade Simulator | active version when the replay is loaded, or a Ladder Backtest trade's own | `SimulationRun.version`; the panel shows `Rule set vX · hash` and warns if it is no longer active |
| Ladder Backtest (window + `backtest ladder`) | active version at ▶ Run, or `--rules <id>` | `LadderData.version` (signals replayed with its room), stamped in the report, every CSV row and `rules_<id>.json`; the window's *Download Trades CSV* writes the matching `rules_<id>.json` beside the CSV (verified id + fingerprint; an unrelated file of that name is never overwritten — the export is refused) |
| Ladder engine (`backtest/ladder.py`) | the `RuleSet` passed as `rules=` | pure: imports only the rule model |
| Legacy Phase 1 (`backtest/simulate.py`, `run`, the "Legacy Backtest" window, Trade Explorer) | `backtest/legacy.py` (v0: 1 pip = 0.01, Room 1.00) | labelled "LEGACY … not the current rules" everywhere; old reports untouched |

`rules=None` / `version=None` on a coach-level entry point means "the active version" (resolved once per run);
the pure engine functions default to the built-in v1.0. An unusable active pointer falls back to the built-in v1.0
**with a visible warning** (header badge ⚠, Trading Rules window, coach status, CLI line). The header badge re-checks the rulebook files every 3 s on the Tk
thread (no worker thread), so an activation made elsewhere — another window, the CLI — shows without a restart.

### Behaviour changes (approved D1–D4)

- **Room 10.00** (was 100 × 0.01 = 1.00): the live coach answers WAIT far more often; the recorded CoinDCX fixtures
  that were BUY/SELL with 1–3 points of room are WAIT under v1.0 (Rule 5).
- **Ladder stop moves:** +5.00 → reference −5.00 (was +5.00, zero room); TP1 → reference +5.00 (was +3.00, a
  loosening). D1 clamp for every policy.
- **Coach outcomes** (Inspector, Timeline, What happened next) now come from the ladder engine in point-lots, with
  the rule set named; they were Phase 1 pip results before.
- **Display:** distances in price points (`pts` in the compact Battle Map / Entry card lines); "100-pip room" is
  "Room"; the room mark shows the rule set's distance; EMA phases shown as cross / retest / continuation.

### Unchanged on purpose

- `attempts.jsonl` format: the learning-context location keys stay `*_pips` with whole hundredths of a price point
  (identical values to before), and the journey keeps the codes E1/E2/E3. `auto_state.json` is untouched.
- The six rules' logic (Rule 5 is still `distance ≥ minimum`, only the minimum and its unit come from the rulebook).
- Fill model: adverse-first ambiguity, next-minute stop activation, verified minutes only, no look-ahead, no invented
  exits.

### Tests

`test_xau_rulebook_integration.py`: no strategy literal, pip name or 14-day window outside the rulebook and the
legacy modules; every production call into a rule-dependent function passes the rule set; the live coach follows the
active version; one candle under two versions differs only by Rule 5; a simulator replay keeps its pinned version.
Ladder engine: v1.0 stop moves, D1 for Fixed / Structural / Wider / Manual, 4197.76 → 4187.76 / 4207.76, every rule
from the rule set. Ladder Backtest: pinned version, report/CSV/`rules_<id>.json` stamps, `--rules`, a written report
unchanged by a later activation, simulator ⇄ backtest parity. Every test runs against a temporary rulebook store;
coaching-feature tests that replay the recorded BUY/SELL fixtures activate an explicit test rule set (v1.0 with a 1.00
room, `conftest.signal_rules`) so those paths stay covered.

## Remaining stages

4 — retire the remaining legacy surfaces if wanted (the Legacy Backtest window and `run` stay read-only for the
stored v0 reports). 5 — final regression and architecture review.
