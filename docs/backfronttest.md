# Strategy Lab — UX Design (DESIGN ONLY)

The Mode-A engine is usable; this phase designs the **complete Pillar 3 user
experience** before implementation. Per the brief: this is the *primary
operational interface* for Strategy Registry · Backtesting · Forward Testing ·
Capital Simulation · Strategy Comparison — not a minimal cockpit.

**Status: design complete, no code.** Full design in the canonical doc:
**`docs/STRATEGY_LAB_UX.md`** (read before implementing). Summary below.

**Governing rule:** *use existing Mode-A capabilities, invent nothing.* The doc
opens with a **capability ledger** (§0) mapping every UI element to the DTO
field that backs it, plus an explicit **deliberately-absent** list — win rate,
profit factor, expectancy, Sharpe, benchmark, regime, optimization, AI, and any
single composite "score" — so the UI can't imply a metric the engine doesn't
compute.

---

The nine requested views:

1. **Information architecture** — three objects: Strategy (durable registry
   unit) · Backtest (ephemeral, derive-on-read) · Forward Test (durable,
   snapshot ledger) + Compare/Home views. The IA makes "backtest is a
   re-runnable computation, forward test is the only durable result" visible.
2. **Navigation** — one new sidebar section "Strategy Lab" (Home · Compare);
   real deep-linkable routes for in-workspace tabs (Overview/Backtest/Forward);
   breadcrumbs; primary action always top-right.
3. **Page hierarchy** — routes + Livewire components under `/admin/lab`
   (home, strategies/{id}[/edit][/backtest][/forward], compare, new).
4. **Home** — registry table (with the study's coverage/expressibility badge so
   blocked strategies are visible pre-run) + active forward tests (the only
   persisted results, with feed-freshness).
5. **Strategy detail** — human-readable ruleset rendered from the DSL, coverage
   + expressibility inline, tabs to Backtest/Forward.
6. **Backtest page** — controls = exactly the `strategy:simulate` flags;
   **Capital hero with Gross vs Net always paired** + the real gross/net capital
   curve + cost breakdown; Signals/Trades/Outcomes stage panels; `TradeOutcome[]`
   table (CSV).
7. **Forward test page** — deploy form (freeze ruleset + capture baseline);
   when live: latest snapshot (signals/trades/open position/gross/net/maxDD),
   **deviation vs baseline with live n + "read with caution"**, net-capital
   ledger chart, and **feed health first-class** (FT-1's hard dependency).
8. **Compare page** — the study comparison format: identical columns, **Gross %
   and Net % adjacent, no composite score**; verdict taxonomy; blocked
   strategies shown with their gap; overlaid net capital curves; window + costs
   held constant across rows.
9. **Mobile** — sidebar→hamburger, tables→card lists, Backtest controls in a
   drawer with the Capital hero first, sticky Run/Deploy action bar, charts at
   reduced density; the **Gross/Net pair never wraps**.

Open build notes (§10): charting is the only new front-end primitive (curves are
just `float[]`); strategy editor palette is limited to real indicators/operators
with a raw-JSON fallback; backtests stay derive-on-read (no result caching in
this design); the Forward page must degrade on a stale feed rather than show
stale numbers.

---

**Mission context:** Pillar 1 Journal & Learning · Pillar 2 OI Intelligence ·
**Pillar 3 Strategy Validation** (here). Mode-A pipeline shipped; FT-1 and the
multi-strategy study are designed; this is the operator surface over all of it.
**Next:** design review → implement the Livewire components against §3 routes.
No implementation this phase.




Roadmap adjustment approved.

We are prioritizing Strategy Lab before Journal and OI Cockpit.

Reason:

Forward-test history cannot be recreated later. Every day not deployed is lost evidence.

Proceed with implementation of Strategy Lab UI based on STRATEGY_LAB_UX.md.

Implementation order:

1. Strategy Lab Home
2. Strategy Detail Workspace
3. Backtest Page
4. Forward Test Page
5. Compare Page

Requirements:

* Use existing Mode A engine only.
* Do not invent new metrics.
* Respect the capability ledger.
* Follow the routes and page hierarchy already defined in STRATEGY_LAB_UX.md.
* Livewire 3 + AdminLTE conventions.
* Deliver screen-by-screen.
* Present each screen for review before moving to the next.

Start with Strategy Lab Home only.
Stop after implementation and screenshots/description for review.










