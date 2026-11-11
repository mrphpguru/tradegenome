"""Linux launcher for one Sentinel job (doc 71). systemd runs `sentinel_job.py <name>` once per job and restarts it when it
exits, which replaces the 30 s "start what is missing" loop of start_sentinel.ps1 on Windows. The job list mirrors
start_sentinel.ps1; keep the two in step.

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

VIEWERS = {"xau": 8766, "natgas": 8768, "xag": 8772, "cl": 8774, "btc": 8776, "eth": 8778}
MODULES = {
    "alerts": ["alerts"],
    "decisions": ["decisions"],
    "account": ["account", "sync", "--loop"],
    "news": ["news", "run"],
    "trail": ["trail", "run"],
}
LIVE_JOBS = {"alerts", "decisions", "account", "trail"}


def viewer_argv(market: str) -> list[str]:
    args = ["lq-0.5", "--port", str(VIEWERS[market])]
    return args if market == "xau" else args + ["--instrument", market]


def _answers(url: str) -> bool:
    import urllib.request
    try:
        with urllib.request.urlopen(f"{url}/api/meta", timeout=5) as r:
            return r.status == 200
    except Exception:
        return False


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
        from bots.tradegenome_sentinel.viewer import server
        server.main(viewer_argv(name.removeprefix("viewer-")))
    elif name in MODULES:
        sys.argv = MODULES[name]
        runpy.run_module(f"bots.tradegenome_sentinel.{MODULES[name][0]}", run_name="__main__")
    elif name.startswith("tracker-"):
        market = name.removeprefix("tracker-")
        url = f"http://127.0.0.1:{VIEWERS[market]}"
        while not _answers(url):  # a tracker starts only once its viewer answers (as on Windows)
            time.sleep(30)
        args = ["node", "bots/tradegenome_sentinel/research/stagea_forward.mjs", url, "60"]
        if market != "xau":
            args.append(f"storage/bot-sentinel/instruments/{market}/stagea_forward")
        os.environ.setdefault("CHROME", "/usr/bin/google-chrome")
        os.execvp("node", args)
    elif name == "home":
        from bots.tradegenome_sentinel.home import server
        server.main([])
    elif name == "library":
        sys.argv = ["server.py", "--port", "8795"]
        runpy.run_path(str(REPO / "bots/tradegenome_sentinel/library/server.py"), run_name="__main__")
    else:
        raise SystemExit(f"unknown job {name!r}")


if __name__ == "__main__":
    main(sys.argv[1])
