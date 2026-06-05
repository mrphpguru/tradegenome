# TradeGenome - Unified Replay & Reflection Workspace (Phase REF-1A)

> Canonical design reference for the first coherent trading-memory replay
> workspace. Builds on CAL-1A v2, AN-1, AN-2, execution evidence, reviews,
> workflow instrumentation, and broker import.

## 1. Purpose

TradeGenome already captures executions, grouped positions, fills, evidence,
journals, reviews, signals, analytics, and calendar memory. The gap is not
data capture anymore. The gap is that the trader must still move between
separate surfaces to reconstruct one decision.

REF-1A turns the existing Calendar -> DayDetailPanel -> GroupDetailView flow
into a unified replay and reflection workspace.

The product goal is:

```text
Trading Memory Replay
```

Not:

```text
Analytics Dashboard
```

The workspace should help the trader move through four questions:

1. What happened?
2. Why did it happen?
3. Did I follow my plan?
4. What should I learn?

REF-1A implements the first coherent version of that flow while keeping the
current product restraint: no new dashboards, no new route, no new analytics
surface, no AI commentary, no schema expansion unless later proven necessary.

## 2. Entry Point

REF-1A evolves the existing calendar path:

```text
Calendar day
  -> day trade card
  -> replay workspace inside the day panel
```

The trader stays in temporal context. The calendar remains the memory map; the
selected trade idea becomes the object under replay.

Primary entry points:

- calendar day trade card
- grouped execution card inside the day panel
- standalone execution card inside the day panel

Secondary entry points, deferred until the first version feels right:

- strategy intelligence workspace replay item
- execution workspace back-link into calendar context
- recent lesson / needs-review shortcut

No new top-level route is introduced in REF-1A. Existing execution/group routes
remain as escape hatches, not the primary replay experience.

## 3. Existing Surface To Evolve

The nucleus is the shipped CAL-1A v2 component:

```text
app/Livewire/Calendar/GroupDetailView.php
resources/views/livewire/calendar/group-detail-view.blade.php
```

It already gathers the right ingredients:

- grouped executions as one trade idea
- standalone execution fallback
- chronological fill strip
- per-leg accordion
- review-gap state
- behavioral signals
- journal entries
- execution evidence
- escape link to the dedicated workspace

REF-1A should refactor and deepen this component instead of creating a parallel
workspace.

## 4. Design Principles

### Keep The Trade Idea Unified

Options traders think in structures, adjustments, hedges, scale-ins, and
positions. A multi-leg trade must render as one replay object. Individual
`StrategyExecution` rows are legs inside the story, not separate memories.

### Replay Before Metrics

The center of the workspace is the event sequence. Numbers support the replay,
but they do not become the interface.

### Reflection Near The Moment

Evidence, signals, journals, reviews, and lessons should appear close to the
timeline moment they belong to. The trader should not need to leave the replay
to remember why something happened.

### Descriptive Language Only

The workspace describes what is present in the record. It does not judge,
coach, diagnose, or infer personality. Existing forbidden-vocabulary discipline
from AN-1 and AN-2 applies.

### Derive On Read

No replay snapshots, no cache table, no rollups. The workspace reads current
truth from executions, legs, reviews, journals, evidence, signals, and existing
insight services.

## 5. Workspace Architecture

REF-1A introduces a read-only replay view model:

```text
app/Domain/Execution/DTOs/ReplayWorkspace.php
app/Domain/Execution/DTOs/ReplayTimelineEvent.php
app/Domain/Execution/Queries/ReplayWorkspaceForTrade.php
```

This belongs in the Execution domain because it assembles an execution/trade
memory. It is not an Analytics report and it is not an Insight card builder.

Layering:

```text
GroupDetailView Livewire component
  -> ReplayWorkspaceForTrade query
      -> ExecutionGroup / StrategyExecution / TradeLeg / Review / Journal / Evidence / Signal models
  -> InsightService only for existing descriptive insight cards when needed
```

Rules:

- read-only
- all queries scoped by `user_id`
- no events
- no model mutation
- no direct analytics query from Livewire
- no new route
- no new table

## 6. ReplayWorkspace DTO

`ReplayWorkspace` is the complete view model for one replay session.

Proposed fields:

```text
cardKey
date
dateLabel
isGroup
label
strategyLabel
versionLabel
marketLabel
environmentLabel
statusLabel
legCount
openedAt
closedAt
totalPnl
averageR
reviewState
planSummary
outcomeSummary
reflectionSummary
timelineEvents
legs
signals
journals
evidence
workspaceHref
workspaceLabel
notFound
```

The DTO should contain display-ready primitives where possible, but not HTML.
Blade remains responsible for layout and styling.

## 7. ReplayTimelineEvent DTO

`ReplayTimelineEvent` is the typed atom of memory replay.

Proposed fields:

```text
type
occurredAt
label
summary
detail
symbol
executionId
legId
evidenceId
journalId
reviewId
signalId
category
tone
quantity
price
pnl
rMultiple
isExpandable
```

Initial event types:

