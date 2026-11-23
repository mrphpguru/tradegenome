"""Feed and MySQL watch for the T40 (doc 71): the Linux port of Check-Feeds / Check-Db in start_sentinel.ps1. Every 30 s
it asks each viewer for /api/live/status. A market whose newest completed minute is more than STALE_MINUTES old
during its session, or whose viewer has not answered for that long, is STALE. Each change of state sends one alert
(alerts notify: Telegram on the primary machine) and is logged to supervisor.log and feed_alerts.log;
feed_health.json holds the latest check. The rules and thresholds match the Windows script; keep the two in step.
"""
from __future__ import annotations

import json
import socket
import subprocess
import sys
import time
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

REPO = Path(__file__).resolve().parents[4]
sys.path.insert(0, str(REPO))
LOGS = REPO / "storage/bot-sentinel/logs"
STALE_MINUTES = 5
QUIET_GRACE_MINUTES = 2
BUILD_ALERT_MINUTES = 5
DB_ALERT_MINUTES = 3
FEEDS = {8766: ("gold", "xau"), 8768: ("natural gas", "natgas"), 8772: ("silver", "xag"),
         8774: ("crude", "cl"), 8776: ("bitcoin", "btc"), 8778: ("ether", "eth")}


def now() -> datetime:
    return datetime.now(timezone.utc)


def log(msg: str, *files: str) -> None:
    LOGS.mkdir(parents=True, exist_ok=True)
    line = f"{now():%Y-%m-%d %H:%M:%SZ} {msg}\n"
    for name in ("supervisor.log", *files):
        with open(LOGS / name, "a", encoding="utf-8") as f:
            f.write(line)


def alert(msg: str, market: str = "system") -> None:
    log(msg, "feed_alerts.log")
    code = ("import sys, runpy; sys.path.insert(0, sys.argv[1]); sys.argv=['alerts', 'notify', sys.argv[2], "
            "'TradeGenome - health', sys.argv[3]]; runpy.run_module('bots.tradegenome_sentinel.alerts', run_name='__main__')")
    subprocess.run([sys.executable, "-I", "-c", code, str(REPO), market, msg], capture_output=True, timeout=60)


def db_up() -> bool:
    try:
        with socket.create_connection(("127.0.0.1", 3306), timeout=2):
            return True
    except OSError:
        return False


def ecc_counts() -> tuple[int, int] | None:
    """Corrected and uncorrected memory errors counted by the ECC driver (EDAC) since boot; None where there is none."""
    mcs = list(Path("/sys/devices/system/edac/mc").glob("mc*"))
    if not mcs:
        return None
    try:
        return (sum(int((m / "ce_count").read_text()) for m in mcs), sum(int((m / "ue_count").read_text()) for m in mcs))
    except (OSError, ValueError):
        return None


def status(port: int) -> dict | None:
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/api/live/status", timeout=10) as r:
            return json.loads(r.read())
    except Exception:
        return None


def minutes(a: datetime, b: datetime) -> float:
    return (a - b).total_seconds() / 60


def guarded(name: str, fn, errors: dict) -> None:
    """The Feed Guard's checks (docs/api-work/17): a fault in one is reported once and never stops this watcher."""
    try:
        fn()
        if errors.pop(name, None):
            alert(f"Feed Guard {name} check running again")
    except Exception as e:  # noqa: BLE001
        msg = f"{type(e).__name__}: {e}"[:300]
        if errors.get(name) != msg:
            alert(f"Feed Guard {name} check failed: {msg}")
        errors[name] = msg


