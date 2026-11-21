"""Live history build watchdog bw-0.1 (live/build_watch.py, live/source.py, viewer/server.py, ops/start_sentinel.ps1)."""
from __future__ import annotations

import re
import threading
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.live import build_watch as bw
from bots.tradegenome_sentinel.live.source import LiveSource

UTC = timezone.utc
T = datetime(2026, 11, 11, 3, 0, tzinfo=UTC)
ROOT = Path(__file__).resolve().parents[1]


def test_assess_names_every_state():
    m = timedelta(minutes=1)
    assert bw.assess(T, T - 2 * m, None, T, T - m, None)[0] == "loading"
    assert bw.assess(T, T - 21 * m, None, T, T - m, None)[0] == "failed"
    assert bw.assess(T, T - 60 * m, T - m, T, None, None) == ("ok", "built to 02:59 UTC")
    assert bw.assess(T, T - 60 * m, T - 11 * m, T, None, None)[0] == "lagging"
    assert bw.assess(T, T - 60 * m, T - 11 * m, T, T - m, None)[0] == "ok"  # behind but a build is running
    assert bw.assess(T, T - 60 * m, T - m, T, T - 11 * m, None)[0] == "stuck"
    assert bw.assess(T, T - 60 * m, T - m, T, None, "ValueError: x") == ("error", "ValueError: x")


class FakeSource:
    def __init__(self):
        self.snap, self.building, self.building_since, self.build_error = None, False, None, None
        self.newest, self.rebuilds, self.forced = T, 0, 0

    def feed_newest_minute(self):
        return self.newest

    def request_rebuild(self):
        self.rebuilds += 1

    def force_rebuild(self):
        self.forced += 1


def watch(src, now, log):
    clock = {"t": now}
    exits = []
    w = bw.BuildWatch(src, "xau", clock=lambda: clock["t"], log_path=log, exit_fn=exits.append)
    return w, clock, exits


def test_watch_logs_changes_once_and_repairs(tmp_path):
    src, log = FakeSource(), tmp_path / "live_build.log"
    w, clock, exits = watch(src, T, log)
    clock["t"] = T + timedelta(seconds=40)
    assert w.check() == "loading" and src.rebuilds == 0
    src.snap = {"asof": T}
    assert w.check() == "ok"
    src.newest = T + timedelta(minutes=15)
    clock["t"] = T + timedelta(minutes=15)
    assert w.check() == "lagging" and src.rebuilds == 1
    assert w.check() == "lagging" and src.rebuilds == 2
    src.build_error = "KeyError: 'x'"
    assert w.check() == "error" and src.rebuilds == 3
    src.build_error, src.building, src.building_since = None, True, clock["t"] - timedelta(minutes=12)
    assert w.check() == "stuck" and src.forced == 1
    src.building, src.snap = False, {"asof": src.newest}
    assert w.check() == "ok" and not exits
    lines = log.read_text(encoding="utf-8").splitlines()
    assert [ln.split(" ", 2)[2].strip().split(":")[0] for ln in lines] == [
        "loading -> ok", "ok -> lagging", "lagging -> error", "error -> stuck", "starting a fresh build beside the hung one",
        "stuck -> ok"]
    assert w.health()["state"] == "ok" and w.health()["repairs"] == 4


def test_watch_exits_for_a_restart_when_repair_does_not_work(tmp_path):
    src = FakeSource()
    w, clock, exits = watch(src, T, tmp_path / "l.log")
    clock["t"] = T + timedelta(minutes=21)
    assert w.check() == "failed" and exits == [bw.EXIT_CODE]
    src2 = FakeSource()
    src2.snap, src2.build_error = {"asof": T}, "boom"
    w2, clock2, exits2 = watch(src2, T, tmp_path / "l2.log")
    w2.check()
    clock2["t"] = T + timedelta(minutes=31)
    w2.check()
    assert exits2 == [bw.EXIT_CODE]


def test_a_fresh_build_replaces_a_hung_one():
    src = LiveSource.__new__(LiveSource)
    src.lock, src.building, src._again, src.build_error, src.building_since = threading.Lock(), False, False, None, None
    gate, calls = threading.Event(), []

    def rebuild():
        calls.append(1)
        if len(calls) == 1:
            gate.wait(5)  # the "hung" first build
        return {}
    src.rebuild = rebuild
    src.request_rebuild()
    while not calls:
        pass
    src.force_rebuild()
    for _ in range(200):
        if not src.building:
            break
        threading.Event().wait(0.01)
    assert len(calls) == 2 and src.building is False and src.building_since is None
    gate.set()  # the hung one ends: it must not touch the state of the newer build
    threading.Event().wait(0.05)
    assert src.building is False


def test_every_market_is_watched_started_and_stopped():
    """A market added to alerts/store.py MARKETS must have its viewer job, its feed + build watch entry and its stop
    port, or this fails (the watch itself lives in LiveSource, so every viewer runs it)."""
    start = (ROOT / "ops/start_sentinel.ps1").read_text(encoding="utf-8")
    stop = (ROOT / "ops/stop_sentinel.ps1").read_text(encoding="utf-8")
    feeds = start[start.index("$feeds = @{"):start.index("function Alert")]
    stop_ports = re.search(r"foreach \(\$port in ([\d, ]+)\)", stop).group(1)
    for k, m in store.MARKETS.items():
        assert f"Port = {m.port};" in start, k
        assert re.search(rf"{m.port} = @{{ Name = '[^']+'; Key = '{k}'", feeds), k
        assert str(m.port) in stop_ports, k
    srv = (ROOT / "viewer/state.py").read_text(encoding="utf-8")  # the viewer's state (doc 92 step 3a)
    assert srv.count("self.live.watch = build_watch.start(self.live, self.profile.key, self.stop)") == 1  # _start_live
    assert srv.count("self._start_live(feed)") == 2
    assert srv.count("self.live = LiveSource(") == 2
    assert "$b.state -notin @('ok', 'loading')" in start and "$buildAlertMinutes = 5" in start
