"""ez-0.1 entry / exit zones (facts/entry_zones.py, viewer/entry_overlay.py, viewer/static/entryzones.js).

The zone-0.1 FVG / OB rules run unchanged on 1M / 3M / 5M / 15M (every entry and exit timeframe of the selector).
Covers: zone-0.1's own defaults are unchanged; ez 5M / 15M zones equal zone-0.1's; every row is causal (a later
evaluation shown at t equals the evaluation at t); the owner's rejection rule (close outside the zone, no body
condition) on closed candles of the zone's own timeframe; the stop at the far edge ± 0.5 points; the replay window and
its parity with a Live evaluation of the same day; the later-start contract; the payload, sealing and page wiring; and
the page helper in Node (visibility, structure-move tag, items). Deterministic fixtures, no network.
"""
from __future__ import annotations

import json
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import execution_selector
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.facts import entry_zones as ez
from bots.tradegenome_sentinel.facts import zones01 as z
from bots.tradegenome_sentinel.facts import zones01_reject as zr
from bots.tradegenome_sentinel.facts import zones01_stream as zs
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy
from bots.tradegenome_sentinel.viewer import entry_overlay as eo

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
EZ_JS, APP_JS, INDEX, EXEC_JS = (STATIC / "entryzones.js", STATIC / "app.js", STATIC / "index.html",
                                 STATIC / "execsel.js")
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")

DAY = datetime(2026, 4, 15, tzinfo=UTC)  # a Wednesday; its window starts Monday 00:00 UTC
WSTART = ez.window_start(DAY)
DATA = noisy(WSTART - timedelta(days=1), DAY + timedelta(days=1))
LABELS = [tf.label for tf in ez.TFS]


def window(data, start, T):
    return zs.final({t: b for t, b in data.items() if start <= t and b.closes_at <= T})


@pytest.fixture(scope="module")
def full():
    T = DAY + timedelta(days=1)
    return ez.evaluate(window(DATA, WSTART, T), T, WSTART)


def sig(view, tfs=None, after=None):
    return {k.zone.key: (k.zone, k.known_at, tuple(e.event for e in k.events))
            for tf, rows in view.zones.items() if tfs is None or tf in tfs
            for k in rows if after is None or k.zone.confirmed_at >= after}


# ---- the layer and zone-0.1 ------------------------------------------------------------------------------------------

def test_the_layer_covers_every_entry_and_exit_timeframe_and_zone01_keeps_its_own():
    assert set(LABELS) == set(execution_selector.ENTRY_TFS) | set(execution_selector.EXIT_TFS)
    assert z.ZONE_TFS == (Timeframe.M5, Timeframe.M15, Timeframe.M30, Timeframe.H1)
    assert z.params()["zone_tfs"] == ["5M", "15M", "30M", "1H"]
    s = z.build_series(DATA, DAY, WSTART)
    assert set(s) == set(z.ZONE_TFS)
    with pytest.raises(ValueError):
        z.detect(z.build_series(DATA, DAY, WSTART, (Timeframe.M1,))[Timeframe.M1])  # zone-0.1 itself: no 1M zones
    assert zr.CONFIRM_TF is Timeframe.M3 and ez.VERSION != z.VERSION


def test_ez_5m_and_15m_zones_equal_zone01_on_the_same_stream(full):
    T = full.view.T
    ref = zs.evaluate(window(DATA, WSTART, T), T, WSTART, (Timeframe.M5, Timeframe.M15))
    assert sig(full.view, ("5M", "15M")) == sig(ref) and len(sig(ref)) > 10


def test_every_timeframe_has_zones_of_both_kinds_and_obs_carry_their_break_label(full):
    for tf in LABELS:
        rows = full.view.zones[tf]
        assert any(k.zone.kind == "fvg" for k in rows), tf
    obs = [k.zone for rows in full.view.zones.values() for k in rows if k.zone.kind == "ob"]
    assert obs and all(dict(q.attributes)["break_label"] in ("BOS", "CHoCH", "MSS") for q in obs)
    assert any(q.tf == "1M" for q in obs)


