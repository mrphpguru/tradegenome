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
    monkeypatch.setattr(loop.notify, "send", lambda title, text, url, channels=("toast", "telegram"), buttons=None:
                        sent.append(text) or {ch: "shown" if ch == "toast" else "off" for ch in channels})
    monkeypatch.setattr(loop, "open_trades", lambda *a: [])  # never the real journal
    monkeypatch.setattr(loop, "key_levels", lambda *a: [])  # never the real viewer
    monkeypatch.setattr(loop, "lot_view", lambda *a: None)  # never the real account-sync file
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


def test_setup_alerts_new_page_rule_passes_on_switched_on_timeframes_only(market, monkeypatch):
    monkeypatch.setattr(loop, "SETUP_ALERTS", True)  # SBR alerts are off since 13 Nov 2026; these test the alert plumbing
    m, root, sent = market
    write_tracker(m, [rec(0)])
    st = loop.initial_state(m)  # the existing record is not alerted when the loop starts
    write_tracker(m, [rec(1), rec(2, tf="5M"), rec(3, passes=False), rec(4, late=True)])
    st = loop.pass_market(m, st, T0 + timedelta(hours=2), NoFetch(), root)
    assert sent == [engine.setup_text("NATGAS", rec(1), 3)]
    assert sent[0].startswith("🧪 SBR (experiment, untested)\n🟢 BUY NATGAS: 15M setup\nEntry 3.163\nSL 3.148\nTarget not set by this rule\nValid rejection at OB 3.150–3.162")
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
    assert s == store.default_settings(m) | {"setup_tfs": ["5M", "15M"], "sound": False}
    assert store.default_settings(m)["near"] == "0.005" and store.default_settings(store.MARKETS["xau"])["near"] == "1.00"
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


# ---- open journal trades, edit / pause, pause-all, channels ------------------------------------------------------

def trade(tid=74, side="long", stop="3.140", target="3.200", legs=None, opened=T0):
    return {"id": tid, "direction": side, "status": "open", "currency": "USDT", "stop": stop, "target": target,
            "opened_ms": int(opened.timestamp() * 1000), "journal_url": f"http://tradegenome.test/admin/executions/{tid}",
            "legs": legs or [{"kind": "entry", "side": "buy" if side == "long" else "sell", "quantity": "100", "price": "3.160"}]}


def test_position_from_the_journal_legs():
    p = engine.position(trade(legs=[{"kind": "entry", "quantity": "100", "price": "3.160"},
                                    {"kind": "scale_in", "quantity": "100", "price": "3.150"},
                                    {"kind": "partial_exit", "quantity": "50", "price": "3.170"}]))
    assert p.qty == Decimal("150") and p.entry == Decimal("3.155") and p.pnl(Decimal("3.165")) == Decimal("1.5")
    assert engine.position(trade(legs=[{"kind": "entry", "quantity": "1", "price": "3"}, {"kind": "exit", "quantity": "1", "price": "3"}])) is None


def test_trade_events_near_then_reached_once_each_and_the_opening_minute_never_counts():
    s = store.default_settings(store.MARKETS["natgas"])  # near 0.005
    pos, sent = engine.position(trade()), set()
    evs = engine.trade_events(pos, [c(0, "3.170", "3.100", "3.150")], s, sent)  # the opening minute: prices before the fill
    assert evs == []
    evs = engine.trade_events(pos, [c(1, "3.165", "3.144", "3.150"), c(2, "3.160", "3.143", "3.150")], s, sent)
    assert [e["event"] for e in evs] == ["near_stop"]  # once, not on every candle near it
    assert engine.trade_text("NATGAS", pos, evs[0], 3) == \
        "🟢 LONG NATGAS #74: near your SL\nPrice 3.144 is 0.004 from SL 3.140\nOpen P&L −1.60 USDT\n15:31 IST"
    evs = engine.trade_events(pos, [c(3, "3.150", "3.139", "3.141")], s, sent)
    assert [e["event"] for e in evs] == ["stop"]
    assert "SL reached\nSL 3.140 (candle low 3.139)\nOpen P&L −2.10 USDT" in engine.trade_text("NATGAS", pos, evs[0], 3)
    target_hit = engine.trade_events(pos, [c(4, "3.201", "3.150", "3.199")], s, sent)
    assert [e["event"] for e in target_hit] == ["target"]  # reached in one candle: no separate "near" alert
    moved = engine.position(trade(stop="3.130"))  # a changed stop is a new level
    assert [e["event"] for e in engine.trade_events(moved, [c(5, "3.150", "3.134", "3.140")], s, sent)] == ["near_stop"]


