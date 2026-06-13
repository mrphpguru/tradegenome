# Mode A — StrategyEvaluator

Phase A2 approved (Signal Explorer, shipped). This phase converts entry **and
exit** rules into completed **trade events** — no PnL, no metrics, no capital.

**Status: SHIPPED — stop here, review before the BacktestEngine / CapitalSimulator.**

Scope delivered exactly as briefed: Strategy DSL + entry + exit + bar stream →
a `TradeEvent` stream only (entry ts/price, exit ts/price, bars held,
direction). Deliberately **not** built: PnL, win rate, PF, expectancy, capital
growth, metrics, BacktestEngine, CapitalSimulator, forward testing, UI.

---

## 1. Architecture

Built on the A2 seam (same `Strategy/` DSL, `IndicatorEngine`,
`ConditionEvaluator`); the evaluator adds the **exit side + position
lifecycle** downstream of entry edges. Pure core, I/O only in the command.

```
strategy:evaluate (command — DatasetGateway I/O only)
        │  Bar[]
        ▼
StrategyEvaluator (pure)
    ├── RulesetParser ──► indicators + entry tree + ExitSpec + Direction
    ├── IndicatorEngine ─► series map (name → float|null[], index-aligned)
    └── ConditionEvaluator ─► per-bar booleans
        │   entry edge (false→true) opens a position;
        │   exits checked each later bar in fixed precedence
        ▼
   TradeEvent[]  →  EvaluationReport (counts + holding stats)
```

**New types**

- `DTOs/TradeEvent` — one completed trade: direction, entry@/price, exit@/price,
  barsHeld, `ExitKind` reason. No PnL field by construction.
- `DTOs/EvaluationReport` — trade stream + entry/exit counts + avg/min/max
  holding; `hasOpenPosition()` when a trade is still open at window end.
- `Strategy/ExitSpec` — the parsed exit side: optional `signal` tree, `stop`,
  `target`, `time` (bars).
- `Strategy/BarrierSpec` — a stop/target distance in `points` | `pct` | `atr×mult`,
  resolved to a price level at the entry bar.
- `Strategy/ConsecutiveCondition` — "inner condition true for N consecutive
  bars" (e.g. *two consecutive closes below ema5* — the MODE_A exit example).
- `Services/StrategyEvaluator` — the lifecycle engine.
- `Console/Commands/StrategyEvaluateCommand` (`strategy:evaluate`) — mirrors
  `strategy:signals`; `--trades` lists each event.

**Exit DSL.** Two accepted shapes:
- bare condition tree — `"exit": {"any": [...]}` — treated as a signal exit
  (this is what the seeded EMA Triple Trend uses), with `consecutive` leaves
  supported; or
- structured — `"exit": {"signal": {...}, "stop": {...}, "target": {...}, "time": {"bars": N}}`.

**Lifecycle model (deterministic):** one position at a time (no pyramiding). A
fresh entry edge opens at the signal bar's **close**; while open, entry edges
are ignored. Exits are resolved each subsequent bar in precedence
**stop → target → signal → time**; if a stop and target could both be touched
intrabar the **stop is assumed first** (conservative). Stop/target fill at the
**barrier price**, signal/time at the **bar close**. Re-entry requires a new
false→true edge after going flat.

---

## 2. Tests

`tests/Unit/Domain/Validation/StrategyEvaluatorTest.php` — **10 tests**, pure
on in-memory `Bar[]`:

- signal exit fills at close (entry/exit ts + price + barsHeld)
- time exit after N bars
- long stop fills at the stop level; long target fills at the target level
- stop takes precedence over target on the same bar
- one-position-at-a-time + re-entry needs a fresh edge
- no exit rules → position stays open (entryCount > exitCount)
- holding statistics (avg/min/max over completed trades)
- **consecutive signal exit needs the full streak** (the canonical shape)
- bear direction inverts stop/target

Full Validation unit suite green: **41 passed / 132 assertions** (these 10 +
A2's `IndicatorEngineTest`/`SignalExplorerTest` + pre-existing).

---

## 3. Real statistics (real NIFTY 1-minute data)

`strategy:evaluate "EMA Triple Trend" --instrument=NIFTY --from=2026-05-14 --to=2026-06-12 --granularity=m1`
(7,500 bars — the only NIFTY m1 window currently ingested; entry = close above
ema5/ema20/ema50, exit = two consecutive closes below ema5):

```
Bars scanned:    7,500
Entries:         372
Exits:           371   (1 position still open at window end)
Holding (bars):  avg 8.1 · min 2 · max 39
Pure scan time:  26.2 ms   (excl. boot + DB read)
```

Sanity: A2 counted **577** raw entry *edges* on the same window; the evaluator
opens **372** positions because edges that fire while already in a position are
ignored — 372 ≤ 577 is the expected relationship. `min 2` bars is the floor the
"two consecutive closes" exit enforces.

---

## 4. Risks discovered

1. **Open position at window end** — entries (372) ≠ exits (371). A trailing
   open trade is not a completed event and is excluded from holding stats; the
   later metrics phase must decide mark-to-window-close vs. drop.
2. **Fill realism is optimistic** — entry fills at the *signal bar's close*
   (real fills are nearer next-bar open); stop/target assume the exact level is
   touchable with no slippage / gap-through; intrabar stop-vs-target order is
   unknowable from OHLC (we assume stop-first). All to revisit in the
   CapitalSimulator phase — none affect the trade-event counts, only future PnL.
3. **`consecutive` is the only multi-bar operator** — richer state (trailing
   stop, "highest high of last N", break-even moves) isn't expressible yet.
4. **Single position / whole-strategy direction** — no pyramiding/scaling, and a
   ruleset is long XOR short (no per-signal direction / reversals).
5. **ATR barriers are warmup-gated** — an ATR stop/target is inactive until its
   ATR series is valid; only bites if a barrier references a longer indicator
   than the entry already requires.
6. **Name/contract divergence** — this `Services\StrategyEvaluator` (A2 DSL →
   trade events) co-exists with the older, unused `Contracts\StrategyEvaluator`
   interface and its `ValueObjects\{Ruleset,Signal,Condition,ExitRule,RiskModel}`
   (returns `Signal[]`). Those predate A2 and are now superseded by the
   `Strategy/` DSL — reconcile or remove them before they mislead.

---

**Next (pending review):** trade events → PnL/return per trade → win rate /
profit factor / expectancy / drawdown → CapitalSimulator. Do not start
automatically.