def test_a_later_evaluation_shown_at_t_equals_the_evaluation_at_t(full):
    stream = window(DATA, WSTART, full.view.T)
    for t in (DAY + timedelta(hours=3, minutes=7), DAY + timedelta(hours=14, minutes=31)):
        now = ez.evaluate(stream, t, WSTART)
        assert zs.rows(zs.visible(full.view, t)) == zs.rows(now.view)
        later = {k: tuple(e for e in es if e.rejection.at <= t and e.rejection.known_at <= t)
                 for k, es in full.entries.items()}
        assert {k: v for k, v in later.items() if v} == now.entries


# ---- rejection and trade levels ----------------------------------------------------------------------------------------

def q(side, top="102", bottom="100"):
    return z.Zone("k", "fvg", "1M", side, Decimal(top), Decimal(bottom), DAY, DAY)


def bar(o, h, lo, c):
    return Bar(Timeframe.M1, DAY, Decimal(o), Decimal(h), Decimal(lo), Decimal(c), Decimal(1))


def test_a_rejection_is_a_close_outside_the_zone_on_the_trade_side_with_no_body_condition():
    bull, bear = q("bull"), q("bear")
    assert ez.closes_outside(bull, bar("104", "105", "101", "103"))  # bearish candle, but closes above the zone
    assert ez.closes_outside(bull, bar("101", "103", "100.5", "102.5"))
    assert not ez.closes_outside(bull, bar("101", "103", "100.5", "102"))  # close at the edge is not outside
    assert not ez.closes_outside(bull, bar("103", "104", "102.5", "103.5"))  # never traded into the zone
    assert not ez.closes_outside(bull, bar("101", "101", "99", "99.5"))  # closed through the far side
    assert ez.closes_outside(bear, bar("98", "101", "97", "99"))  # bullish candle, closes below the zone
    assert not ez.closes_outside(bear, bar("101", "101.5", "99", "100"))


def test_stop_is_the_far_edge_plus_half_a_point_and_risk_is_the_distance_from_the_close():
    x = zr.Rejection("k", DAY, DAY, DAY, Decimal("101"), Decimal("103"), Decimal("100.5"), Decimal("102.6"), 1)
    long = ez.levels(q("bull"), x)
    assert (long.side, long.entry, long.stop, long.risk) == ("long", Decimal("102.6"), Decimal("99.5"), Decimal("3.1"))
    y = zr.Rejection("k", DAY, DAY, DAY, Decimal("101"), Decimal("101.5"), Decimal("98"), Decimal("99.2"), 1)
    short = ez.levels(q("bear"), y)
    assert (short.side, short.stop, short.risk) == ("short", Decimal("102.5"), Decimal("3.3"))
    assert ez.STOP_BUFFER == Decimal("0.5")


def test_rejections_are_closed_candles_of_the_zones_own_timeframe_while_it_is_live(full):
    n = 0
    for tf, rows in full.view.zones.items():
        step = Timeframe[{"1M": "M1", "3M": "M3", "5M": "M5", "15M": "M15"}[tf]].delta
        for k in rows:
            end = next((e.event.at for e in k.events if e.event.kind in z.TERMINAL), None)
            for e in full.entries.get(k.zone.key, ()):
                x = e.rejection
                n += 1
                assert x.opened_at >= k.zone.confirmed_at and x.at == x.opened_at + step
                assert int(x.opened_at.timestamp()) % int(step.total_seconds()) == 0
                assert end is None or x.at < end
                assert ez.closes_outside(k.zone, Bar(Timeframe.M1, x.opened_at, x.open, x.high, x.low, x.close, None))
                assert e.stop == (k.zone.bottom - ez.STOP_BUFFER if k.zone.side == "bull" else k.zone.top + ez.STOP_BUFFER)
                assert x.known_at >= x.at
    assert n > 20


# ---- window, replay / live parity, later start -------------------------------------------------------------------------

