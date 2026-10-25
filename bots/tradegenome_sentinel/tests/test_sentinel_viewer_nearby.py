"""Facts near price (viewer/static/nearby.js, fnp-0.1): distance from the latest completed 1M close, deterministic
ordering, exact source-candle identity, missing-history handling, PDH/PDL containment, inferred event candles and the
replay causality of all of it. nearby.js runs in Node; source identity is checked against facts made by the unchanged
lq-0.5 builders on deterministic candles, with the candle's own prices as an independent oracle.
"""
from __future__ import annotations

import itertools
import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts
from bots.tradegenome_sentinel.facts.zones import zone_facts
from bots.tradegenome_sentinel.live.source import bar_row, fact_dict
from bots.tradegenome_sentinel.tests.test_sentinel_facts import noisy, series_from

STATIC = Path(__file__).resolve().parents[1] / "viewer" / "static"
NEARBY_JS = STATIC / "nearby.js"
NODE = shutil.which("node")
pytestmark = pytest.mark.skipif(NODE is None, reason="node not installed")

START, END = datetime(2026, 4, 6, 0, 0, tzinfo=UTC), datetime(2026, 4, 16, 0, 0, tzinfo=UTC)
TFS = {Timeframe.M1: "1M", Timeframe.M15: "15M", Timeframe.H1: "1H", Timeframe.H4: "4H"}


def node(payload, body: str):
    # evaluated as a classic script, as the browser loads it (the repo's package.json makes .js files ES modules)
    script = ('const N = new Function(require("fs").readFileSync(process.argv[1], "utf8") + "; return Nearby;")();'
              "const D = JSON.parse(require('fs').readFileSync(0, 'utf8'));"
              "const out = (x) => process.stdout.write(JSON.stringify(x));" + body)
    res = subprocess.run([NODE, "-e", script, str(NEARBY_JS)], input=json.dumps(payload), capture_output=True,
                         encoding="utf-8", text=True)
    assert res.returncode == 0, res.stderr
    return json.loads(res.stdout)


def sec(iso: str) -> int:
    return int(datetime.fromisoformat(iso).timestamp())


def bar(t: int, ct: int, o="1", h="1", lo="1", c="1", **kw):
    return {"t": t, "ct": ct, "o": o, "h": h, "l": lo, "c": c, "v": None, **kw}


def level(fid, price, confirmed="2026-04-14T08:00:00+00:00", formed="2026-04-14T05:00:00+00:00", side="buy_side",
          tf="1H", kind="liq.level", events=()):
    return {"id": fid, "kind": kind, "tf": tf, "side": side, "price": price, "formed_at": formed, "confirmed_at": confirmed,
            "confirmed_at_ms": sec(confirmed) * 1000, "derived_from": [], "attributes": {},
            "events": [{"kind": k, "at": a, "attributes": x} for k, a, x in events]}


def zone(fid, bottom, top, kind="fvg", side="bull", **kw):
    f = level(fid, str((float(bottom) + float(top)) / 2), kind=kind, side=side, **kw)
    f["attributes"] = {"top": top, "bottom": bottom}
    return f


# The page's own stateAt, so list() is exercised exactly as app.js calls it.
STATE_AT = "const ts = N.ts; " + re.search(r"function stateAt\(f, t\) \{.*?\n\}",
                                           (STATIC / "app.js").read_text(encoding="utf-8"), re.S).group(0) + ";"


# ---- distance, reference price, ordering ----------------------------------------------------------------------------

def test_signed_and_absolute_distance_and_zone_edges():
    out = node({"facts": [level("a", "4000.30"), level("b", "4000.10", side="sell_side"), level("c", "4000.20"),
                          zone("z_in", "4000.00", "4000.50"), zone("z_up", "4001.00", "4002.00"),
                          zone("z_dn", "3998.00", "3999.25", side="bear")]},
               'const r = N.units("4000.20"); out(D.facts.map((f) => [f.id, N.distance(f, r)]));')
    d = dict(out)
    assert d["a"] == {"signed": 10_000_000, "abs": 10_000_000, "inside": False, "where": "above"}
    assert d["b"] == {"signed": -10_000_000, "abs": 10_000_000, "inside": False, "where": "below"}
    assert d["c"]["signed"] == 0 and d["c"]["where"] == "at"
    assert d["z_in"] == {"signed": 0, "abs": 0, "inside": True, "where": "inside"}
    assert d["z_up"]["signed"] == 80_000_000  # to the nearest edge (bottom 4001.00), not the midpoint
    assert d["z_dn"]["signed"] == -95_000_000  # to the top 3999.25


