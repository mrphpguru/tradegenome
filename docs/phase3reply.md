The terminal has reached a good V1 state.

Proceed with OI Replay before KN-3 websocket.

### Product Goal

Allow a trader to replay the entire session and visually observe:

* ATM migration
* Support migration
* Resistance migration
* OI additions
* Writer behavior
* Alerts generated
* Commentary generated

at every capture point throughout the day.

The key question Replay should answer is:

"What did institutions do throughout the session?"

---

# Replay Architecture

Create a dedicated page:

/admin/terminal/replay

Separate from the live terminal.

The live terminal answers:

"What is happening now?"

Replay answers:

"What happened today (or on any historical day)?"

---

# Session Selection

Controls:

* Instrument selector
* Trade date selector
* Replay speed

Examples:

1x
2x
5x
10x

---

# Timeline Scrubber

Primary control.

Display:

09:15 ---------------------------------------------------- 15:30

The user can:

* Drag manually
* Play
* Pause
* Step Forward
* Step Back

Every position on the scrubber corresponds to a stored capture.

---

# Replay State

At every replay step load:

* Market Structure
* Commentary Snapshot
* Alerts
* Bull/Bear Score
* Flow
* Wall Positions
* Migration Table

using the actual stored snapshot for that timestamp.

Do not recalculate historical states from current data.

Replay should be a true historical reconstruction.

---

# Wall Migration Animation

This is the most important visual.

Example:

09:15

Call Wall: 25100
Put Wall: 24700

10:30

Call Wall → 25200
Put Wall → 24800

13:15

Call Wall → 25300
Put Wall → 24900

The movement should be visually obvious.

---

# ATM Migration Animation

Show:

Opening ATM

↓

ATM shifts

↓

Current replay ATM

Example:

24800 → 24900 → 25000

This is often the quickest way to understand the session.

---

# Narrative Timeline

Display commentary snapshots chronologically.

Example:

09:30
Range Bound

10:15
Support Building

12:00
Bullish Compression

14:30
Bullish Expansion

The user should be able to click any entry and jump replay to that moment.

---

# Alert Replay

Show alerts as they appeared.

Example:

10:05
Fresh Put Wall @ 24800

11:15
ATM Shift +100

13:40
Resistance Migrated Higher

This becomes an audit trail.

---

# End-of-Day Summary

When replay reaches the final capture:

Generate a summary card.

Example:

Session Summary

Opening ATM:
24800

Closing ATM:
25000

Net Shift:
+200

Call Wall:
25100 → 25300

Put Wall:
24700 → 24900

Market Structure:
Bullish Expansion

Largest PE Addition:
24900

Largest CE Addition:
25300

This should be exportable later.

---

# Technical Requirement

Replay must use persisted data only:

* option_chain_captures
* daily_baselines
* commentary_snapshots
* alerts
* timeline data

No live calculations during replay.

Historical accuracy is more important than speed.

---

# Future Compatibility

Design Replay so that KN-3 websocket can later generate more granular replay frames.

Current replay frame:
5-minute capture

Future replay frame:
tick stream

The UI should not care where the frame comes from.

---

# Build Order

Phase 4A

* Replay page
* Date selector
* Instrument selector
* Timeline scrubber
* Playback controls

Phase 4B

* Replay engine
* Historical frame loader
* Wall migration visualization
* ATM migration visualization

Phase 4C

* Commentary timeline
* Alert timeline
* End-of-day summary

Please proceed with OI Replay implementation.
One additional suggestion: save replay sessions as sharable URLs.

Example:

/admin/terminal/replay?instrument=NIFTY&date=2026-06-11&time=13:45

That will eventually let you share a specific market moment in discussions, research notes, YouTube content, and TradeGenome case studies.