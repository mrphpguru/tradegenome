"""Feed and MySQL watch for the T40 (doc 71) and the Feed Guard's loop (docs/api-work/17). Every 30 s the chart pages,
their CoinDCX feed and MySQL are checked and REPAIRED by feedguard/viewers.py (restart a stuck viewer, the shared feed,
start MySQL), each problem one Telegram message followed until fixed (owner 24 Nov 2026); every 10 s the option-chain,
bars, pages, budget and morning checks run. feed_health.json holds the latest look; supervisor.log / feed_alerts.log
the history. The T40 (Ubuntu) is the live machine.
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
from bots.tradegenome_sentinel import markets as registry  # noqa: E402

LOGS = REPO / "storage/bot-sentinel/logs"
STALE_MINUTES = 5
QUIET_GRACE_MINUTES = 2
BUILD_ALERT_MINUTES = 5
DB_ALERT_MINUTES = 3
FEEDS = {m.port: (m.watch_name, m.key) for m in registry.viewers()}  # config/markets.json: markets with a viewer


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
    from bots.tradegenome_sentinel.feedguard.dataset import DatasetKeeper
    dataset_keeper = DatasetKeeper(alert)
    morning = MorningChecks(alert, lambda m: log(m))
    guard_errors: dict[str, str] = {}
    tick = 0
    state = {p: {"build_bad_since": None, "build_alerted": False} for p in FEEDS}
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.feedguard.incident import telegram_board
    from bots.tradegenome_sentinel.feedguard.viewers import RestartRequests, ViewerWatch, unit_age

    def viewer_link(port):
        try:
            return appmap.app_url(port, "?mode=live") or appmap.local_url(port, "/?mode=live")
        except Exception:  # noqa: BLE001
            return None
    viewers = ViewerWatch(telegram_board(lambda m: log(m, "feed_alerts.log"), "viewers"), FEEDS, status, db_up, link=viewer_link,
                          started_age=unit_age, requests=RestartRequests(LOGS / "viewer_restart_request.json").take,
                          note=lambda m: log(m))
    from bots.tradegenome_sentinel.alerts import notify
    from bots.tradegenome_sentinel.feedguard.keys import KeyWatch

    def remind(inc, text):  # a NEW message (an edit never rings), quoting the incident
        notify.telegram_post(text, reply_to=inc.msg_id, bot=inc.bot)
    from bots.tradegenome_sentinel.feedguard.keys import HEALTH as KEYS_HEALTH
    from bots.tradegenome_sentinel.feedguard.keys import account_status
    keys = KeyWatch(telegram_board(lambda m: log(m, "feed_alerts.log"), "keys"), remind=remind, health_path=KEYS_HEALTH,
                    account=account_status)
    from bots.tradegenome_sentinel.auto import offers as auto_offers
    from bots.tradegenome_sentinel.feedguard.readiness import busiest
    from bots.tradegenome_sentinel.feedguard.speed import SpeedWatch, offers_busy
    speed = SpeedWatch(telegram_board(lambda m: log(m, "feed_alerts.log"), "speed"), FEEDS,
                       RestartRequests(LOGS / "viewer_restart_request.json").add,
                       busy=lambda: offers_busy(auto_offers.OFFERS), rolling=lambda: bool(viewers.rolling or viewers.queue),
                       busiest=busiest, note=lambda m: log(m), path=LOGS / "speed_health.json")
    from bots.tradegenome_sentinel.feedguard.public_site import PublicSiteWatch
    public_site = PublicSiteWatch(telegram_board(lambda m: log(m, "feed_alerts.log"), "public_site"), note=lambda m: log(m))
    import threading
    from bots.tradegenome_sentinel.feedguard.readiness import Readiness
    readiness = Readiness(telegram_board(lambda m: log(m, "feed_alerts.log"), "readiness"))
    ready_thread: list = [None]

    def readiness_tick(t):
        # its own thread: broker logins can take a minute and must never hold up the option-chain checks
        if ready_thread[0] is None or not ready_thread[0].is_alive():
            ready_thread[0] = threading.Thread(target=lambda: guarded("pre-open readiness", lambda: readiness.tick(t), guard_errors),
                                               daemon=True)
            ready_thread[0].start()
    ecc_seen = ecc_counts()  # the T40 BIOS warned about memory errors (doc 71): any new ECC error alerts at once
    log(f"feed watch up (linux); ECC errors since boot (corrected, uncorrected): {ecc_seen}")
    while True:
        t = now()
        guarded("option-chain", lambda: chain_guard.tick(t), guard_errors)
        guarded("morning / nightly", lambda: morning.tick(t), guard_errors)
        guarded("backtest dataset", lambda: dataset_keeper.tick(t), guard_errors)
        readiness_tick(t)
        guarded("stored bars", lambda: store_watch.tick(t), guard_errors)
        guarded("market-data pages", lambda: pages.tick(t), guard_errors)
        guarded("request budget", lambda: usage.tick(t, chain_guard.plan.doc if chain_guard.plan else None), guard_errors)
        tick += 1
        if tick % 3 != 1:  # the chart and MySQL checks below keep their 30 s rhythm; the guard looks every 10 s
            time.sleep(10)
            continue
        guarded("chart pages", lambda: viewers.tick(t), guard_errors)
        guarded("CoinDCX keys", lambda: keys.tick(t), guard_errors)
        guarded("speed and memory", lambda: speed.tick(t), guard_errors)
        guarded("public site", lambda: public_site.tick(t), guard_errors)  # every 5 min inside (doc 111 §10.8)
        ecc = ecc_counts()
        if ecc and ecc_seen and ecc != ecc_seen:
            alert(f"MEMORY ERROR on the T40: ECC counted {ecc[0] - ecc_seen[0]} corrected and {ecc[1] - ecc_seen[1]} "
                  f"uncorrected new error(s) (total since boot {ecc[0]}/{ecc[1]}). See doc 71; a stick may need replacing.")
            ecc_seen = ecc
        health = {}
        for port, (name, key) in FEEDS.items():
            f, s = state[port], viewers.health.get(name)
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
            health[name] = {"port": port, "state": s.get("state") if s else "NO ANSWER",
                            "session_open": bool(s and s.get("session_open")),
                            "latest_completed_close": s.get("latest_completed_close") if s else None,
                            "build": b.get("state") if b else None, "build_reason": b.get("reason") if b else None,
                            "guard": viewers.guard_state.get(name)}
        (LOGS / "feed_health.json").write_text(json.dumps({"checked_utc": t.isoformat(), "stale_after_minutes": STALE_MINUTES,
                                                           "markets": health, "ecc_errors_since_boot": ecc}, indent=2), encoding="utf-8")
        time.sleep(10)


if __name__ == "__main__":
    main()
