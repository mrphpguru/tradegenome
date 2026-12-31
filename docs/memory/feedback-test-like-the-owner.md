---
name: feedback-test-like-the-owner
description: RULE 21 Dec 2026: test a button the way the owner presses it, in a browser on MySQL, before reporting done
metadata:
  type: feedback
---
A user flow (a button the owner presses) is tested the way he presses it: twice, page reopened, result shown, next step,
in a real browser on a throw-away MySQL database (`tests/e2e/save_and_backtest.sh`, `TG_E2E_DB=tg_test`), besides the
SQLite PHP tests.

**Why:** 21 Dec 2026 Step 5 "Save and backtest" passed every PHP test (SQLite) but on the T40 (MySQL, whose JSON column
reorders keys) every click saved a new copy and the result never showed. Owner: "These are the basic testing why not these
things are taken care".

**How to apply:** never loosen the SQLite-only guard in tests/TestCase.php; add a browser script beside
tests/e2e/save_and_backtest.* for each new flow; it uses temp storage (tests/e2e/server.php) and refuses any database not
named tg_test…, the live checkout and a cached config. SYSTEM_CODING §2 item 5, START_HERE thumb rule.

**31 Dec 2026 (his picture of the leg rows: "See how unprofessional"):** a phone check uses the height his browser really leaves,
360 x 700 (and 360 x 640), not 780; with the candle size he uses (1H), two trades open, and a check that the candles
keep the biggest share of the screen. Names never stand on candles.
