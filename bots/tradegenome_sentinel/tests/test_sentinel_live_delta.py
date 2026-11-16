"""Live chart history (16 Nov 2026): Live windows counted in market hours, the "include Sat & Sun" candle mode,
scroll-back candles and the ld-0.1 patches (viewer/live_delta.py + viewer/static/livedelta.js). Deterministic
fixtures, no network."""
import json
import shutil
import subprocess
from datetime import datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.data.sessions import closed
from bots.tradegenome_sentinel.live import source as ls
from bots.tradegenome_sentinel.tests.test_sentinel_live import live_source
from bots.tradegenome_sentinel.viewer import live_delta as ld

M = timedelta(minutes=1)
JS = Path(__file__).resolve().parents[1] / "viewer/static/livedelta.js"
MON = datetime(2026, 4, 20, 2, 30, 30, tzinfo=UTC)  # Monday 02:30 UTC: the market reopened Sunday 22:00 UTC (EDT)
FRI_CLOSE = datetime(2026, 4, 17, 21, 0, tzinfo=UTC)


def ts(t):
    return int(t.timestamp())


# ---- market-hours windows ----------------------------------------------------------------------------------------

def open_time(a, b):
    t, n = a, timedelta(0)
    while t < b:
        if closed(t) is None:
            n += M
        t += M
    return n


def test_market_start_counts_open_market_time_across_the_weekend():
    end = datetime(2026, 4, 20, 2, 30, tzinfo=UTC)
    s = ls.market_start(end, timedelta(days=1))
    assert s < FRI_CLOSE - timedelta(hours=12)  # reaches back into Friday, not just to Sunday
    assert timedelta(days=1) <= open_time(s, end) < timedelta(days=1, minutes=15)
    mid = datetime(2026, 4, 15, 12, 0, tzinfo=UTC)  # Wednesday midday: only the one-hour daily break is closed
    assert open_time(ls.market_start(mid, timedelta(days=1)), mid) >= timedelta(days=1)
    assert ls.market_start(mid, timedelta(days=1)) == mid - timedelta(days=1, hours=1)


def test_a_monday_live_view_holds_a_full_day_of_market_candles():
    src, feed, *_ = live_source(MON, end=MON + M)
    feed.poll()
    end, bars, *_ = src.latest_bars()
    first = bars["1M"][0]["t"]
    assert first < ts(FRI_CLOSE - timedelta(hours=12))  # Friday's candles are there
    assert not [b for b in bars["15M"] if closed(datetime.fromtimestamp(b["t"], UTC)) == "weekend"
                and closed(datetime.fromtimestamp(b["ct"] - 60, UTC)) == "weekend"]
    v = src.live_view()
    assert v["start"] <= ts(FRI_CLOSE - timedelta(hours=19)) and v["hours"] == "market"


def test_include_weekend_mode_adds_the_weekend_candles_and_only_on_the_chart():
    src, feed, *_ = live_source(MON, end=MON + M)
    feed.poll()
    _, market, *_ = src.latest_bars("market")
    _, wk, *_ = src.latest_bars("weekend")
    sat = ts(datetime(2026, 4, 18, 12, 0, tzinfo=UTC))
    assert not [b for b in market["15M"] if b["t"] == sat]
    assert [b for b in wk["15M"] if b["t"] == sat]
    wk_open = {b["t"] for b in wk["15M"]}
    assert {b["t"] for b in market["15M"]} <= wk_open  # every market candle is still there
    brk = ts(datetime(2026, 4, 16, 21, 15, tzinfo=UTC))  # Thursday's daily break (17:00–18:00 New York, EDT)
    assert market["15M"][0]["t"] < brk and brk not in wk_open  # the break stays out
    sat_bars = [t for t in wk_open if datetime.fromtimestamp(t, UTC).weekday() == 5]
    assert len(sat_bars) == 96  # the whole Saturday, every quarter hour
    _, allh, *_ = src.latest_bars("all")
    t_all = [b["t"] for b in allh["15M"]]
    assert brk in t_all and wk_open <= set(t_all)  # all CoinDCX candles: the daily break too
    assert all(y - x == 900 for x, y in zip(t_all, t_all[1:]))  # every quarter hour, no gaps
    src.rebuild()
    a, m = src.live_view("weekend"), src.live_view("market")
    assert a["hours"] == "weekend" and a["facts"] is m["facts"] and a["regime"] is m["regime"]  # facts: market hours


