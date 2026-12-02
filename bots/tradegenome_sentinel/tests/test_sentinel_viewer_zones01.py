"""Viewer zone-0.1 replay overlay (viewer/zones01_overlay.py + viewer/static/zones01.js; doc 30 Stage 1).

The server sends a day's zone-0.1 rows with their market instants and `known_at`; the page (zones01.js, run here in
Node) shows a row at t only when `at <= t` and `known_at <= t` and projects the state from the visible events. The
tests hold the page to the stream evaluation itself: at every instant where visibility can flip, the page's zones,
events, states, paused flags and unresolved minute equal `zones01_stream.evaluate(stream, t)` — on final data, with a
minute that arrives late, with one that never arrives (UNKNOWN), and with a withheld formation. Also: the G5 artifact
check on the real development scope, the sealed periods, overlap parity with `zones01.overlaps`, the lq-0.5 twin tag
(named, never merged) and the page wiring (own layer, off by default, replay clock unchanged by timeframe switches).
"""
from __future__ import annotations

import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.facts import zones01 as z, zones01_stream as zs
from bots.tradegenome_sentinel.tests.test_sentinel_zones01_stream import (
    DATA, END, FAST, G5_ROWS_SHA256, SECOND, START, at_deadline, delayed, instants, zone_by_key)
from bots.tradegenome_sentinel.viewer import zones01_overlay as zo

pytestmark = pytest.mark.slow  # full real-history proof: nightly + --slow (tests/conftest.py)

STATIC = Path(__file__).resolve().parents[1] / "viewer/static"
Z_JS, APP_JS, INDEX = STATIC / "zones01.js", STATIC / "app.js", STATIC / "index.html"
SERVER = Path(__file__).resolve().parents[1] / "viewer/server.py"
FAST_LABELS = [tf.label for tf in FAST]
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def node(body: str, payload: dict):
    """Run `body` with Z01 and the payload `P` defined; it writes JSON to stdout."""
    script = ('const Z01 = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Z01;")();\n'
              'const P = JSON.parse(require("fs").readFileSync(0, "utf8"));\n' + body)
    out = subprocess.run(["node", "-e", script, str(Z_JS)], input=json.dumps(payload), capture_output=True, text=True,
                         encoding="utf-8", check=True).stdout
    return json.loads(out)


def sec(t: datetime) -> int:
    assert t.microsecond == 0
    return int(t.timestamp())


def page_at(payload: dict, ts: list[int], tfs=FAST_LABELS) -> list[dict]:
    """The page's view at each t: {key: [state, events, paused]} and the unresolved minute."""
    return node(f"""
const out = P.ts.map((t) => {{
  const zs = {{}};
  for (const r of Z01.at(P.p, t, {{ tfs: {json.dumps(tfs)}, ended: true }}))
    zs[r.z.key] = [r.state, r.evs.map((e) => [e[0], e[1], e[2]]), r.paused !== null];
  const u = Z01.unresolved(P.p.holes, t);
  return {{ zs, u: u ? u.minute_ms : null }};
}});
process.stdout.write(JSON.stringify(out));""", {"p": payload, "ts": ts})


def expected_at(view: zs.View) -> dict:
    return {"zs": {k.zone.key: [k.state, [[e.event.kind, zo.ms(e.event.at), zo.ms(e.known_at)] for e in k.events],
                                k.observation_pending]
                   for rows in view.zones.values() for k in rows},
            "u": None if view.unresolved is None else zo.ms(view.unresolved)}


def assert_page_parity(stream: zs.Stream, marks: list[datetime]) -> zo.Overlay:
    """At every instant where visibility can flip near the marks, the page equals the stream evaluation at t."""
    ov = zo.evaluate(stream, END, "test", START, FAST)
    ts = [t for t in instants(ov.view, marks) if t.microsecond == 0]
    assert len(ts) > 20
    got = page_at(ov.day(START, END), [sec(t) for t in ts])
    for t, g in zip(ts, got):
        assert g == expected_at(zs.evaluate(stream, t, START, FAST)), t
    return ov


@pytest.fixture(scope="module")
def clean():
    return zo.evaluate(zs.final(DATA), END, "test", START, FAST)


