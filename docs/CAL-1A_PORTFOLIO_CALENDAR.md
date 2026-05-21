# TradeGenome — Portfolio Calendar (Phase CAL-1A)

> Canonical architecture reference for the Portfolio Calendar — a
> time-oriented operational surface over the trader's own execution
> history. The calendar is a **navigation layer**, not an analytics
> destination.
> Builds on `docs/SYSTEM_ARCHITECTURE.md`, `docs/CODING_STANDARDS.md`,
> `docs/ANALYTICS_FOUNDATION.md`, `docs/INSIGHT_LAYER.md`,
> `docs/WORKFLOW_INSTRUMENTATION.md`.

## 1. Purpose & Scope

Traders think in **days, weeks, sessions, streaks, profitable periods,
drawdown periods** — not in static metric tables. The existing
analytics + insight surfaces answer "what shape is my trading?", but
they do not answer the operational question "what happened on the
days I actually traded, and where do I pick up?". CAL-1A closes that
gap.

**The goal**: a trader opens the calendar, scans the month, sees the
shape of recent activity at a glance, and clicks into a day to recover
context — executions, journal entries, reviews owed, evidence captured.
The calendar does not interpret. It surfaces and navigates.

**In scope (CAL-1A — Portfolio Calendar)**:
- One new route, one Livewire root, one DayDetailPanel.
- Monthly grid (desktop) + vertical week stack (mobile).
- Per-day rollup: P&L, execution count, review-gap presence, distinct strategy count, journal-entry count.
- Weekly totals as a projection of the daily rollup — no separate aggregation.
- Drill-down panel listing the day's executions and unreviewed-trade callouts, each row linking into `ExecutionWorkspace`.
- Anchoring on `closed_at` in the user's timezone (matches AN-1's existing convention).

**Out of scope (defer)**:
- Strategy Calendar (CAL-1B) — design hook only, see §10.
- Per-day analytics breakouts (win rate, expectancy, R distribution) — those are AN-1 reports, surfaced via the existing analytics route.
- Snapshots, materialized rollups, calendar cache tables — derive-on-read, same as the rest of the analytics layer.
- Heatmap-style intensity gradients.
- Annotations layer (user-tagged days), goal overlays, streak counters, multi-month year heatmaps, public/shareable calendar URLs, .ics or PDF export, emotion-tinted cells.
- "Best day of week", "skip Mondays" what-if modes.

## 2. Locked defaults (override before code)

Four policy choices the design depends on. Picked defensibly; trivial to flip before implementation:

| Decision | Default | Rationale |
|---|---|---|
| Cell's primary glyph | **Signed P&L** (compact `+₹2.3k` / `−₹540`). Review-gap is a secondary dot in the top-right corner. | P&L is the universal trader anchor on a calendar. Review-gap stays visible but doesn't dominate. The "trading memory, not accounting" guidance lives in the *day detail panel*, not in the cell number. |
| Default landing month | **Last month that contains activity**, falling back to current month on first use. | Opening to an empty current month is dispiriting and uninformative. |
| Route | **`/calendar`** (standalone, top-level nav link). | The workspace route is already dense. A first-class surface earns a first-class route. |
| CAL-1A filtering | **Portfolio-wide only.** No environment (paper/live) filter, no symbol filter, no strategy filter on day one. | Filtering is a CAL-1B-shaped concern. CAL-1A's job is to expose the unfiltered shape and prove the navigation hypothesis. |

Each is a `Scope` field already supported by the analytics layer, so flipping any of these later is a constructor argument, not a refactor.

## 3. Trader Mental Model

A trader scanning a calendar wants to answer, in order:

1. **Did I trade that day?** — empty day vs traded day, eyeballed.
2. **Was it a good day or a bad day?** — P&L tint + sign.
3. **Did I close the loop on it?** — was every closed trade reviewed; was anything journaled.
4. **What actually happened?** — drill-down.
5. **Where do I pick up?** — link into an unreviewed execution's workspace.