def test_short_trades_and_open_pnl_alerts():
    s = store.default_settings(store.MARKETS["xau"]) | {"pnl_loss": "5", "pnl_gain": "10"}
    pos = engine.position(trade(side="short", stop=None, target=None, legs=[{"kind": "entry", "quantity": "0.5", "price": "4120"}]))
    sent = set()
    evs = engine.trade_events(pos, [c(1, "4131", "4119", "4125")], s, sent)
    assert [e["event"] for e in evs] == ["pnl_loss"]
    assert engine.trade_text("GOLD", pos, evs[0], 2) == \
        "🔴 SHORT GOLD #74: loss alert reached\nOpen P&L −5.50 USDT, your alert −5\nPrice 4131.00\n15:31 IST"
    evs = engine.trade_events(pos, [c(2, "4110", "4099", "4100")], s, sent)
    assert [e["event"] for e in evs] == ["pnl_gain"] and engine.money(Decimal("10.509")) == "+10.50"  # truncated


def test_open_trades_through_the_loop_around_the_clock(market):
    m, root, sent = market
    saturday = datetime(2026, 10, 24, 12, 0, tzinfo=UTC)  # the market calendar is closed; CoinDCX still trades
    t = trade(opened=saturday - timedelta(minutes=5))
    sat_ms = int(saturday.timestamp() * 1000)
    payload = {"data": [{"time": sat_ms - 120_000, "open": 3.15, "high": 3.15, "low": 3.143, "close": 3.146, "volume": 1}]}
    fetch = lambda *x: type("F", (), {"payload": payload, "error": None})()  # noqa: E731
    st = loop.pass_market(m, {"setups_seen": [], "alerts": {}}, saturday, fetch, root, trades=lambda *a: [t])
    assert sent == ["🟢 LONG NATGAS #74: near your SL\nPrice 3.143 is 0.003 from SL 3.140\nOpen P&L −1.70 USDT\n17:28 IST"]
    assert st["trades_watch"] == [{"id": 74, "side": "long", "qty": "100", "entry": "3.160", "stop": "3.140",
                                   "target": "3.200", "currency": "USDT", "last": "3.146", "open_pnl": "−1.40",
                                   "journal_url": t["journal_url"]}]
    loop.pass_market(m, st, saturday, fetch, root, trades=lambda *a: [t])
    assert len(sent) == 1  # once
    st = loop.pass_market(m, st, saturday, fetch, root, trades=lambda *a: [])  # closed in the journal
    assert st["trade_events"] == [] and st["trades_watch"] == []

    def down(*a):
        raise ConnectionError("mysql down")
    st = loop.pass_market(m, st, saturday, NoFetch(), root, trades=down)
    assert st["trades_error"] == "journal not reachable: ConnectionError"  # reported, the pass goes on
    store.set_settings(m, {"trades": False}, root)
    st = loop.pass_market(m, st, saturday, NoFetch(), root, trades=down)
    assert st["trades_error"] is None and st["trades_watch"] == []


