"""Live history build watchdog bw-0.1 (owner 11 Nov 2026: "check if stopped, log properly, it must auto fix, in every
instrument we have and every new one").

Every viewer's live view rests on one background build (live/source.py LiveSource.rebuild: the recorded minutes →
bars, facts, regime, zones). A build normally takes under a minute and runs again after every new minute. Before this
watch a failed build only set a status field and a hung build stopped all later builds, silently.

The watch runs inside every LiveSource, so every market — present and future — has it with no per-market wiring. Every
30 s it classifies the build (`assess`), logs each change of state once to storage/bot-sentinel/logs/live_build.log
(and the viewer's own log), and repairs:

  loading   no build yet, younger than LOAD_LIMIT ........ wait (normal after a start)
  ok        the newest build is within LAG_LIMIT of the newest recorded minute
  lagging   the newest build is older than LAG_LIMIT and nothing is building ...... start a build now
  error     the last build raised ............................................. start a build again (every check)
  stuck     one build has run longer than STUCK_LIMIT (a hung thread) ........ start a fresh build beside it
  failed    loading past LOAD_LIMIT, or not ok for EXIT_AFTER ................ exit the viewer: the supervisor
                                                                                restarts it from scratch (30 s)

The feed watch (ops/linux/feed_watch.py) reads `build_health` from /api/live/status and sends one Telegram
alert when a market's build is not ok for ALERT_AFTER, and one when it is OK again.
"""
from __future__ import annotations

import os
import sys
import threading
import time
import traceback
from datetime import datetime, timedelta, timezone
from pathlib import Path

VERSION = "bw-0.1"
UTC = timezone.utc
CHECK_SECONDS = 30
LAG_LIMIT = timedelta(minutes=10)
STUCK_LIMIT = timedelta(minutes=10)
LOAD_LIMIT = timedelta(minutes=20)
EXIT_AFTER = timedelta(minutes=30)
ALERT_AFTER = timedelta(minutes=5)  # the feed watch alerts after this long (ops/linux/feed_watch.py BUILD_ALERT_MINUTES)
EXIT_CODE = 75
LOG = Path(__file__).resolve().parents[3] / "storage/bot-sentinel/logs/live_build.log"


def assess(now: datetime, started: datetime, snap_asof: datetime | None, newest_minute: datetime | None,
           building_since: datetime | None, error: str | None) -> tuple[str, str]:
    """(state, reason) of one build, from plain times (see the table above)."""
    if building_since is not None and now - building_since > STUCK_LIMIT:
        return "stuck", f"one build has run {int((now - building_since).total_seconds() // 60)} min"
    if error:
        return "error", error
    if snap_asof is None:
        age = now - started
        if age > LOAD_LIMIT:
            return "failed", f"no live history {int(age.total_seconds() // 60)} min after start"
        return "loading", f"first build running ({int(age.total_seconds())} s)"
    if newest_minute is not None and newest_minute - snap_asof > LAG_LIMIT and building_since is None:
        return "lagging", (f"newest build {snap_asof:%H:%M} UTC is {int((newest_minute - snap_asof).total_seconds() // 60)}"
                           f" min behind the newest minute {newest_minute:%H:%M} UTC")
    return "ok", f"built to {snap_asof:%H:%M} UTC"


class BuildWatch:
    def __init__(self, source, market: str, clock=lambda: datetime.now(UTC), log_path: Path | None = LOG,
                 exit_fn=None) -> None:
        self.source, self.market, self.clock = source, market, clock
        self.log_path = log_path
        self.exit_fn = exit_fn or (lambda code: os._exit(code))
        self.started = clock()
        self.state, self.reason, self.since = "loading", "starting", self.started
        self.bad_since: datetime | None = None
        self.repairs = 0

    def log(self, msg: str) -> None:
        line = f"{self.clock():%Y-%m-%dT%H:%M:%SZ} {self.market:<7} {msg}"
        print(f"[live build] {line}", flush=True)
        if self.log_path is not None:
            try:
                self.log_path.parent.mkdir(parents=True, exist_ok=True)
                with self.log_path.open("a", encoding="utf-8") as f:
                    f.write(line + "\n")
            except OSError:
                pass

    def health(self) -> dict:
        return {"version": VERSION, "state": self.state, "reason": self.reason, "since": self.since.isoformat(),
                "repairs": self.repairs, "alert_after_minutes": int(ALERT_AFTER.total_seconds() // 60)}

    def check(self) -> str:
        s, now = self.source, self.clock()
        snap = s.snap
        newest = s.feed_newest_minute()
        state, reason = assess(now, self.started, None if snap is None else snap["asof"], newest,
                               s.building_since if s.building else None, s.build_error)
        if state != self.state:
            self.log(f"{self.state} -> {state}: {reason}")
            self.state, self.since = state, now
        self.reason = reason
        bad = state not in ("ok", "loading")
        self.bad_since = (self.bad_since or now) if bad else None
        if state == "failed" or (self.bad_since is not None and now - self.bad_since > EXIT_AFTER):
            self.log(f"not repaired ({state}: {reason}); exiting so the supervisor restarts this viewer")
            self.exit_fn(EXIT_CODE)
            return state
        if state in ("lagging", "error"):
            self.repairs += 1
            s.request_rebuild()
        elif state == "stuck":
            self.repairs += 1
            self.log("starting a fresh build beside the hung one")
            s.force_rebuild()
        return state

    def run(self, stop: threading.Event) -> None:
        while not stop.wait(CHECK_SECONDS):
            try:
                self.check()
            except Exception:  # the watch itself must never die quietly
                self.log("watch error: " + traceback.format_exc().strip().splitlines()[-1])


def start(source, market: str, stop: threading.Event) -> BuildWatch:
    w = BuildWatch(source, market)
    w.log(f"viewer started (pid {os.getpid()}, {VERSION}); building live history")
    threading.Thread(target=w.run, args=(stop,), daemon=True, name=f"build-watch-{market}").start()
    return w


if __name__ == "__main__":  # python -m bots.tradegenome_sentinel.live.build_watch → the last 40 log lines
    print("".join(LOG.read_text(encoding="utf-8").splitlines(True)[-40:]) if LOG.exists() else "no log yet", file=sys.stdout)
