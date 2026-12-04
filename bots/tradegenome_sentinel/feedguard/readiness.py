"""Readiness before the Indian open (owner 24 Nov 2026: "the Feed Guard must see the readiness of the feed sources before
market open"). Weekdays from 08:42 IST (after the scheduled 08:30–08:40 syncs and logins): every check below, its automatic fix when it fails, again every 3 minutes until
everything is ready, until 09:14 (NSE opens 09:15; MCX 09:00). One Telegram message for the day through the ops bot:
✅ ready (with the checklist), or 🔴 not ready with each failing check, what the guard did and what to do; edited until
ready; ⚠️ if a market opens before it is.

  services     scheduler, queue worker, Kotak and Fyers gateways, CoinDCX feed, MySQL running → restart / start it
  brokers      feed:ensure (Kotak + SmartAPI sessions live) → re-login; Kotak still down → restart its gateway, re-login
  fyers        fyers:connect → again
  capture      the capture plan reads, capture switched on, runs for today
  instruments  instrument lists updated today (scheduled 08:30–08:52) — waiting until 08:56, then the syncs are re-run
  resources    load, free memory, free disk on / and the MySQL disk → (no automatic fix: says what is using it)
"""
from __future__ import annotations

import os
import shutil
import subprocess
from datetime import datetime, time, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.feedguard.incident import Board, Incident, page_link
from bots.tradegenome_sentinel.feedguard.morning import SYNC_AGAIN, artisan, instruments_synced_today
from bots.tradegenome_sentinel.feedguard.pages import artisan_json
from bots.tradegenome_sentinel.store import db

IST = timezone(timedelta(hours=5, minutes=30))
START, LAST = time(8, 42), time(9, 14)
MCX_OPEN = time(9, 0)
EVERY = timedelta(minutes=3)
SYNC_FROM = time(8, 56)
UNITS = ["tradegenome-scheduler", "tradegenome-queue", "tradegenome-sidecar-kotak", "tradegenome-sidecar-fyers",
         "sentinel@feed-coindcx", "mysql"]
MIN_FREE_MB, MAX_LOAD_PER_CORE, MIN_DISK_FREE = 1500, 1.5, 0.10
STATE = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "logs" / "readiness_day.txt"


def unit_active(unit: str) -> bool:
    return subprocess.run(["systemctl", "is-active", "--quiet", unit]).returncode == 0


def restart(unit: str) -> tuple[bool, str]:
    verb = "start" if unit == "mysql" else "restart"
    p = subprocess.run(["sudo", "-n", "systemctl", verb, unit], capture_output=True, text=True, timeout=90)
    return p.returncode == 0, (p.stderr or "").strip()[-100:] or "done"


def busiest(n: int = 3) -> str:
    """The top CPU users by what they are (a Sentinel job's name, an artisan command), with how long they have run."""
    out = subprocess.run(["ps", "-eo", "pcpu,etimes,args", "--sort=-pcpu"], capture_output=True, text=True).stdout.splitlines()[1:n + 1]
    names = []
    for line in out:
        cpu, secs, args = line.split(None, 2)
        a = args.split()
        if "sentinel_job.py" in args:
            what = a[a.index(next(x for x in a if x.endswith("sentinel_job.py"))) + 1] if len(a) > 2 else "sentinel job"
        elif "artisan" in a:
            what = " ".join(a[a.index("artisan") + 1:a.index("artisan") + 2])
        elif "feed_watch.py" in args:
            what = "feed guard"
        else:
            what = os.path.basename(a[0])
        age = int(secs)
        when = f"started {age // 60} min ago" if age < 3600 else f"running {age // 3600} h"
        names.append(f"{what} {float(cpu):.0f}% ({when})")
    return "; ".join(names)


def resources() -> tuple[bool, str]:
    load1, load5, _ = os.getloadavg()   # judged on 5 minutes: a restart's short rebuild is not a failure
    cores = os.cpu_count() or 1
    avail = 0
    for line in Path("/proc/meminfo").read_text().splitlines():
        if line.startswith("MemAvailable:"):
            avail = int(line.split()[1]) // 1024
    disks = []
    for path in ("/", "/var/lib/mysql"):
        try:
            u = shutil.disk_usage(path)
            disks.append((path, u.free / u.total))
        except OSError:
            pass
    bad = []
    if load5 > cores * MAX_LOAD_PER_CORE:
        bad.append(f"load {load5:.1f} over 5 min on {cores} cores — busiest: {busiest()}")
    if avail < MIN_FREE_MB:
        bad.append(f"only {avail} MB memory free — busiest: {busiest()}")
    bad += [f"disk {p} only {f:.0%} free" for p, f in disks if f < MIN_DISK_FREE]
    text = (f"load {load5:.1f} (5 min) on {cores} cores, {avail / 1024:.1f} GB free, disks "
            + ", ".join(f"{p} {f:.0%} free" for p, f in disks))
    return not bad, "; ".join(bad) or text


