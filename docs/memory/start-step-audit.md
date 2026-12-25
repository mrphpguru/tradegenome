---
name: start-step-audit
description: "25 Dec 2026: owner wants the builder's Start step properly tested, one kind at a time (At a time, Indicator, Price action); what each got wrong"
metadata:
  type: project
---
Owner 25 Dec 2026: "Step 1 need to do proper testing, all points: At a time, Indicator, Price action. Let's start with at a time." SA-1 to SA-3 in `docs/TODO.md`.

**Why:** the clock start passed its tests, which only used 24-hour gold candles, and was still wrong on NSE and MCX: no trade at the open, an ATR stop on 1M candles at 09:20 / 09:05, Mondays dropped.

**Indicator (rule engine 9):** the same blind spot: NSE 30M / 1H / 4H candles were counted from midnight instead of 09:15, daily starts never traded, EMA starts found one trade a day. Candles come from one place, `ir_eval.grid(…, hours)`: India from the day's open, crypto from 00:00 UTC, a crypto day from 18:00 New York. Never build a candle grid anywhere else.

**Price action (rule engine 10):** an entry order that never filled used up the day; the owner chose on 25 Dec "wait for the next start", so only real trades count as the day's trades. Daily and India's last 4H candles are measured against their own day's levels and trade at the next open. NSE candles end at 15:30: the stored minutes run on through the closing auction (15:30–15:39).

**Found by the T40 compare:** `run_day` gave up after 48 refused or unfilled starts without a word (1M rules lost trades late in the day); a loop limit on starts is never allowed, the clock moving forward ends the loop. One order at a time: a start during a waiting order is passed over, and the card says so. NSE candles leave out the calendar's breaks (15:15–15:20, 3 Aug to 6 Dec 2026).

**Session starts (rule engine 11, owner 25 Dec "start a trade at tokyo after IB"):** a start by session name follows that city's clock; a London clock time for Tokyo slips an hour in summer. The list is the catalog's initial balances (`of`, `pick`); never a second list. A dropdown that changes two things at once reads both boxes from the page, not from the last render (a fast second tap got the old session).
**Every catalog session (owner 25 Dec "are you using our global session or building yours … yes, show them all"):** the card lists `SessionCatalog::sessionStarts()` = every window of the market by its catalog name; never a hand-made list. A new session = one entry in `config/sessions.json`. "When it is over" and "over, then a break of its range" are the rule window `{session, part: 'after'}` (session end to trading-day end); not offered when the market closes with the session.

**How to apply:** test 1M and 5M with many starts a day too; when an engine change makes trades disappear, look for a start earlier that day that used up the day (engine 9: the new 00:00 London start). test every start against an independent count on real candles, on session-hours candles too (09:15–15:30 and 09:00–23:30), on Mondays, with minutes missing, at the open and over a clock change; compare the stop size as well as the entry. A choice that can never trade is said on the card at once, with a one-tap fix. Compare every timeframe, not only 15M, and rules with several trades a day. Linked: [[feedback-test-like-the-owner]].
