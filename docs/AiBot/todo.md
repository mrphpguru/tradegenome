# TRADEGENOME — SENIOR EMA COACH
# PHASE 8: SENIOR COACH COCKPIT
## DISCOVERY / DESIGN ONLY — NO CODE

Project:

`D:\laragon\www\tradegenome`

Your task is to design the unified Senior Coach Cockpit by studying the existing implementation.

**This is a discovery and design task only. Do not implement anything.**

## 1. Read the existing roadmap first

Read:

`docs/AiBot/SENIOR_EMA_COACH_ROADMAP.md`

Inspect the current implementation and tests, including:

- `coach/context.py`
- `coach/coach.py`
- `coach/questions.py`
- `coach/grading.py`
- `coach/auto.py`
- `coach/desktop.py`
- `coach/psychology.py`
- `coach/battle.py`
- `coach/location.py`
- Existing engine, diagnostics and market-data modules
- All relevant desktop, coach, location, battle, psychology and market-state tests
- Existing commands and the learning log format

Confirm the actual current state of Phases 1–7 from the repository. Do not rely solely on an earlier report.

## 2. Permanent rules

These principles are non-negotiable:

1. The existing six-rule engine remains authoritative.
2. BUY/SELL/WAIT must not change.
3. No seventh trading rule.
4. No predictions or hindsight-based decisions.
5. Completed-candle facts and live facts remain distinct.
6. No new indicators or numerical thresholds without explicit approval.
7. No order execution or broker credentials.
8. No AI/API dependency.
9. No second implementation of swing detection, EMA calculations or market structure.
10. Existing Phase 1–6A behavior must remain unchanged.
11. Keep the desktop window at or below 900px content height.
12. Preserve the completed-candle popup, bring-to-front behavior, beep, live notifications and question flow.
13. Keep the coach calm, clear and educational.

The popup/new-candle workflow was previously reported to have a regression and subsequent fix. Verify the current code and tests. Do not assume it works merely because an earlier report said so.

## 3. Phase 8 purpose

The cockpit should bring the existing capabilities together into one coherent Senior Coach interface.

Existing capabilities to consider:

- Visual Market Map
- Market State
- EMA Journey
- Candle Psychology
- Battle Map / CURRENT BATTLE
- Entry Location
- BUY/SELL/WAIT
- WATCH THIS
- The graded question
- The ungraded Enter / Skip decision on BUY/SELL signals
- Live price/EMA updates
- Completed-candle notifications

Do not assume all elements must be shown at once.

Determine how to present the information so the user can quickly understand:

1. What the engine decided.
2. Why it decided that.
3. What the market structure currently shows.
4. Where price is relative to EMA5 and the structural range.
5. What the current candle demonstrated and did not demonstrate.
6. Where the EMA journey stands.
7. What single issue deserves attention.
8. What question the user should answer.

The cockpit is a presentation layer. It must not become another analysis engine.

## 4. Inspect the existing desktop before proposing a redesign

Document the actual current interface:

- Window dimensions
- Left/right panel responsibilities
- Canvas dimensions
- Existing content and vertical space
- Font sizes and spacing
- Current layout constraints
- Which elements are updated by completed-candle analysis
- Which elements update during live checks
- Question/answer and grading flow
- How unanswered questions are handled
- Popup and sound behavior

Identify duplication, visual clutter and information that can be consolidated without removing functionality.

Do not invent a new layout based on assumptions.

## 5. Required design options

Propose two layouts:

### Option A — Minimal change

Preserve the existing structure and consolidate wording/spacing where appropriate.

### Option B — Unified cockpit

Organize the existing components into a clearer hierarchy, while preserving the same functionality and the 900px maximum.

For each option, describe:

- Information hierarchy
- Component placement
- Vertical space usage
- Completed versus live information
- How the decision and WATCH THIS stand out
- How the question and buttons remain accessible
- Advantages and disadvantages
- Risks to existing behavior

Recommend one option and explain why.

Do not generate screenshots or modify UI files during discovery.

## 6. Completed-candle versus live updates

Specify exactly which fields are frozen after a candle completes and which fields can change during a live check.

A live update must not silently rewrite completed-candle analysis.

The design must preserve:

- Completed candle timestamp and OHLC facts
- Engine decision for that completed candle
- Six-rule evaluation
- Market State
- EMA Journey
- Candle Psychology
- Battle Map completed state
- Entry Location facts based on that completed response

Live price, live EMA5 and explicitly live distance/notification fields may update according to the existing behavior.

If the current implementation differs from these expectations, report the discrepancy. Do not fix it in this task.

## 7. Entry Location and question flow

Phase 6A is implemented; Phase 7 is not.

The cockpit must preserve:

- Entry Location for BUY/SELL only
- WAIT message when entry location does not apply
- The approved teaching sentence
- The existing graded rule question
- The ungraded Enter / Skip — location / Skip — other decision
- Optional reasoning and the existing bias check
- Append-only learning log behavior

Do not build the personal learning profile or invent learning claims.

## 8. Popup and operational reliability

Investigate:

- Completed-candle detection
- Candle timestamp semantics
- Next-close display
- Bring-to-front behavior
- Sound notification
- Error handling in the event loop
- Automatic handling of unanswered questions
- Clean shutdown
- Live notification behavior

In particular, verify that the displayed next-close time follows the actual candle timestamp convention and the 15-minute interval.

Report any discovered defects as findings only. Do not repair them in this phase.

## 9. Design-only test plan

Propose tests for:

- All existing components remain represented or intentionally consolidated.
- BUY/SELL/WAIT and all six rules remain unchanged.
- Completed-candle data stays frozen during live updates.
- Live fields update independently.
- Entry Location and all three ungraded decision choices remain available.
- The graded question remains unchanged.
- Existing learning records remain readable.
- No duplicate market-analysis implementation.
- Window content stays within 900px.
- Popup, sound and bring-to-front behavior remain operational.
- Correct timestamp and next-close display.
- No prediction, new threshold or new trading rule.

Do not run tests that modify project state unnecessarily. No code is being changed.

## 10. Phase 9 and Phase 10

Do not implement or design detailed feature lists for these phases yet.

For Phase 9, record only that each future capability must have a clear user need, scope, cost, privacy review and explicit approval.

For Phase 10, record the dependency on Phase 7's genuine learning evidence and deterministic measurements. Adaptive teaching must never alter the six-rule engine.

Neither phase is authorized for implementation.

## 11. Required report

Return exactly these sections:

A. Verified repository state by phase

B. Current desktop architecture

C. Existing UI problems and duplication

D. Option A — Minimal change

E. Option B — Unified cockpit

F. Comparison and recommendation

G. Completed versus live update contract

H. Question and learning-log contract

I. Popup, timestamp and operational findings

J. Proposed implementation files

K. Proposed deterministic test plan

L. Risks and unresolved questions

M. Explicit exclusions

N. Final recommendation and implementation sequence

For every finding, distinguish verified code behavior from assumptions.

If the repository does not support a claim, say so.

## 12. Strict stopping rules

- Do not write code.
- Do not modify files.
- Do not modify the roadmap.
- Do not change the engine or any existing phase.
- Do not implement Phase 7.
- Do not begin Phase 9 or Phase 10.
- Do not commit anything.

Finish with:

**PHASE 8 DISCOVERY / DESIGN COMPLETE — WAITING FOR APPROVAL.**