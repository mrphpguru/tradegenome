---
name: feedback-feed-100-every-session
description: "RULE 27 Nov 2026 — every session starts by checking the feed is at 100% (market:health-json on the T40) and fixes anything short before other work; the Feed Guard's job is a 100% feed"
metadata:
  type: feedback
---

At the start of EVERY session, after `git pull` + `docs/task.md`, check the feed on the T40 (live checkout, read-only):
`cd ~/sentinel/tradegenome && php artisan market:health-json`. Every open session must be `ok`:
candles (bars), scheduler, feeds (broker sessions), futures_quotes (`have == expected`, `missing` empty,
`backup` 0 or explained). Also scan the Feed Guard's open incidents (ops bot) and the newest
`storage/logs/laravel.log` warnings. Anything short of 100% is fixed first (or written in docs/TODO.md with why
it cannot be), and the fix goes into the Feed Guard so it is caught by itself next time.

**Why:** owner, 27 Nov 2026: "please complete and check from next time — feed guard bot ensure 100% feed". Futures
OI was lost 24–27 Nov (not backfillable) because nobody looked and the guard did not watch quotes.

**How to apply:** a check, not a rewrite — read-only commands in the live checkout, never tests there
([[feedback-never-test-in-live-checkout]]). Quotes fall back SmartAPI → Kotak (all fields) → Fyers (price only, no
OI) since 27 Nov; `backup > 0` for long = SmartAPI trouble worth a TODO line. Related: [[feedback-shared-state-every-session]],
[[feedback-fix-every-error]].

Since 27 Nov (doc 18) the Feed Guard also keeps the backtest dataset nightly (settle → reconcile → trim → one ops
message); `php artisan market:dataset status` shows the last day's coverage and which brokers are proven the same.
Also since 27 Nov: `contracts` in market:health-json = the contract roll from the control panel (futures job ran, nearest
contracts registered, option expiries as the panel says); the Feed Guard repairs it by itself. Since 30 Dec 2026 (on main, not live yet)
a routine roll after an expiry is repaired without a message; only a contract still missing 2 min later, or a failed job, is reported.
Who watches stored minutes (28 Dec 2026): CoinDCX = `feedguard/store.py` (all week, repairs with the copy job); NSE / MCX =
`feedguard/pages.py` `_bars` from `market:health-json` (their hours + holidays, repairs with `futures:sync-bars`). Never add an
exchange market to the CoinDCX check: NIFTY there rang after every close, 4–28 Dec. The pages check's messages are not
written to supervisor.log / feed_alerts.log, so no hit there does not prove it never fired.