def test_reference_is_the_latest_completed_1m_close_and_ignores_forming_and_future_candles():
    t0 = sec("2026-04-14T10:00:00+00:00")
    day = {"bars": {"1M": [bar(t0 + 60 * i, t0 + 60 * (i + 1), c=f"40{i:02d}.5") for i in range(10)] +
                    [bar(t0 + 600, t0 + 660, c="9999", forming=True)],
                    "15M": [bar(t0 - 900, t0, c="1234")], "4H": [bar(t0 - 14400, t0, c="5678")]}}
    out = node(day, f'out([{t0 + 300}, {t0 + 330}, {t0 + 700}, {t0 - 1}].map((a) => N.refPrice(D, a)));')
    assert [r and r["price"] for r in out] == ["4004.5", "4004.5", "4009.5", None]
    assert out[0]["ct"] == t0 + 300  # never the forming 9999, never a higher-timeframe close


def test_tie_order_is_deterministic_whatever_the_input_order():
    facts = [level("id-b", "4001.00", confirmed="2026-04-14T08:00:00+00:00"),
             level("id-a", "4001.00", confirmed="2026-04-14T08:00:00+00:00"),
             level("id-c", "3999.00", side="sell_side", confirmed="2026-04-14T09:00:00+00:00"),
             level("id-d", "4001.00", tf="4H", confirmed="2026-04-14T08:00:00+00:00"),
             level("id-e", "4000.50", confirmed="2026-04-14T07:00:00+00:00")]
    t = sec("2026-04-14T10:00:00+00:00")
    orders = node({"perms": [list(p) for p in itertools.permutations(facts)], "t": t},
                  STATE_AT + 'const ref = {u: N.units("4000.00")};'
                  'out(D.perms.map((fs) => N.list(fs, ref, D.t, stateAt, null).rows.map((r) => r.f.id)));')
    assert all(o == orders[0] for o in orders)
    # |0.50| first; then the |1.00| tie: most recently confirmed (c), then tf 1H before 4H, then id a before b
    assert orders[0] == ["id-e", "id-c", "id-a", "id-b", "id-d"]


def test_order_is_recomputed_when_the_reference_moves_and_filters_and_cap_apply():
    facts = [level("hi", "4005"), level("lo", "3990", side="sell_side"), zone("z", "4001", "4002", kind="ob")]
    t = sec("2026-04-14T10:00:00+00:00")
    out = node({"facts": facts, "t": t}, STATE_AT + '''
      const L = (p, f, cap) => N.list(D.facts, {u: N.units(p)}, D.t, stateAt, f, cap).rows.map((r) => r.f.id);
      out({at4000: L("4000"), at3992: L("3992"), above: L("4000", {side: "above"}), below: L("4000", {side: "below"}),
           noZones: L("4000", {groups: {zone: false}}), cap1: L("4000", null, 1), none: N.list(D.facts, null, D.t, stateAt).rows});''')
    assert out["at4000"] == ["z", "hi", "lo"] and out["at3992"] == ["lo", "z", "hi"]
    assert out["above"] == ["z", "hi"] and out["below"] == ["lo"] and out["noZones"] == ["hi", "lo"]
    assert out["cap1"] == ["z"] and out["none"] == []


# ---- Live / Replay parity -------------------------------------------------------------------------------------------

def test_live_view_and_replay_day_give_the_same_reference_at_the_same_instant():
    from bots.tradegenome_sentinel.tests.test_sentinel_live import live_source
    now = datetime(2026, 4, 15, 6, 0, 30, tzinfo=UTC)
    src, feed, *_ = live_source(now, end=now + timedelta(minutes=1))
    feed.poll()
    snap = src.rebuild()
    live = src.live_view()
    day = src.day(datetime(2026, 4, 15, tzinfo=UTC), datetime(2026, 4, 16, tzinfo=UTC))
    asof = int(snap["asof"].timestamp())
    assert live["asof"] == asof
    out = node({"live": live, "day": day, "asof": asof},
               'out([N.refPrice(D.live, D.asof), N.refPrice(D.day, D.asof)]);')
    m1 = src.merged_m1()
    last = m1[max(m1)]
    assert out[0] == out[1] and out[0]["price"] == str(last.close) and out[0]["t"] == int(last.opened_at.timestamp())


# ---- exact source identity on real builder output -------------------------------------------------------------------

@pytest.fixture(scope="module")
def built():
    series = series_from(noisy(START, END), START, END)
    with definition.active(definition.LQ05):
        facts = [fact_dict(f) for f in liquidity_facts(series) + zone_facts(series)]
    bars = {label: [bar_row(e.opened_at, e.closes_at, e.bar) for e in series[tf].entries if e.valid]
            for tf, label in TFS.items()}
    return facts, bars


def resolve(facts, bars, asof, ids=None):
    return node({"facts": facts, "bars": bars, "asof": asof, "ids": ids},
                'const day = {bars: D.bars, facts: D.facts};'
                'out(D.facts.filter((f) => !D.ids || D.ids.includes(f.id)).map((f) => {'
                '  const r = N.sources(f, day, D.asof, D.facts); return {id: f.id, r, target: N.locateTarget(r)}; }));')