@pytest.fixture(scope="module")
def target(clean):
    """A 5M zone with at least two events, the first at least 10 minutes after confirmation, ending before END."""
    return next(k for k in clean.view.zones["5M"] if len(k.events) >= 2
                and k.events[0].event.at - k.zone.confirmed_at >= timedelta(minutes=10)
                and k.events[-1].event.kind in z.TERMINAL and k.zone.confirmed_at > START + timedelta(hours=6))


# ---- payload ---------------------------------------------------------------------------------------------------------

def test_payload_rows_carry_market_times_known_at_and_all_events_and_final_data_has_no_holes(clean):
    p = clean.day(START, END)
    assert p["status"] == "ready" and p["layer"] == z.VERSION and p["params_hash"] == z.params_hash()
    assert p["holes"] == []
    assert list(p["zones"]) == FAST_LABELS
    for tf in FAST_LABELS:
        rows = {k.zone.key: k for k in clean.view.zones[tf]}
        assert [r["key"] for r in p["zones"][tf]] == list(rows)
        for r in p["zones"][tf]:
            k = rows[r["key"]]
            assert (r["kind"], r["tf"], r["side"], Decimal(r["top"]), Decimal(r["bottom"])) == \
                   (k.zone.kind, k.zone.tf, k.zone.side, k.zone.top, k.zone.bottom)
            assert (r["formed_ms"], r["confirmed_ms"], r["known_ms"]) == \
                   (zo.ms(k.zone.formed_at), zo.ms(k.zone.confirmed_at), zo.ms(k.known_at))
            assert r["expiry_ms"] == zo.ms(z.expiry_at(k.zone))
            assert r["events"] == [[e.event.kind, zo.ms(e.event.at), zo.ms(e.known_at), dict(e.event.attributes)]
                                   for e in k.events]


def test_a_day_holds_zones_confirmed_before_its_end_that_had_not_ended_a_day_before_its_start(clean):
    start = START + timedelta(days=2)
    end = start + timedelta(days=1)
    p = clean.day(start, end)
    for tf in FAST_LABELS:
        want = [k.zone.key for k in clean.view.zones[tf] if k.zone.confirmed_at < end
                and ((e := zo.Overlay.ended(k)) is None or e >= start - zo.ENDED_LOOKBACK)]
        assert [r["key"] for r in p["zones"][tf]] == want
        assert len(want) < len(clean.view.zones[tf])


def test_holes_list_missing_and_late_minutes_with_their_arrival_and_deadline(target):
    m = target.events[0].event.at - 3 * z.MINUTE
    late, gone = m + timedelta(hours=3), m + timedelta(hours=5)
    stream = delayed(DATA, {m: at_deadline(m, -timedelta(minutes=5)), late: timedelta(seconds=25), gone: None})
    holes = zo.evaluate(stream, END, "test", START, FAST).day(START, END)["holes"]
    assert holes == [[zo.ms(m), zo.ms(z.deadline(m) - timedelta(minutes=5)), zo.ms(z.deadline(m))],
                     [zo.ms(late), zo.ms(late + z.MINUTE + timedelta(seconds=25)), zo.ms(z.deadline(late))],
                     [zo.ms(gone), None, zo.ms(z.deadline(gone))]]


def test_days_after_the_development_scope_are_sealed_and_a_pending_or_failed_build_says_so(clean):
    after = zo.SCOPE_TO
    assert zo.replay_day(clean, None, after, after + timedelta(days=1)) == {"status": "sealed", "reason": zo.SEALED}
    assert zo.replay_day(None, None, after, after + timedelta(days=1))["status"] == "sealed"
    day = datetime(2026, 3, 3, tzinfo=UTC)
    assert zo.replay_day(None, None, day, day + timedelta(days=1)) == {"status": "pending", "error": None}
    assert zo.replay_day(None, "boom", day, day + timedelta(days=1)) == {"status": "error", "error": "boom"}
    assert zo.SCOPE_TO == datetime.fromisoformat("2026-06-24T00:00:00+05:30")


