# TradeGenome — Broker Trade Import (Phase IMP-1)

> Canonical architecture reference for the Broker Import Workspace — the
> ingestion layer that turns broker exports into native executions.
> Owned by the new `BrokerImport` domain.
> Builds on `docs/SYSTEM_ARCHITECTURE.md`, `docs/CODING_STANDARDS.md`,
> `docs/DATABASE_DESIGN.md`.

## 1. Purpose & Scope

Real traders already have raw broker fills exported from their broker.
Re-keying trades into TradeGenome is friction that breaks the
"reviewing and organizing a trading session" feel the product is
aimed at. IMP-1 closes that gap.

**The goal**: a trader uploads a broker CSV, organizes the rows into
the trades they actually took, associates them with a strategy, and
the system materializes them as native `StrategyExecution`s
indistinguishable from manually-captured ones — fully replay-, review-,
analytics-, and insight-ready.

**In scope (IMP-1)**:
- Single broker, single export type: **Kotak Neo Positions CSV**
- Symbol parsing for NSE options (`NIFTY 23500 CALL 26 MAY NSE`)
- Trader-driven row → trade composition (no auto-detection of structure)
- Strategy association (existing / new / skip)
- Per-leg direction assignment (long / short)
- One-trading-date stamp per import, with data-aware fallback
- Materialization into existing models — no schema change

**Out of scope (defer)**:
- Other brokers (Zerodha, Upstox, Dhan, etc.)
- Kotak Neo Trade Book / Order Book (timestamped fills) — that's **IMP-2**
- AI strategy inference / auto-tagging
- Auto-journaling on import
- Reconciliation against existing executions, dedup heuristics beyond exact-file detection
- Accounting / P&L reports / tax exports
- Bulk multi-CSV imports

## 2. Trader Mental Model & Mapping

The trader thinks in **trades**. A "trade" can be one option position
(long call) or several option positions structured together (synthetic
future, vertical spread, iron condor, hedged structure). What makes
something "one trade" is a trader decision, not a system inference.

The system already supports this exactly:

```
StrategyVersion           — "Scalping EMA Mean Reverse"
  └─ ExecutionGroup       — ONE TRADE (trader-composed)
       ├─ StrategyExecution  — ONE OPTION LEG (long or short)
       │     ├─ TradeLeg  — open  (kind=entry, side=buy|sell)
       │     └─ TradeLeg  — close (kind=exit,  side=opposite)
       └─ ... more StrategyExecutions if the structure has more legs
```

Vocabulary used in this doc and the UI:

| Trader word | Schema entity | Notes |
|---|---|---|
| Strategy | `Strategy` + `StrategyVersion` | Trader picks an existing version or creates a new one |
| Trade | `ExecutionGroup` | Trader-composed, holds N legs |
| Leg | `StrategyExecution` | One option instrument with its own direction (long/short) |
| Fill | `TradeLeg` | Open or close for that instrument |

This is **Option A** from the design discussion — zero schema change,
multi-symbol "trade" represented via `ExecutionGroup`.

## 3. Supported Input — Kotak Neo Positions CSV

A Positions export is **already aggregated per symbol**: buy avg + sell
avg + total qty + net P&L per option contract. No timestamps, no
individual fills. One row = one closed option position.

**Header signature (used for parser identification)**:
```
Name,Product Type,Avg. Price,Net Shares,Profit/Loss,
Buy Qty,Buy Avg. Price,Buy Amount,
Sell Qty,Sell Avg. Price,Sell Amount,
Status,Carry Forward Quantity
```

**Required behavior**:
- Drop the trailing `Total` row (`Name == 'Total'`)
- Drop rows with `Carry Forward Quantity > 0` (still open — out of scope for IMP-1)
- Drop rows where `Status != 'CLOSE'` (defensive — current spec only handles closed positions)

## 4. Architectural Overview

New bounded context: `app/Domain/BrokerImport/`.