The cell answers (1)–(3) by glance. The panel answers (4)–(5) by click. The calendar never tries to answer "should I have traded that day" or "what should I do tomorrow" — that's interpretive vocabulary, and the forbidden-vocabulary guard blocks it.

Vocabulary used in this doc and the UI:

| Trader word | Schema entity | Notes |
|---|---|---|
| Trading day | `DATE(closed_at AT TIME ZONE user_tz)` | A trade planned Mon, opened Tue, closed Wed appears on Wed. |
| Day P&L | `SUM(realized_pnl)` over closed executions on that trading day | Anchored to close, never to plan/open. |
| Review gap | Closed executions on the day where `execution_reviews.current_version_id IS NULL` | Surfaces only the "loop not closed" state, not draft-in-progress. |
| Active strategy | `COUNT(DISTINCT strategy_version_id)` for closed executions on that day | Used in the panel, not the cell. |

## 4. Architecture — reuse, derive-on-read

### Reuse rules

- **No new tables.** Every cell derived from `strategy_executions`, `execution_reviews(_versions)`, `journal_entries`.
- **No snapshots, no cache.** Same rule as AN-1/AN-2. One month of cells = one query.
- **AnalyticsService is still the only entry point.** Livewire components do not reach into queries directly. Per the AN-2 invariant.
- **One new query class** under `app/Domain/Analytics/Queries/DailyRollupsInMonth.php` — grouped over `closed_at` in user TZ.
- **One new DTO**: `App\Domain\Analytics\DTOs\CalendarDay` (date, pnl, executionCount, hasReviewGap, journalCount, distinctStrategyVersionCount).
- **One new result DTO**: `App\Domain\Analytics\DTOs\CalendarMonthResult` (period, scope, dataAsOf, `array<string, CalendarDay>` keyed by `Y-m-d`, plus monthly totals).
- **One new facade method**: `AnalyticsService::portfolioCalendarMonth(Period $month, Scope $scope): CalendarMonthResult`.
- **No new metric calculators.** Daily rollups are sums + counts. They do not belong with the `Metrics/` / `CohortAnalyzer/` machinery, which exists for statistical patterns.

### Layered structure

```
Livewire (UI)
  └─ AnalyticsService::portfolioCalendarMonth(Period, Scope)
       └─ DailyRollupsInMonth::run(Period, Scope)
            └─ SQL grouped by trading_day → Collection<CalendarDay>
```

Same shape as every other analytics report; same guards apply.

### Anchoring rule (load-bearing)

**Calendar cells are anchored on `closed_at` in the user's timezone.**
Stated explicitly because a calendar invites the alternative reading of "trading day = opened_at" or "calendar day = whenever something happened". Anchoring on close keeps the cell's P&L identical to the matching `OutcomeBaselineReport` total for the same day — and avoids splitting a single trade across two cells.

## 5. Data layer — query strategy

One SQL hit per month view. Shape (MySQL 8):

```sql
SELECT
  DATE(CONVERT_TZ(se.closed_at, '+00:00', :user_tz)) AS trading_day,
  SUM(se.realized_pnl)                              AS day_pnl,
  COUNT(*)                                          AS execution_count,
  COUNT(DISTINCT se.strategy_version_id)            AS distinct_strategy_versions,
  SUM(CASE WHEN er.current_version_id IS NULL OR er.id IS NULL THEN 1 ELSE 0 END) AS missing_reviews
FROM strategy_executions se
LEFT JOIN execution_reviews er ON er.strategy_execution_id = se.id
WHERE se.user_id = :user_id
  AND se.status = 'closed'
  AND se.closed_at >= :month_start_utc
  AND se.closed_at <  :month_end_utc
GROUP BY trading_day
ORDER BY trading_day;
```

A second small query fills in `journalCount` per trading day, joined on `journal_entries.created_at` in user TZ. Kept separate from the main rollup so the join order remains clean and the calculator can be skipped on the mobile view if needed.

