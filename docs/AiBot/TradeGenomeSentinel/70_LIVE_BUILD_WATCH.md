# 70 · Live history build watch (bw-0.1)

Status: **built 11 Nov 2026**. The owner asked: "check if stopped, log properly, it must auto fix, in every instrument we
have and every new one".

## Why

Every viewer's live view rests on one background build: the recorded minutes become bars, facts, regime and zones. A
build normally takes 30–50 s and runs again after every new minute.

Until this change:
- A build that raised an error only set a field in `/api/live/status`. Nothing logged or alerted it.
- A build that hung stopped every later build, with no sign at all.
- The feed watch only checked that new minutes arrived.

On 11 Nov the fixed-timeframe EMA answered from the saved history (gold's ends 9 Oct) during the 3-minute first build
after a restart. That was a fixed-EMA bug, not a stopped build, and it now answers "still loading". It did show that
the build state needs watching.

## What runs

`live/build_watch.py` runs inside `LiveSource`, which every viewer uses. So every market has it, including any market
added later, with no per-market wiring.

Every 30 s it puts the build into one state:

| State | Meaning | Repair |
|---|---|---|
| loading | no build yet, under 20 min since the start | wait (normal after a start) |
| ok | the newest build is within 10 min of the newest recorded minute | none |
| lagging | the newest build is over 10 min behind and nothing is building | start a build |
| error | the last build raised an error | build again at every check |
| stuck | one build has run over 10 min (a hung thread) | start a fresh build beside it; the old one can no longer change anything |
| failed | still loading after 20 min, or not ok for 30 min | the viewer exits; the supervisor restarts it from scratch within 30 s |

- **Log:** each change of state is written once to `storage/bot-sentinel/logs/live_build.log` and to the viewer's own
  log. The log also records each viewer start. To read the last 40 lines:
  `python -m bots.tradegenome_sentinel.live.build_watch`.
- **Status:** `/api/live/status` carries `build_health` (state, reason, since, repairs).
- **Supervisor:** the feed watch in `ops/start_sentinel.ps1` reads `build_health`. It sends one Telegram and Windows
  alert when a market's build has not been ok for 5 min, and one when it is OK again. This works at any hour.
  `feed_health.json` shows `build` and `build_reason` for each market.

## Guard for new markets

`tests/test_sentinel_build_watch.py` fails if a market in `alerts/store.py` MARKETS is missing any of these:
- its viewer job
- its feed and build watch entry
- its port in `stop_sentinel.ps1`

It also fails if a viewer creates a `LiveSource` without starting the watch.
