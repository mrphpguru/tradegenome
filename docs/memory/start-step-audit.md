---
name: start-step-audit
description: "25 Dec 2026: owner wants the builder's Start step properly tested, one kind at a time (At a time, Indicator, Price action); what At a time got wrong"
metadata:
  type: project
---
Owner 25 Dec 2026: "Step 1 need to do proper testing, all points: At a time, Indicator, Price action. Let's start with at a time." SA-1 to SA-3 in `docs/TODO.md`.

**Why:** the clock start passed its tests, which only used 24-hour gold candles, and was still wrong on NSE and MCX: no trade at the open, an ATR stop on 1M candles at 09:20 / 09:05, Mondays dropped.

**How to apply:** test every start against an independent count on real candles, on session-hours candles too (09:15–15:30 and 09:00–23:30), on Mondays, with minutes missing, at the open and over a clock change; compare the stop size as well as the entry. A choice that can never trade is said on the card at once, with a one-tap fix. Linked: [[feedback-test-like-the-owner]].
