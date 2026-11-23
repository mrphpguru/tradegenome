"""The Feed Guard's live loop for option chains (docs/api-work/17 §3.8, Z1): watch, repeat, alert, record.

Called every ~10 s by ops/linux/feed_watch.py (the one feed watcher, R1). For every planned underlying whose run is
open:

  REPEAT  from :40 to :55 of a minute, an underlying with nothing captured yet whose run is no longer running gets
          ONE re-pull through the other broker, in the same minute (an option-chain minute can never be fetched later).
  JUDGE   a minute is judged final 150 s after it starts (slow runs still land). Missing (or three partial minutes in
          a row) opens an incident. Messages, never a flood (owner's phone):
            · an OUTAGE (2+ minutes in a row) → at once: "MISSING now", and later one "OK again" with the summary;
            · a single lost minute that is fine again next minute → one 5-minute summary of all of them;
            · a whole run silent at the open → one 'holiday or feed fault?' message;
            · nothing about the past at start-up (the first look only sets the starting point).
  RECORD  storage/bot-sentinel/logs/chain_health.json (latest state) + feed_alerts.log via the alert function.
"""
from __future__ import annotations

import json
import subprocess
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.store import db

UTC = timezone.utc
JUDGE_AFTER_S = 150
REPEAT_FROM_S, REPEAT_TO_S = 40, 55
PARTIAL_RUN = 3
PLAN_EVERY = timedelta(minutes=30)
OUTAGE_MIN = 2
DIGEST_EVERY = timedelta(minutes=5)
OPEN_GRACE_MIN = 2


def hm(t: datetime) -> str:
    return t.astimezone(timezone(timedelta(hours=5, minutes=30))).strftime("%H:%M")


def run_is_running(run: str) -> bool:
    """A capture process for this run is alive (then a re-pull would only double it)."""
    for p in Path("/proc").iterdir():
        if not p.name.isdigit():
            continue
        try:
            cmd = (p / "cmdline").read_bytes().replace(b"\0", b" ").decode(errors="ignore")
        except OSError:
            continue
        if "market:capture-chains" in cmd and f"--session={run}" in cmd:
            return True
    return False


def start_repull(run: str, provider: str) -> None:
    subprocess.Popen(["php", "artisan", "market:capture-chains", f"--session={run}", f"--provider={provider}"],
                     cwd=db.REPO, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)


class ChainGuard:
    def __init__(self, alert, logs: Path, connect=db.connect, plan_loader=chains.load_plan, running=run_is_running,
                 repull=start_repull) -> None:
        self.alert, self.logs, self.connect = alert, logs, connect
        self.plan_loader, self.running, self.repull = plan_loader, running, repull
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
        if not open_items:
            return self._write(now, {"state": "markets closed"})
        lo = minute - timedelta(minutes=10)  # only the last minutes are ever judged or repeated
        conn = self.connect()
        try:
            got = chains.captured(conn, lo, minute + timedelta(minutes=1))
        finally:
            conn.close()
        self._repeat(plan, open_items, now, minute, got)
        opened, cleared = self._judge(plan, open_items, now, got, lo)
        if not self.started:  # the first look only sets the starting point: never alarm about the past
            self.started = True
            self.incident.clear()
        else:
            self._announce(plan, opened, cleared, now)
        return self._write(now, {"state": "watching", "items": {it.name: self._view(it) for it, _ in open_items}})

    def _repeat(self, plan, open_items, now, minute, got) -> None:
        sec = now.second
        if not (REPEAT_FROM_S <= sec <= REPEAT_TO_S):
            return
        runs_missing: dict[str, list[str]] = {}
        for it, mins in open_items:
            if minute in mins and not got.get((it.name, minute)):
                runs_missing.setdefault(it.run, []).append(it.name)
        for run, names in runs_missing.items():
            other = plan.other_provider(run)
            if other is None or (run, minute) in self.repulled or self.running(run):
                continue
            self.repulled.add((run, minute))
            self.repull(run, other)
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
                self.judged[it.name] = last = m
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

    def _announce(self, plan, opened, cleared, now) -> None:
        lines = []
        # a whole run silent from the open: one message for the run, its incidents count as announced
        for run in {it.run for it, _ in opened}:
            names = [i.name for i in plan.items if i.run == run]
            mins = chains.session_minutes(plan.runs[run], now.date())
            incs = [self.incident.get(n) for n in names]
            day = now.date().isoformat()
            if mins and all(inc and inc["missing"] and inc["since"] <= mins[0] + timedelta(minutes=OPEN_GRACE_MIN + 1)
                            for inc in incs) and (run, day) not in self.silent_runs:
                self.silent_runs.add((run, day))
                for inc in incs:
                    inc["announced"] = True
                lines.append(f"{run} ({', '.join(names)}): nothing captured since the open {hm(mins[0])} IST — "
                             f"a holiday, or a {plan.runs[run].provider} feed fault?")
        # an outage: two or more bad minutes in a row, still open → at once
        for it in plan.items:
            inc = self.incident.get(it.name)
            if inc and not inc["announced"] and (len(inc["missing"]) >= OUTAGE_MIN or len(inc["partial"]) >= PARTIAL_RUN):
                inc["announced"] = True
                what = (f"no capture since {hm(inc['since'])} IST" if inc["missing"] else
                        f"partial ({inc['got']}/{inc['expected']} expiries) since {hm(inc['since'])} IST")
                lines.append(f"{it.name}: {what} ({plan.runs[it.run].provider}, run {it.run})")
        if lines:
            self.alert("Option chains MISSING now — " + " · ".join(lines))
        for it, inc in cleared:
            gone = inc["missing"] + inc["partial"]
            tried = [m for m in self.repull_minutes.get(it.name, []) if inc["since"] <= m <= inc["until"]]
            if inc["announced"]:
                self.alert(f"Option chains OK again: {it.name} from {hm(inc['until'])} IST — missed {len(inc['missing'])} min, "
                           f"partial {len(inc['partial'])} min ({hm(gone[0]) if gone else ''}–{hm(gone[-1]) if gone else ''}); "
                           f"re-pulls through the other broker: {len(tried)}")
            else:
                self.digest.append(f"{it.name} {', '.join(hm(m) for m in gone)}" + (" (re-pulled)" if tried else ""))
        if self.digest_at is None:
            self.digest_at = now
        if self.digest and now - self.digest_at >= DIGEST_EVERY:
            self.alert(f"Option chains: single minutes lost in the last {int(DIGEST_EVERY.total_seconds() // 60)} min "
                       f"(each fine again the next minute) — " + " · ".join(self.digest))
            self.digest = []
        if now - self.digest_at >= DIGEST_EVERY:
            self.digest_at = now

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
