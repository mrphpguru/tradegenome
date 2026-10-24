"""Alerts (34_ALERTS.md): price / zone rules, one fire per move, re-arming, setups from the tracker's records, the
one-writer storage split and the session switch. Fake candles and a fake tracker folder; no network, no popups."""
import json
from dataclasses import replace
from datetime import UTC, datetime, timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel.alerts import __main__ as loop
from bots.tradegenome_sentinel.alerts import engine, store

T0 = datetime(2026, 10, 26, 10, 0, tzinfo=UTC)  # Monday, market open
MS = int(T0.timestamp() * 1000)


def c(i, high, low, close, complete=True):
    return engine.Candle(MS + i * 60_000, Decimal(high), Decimal(low), Decimal(close), complete)


def price_alert(level, direction, repeat=False):
    return {"id": "a1", "kind": "price", "level": level, "direction": direction, "repeat": repeat,
            "created_utc": T0.isoformat(), "price_at_create": "100"}


def test_price_alert_fires_once_on_the_candle_that_reaches_it():
    a = price_alert("101", "above")
    fired, st = engine.step(a, None, [c(0, "100.5", "99.8", "100.2"), c(1, "101.2", "100.1", "100.9")])
    assert fired.open_ms == MS + 60_000 and not st["armed"]
    again, st = engine.step(a, st, [c(1, "101.2", "100.1", "100.9"), c(2, "101.5", "100.8", "101.1")])
    assert again is None  # disarmed: the same move never fires twice
    assert "GOLD reached 101.00 ↑ (high 101.20)" in engine.price_text("GOLD", a, fired, 2)


def test_below_alert_and_the_forming_candle():
    a = price_alert("99", "below")
    fired, st = engine.step(a, None, [c(0, "100", "98.9", "99.5", complete=False)])
    assert fired is not None and st["cursor_ms"] < MS  # fired on the forming candle; the cursor waits for it to close


def test_a_repeating_alert_re_arms_only_after_price_closes_back():
    a = price_alert("101", "above", repeat=True)
    fired, st = engine.step(a, None, [c(0, "101.1", "100", "101.05")])
    assert fired
    none, st = engine.step(a, st, [c(1, "101.3", "100.9", "101.2")])
    assert none is None and not st["armed"]  # still above: no new alert
    _, st = engine.step(a, st, [c(2, "101", "100.2", "100.5")])
    assert st["armed"]  # closed back below the level
    again, st = engine.step(a, st, [c(3, "101.4", "100.4", "101.3")])
    assert again.open_ms == MS + 3 * 60_000


def test_candles_before_the_alert_was_created_never_count():
    a = price_alert("101", "above") | {"created_utc": (T0 + timedelta(minutes=5)).isoformat()}
    fired, _ = engine.step(a, None, [c(0, "105", "100", "104")])
    assert fired is None


def test_zone_alert_waits_until_price_has_left_a_zone_it_was_created_in():
    z = {"key": "k", "tf": "15M", "kind": "ob", "side": "bull", "top": "3.162", "bottom": "3.150"}
    inside = {"id": "z1", "kind": "zone", "zone": z, "repeat": False, "created_utc": T0.isoformat(), "price_at_create": "3.155"}
    fired, st = engine.step(inside, None, [c(0, "3.160", "3.152", "3.158")])
    assert fired is None and not st["armed"]
    _, st = engine.step(inside, st, [c(1, "3.175", "3.165", "3.170")])  # left the zone
    fired, st = engine.step(inside, st, [c(2, "3.168", "3.160", "3.161")])
    assert fired and "NATGAS entered 15M OB 3.150–3.162" in engine.zone_text("NATGAS", inside, fired, 3)


def rec(i, tf="15M", passes=True, late=False):
    close = T0 + timedelta(minutes=15 * i)
    seen = close + timedelta(minutes=20 if late else 1)
    return {"id": f"{tf}|z{i}|{i}", "tf": tf, "side": "long", "entry": "3.163", "stop": "3.148",
            "close_utc": close.isoformat().replace("+00:00", "Z"), "first_seen_utc": seen.isoformat().replace("+00:00", "Z"),
            "zone": {"kind": "ob", "top": "3.162", "bottom": "3.150"}, "versions": {"chain": "stagea-0.2"},
            "passes": {"stagea-0.2": passes, "stagea-0.1": True}}


@pytest.fixture
def market(tmp_path, monkeypatch):
    sent = []
    monkeypatch.setattr(loop.notify, "send", lambda title, text, url, channels=("toast", "telegram"):
                        sent.append(text) or {"toast": "shown", "telegram": "off"})
    m = replace(store.MARKETS["natgas"], tracker=tmp_path / "tracker")
    m.tracker.mkdir()
    return m, tmp_path / "alerts", sent


def write_tracker(m, recs):
    with open(m.tracker / f"{T0:%Y-%m-%d}.jsonl", "a", encoding="utf-8") as f:
        for r in recs:
            f.write(json.dumps(r) + "\n")


