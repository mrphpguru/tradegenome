"""The live chart pages and their CoinDCX feed, watched and repaired (owner 24 Nov 2026: "5 min too long, where was
the worker"; every problem one message, followed until fixed).

Every 30 s each market viewer is asked for /api/live/status:
  NOT ANSWERING  2 min → incident message; 3 min → the guard restarts that viewer (systemd), again every 5 min while it
                 stays down (at most 3 times, then it says so and waits for the owner).
  STALE DATA     the viewer answers but its newest minute is old / its feed is not fresh, during the session:
                 2 min → incident; if EVERY CoinDCX market is stale at once the shared feed (sentinel@feed-coindcx) is
                 restarted, else that viewer is restarted at 4 min; again every 5 min (at most 3).
  MYSQL DOWN     2 min → incident; `systemctl start mysql` once, then every 5 min.
A quiet market (no trades, no error) is given QUIET_GRACE before it counts. Fixed = answering with fresh data again.
"""
from __future__ import annotations

import subprocess
from datetime import datetime, timedelta

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident

OPEN_AFTER = timedelta(minutes=2)
RESTART_AFTER = {"viewer": timedelta(minutes=3), "stale": timedelta(minutes=4), "mysql": timedelta(minutes=2)}
RETRY_EVERY = timedelta(minutes=5)
MAX_RESTARTS = 3
STALE_MINUTES = 3
QUIET_GRACE = timedelta(minutes=2)


def restart_unit(unit: str, verb: str = "restart") -> tuple[bool, str]:
    try:
        p = subprocess.run(["sudo", "-n", "systemctl", verb, unit], capture_output=True, text=True, timeout=60)
    except subprocess.TimeoutExpired:
        return False, "timed out"
    return p.returncode == 0, (p.stderr or p.stdout).strip()[-120:] or "done"


class ViewerWatch:
    def __init__(self, board: Board, feeds: dict[int, tuple[str, str]], status, db_up, restart=restart_unit,
                 link=lambda port: None) -> None:
        self.board, self.feeds, self.status, self.db_up = board, feeds, status, db_up
        self.restart, self.link = restart, link
        self.bad_since: dict[str, datetime] = {}      # key -> first bad look
        self.quiet_since: dict[int, datetime] = {}
        self.restarts: dict[str, list[datetime]] = {}
        self.health: dict = {}

    # ---- one look (every ~30 s) ---------------------------------------------------------------------------------
    def tick(self, now: datetime) -> dict:
        problems: dict[str, tuple[str, str, str, int | None, str]] = {}   # key -> (kind, title, detail, port, market key)
        for port, (name, key) in self.feeds.items():
            s = self.status(port)
            if not s:
                self.health[name] = None
                problems[f"viewer:{key}"] = ("viewer", f"Chart page not answering — {name}", f"the {name} viewer (port {port}) "
                                             "does not answer /api/live/status", port, key)
                continue
            self.health[name] = s
            if not s.get("session_open"):
                self.quiet_since.pop(port, None)
                continue
            age = None
            if s.get("latest_completed_close"):
                age = (now - datetime.fromisoformat(s["latest_completed_close"].replace("Z", "+00:00"))).total_seconds() / 60
            why = None
            if not s.get("feed_fresh"):
                why = f"feed not fresh ({s.get('last_error') or 'no trades'})"
            elif age is not None and age > STALE_MINUTES:
                why = f"newest minute {int(age)} min old"
            if why and not s.get("feed_fresh") and not s.get("last_error"):   # quiet market, no error
                self.quiet_since.setdefault(port, now)
                if now - self.quiet_since[port] < QUIET_GRACE:
                    continue
            else:
                self.quiet_since.pop(port, None)
            if why:
                problems[f"stale:{key}"] = ("stale", f"Prices not updating — {name}", why, port, key)
        if not self.db_up():
            problems["mysql"] = ("mysql", "MySQL not running on the T40", "the database does not accept connections", None, "")

        for k, (kind, title, detail, port, mkey) in problems.items():
            first = self.bad_since.setdefault(k, now)
            inc = self.board.get(k)
            if inc is None and now - first >= OPEN_AFTER:
                inc = Incident(k, title, detail, first, cause={"viewer": "viewer_down", "stale": "viewer_stale",
                                                                 "mysql": "mysql_down"}[kind],
                               kind=kind, link=self.link(port) if port else None)
                inc.act(now, f"noticed at {first.strftime('%H:%M')} UTC; checked again — still {'down' if kind != 'stale' else 'stale'}")
                self.board.start(inc, now)
            if inc is None:
                continue
            inc.detail = detail
            self._repair(k, kind, mkey, inc, first, now, problems)
            self.board.show(inc, now)
        for k in [k for k in self.bad_since if k not in problems]:
            del self.bad_since[k]
            self.restarts.pop(k, None)
            inc = self.board.get(k)
            if inc:
                inc.act(now, "✔ answering with fresh data again")
                self.board.fix(k, now)
        self.board.tick(now)
        return {"problems": sorted(problems)}

    def _repair(self, k, kind, mkey, inc, first, now, problems) -> None:
        done = self.restarts.setdefault(k, [])
        if now - first < RESTART_AFTER[kind] or (done and now - done[-1] < RETRY_EVERY):
            return
        if len(done) >= MAX_RESTARTS:
            if len(done) == MAX_RESTARTS:
                inc.act(now, f"{MAX_RESTARTS} restarts did not fix it — stopping here; it needs a look (see below)")
                done.append(now)
            return
        if kind == "mysql":
            unit, verb, why = "mysql", "start", "start MySQL"
        elif kind == "stale" and self._all_coindcx_stale(problems):
            unit, verb, why = "sentinel@feed-coindcx", "restart", "every CoinDCX market is stale → restart the shared CoinDCX feed"
        else:
            unit, verb, why = f"sentinel@viewer-{mkey}", "restart", f"restart the {mkey} viewer"
        ok, out = self.restart(unit, verb)
        done.append(now)
        inc.act(now, f"{why} ({verb} {unit}) → {'✔ done' if ok else 'FAILED: ' + out}")

    def _all_coindcx_stale(self, problems) -> bool:
        keys = [key for _, (_, key) in self.feeds.items()]
        return len(keys) > 1 and all(f"stale:{key}" in problems or f"viewer:{key}" in problems for key in keys)
