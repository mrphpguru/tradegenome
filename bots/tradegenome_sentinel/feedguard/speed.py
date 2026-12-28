"""Sentinel speed and resources, watched and repaired by the Feed Guard (owner 10 Dec 2026: "assign this job to a bot to
perform if sentinel hang or slow or using too much resource").

What happened that evening (docs/TODO.md 10 Dec): every page slow; viewers at 2.5-2.8 GB after hours of running, 4.8 GB
of swap on the hard disk, a chart answer taking 6 s and the market sheet 10 s. A Feed Guard rolling restart of the
viewers freed the memory at once; the code fixes followed. This watch does the first part by itself, every 30 s, and
says what it measured so a code fix can follow:

  HEAVY CHART   a viewer above RSS_MAX_MB for HOLD → incident; it asks the Feed Guard for a rolling restart of that
                viewer (the safe one-at-a-time restart deploys use). At most once per viewer per RESTART_GAP.
  LOW MEMORY    MemAvailable below MIN_AVAIL_MB, or the machine really reading memory back from swap (SWAP_IN_MB_S and
                more over a look) with less than TIGHT_MB available, for HOLD → incident; the biggest viewer is restarted
                the same way (at most once per LOW_MEM_GAP, MAX_AUTO a day, then it waits for the owner). Used swap alone
                is no shortage: pages stay there long after one is over (28 Dec 2026: 4.7 GB swap used, 5 GB available,
                6 restarts for nothing; doc 96 §7.5).
  SLOW PAGES    a viewer's /api/live/status taking SLOW_S or more in SLOW_COUNT of the last WINDOW looks → incident
                with its CPU, memory and the busiest processes; a restart only when it is also heavy (memory is the
                cause a restart fixes; CPU work comes back after a restart, so that needs a code fix — it says so).
  CPU HOG       a process that is not a Sentinel chart above HOG_PCT of a core for HOLD → incident naming it
                (never killed: it may be a backup or a capture).
No restart while an auto-trade offer is open or being placed (offers.json), and none while a rolling restart runs.
Fixed = back under the limits. The latest look goes to storage/bot-sentinel/logs/speed_health.json.
"""
from __future__ import annotations

import json
import os
import subprocess
import time
from collections import deque
from datetime import datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident

RSS_MAX_MB = 2600
MIN_AVAIL_MB = 1500
TIGHT_MB = 3000
SWAP_IN_MB_S = 1.0
HOLD = timedelta(minutes=5)
SLOW_S = 3.0
WINDOW = 20            # looks (30 s each: 10 min)
SLOW_COUNT = 4
HOG_PCT = 90.0
RESTART_GAP = timedelta(hours=3)
LOW_MEM_GAP = timedelta(minutes=30)
MAX_AUTO = 6           # automatic restarts a day, all reasons together


# ---- readings (each injectable in tests) -------------------------------------------------------------------------
def unit_pid(mkey: str) -> int | None:
    """The process holding the market's history and build (its compute worker once switched, doc 96 §7 step 2)."""
    from bots.tradegenome_sentinel.live import compute_worker
    try:
        p = subprocess.run(["systemctl", "show", "-p", "MainPID", "--value", compute_worker.build_unit(mkey)],
                           capture_output=True, text=True, timeout=10)
        pid = int((p.stdout or "0").strip() or 0)
    except (subprocess.TimeoutExpired, ValueError, OSError):
        return None
    return pid or None


def rss_mb(pid: int | None) -> int | None:
    if not pid:
        return None
    try:
        for line in Path(f"/proc/{pid}/status").read_text().splitlines():
            if line.startswith("VmRSS:"):
                return int(line.split()[1]) // 1024
    except (OSError, ValueError):
        return None
    return None


def cpu_ticks(pid: int | None) -> int | None:
    if not pid:
        return None
    try:
        f = Path(f"/proc/{pid}/stat").read_text().rsplit(")", 1)[1].split()
        return int(f[11]) + int(f[12])
    except (OSError, ValueError, IndexError):
        return None


def memory() -> dict:
    vals = {}
    for line in Path("/proc/meminfo").read_text().splitlines():
        k, _, v = line.partition(":")
        vals[k] = int(v.split()[0]) // 1024
    return {"avail_mb": vals.get("MemAvailable", 0), "swap_mb": vals.get("SwapTotal", 0) - vals.get("SwapFree", 0),
            "swap_in_pages": swap_in_pages()}


def swap_in_pages() -> int | None:
    """Pages read back from swap since boot (/proc/vmstat pswpin)."""
    try:
        for line in Path("/proc/vmstat").read_text().splitlines():
            if line.startswith("pswpin "):
                return int(line.split()[1])
    except (OSError, ValueError):
        pass
    return None


