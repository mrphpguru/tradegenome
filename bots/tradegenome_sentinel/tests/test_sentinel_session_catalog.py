"""The one session catalog (config/sessions.json, doc 75): Python, the viewer's JavaScript and Laravel's PHP give the same
session for every instant, daylight saving included; the catalog holds what the old copies held."""
from __future__ import annotations

import json
import random
import shutil
import subprocess
from datetime import UTC, date, datetime, timedelta
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import session_catalog as sc

REPO = Path(__file__).resolve().parents[3]
JS = REPO / "bots/tradegenome_sentinel/viewer/static/sessions.js"
PHP = REPO / "app/Domain/MarketData/Sessions/SessionCatalog.php"


def instants() -> list[int]:
    rng = random.Random(75)
    base = int(datetime(2026, 1, 1, tzinfo=UTC).timestamp())
    xs = [base + rng.randrange(0, 365 * 86400) // 60 * 60 for _ in range(3000)]
    for d in (datetime(2026, 3, 8, tzinfo=UTC), datetime(2026, 3, 29, tzinfo=UTC), datetime(2026, 10, 25, tzinfo=UTC), datetime(2026, 11, 1, tzinfo=UTC)):
        xs += [int((d + timedelta(minutes=30 * k)).timestamp()) for k in range(-48, 96)]  # every half hour around each DST change
    return xs


def test_python_session_of_examples():
    t = lambda *a: datetime(*a, tzinfo=UTC)  # noqa: E731
    assert sc.session_of(t(2026, 11, 13, 3, 0)) == "asia"        # 12:00 Tokyo
    assert sc.session_of(t(2026, 11, 13, 10, 0)) == "london"     # 10:00 London (GMT)
    assert sc.session_of(t(2026, 11, 13, 15, 0)) == "ldn_ny"     # 15:00 London, 10:00 New York
    assert sc.session_of(t(2026, 11, 13, 19, 0)) == "newyork"    # 14:00 New York
    assert sc.session_of(t(2026, 11, 13, 22, 30)) == "off"
    assert sc.session_of(t(2026, 7, 14, 12, 30)) == "ldn_ny"     # summer: 08:30 New York (EDT), 13:30 London (BST)
    assert sc.session_of(t(2026, 11, 14, 12, 0)) == "off"        # Saturday
    assert [sc.label(x) for x in sc.order()] == ["Asia", "London", "LDN/NY overlap", "NY", "After-hours"]


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_javascript_matches_python():
    xs = instants()
    script = ('const fs = require("fs"); globalThis.SESSION_CATALOG = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));'
              'const S = new Function(fs.readFileSync(process.argv[2], "utf8") + "; return Sessions;")();'
              'const xs = JSON.parse(fs.readFileSync(0, "utf8")); process.stdout.write(JSON.stringify(xs.map((s) => S.sessionOf(s))));')
    for market in (None, "nse", "mcx", "xau"):
        s2 = script.replace("S.sessionOf(s)", f"S.sessionOf(s, {json.dumps(market)})")
        got = json.loads(subprocess.run(["node", "-e", s2, str(sc.PATH), str(JS)], input=json.dumps(xs), capture_output=True,
                                        text=True, check=True).stdout)
        assert got == [sc.session_of(x * 1000, market) for x in xs], market


@pytest.mark.skipif(shutil.which("php") is None, reason="php not installed")
def test_php_matches_python():
    xs = instants()
    code = (f"require '{PHP}'; $xs = json_decode(stream_get_contents(STDIN), true);"
            "echo json_encode(array_map(fn($s) => \\App\\Domain\\MarketData\\Sessions\\SessionCatalog::sessionOf($s * 1000, MARKET), $xs));")
    for market in (None, "nse", "mcx", "MCX_FO"):
        c2 = code.replace("MARKET", "null" if market is None else repr(market))
        got = json.loads(subprocess.run(["php", "-r", c2], input=json.dumps(xs), capture_output=True, text=True, check=True).stdout)
        assert got == [sc.session_of(x * 1000, market) for x in xs], market


@pytest.mark.skipif(shutil.which("php") is None, reason="php not installed")
def test_php_default_market_hours():
    code = (f"require '{PHP}'; use App\\Domain\\MarketData\\Sessions\\SessionCatalog as C;"
            "echo json_encode([C::defaultOpen('nse'), C::defaultClose('nse'), C::defaultClose('mcx'), C::marketHours('NSE')['tz']]);")
    out = json.loads(subprocess.run(["php", "-r", code], capture_output=True, text=True, check=True).stdout)
    assert out == ["09:15:00", "15:30:00", "23:30:00", "Asia/Kolkata"]


def test_catalog_keeps_what_the_old_copies_held():
    from bots.tradegenome_sentinel.data import sessions as cme
    m = sc.market("cme")
    assert (m["daily_break"], m["tz"]) == (["17:00", "18:00"], "America/New_York")
    assert (cme.CLOSE.strftime("%H:%M"), cme.OPEN.strftime("%H:%M"), str(cme.NEW_YORK)) == ("17:00", "18:00", "America/New_York")
    assert sc.strategy_window("ngfvg_a")["start"] == "18:00" and sc.in_strategy_window("ngfvg_a", datetime(2026, 11, 13, 13, 0, tzinfo=UTC))


def test_indian_markets_use_their_fixed_sessions():
    ist = lambda *a: datetime(*a, tzinfo=__import__("zoneinfo").ZoneInfo("Asia/Kolkata"))  # noqa: E731
    assert [sc.session_of(ist(2026, 11, 13, h, m), "nse") for h, m in ((9, 5), (9, 20), (12, 0), (15, 0), (15, 45))] == \
        ["nse_pre", "nse_open", "nse_mid", "nse_close", "closed"]
    assert [sc.session_of(ist(2026, 11, 13, h, m), "mcx") for h, m in ((9, 0), (14, 0), (20, 0), (23, 40))] == \
        ["mcx_day", "mcx_europe", "mcx_us", "mcx_us"]  # 13 Nov: New York on standard time, MCX closes 23:55
    assert sc.session_of(ist(2026, 7, 14, 23, 40), "mcx") == "closed"  # July: New York on daylight saving, closes 23:30
    assert sc.session_of(ist(2026, 11, 14, 12, 0), "nse") == "closed"  # Saturday
    assert sc.session_of(ist(2026, 11, 13, 20, 0), "xau") == sc.session_of(ist(2026, 11, 13, 20, 0))  # CoinDCX gold: world
    assert [sc.label(x) for x in sc.order("mcx")] == ["India day", "Europe", "US evening", "Closed"]


def test_named_windows_follow_each_city_clock():
    """THUMB RULE (owner 17 Dec 2026): the builder's sessions come from the catalog. Pre-Tokyo (Globex range) and the
    Tokyo initial balance in New York time move an hour with US summer time; Tokyo has none."""
    from zoneinfo import ZoneInfo
    ny = "America/New_York"
    hm = lambda r, tz=ny: tuple(datetime.fromtimestamp(x / 1000, ZoneInfo(tz)).strftime("%H:%M") for x in r)  # noqa: E731
    assert hm(sc.resolve("pre_tokyo", date(2026, 12, 16), ny)) == ("18:00", "19:00")
    assert hm(sc.resolve("pre_tokyo", date(2026, 7, 15), ny)) == ("18:00", "20:00")
    assert hm(sc.resolve("tokyo_ib", date(2026, 12, 16), ny)) == ("19:00", "20:00")
    assert hm(sc.resolve("tokyo_ib", date(2026, 12, 16), ny, minutes=30)) == ("19:00", "19:30")
    assert hm(sc.resolve("nse_ib", date(2026, 12, 16), "Asia/Kolkata"), "Asia/Kolkata") == ("09:15", "10:15")
    assert hm(sc.resolve("mcx_session", date(2026, 7, 15), "Asia/Kolkata"), "Asia/Kolkata") == ("09:00", "23:30")
    assert sc.resolve("tokyo_ib", date(2026, 12, 19), ny) is None  # Saturday in New York: no Tokyo open starts then
    assert sc.resolve("pre_tokyo", date(2026, 12, 18), ny) is None  # Friday: no Globex open in the evening
    assert [w["id"] for w in sc.named_windows("nifty")] == ["nse_day", "nse_ib"]
    assert "pre_tokyo" in [w["id"] for w in sc.named_windows("xau")]


def test_the_overlap_is_one_window_everywhere():
    """named ldn_ny = world.overlap, on every weekday, also in the weeks when only one city is on summer time."""
    ov = sc.catalog()["world"]["overlap"]
    assert sc.named_window(ov["id"])["name"] == ov["name"]
    for k in range(365):
        d = date(2026, 1, 1) + timedelta(days=k)
        a, b = (sc.resolve(x, d, "America/New_York" if x == "newyork" else "Europe/London") for x in ov["of"])
        assert sc.resolve(ov["id"], d, "America/New_York") == ((max(a[0], b[0]), min(a[1], b[1])) if a and b else None)


@pytest.mark.skipif(shutil.which("php") is None, reason="php not installed")
def test_php_named_windows_match_python():
    days = [date(2026, 1, 1) + timedelta(days=k) for k in range(0, 365, 3)] + \
        [date(2026, m, d) for m, d in ((3, 7), (3, 8), (3, 9), (3, 28), (3, 29), (3, 30), (10, 24), (10, 25), (10, 31), (11, 1), (11, 2))]
    ids = [w["id"] for w in sc.named()["windows"]]
    zones = ["America/New_York", "Europe/London", "Asia/Kolkata", "Asia/Tokyo", "UTC"]
    cases = [(i, d.isoformat(), z, m) for i in ids for d in days for z in zones for m in (None, 30)]
    code = (f"require '{PHP}'; $cs = json_decode(stream_get_contents(STDIN), true);"
            "echo json_encode(array_map(fn($c) => \\App\\Domain\\MarketData\\Sessions\\SessionCatalog::resolve($c[0], $c[1], $c[2], $c[3]), $cs));")
    got = json.loads(subprocess.run(["php", "-r", code], input=json.dumps(cases), capture_output=True, text=True, check=True).stdout)
    want = [sc.resolve(i, datetime.fromisoformat(d).date(), z, m) for i, d, z, m in cases]
    assert [tuple(x) if x else None for x in got] == want