def test_every_source_candle_is_the_exact_candle_and_its_prices_agree_with_the_fact(built):
    facts, bars = built
    asof = int(END.timestamp())
    kinds = {f["kind"] for f in facts}
    assert {"liq.level", "liq.pool", "liq.pdh", "liq.pdl", "fvg", "ob"} <= kinds
    by = {f["id"]: f for f in facts}
    for x in resolve(facts, bars, asof):
        f, r = by[x["id"]], x["r"]
        assert r["status"] == "ok"
        src, conf = r["source"], r["confirm"]
        assert src["status"] == "exact" and src["bar"]["t"] == sec(f["formed_at"]), f["id"]
        assert conf["status"] == "exact" and conf["bar"]["ct"] == sec(f["confirmed_at"]), f["id"]
        assert src["tf"] == ("1M" if f["kind"] in ("liq.pdh", "liq.pdl") else f["tf"])
        if f["kind"] in ("liq.level", "liq.pdh", "liq.pdl", "ob"):
            assert src["check"]["ok"], (f["kind"], f["id"])  # the candle's own high/low/range is the fact
        if f["kind"] == "fvg":
            assert r["first"]["status"] == "inferred" and r["first"]["edgesMatch"], f["id"]
            assert r["first"]["contiguous"] == (not f["attributes"]["spans_closure"]), f["id"]
        if f["kind"] == "liq.pool":
            assert src["bar"]["t"] == min(sec(by[m]["formed_at"]) for m in f["derived_from"])
            assert all(m["source"]["status"] == "exact" for m in r["members"])
        assert x["target"] == {"tf": src["tf"], "t": src["bar"]["t"], "kind": "source"}


def test_a_missing_source_candle_is_reported_and_never_replaced_by_a_nearby_one(built):
    facts, bars = built
    f = next(x for x in facts if x["kind"] == "liq.level" and x["tf"] == "1H")
    t = sec(f["formed_at"])
    holed = {**bars, "1H": [b for b in bars["1H"] if b["t"] != t]}
    x = resolve(facts, holed, int(END.timestamp()), [f["id"]])[0]
    assert x["r"]["source"]["status"] == "missing" and "no valid 1H candle opens" in x["r"]["source"]["reason"]
    assert "bar" not in x["r"]["source"] and x["target"] is None


def test_sources_before_the_loaded_window_are_reported_as_outside_history(built):
    facts, bars = built
    cut = int(datetime(2026, 4, 13, tzinfo=UTC).timestamp())
    windowed = {tf: [b for b in bs if b["t"] >= cut] for tf, bs in bars.items()}
    old = [f for f in facts if f["kind"] in ("liq.level", "fvg", "ob") and sec(f["formed_at"]) < cut]
    assert old
    for x in resolve(facts, windowed, int(END.timestamp()), [f["id"] for f in old]):
        assert x["r"]["source"]["status"] == "missing" and x["r"]["source"]["reason"].startswith("before the loaded")
        assert x["r"]["source"]["loadedFrom"] == min(b["t"] for b in windowed[x["r"]["source"]["tf"]])
        assert x["target"] is None


def test_pdh_pdl_minute_not_loaded_uses_only_a_verified_containing_1h_candle(built):
    facts, bars = built
    pds = [f for f in facts if f["kind"] in ("liq.pdh", "liq.pdl")]
    no_1m = {**bars, "1M": [b for b in bars["1M"] if b["t"] >= int(END.timestamp()) - 4 * 3600]}
    for x in resolve(facts, no_1m, int(END.timestamp()), [f["id"] for f in pds]):
        f, r = next(p for p in pds if p["id"] == x["id"]), x["r"]
        m = sec(f["formed_at"])
        assert r["source"]["status"] == "missing"
        c = r["containing"]
        assert c["status"] == "containing" and c["tf"] == "1H" and c["bar"]["t"] <= m and m + 60 <= c["bar"]["ct"]
        ext = float(c["bar"]["h"] if f["kind"] == "liq.pdh" else c["bar"]["l"])
        assert (ext >= float(f["price"])) if f["kind"] == "liq.pdh" else (ext <= float(f["price"]))
        assert x["target"] == {"tf": "1H", "t": c["bar"]["t"], "kind": "containing"}
    no_1h = {**no_1m, "1H": []}
    for x in resolve(facts, no_1h, int(END.timestamp()), [pds[0]["id"]]):
        assert x["r"]["containing"]["status"] == "missing" and x["target"] is None


# ---- events (D6) ----------------------------------------------------------------------------------------------------