class Readiness:
    def __init__(self, board: Board, connect=db.connect, run=artisan, active=unit_active, restart=restart,
                 res=resources, plan_loader=chains.load_plan, link=page_link, state_file: Path | None = STATE,
                 run_json=artisan_json) -> None:
        self.run_json = run_json
        self.board, self.connect, self.run, self.active, self.restart = board, connect, run, active, restart
        self.res, self.plan_loader, self.link = res, plan_loader, link
        self.state_file = state_file
        self.day: str | None = self._load_day()   # the day the readiness message ended — kept across restarts
        self.next_at: datetime | None = None
        self.results: dict[str, tuple[bool | None, str]] = {}   # None = waiting (not due yet)

    def _load_day(self) -> str | None:
        try:
            return self.state_file.read_text(encoding="utf-8").strip() or None if self.state_file else None
        except OSError:
            return None

    def _done(self, day: str) -> None:
        self.day, self.next_at = day, None
        if self.state_file:
            try:
                self.state_file.write_text(day, encoding="utf-8")
            except OSError:
                pass

    def tick(self, now: datetime) -> None:
        t = now.astimezone(IST)
        day = t.date().isoformat()
        if t.weekday() >= 5 or self.day == day or not (START <= t.time() <= LAST):
            return
        if self.next_at and now < self.next_at:
            return
        self.next_at = now + EVERY
        key = f"ready:{day}"
        inc = self.board.get(key)
        new = inc is None
        if new:
            inc = Incident(key, f"Market open readiness — {t.strftime('%a %d %b')}", "", now, cause="not_ready",
                           kind="ready", link=self.link("admin/market-data/feed"))
        self._check(inc, now, t)
        bad = [n for n, (ok, _) in self.results.items() if ok is False]
        waiting = [n for n, (ok, _) in self.results.items() if ok is None]
        inc.detail = "\n".join(f"{'✔' if ok else '⏳' if ok is None else '✖'} {n}: {txt}" for n, (ok, txt) in self.results.items())
        inc.title = (f"Ready for the open — {t.strftime('%a %d %b')} (MCX 09:00, NSE 09:15)" if not bad else
                     f"NOT ready for the open — {t.strftime('%a %d %b')}: {', '.join(bad)}")
        if not bad and waiting:
            if not new:
                self.board.show(inc, now)   # an earlier ✖ cleared; still waiting for the scheduled syncs
            return
        if bad:
            inc.cause = "resources" if bad == ["T40 resources"] else "not_ready"
            fixes = {"T40 resources": "no automatic fix for load / memory / disk — the busiest processes are named above; "
                                      "a restart's rebuild settles in a few minutes"}
            for n in bad:
                note = fixes.get(n)
                if note and not any(note in a for _, a in inc.actions):
                    inc.act(now, note)
        if new and not bad:
            inc.state, inc.ended = "fixed", now   # ready at the first look: the first message (the notification) is ✅
        if new:
            self.board.start(inc, now)
        if not bad:
            self.board.fix(key, now)
            self._done(day)
        elif t.time() >= LAST:
            self.board.close(key, now)
            self._done(day)
        else:
            if t.time() >= MCX_OPEN:
                inc.act(now, "MCX is open and this is still failing — still fixing")
            self.board.show(inc, now)

    def _check(self, inc: Incident, now: datetime, t: datetime) -> None:
        r: dict[str, tuple[bool, str]] = {}
        down = [u for u in UNITS if not self.active(u)]
        for u in down:
            ok, out = self.restart(u)
            inc.act(now, f"{u} was not running → {'start' if u == 'mysql' else 'restart'} → {'✔ done' if ok else 'FAILED: ' + out}")
        still = [u for u in down if not self.active(u)]
        r["services"] = (not still, "all running" if not still else "not running: " + ", ".join(still))

        ok, out = self.run(["feed:ensure"], 300)
        brokers = _sessions(out)
        if not ok or not brokers or not all(brokers.values()):
            inc.act(now, f"broker sessions: {_fmt(brokers) or out[-120:]} → re-login (feed:ensure)")
            if brokers.get("kotakneo") is False:
                rok, rout = self.restart("tradegenome-sidecar-kotak")
                inc.act(now, f"Kotak still down → restart its gateway → {'✔ done' if rok else 'FAILED: ' + rout}")
            ok, out = self.run(["feed:ensure"], 300)
            brokers = _sessions(out)
            inc.act(now, f"re-login → {'✔ ' if brokers and all(brokers.values()) else ''}{_fmt(brokers) or out[-120:]}")
        r["broker sessions"] = (bool(brokers) and all(brokers.values()), _fmt(brokers) or out[-120:])

        ok, out = self.run(["fyers:connect"], 300)
        if not ok:
            ok, out2 = self.run(["fyers:connect"], 300)
            inc.act(now, f"Fyers login failed → again → {'✔ done' if ok else 'FAILED: ' + out2[-100:]}")
            out = out2
        r["Fyers"] = (ok, "connected" if ok else out[-120:])

        try:
            plan = self.plan_loader()
            runs = sorted(plan.runs)
            hol = sorted({(r.holiday, "closed all day" if r.closed else f"opens {r.open}") for r in plan.runs.values() if r.holiday})
            today = "; ".join(f"holiday today: {h} — " + ", ".join(sorted(f"{k} {how}" for k, r in plan.runs.items()
                              if r.holiday == h and ("closed all day" if r.closed else f"opens {r.open}") == how))
                              for h, how in hol)
            r["capture"] = (plan.enabled and bool(plan.items),
                            (f"on — {len(plan.items)} underlyings in runs {', '.join(runs)}" if plan.enabled else "switched OFF")
                            + (f" · {today}" if today else ""))
        except Exception as e:  # noqa: BLE001
            r["capture"] = (False, f"the capture plan does not read: {type(e).__name__}: {str(e)[:100]}")

        conn = self.connect()
        try:
            synced = instruments_synced_today(conn, t)
        finally:
            conn.close()
        if not synced and t.time() >= SYNC_FROM:
            results = [self.run(a) for a in SYNC_AGAIN]
            conn = self.connect()
            try:
                synced = instruments_synced_today(conn, t)
            finally:
                conn.close()
            inc.act(now, "instrument lists not updated today → re-ran the syncs → " + ("✔ done" if synced else
                    "FAILED: " + ("; ".join(o[-80:] for k, o in results if not k) or "still not updated")))
        r["instrument lists"] = (True if synced else None if t.time() < SYNC_FROM else False,
                                 "updated today" if synced else "waiting for the scheduled syncs (08:30–08:52)"
                                 if t.time() < SYNC_FROM else "NOT updated today")
        r["trading calendar"] = self._calendar(inc, now)
        r["T40 resources"] = self.res()
        self.results = r

    def _calendar(self, inc: Incident, now: datetime) -> tuple[bool, str]:
        """Fill the trading calendar up to yesterday (market:calendar-keep --fill): it must never have gaps (owner 24 Nov)."""
        try:
            doc = self.run_json(["market:calendar-keep", "--fill"], 600)
        except Exception as e:  # noqa: BLE001
            return False, f"the calendar keeper failed: {type(e).__name__}: {str(e)[:120]}"
        if doc["errors"]:
            return False, "; ".join(doc["errors"])[:200]
        if doc["filled"]:
            inc.act(now, f"trading calendar filled: {len(doc['filled'])} day(s) — " + ", ".join(doc["filled"][-4:])
                    + ("" if not doc["gaps"] else f"; OUR OUTAGE days (Fyers has bars, we stored none): {', '.join(doc['gaps'])}"))
        # doc 103 (owner 4 Dec 2026): the Feed Guard owns the NSE calendar's health. The last 7 days are checked against
        # the evidence (market:calendar-history: a holiday row on a day with bars is corrected) and a weekend with bars
        # that the catalog lists no special session for is reported until a person adds its official times.
        try:
            hist = self.run_json(["market:calendar-history", "--segment=NSE_IDX", "--venue=nse",
                                  f"--from={(now - timedelta(days=7)).astimezone(IST).date().isoformat()}", "--json"], 600)
        except Exception as e:  # noqa: BLE001
            return False, f"the calendar history check failed: {type(e).__name__}: {str(e)[:120]}"
        if hist.get("written"):
            inc.act(now, "NSE calendar corrected from the evidence: " + "; ".join(hist["written"][-4:]))
        if hist.get("unknown"):
            return False, ("NSE traded on " + ", ".join(hist["unknown"]) + " (bars stored) but the calendar has no such session: "
                           "add its official times to config/sessions.json markets.nse.special_sessions (doc 103)")
        return True, "up to date" + (f" (filled {len(doc['filled'])} day(s))" if doc["filled"] else "")


def _sessions(out: str) -> dict[str, bool]:
    """feed:ensure: 'kotakneo  CONNECTED attempts=1  already live' per broker → {broker: live}."""
    words = out.split()
    found = {}
    for i, w in enumerate(words[:-1]):
        if w in ("kotakneo", "smartapi"):
            found[w] = words[i + 1] == "CONNECTED"
    return found


def _fmt(b: dict[str, bool]) -> str:
    names = {"kotakneo": "Kotak Neo", "smartapi": "SmartAPI"}
    return ", ".join(f"{names.get(k, k)} {'live' if v else 'DOWN'}" for k, v in b.items())