def main() -> None:
    from bots.tradegenome_sentinel.feedguard.guard import ChainGuard
    from bots.tradegenome_sentinel.feedguard.morning import MorningChecks
    from bots.tradegenome_sentinel.feedguard.usage import UsageWatch
    usage = UsageWatch(alert, LOGS)
    from bots.tradegenome_sentinel.feedguard.store import StoreWatch
    store_watch = StoreWatch(alert)
    from bots.tradegenome_sentinel.feedguard.pages import PagesWatch
    pages = PagesWatch(alert)
    chain_guard = ChainGuard(alert, LOGS)
    morning = MorningChecks(alert, lambda m: log(m))
    guard_errors: dict[str, str] = {}
    tick = 0
    state = {p: {"stale": False, "session": True, "last_answer": now(), "quiet_since": None,
                 "build_bad_since": None, "build_alerted": False} for p in FEEDS}
    db_down_since, db_alerted = None, False
    ecc_seen = ecc_counts()  # the T40 BIOS warned about memory errors (doc 71): any new ECC error alerts at once
    log(f"feed watch up (linux); ECC errors since boot (corrected, uncorrected): {ecc_seen}")
    while True:
        t = now()
        guarded("option-chain", lambda: chain_guard.tick(t), guard_errors)
        guarded("morning / nightly", lambda: morning.tick(t), guard_errors)
        guarded("stored bars", lambda: store_watch.tick(t), guard_errors)
        guarded("market-data pages", lambda: pages.tick(t), guard_errors)
        guarded("request budget", lambda: usage.tick(t, chain_guard.plan.doc if chain_guard.plan else None), guard_errors)
        tick += 1
        if tick % 3 != 1:  # the chart and MySQL checks below keep their 30 s rhythm; the guard looks every 10 s
            time.sleep(10)
            continue
        if db_up():
            if db_alerted:
                alert("MySQL is running again")
            db_down_since, db_alerted = None, False
        else:
            db_down_since = db_down_since or t
            if not db_alerted and minutes(t, db_down_since) >= DB_ALERT_MINUTES:
                alert(f"MySQL NOT RUNNING for {DB_ALERT_MINUTES} min: check `systemctl status mysql` on the T40.")
                db_alerted = True
        ecc = ecc_counts()
        if ecc and ecc_seen and ecc != ecc_seen:
            alert(f"MEMORY ERROR on the T40: ECC counted {ecc[0] - ecc_seen[0]} corrected and {ecc[1] - ecc_seen[1]} "
                  f"uncorrected new error(s) (total since boot {ecc[0]}/{ecc[1]}). See doc 71; a stick may need replacing.")
            ecc_seen = ecc
        health = {}
        for port, (name, key) in FEEDS.items():
            f, s = state[port], status(port)
            age = why = None
            if s and s.get("latest_completed_close"):
                f["last_answer"] = t
                f["session"] = bool(s.get("session_open"))
                age = minutes(t, datetime.fromisoformat(s["latest_completed_close"].replace("Z", "+00:00")))
                if not s.get("feed_fresh"):
                    why = f"feed not fresh ({s.get('last_error')})"
                elif age > STALE_MINUTES:
                    why = f"newest minute {int(age)} min old"
                quiet = not s.get("feed_fresh") and not s.get("last_error")
            else:
                quiet = False
                down = minutes(t, f["last_answer"])
                if down > STALE_MINUTES:
                    why = f"viewer :{port} not answering for {int(down)} min"
            if quiet:
                f["quiet_since"] = f["quiet_since"] or t
                hold = not f["stale"] and minutes(t, f["quiet_since"]) < QUIET_GRACE_MINUTES
            else:
                f["quiet_since"], hold = None, False
            stale = bool(f["session"] and why and not hold)
            if stale and not f["stale"]:
                alert(f"{name} FEED STALE: {why}", key)
            if not stale and f["stale"]:
                alert(f"{name} feed OK again", key)
            f["stale"] = stale
            b = (s or {}).get("build_health")
            if b:
                bad = b.get("state") not in ("ok", "loading")
                f["build_bad_since"] = (f["build_bad_since"] or t) if bad else None
                if bad and not f["build_alerted"] and minutes(t, f["build_bad_since"]) >= BUILD_ALERT_MINUTES:
                    alert(f"{name} LIVE HISTORY {str(b.get('state')).upper()}: {b.get('reason')} - the viewer is repairing it "
                          f"(repairs {b.get('repairs')}); log: storage/bot-sentinel/logs/live_build.log", key)
                    f["build_alerted"] = True
                if not bad and b.get("state") == "ok" and f["build_alerted"]:
                    alert(f"{name} live history OK again ({b.get('reason')})", key)
                    f["build_alerted"] = False
            health[name] = {"port": port, "state": s.get("state") if s else "NO ANSWER", "session_open": f["session"],
                            "latest_completed_close": s.get("latest_completed_close") if s else None,
                            "age_minutes": round(age, 1) if age is not None else None, "stale": stale, "reason": why,
                            "build": b.get("state") if b else None, "build_reason": b.get("reason") if b else None}
        (LOGS / "feed_health.json").write_text(json.dumps({"checked_utc": t.isoformat(), "stale_after_minutes": STALE_MINUTES,
                                                           "markets": health, "ecc_errors_since_boot": ecc}, indent=2), encoding="utf-8")
        time.sleep(10)


if __name__ == "__main__":
    main()