```
app/Domain/BrokerImport/
├── Parsers/
│   └── KotakNeoPositionsParser.php         — CSV → NormalizedRow DTOs
├── Symbols/
│   └── NseOptionSymbolParser.php           — "NIFTY 23500 CALL 26 MAY NSE" → parts
├── DTOs/
│   ├── NormalizedRow.php                   — raw row parsed + symbol decomposed
│   ├── ImportTradeDraft.php                — trader-composed group of legs (pre-commit)
│   └── ImportLegDraft.php                  — one leg + direction (pre-commit)
├── Actions/
│   └── ImportTradeDraftsAction.php         — commits drafts → ExecutionGroup/Execution/Legs
├── Services/
│   └── ImportBatchHasher.php               — file-level dedup ("you already imported this")
└── Enums/
    └── BrokerSource.php                    — kotak_neo_positions (only value in IMP-1)
```

**Livewire layer** (`app/Livewire/BrokerImport/`):
- `UploadScreen` — file picker + strategy + trading date
- `ComposeScreen` — left-pane parsed rows, right-pane trade cards (drag/select)

**Persistence**: reuses `execution_groups`, `strategy_executions`, `trade_legs`
exactly as they exist today, plus **one additive migration** for traceability:

- Add `import_batch_id` (UUID, nullable, indexed) to `strategy_executions`
- Add `imported_from` (string enum, nullable) to `strategy_executions`
  — values: `kotak_neo_positions` (only valid value in IMP-1)

Both columns are nullable so natively-captured executions remain unaffected.
The columns let imported executions be traced back to their source CSV,
support "View import batch" navigation in the workspace, and make
"undo import" possible should it become necessary later (not in IMP-1).

## 5. CSV Parsing & Normalization

`KotakNeoPositionsParser` is intentionally narrow — one CSV shape, one
broker. Pluggability comes when IMP-2 arrives, not now.

**Output DTO** (`NormalizedRow`):
```
symbol_raw      : "NIFTY 23500 CALL 26 MAY NSE"
underlying      : "NIFTY"
strike          : 23500
opt_type        : "CALL" | "PUT"
expiry          : Carbon (parsed "26 MAY" against trading date's year)
exchange        : "NSE"
product         : "NRML"
buy_qty         : 65
buy_avg_price   : 202.80   (string, fed to bcmath downstream)
sell_qty        : 65
sell_avg_price  : 216.60
realized_pnl    : 897.00
status          : "CLOSE"
```

**Parser failure mode**: if a row's symbol doesn't match the expected
shape, the row is kept but flagged `unparseable`. The compose screen
shows it greyed out with a "skip / fix" hint. **Never silently drop.**

## 6. Grouping & Composition

This is the heart of the workflow — and it is deliberately **not an
automatic detector**.

**What the system does (cluster suggestion only)**:
- Group parsed rows by `(underlying, expiry)` in the compose screen UI
- Render rows inside the same cluster visually grouped
- This is a **hint**, not a decision

**What the trader does (composition)**:
- Selects rows + clicks "New trade from selected" → creates an `ImportTradeDraft`
- Each draft holds N `ImportLegDraft`s
- Trader names the trade (default: "{underlying} {expiry} trade #N")
- Trader toggles long/short per leg (default: long)
- Trader can remove a leg, dissolve a trade, or move rows between trades

**Optional helper button** — `Auto-pair by strike`. For the common
synthetic-future case (CALL + PUT at same strike), one click pairs
matching strikes into individual trades. This is a *convenience*, not
a heuristic the system relies on. Trader can ignore it.

**No structure presets** in IMP-1 (no "iron condor template", no
"vertical spread template"). Adding those is a future user-friendliness
pass once we see what traders actually compose repeatedly.

## 7. Timestamp Handling

**Rule: data-aware. Use what's in the CSV when present; fall back when not.**

Positions CSV has no timestamp columns, so the fallback path is what
runs today. Future broker exports (Trade Book in IMP-2, other brokers
later) may have explicit timestamps — the parser is responsible for
extracting them when present. Importer must not hardcode times when
data is available.

