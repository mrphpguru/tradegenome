"""The Feed Guard's live loop for option chains (docs/api-work/17 §3.8, Z1): watch, repeat, alert, record.

Called every ~10 s by ops/linux/feed_watch.py (the one feed watcher, R1). For every planned underlying whose run is
open:

  REPAIR  from :40 to :55 of a minute, a run with an underlying still missing that minute (and no run alive) gets ONE
          repair capture in the same minute (an option-chain minute can never be fetched later). The guard reads the
          capture's own answer and picks the next step from it, every minute until the data flows (owner 24 Nov 2026:
          "the worker is not for messages only"):
            · "No markets open" while the bars show the market trading → capture with --force (our clock is wrong);
            · "No live broker session" → feed:ensure (re-login), then capture again;
            · a broker answering without a chain → the other broker, then back again;
          each step and its result goes into the incident's one Telegram message (feedguard/incident.py).
  JUDGE   a minute is judged final 150 s after it starts (slow runs still land). Missing (or three partial minutes in
          a row) opens an incident. Messages, never a flood (owner's phone):
            · an OUTAGE (2+ minutes in a row) → at once one incident message per run, edited with every repair step,
              ending FIXED, or CLOSED at the session end with what was lost, the likely cause and what to do;
            · a single lost minute that is fine again next minute → one 5-minute summary of all of them;
            · a whole run silent at the open → one 'holiday or feed fault?' message;
            · nothing about the past at start-up (the first look only sets the starting point).
  RECORD  storage/bot-sentinel/logs/chain_health.json (latest state) + feed_alerts.log via the alert function.
"""
from __future__ import annotations

import json
import os
import signal
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.feedguard.incident import Board, Incident, page_link, telegram_board
from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
JUDGE_AFTER_S = 150
REPEAT_FROM_S, REPEAT_TO_S = 40, 55
PARTIAL_RUN = 3
PLAN_EVERY = timedelta(minutes=30)
OUTAGE_MIN = 2
DIGEST_EVERY = timedelta(minutes=5)
OPEN_GRACE_MIN = 2


def _day(e) -> str:
    """'2026-12-31' → '31 Dec'."""
    try:
        return datetime.strptime(str(e)[:10], "%Y-%m-%d").strftime("%d %b").lstrip("0")
    except ValueError:
        return str(e)


def hm(t: datetime) -> str:
    return t.astimezone(timezone(timedelta(hours=5, minutes=30))).strftime("%H:%M")


def _capture_pids(run: str) -> list[int]:
    out = []
    for p in Path("/proc").iterdir():
        if not p.name.isdigit():
            continue
        try:
            cmd = (p / "cmdline").read_bytes().split(b"\0")
        except OSError:
            continue
        # the php process itself (argv[0] php…), never its `sh -c` wrapper, which ends on its own after it
        if cmd and b"php" in cmd[0].rsplit(b"/", 1)[-1] and b"market:capture-chains" in cmd \
                and f"--session={run}".encode() in cmd:
            out.append(int(p.name))
    return out


def run_is_running(run: str) -> bool:
    """A capture process for this run is alive (then a re-pull would only double it)."""
    return bool(_capture_pids(run))


def _ages(run: str) -> dict[int, float]:
    """pid -> seconds running, for this run's live capture processes."""
    try:
        uptime = float(Path("/proc/uptime").read_text().split()[0])
        hz = os.sysconf("SC_CLK_TCK")
    except (OSError, ValueError):
        return {}
    out = {}
    for pid in _capture_pids(run):
        try:
            start = int(Path(f"/proc/{pid}/stat").read_text().rsplit(")", 1)[1].split()[19])
        except (OSError, IndexError, ValueError):
            continue
        out[pid] = uptime - start / hz
    return out


def run_age(run: str) -> float | None:
    """Seconds the OLDEST live capture process of this run has been running (None: none running)."""
    ages = _ages(run)
    return max(ages.values()) if ages else None


def stop_run(run: str) -> list[int]:
    """Stop this run's capture processes running longer than STUCK_AFTER_S (a healthy run beside one is left alone).
    Safe: each saved minute is its own committed transaction (an unfinished one rolls back), the minute it was on is
    already past, and its `sh -c` wrapper then runs schedule:finish, freeing the scheduler lock for the next minute."""
    stopped = []
    for pid, age in _ages(run).items():
        if age < STUCK_AFTER_S:
            continue
        try:
            os.kill(pid, signal.SIGKILL)
            stopped.append(pid)
        except OSError:
            pass
    return stopped