def test_weekend_mode_leaves_out_the_daily_break_and_holidays_and_all_mode_keeps_them():
    from bots.tradegenome_sentinel import definition
    with definition.active(definition.LQ05):
        def shown(y, mo, d, h, mi, tf=Timeframe.M15):
            return ls.weekend_shown(datetime(y, mo, d, h, mi, tzinfo=UTC), tf)
        assert shown(2026, 4, 18, 12, 0) and shown(2026, 4, 19, 6, 0, Timeframe.H4)  # Saturday, Sunday
        assert shown(2026, 4, 14, 10, 0)  # a Tuesday session candle
        assert not shown(2026, 4, 14, 21, 15) and not shown(2026, 4, 14, 21, 0, Timeframe.M1)  # daily break
        assert not shown(2026, 4, 3, 12, 0) and not shown(2026, 4, 3, 12, 0, Timeframe.H1)  # Good Friday (listed closed)
        assert not shown(2026, 11, 17, 22, 30)  # daily break in winter time (17:00 New York = 22:00 UTC)
    from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy
    with definition.active(definition.LQ05):
        m1 = noisy(datetime(2026, 4, 2, tzinfo=UTC), datetime(2026, 4, 4, tzinfo=UTC))
        gf = ts(datetime(2026, 4, 3, 12, 0, tzinfo=UTC))
        a, b = (datetime(2026, 4, 2, tzinfo=UTC), datetime(2026, 4, 4, tzinfo=UTC))
        assert gf not in {r["t"] for r in ls.extra_rows(m1, Timeframe.M15, a, b, "weekend")}  # holiday out
        assert gf in {r["t"] for r in ls.extra_rows(m1, Timeframe.M15, a, b, "all")}  # all CoinDCX candles: in


def test_scroll_back_returns_the_candles_just_before_and_says_when_history_ends():
    src, feed, *_ = live_source(MON, end=MON + M)
    feed.poll()
    _, bars, *_ = src.latest_bars()
    first = datetime.fromtimestamp(bars["15M"][0]["t"], UTC)
    r = src.older_bars(Timeframe.M15, first, 100)
    assert len(r["bars"]) == 100 and r["more"] is True
    assert r["bars"][-1]["ct"] <= ts(first) and all(b["t"] < ts(first) for b in r["bars"])
    joined = [b["t"] for b in r["bars"]] + [b["t"] for b in bars["15M"]]
    assert joined == sorted(set(joined))
    r = src.older_bars(Timeframe.H4, first, 1000)
    assert r["more"] is False and r["bars"][0]["t"] >= ts(datetime(2026, 4, 6, tzinfo=UTC))  # the fixture history start
    ra = src.older_bars(Timeframe.M15, first, 300, "weekend")
    assert any(b["t"] == ts(datetime(2026, 4, 11, 12, 0, tzinfo=UTC)) for b in src.older_bars(Timeframe.H1, first, 400, "weekend")["bars"])
    assert ra["hours"] == "weekend" and len(ra["bars"]) == 300


# ---- ld-0.1 patches ---------------------------------------------------------------------------------------------

CASES = [
    ({"a": 1, "b": [1, 2, 3]}, {"a": 1, "b": [2, 3, 4, 5]}),
    ({"a": 1, "b": [1, 2, 3]}, {"a": 2, "c": None}),
    ({"r": [{"t": 1}, {"t": 2}, {"t": 3}]}, {"r": [{"t": 2}, {"t": 3, "x": 1}, {"t": 4}]}),
    ({"f": [{"id": "a", "e": [1]}, {"id": "b", "e": []}]}, {"f": [{"id": "b", "e": [5]}, {"id": "c", "e": []}, {"id": "a", "e": [1]}]}),
    ({"f": [{"id": "a", "v": 1}]}, {"f": [{"id": "a", "v": 2}]}),
    ({"l": [1, 2]}, {"l": []}),
    ({"l": [1, 2]}, {"l": [3, 1, 2]}),
    ({"n": {"deep": {"x": [1, {"y": 2}]}}}, {"n": {"deep": {"x": [1, {"y": 3}]}}}),
    ({"same": [1, 2]}, {"same": [1, 2]}),
]


@pytest.mark.parametrize("a,b", CASES)
def test_patch_rebuilds_the_new_view_exactly(a, b):
    p = ld.top(a, b)
    assert ld.patch(a, p) == b
    assert json.loads(json.dumps(ld.patch(json.loads(json.dumps(a)), json.loads(json.dumps(p))))) == b


def live_views():
    """Two Live views a few minutes apart, as JSON (what the page receives)."""
    now = datetime(2026, 4, 15, 10, 0, 30, tzinfo=UTC)
    src, feed, api, clock = live_source(now, end=now + timedelta(minutes=10))
    feed.poll()
    src.rebuild()
    a = json.loads(json.dumps(src.live_view(), default=str))
    clock.t = now + timedelta(minutes=4)
    feed.poll()
    src.rebuild()
    b = json.loads(json.dumps(src.live_view(), default=str))
    return a, b