**SQLite test path**: `strftime('%Y-%m-%d', closed_at, :tz_offset)` — already the pattern used by `ClosedExecutionsInPeriod` adapters in tests.

**Indexes**: existing `(user_id, status)` + `(user_id, closed_at)` cover this. No new index.

## 6. Daily vs weekly model

Weekly is a **projection** of daily, not a separate fetch.

- `CalendarMonthResult` holds the keyed map of `CalendarDay`.
- The Livewire component computes `CalendarWeek` view objects in PHP by summing 5–7 `CalendarDay`s along the user's locale week boundaries (Monday-start by default; honour the trader's locale if available).
- Weekly totals render as a thin right-rail column on desktop. On mobile, the weekly total prefixes the row.
- Monthly total renders in the header — same projection, summed across the full result.

This keeps daily and weekly arithmetic provably identical and eliminates `YEARWEEK` timezone drift entirely. There is exactly one timezone boundary, in one place: the trading-day GROUP BY.

## 7. Cell information hierarchy

Three layers, progressive disclosure. The cell does not show all metrics at once.

| Layer | Information | Trigger |
|---|---|---|
| **Resting** | Date number (top-left), signed P&L (centre, compact), review-gap dot (top-right) when day has any unreviewed closed trade | Always rendered |
| **Hover / focus** | Tooltip: execution count, distinct strategy count, journal-entry count | Pointer hover or keyboard focus |
| **Click** | Opens `DayDetailPanel` — full breakdown | User action |

**Color discipline**:
- Three tints: `bg-emerald-50` (positive P&L), `bg-rose-50` (negative P&L), `bg-slate-50` (zero / no trades).
- One tint per cell. No gradient by magnitude. No "intensity heatmap". A profitable day and a *very* profitable day share the same tint; the number carries the magnitude.
- Today: ring (`ring-2 ring-primary-500`), no background change.
- Selected day: solid border (`border-2 border-primary-600`).

**Empty days** (no trades): muted date number on neutral background, no chrome, no zero P&L rendered.

**Future days** (later than today): blank cell, no number, no tint. Past-month days outside the focused month: collapsed to faint date only.

**Forbidden cell content**: emoji glyphs, streak counters, percentage labels, mini-sparklines, win-rate ticks, "good day"/"bad day" labels, expectancy values, R values, any interpretive copy.

## 8. Drill-down workflow

Click cell → `DayDetailPanel` (Livewire child, lazy-loaded with `#[Lazy]`).

- **Desktop**: slides in from the right, takes ~40% width, calendar stays visible behind.
- **Mobile**: full-screen overlay with a back-arrow header.

Panel content, top-to-bottom:

1. **Date header** — full date, day-of-week, day P&L (large), execution count.
2. **Review-gap callout** — only when present. "2 of 3 closed trades from this day still need a review." First-unreviewed link → execution workspace. Plain copy; no scolding tone; no exclamation marks.
3. **Chronological execution list** — one row per `StrategyExecution`. Columns: time (close time, user TZ), symbol, direction badge, R, signed P&L, status. Whole row links to `ExecutionWorkspace`.
4. **Journal entries written that day** — author timestamp + first ~80 chars of `execution_notes` (or `lesson_learned` if `execution_notes` is empty). Click → the related execution's workspace.
5. **Evidence summary** — single line: "N screenshots captured across these trades." No thumbnails inline; thumbnails are a destination, not a finder.

What the panel deliberately does NOT contain:
- Per-day win rate, expectancy, hold-duration, signal-correlation snippets. Those are AN-1 reports, surfaced from their own routes. Conflating them muddles the "calendar is navigation, AN-1 is analytics" boundary.
- A "compare to last week" delta. Insights, not calendar.
- Behavioural-signal callouts. Already surfaced in `ExecutionInsightCards` inside the workspace; one click away.
- A re-render of `ExecutionInsightCards` inside the panel. The panel links *to* the workspace; it does not duplicate it.

