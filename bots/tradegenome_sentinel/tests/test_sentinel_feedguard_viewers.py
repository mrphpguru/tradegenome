"""The chart pages are repaired, not only reported (owner 24 Nov 2026: silver not answering for 5 min, no action)."""
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.feedguard.incident import Board
from bots.tradegenome_sentinel.feedguard.viewers import ViewerWatch

UTC = timezone.utc
T0 = datetime(2026, 11, 24, 1, 50, tzinfo=UTC)
FEEDS = {8772: ("silver", "xag"), 8776: ("bitcoin", "btc")}


class IO:
    def __init__(self):
        self.msgs, self.n = {}, 0

    def post(self, text, bot):
        self.n += 1
        self.msgs[self.n] = text
        return "sent", self.n

    def edit(self, mid, text, bot):
        self.msgs[mid] = text


def fresh(now):
    return {"session_open": True, "feed_fresh": True, "latest_completed_close": (now - timedelta(minutes=1)).isoformat()}


def run(status_at, minutes, restart_ok=True, db=lambda: True):
    io, restarts = IO(), []
    clock = {"t": T0}
    w = ViewerWatch(Board(io.post, io.edit), FEEDS, lambda port: status_at(port, clock["t"]), db,
                    restart=lambda unit, verb="restart": (restarts.append((verb, unit)) or (restart_ok, "ok")),
                    link=lambda port: f"https://app.test/s/{port}/")
    for k in range(minutes * 2):
        clock["t"] = T0 + timedelta(seconds=30 * k)
        w.tick(clock["t"])
    return io, restarts, w


def test_a_page_that_stops_answering_is_restarted_within_3_minutes_and_followed_until_fixed():
    back_at = T0 + timedelta(minutes=4)
    io, restarts, _ = run(lambda port, now: None if port == 8772 and now < back_at else fresh(now), 6)
    assert restarts == [("restart", "sentinel@viewer-xag")]
    assert io.n == 1
    text = io.msgs[1]
    assert text.startswith("✅ Chart page not answering — silver") and "restart the xag viewer (restart sentinel@viewer-xag) → ✔ done" in text
    assert "Status: FIXED at" in text and "Open: https://app.test/s/8772/" in text


def test_every_coindcx_market_stale_restarts_the_shared_feed_once_not_each_viewer():
    old = lambda now: {"session_open": True, "feed_fresh": False, "last_error": "HTTP 503", "latest_completed_close": (now - timedelta(minutes=9)).isoformat()}
    io, restarts, _ = run(lambda port, now: old(now), 6)
    assert ("restart", "sentinel@feed-coindcx") in restarts and not any("viewer" in u for _, u in restarts)
    assert any("every CoinDCX market is stale" in t for t in io.msgs.values())


def test_a_healthy_nifty_viewer_does_not_hide_a_coindcx_outage():
    """NIFTY's minutes come from MySQL, not the CoinDCX feed (doc 103): only CoinDCX markets decide a feed restart."""
    import bots.tradegenome_sentinel.feedguard.viewers as fv
    feeds = {**FEEDS, 8780: ("nifty", "nifty")}
    w = fv.ViewerWatch.__new__(fv.ViewerWatch)
    w.feeds = feeds
    assert w._all_coindcx_stale({"stale:xag", "stale:btc"})          # NIFTY fine, both CoinDCX markets stale
    assert not w._all_coindcx_stale({"stale:xag"})


def test_restarts_stop_after_three_and_the_message_says_it_needs_a_look():
    io, restarts, _ = run(lambda port, now: None if port == 8772 else fresh(now), 25, restart_ok=False)
    assert len(restarts) == 3
    text = io.msgs[1]
    assert "3 restarts did not fix it" in text and "Status: NOT FIXED yet" in text and "What you can do:" in text


def test_mysql_down_is_started_by_the_guard():
    up_at = T0 + timedelta(minutes=3)
    clock = {"t": T0}
    io, restarts = IO(), []
    w = ViewerWatch(Board(io.post, io.edit), FEEDS, lambda port: fresh(clock["t"]), lambda: clock["t"] >= up_at,
                    restart=lambda unit, verb="restart": (restarts.append((verb, unit)) or (True, "ok")))
    for k in range(10):
        clock["t"] = T0 + timedelta(seconds=30 * k)
        w.tick(clock["t"])
    assert restarts == [("start", "mysql")] and io.msgs[1].startswith("✅ MySQL not running on the T40")


# ---- restarts (owner 30 Nov 2026: two deploys restarted all six viewers at once; "feed guard must take care") ----

