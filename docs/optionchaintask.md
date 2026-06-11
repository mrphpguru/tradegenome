Design a professional institutional-grade Option Chain Analysis Dashboard for TradeGenome.

Primary goal:
Track OI migration from market open to current time and identify where institutional call writers and put writers are shifting.

Features:

1. Highlight Current ATM.
2. Highlight Opening ATM.
3. Show ATM Shift.
4. Compare OI at Market Open vs Current OI.
5. Show OI Delta.
6. Detect:
   - Call Writing
   - Call Covering
   - Put Writing
   - Put Unwinding
7. Build OI Migration Table.
8. Show Support/Resistance based on:
   - Highest OI
   - Highest OI Addition
9. Show Institutional Flow Panel.
10. Generate AI commentary.
11. Display Bull Score and Bear Score.
12. Create real-time alerts when large OI migration occurs.

UI should resemble a Bloomberg/Opstra institutional terminal rather than a retail option chain.

Use dark theme, color-coded OI shifts, sticky ATM row, sortable columns, live websocket updates, and heatmap visualization.



Objective

Answer these questions instantly:

Where are Call Writers moving?
Where are Put Writers moving?
Is ATM shifting upward or downward?
Are big players building longs or hedging?
Is resistance strengthening or weakening?
Is support strengthening or weakening?
Is the market preparing for a breakout?



My reply 

Excellent assessment. Proceed with the following decisions.

### Approved Architecture

#### 1. Commentary Engine

Use a rule-based commentary engine for V1.

Do not integrate any LLM provider yet.

Design it behind an interface:

* CommentaryEngineInterface
* RuleBasedCommentaryEngine
* ClaudeCommentaryEngine (future)
* OpenAICommentaryEngine (future)

The UI and service layer should not know which implementation is being used.

Commentary must be deterministic, explainable, and generated from:

* ATM Shift
* OI Migration
* Support/Resistance Migration
* PCR Change
* Net CE Writing
* Net PE Writing
* Largest OI Additions

Example:

"ATM shifted +100 points from open. Put writers added significant OI at 24800 while call writers shifted resistance from 25100 to 25200. Both support and resistance migrated upward, indicating bullish expansion."

---

#### 2. Real-Time Updates

Proceed with polling.

Requirements:

* Capture cadence remains unchanged.
* UI refresh every 30-60 seconds.
* Display last capture timestamp prominently.
* Clearly indicate data freshness.

True websocket streaming can be part of future KN-3 work.

For OI migration analysis, capture-based polling is sufficient.

---

#### 3. UI Direction

Create a dedicated dark terminal page.

Do not reuse the existing CRUD/AdminLTE layouts.

Target experience:

* Bloomberg Terminal
* Opstra Pro
* Institutional options analytics

Requirements:

* Sticky ATM row
* Heatmap-based OI delta visualization
* Sortable columns
* Full-width terminal layout
* Dense information display
* Keyboard-friendly navigation where possible

This should feel like a professional trading workstation.

---

### Additional Product Requirements

#### Daily Baseline Preservation

Do not derive day-open values from "first available capture" during analysis.

Create a dedicated daily baseline record.

Suggested structure:

option_chain_daily_baselines

* instrument
* trade_date
* opening_spot
* opening_atm
* opening_pcr
* captured_at

The baseline should be immutable once created.

All migration calculations must reference the baseline table.

This protects analysis if an intraday capture fails.

---

#### OI Migration History Panel

Add a dedicated migration timeline.

Example:

| Time  | CE Wall | PE Wall | ATM   |
| ----- | ------- | ------- | ----- |
| 09:15 | 25100   | 24700   | 24900 |
| 10:00 | 25200   | 24800   | 25000 |
| 11:00 | 25300   | 24900   | 25100 |

This is one of the highest-value institutional views and should be included in V1.

---

#### Market Structure Panel

Add a top-level summary section.

Display:

* Opening ATM
* Current ATM
* ATM Shift
* Call Wall Migration
* Put Wall Migration
* PCR Change
* Current Market Structure