def test_the_replay_overlay_is_refused_when_its_rows_differ_from_the_accepted_artifact(monkeypatch):
    monkeypatch.setattr(zo, "SCOPE_TO", END)
    with pytest.raises(zo.OverlayRefused, match="differ from the accepted G5 artifact"):
        zo.replay(DATA, "0" * 64, START)
    import hashlib
    from bots.tradegenome_sentinel.research.zones01 import build as g5
    series, m1 = g5.series_and_m1(DATA, END, START)
    good = hashlib.sha256(g5.canonical(g5.rows(series, m1, END))).hexdigest()  # the artifact builder's own rows
    assert zo.replay(DATA, good, START).rows_sha256 == good


# ---- the page equals the stream evaluation at every instant (R5-X1 Option A) ---------------------------------------------

@need_node
def test_page_on_final_data_equals_evaluation_at_each_instant():
    assert_page_parity(zs.final(DATA), [START + timedelta(hours=30), START + timedelta(hours=50, minutes=3)])


@need_node
def test_page_with_a_late_minute_pauses_withholds_and_resumes_exactly_as_the_evaluation(target):
    m = target.events[0].event.at - 3 * z.MINUTE
    avail = z.deadline(m) - timedelta(minutes=5)
    ov = assert_page_parity(delayed(DATA, {m: at_deadline(m, -timedelta(minutes=5))}), [m, m + z.MINUTE, avail])
    p = ov.day(START, END)
    (before,) = page_at(p, [sec(avail - SECOND)], ["5M"])
    assert before["zs"][target.zone.key][2] is True and before["u"] == zo.ms(m)  # paused, unresolved
    assert all(e[1] < zo.ms(m + z.MINUTE) for e in before["zs"][target.zone.key][1])  # nothing after the hole yet
    (after,) = page_at(p, [sec(avail)], ["5M"])
    assert after["zs"][target.zone.key][2] is False and after["u"] is None


@need_node
def test_page_with_a_minute_missing_at_its_deadline_shows_the_zone_unknown_only_from_the_deadline(target):
    m = target.events[0].event.at - 3 * z.MINUTE
    Dm = z.deadline(m)
    ov = assert_page_parity(delayed(DATA, {m: None}), [m, Dm])
    p = ov.day(START, END)
    (just_before, at_d) = page_at(p, [sec(Dm - SECOND), sec(Dm)], ["5M"])
    assert just_before["zs"][target.zone.key][0] != z.UNKNOWN and just_before["zs"][target.zone.key][2] is True
    assert at_d["zs"][target.zone.key][0] == z.UNKNOWN and at_d["zs"][target.zone.key][2] is False
    assert at_d["zs"][target.zone.key][1][-1][:2] == [z.Z_GAP, zo.ms(Dm)]


@need_node
def test_page_never_shows_a_withheld_formation_before_its_known_at():
    k = next(k for k in zo.evaluate(zs.final(DATA), END, "t", START, FAST).view.zones["5M"]
             if k.zone.confirmed_at > START + timedelta(hours=8))
    u = k.zone.confirmed_at - z.MINUTE
    avail = z.deadline(u) - timedelta(minutes=10)
    ov = assert_page_parity(delayed(DATA, {u: at_deadline(u, -timedelta(minutes=10))}), [u, avail])
    assert zone_by_key(ov.view, k.zone.key).known_at == avail
    shown = page_at(ov.day(START, END), [sec(k.zone.confirmed_at), sec(avail - SECOND), sec(avail)], ["5M"])
    assert [k.zone.key in s["zs"] for s in shown] == [False, False, True]


# ---- overlap (§9) and the lq-0.5 twin ------------------------------------------------------------------------------------

