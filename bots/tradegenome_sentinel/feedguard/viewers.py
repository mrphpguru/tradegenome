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

RESTARTS (owner 30 Nov 2026: "feed guard must take care"). Two deploys restarted all six viewers at once (21:45 and
21:47 IST): the T40 ran at load 10, the home page said "feed late" for ~4 min, and the guard, waiting out its fault
timers, neither said nor did anything. Now:
  · a deploy asks the GUARD to restart viewers (`python -m bots.tradegenome_sentinel.feedguard restart-viewers`): one at
    a time, the next only once the previous answers with fresh data (at most ROLL_TIMEOUT each);
  · any viewer whose unit started less than START_GRACE ago is "restarting" — never a fault, shown as such;
  · still not live when START_GRACE ends → a fault AT ONCE (incident + restart now), not after the usual waits.
`guard_state` (market name -> restarting / queued for restart / fixing) goes into feed_health.json for the home page.
"""
from __future__ import annotations

import json
import subprocess
import time
from datetime import datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident

OPEN_AFTER = timedelta(minutes=2)
RESTART_AFTER = {"viewer": timedelta(minutes=3), "stale": timedelta(minutes=4), "mysql": timedelta(minutes=2)}
RETRY_EVERY = timedelta(minutes=5)
MAX_RESTARTS = 3
STALE_MINUTES = 3
QUIET_GRACE = timedelta(minutes=2)
START_GRACE = timedelta(minutes=3)     # a viewer rebuilds and polls its first live minute in ~1-2 min
ROLL_TIMEOUT = timedelta(minutes=3)    # a rolling restart moves on after this even if one viewer stays down


def unit_age(mkey: str) -> float | None:
    """Seconds since the unit holding the market's build (re)started, from systemd (None: unknown / not running):
    sentinel@viewer-<mkey>, or sentinel@compute-<mkey> once the market is switched to its worker (doc 96 §7 step 2)."""
    from bots.tradegenome_sentinel.live import compute_worker
    try:
        p = subprocess.run(["systemctl", "show", "-p", "ActiveEnterTimestampMonotonic", "--value", compute_worker.build_unit(mkey)],
                           capture_output=True, text=True, timeout=10)
        started = int((p.stdout or "0").strip() or 0)
    except (subprocess.TimeoutExpired, ValueError, OSError):
        return None
    return time.monotonic() - started / 1e6 if started else None


class RestartRequests:
    """The file a deploy writes to ask the guard for viewer restarts (one JSON list of market keys)."""

    def __init__(self, path: Path) -> None:
        self.path = path

    def add(self, keys: list[str]) -> list[str]:
        have = self.peek()
        merged = have + [k for k in keys if k not in have]
        self.path.write_text(json.dumps(merged), encoding="utf-8")
        return merged

    def peek(self) -> list[str]:
        try:
            return [str(k) for k in json.loads(self.path.read_text(encoding="utf-8"))]
        except (OSError, ValueError):
            return []

    def take(self) -> list[str]:
        keys = self.peek()
        if keys:
            self.path.unlink(missing_ok=True)
        return keys


def restart_unit(unit: str, verb: str = "restart") -> tuple[bool, str]:
    try:
        p = subprocess.run(["sudo", "-n", "systemctl", verb, unit], capture_output=True, text=True, timeout=60)
    except subprocess.TimeoutExpired:
        return False, "timed out"
    return p.returncode == 0, (p.stderr or p.stdout).strip()[-120:] or "done"


class ViewerWatch:
    def __init__(self, board: Board, feeds: dict[int, tuple[str, str]], status, db_up, restart=restart_unit,
                 link=lambda port: None, started_age=None, requests=None, note=None) -> None:
        self.board, self.feeds, self.status, self.db_up = board, feeds, status, db_up
        self.restart, self.link = restart, link
        self.started_age = started_age or (lambda mkey: None)   # seconds since the viewer's unit started
        self.requests = requests or (lambda: [])                 # market keys a deploy asked to restart
        self.note = note or (lambda text: None)                  # one line to the guard's log
        self.queue: list[str] = []                               # rolling restart: still to do
        self.rolling: tuple[str, datetime] | None = None         # rolling restart: (market key, restarted at)
        self.was_restarting: set[str] = set()
        self.guard_state: dict[str, str] = {}
        self.bad_since: dict[str, datetime] = {}      # key -> first bad look
        self.quiet_since: dict[int, datetime] = {}
        self.restarts: dict[str, list[datetime]] = {}
        self.health: dict = {}

    # ---- one look (every ~30 s) ---------------------------------------------------------------------------------
    def tick(self, now: datetime) -> dict:
        problems: dict[str, tuple[str, str, str, int | None, str]] = {}   # key -> (kind, title, detail, port, market key)
        looks = {port: self.status(port) for port in self.feeds}
        self._roll(now, looks)
        self.guard_state = {name: "queued for restart" for _, (name, key) in self.feeds.items() if key in self.queue}
        healthy: set[str] = set()   # markets answering with fresh data (or a closed session) on this look
        for port, (name, key) in self.feeds.items():
            s = looks[port]
            self.health[name] = s
            live = bool(s) and (bool(s.get("feed_fresh")) or not s.get("session_open"))
            age = self.started_age(key)
            restarting = (self.rolling is not None and self.rolling[0] == key) or (age is not None and age < START_GRACE.total_seconds())
            if restarting and not live:
                self.guard_state[name] = "restarting"
                self.was_restarting.add(key)
                for k in (f"viewer:{key}", f"stale:{key}"):
                    self.bad_since.pop(k, None)
                self.quiet_since.pop(port, None)
                continue
            just_started = key in self.was_restarting
            self.was_restarting.discard(key)
            if not s:
                problems[f"viewer:{key}"] = ("viewer", f"Chart page not answering — {name}", f"the {name} viewer (port {port}) "
                                             "does not answer /api/live/status" + (" since its restart" if just_started else ""), port, key)
                if just_started:   # not back within START_GRACE of a restart: a fault now, no further waiting
                    self.bad_since.setdefault(f"viewer:{key}", now - RESTART_AFTER["viewer"])
                continue
            if not s.get("session_open"):
                self.quiet_since.pop(port, None)
                healthy.add(key)
                continue
            mins = None
            if s.get("latest_completed_close"):
                mins = (now - datetime.fromisoformat(s["latest_completed_close"].replace("Z", "+00:00"))).total_seconds() / 60
            why = None
            if not s.get("feed_fresh"):
                why = f"feed not fresh ({s.get('last_error') or 'no trades'})"
            elif mins is not None and mins > STALE_MINUTES:
                why = f"newest minute {int(mins)} min old"
            if why and just_started:
                why += f" {int(START_GRACE.total_seconds() // 60)} min after its restart"
                self.bad_since.setdefault(f"stale:{key}", now - RESTART_AFTER["stale"])
            elif why and not s.get("feed_fresh") and not s.get("last_error"):   # quiet market, no error
                self.quiet_since.setdefault(port, now)
                if now - self.quiet_since[port] < QUIET_GRACE:
                    continue
            else:
                self.quiet_since.pop(port, None)
            if why:
                problems[f"stale:{key}"] = ("stale", f"Prices not updating — {name}", why, port, key)
            else:
                healthy.add(key)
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
            name = next((n for _, (n, key) in self.feeds.items() if key == mkey), None)
            if name:
                self.guard_state[name] = "fixing"
        for k in [k for k in self.bad_since if k not in problems]:
            del self.bad_since[k]
            self.restarts.pop(k, None)
            inc = self.board.get(k)
            if inc:
                inc.act(now, "✔ answering with fresh data again")
                self.board.fix(k, now)
        # An open incident this look no longer tracks (bad_since is cleared while a viewer restarts, and is empty after a
        # guard restart while the board reloads its open incidents) is closed as soon as its market is healthy again;
        # otherwise it would say NOT FIXED for ever (2 Dec 2026: gold + silver, open from 15:20 though answering).
        for k in [k for k in list(self.board.open) if k not in problems]:
            kind, _, mkey = k.partition(":")
            if (kind in ("viewer", "stale") and mkey in healthy) or k == "mysql":
                inc = self.board.get(k)
                inc.act(now, "✔ answering with fresh data again" if kind != "mysql" else "✔ MySQL accepts connections again")
                self.board.fix(k, now)
        self.board.tick(now)
        return {"problems": sorted(problems)}

    def _roll(self, now: datetime, looks: dict) -> None:
        """A deploy's restarts, one viewer at a time: the next only when the last answers with fresh data again."""
        known = {key for _, (_, key) in self.feeds.items()}
        for key in self.requests():
            key = str(key)
            targets = sorted(known) if key == "all" else [key] if key in known else []
            self.queue += [t for t in targets if t not in self.queue and (self.rolling is None or self.rolling[0] != t)]
        if self.rolling is not None:
            key, since = self.rolling
            port = next(p for p, (_, k) in self.feeds.items() if k == key)
            s = looks.get(port)
            if s and (s.get("feed_fresh") or not s.get("session_open")):
                self.note(f"rolling restart: {key} live again {int((now - since).total_seconds())} s after its restart")
                self.rolling = None
            elif now - since >= ROLL_TIMEOUT:
                self.note(f"rolling restart: {key} not live {int(ROLL_TIMEOUT.total_seconds() // 60)} min after its restart"
                          " — the fault check takes it over; moving on")
                self.rolling = None
            else:
                return
        if self.queue:
            key = self.queue.pop(0)
            ok, out, names = self._restart_market(key)
            self.note(f"rolling restart: restart {names} → {'done' if ok else 'FAILED: ' + out}"
                      + (f" ({len(self.queue)} to go)" if self.queue else " (last one)"))
            self.rolling = (key, now)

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
            ok, out, unit = self._restart_market(mkey)
            done.append(now)
            what = "viewer" if unit == f"sentinel@viewer-{mkey}" else "compute worker and thin page"
            inc.act(now, f"restart the {mkey} {what} (restart {unit}) → {'✔ done' if ok else 'FAILED: ' + out}")
            return
        ok, out = self.restart(unit, verb)
        done.append(now)
        inc.act(now, f"{why} ({verb} {unit}) → {'✔ done' if ok else 'FAILED: ' + out}")

    def _restart_market(self, mkey: str) -> tuple[bool, str, str]:
        """Every unit serving the market's chart: the viewer, or its compute worker then its thin page (doc 96 §7)."""
        from bots.tradegenome_sentinel.live import compute_worker
        names = compute_worker.units(mkey)
        results = [self.restart(u) for u in names]
        return all(ok for ok, _ in results), "; ".join(out for ok, out in results if not ok), " + ".join(names)

    def _all_coindcx_stale(self, problems) -> bool:
        from bots.tradegenome_sentinel import markets as registry
        keys = [key for _, (_, key) in self.feeds.items() if registry.get(key).venue == "coindcx"]  # not NIFTY (MySQL)
        return len(keys) > 1 and all(f"stale:{key}" in problems or f"viewer:{key}" in problems for key in keys)
