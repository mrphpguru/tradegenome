"""The auto job (supervisor job "auto", 99_AUTO_TRADE_EXECUTION.md). Build step 1: DRY only — it reads the panel's
settings and the strategies' ready signals, runs every gate, sizes the trade, builds the exact order and logs it.
It never sends anything to CoinDCX.

  python -m bots.tradegenome_sentinel.auto          run (every 5 s)
  python -m bots.tradegenome_sentinel.auto show [N] the last N decisions in plain lines, and whether the log is whole
  python -m bots.tradegenome_sentinel.auto stop     STOP at once (the STOP file; also Telegram /stop)
  python -m bots.tradegenome_sentinel.auto start    remove the STOP file: only here, on the machine
"""
from __future__ import annotations

import sys
import time
from datetime import UTC, datetime

EVERY_S = 5


def log(*a) -> None:
    print(datetime.now(UTC).isoformat(timespec="seconds"), *a, flush=True)


def show(n: int = 20) -> int:
    from bots.tradegenome_sentinel.auto import log as alog
    rows = alog.read()
    bad = alog.check(rows)
    from bots.tradegenome_sentinel.auto import kill
    stop = kill.stopped()
    print(f"STOPPED by {stop.get('by')} at {stop.get('at')}" if stop else "not stopped")
    print(f"{len(rows)} lines · chain {'whole' if bad is None else f'BROKEN at line {bad + 1}'}")
    for r in rows[-n:]:
        o = r.get("order") or {}
        q = (o.get("order") or {}).get("total_quantity")
        print(f"{r['at'][:16]} {r['strategy']} {r['market']} {r['wallet']} {r['signal']['side']} → {r['outcome']}"
              f"{f' qty {q}' if q else ''} · {r['why']}" + (f" · not wired: {len(r['not_wired'])}" if r.get("not_wired") else ""))
    return 0 if bad is None else 1


def main() -> int:
    from bots.tradegenome_sentinel.auto import kill
    if sys.argv[1:2] == ["stop"]:
        rec = kill.stop("machine", " ".join(sys.argv[2:]))
        print(f"STOPPED (by {rec['by']} at {rec['at']}). Remove only here: python -m bots.tradegenome_sentinel.auto start")
        return 0
    if sys.argv[1:2] == ["start"]:
        print("STOP file removed: the panel's settings apply again." if kill.start() else "There was no STOP file.")
        return 0
    if sys.argv[1:2] == ["show"]:
        return show(int(sys.argv[2]) if len(sys.argv) > 2 else 20)
    from bots.tradegenome_sentinel.auto.log import Log
    from bots.tradegenome_sentinel.auto.run import Runner, Sources
    from bots.tradegenome_sentinel.auto.settings import Settings
    from bots.tradegenome_sentinel.strategies import tracker
    from bots.tradegenome_sentinel.account import client
    from bots.tradegenome_sentinel.auto import orders as entry
    from bots.tradegenome_sentinel.auto.execute import Executor, arm_rule_trail
    from bots.tradegenome_sentinel.protect import orders as protect_orders
    src, settings = Sources(), Settings()
    ex = {"positions": lambda pair: client.positions([pair]), "orders": client.orders, "send": entry.send_entry,
          "cancel": entry.cancel_entry, "stop": protect_orders.place_stop, "target": protect_orders.place_target,
          "exit": protect_orders.exit_position, "trail": arm_rule_trail}
    from bots.tradegenome_sentinel.auto.lease import Lease
    lease = Lease()
    runner = Runner(settings, Log(), src, tracker.registry(), executor=Executor(settings, ex, src.facts, lease=lease.held), lease=lease)
    runner.start_card_worker()  # Telegram card updates never block a decision or a ▶ Place (owner 3 Dec 2026)
    log(f"auto: this machine is {lease.host}; it sends only while it holds the lease (php artisan auto-trade:lease {lease.host})")
    log("auto: decisions logged; the ONLY sends are a ▶ Place you approved with your PIN (One-click, owner 30 Nov)")
    last = None
    while True:
        try:
            for r in runner.step(int(time.time() * 1000)):
                log(r["strategy"], r["market"], r["wallet"], r["outcome"], r["why"])
            if runner.status != last:
                last = dict(runner.status)
                log("status:", last)
        except Exception as e:  # noqa: BLE001 - one bad pass must not stop the next; nothing is sent in any case
            log("pass failed:", type(e).__name__, str(e)[:200])
        time.sleep(EVERY_S)


if __name__ == "__main__":
    sys.exit(main())