@need_node
def test_page_overlap_equals_zones01_overlaps_for_every_pair_at_several_instants(clean):
    p = clean.day(START, END)
    rows = {k.zone.key: k for rs in clean.view.zones.values() for k in rs}
    ts = [START + timedelta(hours=h, minutes=7) for h in (20, 31, 44, 60)]
    got = node("""
const out = P.ts.map((t) => {
  const rows = Z01.at(P.p, t, { tfs: Z01.TFS, ended: true }), o = {};
  for (const a of rows) for (const b of rows) if (a.z.key < b.z.key) {
    const x = Z01.overlap(a.z, b.z, t);
    o[a.z.key + "|" + b.z.key] = x && [x.bottom, x.top, x.share_a, x.share_b];
  }
  return o;
});
process.stdout.write(JSON.stringify(out));""", {"p": p, "ts": [sec(t) for t in ts]})
    n_overlaps = 0
    for t, g in zip(ts, got):
        vis = sorted((k for k in rows.values() if k.zone.confirmed_at <= t and k.known_at <= t), key=lambda k: k.zone.key)
        assert len(g) == len(vis) * (len(vis) - 1) // 2
        for i, a in enumerate(vis):
            for b in vis[i + 1:]:
                ev = lambda k: tuple(e.event for e in k.events if e.event.at <= t and e.known_at <= t)
                want = z.overlaps(a.zone, ev(a), b.zone, ev(b), t)
                x = g[a.zone.key + "|" + b.zone.key]
                if want is None:
                    assert x is None
                else:
                    n_overlaps += 1
                    assert x == pytest.approx([float(want.bottom), float(want.top), float(want.share_a),
                                               float(want.share_b)], abs=1e-9)
    assert n_overlaps > 0


@need_node
def test_an_lq05_poi_with_the_same_anchor_is_named_as_a_twin_never_merged(clean):
    q = clean.view.zones["15M"][0].zone
    row = zo.row(clean.view.zones["15M"][0])
    iso = q.formed_at.isoformat()
    facts = [{"id": "lq-a", "kind": q.kind, "tf": "15M", "side": q.side, "formed_at": iso,
              "attributes": {"top": str(q.top), "bottom": str(q.bottom)}},
             {"id": "lq-b", "kind": q.kind, "tf": "1H", "side": q.side, "formed_at": iso,
              "attributes": {"top": str(q.top), "bottom": str(q.bottom)}}]
    out = node("process.stdout.write(JSON.stringify([Z01.twin(P.z, P.f), Z01.twin(P.z, P.f.slice(1)), "
               "Z01.twin(P.z, [{...P.f[0], attributes: {top: '1', bottom: '0'}}])]))", {"z": row, "f": facts})
    assert out[0] == {"id": "lq-a", "sameBounds": True, "top": str(q.top), "bottom": str(q.bottom)}
    assert out[1] is None
    assert out[2]["sameBounds"] is False


# ---- the real development scope ------------------------------------------------------------------------------------------

@pytest.fixture(scope="module")
def replay_overlay():
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.bars import Timeframe
    from bots.tradegenome_sentinel.data.loader import load_cache
    if not gate.CACHE_1M.exists():
        pytest.skip("the gated cache is not on this machine")
    # the accepted hash as recorded (G5 gate), not read from the untracked artifact file: a Git-only checkout has the
    # gated cache (tracked) but not storage/bot-sentinel/research/zones01/
    return zo.replay(load_cache(gate.CACHE_1M, Timeframe.M1).bars, G5_ROWS_SHA256)


@pytest.mark.skipif(not list(zo.g5.OUT.glob("zones_zone-0.1_*.json")), reason="the accepted G5 artifact file is local")
def test_the_viewer_reads_the_accepted_artifacts_hash_from_the_file_when_present():
    assert zo.accepted_rows_sha256() == G5_ROWS_SHA256


def test_the_development_replay_overlay_equals_the_accepted_g5_artifact(replay_overlay):
    assert replay_overlay.rows_sha256 == "f93151d8db9ecda4a95f90b9c57fb4bb09dd735a67b3cbb82c81ea4094086698"
    assert {tf: len(r) for tf, r in replay_overlay.view.zones.items()} == {"5M": 3673, "15M": 1099, "30M": 465, "1H": 215}
    assert replay_overlay.view.T == zo.SCOPE_TO and replay_overlay.holes == []


