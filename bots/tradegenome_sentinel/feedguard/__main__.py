"""Feed Guard from the command line (docs/api-work/17).

    python -m bots.tradegenome_sentinel.feedguard baseline [--days 30]   Z0: per underlying, expected / complete /
                                                                          partial / missing minutes over past days
    python -m bots.tradegenome_sentinel.feedguard plan                   the expected capture, as Laravel gives it
    python -m bots.tradegenome_sentinel.feedguard restart-viewers [all | xau natgas …] [--no-wait]
                                       THE way a deploy restarts chart viewers: the Feed Guard restarts them one at a
                                       time, each only once the previous is live again (never `systemctl restart`
                                       them all at once: 30 Nov 2026, load 10 and "feed late" on every market)
"""
from __future__ import annotations

import sys
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard import chains
from bots.tradegenome_sentinel.store import db


def baseline(days: int) -> None:
    plan = chains.load_plan()
    today = datetime.now(timezone.utc).date()
    totals: dict[str, dict] = {}
    silent_days, worst = [], []
    conn = db.connect()
    try:
        for k in range(days, 0, -1):
            day = today - timedelta(days=k)
            r = chains.day_report(conn, plan, day)
            if r.get("no_session"):
                continue
            if r["no_data_at_all"]:
                silent_days.append(day.isoformat())
                continue
            for name, v in r["items"].items():
                t = totals.setdefault(name, {"days": 0, "expected": 0, "complete": 0, "partial": 0, "missing": 0})
                t["days"] += 1
                for key in ("expected", "complete", "partial", "missing"):
                    t[key] += v[key]
                if v["missing"]:
                    worst.append((v["missing"], day.isoformat(), name))
    finally:
        conn.close()
    print(f"Option-chain completeness, last {days} days (weekdays with data; plan = today's policy)\n")
    print(f"{'underlying':12} {'days':>4} {'expected':>9} {'complete':>9} {'partial':>8} {'missing':>8} {'complete %':>10}")
    for name, t in sorted(totals.items()):
        pct = 100 * t["complete"] / t["expected"] if t["expected"] else 0
        print(f"{name:12} {t['days']:>4} {t['expected']:>9} {t['complete']:>9} {t['partial']:>8} {t['missing']:>8} {pct:>9.1f}%")
    print(f"\nweekdays with NO capture at all (holiday or outage): {', '.join(silent_days) or 'none'}")
    print("worst days (missing minutes): " + ", ".join(f"{d} {n} {m}" for m, d, n in sorted(worst, reverse=True)[:12]))


def restart_viewers(keys: list[str], wait: bool) -> None:
    import json
    import time

    from bots.tradegenome_sentinel.feedguard.viewers import ROLL_TIMEOUT, RestartRequests

    logs = db.REPO / "storage/bot-sentinel/logs"
    queued = RestartRequests(logs / "viewer_restart_request.json").add(keys or ["all"])
    print(f"asked the Feed Guard to restart, one at a time: {', '.join(queued)}")
    if not wait:
        return
    deadline = time.time() + 6 * 2 * ROLL_TIMEOUT.total_seconds()
    seen_busy, last, quiet = False, None, 0
    while time.time() < deadline:
        time.sleep(10)
        try:
            markets = json.loads((logs / "feed_health.json").read_text(encoding="utf-8"))["markets"]
        except (OSError, ValueError, KeyError):
            continue
        busy = {n: m.get("guard") for n, m in markets.items() if m.get("guard") in ("restarting", "queued for restart")}
        pending = (logs / "viewer_restart_request.json").exists()
        line = ", ".join(f"{n}: {g}" for n, g in busy.items()) or "all live"
        if line != last:
            print(time.strftime("%H:%M:%S"), line, flush=True)
            last = line
        seen_busy = seen_busy or bool(busy)
        # the guard took the request and nothing is busy: done, even when a restart came back between two looks
        quiet = quiet + 1 if not busy and not pending else 0
        if (seen_busy and not busy and not pending) or quiet >= 6:  # 60 s: two guard looks
            fixing = [n for n, m in markets.items() if m.get("guard") == "fixing"]
            print("done" + (f" — the guard is still fixing: {', '.join(fixing)} (its Telegram message follows it)" if fixing else
                            ": every viewer is live again"))
            return
    print("still going after the time limit — see storage/bot-sentinel/logs/feed_health.json and the guard's messages")


def main(argv: list[str]) -> None:
    if not argv or argv[0] not in ("baseline", "plan", "restart-viewers"):
        raise SystemExit(__doc__)
    if argv[0] == "restart-viewers":
        restart_viewers([a for a in argv[1:] if not a.startswith("--")], wait="--no-wait" not in argv)
        return
    if argv[0] == "plan":
        p = chains.load_plan()
        for i in p.items:
            r = p.runs[i.run]
            print(f"{i.name:12} run {i.run:7} {r.provider:9} {r.open}–{r.close} {r.tz}  expiries/min {i.expiry_count}")
        return
    days = int(argv[argv.index("--days") + 1]) if "--days" in argv else 30
    baseline(days)


if __name__ == "__main__":
    main(sys.argv[1:])
