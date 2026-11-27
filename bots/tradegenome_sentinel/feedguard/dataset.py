"""The Feed Guard keeps the backtest dataset by itself, every night (doc 18 · three sources, one truth; owner 27 Nov 2026:
"who will take care of all this on a regular basis — the Feed Guard must take care by itself").

From 00:20 IST, for the previous weekday, in its own thread (a run takes minutes):
  1. market:dataset settle     each broker's own final 1-minute bars of the day, side by side
  2. market:dataset reconcile  completeness + identical values per broker per series (and vs the exchange bhavcopy)
  3. market:dataset trim       spare copies past the retention where the primary has the same minute
  4. market:dataset status     → ONE short ops message: coverage, what was short, which brokers are proven the same
A failed step is retried every 30 min until 07:00; still failing → the message says which step and its error.
"""
from __future__ import annotations

import json
import subprocess
import threading
from datetime import datetime, time, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.store import db

IST = timezone(timedelta(hours=5, minutes=30))
START, END = time(0, 20), time(7, 0)
RETRY = timedelta(minutes=30)
STATE = db.REPO / "storage/bot-sentinel/logs/dataset_keeper.json"
STEPS = ("settle", "reconcile", "trim", "status")


def artisan(args: list[str], timeout: int = 3600) -> tuple[bool, str]:
    """php artisan in the live checkout; the WHOLE output (the status step's JSON line must arrive intact)."""
    try:
        p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return False, "timed out"
    return (True, p.stdout.strip()) if p.returncode == 0 else (False, " ".join((p.stderr or p.stdout).split())[-300:])


def pct(a: int, b: int) -> str:
    return "—" if not b else f"{100 * a / b:.1f}%".replace(".0%", "%")


def summary(day: str, s: dict, failed: dict[str, str]) -> str:
    lines = [f"📚 Backtest data {day}"]
    for kind in ("chains", "quotes", "bars"):
        t = (s.get("totals") or {}).get(kind)
        if t:
            lines.append(f"{kind}: {pct(t.get('primary', 0), t.get('expected', 0))} from the main broker")
    short = s.get("short") or []
    if short:
        worst = sorted(short, key=lambda r: r["have"] - r["expected"])[:3]
        lines.append("short: " + "; ".join(
            f"{r['scope']} {r['have']}/{r['expected']} ({', '.join(f'{p} {n}' for p, n in (r.get('others') or {}).items()) or 'no spare'})"
            for r in worst) + (f" +{len(short) - 3} more" if len(short) > 3 else ""))
    proven = [e for e in (s.get("equivalence") or []) if e.get("proven")]
    if proven:
        lines.append("proven same as main: " + ", ".join(f"{e['provider']} {e['type']} {e['market']}" for e in proven))
    for step, err in failed.items():
        lines.append(f"🔴 {step} failed: {err[:160]}")
    return "\n".join(lines)


class DatasetKeeper:
    def __init__(self, alert, run=artisan, state: Path = STATE) -> None:
        self.alert, self.run, self.state = alert, run, state
        self.thread: threading.Thread | None = None
        self.last_try: datetime | None = None

    def _done(self) -> dict:
        try:
            return json.loads(self.state.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return {}

    def due_day(self, t: datetime) -> str | None:
        ist = t.astimezone(IST)
        if not START <= ist.time() < END:
            return None
        day = ist.date() - timedelta(days=1)
        if day.weekday() >= 5:
            return None
        d = day.isoformat()
        return None if self._done().get("day") == d else d

    def tick(self, t: datetime) -> None:
        day = self.due_day(t)
        if day is None or (self.thread and self.thread.is_alive()):
            return
        if self.last_try and t - self.last_try < RETRY:
            return
        self.last_try = t
        self.thread = threading.Thread(target=self.run_day, args=(day, t), daemon=True)
        self.thread.start()

    def run_day(self, day: str, t: datetime) -> bool:
        failed: dict[str, str] = {}
        status: dict = {}
        for step in STEPS:
            ok, out = self.run(["market:dataset", step, f"--date={day}"], 3600)
            if not ok:
                failed[step] = out
                if step != "trim":
                    break   # the next steps need this one; trim can wait for tomorrow
                continue
            if step == "status":
                try:
                    status = json.loads(out.strip().splitlines()[-1])
                except (ValueError, IndexError):
                    failed[step] = f"unreadable: {out[:120]}"
        last_chance = (t.astimezone(IST) + RETRY).time() >= END
        if failed and not last_chance and "status" not in status:
            return False   # retried in 30 min, quietly
        self.alert(summary(day, status, failed))
        self.state.parent.mkdir(parents=True, exist_ok=True)
        self.state.write_text(json.dumps({"day": day, "failed": failed, "at": t.isoformat()}), encoding="utf-8")
        return not failed