**Fallback path (when CSV provides no timestamps)**:
- Trader supplies one **trading date** on the upload screen
- `StrategyExecution.opened_at` = trading date @ 09:15 (NSE open)
- `StrategyExecution.closed_at` = trading date @ 15:30 (NSE close)
- `TradeLeg.executed_at` for the opening leg = `opened_at`
- `TradeLeg.executed_at` for the closing leg = `closed_at`
- Spreading open/close across the session preserves visual chronology in replay
- Trader can edit `opened_at` / `closed_at` per-execution in the workspace after import

**Default times by market** (extension point, not for IMP-1):
- NSE / NSE-derivatives: 09:15 / 15:30
- MCX: 09:00 / 23:30 (commodity hours)
- Other markets: out of scope until the parser sees a non-NSE symbol

In IMP-1 only NSE option symbols are parsed, so only the NSE defaults are wired up.

## 8. Direction & Leg Materialization

`StrategyExecution.direction` is set per leg by the trader (long / short)
during composition. From that direction, the two `TradeLeg`s are
deterministically constructed from the CSV's buy/sell averages:

| Direction | Opening leg | Closing leg |
|---|---|---|
| Long | `kind=entry, side=buy, price=buy_avg, qty=buy_qty` | `kind=exit, side=sell, price=sell_avg, qty=sell_qty` |
| Short | `kind=entry, side=sell, price=sell_avg, qty=sell_qty` | `kind=exit, side=buy, price=buy_avg, qty=buy_qty` |

`realized_pnl` on the `StrategyExecution` comes directly from the CSV's
`Profit/Loss` column — **not** recomputed. This is intentional: the
broker's reported P&L is authoritative for backfilled positions, and
fees/charges that we don't see in the Positions CSV are already baked
into it.

**Replay implication**: when `ExecutionLifecycleOrchestrator` replays
these legs, it will derive a P&L from prices. If the derived P&L
disagrees with the stored `realized_pnl`, an `execution.replay_mutated`
workflow event is fired (per the existing invariant in `CLAUDE.md`).
That's expected behavior — the audit trail shows the divergence
exists because the broker P&L includes fees the legs don't carry.

## 9. Import Workflow UX

**Two screens, no wizard.** Three if you count the "done" confirmation.

### Screen 1 — Upload

- Drag/drop CSV (or file picker)
- "Which strategy?" → searchable picker over user's `StrategyVersion`s, with inline "+ Create new" and a "Skip for now" option
- "Trading date" → date picker, defaults to today
- File hash computed client-side → "You imported this file on {date}" warning if duplicate
- **Continue →**

### Screen 2 — Compose

Two-pane layout. Left pane: parsed rows, grouped visually by
`(underlying, expiry)`. Right pane: the trades being built.

Left-pane row shows:
- Symbol (parsed, human-readable)
- Buy qty @ buy avg → sell qty @ sell avg
- Realized P&L
- Checkbox for selection

Right-pane trade card shows:
- Editable name
- One row per leg with a `long / short` toggle and a remove (×) button
- Running aggregate P&L for the trade
- "Dissolve trade" button (returns legs to left pane)

Bottom action bar:
- **+ New trade from selected** (creates a trade from currently-checked rows)
- **Auto-pair by strike** (optional helper, see §6)
- **N trade(s), M leg(s) ready — Import** (primary CTA, disabled until ≥1 trade is composed)

Unparseable rows render greyed out with an explanatory tooltip and
cannot be added to a trade.

### Screen 3 — Done

- "{N} trades imported under {strategy name}. Total P&L: {sum}."
- Links: "View first trade in workspace →", "Import another CSV →"
- Stays on a confirmation route — does not redirect mid-import.

## 10. Persistence — Mapping to Existing Models

`ImportTradeDraftsAction` runs **inside a single DB transaction** per
import batch. For each `ImportTradeDraft`:

1. Create `ExecutionGroup` (`label` = trade name, `strategy_version_id`
   = chosen version, `decided_at` = trading date)
2. For each `ImportLegDraft`:
   - Create `StrategyExecution` (`status` = `CLOSED`, `direction` =
     trader-set, `symbol` = the parsed option symbol, `realized_pnl`
     = CSV value, `opened_at` / `closed_at` per §7)
   - Create two `TradeLeg`s per §8
