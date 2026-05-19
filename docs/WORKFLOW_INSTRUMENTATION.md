# Workflow Instrumentation (Phase U-1)

TradeGenome captures a small set of server-side workflow events to understand
where traders hit friction. This document is the source of truth for what's
recorded, where it lives, and how to wipe it.

## Philosophy

We observe the workflow, not the trader. A handful of structured events fire
at moments that already exist in the domain (lifecycle transitions, form
submissions, view loads). Everything else — hesitation, dwell, action
frequency — is **derived** from those events, not separately tracked.

The recorder is fire-and-forget: any storage failure is silently swallowed so
broken telemetry can never interrupt a real trader action.

## What we track

| Event type | When it fires | Context |
|---|---|---|
| `execution.planned` | A plan is captured | — |
| `execution.opened` | First entry leg is recorded | — |
| `execution.leg_added` | Scale-in / partial-exit / etc. | `kind`, `leg_id` |
| `execution.closed` | Final exit recorded | `reason` (exit/stop/target) |
| `execution.cancelled` | Planned trade discarded | — |
| `execution.abandoned` | Open trade abandoned without exit | — |
| `execution.action_failed` | A form action threw a state-machine or domain exception | `verb`, `error`, `field`, `execution_id` |
| `execution.replay_mutated` | A previously-closed execution's `realized_pnl` or `realized_r` changed via lifecycle replay (typically because legs were edited or added after close). The initial materialization at close does NOT fire this event. | `previous_pnl`, `new_pnl`, `previous_r`, `new_r` |
| `workspace.viewed` | Trader opened an execution workspace | `status` |
| `journal.saved` | A journal entry was saved | `execution_id`, `group_id` |

Every event records: `user_id`, `event_type`, optional `subject_type` /
`subject_id`, optional `context` JSON, a `session_hash` (SHA-256 of the
session id), and `happened_at`.

## What we explicitly DO NOT track

- Mouse position, scroll depth, hover heatmaps
- Keystrokes or form field values (except enum-shaped context like `leg.kind`)
- Time-on-page via `beforeunload` pings
- IP addresses or user-agent strings
- Anything sent to a third-party service — there are no Segment, Mixpanel,
  PostHog, or similar integrations and there are none planned
- Cross-user comparisons — every query is scoped to a single user

## Where the data lives

A single `workflow_events` table in the application database. No separate
warehouse, no export pipeline. Indexed on `(user_id, event_type, happened_at)`
for derived-metric queries.

## Privacy boundaries

- **User scoping** — every query filters by `user_id`. There is no admin view
  that aggregates across users, and there is no API surface that exposes one
  user's events to another.
- **Hashed session id** — we store `sha256(session_id)`, not the session id
  itself. Lets us dedupe within a session without linking back to a browser
  cookie.
- **No PII** — we don't store names, emails, IPs, or user agents on events.
  The link to a user is only the foreign key.
- **Cascading delete** — deleting a user deletes all of their events.
- **Self-service wipe** — `php artisan workflow:wipe --user=<id>` removes
  every event for that user.

## Reading the data

```bash
php artisan workflow:summary --days=7
php artisan workflow:summary --user=1 --days=30
```

Outputs plain text: counts per event type, percentile distributions of
time-to-first-leg and journal lag, action-failure counts by verb, re-visit
counts. No charts, no dashboard.

## Friction signals (derived, not tracked)

- **Decision hesitation**: median seconds between `execution.opened` and the
  first `execution.leg_added`.
- **Form ergonomics**: rate of `execution.action_failed` events per
  successful action. Spikes per verb suggest a specific button or form
  needs simplification.
- **Reflection lag**: median seconds between `execution.closed` and the
  matching `journal.saved`.
- **Review abandonment** (post-review-form-shipping): closed executions with
  no `review.submitted` within 24h.
- **Anxious re-visits**: executions opened across ≥3 distinct sessions in a
  week — possibly worth a "did you mean to leave this open?" prompt later.

## Out of scope

This phase explicitly excludes:

- Analytics dashboards
- AI summarisation of workflow patterns
- Pushing events to external systems
- Tracking review-form abandonment (the review form itself isn't built yet)
