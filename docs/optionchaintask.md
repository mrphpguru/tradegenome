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