## 9. Replay integration philosophy

The calendar is **not** a replay surface. It is a *finder*. The path is always:

```
day cell → day detail panel → execution row → ExecutionWorkspace (existing) → replay
```

Two clicks to replay. That is the budget. Anything richer (mini-replay previews on hover, scrub bars in cells, ghost overlays of past days) becomes a second product wearing calendar clothes — out of scope.

**Power-user shortcut** (optional, default off): clicking the execution-count badge in a day cell directly bypasses the panel and lands on the first execution's workspace. Worth piloting in CAL-1A after the base flow is observed in use; do not block the initial ship on it.

## 10. Strategy Calendar (CAL-1B) extension hook

CAL-1B is **explicitly deferred**. Do not build until CAL-1A has been used in anger for at least a week and the navigation hypothesis is confirmed.

To avoid painting CAL-1B into a corner, CAL-1A is structured so that:

- `Scope` is already the filtering envelope; CAL-1B becomes `Scope { strategyVersionId: ... }`.
- `PortfolioCalendar` is split conceptually into `BaseCalendar` (grid + paging + cell rendering primitives) and `PortfolioCalendar` (data binding via `AnalyticsService::portfolioCalendarMonth`). CAL-1B becomes a sibling `StrategyCalendar` reusing the base. **The split happens only when CAL-1B is built** — premature extraction otherwise.
- Per-cell content for CAL-1B will likely diverge (focus on consistency: was the strategy used; expectancy contribution that day; signal counts). That divergence is a render-time concern, not a structural one.
- **Single-version strategies**: per the existing INSIGHT_LAYER convention, single-version strategy pages render an explicit "nothing to evolve" empty state. The Strategy Calendar for a v1-only strategy collapses to the portfolio view filtered by `strategyVersionId`. No empty "strategy hasn't evolved" placeholder calendar.

Whether CAL-1B should be a calendar at all (vs a "rhythm view" or "consistency band") is an empirical question. CAL-1A buys the evidence to answer it.

## 11. Mobile ergonomics

Calendar grids are unusable on narrow screens — cells too small to read or tap. CAL-1A handles this with a **vertical week stack**, not a shrunken grid.

Mobile layout (`< lg`):
- Header: month name + previous/next arrows + a "Jump to today" pill.
- Below: each week renders as a horizontal row of seven day chips at full readable size, stacked vertically week-by-week.
- The leftmost chip in each week is replaced by a label showing the date range (`May 11–17`) and weekly P&L total inline.
- Cell tap → full-screen `DayDetailPanel`.

Desktop layout (`>= lg`):
- Standard 7-column grid, weeks as rows, weekly totals in a right-rail column.

Implementation: single Livewire component, Tailwind responsive utilities (`hidden lg:grid` / `lg:hidden`). No separate mobile component.

Touch targets: minimum 44×44 px for any tappable cell. Padding tightens on desktop but never below mouse-friendly density.

## 12. What NOT to build yet

The doctrine, mirroring AN-1 and AN-2:

- **No** `daily_metric_snapshots` (or any rollup) table. Derive-on-read.
- **No** P&L heatmap intensity gradient. Three tints maximum.
- **No** streak counters, "current win streak: N" badges, gamification glyphs.
- **No** best-day-of-week / worst-day analysis on the calendar surface.
- **No** annotations layer (user-tagged days, "vacation", "sick"). Tracks the trader, not the workflow.
- **No** goal overlays ("hit monthly target: 60%").
- **No** public / shareable calendar URL.
- **No** emotion overlay on cells. Emotion lives on reviews, not days.
- **No** "what if you'd skipped Mondays" simulation.
- **No** calendar export (.ics, PDF, CSV).
- **No** multi-month "year heatmap" (GitHub-contribution-style). The brief explicitly forbids it.
- **No** cross-strategy comparison overlays on Portfolio Calendar. That is CAL-1B's question.
- **No** real-time push updates when a trade closes. Calendar refreshes on page load; that's enough for OV-1.