Possible classifications:

* Bullish Expansion
* Bearish Expansion
* Bullish Compression
* Bearish Compression
* Range Bound
* Neutral

This should provide a one-glance market narrative.

---

#### Bull/Bear Score

Use a transparent weighted model.

Suggested weights:

* ATM Shift = 25%
* Net OI Flow = 25%
* PCR Change = 20%
* Support Migration = 15%
* Resistance Migration = 15%

Avoid black-box scoring.

Every score should be explainable.

---

#### Alert Engine

Do not use fixed thresholds.

Use adaptive thresholds.

Examples:

* Top 5% OI additions
* 3x average strike OI change
* Significant wall migration
* Significant ATM shift

Alerts should adapt automatically across NIFTY, BANKNIFTY, FINNIFTY, MCX Crude, and MCX Natural Gas.

---

### Build Order

Phase 1

* OptionChainMigrationService
* Migration DTOs
* ATM Shift Engine
* Writer Detection
* Support/Resistance Engine
* Flow Aggregation
* Bull/Bear Scoring
* Alert Engine

Phase 2

* RuleBasedCommentaryEngine

Phase 3

* Institutional Dark Terminal UI
* Migration Heatmaps
* Market Structure Panel
* Migration Timeline
* Alerts
* Commentary

Phase 4 (Future)

* KN-3 Websocket Integration
* OI Replay Engine
* LLM Commentary Providers

Please proceed with Phase 1 implementation first and keep the services fully unit tested.



PHASE 2 

Excellent progress. The Phase 1 implementation aligns with the intended architecture and I am particularly happy with:

* Immutable daily baselines
* Transparent Bull/Bear scoring with exposed drivers
* Adaptive alert thresholds
* Market structure classification
* Timeline generation
* Full unit-test coverage

The baseline immutability decision was the correct call and will protect the integrity of all migration analytics.

Proceed with Phase 2: RuleBasedCommentaryEngine.

However, please implement it as a structured intelligence layer rather than a simple text generator.

### Commentary Architecture

Create:

* CommentaryEngineInterface
* RuleBasedCommentaryEngine
* CommentaryResult DTO

The DTO should contain:

* headline
* summary
* bullets[]
* risks[]
* opportunities[]
* confidence
* marketStructure
* generatedAt

This allows the UI to render commentary in multiple formats later.

---

### Commentary Sections

Generate commentary from the migration engine outputs only.

#### Headline

Examples:

* Bullish Expansion Detected
* Resistance Migration Higher
* Support Weakening
* Range Compression
* Bearish Repositioning

---

#### Executive Summary

2-4 sentences maximum.

Example:

"ATM shifted +100 points from the opening level. Put writers added significant positions at 24800 while call writers migrated resistance from 25100 to 25200. Both support and resistance shifted upward, indicating bullish expansion. Current bias remains positive while 24800 support holds."

---

#### Key Observations

Generate bullet points.

Examples:

* ATM shifted +100 from open.
* Largest PE OI addition occurred at 24800.
* Largest CE OI addition occurred at 25200.
* PCR increased from 0.96 to 1.08.
* Call wall migrated +100 points.

---

#### Opportunities

Examples:

* Bullish continuation toward next resistance.
* Breakout watch above call wall.
* Trend continuation while support remains intact.

These are observations, not trade recommendations.

---

#### Risks

Examples:

* Resistance strengthened significantly.
* Put support weakened during afternoon session.
* PCR deteriorating.
* ATM shifted lower after midday.

Again: observations only.

---

### Confidence Score

Add commentary confidence.

Example:

0–100

Based on:

* Agreement between score and market structure
* Strength of wall migration
* Magnitude of ATM shift
* PCR consistency

The commentary should express certainty appropriately.

Example:

Confidence: 82%

This is useful for filtering weak signals.

---

### Important Rule

Never generate directional language without supporting evidence.

Bad:

"Market will rally."

Good:

"Current positioning favors bullish continuation while support remains intact."

Commentary should always explain why.

---

### Additional Deliverable

