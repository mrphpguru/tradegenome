"""Doc 71: the T40 (Ubuntu) is the system (owner 2 Dec 2026: no Windows): every installed job exists, every registry
market is watched, live jobs are guarded."""
import importlib.util
import re
from pathlib import Path

from bots.tradegenome_sentinel import markets

OPS = Path(__file__).resolve().parents[1] / "ops"
INSTALL = (OPS / "linux" / "install.sh").read_text(encoding="utf-8")


def load(path: Path, name: str):
    spec = importlib.util.spec_from_file_location(name, path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def linux_jobs() -> set[str]:
    names = set()
    for arr in ("RECORD", "LIVE"):
        body = re.search(arr + r"=\((.*?)\)", INSTALL, re.S).group(1)
        names |= set(body.split())
    # install.sh reads the viewers from the market registry (config/markets.json), as `markets viewers` prints them
    if '"${VIEWERS[@]}"' in names:
        names = (names - {'"${VIEWERS[@]}"'}) | {f"viewer-{k}" for k in markets.keys()}
    # and the switched markets' compute workers from live/compute_markets.json (doc 96 §7 step 2)
    if '"${COMPUTE[@]}"' in names:
        from bots.tradegenome_sentinel.live import compute_worker
        names = (names - {'"${COMPUTE[@]}"'}) | {f"compute-{k}" for k in compute_worker.listed("worker")}
    return names


def test_every_installed_job_is_a_known_job():
    job = load(OPS / "linux" / "sentinel_job.py", "sentinel_job_t")
    for name in linux_jobs():
        if name.startswith(("viewer-", "compute-")):
            assert name.split("-", 1)[1] in markets.keys(), name
        else:
            assert name in job.MODULES or name in ("home", "library", "news", "feed-coindcx"), name
    assert {f"viewer-{k}" for k in markets.keys()} <= linux_jobs()


def test_live_jobs_are_guarded():
    job = load(OPS / "linux" / "sentinel_job.py", "sentinel_job_t")
    assert set(re.search(r"LIVE=\((.*?)\)", INSTALL).group(1).split()) == job.LIVE_JOBS


def test_feed_watch_watches_every_registry_market():
    fw = load(OPS / "linux" / "feed_watch.py", "feed_watch_t")
    assert {p: k for p, (_, k) in fw.FEEDS.items()} == {m.port: m.key for m in markets.viewers()}
    assert fw.STALE_MINUTES > 0 and fw.QUIET_GRACE_MINUTES > 0 and fw.BUILD_ALERT_MINUTES > 0 and fw.DB_ALERT_MINUTES > 0


def test_live_guard_blocks_only_on_another_online_machine_serving_home(monkeypatch):
    g = load(OPS / "live_guard.py", "live_guard_t")
    peers = {"a": {"HostName": "desktop-eulmnmo", "Online": True, "DNSName": "desktop-eulmnmo.x.ts.net."},
             "b": {"HostName": "desktop-4m3h02i", "Online": True, "DNSName": "office.x.ts.net."}}
    monkeypatch.setattr(g, "_status", lambda: {"Self": {"HostName": "t40"}, "Peer": peers})
    monkeypatch.setattr(g, "_serves_home", lambda dns: True)
    assert g.other_live() == "desktop-eulmnmo"          # the OptiPlex is live -> the T40 holds its live jobs
    peers["a"]["Online"] = False
    assert g.other_live() is None                       # offline machine is not live; the office PC never counts
    peers["a"]["Online"] = True
    monkeypatch.setattr(g, "_serves_home", lambda dns: False)
    assert g.other_live() is None                       # online but not serving the home page = standby
    monkeypatch.setattr(g, "_status", lambda: (_ for _ in ()).throw(OSError("no tailscale")))
    assert g.other_live() is None                       # the guard never blocks on its own failure


def test_shadow_mode_never_exposes_the_home_page_to_the_tailnet():
    shadow = INSTALL.split('if [ "$MODE" = live ]; then\n  systemctl enable --now sentinel-archive.timer')[1].split("else", 1)[1]
    assert "serve --bg" not in shadow and "off" in shadow