def test_a_lot_alerts_on_its_current_stop_order_and_account_checks_fire_once_while_they_last(market):
    m, root, sent = market
    saturday = datetime(2026, 10, 24, 12, 0, tzinfo=UTC)
    t = {**trade(stop="3.100", opened=saturday - timedelta(minutes=5)), "key": "dcx:B-NATGAS_USDT:b"}
    sat_ms = int(saturday.timestamp() * 1000)
    payload = {"data": [{"time": sat_ms - 120_000, "open": 3.15, "high": 3.15, "low": 3.143, "close": 3.146, "volume": 1}]}
    fetch = lambda *x: type("F", (), {"payload": payload, "error": None})()  # noqa: E731
    leftover = {"key": "leftover|s1", "level": "danger", "text": "Lot A is closed, but its stop order (sell 100 @ 3.55) is still open on CoinDCX."}
    lv = {"pair": m.pair, "lots": [{"key": "dcx:B-NATGAS_USDT:b", "sl": {"level": "3.140"}, "tp": None, "manual": None}],
          "warnings": [leftover, {"key": "unlinked|x", "level": "info", "text": "matches no lot"}]}
    st = loop.pass_market(m, {"setups_seen": [], "alerts": {}}, saturday, fetch, root, trades=lambda *a: [t], lots_view=lambda *a: lv)
    # the journal recorded 3.100 at entry; the lot's stop order is now at 3.140, and that is what is watched
    assert sent[0].startswith("🟢 LONG NATGAS #74: near your SL\nPrice 3.143 is 0.003 from SL 3.140")
    assert sent[1] == "NATGAS · Lot A is closed, but its stop order (sell 100 @ 3.55) is still open on CoinDCX."
    assert len(sent) == 2 and "_lot_view" not in st  # "info" stays on the page
    loop.pass_market(m, st, saturday, fetch, root, trades=lambda *a: [t], lots_view=lambda *a: lv)
    assert len(sent) == 2  # once while it lasts
    st = loop.pass_market(m, st, saturday, fetch, root, trades=lambda *a: [t], lots_view=lambda *a: {**lv, "warnings": []})
    loop.pass_market(m, st, saturday, fetch, root, trades=lambda *a: [t], lots_view=lambda *a: lv)
    assert len(sent) == 3  # fixed, then back: told again


def test_edit_pause_and_the_paused_alert_waits(market):
    m, root, sent = market
    a = store.add(m, {"kind": "price", "level": "3.200", "note": "old"}, "3.150", root)
    e = store.edit(m, {"id": a["id"], "note": "round number", "repeat": True}, "3.150", root)
    assert e["id"] == a["id"] and e["note"] == "round number" and e["repeat"]
    moved = store.edit(m, {"id": a["id"], "level": "3.100"}, "3.150", root)
    assert moved["id"] != a["id"] and moved["direction"] == "below" and moved["note"] == "round number" and moved["repeat"]
    assert [x["id"] for x in store.load(m, root)["alerts"]] == [moved["id"]]  # replaced in place
    store.edit(m, {"id": moved["id"], "paused": True}, "3.150", root)
    loop.pass_market(m, {"setups_seen": [], "alerts": {}}, T0 + timedelta(minutes=3), NoFetch(), root)  # paused: no fetch
    assert store.view(m, root)["alerts"][0]["paused"] and sent == []
    with pytest.raises(LookupError):
        store.edit(m, {"id": "nope"}, "3.150", root)


def test_pause_all_and_channel_switches_record_but_do_not_push(market, monkeypatch):
    monkeypatch.setattr(loop, "SETUP_ALERTS", True)  # SBR alerts are off since 13 Nov 2026; these test the alert plumbing
    m, root, sent = market
    store.set_settings(m, {"snooze_minutes": 30}, root, now=T0)
    assert store.load(m, root)["settings"]["snooze_until"] == (T0 + timedelta(minutes=30)).isoformat()
    write_tracker(m, [rec(1)])
    st = loop.pass_market(m, {"setups_seen": [], "alerts": {}}, T0 + timedelta(minutes=16), NoFetch(), root)
    assert sent == [] and store.fired(m, root)[-1]["notified"] == {"skipped": "paused"}
    store.set_settings(m, {"snooze_minutes": 0, "telegram": False}, root)
    write_tracker(m, [rec(2)])
    loop.pass_market(m, st, T0 + timedelta(minutes=31), NoFetch(), root)
    assert len(sent) == 1 and store.fired(m, root)[-1]["notified"] == {"toast": "shown"}  # Telegram switched off
    store.set_settings(m, {"toast": False}, root)
    write_tracker(m, [rec(3)])
    loop.pass_market(m, st, T0 + timedelta(minutes=46), NoFetch(), root)
    assert store.fired(m, root)[-1]["notified"] == {"skipped": "channels off"}
    with pytest.raises(ValueError):
        store.set_settings(m, {"snooze_minutes": 45}, root)
    with pytest.raises(ValueError):
        store.set_settings(m, {"near": "0"}, root)
    assert store.set_settings(m, {"pnl_loss": "5.50", "pnl_gain": ""}, root)["pnl_loss"] == "5.5"