## 13. Livewire / component structure

```
app/Livewire/Calendar/
  PortfolioCalendar.php         root, holds focusedMonth (Y-m) + Scope
  DayDetailPanel.php            opens on cell click (#[Lazy] child)

resources/views/livewire/calendar/
  portfolio-calendar.blade.php  grid (lg+) + week-stack (mobile)
  day-detail-panel.blade.php

app/Domain/Analytics/
  DTOs/CalendarDay.php
  DTOs/CalendarMonthResult.php
  Queries/DailyRollupsInMonth.php
  Reports/PortfolioCalendarReport.php   (thin assembler; AnalyticsService calls it)
```

`PortfolioCalendar` responsibilities:
- Public state: `focusedMonth: string (Y-m)`, `selectedDate: ?string (Y-m-d)`.
- Actions: `previousMonth()`, `nextMonth()`, `goToToday()`, `selectDay(string $date)`.
- `mount()` resolves "last month with activity" using a small bounded lookback (≤ 6 months) before falling back to current month.
- `render()` calls `AnalyticsService::portfolioCalendarMonth($period, $scope)` and passes the `CalendarMonthResult` + computed `CalendarWeek[]` projection to the view.

`DayDetailPanel` responsibilities:
- `#[Lazy]`, mounts on `selectedDate` change via Livewire event.
- Loads three small queries: day's executions, day's journal entries, day's evidence count. Each scoped by `(user_id, trading_day)`.
- Renders no analytics summaries — only the day's items + links into existing surfaces.

Route registration: a single line in `routes/web.php` mounting `PortfolioCalendar` at `/calendar`, behind the existing auth middleware.

## 14. Test strategy

Following the existing analytics + insight conventions:

- **Pure unit tests** on `DailyRollupsInMonth` over fixture collections — verify trading-day grouping at user-TZ boundaries (DST edge, midnight-close edge, weekend-rollover edge).
- **Integration tests** with `RefreshDatabase` for `PortfolioCalendarReport::build()` — verify P&L sums reconcile with `OutcomeBaselineReport` for the same period.
- **Livewire tests** (`Livewire::test`) for `PortfolioCalendar` — month paging, day selection, empty months, current-month future days, mobile-layout class toggling.
- **Forbidden-vocabulary guard** — same harness as AN-1 / AN-2 surfaces. Words explicitly disallowed in any rendered string of the calendar UI: `causes`, `because`, `should`, `bad`, `aggressive`, `disciplined`, `tend`, `habit`, `addict`, `chase`, `revenge`, `streak`, `hot`, `cold`. The guard runs against the full rendered HTML of both `portfolio-calendar.blade.php` and `day-detail-panel.blade.php`.

## 15. Open questions & next steps

Settled by default in §2; flag for explicit confirmation before code:

1. Cell-primary-glyph default — confirm P&L wins over review-status as the primary glyph.
2. Default landing month — confirm "last active" wins over "current month".
3. Route placement — confirm `/calendar` standalone wins over `/workspace/calendar`.
4. CAL-1A filtering — confirm portfolio-wide-only wins over a day-one environment filter.

Implementation sequence once decisions confirmed:

1. DTOs + query + facade method (`CalendarDay`, `CalendarMonthResult`, `DailyRollupsInMonth`, `PortfolioCalendarReport`, `AnalyticsService::portfolioCalendarMonth`).
2. Unit + integration tests for the data layer (reconcile against `OutcomeBaselineReport`).
3. `PortfolioCalendar` Livewire root + desktop grid view.
4. `DayDetailPanel` (lazy child) + execution / journal / evidence lookups.
5. Mobile week-stack view + responsive class toggling.
6. Forbidden-vocabulary guard + Livewire interaction tests.
7. Route registration + sidebar nav link.

No CAL-1B work begins inside this phase. CAL-1B opens only after a week of live use.

## 16. v2 — Group-aware temporal memory (shipped)