def test_patches_of_real_live_views_are_small_and_exact():
    a, b = live_views()
    p = ld.top(a, b)
    assert ld.patch(a, p) == b and a != b
    assert len(json.dumps(p)) < len(json.dumps(b)) / 4


def test_the_server_answers_a_known_view_with_a_patch_and_an_unknown_one_in_full():
    a, b = live_views()
    views = ld.Views(size=2)
    r1 = views.answer(a, None)
    assert "patch" not in r1 and r1["token"] and r1["bars"] == a["bars"]
    r2 = views.answer(b, r1["token"])
    assert r2["base"] == r1["token"] and ld.patch(a, r2["patch"]) == b
    views.answer(b, None), views.answer(b, None)  # the first view is evicted
    assert "patch" not in views.answer(b, r1["token"])
    r = views.answer({**b, "hours": "weekend"}, r2["token"])  # another candle mode: the full view
    assert "patch" not in r


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_the_page_applies_patches_exactly_as_the_server_does():
    a, b = live_views()
    cases = [[x, y, ld.top(x, y)] for x, y in CASES] + [[a, b, ld.top(a, b)]]
    script = """
const L = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return LiveDelta;")();
const cases = JSON.parse(require("fs").readFileSync(0, "utf8"));
const out = cases.map(([a, b, p]) => {
  const frozen = JSON.stringify(a);
  const got = L.apply(a, p);
  return JSON.stringify(got) === JSON.stringify(b) && JSON.stringify(a) === frozen;
});
const raw = { bars: { "15M": [{ t: 5 }, { t: 6 }] } };
const next = L.next(raw, "t1", { token: "t2", base: "t1", patch: { o: { bars: { o: { "15M": { l: [1, 1, [{ t: 7 }]] } } } } } });
out.push(JSON.stringify(next.bars["15M"]) === JSON.stringify([{ t: 6 }, { t: 7 }]));
out.push(L.next(raw, "t0", { token: "t2", base: "t1", patch: { o: {} } }) === null);
const full = L.next(null, null, { token: "t9", delta: "ld-0.1", bars: {} });
out.push(!("token" in full) && !("delta" in full));
const w = L.withOlder({ "15M": [{ t: 5 }, { t: 6 }] }, { "15M": [{ t: 3 }, { t: 4 }, { t: 5 }] });
out.push(JSON.stringify(w["15M"].map((b) => b.t)) === "[3,4,5,6]");
console.log(JSON.stringify(out));
"""
    r = subprocess.run(["node", "-e", script, str(JS)], input=json.dumps(cases), capture_output=True, text=True, check=True)
    assert all(json.loads(r.stdout)), r.stdout


def test_the_viewer_endpoint_gives_a_token_for_an_empty_have_and_then_patches():
    import threading
    import urllib.request
    from types import SimpleNamespace

    from bots.tradegenome_sentinel.viewer import server

    now = datetime(2026, 4, 15, 10, 0, 30, tzinfo=UTC)
    src, feed, api, clock = live_source(now, end=now + timedelta(minutes=10))
    feed.poll()
    src.rebuild()
    old_state = getattr(server.Handler, "state", None)
    server.Handler.state = SimpleNamespace(live=src, live_reason=None)
    httpd = server.ViewerHTTPServer(("127.0.0.1", 0), server.Handler)
    threading.Thread(target=httpd.serve_forever, daemon=True).start()
    get = lambda q: json.loads(urllib.request.urlopen(f"http://127.0.0.1:{httpd.server_port}{q}", timeout=30).read())
    try:
        full = get("/api/live/view?hours=market&have=")
        assert full["token"] and "patch" not in full and full["hours"] == "market"
        clock.t = now + timedelta(minutes=3)
        feed.poll()
        p = get(f"/api/live/view?hours=market&have={full['token']}")
        assert p["base"] == full["token"] and "patch" in p
        plain = get("/api/live/view")  # a page from before ld-0.1
        assert "token" not in plain and "bars" in plain
        older = get(f"/api/live/older?tf=15M&before={full['bars']['15M'][0]['t']}&n=50&hours=all")
        assert len(older["bars"]) == 50 and older["hours"] == "all"
        with pytest.raises(urllib.error.HTTPError) as e:
            get("/api/live/view?hours=bad")
        assert e.value.code == 400
    finally:
        httpd.shutdown()
        server.Handler.state = old_state