def probe(port: int, timeout: float = 6.0) -> float | None:
    """Seconds /api/live/status took (None: no answer within timeout)."""
    import urllib.request
    t0 = time.monotonic()
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/api/live/status", timeout=timeout) as r:
            r.read()
    except Exception:  # noqa: BLE001 - not answering is the viewer watch's job; here it is just "slow"
        return None
    return time.monotonic() - t0


def hogs(skip_pids: set[int]) -> list[tuple[int, float, str]]:
    """(pid, % of a core over the process's recent life per ps, what) above HOG_PCT, Sentinel charts left out."""
    out = subprocess.run(["ps", "-eo", "pid,pcpu,etimes,args", "--sort=-pcpu"], capture_output=True, text=True).stdout
    rows = []
    for line in out.splitlines()[1:8]:
        try:
            pid, pcpu, secs, args = line.split(None, 3)
        except ValueError:
            continue
        if int(pid) in skip_pids or float(pcpu) < HOG_PCT or int(secs) < HOLD.total_seconds():
            continue
        rows.append((int(pid), float(pcpu), args[:120]))
    return rows


def offers_busy(path: Path) -> bool:
    """An auto-trade offer open or being placed: a chart restart would make its live checks fail closed."""
    try:
        d = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return False
    rows = d.get("offers", d) if isinstance(d, dict) else d
    rows = rows.values() if isinstance(rows, dict) else rows
    return any(isinstance(r, dict) and r.get("state") in ("offered", "placing") for r in rows)