Add a commentary snapshot table.

Store:

* instrument
* trade_date
* capture_id
* headline
* summary
* confidence
* bull_score
* bear_score

This will allow future replay and historical validation.

Eventually I want to compare:

"What was the commentary at 10:30?"
versus
"What actually happened by market close?"

That becomes a valuable TradeGenome research feature.

---

After Phase 2 is complete, proceed directly to Phase 3.

For the dark terminal UI, prioritize:

1. Market Structure Panel
2. Commentary Panel
3. Alert Strip
4. Bull/Bear Score
5. OI Migration Table
6. Timeline View

Those six components should be visible above the fold.

Please proceed with Phase 2 implementation.


PHASE 3


Excellent. Phase 2 is exactly what I had in mind.

The commentary snapshots are particularly important because they create a historical intelligence dataset that we can later validate against actual market outcomes.

The fix for newly-listed strikes was also the correct call. New strikes should be treated as fresh positioning, not zero delta.

Proceed with Phase 3.

### Primary Goal

The terminal should answer this question within 5 seconds:

"What are institutions doing right now?"

The UI should prioritize interpretation over raw numbers.

---

# Above-The-Fold Layout

Order the page as follows:

## Row 1 — Market Structure Header

Display:

* Instrument
* Spot
* Opening ATM
* Current ATM
* ATM Shift
* Market Structure
* Last Capture Time

Large, highly visible.

Example:

NIFTY

Spot: 25,012
Opening ATM: 24,900
Current ATM: 25,000
ATM Shift: +100

Structure:
Bullish Expansion

Last Updated:
10:35:00

---

## Row 2 — Commentary + Bull/Bear Score

Left:

Commentary Panel

Right:

Bull Score
Bear Score
Confidence

These should be visible immediately without scrolling.

---

## Row 3 — Alert Strip

Display active alerts as colored badges.

Examples:

Fresh Put Wall at 24,900
ATM Shift +100
Resistance Migrated Higher
PCR Rising

This becomes the trader's attention center.

---

## Row 4 — Institutional Flow

Show:

Call Writing
Call Covering
Put Writing
Put Unwinding

Net CE Flow
Net PE Flow

Bias

Example:

Net CE Flow:
+1.2M

Net PE Flow:
+2.8M

Bias:
Bullish

---

## Row 5 — Support / Resistance Panel

Display:

Support by OI
Support by OI Addition

Resistance by OI
Resistance by OI Addition

Clearly separated.

---

## Row 6 — OI Migration Table

This is the main component.

Requirements:

* Sticky ATM row
* Sticky header
* Heatmap ΔOI coloring
* Sortable columns
* Searchable strikes

Columns:

Strike
CE Open OI
CE Current OI
CE Delta
CE Signal

PE Signal
PE Delta
PE Current OI
PE Open OI

Highlight:

ATM
Call Wall
Put Wall

---

## Row 7 — Migration Timeline

Show:

Time
ATM
PCR
Call Wall
Put Wall

This should visually tell the story of the day.

---

# Additional Visualization

Add a Wall Migration Card.

Example:

Call Wall
25100 → 25200

Put Wall
24700 → 24800

This is one of the most valuable institutional signals.

It deserves its own card.

---

# Color Rules

Bullish

* Green

Bearish

* Red

Neutral

* Amber

Keep colors consistent across the entire terminal.

---

# Mobile

Desktop-first.

Do not spend significant effort optimizing mobile in this phase.

The target user is a trader sitting in front of multiple screens.

---

# Future Placeholder

Reserve an empty section:

"OI Replay (Coming Soon)"

The migration engine and commentary snapshots already support this future feature.

---

# Phase 3 Deliverables

1. Terminal Page
2. Live Polling
3. Market Structure Header
4. Commentary Panel
5. Alert Strip
6. Flow Panel
7. Support/Resistance Panel
8. Wall Migration Card
9. OI Migration Table
10. Timeline View

Once Phase 3 is complete, I want screenshots and a walkthrough before we discuss KN-3 websocket integration or OI Replay.

