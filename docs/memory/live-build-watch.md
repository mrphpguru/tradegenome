---
name: live-build-watch
description: "11 Nov 2026 — bw-0.1 live history build watchdog in every viewer (log, self-repair, exit-restart, Telegram via supervisor); owner rule: every instrument, present and future, must self-heal"
metadata:
  node_type: memory
  type: project
  originSessionId: 0e4fc483-89ae-4f51-847b-5d011e1b17b1
  modified: 2026-11-11T03:15:37.328Z
---

On 11 Nov 2026 the owner asked: "check if stopped, log properly, it must auto fix, in every instrument we have and future". This followed a fixed-EMA answer that showed old history during the first build after a restart.

What is built:
- `live/build_watch.py` (bw-0.1) runs inside LiveSource. It logs to `storage/bot-sentinel/logs/live_build.log`.
- It repairs the build: lagging or error → rebuild; stuck → fresh build; failed → the viewer exits and the supervisor restarts it.
- The supervisor's Check-Feeds sends a Telegram alert after 5 min not ok.
- Doc 70.

The watch and the supervisor alert went live 11 Nov 08:38–08:43 IST.

**Why:** a failed or hung build used to be silent.

**How to apply:** when adding a market, `tests/test_sentinel_build_watch.py` forces its viewer job, its $feeds entry and its stop port. Look at `live_build.log` first when a chart looks behind. Related: [[four-markets-same]], [[sentinel-owner-decisions]].