# ---- the watch -----------------------------------------------------------------------------------------------------
class SpeedWatch:
    def __init__(self, board: Board, feeds: dict[int, tuple[str, str]], ask_restart, *, pid_of=unit_pid, rss=rss_mb,
                 ticks=cpu_ticks, mem=memory, probe=probe, hogs=hogs, busy=lambda: False, rolling=lambda: False,
                 busiest=lambda: "", note=lambda text: None, path: Path | None = None, hz: int | None = None) -> None:
        self.board, self.feeds, self.ask_restart = board, feeds, ask_restart
        self.pid_of, self.rss, self.ticks, self.mem, self.probe, self.hogs = pid_of, rss, ticks, mem, probe, hogs
        self.busy, self.rolling, self.busiest, self.note, self.path = busy, rolling, busiest, note, path
        self.hz = hz or os.sysconf("SC_CLK_TCK")
        self.page_mb = os.sysconf("SC_PAGE_SIZE") / 2 ** 20
        self.times: dict[str, deque] = {}
        self.last_ticks: dict[str, tuple[float, int]] = {}
        self.since: dict[str, datetime] = {}
        self.restarted: dict[str, datetime] = {}
        self.auto: list[datetime] = []
        self.look: dict = {}
        self.last_swap_in: tuple[datetime, int] | None = None

    def _restart(self, key: str, why: str, gap: timedelta, now: datetime, inc: Incident) -> None:
        self.auto = [t for t in self.auto if now - t < timedelta(days=1)]
        last = self.restarted.get(key)
        if last and now - last < gap:
            return
        if len(self.auto) >= MAX_AUTO:
            if not getattr(inc, "_capped", False):
                inc.act(now, f"{MAX_AUTO} automatic restarts in 24 h — not restarting again; it needs a code look (tell Claude)")
                inc._capped = True
            return
        if self.busy():
            inc.act(now, "an auto-trade offer is open — the restart waits until it is done")
            return
        if self.rolling():
            return
        self.ask_restart([key])
        self.restarted[key] = now
        self.auto.append(now)
        inc.act(now, f"{why} → asked the Feed Guard to restart the {key} chart (one at a time, ~1 min)")
        self.note(f"speed watch: restart {key} ({why})")

    def _open(self, k: str, title: str, detail: str, now: datetime, kind: str = "speed") -> Incident | None:
        first = self.since.setdefault(k, now)
        if now - first < HOLD:
            return None
        inc = self.board.get(k)
        if inc is None:
            inc = Incident(k, title, detail, first, cause="resources", kind=kind)
            inc.act(now, f"noticed at {first.strftime('%H:%M')} UTC; still so {int((now - first).total_seconds() // 60)} min later")
            self.board.start(inc, now)
        inc.detail = detail
        return inc

    def _swap_in(self, pages: int | None, now: datetime) -> float:
        """MB a second read back from swap since the previous look (0.0 at the first one)."""
        last, self.last_swap_in = self.last_swap_in, None if pages is None else (now, pages)
        if pages is None or last is None or pages < last[1] or now <= last[0]:
            return 0.0
        return round((pages - last[1]) * self.page_mb / (now - last[0]).total_seconds(), 2)

    def tick(self, now: datetime) -> dict:
        problems: set[str] = set()
        mono = time.monotonic()
        rows, pids = {}, set()
        from concurrent.futures import ThreadPoolExecutor
        with ThreadPoolExecutor(max_workers=max(1, len(self.feeds))) as ex:  # one slow chart never holds up the guard
            answers = dict(zip(self.feeds, ex.map(self.probe, self.feeds)))
        for port, (name, key) in self.feeds.items():
            pid = self.pid_of(key)
            if pid:
                pids.add(pid)
            took = answers[port]
            dq = self.times.setdefault(key, deque(maxlen=WINDOW))
            dq.append(took)
            tk, cpu = self.ticks(pid), None
            prev = self.last_ticks.get(key)
            if tk is not None and prev and mono > prev[0] and tk >= prev[1]:
                cpu = (tk - prev[1]) / self.hz / (mono - prev[0]) * 100
            if tk is not None:
                self.last_ticks[key] = (mono, tk)
            slow = sum(1 for x in dq if x is None or x >= SLOW_S)
            rows[key] = {"name": name, "pid": pid, "rss_mb": self.rss(pid), "cpu_pct": None if cpu is None else round(cpu),
                         "answer_s": None if took is None else round(took, 2), "slow_looks": slow, "looks": len(dq)}
        m = self.mem()
        m["swap_in_mb_s"] = self._swap_in(m.pop("swap_in_pages", None), now)
        self.look = {"checked_utc": now.isoformat(), "memory": m, "viewers": rows}

        for key, r in rows.items():  # HEAVY CHART
            k = f"heavy:{key}"
            if r["rss_mb"] is not None and r["rss_mb"] > RSS_MAX_MB:
                problems.add(k)
                inc = self._open(k, f"Chart using too much memory — {r['name']}",
                                 f"{r['name']} chart holds {r['rss_mb']:,} MB (limit {RSS_MAX_MB:,}); free memory "
                                 f"{m['avail_mb']:,} MB, swap {m['swap_mb']:,} MB", now)
                if inc:
                    self._restart(key, f"{r['rss_mb']:,} MB", RESTART_GAP, now, inc)
                    self.board.show(inc, now)

        if m["avail_mb"] < MIN_AVAIL_MB or (m["avail_mb"] < TIGHT_MB and m["swap_in_mb_s"] >= SWAP_IN_MB_S):  # LOW MEMORY
            problems.add("lowmem")
            big = max((k for k in rows if rows[k]["rss_mb"]), key=lambda k: rows[k]["rss_mb"], default=None)
            inc = self._open("lowmem", "T40 low on memory — Sentinel slows down",
                             f"free memory {m['avail_mb']:,} MB, swap in use {m['swap_mb']:,} MB, "
                             f"read back {m['swap_in_mb_s']:.1f} MB/s; biggest chart: "
                             + (f"{rows[big]['name']} {rows[big]['rss_mb']:,} MB" if big else "none") + f"; busiest: {self.busiest()}", now)
            if inc and big:
                self._restart(big, f"low memory, {rows[big]['name']} is the biggest chart", LOW_MEM_GAP, now, inc)
                self.board.show(inc, now)

        for key, r in rows.items():  # SLOW PAGES
            k = f"slow:{key}"
            if r["looks"] >= SLOW_COUNT and r["slow_looks"] >= SLOW_COUNT:
                problems.add(k)
                inc = self._open(k, f"Chart page slow — {r['name']}",
                                 f"{r['slow_looks']} of the last {r['looks']} looks took {SLOW_S:.0f} s or more (last "
                                 f"{r['answer_s']} s); CPU {r['cpu_pct']}% of a core, memory {r['rss_mb']} MB; "
                                 f"busiest: {self.busiest()}", now)
                if inc:
                    if f"heavy:{key}" in problems or "lowmem" in problems:
                        self._restart(key, "slow and heavy", RESTART_GAP, now, inc)
                    elif not getattr(inc, "_said_cpu", False):
                        inc.act(now, "memory is fine, so a restart would not help: the chart's own work is slow — "
                                     "needs a code look (tell Claude; py-spy shows where the time goes)")
                        inc._said_cpu = True
                    self.board.show(inc, now)

        for pid, pct, what in self.hogs(pids):  # CPU HOG
            k = f"hog:{pid}"
            problems.add(k)
            inc = self._open(k, "A process is using a whole CPU", f"{what} at {pct:.0f}% of a core (pid {pid})", now)
            if inc:
                self.board.show(inc, now)

        for k in [k for k in self.since if k not in problems]:
            del self.since[k]
            inc = self.board.get(k)
            if inc:
                inc.act(now, "✔ back under the limits")
                self.board.fix(k, now)
        self.board.tick(now)
        self.look["problems"] = sorted(problems)
        if self.path:
            try:
                self.path.write_text(json.dumps(self.look, indent=1), encoding="utf-8")
            except OSError:
                pass
        return self.look