- `planned`
- `entry`
- `scale_in`
- `hedge`
- `partial_exit`
- `exit`
- `stop`
- `target`
- `evidence`
- `signal`
- `journal`
- `review_submitted`
- `review_revised`
- `insight_context`

The event list is chronological across all legs in a group. Same timestamp
ordering should be stable by event priority and then id.

Suggested same-time priority:

1. plan
2. fills
3. evidence
4. signals
5. journal
6. review
7. insight context

## 8. Narrative Hierarchy

The visible hierarchy should be:

### A. Replay Header

Answers: "What trade am I replaying?"

Visible immediately:

- trade/group label
- strategy and version
- leg count
- opened/closed range
- net P&L
- average R when meaningful
- review state

Avoid:

- large metric grids
- performance comparisons
- dashboard-like cards

### B. Timeline Replay

Answers: "What happened?"

The timeline is the center of the workspace. It should show chronological
events across all legs:

- initial entry
- scale-ins
- hedges
- partial exits
- final exits
- evidence captured near the sequence
- signals detected near the sequence
- journal/review moments

The timeline should read like an execution story, not like broker rows.

### C. Context Layer

Answers: "Why did it happen?"

This layer is descriptive context drawn from:

- plan fields
- journal notes
- screenshots/evidence captions
- behavioral signal labels
- existing insight footnotes

No AI explanation, no causal wording, no recommendations.

### D. Accountability Layer

Answers: "Did I follow my plan?"

This is explicitly designed in REF-1A, but implementation can be phased.

Immediate version:

- show compact plan summary when available
- show review state
- show latest submitted review facts where present
- expose a clear link to open or revise the per-leg review

Deferred version:

- a dedicated "Plan vs Outcome" section inside the replay workspace
- plan quantity vs actual quantity
- planned entry/stop/target vs captured execution facts
- followed-plan answer from review
- mistake taxonomy from review
- plan-adherence insight card if already available through `InsightService`

Rules for deferred accountability:

- no new schema
- no judgemental copy
- no "you should have" language
- no auto-scoring beyond existing review/analytics primitives
- grouped trades roll up from per-leg reviews until a real group-level review
  need is proven

### E. Reflection Layer

Answers: "What should I learn?"

Visible near the bottom of the replay, not hidden in another route:

- latest lesson learned
- review notes
- journal entry previews
- evidence marked as review/post-trade
- action links to open review or add revision

The first version can remain link-driven for editing. Inline editing is not
part of REF-1A unless replay usage shows route switching is still the dominant
friction.

## 9. Evidence Integration

Evidence appears in two places:

### Timeline Placement

Evidence with `captured_at` should appear as timeline events. Images render as
small thumbnails. Non-image files render as compact file rows.

Evidence event copy should identify:

- category
- capture time
- caption when present
- original file name as fallback

### Evidence Gallery

Below the timeline, a compact gallery groups all evidence for the trade idea.
This gives the trader a fast visual scan without forcing the timeline to become
a media wall.

Initial gallery groups:

- setup
- entry
- adjustment
- hedge
- exit
- mistake
- review

Out of scope:

- annotations
- image editing
- AI labels
- screenshot comparison
- chart drawing tools

## 10. Reflection Summary

The reflection summary is a read-only rollup of available review and journal
state.

For standalone executions:

- review status
- latest submitted/revised timestamp
- followed-plan answer when available
- dominant emotion when available
- mistakes and strengths when available
- lesson learned when present
- journal preview when present

For grouped trades:

- number of legs reviewed
- number of legs pending review
- latest lesson across reviewed legs
- journal entries attached to the group
- journal entries attached to legs
- per-leg review links

No group-level review model is introduced in REF-1A.

## 11. Insight Integration

Existing AN-2 insight surfaces may appear as quiet timeline/context footnotes.
Do not build new group-level insights in REF-1A.

Rules:

- standalone replay may reuse `InsightService::forExecutionReview()`
- grouped replay may attach per-leg insight footnotes only when the data is
  already available through existing services
- insufficient sample states must remain explicit
- no insight card should dominate the timeline
- no analytics report table should be embedded

## 12. Desktop And Mobile Behavior

### Desktop

The replay workspace remains inside the existing right-side day panel. It may
use a wider slide-over treatment than the current day list if needed, but it
does not navigate away from the calendar.

Recommended desktop structure:

```text
Calendar grid remains visible
Right slide-over:
  header
  timeline
  reflection/accountability/evidence sections
```

### Mobile

The replay workspace becomes a full-screen overlay launched from the day trade
card.

Mobile rules:

- single-column layout
- sticky top bar with back action
- timeline first
- collapsible legs/evidence/reflection sections
- minimum 44px touch targets
- no side-by-side panels

## 13. Progressive Disclosure

Visible immediately:

- label
- strategy/version
- leg count
- opened/closed range
- total P&L
- review state
- chronological timeline
- latest lesson if present

Expandable:

- per-leg fill detail
- full evidence gallery
- all journal entries
- all signal details
- per-leg review detail
- plan vs outcome details

Deferred or hidden behind existing links:

- full review edit form
- execution workspace
- strategy page
- raw broker/import source

Not part of REF-1A:

