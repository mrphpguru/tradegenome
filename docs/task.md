=======
# Active task — CAL-1A v2 shipped, awaiting in-anger use

**Status**: CAL-1A v2 (group-aware day panel + group-detail view)
shipped. Mounted at `/admin/calendar`. **24 calendar tests pass** (15
v1 + 6 new query + 2 new Livewire + 1 facade). No new tables. The 4
pre-existing Laravel-13 upgrade test failures remain unrelated and
unchanged.

The canonical spec is `docs/CAL-1A_PORTFOLIO_CALENDAR.md` (v2 section
is §16). All five v2 decisions confirmed by the user shipped as
designed: standalone-card label `"NIFTY long"`, drill-down via
replace-panel + back-link, low-contrast workspace footer link, avg R
on cards with tooltip, cell copy `"3 trades · 8 legs"` when at least
one trade idea is multi-leg.

## What changed in v2

- **`CalendarDay`** gained `groupCount: int` + `hasMultiLegStructures()`.
- **`DailyRollupsInMonth`** populates `groupCount` by bucketing on `execution_group_id` (with standalone executions getting unique keys).
- **`CalendarDayTradeCard`** DTO + **`TradeCardsForDay`** query — bucket closed executions of a day by `execution_group_id`, roll up P&L / avg R / review status / opened-closed range.
- **`AnalyticsService::tradeCardsForDay()`** — new facade method, single read entry point.
- **`DayDetailPanel`** rewritten — renders one card per trade idea, clicking opens `GroupDetailView`.
- **`GroupDetailView`** — new Livewire component, replaces day-panel content. Shows the full structure (across all days, for groups), timeline strip, per-leg accordion, signals rollup, journals, evidence, workspace-link footer. Back-link returns to day view.
- **Cell + monthly copy** — `"N trades"` always, `"· M legs"` appended only when at least one trade idea on that day/month is multi-leg.

## Why v2 mattered

v1 rendered each leg as its own row in the day panel. A long synthetic NIFTY (CE + PE + hedge) appeared as 3–4 separate "trades." That fragments the trader's memory of the position. v2 honours the existing schema (`ExecutionGroup` → `StrategyExecution` → `TradeLeg`) all the way through the UI — the trader sees the structure as one trade card, the legs are inside, and drilling never leaves the calendar.

## Next — actually trade with it

Per the OV-1 doctrine and the CAL-1A spec, **do not start CAL-1B yet**. Log in as `carol@tradegenome.test` and use the calendar as a trader does. Focus on:

- Are grouped trades visually distinct enough from standalone ones?
- Does the back-link feel right, or does going back-to-day-back-to-month break flow?
- Are the timeline-strip side+kind chips legible at narrow widths?
- Does the per-leg accordion get tapped, or does it stay collapsed by default?
- Are review-pending callouts at the **card** level useful, or would only the day-level callout be enough?
- Does the workspace footer link get used, or is it noise?

## Deliberately out of scope for v2

- No replay player. Timeline is markers, not a scrub-bar.
- No group-level review (schema unchanged — reviews remain per-leg).
- No P&L attribution chart inside the group-detail view.
- No multi-day group view inside the calendar **cell** (the cell anchors on per-day close; the full-structure view lives in `GroupDetailView`).
- Still no snapshot/rollup tables, no streak counters, no heatmap intensity, no annotations, no year view, no .ics export, no real-time push, no emotion overlays.

## When to bump v3

If after a week of use the friction is:
- "I want to see the full structure overlaid on the calendar across days" → consider a cell-level "spanning trade" indicator.
- "I want a group-level review" → schema change, separate proposal.
- "I want to scrub through the day's timeline" → replay surface, own phase.
- "I want filter-by-strategy on the calendar" → start of CAL-1B (the Strategy Calendar).

Anything below `"I actually missed it three times"` stays out.