After the first live look at v1, one shape of friction surfaced immediately: the day panel rendered each `StrategyExecution` as a separate row, but options traders think in **structures** — a long synthetic is one trade, not 4. v2 reshapes the surface around `ExecutionGroup` as the trader's unit of memory. No new tables.

### Mental model

```
ExecutionGroup       — one trade idea (multi-leg structure)
  └─ StrategyExecution  — one leg
       └─ TradeLeg     — fill
```

A `StrategyExecution` is a **leg**, not a trade. A standalone `StrategyExecution` (no `execution_group_id`) is its own one-leg "trade idea." Both render with the same anatomy.

### Cell-copy change

`CalendarDay` gains `groupCount: int`. The cell summary becomes:

- `+2.4k · 3 trades` when every trade idea is single-leg.
- `+2.4k · 3 trades · 8 legs` when at least one trade idea is multi-leg.
- Monthly stats use the same rule with the same vocabulary.

Same rule for `hasMultiLegStructures()` on the DTO.

### Day panel — list of trade cards

Day panel renders one **card per trade idea** instead of per leg. Cards are sorted chronologically by the trade's last close on this day. Each card surfaces:

- Glyph: 📅 for grouped, ↗/↘ for standalone directional.
- Label: `ExecutionGroup.label` for grouped, `{SYMBOL} {direction}` for standalone (`"NIFTY long"`).
- Leg count · opened HH:MM · closed HH:MM.
- Net P&L (color-coded) + avg R (with tooltip showing leg count when > 1).
- Review-gap callout: `"review pending"` when single-leg, `"N of M legs need a review"` when multi.

### Drill-down — `GroupDetailView` replaces panel content

Clicking a card swaps the day-panel content for `GroupDetailView`. The calendar stays visible behind. A `← back to {Mon, Jun 3}` link at the top returns to the day view. **No route navigation**, no full-page nav — the trader stays inside the temporal context.

For grouped trades, `GroupDetailView` shows the **entire structure** across all days, not just this day's slice — the calendar is the temporal entry point, but the trade idea is the unit of memory.

Sections, in order:
1. Header — label, leg count, opened/closed range, total P&L, avg R.
2. Review-gap callout (when present).
3. Timeline strip — `TradeLeg` events across all legs in chronological order, with side+kind chips.
4. Legs — per-leg accordion. Tap expands fills + per-leg review/workspace links.
5. Behavioral signals rollup.
6. Journal entries — group-level + per-leg.
7. Evidence — flat list, click to open file.
8. Footer — `Open trade in workspace →` link (low-contrast escape hatch).

### Data layer additions

- `CalendarDay::groupCount: int` — distinct `execution_group_id` count + standalone executions counted once. Same rollup loop, new key.
- `CalendarDayTradeCard` DTO — the day-panel row shape.
- `TradeCardsForDay` query — buckets executions by `execution_group_id`, rolls up P&L / avg R / review status / opened-closed range.
- `AnalyticsService::tradeCardsForDay($date, $scope, $timezone): array<CalendarDayTradeCard>` — the new facade method.

No new tables. No migrations. Derive-on-read holds.

### Tests added in v2

- `TradeCardsForDayTest` × 6 — standalone label fallback, group label + aggregated P&L, mixed-day chronological order, review-gap rollup across a group, avg R as arithmetic mean, day-only slicing for trades spanning multiple days.
- `PortfolioCalendarTest` × 2 new — clicking a card swaps to group-detail view, closing returns to day view.

Total calendar test count: **24** (was 15).

### Explicitly out of scope for v2

- No replay player. Timeline strip is read-only markers, no scrub-bar.
- No group-level review (reviews remain per-`StrategyExecution`). The card rolls up review status; the schema is unchanged.
- No per-leg P&L attribution chart inside the group-detail view — numbers in the legs section are already there; a chart would be widget creep.
- No multi-day group view inside the calendar cell (the cell still anchors on per-day close). The full-structure view is in `GroupDetailView`, where it belongs.