def test_a_deploy_restart_goes_one_viewer_at_a_time_each_after_the_last_is_live():
    clock, io, restarts = {"t": T0}, IO(), []
    restarted_at: dict[str, datetime] = {}
    asks = [["all"]]

    def status(port, now):
        key = FEEDS[port][1]
        at = restarted_at.get(key)
        return None if at and now - at < timedelta(seconds=60) else fresh(now)

    def restart(unit, verb="restart"):
        restarts.append((unit, clock["t"]))
        restarted_at[unit.rsplit("-", 1)[1]] = clock["t"]
        return True, "ok"

    w = ViewerWatch(Board(io.post, io.edit), FEEDS, lambda port: status(port, clock["t"]), lambda: True,
                    restart=restart, requests=lambda: asks.pop() if asks else [])
    states = []
    for k in range(12):
        clock["t"] = T0 + timedelta(seconds=30 * k)
        w.tick(clock["t"])
        states.append(dict(w.guard_state))
    assert [u for u, _ in restarts] == ["sentinel@viewer-btc", "sentinel@viewer-xag"]
    assert restarts[1][1] - restarts[0][1] >= timedelta(seconds=60)   # the second only once the first was live
    assert {"bitcoin": "restarting", "silver": "queued for restart"} in states
    assert io.n == 0   # a planned restart that comes back is no incident


def test_a_viewer_restarted_by_hand_is_restarting_not_a_fault_then_a_fault_at_once_if_not_back():
    clock, io, restarts = {"t": T0}, IO(), []
    started = T0   # someone ran systemctl restart at T0; silver never comes back
    w = ViewerWatch(Board(io.post, io.edit), FEEDS,
                    lambda port: None if port == 8772 else fresh(clock["t"]), lambda: True,
                    restart=lambda unit, verb="restart": (restarts.append(unit) or (True, "ok")),
                    started_age=lambda key: (clock["t"] - started).total_seconds() if key == "xag" else 3600)
    for k in range(6):   # the first 3 min: restarting, no message, no repair
        clock["t"] = T0 + timedelta(seconds=30 * k)
        w.tick(clock["t"])
        assert w.guard_state.get("silver") == "restarting"
    assert io.n == 0 and restarts == []
    clock["t"] = T0 + timedelta(minutes=3)
    w.tick(clock["t"])
    assert restarts == ["sentinel@viewer-xag"] and io.n == 1   # at once, not after the usual 3 more minutes
    assert "since its restart" in io.msgs[1] and w.guard_state.get("silver") == "fixing"


def test_restart_requests_merge_and_are_taken_once(tmp_path):
    from bots.tradegenome_sentinel.feedguard.viewers import RestartRequests
    r = RestartRequests(tmp_path / "req.json")
    assert r.add(["xau"]) == ["xau"] and r.add(["xau", "btc"]) == ["xau", "btc"]
    assert r.take() == ["xau", "btc"] and r.take() == []


def test_an_incident_left_open_by_a_restart_is_closed_once_the_market_is_healthy():
    """2 Dec 2026: gold and silver said NOT FIXED for hours while answering. A viewer restart (by the guard or a deploy)
    clears the guard's bad_since, so the old close path never saw the market come back; the open incident is now
    closed as soon as the market answers with fresh data, and never while it is still restarting."""
    io, clock, ages = IO(), {"t": T0}, {"xag": None}
    back_at = T0 + timedelta(minutes=8)
    w = ViewerWatch(Board(io.post, io.edit), FEEDS,
                    lambda port: None if port == 8772 and clock["t"] < back_at else fresh(clock["t"]), lambda: True,
                    restart=lambda unit, verb="restart": (True, "ok"), started_age=lambda key: ages.get(key),
                    link=lambda port: f"https://app.test/s/{port}/")
    for k in range(10):                      # down 5 min: incident open
        clock["t"] = T0 + timedelta(seconds=30 * k)
        w.tick(clock["t"])
    assert io.msgs[1].startswith("🔴 Chart page not answering — silver")
    ages["xag"] = 10.0                       # a restart: inside START_GRACE and not live -> "restarting", bad_since cleared
    clock["t"] = T0 + timedelta(minutes=6)
    w.tick(clock["t"])
    assert "viewer:xag" not in w.bad_since and io.msgs[1].startswith("🔴"), "still open while restarting"
    ages["xag"] = 600.0
    clock["t"] = back_at                     # back with fresh data
    w.tick(clock["t"])
    assert io.msgs[1].startswith("✅ Chart page not answering — silver") and "Status: FIXED at" in io.msgs[1]
    assert w.board.get("viewer:xag") is None


def test_an_incident_restored_after_a_guard_restart_is_closed_once_the_market_is_healthy(tmp_path):
    io, clock = IO(), {"t": T0}
    path = tmp_path / "open.json"
    first = ViewerWatch(Board(io.post, io.edit, path=path), FEEDS,
                        lambda port: None if port == 8772 else fresh(clock["t"]), lambda: True,
                        restart=lambda unit, verb="restart": (False, "no"), started_age=lambda key: None)
    for k in range(6):
        clock["t"] = T0 + timedelta(seconds=30 * k)
        first.tick(clock["t"])
    assert io.msgs[1].startswith("🔴")
    again = ViewerWatch(Board(io.post, io.edit, path=path), FEEDS, lambda port: fresh(clock["t"]), lambda: True,
                        restart=lambda unit, verb="restart": (True, "ok"), started_age=lambda key: None)
    assert again.board.get("viewer:xag") is not None and not again.bad_since   # restored, but not tracked
    clock["t"] += timedelta(minutes=1)
    again.tick(clock["t"])
    assert io.msgs[1].startswith("✅ Chart page not answering — silver") and again.board.get("viewer:xag") is None