def test_the_window_starts_at_utc_midnight_two_days_before_and_never_before_history():
    assert ez.window_start(datetime(2026, 10, 19, 6, 30, tzinfo=UTC)) == datetime(2026, 10, 17, tzinfo=UTC)
    assert ez.window_start(DAY) == ez.window_start(DAY + timedelta(hours=23, minutes=59)) == WSTART
    assert ez.window_start(DAY, DAY - timedelta(days=1)) == DAY - timedelta(days=1)


def test_replay_of_a_day_shows_at_each_instant_what_live_evaluated_then(full):
    rp = ez.final_window(DATA, DAY, DAY + timedelta(days=1))
    assert rp.start == WSTART and sig(rp.view) == sig(full.view)
    for t in (DAY + timedelta(minutes=1), DAY + timedelta(hours=9, minutes=44)):
        live = ez.evaluate(window(DATA, ez.window_start(t), t), t, ez.window_start(t))
        assert zs.rows(zs.visible(rp.view, t)) == zs.rows(live.view)


def test_a_later_start_gives_the_same_zones_after_the_first_day_except_the_atr_attribute():
    T = DAY + timedelta(days=1)
    early = DAY - timedelta(days=3)
    a = ez.evaluate(window(noisy(early, T), early, T), T, early)
    b = ez.evaluate(window(noisy(early, T), WSTART, T), T, WSTART)

    def strip(view):
        return {k: (q.top, q.bottom, q.confirmed_at, tuple(x for x in q.attributes if x[0] != "atr"), ev)
                for k, (q, _, ev) in sig(view, after=WSTART + timedelta(days=1)).items()}
    assert strip(a.view) == strip(b.view) and len(strip(a.view)) > 100


# ---- payload, sealing and page wiring ----------------------------------------------------------------------------------

def test_the_payload_carries_rows_with_known_times_rejections_and_levels(full):
    p = eo.payload(full, DAY, DAY + timedelta(days=1), "test", 1.0)
    assert p["status"] == "ready" and p["layer"] == ez.VERSION and p["tfs"] == LABELS
    assert p["stop_buffer"] == "0.5" and p["window_start_ms"] == z.ms(WSTART)
    rows = [r for rs in p["zones"].values() for r in rs]
    assert rows and all("setups" not in r and len(r["rejections"]) == len(r["entries"]) for r in rows)
    r = next(r for r in rows if r["entries"])
    at, known, side, entry, stop, risk, n, quality = r["entries"][0]
    assert at == r["rejections"][0][0] and entry == r["rejections"][0][5]
    assert Decimal(risk) == abs(Decimal(entry) - Decimal(stop))
    key = r["key"]
    want = [x.rejection.n for x in full.entries[key]]
    assert [e[6] for e in r["entries"]] == want and want[0] == n  # the rejection number travels with each entry
    assert [e[7][0] for e in r["entries"]] == [v.code for v in full.quality[key]]  # ez-0.2 verdict per entry
    assert p["quality"]["version"] == "ez-0.2"


def test_replay_days_are_cached_and_sealed_after_the_development_scope():
    rd = eo.ReplayDays(DATA, DAY + timedelta(days=1))
    a = rd.day(DAY, DAY + timedelta(days=1))
    assert a["status"] == "ready" and rd.day(DAY, DAY + timedelta(days=1)) is a
    assert rd.day(DAY + timedelta(days=1), DAY + timedelta(days=2))["status"] == "sealed"


def test_the_page_loads_and_the_server_serves_entryzones_js_and_its_endpoint():
    html, srv, app = INDEX.read_text(encoding="utf-8"), SERVER.read_text(encoding="utf-8"), APP_JS.read_text(encoding="utf-8")
    assert html.index('src="/entryzones.js"') < html.index('src="/app.js"')
    assert '"/entryzones.js"' in srv and '"/api/entryzones"' in srv
    assert "data-zk" in app and "loadEntryZones(d)" in app and "ezMarkers(barAt, trading)" in app
    assert 'ZONE_KINDS: ["FVG", "OB"]' in EXEC_JS.read_text(encoding="utf-8")


