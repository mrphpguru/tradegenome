"""Linux launcher for one Sentinel job (doc 71). systemd runs `sentinel_job.py <name>` once per job and restarts it when it
exits. The installed job list is ops/linux/install.sh (viewers from the market registry, config/markets.json).

Jobs that talk to Telegram or CoinDCX (LIVE_JOBS) refuse to start while the other machine is live (live_guard.py):
one Telegram reader, one trail writer, one recorder.
"""
from __future__ import annotations

import os
import runpy
import sys
import time
from pathlib import Path

REPO = Path(__file__).resolve().parents[4]
sys.path.insert(0, str(REPO))
os.chdir(REPO)

def viewer_port(market: str) -> int:
    """Each market viewer's port: the alerts store, as the app map serves it (config/app_map.json)."""
    from bots.tradegenome_sentinel import appmap
    return next(s["port"] for s in appmap.services() if s["id"] == market)
MODULES = {
    "alerts": ["alerts"],
    "decisions": ["decisions"],
    "account": ["account", "sync", "--loop"],
    "news": ["news", "run"],
    "news-book": ["news", "book"],  # the order book around each release (doc 107 §4), read-only public data
    "spread-book": ["data.spread_book"],  # cost-1: CoinDCX's top of book every minute, for the backtests' spreads, read-only public data
    "trail": ["trail", "run"],
    "feed-coindcx": ["live.feed_worker"],  # api-work 14 P2: the venue feed, out of the viewers
    "lens": ["lens"],  # TradeGenome Lens (doc 97): its own Telegram bot, answers when asked, read-only
    "strategy-stats": ["strategies.stats_job"],  # doc 110 §4: the Strategies numbers, only when a trade changes
    "chart-lines": ["marks.lines_job"],  # the charts' trend lines (Mark Library), worked out on candle close, nice 10
    "public-lab": ["publiclab", "run"],  # doc 111: the public site's files (education only, SEBI lag), never served by the T40
    "builder": ["publiclab.builder"],  # SB-3 §4f: the builder's chart examples + video drafts (Redis builder:jobs), nice 10
    "stories": ["alerts.stories"],  # doc 116 item 116-2: the Story of every paper trade, made by Sentinel (not by the builder), nice 10
    "auto": ["auto"],  # auto trade (doc 99): build step 1 DRY only, logs the order it would send, sends nothing
    "leg-watch": ["alerts.legwatch"],  # doc 115 §2: open paper legs on live prices every second (Fyers socket); reads and records, sends nothing
    "legs": ["auto.legs_run"],  # doc 115: NSE and MCX trades with several legs: dry run for every rule on paper, One-click after the PIN
}
LIVE_JOBS = {"alerts", "decisions", "account", "trail", "lens", "auto", "legs", "leg-watch"}


def viewer_argv(market: str) -> list[str]:
    args = ["lq-0.5", "--port", str(viewer_port(market))]
    return args if market == "xau" else args + ["--instrument", market]


def main(name: str) -> None:
    if name in LIVE_JOBS:
        sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
        from live_guard import other_live
        peer = other_live()
        if peer:
            print(f"{name}: not started, {peer} is live (doc 71: one live machine only)", flush=True)
            time.sleep(300)  # systemd restarts it; check again in 5 min
            raise SystemExit(3)
    if name.startswith("viewer-"):
        from bots.tradegenome_sentinel.live import compute_worker
        from bots.tradegenome_sentinel.viewer import server
        market = name.removeprefix("viewer-")
        # doc 96 §7 step 2: a market switched to its worker gets a thin page here (no history, no build)
        server.main(viewer_argv(market) + (["--role", "page"] if compute_worker.switched(market) else []))
    elif name.startswith("compute-"):  # doc 96 W1 shadow / §7 step 2 worker (live/compute_markets.json)
        from bots.tradegenome_sentinel.live import compute_worker
        market = name.removeprefix("compute-")
        compute_worker.run(market, viewer_argv(market))
    elif name in MODULES:
        sys.argv = MODULES[name]
        runpy.run_module(f"bots.tradegenome_sentinel.{MODULES[name][0]}", run_name="__main__")
    elif name == "home":
        from bots.tradegenome_sentinel.home import server
        server.main([])
    elif name == "library":
        sys.argv = ["server.py"]  # its port: config/app_map.json
        runpy.run_path(str(REPO / "bots/tradegenome_sentinel/library/server.py"), run_name="__main__")
    else:
        raise SystemExit(f"unknown job {name!r}")


if __name__ == "__main__":
    main(sys.argv[1])
