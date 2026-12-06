Phase 4B is accepted.

The Commentary Validation layer is an important milestone because TradeGenome can now evaluate whether its own interpretations were useful.

The 60% NIFTY accuracy is not the target; it is the baseline. What matters is that we now have a framework to measure, improve, and compare.

Proceed directly to Phase 4C: OI Pattern Library.

### Goal

Convert replay history into statistically validated market patterns.

The objective is to answer:

"What usually happens when this OI structure appears?"

---

# Pattern Detection Engine

Create a PatternDetection service.

Every replay frame should be evaluated against a library of known conditions.

Examples:

Pattern A

* ATM Shift Up
* Put Wall Migration Up
* PCR Rising

Pattern B

* ATM Shift Down
* Call Wall Migration Down
* PCR Falling

Pattern C

* Put Writing Dominant
* Support Migration Up
* Resistance Static

Store pattern occurrences.

---

# Pattern Outcome Tracking

For each occurrence record:

* instrument
* trade_date
* capture_id
* pattern_name
* confidence
* future_30m_return
* close_return
* result

This becomes the foundation of historical evidence.

---

# Pattern Statistics

For every pattern calculate:

* occurrences
* win rate
* average 30m return
* average close return
* max favorable excursion
* max adverse excursion

Example:

Bullish Compression

Occurrences:
142

30m Win Rate:
68%

Close Win Rate:
73%

Average Close Return:
+0.82%

---

# Pattern Library Page

Create:

/admin/terminal/patterns

Display:

Pattern
Occurrences
Win Rate
Avg 30m
Avg Close
Last Seen

Sortable.

---

# Pattern Detail View

Click a pattern.

Show:

Description

Conditions

Historical statistics

Recent occurrences

Links into Replay

Example:

Bullish Compression

Conditions:

* ATM Shift Up
* PCR Rising
* Put Writing Dominant

Occurrences:
142

Win Rate:
73%

Replay Links:
2026-06-11 13:45
2026-06-09 11:10
2026-06-05 14:20

---

# Auto-Discovery (Future Ready)

Design storage so we can later support:

Known Patterns
and
Discovered Patterns

For now start with rule-defined patterns.

Do not attempt clustering or ML yet.

---

# Research Value

Eventually I want to answer:

"Show me all occurrences of Bullish Compression in NIFTY during the last 12 months."

and

"What happened afterward?"

That is a genuine research asset.

---

# Phase 4D Preview

Once Pattern Library is complete, build the Research Scorecard.

It should combine:

* Commentary Accuracy
* Alert Accuracy
* Pattern Accuracy
* Structure Accuracy

into a single analytics dashboard.

That will become the internal report card for TradeGenome.

Proceed with Phase 4C implementation.


Also, don't worry about KN-3 yet. A pattern library built from validated replay history has far more strategic value than faster data delivery. You're now building proprietary intelligence rather than another market-data viewer.