# ---- the page helper (Node) --------------------------------------------------------------------------------------------

def node(body: str, payload: dict):
    script = ('const EZ = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return EZ;")();\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(EZ_JS)], input=json.dumps(payload), capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


@need_node
def test_page_items_show_each_row_only_once_known_with_the_evaluations_states(full):
    p = eo.payload(full, DAY, DAY + timedelta(days=1), "test")
    ts = [int((DAY + timedelta(hours=h, minutes=m)).timestamp()) for h, m in ((2, 13), (11, 0), (19, 47))]
    got = node("""process.stdout.write(JSON.stringify(P.ts.map((t) => P.tfs.map((tf) =>
      EZ.items(P.p, tf, t, ["FVG", "OB"]).map((i) => [i.type, i.z.key, i.at_ms, i.state])))));""",
               {"p": p, "ts": ts, "tfs": LABELS})
    for t, per_tf in zip(ts, got):
        T = datetime.fromtimestamp(t, UTC)
        now = ez.evaluate(window(DATA, WSTART, T), T, WSTART)
        for tf, items in zip(LABELS, per_tf):
            sent = {r["key"] for r in p["zones"][tf]}
            want_zones = {k.zone.key: k.state for k in now.view.zones[tf] if k.zone.key in sent}
            assert {i[1]: i[3] for i in items if i[0] == "zone"} == want_zones
            want_rej = sorted(z.ms(e.rejection.at) for k in want_zones for e in now.entries.get(k, ()))
            assert sorted(i[2] for i in items if i[0] == "rejected") == want_rej
            assert all(i[2] <= t * 1000 for i in items)
            assert [i[2] for i in items] == sorted((i[2] for i in items), reverse=True)


@need_node
def test_page_tags_an_fvg_with_the_break_of_the_ob_built_on_it_only_once_that_ob_is_visible(full):
    p = eo.payload(full, DAY, DAY + timedelta(days=1), "test")
    rows = [r for rs in p["zones"].values() for r in rs]
    ob = next(r for r in rows if r["kind"] == "ob" and r["derived_from"] and r["confirmed_ms"] > z.ms(DAY))
    fvg = next(r for r in rows if r["key"] == ob["derived_from"][0])
    before, at = ob["confirmed_ms"] // 1000 - 1, ob["confirmed_ms"] // 1000
    got = node("""const rows = P.p.zones[P.tf];
      const f = rows.find((r) => r.key === P.k);
      process.stdout.write(JSON.stringify([EZ.moveLabel(f, rows, P.b), EZ.moveLabel(f, rows, P.a),
        EZ.items(P.p, P.tf, P.a, ["OB"]).some((i) => i.z.kind === "fvg"), EZ.items(P.p, P.tf, P.a, []).length]));""",
               {"p": p, "tf": ob["tf"], "k": fvg["key"], "b": before, "a": at})
    assert got == [None, ob["attributes"]["break_label"], False, 0]


# ---- live --------------------------------------------------------------------------------------------------------------
from bots.tradegenome_sentinel.tests.test_sentinel_live_zones01 import independent_stream, run  # noqa: E402,F401


def test_live_serves_entry_zones_equal_to_an_independent_evaluation_of_the_recorded_stream(run):
    src, feed, clock, snap, T = run
    res = snap["entryzones"]
    assert src.ez_error is None and res is not None and res.view.T == T
    start = ez.window_start(T, src.history_start)
    want = ez.evaluate(independent_stream(feed, src), T, start)
    assert zs.rows(res.view) == zs.rows(want.view) and res.entries == want.entries
    p = src.live_view()["entryzones"]
    assert p["status"] == "ready" and p["as_of_ms"] == z.ms(T) and p["source"] == eo.LIVE_SOURCE
    assert snap["timing"]["entryzones_s"] >= 0
    day = datetime.combine(T.date(), datetime.min.time(), UTC)
    assert src.entryzones_day(day, day + timedelta(days=1))["window_start_ms"] == z.ms(start)