3. Stamp `import_batch_id` (one UUID per import batch, shared across all
   executions in that batch) + `imported_from` = `kotak_neo_positions`
   on every created `StrategyExecution`

If any single trade fails to materialize, the whole transaction rolls
back. The trader sees the failure on the same compose screen and can
fix and retry — no partial imports.

**Workflow events**: each materialized execution should fire the
existing `execution.opened` + `execution.closed` events through
`WorkflowEventRecorder` so workflow instrumentation and analytics see
these executions as first-class. They must look identical to natively
captured executions downstream.

**Invariant respected**: `ExecutionLifecycleOrchestrator` remains the
only path to mutate `realized_pnl` / `realized_r` on an open execution.
For closed-and-backfilled executions imported in a single transaction
that creates them already-closed, the orchestrator is invoked once to
seal the closed state with the broker-reported `realized_pnl`.

## 11. Edge Cases

| Case | Handling |
|---|---|
| `Total` row in CSV | Dropped at parse time |
| `Carry Forward Quantity > 0` | Dropped at parse time (out of scope for IMP-1) |
| `Status != CLOSE` | Dropped at parse time (defensive) |
| Symbol doesn't match expected NSE option shape | Row flagged `unparseable`, shown but uneditable in compose screen |
| Expiry month parses but year ambiguous | Resolved against trading date — pick the nearest future expiry for that month |
| Duplicate file / re-export / re-poll | **Row-level dedup (see §14).** Already-imported positions are greyed out and uncomposable; an all-duplicate file shows "Nothing new to import". A unique index is the DB backstop. |
| Trader skips strategy association | Allowed. `strategy_version_id` is nullable on `execution_groups` (verify before build); if not, fail fast with a clear error |
| Trader composes 0 trades but clicks Import | CTA disabled; never reachable |
| Trader changes their mind mid-compose | All state is client-side until Import is clicked; navigating away discards drafts (with a confirm prompt) |
| Realized P&L sign disagrees with direction × (sell−buy) | Trust CSV. Do not "correct" it. Add a soft warning on the trade card |
| User uploads a non-Positions Kotak CSV (e.g. Trade Book) | Parser identification fails (header signature mismatch) → "This file looks like a Kotak Trade Book. Trade Book import is coming in IMP-2." |

## 12. Anti-Patterns (do not do)

- **Don't auto-detect structures.** No iron-condor recognizer, no
  spread recognizer. The trader composes. Recognizers are tempting
  and always wrong on the edge cases that matter.
- **Don't generalize the parser yet.** One class for Kotak Neo
  Positions. The right time to extract a parser interface is when
  IMP-2 (Trade Book) needs a second implementation.
- **Don't add a multi-broker abstraction.** `BrokerSource` enum has
  one value. That's correct. Adding "Zerodha", "Upstox" placeholders
  is design-ahead.
- **Don't add AI strategy inference.** Listed in `docs/task.md` as
  explicitly forbidden for this phase.
- **Don't auto-create journal entries on import.** A trader reviewing
  imported trades may want to journal selectively. Forcing one
  journal per imported trade pollutes the journal surface.
- **Don't validate CSV P&L against derived P&L at import time.** Fees
  make them legitimately differ. Replay handles divergence via
  `execution.replay_mutated` (see §8).

## 13. Future Phases (preview, not in IMP-1)

- **IMP-2 — Kotak Neo Trade Book CSV**. Real timestamps, individual
  fills. Brings the time-window grouping engine described in
  `docs/task.md` ("9:15 buy → 9:17 buy → 9:45 exit → one execution").
  Parser is a second implementation alongside `KotakNeoPositionsParser`.
- **IMP-3+ — Other brokers**. Zerodha Console exports, Upstox, Dhan.
  Pluggability emerges from having two real parsers, not before.
- **IMP-* — Structure presets**. If composition usage shows the same
  multi-leg shape repeatedly, ship one-click presets for it. Driven
  by observed friction, not anticipated convenience.

## 14. Row-level import dedup (added 2026-06-06)

The original file-hash dedup (§11) was insufficient — it only catches the
*exact same file*, is overridable, and misses re-exports and (future)
automated re-polls. Dedup now happens at the **position level**, source-agnostic,
because manual upload and the SA-2 feed both converge on `NormalizedRow`.

