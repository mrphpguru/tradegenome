"""The Feed Guard's speed and memory watch (owner 10 Dec 2026: "assign this job to a bot to perform if sentinel hang or
slow or using too much resource")."""
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard import speed
from bots.tradegenome_sentinel.feedguard.incident import Board

UTC = timezone.utc
T0 = datetime(2026, 12, 10, 15, 0, tzinfo=UTC)
FEEDS = {8766: ("gold", "xau"), 8774: ("crude", "cl")}


class IO:
    def __init__(self):
        self.msgs, self.n = {}, 0

    def post(self, text, bot):
        self.n += 1
        self.msgs[self.n] = text
        return "sent", self.n

    def edit(self, mid, text, bot):
        self.msgs[mid] = text


def run(minutes, rss=None, mem=None, took=None, busy=False, hogs=()):
    io, asked = IO(), []
    rss = rss or (lambda key, i: 1500)
    mem = mem or (lambda i: {"avail_mb": 5000, "swap_mb": 2000})
    took = took or (lambda port, i: 0.05)
    step = {"i": 0}
    pids = {"xau": 11, "cl": 12}
    w = speed.SpeedWatch(Board(io.post, io.edit), FEEDS, asked.append, pid_of=pids.get,
                         rss=lambda pid: rss({11: "xau", 12: "cl"}[pid], step["i"]), ticks=lambda pid: None,
                         mem=lambda: mem(step["i"]), probe=lambda port: took(port, step["i"]),
                         hogs=lambda skip: list(hogs), busy=lambda: busy, hz=100)
    for i in range(minutes * 2):
        step["i"] = i
        w.tick(T0 + timedelta(seconds=30 * i))
    return io, asked, w


def test_all_fine_says_nothing_and_restarts_nothing():
    io, asked, w = run(15)
    assert io.msgs == {} and asked == [] and w.look["problems"] == []


def test_a_heavy_chart_is_restarted_once_after_five_minutes_through_the_feed_guard():
    io, asked, _ = run(20, rss=lambda key, i: 2900 if key == "xau" else 1400)
    assert asked == [["xau"]], "one rolling restart of gold only, not again within RESTART_GAP"
    text = next(iter(io.msgs.values()))
    assert "Chart using too much memory — gold" in text and "2,900 MB" in text


def test_a_short_spike_is_not_a_problem():
    io, asked, _ = run(15, rss=lambda key, i: 2900 if key == "xau" and i < 6 else 1400)  # 3 min over
    assert asked == [] and io.msgs == {}


def test_low_memory_restarts_the_biggest_chart_and_is_fixed_when_memory_returns():
    io, asked, w = run(20, mem=lambda i: {"avail_mb": 900, "swap_mb": 4800} if i < 24 else {"avail_mb": 5000, "swap_mb": 2000},
                       rss=lambda key, i: 2200 if key == "cl" else 1500)
    assert asked == [["cl"]]
    assert w.look["problems"] == []
    assert any("FIXED" in t or "✔ back under the limits" in t for t in io.msgs.values())


def test_slow_but_not_heavy_is_reported_without_a_restart():
    io, asked, _ = run(10, took=lambda port, i: 4.2 if port == 8766 else 0.05)
    assert asked == []
    text = next(iter(io.msgs.values()))
    assert "Chart page slow — gold" in text and "needs a code look" in text


def test_no_restart_while_an_auto_trade_offer_is_open():
    io, asked, _ = run(10, rss=lambda key, i: 2900 if key == "xau" else 1400, busy=True)
    assert asked == [] and "auto-trade offer is open" in next(iter(io.msgs.values()))


def test_a_cpu_hog_is_named_never_killed():
    io, asked, _ = run(10, hogs=[(999, 100.0, "/usr/bin/python3 some_backup.py")])
    assert asked == [] and "some_backup.py" in next(iter(io.msgs.values()))


def test_offers_busy_reads_the_auto_offers_file(tmp_path):
    p = tmp_path / "offers.json"
    assert speed.offers_busy(p) is False
    p.write_text('{"a": {"state": "expired"}, "b": {"state": "placed"}}')
    assert speed.offers_busy(p) is False
    p.write_text('{"a": {"state": "offered"}}')
    assert speed.offers_busy(p) is True