def test_taken_is_exact_from_its_recorded_minute_and_other_event_candles_are_labelled_inferred(built):
    facts, bars = built
    asof = int(END.timestamp())
    f = next(x for x in facts if [e["kind"] for e in x["events"]][:2] == ["taken", "sweep"])
    g = next(x for x in facts if any(e["kind"] in ("expired", "pooled") for e in x["events"]))
    out = node({"fs": [f, g], "bars": bars, "asof": asof},
               'out(D.fs.map((f) => f.events.map((e) => [e.kind, N.eventCandle(f, e, {bars: D.bars}, D.asof)])));')
    ev = dict(out[0])
    assert ev["taken"]["status"] == "exact" and ev["taken"]["basis"] == "recorded minute_utc"
    assert ev["taken"]["bar"]["t"] == sec(f["events"][0]["attributes"]["minute_utc"])
    assert ev["sweep"]["status"] == "inferred" and ev["sweep"]["tf"] == "15M" and "from the definition" in ev["sweep"]["basis"]
    assert ev["sweep"]["bar"]["ct"] == sec(f["events"][1]["at"])
    timed = [c for k, c in out[1] if k in ("expired", "pooled")]
    assert timed and all(c["status"] == "none" for c in timed)


# ---- multiple facts per candle and replay causality ----------------------------------------------------------------

def test_facts_sharing_a_candle_are_listed_only_once_confirmed():
    formed = "2026-04-14T05:00:00+00:00"
    a = level("a", "4005", formed=formed, confirmed="2026-04-14T08:00:00+00:00")
    b = level("b", "3990", side="sell_side", formed=formed, confirmed="2026-04-14T08:00:00+00:00")
    c = zone("c", "3995", "3996", formed=formed, confirmed="2026-04-14T07:00:00+00:00")
    later = zone("later", "3993", "3994", kind="ob", formed=formed, confirmed="2026-04-14T11:00:00+00:00")
    out = node({"facts": [a, b, c, later], "t1": sec("2026-04-14T09:00:00+00:00"), "t2": sec("2026-04-14T11:00:00+00:00")},
               'out([D.t1, D.t2].map((t) => N.shared(D.facts[0], D.facts, t)));')
    assert sorted(out[0]["formed"]) == ["b", "c"] and out[0]["confirmed"] == ["b"]  # `later` is not known at 09:00
    assert sorted(out[1]["formed"]) == ["b", "c", "later"]


def test_nothing_is_resolved_or_listed_before_it_is_known_at_the_replay_time(built):
    facts, bars = built
    f = next(x for x in facts if x["kind"] == "fvg" and len(x["events"]) >= 2)
    conf, first_ev = sec(f["confirmed_at"]), sec(f["events"][0]["at"])
    out = node({"f": f, "facts": facts, "bars": bars, "t": [conf - 1, conf, first_ev - 1]}, STATE_AT + '''
      const day = {bars: D.bars, facts: D.facts};
      out(D.t.map((t) => ({src: N.sources(D.f, day, t, D.facts).status,
        listed: N.list(D.facts, N.refPrice(day, t), t, stateAt, null, 1e9).rows.some((r) => r.f.id === D.f.id),
        ev: N.eventCandle(D.f, D.f.events[0], day, t), closed: N.closedBars(day, "1M", t).every((b) => b.ct <= t)})));''')
    assert out[0]["src"] == "pending" and not out[0]["listed"] and out[0]["ev"] is None
    assert out[1]["src"] == "ok"
    assert out[2]["ev"] is None and all(o["closed"] for o in out)


# ---- the page uses it ---------------------------------------------------------------------------------------------

def test_the_page_loads_nearby_js_and_keeps_its_single_marker_merge():
    html = (STATIC / "index.html").read_text(encoding="utf-8")
    app = (STATIC / "app.js").read_text(encoding="utf-8")
    server = (STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert html.index('src="/candidates.js"') < html.index('src="/nearby.js"') < html.index('src="/app.js"')
    assert '"/nearby.js"' in server
    assert "Nearby.refPrice(S.day, S.asOf)" in app and "shown[shown.length - 1].c" not in app
    assert app.count("candles.setMarkers(") == 1
    for el in ("nearref", "nf-side", "nf-tf", "nf-state", "facts", "detail"):
        assert f'id="{el}"' in html, el
    panel = html[html.index("<span>Facts near price</span>"):html.index("<h2>Fact inspector</h2>")]  # doc 37: title with ⓘ / ⚙
    added = app[app.index("// Facts near price (nearby.js)"):app.index("// Event markers on the bar")] + \
        app[app.index('$("nearref").innerHTML'):app.index('$("detail").innerHTML = detail(')] + \
        app[app.index("// ---- Source-candle navigation"):app.index("function initNearby()")]
    text = (NEARBY_JS.read_text(encoding="utf-8") + panel + added).lower()
    for word in ("probab", "chance", "likely", "will be touched", "next touch", "will touch"):
        assert word not in text, word
