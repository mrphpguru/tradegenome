"""strategies/live_diff.py (plan step 4, owner 24 Dec 2026): the read-only own-vs-library comparisons leave every live
module as it was, and "own" is exactly the live past()."""
from __future__ import annotations

import math
from datetime import UTC, datetime

from bots.tradegenome_sentinel.alerts import asiabo, newsbr
from bots.tradegenome_sentinel.marks import indicators
from bots.tradegenome_sentinel.strategies import live_diff

MIN = 60_000
T0 = int(datetime(2026, 11, 2, tzinfo=UTC).timestamp() * 1000)


def wave(days: int = 20) -> dict:
    m = {}
    for i in range(days * 1440):
        x = 4000 + 30 * math.sin(i / 700) + 8 * math.sin(i / 97)
        m[T0 + i * MIN] = (x, x + 1.5 + (i % 7) / 4, x - 1.5 - (i % 5) / 4, x + 0.3)
    return m


def _m15(m: dict) -> list[tuple]:
    agg: dict[int, list[float]] = {}
    for t in sorted(m):
        o, h, lo, c = m[t]
        k = t - t % asiabo.M15
        r = agg.get(k)
        agg[k] = [o, h, lo, c] if r is None else [r[0], max(r[1], h), min(r[2], lo), c]
    return [tuple(agg[k]) for k in sorted(agg)]


def taken(rows):
    return [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]


def test_asia_box_comparison_swaps_only_its_ema_and_atr_arrays():
    m = wave()
    _, markets, variants, _, past = live_diff.STRATEGIES["asiabo"]
    assert markets == ["xau"]
    own_prep = asiabo.prep
    v = dict(variants(asiabo))
    a, b, c = own_prep(m), v["lib_ema"]["prep"](m), v["lib_all"]["prep"](m)
    assert asiabo.prep is own_prep
    assert [k for k in a if k not in ("ema15", "atr15") and a[k] != b[k]] == [] and a["atr15"] == b["atr15"]
    assert a["ema15"] == b["ema15"] and a["atr15"] == c["atr15"]  # live = the library EMA + ATR (owner's yes 24 Dec)
    w = indicators.warm("atr", asiabo.ATR_N)
    lib = indicators.atr(*[[x[i] for x in _m15(m)] for i in (1, 2, 3)], asiabo.ATR_N)
    assert a["atr15"][w:] == lib[w:] and a["atr15"][w - 2] is not None  # the rule's own value only before the warm-up
    runs = {n: live_diff._run(asiabo, p, m, asiabo.settings_of(None), 30, "xau", past) for n, p in variants(asiabo)}
    assert asiabo.prep is own_prep and set(runs) == {"own", "lib_ema", "lib_all"}
    assert runs["own"] == taken(asiabo.past(m, asiabo.settings_of(None), 30)["setups"])


def test_news_bracket_comparison_reads_the_library_wilder_atr_over_every_candle_before_the_release(monkeypatch):
    m = newsbr.floats({t: v for t, v in wave(12).items()})
    t0 = T0 + 10 * 86_400_000 + 13 * 3_600_000 + 30 * MIN
    monkeypatch.setattr(newsbr, "events", lambda *a, **k: [(t0, "us_cpi")])
    _, markets, variants, _, past = live_diff.STRATEGIES["newsbr"]
    assert markets == ["xau", "xag"]
    own = newsbr.atr15
    lib = dict(variants(newsbr))["lib_all"]["atr15"]
    ks = sorted({t - t % newsbr.M15 for t in m if t < t0 - t0 % newsbr.M15})
    bars = [[m[t] for t in sorted(m) if t - t % newsbr.M15 == k] for k in ks]
    want = indicators.atr([max(x[1] for x in b) for b in bars], [min(x[2] for x in b) for b in bars], [b[-1][3] for b in bars])[-1]
    assert abs(lib(m, t0) - want) < 1e-9 and abs(own(m, t0) - want) < 1e-9 and newsbr.own_atr15(m, t0) is not None
    runs = {n: live_diff._run(newsbr, p, m, newsbr.settings_of(None), 30, "xau", past) for n, p in variants(newsbr)}
    assert newsbr.atr15 is own and set(runs) == {"own", "lib_all"}
    assert runs["own"] == taken(newsbr.past(m, newsbr.settings_of(None), 30, market="xau")["setups"])


def test_rsi_52_32_comparison_uses_the_library_warm_up():
    from bots.tradegenome_sentinel.alerts import rsi5232 as R
    bars = [{"close_ms": T0 + i * 3_600_000, "close": 100 + 10 * math.sin(i / 9)} for i in range(400)]
    w = indicators.warm("rsi", R.RSI_LEN)
    late = [x for x in R.signals(bars, warm=100) if x["ms"] >= bars[w]["close_ms"]]
    assert w == 140 and [x for x in R.signals(bars) if x["ms"] >= bars[w]["close_ms"]] == late
    assert R.signals(bars) == R.signals(bars, warm=w)  # live = the library warm-up (owner's yes 24 Dec)


def test_trend_line_comparison_swaps_only_where_the_line_comes_from():
    """PA-9: F1 as it runs live, and the same rule on the Mark Library's lines; every library signal is a break event."""
    from bots.tradegenome_sentinel.alerts import trend200
    from bots.tradegenome_sentinel.marks import structure
    m, own = wave(30), trend200.signals
    _, _, variants, _, past = live_diff.STRATEGIES["trend200"]
    v = dict(variants(trend200))
    P = trend200.prep(m)
    rows = list(zip(P["t15"], P["O15"], P["H15"], P["L15"], P["C15"]))
    got = structure.trend_lines(rows, swing=indicators.settings("trendline")["swing"])
    sig = v["lib_line"]["signals"](P)
    assert sig and {(s["t"], s["side"]) for s in sig} == {(e["i"], e["side"]) for e in got["events"] if e["kind"] == "break"}
    for s in sig:
        assert s["line"]["p1"] < s["line"]["anchor"] < s["t"] and (P["C15"][s["t"]] - s["line"]["a"]) * s["side"] > 0
    runs = {n: live_diff._run(trend200, p, m, trend200.settings_of(None), 40, "xau", past) for n, p in variants(trend200)}
    assert trend200.signals is own and runs["own"] == taken(trend200.past(m, trend200.settings_of(None), 40)["setups"])
