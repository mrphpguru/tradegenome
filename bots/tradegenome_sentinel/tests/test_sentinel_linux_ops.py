"""Doc 71: the T40 (Linux) runs the same jobs, feed rules and live guard as start_sentinel.ps1 on Windows."""
import importlib.util
import re
from pathlib import Path

OPS = Path(__file__).resolve().parents[1] / "ops"
PS1 = (OPS / "start_sentinel.ps1").read_text(encoding="utf-8")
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
    return names


def test_every_windows_job_runs_on_linux():
    windows = set(re.findall(r"Name = '([a-z0-9-]+)'; (?!Key)", PS1)) - {"fcr-pages"}  # research pages: only where tg-fcr exists
    rename = {"account-sync": "account"}
    assert {rename.get(n, n) for n in windows} == linux_jobs()


def test_live_jobs_are_guarded_on_both_machines():
    job = load(OPS / "linux" / "sentinel_job.py", "sentinel_job_t")
    live_ps1 = set(re.search(r"\$liveJobs = @\((.*?)\)", PS1).group(1).replace("'", "").replace(" ", "").split(","))
    assert {("account" if n == "account-sync" else n) for n in live_ps1} == job.LIVE_JOBS
    assert set(re.search(r"LIVE=\((.*?)\)", INSTALL).group(1).split()) == job.LIVE_JOBS


def test_feed_watch_matches_the_windows_rules():
    fw = load(OPS / "linux" / "feed_watch.py", "feed_watch_t")
    ports = {int(p) for p in re.findall(r"(\d{4}) = @\{ Name = '", PS1)}
    assert set(fw.FEEDS) == ports
    assert fw.STALE_MINUTES == int(re.search(r"\$staleMinutes = (\d+)", PS1).group(1))
    assert fw.QUIET_GRACE_MINUTES == int(re.search(r"\$quietGraceMinutes = (\d+)", PS1).group(1))
    assert fw.BUILD_ALERT_MINUTES == int(re.search(r"\$buildAlertMinutes = (\d+)", PS1).group(1))
    assert fw.DB_ALERT_MINUTES == int(re.search(r"\$dbAlertMinutes = (\d+)", PS1).group(1))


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