BROKER = {"smartapi": "SmartAPI", "kotak": "Kotak Neo", "kotakneo": "Kotak Neo", "fyers": "Fyers"}
VENUE = {"mcx_fo": "MCX", "nse_fo": "NSE", "bse_fo": "BSE"}
ATTEMPT_TIMEOUT_S = 70
# A capture run is one minute's work (MCX ~25 s). Past this it is stuck: at 120 s its scheduler lock expires and the
# next run starts beside it, and two runs writing the same rows deadlock (T40, 30 Nov 2026 09:01 IST). Stopped first.
STUCK_AFTER_S = 105


def start_repull(run: str, provider: str, force: bool = False, logs: Path | None = None):
    """Start one repair capture; its answer goes to a file the guard reads when it ends. Returns (process, file)."""
    out = (logs or Path("/tmp")) / f"repair_{run}.out"
    f = open(out, "w", encoding="utf-8")
    cmd = ["php", "artisan", "market:capture-chains", f"--session={run}", f"--provider={provider}"] + (["--force"] if force else [])
    proc = subprocess.Popen(cmd, cwd=db.REPO, stdout=f, stderr=subprocess.STDOUT, start_new_session=True)
    f.close()
    return proc, out


# owner 7 Dec 2026 ("the Feed Guard must fix it if that happens — that's why the bot"): a chain expiry partial for
# minutes because the instrument list keeps a re-issued contract's old row → the guard resyncs that broker's list (old
# rows retired, never deleted) and follows until the capture is whole again.
RESYNC = {"kotak": lambda seg: ["php", "artisan", "instruments:sync-kotak", f"--segments={seg}"]}
RESYNC_TIMEOUT_S = 300
RESYNC_AGAIN_AFTER = timedelta(minutes=30)


def start_resync(provider: str, segment: str, logs: Path | None = None):
    """Start the broker's instrument-list resync for one segment; its answer goes to a file. (process, file) or None."""
    make = RESYNC.get(provider)
    if make is None:
        return None
    out = (logs or Path("/tmp")) / f"resync_{provider}_{segment}.out"
    f = open(out, "w", encoding="utf-8")
    proc = subprocess.Popen(make(segment), cwd=db.REPO, stdout=f, stderr=subprocess.STDOUT, start_new_session=True)
    f.close()
    return proc, out


def read_resync(text: str) -> tuple[bool, int | None]:
    """(ok, retired) from instruments:sync-kotak's output."""
    import re
    m = re.search(r"Retired (\d+) ", text)
    return ("Imported" in text and "failed" not in text.lower()), (int(m.group(1)) if m else None)


def relogin() -> tuple[bool, str]:
    try:
        p = subprocess.run(["php", "artisan", "feed:ensure"], cwd=db.REPO, capture_output=True, text=True, timeout=90)
    except subprocess.TimeoutExpired:
        return False, "timed out"
    tail = " ".join((p.stdout or p.stderr).split())[-160:]
    return p.returncode == 0, tail


def read_answer(text: str, names: list[str]) -> tuple[str, str]:
    """(kind, short result) from market:capture-chains output: ok · closed_by_clock · login · disabled · no_data."""
    if "Capture disabled" in text:
        return "disabled", "capture is switched off"
    if "No live broker session" in text or "Reconnect failed" in text:
        return "login", "no live broker session (reconnect failed)"
    if "No markets open" in text:
        return "closed_by_clock", 'refused: "No markets open" (our clock says closed)'
    ok, bad = [], []
    for line in text.splitlines():
        parts = line.split()
        if len(parts) >= 3 and parts[0] in names:
            (ok if parts[2] == "ok" else bad).append(parts[0])
    if ok:
        return "ok", "captured " + ", ".join(dict.fromkeys(ok)) + (f"; still failing: {', '.join(dict.fromkeys(bad))}" if bad else "")
    if bad:
        return "no_data", "broker answered without a chain for " + ", ".join(dict.fromkeys(bad))
    last = " ".join(text.split())[-120:]
    return "no_data", f"no result ({last or 'no output'})"


