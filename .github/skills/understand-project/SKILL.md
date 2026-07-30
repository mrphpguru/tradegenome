---
name: understand-project
description: Use when entering this repository for the first time, when a task is ambiguous, or when you need a fast but reliable map of TradeGenome before making changes.
---

# Understand the TradeGenome Project

## Goal

Help an agent quickly build a reliable mental model of the TradeGenome codebase before implementing anything. The objective is to answer four questions:

1. What is this product and what problem does it solve?
2. What parts of the system matter for the current task?
3. What constraints, conventions, and active phase should guide changes?
4. Where should I verify behavior before editing code?

## Workflow

### 1. Start with the project anchors
Read the repository guidance files first:
- AGENTS.md or CLAUDE.md for repo-level orientation
- docs/task.md for the current phase and active brief
- the most relevant domain docs from docs/ before changing behavior

If the task touches product positioning, architecture, or scope, read the corresponding product or architecture docs before coding.

### 2. Map the architecture at a high level
Inspect the repo layout to identify the major layers:
- app/Domain/ for bounded contexts and business logic
- app/Livewire/ for UI components and routes
- routes/ for entry points
- database/migrations/ and database/seeders/ for data model and fixtures
- tests/ for expected behavior and regression coverage

Prefer the existing DDD structure over creating new top-level abstractions.

### 3. Identify the relevant domain context
Use the task to narrow the scope:
- Execution lifecycle work → inspect app/Domain/Execution/
- Broker import or feed work → inspect app/Domain/BrokerImport/ or app/Domain/BrokerFeed/
- Analytics or insights work → inspect app/Domain/Analytics/ or the relevant analytics service layer
- UI work → inspect app/Livewire/ plus the relevant Blade view and route

Look for the smallest existing service, action, DTO, or repository to extend rather than inventing a new pattern.

### 4. Check the current phase and invariants
Before changing code, confirm:
- whether the task fits the active phase in docs/task.md
- whether the change would violate load-bearing invariants such as analytics read-only behavior, derive-on-read rules, or workflow event allowlists
- whether there are existing tests that define the expected behavior

If the change is non-trivial, read the canonical docs for that area before editing.

### 5. Find the entry points and existing test coverage
Locate:
- the route or Livewire component that exposes the feature
- the service or action that owns the behavior
- the tests that cover similar functionality

Use tests as the fastest way to understand expected behavior. Prefer reproduction over speculation.

### 6. Verify before changing anything
Before implementing, verify the current baseline:
- run the relevant test subset or artisan command
- inspect the failing scenario if there is one
- confirm whether the issue is architectural, behavioral, or purely presentational

Do not start editing until the gap is understood.

## Decision Points

### If the request is about a feature
- Read the product docs and the relevant domain docs
- Find the bounded context and existing service layer
- Trace the route/component/service path
- Add or extend tests before changing behavior

### If the request is about a bug
- Reproduce the issue first
- Inspect the surrounding tests and recent code paths
- Identify the smallest root cause change
- Verify with targeted tests after the fix

### If the request is about architecture or infrastructure
- Read the architecture docs and current-phase brief first
- Prefer extension of existing abstractions over introducing new ones
- Check whether the change is justified by the current phase and product direction

## Completion Checklist

You can consider the project understood when you can answer all of the following:
- What is the product and the current phase?
- Which domain context owns the requested behavior?
- Which files are the entry points and supporting services?
- What conventions and invariants must be preserved?
- Which tests or verification steps should be used before and after changes?

## Project-Specific Notes for TradeGenome

This repository is a Laravel 13 + Livewire 3 monolith with a strong docs-first workflow. The safest way to understand it is to start from:
- AGENTS.md or CLAUDE.md
- docs/task.md
- the relevant domain documentation under docs/
- the matching bounded context under app/Domain/

When in doubt, prefer reading the canonical docs and existing tests over introducing new structure.