class NoFetch:
    def __call__(self, *a):
        raise AssertionError("no price fetch expected")


def test_setup_alerts_new_page_rule_passes_on_switched_on_timeframes_only(market):
    m, root, sent = market
    write_tracker(m, [rec(0)])
    st = loop.initial_state(m)  # the existing record is not alerted when the loop starts
    write_tracker(m, [rec(1), rec(2, tf="5M"), rec(3, passes=False), rec(4, late=True)])
    st = loop.pass_market(m, st, T0 + timedelta(hours=2), NoFetch(), root)
    assert sent == [engine.setup_text("NATGAS", rec(1), 3)]
    assert sent[0].startswith("NATGAS 15M · ▲ LONG setup · valid rejection at OB 3.150–3.162 · entry 3.163 · stop 3.148")
    kinds = [(r["kind"], r["notified"]) for r in store.fired(m, root)]
    assert kinds == [("setup", {"toast": "shown", "telegram": "off"}), ("setup", {"skipped": "late"})]  # late: recorded only
    loop.pass_market(m, st, T0 + timedelta(hours=2), NoFetch(), root)
    assert len(sent) == 1  # nothing twice


def test_price_alert_through_the_loop_and_the_one_writer_split(market):
    m, root, sent = market
    a = store.add(m, {"kind": "price", "level": "3.200"}, "3.150", root)
    assert a["direction"] == "above"
    payload = {"data": [{"time": MS + 60_000, "open": 3.19, "high": 3.205, "low": 3.19, "close": 3.2, "volume": 1}]}
    fetch = lambda *x: type("F", (), {"payload": payload, "error": None})()  # noqa: E731
    a_created = a | {"created_utc": T0.isoformat()}
    d = store.load(m, root)
    d["alerts"] = [a_created]
    store._write(store.folder(m, root) / "alerts.json", d)
    before = (store.folder(m, root) / "alerts.json").read_text()
    st = loop.pass_market(m, {"setups_seen": [], "alerts": {}}, T0 + timedelta(minutes=3), fetch, root)
    assert sent == ["NATGAS reached 3.200 ↑ (high 3.205) · 15:31 IST"]
    assert (store.folder(m, root) / "alerts.json").read_text() == before  # the loop never writes the page's file
    v = store.view(m, root)
    assert not v["alerts"][0]["active"] and v["fired"][0]["alert_id"] == a["id"]
    loop.pass_market(m, st, T0 + timedelta(minutes=4), fetch, root)
    assert len(sent) == 1  # one-time: done


def test_off_session_price_alerts_wait_and_settings_are_validated(market):
    m, root, sent = market
    store.add(m, {"kind": "price", "level": "3.2"}, "3.1", root)
    saturday = datetime(2026, 10, 24, 12, 0, tzinfo=UTC)
    loop.pass_market(m, {"setups_seen": [], "alerts": {}}, saturday, NoFetch(), root)  # session only: no fetch
    s = store.set_settings(m, {"setup_tfs": ["15M", "4H", "5M"], "sound": False}, root)
    assert s == {"setup_tfs": ["5M", "15M"], "sound": False, "session_only": True}
    assert store.load(store.MARKETS["xau"], root)["settings"]["setup_tfs"] == ["5M"]  # owner defaults: gold 5M
    assert store.load(m, tmpdir_root := root / "fresh")["settings"]["setup_tfs"] == ["15M"] and tmpdir_root
    with pytest.raises(ValueError):
        store.add(m, {"kind": "price", "level": "abc"}, "3.1", root)
    with pytest.raises(ValueError):
        store.add(m, {"kind": "price", "level": "3.1"}, None, root)
    assert store.delete(m, store.load(m, root)["alerts"][0]["id"], root) and not store.load(m, root)["alerts"]


def test_messages_state_facts_not_instructions():
    texts = [engine.setup_text("GOLD", rec(1), 2), engine.price_text("GOLD", price_alert("101", "above"), c(0, "101.2", "100", "101"), 2)]
    for t in texts:
        assert not any(w in t.lower() for w in ("buy now", "sell now", "enter now", "you should", "take the trade"))


def test_the_page_wires_the_panel_the_arm_button_and_the_chart_click():
    from pathlib import Path
    static = Path(__file__).resolve().parents[1] / "viewer" / "static"
    html, app = (static / "index.html").read_text(encoding="utf-8"), (static / "app.js").read_text(encoding="utf-8")
    assert all(f'id="{i}"' in html for i in ("alpanel", "alout", "alertArm", "alertbanner"))
    assert "chart.subscribeClick((p) => { if (!alertClick(p)) selectCandle(p); });" in app  # armed click → alert, else select
    assert "initAlerts();" in app and "setInterval(loadAlerts, 10000)" in app
    assert "S.hoverBoxes.push({ x, y, w, h, tip: o.tip, zone: o.zone || null });" in app  # zone boxes are clickable targets