def bars_trading(conn, venue: str, now: datetime, cache: dict) -> bool:
    """The market trades now: a 1-minute futures bar of this venue in the last 6 minutes (evidence beside our clock)."""
    ids = cache.get(venue)
    if ids is None or cache.get(venue + ":at", now) < now - timedelta(minutes=30):
        with conn.cursor() as c:
            c.execute("SELECT id FROM instruments WHERE canonical_key LIKE %s", (f"{venue}:%:FUT:%",))
            ids = [r[0] for r in c.fetchall()]
        cache[venue], cache[venue + ":at"] = ids, now
    if not ids:
        return False
    with conn.cursor() as c:
        c.execute("SELECT MAX(ts_utc) FROM instrument_bars WHERE granularity='m1' AND ts_utc >= %s AND instrument_id IN ("
                  + ",".join(str(int(i)) for i in ids) + ")", ((now - timedelta(minutes=6)).strftime("%Y-%m-%d %H:%M:%S"),))
        return c.fetchone()[0] is not None


class ChainGuard:
    def __init__(self, alert, logs: Path, connect=db.connect, plan_loader=chains.load_plan, running=run_is_running,
                 repull=start_repull, board: Board | None = None, relogin=relogin, trading=bars_trading,
                 link=page_link, age=run_age, stop=stop_run, resync=start_resync, diagnose=chains.stale_contracts) -> None:
        self.alert, self.logs, self.connect = alert, logs, connect
        self.plan_loader, self.running, self.repull = plan_loader, running, repull
        self.board = board if board is not None else telegram_board(name="chains")
        self.relogin, self.trading, self.link = relogin, trading, link
        self.age, self.stop = age, stop
        self.resync, self.diagnose = resync, diagnose
        self.healing: dict[tuple[str, str], dict] = {}   # (provider, segment) -> the instrument-list resync running now
        self.healed_at: dict[tuple[str, str], datetime] = {}
        self.diag: dict[str, dict] = {}                   # underlying -> the partial expiry's diagnosis
        self.seen_open: set[tuple[str, str]] = set()   # (run, day): some minute of this run captured today
        self.recent_cause: dict[str, tuple[str, datetime]] = {}  # run -> last real fault seen (kind, when)
        self.attempts: dict[str, dict] = {}            # run -> the repair capture running now
        self.last_kind: dict[str, str] = {}            # run -> what the last repair answered
        self.last_provider: dict[str, str] = {}        # run -> broker of the last repair
        self.worked: dict[str, tuple[str, bool]] = {}  # run -> (broker, force) of the last repair that captured
        self.bar_cache: dict = {}
        self.history: dict[str, list[tuple[datetime, str]]] = {}  # run -> recent repair steps (copied into a new incident)
        self.plan: chains.Plan | None = None
        self.plan_at: datetime | None = None
        self.plan_error: str | None = None
        self.judged: dict[str, datetime] = {}          # underlying -> last minute judged
        self.incident: dict[str, dict] = {}            # underlying -> open incident
        self.partials: dict[str, int] = {}             # underlying -> partial minutes in a row
        self.repulled: set[tuple[str, datetime]] = set()  # (run, minute) re-pulled once
        self.repull_minutes: dict[str, list[datetime]] = {}
        self.silent_runs: set[tuple[str, str]] = set()  # (run, day) already reported silent
        self.started = False
        self.digest: list[str] = []
        self.digest_at: datetime | None = None

    # ---- plan ---------------------------------------------------------------------------------------------------
    def _plan(self, now: datetime) -> chains.Plan | None:
        if self.plan is None or self.plan_at is None or now - self.plan_at >= PLAN_EVERY or self.plan_at.date() != now.date():
            try:
                self.plan, self.plan_error = self.plan_loader(), None
            except Exception as e:  # noqa: BLE001 - keep the last plan; say why once
                if self.plan_error is None:
                    self.alert(f"Feed Guard: cannot read the capture plan ({type(e).__name__}: {e})"[:400])
                self.plan_error = f"{type(e).__name__}: {e}"[:300]
            self.plan_at = now
        return self.plan

    # ---- one tick -----------------------------------------------------------------------------------------------
    def tick(self, now: datetime) -> dict:
        plan = self._plan(now)
        if plan is None or not plan.enabled:
            return self._write(now, {"state": "no plan" if plan is None else "capture switched off", "error": self.plan_error})
        minute = now.replace(second=0, microsecond=0)
        open_items = []
        for it in plan.items:
            mins = chains.session_minutes(plan.runs[it.run], now.date())
            if mins and mins[0] + timedelta(minutes=OPEN_GRACE_MIN) <= minute <= mins[-1] + timedelta(minutes=3):
                open_items.append((it, mins))
        open_runs = {it.run for it, _ in open_items}
        self._collect(plan, now)
        for key in [k for k in self.board.open if k.startswith("chains:") and k[7:] not in open_runs]:
            run = plan.runs.get(key[7:])
            if run is not None and run.holiday:   # not a fault: the exchange does not trade this session today
                self.board.dismiss(key, now, f"exchange holiday today — {run.holiday}"
                                   + ("" if run.closed else f"; this run trades from {run.open} IST"))
            else:
                self.board.close(key, now)   # the session ended with the incident still open: what was lost, cause, guide
            for it in plan.items:
                if f"chains:{it.run}" == key:
                    self.incident.pop(it.name, None)
        if not open_items:
            return self._write(now, {"state": "markets closed"})
        lo = minute - timedelta(minutes=10)  # only the last minutes are ever judged or repeated
        self._unstick(open_runs, minute)
        conn = self.connect()
        try:
            got = chains.captured(conn, lo, minute + timedelta(minutes=1))
            self._repair(plan, open_items, now, minute, got, conn)
        finally:
            conn.close()
        opened, cleared = self._judge(plan, open_items, now, got, lo)
        self._heal(plan, now)
        if not self.started:  # the first look only sets the starting point: never alarm about the past
            self.started = True
            self.incident.clear()
        else:
            self._announce(plan, opened, cleared, now)
        self.board.tick(now)
        return self._write(now, {"state": "watching", "items": {it.name: self._view(it) for it, _ in open_items}})

    # ---- repair -------------------------------------------------------------------------------------------------
    def _collect(self, plan, now: datetime) -> None:
        """Read the answer of each repair capture that ended (or is overdue) and note it on the run's incident."""
        for run, a in list(self.attempts.items()):
            done = a["proc"].poll() is not None
            if not done and (now - a["started"]).total_seconds() < ATTEMPT_TIMEOUT_S:
                continue
            if not done:
                a["proc"].kill()
                kind, text = "stuck", f"no answer in {ATTEMPT_TIMEOUT_S} s (stopped it)"
            else:
                try:
                    out = Path(a["file"]).read_text(encoding="utf-8", errors="ignore")
                except OSError:
                    out = ""
                kind, text = read_answer(out, [i.name for i in plan.items if i.run == run])
            del self.attempts[run]
            self.last_kind[run] = kind
            if kind == "ok":
                self.worked[run] = (a["provider"], a["force"])
            self._note(run, a["minute"], f"{a['label']} → {'✔ ' if kind == 'ok' else ''}{text}", None if kind == "ok" else kind)

    def _unstick(self, open_runs, minute: datetime) -> None:
        """A scheduled capture run alive past its minute holds the next minute and its database locks: stop it, so
        the scheduler's next run (or the guard's repair) captures on time instead of queueing behind it."""
        for run in open_runs:
            if run in self.attempts:
                continue   # the guard's own repair: _collect times it out
            age = self.age(run)
            if age is None or age < STUCK_AFTER_S:
                continue
            pids = self.stop(run)
            if not pids:
                continue
            self.last_kind[run] = "stuck"
            self._note(run, minute, f"capture run stuck for {int(age)} s (it blocks the next minute and holds database "
                       f"locks) → stopped it; the next minute's run starts on time", "stuck")

    def _note(self, run: str, at: datetime, text: str, cause: str | None = None) -> None:
        if cause:
            self.recent_cause[run] = (cause, at)
        h = self.history.setdefault(run, [])
        h.append((at, text))
        self.history[run] = [x for x in h if x[0] >= at - timedelta(minutes=15)]
        inc = self.board.get(f"chains:{run}")
        if inc:
            inc.act(at, text)
            if cause:
                inc.cause = cause

    def _repair(self, plan, open_items, now, minute, got, conn) -> None:
        if not (REPEAT_FROM_S <= now.second <= REPEAT_TO_S):
            return
        runs_missing: dict[str, list[str]] = {}
        for it, mins in open_items:
            if minute in mins and not got.get((it.name, minute)):
                runs_missing.setdefault(it.run, []).append(it.name)
        for run, names in runs_missing.items():
            if (run, minute) in self.repulled or run in self.attempts:
                continue
            inc = self.board.get(f"chains:{run}")
            if self.running(run):
                if inc and inc.cause != "stuck" and self.repulled and any(k[0] == run for k in self.repulled):
                    inc.cause = "stuck"
                continue
            self.repulled.add((run, minute))
            primary, other = plan.runs[run].provider, plan.other_provider(run)
            last = self.last_kind.get(run)
            force = False
            if last == "ok" and run in self.worked:
                provider, force = self.worked[run]   # repeat what captured last minute
            elif last == "closed_by_clock":
                venue = VENUE.get(next((i.segment for i in plan.items if i.run == run), ""), "")
                force = bool(venue) and self.trading(conn, venue, now, self.bar_cache)
                provider = primary
                if not force:
                    self._note(run, minute, f"no {venue or 'market'} bars in the last 6 min either — not forcing a capture")
                    continue
            elif last == "stuck":
                provider = primary   # the broker answered; the run was blocked — capture again on the main broker
            elif last == "login":
                ok, tail = self.relogin()
                self._note(run, minute, f"re-login (feed:ensure) → {'✔ done' if ok else 'FAILED'}: {tail}")
                provider = primary
            elif last is None and (best := self.board.playbook.best("chains", "no_data")):
                # learned: the step that fixed this kind of outage most often goes first
                provider = next((p for p, name in BROKER.items() if f"via {name}" in best and p in (primary, other)), primary)
                if "re-login" in best:
                    ok, tail = self.relogin()
                    self._note(run, minute, f"re-login (feed:ensure; it fixed this before) → {'✔ done' if ok else 'FAILED'}: {tail}")
            elif self.last_provider.get(run) == other or other is None:
                provider = primary
            else:
                provider = other
            proc, out = self.repull(run, provider, force, self.logs)
            label = f"repair capture via {BROKER.get(provider, provider)}" + (" with --force (bars show trading)" if force else "")
            self.attempts[run] = {"proc": proc, "file": str(out), "started": now, "minute": minute, "label": label,
                                  "provider": provider, "force": force}
            self.last_provider[run] = provider
            for n in names:
                self.repull_minutes.setdefault(n, []).append(minute)
        self.repulled = {k for k in self.repulled if k[1] >= minute - timedelta(minutes=10)}

    def _judge(self, plan, open_items, now, got, lo):
        opened, cleared = [], []
        for it, mins in open_items:
            last = self.judged.get(it.name)
            for m in mins:
                if (last is not None and m <= last) or m + timedelta(seconds=JUDGE_AFTER_S) > now:
                    continue
                if m < lo:
                    continue  # outside what was read (start-up, or a long pause): never judged from no data
                rows = got.get((it.name, m), [])
                v = chains.judge(it.expiry_count, [(e, s) for e, s, _ in rows])
                if v == chains.PARTIAL:
                    self.diag.setdefault(it.name, {})["expiries"] = sorted({str(e) for e, s, _ in rows if s != "ok"})
                self.judged[it.name] = last = m
                if v != chains.MISSING:
                    self.seen_open.add((it.run, m.date().isoformat()))
                inc = self.incident.get(it.name)
                if v == chains.COMPLETE:
                    self.partials[it.name] = 0
                    if inc:
                        inc["until"] = m
                        cleared.append((it, self.incident.pop(it.name)))
                    continue
                self.partials[it.name] = self.partials.get(it.name, 0) + 1 if v == chains.PARTIAL else 0
                if inc:
                    inc["missing" if v == chains.MISSING else "partial"].append(m)
                elif v == chains.MISSING or self.partials[it.name] >= PARTIAL_RUN:
                    inc = {"since": m, "missing": [m] if v == chains.MISSING else [], "partial": [] if v == chains.MISSING else [m],
                           "got": len({e for e, s, _ in rows}), "expected": it.expiry_count, "announced": False}
                    self.incident[it.name] = inc
                    opened.append((it, inc))
        return opened, cleared

    def _run_incident(self, plan, run: str, now: datetime, since: datetime, title: str | None = None,
                      names: list[str] | None = None) -> Incident:
        key = f"chains:{run}"
        inc = self.board.get(key)
        names = names or [i.name for i in plan.items if i.run == run]
        seg = next((i.segment for i in plan.items if i.run == run), "")
        prov = plan.runs[run].provider
        if inc is None:
            cause = self.last_kind.get(run)
            if cause in (None, "ok"):
                seen = self.recent_cause.get(run)
                if (self.age(run) or 0) >= 60:
                    cause = "stuck"   # its run is still busy with an earlier minute: not a broker answer
                elif seen and seen[1] >= since - timedelta(minutes=15):
                    cause = seen[0]   # the fault the guard saw and acted on, not a guess
                else:
                    cause = "no_data"
            inc = Incident(key, title or f"{VENUE.get(seg, '')} option chains not captured".strip(),
                           f"{' · '.join(names)} — run {run}, broker {BROKER.get(prov, prov)}", since,
                           cause=cause,
                           kind="chains", link=self.link("admin/capture-status"))
            inc.actions = [x for x in self.history.get(run, []) if x[0] >= since - timedelta(minutes=1)]
            self.board.start(inc, now)
        return inc

    # ---- heal a partial chain (owner 7 Dec 2026) -------------------------------------------------------------------
    def _heal(self, plan, now: datetime) -> None:
        """A chain expiry partial PARTIAL_RUN minutes in a row: find whether the instrument list holds old rows of
        re-issued contracts (the broker no longer quotes them), resync that broker's list (old rows retired, never
        deleted), then the next minutes are judged as usual — the incident ends FIXED by the guard when whole again."""
        for key, h in list(self.healing.items()):
            done = h["proc"].poll() is not None
            if not done and (now - h["started"]).total_seconds() < RESYNC_TIMEOUT_S:
                continue
            if not done:
                h["proc"].kill()
                ok, retired, why = False, None, f"no answer in {RESYNC_TIMEOUT_S} s (stopped it)"
            else:
                try:
                    ok, retired = read_resync(Path(h["file"]).read_text(encoding="utf-8", errors="ignore"))
                except OSError:
                    ok, retired = False, None
                why = "" if ok else "the resync failed (see its output)"
            del self.healing[key]
            self.healed_at[key] = now
            self._note(h["run"], now, f"guard: instrument list resync ({key[1]}) for {h['what']} → "
                       + (f"✔ {retired} old contracts retired; the next capture uses the current ones" if ok else why),
                       None if ok else "stale_contracts")
        for it in plan.items:
            if self.partials.get(it.name, 0) < PARTIAL_RUN or not self.incident.get(it.name):
                continue
            prov = plan.runs[it.run].provider
            key = (prov, it.segment)
            if key in self.healing or (key in self.healed_at and now - self.healed_at[key] < RESYNC_AGAIN_AFTER):
                continue
            d = self.diag.setdefault(it.name, {})
            exps = d.get("expiries") or []
            try:
                conn = self.connect()
                try:
                    found = [(e, self.diagnose(conn, prov, it.segment, it.name, e)) for e in exps]
                finally:
                    conn.close()
            except Exception as e:  # noqa: BLE001 - a diagnosis that cannot run never stops the guard
                found, d["error"] = [], f"{type(e).__name__}: {e}"[:160]
            stale = sum(x["stale_active"] for _, x in found)
            d["found"] = found
            d["what"] = " · ".join(f"{it.name} {_day(e)}" for e in exps) or it.name
            d["text"] = f"{d['what']} partial" + (f": {stale} old contracts" if stale else "")
            if stale:
                self.recent_cause[it.run] = ("stale_contracts", now)
                inc = self.board.get(f"chains:{it.run}")
                if inc:
                    inc.cause = "stale_contracts"
                    inc.title = f"{d['text']} (option chain)"
            started = self.resync(prov, it.segment, self.logs)
            if started is None:
                self._note(it.run, now, f"{d['text']} — no automatic instrument-list resync for {BROKER.get(prov, prov)}")
                self.healed_at[key] = now
                continue
            proc, out = started
            self.healing[key] = {"proc": proc, "file": str(out), "started": now, "run": it.run, "what": d["text"]}
            self._note(it.run, now, f"guard: {d['text']} → resyncing the {BROKER.get(prov, prov)} instrument list ({it.segment})")

    def _announce(self, plan, opened, cleared, now) -> None:
        # a whole run silent from the open: one incident for the run ("a holiday, or a feed fault?")
        for run in {it.run for it, _ in opened}:
            names = [i.name for i in plan.items if i.run == run]
            mins = chains.session_minutes(plan.runs[run], now.date())
            incs = [self.incident.get(n) for n in names]
            day = now.date().isoformat()
            # "nothing since the open" only when truly nothing: a run that captured its first minute and then
            # stalled is an outage, not a holiday (30 Nov 2026: 09:00 captured, 09:01 lost, called "nothing").
            if mins and (run, day) not in self.seen_open and not self._captured_since_open(run, mins[0]) \
                    and all(inc and inc["missing"] and inc["since"] <= mins[0] + timedelta(minutes=OPEN_GRACE_MIN + 1)
                            for inc in incs) and (run, day) not in self.silent_runs:
                self.silent_runs.add((run, day))
                for inc in incs:
                    inc["announced"] = True
                seg = next((i.segment for i in plan.items if i.run == run), "")
                self._run_incident(plan, run, now, mins[0], f"{VENUE.get(seg, '')} option chains: nothing since the open "
                                   f"{hm(mins[0])} IST — a holiday, or a feed fault?".strip())
        # an outage: two or more bad minutes in a row → the run's incident (one message, edited)
        for it in plan.items:
            inc = self.incident.get(it.name)
            if inc and not inc["announced"] and (len(inc["missing"]) >= OUTAGE_MIN or len(inc["partial"]) >= PARTIAL_RUN):
                inc["announced"] = True
                if not inc["missing"]:  # only partial: name the underlying and expiry, never the whole run (7 Dec 2026)
                    d = self.diag.get(it.name) or {}
                    self._run_incident(plan, it.run, now, inc["since"], f"{d.get('text') or it.name + ' partial'} (option chain)",
                                       names=[it.name])
                else:
                    self._run_incident(plan, it.run, now, inc["since"])
        # lost minutes so far, per run, from the underlyings' incidents
        for key, board_inc in self.board.open.items():
            if not key.startswith("chains:"):
                continue
            run = key[7:]
            lost, part = set(board_inc.lost), set(board_inc.partial)
            for it in plan.items:
                inc = self.incident.get(it.name)
                if it.run == run and inc:
                    lost |= set(inc["missing"])
                    part |= set(inc["partial"])
            board_inc.lost = sorted(lost)
            board_inc.partial = sorted(part - lost)
        for it, inc in cleared:
            gone = inc["missing"] + inc["partial"]
            tried = [m for m in self.repull_minutes.get(it.name, []) if inc["since"] <= m <= inc["until"]]
            board_inc = self.board.get(f"chains:{it.run}")
            if inc["announced"] and board_inc:
                board_inc.lost = sorted(set(board_inc.lost) | set(inc["missing"]))
                board_inc.partial = sorted((set(board_inc.partial) | set(inc["partial"])) - set(board_inc.lost))
                board_inc.act(inc["until"], f"{it.name} captured again")
                if not any(self.incident.get(i.name) for i in plan.items if i.run == it.run):
                    self.board.fix(f"chains:{it.run}", now)
            elif not inc["announced"]:
                self.digest.append(f"• {it.name} {', '.join(hm(m) for m in gone)} IST" + (" (repair tried)" if tried else ""))
        if self.digest_at is None:
            self.digest_at = now
        if self.digest and now - self.digest_at >= DIGEST_EVERY:
            self.alert(f"ℹ️ Option chains: single minutes lost in the last {int(DIGEST_EVERY.total_seconds() // 60)} min\n"
                       "(each captured again the next minute; one lost minute cannot be fetched later)\n" + "\n".join(self.digest))
            self.digest = []
        if now - self.digest_at >= DIGEST_EVERY:
            self.digest_at = now

    def _captured_since_open(self, run: str, start: datetime) -> bool:
        """Read from the data, not from what was judged: the open's own minutes fall in the grace period, unjudged."""
        names = {i.name for i in (self.plan.items if self.plan else ()) if i.run == run}
        conn = self.connect()
        try:
            got = chains.captured(conn, start, start + timedelta(minutes=OPEN_GRACE_MIN + 2))
        finally:
            conn.close()
        return any(u in names and rows for (u, _), rows in got.items())

    def _view(self, it) -> dict:
        inc = self.incident.get(it.name)
        return {"last_judged": self.judged[it.name].isoformat() if it.name in self.judged else None,
                "incident": None if not inc else {"since": inc["since"].isoformat(), "missing": len(inc["missing"]),
                                                  "partial": len(inc["partial"])}}

    def _write(self, now: datetime, state: dict) -> dict:
        state = {"checked_utc": now.isoformat(), **state}
        try:
            (self.logs / "chain_health.json").write_text(json.dumps(state, indent=1, default=str), encoding="utf-8")
        except OSError:
            pass
        return state