- **`dedup_key`** — a nullable column on `strategy_executions` (null for native
  captures). Deterministic content fingerprint from `ImportDedupChecker::key()`:
  the **instrument on a trading day**, never its prices/qty (a corrected
  re-export with a different P&L is still the same position). Source-aware
  discriminator: Positions CSV → trading date; contract note / trade book →
  the open/close fill times (so legitimate intraday re-entries stay distinct).
- **Unique index** `(user_id, dedup_key)` is the hard DB backstop. The
  add-column migration backfills existing `kotak_neo_positions` rows and, where
  pre-existing duplicates would collide, keeps the key on only the first
  (the rest stay null) so the index can be created without disturbing
  duplicates already on disk. Multiple NULLs coexist (native captures).
- **Compose screen** (option i): rows whose key already exists render greyed
  out + "already imported" and are uncomposable; `newRowCount` drives a
  "Nothing new to import" banner and the disabled Import CTA when a file is
  entirely duplicates. `ImportTradeDraftsAction` stamps the key on every
  imported execution; a `UniqueConstraintViolationException` on import is
  caught and surfaced as a friendly error (the UI exclusion is the primary guard).
- **Manual stays first-class.** This is the manual-path half of the broader
  plan; the same gate protects the automated SA-2 path for free when it lands.

Canonical code: `app/Domain/BrokerImport/Services/ImportDedupChecker.php`.
Tests: `ImportDedupCheckerTest` (6) + `BrokerImportWorkflowTest` re-import case.

## 15. Execution environment vs. import provenance (orthogonal axes)

> Folded in from the broker-architecture reconciliation (2026-06-07). This is the
> canonical statement of the rule — read it before adding a source value, an
> environment value, or a "where did this trade come from" query.

A `StrategyExecution` is classified on **two independent axes**. They are not
interchangeable and must never be collapsed into one field.

**1. `execution_environment` — *how* the trade was performed (market regime).**
The `ExecutionEnvironment` enum: `live` · `paper` · `backtest` · `replay`.
This is the analytics/comparison cohort axis (live-vs-backtest, paper-vs-live).
It has a non-null DB default of `live` and is indexed `(user_id, execution_environment, status)`.

**2. `imported_from` — *where* the record originated (provenance).**
Holds a `BrokerSource` value, or `NULL`. Tracked alongside `import_batch_id` and
`dedup_key`. Current `BrokerSource` values (the enum has grown past IMP-1's single
value as KN-1 / SA-2 landed):

| `imported_from` value | Source |
|---|---|
| `kotak_neo_positions` | Kotak Neo positions (CSV or sidecar feed) |
| `kotak_neo_contract_note` | Kotak Neo contract note (IMP-2) |
| `smartapi_positions` | Angel One SmartAPI position book (SA-2) |
| `NULL` | **Manually entered** — there is no `manual_entry` sentinel |

**The two axes are orthogonal.** A trade can be `execution_environment = live`
**and** `imported_from = kotak_neo_positions` simultaneously — both are true. A
backtested execution is `execution_environment = backtest` with `imported_from = NULL`.

**Rules:**
- **Never add `ExecutionEnvironment::Imported`.** "Imported" is provenance, not a
  market regime. If you reach for it, you want `imported_from` instead.
- **Manual = `whereNull('imported_from')`**, never `where('imported_from', 'manual_entry')`
  (that string is never written). Introduce an explicit sentinel only via a deliberate
  migration if absence-as-signal ever becomes insufficient.
- **`imported_from` stores the source-specific `BrokerSource` value** (`kotak_neo_positions`),
  not the bare `BrokerProvider` code (`kotak_neo`). `BrokerProvider` identifies the
  connection/session; `BrokerSource` identifies the import provenance. Don't conflate them.

Canonical enums: `app/Domain/Execution/Enums/ExecutionEnvironment.php`,
`app/Domain/BrokerImport/Enums/BrokerSource.php`,
`app/Domain/BrokerFeed/Enums/BrokerProvider.php`.