@need_node
def test_a_development_day_on_the_page_equals_the_visible_rows_and_projected_states(replay_overlay):
    start = datetime(2026, 3, 3, tzinfo=UTC)
    p = replay_overlay.day(start, start + timedelta(days=1))
    ts = [start + timedelta(minutes=37 * i) for i in range(39)]
    got = page_at(p, [sec(t) for t in ts], [tf.label for tf in z.ZONE_TFS])
    sent = {r["key"] for rs in p["zones"].values() for r in rs}
    shown = 0
    for t, g in zip(ts, got):
        want = {k.zone.key: [z.state_at(k.zone, tuple(e.event for e in k.events), t),
                             [[e.event.kind, zo.ms(e.event.at), zo.ms(e.known_at)] for e in k.events], False]
                for rs in zs.visible(replay_overlay.view, t).zones.values() for k in rs}
        assert g["u"] is None
        assert g["zs"] == {key: v for key, v in want.items() if key in sent}, t
        # a visible zone left out of the day's rows had ended more than a day before the day began
        assert all(v[0] in (z.INVALIDATED, z.EXPIRED, z.UNKNOWN) for key, v in want.items() if key not in sent)
        shown += len(g["zs"])
    assert shown > 100


# ---- page wiring --------------------------------------------------------------------------------------------------------

def _zone_section() -> str:
    s = APP_JS.read_text(encoding="utf-8")
    return s[s.index("// ---- zone-0.1 overlay"):s.index("// ---- Session / kill-zone")]


def test_the_page_loads_zones01_js_serves_it_and_draws_the_layer_on_its_own_canvas_under_the_candles():
    html = INDEX.read_text(encoding="utf-8")
    assert html.index('<script src="zones01.js">') < html.index('<script src="app.js">')
    assert '<canvas id="sessbg"></canvas><canvas id="zonebg"></canvas><div id="chart">' in html
    assert 'id="z01panel"' in html and "Nothing here is a trade signal" in html
    assert '"/zones01.js"' in SERVER.read_text(encoding="utf-8")
    state = SERVER.with_name("state.py").read_text(encoding="utf-8")  # the viewer's state (doc 92 step 3a)
    assert "zones01" in state.split("def day(")[1].split("def ")[0]


def test_the_layer_is_off_on_the_chart_by_default_uses_its_own_colours_and_never_touches_the_lq05_facts():
    sec_ = _zone_section()
    assert 'const Z01_DEFAULT = { on: false' in sec_
    assert "74,222,128" not in sec_ and "248,113,113" not in sec_ and "#4ade80" not in sec_  # lq-0.5 POI colours
    assert "S.day.facts.push" not in sec_ and "S.day.facts =" not in sec_  # the POI facts are only read (twin tag)
    app = APP_JS.read_text(encoding="utf-8")
    assert 'const isZone = (f) => f.kind === "fvg" || f.kind === "ob";' in app  # the lq-0.5 drawing is unchanged


def test_zone_display_reads_only_the_replay_clock_and_a_timeframe_switch_never_moves_it():
    sec_ = _zone_section()
    assert "Date.now" not in sec_ and "new Date()" not in sec_
    assert "S.asOf =" not in sec_
    assert re.search(r"Z01\.at\(zonePayload\(\), zoneClock\(\)", sec_)
    clock = sec_[sec_.index("function zoneClock()"):sec_.index("function zoneRows")]
    assert 'S.mode === "live" && p && p.as_of_ms ?' in clock and ": S.asOf;" in clock  # replay: the replay clock
    app = APP_JS.read_text(encoding="utf-8")
    body = app[app.index("function selectTf(label)"):app.index("function selectTfFromPanel")]
    assert "S.asOf" not in body and "render()" in body


@need_node
def test_zones01_js_defines_the_same_states_events_and_precedence_as_zones01():
    out = node("process.stdout.write(JSON.stringify({p: Z01.PRECEDENCE, t: Z01.TERMINAL, e: Z01.ENDED, "
               "n: Z01.NO_OVERLAP, tfs: Z01.TFS, v: Z01.VERSION}))", {})
    assert out["p"] == [[k, z.STATE_OF[k]] for k in (z.Z_INVALID, z.Z_EXPIRED, z.Z_GAP, z.Z_FULL, z.Z_PARTIAL, z.Z_TOUCH)]
    assert set(out["t"]) == set(z.TERMINAL)
    assert out["e"] == [z.INVALIDATED, z.EXPIRED, z.UNKNOWN]
    assert out["n"] == [z.PENDING, z.INVALIDATED, z.EXPIRED, z.UNKNOWN]
    assert out["tfs"] == [tf.label for tf in z.ZONE_TFS] and out["v"] == z.VERSION