def test_trade_messages_state_facts_not_instructions():
    s = store.default_settings(store.MARKETS["natgas"]) | {"pnl_loss": "1", "pnl_gain": "1"}
    pos = engine.position(trade())
    evs = engine.trade_events(pos, [c(1, "3.199", "3.139", "3.15")], s, set())
    assert {e["event"] for e in evs} == {"stop", "near_target", "pnl_loss", "pnl_gain"}
    for e in evs:
        t = engine.trade_text("NATGAS", pos, e, 3).lower()
        assert not any(w in t for w in ("buy now", "sell now", "exit now", "close now", "you should", "move your stop"))


def test_the_page_wires_alert_management():
    from pathlib import Path
    root = Path(__file__).resolve().parents[1]
    app = (root / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    server = (root / "viewer" / "server.py").read_text(encoding="utf-8")
    for hook in ("data-aledit", "data-alpause", "data-alsnooze", "al-test", "al-trades", "al-near", "al-loss", "al-gain",
                 "al-tlist", "al-toast", "al-telegram", 'wrap.addEventListener("contextmenu", alertMenu)', "al-levels",
                 "al-lnear", "level_near"):
        assert hook in app, hook
    for path in ("/api/alerts/edit", "/api/alerts/test"):
        assert path in server and path in app


def test_fired_alerts_carry_the_mark_and_the_link_opens_live_not_a_day_rebuild(market, monkeypatch):
    monkeypatch.setattr(loop, "SETUP_ALERTS", True)  # SBR alerts are off since 13 Nov 2026; these test the alert plumbing
    m, root, sent = market
    write_tracker(m, [rec(1)])
    loop.pass_market(m, {"setups_seen": [], "alerts": {}}, T0 + timedelta(minutes=16), NoFetch(), root)
    r = store.fired(m, root)[-1]
    assert r["at_ms"] == MS and r["tf"] == "15M" and r["levels"] == ["3.163", "3.148"]  # the setup candle opened at T0
    assert r["url"] == "http://127.0.0.1:8768/?mode=live&show=2026-10-26T10:00:00Z&tf=15M&levels=3.163,3.148"
    assert "date=" not in r["url"]


def fact(fid, kind, tf, side, price, events=(), confirmed=MS - 3_600_000):
    return {"id": fid, "kind": kind, "tf": tf, "side": side, "price": price, "confirmed_at_ms": confirmed,
            "events": [{"kind": k, "at_ms": at} for k, at in events]}


def test_key_levels_are_the_untouched_pdh_pdl_eq_and_4h_levels_only():
    facts = [fact("pdh", "liq.pdh", "1D", "buy_side", "3.200"), fact("eq", "liq.pool", "1H", "sell_side", "3.100"),
             fact("4h", "liq.level", "4H", "buy_side", "3.250"), fact("1h", "liq.level", "1H", "buy_side", "3.180"),
             fact("tk", "liq.pdl", "1D", "sell_side", "3.050", events=[("taken", MS - 60_000)]),
             fact("later", "liq.pdl", "1D", "sell_side", "3.040", events=[("taken", MS + 60_000)]),
             fact("new", "liq.level", "4H", "sell_side", "3.000", confirmed=MS + 60_000),
             fact("z", "fvg", "15M", "bull", "3.100")]
    assert [x["id"] for x in engine.key_levels(facts, MS)] == ["pdh", "eq", "4h", "later"]  # 1H levels: too many
    names = [engine.level_name(x) for x in engine.key_levels(facts, MS)]
    assert names == ["1D PDH", "1H EQ lows", "4H level", "1D PDL"]


def test_one_alert_before_the_level_is_reached_never_after(market):
    m, root, sent = market
    lv = engine.key_levels([fact("pdh", "liq.pdh", "1D", "buy_side", "3.200")], MS)
    pay = lambda *rows: (lambda *x: type("F", (), {"payload": {"data": [  # noqa: E731
        {"time": MS + i * 60_000, "open": 3.1, "high": h, "low": 3.1, "close": 3.15, "volume": 1} for i, h in rows]}, "error": None})())
    st = {"setups_seen": [], "alerts": {}}
    st = loop.pass_market(m, st, T0 + timedelta(minutes=2), pay((1, 3.185)), root, levels=lambda *a: lv)
    assert sent == []  # 0.015 away: not near yet (natural gas near = 0.010)
    st = loop.pass_market(m, st, T0 + timedelta(minutes=3), pay((1, 3.185), (2, 3.193)), root, levels=lambda *a: lv)
    assert sent == ["NATGAS 3.193 is 0.007 below 1D PDH 3.200 · untouched · 15:32 IST"]
    r = store.fired(m, root)[-1]
    assert r["kind"] == "level" and r["levels"] == ["3.200"] and r["at_ms"] == MS + 120_000
    st = loop.pass_market(m, st, T0 + timedelta(minutes=4), pay((3, 3.196)), root, levels=lambda *a: lv)
    assert len(sent) == 1  # once per level
    other = engine.key_levels([fact("pdl", "liq.pdl", "1D", "sell_side", "3.100")], MS)
    loop.pass_market(m, st, T0 + timedelta(minutes=5), pay((4, 3.15)), root, levels=lambda *a: other)
    assert st["levels_sent"] == []  # the PDH is no longer untouched: dropped for good
    beyond = {"data": [{"time": MS + 300_000, "open": 3.1, "high": 3.15, "low": 3.095, "close": 3.12, "volume": 1}]}
    loop.pass_market(m, st, T0 + timedelta(minutes=6), lambda *x: type("F", (), {"payload": beyond, "error": None})(), root,
                     levels=lambda *a: other)
    assert len(sent) == 1  # traded through it: that is a take, not "before"
    twins = engine.key_levels([fact("pdl", "liq.pdl", "1D", "sell_side", "3.050"),
                               fact("4h", "liq.level", "4H", "sell_side", "3.05")], MS)  # one price, two levels
    pay2 = {"data": [{"time": MS + 360_000, "open": 3.07, "high": 3.07, "low": 3.055, "close": 3.06, "volume": 1}]}
    loop.pass_market(m, st, T0 + timedelta(minutes=7), lambda *x: type("F", (), {"payload": pay2, "error": None})(), root,
                     levels=lambda *a: twins)
    assert sent[1:] == ["NATGAS 3.055 is 0.005 above 1D PDL + 4H level 3.050 · untouched · 15:36 IST"]  # one alert
    saturday = datetime(2026, 10, 24, 12, 0, tzinfo=UTC)

    def boom(*a):
        raise AssertionError("no levels off-session")
    loop.pass_market(m, st, saturday, NoFetch(), root, levels=boom)


def test_show_marks_the_candle_in_the_page():
    from pathlib import Path
    app = (Path(__file__).resolve().parents[1] / "viewer" / "static" / "app.js").read_text(encoding="utf-8")
    assert 'target="_blank" rel="noopener">show</a>' not in app  # "show" no longer opens a new tab
    for hook in ("data-alshow", "data-alhide", "data-albanner", "marks.push(...alertMarks());", "alertMarkLines();",
                 'q.get("show")', "if (S.al.mark && S.al.mark.pending) alertFocus();", "drawAlertMark(fg, H);",
                 "market closed, no candle", 'if (alD) Object.assign(alD, { color: "#facc15"'):
        assert hook in app, hook


def test_only_the_primary_machine_sends_telegram(monkeypatch):
    from bots.tradegenome_sentinel.alerts import notify
    keys = {"SENTINEL_TELEGRAM_TOKEN": "t", "SENTINEL_TELEGRAM_CHAT_ID": "c"}
    monkeypatch.delenv("SENTINEL_ARCHIVE_PRIMARY", raising=False)
    monkeypatch.setattr(notify, "_read_env", lambda path: dict(keys))
    assert notify.telegram_config() == ("", "")  # office: same .env, no Telegram
    monkeypatch.setattr(notify, "_read_env", lambda path: {**keys, "SENTINEL_ARCHIVE_PRIMARY": "1"})
    assert notify.telegram_config() == ("t", "c")


def test_a_state_save_waits_for_a_reader_to_let_go(tmp_path, monkeypatch):
    real, tries = store.os.replace, []

    def busy(src, dst):
        tries.append(1)
        if len(tries) < 3:
            raise PermissionError(5, "Access is denied")
        real(src, dst)
    monkeypatch.setattr(store.os, "replace", busy)
    monkeypatch.setattr(store.time, "sleep", lambda s: None)
    store._write(tmp_path / "state.json", {"a": 1})
    assert len(tries) == 3 and store._read(tmp_path / "state.json", None) == {"a": 1}


def test_sbr_setup_alerts_are_off_by_default():
    """Owner, 13 Nov 2026: SBR (formerly Stage A) removed from every view and from alerts (doc 74)."""
    assert loop.SETUP_ALERTS is False