- dashboard route
- AI commentary
- 20-chart layouts
- accounting drilldowns
- performance analytics tables
- group-level review schema
- replay player/scrubber
- generated coaching text

## 14. Implementation Sequence

> **Status (2026-06-06): Steps 1–7 shipped.** The read model
> (`ReplayWorkspace`, `ReplayReflection`, `ReplayPlanComparison`,
> `ReplayTimelineEvent`, `ReplayWorkspaceForTrade`) drives `GroupDetailView`.
> The blade renders a typed narrative timeline, evidence in-timeline +
> grouped gallery, a read-only reflection summary, and a compact Plan vs
> Outcome section, inside the existing calendar day panel with a sticky
> header and mobile-friendly touch targets. No new route, no new table,
> derive-on-read. Covered by `ReplayWorkspaceForTradeTest` (8) +
> `GroupDetailViewTest` (2), all calendar regressions green.


### Step 1 - Replay Read Model

Add:

```text
ReplayWorkspace
ReplayTimelineEvent
ReplayWorkspaceForTrade
```

Done when `GroupDetailView` can request one view model for either a grouped
trade card or a standalone execution card.

### Step 2 - Refactor GroupDetailView

Move direct loading and view shaping out of `render()` and into the read model.
Keep the public Livewire API stable:

```text
cardKey
date
expandedLegId
toggleLeg()
```

Done when existing calendar tests still pass.

### Step 3 - Narrative Timeline

Replace the simple fill strip with typed timeline events. Start with fills,
evidence, signals, journals, and review events.

Done when grouped trades render a single chronological story across all legs.

### Step 4 - Evidence In Timeline

Render evidence as timeline events and as a compact gallery.

Done when evidence is visible near its captured time and still scanable as a
collection.

### Step 5 - Reflection Summary

Add read-only reflection summary assembled from reviews and journals.

Done when reviewed and unreviewed grouped trades both show clear loop state.

### Step 6 - Plan vs Outcome Placeholder

Add the accountability section with available plan/review data, keeping deeper
comparison rows expandable and conservative.

Done when the workspace visibly reserves the sequence:

```text
What happened?
Why did it happen?
Did I follow my plan?
What should I learn?
```

### Step 7 - Responsive Slide-Over

Polish desktop slide-over and mobile full-screen behavior inside the existing
calendar flow.

Done when the trader can enter and exit replay without route navigation on both
desktop and mobile.

## 15. Test Plan

Focused tests:

- grouped card loads every leg in the group, including legs outside the
  selected calendar day
- standalone card uses the same read model path
- timeline sorts events chronologically with stable same-time priority
- evidence appears in the timeline
- evidence appears in the gallery
- review pending count rolls up across grouped legs
- reflection summary shows latest lesson when present
- unreviewed grouped trade shows per-leg review links
- mobile/full-screen markup keeps a single Livewire root
- new replay copy passes forbidden-vocabulary guard

Regression tests:

- existing 24 calendar tests
- existing workspace replay insight tests
- evidence uploader tests
- execution review form tests

## 16. Decisions Of Record

| Decision | Status |
|---|---|
| Evolve Calendar -> GroupDetailView, do not create a new dashboard | Accepted |
| No new route for REF-1A | Accepted |
| Trade idea is the memory unit; legs are nested | Accepted |
| Replay read model lives in Execution domain | Shipped |
| Plan vs Outcome appears inside replay as accountability, not analytics | Accepted |
| Group-level review schema is deferred | Accepted |
| AI commentary is deferred | Accepted |
| Derive-on-read remains load-bearing | Accepted |

## 17. Open Implementation Questions

These should be answered during the first implementation slice:

1. Should `ReplayWorkspaceForTrade` accept the current `cardKey` format
   directly (`g:{id}` / `e:{id}`), or should `GroupDetailView` parse it first?
2. Should insight footnotes be included in `ReplayWorkspace`, or passed
   separately from Livewire after the read model is built?
3. Should the Plan vs Outcome section ship in the first UI slice as a collapsed
   placeholder, or wait until the reflection summary slice?

Default recommendation:

- parse `cardKey` inside the query through a tiny value object or private
  resolver
- include raw replay events in `ReplayWorkspace`, then merge insight footnotes
  in the query only if the dependency stays clean
- ship a compact Plan vs Outcome placeholder in the reflection-summary slice,
  not the first refactor slice

**Resolved during implementation (2026-06-06):**

1. `ReplayWorkspaceForTrade::parseCardKey()` accepts the raw `g:{id}`/`e:{id}`
   format directly — `GroupDetailView` passes `cardKey` through untouched.
2. Insight footnotes were **not** included in this slice. `ReplayWorkspace`
   carries the raw replay events, signals, journals, reviews, and a
   `ReplayReflection` rollup only; AN-2 insight integration stays deferred.
3. Plan vs Outcome shipped as a compact section rendered alongside the
   reflection summary (`ReplayPlanComparison`): planned entry/stop/target/qty
   beside actual weighted entry + opening qty + the review's followed-plan
   answer. Stop/target "actual" columns are intentionally blank — hit-detection
   is deferred. The section states both columns and never scores the gap.
